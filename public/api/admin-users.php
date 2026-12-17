<?php

/**
 * Account management for the admin user page.
 *
 * Creating a login, changing someone's password and blocking sign-in all need
 * admin rights that a browser cannot hold, so they happen here.
 *
 *   GET  /api/admin-users.php          the user list
 *        Authorization: Bearer <Firebase ID token>
 *   POST /api/admin-users.php          { idToken, action, ... }
 *        action: create | update | setPassword | delete
 *
 * The super admin (superAdmin: true on the profile) cannot be changed here at
 * all, by anybody, themselves included: not the role, status, section, name,
 * email or password, and the account cannot be deleted. It is set and changed
 * only directly in Firebase, so no administrator can lock everybody else out.
 */

require_once __DIR__ . '/bootstrap.php';

/**
 * Firebase will accept six characters. This system moves public money and has
 * no password reset, so an account's password is set once by an administrator
 * and then lives a long time. Twelve is the floor here.
 */
const MINIMUM_PASSWORD = 12;

try {
    $admin = new FirebaseAdmin(config()['firebase']);
} catch (RuntimeException $exception) {
    cannotContinue($exception);
}

/**
 * The user list.
 *
 * Reading it here rather than in the browser means the users branch need not
 * be readable at all: the only account anybody can read is their own, which is
 * what the sign-in needs to work out their role.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $caller = requireAdminReading($admin);
    $users = [];

    foreach ($caller['values']['users'] ?? [] as $uid => $profile) {
        if (is_array($profile)) {
            $users[] = ['id' => (string) $uid, 'uid' => (string) $uid] + $profile;
        }
    }

    usort($users, static fn (array $one, array $two): int => strcasecmp(
        (string) ($one['name'] ?? ''),
        (string) ($two['name'] ?? '')
    ));

    respond(['users' => $users]);
}

requireMethod('POST');

$body = jsonBody();
$caller = requireAdmin($admin, $body);
$callerId = $caller['id'];
$action = (string) ($body['action'] ?? '');
$accountId = (string) ($body['uid'] ?? '');

/**
 * Collect the profile fields sent by the admin page.
 *
 * @param array<string, mixed> $body
 *
 * @return array<string, mixed>
 */
function profileFrom(array $body): array
{
    $profile = [
        'name' => trim((string) ($body['name'] ?? '')),
        'email' => trim((string) ($body['email'] ?? '')),
        'role' => (string) ($body['role'] ?? ''),
        'status' => (string) ($body['status'] ?? 'Active'),
    ];

    $section = trim((string) ($body['section'] ?? ''));

    // Only an RDV Focal belongs to a section, so the field is left out for the
    // other roles rather than stored empty.
    if ($section !== '') {
        $profile['section'] = $section;
    }

    return $profile;
}

/**
 * Stop when a profile is missing something or holds an unknown value.
 *
 * @param array<string, mixed> $profile
 */
function requireValidProfile(array $profile): void
{
    $validSections = ['CIS', 'DRMD'];
    $validRoles = ['ADMIN', 'MANCOM', 'RDV Focal'];
    $validStatuses = ['Active', 'Inactive'];

    if ($profile['name'] === '' || $profile['email'] === '') {
        respond(['message' => 'Name and email are required.'], 422);
    }

    if (! in_array($profile['role'], $validRoles, true)
        || ! in_array($profile['status'], $validStatuses, true)) {
        respond(['message' => 'That role or status is not valid.'], 422);
    }

    if (isset($profile['section']) && ! in_array($profile['section'], $validSections, true)) {
        respond(['message' => 'That section is not valid.'], 422);
    }

    if ($profile['role'] === 'RDV Focal' && ! isset($profile['section'])) {
        respond(['message' => 'An RDV Focal needs an assigned section.'], 422);
    }
}

// The super admin is left exactly as it is, whoever is asking.
if (in_array($action, ['update', 'setPassword', 'delete'], true) && $accountId !== '') {
    $target = $admin->read('users/' . $accountId);

    if (is_array($target) && ($target['superAdmin'] ?? false) === true) {
        respond(['message' => 'This is the super admin account. It cannot be changed here.'], 403);
    }
}

