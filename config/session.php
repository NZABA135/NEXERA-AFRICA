<?php
/**
 * NEXERA AFRICA - Centralized Session Bootstrap (SINGLE SOURCE OF TRUTH)
 * ------------------------------------------------------------------
 * THE ONE AND ONLY place where the PHP session is configured and started.
 *
 * ORDER OF OPERATIONS (enforced application-wide):
 *      config/env.php  (environment)
 *            |
 *      config/session.php  (cookie configuration + session_start)
 *            |
 *      config/db.php  (SQLite PDO connection)
 *            |
 *      includes/functions.php  (application functions)
 *            |
 *      page logic
 *
 * RULE: No page may call session_start() on its own. Pages must include
 * config/db.php (or config/bootstrap.php) FIRST, which loads this file.
 * If a session is already active when this file loads, it is a bug in the
 * calling page - we detect and log it instead of silently continuing with
 * inconsistent cookie parameters.
 *
 * Cookie policy (verified attributes for https://nexeraafrica.com):
 *   name     : NEXERASESS (pinned - independent of host php.ini)
 *   domain   : (none / host-only - never a wrong domain attribute)
 *   path     : /            (every page, never a sub-path)
 *   Secure   : 1 when the request is HTTPS (auto-detected), 0 over HTTP
 *   HttpOnly : always 1
 *   SameSite : Lax by default (same-site form POSTs work in Pi Browser);
 *              None only when NEXERA_SAMESITE_NONE=true AND HTTPS (None
 *              without Secure is rejected by browsers).
 *   lifetime : NEXERA_SESSION_COOKIE_LIFETIME (default 604800 = 7 days)
 *
 * v2.8 - SESSION-COOKIE TRANSPORT FIX (the live Pi Browser "browser did not
 * send back the session cookie" incident):
 *   1) PERSISTENT COOKIE. v2.7 used lifetime=0 (a browser-session cookie).
 *      Android Chromium - the engine inside Pi Browser - DISCARDS session
 *      cookies when the app is backgrounded and evicted while the user is
 *      filling a long form (registration asks for username, email, phone,
 *      two passwords). Submitting after switching apps then arrives with NO
 *      cookie and fails CSRF as no_cookie - exactly the live error. The
 *      cookie is now persistent (default 7 days, server-side idle timeout
 *      still enforced), so it survives app switches and browser restarts.
 *   2) DETERMINISTIC NO-STORE HEADERS. Form pages now always send
 *      Cache-Control: no-store, no-cache, must-revalidate, private +
 *      Pragma: no-cache, independent of php.ini session.cache_limiter. A
 *      host cache/CDN layer can never again serve a cached register/login
 *      page whose response carried no Set-Cookie (another way the browser
 *      ends up with no session cookie).
 *   3) HTTPS LATCH + AUTO-REDIRECT. The first request the app sees over
 *      HTTPS writes data/https-latch.flag (data/ survives uploads). Later
 *      plain-HTTP requests are upgraded automatically - 301 for GET/HEAD,
 *      307 (method-preserving) for POST - so every authentication request
 *      runs over HTTPS with a Secure cookie and a scheme switch between
 *      form render and submit is impossible. NEXERA_ALLOW_HTTP=true opts
 *      out; NEXERA_FORCE_HTTPS=true forces the upgrade even before the
 *      latch exists. A __nxhttps marker on the redirect guards against
 *      redirect loops behind proxies that strip X-Forwarded-Proto.
 *   4) PROXY DETECTION. X-Forwarded-Proto now accepts comma-separated
 *      proxy chains ("https,http"), plus X-Forwarded-SSL: on and
 *      Front-End-Https: on signals.
 *
 * v2.7 (kept): Secure-flag outage guard (a Secure cookie is NEVER emitted
 * over HTTP - NEXERA_FORCE_HTTPS_COOKIES is honored only with an HTTPS
 * signal in the request) and session diagnostics helpers
 * (nexera_session_is_active(), nexera_session_cookie_sent(),
 * nexera_request_is_https(), nexera_session_diag()).
 *
 * v2.5 (kept): resilient session_start() with private fallback directories
 * when the host ships a broken session.save_path; honest degradation via
 * NEXERA_SESSION_UNAVAILABLE.
 */

