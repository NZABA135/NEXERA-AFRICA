<?php
/**
 * NEXERA AFRICA - Database Recovery Helpers (shared library) v2.5
 * ------------------------------------------------------------------
 * Pure helper functions used by ALL database consumers:
 *   - config/db.php      (read-only bootstrap + honest self-healing)
 *   - setup.php           (guided setup wizard - runs during the outage)
 *   - db_check.php       (admin diagnostic / manual recovery tool)
 *   - migrate.php        (explicit deployment-time schema migration)
 *
 * This file has NO side effects on its own: it defines functions only.
 * It must be safe to include from a page that has already produced
 * output, and safe for CLI usage. v2.5 moves nexera_open_sqlite() and
 * initializeDatabase() here so the guided setup wizard can create the
 * database with EXACTLY the same code path as a normal fresh install
 * (one source of truth for the schema, no duplicated SQL).
 *
 * v2.5 ADDITIONS (guided self-service setup):
 *   - every DB-MISSING surface (503 page, JSON error) now points the
 *     owner to setup.php: a keyless, self-completing wizard that shows
 *     the exact commands for THIS server and finishes the fix.
 *   - honest hosting guidance: on hosts where PHP is neither the owner
 *     nor in the group, mode 775 cannot work; the documented fallback
 *     is a hosting-panel/FTP chmod (the OWNER does it, never the code).
 *
 * v2.4 ADDITIONS (deploy-stability hardening):
 *   - NEXERA_BUILD stamp on EVERY 503 page / JSON error / CLI report:
 *     instantly exposes mixed-version deployments (older files left
 *     behind by a partial upload produce pages WITHOUT the stamp).
 *   - 503 pages auto-retry every 30 seconds: the moment the owner fixes
 *     permissions (or a transient lock clears) the site recovers by
 *     itself - no stale error page left open in a browser tab.
 *   - DB-MISSING now distinguishes "data folder does not exist" from
 *     "data folder exists but is not writable".
 *
 * v2.3 DESIGN PRINCIPLES (definitive production repair):
 *   1. TRUTHFUL CLASSIFICATION. Every failure maps to one stable public
 *      server code: DB-DRIVER / DB-MISSING / DB-CORRUPT / DB-WRITE /
 *      DB-LOCKED / DB-IO / DB-SCHEMA / DB-FAIL. The public hint always
 *      matches the real cause (e.g. a MISSING database in an unwritable
 *      folder is DB-MISSING, not DB-WRITE).
 *   2. REAL CAPABILITY PROBES, not just is_writable(). Directory writes
 *      are tested by creating+removing a probe file; SQLite writes are
 *      tested with an isolated, always-rolled-back transaction probe
 *      (BEGIN IMMEDIATE + CREATE TABLE + ROLLBACK) that never touches
 *      business data. Locks and read-only conditions are detected by
 *      the actual SQLite error.
 *   3. HONEST SELF-HEALING. PHP can only fix permissions it owns:
 *      - chmod works only on files PHP itself owns;
 *      - the copy+rename ownership repair works only when the DATA
 *        DIRECTORY is writable by PHP.
 *      When PHP has no permission at all, we say so clearly instead of
 *      looping. A cooldown flag (.repair-failed) keeps failed attempts
 *      quiet (one retry per 5 minutes maximum, never a request storm).
 *   4. NO 777. Automatic widening never sets 777/666; it only ever tries
 *      the documented production values (775 for directories, 664 for
 *      the database file). 777 is documented as an exceptional manual
 *      workaround for hosts where ownership cannot be arranged at all.
 *   5. ROLLBACK JOURNAL. The runtime never switches journal modes. WAL
 *      requires write access to data/ even for reads; the classic
 *      rollback (DELETE) journal lets public pages keep serving while
 *      the database is read-only. migrate.php / db_check.php normalize
 *      the journal to DELETE.
 */

if (defined('NEXERA_DB_RECOVERY_LOADED')) {
    return;
}
define('NEXERA_DB_RECOVERY_LOADED', true);

// Build stamp shown on every database error page / JSON error / report.
// Purpose: if ANY page ever renders WITHOUT this stamp, the deployment
// contains leftover files from an older package (partial upload / mixed
// versions) - re-upload the complete zip. This makes "the errors keep
// switching" caused by mixed deployments immediately visible.
if (!defined('NEXERA_BUILD')) {
    define('NEXERA_BUILD', 'v2.9');
}

/**
 * Classify a SQLite/PDO error message into a stable failure kind.
 * Kinds: driver | readonly | cantopen | corrupt | locked | ioerr |
 *        diskfull | missing | schema | unknown
 * 'missing' and 'schema' are decided from filesystem/schema state by the
 * callers (db.php / db_check.php), not from the SQLite message.
 */
function nexera_db_classify_error($message)
{
    $m = strtolower((string) $message);
    if (strpos($m, 'could not find driver') !== false) {
        return 'driver';
    }
    if (strpos($m, 'file is not a database') !== false
        || strpos($m, 'database disk image is malformed') !== false
        || strpos($m, 'file is encrypted') !== false
    ) {
        return 'corrupt';
    }
    if (strpos($m, 'database or disk is full') !== false) {
        return 'diskfull';
    }
    if (strpos($m, 'unable to open database file') !== false) {
        return 'cantopen';
    }
    if (strpos($m, 'readonly database') !== false
        || strpos($m, 'read-only database') !== false
        || strpos($m, 'attempt to write a readonly') !== false
    ) {
        return 'readonly';
    }
    if (strpos($m, 'database is locked') !== false
        || strpos($m, 'database table is locked') !== false
    ) {
        return 'locked';
    }
    if (strpos($m, 'disk i/o error') !== false) {
        return 'ioerr';
    }
    return 'unknown';
}

