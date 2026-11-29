<?php
/**
 * NEXERA AFRICA - Common Functions (Security Edition)
 * ------------------------------------------------------------------
 * CSRF architecture (ONE centralized implementation):
 *   - Token: 32 random bytes (64 hex chars), CSPRNG.
 *   - Stored server-side in the session only.
 *   - Validated with hash_equals() (constant-time).
 *   - Lifetime-limited (CSRF_TOKEN_LIFETIME, default 30 min).
 *   - Stable between form render and POST (rotated only at generation
 *     time when expired, never mid-request).
 *   - Works for classic form POSTs (hidden input `csrf_token`) and for
 *     AJAX/JSON requests (`X-CSRF-Token` request header).
 *   - v2.7: failures are classified to their true root cause
 *     (session_unavailable / no_cookie / session_lost / missing /
 *     mismatch / expired) so a normal Pi Browser form submission is never
 *     misreported as "session expired" - see csrf_failure_user_message().
 *   - v2.8: the session cookie is now persistent (survives Pi Browser/Android
 *     backgrounding while a form is being filled) and every form page is sent
 *     no-store, so the two transport-level no_cookie causes (backgrounded
 *     app, cached page with no Set-Cookie) are fixed in the architecture.
 *     A no_cookie failure after v2.8 means cookies are genuinely blocked
 *     for this site in the browser settings - the message says exactly that.
 *
 * Other hardening:
 *   - require_login/require_admin/require_vendor re-verify the role in the
 *     database (a tampered $_SESSION role gains nothing).
 *   - security_log() / payment_log() write structured events without ever
 *     logging secrets (keys, passwords, cookies, tokens).
 *   - Safe image uploads: real MIME sniffing via finfo, random filenames,
 *     extension derived from the sniffed MIME type only.
 *   - Pi amount comparison uses scaled integers (7 decimals) to avoid
 *     floating-point pitfalls.
 */

require_once __DIR__ . '/../config/db.php';

// ---------------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------------

if (!defined('CSRF_TOKEN_LIFETIME')) {
    define('CSRF_TOKEN_LIFETIME', 1800); // 30 minutes
}

/**
 * Get (or lazily create) the session CSRF token. Rotation happens only when
 * the token has exceeded its lifetime - never between render and validation.
 */
function generate_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !isset($_SESSION['csrf_token_time'])) {
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    } elseif ((time() - $_SESSION['csrf_token_time']) > CSRF_TOKEN_LIFETIME) {
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }
    return $_SESSION['csrf_token'];
}

/**
 * Alias for use in JavaScript contexts.
 */
function csrf_token(): string
{
    return generate_csrf_token();
}

/**
 * Validate a CSRF token (form field or header). Constant-time comparison.
 * An expired token is rejected and the session token is rotated so the
 * next rendered form receives a fresh one.
 *
 * v2.7 - ROOT-CAUSE CLASSIFICATION (the "session expired" lie ends here):
 * Failures are classified to their TRUE cause and recorded for the page to
 * show the honest message (see csrf_failure_user_message). The security
 * checks themselves are NOT weakened in any way:
 *   session_unavailable - the server-side session layer could not start
 *                         (storage/config problem; nothing about the user).
 *   no_cookie           - the browser did not return the session cookie
 *                         (cookies blocked for this site in the browser,
 *                         Secure cookie over HTTP, or a form left open from
 *                         an earlier browser session).
 *   session_lost        - cookie WAS returned but the server has no token for
 *                         it (session store lost data / strict-mode reject).
 *   missing / mismatch / expired - classic CSRF rejection semantics.
 */
