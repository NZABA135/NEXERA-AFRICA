<?php
/**
 * NEXERA AFRICA - Category View
 * Optimized for nexora_db
 */
// 0. Security check FIRST: a Location redirect must be issued before
// ANY output - root fix for 'Cannot modify header information'.
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

include 'includes/header.php';


// 1. Get Category Info
$category_name = sanitize_input($_GET['name'] ?? '');

// FIXED: the categories table has (id, name) only - the previous query
// referenced a non-existent `slug` column and FATALED every category view.
$stmt = $db->prepare("SELECT id FROM categories WHERE name = ?");
$stmt->execute([$category_name]);
$category = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$category) {
    die("<div class='container' style='padding:50px; text-align:center;'><h2>Category not found.</h2></div>");
}

// 2. Fetch Products with Images
// Uses the 'product_images' table and 'image_path' column
$listings_stmt = $db->prepare("
    SELECT p.*, i.image_path 
    FROM products p 
    LEFT JOIN product_images i ON p.id = i.product_id AND i.is_main = 1
    WHERE p.category_id = ? AND p.status = 'active'
    ORDER BY p.created_at DESC
");
$listings_stmt->execute([$category['id']]);
$listings = $listings_stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="container" style="max-width: 1200px; margin: 40px auto; padding: 20px;">
    <h1 style="border-bottom: 2px solid #FF9800; padding-bottom: 10px; margin-bottom: 30px;">
        <?php echo htmlspecialchars($category_name); ?>
    </h1>

    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 25px;">
        <?php if ($listings): ?>
            <?php foreach ($listings as $listing): ?>
                <div style="background:#fff; border-radius:12px; box-shadow:0 4px 15px rgba(0,0,0,0.1); padding:15px; text-align:center;">
                    <img src="<?php echo !empty($listing['image_path']) ? htmlspecialchars($listing['image_path']) : 'assets/no-image.png'; ?>" 
                         style="width:100%; height:200px; object-fit:cover; border-radius:8px; margin-bottom:15px;">
                    
                    <h3 style="margin:10px 0;"><?php echo htmlspecialchars($listing['title']); ?></h3>
                    <p style="color:#666; font-size:0.9em; height:40px; overflow:hidden;">
                        <?php echo htmlspecialchars(substr($listing['description'], 0, 80)); ?>...
                    </p>
                    
                    <div style="margin:15px 0; font-weight:bold; font-size:1.2em; color:#2ecc71;">
                        <?php echo number_format($listing['price_pi'], 4); ?> Pi
                    </div>

                    <a href="product_details.php?id=<?php echo $listing['id']; ?>" 
                       style="display:block; background:#FF9800; color:#fff; padding:10px; text-decoration:none; border-radius:5px; font-weight:bold;">
                        View Details
                    </a>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p style="grid-column: 1 / -1; text-align:center; color:#888; padding:50px;">
                <?php echo $lang['no_listings_found'] ?? 'No products found in this category.'; ?>
            </p>
        <?php endif; ?>
    </div>
</div>

<?php include 'includes/footer.php'; ?>