<?php

require_once __DIR__ . '/FirebaseAdmin.php';

/**
 * Sign-in sessions, kept by the server, and the audit entries they produce.
 *
 * Each account has one record at sessions/<account id>: the newest session.
 * Signing in again ends the older one, which is what "signed in from another
 * device" means. Because the server holds the record, a session that simply
 * stopped (a closed tab) is still noticed and recorded once its time is up.
 *
 * Every Log In and Log Out entry is written here, by the server. The browser
 * only asks; it never writes an entry of its own.
 */
class SessionLog
{
    public const MODULE = 'Authentication';

    public const SIGNED_OUT = 'Signed Out';

    public const TIMED_OUT = 'Session Time Out';

    public const REPLACED = 'Session Terminated: signed in from another device';

    /** @var callable(string $accountId, array $profile, array $entry): void */
    private $writeAudit;

    /**
     * @param callable(string, array<string, mixed>, array<string, mixed>): void $writeAudit
     */
    public function __construct(private FirebaseAdmin $database, private int $lifetimeSeconds, callable $writeAudit)
    {
        $this->writeAudit = $writeAudit;
    }

    /**
     * A sign-in has succeeded: start a session and record Log In.
     *
     * An older session still open is ended first, as replaced or as timed out,
     * whichever is true.
     *
     * @param array<string, mixed> $profile
     * @param string $ipAddress where the sign-in came from, kept so the Log Out
     *                          names the same device even when noticed elsewhere
     *
     * @return array{id: string, expiresAt: int}
     */
    public function start(string $accountId, array $profile, string $method, string $ipAddress, int $now): array
    {
        $this->closeOlder($accountId, $profile, $now);

        $session = [
            'id' => bin2hex(random_bytes(16)),
            'startedAt' => $now,
            'expiresAt' => $now + $this->lifetimeSeconds * 1000,
            'method' => $method,
            'ipAddress' => $ipAddress,
        ];

        $this->database->write('sessions/' . $accountId, $session);

        $this->record($accountId, $profile, $now, 'Log In', 'Logged in with ' . $method, $session['id'], [
            'method' => $method,
            'ipAddress' => $ipAddress,
        ]);

        return ['id' => $session['id'], 'expiresAt' => $session['expiresAt']];
    }

    /**
     * Is this session still the account's live one?
     *
     * @param array<string, mixed> $profile
     *
     * @return array{status: string, reason?: string} active, or ended with the reason
     */
    public function check(string $accountId, array $profile, string $sessionId, int $now): array
    {
        $session = $this->database->read('sessions/' . $accountId);

        if (! is_array($session) || $sessionId === '') {
            return ['status' => 'ended', 'reason' => self::SIGNED_OUT];
        }

        if (($session['id'] ?? '') !== $sessionId) {
            return ['status' => 'ended', 'reason' => self::REPLACED];
        }

        if (isset($session['endedAt'])) {
            return ['status' => 'ended', 'reason' => (string) ($session['endReason'] ?? self::SIGNED_OUT)];
        }

        if ($now >= (int) $session['expiresAt']) {
            $this->finish($accountId, $profile, $session, self::TIMED_OUT, (int) $session['expiresAt']);

            return ['status' => 'ended', 'reason' => self::TIMED_OUT];
        }

        return ['status' => 'active', 'expiresAt' => (int) $session['expiresAt']];
    }

    /**
     * The person pressed Log out: record Log Out, Signed Out.
     *
     * A session that already ended (timed out, or replaced) is not ended twice.
     *
     * @param array<string, mixed> $profile
     */
    public function signOut(string $accountId, array $profile, string $sessionId, int $now): void
    {
        $result = $this->check($accountId, $profile, $sessionId, $now);

        if ($result['status'] === 'active') {
            $session = $this->database->read('sessions/' . $accountId);
            $this->finish($accountId, $profile, $session, self::SIGNED_OUT, $now);
        }
    }

    /**
     * Record every session whose time ran out without anyone noticing, such
     * as a tab that was closed. Each is dated at the moment it expired.
     *
     * @param array<string, mixed> $sessions the sessions branch
     * @param array<string, mixed> $users the users branch, for the names on the entries
     *
     * @return int how many were closed
     */
    public function closeExpired(array $sessions, array $users, int $now): int
    {
        $closed = 0;

        foreach ($sessions as $accountId => $session) {
            if (is_array($session) && ! isset($session['endedAt']) && $now >= (int) ($session['expiresAt'] ?? 0)) {
                $profile = is_array($users[$accountId] ?? null) ? $users[$accountId] : [];
                $this->finish((string) $accountId, $profile, $session, self::TIMED_OUT, (int) $session['expiresAt']);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * End the account's previous session before a new one starts.
     *
     * @param array<string, mixed> $profile
     */
    private function closeOlder(string $accountId, array $profile, int $now): void
    {
        $older = $this->database->read('sessions/' . $accountId);

        if (! is_array($older) || isset($older['endedAt'])) {
            return;
        }

        $expiresAt = (int) ($older['expiresAt'] ?? 0);

        if ($now >= $expiresAt) {
            $this->finish($accountId, $profile, $older, self::TIMED_OUT, $expiresAt);
        } else {
            $this->finish($accountId, $profile, $older, self::REPLACED, $now);
        }
    }

    /**
     * Mark a session ended and record Log Out with the reason.
     *
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $session
     */
    private function finish(string $accountId, array $profile, array $session, string $reason, int $at): void
    {
        $this->database->write('sessions/' . $accountId, $session + ['endedAt' => $at, 'endReason' => $reason]);

        $this->record($accountId, $profile, $at, 'Log Out', $reason, (string) ($session['id'] ?? ''), [
            'reason' => $reason,
            'ipAddress' => (string) ($session['ipAddress'] ?? 'unknown'),
        ]);
    }

    /**
     * One audit entry about a session.
     *
     * @param array<string, mixed> $profile
     * @param array<string, string> $extra
     */
    private function record(
        string $accountId,
        array $profile,
        int $at,
        string $action,
        string $activity,
        string $sessionId,
        array $extra
    ): void {
        ($this->writeAudit)($accountId, $profile, [
            'at' => $at,
            'module' => self::MODULE,
            'action' => $action,
            'activity' => $activity,
            'sessionId' => $sessionId,
        ] + $extra);
    }
}