/**
 * PUBLIC-SAFE hint for the 503 error page (v2.3).
 *
 * Returns [code, html, ctx-out]:
 *   code - stable server code the owner can look up in DEPLOYMENT_GUIDE.md;
 *   html - one compact, actionable line (no paths, owners or raw errors).
 * $ctx optionally carries facts already probed by the caller so the hint
 * matches the REAL cause:
 *   dir_writable  (bool)  - actual probe of the data/ directory
 *   file_writable (bool)
 *   wal_header    (bool)  - the db file itself is in WAL format
 */
function nexera_db_public_hint($kind, array $ctx = [])
{
    $dirWritable  = isset($ctx['dir_writable']) ? (bool) $ctx['dir_writable'] : null;
    $fileWritable = isset($ctx['file_writable']) ? (bool) $ctx['file_writable'] : null;
    $walHeader    = !empty($ctx['wal_header']);

    switch ($kind) {
        case 'driver':
            return ['DB-DRIVER',
                'The PHP <code>pdo_sqlite</code> extension is disabled on this server. '
                . 'Enable it in your hosting panel (PHP Version &rarr; Extensions) or ask your host to enable it.'];

        case 'missing':
            if (!empty($ctx['dir_missing'])) {
                return ['DB-MISSING',
                    'The <code>data</code> folder does not exist and PHP could not create it. '
                    . 'Open <a href="setup.php"><b>setup.php</b></a> &mdash; the guided setup wizard that '
                    . 'shows the exact fix for this server &mdash; or re-upload the complete application '
                    . 'package (the <code>data</code> folder ships inside it) and give PHP write access to it '
                    . '(owner = the PHP user, mode <b>775</b>). The application will create the database '
                    . 'automatically. Details: DEPLOYMENT_GUIDE.md.'];
            }
            return ['DB-MISSING',
                'The database file does not exist and the server could not create it '
                . '(the <code>data</code> folder is not writable by PHP). Open '
                . '<a href="setup.php"><b>setup.php</b></a> for the guided fix &mdash; it shows the exact '
                . 'commands for this server and finishes the setup in about a minute. '
                . 'Manual fix: give PHP write access to the <code>data</code> folder (owner = the PHP user, '
                . 'mode <b>775</b>; on hosts where that is not possible, a hosting-panel <b>777</b> on the '
                . '<code>data</code> folder also works), then reload &mdash; the application will create the '
                . 'database automatically. Details: DEPLOYMENT_GUIDE.md.'];

        case 'corrupt':
            return ['DB-CORRUPT',
                'The database file is damaged (often an interrupted or ASCII-mode upload). '
                . 'Open <code>db_check.php</code> and use the &ldquo;deploy clean template&rdquo; '
                . 'recovery action to restore it (a backup of the broken file is kept). '
                . 'Details: DEPLOYMENT_GUIDE.md.'];

        case 'schema':
            return ['DB-SCHEMA',
                'The database schema needs a one-time update. The site administrator should open '
                . '<code>migrate.php</code> with the migration key (or run <code>php migrate.php</code> '
                . 'from a terminal). This is safe, idempotent and preserves all data. '
                . 'Details: DEPLOYMENT_GUIDE.md.'];

        case 'locked':
            return ['DB-LOCKED',
                'The database is busy serving another request. Please retry in a few seconds.'];

        case 'diskfull':
        case 'ioerr':
            return ['DB-IO',
                'A disk or storage problem occurred (the disk may be full, or the storage where the '
                . 'database lives failed). Free up space or contact your hosting provider.'];

        case 'readonly':
        case 'cantopen':
            $extra = '';
            if ($walHeader) {
                $extra = ' This database uses the WAL journal, which requires write access to the '
                    . '<code>data</code> folder even for reading. After fixing permissions, open '
                    . '<code>db_check.php</code> and run &ldquo;repair&rdquo; to convert it to the classic journal.';
            }
            if ($dirWritable === false) {
                return ['DB-WRITE',
                    'The server cannot write to the database <b>folder</b>: the PHP runtime user has no '
                    . 'write permission on <code>data/</code>. Fix: make the PHP user the owner of the '
                    . '<code>data</code> folder with mode <b>775</b> (see DEPLOYMENT_GUIDE.md, '
                    . '&ldquo;Fix your live server&rdquo;), then reload.' . $extra];
            }
            if ($fileWritable === false) {
                return ['DB-WRITE',
                    'The database <b>file</b> exists but PHP cannot write it (typically an FTP upload '
                    . 'replaced the file and it is now owned by the FTP user). Fix: owner = PHP user, '
                    . 'mode <b>664</b> on the file, or open <code>db_check.php</code> and run '
                    . '&ldquo;repair&rdquo;, then reload.' . $extra];
            }
            return ['DB-WRITE',
                'The server cannot write to the database folder/file. Set the <code>data</code> folder to '
                . '<b>775</b> and the database file to <b>664</b>, both owned by the PHP runtime user, then '
                . 'reload. Step-by-step: DEPLOYMENT_GUIDE.md, section &ldquo;5-minute fix&rdquo;.' . $extra];

        default:
            return ['DB-FAIL',
                'An unexpected database error occurred. The administrator can find the exact '
                . 'cause in <code>logs/php_errors.log</code> under this reference ID.'];
    }
}

/**
 * Human explanation for a failure kind (admin-only, never public).
 */
