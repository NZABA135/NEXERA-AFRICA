<?php
/**
 * NEXERA AFRICA - Canonical Pi Payment Engine (SINGLE SOURCE OF TRUTH)
 * ==================================================================
 * Every payment code path in the application funnels through this file:
 *
 *   api/pi_payment.php        -> canonical API endpoint (router below)
 *   pi_payment_gateway.php    -> legacy compatibility wrapper
 *   approve_payment.php       -> legacy compatibility wrapper
 *   complete_payment.php      -> legacy compatibility wrapper
 *   api/pi_handler.php        -> legacy include shim
 *
 * SECURITY MODEL (enforced on every action):
 *   1. Authentication: a valid Nexera session (login) is required for all
 *      state-changing actions. No anonymous payment operations.
 *   2. CSRF: JSON requests must carry the session token in the
 *      X-CSRF-Token header (see includes/functions.php).
 *   3. Server-authoritative pricing: the client sends ONLY the item type/id.
 *      The payable amount is ALWAYS loaded from SQLite. Any client-supplied
 *      amount is ignored. Manipulating ?amount= in the URL changes nothing.
 *   4. Ownership: a payment can only be approved/completed/cancelled by the
 *      authenticated user that created it, AND the Pi payment's user_uid
 *      (returned by the Pi Platform API - never trusted from the browser)
 *      must match the Pi wallet linked to that user's account.
 *   5. State machine: initialized -> approved -> completed. Terminal states
 *      are never left. Invalid transitions are rejected and logged.
 *   6. Idempotency: repeating complete/cancel/incomplete for an
 *      already-processed payment is safe and returns the current state
 *      without creating duplicate records.
 *   7. Atomicity: the local order is marked paid in the SAME SQLite
 *      transaction that marks the pi_payments row completed. If the DB
 *      write fails after Pi completed the payment, the response is an
 *      error (never a false success) and a CRITICAL log entry is written.
 *
 * Pi API KEY: loaded from the server environment only (config/pi.php).
 * There is no hardcoded fallback; a missing key fails safely (503).
 */

if (!defined('NEXERA_PI_CORE_LOADED')) {
    define('NEXERA_PI_CORE_LOADED', true);
} else {
    return;
}

require_once __DIR__ . '/../config/pi.php';
require_once __DIR__ . '/../includes/pi_signin_lib.php';

// ---------------------------------------------------------------------------
// JSON response helpers
// ---------------------------------------------------------------------------

function pi_respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function pi_fail(string $error, int $status = 400, array $extra = []): void
{
    pi_respond(array_merge(['error' => $error], $extra), $status);
}

// ---------------------------------------------------------------------------
// Pi Platform API client (curl with graceful fallback)
// ---------------------------------------------------------------------------

/**
 * Call the Pi Platform API.
 * Returns ['code' => int, 'data' => array|null, 'error' => string|null].
 * The Authorization header (server key) is never exposed in responses/logs.
 * $forcePost sends a body-less POST (Pi's /approve endpoint is a POST with
 * an empty JSON body - the old implementation sent GET and always failed).
 */
function callPiApi(string $endpoint, ?array $payload = null, bool $forcePost = false): array
{
    $url = PI_API_URL . $endpoint;

    $headers = [
        'Authorization: Key ' . PI_API_KEY,
        'Content-Type: application/json',
    ];
    $body = $payload !== null ? json_encode($payload, JSON_UNESCAPED_SLASHES) : null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => PI_API_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif ($forcePost) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return ['code' => 0, 'data' => null, 'error' => $error ?: 'curl_exec failed'];
        }
        return [
            'code'  => $httpCode,
            'data'  => json_decode($response, true),
            'error' => $httpCode >= 400 ? ('HTTP ' . $httpCode) : null,
        ];
    }

    // Fallback when the curl extension is unavailable.
    $opts = [
        'http' => [
            'method'        => ($body !== null || $forcePost) ? 'POST' : 'GET',
            'header'        => implode("\r\n", $headers),
            'timeout'       => PI_API_TIMEOUT,
            'ignore_errors' => true,
        ],
    ];
    if ($body !== null) {
        $opts['http']['content'] = $body;
    } elseif ($forcePost) {
        $opts['http']['content'] = '';
    }
    $ctx    = stream_context_create($opts);
    $resp   = @file_get_contents($url, false, $ctx);
    $code   = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
                $code = (int) $m[1];
            }
        }
    }
    if ($resp === false) {
        return ['code' => 0, 'data' => null, 'error' => 'http request failed'];
    }
    return [
        'code'  => $code,
        'data'  => json_decode($resp, true),
        'error' => $code >= 400 ? ('HTTP ' . $code) : null,
    ];
}

/**
 * Verify a Pi access token (from Pi.authenticate on the frontend) against
 * the Pi Platform API. Returns ['uid'=>..., 'username'=>...] or null.
 * This is how a Nexera account is securely linked to a Pi wallet.
 */
