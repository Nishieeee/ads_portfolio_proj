<?php
/**
 * Set the CMS admin password (bcrypt) and revoke any existing Bearer tokens.
 *
 * Usage (cmd / PowerShell):
 *   set DB_HOST=... && set DB_PORT=... && set DB_NAME=defaultdb && set DB_USER=avnadmin && set DB_PASS=... && set DB_SSL_CA=ca.pem
 *   C:\xampp\php\php.exe scripts\set_admin_password.php "YourNewStrongPassword!"
 *
 * Optional second argument: username (default: admin).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$newPassword = $argv[1] ?? '';
$username = $argv[2] ?? 'admin';

if (strlen($newPassword) < 8) {
    fwrite(STDERR, "Usage: php scripts/set_admin_password.php \"<new password, 8+ chars>\" [username]\n");
    exit(1);
}

require_once __DIR__ . '/../Config/database.php';

try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Throwable $e) {
    fwrite(STDERR, "Connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$hash = password_hash($newPassword, PASSWORD_BCRYPT);

$stmt = $pdo->prepare(
    'UPDATE admin_users SET password_hash = ?, auth_token = NULL, token_expires_at = NULL WHERE username = ?'
);
$stmt->execute([$hash, $username]);

if ($stmt->rowCount() < 1) {
    fwrite(STDERR, "User '$username' not found (or password unchanged). Check that the schema was imported.\n");
    exit(1);
}

echo "Password updated for '$username' and existing tokens revoked.\n";
echo "Deploy/restart the web service to clear active admin sessions.\n";
