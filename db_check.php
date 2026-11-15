<?php
/**
 * NEXERA AFRICA - Database Health Check & Recovery Tool v2.3
 * ==================================================================
 * PURPOSE
 *   When the public site shows "We are experiencing technical
 *   difficulties" with a server code (DB-WRITE, DB-MISSING, ...), this
 *   page tells the administrator EXACTLY what is wrong with the SQLite
 *   setup - and can perform two safe recovery actions.
 *
 * WHAT IT REPORTS (all PASS/FAIL):
 *     SQLite driver / database file / data directory writable /
 *     database writable / SQLite write test (real, rolled back) /
 *     schema status / integrity / journal mode / disk space / PLUS v2.7:
 *     PHP session storage (save_path, fallbacks, live round-trip probe)
 *     and the session cookie policy the app will use (Secure/HttpOnly/
 *     SameSite + protocol detection) - the exact facts behind any
 *     "form could not be verified" / SESSION-STORAGE symptom.
 *   PLUS the identity of the REAL PHP runtime user (the user that must
 *   own data/ and nexera.db), the owner:group and permissions of every
 *   item, and a synthesized DIAGNOSIS that distinguishes:
 *     wrong chmod | wrong ownership | wrong group | missing directory |
 *     missing database | corrupt database | SQLite extension missing |
 *     disk full | database lock | schema outdated
 *   with the exact chown/chmod commands for THIS server.
 *
 * SECURITY
 *   - Web access requires ?key=<MIGRATE_KEY from .env> (constant-time
 *     comparison). Without a key the tool refuses to run.
 *   - CLI access (php db_check.php) never needs a key.
 *   - It does NOT bootstrap the session or the database, so it works
 *     even when the database is completely down.
 *   - No secrets are displayed (identity/permissions/statuses only).
 *
 * RECOVERY ACTIONS (POST + confirm field required, key-gated)
 *   action=repair           - chmod 775/664 attempts (only work when PHP
 *                             owns the item) + copy+rename ownership
 *                             repair + journal normalization to the
 *                             classic rollback mode.
 *   action=deploy_template  - backs up the current data/nexera.db and
 *                             deploys the clean data/nexera.db.template
 *                             (use when the live file is corrupted).
 *
 * USAGE
 *   Web : https://your-domain/db_check.php?key=YOUR_MIGRATE_KEY
 *   Ref : https://your-domain/db_check.php?key=...&ref=NX-260913-150550-0a11dd
 *   CLI : php db_check.php            (report + diagnosis)
 *         php db_check.php --ref=NX-...
 *         php db_check.php --repair
 *         php db_check.php --deploy-template
 */

require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/config/db_recovery.php';
require_once __DIR__ . '/config/migrations.php';

// ---------------------------------------------------------------------------
// Access control
// ---------------------------------------------------------------------------
$isCli = (PHP_SAPI === 'cli');

$migrateKey = (string) env('MIGRATE_KEY', '');
$action     = null;
$confirmed  = false;
$refLookup  = '';

if ($isCli) {
    $args = isset($argv) && is_array($argv) ? $argv : [];
    foreach ($args as $a) {
        if (strpos($a, '--ref=') === 0) {
            $refLookup = trim(substr($a, 6));
        }
    }
    if (in_array('--repair', $args, true)) {
        $action = 'repair';
    } elseif (in_array('--deploy-template', $args, true)) {
        $action = 'deploy_template';
    }
    $confirmed = ($action !== null);
} else {
    $givenKey = isset($_GET['key']) ? (string) $_GET['key'] : '';
    $keyOk    = ($migrateKey !== '' && $givenKey !== '' && hash_equals($migrateKey, $givenKey));

    if (!$keyOk) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>db_check</title></head>'
           . '<body style="font-family:sans-serif;padding:40px;max-width:640px;margin:auto;">'
           . '<h2 style="color:#b91c1c;">403 - key required</h2>'
           . '<p>This diagnostic tool is protected. Append <code>?key=YOUR_MIGRATE_KEY</code> '
           .   '(the value of <code>MIGRATE_KEY</code> in your <code>.env</code> file).</p>'
           . '<p style="color:#6b7280;font-size:.85rem;">If <code>MIGRATE_KEY</code> is not set in .env, '
           .   'add a line like <code>MIGRATE_KEY=some-long-random-string</code> to it, then reload '
           .   'this page with <code>?key=some-long-random-string</code>. To decode the reference ID '
           .   'shown on the error page, also append <code>&amp;ref=NX-...</code>. '
           .   'Alternatively run <code>php db_check.php</code> from a terminal.</p>'
           . '</body></html>';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action    = isset($_POST['action']) ? (string) $_POST['action'] : null;
        $confirmed = (isset($_POST['confirm']) && $_POST['confirm'] === 'yes');
    }

    $refLookup = isset($_GET['ref']) ? trim((string) $_GET['ref']) : '';
}

// ---------------------------------------------------------------------------
// Gather facts
// ---------------------------------------------------------------------------
$rootDir  = __DIR__;
$dataDir  = defined('DB_PATH') && DB_PATH !== '' ? DB_PATH : ($rootDir . '/data');
$dbFile   = defined('DB_FILE') && DB_FILE !== '' ? DB_FILE : 'nexera.db';
$dbFile   = basename((string) $dbFile) ?: 'nexera.db';
$dbPath   = rtrim($dataDir, '/\\') . '/' . $dbFile;
$template = $dataDir . '/' . $dbFile . '.template';
$logFile  = $rootDir . '/logs/php_errors.log';

// --- Reference-ID lookup: decode a public "Reference: NX-..." ----------
$refMatches = [];
$refKind    = null;
if ($refLookup !== '' && preg_match('/^NX-\d{6}-\d{6}-[0-9a-f]{1,16}$/i', $refLookup)) {
    if (is_file($logFile) && is_readable($logFile)) {
        $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                if (strpos($line, $refLookup) !== false) {
                    $refMatches[] = $line;
                    if ($refKind === null && preg_match('/\[(driver|readonly|cantopen|corrupt|locked|ioerr|diskfull|missing|schema|unknown)\]/', $line, $km)) {
                        $refKind = $km[1];
                    }
                }
            }
        }
    }
} else {
    $refLookup = ''; // not a valid reference format - ignore
}