function pi_verify_access_token(string $accessToken): ?array
{
    $accessToken = trim($accessToken);
    if ($accessToken === '' || strlen($accessToken) > 4096) {
        return null;
    }
    $url = PI_API_URL . '/me';
    $headers = ['Authorization: Bearer ' . $accessToken];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => PI_API_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $code     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $opts = ['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers),
                            'timeout' => PI_API_TIMEOUT, 'ignore_errors' => true]];
        $response = @file_get_contents($url, false, stream_context_create($opts));
        $code     = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int) $m[1];
            }
        }
    }
    if ($code !== 200 || $response === false) {
        return null;
    }
    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['uid'])) {
        return null;
    }
    return [
        'uid'      => (string) $data['uid'],
        'username' => (string) ($data['username'] ?? ''),
    ];
}

// ---------------------------------------------------------------------------
// Payment state machine
// ---------------------------------------------------------------------------

/** Allowed transitions. Terminal states have none. */
function pi_allowed_transitions(string $from): array
{
    switch ($from) {
        case 'initialized': return ['approved', 'cancelled', 'interrupted', 'failed'];
        case 'approved':    return ['completed', 'cancelled', 'interrupted', 'failed'];
        case 'interrupted': return ['initialized', 'failed', 'cancelled'];
        default:            return []; // completed, cancelled, failed are terminal
    }
}

function pi_transition_allowed(string $from, string $to): bool
{
    return in_array($to, pi_allowed_transitions($from), true);
}

// ---------------------------------------------------------------------------
// Item / price resolution (SERVER-AUTHORITATIVE)
// ---------------------------------------------------------------------------

/**
 * Load the purchasable item and its authoritative price from SQLite.
 * Returns ['type','id','title','price','seller_user_id'] or null.
 * The client-provided amount is NEVER used.
 */
function pi_resolve_purchase_item(string $itemType, int $itemId): ?array
{
    global $db;
    if ($itemId <= 0) {
        return null;
    }

    if ($itemType === 'product') {
        $row = get_product_by_id($itemId);
        if (!$row) return null;
        $price = (float) ($row['price_pi'] ?? 0);
        if ($price <= 0) return null;
        if (isset($row['status']) && $row['status'] !== 'active') return null;
        return [
            'type'           => 'product',
            'id'             => (int) $row['id'],
            'title'          => (string) ($row['title'] ?? 'Product'),
            'price'          => $price,
            'seller_user_id' => $row['user_id'] ?? ($row['vendor_id'] ?? null),
        ];
    }

    if ($itemType === 'listing') {
        $row = get_listing_by_id($itemId);
        if (!$row) return null;
        $price = (float) ($row['price'] ?? 0);
        if ($price <= 0) return null;
        if (isset($row['status']) && $row['status'] !== 'active') return null;
        return [
            'type'           => 'listing',
            'id'             => (int) $row['id'],
            'title'          => (string) ($row['title'] ?? 'Listing'),
            'price'          => $price,
            'seller_user_id' => $row['user_id'] ?? null,
        ];
    }

    return null;
}

/** Generate a unique, human-readable order id. */
function pi_generate_order_id(): string
{
    return 'NEXERA-' . strtoupper(bin2hex(random_bytes(6))) . '-' . time();
}

// ---------------------------------------------------------------------------
// Auth guards for API actions
// ---------------------------------------------------------------------------

/** Require a logged-in session for a state-changing payment action. */
function pi_require_session_user(): int
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) {
        pi_fail('Authentication required. Please log in.', 401);
    }
    $userId = (int) $_SESSION['user_id'];

    // Blocked accounts may not transact.
    global $db;
    $stmt = $db->prepare("SELECT blocked FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $blocked = $stmt->fetchColumn();
    if ($blocked === false) {
        pi_fail('Account not found.', 401);
    }
    if ((int) $blocked === 1) {
        pi_fail('Account is blocked.', 403);
    }
    return $userId;
}

/** Require CSRF (X-CSRF-Token header) for state-changing payment actions. */
function pi_require_csrf(): void
{
    if (!csrf_validate_request()) {
        pi_fail('Invalid or missing CSRF token (X-CSRF-Token header).', 403);
    }
}

/** Require administrator role for admin-only payment actions. */
function pi_require_admin_user(): int
{
    $userId = pi_require_session_user();
    if (get_user_role($userId) !== 'admin') {
        security_log('pi_admin_action_denied', ['user_id' => $userId]);
        pi_fail('Administrator privileges required.', 403);
    }
    return $userId;
}

// ---------------------------------------------------------------------------
// Core action implementations
// ---------------------------------------------------------------------------

