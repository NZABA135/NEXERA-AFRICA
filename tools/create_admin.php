<?php
/**
 * NEXERA AFRICA - Admin Account Bootstrap (CLI ONLY)
 * ------------------------------------------------------------------
 * Creates or promotes an administrator account from the command line.
 * This is the ONLY supported way to create the first admin (public
 * self-registration as admin was a critical authorization hole and has
 * been removed; the register.php admin option requires ADMIN_REG_KEY).
 *
 * Usage:
 *   php tools/create_admin.php <username> <email> [password]
 *
 *   - If the user does not exist, it is created with the admin role.
 *   - If the user exists, the account is promoted to admin
 *     (password is updated only when provided).
 *
 * This file lives outside the web-accessible flow; additionally the
 * root .htaccess denies direct access to the tools/ directory.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__);
require_once $root . '/config/bootstrap.php';

$username = $argv[1] ?? '';
$email    = $argv[2] ?? '';
$password = $argv[3] ?? '';

if ($username === '' || $email === '') {
    fwrite(STDERR, "Usage: php tools/create_admin.php <username> <email> [password]\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email address.\n");
    exit(1);
}
if ($password !== '' && strlen($password) < 8) {
    fwrite(STDERR, "Password must be at least 8 characters.\n");
    exit(1);
}
if ($password === '') {
    $password = bin2hex(random_bytes(12)); // generated once, shown below
}

$hashed = password_hash($password, PASSWORD_BCRYPT);

$stmt = $db->prepare("SELECT id, role FROM users WHERE username = ? OR email = ? LIMIT 1");
$stmt->execute([$username, $email]);
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

try {
    if ($existing) {
        if ($existing['role'] === 'admin') {
            echo "User '{$username}' is already an administrator (id {$existing['id']}).\n";
            if ($argv[3] ?? '') {
                $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hashed, $existing['id']]);
                echo "Password updated.\n";
            }
            exit(0);
        }
        $db->prepare("UPDATE users SET role = 'admin', blocked = 0 WHERE id = ?")
           ->execute([$existing['id']]);
        echo "User '{$username}' (id {$existing['id']}) promoted to administrator.\n";
    } else {
        $db->prepare("INSERT INTO users (username, email, password, role, verified) VALUES (?, ?, ?, 'admin', 1)")
           ->execute([$username, $email, $hashed]);
        echo "Administrator '{$username}' created (id " . $db->lastInsertId() . ").\n";
    }
    if (!($argv[3] ?? '')) {
        echo "Generated password: {$password}\n(Store it safely; it is not shown again.)\n";
    }
    security_log('admin_bootstrapped', ['username' => $username]);
} catch (Throwable $e) {
    fwrite(STDERR, "Database error (details in logs/php_errors.log).\n");
    error_log('[NEXERA] create_admin failed: ' . $e->getMessage());
    exit(1);
}
