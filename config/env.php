<?php
/**
 * NEXERA AFRICA - Environment Loader (SQLite Edition)
 * ------------------------------------------------------------------
 * Loads .env at the project root and exposes generic helpers plus
 * application/SQLite settings.
 *
 * Pi Network settings (PI_API_KEY, PI_API_URL, PI_SANDBOX_MODE, ...) are
 * owned by config/pi.php - the single source of truth for Pi. They are
 * deliberately NOT defined here so that pi.php can enforce a fail-safe
 * "mode must be explicitly configured" policy for production.
 */

if (defined('NEXERA_ENV_LOADED')) {
    return;
}
define('NEXERA_ENV_LOADED', true);

/**
 * Load a .env file into the process environment (real env vars win).
 */
function loadEnvFile(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        if (strpos($line, 'export ') === 0) {
            $line = substr($line, 7);
        }
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last  = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }
        if (getenv($key) === false) {
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }
}

// Load .env from project root (one level above /config).
loadEnvFile(dirname(__DIR__) . '/.env');

/**
 * Read an env value with a default fallback.
 */
function env(string $key, $default = null)
{
    $value = getenv($key);
    return ($value === false || $value === '') ? $default : $value;
}

/**
 * Read a boolean env value.
 */
function envBool(string $key, bool $default): bool
{
    $value = strtolower((string) env($key, ''));
    if ($value === '') {
        return $default;
    }
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

// ----- SQLite Database Configuration -----
define('DB_PATH', env('DB_PATH', ''));          // '' = project /data directory
define('DB_FILE', env('DB_FILE', 'nexera.db')); // canonical database file

// ----- Application Settings -----
define('APP_LOG_DIR', dirname(__DIR__) . '/logs');
define('APP_BASE_URL', env('APP_BASE_URL', ''));
// Debug flag: verbose errors in responses are ONLY for local development.
// Backward compatible with the old PI_ALLOW_HTTP flag, but defaults to FALSE.
define('APP_DEBUG', envBool('APP_DEBUG', envBool('PI_ALLOW_HTTP', false)));