function nexera_db_failure_hint($kind)
{
    switch ($kind) {
        case 'driver':
            return 'The PHP pdo_sqlite extension is not enabled on this server. '
                 . 'Enable it in the hosting panel (Select PHP Version / Extensions) or ask the host.';
        case 'missing':
            return 'The database file is absent and data/ is not writable by the PHP user, so it cannot '
                 . 'be created. Fix ownership/permissions of data/ (chown <php-user>, chmod 775). Once '
                 . 'writable, the next page load creates and initializes the database automatically.';
        case 'readonly':
            return 'The database FILE exists but the PHP/web-server user cannot write to it. '
                 . 'This is the classic FTP-upload problem: uploaded files are owned by the FTP user. '
                 . 'Fix: make data/ writable AND run db_check.php?action=repair, or in a terminal: '
                 . 'chown <php-user> data/nexera.db && chmod 664 data/nexera.db';
        case 'cantopen':
            return 'SQLite cannot open the database file. Usual causes: the data/ directory does not '
                 . 'exist or the PHP/web-server user has no WRITE permission on it (SQLite must create '
                 . 'journal files there), or the db file itself is missing/unreadable. '
                 . 'Fix: chown <php-user> data; chmod 775 data; ensure data/nexera.db exists, is owned '
                 . 'by <php-user> and is readable.';
        case 'corrupt':
            return 'The database file is not a valid SQLite database. Typical cause: the .db file was '
                 . 'uploaded via FTP in ASCII mode or the upload was interrupted. Fix: re-upload '
                 . 'data/nexera.db in BINARY mode, or use db_check.php to deploy the clean '
                 . 'data/nexera.db.template (a backup of the broken file is kept automatically).';
        case 'locked':
            return 'The database is locked by another process. This is normally transient - retry. '
                 . 'If it persists, another long-running process holds the db; restart PHP/web server.';
        case 'ioerr':
            return 'A disk I/O error occurred (sometimes a read-only WAL-mode file, sometimes failing '
                 . 'storage). Run db_check.php?action=repair to rebuild file ownership and normalize the '
                 . 'journal, or restore write permissions / check the disk.';
        case 'diskfull':
            return 'The database or the disk is full. Free space on the partition that hosts data/ '
                 . '(db_check.php shows free disk space), then retry.';
        case 'schema':
            return 'The database schema is incomplete or outdated (missing tables/columns/indexes from '
                 . 'the security upgrade). Run migrate.php (web: ?key=MIGRATE_KEY, CLI: php migrate.php) '
                 . '- it is idempotent and preserves all data.';
        default:
            return 'Unclassified database failure - see logs/php_errors.log for the exact message.';
    }
}

/**
 * Octal permission string for logging ("0755"), or "-" when unknown.
 */
function nexera_fs_perms($path)
{
    clearstatcache();
    $p = @fileperms($path);
    return $p === false ? '-' : sprintf('%04o', $p & 07777);
}

/**
 * Owner info for logging ("uid=33 gid=33"), resolved to a NAME when posix
 * is available ("33:33 (www-data)").
 */
function nexera_fs_owner($path)
{
    clearstatcache();
    $uid = @fileowner($path);
    $gid = @filegroup($path);
    $name = '';
    if (function_exists('posix_getpwuid') && $uid !== false) {
        $pw = @posix_getpwuid($uid);
        if (is_array($pw) && isset($pw['name'])) {
            $name = ' (' . $pw['name'] . ')';
        }
    }
    return 'uid=' . ($uid === false ? '?' : (string) $uid)
         . ' gid=' . ($gid === false ? '?' : (string) $gid) . $name;
}

/**
 * Identity of the PHP runtime user (the user that must own data/ and
 * nexera.db for writes to work). Returns an array; safe everywhere.
 */
function nexera_php_identity()
{
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : (function_exists('getmyuid') ? getmyuid() : false);
    $gid = function_exists('posix_getegid') ? posix_getegid() : (function_exists('getmygid') ? getmygid() : false);
    $name = '?';
    if ($uid !== false && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid($uid);
        if (is_array($pw) && isset($pw['name'])) {
            $name = $pw['name'];
        }
    }
    if ($name === '?') {
        $name = function_exists('get_current_user') ? (string) get_current_user() : '?';
    }
    return [
        'uid'  => $uid,
        'gid'  => $gid,
        'name' => $name,
        'sapi' => PHP_SAPI,
    ];
}

/**
 * One-line identity string for logs: "www-data (uid=33 gid=33, apache2handler)".
 */
function nexera_php_identity_string()
{
    $i = nexera_php_identity();
    return $i['name'] . ' (uid=' . ($i['uid'] === false ? '?' : $i['uid'])
         . ' gid=' . ($i['gid'] === false ? '?' : $i['gid']) . ', ' . $i['sapi'] . ')';
}

/**
 * v2.5: the uid of the PHP PROCESS (the user that actually runs chmod /
 * creates files). posix_geteuid() first; getmyuid() only as a fallback
 * because under mod_php it returns the SCRIPT OWNER's uid (typically the
 * FTP user that uploaded the files), which is NOT the process identity.
 */
function nexera_php_process_uid()
{
    if (function_exists('posix_geteuid')) {
        $u = posix_geteuid();
        if ($u !== false) {
            return (int) $u;
        }
    }
    return function_exists('getmyuid') ? getmyuid() : false;
}

/**
 * Short unique error reference (safe to show publicly; correlates with a
 * detailed log line).
 */
function nexera_db_error_id()
{
    try {
        $rand = substr(bin2hex(random_bytes(4)), 0, 6);
    } catch (Throwable $e) {
        $rand = str_pad(dechex(mt_rand(0, 0xFFFFFF)), 6, '0', STR_PAD_LEFT);
    }
    return 'NX-' . date('ymd-His') . '-' . $rand;
}

