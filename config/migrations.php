<?php
/**
 * NEXERA AFRICA - Versioned Migration System (v2.6)
 * ------------------------------------------------------------------
 * ONE shared registry of schema migrations, used by BOTH paths:
 *
 *   1. AUTOMATIC (config/db.php runtime bootstrap):
 *      When the applied schema version is behind the version this build
 *      expects, the runtime migrates ONCE per deployment - before the
 *      schema contract is validated. Guarded by:
 *        - a real SQLite write probe (never attempts the impossible),
 *        - an exclusive lock file (concurrent requests wait, never
 *          double-run; stale locks are reclaimed after 90 seconds),
 *        - full idempotency (safe to retry after any failure).
 *      Normal requests NEVER write: after the one-time migration the
 *      version matches and every request is a pure read again.
 *
 *   2. EXPLICIT (migrate.php - web, MIGRATE_KEY-gated / CLI):
 *      The verbose, human-driven path for audited upgrades. Uses the
 *      exact same migration callables - one source of truth, no drift.
 *
 * Rules for every migration in the registry:
 *   - SQLite-compatible
 *   - idempotent (re-running is a no-op)
 *   - non-destructive by default (never drops production data)
 *   - versioned (recorded in schema_migrations)
 *   - executed only when necessary (version compare)
 *
 * The BASELINE migration (version 1) upgrades any pre-v2.6 database
 * (which has no schema_migrations table) using the same idempotent
 * operations the legacy migrate.php performed: CREATE TABLE IF NOT
 * EXISTS, ALTER TABLE ADD COLUMN when missing, idempotent indexes and
 * seeds, and journal normalization (WAL -> classic rollback journal).
 */

if (defined('NEXERA_MIGRATIONS_LOADED')) {
    return;
}
define('NEXERA_MIGRATIONS_LOADED', true);

// The schema version THIS build requires. Append a new entry to
// nexera_migrations() and raise this number in the same change.
if (!defined('NEXERA_SCHEMA_VERSION')) {
    define('NEXERA_SCHEMA_VERSION', 2);
}

// ---------------------------------------------------------------------------
// Registry
// ---------------------------------------------------------------------------

/**
 * All known migrations, ordered by version:
 *   [version(int), name(string), callable(PDO $db): array $report]
 *
 * The callable returns a report of [status, message] lines
 * (status: add|ok|skip|warn|fail) and MUST be idempotent. A thrown
 * exception marks the migration as failed (the runner then does NOT
 * stamp the version, so the next request retries safely).
 */
function nexera_migrations(): array
{
    return [
        [1, 'baseline',  'nexera_migration_baseline'],
        [2, 'pi_signin', 'nexera_migration_pi_signin'],
    ];
}

/**
 * The highest version already applied to THIS database (0 when the
 * schema_migrations table does not exist = pre-v2.6 database).
 */
function nexera_migration_applied_version(PDO $db): int
{
    try {
        $v = $db->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
        return $v === null || $v === false ? 0 : (int) $v;
    } catch (Throwable $e) {
        return 0; // table missing (legacy database)
    }
}

/**
 * Migrations with version > applied version.
 */
function nexera_migration_pending(PDO $db): array
{
    $applied = nexera_migration_applied_version($db);
    $pending = [];
    foreach (nexera_migrations() as $m) {
        if ($m[0] > $applied) {
            $pending[] = $m;
        }
    }
    return $pending;
}

/**
 * Create the schema_migrations bookkeeping table and stamp a version
 * (idempotent). Used by fresh-install initialization and by the runner.
 */
function nexera_migration_stamp(PDO $db, int $version, string $name): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version INTEGER PRIMARY KEY,
        name    TEXT NOT NULL,
        applied_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
    )');
    $stmt = $db->prepare('INSERT OR IGNORE INTO schema_migrations (version, name) VALUES (?, ?)');
    $stmt->execute([$version, $name]);
}

// ---------------------------------------------------------------------------
// Locking (one migration at a time across concurrent requests)
// ---------------------------------------------------------------------------

/**
 * Acquire the migration lock. Returns [handle, path] or null when a
 * live lock exists. Stale locks (older than $staleSeconds) are removed
 * first - a crashed process can never wedge future upgrades forever.
 */