$rows = [];          // [label, value, status]  status: ok|warn|bad|''
$actionLog = [];     // messages produced by recovery actions

function addRow(&$rows, $label, $value, $status = '')
{
    $rows[] = [$label, (string) $value, $status];
}

// --- PHP runtime identity (the user that must own data/ and the db) ----
$phpId = nexera_php_identity();
addRow($rows, 'PHP runtime user (identity that must own data/)',
    $phpId['name'] . ' (uid=' . ($phpId['uid'] === false ? '?' : $phpId['uid'])
    . ', gid=' . ($phpId['gid'] === false ? '?' : $phpId['gid']) . ', ' . $phpId['sapi'] . ')', '');
// Build stamp: every 503 error page shows "Build: <same value>". If a
// page on the live site shows a MISSING or DIFFERENT build, the deployed
// files are mixed (partial upload) - re-upload the complete package.
addRow($rows, 'Application build (must match every error page)',
    defined('NEXERA_BUILD') ? NEXERA_BUILD : 'unknown', 'ok');
// v2.5: the keyless guided setup wizard (DB-MISSING self-service).
$setupAvailable = is_file($rootDir . '/setup.php');
addRow($rows, 'Guided setup wizard (keyless, self-service)',
    $setupAvailable ? 'available at /setup.php (use it when the site shows DB-MISSING)' : 'not present (re-upload the complete package)',
    $setupAvailable ? 'ok' : 'warn');

// --- Environment -----------------------------------------------------------
$mods = ['pdo', 'pdo_sqlite', 'sqlite3', 'fileinfo', 'openssl', 'curl', 'mbstring'];
$missingMods = [];
foreach ($mods as $m) {
    if (!extension_loaded($m)) {
        $missingMods[] = $m;
    }
}
$driverOk = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);
addRow($rows, 'PHP version', PHP_VERSION . ' (' . PHP_SAPI . ')',
    version_compare(PHP_VERSION, '7.4.0', '>=') ? 'ok' : 'warn');
addRow($rows, 'SQLite driver (pdo_sqlite)', $driverOk ? 'available' : 'MISSING', $driverOk ? 'ok' : 'bad');
addRow($rows, 'Missing PHP extensions', $missingMods ? implode(', ', $missingMods) : 'none',
    $missingMods ? 'bad' : 'ok');