/**
 * Journal mode recorded in the db FILE HEADER (bytes 18/19: 1=classic,
 * 2=WAL). Read-only and reliable even when SQLite itself cannot open the
 * file - used to explain why a WAL database cannot even be READ when
 * data/ is unwritable.
 */
function nexera_sqlite_header_journal($path)
{
    if (!is_file($path) || !is_readable($path)) {
        return '?';
    }
    $h = @file_get_contents($path, false, null, 0, 20);
    if (!is_string($h) || strlen($h) < 20) {
        return '?';
    }
    $w = ord($h[18]);
    $r = ord($h[19]);
    if ($w === 2 && $r === 2) {
        return 'wal';
    }
    if ($w === 1 && $r === 1) {
        return 'delete';
    }
    return '?';
}

/**
 * ACTUAL directory-write probe: creates and removes a tiny uniquely named
 * probe file. More truthful than is_writable() (which can be defeated by
 * ACLs/mount options). Always cleans up after itself.
 * Returns [ok(bool), error(string)].
 */
function nexera_probe_dir_writable($dir)
{
    if (!is_dir($dir)) {
        return [false, 'directory does not exist'];
    }
    $probe = rtrim($dir, '/\\') . '/.write-probe-' . uniqid();
    if (@file_put_contents($probe, 'ok') === false) {
        $err = error_get_last();
        return [false, is_array($err) ? (string) ($err['message'] ?? 'write failed') : 'write failed'];
    }
    @unlink($probe);
    return [true, ''];
}

/**
 * SAFE SQLite write probe (never modifies business data):
 *   BEGIN IMMEDIATE -> CREATE TABLE <random> -> ROLLBACK
 * DDL is transactional in SQLite, so the ROLLBACK removes the probe table
 * and leaves the database byte-identical. The attempt proves whether
 * SQLite can really write (journal creation in data/, page writes into
 * the file) and surfaces locks / read-only conditions with the REAL
 * SQLite error. Returns [ok(bool), kind(string|null), message(string)].
 */
function nexera_probe_sqlite_write($db)
{
    try {
        $db->exec('BEGIN IMMEDIATE');
    } catch (PDOException $e) {
        return [false, nexera_db_classify_error($e->getMessage()), $e->getMessage()];
    }
    $table = '_nexera_write_probe_' . mt_rand(100000, 999999);
    try {
        $db->exec('CREATE TABLE "' . $table . '" (probe INTEGER)');
    } catch (PDOException $e) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $t) { /* nothing to roll back */ }
        return [false, nexera_db_classify_error($e->getMessage()), $e->getMessage()];
    }
    try {
        $db->exec('ROLLBACK');
    } catch (PDOException $e) {
        return [false, 'unknown', $e->getMessage()];
    }
    return [true, null, ''];
}

/**
 * The schema contract the application requires at RUNTIME (checked
 * READ-ONLY on every bootstrap; changes are applied ONLY by migrate.php
 * or by fresh-install initialization). Used by db.php, migrate.php and
 * db_check.php so all three agree on one definition.
 */
function nexera_db_schema_requirements()
{
    return [
        'tables' => [
            'users', 'categories', 'products', 'product_images', 'images',
            'listings', 'pi_payments', 'orders', 'messages',
        ],
        // 'payments' is a legacy table kept for compatibility - NOT required.
        'columns' => [
            'users'       => ['pi_uid', 'pi_username'],
            'pi_payments' => ['user_id', 'item_type', 'item_id'],
        ],
        // Uniqueness guarantees behind payment idempotency.
        'indexes' => [
            'idx_pi_payments_payment_id_unique',
            'idx_pi_payments_txid_unique',
            'idx_orders_pi_payment_unique',
        ],
    ];
}

/**
 * READ-ONLY structural schema validation.
 * Returns [ok(bool), missing(array of human-readable strings)].
 * Never writes, never throws.
 */
function nexera_db_schema_check($db)
{
    $missing = [];
    $req = nexera_db_schema_requirements();

    $present = [];
    try {
        $q = $db->query("SELECT name FROM sqlite_master WHERE type='table'");
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $present[$row['name']] = true;
        }
    } catch (Throwable $e) {
        return [false, ['schema unreadable: ' . $e->getMessage()]];
    }

    foreach ($req['tables'] as $t) {
        if (!isset($present[$t])) {
            $missing[] = "table {$t}";
        }
    }

    foreach ($req['columns'] as $table => $cols) {
        if (!isset($present[$table])) {
            continue; // already reported as a missing table
        }
        $existing = [];
        try {
            $q = $db->query("PRAGMA table_info({$table})");
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $existing[$row['name']] = true;
            }
        } catch (Throwable $e) {
            $missing[] = "columns of {$table} unreadable";
            continue;
        }
        foreach ($cols as $c) {
            if (!isset($existing[$c])) {
                $missing[] = "column {$table}.{$c}";
            }
        }
    }

    if (!$missing) {
        try {
            $q = $db->query("SELECT name FROM sqlite_master WHERE type='index'");
            $idx = [];
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $idx[$row['name']] = true;
            }
            foreach ($req['indexes'] as $i) {
                if (!isset($idx[$i])) {
                    $missing[] = "index {$i}";
                }
            }
        } catch (Throwable $e) {
            $missing[] = 'index catalog unreadable';
        }
    }

    return [empty($missing), $missing];
}

/**
 * Best-effort permission widening - LIMITED TO THE DOCUMENTED PRODUCTION
 * VALUES (775 for directories, 664 for files). Never 777/666: chmod only
 * succeeds for the owner anyway, and world-writable database files are a
 * hosting security hole. Returns TRUE if $path became writable.
 */
