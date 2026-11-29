<?php
/**
 * NEXERA AFRICA - Pi Network Configuration (SINGLE SOURCE OF TRUTH)
 * ------------------------------------------------------------------
 * SECURity note: the previous version of this file contained a HARDCODED
 * Pi API key as a "backwards-compatible fallback". A secret that has ever
 * been committed to source code must be treated as COMPROMISED. The
 * fallback has been removed.
 *
 *   >>> ACTION REQUIRED BY DEPLOYMENT OWNER <<<
 *   The key that was hardcoded here must be ROTATED/REVOKED in the Pi
 *   Developer Portal immediately, and the new key placed ONLY in .env
 *   (or the server environment): PI_API_KEY=...
 *
 * The key is now loaded exclusively from the environment. If it is missing
 * the payment endpoints fail safely with a clear server-side configuration
 * error (503) - they never fall back to a baked-in secret.
 *
 * Mode consistency: PI_SANDBOX_MODE drives BOTH the backend API base URL
 * selection and the frontend SDK sandbox flag (served via
 * api/pi_payment.php?action=config), so the frontend and backend can never
 * end up on different networks. Production must explicitly set
 * PI_SANDBOX_MODE=false - a missing value FAILS SAFE to an explicit
 * configuration error instead of silently defaulting to test mode.
 */

if (defined('NEXERA_PI_CONFIG_LOADED')) {
    return;
}
define('NEXERA_PI_CONFIG_LOADED', true);

if (file_exists(__DIR__ . '/env.php')) {
    require_once __DIR__ . '/env.php';
}

if (!defined('PI_API_KEY')) {
    // Environment ONLY. Empty string = not configured (payment APIs fail safe).
    $apiKey = (string) getenv('PI_API_KEY');
    define('PI_API_KEY', $apiKey);
}

if (!defined('PI_API_URL')) {
    $url = (string) getenv('PI_API_URL');
    define('PI_API_URL', ($url !== '' ? $url : 'https://api.minepi.com/v2'));
}

if (!defined('PI_SANDBOX_MODE')) {
    $raw = strtolower((string) getenv('PI_SANDBOX_MODE'));
    if ($raw === '') {
        // Fail-safe: production MUST be explicit. If neither true nor false is
        // configured we mark the config as unresolved so payment actions can
        // refuse to run (see nexera_pi_config_error()).
        define('PI_SANDBOX_MODE', false);
        define('PI_SANDBOX_MODE_UNSET', true);
    } else {
        define('PI_SANDBOX_MODE', in_array($raw, ['1', 'true', 'yes', 'on'], true));
    }
}

if (!defined('PI_APP_NAME')) {
    define('PI_APP_NAME', getenv('PI_APP_NAME') ?: 'Nexera Africa');
}

if (!defined('PI_SDK_VERSION')) {
    define('PI_SDK_VERSION', getenv('PI_SDK_VERSION') ?: '2.0');
}

// HTTP timeout (seconds) for outbound calls to the Pi Platform API.
if (!defined('PI_API_TIMEOUT')) {
    define('PI_API_TIMEOUT', 15);
}

// Payment approval grace window (Pi auto-expires unapproved payments ~3min).
if (!defined('PI_APPROVAL_WINDOW_SECONDS')) {
    define('PI_APPROVAL_WINDOW_SECONDS', 180);
}

// ---------------------------------------------------------------------------
// Pi Sign-in (OAuth 2.0 implicit flow) - the NEW Pi Browser ecosystem login.
// Docs: pi-apps/pi-platform-docs "pi-sign-in.md".
//   - The client_id is PUBLIC (implicit flow issues no client_secret).
//   - redirect_uri must be registered in the Developer Portal and must live
//     on the verified app domain.
//   - Scopes today: username, wallet_address (payments is NOT available via
//     Pi Sign-in; checkout keeps the SDK Pi.authenticate flow for payments).
// ---------------------------------------------------------------------------

if (!defined('PI_OAUTH_CLIENT_ID')) {
    // From the Developer Portal "Pi Sign-in" section. Public value.
    define('PI_OAUTH_CLIENT_ID', trim((string) getenv('PI_OAUTH_CLIENT_ID')));
}

if (!defined('PI_SIGNIN_ENABLED')) {
    $raw = strtolower((string) getenv('PI_SIGNIN_ENABLED'));
    if ($raw === '') {
        // Default: enabled automatically once a client_id is configured.
        define('PI_SIGNIN_ENABLED', PI_OAUTH_CLIENT_ID !== '');
    } else {
        define('PI_SIGNIN_ENABLED', in_array($raw, ['1', 'true', 'yes', 'on'], true));
    }
    unset($raw);
}

if (!defined('PI_SIGNIN_REDIRECT_URI')) {
    // Exact URI registered in the Developer Portal. Empty = derive from
    // APP_BASE_URL (/pi_signin_callback.php).
    define('PI_SIGNIN_REDIRECT_URI', trim((string) getenv('PI_SIGNIN_REDIRECT_URI')));
}

if (!defined('PI_SIGNIN_SCOPES')) {
    // Space-delimited. Only 'username' and 'wallet_address' are valid today.
    define('PI_SIGNIN_SCOPES', trim((string) getenv('PI_SIGNIN_SCOPES')) ?: 'username wallet_address');
}

if (!defined('PI_OAUTH_AUTHORIZE_URL')) {
    // Pi Sign-in authorization server (per the official integration guide).
    define('PI_OAUTH_AUTHORIZE_URL', trim((string) getenv('PI_OAUTH_AUTHORIZE_URL')) ?: 'https://accounts.pinet.com/oauth/authorize');
}

/**
 * Fail-safe configuration gate for payment operations.
 * Returns a human-readable configuration error string, or null when the
 * Pi integration is correctly configured.
 */
function nexera_pi_config_error(): ?string
{
    if (PI_API_KEY === '' || PI_API_KEY === 'your_pi_test_api_key_here' || PI_API_KEY === 'change-me') {
        return 'Pi API key is not configured on the server (PI_API_KEY in .env).';
    }
    if (defined('PI_SANDBOX_MODE_UNSET')) {
        return 'Pi sandbox mode is not configured (PI_SANDBOX_MODE must be true or false in .env).';
    }
    return null;
}