function validate_csrf_token($token): bool
{
    // 0) The session layer itself is down (server-side). Nothing about this
    //    request can be verified - report the TRUE server problem, not
    //    "session expired".
    if (defined('NEXERA_SESSION_UNAVAILABLE') || session_status() !== PHP_SESSION_ACTIVE) {
        return nexera_csrf_fail('session_unavailable');
    }

    // 1) No token in the request at all (tampered form / bot).
    if (!is_string($token) || $token === '') {
        return nexera_csrf_fail('missing');
    }

    // 2) The session has no token: distinguish a browser-cookie problem from
    //    a server-side session-store problem (v2.7).
    if (!isset($_SESSION['csrf_token'])) {
        if (!nexera_session_cookie_sent()) {
            return nexera_csrf_fail('no_cookie');
        }
        return nexera_csrf_fail('session_lost');
    }

    // 3) THE security comparison - constant-time, unchanged.
    if (!hash_equals($_SESSION['csrf_token'], (string) $token)) {
        return nexera_csrf_fail('mismatch');
    }

    // 4) Token age (honest expiry: only the real >30min case says "expired").
    if ((time() - (int) ($_SESSION['csrf_token_time'] ?? 0)) > CSRF_TOKEN_LIFETIME) {
        // Rotate so the next form render issues a fresh token.
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
        return nexera_csrf_fail('expired');
    }
    return true;
}

/**
 * Record a classified CSRF failure (reason + diagnostic context, no secrets)
 * and return false so callers keep their "if (!validate...)" shape.
 */
function nexera_csrf_fail(string $reason): bool
{
    $GLOBALS['nexera_csrf_last_failure'] = $reason;
    $ctx = ['reason' => $reason];
    // Diagnostic context (booleans only - never session IDs or tokens).
    if (function_exists('nexera_session_diag')) {
        $d = nexera_session_diag();
        $ctx['session_active'] = $d['active'];
        $ctx['cookie_sent']    = $d['cookie_sent'];
        $ctx['https']          = $d['https'];
        $ctx['cookie_secure']  = $d['cookie_secure'];
    }
    security_log('csrf_rejected', $ctx);
    return false;
}

/** Reason of the most recent validate_csrf_token() failure (or null). */
function csrf_last_failure_reason(): ?string
{
    return $GLOBALS['nexera_csrf_last_failure'] ?? null;
}

/** HTTP status that honestly matches each CSRF failure class. */
function csrf_failure_http_status(?string $reason = null): int
{
    $reason = $reason ?? csrf_last_failure_reason();
    return ($reason === 'session_unavailable') ? 503 : 403;
}

/**
 * Honest, actionable user message per CSRF failure class (English only by
 * design: these are server/browser configuration diagnostics that must read
 * identically for every language and be quotable to the administrator).
 */
function csrf_failure_user_message(?string $reason = null): string
{
    $reason = $reason ?? csrf_last_failure_reason() ?? 'missing';
    switch ($reason) {
        case 'session_unavailable':
            return 'The server\'s session storage is not available right now, so the form could not be verified '
                . 'and nothing was submitted. This is a server configuration problem, not an error on your side. '
                . 'The administrator should run db_check.php (Sessions section) and make the PHP session directory '
                . 'writable. Please try again after that is fixed.';
        case 'no_cookie':
            return 'The form could not be verified because your browser did not send back the session cookie, '
                . 'so nothing was submitted. The cookie is now stored persistently by this site, so this points '
                . 'to cookies being blocked for nexeraafrica.com in your browser settings (or a Private/Incognito '
                . 'restriction). Please allow cookies for this site, reload the page and submit the form once more. '
                . 'If it still fails, the administrator should open db_check.php (Sessions section) and read the '
                . 'cookie policy and round-trip probe there.';
        case 'session_lost':
            return 'The form could not be verified because your session could not be restored on the server. '
                . 'Please reload this page and try again. If this keeps happening, the administrator should run '
                . 'db_check.php and check the PHP session directory.';
        case 'expired':
            return 'This form had been open for more than ' . (int) (CSRF_TOKEN_LIFETIME / 60)
                . ' minutes and expired for security reasons. Please reload the page and fill it in again.';
        case 'missing':
        case 'mismatch':
        default:
            return 'Your session expired or the form could not be verified. Please reload the page and try again.';
    }
}

