<?php
/**
 * NEXERA AFRICA - Complete Payment Handler (LEGACY COMPATIBILITY WRAPPER)
 * ------------------------------------------------------------------
 * DEPRECATED endpoint. The previous version trusted client-supplied
 * metadata for the order, inserted orders with status='paid' based purely
 * on the Pi HTTP code, and leaked error details. It is now a thin wrapper
 * around the canonical implementation in includes/pi_payment_core.php.
 *
 * Old contract (kept): POST JSON { paymentId, txid }
 * The core now verifies amount, ownership and state, and marks the local
 * order paid atomically only after Pi confirms completion.
 */

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/includes/pi_payment_core.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$input = json_decode(file_get_contents('php://input') ?: '[]', true);
if (!is_array($input)) {
    $input = $_POST;
}

pi_payment_route('complete', $input, $_GET);