try {
    $sqliteVer = $driverOk ? (string) (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn() : '-';
} catch (Throwable $e) {
    $sqliteVer = '-';
}
addRow($rows, 'SQLite library', $sqliteVer, $driverOk ? 'ok' : 'bad');

// --- data/ directory ---------------------------------------------------------
clearstatcache();
$dirExists = is_dir($dataDir);
list($dirProbeOk, $dirProbeErr) = $dirExists ? nexera_probe_dir_writable($dataDir) : [false, 'missing'];
addRow($rows, 'Data directory', $dataDir, $dirExists ? '' : 'bad');
addRow($rows, 'Data dir exists', $dirExists ? 'yes' : 'no', $dirExists ? 'ok' : 'bad');
$dirOwnerUid = false;
if ($dirExists) {
    $dirOwnerUid = @fileowner($dataDir);
    addRow($rows, 'Data dir permissions / owner',
        nexera_fs_perms($dataDir) . ' owner ' . nexera_fs_owner($dataDir),
        $dirProbeOk ? 'ok' : 'bad');
    addRow($rows, 'Data dir writable by PHP (real probe)',
        $dirProbeOk ? 'yes' : 'NO' . ($dirProbeErr ? ' (' . $dirProbeErr . ')' : ''),
        $dirProbeOk ? 'ok' : 'bad');
}

// --- database file -----------------------------------------------------------
clearstatcache();
$fileExists   = file_exists($dbPath);
$fileReadable = $fileExists ? is_readable($dbPath) : false;
$fileWritable = $fileExists ? is_writable($dbPath) : false;
addRow($rows, 'Database file', $dbPath, $fileExists ? '' : 'bad');
addRow($rows, 'Database file exists', $fileExists ? 'yes' : 'no', $fileExists ? 'ok' : 'warn');
$fileOwnerUid = false;
if ($fileExists) {
    $fileOwnerUid = @fileowner($dbPath);
    addRow($rows, 'File size', number_format((float) filesize($dbPath)) . ' bytes',
        filesize($dbPath) > 0 ? 'ok' : 'bad');
    addRow($rows, 'File permissions / owner',
        nexera_fs_perms($dbPath) . ' owner ' . nexera_fs_owner($dbPath), '');
    addRow($rows, 'File readable by PHP', $fileReadable ? 'yes' : 'NO', $fileReadable ? 'ok' : 'bad');
    addRow($rows, 'File writable by PHP', $fileWritable ? 'yes' : 'NO', $fileWritable ? 'ok' : 'warn');
    addRow($rows, 'File journal format (header)', nexera_sqlite_header_journal($dbPath), '');
}

// --- template ---------------------------------------------------------------
clearstatcache();
$tplExists = file_exists($template);
addRow($rows, 'Recovery template', $tplExists ? ($template . ' (' . number_format((float) filesize($template)) . ' bytes)') : 'not shipped', $tplExists ? 'ok' : 'warn');
if ($tplExists && is_readable($template) && function_exists('hash_file')) {
    $sumFile = $template . '.sha256';
    if (file_exists($sumFile)) {
        $raw      = trim((string) file_get_contents($sumFile));
        $expected = preg_split('/\s+/', $raw)[0];
        $actual   = hash_file('sha256', $template);
        addRow($rows, 'Template integrity (sha256)', $actual === $expected ? 'verified' : 'MISMATCH', $actual === $expected ? 'ok' : 'bad');
    }
}

// --- live db probes (read + REAL write probe) --------------------------------
$pdoError  = null;
$kind      = '';
$journal   = '';
$integrity = '';
$counts    = [];
$schemaOk  = null;
$schemaMissing = [];
$writeProbe = null; // [ok, kind, msg]

if ($fileExists && $fileReadable && $driverOk) {
    try {
        $probe = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        addRow($rows, 'PDO open (read probe)', 'OK', 'ok');
    } catch (PDOException $e) {
        $pdoError = $e->getMessage();
        addRow($rows, 'PDO open (read probe)', 'FAILED', 'bad');
    }
    if ($pdoError === null) {
        try { $journal = (string) $probe->query('PRAGMA journal_mode')->fetchColumn(); }
        catch (Throwable $e) { if ($pdoError === null) { $pdoError = $e->getMessage(); } $journal = 'query failed'; }
        if ($journal !== 'query failed') {
            try { $integrity = (string) $probe->query('PRAGMA integrity_check')->fetchColumn(); }
            catch (Throwable $e) { if ($pdoError === null) { $pdoError = $e->getMessage(); } $integrity = 'error: ' . $e->getMessage(); }
        }
        if ($pdoError === null) {
            list($schemaOk, $schemaMissing) = nexera_db_schema_check($probe);
            // v2.6: versioned schema state (auto-migration target vs applied).
            $schemaVersionRow = 'schema_migrations table not found (pre-v2.6 database - the first writable request auto-applies the baseline migration)';
            $schemaVersionStatus = 'warn';
            try {
                $v = $probe->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
                $appliedV = ($v === null || $v === false) ? 0 : (int) $v;
                $expectedV = defined('NEXERA_SCHEMA_VERSION') ? NEXERA_SCHEMA_VERSION : 0;
                $schemaVersionRow = 'applied: ' . $appliedV . ' / expected by this build: ' . $expectedV;
                $schemaVersionStatus = ($appliedV >= $expectedV) ? 'ok' : 'warn (pending migration - auto-applied on the first writable request, or run migrate.php)';
            } catch (Throwable $e) {
                // keep defaults
            }
            addRow($rows, 'Schema version (migrations)', $schemaVersionRow, $schemaVersionStatus);
            foreach (['users', 'listings', 'products', 'orders', 'pi_payments', 'categories', 'messages'] as $t) {
                try {
                    $c = (int) $probe->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
                    $counts[] = "$t: $c";
                } catch (Throwable $e) {
                    $counts[] = "$t: ?";
                    if ($pdoError === null) {
                        $pdoError = $e->getMessage();
                    }
                }
            }
        }
        // REAL SQLite write test (isolated, always rolled back):
        // BEGIN IMMEDIATE + CREATE TABLE + ROLLBACK. Never touches data.
        if ($pdoError === null) {
            $writeProbe = nexera_probe_sqlite_write($probe);
            list($wOk, $wKind, $wMsg) = $writeProbe;
            addRow($rows, 'SQLite write test (rolled back)',
                $wOk ? 'PASS - SQLite can write' : 'FAIL [' . $wKind . '] ' . $wMsg,
                $wOk ? 'ok' : 'bad');
        }
        $probe = null;
    }
} elseif (!$fileExists) {
    addRow($rows, 'PDO open (read probe)', 'skipped (no file)', 'warn');
    addRow($rows, 'SQLite write test (rolled back)', 'skipped (no file)', 'warn');
} else {
    addRow($rows, 'PDO open (read probe)', 'skipped (file unreadable or driver missing)', 'bad');
}

if ($pdoError !== null) {
    $kind = nexera_db_classify_error($pdoError);
    addRow($rows, 'Exact PDO error', $pdoError, 'bad');
    addRow($rows, 'Failure class', $kind, 'bad');
    addRow($rows, 'What to do', nexera_db_failure_hint($kind), 'warn');
}
if ($schemaOk !== null) {
    addRow($rows, 'Schema (required tables/columns/indexes)',
        $schemaOk ? 'valid' : 'OUTDATED: ' . implode(', ', $schemaMissing),
        $schemaOk ? 'ok' : 'bad');
}
if ($journal !== '') {
    addRow($rows, 'Journal mode', $journal, in_array($journal, ['wal', 'delete'], true)
        ? ($journal === 'wal' ? 'warn' : 'ok') : 'warn');
}
if ($integrity !== '') {
    addRow($rows, 'Integrity check', $integrity, $integrity === 'ok' ? 'ok' : 'bad');
}
if ($counts) {
    addRow($rows, 'Row counts', implode(' | ', $counts), '');
}

// --- WAL companions ----------------------------------------------------------
if ($fileExists) {
    foreach (['-wal', '-shm'] as $suffix) {
        $p = $dbPath . $suffix;
        addRow($rows, 'Companion ' . $suffix, file_exists($p) ? 'present (' . number_format((float) filesize($p)) . ' bytes)' : 'none', '');
    }
}

// --- backups -----------------------------------------------------------------
$backups = glob($dbPath . '.bak-*');
addRow($rows, 'Automatic backups', is_array($backups) && $backups ? implode(', ', array_map('basename', array_slice($backups, -5))) : 'none', '');

// --- disk space ---------------------------------------------------------------
$diskFree = false;
if (function_exists('disk_free_space') && is_dir($dataDir)) {
    $diskFree = @disk_free_space($dataDir);
    if ($diskFree !== false) {
        addRow($rows, 'Free disk space', number_format($diskFree / 1048576, 1) . ' MB', $diskFree > 5242880 ? 'ok' : 'bad');
    }
}

// --- v2.7: sessions & cookies (login / register form verification) -----------
// Self-contained: this tool deliberately does NOT bootstrap the application
// session. It mirrors config/session.php's decision logic read-only and runs
// an ISOLATED round-trip probe under a private session name (NEXERADIAG) with
// cookies disabled - the app session and its cookie are never touched.
$sessionRows = [];
$sessionProbeOk     = null;   // true | false | null (not runnable)
$sessionProbeErr    = '';
$sessionProbePath   = '';

// 1) Protocol detection (mirrors config/session.php v2.8, read-only).
$__xfp = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
if ($__xfp !== '' && strpos($__xfp, ',') !== false) {
    $__xfp = strtolower(trim(explode(',', $__xfp)[0])); // first hop of the proxy chain
}
$diagHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || $__xfp === 'https'
    || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on')
    || (($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '') === 'on')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
);
unset($__xfp);
$__latchFile = $rootDir . '/data/https-latch.flag';
$__latched   = is_file($__latchFile);
if ($isCli) {
    addRow($sessionRows, 'Request protocol', 'n/a (CLI run - no browser request)', '');
} else {
    addRow($sessionRows, 'Request protocol detected as',
        $diagHttps ? 'HTTPS (session cookie will carry Secure)' : 'HTTP (session cookie without Secure flag)',
        $diagHttps ? 'ok' : 'warn');
    addRow($sessionRows, 'Protocol signals',
        'HTTPS="' . ($_SERVER['HTTPS'] ?? '') . '", X-Forwarded-Proto="' . ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')
        . '", SERVER_PORT="' . ($_SERVER['SERVER_PORT'] ?? '') . '"', '');
    if (!$diagHttps) {
        addRow($sessionRows, 'TLS recommendation',
            'serve the site over HTTPS; Secure cookies engage automatically (never forced on HTTP - v2.7 guard)', 'warn');
    }
}
// v2.8: HTTPS latch state (the automatic HTTP -> HTTPS upgrade switch).
if ($isCli) {
    addRow($sessionRows, 'HTTPS latch (data/https-latch.flag)',
        $__latched ? 'present - plain-HTTP requests are upgraded to HTTPS automatically' : 'absent', '');
} else {
    addRow($sessionRows, 'HTTPS latch (data/https-latch.flag)',
        $__latched
            ? 'present - plain-HTTP requests are upgraded to HTTPS automatically'
            : ($diagHttps ? 'will be written by this HTTPS request (then HTTP requests are upgraded)'
                : 'absent - written automatically the first time a request arrives over HTTPS'),
        ($__latched || $diagHttps) ? 'ok' : '');
}
addRow($sessionRows, 'Session cookie policy (app)',
    'name=NEXERASESS, HttpOnly=1, SameSite=Lax, Secure=' . ($diagHttps ? '1' : '0')
    . ' (auto-detected per request), path=/, host-only domain, lifetime='
    . (int) (env('NEXERA_SESSION_COOKIE_LIFETIME', 604800)) . 's (persistent)', 'ok');
