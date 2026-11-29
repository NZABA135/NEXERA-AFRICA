<?php
/**
 * NEXERA AFRICA - Legacy pi_handler.php compatibility shim
 * ------------------------------------------------------------------
 * All Pi payment logic now lives in api/pi_payment.php.
 * This file exists ONLY so that any old links, bookmarks, or
 * integrations that point to /api/pi_handler.php?action=...
 * keep working. It transparently includes the new endpoint.
 *
 * Safe to delete once you have updated every frontend reference.
 */

require __DIR__ . '/pi_payment.php';
