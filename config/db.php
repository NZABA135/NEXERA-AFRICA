<?php
/**
 * NEXERA AFRICA - SQLite Database Configuration (CANONICAL) v2.5
 * ------------------------------------------------------------------
 * This is the ONLY database bootstrap. Every page, API endpoint and admin
 * script must obtain its PDO connection from here.
 *
 *      config/env.php -> config/session.php -> PDO SQLite -> $db
 *
 * v2.5 CHANGES (guided self-service setup):
 *   - nexera_open_sqlite() and initializeDatabase() now live in the shared
 *     library (config/db_recovery.php) so the guided setup wizard
 *     (setup.php) uses EXACTLY the same connection + fresh-install code
 *     path as normal traffic - one schema, one behavior, no drift.
 *   - The DB-MISSING branch gains two safe auto-repair attempts before it
 *     gives up: (a) one chmod 0775 when PHP OWNS the data directory and
 *     only the mode is wrong, (b) a last-resort REAL SQLite open even
 *     when the PHP probe file could not be written (a few hardened
 *     hosts behave that way; the open attempt is the source of truth,
 *     the classification only describes a REAL failure).
 *   - Every DB-MISSING surface now points to setup.php (keyless wizard).
 *
 * v2.3 ARCHITECTURE (definitive production repair):
 *
 *   1. ONE deterministic database location:
 *        <application-root>/data/nexera.db
 *      (or the secure absolute path configured via DB_PATH in .env).
 *      The resolved location is written to the internal log. No relative
 *      path confusion, no temporary or alternative database files.
 *
 *   2. NORMAL REQUESTS ARE READ-ONLY AT BOOTSTRAP.
 *      The runtime never executes schema-maintenance writes: no
 *      journal-mode switching, no runtime schema synchronization. A
 *      plain page view works even when the database is read-only.
 *      Schema changes happen ONLY through the explicit migration
 *      process (migrate.php, key-gated + idempotent) or during a fresh
 *      install (when data/nexera.db does not exist yet).
 *
 *   3. TRUTHFUL FAILURE CLASSIFICATION (see config/db_recovery.php):
 *      DB-DRIVER / DB-MISSING / DB-CORRUPT / DB-WRITE / DB-LOCKED /
 *      DB-IO / DB-SCHEMA / DB-FAIL - the public hint always matches the
 *      real cause, with a reference ID that maps to a rich log line.
 *
 *   4. REAL CAPABILITY PROBES (not just is_writable()):
 *      - directory writes are probed by creating+removing a probe file;
 *      - SQLite writes are probed with an isolated, always-rolled-back
 *        transaction (BEGIN IMMEDIATE + CREATE TABLE + ROLLBACK) that
 *        never touches business data.
 *
 *   5. HONEST SELF-HEALING, never loops:
 *      - the copy+rename ownership repair runs ONLY when PHP can really
 *        perform it (writable directory), at most once per 5-minute
 *        cooldown window when it keeps failing;
 *      - when the PHP runtime user has no permission at all, the failure
 *        is reported as exactly that - no fake self-healing claims.
 *
 *   6. READ-ONLY DEGRADATION:
 *      when SQLite can be read but not written, public pages keep
 *      serving. State-changing operations call
 *      nexera_db_require_writable() and fail with the controlled error
 *      "Database is temporarily unavailable for this operation."
 *      Nothing ever pretends a registration/payment/order succeeded.
 *
 *   7. FRESH INSTALL is the ONLY automatic initialization path:
 *      data/nexera.db absent + writable data/ -> create, apply schema,
 *      verify, continue. The shipped nexera.db.template is deployed ONLY
 *      by an explicit administrator action (db_check.php) - ordinary
 *      startup NEVER replaces an existing database.
 *
 * Database: data/nexera.db (SQLite, classic rollback journal, foreign
 * keys ON, busy_timeout 5000ms).
 */

// 1) Central session bootstrap MUST run before anything else.
if (!defined('NEXERA_SESSION_LOADED')) {
    require_once __DIR__ . '/session.php';
}

// Shared recovery/classification/probe helpers (function definitions only).
require_once __DIR__ . '/db_recovery.php';

// v2.6: versioned migration registry (auto-run once per deployment by
// this bootstrap; migrate.php uses the same callables for explicit runs).
require_once __DIR__ . '/migrations.php';