addRow($sessionRows, 'Cookie persistence (v2.8)',
    'persistent cookie survives Pi Browser/Android backgrounding while a form is filled '
    . '(a lifetime=0 session cookie is discarded by Android when the app is evicted - the live no-cookie incident)', 'ok');
addRow($sessionRows, 'Form page cache policy (v2.8)',
    'Cache-Control: no-store, no-cache, must-revalidate, private + Pragma: no-cache on every dynamic page - '
    . 'a cache layer can never serve a form without its Set-Cookie', 'ok');
unset($__latchFile, $__latched);

// 2) PHP session storage facts.
$savePathIni   = (string) ini_get('session.save_path');
$sysTmpDir     = function_exists('sys_get_temp_dir') ? rtrim(sys_get_temp_dir(), '/\\') : '';
$effectiveSave = $savePathIni !== '' ? $savePathIni : ($sysTmpDir !== '' ? $sysTmpDir : '/tmp');
$spExists      = is_dir($effectiveSave);
$spWritable    = $spExists && is_writable($effectiveSave);
addRow($sessionRows, 'session.save_path (effective)',
    ($savePathIni !== '' ? $savePathIni : '(empty - falls back to ' . $effectiveSave . ')')
    . ($spExists ? '' : ' [directory missing]'),
    $spWritable ? 'ok' : 'bad');
addRow($sessionRows, 'save_path writable by PHP', $spWritable ? 'yes' : 'NO', $spWritable ? 'ok' : 'bad');

// 3) The app's fallback candidates (config/session.php): private per-uid
//    directory in the system temp dir, then data/sessions. Report usability.
$diagUid = function_exists('posix_geteuid') ? @posix_geteuid() : (function_exists('getmyuid') ? getmyuid() : false);
$diagFallbacks = [];
if ($sysTmpDir !== '' && $diagUid !== false) {
    $diagFallbacks[] = $sysTmpDir . '/nexera-sessions-' . $diagUid;
}
$diagFallbacks[] = $rootDir . '/data/sessions';
$fbUsable = [];
foreach ($diagFallbacks as $fbDir) {
    if (is_dir($fbDir)) {
        $own  = @fileowner($fbDir);
        $good = is_writable($fbDir) && ($diagUid === false || $own === false || $own === $diagUid);
        $fbUsable[] = $fbDir . ($good ? ' [usable]' : ' [exists but not usable (owner/writable mismatch)]');
    } else {
        $parent = dirname($fbDir);
        $fbUsable[] = $fbDir . (is_writable($parent) ? ' [creatable]' : ' [parent not writable - not usable]');
    }
}
addRow($sessionRows, 'App fallback session dirs', implode(' | ', $fbUsable), '');

// 4) LIVE round-trip probe: can THIS server store and re-read session data?
//    Isolated session name + cookies disabled -> zero impact on the app.
//    Mirrors the app's REAL logic: primary save_path first, then the private
//    fallback directories (created 0700, trusted only when owned by this uid).
if (session_status() !== PHP_SESSION_ACTIVE) {
    $__oldName       = session_name();
    $__oldUseCookies = ini_get('session.use_cookies');
    $__oldStrict     = ini_get('session.use_strict_mode');
    $__oldSavePath   = ini_get('session.save_path');
    session_name('NEXERADIAG');
    ini_set('session.use_cookies', '0');
    ini_set('session.use_strict_mode', '1');

    $probeStarted = false;
    if (@session_start()) {
        $probeStarted = true;
        $sessionProbePath = ((string) session_save_path() !== '') ? (string) session_save_path() : $effectiveSave;
    } else {
        foreach ($diagFallbacks as $__fb) {
            if (!is_dir($__fb) && !@mkdir($__fb, 0700, true)) {
                continue;
            }
            $__own = @fileowner($__fb);
            if ($diagUid === false || $__own === false || $__own !== $diagUid) {
                continue; // trust only dirs owned by this uid (same rule as the app)
            }
            if (!is_writable($__fb)) {
                continue;
            }
            ini_set('session.save_path', $__fb);
            if (@session_start()) {
                $probeStarted = true;
                $sessionProbePath = $__fb . ' (app fallback)';
                break;
            }
        }
    }

    if ($probeStarted) {
        $_SESSION['__nexera_diag'] = 'roundtrip';
        $__sid = session_id();
        session_write_close();
        session_id($__sid);
        if (@session_start() && ($_SESSION['__nexera_diag'] ?? '') === 'roundtrip') {
            $sessionProbeOk = true;
            $_SESSION = [];
            @session_destroy();
        } else {
            $sessionProbeOk = false;
            $e = error_get_last();
            $sessionProbeErr = $e['message'] ?? 'session data could not be re-read after write';
            @session_destroy();
        }
    } else {
        $sessionProbeOk = false;
        $e = error_get_last();
        $sessionProbeErr = ($e['message'] ?? 'session_start() failed') . ' (primary and all fallback directories)';
    }
    session_name($__oldName);
    ini_set('session.use_cookies', (string) $__oldUseCookies);
    ini_set('session.use_strict_mode', (string) $__oldStrict);
    ini_set('session.save_path', (string) $__oldSavePath);
}
addRow($sessionRows, 'Session storage round-trip probe',
    $sessionProbeOk === true ? 'write + re-read OK (' . ($sessionProbePath !== '' ? $sessionProbePath : $effectiveSave) . ')'
        : ($sessionProbeOk === false ? 'FAILED - ' . $sessionProbeErr : 'not runnable (a session is already active)'),
    $sessionProbeOk === true ? 'ok' : ($sessionProbeOk === false ? 'bad' : ''));