/**
 * Styled error block (the app\'s standard red box) carrying the honest
 * message for a classified CSRF failure. Pages echo this directly.
 */
function nexera_csrf_error_block(?string $reason = null): string
{
    $msg = htmlspecialchars(csrf_failure_user_message($reason), ENT_QUOTES, 'UTF-8');
    return "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; "
        . "text-align:center;'>{$msg}</div>";
}

/**
 * CSRF gate for classic form POST pages.
 * Usage:
 *   if ($_SERVER['REQUEST_METHOD'] === 'POST') {
 *       if (!csrf_require_post()) { /* error shown, stop processing *\/ }
 *       ... handle the form ...
 *   }
 */
function csrf_require_post(string $field = 'csrf_token'): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return false;
    }
    $token = $_POST[$field] ?? '';
    if (!is_string($token) || $token === '') {
        security_log('csrf_rejected', ['reason' => 'missing', 'form_field' => $field]);
        return false;
    }
    return validate_csrf_token($token);
}

/**
 * CSRF + JSON gate for AJAX/fetch endpoints.
 * Accepts the token from the X-CSRF-Token header (preferred) or, for
 * form-encoded posts, the csrf_token field.
 */
function csrf_validate_request(): bool
{
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (is_string($header) && $header !== '') {
        return validate_csrf_token($header);
    }
    $posted = $_POST['csrf_token'] ?? '';
    if (is_string($posted) && $posted !== '') {
        return validate_csrf_token($posted);
    }
    security_log('csrf_rejected', ['reason' => 'no_token_in_request']);
    return false;
}

/**
 * Emit a <meta> tag carrying the CSRF token for JavaScript fetch() calls.
 * Pages that make AJAX calls include this once in <head>.
 */
function csrf_meta_tag(): string
{
    return '<meta name="csrf-token" content="' . htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

// ---------------------------------------------------------------------------
// Logging (never logs secrets)
// ---------------------------------------------------------------------------

/** Keys that must never reach a log line. */
function nexera_redact_context(array $ctx): array
{
    $forbidden = ['password', 'confirm_password', 'old_password', 'csrf_token',
                  'csrf', 'token', 'access_token', 'accesstoken', 'access',
                  'api_key', 'pi_api_key', 'key', 'authorization', 'cookie',
                  'session', 'session_id', 'phpauth'];
    $out = [];
    foreach ($ctx as $k => $v) {
        if (in_array(strtolower((string) $k), $forbidden, true)) {
            $out[$k] = '[REDACTED]';
        } elseif (is_array($v)) {
            $out[$k] = nexera_redact_context($v);
        } else {
            $out[$k] = is_scalar($v) || $v === null ? $v : gettype($v);
        }
    }
    return $out;
}

function nexera_write_log(string $channel, string $level, string $event, array $ctx = []): void
{
    $dir = defined('APP_LOG_DIR') ? APP_LOG_DIR : dirname(__DIR__) . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = sprintf('[%s] [%s] [%s] %s', date('c'), $level, $event,
        $ctx ? json_encode(nexera_redact_context($ctx), JSON_UNESCAPED_SLASHES) : '');
    @file_put_contents($dir . '/' . $channel . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
}

/** Security-relevant events: failed logins, CSRF, authz, payment abuse. */
function security_log(string $event, array $ctx = []): void
{
    $ctx['uri']  = $_SERVER['REQUEST_URI'] ?? '';
    $ctx['user'] = $_SESSION['user_id'] ?? null;
    nexera_write_log('security', 'security', $event, $ctx);
}

/** Payment lifecycle events. */
function payment_log(string $event, array $ctx = []): void
{
    $ctx['user'] = $_SESSION['user_id'] ?? null;
    nexera_write_log('payments', 'payment', $event, $ctx);
}

// ---------------------------------------------------------------------------
// Input handling
// ---------------------------------------------------------------------------

/** Sanitize input for safe HTML output. Strips control characters + trims. */
function sanitize_input($input): string
{
    if ($input === null) return '';
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $input);
    if ($cleaned === null) {
        $cleaned = '';
    }
    return htmlspecialchars(trim($cleaned), ENT_QUOTES, 'UTF-8');
}

/**
 * Compare two Pi amounts safely. Pi amounts carry 7 decimal places; comparing
 * scaled integers avoids float rounding traps. Tolerance = 1e-7 Pi.
 */
function amounts_equal_pi($a, $b): bool
{
    $ia = (int) round(((float) $a) * 10000000);
    $ib = (int) round(((float) $b) * 10000000);
    return $ia === $ib;
}

// ---------------------------------------------------------------------------
// Uploads (MIME sniffed, random names, no executable extensions)
// ---------------------------------------------------------------------------

const NEXERA_UPLOAD_MAX_PER_FILE = 5242880;   // 5 MB
const NEXERA_UPLOAD_MAX_TOTAL    = 20971520;  // 20 MB

/** Allowed image MIME types -> safe extensions. */
function nexera_allowed_image_types(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];
}

