<?php
/**
 * NEXERA AFRICA - Pi Sign-in API (new Pi Browser ecosystem, OAuth implicit)
 * ==================================================================
 * Canonical endpoint for the Pi Sign-in login system. Complements (never
 * replaces) the payment API: Pi Sign-in handles IDENTITY only - the
 * payments scope is not available through OAuth today, so checkout keeps
 * using the SDK Pi.authenticate flow for payments.
 *
 * Actions (?action=...):
 *   - config   GET, public   -> {enabled, clientId, redirectUri, scopes,
 *                               authorizeUrl} for static frontends.
 *   - verify   POST, JSON    -> {accessToken, state} from
 *                               pi_signin_callback.php. Verifies the
 *                               OAuth state (session-bound, one-time),
 *                               verifies the access token against the
 *                               Pi Platform API (/v2/me), finds or
 *                               auto-creates the account keyed on the
 *                               app-specific uid, mints the session and
 *                               returns the post-login redirect target.
 *
 * CORS: same-origin only (like api/pi_payment.php) - no CORS headers are
 * emitted, cross-origin JavaScript cannot read the responses.
 *
 * CSRF NOTE: the OAuth `state` IS the CSRF defense for this flow - it is
 * issued by the server into the session, carried through Pi's authorize
 * redirect and verified single-use with hash_equals(). The verify POST
 * can therefore not be forged cross-origin even without the regular form
 * token (plus the Origin check below).
 * ==================================================================
 */

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/pi_signin_lib.php';
// Reuses the canonical Pi Platform API verifier (single /v2/me implementation).
require_once __DIR__ . '/../includes/pi_payment_core.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// OPTIONS: cross-origin preflight fails by design (no CORS headers).
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = (string) ($_GET['action'] ?? '');
$input  = [];
if ($method === 'POST' || $method === 'PUT' || $method === 'DELETE') {
    $raw   = file_get_contents('php://input') ?: '';
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST; // form-encoded fallback
    }
}
if (!is_array($input)) {
    $input = [];
}

try {
    switch ($action) {
        case 'config':
            pi_signin_action_config();
            break;

        case 'verify':
            pi_signin_action_verify(is_array($input) ? $input : []);
            break;

        default:
            pi_fail('Unknown action: ' . substr($action, 0, 40), 400);
    }
} catch (PDOException $e) {
    error_log('[NEXERA PI-SIGNIN] DB exception: ' . $e->getMessage());
    pi_fail('Database error.', 500);
} catch (Throwable $e) {
    error_log('[NEXERA PI-SIGNIN] Unhandled exception: ' . $e->getMessage());
    pi_fail('Server error.', 500);
}

// ---------------------------------------------------------------------------

/** GET config: everything a static page needs to run the OAuth redirect. */
function pi_signin_action_config(): void
{
    if (!pi_signin_enabled()) {
        pi_respond([
            'enabled'     => false,
            'reason'      => 'Pi Sign-in is not configured on this deployment '
                . '(PI_OAUTH_CLIENT_ID / PI_SIGNIN_ENABLED in .env).',
        ]);
    }
    pi_respond([
        'enabled'      => true,
        'clientId'     => PI_OAUTH_CLIENT_ID,
        'redirectUri'  => pi_signin_redirect_uri(),
        'scopes'       => pi_signin_scopes(),
        'authorizeUrl' => pi_signin_authorize_url(),
        'appName'      => PI_APP_NAME,
    ]);
}

/**
 * POST verify: the final server-side step of the Pi Sign-in flow.
 * Body: {"accessToken": "...", "state": "..."} (from the URL fragment).
 */
function pi_signin_action_verify(array $input): void
{
    global $db;

    if (!pi_signin_enabled()) {
        pi_fail('Pi Sign-in is not configured on this deployment.', 503);
    }

    // Same-origin defense in depth: when the browser sends Origin it must
    // be this site (the callback page is same-origin by construction).
    // Host comparison is port-aware: HTTP_HOST carries the port when the
    // site runs on a non-standard one, so both the bare host and the full
    // authority (host:port) are accepted - anything else is rejected.
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host   = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($origin !== '' && $host !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        if (!is_string($originHost) || $originHost === '') {
            security_log('pi_signin_origin_malformed', ['origin' => substr($origin, 0, 100)]);
            pi_fail('Cross-origin request rejected.', 403);
        }
        $hostBare = strtolower($host);
        if (($p = strpos($hostBare, ':')) !== false) {
            $hostBare = substr($hostBare, 0, $p);
        }
        $originHostLower = strtolower($originHost);
        $originAuthority = $originHostLower . ($originPort ? ':' . $originPort : '');
        $hostAuthority   = strtolower($host);
        if ($originHostLower !== $hostBare && $originAuthority !== $hostAuthority) {
            security_log('pi_signin_origin_mismatch', ['origin_host' => $originHostLower]);
            pi_fail('Cross-origin request rejected.', 403);
        }
    }

    // 1) Consume the OAuth state (one-time, session-bound, 10-minute TTL).
    $state    = (string) ($input['state'] ?? '');
    $returnTo = pi_signin_consume_state($state);
    if ($returnTo === null) {
        security_log('pi_signin_state_invalid');
        pi_fail('Pi Sign-in session expired or invalid. Please start the sign-in again.', 403, [
            'code' => 'STATE',
        ]);
    }

    // 2) Verify the access token with the Pi Platform API (/v2/me).
    $accessToken = trim((string) ($input['accessToken'] ?? ''));
    if ($accessToken === '') {
        security_log('pi_signin_missing_token');
        pi_fail('Missing Pi access token.', 400);
    }
    $identity = pi_verify_access_token($accessToken);
    if ($identity === null || empty($identity['uid'])) {
        security_log('pi_signin_invalid_token');
        pi_fail('Pi verification failed: token rejected by the Pi API.', 401, [
            'code' => 'TOKEN',
        ]);
    }
    $uid          = (string) $identity['uid'];
    $piUsername   = (string) ($identity['username'] ?? '');
    $walletAddress = (string) ($identity['wallet_address'] ?? '');

    // 3) Find the account for this Pi identity, or auto-create it.
    $resolved = pi_signin_find_or_create_user($uid, $piUsername, $walletAddress);
    if ($resolved === null) {
        security_log('pi_signin_account_error', ['pi_uid' => substr($uid, 0, 8) . '...']);
        pi_fail('Could not open your account right now. Please try again.', 500);
    }
    $user    = $resolved['user'];
    $created = $resolved['created'];

    // 4) Blocked accounts never get a session (same message as password login).
    if (!empty($user['blocked'])) {
        security_log('login_blocked_account_pi_signin', ['user_id' => (int) $user['id']]);
        pi_fail('Your account has been blocked. Please contact support.', 403, [
            'code' => 'BLOCKED',
        ]);
    }

    // 5) Mint the Nexera session and hand back the redirect target.
    pi_signin_login_user($user, $created);

    pi_respond([
        'status'   => 'ok',
        'redirect' => $returnTo,
        'username' => (string) $user['username'],
        'pi'       => (string) ($user['pi_username'] ?? $piUsername),
        'created'  => $created,
        'role'     => (string) $user['role'],
    ]);
}
