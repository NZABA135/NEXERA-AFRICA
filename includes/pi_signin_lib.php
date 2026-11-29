<?php
/**
 * NEXERA AFRICA - Pi Sign-in (OAuth) Library
 * ==================================================================
 * Implements the NEW Pi Browser ecosystem sign-in system
 * ("Pi Sign-in" - OAuth 2.0 implicit flow via accounts.pinet.com).
 *
 * Official flow (pi-platform-docs / pi-sign-in.md):
 *   1. Frontend redirects the browser to
 *          https://accounts.pinet.com/oauth/authorize
 *              ?response_type=token
 *              &client_id=PI_OAUTH_CLIENT_ID
 *              &redirect_uri=PI_SIGNIN_REDIRECT_URI
 *              &scope=username+wallet_address
 *              &state=RANDOM_OPAQUE_STRING
 *   2. The user authenticates inside Pi Browser and approves the app.
 *   3. Pi redirects back to redirect_uri with the token in the URL
 *      FRAGMENT (#access_token=...&state=...) - fragments never reach
 *      PHP, so pi_signin_callback.php reads it in JavaScript and POSTs
 *      the token here.
 *   4. The server verifies the state (CSRF binding), verifies the
 *      access token against GET https://api.minepi.com/v2/me
 *      (Authorization: Bearer ...), finds or creates the Nexera
 *      account keyed on the app-specific uid, and mints the PHP session.
 *
 * SECURITY MODEL:
 *   - state is generated server-side, stored in the PHP session, is
 *     single-use, expires after 10 minutes and is compared with
 *     hash_equals(). The OAuth state doubles as the CSRF defense for
 *     this flow (same binding pattern the docs require client-side).
 *   - The Pi uid is NEVER trusted from the browser - always re-verified
 *     through /v2/me with the bearer token (same canonical verifier the
 *     payment engine uses, pi_verify_access_token()).
 *   - uid is APP-SPECIFIC and stable per user for THIS app (per the
 *     official Pi Sign-in docs) - it is the account key. The same value
 *     the legacy Pi.authenticate() flow stores in users.pi_uid, so
 *     accounts linked at checkout before this upgrade sign in to the
 *     SAME account.
 *   - Auto-created accounts are passwordless (uncrackable random hash),
 *     role 'user', with a clearly-marked placeholder email.
 *
 * DEPENDENCIES: config/bootstrap.php must be loaded first
 * (env -> session -> db -> functions). This file adds NO output.
 * ==================================================================
 */

if (defined('NEXERA_PI_SIGNIN_LIB_LOADED')) {
    return;
}
define('NEXERA_PI_SIGNIN_LIB_LOADED', true);

require_once __DIR__ . '/../config/pi.php';

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

/** True when Pi Sign-in can run: explicitly enabled AND a client_id exists. */
function pi_signin_enabled(): bool
{
    return PI_SIGNIN_ENABLED && PI_OAUTH_CLIENT_ID !== '';
}

/**
 * The exact redirect URI registered in the Developer Portal.
 * Falls back to APP_BASE_URL + /pi_signin_callback.php when the dedicated
 * env var is empty. Returns '' when it cannot be determined.
 */
function pi_signin_redirect_uri(): string
{
    if (PI_SIGNIN_REDIRECT_URI !== '') {
        return PI_SIGNIN_REDIRECT_URI;
    }
    $base = rtrim((string) env('APP_BASE_URL', ''), '/');
    return ($base !== '' && preg_match('#^https://#i', $base))
        ? $base . '/pi_signin_callback.php'
        : '';
}

/**
 * Scopes requested from the consent screen. Only the scopes the Pi
 * Sign-in service actually issues today are honored: username,
 * wallet_address (the payments scope is NOT available via Pi Sign-in;
 * checkout keeps using the SDK Pi.authenticate flow for payments).
 */
function pi_signin_scopes(): array
{
    $parts = preg_split('/[\s,]+/', trim(PI_SIGNIN_SCOPES)) ?: [];
    $valid = array_values(array_intersect($parts, ['username', 'wallet_address']));
    return $valid !== [] ? $valid : ['username'];
}

