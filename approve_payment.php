<?php
/**
 * NEXERA AFRICA - Payment Approval Handler (LEGACY COMPATIBILITY WRAPPER)
 * ------------------------------------------------------------------
 * DEPRECATED endpoint (previously a standalone, weaker implementation that
 * approved payments with NO amount verification, NO ownership checks and
 * NO CSRF protection). It is now a thin wrapper around the canonical
 * implementation in includes/pi_payment_core.php.
 *
 * Old contract (kept): POST JSON { paymentId, action: "approve"|"complete", txid }
 * Security now enforced by the canonical core:
 *   - login required, X-CSRF-Token header required
 *   - amount verified against the server-side database price
 *   - payment ownership verified against the linked Pi wallet
 *   - server-side approval/completion via the Pi Platform API
 */

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/includes/pi_payment_core.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$input  = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = (string) ($input['action'] ?? ($_GET['action'] ?? ''));

// Map the legacy body action to the canonical actions.
$canonical = null;
if ($action === 'approve') {
    $canonical = 'approve';
} elseif ($action === 'complete') {
    $canonical = 'complete';
}

if ($canonical === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid action. Use approve or complete.']);
    exit;
}

pi_payment_route($canonical, $input, $_GET);
