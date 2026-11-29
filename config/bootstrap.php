<?php
/**
 * NEXERA AFRICA - Application Bootstrap (convenience entry point)
 * ------------------------------------------------------------------
 * Include this single file at the very top of any page or endpoint:
 *
 *     require_once __DIR__ . '/config/bootstrap.php';
 *
 * It guarantees the canonical order:
 *     env -> session (cookie config + start) -> SQLite PDO -> functions
 *
 * NEVER call session_start() in page code. NEVER include functions.php or
 * db.php in an order that deviates from the above.
 */

if (defined('NEXERA_BOOTSTRAP_LOADED')) {
    return;
}

// 1) Environment
require_once __DIR__ . '/env.php';

// 2) Session (starts the session with the central cookie configuration)
require_once __DIR__ . '/session.php';

// 3) Database (canonical SQLite PDO connection in $db)
require_once __DIR__ . '/db.php';

// 4) Application functions (CSRF, sanitization, auth guards, logging)
require_once dirname(__DIR__) . '/includes/functions.php';

define('NEXERA_BOOTSTRAP_LOADED', true);