if (defined('NEXERA_SESSION_LOADED')) {
    return;
}
define('NEXERA_SESSION_LOADED', true);

// v2.5: error display must be off BEFORE session_start() runs (this file
// loads before config/db.php configures it; a broken session.save_path
// would otherwise print warnings straight into the page output). The
// application log is configured EARLY for the same reason - session
// fallback events must land in logs/php_errors.log, not server stderr.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
$__nexeraLogDir = dirname(__DIR__) . '/logs';
if (!is_dir($__nexeraLogDir)) {
    @mkdir($__nexeraLogDir, 0775, true);
}
if (is_dir($__nexeraLogDir) && !is_writable($__nexeraLogDir)) {
    @chmod($__nexeraLogDir, 0775);
}
if (is_dir($__nexeraLogDir) && is_writable($__nexeraLogDir)) {
    ini_set('error_log', $__nexeraLogDir . '/php_errors.log');
}
unset($__nexeraLogDir);

// Load environment (idempotent) so session settings can come from .env.
if (file_exists(__DIR__ . '/env.php')) {
    require_once __DIR__ . '/env.php';
}

// ---------------------------------------------------------------------------
// 1) Detect protocol BEFORE any output or session activity.
//    v2.8: X-Forwarded-Proto accepts comma-separated proxy chains and the
//    common X-Forwarded-SSL / Front-End-Https proxy signals are honored.
// ---------------------------------------------------------------------------
$nexeraXfp = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
if ($nexeraXfp !== '' && strpos($nexeraXfp, ',') !== false) {
    $nexeraXfp = strtolower(trim(explode(',', $nexeraXfp)[0])); // first hop
}
$nexeraHttpsSignals = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || $nexeraXfp === 'https'
    || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on')
    || (($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '') === 'on')
    || (($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '') === 'On')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
);
unset($nexeraXfp);
$isSecureRequest = $nexeraHttpsSignals;

// ---------------------------------------------------------------------------
// 1b) v2.8 HTTPS LATCH: remember that this deployment serves HTTPS, then
//     upgrade later plain-HTTP requests automatically. data/ is preserved
//     across uploads (the SQLite database lives there), so this never has
//     to be re-applied after deploying a new build - no manual step.
//     The latch is only ever WRITTEN when a request actually arrives over
//     HTTPS, so HTTP-only deployments are never affected.
// ---------------------------------------------------------------------------
$nexeraHttpsLatchFile = dirname(__DIR__) . '/data/https-latch.flag';
$nexeraHttpsLatched   = is_file($nexeraHttpsLatchFile);

if ($isSecureRequest) {
    if (!$nexeraHttpsLatched) {
        @file_put_contents($nexeraHttpsLatchFile, 'HTTPS observed at ' . date('c') . "\n");
        $nexeraHttpsLatched = is_file($nexeraHttpsLatchFile);
        if ($nexeraHttpsLatched) {
            error_log('[NEXERA SESSION] HTTPS latch written (' . basename($nexeraHttpsLatchFile)
                . ') - later plain-HTTP requests will be upgraded to HTTPS automatically.');
        }
    }
} elseif (!defined('NEXERA_SESSION_CLI')) {
    $nexeraAllowHttp = envBool('NEXERA_ALLOW_HTTP', false);
    $nexeraForceHttps = envBool('NEXERA_FORCE_HTTPS', false);
    $nexeraHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    // Strip any port and validate the host (defends header injection).
    if (($p = strpos($nexeraHost, ':')) !== false) {
        $nexeraHost = substr($nexeraHost, 0, $p);
    }
    $nexeraHostOk = ($nexeraHost !== '' && preg_match('/^[A-Za-z0-9.-]+$/', $nexeraHost));
    $nexeraHasLoopMarker = isset($_GET['__nxhttps']);

    if (!$nexeraAllowHttp && ($nexeraForceHttps || $nexeraHttpsLatched)
        && $nexeraHostOk && PHP_SAPI !== 'cli'
    ) {
        if ($nexeraHasLoopMarker) {
            // The upgraded request came back still looking like HTTP: the
            // TLS proxy in front of PHP is stripping X-Forwarded-Proto.
            // Serve the page (never loop) and tell the administrator.
            error_log('[NEXERA SESSION] HTTPS upgrade loop detected - the request was redirected to HTTPS '
                . 'but PHP still sees HTTP (no HTTPS=on / X-Forwarded-Proto / port 443 signal). The proxy in '
                . 'front of PHP must forward the X-Forwarded-Proto: https header. The page is served anyway '
                . 'and the session cookie works, but it is not marked Secure until the proxy is fixed.');
        } else {
            // Upgrade the request to HTTPS. 301 for GET/HEAD (cacheable),
            // 307 for POST/PUT/... (preserves method AND body so a form
            // submission is never turned into a GET).
            $nexeraUri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            $nexeraMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $nexeraSep    = (strpos($nexeraUri, '?') === false) ? '?' : '&';
            $nexeraTarget = 'https://' . $nexeraHost . $nexeraUri . $nexeraSep . '__nxhttps=1';
            http_response_code(($nexeraMethod === 'GET' || $nexeraMethod === 'HEAD') ? 301 : 307);
            header('Location: ' . $nexeraTarget);
            error_log('[NEXERA SESSION] plain-HTTP request upgraded to HTTPS: ' . $nexeraTarget);
            exit;
        }
    }
    unset($nexeraAllowHttp, $nexeraForceHttps, $nexeraHost, $nexeraHostOk, $nexeraHasLoopMarker);
}

