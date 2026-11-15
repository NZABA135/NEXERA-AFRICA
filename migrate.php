<?php
/**
 * NEXERA AFRICA - Versioned SQLite Migration Script (v2.6)
 * ------------------------------------------------------------------
 * SQLite-ONLY. Uses the SHARED migration registry (config/migrations.php)
 * - the exact same callables the runtime auto-migration uses. One source
 * of truth: no drift between the automatic and the explicit path.
 *
 * WEB ACCESS: requires the MIGRATE_KEY from .env (?key=...). This prevents
 * strangers from triggering migrations (or using the output to map the
 * schema) on a public server.
 * CLI ACCESS: php migrate.php  (no key needed; CLI is trusted)
 *
 * v2.6 NOTE: after uploading a new build, running this script is OPTIONAL.
 * The runtime bootstrap auto-applies pending migrations on the first
 * request once SQLite can write (lock-guarded, idempotent). This script
 * remains the explicit, verbose, audited path - e.g. for read-only
 * databases after permissions were fixed, or for upgrade checklists.
 *
 * What it does:
 *   1. Applies every PENDING migration from the registry (versioned,
 *      idempotent, non-destructive) and stamps it in schema_migrations.
 *   2. Prints a verification report (tables, row counts, schema version,
 *      runtime contract).
 */

require_once __DIR__ . '/config/env.php';

// The migration tool must be allowed to open an outdated database and
// fix it - this opt-in flag tells config/db.php to proceed (logged)
// instead of refusing, and to skip its own auto-migration (this script
// applies the same migrations itself, with the verbose report).
define('NEXERA_DB_ALLOW_SCHEMA_UPGRADE_PATH', true);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php'; // security_log for denied attempts

$isCli = php_sapi_name() === 'cli';

// ---- Access control for web execution -------------------------------------
if (!$isCli) {
    $migrateKey = (string) env('MIGRATE_KEY', '');
    $provided    = (string) ($_GET['key'] ?? $_POST['key'] ?? '');
    if ($migrateKey === '' || $provided === '' || !hash_equals($migrateKey, $provided)) {
        security_log('migrate_denied', []);
        http_response_code(403);
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Forbidden</title></head>'
           . '<body style="font-family:sans-serif;text-align:center;padding:60px;">'
           . '<h2>403 - Forbidden</h2><p>This resource requires a valid migration key.</p></body></html>';
        exit;
    }
}

function line(string $msg, string $type = 'info'): void
{
    global $isCli;
    if ($isCli) {
        $colors = ['info' => "\033[0m", 'ok' => "\033[32m", 'warn' => "\033[33m", 'fail' => "\033[31m", 'head' => "\033[1;36m"];
        echo ($colors[$type] ?? '') . $msg . "\033[0m\n";
    } else {
        $colors = ['info' => '#475569', 'ok' => '#10b981', 'warn' => '#f59e0b', 'fail' => '#ef4444', 'head' => '#1e293b'];
        echo '<div style="font-family:monospace;padding:4px 0;color:' . ($colors[$type] ?? '#000') . ';">' . htmlspecialchars($msg) . '</div>';
    }
}

function section(string $name): void
{
    global $isCli;
    if ($isCli) {
        echo "\n--- {$name} ---\n";
    } else {
        echo '<h3 style="background:#1e293b;color:#fff;padding:8px 12px;border-radius:4px;margin:18px 0 8px;font-family:monospace;">' . htmlspecialchars($name) . '</h3>';
    }
}

if (!$isCli) {
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Nexera Migration</title></head>'
       . '<body style="background:#f8fafc;font-family:system-ui;padding:24px;max-width:900px;margin:0 auto;">';
}

section('NEXERA AFRICA - Versioned SQLite Migration');
line('PHP ' . PHP_VERSION . ' | SQLite ' . ($db->query('SELECT sqlite_version()')->fetchColumn() ?: '?')
    . ' | Build ' . NEXERA_BUILD . ' | Expected schema version: ' . NEXERA_SCHEMA_VERSION);

// ---------------------------------------------------------------------------
section('1) Current schema version');
$appliedBefore = nexera_migration_applied_version($db);
line("  applied schema version: {$appliedBefore}", $appliedBefore >= NEXERA_SCHEMA_VERSION ? 'ok' : 'warn');

$pending = nexera_migration_pending($db);
if (empty($pending)) {
    line('  database is already at the current version - nothing to do', 'ok');
} else {
    foreach ($pending as $m) {
        line("  pending: v{$m[0]} ({$m[1]})", 'warn');
    }
}

// ---------------------------------------------------------------------------
section('2) Apply pending migrations (idempotent, versioned, non-destructive)');
$lock = nexera_migration_lock_acquire(dirname(NEXERA_DB_PATH));
if ($lock === null) {
    line('  [WARN] another process holds the migration lock - waiting for it to finish...', 'warn');
    $waitedMs = 0;
    while ($waitedMs < 10000) {
        if (empty(nexera_migration_pending($db))) {
            line('  [OK]   the other process completed the migration', 'ok');
            break;
        }
        $lock = nexera_migration_lock_acquire(dirname(NEXERA_DB_PATH));
        if ($lock !== null) {
            break;
        }
        usleep(250000);
        $waitedMs += 250;
    }
}

