<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must run in CLI.\n");
    exit(1);
}

require_once __DIR__ . '/../app/bootstrap.php';

$username = $argv[1] ?? '';
$displayName = $argv[2] ?? '';
$password = $argv[3] ?? '';

if ($username === '' || $displayName === '' || $password === '') {
    fwrite(STDERR, "Usage: php deploy/seed-admin.php <username> <display_name> <password>\n");
    exit(1);
}

$pdo = fdx_db();
$stmt = $pdo->prepare("
    INSERT INTO fdx_staff_users (username, display_name, password_hash, role, status)
    VALUES (:username, :display_name, :password_hash, 'admin', 'active')
    ON DUPLICATE KEY UPDATE
        display_name = VALUES(display_name),
        password_hash = VALUES(password_hash),
        role = 'admin',
        status = 'active'
");
$stmt->execute([
    ':username' => $username,
    ':display_name' => $displayName,
    ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
]);

echo "Admin user is ready: {$username}\n";