// v2.7 outage guard: NEXERA_FORCE_HTTPS_COOKIES is honored ONLY when the
// request already shows an HTTPS signal. Forced Secure cookies on a plain
// HTTP page are rejected by every browser (Chromium/Pi Browser included),
// which kills the session between form render and submit. If the override
// arrives with no HTTPS evidence we ignore it and log the real fix (make the
// TLS proxy send X-Forwarded-Proto, or serve the site over HTTPS).
if (!$isSecureRequest && envBool('NEXERA_FORCE_HTTPS_COOKIES', false)) {
    error_log('[NEXERA SESSION] NEXERA_FORCE_HTTPS_COOKIES=true ignored - request has no HTTPS signal '
        . '(HTTPS="' . ($_SERVER['HTTPS'] ?? '') . '", X-Forwarded-Proto="' . ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
        . '", SERVER_PORT="' . ($_SERVER['SERVER_PORT'] ?? '') . '"). A Secure cookie over HTTP is rejected by '
        . 'browsers and would break login/register. Fix: serve the site over HTTPS or make the proxy send '
        . 'X-Forwarded-Proto: https; Secure cookies then engage automatically.');
}

// ---------------------------------------------------------------------------
// 1c) v2.8: pin the canonical session cookie NAME. The name no longer
//     depends on the host's php.ini session.name (some hosts override it);
//     the browser cookie attribute is now deterministic and reportable.
//     Must happen BEFORE session_start() and BEFORE the cookie-sent probe.
// ---------------------------------------------------------------------------
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.name', 'NEXERASESS');
    session_name('NEXERASESS');
}

// Was the session cookie sent by the CLIENT? (captured before session_start
// so CSRF validation can distinguish "browser did not return the cookie"
// from "session data lost server-side" - see functions.php classification).
$nexeraSessionCookieSent = isset($_COOKIE[session_name()])
    && is_string($_COOKIE[session_name()]) && $_COOKIE[session_name()] !== '';

