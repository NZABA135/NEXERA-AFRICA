<?php
// SECURITY: authorize BEFORE any output (header include) so redirects work.
require_once dirname(__DIR__) . '/includes/functions.php';
require_admin();

// v2.3: POST actions are handled BEFORE any output. This action writes to
// SQLite - refuse honestly when the database is read-only (never a silent
// failure or a fake success).
if (isset($_POST['action'])) {
    if (!csrf_require_post()) {
        nexera_form_error_exit('Your security token expired. Please go back, refresh the page, and try again.');
    }
    if (!nexera_db_require_writable('admin_manage_listings')) {
        http_response_code(503);
        nexera_form_error_exit(nexera_db_unavailable_note());
    }

    $id = (int) $_POST['id'];
    $action = $_POST['action'];
    $status = $action === 'approve' ? 'active' : 'rejected';

    $stmt = $db->prepare("UPDATE listings SET status = ? WHERE id = ?");
    $stmt->execute([$status, $id]);
    security_log('admin_moderate_listing', ['listing_id' => $id, 'status' => $status]);

    // Post/Redirect/Get: a refresh must never repeat the action.
    header('Location: manage_listings.php');
    exit;
}

include '../includes/header.php';

$stmt = $db->query("SELECT l.*, u.username AS seller FROM listings l JOIN users u ON l.user_id = u.id WHERE status = 'pending'");
$listings = $stmt->fetchAll();
?>
<h1><?php echo $lang['manage_listings']; ?></h1>
<table>
    <tr>
        <th><?php echo $lang['title']; ?></th>
        <th><?php echo $lang['seller']; ?></th>
        <th><?php echo $lang['status']; ?></th>
        <th>Actions</th>
    </tr>
    <?php foreach ($listings as $listing): ?>
        <tr>
            <td><?php echo $listing['title']; ?></td>
            <td><?php echo $listing['seller']; ?></td>
            <td><?php echo $listing['status']; ?></td>
            <td>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="id" value="<?php echo $listing['id']; ?>">
                    <button name="action" value="approve"><?php echo $lang['approve']; ?></button>
                    <button name="action" value="reject"><?php echo $lang['reject']; ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php include '../includes/footer.php'; ?>