function nexera_migration_lock_acquire(string $dataDir, int $staleSeconds = 90): ?array
{
    $lockPath = rtrim($dataDir, '/\\') . '/.migration-lock';
    if (file_exists($lockPath)) {
        $age = time() - (int) @filemtime($lockPath);
        if ($age > $staleSeconds) {
            @unlink($lockPath);
            clearstatcache();
            error_log('[NEXERA MIGRATE] Reclaimed a stale migration lock (age ' . $age . 's)');
        } else {
            return null;
        }
    }
    $fh = @fopen($lockPath, 'x');
    if ($fh === false) {
        return null;
    }
    @fwrite($fh, (string) getmypid() . ' ' . date('c'));
    @fflush($fh);
    return [$fh, $lockPath];
}

function nexera_migration_lock_release(?array $lock): void
{
    if ($lock === null) {
        return;
    }
    @fclose($lock[0]);
    @unlink($lock[1]);
    clearstatcache();
}

/**
 * Read-only databases cannot migrate: the deferral is logged once per
 * TTL window (not on every request) using a flag file. data/ is tried
 * first, then logs/ (works even when only logs/ is writable).
 */
function nexera_migration_deferred_recently(string $dataDir, string $logDir, int $ttl = 300): bool
{
    foreach ([$dataDir, $logDir] as $dir) {
        $flag = rtrim((string) $dir, '/\\') . '/.migration-deferred';
        if (is_file($flag)) {
            $age = time() - (int) @filemtime($flag);
            if ($age >= 0 && $age < $ttl) {
                return true;
            }
        }
    }
    return false;
}

function nexera_migration_mark_deferred(string $dataDir, string $logDir): void
{
    $stamp = date('c');
    @file_put_contents(rtrim($dataDir, '/\\') . '/.migration-deferred', $stamp);
    @file_put_contents(rtrim($logDir, '/\\') . '/.migration-deferred', $stamp);
}

// ---------------------------------------------------------------------------
// Shared schema helpers (used by migrations AND migrate.php report)
// ---------------------------------------------------------------------------

function nexera_migration_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
    $stmt->execute([$table]);
    return $stmt->fetch() !== false;
}