addRow($sessionRows, 'Effect when broken',
    'login/register would fail with SESSION-STORAGE / "form could not be verified" errors', '');

// ---------------------------------------------------------------------------
// DIAGNOSIS engine - distinguish the REAL cause and print the exact commands
// ---------------------------------------------------------------------------
$phpName = $phpId['name'];
$verdicts = []; // each: [severity(ok|warn|bad), title, detail-html]

if (!$driverOk) {
    $verdicts[] = ['bad', 'SQLite extension missing',
        'The PHP <code>pdo_sqlite</code> extension is disabled. Enable it in the hosting panel '
        . '(PHP Version &rarr; Extensions) or ask the host. Nothing else can be fixed until this is done.'];
} elseif (!$dirExists) {
    $verdicts[] = ['bad', 'Missing directory: data/',
        'The data directory does not exist. Create it, owned by the PHP user:<br>'
        . '<code>mkdir -p data &amp;&amp; chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data &amp;&amp; chmod 775 data</code>'];
} elseif (!$fileExists) {
    if ($dirProbeOk) {
        $verdicts[] = ['warn', 'Missing database (recoverable)',
            'data/nexera.db does not exist, but the directory is writable - simply open the site once: '
            . 'the application creates and initializes the database automatically on the next page load.'];
    } else {
        $verdicts[] = ['bad', 'Missing database + unwritable data/ (DB-MISSING)',
            'data/nexera.db does not exist and PHP (' . htmlspecialchars($phpName) . ') cannot create it. Fix ownership first:<br>'
            . '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data<br>chmod 775 data</code>'];
    }
} elseif (!$fileReadable) {
    $verdicts[] = ['bad', 'Database file not readable',
        'PHP (' . htmlspecialchars($phpName) . ') cannot even read the file (' . nexera_fs_perms($dbPath) . ', '
        . nexera_fs_owner($dbPath) . '). Fix:<br>'
        . '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data/nexera.db<br>chmod 664 data/nexera.db</code>'];
} elseif ($pdoError !== null && in_array($kind, ['corrupt'], true)) {
    $verdicts[] = ['bad', 'Corrupt database (DB-CORRUPT)',
        'The file is not a valid SQLite database (ASCII-mode or interrupted upload). Use the '
        . '<b>deploy_template</b> action below (a backup of the broken file is kept), or re-upload the db in BINARY mode.'];
} elseif ($pdoError !== null && $kind === 'locked') {
    $verdicts[] = ['warn', 'Database lock',
        'Another process holds the database. Usually transient - retry in a few seconds; if it persists, '
        . 'restart PHP/the web server.'];
} elseif ($diskFree !== false && $diskFree < 5242880) {
    $verdicts[] = ['bad', 'Disk almost full (DB-IO)',
        'Only ' . number_format($diskFree / 1048576, 1) . ' MB free on the partition hosting data/. '
        . 'Free space (SQLite needs room for journals).'];
} elseif ($writeProbe !== null && !$writeProbe[0] && in_array($writeProbe[1], ['diskfull', 'ioerr'], true)) {
    $verdicts[] = ['bad', 'Disk / storage failure (DB-IO)',
        'SQLite write test failed with a disk error: ' . htmlspecialchars($writeProbe[2])
        . '. Check the disk/storage or contact the host.'];
} elseif ($writeProbe !== null && !$writeProbe[0]) {
    // Write failure = the classic ownership/chmod situation. Distinguish:
    $dirBad  = !$dirProbeOk;
    $fileBad = !$fileWritable;
    $dirOwnerWrong  = ($dirOwnerUid !== false && $phpId['uid'] !== false && $dirOwnerUid !== $phpId['uid']);
    $fileOwnerWrong = ($fileOwnerUid !== false && $phpId['uid'] !== false && $fileOwnerUid !== $phpId['uid']);
    $cmd  = '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data<br>'
          . 'chmod 775 data<br>'
          . 'chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data/' . htmlspecialchars($dbFile) . '<br>'
          . 'chmod 664 data/' . htmlspecialchars($dbFile) . '</code>';
    if ($dirBad && $fileBad) {
        $title = 'Wrong ownership of data/ AND the database file (DB-WRITE)';
        $detail = 'Neither the directory nor the file is writable by the PHP user <b>' . htmlspecialchars($phpName)
            . '</b> (directory ' . nexera_fs_perms($dataDir) . ' ' . nexera_fs_owner($dataDir)
            . '; file ' . nexera_fs_perms($dbPath) . ' ' . nexera_fs_owner($dbPath)
            . '). PHP cannot repair this itself (chmod only works for the owner). Fix from SSH/terminal:<br>' . $cmd
            . '<br>On shared hosting without SSH: run the <b>repair</b> action below (works when data/ is group/world '
            . 'writable), or ask the host / use the control panel to set the owner.';
    } elseif ($dirBad) {
        $title = 'Wrong ownership/group on data/ (DB-WRITE)';
        $detail = 'The data directory is not writable by the PHP user <b>' . htmlspecialchars($phpName)
            . '</b> (directory ' . nexera_fs_perms($dataDir) . ' ' . nexera_fs_owner($dataDir)
            . ($dirOwnerWrong ? ' - owned by a different user' : ' - permissions too restrictive')
            . '). ' . ($dirOwnerWrong
                ? 'Fix ownership:' : 'Fix permissions (PHP already owns it):')
            . '<br>' . ($dirOwnerWrong
                ? '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data<br>chmod 775 data</code>'
                : '<code>chmod 775 data</code>');
    } elseif ($fileBad) {
        $title = 'Wrong ownership of the database FILE (DB-WRITE)';
        $detail = 'data/' . htmlspecialchars($dbFile) . ' is not writable by the PHP user <b>' . htmlspecialchars($phpName)
            . '</b> (' . nexera_fs_perms($dbPath) . ' ' . nexera_fs_owner($dbPath)
            . ($fileOwnerWrong ? ' - typically an FTP upload replaced the file' : '')
            . ') while the directory IS writable - this is repairable from PHP. Fix:<br>'
            . ($fileOwnerWrong
                ? '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' data/' . htmlspecialchars($dbFile) . '<br>chmod 664 data/' . htmlspecialchars($dbFile) . '</code>'
                : '<code>chmod 664 data/' . htmlspecialchars($dbFile) . '</code>')
            . '<br>Or simply run the <b>repair</b> action below (copy+rename restores PHP ownership, data preserved, backup kept).';
    } else {
        $title = 'Write test failed';
        $detail = 'SQLite could not write: ' . htmlspecialchars($writeProbe[2]) . '. See the log tail below.';
    }
    $verdicts[] = ['bad', $title, $detail];
    if (nexera_sqlite_header_journal($dbPath) === 'wal' || $journal === 'wal') {
        $verdicts[] = ['warn', 'Database is in WAL journal mode',
            'WAL requires write access to data/ even for READS - while permissions are broken the whole site is down. '
            . 'After fixing ownership, run <b>repair</b> below to convert the database to the classic rollback journal '
            . '(migrate.php does this too).'];
    }
} elseif ($schemaOk === false) {
    $verdicts[] = ['bad', 'Schema outdated (DB-SCHEMA)',
        'Missing: ' . htmlspecialchars(implode(', ', $schemaMissing)) . '. Run the migration (idempotent, preserves data):<br>'
        . '<code>migrate.php?key=YOUR_MIGRATE_KEY</code> (web) or <code>php migrate.php</code> (CLI).'];
} elseif ($journal === 'wal') {
    $verdicts[] = ['warn', 'Database is in WAL journal mode',
        'Everything works, but WAL needs write access to data/ even for reads - a future permission regression '
        . 'would take the whole site down. Optional hardening: run <b>repair</b> below or migrate.php to convert to the '
        . 'classic rollback journal.'];
}

