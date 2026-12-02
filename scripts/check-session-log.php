<?php

/**
 * Runs every sign-in and sign-out case through src/SessionLog.php against a
 * made-up database held in memory. It never touches Firebase.
 *
 * Run it from the project root:  php scripts/check-session-log.php
 */

require_once __DIR__ . '/../src/SessionLog.php';

/**
 * Stands in for Firebase: reads and writes go to an array.
 */
class MemoryDatabase extends FirebaseAdmin
{
    /** @var array<string, mixed> */
    public array $data = [];

    public function __construct()
    {
    }

    public function read(string $path): mixed
    {
        return $this->data[$path] ?? null;
    }

    public function write(string $path, array $value): void
    {
        $this->data[$path] = $value;
    }
}

$hour = 3600;
$profile = ['name' => 'Test Person', 'email' => 'test@example.com', 'role' => 'ADMIN'];
$failures = 0;

/**
 * A fresh session log over an empty database, and the entries it writes.
 *
 * @return array{0: SessionLog, 1: MemoryDatabase, 2: ArrayObject}
 */
function fresh(int $lifetime): array
{
    $database = new MemoryDatabase();
    $entries = new ArrayObject();
    $log = new SessionLog($database, $lifetime, static function (string $id, array $who, array $entry) use ($entries) {
        $entries[] = $entry;
    });

    return [$log, $database, $entries];
}

function expect(string $name, bool $passed, string $detail = ''): void
{
    global $failures;

    $failures += $passed ? 0 : 1;
    printf("%s  %-58s %s\n", $passed ? 'ok  ' : 'FAIL', $name, $detail);
}

/**
 * The entries written, as "Action: activity @ time".
 */
function said(ArrayObject $entries): string
{
    return implode(' | ', array_map(
        static fn (array $e): string => $e['action'] . ': ' . $e['activity'] . ' @' . $e['at'],
        $entries->getArrayCopy()
    ));
}

// 1. Signing in records Log In with the method and a session id.
[$log, $db, $entries] = fresh(8 * $hour);
$a = $log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 1000);
expect(
    'sign-in records Log In with method and session id',
    count($entries) === 1 && $entries[0]['action'] === 'Log In' && $entries[0]['method'] === 'password and OTP'
        && $entries[0]['sessionId'] === $a['id'] && $entries[0]['module'] === 'Authentication',
    said($entries)
);
expect('the session lasts 8 hours', $a['expiresAt'] === 1000 + 8 * $hour * 1000);
expect('a fresh session is active', $log->check('u1', $profile, $a['id'], 2000)['status'] === 'active');

// 2. Signing out records Log Out, Signed Out, once.
$log->signOut('u1', $profile, $a['id'], 5000);
expect('sign-out records Log Out: Signed Out', $entries[1]['action'] === 'Log Out' && $entries[1]['reason'] === 'Signed Out' && $entries[1]['at'] === 5000, said($entries));
expect('after sign-out the session is ended', $log->check('u1', $profile, $a['id'], 6000) === ['status' => 'ended', 'reason' => 'Signed Out']);
$log->signOut('u1', $profile, $a['id'], 7000);
expect('signing out twice records it once', count($entries) === 2);

// 3. A sign-in elsewhere ends the older session.
[$log, $db, $entries] = fresh(8 * $hour);
$first = $log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 1000);
$second = $log->start('u1', $profile, 'password (remembered device)', '10.0.0.u1', 9000);
expect(
    'a second sign-in records the first as terminated',
    said($entries) === 'Log In: Logged in with password and OTP @1000 | Log Out: Session Terminated: signed in from another device @9000 | Log In: Logged in with password (remembered device) @9000',
    said($entries)
);
expect('the first session learns it was replaced', $log->check('u1', $profile, $first['id'], 9500)['reason'] === SessionLog::REPLACED);
expect('the second session is active', $log->check('u1', $profile, $second['id'], 9500)['status'] === 'active');

// 4. A session past its time is recorded as a timeout, dated when it expired.
[$log, $db, $entries] = fresh(60);
$s = $log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 1000);
$late = $log->check('u1', $profile, $s['id'], 500000);
expect('an expired session is reported ended', $late === ['status' => 'ended', 'reason' => 'Session Time Out']);
expect('the timeout is dated at expiry, not when noticed', $entries[1]['at'] === 61000 && $entries[1]['reason'] === 'Session Time Out', said($entries));
$log->check('u1', $profile, $s['id'], 600000);
$log->signOut('u1', $profile, $s['id'], 600000);
expect('a timeout is recorded once, and not then as a sign-out', count($entries) === 2, said($entries));

// 5. A closed tab: nobody checks, the Audit Log page closes it.
[$log, $db, $entries] = fresh(60);
$log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 1000);
$log->start('u2', $profile, 'password and OTP', '10.0.0.u2', 1000000);
$sessions = ['u1' => $db->data['sessions/u1'], 'u2' => $db->data['sessions/u2']];
$closed = $log->closeExpired($sessions, ['u1' => $profile, 'u2' => $profile], 1030000);
expect('only the expired session is closed', $closed === 1 && $entries[2]['at'] === 61000, said($entries));
expect('its Log Out names the device the session was on', $entries[2]['ipAddress'] === '10.0.0.u1');
$again = $log->closeExpired(['u1' => $db->data['sessions/u1']], ['u1' => $profile], 2000000);
expect('closing again adds nothing', $again === 0);

// 6. Signing in after a session quietly expired records a timeout, not a replacement.
[$log, $db, $entries] = fresh(60);
$log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 1000);
$log->start('u1', $profile, 'password and OTP', '10.0.0.u1', 900000);
expect('an old expired session is recorded as Session Time Out', $entries[1]['reason'] === 'Session Time Out' && $entries[1]['at'] === 61000, said($entries));

// 7. Nonsense in, nothing out.
[$log, $db, $entries] = fresh(60);
expect('no session id is not a live session', $log->check('u1', $profile, '', 1)['status'] === 'ended');
expect('a made-up session id is not a live session', $log->check('u1', $profile, 'guess', 1)['status'] === 'ended' && count($entries) === 0);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures checks failed.\n";
exit($failures === 0 ? 0 : 1);