/** GET config: public, no secrets. Lets static frontends match server mode. */
function pi_action_config(): void
{
    global $db;

    $csrfToken = null;
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
        // The token belongs to THIS session. Exposing it to the same,
        // authenticated, same-origin client is equivalent to embedding it in
        // the page (standard for static/SPA pages). Cross-origin JS cannot
        // read this response (no CORS headers) and cookies are SameSite=Lax.
        $csrfToken = generate_csrf_token();
    }

    // v2.9: Pi Sign-in (OAuth identity) config for static frontends. The
    // client_id is a PUBLIC value (implicit flow, no client_secret).
    $signInEnabled = defined('PI_OAUTH_CLIENT_ID') && PI_OAUTH_CLIENT_ID !== ''
        && defined('PI_SIGNIN_ENABLED') && PI_SIGNIN_ENABLED;

    // Is the logged-in account already linked to a Pi identity? Checkout
    // uses this to skip the separate wallet-link step for users who signed
    // in with Pi (their account already carries the verified uid).
    $piLinked = false;
    $piUsername = null;
    if (!empty($_SESSION['user_id']) && isset($db)) {
        try {
            $stmt = $db->prepare("SELECT pi_uid, pi_username FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([(int) $_SESSION['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['pi_uid'])) {
                $piLinked   = true;
                $piUsername = (string) ($row['pi_username'] ?? '');
            }
        } catch (Throwable $e) {
            error_log('[NEXERA PI] config pi-linked lookup failed: ' . $e->getMessage());
        }
    }

    pi_respond([
        'sandbox'                => (bool) PI_SANDBOX_MODE,
        'mode'                   => PI_SANDBOX_MODE ? 'test' : 'mainnet',
        'sdkVersion'             => PI_SDK_VERSION,
        'appName'                => PI_APP_NAME,
        'approvalWindowSeconds'  => PI_APPROVAL_WINDOW_SECONDS,
        'authenticated'          => !empty($_SESSION['user_id']),
        'csrfToken'              => $csrfToken,
        'piLinked'               => $piLinked,
        'piUsername'             => $piUsername,
        'signIn'                 => [
            'enabled'     => $signInEnabled,
            'clientId'    => $signInEnabled ? PI_OAUTH_CLIENT_ID : null,
            'redirectUri' => $signInEnabled ? pi_signin_redirect_uri() : null,
            'scopes'      => $signInEnabled ? pi_signin_scopes() : null,
        ],
    ]);
}

/**
 * POST auth: verify Pi.authenticate() access token against the Pi API and
 * link the verified wallet to the logged-in Nexera account.
 */
function pi_action_auth(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_auth')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    $accessToken = (string) ($input['accessToken'] ?? '');
    $identity = pi_verify_access_token($accessToken);
    if ($identity === null) {
        security_log('pi_auth_invalid_token', ['user_id' => $userId]);
        pi_fail('Pi authentication failed: token rejected by Pi API.', 401);
    }
    $uid      = $identity['uid'];
    $username = $identity['username'];

    // One wallet per account: if this wallet is already linked to a
    // DIFFERENT account, refuse (prevents cross-account wallet takeover).
    $stmt = $db->prepare("SELECT id, username FROM users WHERE pi_uid = ? AND id != ? LIMIT 1");
    $stmt->execute([$uid, $userId]);
    $other = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($other) {
        security_log('pi_auth_wallet_already_linked', ['user_id' => $userId, 'owner_id' => (int) $other['id']]);
        pi_fail('This Pi wallet is already linked to another account.', 409);
    }

    $stmt = $db->prepare("UPDATE users SET pi_uid = ?, pi_username = ? WHERE id = ?");
    $stmt->execute([$uid, $username, $userId]);
    $_SESSION['pi_uid'] = $uid;

    payment_log('pi_wallet_linked', ['user_id' => $userId, 'pi_uid' => $uid]);
    pi_respond(['status' => 'linked', 'uid' => $uid, 'username' => $username]);
}

/**
 * POST create: pre-create a server-priced pending payment + local order.
 * Client supplies ONLY the item reference; the amount comes from SQLite.
 */
