<?php

/**
 * Starts and completes the second step of a Firebase email/password login.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/OtpService.php';
require_once __DIR__ . '/../../src/OtpMailer.php';

requireMethod('POST');

try {
    $settings = config();
    $admin = new FirebaseAdmin($settings['firebase']);
} catch (RuntimeException $exception) {
    cannotContinue($exception);
}

$idToken = bearerToken();

if ($idToken === '' || ! looksLikeIdToken($idToken, (string) $settings['firebase']['projectId'])) {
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
$profile = requireActiveProfile($signedIn['values']['users'][$accountId] ?? null);
$body = jsonBody();
$action = (string) ($body['action'] ?? '');
$otp = new OtpService($admin);
$cookieName = 'pdms_remembered_device';

if ($action === 'begin') {
    $accountEmail = strtolower($signedIn['accountEmail'] ?? '');
    if (in_array($accountEmail, $settings['otpExemptEmails'], true)) {
        respond(signedIn($admin, $accountId, $profile, 'password (OTP-exempt account)'));
    }

    if ($otp->isRemembered($accountId, (string) ($_COOKIE[$cookieName] ?? ''))) {
        respond(signedIn($admin, $accountId, $profile, 'password (remembered device)'));
    }

    $email = trim((string) ($profile['email'] ?? ''));

    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(['message' => 'This account has no valid registered email. Ask an administrator.'], 422);
    }

    $code = $otp->issueCode($accountId);
    $mailer = new OtpMailer($settings['otpMail']);

    if (! $mailer->send($email, (string) ($profile['name'] ?? 'there'), $code)) {
        $otp->discardCode($accountId);
        respond(['message' => 'The OTP email could not be sent. Try again or ask an administrator.'], 503);
    }

    respond([
        'verified' => false,
        'expiresIn' => OtpService::OTP_LIFETIME,
        'email' => maskEmail($email),
    ]);
}

if ($action === 'verify') {
    $code = trim((string) ($body['code'] ?? ''));

    if (preg_match('/^\d{6}$/', $code) !== 1) {
        respond(['message' => 'Enter the 6-digit OTP.'], 422);
    }

    $result = $otp->verifyCode($accountId, $code);

    if (! $result['ok']) {
        respond(['message' => $result['message'] ?? 'The OTP is invalid.'], 422);
    }

    if (($body['remember'] ?? false) === true) {
        setcookie($cookieName, $otp->rememberDevice($accountId), [
            'expires' => time() + OtpService::DEVICE_LIFETIME,
            'path' => '/',
            'secure' => (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    respond(signedIn($admin, $accountId, $profile, 'password and OTP'));
}

respond(['message' => 'Unknown OTP action.'], 422);

/**
 * The sign-in is complete: start the session, record Log In, and tell the
 * browser which session it now holds.
 *
 * @param array<string, mixed> $profile
 *
 * @return array<string, mixed>
 */
function signedIn(FirebaseAdmin $admin, string $accountId, array $profile, string $method): array
{
    // A sign-in that cannot be recorded does not go ahead.
    try {
        $session = sessionLog($admin)->start(
            $accountId,
            $profile,
            $method,
            (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
            nowMs()
        );
    } catch (RuntimeException $exception) {
        error_log('DATS: could not start a session: ' . $exception->getMessage());
        respond(['message' => 'Could not start your session. Try again.'], 503);
    }

    return ['verified' => true, 'session' => $session];
}

function maskEmail(string $email): string
{
    [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
    $visible = substr($local, 0, min(2, strlen($local)));

    return $visible . str_repeat('*', max(1, strlen($local) - strlen($visible))) . '@' . $domain;
}