function nexera_fs_make_writable($path, $isDir)
{
    if (!file_exists($path) || is_writable($path)) {
        return is_writable($path);
    }
    $mode = $isDir ? 0775 : 0664;
    if (@chmod($path, $mode)) {
        clearstatcache();
        if (is_writable($path)) {
            error_log('[NEXERA DB] Permission set: ' . $path . ' -> ' . sprintf('%04o', $mode)
                . ' (PHP owns this item)');
            return true;
        }
    }
    clearstatcache();
    return is_writable($path);
}

/**
 * Keep at most $keep newest backups of the form <db>.bak-*.
 */
function nexera_db_prune_backups($dbPath, $keep = 5)
{
    $backups = glob($dbPath . '.bak-*');
    if (!is_array($backups) || count($backups) <= $keep) {
        return;
    }
    sort($backups); // timestamped names sort chronologically
    $drop = count($backups) - $keep;
    for ($i = 0; $i < $drop; $i++) {
        @unlink($backups[$i]);
    }
}

/**
 * COPY+RENAME ownership repair (the one repair that genuinely works when
 * a wrong-owner FILE meets a writable DIRECTORY).
 *
 * Preconditions: $dbPath exists and the DIRECTORY is writable by PHP
 * (checked with the real probe). What it does:
 *   1. Keep a timestamped backup: data/nexera.db.bak-YYYYmmdd-HHMMSS
 *      (plus the -wal companion if present).
 *   2. Copy the db to a temp name - the copy is OWNED by the PHP user.
 *   3. chmod 0664, then rename() over the original. rename() needs write
 *      permission on the DIRECTORY only, so this replaces an FTP-owned
 *      file with a PHP-owned copy with IDENTICAL content.
 *   4. Move a matching -wal file along (if any), remove the transient
 *      -shm, then NORMALIZE THE JOURNAL to the classic rollback mode so
 *      future permission problems degrade to read-only instead of
 *      taking the whole site down.
 *
 * A failed attempt records a cooldown flag; nexera_db_repair_cooldown_ok()
 * keeps the bootstrap from retrying more than once per window. Returns
 * TRUE on success. If the DIRECTORY is not writable this returns FALSE
 * immediately - PHP cannot fix that situation and says so in the log.
 */
function nexera_db_repair_file($dbPath)
{
    $dir = dirname($dbPath);
    list($dirWritable) = nexera_probe_dir_writable($dir);
    if (!is_dir($dir) || !$dirWritable || !file_exists($dbPath)) {
        error_log('[NEXERA DB] Repair not possible from PHP: data directory is not writable by the '
            . 'PHP user (' . nexera_php_identity_string() . ') - fix ownership on the server '
            . '(chown) or via the hosting control panel. See DEPLOYMENT_GUIDE.md.');
        return false;
    }

    $stamp     = date('Ymd-His');
    $backup    = $dbPath . '.bak-' . $stamp;
    $tmp       = $dbPath . '.repair-' . uniqid();
    $walPath   = $dbPath . '-wal';
    $shmPath   = $dbPath . '-shm';
    $tmpWal    = $tmp . '-wal';
    $failFlag  = $dbPath . '.repair-failed';

    // 1) Backup the original (best effort - repair continues without it).
    $backupOk = @copy($dbPath, $backup);
    if (!$backupOk) {
        error_log('[NEXERA DB] Repair: could not create backup ' . $backup . ' (continuing)');
    }
    if (file_exists($walPath)) {
        @copy($walPath, $backup . '-wal');
    }

    // 2) Copy the db to a temp name (PHP becomes the owner).
    if (!@copy($dbPath, $tmp)) {
        error_log('[NEXERA DB] Repair failed: cannot copy ' . $dbPath . ' to ' . $tmp);
        @touch($failFlag);
        return false;
    }
    @chmod($tmp, 0664);

    // Companion -wal file must move together with the db.
    $hadWal = file_exists($walPath);
    if ($hadWal && !@copy($walPath, $tmpWal)) {
        @unlink($tmp);
        error_log('[NEXERA DB] Repair failed: cannot copy WAL file');
        @touch($failFlag);
        return false;
    }

    // 3) Atomic-ish swap.
    if (!@rename($tmp, $dbPath)) {
        @unlink($tmp);
        @unlink($tmpWal);
        error_log('[NEXERA DB] Repair failed: cannot rename over ' . $dbPath);
        @touch($failFlag);
        return false;
    }
    if ($hadWal) {
        @rename($tmpWal, $walPath);
    }
    // -shm is transient shared-memory state; always safe to discard.
    if (file_exists($shmPath)) {
        @unlink($shmPath);
    }

    // 4) Normalize the journal to the classic rollback mode (best effort).
    nexera_normalize_journal_delete($dbPath);

    clearstatcache();
    @unlink($failFlag); // repair succeeded - clear the cooldown flag
    error_log('[NEXERA DB] Self-heal successful: database file re-created via copy+rename'
        . ' (ownership now ' . nexera_fs_owner($dbPath) . ', data preserved'
        . ($backupOk ? ', backup: ' . basename($backup) : '') . ')');
    nexera_db_prune_backups($dbPath);
    return true;
}

/**
 * Convert a WAL-mode database back to the classic rollback journal so
 * that read-only permission regressions degrade gracefully (WAL needs
 * write access to data/ even for reads). Safe no-op when already in
 * DELETE mode or when no write access exists. Returns TRUE when the
 * database is (now) in DELETE mode.
 */
