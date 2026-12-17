<?php

/**
 * Payout targets: reading them, adding them, and changing them.
 *
 * Targets used to be written straight from the browser, so every check ran in
 * the browser and could be skipped. Here every check runs on the server, in
 * src/TargetRules.php, and every save is kept in targetHistory and the audit
 * log by the server itself.
 *
 *   GET  /api/targets.php?section=CIS
 *        Authorization: Bearer <Firebase ID token>
 *   POST /api/targets.php   { idToken, section, id?, target: { ... } }
 *        no id adds a target, an id changes that one
 *
 * An administrator or MANCOM reads every section, an RDV Focal their own.
 * An administrator or the section's RDV Focal may write; MANCOM only reads.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/TargetRules.php';

/** Fields worth listing in the history when they change. */
const TRACKED_FIELDS = [
    'programType', 'assistanceType', 'targetBeneficiary', 'targetDisbursement',
    'provinceName', 'municipalityName', 'barangayName', 'dateStart', 'dateEnd', 'payoutSite',
];

try {
    $admin = new FirebaseAdmin(config()['firebase']);
} catch (RuntimeException $exception) {
    cannotContinue($exception);
}

$isGet = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';

if (! $isGet) {
    requireMethod('POST');
}

$body = $isGet ? [] : jsonBody();
$idToken = $isGet ? bearerToken() : (string) ($body['idToken'] ?? '');

if ($idToken === '') {
    respond(['message' => 'Sign in first.'], 401);
}

if (! looksLikeIdToken($idToken, (string) config()['firebase']['projectId'])) {
    respond(['message' => 'Your session has expired. Sign in again.'], 401);
}

// Who is calling, and everything needed to answer, in one round trip.
$signedIn = $admin->readManyForToken($idToken, [
    'users' => 'users',
    'targets' => 'targets',
    'geographies' => 'geographies',
]);

if ($signedIn['accountId'] === null) {
    respond(['message' => $signedIn['reachedGoogle']
        ? 'Your session has expired. Sign in again.'
        : 'Could not reach the sign-in service. Try again.'], $signedIn['reachedGoogle'] ? 401 : 503);
}

if ($signedIn['failed'] !== []) {
    error_log('DATS: could not read ' . implode(', ', $signedIn['failed']));
    respond(['message' => 'The database could not be reached. Try again.'], 503);
}

$accountId = $signedIn['accountId'];
$profile = requireActiveProfile($signedIn['values']['users'][$accountId] ?? null);
$targets = $signedIn['values']['targets'] ?? [];

/**
 * A stored target as the pages show it.
 *
 * @param array<string, mixed> $target
 *
 * @return array<string, mixed>
 */
function forPage(string $id, array $target): array
{
    return ['id' => $id] + $target + [
        'province' => (string) ($target['provinceName'] ?? ''),
        'city' => (string) ($target['municipalityName'] ?? ''),
        'barangay' => (string) ($target['barangayName'] ?? ''),
    ];
}

// Scenario 1: the targets this person may see.
if ($isGet) {
    $section = strtoupper(trim((string) ($_GET['section'] ?? '')));
    $list = [];

    foreach ($targets as $id => $target) {
        if (! is_array($target) || ! TargetRules::canRead($profile, (string) ($target['section'] ?? ''))) {
            continue;
        }

        if ($section === '' || $section === $target['section']) {
            $list[] = forPage((string) $id, $target);
        }
    }

    usort($list, static fn (array $one, array $two): int => ($two['createdAt'] ?? 0) <=> ($one['createdAt'] ?? 0));

    respond(['targets' => $list, 'readOnly' => ($profile['role'] ?? '') === 'MANCOM']);
}

// Scenarios 2 and 3: add a target, or change one.
$section = strtoupper(trim((string) ($body['section'] ?? '')));
$id = trim((string) ($body['id'] ?? ''));
$input = is_array($body['target'] ?? null) ? $body['target'] : [];

if (! isset(TargetRules::PROGRAM_TYPES[$section])) {
    respond(['message' => 'The section must be CIS or DRMD.'], 422);
}

if (! TargetRules::canWrite($profile, $section)) {
    respond(['message' => 'Your role cannot change targets for this section.'], 403);
}

$existing = null;

if ($id !== '') {
    $existing = $targets[$id] ?? null;

    if (! is_array($existing)) {
        respond(['message' => 'That target no longer exists. Reload the page.'], 404);
    }

    if (($existing['section'] ?? '') !== $section) {
        respond(['message' => 'A target cannot be moved to another section.'], 403);
    }
}

$rules = new TargetRules(new GeographyIndex($signedIn['values']['geographies'] ?? []), $targets);

try {
    $record = $rules->check($input, $section, $existing, $id === '' ? null : $id);
} catch (InvalidArgumentException $problem) {
    respond(['message' => $problem->getMessage()], 422);
}

$now = (int) (microtime(true) * 1000);
$name = (string) ($profile['name'] ?? 'Unknown');
$stamp = ['updatedAt' => $now, 'updatedBy' => $accountId, 'updatedByName' => $name];

// Scenario 6: what changed, field by field, for the history.
$changes = [];

foreach (TRACKED_FIELDS as $field) {
    $before = $existing[$field] ?? null;
    $after = $record[$field] ?? null;

    if ((string) $before !== (string) $after) {
        $changes[$field] = ['from' => $before, 'to' => $after];
    }
}

try {
    if ($existing === null) {
        $saved = $record + ['createdAt' => $now, 'createdBy' => $accountId, 'createdByName' => $name] + $stamp;
        $id = $admin->push('targets', $saved);
    } else {
        // Anything else the target already carries is kept as it was.
        $saved = array_merge($existing, $record, $stamp);
        $admin->write('targets/' . $id, $saved);
    }

    $admin->push('targetHistory/' . $id, [
        'at' => $now,
        'by' => $accountId,
        'byName' => $name,
        'action' => $existing === null ? 'create' : 'update',
        'changes' => $changes,
    ]);

    $where = sprintf('%s, %s, %s', $record['barangayName'], $record['municipalityName'], $record['provinceName']);

    recordAudit($admin, $accountId, $profile, [
        'module' => 'Target Management',
        'action' => $existing === null ? 'Add Target' : 'Edit Target',
        'activity' => $existing === null
            ? sprintf('Added a %s %s target for %s', $section, $record['programType'], $where)
            : sprintf(
                'Updated a %s %s target for %s (%s)',
                $section,
                $record['programType'],
                $where,
                $changes === [] ? 'no changes' : implode(', ', array_keys($changes))
            ),
    ]);
} catch (RuntimeException $exception) {
    error_log('DATS: could not save target: ' . $exception->getMessage());
    respond(['message' => 'Could not save the target. Try again.'], 503);
}

respond([
    'status' => $existing === null ? 'created' : 'updated',
    'target' => forPage($id, $saved),
], $existing === null ? 201 : 200);
