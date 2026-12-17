<?php

/**
 * Shared setup for the JSON endpoints in this folder.
 */

require_once __DIR__ . '/../../src/FirebaseAdmin.php';
require_once __DIR__ . '/../../src/SessionLog.php';

// A stray warning printed into the body would corrupt the JSON and block the
// status code, so send errors to the log instead of the response.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json');
// The body is always JSON; never let a browser decide otherwise and run it.
header('X-Content-Type-Options: nosniff');

// Every date the server writes or shows uses the configured time zone.
date_default_timezone_set((require __DIR__ . '/../../config.php')['timezone']);

/**
 * Stop on something the caller can do nothing about.
 *
 * The reason goes to the log rather than the reply. Messages from this layer
 * name server files and quote Google's answers back, and neither is any of a
 * caller's business — least of all a caller who is guessing.
 */
function cannotContinue(Throwable $problem): never
{
    error_log('DATS: ' . $problem->getMessage());

    respond(['message' => 'The server is not set up correctly. Ask an administrator.'], 500);
}

/**
 * Load the application configuration.
 *
 * @return array<string, mixed>
 */
function config(): array
{
    return require __DIR__ . '/../../config.php';
}

/**
 * Send a JSON response and stop.
 *
 * @param array<string, mixed> $data
 */
function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

/**
 * Reject anything that is not the expected HTTP method.
 */
function requireMethod(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        respond(['message' => 'Method not allowed.'], 405);
    }
}

/**
 * Read the JSON body of the request.
 *
 * @return array<string, mixed>
 */
function jsonBody(): array
{
    $body = json_decode((string) file_get_contents('php://input'), true);

    return is_array($body) ? $body : [];
}

/**
 * Write one entry to the audit log.
 *
 * The entry may also carry its own time ('at', for a timeout recorded after
 * the fact), its own 'ipAddress' (the session's device rather than whoever
 * noticed it ended), and a session's 'sessionId', 'method' or 'reason'.
 *
 * @param array<string, mixed> $profile the person's stored profile
 * @param array<string, mixed> $entry module, action and activity at least
 */
function recordAudit(FirebaseAdmin $admin, string $accountId, array $profile, array $entry): void
{
    $admin->push('auditLogs', [
        'at' => (int) ($entry['at'] ?? microtime(true) * 1000),
        'uid' => $accountId,
        'name' => (string) ($profile['name'] ?? 'Unknown'),
        'email' => (string) ($profile['email'] ?? ''),
        'userType' => trim(($profile['role'] ?? '') . ' ' . ($profile['section'] ?? '')),
        'module' => $entry['module'],
        'action' => $entry['action'],
        'activity' => $entry['activity'],
        'ipAddress' => (string) ($entry['ipAddress'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown'),
    ] + array_intersect_key($entry, array_flip(['sessionId', 'method', 'reason'])));
}

/**
 * The session log, writing its entries through recordAudit.
 */
function sessionLog(FirebaseAdmin $admin): SessionLog
{
    return new SessionLog(
        $admin,
        (int) round(config()['sessionHours'] * 3600),
        static fn (string $accountId, array $profile, array $entry) => recordAudit($admin, $accountId, $profile, $entry)
    );
}

/**
 * Record the timeouts of sessions that ended without anyone noticing, such as
 * a closed tab. Returns true when it added entries, so the caller re-reads.
 *
 * A failure here never stops the page; it is logged and tried again next time.
 *
 * @param array<string, mixed> $values the branches read, with users and sessions
 */
function closeExpiredSessions(FirebaseAdmin $admin, array $values): bool
{
    try {
        return sessionLog($admin)->closeExpired(
            is_array($values['sessions'] ?? null) ? $values['sessions'] : [],
            is_array($values['users'] ?? null) ? $values['users'] : [],
            nowMs()
        ) > 0;
    } catch (RuntimeException $exception) {
        error_log('DATS: could not close expired sessions: ' . $exception->getMessage());

        return false;
    }
}

/**
 * The time now, in milliseconds, as every stored timestamp is.
 */
function nowMs(): int
{
    return (int) (microtime(true) * 1000);
}

/**
 * The sign-in token on a request that has no body to carry it.
 *
 * A GET keeps its parameters in the address, and an address ends up in server
 * logs and browser history, so the token travels in the Authorization header
 * instead.
 */
function bearerToken(): string
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = (string) $value;

                break;
            }
        }
    }

    return preg_match('/^Bearer\s+(.+)$/i', trim($header), $found) === 1 ? trim($found[1]) : '';
}

