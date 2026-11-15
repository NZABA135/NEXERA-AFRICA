<?php
/**
 * NEXERA AFRICA - Real Estates Category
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

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Dynamic extraction of the Real Estates Category ID to prevent missing link crashes
$cat_stmt = $db->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
$cat_stmt->execute(['Real Estates']);
$target_category_id = (int)$cat_stmt->fetchColumn();

// --- SCHEMA SENSOR: Dynamically locate tables and image column tags ---
// SQLite compatible: Use sqlite_master instead of SHOW TABLES
$all_tables_stmt = $db->query("SELECT name FROM sqlite_master WHERE type='table'");
$all_tables = $all_tables_stmt->fetchAll(PDO::FETCH_COLUMN);

// Determine Master Inventory Table Source
$master_table = in_array('listings', $all_tables) ? 'listings' : 'products';

// Determine Image Asset Mapping Table Source
$image_table = '';
if (in_array('product_images', $all_tables)) { $image_table = 'product_images'; }
elseif (in_array('images', $all_tables)) { $image_table = 'images'; }
elseif (in_array('listing_images', $all_tables)) { $image_table = 'listing_images'; }

// Detect structural column names to avoid "Column not found" runtime exceptions
// SQLite compatible: Use PRAGMA instead of SHOW COLUMNS
$master_cols_stmt = $db->query("PRAGMA table_info({$master_table})");
$master_cols = [];
while ($row = $master_cols_stmt->fetch(PDO::FETCH_ASSOC)) {
    $master_cols[] = $row['name'];
}

$cat_col_find = '';
if (in_array('category_id', $master_cols)) { $cat_col_find = 'category_id'; }
elseif (in_array('category', $master_cols)) { $cat_col_find = 'category'; }

$status_clause = '';
if (in_array('status', $master_cols)) { $status_clause = "AND l.status = 'active'"; }

// Safely look up image table file path key string
$img_col_find = 'image_path'; // Fallback text default
if (!empty($image_table)) {
    // SQLite compatible: Use PRAGMA instead of SHOW COLUMNS
    $img_cols_stmt = $db->query("PRAGMA table_info({$image_table})");
    $img_cols = [];
    while ($row = $img_cols_stmt->fetch(PDO::FETCH_ASSOC)) {
        $img_cols[] = $row['name'];
    }
    if (in_array('image_path', $img_cols)) { $img_col_find = 'image_path'; }
    elseif (in_array('file_path', $img_cols)) { $img_col_find = 'file_path'; }
    elseif (in_array('url', $img_cols)) { $img_col_find = 'url'; }
    elseif (in_array('image', $img_cols)) { $img_col_find = 'image'; }
}

// 2. INVENTORY DATA EXTRACTION AGGREGATOR
$listings = [];
if ($target_category_id > 0 && !empty($cat_col_find)) {
    if (!empty($image_table)) {
        // Find foreign key connection tag for images mapping layer
        // SQLite compatible: Use PRAGMA instead of SHOW COLUMNS
    $img_cols_stmt = $db->query("PRAGMA table_info({$image_table})");
    $img_cols = [];
    while ($row = $img_cols_stmt->fetch(PDO::FETCH_ASSOC)) {
        $img_cols[] = $row['name'];
    }
        $fk_link = in_array('listing_id', $img_cols) ? 'listing_id' : 'product_id';

        $query_str = "
            SELECT l.*, MIN(i.{$img_col_find}) AS fetched_image_path 
            FROM `$master_table` l
            LEFT JOIN `$image_table` i ON l.id = i.{$fk_link}
            WHERE l.{$cat_col_find} = ? {$status_clause}
            GROUP BY l.id
            ORDER BY l.id DESC
        ";
        $stmt = $db->prepare($query_str);
        $stmt->execute([$target_category_id]);
    } else {
        $query_str = "SELECT l.*, NULL AS fetched_image_path FROM `$master_table` l WHERE l.{$cat_col_find} = ? {$status_clause} ORDER BY l.id DESC";
        $stmt = $db->prepare($query_str);
        $stmt->execute([$target_category_id]);
    }
    $listings = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

include 'includes/header.php';
?>

<!-- High contrast visual styling controls to prevent ghost or transparent text bugs -->
<style>
    .fixed-page-heading {
        color: #212529 !important;
        font-weight: bold;
        margin-bottom: 20px;
    }
    .fixed-card-container {
        display: grid; 
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); 
        gap: 25px; 
        margin-top: 20px;
    }
    .fixed-estate-card {
        border: 1px solid #e0e0e0; 
        border-radius: 8px; 
        padding: 15px; 
        background: #ffffff !important; 
        display: flex; 
        flex-direction: column; 
        justify-content: space-between; 
        box-shadow: 0 2px 6px rgba(0,0,0,0.06);
    }
    .fixed-item-title {
        color: #212529 !important; 
        font-weight: 700; 
        font-size: 1.15rem;
        margin: 12px 0 6px 0;
    }
    .fixed-item-desc {
        color: #495057 !important; 
        font-size: 14px; 
        line-height: 1.5;
        margin: 0 0 12px 0;
    }
    .fixed-item-price {
        color: #d97706 !important; 
        font-weight: bold; 
        margin: 0; 
        font-size: 1.1rem;
    }
</style>

<div style="max-width: 1200px; margin: auto; padding: 20px;">
    <h2 class="fixed-page-heading">🏡 Real Estates Catalog</h2>

    <div class="fixed-card-container">
    <?php if (!empty($listings)): ?>
        <?php foreach ($listings as $listing): ?>
            <div class="fixed-estate-card">
                <div>
                    <!-- Visual Rendering Box -->
                    <img src="<?php echo !empty($listing['fetched_image_path']) ? htmlspecialchars($listing['fetched_image_path']) : 'uploads/placeholder.jpg'; ?>" style="width: 100%; height: 210px; object-fit: cover; border-radius: 6px; background-color: #f8f9fa;" alt="Listing Image">
                    
                    <!-- Clean Text Stack Outputs -->
                    <h3 class="fixed-item-title"><?php echo htmlspecialchars($listing['title'] ?? 'Untitled Real Estate'); ?></h3>
                    <p class="fixed-item-desc"><?php echo htmlspecialchars($listing['description'] ?? 'No additional description provided.'); ?></p>
                </div>
                
                <div style="margin-top: 10px; padding-top: 10px; border-top: 1px solid #f1f1f1; display: flex; align-items: center; justify-content: space-between;">
                    <p class="fixed-item-price">
                        <?php 
                            $price_val = $listing['price_pi'] ?? $listing['price'] ?? 0;
                            $currency_val = isset($listing['price_pi']) ? 'Pi' : ($listing['currency'] ?? 'Pi');
                            echo number_format((float)$price_val, 4) . ' ' . htmlspecialchars($currency_val); 
                        ?>
                    </p>
                    <button style="background-color: #6748d7; color: #ffffff !important; border: none; padding: 8px 14px; border-radius: 5px; font-weight: bold; cursor: pointer; font-size: 13px;">View Details</button>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="grid-column: 1/-1; text-align: center; color: #6c757d; padding: 40px; font-size: 15px; background: #f8f9fa; border-radius: 6px; border: 1px dashed #ced4da;">No Real Estates listings found inside this category right now.</p>
    <?php endif; ?>
    </div>
</div>

<?php include 'includes/footer.php'; ?>