// 2) Error display is never enabled in production; log instead.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// 3) THE deterministic database path (single source of truth).
$dataDir = defined('DB_PATH') && DB_PATH !== '' ? DB_PATH : (getenv('DB_PATH') ?: '');
$dbFile  = defined('DB_FILE') && DB_FILE !== '' ? DB_FILE : (getenv('DB_FILE') ?: 'nexera.db');

if ($dataDir === '') {
    $dataDir = dirname(__DIR__) . '/data';
} else {
    // Custom secure absolute path is intentional - record it internally.
    $dataDir = rtrim($dataDir, '/\\');
    error_log('[NEXERA DB] Custom DB_PATH in effect: ' . $dataDir);
}
// The file name may never carry path separators (no path confusion).
$dbFile = basename((string) $dbFile) ?: 'nexera.db';
$dbPath = rtrim($dataDir, '/\\') . '/' . $dbFile;
if (!defined('NEXERA_DB_PATH')) {
    define('NEXERA_DB_PATH', $dbPath);
}

// 4) Ensure the logs directory exists for error/security logging.
$logDir = dirname(__DIR__) . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
if (is_dir($logDir) && !is_writable($logDir)) {
    @chmod($logDir, 0775);
}
ini_set('error_log', $logDir . '/php_errors.log');

// 5) Driver availability is a hard prerequisite (DB-DRIVER otherwise).
if (!class_exists('PDO')
    || !in_array('sqlite', PDO::getAvailableDrivers(), true)
) {
    nexera_db_render_unavailable(nexera_db_error_id(), 'driver');
}

// (nexera_open_sqlite() and initializeDatabase() are defined in the shared
// library config/db_recovery.php since v2.5 - used identically by normal
// bootstrap, the guided setup wizard and the admin tools.)

$db = null;
$nexeraTableCount = 0;
$createdFresh = false;  // true only when THIS request created the db file

/**
 * Emit the controlled 503 (public page or JSON) after logging the full
 * context under a reference ID. $kind may be overridden with contextual
 * facts in $ctx (dir_writable / file_writable / wal_header / schema).
 */
function nexera_db_fail($kind, $message, array $ctx = [])
{
    $errorId = nexera_db_error_id();
    nexera_db_log_failure($errorId, $kind, $message, NEXERA_DB_PATH);
    nexera_db_render_unavailable($errorId, $kind, $ctx);
}