/** Full authorization URL (plain OAuth - no SDK required). */
function pi_signin_authorize_url(): string
{
    return PI_OAUTH_AUTHORIZE_URL;
}

// ---------------------------------------------------------------------------
// State management (OAuth CSRF protection, bound to the PHP session)
// ---------------------------------------------------------------------------

/**
 * Accept only same-site relative redirect targets for the post-login hop.
 * Rejects absolute URLs, protocol-relative URLs ("//host/..."), schemes,
 * control characters and overlong values. Defaults to the marketplace.
 */
function pi_signin_sanitize_return_to(string $returnTo): string
{
    $returnTo = trim($returnTo);
    if ($returnTo === '' || $returnTo === '/') {
        return 'marketplace.php';
    }
    // Control characters / whitespace tricks are out.
    if (preg_match('/[\x00-\x1F\x7F]/', $returnTo)) {
        return 'marketplace.php';
    }
    // Any URL scheme ("https:", "javascript:", "data:"...) is out.
    if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $returnTo)) {
        return 'marketplace.php';
    }
    // Protocol-relative "//host/..." is out.
    if (strpos($returnTo, '//') === 0) {
        return 'marketplace.php';
    }
    if (strlen($returnTo) > 512) {
        return 'marketplace.php';
    }
    return $returnTo;
}

/** Issue a fresh single-use state bound to the current session. */
function pi_signin_issue_state(string $returnTo = ''): string
{
    $state = bin2hex(random_bytes(16));
    $_SESSION['pi_signin_state']       = $state;
    $_SESSION['pi_signin_state_time']  = time();
    $_SESSION['pi_signin_return_to']   = pi_signin_sanitize_return_to($returnTo);
    return $state;
}

/**
 * Consume the state issued for this session. One-time, 10-minute TTL.
 * Returns the sanitized return-to target on success, null on any mismatch.
 */
function pi_signin_consume_state(string $state): ?string
{
    $expected = $_SESSION['pi_signin_state'] ?? null;
    $issuedAt = (int) ($_SESSION['pi_signin_state_time'] ?? 0);
    if ($expected === null || $state === '') {
        return null;
    }
    if (!hash_equals($expected, (string) $state)) {
        return null;
    }
    if ($issuedAt <= 0 || (time() - $issuedAt) > 600) {
        pi_signin_clear_state();
        return null; // expired - the user took too long on the consent screen
    }
    $returnTo = (string) ($_SESSION['pi_signin_return_to'] ?? 'marketplace.php');
    pi_signin_clear_state();
    return pi_signin_sanitize_return_to($returnTo);
}

function pi_signin_clear_state(): void
{
    unset($_SESSION['pi_signin_state'], $_SESSION['pi_signin_state_time'], $_SESSION['pi_signin_return_to']);
}

// ---------------------------------------------------------------------------
// Account resolution: find by Pi uid, otherwise auto-create
// ---------------------------------------------------------------------------

/**
 * Normalize a Pi username into a safe local username component.
 * Pi usernames are simple identifiers; anything outside the safe set is
 * dropped, the result is capped and never empty.
 */
function pi_signin_clean_username(string $piUsername, string $uid): string
{
    $clean = preg_replace('/[^A-Za-z0-9._-]+/', '', $piUsername);
    $clean = trim((string) $clean, "._-");
    if ($clean === '') {
        $clean = 'pioneer' . substr(bin2hex(hash('sha256', $uid, true)), 0, 6);
    }
    if (strlen($clean) > 32) {
        $clean = substr($clean, 0, 32);
    }
    return $clean;
}

/**
 * Synthetic email for passwordless Pi accounts (users.email is NOT NULL
 * UNIQUE in the schema). The Pi uid is app-specific and unique, so the
 * address is unique by construction and visibly a placeholder.
 */
function pi_signin_placeholder_email(string $uid): string
{
    return 'pi-' . $uid . '@users.nexera.invalid';
}

