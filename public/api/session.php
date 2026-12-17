<?php

/**
 * The signed-in person's session: is it still live, and signing out.
 *
 *   POST /api/session.php   { action: "check", sessionId }
 *   POST /api/session.php   { action: "signOut", sessionId }
 *   Authorization: Bearer <Firebase ID token>
 *
 * "check" answers { status: "active", expiresAt } or { status: "ended", reason }.
 * A session past its time is recorded as Session Time Out here, and one
 * replaced by a newer sign-in was already recorded when that sign-in began.
 * The browser only asks; every Log Out entry is written by the server.
 */

require_once __DIR__ . '/bootstrap.php';

requireMethod('POST');

try {
    $admin = new FirebaseAdmin(config()['firebase']);
} catch (RuntimeException $exception) {
    cannotContinue($exception);
}

$idToken = bearerToken();

if ($idToken === '' || ! looksLikeIdToken($idToken, (string) config()['firebase']['projectId'])) {
    respond(['message' => 'Your session has expired. Sign in again.'], 401);
}

$signedIn = $admin->readManyForToken($idToken, ['users' => 'users']);

if ($signedIn['accountId'] === null) {
    respond(['message' => $signedIn['reachedGoogle']
        ? 'Your session has expired. Sign in again.'
        : 'Could not reach the sign-in service. Try again.'], $signedIn['reachedGoogle'] ? 401 : 503);
}

if ($signedIn['failed'] !== []) {
    respond(['message' => 'The database could not be reached. Try again.'], 503);
}

$accountId = $signedIn['accountId'];
$profile = $signedIn['values']['users'][$accountId] ?? [];
$profile = is_array($profile) ? $profile : [];
$body = jsonBody();
$sessionId = (string) ($body['sessionId'] ?? '');
$sessions = sessionLog($admin);

try {
    if (($body['action'] ?? '') === 'check') {
        respond($sessions->check($accountId, $profile, $sessionId, nowMs()));
    }

    if (($body['action'] ?? '') === 'signOut') {
        $sessions->signOut($accountId, $profile, $sessionId, nowMs());
        respond(['status' => 'ended', 'reason' => SessionLog::SIGNED_OUT]);
    }
} catch (RuntimeException $exception) {
    error_log('DATS: session ' . ($body['action'] ?? '') . ' failed: ' . $exception->getMessage());
    respond(['message' => 'The database could not be reached. Try again.'], 503);
}

respond(['message' => 'Unknown session action.'], 422);