// ---------------------------------------------------------------------------
// 6) Connect.
// ---------------------------------------------------------------------------
if (!file_exists($dbPath)) {
    // ---- Fresh install decision (DB-MISSING vs auto-create) ----------
    // SQLite would create the file on open - only allow that when the
    // data directory is REALLY writable (probed, not guessed). Otherwise
    // report the true cause instead of a confusing "cannot open" error.
    // v2.4: the public hint distinguishes a MISSING data directory from
    // an existing-but-unwritable one (ctx dir_missing).
    // v2.5: before giving up, two SAFE repair attempts run (chmod 0775
    // when PHP owns the directory; last-resort real SQLite open), and
    // the failure surfaces point the owner to setup.php (guided wizard).
    list($dirOk, $dirErr) = nexera_probe_dir_writable($dataDir);
    if (!$dirOk && !is_dir($dataDir)) {
        // The directory itself is gone; try to (re)create it once.
        if (!@mkdir($dataDir, 0775, true)) {
            nexera_db_fail('missing', 'data directory does not exist and cannot be created',
                ['dir_writable' => false, 'dir_missing' => true]);
        }
        clearstatcache();
        list($dirOk, $dirErr) = nexera_probe_dir_writable($dataDir);
    }
    if (!$dirOk && is_dir($dataDir)) {
        // v2.5: the directory exists, PHP cannot write it - but if PHP
        // OWNS it and only the mode is wrong (strict FTP upload), one
        // safe chmod attempt to the documented production value (0775,
        // never 0777) fixes the whole outage right here.
        $myUid = nexera_php_process_uid();
        $dirOwner = @fileowner($dataDir);
        if ($myUid !== false && $dirOwner !== false && $dirOwner === $myUid
            && nexera_fs_make_writable($dataDir, true)
        ) {
            clearstatcache();
            list($dirOk, $dirErr) = nexera_probe_dir_writable($dataDir);
            if ($dirOk) {
                error_log('[NEXERA DB] data directory existed with a wrong mode - corrected to 0775 automatically (PHP owns the directory)');
            }
        }
    }
    if (!$dirOk) {
        // v2.5 LAST RESORT: attempt the REAL SQLite open anyway. The open
        // attempt is the source of truth - on a few hardened hosts the
        // PHP probe file cannot be written while SQLite CAN create the
        // database. If the open also fails, the classification below
        // reflects the real, current state (missing db + unwritable dir).
        try {
            list($db, $nexeraTableCount) = nexera_open_sqlite($dbPath);
            $createdFresh = true;
            error_log('[NEXERA DB] Database created although the PHP directory probe failed - real SQLite open succeeded');
        } catch (PDOException $e) {
            nexera_db_fail('missing', 'data directory not writable: ' . $dirErr
                . ' (SQLite: ' . $e->getMessage() . ')',
                ['dir_writable' => false, 'dir_missing' => !is_dir($dataDir)]);
        }
    }

    // Directory writable: let SQLite create the file, then initialize.
    if ($db === null) {
        try {
            list($db, $nexeraTableCount) = nexera_open_sqlite($dbPath);
            $createdFresh = true;
        } catch (PDOException $e) {
            nexera_db_fail(nexera_db_classify_error($e->getMessage()), $e->getMessage(), ['dir_writable' => true]);
        }
    }
} else {
    // ---- Existing database file ---------------------------------------
    $nexeraDbError = null;
    try {
        list($db, $nexeraTableCount) = nexera_open_sqlite($dbPath);
    } catch (PDOException $e) {
        $nexeraDbError = $e;
        $kind = nexera_db_classify_error($e->getMessage());
        $probe = nexera_probe_dir_writable($dataDir);
        $ctx   = [
            'dir_writable'  => $probe[0],
            'file_writable' => is_writable($dbPath),
            'wal_header'    => (nexera_sqlite_header_journal($dbPath) === 'wal'),
        ];

        if (in_array($kind, ['readonly', 'cantopen', 'ioerr', 'locked'], true)) {
            // --- ONE repair attempt, only when it can physically work:
            //     file exists, file not writable, directory REALLY
            //     writable, cooldown window respected. Corrupt files are
            //     never auto-replaced (template deploy = admin action).
            if ($kind !== 'locked'
                && file_exists($dbPath)
                && !is_writable($dbPath)
                && $ctx['dir_writable']
                && nexera_db_repair_cooldown_ok($dbPath)
            ) {
                error_log('[NEXERA DB] ' . ucfirst($kind) . ' failure with writable data dir - attempting one copy+rename self-heal for ' . $dbPath);
                if (nexera_db_repair_file($dbPath)) {
                    clearstatcache();
                    try {
                        list($db, $nexeraTableCount) = nexera_open_sqlite($dbPath);
                        $nexeraDbError = null;
                        error_log('[NEXERA DB] Connection re-established after self-heal');
                    } catch (PDOException $e2) {
                        $nexeraDbError = $e2;
                    }
                }
            }

            // --- Transient lock: one short retry ------------------------
            if ($db === null && nexera_db_classify_error($nexeraDbError ? $nexeraDbError->getMessage() : '') === 'locked') {
                usleep(300000); // 300ms
                try {
                    list($db, $nexeraTableCount) = nexera_open_sqlite($dbPath);
                    $nexeraDbError = null;
                } catch (PDOException $e3) {
                    $nexeraDbError = $e3;
                }
            }
        }

        if ($db === null || $nexeraDbError !== null) {
            $msg = $nexeraDbError instanceof Exception ? $nexeraDbError->getMessage() : $e->getMessage();
            nexera_db_fail(nexera_db_classify_error($msg), $msg, $ctx);
        }
    }

    // ---- PROACTIVE OWNERSHIP REPAIR (read-only open, broken writes) ---
    // The file opened for READS but is not writable while the directory
    // is: the classic FTP-ownership scenario. The copy+rename repair
    // restores full write access without changing data. Guarded by a
    // real directory probe + cooldown - never a repair loop.
    clearstatcache();
    if ($db !== null
        && file_exists($dbPath)
        && !is_writable($dbPath)
        && nexera_db_repair_cooldown_ok($dbPath)
    ) {
        list($dirReallyWritable,) = nexera_probe_dir_writable($dataDir);
        if ($dirReallyWritable) {
            error_log('[NEXERA DB] Database file is not writable (likely FTP ownership) - attempting one copy+rename self-heal');
            if (nexera_db_repair_file($dbPath)) {
                clearstatcache();
                try {
                    list($newDb, $newCount) = nexera_open_sqlite($dbPath);
                    // Switch to the repaired file. (The old connection
                    // pointed at the replaced inode; read-only.)
                    $db = $newDb;
                    $nexeraTableCount = $newCount;
                    error_log('[NEXERA DB] Connection re-established on the repaired database file (write access restored)');
                } catch (PDOException $e4) {
                    // Keep serving read-only on the original connection;
                    // the cooldown prevents a retry storm.
                    error_log('[NEXERA DB] Re-open after repair failed - continuing read-only: ' . $e4->getMessage());
                }
            }
        } else {
            error_log('[NEXERA DB] Read-only database detected and the data directory is NOT writable by PHP ('
                . nexera_php_identity_string() . ') - PHP cannot repair this; pages are served read-only '
                . 'and write operations will fail until ownership/permissions are fixed. See DEPLOYMENT_GUIDE.md.');
            @touch($dbPath . '.repair-failed'); // quiet the retry for the cooldown window
        }
    }
}