/**
 * Find the account for a verified Pi identity, or auto-create one.
 * Returns ['user' => row|array, 'created' => bool] or null when the
 * database rejects the operation.
 */
function pi_signin_find_or_create_user(string $uid, string $piUsername, string $walletAddress = ''): ?array
{
    global $db;

    $uid = trim($uid);
    if ($uid === '' || strlen($uid) > 128) {
        return null;
    }

    // 1) Existing account already linked to this Pi identity.
    $stmt = $db->prepare("SELECT * FROM users WHERE pi_uid = ? LIMIT 1");
    $stmt->execute([$uid]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user) {
        // Keep the stored Pi profile fresh (last-verified stamp).
        $stmt = $db->prepare(
            "UPDATE users SET pi_username = ?, pi_linked_at = datetime('now'),
                    pi_wallet_address = CASE WHEN ? <> '' THEN ? ELSE pi_wallet_address END
             WHERE id = ?"
        );
        $stmt->execute([$piUsername, $walletAddress, $walletAddress, (int) $user['id']]);
        // Reflect the refresh in the returned row.
        $user['pi_username']      = $piUsername;
        $user['pi_linked_at']     = date('Y-m-d H:i:s');
        if ($walletAddress !== '') {
            $user['pi_wallet_address'] = $walletAddress;
        }
        return ['user' => $user, 'created' => false];
    }

    // 2) Auto-create a passwordless account for this Pi pioneer.
    if (!nexera_db_require_writable('pi_signin')) {
        return null;
    }

    $base     = pi_signin_clean_username($piUsername, $uid);
    $username = $base;
    $suffix   = 0;
    while (true) {
        $stmt = $db->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        if (!$stmt->fetch()) {
            break;
        }
        $suffix++;
        if ($suffix > 50) {
            // Extremely defensive: fall back to a uid-derived suffix.
            $username = $base . '-' . substr(bin2hex(hash('sha256', $uid, true)), 0, 6);
            break;
        }
        $username = $base . '-' . $suffix;
    }

    $email    = pi_signin_placeholder_email($uid);
    $stmt     = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        // Cannot happen for a unique uid; refuse rather than collide.
        return null;
    }

    // Uncrackable random secret: password login on this account is
    // effectively disabled until the owner sets a real password.
    $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT);

    $insert = $db->prepare(
        "INSERT INTO users
            (username, email, phone, password, role, verified, blocked,
             pi_uid, pi_username, pi_wallet_address, pi_linked_at, created_at)
         VALUES (?, ?, NULL, ?, 'user', 1, 0, ?, ?, ?, datetime('now'), datetime('now'))"
    );
    $insert->execute([$username, $email, $passwordHash, $uid, $piUsername, $walletAddress]);

    $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([(int) $db->lastInsertId()]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return null;
    }
    return ['user' => $user, 'created' => true];
}

// ---------------------------------------------------------------------------
// Session minting
// ---------------------------------------------------------------------------

/**
 * Mint the Nexera session for a Pi-signed-in account.
 * Mirrors the password login flow: fresh session ID after the privilege
 * change, stale pre-login CSRF/wallet keys cleared, welcome popup armed.
 */
function pi_signin_login_user(array $user, bool $created): void
{
    session_regenerate_id(true);

    // Same hygiene as login.php: drop pre-login CSRF + stale wallet keys.
    unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time'], $_SESSION['pi_uid']);
    pi_signin_clear_state();

    $_SESSION['user_id']      = (int) $user['id'];
    $_SESSION['role']         = (string) $user['role'];
    $_SESSION['username']     = (string) $user['username'];
    $_SESSION['pi_uid']       = (string) ($user['pi_uid'] ?? '');
    $_SESSION['login_success'] = true;

    security_log($created ? 'login_success_pi_signin_created' : 'login_success_pi_signin', [
        'user_id' => (int) $user['id'],
        'pi_uid'  => (string) ($user['pi_uid'] ?? ''),
        'role'    => (string) $user['role'],
    ]);
}
