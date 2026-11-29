<?php
/**
 * NEXERA AFRICA - Authentication & Authorization Middleware Guard
 * ------------------------------------------------------------------
 * The session is provided by the central bootstrap (config/session.php via
 * config/db.php); this file no longer starts its own session.
 */
if (session_status() === PHP_SESSION_NONE) {
    // Defensive fallback ONLY if a caller included this file without any
    // bootstrap - route through the central session configuration.
    require_once __DIR__ . '/../config/db.php';
}

// 1. Global Session Verification
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// 2. Helper Functions for Role Enforcement in Specialized Views
function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function isVendor() {
    return isset($_SESSION['role']) && ($_SESSION['role'] === 'vendor' || $_SESSION['role'] === 'admin');
}

function hasUploadAccess() {
    return isVendor() || isAdmin();
}
