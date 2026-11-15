<?php
/**
 * NEXERA AFRICA - Pi Payment Gateway (LEGACY COMPATIBILITY WRAPPER)
 * ------------------------------------------------------------------
 * DEPRECATED entry point. Kept so old integrations pointing at
 * pi_payment_gateway.php?action=approve|complete keep working.
 *
 * This file contains NO payment logic of its own. It forwards to the one
 * canonical implementation in includes/pi_payment_core.php (via
 * api/pi_payment.php), so the security model (authentication, CSRF,
 * server-side pricing, ownership checks, state machine, idempotency) is
 * identical everywhere. There is no second payment system.
 */

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/includes/pi_payment_core.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$input  = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) {
    $input = $_POST;
}
$action = (string) ($_GET['action'] ?? ($_POST['action'] ?? ''));

// The old contract required paymentId in the body; the canonical contract
// requires a locally pre-created, server-priced order. Both are accepted:
// the core resolves the row by orderId first, then by paymentId.
if (!empty($input['paymentId']) && empty($input['orderId'])) {
    // Legacy shape: metadata.item_id/listing_id is NOT trusted for pricing.
    // Approvals only proceed for orders created via action=create.
    $action = $action === 'create' ? '' : $action;
}

pi_payment_route($action, $input, $_GET);
