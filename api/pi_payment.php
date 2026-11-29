<?php
/**
 * NEXERA AFRICA - Unified Pi Network Payment API (SQLite Edition)
 * ------------------------------------------------------------------
 * THE canonical payment endpoint. One endpoint, every action the Pi SDK
 * needs. All real logic lives in includes/pi_payment_core.php so that the
 * legacy compatibility endpoints (pi_payment_gateway.php, approve_payment.php,
 * complete_payment.php, api/pi_handler.php) share the exact same, secure
 * implementation - there are no competing payment systems.
 *
 * Actions (?action=...):
 *   - config      Public: server mode/SDK settings so frontends can match
 *                 sandbox/mainnet (fixes frontend/backend mode drift).
 *   - health      Public: status (no secrets).
 *   - auth        Login + CSRF: verify Pi.authenticate accessToken via the
 *                 Pi API and link the wallet to the account (ownership).
 *   - create      Login + CSRF: server-priced payment + pending order.
 *   - approve     Login + CSRF: verify amount+payer with Pi, approve.
 *   - complete    Login + CSRF: verify, complete, atomically mark order paid.
 *   - cancel      Login + CSRF: mark the user's own payment cancelled.
 *   - incomplete  Login + CSRF: onIncompletePaymentFound handling.
 *   - list        ADMIN ONLY: recent payments.
 *   - reset_test  ADMIN ONLY: clear sandbox test data.
 *
 * CORS POLICY: this API is consumed same-origin only (all frontend calls use
 * relative URLs). The previous "Access-Control-Allow-Origin: *" is removed;
 * no CORS headers are emitted, so cross-origin JavaScript cannot read
 * responses. Cookies + CSRF remain fully enforced.
 */

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/pi_payment_core.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// OPTIONS (no CORS headers -> cross-origin preflight fails by design).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = (string) ($_GET['action'] ?? '');
$input  = [];
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'DELETE'], true)) {
    $raw   = file_get_contents('php://input') ?: '';
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST; // form-encoded fallback
    }
}
$query = $_GET;

pi_payment_route($action, is_array($input) ? $input : [], $query);
