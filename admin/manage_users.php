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
    if (!nexera_db_require_writable('admin_manage_users')) {
        http_response_code(503);
        nexera_form_error_exit(nexera_db_unavailable_note());
    }

    $id = (int) $_POST['id'];
    $action = $_POST['action'];

    if ($action === 'block') {
        $stmt = $db->prepare("UPDATE users SET blocked = 1 WHERE id = ? AND role != 'admin'");
        $stmt->execute([$id]);
        security_log('admin_block_user', ['target_id' => $id]);
    } elseif ($action === 'delete') {
        $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role != 'admin'");
        $stmt->execute([$id]);
        security_log('admin_delete_user', ['target_id' => $id]);
    }

    // Post/Redirect/Get: a refresh must never repeat the action.
    header('Location: manage_users.php');
    exit;
}

include '../includes/header.php';

$stmt = $db->query("SELECT * FROM users");
$users = $stmt->fetchAll();
?>
<h1><?php echo $lang['manage_users']; ?></h1>
<table>
    <tr>
        <th><?php echo $lang['username']; ?></th>
        <th><?php echo $lang['email']; ?></th>
        <th><?php echo $lang['role']; ?></th>
        <th><?php echo $lang['status']; ?></th>
        <th>Actions</th>
    </tr>
    <?php foreach ($users as $user): ?>
        <tr>
            <td><?php echo $user['username']; ?></td>
            <td><?php echo $user['email']; ?></td>
            <td><?php echo $user['role']; ?></td>
            <td><?php echo $user['blocked'] ? 'Blocked' : 'Active'; ?></td>
            <td>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                    <input type="hidden" name="id" value="<?php echo $user['id']; ?>">
                    <button name="action" value="block"><?php echo $lang['block_user']; ?></button>
                    <?php if ($user['role'] !== 'admin'): ?>
                        <button name="action" value="delete"><?php echo $lang['delete']; ?></button>
                    <?php endif; ?>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php include '../includes/footer.php'; ?>