// ---------------------------------------------------------------------------
// 7) Initialization (ONLY for a fresh/empty database) or schema validation.
//    Normal requests NEVER perform schema-maintenance writes.
// ---------------------------------------------------------------------------
try {
    if ($nexeraTableCount === 0) {
        // Empty database (fresh install, or a 0-byte file). Initialization
        // is a WRITE operation - verify SQLite can really write first.
        list($writeOk, $writeKind, $writeMsg) = nexera_probe_sqlite_write($db);
        if (!$writeOk) {
            if ($createdFresh && @unlink($dbPath)) {
                // We created the file ourselves this request - remove the
                // unusable partial artifact so the next attempt is clean.
                clearstatcache();
                error_log('[NEXERA DB] Removed the freshly created (unwritable) database file');
                $db = null;
            }
            nexera_db_fail($writeKind ?: 'readonly',
                'empty database cannot be initialized (SQLite write probe failed: ' . $writeMsg . ')',
                ['dir_writable' => null, 'file_writable' => is_writable($dbPath)]);
        }

        initializeDatabase($db);
        list($schemaOk, $schemaMissing) = nexera_db_schema_check($db);
        if (!$schemaOk) {
            throw new PDOException('schema verification after initialization failed: ' . implode(', ', $schemaMissing));
        }
        error_log('[NEXERA DB] Auto-initialized fresh database at: ' . $dbPath
            . ' (classic rollback journal, schema verified)');
    } else {
        // -------------------------------------------------------------
        // v2.6: AUTOMATIC VERSIONED MIGRATION (once per deployment).
        // When this build expects a newer schema version than the
        // database has applied, migrate NOW - but only when SQLite can
        // really write (probed) and the migration lock is ours. On a
        // read-only database the migration is deferred honestly and the
        // contract check below decides whether pages keep serving.
        // After the one-time migration every request is a pure read
        // again: the version SELECT finds nothing pending.
        // Skipped entirely inside migrate.php (it applies the SAME
        // migrations itself and prints the verbose report).
        // -------------------------------------------------------------
        if (!defined('NEXERA_DB_ALLOW_SCHEMA_UPGRADE_PATH')) {
            nexera_migration_autorun($db, $dataDir, $logDir);
        }

        // Existing database with tables: READ-ONLY structural validation.
        list($schemaOk, $schemaMissing) = nexera_db_schema_check($db);
        if (!$schemaOk) {
            $detail = 'missing: ' . implode(', ', $schemaMissing);
            if (defined('NEXERA_DB_ALLOW_SCHEMA_UPGRADE_PATH')) {
                // migrate.php is running: let it proceed and fix the schema.
                $GLOBALS['nexeraDbSchemaMissing'] = $schemaMissing;
                error_log('[NEXERA DB] Schema outdated (migration tool context - proceeding): ' . $detail);
            } else {
                nexera_db_fail('schema', $detail, ['schema_missing' => $schemaMissing]);
            }
        }
    }
} catch (PDOException $e) {
    // e.g. initialization could not be completed.
    $errorId = nexera_db_error_id();
    nexera_db_log_failure($errorId, nexera_db_classify_error($e->getMessage()), 'schema init: ' . $e->getMessage(), $dbPath);
    nexera_db_render_unavailable($errorId, nexera_db_classify_error($e->getMessage()));
}