function pi_action_create(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_create')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    // Item reference. Accept explicit item_type/item_id plus the legacy
    // metadata shapes (listing_id / item_id / product_id).
    $meta = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
    $itemType = strtolower(trim((string) ($input['item_type'] ?? ($meta['item_type'] ?? ''))));
    $itemId   = (int) ($input['item_id'] ?? ($meta['item_id'] ?? ($meta['listing_id'] ?? ($meta['product_id'] ?? 0))));

    if ($itemType === '') {
        // Legacy clients (old checkout pages) only sent listing_id/product_id.
        $itemType = isset($meta['product_id']) ? 'product' : 'listing';
    }

    $item = pi_resolve_purchase_item($itemType, $itemId);
    if ($item === null) {
        // SECURITY: never fall back to a client-provided amount. If the item
        // cannot be priced server-side, no payment is created.
        security_log('payment_create_item_not_found', [
            'user_id' => $userId, 'item_type' => $itemType, 'item_id' => $itemId,
        ]);
        pi_fail('Purchase item not found, inactive, or has no valid price.', 404);
    }

    $amount = $item['price']; // SERVER-AUTHORITATIVE price
    $memo   = 'Purchase: ' . $item['title'];
    $orderId = pi_generate_order_id();
    $mode    = PI_SANDBOX_MODE ? 'test' : 'mainnet';

    $metadata = json_encode([
        'item_type' => $item['type'],
        'item_id'   => $item['id'],
        'title'     => $item['title'],
        'memo'      => $memo,
    ], JSON_UNESCAPED_SLASHES);

    try {
        $db->exec('BEGIN IMMEDIATE');
        $stmt = $db->prepare(
            "INSERT INTO pi_payments
                (order_id, payment_id, user_uid, user_id, item_type, item_id, amount, metadata, status, mode, created_at, updated_at)
             VALUES (?, NULL, NULL, ?, ?, ?, ?, ?, 'initialized', ?, datetime('now'), datetime('now'))"
        );
        $stmt->execute([$orderId, $userId, $item['type'], $item['id'], $amount, $metadata, $mode]);

        // Local pending order (atomic with the payment row).
        $order = $db->prepare(
            "INSERT INTO orders (user_id, listing_id, pi_payment_id, txid, amount, status, created_at)
             VALUES (?, ?, ?, NULL, ?, 'pending', datetime('now'))"
        );
        $order->execute([$userId, $item['id'], $orderId, $amount]);

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        error_log('[NEXERA PI] create failed: ' . $e->getMessage());
        pi_fail('Could not create the payment order. Please try again.', 500);
    }

    payment_log('payment_created', [
        'order_id' => $orderId, 'user_id' => $userId,
        'item_type' => $item['type'], 'item_id' => $item['id'], 'amount' => $amount, 'mode' => $mode,
    ]);

    pi_respond([
        'status'                => 'initialized',
        'orderId'               => $orderId,
        'amount'                => $amount,      // server price: used by Pi.createPayment
        'memo'                  => $memo,
        'itemType'              => $item['type'],
        'itemId'                => $item['id'],
        'mode'                  => $mode,
        'approvalWindowSeconds' => PI_APPROVAL_WINDOW_SECONDS,
    ]);
}

/**
 * Locate the local payment row for approve/complete/cancel/incomplete.
 * Prefers order_id; falls back to payment_id (retries). Enforces ownership.
 */
