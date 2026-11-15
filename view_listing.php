<?php
/**
 * NEXERA AFRICA - Listing / Product detail view
 * --------------------------------------------------------------
 * v2.6 fix: the marketplace "All Listings" grid actually lists rows
 * from the PRODUCTS table, but this page previously ONLY queried the
 * listings table - every product card's "View Details" link showed
 * "Listing not found" when no listing row shared the id. The page now
 * resolves the id against BOTH sources: listings first (original
 * behavior), then products (marketplace uploads). The purchase link
 * stays on the correct flow for each type (listings -> payment.php,
 * products -> checkout.html) so the server-authoritative pricing
 * always reads the right table.
 *
 * All dynamic output is HTML-escaped (stored XSS hardening).
 *
 * Data resolution happens BEFORE any output so the 404 status code
 * is sent correctly (no "headers already sent" defect).
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

$id = (int)($_GET['id'] ?? 0);

// --- 1) Original path: the listings table ---------------------------------
$stmt = $db->prepare("SELECT l.*, u.username AS seller FROM listings l JOIN users u ON l.user_id = u.id WHERE l.id = ? AND status = 'active'");
$stmt->execute([$id]);
$listing = $stmt->fetch();

$images = [];
$is_product = false;
$pay_url = '';

if ($listing) {
    $img_stmt = $db->prepare("SELECT image_path FROM images WHERE listing_id = ?");
    $img_stmt->execute([$id]);
    $images = $img_stmt->fetchAll();
    $is_product = false;
    $pay_url = 'payment.php?id=' . (int)$listing['id'];
} else {
    // --- 2) Fallback: the products table (marketplace uploads) ------------
    $stmt = $db->prepare("SELECT p.*, COALESCE(pu.username, vu.username) AS seller
        FROM products p
        LEFT JOIN users pu ON pu.id = p.user_id
        LEFT JOIN users vu ON vu.id = p.vendor_id
        WHERE p.id = ? AND p.status = 'active'");
    $stmt->execute([$id]);
    $product = $stmt->fetch();
    if ($product) {
        $is_product = true;
        $img_stmt = $db->prepare("SELECT image_path FROM product_images WHERE product_id = ?");
        $img_stmt->execute([$id]);
        $images = $img_stmt->fetchAll();
        // Products flow through the product checkout (server pricing by
        // product_id); listings flow through payment.php (server pricing
        // by listing id). Never mix the two.
        $pay_url = 'checkout.html?product_id=' . (int)$product['id'];
        // Normalize the fields the template below expects.
        $listing = [
            'title'       => $product['title'] ?: ($product['name'] ?: 'Untitled'),
            'description' => (string)$product['description'],
            'price'       => ($product['price_pi'] !== null && (float)$product['price_pi'] > 0)
                ? (float)$product['price_pi'] : (string)$product['price'],
            'currency'    => 'PI',
            'seller'      => $product['seller'] ?: 'Nexera vendor',
            'location'    => '',
            'created_at'  => (string)$product['created_at'],
        ];
    }
}

if (!$listing) {
    http_response_code(404);
    include 'includes/header.php';
    echo '<h1>Listing not found.</h1>';
    include 'includes/footer.php';
    exit;
}

// Output starts here - everything above is header-safe.
include 'includes/header.php';

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<h1><?php echo $e($listing['title']); ?></h1>
<p><?php echo $e($listing['description']); ?></p>
<p><?php echo $e($lang['price'] ?? 'Price'); ?>: <?php echo $e($listing['price']); ?> <?php echo $e($listing['currency']); ?></p>
<p><?php echo $e($lang['seller'] ?? 'Seller'); ?>: <?php echo $e($listing['seller']); ?></p>
<?php if (!empty($listing['location'])): ?>
<p><?php echo $e($lang['location'] ?? 'Location'); ?>: <?php echo $e($listing['location']); ?></p>
<?php endif; ?>
<p><?php echo $e($lang['created_at'] ?? 'Created'); ?>: <?php echo $e($listing['created_at']); ?></p>
<?php foreach ($images as $img): ?>
    <img src="<?php echo $e($img['image_path']); ?>" alt="Listing image" width="200">
<?php endforeach; ?>
<a href="<?php echo $e($pay_url); ?>"><?php echo $e($is_product ? ('Pay with Pi') : 'Pay Now'); ?></a>
<?php include 'includes/footer.php'; ?>
