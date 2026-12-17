<?php

/**
 * The audit log, read.
 *
 * Entries are only ever written by the server, as part of the action they
 * record, so that the address and the person's identity come from the request
 * itself and nobody can add to or rewrite the history of what they did. There
 * is deliberately no way for a browser to write an entry.
 *
 * They are read here for the same reason the dashboard figures are: the page
 * asks for the one screenful it is showing instead of downloading the branch,
 * and the browser needs no permission to read the log at all.
 *
 *   GET  /api/audit.php?module=User+Management&search=carlo&limit=10&offset=0
 *        Authorization: Bearer <Firebase ID token>
 *
 * Parameters on the GET, all optional:
 *   module                    one name, repeated as module[], or comma-separated
 *   search                    matched against every column
 *   start_date, end_date      YYYY-MM-DD, against the time an entry was written
 *   limit, offset             one page of the matching entries
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/AuditLog.php';

/** A screenful at a time; more than this is what the export is for. */
const MAX_PAGE = 200;

try {
    $admin = new FirebaseAdmin(config()['firebase']);
} catch (RuntimeException $exception) {
    cannotContinue($exception);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    /* Read before the caller is checked, because a date range decides which
       entries to ask the database for, and that request goes out alongside
       the check. A bad date is still answered after it, so somebody who is
       not an administrator learns nothing from trying. */
    $filters = ['modules' => [], 'search' => '', 'from' => null, 'to' => null];
    $badFilter = null;

    try {
        $filters = AuditLog::filtersFrom($_GET);
    } catch (InvalidArgumentException $exception) {
        $badFilter = $exception->getMessage();
    }

    $path = AuditLog::pathFor($filters, AuditLog::MAX_ENTRIES);
    $caller = requireAdminReading($admin, ['auditLogs' => $path, 'sessions' => 'sessions']);

    if ($badFilter !== null) {
        respond(['message' => $badFilter], 422);
    }

    // Sessions that ran out unnoticed are recorded first, so the log is current.
    if (closeExpiredSessions($admin, $caller['values'])) {
        $caller['values']['auditLogs'] = $admin->readMany(['auditLogs' => $path])['auditLogs'];
    }

    $log = new AuditLog($caller['values']['auditLogs'] ?? []);
    $matching = $log->filter($filters);
    $limit = min(max((int) ($_GET['limit'] ?? 10), 1), MAX_PAGE);
    $offset = max((int) ($_GET['offset'] ?? 0), 0);

    respond([
        'entries' => array_slice($matching, $offset, $limit),
        'total' => count($matching),
        'modules' => $log->modules(),
        'limit' => $limit,
        'offset' => $offset,
        'timezone' => config()['timezone'],
        // Said plainly rather than quietly dropping the oldest entries.
        'warnings' => $log->reachedCap(AuditLog::MAX_ENTRIES)
            ? [
                'Only the newest ' . AuditLog::MAX_ENTRIES
                    . ' entries were searched. Narrow the dates to see further back.',
            ]
            : [],
    ]);
}

requireMethod('GET');