// --- v2.7 session verdicts ----------------------------------------------------
if ($sessionProbeOk === false) {
    $verdicts[] = ['bad', 'PHP session storage is broken (SESSION-STORAGE)',
        'The server cannot store and re-read session data, so login and registration forms cannot be verified - '
        . 'every submission would fail (this is what the v2.7 app now reports honestly instead of "session expired"). '
        . 'Fix: make the session directory writable by the PHP user:<br>'
        . '<code>chown ' . htmlspecialchars($phpName) . ':' . htmlspecialchars($phpName) . ' '
        . htmlspecialchars($effectiveSave) . ' &amp;&amp; chmod 775 ' . htmlspecialchars($effectiveSave) . '</code>'
        . ' (or let the app keep using its private fallback directory listed above)'
        . ($sessionProbeErr ? '<br>Engine error: <code>' . htmlspecialchars($sessionProbeErr) . '</code>' : '')];
} elseif (!$spWritable && $sessionProbeOk === true) {
    $verdicts[] = ['warn', 'Default session.save_path not writable - app fallback in use',
        'The application transparently stores its sessions in a private fallback directory (works fine; this is '
        . 'also what the live register/login flow uses). Optional hardening: make the system session.save_path '
        . 'writable by the PHP user as well.'];
}
if (!$isCli && !$diagHttps) {
    $verdicts[] = ['warn', 'Site is served over plain HTTP',
        'Forms still work (HttpOnly + SameSite=Lax cookies function over HTTP, and v2.7 never forces Secure on HTTP), '
        . 'but installing a TLS certificate is strongly recommended: browsers flag the site as insecure and '
        . 'Secure cookies only engage automatically over HTTPS.'];
}

if (!$verdicts) {
    $verdicts[] = ['ok', 'No problems detected',
        'The database is healthy: driver OK, readable, writable (verified by a rolled-back write test), '
        . 'schema valid' . ($integrity === 'ok' ? ', integrity ok' : '') . '.'];
}

