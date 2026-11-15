<?php
/**
 * NEXERA AFRICA - Electronics Category
 * Persisted Authorization State & Strict ONLY_FULL_GROUP_BY Compliant
 */

// 1. DATABASE & INTERCEPTOR CONTROLS
$db_path = __DIR__ . '/config/db.php';
if (file_exists($db_path)) {
    require_once $db_path;
} else {
    die("Fatal Error: Database configuration file not found.");
}

// Global Auth Check Interception (Fixes repetitive login loops across tabs)
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/functions.php'; // CSRF + upload helpers

// Dynamic extraction of the Electronics Category ID to prevent missing link crashes
$cat_stmt = $db->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
$cat_stmt->execute(['Electronics']);
$target_category_id = (int)$cat_stmt->fetchColumn();

// --- Detect columns dynamically to prevent "Column not found" crashes ---
// SQLite compatible: Use PRAGMA instead of SHOW COLUMNS
$prod_cols_stmt = $db->query("PRAGMA table_info(products)");
$prod_cols = [];
while ($row = $prod_cols_stmt->fetch(PDO::FETCH_ASSOC)) {
    $prod_cols[] = $row['name'];
}

// Find Category Foreign Key Column Name
$cat_col_find = '';
if (in_array('category_id', $prod_cols)) { $cat_col_find = 'category_id'; }
elseif (in_array('category', $prod_cols)) { $cat_col_find = 'category'; }
elseif (in_array('cat_id', $prod_cols)) { $cat_col_find = 'cat_id'; }

// Find User/Vendor Owner Column Name
$user_col_find = '';
if (in_array('user_id', $prod_cols)) { $user_col_find = 'user_id'; }
elseif (in_array('vendor_id', $prod_cols)) { $user_col_find = 'vendor_id'; }
elseif (in_array('seller_id', $prod_cols)) { $user_col_find = 'seller_id'; }

// --- Handle Submission logic inside the category if allowed ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_listing'])) {
    // CSRF: all state-changing POSTs require the session token.
    if (!csrf_require_post()) {
        nexera_form_error_exit('Your security token expired. Please go back, refresh the page, and try again.');
    }

    // v2.3: this action writes to SQLite - refuse honestly when the
    // database is read-only (never a silent failure or a fake success).
    if (!nexera_db_require_writable('listing_upload')) {
        http_response_code(503);
        nexera_form_error_exit(nexera_db_unavailable_note());
    }
    // Fail-safe protection switch: Terminate operation if standard user attempts forced post parameters injection
    if (!hasUploadAccess()) {
        die("Unauthorized Access: Regular subscriber accounts cannot upload items.");
    }
    
    $title = sanitize_input($_POST['title']);
    $description = sanitize_input($_POST['description']);
    $price_pi = (float)$_POST['price_pi'];
    $category_id = ($target_category_id > 0) ? $target_category_id : (int)$_POST['category'];

    $image_path = '';
    if (!empty($_FILES['image']['name'])) {
        // SAFE UPLOAD: server-side MIME sniffing + random filename.
        // Client-controlled filenames/extensions are never used.
        $image_path = save_uploaded_image($_FILES['image'], 'products') ?? '';
    }

    // Dynamic Query Builder for uploads based on schema matching
    $insert_cols = [];
    $insert_placeholders = [];
    $exec_params = [];

    if (!empty($cat_col_find)) {
        $insert_cols[] = $cat_col_find;
        $insert_placeholders[] = "?";
        $exec_params[] = $category_id;
    }
    
    $insert_cols = array_merge($insert_cols, ['title', 'description', 'price_pi']);
    $insert_placeholders = array_merge($insert_placeholders, ['?', '?', '?']);
    $exec_params = array_merge($exec_params, [$title, $description, $price_pi]);

    if (!empty($user_col_find)) {
        $insert_cols[] = $user_col_find;
        $insert_placeholders[] = "?";
        $exec_params[] = $_SESSION['user_id'];
    }

    $sql_insert = "INSERT INTO products (" . implode(', ', $insert_cols) . ") VALUES (" . implode(', ', $insert_placeholders) . ")";
    $stmt = $db->prepare($sql_insert);

    if ($stmt->execute($exec_params)) {
        $product_id = $db->lastInsertId();
        if ($image_path) {
            $img_stmt = $db->prepare("INSERT INTO product_images (product_id, image_path, is_main) VALUES (?, ?, 1)");
            $img_stmt->execute([$product_id, $image_path]);
        }
        $success_msg = "Product listed in Electronics successfully!";
    }
}

