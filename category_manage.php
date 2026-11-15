<?php
/**
 * NEXERA AFRICA - Category Management Dashboard
 * Optimized for nexora_db (Strict ONLY_FULL_GROUP_BY Compliant)
 */

// 1. DATABASE & CONFIG (Absolute Path Execution)
$db_path = __DIR__ . '/config/db.php';

if (file_exists($db_path)) {
    require_once $db_path;
} else {
    die("Fatal Error: Database configuration file not found at: " . $db_path);
}

// 2. ADMIN ACCESS CONTROL (role re-verified in the DATABASE on every request)
require_once __DIR__ . '/includes/functions.php';
require_admin();

// 3. POST ACTIONS: Handle Category Operations (Add / Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF: all state-changing POSTs require the session token.
    if (!csrf_require_post()) {
        $error_msg = 'Security token expired. Please refresh the page and try again.';
    } elseif (!nexera_db_require_writable('category_manage')) {
        // v2.3: honest failure when the database is read-only.
        $error_msg = nexera_db_unavailable_note();
    } else {
    if (isset($_POST['add_category'])) {
        $cat_name = trim($_POST['category_name']);
        if (!empty($cat_name)) {
            $check_stmt = $db->prepare("SELECT id FROM categories WHERE name = ?");
            $check_stmt->execute([$cat_name]);
            if (!$check_stmt->fetch()) {
                $ins_stmt = $db->prepare("INSERT INTO categories (name) VALUES (?)");
                $ins_stmt->execute([$cat_name]);
                $success_msg = "Category added successfully!";
            } else {
                $error_msg = "Category already exists.";
            }
        }
    }
    
    if (isset($_POST['delete_category'])) {
        $cat_id = (int)$_POST['category_id'];
        $del_stmt = $db->prepare("DELETE FROM categories WHERE id = ?");
        $del_stmt->execute([$cat_id]);
        $success_msg = "Category deleted successfully!";
    }
}
}

// 4. FIX LINE 46 QUERY: Main management query tracking category items without 'p.status' column dependency
$sql = "
    SELECT p.id, p.title, p.price_pi, c.name AS category_name, MAX(i.image_path) AS image_path
    FROM products p
    JOIN categories c ON p.category_id = c.id
    LEFT JOIN product_images i ON p.id = i.product_id
    GROUP BY p.id, c.name
    ORDER BY c.name ASC, p.id DESC
";

$stmt = $db->prepare($sql);
$stmt->execute();
$managed_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch all distinct categories for context filtering or management panels
$categories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// 5. RENDER THE PANEL UI COMPONENTS
include 'includes/header.php';
?>

<div class="container" style="max-width: 1200px; margin: auto; padding: 20px;">
    <h2>🛠️ <?php echo $lang['category_management'] ?? 'Category Management Dashboard'; ?></h2>
    <hr>

    <?php if (isset($success_msg)): ?>
        <div style="background: #d4edda; color: #155724; padding: 12px; border-radius: 5px; margin-bottom: 20px;">
            <?php echo $success_msg; ?>
        </div>
    <?php endif; ?>

    <?php if (isset($error_msg)): ?>
        <div style="background: #f8d7da; color: #721c24; padding: 12px; border-radius: 5px; margin-bottom: 20px;">
            <?php echo $error_msg; ?>
        </div>
    <?php endif; ?>

    <!-- Control Forms Section -->
    <div style="display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 40px;">
        <!-- Add Category Block -->
        <div style="flex: 1; min-width: 300px; background: #f8f9fa; padding: 20px; border-radius: 8px; border: 1px solid #dee2e6;">
            <h3>Add New Category</h3>
            \1
            <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                <input type="text" name="category_name" placeholder="Category Name (e.g., Electronics)" required style="padding: 10px; border: 1px solid #ccc; border-radius: 4px;">
                <button type="submit" name="add_category" style="background: #28a745; color: white; border: none; padding: 10px; border-radius: 4px; font-weight: bold; cursor: pointer;">Create Category</button>
            </form>
        </div>

        <!-- System Total Category Quick Lookup Block -->
        <div style="flex: 1; min-width: 300px; background: #f8f9fa; padding: 20px; border-radius: 8px; border: 1px solid #dee2e6;">
            <h3>Existing Categories</h3>
            <div style="max-height: 150px; overflow-y: auto; margin-top: 15px; border: 1px solid #ddd; background: #fff; border-radius: 4px; padding: 10px;">
                <?php if ($categories): ?>
                    <ul style="list-style: none; padding: 0; margin: 0;">
                        <?php foreach ($categories as $cat): ?>
                            <li style="display: flex; justify-content: space-between; align-items: center; padding: 6px 0; border-bottom: 1px solid #eee;">
                                <span><?php echo htmlspecialchars($cat['name']); ?></span>
                                <form method="POST" onsubmit="return confirm('Are you sure you want to delete this category? Items attached to this category might break.');" style="margin: 0;">
                                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                                    \1
                                    <button type="submit" name="delete_category" style="background: none; border: none; color: #dc3545; cursor: pointer; font-size: 0.85rem;">Delete</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p style="color: #777; margin: 0;">No operational categories configured yet.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Inventory Matrix Table Display View -->
    <h3>Inventory Matrix Groupings</h3>
    <div style="overflow-x: auto; margin-top: 15px; background: white; box-shadow: 0 2px 5px rgba(0,0,0,0.05); border-radius: 8px;">
        <table style="width: 100%; border-collapse: collapse; text-align: left;">
            <thead>
                <tr style="background: #343a40; color: white;">
                    <th style="padding: 12px;">Image</th>
                    <th style="padding: 12px;">Product Title</th>
                    <th style="padding: 12px;">Category Mapping</th>
                    <th style="padding: 12px;">Price (Pi)</th>
                    <th style="padding: 12px; text-align: center;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($managed_items): ?>
                    <?php foreach ($managed_items as $item): ?>
                        <tr style="border-bottom: 1px solid #dee2e6;">
                            <td style="padding: 12px;">
                                <img src="<?php echo !empty($item['image_path']) ? htmlspecialchars($item['image_path']) : 'assets/no-image.png'; ?>" style="width: 50px; height: 50px; object-fit: cover; border-radius: 4px;">
                            </td>
                            <td style="padding: 12px; font-weight: bold;"><?php echo htmlspecialchars($item['title']); ?></td>
                            <td style="padding: 12px;"><span style="background: #e2e3e5; color: #383d41; padding: 4px 8px; border-radius: 12px; font-size: 0.85rem;"><?php echo htmlspecialchars($item['category_name']); ?></span></td>
                            <td style="padding: 12px; color: #ff9800; font-weight: bold;"><?php echo number_format($item['price_pi'], 4); ?> Pi</td>
                            <td style="padding: 12px; text-align: center;">
                                <a href="edit_listing_admin.php?id=<?php echo $item['id']; ?>" style="display: inline-block; background: #007bff; color: white; text-decoration: none; padding: 6px 12px; border-radius: 4px; font-size: 0.85rem; font-weight: bold;">Modify Item</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" style="padding: 30px; text-align: center; color: #777;">No active items assigned or mapped to operational categories found in the system database.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'includes/footer.php'; ?>