function nexera_normalize_journal_delete($dbPath)
{
    if (nexera_sqlite_header_journal($dbPath) !== 'wal') {
        return true; // already classic journal
    }
    if (!is_writable($dbPath)) {
        return false;
    }
    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        try {
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (Throwable $e) {
            // checkpoint needs the -wal; try the conversion anyway
        }
        $mode = strtolower((string) $pdo->query('PRAGMA journal_mode = DELETE')->fetchColumn());
        $pdo = null;
        if ($mode === 'delete') {
            error_log('[NEXERA DB] Journal normalized: WAL -> classic rollback journal (' . basename($dbPath) . ')');
            foreach (['-wal', '-shm'] as $sfx) {
                if (file_exists($dbPath . $sfx)) {
                    @unlink($dbPath . $sfx);
                }
            }
            return true;
        }
        return false;
    } catch (Throwable $e) {
        error_log('[NEXERA DB] Journal normalization skipped: ' . $e->getMessage());
        return false;
    }
}

/**
 * Cooldown gate for repair attempts: TRUE when a repair may be attempted
 * (no recent failure). One automatic attempt per 5 minutes at most - the
 * bootstrap never loops on an environment PHP cannot fix.
 */
function nexera_db_repair_cooldown_ok($dbPath, $seconds = 300)
{
    $flag = $dbPath . '.repair-failed';
    if (!file_exists($flag)) {
        return true;
    }
    $t = @filemtime($flag);
    return ($t === false || (time() - $t) >= $seconds);
}

/**
 * Rich, single-line diagnostic for the log (the administrator's primary
 * debugging tool when the public page only shows an error ID). Includes
 * the resolved database location, real probe results, owners, PHP
 * identity, journal format and free disk space.
 */
function nexera_db_log_failure($errorId, $kind, $message, $dbPath)
{
    $dir = dirname($dbPath);
    list($dirWritable, $dirErr) = nexera_probe_dir_writable($dir);
    $fileExists   = file_exists($dbPath);
    $fileReadable = $fileExists ? (is_readable($dbPath) ? 'yes' : 'no') : '-';
    $fileWritable = $fileExists ? (is_writable($dbPath) ? 'yes' : 'no') : '-';
    $journal      = $fileExists ? nexera_sqlite_header_journal($dbPath) : '?';
    $free         = (function_exists('disk_free_space') && is_dir($dir))
        ? @disk_free_space($dir) : false;

    error_log('[NEXERA DB] FAIL ' . $errorId . ' [' . $kind . '] ' . $message
        . ' | db=' . $dbPath
        . ' | file_exists=' . ($fileExists ? 'yes' : 'no')
        . ' | file_readable=' . $fileReadable
        . ' | file_writable=' . $fileWritable
        . ' | file_perms=' . nexera_fs_perms($dbPath)
        . ' | file_owner=' . nexera_fs_owner($dbPath)
        . ' | dir_perms=' . nexera_fs_perms($dir)
        . ' | dir_owner=' . nexera_fs_owner($dir)
        . ' | dir_writable_probe=' . ($dirWritable ? 'yes' : 'no' . ($dirErr ? ' (' . $dirErr . ')' : ''))
        . ' | journal_header=' . $journal
        . ' | php_user=' . nexera_php_identity_string()
        . ' | disk_free=' . ($free === false ? '?' : sprintf('%.1fMB', $free / 1048576))
        . ' | hint: ' . nexera_db_failure_hint($kind));
}

/**
 * Render the controlled 503 "service unavailable" page (HTML) or JSON
 * error body, with the public server code + one-line fix + reference ID.
 * Used by config/db.php for connection failures and by
 * nexera_db_require_writable() for write-operation failures. Never leaks
 * paths, owners, permissions or raw error text to the public.
 */