try {
    if ($lock === null) {
        // Another process holds the lock. If it finished the pending
        // work there is nothing to do; otherwise retry in a moment.
        if (!empty(nexera_migration_pending($db))) {
            line('  [FAIL] could not acquire the migration lock - another migration is running. Retry in a moment.', 'fail');
        } else {
            line('  [WARN] migration lock held by another process - integrity pass skipped this run', 'warn');
        }
    } else {
        $pending = nexera_migration_pending($db);
        if (empty($pending)) {
            line('  [OK]   database is already at the current version', 'ok');
            // ---------------------------------------------------------
            // IDEMPOTENT INTEGRITY PASS (repair). Even a stamped version
            // can drift from reality when the database was edited
            // manually or damaged: re-run every migration callable
            // (all operations are IF NOT EXISTS / additive / seeds only
            // when empty, journal normalization included). On a healthy
            // database this is a pure no-op; stamps are INSERT OR
            // IGNORE so nothing is duplicated.
            // ---------------------------------------------------------
            foreach (nexera_migrations() as $m) {
                list($version, $name, $up) = $m;
                try {
                    $report = $up($db);
                    $repaired = 0;
                    foreach ($report as $r) {
                        if ($r[0] === 'add') {
                            $repaired++;
                        }
                        line('  [' . strtoupper($r[0]) . '] ' . $r[1],
                            $r[0] === 'add' ? 'ok' : ($r[0] === 'ok' ? 'info' : 'warn'));
                    }
                    nexera_migration_stamp($db, $version, $name);
                    line($repaired > 0
                        ? "  [OK]   integrity pass v{$version} ({$name}): repaired {$repaired} item(s)"
                        : "  [OK]   integrity pass v{$version} ({$name}): clean", 'ok');
                } catch (Throwable $e) {
                    line("  [FAIL] integrity pass v{$version} ({$name}): " . $e->getMessage(), 'fail');
                }
            }
        } else {
            foreach ($pending as $m) {
                list($version, $name, $up) = $m;
                try {
                    $report = nexera_migration_run($db, $version, $name, $up);
                    foreach ($report as $r) {
                        line('  [' . strtoupper($r[0]) . '] ' . $r[1], $r[0] === 'warn' || $r[0] === 'skip' ? 'warn' : 'ok');
                    }
                    line("  [OK]   migration v{$version} ({$name}) applied + stamped", 'ok');
                } catch (Throwable $e) {
                    line("  [FAIL] migration v{$version} ({$name}): " . $e->getMessage(), 'fail');
                    line('          version NOT stamped - fixing the error above and re-running is safe (idempotent).', 'warn');
                }
            }
        }
    }
} finally {
    if ($lock !== null) {
        nexera_migration_lock_release($lock);
    }
}

$appliedAfter = nexera_migration_applied_version($db);
line("  applied schema version now: {$appliedAfter}", $appliedAfter >= NEXERA_SCHEMA_VERSION ? 'ok' : 'fail');

// ---------------------------------------------------------------------------
section('3) Verification report');
foreach (['users', 'categories', 'products', 'product_images', 'images', 'listings',
          'pi_payments', 'orders', 'payments', 'messages', 'schema_migrations'] as $table) {
    if (!nexera_migration_table_exists($db, $table)) {
        line("  [FAIL] {$table} MISSING", 'fail');
        continue;
    }
    $count = (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    $cols  = count(nexera_migration_columns($db, $table));
    line("  [OK]   {$table}: {$cols} columns, {$count} rows", 'ok');
}

$checks = [
    'users.pi_uid'          => in_array('pi_uid', nexera_migration_columns($db, 'users'), true),
    'users.pi_username'     => in_array('pi_username', nexera_migration_columns($db, 'users'), true),
    'pi_payments.user_id'   => in_array('user_id', nexera_migration_columns($db, 'pi_payments'), true),
    'pi_payments.item_type' => in_array('item_type', nexera_migration_columns($db, 'pi_payments'), true),
    'pi_payments.item_id'   => in_array('item_id', nexera_migration_columns($db, 'pi_payments'), true),
    'messages table'        => nexera_migration_table_exists($db, 'messages'),
    'schema_migrations'     => nexera_migration_table_exists($db, 'schema_migrations'),
];
foreach ($checks as $label => $okFlag) {
    line('  ' . ($okFlag ? '[OK]  ' : '[FAIL] ') . $label, $okFlag ? 'ok' : 'fail');
}

// ---------------------------------------------------------------------------
section('4) Journal mode (normalized by the baseline migration)');
$journalNow = strtolower((string) $db->query('PRAGMA journal_mode')->fetchColumn());
line("  current journal mode: {$journalNow}", $journalNow === 'delete' ? 'ok' : 'warn');

// ---------------------------------------------------------------------------
section('5) Runtime schema contract');
list($contractOk, $contractMissing) = nexera_db_schema_check($db);
if ($contractOk) {
    line('  [OK]   runtime schema contract satisfied (tables/columns/uniqueness indexes)', 'ok');
} else {
    line('  [FAIL] runtime schema contract STILL incomplete: ' . implode(', ', $contractMissing), 'fail');
    line('         the application will refuse to start (DB-SCHEMA) until this is resolved.', 'warn');
}

section('MIGRATION COMPLETE');
line('No data was deleted. Re-running this script is safe.', 'info');
line('Note: the runtime also auto-applies pending migrations once SQLite can write - this script is the explicit/verbose path.', 'info');

if (!$isCli) {
    echo '</body></html>';
}
