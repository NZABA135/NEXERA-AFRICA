<?php
/**
 * NEXERA AFRICA - Marketplace (SQLite Edition)
 * ------------------------------------------------------------------
 * Converted from MySQL to SQLite for full portability.
 * Uses PRAGMA table_info() instead of SHOW COLUMNS.
 */

// 1. DATABASE & CONFIG (Absolute Path Execution)
$db_path = __DIR__ . '/config/db.php';

if (file_exists($db_path)) {
    require_once $db_path;
} else {
    die("Fatal Error: Database configuration file not found at: " . $db_path);
}

// Map $db context to $pdo safely to prevent system exceptions
if (!isset($db) && isset($pdo)) {
    $db = $pdo;
}

/**
 * Get column names from a table using PRAGMA (SQLite compatible).
 */
function getTableColumns(PDO $db, string $table): array
{
    try {
        $stmt = $db->query("PRAGMA table_info({$table})");
        $cols = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols[] = $row['name'];
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

// Load core global functions early so sanitize_input() is safely available
$functions_path = __DIR__ . '/includes/functions.php';
if (file_exists($functions_path)) {
    require_once $functions_path;
}

// 2. SESSION CHECK (Must happen before any HTML)
if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// --- Handle new listing upload ---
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
    $title = sanitize_input($_POST['title']);
    $description = sanitize_input($_POST['description']);
    $price_pi = (float)$_POST['price_pi'];
    $category_id = (int)$_POST['category'];

    $image_path = '';
    if (!empty($_FILES['image']['name'])) {
        // SAFE UPLOAD: server-side MIME sniffing + random filename.
        // Client-controlled filenames/extensions are never used.
        $image_path = save_uploaded_image($_FILES['image'], 'products') ?? '';
    }

    // Dynamic fallback checking for user tracking columns (SQLite compatible)
    $prod_cols = getTableColumns($db, 'products');
    $user_col_find = '';
    if (in_array('user_id', $prod_cols)) { $user_col_find = 'user_id'; }
    elseif (in_array('vendor_id', $prod_cols)) { $user_col_find = 'vendor_id'; }
    elseif (in_array('seller_id', $prod_cols)) { $user_col_find = 'seller_id'; }

    if (!empty($user_col_find)) {
        $stmt = $db->prepare("INSERT INTO products (category_id, title, description, price_pi, $user_col_find) VALUES (?, ?, ?, ?, ?)");
        $exec_params = [$category_id, $title, $description, $price_pi, $_SESSION['user_id']];
    } else {
        $stmt = $db->prepare("INSERT INTO products (category_id, title, description, price_pi) VALUES (?, ?, ?, ?)");
        $exec_params = [$category_id, $title, $description, $price_pi];
    }

    if ($stmt->execute($exec_params)) {
        $product_id = $db->lastInsertId();
        if ($image_path) {
            $img_stmt = $db->prepare("INSERT INTO product_images (product_id, image_path, is_main) VALUES (?, ?, 1)");
            $img_stmt->execute([$product_id, $image_path]);
        }
        $success_msg = $lang['listing_success'] ?? 'Listing uploaded successfully!';
    }
}

// --- Fetch Top Products ---
$top_stmt = $db->query("
    SELECT p.*, MIN(pi.image_path) AS image_path 
    FROM products p 
    LEFT JOIN product_images pi ON p.id = pi.product_id
    GROUP BY p.id
    ORDER BY p.id DESC 
    LIMIT 4
");
$top_products = $top_stmt->fetchAll(PDO::FETCH_ASSOC);

// --- Filter and Search Setup ---
$search = isset($_GET['search']) ? sanitize_input($_GET['search']) : '';
$category = isset($_GET['category']) ? sanitize_input($_GET['category']) : '';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 10;

$where = "WHERE 1=1";
$params = [];
if ($search) {
    $where .= " AND (p.title LIKE ? OR p.description LIKE ?)";
    $params[] = "%$search%"; $params[] = "%$search%";
}
if ($category) {
    $where .= " AND p.category_id = ?";
    $params[] = $category;
}

// Total records count calculation
$count_stmt = $db->prepare("SELECT COUNT(DISTINCT p.id) FROM products p LEFT JOIN product_images pi ON p.id = pi.product_id $where");
$count_stmt->execute($params);
$total = $count_stmt->fetchColumn();
$total_pages = ceil($total / $per_page);
$offset = ($page - 1) * $per_page;

// --- Main Listings Query ---
$sql = "
    SELECT p.*, MIN(pi.image_path) AS image_path 
    FROM products p 
    LEFT JOIN product_images pi ON p.id = pi.product_id
    $where
    GROUP BY p.id
    ORDER BY p.id DESC 
    LIMIT ?, ?
";

$stmt = $db->prepare($sql);
$bind_index = 1;

// Bind search parameters safely
foreach ($params as $param) { 
    $stmt->bindValue($bind_index++, $param, PDO::PARAM_STR); 
}

// Force explicit Integer assignment validation rules
$stmt->bindValue($bind_index++, (int)$offset, PDO::PARAM_INT);
$stmt->bindValue($bind_index++, (int)$per_page, PDO::PARAM_INT);
$stmt->execute();
$listings = $stmt->fetchAll(PDO::FETCH_ASSOC);

$categories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// 4. INCLUDE THE UI COMPONENTS
require_once __DIR__ . '/config/pi.php';
include 'includes/header.php';
?>

<script src="https://sdk.minepi.com/pi-sdk.js"></script>
<script>
    Pi.init({ version: "2.0", sandbox: <?php echo PI_SANDBOX_MODE ? 'true' : 'false'; ?> }); // server-driven mode

    // Robust detection for Pi Browser environment
    function isPiBrowser() {
        try {
            if (typeof window !== 'undefined') {
                if (window.Pi && typeof window.Pi.isPiBrowser !== 'undefined') {
                    return !!window.Pi.isPiBrowser;
                }

                const ua = navigator.userAgent || '';
                if (/Pi Browser|PiBrowser|Pi Wallet|Pi Network/i.test(ua)) {
                    return true;
                }

                return !!(window.Pi && typeof window.Pi.createPayment === 'function');
            }
        } catch (e) {
            console.error('isPiBrowser detection error', e);
        }
        return false;
    }

    function payWithPi(productId, title) {
        // SECURITY: the price is resolved server-side at checkout; the URL
        // intentionally carries no amount that could be manipulated.
        const params = new URLSearchParams({
            product_id: productId,
            title: title,
            memo: 'Purchase: ' + title
        });

        window.location.href = 'checkout.html?' + params.toString();
    }
    function zoomImage(src) {
        const modal = document.getElementById('imageModal');
        const modalImg = document.getElementById('modalImg');
        modal.style.display = "flex";
        modalImg.src = src;
    }
</script>

<style>
    #imageModal {
        display: none; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%;
        background-color: rgba(0,0,0,0.9); justify-content: center; align-items: center; cursor: pointer;
    }
    #modalImg { max-width: 90%; max-height: 90%; border-radius: 5px; }
    .zoomable { cursor: zoom-in; transition: opacity 0.3s; }
    .zoomable:hover { opacity: 0.8; }
    .pi-pay-btn {
        background-color: #6748d7; color: white; border: none; padding: 8px 12px;
        border-radius: 5px; cursor: pointer; font-weight: bold; width: 100%; margin-top: 10px;
    }
</style>

<div class="container" style="max-width: 1200px; margin: auto; padding: 20px; font-family: sans-serif;">
    
    <?php if (isset($success_msg)): ?>
        <div style="background: #d4edda; color: #155724; padding: 15px; border-radius: 5px; margin-bottom: 20px; text-align: center;">
            <?php echo $success_msg; ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
        <div style="background: #343a40; color: white; padding: 15px; border-radius: 8px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
            <span><strong><?php echo $lang['admin_mode'] ?? 'Admin Mode Active'; ?></strong></span>
            <a href="admin_dashboard.php" style="background: #ffc107; color: #333; padding: 8px 15px; border-radius: 5px; text-decoration: none; font-weight: bold;"><?php echo $lang['dashboard'] ?? 'Dashboard'; ?></a>
        </div>
    <?php endif; ?>

    <?php if (!empty($top_products) && !$search && !$category): ?>
        <h2>🔥 <?php echo $lang['top_products'] ?? 'Top Products'; ?></h2>
        <div style="display: flex; gap: 20px; overflow-x: auto; padding-bottom: 20px; margin-bottom: 40px;">
            <?php foreach ($top_products as $top): ?>
                <?php 
                    $top_title = $top['title'] ?? 'Untitled Product';
                    $top_price = !empty($top['price_pi']) ? (float)$top['price_pi'] : 0.0000;
                    $top_id = $top['id'] ?? 0;
                    $top_img = (!empty($top['image_path'])) ? htmlspecialchars($top['image_path']) : 'assets/no-image.png';
                ?>
                <div style="min-width: 250px; background: #fff; border-radius: 10px; box-shadow: 0 4px 8px rgba(0,0,0,0.1); overflow: hidden; display: flex; flex-direction: column;">
                    <img src="<?php echo $top_img; ?>" class="zoomable" onclick="zoomImage(this.src)" style="width: 100%; height: 180px; object-fit: cover;">
                    <div style="padding: 15px; flex-grow: 1;">
                        <h4><?php echo htmlspecialchars($top_title); ?></h4>
                        <p style="color: #ff9800; font-weight: bold;"><?php echo number_format($top_price, 4); ?> Pi</p>
                        <a class="pi-pay-btn" href="checkout.html?product_id=<?php echo $top_id; ?>&title=<?php echo rawurlencode($top_title); ?>" onclick="payWithPi(<?php echo $top_id; ?>, '<?php echo addslashes($top_title); ?>'); return false;">
                            <?php echo $lang['pay_with_pi'] ?? 'Pay with Pi'; ?>
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="GET" style="display: flex; gap: 10px; margin-bottom: 30px;">
        <input type="text" name="search" placeholder="<?php echo $lang['search'] ?? 'Search'; ?>..." value="<?php echo htmlspecialchars($search); ?>" style="flex: 3; padding: 10px; border-radius: 5px; border: 1px solid #ddd;">
        <select name="category" style="flex: 1; padding: 10px; border-radius: 5px;">
            <option value=""><?php echo $lang['all_categories'] ?? 'All Categories'; ?></option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?php echo $cat['id']; ?>" <?php echo ($category == $cat['id']) ? 'selected' : ''; ?>>
                    <?php 
                        $cat_key = strtolower(str_replace(' ', '_', $cat['name']));
                        echo $lang[$cat_key] ?? htmlspecialchars($cat['name']); 
                    ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" style="padding: 10px 20px; background: #333; color: #fff; border: none; border-radius: 5px; cursor: pointer;"><?php echo $lang['search'] ?? 'Search'; ?></button>
    </form>

    <h3><?php echo $lang['all_listings'] ?? 'All Listings'; ?></h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 20px;">
    <?php if (!empty($listings)): ?>
        <?php foreach ($listings as $listing): ?>
            <?php 
                $list_title = $listing['title'] ?? 'Untitled Listing';
                $list_price = !empty($listing['price_pi']) ? (float)$listing['price_pi'] : 0.0000;
                $list_id = $listing['id'] ?? 0;
                $list_img = (!empty($listing['image_path'])) ? htmlspecialchars($listing['image_path']) : 'assets/no-image.png';
            ?>
            <div style="border: 1px solid #eee; border-radius: 8px; padding: 15px; background: #fff; box-shadow: 0 2px 5px rgba(0,0,0,0.05); display: flex; flex-direction: column; justify-content: space-between;">
                <div>
                    <img src="<?php echo $list_img; ?>" class="zoomable" onclick="zoomImage(this.src)" style="width: 100%; height: 200px; object-fit: cover; border-radius: 5px; margin-bottom: 10px;">
                    <h3 style="margin: 0; font-size: 1.1rem;"><?php echo htmlspecialchars($list_title); ?></h3>
                    <p style="color: #444; font-weight: bold;"><?php echo number_format($list_price, 4); ?> Pi</p>
                </div>
                <div>
                    <a class="pi-pay-btn" href="checkout.html?product_id=<?php echo $list_id; ?>&title=<?php echo rawurlencode($list_title); ?>" onclick="payWithPi(<?php echo $list_id; ?>, '<?php echo addslashes($list_title); ?>'); return false;">
                        <?php echo $lang['pay_with_pi'] ?? 'Pay with Pi'; ?>
                    </a>
                    <div style="margin-top: 10px; display: flex; justify-content: space-between;">
                        <a href="view_listing.php?id=<?php echo $list_id; ?>" style="color: #007bff; text-decoration: none; font-size: 0.9rem;">
                            <?php echo $lang['view_details'] ?? 'View Details'; ?>
                        </a>
                        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                            <a href="edit_listing_admin.php?id=<?php echo $list_id; ?>" style="color: #d9534f; font-weight: bold; font-size: 0.85rem;">
                                <?php echo $lang['edit'] ?? 'Edit'; ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="color: #888; grid-column: 1 / -1; text-align: center; padding: 30px;"><?php echo $lang['no_listings_found'] ?? 'No listings found.'; ?></p>
    <?php endif; ?>
    </div>
    
    <?php if ($total_pages > 1): ?>
    <div style="margin-top: 30px; display: flex; justify-content: center; gap: 8px;">
        <?php for ($p = 1; $p <= $total_pages; $p++): ?>
            <a href="?page=<?php echo $p; ?>&search=<?php echo urlencode($search); ?>&category=<?php echo $category; ?>" 
               style="padding: 8px 14px; border: 1px solid #ddd; text-decoration: none; border-radius: 4px; <?php echo ($p == $page) ? 'background: #333; color: #fff;' : 'color: #333;'; ?>">
                <?php echo $p; ?>
            </a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</div>

<div id="imageModal" onclick="this.style.display='none'">
    <img id="modalImg" src="">
</div>

<?php include 'includes/footer.php'; ?>