// ---------------------------------------------------------------------------
// 8) Connection ready. Expose capability helpers to the application.
// ---------------------------------------------------------------------------
if (!defined('NEXERA_DB_READY')) {
    define('NEXERA_DB_READY', true);
}
if (!defined('NEXERA_DB_SCHEMA_OK')) {
    define('NEXERA_DB_SCHEMA_OK', empty($GLOBALS['nexeraDbSchemaMissing']));
}

// Fast read-only hint (definitive when false: file or dir not writable).
// The REAL SQLite write probe runs lazily via nexera_db_readonly().
$nexeraDbReadonlyHint = (!is_writable($dbPath) || !is_writable($dataDir));
if ($nexeraDbReadonlyHint) {
    error_log('[NEXERA DB] Database opened READ-ONLY (file/dir not writable by ' . nexera_php_identity_string()
        . ') - pages are served; write operations will return a controlled error until fixed.');
}

/**
 * The one resolved database location (for logging/diagnostics).
 */
function nexera_db_path()
{
    return defined('NEXERA_DB_PATH') ? NEXERA_DB_PATH : '';
}

/**
 * Can SQLite really write? Lazy, cached, based on the isolated
 * BEGIN IMMEDIATE + CREATE TABLE + ROLLBACK probe (never touches data).
 */
function nexera_db_readonly()
{
    global $db, $nexeraDbReadonlyProbe, $nexeraDbReadonlyHint;
    if ($nexeraDbReadonlyProbe !== null) {
        return $nexeraDbReadonlyProbe;
    }
    if (!defined('NEXERA_DB_READY') || $db === null) {
        return true;
    }
    // Run the real probe once (is_writable() alone cannot detect journal
    // creation failures, locks, or full disks).
    list($ok, $kind, $msg) = nexera_probe_sqlite_write($db);
    $nexeraDbReadonlyProbe        = !$ok;
    $GLOBALS['nexeraDbProbeKind'] = $kind;
    $GLOBALS['nexeraDbProbeMsg']  = $msg;
    return $nexeraDbReadonlyProbe;
}

/**
 * Guard for EVERY state-changing operation (registration, payments,
 * listings, admin actions, chat, profile updates...). Returns TRUE when
 * the database is writable. When it is not, the failure is logged under
 * a fresh reference ID and FALSE is returned so the caller shows the
 * controlled error below - never a fake success.
 *
 *   if (!nexera_db_require_writable('registration')) { ...show error... }
 */
function nexera_db_require_writable($context = 'write')
{
    global $db, $nexeraDbWriteRef;
    if (!defined('NEXERA_DB_READY') || $db === null) {
        return false; // bootstrap already rendered the 503 page
    }
    if (!nexera_db_readonly()) {
        return true;
    }
    $errorId = nexera_db_error_id();
    $GLOBALS['nexeraDbWriteRef'] = $errorId;
    $kind = isset($GLOBALS['nexeraDbProbeKind']) && $GLOBALS['nexeraDbProbeKind']
        ? $GLOBALS['nexeraDbProbeKind'] : 'readonly';
    $msg  = isset($GLOBALS['nexeraDbProbeMsg']) ? $GLOBALS['nexeraDbProbeMsg'] : 'write probe failed';
    nexera_db_log_failure($errorId, $kind, 'write operation rejected (' . $context . '): ' . $msg, nexera_db_path());
    return false;
}

/**
 * The controlled user-facing sentence for rejected write operations,
 * with the reference ID for support (section 9 wording).
 */
function nexera_db_unavailable_note()
{
    $ref = isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : '';
    return 'Database is temporarily unavailable for this operation.'
        . ($ref !== '' ? ' (Reference: ' . $ref . ')' : '');
}

/**
 * JSON payload for rejected write operations in APIs.
 */
function nexera_db_unavailable_payload()
{
    $ref = isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : '';
    return [
        'error' => 'Database is temporarily unavailable for this operation.',
        'code'  => 'DB-WRITE',
        'ref'   => $ref,
    ];
}