try {
    switch ($action) {
        case 'create':
            $profile = profileFrom($body);
            requireValidProfile($profile);
            $password = (string) ($body['password'] ?? '');

            if (strlen($password) < MINIMUM_PASSWORD) {
                respond(['message' => 'The password must be at least ' . MINIMUM_PASSWORD . ' characters.'], 422);
            }

            $newId = $admin->createAccount($profile['email'], $password, $profile['name']);
            $profile['createdAt'] = (int) (microtime(true) * 1000);
            $admin->write('users/' . $newId, $profile);

            if ($profile['status'] === 'Inactive') {
                $admin->setDisabled($newId, true);
            }

            recordAudit($admin, $callerId, $caller['profile'], [
                'module' => 'User Management',
                'action' => 'Add User',
                'activity' => 'Created the account for ' . $profile['email'],
            ]);

            respond(['uid' => $newId, 'user' => $profile], 201);

            // no break

        case 'update':
            if ($accountId === '') {
                respond(['message' => 'Which account should change?'], 422);
            }

            $existing = $admin->read('users/' . $accountId);

            if (! is_array($existing)) {
                respond(['message' => 'That account no longer exists.'], 404);
            }

            $profile = profileFrom($body + ['email' => $existing['email'] ?? '']);
            requireValidProfile($profile);

            if ($accountId === $callerId && ($profile['role'] !== 'ADMIN' || $profile['status'] !== 'Active')) {
                respond(['message' => 'You cannot remove your own administrator access.'], 409);
            }

            $profile['createdAt'] = $existing['createdAt'] ?? (int) (microtime(true) * 1000);
            $profile['updatedAt'] = (int) (microtime(true) * 1000);
            $admin->write('users/' . $accountId, $profile);
            $admin->setDisabled($accountId, $profile['status'] === 'Inactive');

            // Only an RDV Focal has a section; the other roles leave it out.
            $details = array_filter([$profile['section'] ?? '', $profile['role'], $profile['status']]);

            recordAudit($admin, $callerId, $caller['profile'], [
                'module' => 'User Management',
                'action' => 'Edit User',
                'activity' => 'Updated ' . $profile['name'] . ' (' . implode(', ', $details) . ')',
            ]);

            respond(['uid' => $accountId, 'user' => $profile]);

            // no break

        case 'setPassword':
            if ($accountId === '') {
                respond(['message' => 'Which account should change?'], 422);
            }

            $password = (string) ($body['password'] ?? '');

            if (strlen($password) < MINIMUM_PASSWORD) {
                respond(['message' => 'The password must be at least ' . MINIMUM_PASSWORD . ' characters.'], 422);
            }

            $admin->setPassword($accountId, $password);
            recordAudit($admin, $callerId, $caller['profile'], [
                'module' => 'User Management',
                'action' => 'Reset Password',
                'activity' => 'Set a new password for account ' . $accountId,
            ]);

            respond(['uid' => $accountId]);

            // no break

        case 'delete':
            if ($accountId === '') {
                respond(['message' => 'Which account should be removed?'], 422);
            }

            if ($accountId === $callerId) {
                respond(['message' => 'You cannot delete your own account.'], 409);
            }

            $removed = $admin->read('users/' . $accountId);
            $admin->deleteAccount($accountId);
            $admin->remove('users/' . $accountId);
            recordAudit($admin, $callerId, $caller['profile'], [
                'module' => 'User Management',
                'action' => 'Delete User',
                'activity' => 'Removed the account for '
                    . (is_array($removed) ? ($removed['email'] ?? $accountId) : $accountId),
            ]);

            respond(['uid' => $accountId]);

            // no break

        default:
            respond(['message' => 'Unknown action.'], 400);
    }
} catch (RuntimeException $exception) {
    respond(['message' => $exception->getMessage()], 422);
}