// ---------------------------------------------------------------------------
// 2) Detect a page that started the session BEFORE this bootstrap ran.
//    This is the architectural bug that produced inconsistent cookie params.
//    We log it loudly (no secrets) so it can be fixed at the source.
// ---------------------------------------------------------------------------
if (session_status() === PHP_SESSION_ACTIVE) {
    error_log('[NEXERA SECURITY] session already active before config/session.php - '
        . 'a page started the session without the central bootstrap: '
        . ($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
    // Cookie params can no longer be changed for this request; the session
    // itself remains usable. Return so the page keeps functioning while the
    // violation is recorded in logs.
    return;
}

// ---------------------------------------------------------------------------
// 3) Harden PHP session INI settings (deterministic regardless of php.ini).
//    v2.8: cookie lifetime is PERSISTENT (default 7 days) so the cookie
//    survives Android backgrounding Pi Browser while a form is being filled;
//    garbage collection keeps server-side session data at least as long.
// ---------------------------------------------------------------------------
$cookieLifetime = (int) env('NEXERA_SESSION_COOKIE_LIFETIME', 604800); // 7 days
if ($cookieLifetime < 0) {
    $cookieLifetime = 0; // explicit opt-out back to a browser-session cookie
}
ini_set('session.use_strict_mode', '1');      // reject uninitialized session IDs
ini_set('session.use_only_cookies', '1');     // never accept session IDs from URLs
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', $isSecureRequest ? '1' : '0');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.gc_maxlifetime', (string) max(86400, $cookieLifetime, (int) env('NEXERA_SESSION_TIMEOUT', 7200)));
// PHP must not emit its own (php.ini-dependent) cache headers - v2.8 sends
// one complete, deterministic set below.
ini_set('session.cache_limiter', 'none');

// SameSite=None is opt-in and only ever on HTTPS (None requires Secure).
$useSameSiteNone = $isSecureRequest && envBool('NEXERA_SAMESITE_NONE', false);

session_set_cookie_params([
    'lifetime' => $cookieLifetime,
    'path'     => '/',
    'domain'   => '',
    'secure'   => $isSecureRequest,
    'httponly' => true,
    'samesite' => $useSameSiteNone ? 'None' : 'Lax',
]);

// ---------------------------------------------------------------------------
// 3b) v2.8: DETERMINISTIC anti-cache headers, sent before session_start().
//      A cached register/login page (browser cache, host cache layer or
//      CDN) carries no fresh Set-Cookie, so the browser ends up with no
//      session cookie and the POST fails as no_cookie. These headers are
//      independent of php.ini and apply to every dynamic page.
//      (Not sent for the HTTPS-upgrade redirect above - permanent redirects
//      SHOULD be cached; that is what makes the upgrade free.)
// ---------------------------------------------------------------------------
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');

// ---------------------------------------------------------------------------
// 4) Start the session exactly once, centrally.  (v2.5: resilient start)
//    Some shared hosts ship a broken session.save_path (directory the PHP
//    user cannot use). session_start() then fails and EVERY page that
//    needs a session (login, CSRF-protected forms) breaks with confusing
//    symptoms. Fallback chain: private per-uid directory under the system
//    temp dir, then data/sessions. Only directories THIS process created
//    or owns are trusted (no shared-tmp hijacking).
// ---------------------------------------------------------------------------
if (@session_start() !== true || session_status() !== PHP_SESSION_ACTIVE) {
    $brokenSavePath = (string) ini_get('session.save_path');
    error_log('[NEXERA SESSION] session_start() failed (save_path="' . $brokenSavePath . '") - trying private fallback directory');

    $fallbackDir = null;
    $candidates  = [];
    $sysTmp      = function_exists('sys_get_temp_dir') ? rtrim(sys_get_temp_dir(), '/\\') : '';
    $myUid       = function_exists('posix_geteuid') ? posix_geteuid() : (function_exists('getmyuid') ? getmyuid() : false);
    if ($sysTmp !== '' && $myUid !== false) {
        $candidates[] = $sysTmp . '/nexera-sessions-' . $myUid;
    }
    $candidates[] = dirname(__DIR__) . '/data/sessions';

    foreach ($candidates as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            continue;
        }
        // Trust only a directory we own (guards against a shared /tmp
        // attacker pre-creating the directory).
        $owner = @fileowner($dir);
        if ($myUid === false || $owner === false || $owner !== $myUid) {
            continue;
        }
        if (!is_writable($dir)) {
            continue;
        }
        $fallbackDir = $dir;
        break;
    }

    $recovered = false;
    if ($fallbackDir !== null) {
        ini_set('session.save_path', $fallbackDir);
        if (@session_start() === true && session_status() === PHP_SESSION_ACTIVE) {
            $recovered = true;
            error_log('[NEXERA SESSION] sessions recovered using fallback directory: ' . $fallbackDir);
        }
    }
    if (!$recovered) {
        // Honest degradation: pages keep rendering; operations that need a
        // session fail with a controlled error instead of a white screen.
        if (!defined('NEXERA_SESSION_UNAVAILABLE')) {
            define('NEXERA_SESSION_UNAVAILABLE', true);
        }
        error_log('[NEXERA SESSION] session could not be started at all - continuing without sessions (login/register will report a temporary error until the host fixes session storage)');
    }
}