/**
 * A cheap look at a sign-in token before the database is troubled with it.
 *
 * This settles nothing about who is calling. The signature is not checked, and
 * only Google's answer is ever trusted for that. It exists because verifying a
 * token now happens alongside the reads rather than before them, and without it
 * anybody could spend the database's bandwidth by sending rubbish.
 */
function looksLikeIdToken(string $idToken, string $projectId): bool
{
    $parts = explode('.', $idToken);

    if (count($parts) !== 3) {
        return false;
    }

    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);

    if (! is_array($claims) || ($claims['aud'] ?? '') !== $projectId) {
        return false;
    }

    // A minute of slack, for clocks that disagree.
    return (int) ($claims['exp'] ?? 0) > time() - 60;
}

/**
 * Make sure the account behind a request still works.
 *
 * Every role is allowed to read the dashboard, so this asks whether the account
 * is active and nothing about the role.
 *
 * @return array<string, mixed>
 */
function requireActiveProfile(mixed $profile): array
{
    if (! is_array($profile)) {
        respond(['message' => 'That account has no profile.'], 403);
    }

    if (($profile['status'] ?? '') !== 'Active') {
        respond(['message' => 'This account is inactive. Ask an administrator.'], 403);
    }

    return $profile;
}

/**
 * Make sure a GET comes from an administrator, and read what it came for.
 *
 * A GET has no body to carry the token, so it arrives in the Authorization
 * header. Checking it and reading the branches happen in the same breath
 * rather than one after the other, which costs one round trip instead of two.
 *
 * @param array<string, string> $paths branches to read alongside the check
 *
 * @return array{id: string, profile: array<string, mixed>, values: array<string, mixed>}
 */
function requireAdminReading(FirebaseAdmin $admin, array $paths = []): array
{
    $idToken = bearerToken();

    if ($idToken === '') {
        respond(['message' => 'Sign in first.'], 401);
    }

    // Turned away before anything is read. Google still has the final say.
    if (! looksLikeIdToken($idToken, (string) config()['firebase']['projectId'])) {
        respond(['message' => 'Your session has expired. Sign in again.'], 401);
    }

    $signedIn = $admin->readManyForToken($idToken, ['users' => 'users'] + $paths);

    if ($signedIn['accountId'] === null) {
        // Telling somebody their session has expired when the server simply
        // could not reach Google sends them off to fix nothing.
        if (! $signedIn['reachedGoogle']) {
            respond(['message' => 'Could not reach the sign-in service. Try again.'], 503);
        }

        respond(['message' => 'Your session has expired. Sign in again.'], 401);
    }

    if ($signedIn['failed'] !== []) {
        error_log('DATS: could not read ' . implode(', ', $signedIn['failed']));

        respond(['message' => 'The database could not be reached. Try again.'], 503);
    }

    $profile = $signedIn['values']['users'][$signedIn['accountId']] ?? null;

    if (! is_array($profile) || ($profile['role'] ?? '') !== 'ADMIN' || ($profile['status'] ?? '') !== 'Active') {
        respond(['message' => 'Only an active administrator can do this.'], 403);
    }

    return ['id' => $signedIn['accountId'], 'profile' => $profile, 'values' => $signedIn['values']];
}

/**
 * Make sure the request comes from a signed-in administrator.
 *
 * Returns the caller's account id and profile, or stops with an error.
 *
 * @param array<string, mixed> $body
 *
 * @return array{id: string, profile: array<string, mixed>}
 */
function requireAdmin(FirebaseAdmin $admin, array $body): array
{
    $idToken = (string) ($body['idToken'] ?? '');

    if ($idToken === '') {
        respond(['message' => 'Sign in first.'], 401);
    }

    $accountId = $admin->accountIdForToken($idToken);

    if ($accountId === null) {
        respond(['message' => 'Your session has expired. Sign in again.'], 401);
    }

    $profile = $admin->read('users/' . $accountId);

    if (! is_array($profile) || ($profile['role'] ?? '') !== 'ADMIN' || ($profile['status'] ?? '') !== 'Active') {
        respond(['message' => 'Only an active administrator can do this.'], 403);
    }

    return ['id' => $accountId, 'profile' => $profile];
}