function pi_find_local_payment(?string $orderId, ?string $paymentId, int $userId): ?array
{
    global $db;
    $row = null;
    if ($orderId !== null && $orderId !== '') {
        $stmt = $db->prepare("SELECT * FROM pi_payments WHERE order_id = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row && $paymentId !== null && $paymentId !== '') {
        $stmt = $db->prepare("SELECT * FROM pi_payments WHERE payment_id = ? LIMIT 1");
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) {
        return null;
    }
    // OWNERSHIP: the payment row is bound to the account that created it.
    // Legacy rows with NULL user_id cannot be operated anonymously.
    if ((int) ($row['user_id'] ?? 0) !== $userId) {
        security_log('payment_ownership_violation', [
            'user_id' => $userId, 'order_id' => $row['order_id'] ?? null,
        ]);
        pi_fail('This payment belongs to a different account.', 403);
    }
    return $row;
}

/** POST approve: verify with Pi, persist paymentId, then approve server-side. */
function pi_action_approve(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_approve')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    $cfgErr = nexera_pi_config_error();
    if ($cfgErr !== null) {
        error_log('[NEXERA PI] configuration error: ' . $cfgErr);
        pi_fail('Payment server is not configured correctly. Contact the administrator.', 503);
    }

    $paymentId = trim((string) ($input['paymentId'] ?? ''));
    $orderId   = trim((string) ($input['orderId'] ?? ''));
    if ($paymentId === '' || ($orderId === '' && $paymentId === '')) {
        pi_fail('Missing paymentId or orderId.', 400);
    }
    if (strlen($paymentId) > 128 || !preg_match('/^[A-Za-z0-9_\-]+$/', $paymentId)) {
        security_log('payment_id_format_rejected', ['user_id' => $userId]);
        pi_fail('Invalid payment id format.', 400);
    }

    $local = pi_find_local_payment($orderId !== '' ? $orderId : null, $paymentId, $userId);
    if (!$local) {
        pi_fail('Unknown order.', 404);
    }
    $orderId = (string) $local['order_id'];

    // Idempotent: already approved/completed -> report current state.
    if ($local['status'] === 'completed' || $local['status'] === 'approved') {
        pi_respond(['status' => $local['status'], 'paymentId' => $local['payment_id'], 'orderId' => $orderId]);
    }
    if (!pi_transition_allowed((string) $local['status'], 'approved')) {
        security_log('payment_invalid_transition', [
            'order_id' => $orderId, 'from' => $local['status'], 'to' => 'approved',
        ]);
        pi_fail('Payment cannot be approved from its current state (' . $local['status'] . ').', 409);
    }

    // Ask Pi to verify the payment object (amount + payer identity).
    $verify = callPiApi('/payments/' . urlencode($paymentId));
    if ($verify['code'] !== 200 || !is_array($verify['data'])) {
        payment_log('pi_api_verify_failed', ['order_id' => $orderId, 'code' => $verify['code']]);
        pi_fail('Unable to verify payment with the Pi API.', 502);
    }
    $piAmount = (float) ($verify['data']['amount'] ?? 0);
    $piUid    = (string) ($verify['data']['user_uid'] ?? '');

    // AMOUNT VALIDATION: Pi's amount must equal the server-stored amount
    // (which came from the DB price, never from the client).
    if (!amounts_equal_pi($piAmount, (float) $local['amount'])) {
        security_log('payment_amount_mismatch', [
            'order_id' => $orderId, 'user_id' => $userId,
            'server_amount' => (float) $local['amount'], 'pi_amount' => $piAmount,
        ]);
        $db->prepare("UPDATE pi_payments SET status = 'failed', updated_at = datetime('now') WHERE order_id = ?")
           ->execute([$orderId]);
        pi_fail('Amount mismatch with the authoritative price.', 400);
    }

    // OWNERSHIP VALIDATION: the Pi payer must be the wallet linked to the
    // authenticated Nexera account (link established via Pi.authenticate).
    $linkedUid = get_user_pi_uid($userId);
    if ($linkedUid === null) {
        pi_fail('Pi wallet not linked to your account. Reconnect your Pi wallet first.', 428);
    }
    if ($piUid === '' || !hash_equals($linkedUid, $piUid)) {
        security_log('payment_ownership_mismatch', [
            'order_id' => $orderId, 'user_id' => $userId, 'pi_uid' => $piUid,
        ]);
        $db->prepare("UPDATE pi_payments SET status = 'failed', updated_at = datetime('now') WHERE order_id = ?")
           ->execute([$orderId]);
        pi_fail('Payment payer does not match the linked Pi wallet.', 403);
    }

    // Persist paymentId + payer uid + status=approved atomically.
    try {
        $stmt = $db->prepare(
            "UPDATE pi_payments
                SET payment_id = ?, user_uid = ?, status = 'approved', updated_at = datetime('now')
              WHERE order_id = ? AND status IN ('initialized','approved')"
        );
        $stmt->execute([$paymentId, $piUid, $orderId]);
    } catch (PDOException $e) {
        if (strpos($e->getMessage(), 'UNIQUE constraint failed') !== false) {
            // The Pi payment is already bound to a different local order
            // (replay / double-binding attempt). Reject explicitly.
            security_log('payment_id_double_binding_blocked', [
                'order_id' => $orderId, 'user_id' => $userId,
            ]);
            pi_fail('This Pi payment is already bound to another order.', 409);
        }
        throw $e;
    }

    // Server-side approval (POST - stops Pi from expiring the payment).
    $approve = callPiApi('/payments/' . urlencode($paymentId) . '/approve', null, true);
    if ($approve['code'] !== 200) {
        payment_log('pi_api_approve_failed', ['order_id' => $orderId, 'code' => $approve['code']]);
        $db->prepare("UPDATE pi_payments SET status = 'failed', updated_at = datetime('now') WHERE order_id = ?")
           ->execute([$orderId]);
        pi_fail('Pi API rejected the approval.', 502);
    }

    payment_log('payment_approved', ['order_id' => $orderId, 'user_id' => $userId, 'amount' => $piAmount]);
    pi_respond(['status' => 'approved', 'paymentId' => $paymentId, 'orderId' => $orderId]);
}

/**
 * POST complete: verify with Pi, complete server-side, then atomically mark
 * the local payment + order as paid. Fully idempotent.
 */
function pi_action_complete(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_complete')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    $cfgErr = nexera_pi_config_error();
    if ($cfgErr !== null) {
        error_log('[NEXERA PI] configuration error: ' . $cfgErr);
        pi_fail('Payment server is not configured correctly. Contact the administrator.', 503);
    }

    $paymentId = trim((string) ($input['paymentId'] ?? ''));
    $txid      = trim((string) ($input['txid'] ?? ''));
    $orderId   = trim((string) ($input['orderId'] ?? ''));

    if ($paymentId === '' || $txid === '') {
        pi_fail('Missing paymentId or txid.', 400);
    }
    if (strlen($paymentId) > 128 || !preg_match('/^[A-Za-z0-9_\-]+$/', $paymentId)
        || strlen($txid) > 128 || !preg_match('/^[A-Za-z0-9_\-]+$/', $txid)) {
        security_log('payment_id_or_txid_format_rejected', ['user_id' => $userId]);
        pi_fail('Invalid payment id or txid format.', 400);
    }

    $local = pi_find_local_payment($orderId !== '' ? $orderId : null, $paymentId, $userId);
    if (!$local) {
        pi_fail('Payment not found.', 404);
    }
    $orderId = (string) $local['order_id'];

    // Idempotency: repeated completion callbacks are safe.
    if ($local['status'] === 'completed') {
        payment_log('payment_complete_duplicate_callback', ['order_id' => $orderId, 'user_id' => $userId]);
        pi_respond([
            'status'  => 'completed',
            'message' => 'Payment already completed.',
            'txid'    => $local['txid'],
            'orderId' => $orderId,
        ]);
    }

    if (!pi_transition_allowed((string) $local['status'], 'completed')) {
        security_log('payment_invalid_transition', [
            'order_id' => $orderId, 'from' => $local['status'], 'to' => 'completed',
        ]);
        pi_fail('Payment cannot be completed from its current state (' . $local['status'] . ').', 409);
    }
    if ($local['status'] !== 'approved') {
        pi_fail('Payment has not been approved yet.', 409);
    }
    if (((string) $local['payment_id']) !== $paymentId) {
        security_log('payment_id_mismatch_on_complete', [
            'order_id' => $orderId, 'user_id' => $userId,
        ]);
        pi_fail('paymentId does not match this order.', 400);
    }

    // Re-verify with Pi before completing (amount + payer + txid when present).
    $verify = callPiApi('/payments/' . urlencode($paymentId));
    if ($verify['code'] !== 200 || !is_array($verify['data'])) {
        payment_log('pi_api_verify_failed_on_complete', ['order_id' => $orderId, 'code' => $verify['code']]);
        pi_fail('Unable to verify payment with the Pi API.', 502);
    }
    $piAmount = (float) ($verify['data']['amount'] ?? 0);
    $piUid    = (string) ($verify['data']['user_uid'] ?? '');

    if (!amounts_equal_pi($piAmount, (float) $local['amount'])) {
        security_log('payment_amount_mismatch_on_complete', [
            'order_id' => $orderId, 'server_amount' => (float) $local['amount'], 'pi_amount' => $piAmount,
        ]);
        pi_fail('Amount mismatch with the authoritative price.', 400);
    }
    $linkedUid = get_user_pi_uid($userId);
    if ($linkedUid === null || $piUid === '' || !hash_equals($linkedUid, $piUid)) {
        security_log('payment_ownership_mismatch_on_complete', [
            'order_id' => $orderId, 'user_id' => $userId, 'pi_uid' => $piUid,
        ]);
        pi_fail('Payment payer does not match the linked Pi wallet.', 403);
    }
    $piTxid = (string) ($verify['data']['transaction']['txid'] ?? '');
    if ($piTxid !== '' && !hash_equals($piTxid, $txid)) {
        security_log('payment_txid_mismatch', ['order_id' => $orderId]);
        pi_fail('txid does not match the Pi transaction.', 400);
    }

    // Tell Pi the payment is complete (server-side).
    $complete = callPiApi('/payments/' . urlencode($paymentId) . '/complete', ['txid' => $txid]);
    if ($complete['code'] !== 200) {
        payment_log('pi_api_complete_failed', ['order_id' => $orderId, 'code' => $complete['code']]);
        pi_fail('Pi API rejected the completion.', 502);
    }

    // Atomic local finalization: payment + order must flip together.
    try {
        $db->exec('BEGIN IMMEDIATE');
        $db->prepare(
            "UPDATE pi_payments
                SET txid = ?, status = 'completed', updated_at = datetime('now')
              WHERE payment_id = ? AND status = 'approved'"
        )->execute([$txid, $paymentId]);

        $upd = $db->prepare(
            "UPDATE orders
                SET status = 'paid', txid = ?, amount = ?
              WHERE pi_payment_id = ? AND status = 'pending'"
        );
        $upd->execute([$txid, (float) $local['amount'], $orderId]);

        if ($upd->rowCount() === 0) {
            // No pending order row (legacy payment): create the paid order
            // so the record is complete and consistent.
            $db->prepare(
                "INSERT INTO orders (user_id, listing_id, pi_payment_id, txid, amount, status, created_at)
                 VALUES (?, ?, ?, ?, ?, 'paid', datetime('now'))"
            )->execute([$userId, $local['item_id'], $orderId, $txid, (float) $local['amount']]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        // CRITICAL: Pi has completed the payment but the local record failed.
        // Never report success; alert via log for manual reconciliation.
        error_log('[NEXERA PI][CRITICAL] DB write failed after Pi completion: '
            . $e->getMessage() . ' order=' . $orderId . ' txid=' . $txid);
        payment_log('payment_complete_db_failure', ['order_id' => $orderId, 'txid' => $txid]);
        pi_fail('Payment completed on Pi but local recording failed. Support has been notified; do not pay again.', 500);
    }

    payment_log('payment_completed', [
        'order_id' => $orderId, 'user_id' => $userId, 'txid' => $txid, 'amount' => (float) $local['amount'],
    ]);
    pi_respond(['status' => 'completed', 'txid' => $txid, 'orderId' => $orderId]);
}

/** POST cancel: user dismissed the Pi Wallet. Ownership + state machine. */
function pi_action_cancel(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_cancel')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    $paymentId = trim((string) ($input['paymentId'] ?? ''));
    $orderId   = trim((string) ($input['orderId'] ?? ''));
    if ($paymentId === '' && $orderId === '') {
        pi_fail('Missing paymentId or orderId.', 400);
    }

    $local = pi_find_local_payment($orderId !== '' ? $orderId : null, $paymentId !== '' ? $paymentId : null, $userId);
    if (!$local) {
        pi_respond(['status' => 'cancelled', 'message' => 'No matching local payment.']);
    }
    $orderId = (string) $local['order_id'];

    if ($local['status'] === 'completed') {
        // Terminal: cannot cancel a completed payment.
        security_log('payment_cancel_attempt_on_completed', ['order_id' => $orderId, 'user_id' => $userId]);
        pi_fail('Completed payments cannot be cancelled.', 409);
    }
    if ($local['status'] === 'cancelled') {
        pi_respond(['status' => 'cancelled', 'message' => 'Already cancelled.', 'orderId' => $orderId]);
    }
    if (!pi_transition_allowed((string) $local['status'], 'cancelled')) {
        pi_fail('Payment cannot be cancelled from its current state.', 409);
    }

    $db->prepare(
        "UPDATE pi_payments SET status = 'cancelled', updated_at = datetime('now')
          WHERE (order_id = ? OR payment_id = ?) AND status IN ('initialized','approved','interrupted')"
    )->execute([$orderId, $paymentId]);

    // Keep the local order consistent: pending -> cancelled.
    $db->prepare(
        "UPDATE orders SET status = 'cancelled'
          WHERE pi_payment_id = ? AND status = 'pending'"
    )->execute([$orderId]);

    payment_log('payment_cancelled', ['order_id' => $orderId, 'user_id' => $userId]);
    pi_respond(['status' => 'cancelled', 'orderId' => $orderId]);
}

/**
 * POST incomplete: onIncompletePaymentFound(payment). Marks the user's own
 * unfinished payment as interrupted; never touches terminal states.
 */
function pi_action_incomplete(array $input): void
{
    global $db;
    $userId = pi_require_session_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_incomplete')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    $paymentId = trim((string) ($input['paymentId'] ?? ''));
    $txid      = trim((string) (($input['transaction']['txid'] ?? '') ?: ''));

    if ($paymentId === '' || strlen($paymentId) > 128 || !preg_match('/^[A-Za-z0-9_\-]+$/', $paymentId)) {
        pi_respond(['status' => 'ignored', 'message' => 'No valid paymentId.']);
    }

    $stmt = $db->prepare("SELECT * FROM pi_payments WHERE payment_id = ? LIMIT 1");
    $stmt->execute([$paymentId]);
    $local = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$local) {
        pi_respond(['status' => 'ignored', 'message' => 'No local record for this payment.']);
    }
    if ((int) ($local['user_id'] ?? 0) !== $userId) {
        security_log('payment_incomplete_ownership_violation', ['payment_id' => $paymentId, 'user_id' => $userId]);
        pi_fail('This payment belongs to a different account.', 403);
    }
    if ($local['status'] === 'completed' || $local['status'] === 'cancelled') {
        pi_respond(['status' => $local['status'], 'message' => 'Terminal state; unchanged.']);
    }
    if (!pi_transition_allowed((string) $local['status'], 'interrupted')) {
        pi_respond(['status' => $local['status'], 'message' => 'State not interruptible.']);
    }

    $db->prepare(
        "UPDATE pi_payments
            SET status = 'interrupted',
                txid = CASE WHEN ? != '' THEN ? ELSE txid END,
                updated_at = datetime('now')
          WHERE payment_id = ? AND user_id = ?"
    )->execute([$txid, $txid, $paymentId, $userId]);

    payment_log('payment_interrupted', ['payment_id' => $paymentId, 'user_id' => $userId]);
    pi_respond(['status' => 'interrupted', 'paymentId' => $paymentId]);
}

/** GET health: public status; no secrets, no paths. */
function pi_action_health(): void
{
    global $db;
    $ok = true;
    $checks = [];

    try {
        $db->query('SELECT 1')->fetch();
        $checks['db'] = 'ok';
    } catch (Throwable $e) {
        $ok = false;
        $checks['db'] = 'fail';
    }

    $cfgErr = nexera_pi_config_error();
    $checks['pi_config'] = $cfgErr === null ? 'ok' : 'error';
    if ($cfgErr !== null) {
        $ok = false;
    }
    $checks['mode']          = PI_SANDBOX_MODE ? 'test' : 'mainnet';
    $checks['php_version']   = PHP_VERSION;
    $checks['server_time']   = date('c');

    pi_respond(['ok' => $ok, 'checks' => $checks]);
}

/** GET list (ADMIN ONLY): recent payments. */
function pi_action_list(array $query): void
{
    global $db;
    pi_require_admin_user();

    $limit = max(1, min(500, (int) ($query['limit'] ?? 50)));
    $mode  = (string) ($query['mode'] ?? '');

    $sql = "SELECT p.id, p.order_id, p.payment_id, p.user_uid, p.user_id, p.item_type, p.item_id,
                   p.amount, p.txid, p.status, p.mode, p.created_at, p.updated_at,
                   u.username AS buyer
              FROM pi_payments p
              LEFT JOIN users u ON u.id = p.user_id";
    $params = [];
    if ($mode === 'test' || $mode === 'mainnet') {
        $sql .= " WHERE p.mode = ?";
        $params[] = $mode;
    }
    $sql .= " ORDER BY p.created_at DESC LIMIT " . $limit;

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    pi_respond(['payments' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
}

/** POST reset_test (ADMIN ONLY, sandbox mode only). */
function pi_action_reset_test(): void
{
    global $db;
    pi_require_admin_user();
    pi_require_csrf();

    // v2.3: state-changing operations require a genuinely writable database.
    // Never pretend a payment/auth transition succeeded when it cannot.
    if (!nexera_db_require_writable('pi_reset_test')) {
        pi_fail('Database is temporarily unavailable for this operation.', 503, [
            'code' => 'DB-WRITE',
            'ref'  => isset($GLOBALS['nexeraDbWriteRef']) ? $GLOBALS['nexeraDbWriteRef'] : null,
        ]);
    }

    if (!PI_SANDBOX_MODE) {
        pi_fail('Reset is only allowed in sandbox mode.', 403);
    }
    $db->exec("DELETE FROM orders WHERE pi_payment_id IN (SELECT order_id FROM pi_payments WHERE mode = 'test')");
    $db->exec("DELETE FROM pi_payments WHERE mode = 'test'");
    payment_log('test_data_reset', []);
    pi_respond(['status' => 'reset', 'mode' => 'test']);
}

/**
 * GET wallet_status (login required): is the logged-in account already
 * linked to a verified Pi identity? v2.9 lets checkout skip the separate
 * "Connect Pi Wallet" gating step for accounts signed in via the new Pi
 * Sign-in OAuth flow - the SDK identity for PAYMENTS is still requested
 * lazily at payment time (the payments scope is not part of OAuth today).
 */
function pi_action_wallet_status(): void
{
    global $db;
    $userId = pi_require_session_user();

    $stmt = $db->prepare("SELECT pi_uid, pi_username, pi_wallet_address FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    pi_respond([
        'linked'         => (bool) ($row && !empty($row['pi_uid'])),
        'piUsername'     => $row['pi_username'] ?? null,
        'walletAddress'  => $row['pi_wallet_address'] ?? null,
    ]);
}

// ---------------------------------------------------------------------------
// ROUTER (single canonical dispatch used by every entry point)
// ---------------------------------------------------------------------------

function pi_payment_route(string $action, array $input, array $query): void
{
    try {
        switch ($action) {
            case 'config':     pi_action_config(); break;               // public
            case 'health':     pi_action_health(); break;               // public
            case 'auth':       pi_action_auth($input); break;           // login + CSRF
            case 'create':     pi_action_create($input); break;         // login + CSRF
            case 'approve':    pi_action_approve($input); break;        // login + CSRF
            case 'complete':   pi_action_complete($input); break;       // login + CSRF
            case 'cancel':     pi_action_cancel($input); break;         // login + CSRF
            case 'incomplete': pi_action_incomplete($input); break;     // login + CSRF
            case 'list':       pi_action_list($query); break;           // admin
            case 'reset_test': pi_action_reset_test(); break;           // admin
            case 'wallet_status': pi_action_wallet_status(); break;     // login (v2.9)
            default:
                pi_fail('Unknown action: ' . substr($action, 0, 40), 400);
        }
    } catch (PDOException $e) {
        error_log('[NEXERA PI] DB exception (action=' . $action . '): ' . $e->getMessage());
        pi_fail('Database error.', 500);
    } catch (Throwable $e) {
        error_log('[NEXERA PI] Unhandled exception (action=' . $action . '): ' . $e->getMessage());
        pi_fail('Server error.', 500);
    }
}
