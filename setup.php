<?php
/**
 * NEXERA AFRICA - Guided Setup Wizard v2.5
 * ------------------------------------------------------------------
 * The ONLY page that is designed to run DURING a total database outage
 * (server code DB-MISSING). It needs no database, no session and no key.
 *
 * WHAT IT DOES
 *   - Detects and shows the live server facts needed for the fix (PHP
 *     runtime user, folder ownership + mode, disk space, PDO driver,
 *     open_basedir). Nothing secret is ever shown (no .env values, no
 *     keys, no database content).
 *   - Attempts every repair PHP can SAFELY perform by itself:
 *       1. create the data/ folder when the app root allows it;
 *       2. correct the folder mode to 0775 when PHP owns the folder
 *          (never 0777 - that stays a deliberate OWNER decision);
 *       3. create + initialize data/nexera.db EXACTLY like a normal
 *          fresh install (same shared code path: nexera_open_sqlite() +
 *          initializeDatabase(), one source of truth for the schema).
 *   - When PHP cannot fix the situation itself, it shows the EXACT
 *     commands for THIS server (chown/chmod with the real PHP user and
 *     the real absolute paths), plus the shared-hosting path (FTP client
 *     or hosting panel), then keeps re-checking automatically every 12
 *     seconds - the moment the owner fixes permissions, THIS page
 *     finishes the setup and sends the visitor to the working site.
 *
 * WHAT IT NEVER DOES
 *   - never sets 777/666 itself;
 *   - never replaces or deploys over an EXISTING database file (the
 *     shipped template is deployed only by db_check.php, an explicit
 *     admin action);
 *   - never shows secrets; never accepts user input (GET only, no
 *     cookies, no CSRF surface);
 *   - no information surface once the site is healthy: when the
 *     database file exists, this page simply redirects to the site.
 *
 * Web : https://your-domain/setup.php        (works during the outage)
 * CLI : php setup.php                        (same repairs, text report)
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Pure shared library (no side effects): probes, classification, and since
// v2.5 also nexera_open_sqlite() + initializeDatabase().
require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/config/db_recovery.php';

// Same deterministic path resolution as config/db.php (single source).
$dataDir = getenv('DB_PATH') ?: '';
if ($dataDir === '') {
    $dataDir = __DIR__ . '/data';
} else {
    $dataDir = rtrim($dataDir, '/\\');
}
$dbFile = basename((string) (getenv('DB_FILE') ?: 'nexera.db')) ?: 'nexera.db';
$dbPath = rtrim($dataDir, '/\\') . '/' . $dbFile;

// Logs directory (same bootstrap as db.php - best effort, never fatal).
$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}
if (is_dir($logDir) && !is_writable($logDir)) {
    @chmod($logDir, 0775);
}
if (is_dir($logDir) && is_writable($logDir)) {
    ini_set('error_log', $logDir . '/php_errors.log');
}

$reference = nexera_db_error_id();
$isCli     = (PHP_SAPI === 'cli');

// ---------------------------------------------------------------------------
// Healthy site? The database file exists - the normal application handles
// everything (including its own error pages). Redirect and expose nothing.
// ---------------------------------------------------------------------------
if (file_exists($dbPath)) {
    if ($isCli) {
        echo "Database already exists: {$dbPath}\n";
        echo "Open the site normally. If it shows a server code, use db_check.php (MIGRATE_KEY) for the repair actions.\n";
        exit(0);
    }
    http_response_code(302);
    header('Location: index.php');
    exit;
}

// ---------------------------------------------------------------------------
// Wizard state: DB-MISSING. Gather live facts (all public-safe).
// ---------------------------------------------------------------------------
$identity   = nexera_php_identity();
$processUid = nexera_php_process_uid();
$pdoOk      = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);

$dirExists   = is_dir($dataDir);
$dirOwnerUid = $dirExists ? @fileowner($dataDir) : false;
$dirPerms    = $dirExists ? nexera_fs_perms($dataDir) : '-';
$dirOwnerStr = $dirExists ? nexera_fs_owner($dataDir) : '(does not exist)';
list($dirOk, $dirErr) = $dirExists ? nexera_probe_dir_writable($dataDir) : [false, 'directory does not exist'];
$rootWritable = nexera_probe_dir_writable(__DIR__);
$openBaseDir  = (string) ini_get('open_basedir');
$freeDisk     = (function_exists('disk_free_space') && is_dir(__DIR__))
    ? @disk_free_space(__DIR__) : false;
$templateHere = is_file($dataDir . '/nexera.db.template');

// ---------------------------------------------------------------------------
// SAFE automatic repair attempts (each step is reported honestly).
// ---------------------------------------------------------------------------
$actions = [];
$setupDone = false;
$setupError = '';

if (!$pdoOk) {
    $actions[] = ['skipped', 'The PHP pdo_sqlite extension is disabled - the database cannot be created until the host enables it (DB-DRIVER).'];
} elseif (!$dirExists) {
    if (@mkdir($dataDir, 0775, true)) {
        clearstatcache();
        $actions[] = ['ok', 'Created the missing data/ folder (mode 0775).'];
        $dirExists = true;
        $dirPerms = nexera_fs_perms($dataDir);
        $dirOwnerStr = nexera_fs_owner($dataDir);
        list($dirOk, $dirErr) = nexera_probe_dir_writable($dataDir);
    } else {
        $actions[] = ['fail', 'Could not create the data/ folder from PHP (the application root is not writable by the PHP user either).'];
    }
}

if (!$dirOk && $dirExists && $pdoOk) {
    $ownerIsPhp = ($processUid !== false && $dirOwnerUid !== false && $dirOwnerUid === $processUid);
    if ($ownerIsPhp && nexera_fs_make_writable($dataDir, true)) {
        clearstatcache();
        list($dirOk, $dirErr) = nexera_probe_dir_writable($dataDir);
        if ($dirOk) {
            $actions[] = ['ok', 'The data/ folder was owned by PHP but had a wrong mode - corrected to 0775 automatically.'];
            $dirPerms = nexera_fs_perms($dataDir);
        }
    } elseif (!$ownerIsPhp) {
        $actions[] = ['fail', 'The data/ folder is owned by another user, so PHP cannot change its permissions. The fix must come from you (commands below).'];
    }
}

if ($pdoOk && !file_exists($dbPath)) {
    // Real creation attempt - even when the PHP probe failed (a few
    // hardened hosts allow SQLite creation where a probe file could not
    // be written). The attempt itself is the source of truth.
    try {
        list($db, $tableCount) = nexera_open_sqlite($dbPath);
        list($writeOk, $writeKind, $writeMsg) = nexera_probe_sqlite_write($db);
        if (!$writeOk) {
            $setupError = 'Database file created, but SQLite cannot write to it (' . $writeKind . ': ' . $writeMsg . ')';
            $actions[] = ['fail', 'Created the database file but SQLite cannot write (journal creation failed) - the folder permissions are still wrong.'];
            $db = null;
        } else {
            initializeDatabase($db);
            list($schemaOk, $schemaMissing) = nexera_db_schema_check($db);
            if (!$schemaOk) {
                $setupError = 'schema verification failed: ' . implode(', ', $schemaMissing);
                $actions[] = ['fail', 'Database created but the schema verification failed - run migrate.php after fixing permissions.'];
            } else {
                $tableCount = (int) $db->query(
                    "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
                )->fetchColumn();
                $catCount = (int) $db->query("SELECT COUNT(*) FROM categories")->fetchColumn();
                $setupDone = true;
                $actions[] = ['ok', 'Database created and initialized at data/' . $dbFile
                    . ' (' . $tableCount . ' tables, ' . $catCount . ' categories, classic rollback journal, schema verified).'];
                error_log('[NEXERA SETUP] ' . $reference . ' guided setup completed: database created at '
                    . $dbPath . ' by ' . nexera_php_identity_string());
            }
        }
    } catch (PDOException $e) {
        $setupError = $e->getMessage();
        $actions[] = ['fail', 'SQLite could not create the database file (the data/ folder is still not writable by PHP).'];
    }
}

// One correlated log line (same style as the DB failure logs).
error_log('[NEXERA SETUP] ' . $reference . ' wizard state: db_missing | dir_exists=' . ($dirExists ? 'yes' : 'no')
    . ' | dir_perms=' . $dirPerms . ' | dir_owner=' . $dirOwnerStr
    . ' | dir_writable_probe=' . ($dirOk ? 'yes' : 'no (' . $dirErr . ')')
    . ' | root_writable=' . ($rootWritable[0] ? 'yes' : 'no')
    . ' | pdo_sqlite=' . ($pdoOk ? 'yes' : 'no')
    . ' | php_user=' . nexera_php_identity_string()
    . ' | setup_done=' . ($setupDone ? 'yes' : 'no')
    . ($setupError !== '' ? ' | error=' . $setupError : ''));

// ---------------------------------------------------------------------------
// CLI report (same repairs, text output).
// ---------------------------------------------------------------------------
if ($isCli) {
    echo "NEXERA AFRICA guided setup (build " . NEXERA_BUILD . ") - reference {$reference}\n";
    echo "Database target : {$dbPath}\n";
    echo "PHP runtime     : " . nexera_php_identity_string() . "\n";
    echo "data/ folder    : " . ($dirExists ? "exists, perms {$dirPerms}, owner {$dirOwnerStr}" : 'MISSING') . "\n";
    echo "data/ writable  : " . ($dirOk ? 'yes' : 'no') . "\n";
    echo "pdo_sqlite      : " . ($pdoOk ? 'enabled' : 'DISABLED (DB-DRIVER)') . "\n";
    echo "Free disk       : " . ($freeDisk === false ? '?' : sprintf('%.1f MB', $freeDisk / 1048576)) . "\n\n";
    foreach ($actions as $a) {
        echo '  [' . strtoupper($a[0]) . '] ' . $a[1] . "\n";
    }
    if ($setupDone) {
        echo "\nSetup complete. Open the site normally.\n";
        exit(0);
    }
    echo "\nFix (terminal):\n";
    echo "  chown -R " . ($identity['name'] !== '?' ? $identity['name'] : '<php-user>')
        . " " . escapeshellarg($dataDir) . " && chmod 775 " . escapeshellarg($dataDir) . "\n";
    echo "Shared hosting: use the hosting panel / FTP client to give the data/ folder mode 777, then run: php setup.php\n";
    exit(1);
}

// ---------------------------------------------------------------------------
// HTML wizard (self-contained: no CSS includes, no database, no session).
// ---------------------------------------------------------------------------
$e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
$phpUserName = $identity['name'] !== '?' ? $identity['name'] : '<php-user>';
$refreshTag  = $setupDone
    ? '<meta http-equiv="refresh" content="4;url=index.php">'
    : '<meta http-equiv="refresh" content="12">';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php echo $refreshTag; ?>
<title>NEXERA AFRICA - Guided setup (DB-MISSING)</title>
<style>
  body{font-family:-apple-system,'Segoe UI',Roboto,Arial,sans-serif;background:#fafafa;color:#27272a;margin:0;padding:24px 16px;line-height:1.6}
  .wrap{max-width:640px;margin:0 auto}
  h1{font-size:1.45rem;margin:0 0 4px}
  .sub{color:#71717a;font-size:.85rem;margin:0 0 20px}
  .card{background:#fff;border:1px solid #e4e4e7;border-radius:10px;padding:16px;margin:0 0 14px}
  .ok{border-color:#a7f3d0;background:#ecfdf5}
  .fail{border-color:#fecaca;background:#fef2f2}
  code,.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.82rem;background:#f4f4f5;padding:1px 5px;border-radius:4px}
  pre{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.8rem;background:#18181b;color:#f4f4f5;padding:12px;border-radius:8px;overflow-x:auto;margin:8px 0 0}
  table{width:100%;border-collapse:collapse;font-size:.85rem}
  td{padding:6px 8px;border-bottom:1px solid #f4f4f4;vertical-align:top}
  td:first-child{color:#71717a;white-space:nowrap;width:34%}
  .tag{display:inline-block;font-size:.72rem;font-weight:700;letter-spacing:.04em;padding:2px 8px;border-radius:999px}
  .tag.code{background:#fef3c7;color:#92400e}
  .tag.build{background:#e4e4e7;color:#3f3f46}
  .btn{display:inline-block;background:#059669;color:#fff;padding:11px 22px;border-radius:8px;text-decoration:none;font-weight:600}
  ol{padding-left:20px;margin:8px 0}
  li{margin:6px 0}
  .note{font-size:.78rem;color:#71717a}
  .done{font-size:1.05rem;color:#065f46;font-weight:700}
</style>
</head>
<body>
<div class="wrap">
  <h1>NEXERA AFRICA &mdash; Guided setup</h1>
  <p class="sub">
    <span class="tag code">Server code: DB-MISSING</span>
    <span class="tag build">Build <?php echo $e(NEXERA_BUILD); ?></span>
    &nbsp;Reference: <span class="mono"><?php echo $e($reference); ?></span>
  </p>

<?php if ($setupDone): ?>
  <div class="card ok">
    <p class="done">&#10003; Setup complete &mdash; the database has been created and verified.</p>
    <p>The site is now fully functional. You are being redirected automatically&hellip;</p>
    <p><a class="btn" href="index.php">Continue to the site</a></p>
    <p class="note">Next step (recommended): open <code>tools/create_admin.php</code> usage notes in DEPLOYMENT_GUIDE.md to create your administrator account, or register normally.</p>
  </div>
<?php else: ?>

  <div class="card">
    <p><strong>What happened:</strong> the database file does not exist yet, and PHP cannot create it
    because the <code>data</code> folder is not writable by the PHP user.</p>
    <p class="note">This is a one-time hosting setup step. Once fixed, the application creates
    and manages the database automatically.</p>
  </div>

  <div class="card">
    <p><strong>This server (detected live):</strong></p>
    <table>
      <tr><td>PHP runtime user</td><td class="mono"><?php echo $e($identity['name']); ?> (uid=<?php echo $e($identity['uid']); ?>, gid=<?php echo $e($identity['gid']); ?>, <?php echo $e($identity['sapi']); ?>)</td></tr>
      <tr><td>PHP version</td><td class="mono"><?php echo $e(PHP_VERSION); ?></td></tr>
      <tr><td>PDO SQLite driver</td><td><?php echo $pdoOk ? '&#10003; enabled' : '<b style="color:#b91c1c">disabled (DB-DRIVER)</b>'; ?></td></tr>
      <tr><td>data folder</td><td class="mono"><?php echo $e($dataDir); ?></td></tr>
      <tr><td>folder exists</td><td><?php echo $dirExists ? 'yes' : '<b>no</b>'; ?></td></tr>
      <tr><td>folder owner / mode</td><td class="mono"><?php echo $e($dirOwnerStr); ?> &middot; <?php echo $e($dirPerms); ?></td></tr>
      <tr><td>folder writable by PHP</td><td><?php echo $dirOk ? '&#10003; yes' : '<b style="color:#b91c1c">no</b>'; ?></td></tr>
      <tr><td>app root writable</td><td><?php echo $rootWritable[0] ? 'yes' : 'no'; ?></td></tr>
      <tr><td>free disk space</td><td><?php echo $freeDisk === false ? '?' : $e(sprintf('%.1f MB', $freeDisk / 1048576)); ?></td></tr>
      <tr><td>open_basedir</td><td class="mono"><?php echo $e($openBaseDir !== '' ? $openBaseDir : 'none'); ?></td></tr>
      <tr><td>db template shipped</td><td><?php echo $templateHere ? 'yes (not needed for a fresh install)' : 'no (fresh install does not need it)'; ?></td></tr>
    </table>
  </div>

<?php if ($actions): ?>
  <div class="card">
    <p><strong>What the wizard tried automatically:</strong></p>
    <ul>
    <?php foreach ($actions as $a): ?>
      <li><?php echo $a[0] === 'ok' ? '&#10003; ' : ($a[0] === 'fail' ? '&#10007; ' : '&#9652; '); ?><?php echo $e($a[1]); ?></li>
    <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if (!$pdoOk): ?>
  <div class="card fail">
    <p><strong>Fix (DB-DRIVER):</strong> the <code>pdo_sqlite</code> PHP extension is disabled on this
    server. Enable it in your hosting panel (PHP Version &rarr; Extensions), or ask your hosting
    provider to enable it. Then reload this page.</p>
  </div>
<?php elseif (!$setupDone): ?>
  <div class="card">
    <p><strong>Finish the fix yourself &mdash; pick the path that matches your hosting:</strong></p>
    <ol>
      <li><b>Terminal / SSH access (best):</b> make the PHP user the owner of the data folder:
        <pre>chown -R <?php echo $e($phpUserName); ?> <?php echo $e($dataDir); ?>
chmod 775 <?php echo $e($dataDir); ?></pre>
        <span class="note">Detected for this server: PHP user <code><?php echo $e($phpUserName); ?></code>,
        folder <code><?php echo $e($dataDir); ?></code>.</span></li>
      <li><b>Shared hosting (no terminal):</b> in your FTP client, right-click the
        <code>data</code> folder &rarr; <i>Permissions / Attributes</i> &rarr; set <b>777</b>
        (check all boxes) &mdash; or in your hosting panel's File Manager, open the
        <code>data</code> folder properties and set permissions to <b>777</b>.<br>
        <span class="note">If the panel can set an <i>owner</i> instead, set it to
        <code><?php echo $e($phpUserName); ?></code> with mode <b>775</b> &mdash; that is the
        cleanest arrangement. On hosts where the owner cannot be changed, <b>777 on the
        data folder is the standard shared-hosting arrangement</b> (SQLite must create its
        journal files inside it); the database file itself is created by PHP and stays
        PHP-owned with mode 664, and is never web-downloadable (.htaccess blocks *.db).</span></li>
      <li><b>The folder is missing entirely:</b> re-upload the complete application package
        (the <code>data</code> folder ships inside it with its template), or create the
        <code>data</code> folder via the FTP client / panel in
        <code><?php echo $e(dirname($dataDir)); ?></code>.</li>
    </ol>
    <p>Then come back here (or just wait) &mdash; <b>this page re-checks automatically every 12
    seconds and will finish the setup for you</b>: it creates the database, the tables and the
    starter categories, then redirects you to the working site.</p>
    <p><a class="btn" href="setup.php">Check again now</a></p>
  </div>
<?php endif; ?>

  <div class="card">
    <p class="note"><strong>What this wizard will never do:</strong> set 777/777-like permissions by
    itself, replace or overwrite an existing database, or display secrets (keys, .env values,
    database content). Only non-secret server facts needed for the fix are shown. For deep
    diagnostics and repair actions use <code>db_check.php</code> with your
    <code>MIGRATE_KEY</code> (see DEPLOYMENT_GUIDE.md).</p>
  </div>

  <p class="note">NEXERA AFRICA &middot; Guided setup &middot; Build <?php echo $e(NEXERA_BUILD); ?>
  &middot; Reference <?php echo $e($reference); ?> &middot; This page re-checks automatically every 12 seconds.</p>
<?php endif; ?>
</div>
</body>
</html>