// ---------------------------------------------------------------------------
// Recovery actions (only on explicit POST + confirm, or CLI flags)
// ---------------------------------------------------------------------------
if ($action === 'repair' && $confirmed) {
    $actionLog[] = 'Running permission repair for ' . $dbPath;
    if (!file_exists($dbPath)) {
        $actionLog[] = '  -> database file does not exist; nothing to repair.';
        $actionLog[] = '     (a fresh database will be auto-created by the app when data/ is writable)';
    } else {
        // chmod attempts (only succeed when PHP owns the item)
        $dirOk = nexera_fs_make_writable(dirname($dbPath), true);
        $fileOk = nexera_fs_make_writable($dbPath, false);
        $actionLog[] = '  -> chmod 775/664 attempts: data dir writable=' . ($dirOk ? 'yes' : 'no')
            . ', db file writable=' . ($fileOk ? 'yes' : 'no')
            . ' (chmod only works when PHP owns the item - typical for suexec/suPHP hosting)';
        if (!$fileOk) {
            $repaired = nexera_db_repair_file($dbPath);
            $actionLog[] = '  -> copy+rename ownership repair: ' . ($repaired
                ? 'SUCCESS (file re-created, data preserved, backup kept)'
                : 'not possible (data/ not writable by PHP - fix ownership via SSH/control panel, see the diagnosis above)');
        }
        // Journal normalization (WAL -> classic rollback journal)
        if (file_exists($dbPath)) {
            $norm = nexera_normalize_journal_delete($dbPath);
            $actionLog[] = '  -> journal mode: ' . ($norm ? 'classic rollback journal (delete)' : 'left unchanged');
        }
    }
    clearstatcache();
    // Re-run the real write probe after repair
    $final = 'unknown';
    if (file_exists($dbPath) && $driverOk) {
        try {
            $p = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            list($ok2,,) = nexera_probe_sqlite_write($p);
            $final = $ok2 ? 'YES (verified by rolled-back write test)' : 'NO';
            $p = null;
        } catch (Throwable $e) {
            $final = 'NO (' . $e->getMessage() . ')';
        }
    }
    $actionLog[] = '  -> final state: SQLite can write = ' . $final;
} elseif ($action === 'deploy_template' && $confirmed) {
    $actionLog[] = 'Deploying clean template database';
    if (!$tplExists || !is_readable($template)) {
        $actionLog[] = '  -> FAILED: ' . ($tplExists ? 'template not readable' : 'template not shipped') . ' (' . $template . ')';
    } elseif (!is_dir(dirname($dbPath)) || !is_writable(dirname($dbPath))) {
        $actionLog[] = '  -> FAILED: data directory not writable - fix permissions first (action=repair).';
    } else {
        $stamp = date('Ymd-His');
        if (file_exists($dbPath) && @copy($dbPath, $dbPath . '.bak-' . $stamp)) {
            $actionLog[] = '  -> current database backed up to ' . basename($dbPath) . '.bak-' . $stamp;
        }
        if (@copy($template, $dbPath)) {
            @chmod($dbPath, 0664);
            foreach (['-wal', '-shm'] as $suffix) {
                if (file_exists($dbPath . $suffix)) {
                    @unlink($dbPath . $suffix);
                }
            }
            clearstatcache();
            $actionLog[] = '  -> SUCCESS: clean database deployed (' . nexera_fs_perms($dbPath) . ')';
            $actionLog[] = '  -> reload the site; then run migrate.php if you use a custom schema.';
        } else {
            $actionLog[] = '  -> FAILED: could not copy template into place.';
        }
    }
}

// ---------------------------------------------------------------------------
// Output
// ---------------------------------------------------------------------------
if ($isCli) {
    echo "NEXERA AFRICA - database health check (v2.3)\n";
    echo str_repeat('=', 64) . "\n";
    foreach ($rows as $r) {
        printf("  %-38s %s\n", $r[0] . ':', $r[1]);
    }
    echo "\nSESSIONS & COOKIES (login/register form verification):\n";
    foreach ($sessionRows as $r) {
        printf("  %-38s %s\n", $r[0] . ':', $r[1]);
    }
    echo "\nDIAGNOSIS:\n";
    foreach ($verdicts as $v) {
        echo '  [' . strtoupper($v[0]) . '] ' . $v[1] . "\n"
           . '        ' . strip_tags(str_replace(['<br>', '<code>', '</code>', '<b>', '</b>'], ['', '', '', '', ''], $v[2])) . "\n";
    }
    if ($actionLog) {
        echo "\nRecovery actions:\n";
        foreach ($actionLog as $line) {
            echo '  ' . $line . "\n";
        }
    }
    echo "\nLog tail (logs/php_errors.log):\n";
    if (is_readable($logFile)) {
        $tail = array_slice(file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -15);
        foreach ($tail as $line) {
            echo '  ' . $line . "\n";
        }
    } else {
        echo "  (not readable)\n";
    }
    if ($refLookup !== '') {
        echo "\nReference lookup ($refLookup):\n";
        if ($refMatches) {
            foreach ($refMatches as $line) {
                echo '  ' . $line . "\n";
            }
            if ($refKind !== null) {
                $pubCode = nexera_db_public_hint($refKind)[0];
                echo "  Classified kind: $refKind (public server code: $pubCode - the code shown on the public error page)\n  "
                    . nexera_db_failure_hint($refKind) . "\n";
            }
        } else {
            echo "  (no matching line found in logs/php_errors.log)\n";
        }
    }
    $healthy = ($pdoError === null && !$missingMods && $driverOk
        && $dirProbeOk && ($writeProbe === null || $writeProbe[0])
        && ($schemaOk !== false) && empty(array_filter($verdicts, fn($v) => $v[0] === 'bad')));
    exit($healthy ? 0 : 1);
}