function nexera_migration_columns(PDO $db, string $table): array
{
    try {
        $stmt = $db->query("PRAGMA table_info({$table})");
        $cols = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols[] = $row['name'];
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function nexera_migration_ensure_column(PDO $db, string $table, string $column, string $definition, array &$report): bool
{
    $cols = nexera_migration_columns($db, $table);
    if (empty($cols)) {
        $report[] = ['skip', "table {$table} does not exist yet"];
        return false;
    }
    if (in_array($column, $cols, true)) {
        $report[] = ['ok', "{$table}.{$column} already present"];
        return false;
    }
    $db->exec("ALTER TABLE {$table} ADD COLUMN {$definition}");
    $report[] = ['add', "{$table}.{$column} created"];
    return true;
}

// ---------------------------------------------------------------------------
// Migration 1: BASELINE (pre-v2.6 databases -> version 1)
// ---------------------------------------------------------------------------

/**
 * Idempotent baseline: brings ANY pre-v2.6 database (or partially
 * upgraded one) to the version-1 schema. Never deletes data.
 */
function nexera_migration_baseline(PDO $db): array
{
    $report = [];

    // -- 1a) Journal normalization happens OUTSIDE any transaction ----
    // (PRAGMA journal_mode cannot run inside one). The runtime never
    // switches journal modes; this is the sanctioned migration moment.
    try {
        $journalNow = strtolower((string) $db->query('PRAGMA journal_mode')->fetchColumn());
        if ($journalNow === 'wal') {
            try {
                $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            } catch (Throwable $e) {
                $report[] = ['warn', 'wal checkpoint: ' . $e->getMessage()];
            }
            $mode = strtolower((string) $db->query('PRAGMA journal_mode = DELETE')->fetchColumn());
            if ($mode === 'delete') {
                $report[] = ['add', 'journal normalized: WAL -> classic rollback journal'];
                foreach (['-wal', '-shm'] as $sfx) {
                    $p = NEXERA_DB_PATH . $sfx;
                    if (file_exists($p)) {
                        @unlink($p);
                    }
                }
            } else {
                $report[] = ['warn', "journal mode is now '{$mode}' (expected delete)"];
            }
        } else {
            $report[] = ['ok', 'journal is the classic rollback journal'];
        }
    } catch (Throwable $e) {
        $report[] = ['warn', 'journal check: ' . $e->getMessage()];
    }

    // -- 1b) DDL + seeds INSIDE one transaction -----------------------
    $db->beginTransaction();
    try {
        $requiredTables = [
            'users' => "CREATE TABLE IF NOT EXISTS users (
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
                created_at TEXT DEFAULT (datetime('now')))",
            'categories' => "CREATE TABLE IF NOT EXISTS categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE)",
            'products' => "CREATE TABLE IF NOT EXISTS products (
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
                created_at TEXT DEFAULT (datetime('now')))",
            'product_images' => "CREATE TABLE IF NOT EXISTS product_images (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id INTEGER NOT NULL,
                image_path TEXT NOT NULL,
                is_main INTEGER NOT NULL DEFAULT 0,
                created_at TEXT DEFAULT (datetime('now')))",
            'images' => "CREATE TABLE IF NOT EXISTS images (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                listing_id INTEGER NOT NULL,
                image_path TEXT NOT NULL,
                created_at TEXT DEFAULT (datetime('now')))",
            'listings' => "CREATE TABLE IF NOT EXISTS listings (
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
                created_at TEXT DEFAULT (datetime('now')))",
            'pi_payments' => "CREATE TABLE IF NOT EXISTS pi_payments (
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
                updated_at TEXT DEFAULT (datetime('now')))",
            'orders' => "CREATE TABLE IF NOT EXISTS orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                listing_id INTEGER DEFAULT NULL,
                pi_payment_id TEXT DEFAULT NULL,
                txid TEXT DEFAULT NULL,
                amount REAL NOT NULL DEFAULT 0,
                status TEXT DEFAULT 'pending',
                created_at TEXT DEFAULT (datetime('now')))",
            'payments' => "CREATE TABLE IF NOT EXISTS payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                listing_id INTEGER DEFAULT NULL,
                amount REAL NOT NULL DEFAULT 0,
                payment_method TEXT DEFAULT NULL,
                transaction_reference TEXT DEFAULT NULL,
                payment_status TEXT DEFAULT 'pending',
                created_at TEXT DEFAULT (datetime('now')))",
            'messages' => "CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sender_id INTEGER NOT NULL,
                receiver_id INTEGER NOT NULL,
                message TEXT NOT NULL,
                is_read INTEGER NOT NULL DEFAULT 0,
                created_at TEXT DEFAULT (datetime('now')))",
        ];

        foreach ($requiredTables as $table => $ddl) {
            if (nexera_migration_table_exists($db, $table)) {
                $report[] = ['ok', "{$table} exists"];
            } else {
                $db->exec($ddl);
                $report[] = ['add', "{$table} created"];
            }
        }

        // Column upgrades (security edition) - idempotent.
        // NOTE: ensure_column() builds "ALTER TABLE {$table} ADD COLUMN
        // {$definition}" itself - callers pass the bare column definition.
        nexera_migration_ensure_column($db, 'users', 'pi_uid',      'pi_uid TEXT DEFAULT NULL', $report);
        nexera_migration_ensure_column($db, 'users', 'pi_username', 'pi_username TEXT DEFAULT NULL', $report);
        nexera_migration_ensure_column($db, 'pi_payments', 'user_id',   'user_id INTEGER DEFAULT NULL', $report);
        nexera_migration_ensure_column($db, 'pi_payments', 'item_type', 'item_type TEXT DEFAULT NULL', $report);
        nexera_migration_ensure_column($db, 'pi_payments', 'item_id',   'item_id INTEGER DEFAULT NULL', $report);

        // Performance/uniqueness indexes (idempotent).
        foreach ([
            'idx_pi_payments_user_id'  => 'CREATE INDEX IF NOT EXISTS idx_pi_payments_user_id ON pi_payments(user_id)',
            'idx_orders_pi_payment_id' => 'CREATE INDEX IF NOT EXISTS idx_orders_pi_payment_id ON orders(pi_payment_id)',
            'idx_messages_sender'      => 'CREATE INDEX IF NOT EXISTS idx_messages_sender ON messages(sender_id)',
            'idx_messages_receiver'    => 'CREATE INDEX IF NOT EXISTS idx_messages_receiver ON messages(receiver_id)',
        ] as $name => $sql) {
            $db->exec($sql);
            $report[] = ['ok', $name];
        }

        // Uniqueness guarantees - only when the existing data allows them.
        $dupPaymentId = (int) $db->query("SELECT COUNT(*) FROM (SELECT payment_id FROM pi_payments WHERE payment_id IS NOT NULL GROUP BY payment_id HAVING COUNT(*) > 1)")->fetchColumn();
        $dupTxid      = (int) $db->query("SELECT COUNT(*) FROM (SELECT txid FROM pi_payments WHERE txid IS NOT NULL GROUP BY txid HAVING COUNT(*) > 1)")->fetchColumn();
        $dupOrderRef  = (int) $db->query("SELECT COUNT(*) FROM (SELECT pi_payment_id FROM orders WHERE pi_payment_id IS NOT NULL GROUP BY pi_payment_id HAVING COUNT(*) > 1)")->fetchColumn();

        if ($dupPaymentId === 0) {
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_pi_payments_payment_id_unique ON pi_payments(payment_id) WHERE payment_id IS NOT NULL');
            $report[] = ['ok', 'unique index on pi_payments.payment_id (partial)'];
        } else {
            $report[] = ['warn', "duplicate payment_id values exist ({$dupPaymentId}) - unique index NOT created; review manually"];
        }
        if ($dupTxid === 0) {
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_pi_payments_txid_unique ON pi_payments(txid) WHERE txid IS NOT NULL');
            $report[] = ['ok', 'unique index on pi_payments.txid (partial)'];
        } else {
            $report[] = ['warn', "duplicate txid values exist ({$dupTxid}) - unique index NOT created"];
        }
        if ($dupOrderRef === 0) {
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_orders_pi_payment_unique ON orders(pi_payment_id) WHERE pi_payment_id IS NOT NULL');
            $report[] = ['ok', 'unique index on orders.pi_payment_id (partial)'];
        } else {
            $report[] = ['warn', "duplicate orders.pi_payment_id values exist ({$dupOrderRef}) - unique index NOT created"];
        }

        // Seed default categories only when none exist.
        $categoryCount = (int) $db->query('SELECT COUNT(*) FROM categories')->fetchColumn();
        if ($categoryCount === 0) {
            $stmt = $db->prepare('INSERT INTO categories (name) VALUES (?)');
            foreach (['Electronics', 'Real Estate', 'Apartments', 'Services', 'Other Services', 'Vehicles'] as $c) {
                $stmt->execute([$c]);
            }
            $report[] = ['add', 'default categories seeded'];
        } else {
            $report[] = ['ok', "{$categoryCount} categories already present"];
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $report;
}

