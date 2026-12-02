<?php

/**
 * Creates and validates short-lived login codes and remembered-device tokens.
 */
class OtpService
{
    public const OTP_LIFETIME = 300;
    public const DEVICE_LIFETIME = 604800;

    private const MAX_ATTEMPTS = 5;

    public function __construct(private FirebaseAdmin $admin)
    {
    }

    /**
     * Replace any earlier code and return the new plain-text code for delivery.
     */
    public function issueCode(string $accountId): string
    {
        $code = (string) random_int(100000, 999999);

        $this->admin->write('loginOtp/' . $accountId, [
            'hash' => password_hash($code, PASSWORD_DEFAULT),
            'expiresAt' => time() + self::OTP_LIFETIME,
            'attempts' => 0,
        ]);

        return $code;
    }

    public function discardCode(string $accountId): void
    {
        $this->admin->remove('loginOtp/' . $accountId);
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public function verifyCode(string $accountId, string $code): array
    {
        $record = $this->admin->read('loginOtp/' . $accountId);

        if (! is_array($record) || (int) ($record['expiresAt'] ?? 0) < time()) {
            $this->discardCode($accountId);

            return ['ok' => false, 'message' => 'That OTP has expired. Request a new one.'];
        }

        $attempts = (int) ($record['attempts'] ?? 0);

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->discardCode($accountId);

            return ['ok' => false, 'message' => 'Too many incorrect attempts. Request a new OTP.'];
        }

        if (! password_verify($code, (string) ($record['hash'] ?? ''))) {
            $record['attempts'] = $attempts + 1;
            $this->admin->write('loginOtp/' . $accountId, $record);

            return ['ok' => false, 'message' => 'The OTP is invalid.'];
        }

        $this->discardCode($accountId);

        return ['ok' => true];
    }

    /**
     * Return a cookie value whose secret half is never stored in plain text.
     */
    public function rememberDevice(string $accountId): string
    {
        $deviceId = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));

        $this->admin->write('rememberedDevices/' . $accountId . '/' . $deviceId, [
            'tokenHash' => hash('sha256', $secret),
            'expiresAt' => time() + self::DEVICE_LIFETIME,
        ]);

        return $deviceId . '.' . $secret;
    }

    public function isRemembered(string $accountId, string $cookieValue): bool
    {
        [$deviceId, $secret] = array_pad(explode('.', $cookieValue, 2), 2, '');

        if (preg_match('/^[a-f0-9]{32}$/', $deviceId) !== 1 || preg_match('/^[a-f0-9]{64}$/', $secret) !== 1) {
            return false;
        }

        $path = 'rememberedDevices/' . $accountId . '/' . $deviceId;
        $record = $this->admin->read($path);

        if (! is_array($record) || (int) ($record['expiresAt'] ?? 0) < time()) {
            $this->admin->remove($path);

            return false;
        }

        return hash_equals((string) ($record['tokenHash'] ?? ''), hash('sha256', $secret));
    }
}
