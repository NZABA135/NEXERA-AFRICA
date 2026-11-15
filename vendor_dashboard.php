<?php
/**
 * NEXERA AFRICA - Vendor Dashboard (SQLite Edition)
 * ------------------------------------------------------------------
 * Converted from MySQL to SQLite for full portability.
 * Uses datetime('now') instead of NOW().
 *
 * Root cause of "new products cannot be saved":
 *   The previous version inserted into products using column names
 *   `name` and `price`, but the rest of the app (marketplace.php,
 *   electronics.php, category_manage.php) reads from `title` and
 *   `price_pi`. So even when the INSERT succeeded, the marketplace
 *   returned NULL for the new product because it was querying
 *   `title` and `price_pi` which were empty. On top of that, the
 *   table on the production DB did not actually have a `name` or
 *   `price` column for some installs, so the INSERT itself failed
 *   with "Unknown column 'name' in 'field list'".
 *
 * Fix:
 *   - Use the unified column names everywhere: title, description,
 *     price_pi, category_id, vendor_id. We still ALSO mirror the
 *     values into name and price (legacy columns) so older code
 *     paths (if any) keep working.
 *   - The products table is migrated by migrate.php to ensure all
 *     the columns exist before any INSERT runs.
 *   - Wrap the INSERT + image inserts in a transaction so a partial
 *     failure (e.g. image upload broken) does not leave an orphan
 *     product row.
 *   - Add CSRF protection (was missing entirely).
 *   - Validate inputs (price > 0, title length, etc.).
 *   - Sanitize filename to prevent path traversal in upload.
 *   - File size limit enforced (5 MB per image, 20 MB total).
 *   - Verify the file's MIME server-side, not just the client's claim.
 *   - Save the FIRST uploaded image as is_main=1 so the marketplace
 *     "Top Products" carousel shows it.
 */


$db_path = __DIR__ . '/config/db.php';
if (file_exists($db_path)) {
    require_once $db_path;
} else {
    die("Fatal Error: Database infrastructure configuration file missing.");
}

require_once __DIR__ . '/includes/functions.php';

// Enforce Vendor/Admin Routing Restrictions
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], ['vendor', 'admin'])) {
    header('Location: login.php');
    exit;
}

$vendor_id = (int) $_SESSION['user_id'];

// ---------------- POST: handle new product upload ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_product'])) {
    // CSRF check
    if (!isset($_POST['csrf_token']) || !validate_csrf_token($_POST['csrf_token'])) {
        $error_msg = 'Security token expired. Please refresh the page and try again.';
    } elseif (!nexera_db_require_writable('product_upload')) {
        // v2.3: honest failure when the database is read-only.
        $error_msg = nexera_db_unavailable_note();
    } else {
        $title       = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $pricePi     = (float) ($_POST['price_pi'] ?? 0);
        $categoryId  = (int) ($_POST['category_id'] ?? 0);

        // Validate inputs
        if ($title === '' || strlen($title) > 190) {
            $error_msg = 'Product title is required (max 190 characters).';
        } elseif ($pricePi <= 0) {
            $error_msg = 'Price must be a positive number.';
        } elseif ($categoryId <= 0) {
            $error_msg = 'Please select a valid category.';
        } else {
            // ---- File upload prep ----
            $target_dir  = __DIR__ . '/uploads/products/';
            $web_dir     = 'uploads/products/';
            $max_per     = 5 * 1024 * 1024;  // 5 MB per image
            $max_total   = 20 * 1024 * 1024; // 20 MB total
            $allowed     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
            $uploaded    = [];
            $total_size  = 0;

            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0755, true);
            }

            if (isset($_FILES['product_images']) && is_array($_FILES['product_images']['name'])) {
                $files = $_FILES['product_images'];
                $count = count($files['name']);

                for ($i = 0; $i < $count; $i++) {
                    if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                        // Skip individual failed uploads without aborting the whole batch.
                        continue;
                    }
                    if ($files['size'][$i] > $max_per) {
                        $error_msg = 'One of the images exceeds the 5MB limit.';
                        break;
                    }
                    $total_size += $files['size'][$i];
                    if ($total_size > $max_total) {
                        $error_msg = 'Total image upload exceeds the 20MB limit.';
                        break;
                    }

                    // Real MIME check (don't trust the browser's claim).
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime  = $finfo->file($files['tmp_name'][$i]);
                    if (!isset($allowed[$mime])) {
                        $error_msg = 'Unsupported file type: ' . htmlspecialchars($mime);
                        break;
                    }

                    $ext      = $allowed[$mime];
                    $safeName = time() . '_' . $i . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    $destFs   = $target_dir . $safeName;
                    $destWeb  = $web_dir . $safeName;

                    if (move_uploaded_file($files['tmp_name'][$i], $destFs)) {
                        $uploaded[] = $destWeb;
                    }
                }
            }

            // ---- DB insert (transactional) ----
            if (!isset($error_msg)) {
                try {
                    $db->beginTransaction();

                    // Insert into products with BOTH new (title, price_pi) and
                    // legacy (name, price) columns populated so every code
                    // path that reads products keeps working.
                    $stmt = $db->prepare(
                        "INSERT INTO products
                            (category_id, vendor_id, user_id, name, title,
                             description, price, price_pi, status, created_at)
                         VALUES
                            (?, ?, ?, ?, ?, ?, ?, ?, 'active', datetime('now'))"
                    );
                    $stmt->execute([
                        $categoryId,
                        $vendor_id,
                        $vendor_id,
                        $title,         // legacy `name`
                        $title,         // unified `title`
                        $description,
                        $pricePi,       // legacy `price`
                        $pricePi,       // unified `price_pi`
                    ]);
                    $product_id = (int) $db->lastInsertId();

                    // Insert images, marking the FIRST one as is_main=1.
                    if ($uploaded) {
                        $imgStmt = $db->prepare(
                            "INSERT INTO product_images (product_id, image_path, is_main, created_at)
                             VALUES (?, ?, ?, datetime('now'))"
                        );
                        $isMain = 1;
                        foreach ($uploaded as $path) {
                            $imgStmt->execute([$product_id, $path, $isMain]);
                            $isMain = 0;
                        }
                    }

                    $db->commit();
                    $success_msg = 'Product uploaded successfully! It is now visible in the marketplace.';
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('[vendor_dashboard] INSERT failed: ' . $e->getMessage());
                    $error_msg = 'Database error while saving product. Please try again. (' . htmlspecialchars($e->getMessage()) . ')';
                }
            }
        }
    }
}