// v2.8: if ANY output happened before the session started, the Set-Cookie
// header would have been lost - which is precisely how a browser ends up
// without the session cookie. The packaged files are audited for leading
// output; this check turns a hosting-level regression (auto_prepend_file,
// BOM introduced by an FTP/ZIP tool) into a loud, findable log entry.
if (session_status() === PHP_SESSION_ACTIVE && headers_sent($hsFile, $hsLine)) {
    error_log('[NEXERA SECURITY] output started BEFORE session headers were sent '
        . '(' . $hsFile . ':' . $hsLine . ') - the Set-Cookie header for the session may have been lost, '
        . 'which breaks CSRF form verification. Check for a stray BOM/whitespace before <?php, an '
        . 'auto_prepend_file, or anything that echoes before config/bootstrap.php is included.');
}
unset($hsFile, $hsLine);

// ---------------------------------------------------------------------------
// 5) Idle timeout (session hardening). Destroy stale sessions.
//    (v2.5: only when a session is actually active.)
// ---------------------------------------------------------------------------
// NOTE: a brand-new session (last_activity absent) is NEVER destroyed here -
// destroying/recreating the session between the GET that renders a form and
// the POST that submits it was explicitly ruled out (v2.7 session/CSRF
// lifecycle contract). Only sessions idle longer than the timeout are reset.

if (session_status() === PHP_SESSION_ACTIVE) {
    $nexeraSessionTimeout = (int) env('NEXERA_SESSION_TIMEOUT', 7200); // default 2h idle
    if ($nexeraSessionTimeout > 0) {
        $lastActivity = $_SESSION['last_activity'] ?? 0;
        if ($lastActivity > 0 && (time() - $lastActivity) > $nexeraSessionTimeout) {
            // Stale session: wipe completely and start fresh (no fixation residue).
            $_SESSION = [];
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
            @session_start();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
        }
        $_SESSION['last_activity'] = time();
    }
}

// ---------------------------------------------------------------------------
// 6) v2.7/v2.8 diagnostics helpers (single source of truth for the true
//    state of the session layer; used by the CSRF failure classifier in
//    includes/functions.php and by db_check.php). Read-only - nothing here
//    starts, destroys or regenerates anything.
// ---------------------------------------------------------------------------

/** True when the PHP session layer is usable for THIS request. */
function nexera_session_is_active(): bool
{
    return session_status() === PHP_SESSION_ACTIVE;
}

/** True when the CLIENT sent the session cookie with this request. */
function nexera_session_cookie_sent(): bool
{
    return isset($GLOBALS['nexeraSessionCookieSent'])
        && $GLOBALS['nexeraSessionCookieSent'] === true;
}

/** True when this request was detected as HTTPS (after the v2.7 guard). */
function nexera_request_is_https(): bool
{
    return isset($GLOBALS['isSecureRequest']) && $GLOBALS['isSecureRequest'] === true;
}

/** True when the deployment has served HTTPS at least once (v2.8 latch). */
function nexera_https_latched(): bool
{
    return is_file(dirname(__DIR__) . '/data/https-latch.flag');
}

/**
 * Full session/cookie/protocol snapshot for diagnostics (no secrets: no
 * session IDs, no cookie values, no tokens). Safe to display and to log.
 */
function nexera_session_diag(): array
{
    $active = session_status() === PHP_SESSION_ACTIVE;
    $params = session_get_cookie_params();
    return [
        'active'          => $active,
        'unavailable'     => defined('NEXERA_SESSION_UNAVAILABLE'),
        'cookie_sent'     => nexera_session_cookie_sent(),
        'https'           => nexera_request_is_https(),
        'https_latched'   => nexera_https_latched(),
        'cookie_name'     => session_name(),
        'cookie_secure'   => (bool) $params['secure'],
        'cookie_httponly' => (bool) $params['httponly'],
        'cookie_samesite' => (string) $params['samesite'],
        'cookie_path'     => (string) $params['path'],
        'cookie_lifetime' => (int) $params['lifetime'],
        'save_path'       => (string) ini_get('session.save_path'),
        'strict_mode'     => (bool) ini_get('session.use_strict_mode'),
    ];
}