function nexera_db_render_unavailable($errorId, $kind, array $ctx = [], $publicMessage = null)
{
    list($pubCode, $pubHintHtml) = nexera_db_public_hint($kind, $ctx);
    $message = $publicMessage !== null
        ? $publicMessage
        : 'Database temporarily unavailable. Please try again in a moment.';

    $isCli     = (PHP_SAPI === 'cli');
    $isApiCall = !$isCli && (
        strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false
        || strpos($_SERVER['REQUEST_URI'] ?? '', 'pi_payment') !== false
        || (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json')
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
    );

    if ($isCli) {
        fwrite(STDERR, '[NEXERA DB] FAIL ' . $errorId . ' [' . $kind . '/' . $pubCode . '] '
            . 'Database unavailable. Fix: ' . strip_tags(str_replace(['<code>', '</code>', '<b>', '</b>'], '', $pubHintHtml))
            . ' [build ' . NEXERA_BUILD . ']' . PHP_EOL);
        exit(1);
    }

    http_response_code(503);
    // Transient conditions (locks, permission fixes applied by the owner,
    // disk space freed) clear without code changes: the page re-checks
    // itself every 30 seconds so the site recovers the moment the cause
    // is resolved (no stale error tab, no manual refreshing needed).
    if ($isApiCall) {
        header('Content-Type: application/json; charset=utf-8');
        header('Retry-After: 30');
        $payload = [
            'error'   => $message,
            'code'    => $pubCode,
            'ref'     => $errorId,
            'build'   => NEXERA_BUILD,
        ];
        // v2.5: DB-MISSING answers get the guided setup wizard URL (public,
        // keyless, self-completing) so API consumers can surface it too.
        if ($pubCode === 'DB-MISSING') {
            $payload['setup'] = 'setup.php';
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $debug = (defined('APP_DEBUG') && APP_DEBUG)
        ? '<p style="color:#b45309;font-size:.85rem;max-width:520px;margin:12px auto;font-family:monospace;">'
          . 'Debug (' . htmlspecialchars($kind . '/' . $pubCode) . ')</p>'
        : '';
    $hint = '<div style="max-width:560px;margin:14px auto;padding:10px 14px;border:1px solid #fcd34d;'
          . 'background:#fffbeb;border-radius:6px;font-size:.8rem;color:#92400e;text-align:left;">'
          . '<strong>Server code: ' . $pubCode . '</strong> &mdash; ' . $pubHintHtml . '</div>';
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">'
       . '<meta http-equiv="refresh" content="30">'
       . '<title>Service unavailable (' . htmlspecialchars($pubCode) . ')</title></head>'
       . '<body style="font-family:sans-serif;text-align:center;padding:60px;">'
       . '<h2>We are experiencing technical difficulties.</h2>'
       . '<p>' . htmlspecialchars($message) . '</p>'
       . $hint
       . $debug
       . '<p style="color:#9ca3af;font-size:.75rem;">Reference: ' . htmlspecialchars($errorId)
       . ' &middot; Build: ' . htmlspecialchars(NEXERA_BUILD)
       . ' &middot; This page re-checks automatically every 30 seconds.</p>'
       . '</body></html>';
    exit;
}

/* ====================================================================
 * SHARED CONNECTION + FRESH-INSTALL SCHEMA (moved to the library in
 * v2.5 so config/db.php, setup.php, db_check.php and migrate.php all
 * use EXACTLY the same code path - one source of truth).
 * ==================================================================== */

/**
 * Open the SQLite connection. NO journal-mode statement is ever executed
 * here (the database keeps whatever journal it has; WAL databases are
 * normalized to the classic journal only by migrate.php / db_check.php).
 * busy_timeout and foreign_keys are pure connection settings.
 * Throws PDOException ONLY when the database cannot be READ.
 * Returns [$pdo, $tableCount].
 */
function nexera_open_sqlite($dbPath)
{
    $db = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_PERSISTENT         => false,
    ]);

    try {
        $db->exec('PRAGMA busy_timeout = 5000');
    } catch (PDOException $e) {
        error_log('[NEXERA DB] Warning: busy_timeout not applied: ' . $e->getMessage());
    }
    try {
        $db->exec('PRAGMA foreign_keys = ON');
    } catch (PDOException $e) {
        error_log('[NEXERA DB] Warning: foreign_keys not applied: ' . $e->getMessage());
    }

    // Sanity read - detects "file is not a database" (corrupt upload) and
    // WAL databases that cannot be read at all without write access.
    $count = $db->query(
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
    )->fetchColumn();

    return [$db, (int) $count];
}

/**
 * Initialize the full database schema (fresh install ONLY - the ONLY
 * automatic write path, run exclusively when the file was just created
 * or is empty, by config/db.php or by the guided setup wizard).
 * Schema maintenance on existing databases is performed by migrate.php
 * only. Identical semantics for every caller (one source of truth).
 */
function initializeDatabase(PDO $db)
{
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        email TEXT NOT NULL UNIQUE,
        phone TEXT DEFAULT NULL,
        password TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'user' CHECK(role IN ('user','vendor','admin')),
        verified INTEGER NOT NULL DEFAULT 0,
        blocked INTEGER NOT NULL DEFAULT 0,
        pi_uid TEXT DEFAULT NULL,
        pi_username TEXT DEFAULT NULL,
        pi_wallet_address TEXT DEFAULT NULL,
        pi_linked_at TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        category_id INTEGER DEFAULT NULL,
        vendor_id INTEGER DEFAULT NULL,
        user_id INTEGER DEFAULT NULL,
        name TEXT DEFAULT NULL,
        title TEXT DEFAULT NULL,
        description TEXT DEFAULT NULL,
        price REAL DEFAULT NULL,
        price_pi REAL DEFAULT NULL,
        status TEXT DEFAULT 'active',
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS product_images (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        image_path TEXT NOT NULL,
        is_main INTEGER NOT NULL DEFAULT 0,
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS images (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        listing_id INTEGER NOT NULL,
        image_path TEXT NOT NULL,
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS listings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        category_id INTEGER DEFAULT NULL,
        title TEXT NOT NULL,
        description TEXT DEFAULT NULL,
        price REAL NOT NULL DEFAULT 0,
        currency TEXT DEFAULT 'PI',
        location TEXT DEFAULT '',
        status TEXT DEFAULT 'active',
        verified INTEGER NOT NULL DEFAULT 0,
        verified_by INTEGER DEFAULT NULL,
        verified_at TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS pi_payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id TEXT NOT NULL UNIQUE,
        payment_id TEXT DEFAULT NULL,
        user_uid TEXT DEFAULT NULL,
        user_id INTEGER DEFAULT NULL,
        item_type TEXT DEFAULT NULL,
        item_id INTEGER DEFAULT NULL,
        amount REAL NOT NULL DEFAULT 0,
        txid TEXT DEFAULT NULL,
        status TEXT NOT NULL DEFAULT 'initialized' CHECK(status IN ('initialized','approved','completed','interrupted','cancelled','failed')),
        metadata TEXT DEFAULT NULL,
        mode TEXT NOT NULL DEFAULT 'test' CHECK(mode IN ('test','mainnet')),
        created_at TEXT DEFAULT (datetime('now')),
        updated_at TEXT DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS orders (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        listing_id INTEGER DEFAULT NULL,
        pi_payment_id TEXT DEFAULT NULL,
        txid TEXT DEFAULT NULL,
        amount REAL NOT NULL DEFAULT 0,
        status TEXT DEFAULT 'pending',
        created_at TEXT DEFAULT (datetime('now'))
    )");

    // payments = legacy table kept for backward compatibility (unused by code).
    $db->exec("CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        listing_id INTEGER DEFAULT NULL,
        amount REAL NOT NULL DEFAULT 0,
        payment_method TEXT DEFAULT NULL,
        transaction_reference TEXT DEFAULT NULL,
        payment_status TEXT DEFAULT 'pending',
        created_at TEXT DEFAULT (datetime('now'))
    )");

    // messages = transaction-based chat (used by chat.php).
    $db->exec("CREATE TABLE IF NOT EXISTS messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        sender_id INTEGER NOT NULL,
        receiver_id INTEGER NOT NULL,
        message TEXT NOT NULL,
        is_read INTEGER NOT NULL DEFAULT 0,
        created_at TEXT DEFAULT (datetime('now'))
    )");

    $indexes = [
        'idx_product_images_product_id' => 'CREATE INDEX IF NOT EXISTS idx_product_images_product_id ON product_images(product_id)',
        'idx_images_listing_id'         => 'CREATE INDEX IF NOT EXISTS idx_images_listing_id ON images(listing_id)',
        'idx_products_category_id'      => 'CREATE INDEX IF NOT EXISTS idx_products_category_id ON products(category_id)',
        'idx_products_vendor_id'        => 'CREATE INDEX IF NOT EXISTS idx_products_vendor_id ON products(vendor_id)',
        'idx_products_user_id'          => 'CREATE INDEX IF NOT EXISTS idx_products_user_id ON products(user_id)',
        'idx_products_status'           => 'CREATE INDEX IF NOT EXISTS idx_products_status ON products(status)',
        'idx_listings_user_id'          => 'CREATE INDEX IF NOT EXISTS idx_listings_user_id ON listings(user_id)',
        'idx_listings_category_id'      => 'CREATE INDEX IF NOT EXISTS idx_listings_category_id ON listings(category_id)',
        'idx_listings_status'           => 'CREATE INDEX IF NOT EXISTS idx_listings_status ON listings(status)',
        'idx_pi_payments_payment_id'    => 'CREATE INDEX IF NOT EXISTS idx_pi_payments_payment_id ON pi_payments(payment_id)',
        'idx_pi_payments_status'        => 'CREATE INDEX IF NOT EXISTS idx_pi_payments_status ON pi_payments(status)',
        'idx_pi_payments_mode'          => 'CREATE INDEX IF NOT EXISTS idx_pi_payments_mode ON pi_payments(mode)',
        'idx_pi_payments_user_id'       => 'CREATE INDEX IF NOT EXISTS idx_pi_payments_user_id ON pi_payments(user_id)',
        'idx_orders_user_id'            => 'CREATE INDEX IF NOT EXISTS idx_orders_user_id ON orders(user_id)',
        'idx_orders_listing_id'         => 'CREATE INDEX IF NOT EXISTS idx_orders_listing_id ON orders(listing_id)',
        'idx_orders_pi_payment_id'      => 'CREATE INDEX IF NOT EXISTS idx_orders_pi_payment_id ON orders(pi_payment_id)',
        'idx_messages_sender'           => 'CREATE INDEX IF NOT EXISTS idx_messages_sender ON messages(sender_id)',
        'idx_messages_receiver'         => 'CREATE INDEX IF NOT EXISTS idx_messages_receiver ON messages(receiver_id)',
        'idx_users_pi_uid'              => 'CREATE INDEX IF NOT EXISTS idx_users_pi_uid ON users(pi_uid)',
    ];
    foreach ($indexes as $name => $sql) {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
            error_log("[NEXERA DB] Warning: could not create index {$name}: " . $e->getMessage());
        }
    }

    try {
        $db->exec("CREATE TRIGGER IF NOT EXISTS pi_payments_updated_at
            AFTER UPDATE ON pi_payments
            BEGIN
                UPDATE pi_payments SET updated_at = datetime('now') WHERE id = NEW.id;
            END");
    } catch (Throwable $e) {
        error_log('[NEXERA DB] Warning: could not create trigger: ' . $e->getMessage());
    }

    // Uniqueness guarantees for payment records (idempotent).
    foreach ([
        'idx_pi_payments_payment_id_unique' => 'CREATE UNIQUE INDEX IF NOT EXISTS idx_pi_payments_payment_id_unique ON pi_payments(payment_id) WHERE payment_id IS NOT NULL',
        'idx_pi_payments_txid_unique'       => 'CREATE UNIQUE INDEX IF NOT EXISTS idx_pi_payments_txid_unique ON pi_payments(txid) WHERE txid IS NOT NULL',
        'idx_orders_pi_payment_unique'      => 'CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_pi_payment_unique ON orders(pi_payment_id) WHERE pi_payment_id IS NOT NULL',
        'idx_users_pi_uid_unique'           => "CREATE UNIQUE INDEX IF NOT EXISTS idx_users_pi_uid_unique ON users(pi_uid) WHERE pi_uid IS NOT NULL AND pi_uid <> ''",
    ] as $name => $sql) {
        try {
            $db->exec($sql);
        } catch (Throwable $e) {
            error_log("[NEXERA DB] Warning: could not create unique index {$name}: " . $e->getMessage());
        }
    }

    $categoryCount = (int) $db->query("SELECT COUNT(*) FROM categories")->fetchColumn();
    if ($categoryCount === 0) {
        $stmt = $db->prepare("INSERT INTO categories (name) VALUES (?)");
        foreach (['Electronics', 'Real Estate', 'Apartments', 'Services', 'Other Services', 'Vehicles'] as $c) {
            $stmt->execute([$c]);
        }
    }

    // v2.6: a fresh install is born at the CURRENT schema version so the
    // runtime auto-migration never sees pending work for it.
    if (!defined('NEXERA_SCHEMA_VERSION')) {
        require_once __DIR__ . '/migrations.php';
    }
    nexera_migration_stamp($db, NEXERA_SCHEMA_VERSION, 'fresh-install');
}