/**
 * Ensure an uploads directory exists AND contains a .htaccess that forbids
 * PHP execution (defense in depth for Apache; the root .htaccess also blocks
 * uploads/*.php via mod_rewrite).
 */
function nexera_secure_upload_dir(string $dir): void
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $ht = rtrim($dir, '/') . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "# Deny script execution in uploads\n"
            . "php_flag engine off\n"
            . "<FilesMatch \"\\.(php[0-9]?|phtml|phar|cgi|pl|py|sh)$\">\n"
            . "    Require all denied\n"
            . "</FilesMatch>\n");
    }
}

/**
 * Validate and save ONE uploaded image safely.
 * $file is one entry of $_FILES structure (name/tmp_name/error/size).
 * Returns the web path ('uploads/...') or null on rejection.
 */
function save_uploaded_image(array $file, string $subdir = ''): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    if (($file['size'] ?? 0) > NEXERA_UPLOAD_MAX_PER_FILE) {
        return null;
    }
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        return null;
    }
    $allowed = nexera_allowed_image_types();
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = @$finfo->file($file['tmp_name']);
    if ($mime === false || !isset($allowed[$mime])) {
        return null; // content is not a real allowed image (extension ignored)
    }
    $base = dirname(__DIR__) . '/uploads';
    $dir  = $subdir !== '' ? $base . '/' . trim($subdir, '/') : $base;
    nexera_secure_upload_dir($dir);
    $filename = bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    $target   = rtrim($dir, '/') . '/' . $filename;
    if (!@move_uploaded_file($file['tmp_name'], $target)) {
        return null;
    }
    return 'uploads/' . ($subdir !== '' ? trim($subdir, '/') . '/' : '') . $filename;
}

/**
 * Upload multiple images for a listing (legacy helper, now with safe MIME
 * checking and random filenames).
 */
function upload_images($files, $listing_id): array
{
    global $db;
    $saved = [];
    if (!isset($files['name']) || !is_array($files['name'])) {
        return $saved;
    }
    $total = 0;
    foreach ($files['name'] as $key => $name) {
        if (($files['error'][$key] ?? null) !== UPLOAD_ERR_OK) continue;
        $total += (int) ($files['size'][$key] ?? 0);
        if ($total > NEXERA_UPLOAD_MAX_TOTAL) break;
        $one = [
            'name'     => $files['name'][$key],
            'tmp_name' => $files['tmp_name'][$key],
            'error'    => $files['error'][$key],
            'size'     => $files['size'][$key],
        ];
        $web = save_uploaded_image($one);
        if ($web !== null) {
            $stmt = $db->prepare("INSERT INTO images (listing_id, image_path) VALUES (?, ?)");
            $stmt->execute([$listing_id, $web]);
            $saved[] = $web;
        }
    }
    return $saved;
}

// ---------------------------------------------------------------------------
// Authorization helpers (role re-verified in the database)
// ---------------------------------------------------------------------------