/**
 * v2 - PI SIGN-IN (new Pi Browser ecosystem, OAuth implicit flow).
 * Adds the columns the Pi Sign-in identity system uses and the indexes
 * that keep uid lookups instant and unique. Fully idempotent: safe on
 * databases where the old checkout wallet-link flow already ran.
 */
function nexera_migration_pi_signin(PDO $db): array
{
    $report = [];

    // Column upgrades - idempotent, works on every existing database.
    // (ensure_column() builds the ALTER TABLE statement itself.)
    nexera_migration_ensure_column($db, 'users', 'pi_wallet_address', 'pi_wallet_address TEXT DEFAULT NULL', $report);
    nexera_migration_ensure_column($db, 'users', 'pi_linked_at',      'pi_linked_at TEXT DEFAULT NULL', $report);

    $db->beginTransaction();
    try {
        // Fast lookup of the account behind a Pi uid (sign-in hot path).
        $db->exec('CREATE INDEX IF NOT EXISTS idx_users_pi_uid ON users(pi_uid)');
        $report[] = ['ok', 'index idx_users_pi_uid'];

        // Uniqueness guarantee - only when the existing data allows it.
        // Prevents two accounts from ever sharing one Pi identity
        // (cross-account wallet/identity takeover defense).
        $dupUid = (int) $db->query(
            "SELECT COUNT(*) FROM (SELECT pi_uid FROM users WHERE pi_uid IS NOT NULL AND pi_uid <> ''
             GROUP BY pi_uid HAVING COUNT(*) > 1)"
        )->fetchColumn();
        if ($dupUid === 0) {
            $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_pi_uid_unique ON users(pi_uid) WHERE pi_uid IS NOT NULL AND pi_uid <> ''");
            $report[] = ['ok', 'unique index on users.pi_uid (partial)'];
        } else {
            $report[] = ['warn', "duplicate pi_uid values exist ({$dupUid}) - unique index NOT created; resolve duplicates then re-run migrate.php"];
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $report;
}

// ---------------------------------------------------------------------------
// Runner
// ---------------------------------------------------------------------------

/**
 * Execute one pending migration and stamp its version. Returns the
 * report lines on success; throws on failure (version NOT stamped,
 * safe to retry). Requires the lock to be held by the caller.
 */
function nexera_migration_run(PDO $db, int $version, string $name, callable $up): array
{
    $report = $up($db);
    nexera_migration_stamp($db, $version, $name);
    return $report;
}

/**
 * AUTO-MIGRATION entry point used by the runtime bootstrap
 * (config/db.php). Runs at most once per deployment: after success the
 * applied version matches and every later request is a pure read.
 *
 * $dataDir/$logDir locate the lock + deferral flag files.
 *
 * Returns TRUE when the database is now at the current version.
 */
function nexera_migration_autorun(PDO $db, string $dataDir, string $logDir): bool
{
    $pending = nexera_migration_pending($db);
    if (empty($pending)) {
        return true; // already current - no writes, not even a probe
    }

    // Read-only database: defer honestly, log once per TTL window.
    // (The schema contract check that follows decides whether pages can
    // still be served with the current - unmigrated - schema.)
    list($writeOk, $writeKind, $writeMsg) = nexera_probe_sqlite_write($db);
    if (!$writeOk) {
        if (!nexera_migration_deferred_recently($dataDir, $logDir)) {
            nexera_migration_mark_deferred($dataDir, $logDir);
            error_log('[NEXERA MIGRATE] Schema version behind (' . count($pending) . ' pending) but the database is read-only'
                . ' (' . $writeKind . ') - automatic migration deferred until write access is restored.'
                . ' Pages that need only the existing schema keep serving; migrate.php can apply it explicitly.');
        }
        return false;
    }

    // Writable: run the pending migrations under the lock. When another
    // process already holds the lock, wait (bounded) for it to finish.
    $lock = null;
    $waitedMs = 0;
    while (true) {
        $lock = nexera_migration_lock_acquire($dataDir);
        if ($lock !== null) {
            break;
        }
        // Someone else may have just finished the migration.
        if (empty(nexera_migration_pending($db))) {
            return true;
        }
        if ($waitedMs >= 10000) {
            // Still locked after 10s and not current - do NOT write.
            // The contract check below reports the true state.
            error_log('[NEXERA MIGRATE] Another process holds the migration lock; proceeding without migrating.');
            return false;
        }
        usleep(250000);
        $waitedMs += 250;
    }

    try {
        // Re-check under the lock (another request may have completed it).
        $pending = nexera_migration_pending($db);
        foreach ($pending as $m) {
            list($version, $name, $up) = $m;
            $report = nexera_migration_run($db, $version, $name, $up);
            foreach ($report as $line) {
                // Compact single-line logging per step for the audit trail.
                error_log('[NEXERA MIGRATE] v' . $version . ' ' . $name . ': [' . $line[0] . '] ' . $line[1]);
            }
            error_log('[NEXERA MIGRATE] Automatically applied migration v' . $version . ' (' . $name . ')');
        }
        return empty(nexera_migration_pending($db));
    } catch (Throwable $e) {
        error_log('[NEXERA MIGRATE] Automatic migration FAILED (not stamped, will retry on the next request): ' . $e->getMessage());
        return false;
    } finally {
        nexera_migration_lock_release($lock);
    }
}
