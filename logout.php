<?php
/**
 * NEXERA AFRICA - Logout
 * ------------------------------------------------------------------
 * Full session destruction: data array cleared, session cookie removed
 * (correct attributes), then session_destroy(). Prevents reuse of the old
 * session id after logout (logout -> login fixation chain).
 */
require_once __DIR__ . '/config/bootstrap.php';

// Remove all session data.
$_SESSION = [];

// Delete the session cookie (matching the central cookie parameters).
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $p['path'],
        'domain'   => $p['domain'],
        'secure'   => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => $p['samesite'],
    ]);
}

session_destroy();

header('Location: index.php');
exit;