/** Get a user's current role from the DB (not from the session). */
function get_user_role($user_id): ?string
{
    global $db;
    $stmt = $db->prepare("SELECT role FROM users WHERE id = ?");
    $stmt->execute([(int) $user_id]);
    $role = $stmt->fetchColumn();
    return $role === false ? null : (string) $role;
}

/** Redirect if not logged in. */
function require_login(): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
}

/** Redirect if not an administrator (role re-checked in the DB). */
function require_admin(): void
{
    require_login();
    if (get_user_role($_SESSION['user_id']) !== 'admin') {
        security_log('authz_admin_denied', ['page' => $_SERVER['SCRIPT_NAME'] ?? '']);
        header('Location: index.php');
        exit;
    }
}

/** Redirect if not a vendor or admin (role re-checked in the DB). */
function require_vendor(): void
{
    require_login();
    $role = get_user_role($_SESSION['user_id']);
    if ($role !== 'vendor' && $role !== 'admin') {
        security_log('authz_vendor_denied', ['page' => $_SERVER['SCRIPT_NAME'] ?? '']);
        header('Location: index.php');
        exit;
    }
}

// ---------------------------------------------------------------------------
// Catalog lookups (server-authoritative prices)
// ---------------------------------------------------------------------------

/** Fetch a product row (title/name + price_pi/price normalized). */
function get_product_by_id($product_id): ?array
{
    global $db;
    $id = (int) $product_id;
    if ($id <= 0) return null;
    try {
        $stmt = $db->prepare(
            "SELECT id,
                    COALESCE(NULLIF(title, ''), name) AS title,
                    COALESCE(price_pi, price)        AS price_pi,
                    description, category_id, vendor_id, user_id, status
               FROM products
              WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Fetch a listing row. */
function get_listing_by_id($listing_id): ?array
{
    global $db;
    $id = (int) $listing_id;
    if ($id <= 0) return null;
    try {
        $stmt = $db->prepare("SELECT * FROM listings WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Get the Pi uid linked to an app user (ownership validation). */
function get_user_pi_uid(int $user_id): ?string
{
    global $db;
    try {
        $stmt = $db->prepare("SELECT pi_uid FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$user_id]);
        $uid = $stmt->fetchColumn();
        return ($uid === false || $uid === null || $uid === '') ? null : (string) $uid;
    } catch (Throwable $e) {
        return null;
    }
}

// ---------------------------------------------------------------------------
// Misc (unchanged behavior)
// ---------------------------------------------------------------------------

function simulate_email_verification($email): void
{
    // Intentionally silent in production flows (kept for compatibility).
}

/**
 * Clean error page for failed CSRF / form-security checks. Keeps the site
 * styling, never leaks internals, and stops processing.
 */
function nexera_form_error_exit(string $message): void
{
    if (http_response_code() === 200 || http_response_code() === false) {
        http_response_code(403);
    }
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
       . '<title>Security Check Failed</title></head>'
       . '<body style="font-family:Arial,sans-serif;background:#f0f2f5;margin:0;">'
       . '<div style="max-width:480px;margin:80px auto;background:#fff;border-radius:12px;'
       . 'box-shadow:0 4px 15px rgba(0,0,0,0.1);padding:32px;text-align:center;">'
       . '<h2 style="color:#b91c1c;margin:0 0 12px 0;">Security Check Failed</h2>'
       . '<p style="color:#555;line-height:1.6;">' . $safe . '</p>'
       . '<a href="index.php" style="display:inline-block;margin-top:14px;background:#ff9800;color:#fff;'
       . 'padding:10px 22px;border-radius:6px;text-decoration:none;font-weight:bold;">Back to Home</a>'
       . '</div></body></html>';
    exit;
}

function paginate($total, $per_page, $current_page): array
{
    $total_pages = (int) ceil($total / $per_page);
    $offset = ($current_page - 1) * $per_page;
    return ['total_pages' => $total_pages, 'offset' => max(0, $offset)];
}