// 2. FETCH SPECIFIC CATEGORY INVENTORY (Using dynamically detected field tags)
$listings = [];
if ($target_category_id > 0 && !empty($cat_col_find)) {
    $stmt = $db->prepare("
        SELECT p.*, MIN(i.image_path) AS image_path 
        FROM products p
        LEFT JOIN product_images i ON p.id = i.product_id
        WHERE p.{$cat_col_find} = ?
        GROUP BY p.id
        ORDER BY p.id DESC
    ");
    $stmt->execute([$target_category_id]);
    $listings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    // Dynamic Fallback query safely serving data without filter crashes
    $stmt = $db->prepare("
        SELECT p.*, MIN(i.image_path) AS image_path 
        FROM products p
        LEFT JOIN product_images i ON p.id = i.product_id
        GROUP BY p.id
        ORDER BY p.id DESC
        LIMIT 20
    ");
    $stmt->execute();
    $listings = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

include 'includes/header.php';
?>

<!-- Form Control Styling Fixes to eliminate ghost/transparent text behaviors -->
<style>
    .fixed-input-field {
        width: 100%;
        padding: 10px;
        background-color: #ffffff !important;
        color: #212529 !important;
        border: 1px solid #ced4da;
        border-radius: 4px;
        box-sizing: border-box;
        font-size: 14px;
    }
    .fixed-input-field::placeholder {
        color: #6c757d !important;
        opacity: 1;
    }
    .fixed-catalog-title {
        color: #212529 !important;
        font-weight: 700;
        margin: 0 0 10px 0;
    }
    .fixed-form-heading {
        color: #1e7e34 !important;
        font-weight: 600;
        margin-top: 0;
        margin-bottom: 15px;
    }
</style>

<div style="max-width: 1200px; margin: auto; padding: 20px;">
    <h2 style="color: #212529; font-weight: bold;">🔌 Electronics Catalog</h2>

    <?php if (isset($success_msg)): ?>
        <div style="background: #d4edda; color: #155724; padding: 12px; border-radius: 5px; margin-bottom: 15px; font-weight: 500;">
            <?php echo $success_msg; ?>
        </div>
    <?php endif; ?>

    <!-- Contextual Upload Section Form: ONLY visible to Admins and Vendors -->
    <?php if (hasUploadAccess()): ?>
        <div style="background: #f8f9fa; border: 1px dashed #28a745; padding: 20px; border-radius: 8px; margin: 20px 0;">
            <h3 class="fixed-form-heading">Quick Vendor Upload (Electronics)</h3>
            <form method="POST" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 12px;">
                <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                <input type="hidden" name="category" value="<?php echo $target_category_id > 0 ? $target_category_id : '1'; ?>">
                
                <input type="text" name="title" placeholder="Product Title" required class="fixed-input-field">
                
                <textarea name="description" placeholder="Product Specifications" required class="fixed-input-field" style="min-height: 80px; resize: vertical;"></textarea>
                
                <input type="number" step="0.0001" name="price_pi" placeholder="Price in Pi Coin" required class="fixed-input-field">
                
                <div style="padding: 5px 0;">
                    <label style="display: block; color: #495057; font-weight: 600; font-size: 13px; margin-bottom: 5px;">Product Image:</label>
                    <input type="file" name="image" accept="image/*" required style="color: #495057;">
                </div>
                
                <button type="submit" name="upload_listing" style="background: #28a745; color: #ffffff !important; padding: 12px; border: none; border-radius: 4px; font-weight: bold; cursor: pointer; font-size: 15px; transition: background 0.2s;">Publish Listing</button>
            </form>
        </div>
    <?php endif; ?>

    <!-- Catalog Display Matrix -->
    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 20px; margin-top: 20px;">
    <?php if (!empty($listings)): ?>
        <?php foreach ($listings as $listing): ?>
            <div style="border: 1px solid #e0e0e0; border-radius: 8px; padding: 15px; background: #ffffff; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 2px 5px rgba(0,0,0,0.05);">
                <div>
                    <img src="<?php echo !empty($listing['image_path']) ? htmlspecialchars($listing['image_path']) : 'assets/no-image.png'; ?>" style="width: 100%; height: 200px; object-fit: cover; border-radius: 5px; background-color: #f8f9fa;">
                    <h3 class="fixed-catalog-title" style="font-size: 1.1rem; margin-top: 12px;"><?php echo htmlspecialchars($listing['title'] ?? 'Untitled Electronic'); ?></h3>
                    <p style="color: #d97706; font-weight: bold; margin: 0; font-size: 1.1rem;"><?php echo number_format((float)($listing['price_pi'] ?? 0), 4); ?> Pi</p>
                </div>
                <div style="margin-top: 15px;">
                    <button class="pi-pay-btn" style="background-color: #6748d7; color: #ffffff !important; border: none; padding: 10px 12px; border-radius: 5px; width: 100%; font-weight: bold; cursor: pointer; font-size: 14px;">Purchase Item</button>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="grid-column: 1/-1; text-align: center; color: #6c757d; padding: 35px; font-size: 15px; background: #f8f9fa; border-radius: 6px;">No products available inside this category right now.</p>
    <?php endif; ?>
    </div>
</div>

<?php include 'includes/footer.php'; ?>