// ---------------- Fetch categories ----------------
$categories = [];
try {
    $categories = $db->query("SELECT id, name FROM categories ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Keep empty - dropdown just shows "no categories yet"
}

// ---------------- Fetch vendor's existing products ----------------
$vendor_products = [];
try {
    // Use unified columns: title (fallback to name), price_pi (fallback to price).
    $prod_stmt = $db->prepare("
        SELECT p.id,
               COALESCE(NULLIF(p.title, ''), p.name)        AS title,
               COALESCE(p.price_pi, p.price)                AS price_pi,
               c.name                                       AS category_name,
               (SELECT i.image_path FROM product_images i
                 WHERE i.product_id = p.id
                 ORDER BY i.is_main DESC, i.id ASC LIMIT 1) AS image_path
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.vendor_id = ? OR p.user_id = ?
        ORDER BY p.id DESC
    ");
    $prod_stmt->execute([$vendor_id, $vendor_id]);
    $vendor_products = $prod_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $error_msg = 'Could not load inventory: ' . htmlspecialchars($e->getMessage());
}

// ---------------- Render ----------------
include 'includes/header.php';
?>

<div class="container" style="max-width: 1300px; margin: 40px auto; padding: 0 20px; font-family: system-ui, -apple-system, sans-serif;">
    <div style="margin-bottom: 30px;">
        <h2 style="margin: 0 0 5px 0; font-size: 2rem; color: #111;">🏬 Vendor Control Dashboard</h2>
        <p style="margin: 0; color: #666;">Authenticated Session: <strong style="color: #ff9800;"><?php echo htmlspecialchars($_SESSION['username']); ?></strong></p>
    </div>

    <?php if (isset($success_msg)): ?>
        <div style="background: #d4edda; color: #155724; border: 1px solid #c3e6cb; padding: 15px; border-radius: 6px; margin-bottom: 25px;"><?php echo $success_msg; ?></div>
    <?php endif; ?>
    <?php if (isset($error_msg)): ?>
        <div style="background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; padding: 15px; border-radius: 6px; margin-bottom: 25px;"><?php echo $error_msg; ?></div>
    <?php endif; ?>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); gap: 30px; align-items: start;">
        <!-- Card Left: Input Upload Component -->
        <div style="background: white; border: 1px solid #e0e0e0; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); padding: 30px;">
            <h3 style="margin-top: 0; border-bottom: 2px solid #f0f0f0; padding-bottom: 12px; font-size: 1.25rem; color: #111;">Publish Product Asset</h3>
            <form method="POST" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 18px; margin-top: 20px;">
                <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">

                <div>
                    <label style="display: block; font-weight: 600; margin-bottom: 6px; color: #222; font-size: 0.9rem;">Product Title / Item Descriptor *</label>
                    <input type="text" name="title" maxlength="190" required placeholder="e.g., Apple MacBook Pro M3" style="width: 100%; padding: 11px; border: 1px solid #ccc; border-radius: 6px; box-sizing: border-box; color: #111; background-color: #fff;">
                </div>

                <?php if (!empty($categories)): ?>
                <div>
                    <label style="display: block; font-weight: 600; margin-bottom: 6px; color: #222; font-size: 0.9rem;">Category Assignment *</label>
                    <select name="category_id" required style="width: 100%; padding: 11px; border: 1px solid #ccc; border-radius: 6px; background-color: #ffffff; color: #111111; box-sizing: border-box; font-size: 0.9rem;">
                        <option value="" style="color: #555; background-color: #fff;">-- Bind to Marketplace Branch --</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo (int) $cat['id']; ?>" style="color: #111; background-color: #fff;"><?php echo htmlspecialchars($cat['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                    <div style="background:#fff3cd; border:1px solid #ffe69c; padding:10px; border-radius:6px; font-size:0.85rem; color:#664d03;">
                        No categories exist yet. Ask an admin to create one in <strong>Category Management</strong> before uploading products.
                    </div>
                <?php endif; ?>

                <div>
                    <label style="display: block; font-weight: 600; margin-bottom: 6px; color: #222; font-size: 0.9rem;">Price in Pi *</label>
                    <input type="number" step="0.0001" min="0.0001" name="price_pi" required placeholder="0.0000" style="width: 100%; padding: 11px; border: 1px solid #ccc; border-radius: 6px; box-sizing: border-box; color: #111; background-color: #fff;">
                </div>
                <div>
                    <label style="display: block; font-weight: 600; margin-bottom: 6px; color: #222; font-size: 0.9rem;">Technical Specs / Descriptive Context</label>
                    <textarea name="description" rows="5" placeholder="Provide full breakdown of property structural parameters or condition specifications..." style="width: 100%; padding: 11px; border: 1px solid #ccc; border-radius: 6px; resize: vertical; font-family: inherit; box-sizing: border-box; color: #111; background-color: #fff;"></textarea>
                </div>
                <div>
                    <label style="display: block; font-weight: 600; margin-bottom: 6px; color: #222; font-size: 0.9rem;">Product Image Assets (Select one or multiple) *</label>
                    <input type="file" name="product_images[]" accept="image/jpeg,image/png,image/gif,image/webp" multiple required style="width: 100%; font-size: 0.9rem; color: #333;">
                    <small style="color:#666; font-size:0.78rem;">Max 5MB per image, 20MB total. JPG, PNG, GIF, WEBP. First image becomes the main image.</small>
                </div>
                <button type="submit" name="upload_product" style="background: #ff9800; color: white; border: none; padding: 14px; border-radius: 6px; font-weight: bold; cursor: pointer; font-size: 1rem; transition: background 0.2s; margin-top: 5px;">Compile and Stream to Marketplace</button>
            </form>
        </div>

        <!-- Card Right: Live Asset Inventory View -->
        <div style="background: white; border: 1px solid #e0e0e0; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); padding: 30px; overflow: hidden;">
            <h3 style="margin-top: 0; border-bottom: 2px solid #f0f0f0; padding-bottom: 12px; font-size: 1.25rem; color: #111;">Active Inventory Metrics</h3>
            <div style="overflow-x: auto; margin-top: 20px;">
                <table style="width: 100%; border-collapse: collapse; text-align: left;">
                    <thead>
                        <tr style="background: #f8f9fa; border-bottom: 2px solid #dee2e6;">
                            <th style="padding: 12px; font-weight: 600; color: #495057;">Visual</th>
                            <th style="padding: 12px; font-weight: 600; color: #495057;">Product Metadata</th>
                            <th style="padding: 12px; font-weight: 600; color: #495057;">Branch Tag</th>
                            <th style="padding: 12px; font-weight: 600; color: #495057;">Pi Valuation</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($vendor_products)): ?>
                            <?php foreach ($vendor_products as $item): ?>
                                <tr style="border-bottom: 1px solid #eee;">
                                    <td style="padding: 14px 12px;">
                                        <?php if (!empty($item['image_path'])): ?>
                                            <img src="<?php echo htmlspecialchars($item['image_path']); ?>" style="width: 55px; height: 55px; object-fit: cover; border-radius: 6px; border: 1px solid #eee;">
                                        <?php else: ?>
                                            <div style="width: 55px; height: 55px; background: #f1f5f9; border-radius: 6px; display:flex; align-items:center; justify-content:center; color:#94a3b8; font-size:0.7rem;">No img</div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 14px 12px; font-weight: 600; color: #212529;"><?php echo htmlspecialchars($item['title']); ?></td>
                                    <td style="padding: 14px 12px;"><span style="background: #e9ecef; color: #495057; padding: 4px 10px; border-radius: 50px; font-size: 0.8rem; font-weight: 500; white-space: nowrap;"><?php echo htmlspecialchars($item['category_name'] ?? 'Uncategorized'); ?></span></td>
                                    <td style="padding: 14px 12px; color: #e65100; font-weight: 700;"><?php echo number_format((float) $item['price_pi'], 4); ?> <span>π</span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" style="padding: 40px; text-align: center; color: #888; font-style: italic;">No verified marketplace inventory linked to this account node yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
