<?php
/**
 * NEXERA AFRICA - Verify Listing (admin)
 * ------------------------------------------------------------------
 * SECURITY: previously a GET endpoint with no CSRF protection. Now requires
 * POST + admin role (DB-verified) + CSRF token.
 */
require_once __DIR__ . '/config/bootstrap.php';

if (!isset($_SESSION['user_id']) || get_user_role((int) $_SESSION['user_id']) !== 'admin') {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_require_post()) {
    http_response_code(405);
    nexera_form_error_exit('This action requires a POST request with a valid security token.');
}

    // v2.3: this action writes to SQLite - refuse honestly when the
    // database is read-only (never a silent failure or a fake success).
    if (!nexera_db_require_writable('verify_listing')) {
        http_response_code(503);
        nexera_form_error_exit(nexera_db_unavailable_note());
    }

$id = (int) ($_POST['id'] ?? 0);

if ($id > 0) {
    $stmt = $db->prepare("
        UPDATE listings
        SET verified = 1,
            verified_by = ?,
            verified_at = datetime('now')
        WHERE id = ?
    ");
    $stmt->execute([(int) $_SESSION['user_id'], $id]);
    security_log('admin_verify_listing', ['listing_id' => $id]);
}

header('Location: admin_dashboard.php');
exit;
