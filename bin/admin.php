<?php

declare(strict_types=1);

/*
 * Admin role management — the ONLY way to make someone an admin (never through the website):
 *   php bin/admin.php grant  <email> "<reason>"
 *   php bin/admin.php revoke <email> "<reason>"
 *   php bin/admin.php list
 * Admins should have a verified email and a strong, unique password. Every change is recorded in the audit log.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = require dirname(__DIR__) . '/bootstrap.php';
$pdo = App\Database::get($config);
$audit = new App\Admin\AuditLog($pdo);
[, $command, $email, $reason] = $argv + [null, null, null, null];
$operator = 'operator:' . (getenv('USER') ?: 'cli');

if ($command === 'list') {
    foreach ($pdo->query("SELECT id, email, email_verified_at FROM users WHERE role = 'admin' ORDER BY id") as $row) {
        printf("#%d %s%s\n", $row['id'], $row['email'], $row['email_verified_at'] ? '' : '  (email NOT verified)');
    }
    exit(0);
}
if (!in_array($command, ['grant', 'revoke'], true) || !$email || trim((string) $reason) === '') {
    fwrite(STDERR, "Usage: php bin/admin.php grant|revoke <email> \"<reason>\" | list\n");
    exit(1);
}
$stmt = $pdo->prepare('SELECT id, role, email_verified_at FROM users WHERE email = ?');
$stmt->execute([$email]);
$user = $stmt->fetch();
if (!$user) {
    fwrite(STDERR, "No user with email {$email}\n");
    exit(1);
}
if ($command === 'grant' && $user['email_verified_at'] === null) {
    fwrite(STDERR, "{$email} has not verified their email yet. Admins must have a verified email.\n");
    exit(1);
}
$role = $command === 'grant' ? 'admin' : 'user';
// Changing role also signs the user out everywhere, so a revoked admin loses access immediately.
$pdo->prepare('UPDATE users SET role = ?, session_version = session_version + 1 WHERE id = ?')->execute([$role, $user['id']]);
$audit->record(null, $operator, 'user.role_' . $command, 'user', (int) $user['id'], (string) $reason, ['role' => $user['role']], ['role' => $role]);
echo ucfirst($command) . "ed admin role for {$email}.\n";