// HTML report --------------------------------------------------------------
$statusColor = ['ok' => '#15803d', 'warn' => '#b45309', 'bad' => '#b91c1c', '' => '#111827'];
$statusIcon  = ['ok' => 'OK', 'warn' => 'CHECK', 'bad' => 'PROBLEM', '' => ''];
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Nexera Africa - DB health check</title>
<style>
  body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f8fafc;color:#111827;margin:0;padding:24px;}
  .wrap{max-width:860px;margin:0 auto;}
  h1{font-size:1.3rem;margin:0 0 4px;}
  h2{font-size:1.05rem;margin:26px 0 8px;border-bottom:2px solid #e2e8f0;padding-bottom:6px;}
  table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;}
  td,th{padding:8px 12px;font-size:.88rem;text-align:left;border-bottom:1px solid #eef2f7;vertical-align:top;}
  th{background:#f1f5f9;font-weight:600;}
  td:first-child{width:280px;color:#475569;}
  code{font-family:ui-monospace,monospace;background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:.85em;word-break:break-all;}
  .st{font-weight:700;}
  .log{background:#0f172a;color:#e2e8f0;padding:12px 14px;border-radius:8px;font-family:ui-monospace,monospace;font-size:.78rem;white-space:pre-wrap;max-height:300px;overflow-y:auto;}
  form{background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:14px;margin-top:10px;}
  button{background:#b45309;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:600;cursor:pointer;}
  button.danger{background:#b91c1c;}
  .note{color:#64748b;font-size:.8rem;margin-top:6px;}
  .verdict{border-radius:8px;padding:12px 16px;margin:8px 0;font-size:.9rem;line-height:1.5;}
  .verdict.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;}
  .verdict.warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e;}
  .verdict.bad{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;}
  .verdict strong{display:block;margin-bottom:4px;font-size:.95rem;}
</style>
</head>
<body>
<div class="wrap">
  <h1>Nexera Africa &mdash; Database Health Check <span style="color:#64748b;font-weight:400;">v2.3</span></h1>
  <p style="color:#64748b;font-size:.85rem;">Read-only report (the write test is isolated and always rolled back).
     Recovery actions require an explicit confirmation below.</p>

  <?php if ($refLookup !== ''): ?>
  <h2>Reference lookup &mdash; <code><?= htmlspecialchars($refLookup) ?></code></h2>
  <?php if ($refMatches): ?>
    <?php if ($refKind !== null): ?>
    <p style="font-size:.9rem;"><strong>Classified failure:</strong> <code><?= htmlspecialchars($refKind) ?></code>
      &mdash; public server code: <strong><?= htmlspecialchars(nexera_db_public_hint($refKind)[0]) ?></strong>
      (the code shown on the public error page)</p>
    <p style="color:#334155;font-size:.85rem;"><?= htmlspecialchars(nexera_db_failure_hint($refKind)) ?></p>
    <?php endif; ?>
  <div class="log"><?= htmlspecialchars(implode("\n", $refMatches)) ?></div>
  <?php else: ?>
  <p style="color:#b91c1c;font-size:.9rem;">No matching entry found in <code>logs/php_errors.log</code> for this reference.</p>
  <?php endif; ?>
  <?php endif; ?>

  <form method="get" action="db_check.php" style="margin-top:0;">
    <input type="hidden" name="key" value="<?= htmlspecialchars(isset($_GET['key']) ? (string) $_GET['key'] : '') ?>">
    <label style="font-size:.85rem;font-weight:600;">Decode an error reference (from the public error page):</label>
    <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;">
      <input name="ref" placeholder="NX-260913-150550-0a11dd" value="<?= htmlspecialchars($refLookup) ?>"
             style="flex:1;min-width:220px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-family:ui-monospace,monospace;">
      <button type="submit">Look up</button>
    </div>
  </form>

  <h2>Diagnosis</h2>
  <?php foreach ($verdicts as $v): ?>
  <div class="verdict <?= htmlspecialchars($v[0]) ?>">
    <strong><?= htmlspecialchars($v[1]) ?></strong>
    <?= $v[2] /* pre-escaped HTML built internally with htmlspecialchars on all dynamic values */ ?>
  </div>
  <?php endforeach; ?>

  <h2>Environment</h2>
  <table>
    <?php foreach (array_slice($rows, 0, 5) as $r): ?>
    <tr><td><?= htmlspecialchars($r[0]) ?></td><td><code><?= htmlspecialchars($r[1]) ?></code></td>
        <td class="st" style="color:<?= $statusColor[$r[2]] ?>;"><?= htmlspecialchars($statusIcon[$r[2]]) ?></td></tr>
    <?php endforeach; ?>
  </table>

  <h2>SQLite files, permissions &amp; probes</h2>
  <table>
    <?php foreach (array_slice($rows, 5) as $r): ?>
    <tr><td><?= htmlspecialchars($r[0]) ?></td><td><code><?= htmlspecialchars($r[1]) ?></code></td>
        <td class="st" style="color:<?= $statusColor[$r[2]] ?>;"><?= htmlspecialchars($statusIcon[$r[2]]) ?></td></tr>
    <?php endforeach; ?>
  </table>

  <h2>Sessions &amp; cookies (login / register verification)</h2>
  <table>
    <?php foreach ($sessionRows as $r): ?>
    <tr><td><?= htmlspecialchars($r[0]) ?></td><td><code><?= htmlspecialchars($r[1]) ?></code></td>
        <td class="st" style="color:<?= $statusColor[$r[2]] ?>;"><?= htmlspecialchars($statusIcon[$r[2]]) ?></td></tr>
    <?php endforeach; ?>
  </table>

  <?php if ($actionLog): ?>
  <h2>Recovery actions performed</h2>
  <div class="log"><?= htmlspecialchars(implode("\n", $actionLog)) ?></div>
  <?php endif; ?>

  <h2>Recovery actions available</h2>
  <form method="post">
    <input type="hidden" name="action" value="repair">
    <input type="hidden" name="key" value="<?= htmlspecialchars(isset($_GET['key']) ? $_GET['key'] : '') ?>">
    <strong>repair</strong> &mdash; fix ownership/permissions of data/ and nexera.db
    (chmod 775/664 attempts + copy+rename when PHP can + journal normalization to the classic
    rollback mode; data preserved, backup kept). Ends with a verified write test.<br><br>
    <label><input type="checkbox" name="confirm" value="yes" required> I confirm running the permission repair</label>
    <button type="submit">Run repair</button>
  </form>
  <form method="post">
    <input type="hidden" name="action" value="deploy_template">
    <input type="hidden" name="key" value="<?= htmlspecialchars(isset($_GET['key']) ? $_GET['key'] : '') ?>">
    <strong>deploy_template</strong> &mdash; back up the current database and deploy the clean
    <code>nexera.db.template</code>. <span style="color:#b91c1c;font-weight:600;">Current database
    contents are replaced</span> (a .bak- copy is kept). Use when the live file is corrupted.<br><br>
    <label><input type="checkbox" name="confirm" value="yes" required> I understand: current db will be backed up and replaced</label>
    <button type="submit" class="danger">Deploy template</button>
  </form>

  <h2>Recent database log (logs/php_errors.log)</h2>
  <?php if (is_readable($logFile)):
      $tail = array_slice(file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -20); ?>
  <div class="log"><?= htmlspecialchars(implode("\n", $tail) ?: '(empty)') ?></div>
  <?php else: ?>
  <p class="note">Log file not readable.</p>
  <?php endif; ?>

  <p class="note">Keep this URL private (it contains your MIGRATE_KEY). After fixing the problem,
  the public site should load normally. See DEPLOYMENT_GUIDE.md section
  "If the site shows 'We are experiencing technical difficulties'".</p>
</div>
</body>
</html>
