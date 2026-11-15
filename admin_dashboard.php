<?php
/**
 * NEXERA AFRICA - Administrative Core Control Dashboard
 * Expanded Spatial Architecture & Account Purge Control Matrix
 */

$db_path = __DIR__ . '/config/db.php';
if (file_exists($db_path)) {
    require_once $db_path;
} else {
    die("Fatal Error: Database infrastructure configuration file missing.");
}

// Restrict Access to Root Admin Accounts Only (role re-verified in the DB)
require_once __DIR__ . '/includes/functions.php';
require_admin();

// Intercept Destructive Account Purge Direct Commands
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_account'])) {
    // CSRF: destructive admin action requires the session token.
    if (!csrf_require_post()) {
        $error_msg = 'Security token expired. Please refresh the page and try again.';
    } elseif (!nexera_db_require_writable('admin_delete_account')) {
        // v2.3: honest failure when the database is read-only.
        $error_msg = nexera_db_unavailable_note();
    } else {
    $target_user_id = (int)$_POST['target_user_id'];

    // Core Security Guardrail: Prevent Admin self-destruction to avoid structural lockouts
    if ($target_user_id === (int)$_SESSION['user_id']) {
        $error_msg = "Security Exception: System prevents self-deletion of the currently logged-in Admin account framework.";
    } else {
        $del_stmt = $db->prepare("DELETE FROM users WHERE id = ?");
        $del_stmt->execute([$target_user_id]);
        $success_msg = "Account tracking index record purged from the core database successfully.";
    }
}
}

// Extract Global Analytics Metrics Data Strings
$metric_users = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
$metric_vendors = $db->query("SELECT COUNT(*) FROM users WHERE role = 'vendor'")->fetchColumn();
$metric_products = $db->query("SELECT COUNT(*) FROM products")->fetchColumn();

// Load System Accounts Hierarchy Listing
$users_stmt = $db->prepare("SELECT id, username, email, role, created_at FROM users ORDER BY id DESC");
$users_stmt->execute();
$system_users = $users_stmt->fetchAll(PDO::FETCH_ASSOC);

include 'includes/header.php';
?>

<style>
    /* Global Page Structure Controls - Expanded to support broad widescreen table viewports */
    .dashboard-viewport {
        max-width: 1600px; 
        width: 95%;
        margin: 40px auto; 
        padding: 0 24px; 
        font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        box-sizing: border-box;
    }
    .dashboard-header h2 {
        margin: 0 0 6px 0; 
        font-size: 2.1rem; 
        color: #1a202c !important;
        font-weight: 800;
    }
    .dashboard-header p {
        margin: 0; 
        color: #2d3748 !important;
        font-size: 1.05rem;
        font-weight: 500;
    }

    /* Core Card Matrix Metrics Framework */
    .metrics-matrix-grid {
        display: grid; 
        grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); 
        gap: 20px; 
        margin-bottom: 35px;
        margin-top: 28px;
    }
    .metric-data-card {
        background: #ffffff !important; 
        border: 1px solid #cbd5e1; 
        padding: 24px 28px; 
        border-radius: 12px; 
        box-shadow: 0 2px 5px rgba(0,0,0,0.02);
    }
    .metric-card-title {
        margin: 0; 
        color: #4a5568 !important; 
        font-size: 0.9rem; 
        text-transform: uppercase; 
        letter-spacing: 0.85px;
        font-weight: 700;
    }
    .metric-card-counter {
        font-size: 2.4rem; 
        font-weight: 800; 
        margin: 10px 0 0 0; 
        color: #111111 !important;
    }

    /* Table Container & Core UI Components - Increased width footprint */
    .panel-wrapper-card {
        background: #ffffff !important; 
        border: 1px solid #cbd5e1; 
        border-radius: 12px; 
        box-shadow: 0 4px 10px rgba(0,0,0,0.02); 
        padding: 32px;
        width: 100%;
        box-sizing: border-box;
    }
    .panel-title-text {
        margin-top: 0; 
        border-bottom: 2px solid #e2e8f0; 
        padding-bottom: 16px; 
        font-size: 1.4rem;
        color: #1a202c !important;
        font-weight: 700;
    }
    
    .responsive-data-table {
        width: 100%; 
        border-collapse: collapse; 
        text-align: left;
        margin-top: 12px;
    }
    .responsive-data-table th {
        padding: 16px 18px; 
        font-weight: 700; 
        color: #1a202c !important;
        background: #f1f5f9;
        border-bottom: 3px solid #cbd5e1;
        font-size: 0.95rem;
    }
    .responsive-data-table td {
        padding: 18px 18px; 
        border-bottom: 1px solid #e2e8f0;
        vertical-align: middle;
        color: #1a202c !important;
        font-size: 1rem;
    }
    .responsive-data-table tbody tr:hover {
        background-color: #f8fafc;
    }

    /* Form Action Layout Rules */
    .inline-action-form {
        display: inline-flex; 
        gap: 8px; 
        align-items: center; 
        margin: 0;
        width: 100%;
        justify-content: center;
    }
    .admin-destructive-button {
        background: #dc2626; 
        color: #ffffff !important; 
        border: none; 
        padding: 10px 20px; 
        border-radius: 6px; 
        font-weight: 700; 
        cursor: pointer; 
        font-size: 0.9rem; 
        transition: background 0.15s ease-in-out, transform 0.1s;
        width: 100%;
        max-width: 180px;
        text-align: center;
        box-shadow: 0 2px 4px rgba(220, 38, 38, 0.15);
    }
    .admin-destructive-button:hover {
        background: #b91c1c;
    }
    .admin-destructive-button:active {
        transform: scale(0.98);
    }

    /* Mobile Breakpoint Engine Logic */
    @media (max-width: 992px) {
        .dashboard-viewport {
            margin: 15px auto;
            padding: 0 12px;
            width: 100%;
        }
        .panel-wrapper-card {
            padding: 20px;
        }
        
        /* Forces structural data tables to transform into clean visual card feeds */
        .responsive-data-table, 
        .responsive-data-table thead, 
        .responsive-data-table tbody, 
        .responsive-data-table th, 
        .responsive-data-table td, 
        .responsive-data-table tr { 
            display: block; 
            width: 100%;
            box-sizing: border-box;
        }
        .responsive-data-table thead {
            display: none; /* Safely hide desktop headers */
        }
        .responsive-data-table tr {
            margin-bottom: 20px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 16px;
            background: #f8fafc;
            box-shadow: 0 2px 4px rgba(0,0,0,0.01);
        }
        .responsive-data-table td {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 6px;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 1rem;
            text-align: right;
        }
        .responsive-data-table td:last-child {
            border-bottom: none;
            padding-top: 16px;
            flex-direction: column;
            align-items: flex-start;
            text-align: left;
            gap: 8px;
        }
        /* Automatically append dynamic contextual inline labels on mobile viewport */
        .responsive-data-table td::before {
            content: attr(data-label);
            float: left;
            font-weight: 700;
            color: #4a5568 !important;
            text-transform: uppercase;
            font-size: 0.8rem;
            letter-spacing: 0.6px;
            padding-right: 12px;
        }
        .inline-action-form {
            justify-content: flex-start;
        }
        .admin-destructive-button {
            max-width: 100%;
            padding: 12px;
        }
    }
</style>

<div class="dashboard-viewport">
    <div class="dashboard-header">
        <h2>⚙️ Administrative Hub Terminal</h2>
        <p>Global structural authority interface.</p>
    </div>

    <!-- Feedback Notice Delivery Mechanisms -->
    <?php if (isset($success_msg)): ?>
        <div style="background: #e6fffa; color: #047481; border: 2px solid #319795; padding: 16px; border-radius: 8px; margin-top: 24px; font-weight: 600; font-size: 1rem;"><?php echo $success_msg; ?></div>
    <?php endif; ?>
    <?php if (isset($error_msg)): ?>
        <div style="background: #fff5f5; color: #c53030; border: 2px solid #e53e3e; padding: 16px; border-radius: 8px; margin-top: 24px; font-weight: 600; font-size: 1rem;"><?php echo $error_msg; ?></div>
    <?php endif; ?>

    <!-- Performance & Scale Metrics Indicators Row -->
    <div class="metrics-matrix-grid">
        <div class="metric-data-card" style="border-left: 6px solid #3182ce;">
            <h4 class="metric-card-title">Registered Accounts Context</h4>
            <p class="metric-card-counter"><?php echo $metric_users; ?></p>
        </div>
        <div class="metric-data-card" style="border-left: 6px solid #dd6b20;">
            <h4 class="metric-card-title">Verified Market Merchants</h4>
            <p class="metric-card-counter"><?php echo $metric_vendors; ?></p>
        </div>
        <div class="metric-data-card" style="border-left: 6px solid #38a169;">
            <h4 class="metric-card-title">Global Active Catalogs</h4>
            <p class="metric-card-counter"><?php echo $metric_products; ?></p>
        </div>
    </div>

    <!-- Core Authorization Allocation Panel -->
    <div class="panel-wrapper-card">
        <h3 class="panel-title-text">User Accounts Directory & Administrative Actions</h3>
        
        <div style="overflow-x: auto; width: 100%;">
            <table class="responsive-data-table">
                <thead>
                    <tr>
                        <th style="width: 10%;">System ID</th>
                        <th style="width: 25%;">Account Identifier</th>
                        <th style="width: 35%;">Communication Channel Email</th>
                        <th style="width: 15%;">Active Scope Role</th>
                        <th style="width: 15%; text-align: center;">System Access Revocation</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($system_users as $user_row): ?>
                        <tr>
                            <td data-label="System ID" style="font-weight: 600; color: #4a5568 !important;">#<?php echo $user_row['id']; ?></td>
                            <td data-label="Account Identifier" style="font-weight: 700; color: #1a202c !important;"><?php echo htmlspecialchars($user_row['username']); ?></td>
                            <td data-label="Email Channel" style="font-weight: 500; color: #2d3748 !important; word-break: break-all;"><?php echo htmlspecialchars($user_row['email']); ?></td>
                            <td data-label="Active Scope Role">
                                <span style="padding: 6px 14px; border-radius: 4px; font-size: 0.75rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px; display: inline-block;
                                    <?php 
                                        if ($user_row['role'] === 'admin') echo 'background:#fff5f5; color:#9b2c2c; border: 1px solid #feb2b2;';
                                        elseif ($user_row['role'] === 'vendor') echo 'background:#fffaf0; color:#dd6b20; border: 1px solid #fbd38d;';
                                        else echo 'background:#ebf8ff; color:#2b6cb0; border: 1px solid #bee3f8;';
                                    ?>">
                                    <?php echo htmlspecialchars($user_row['role']); ?>
                                </span>
                            </td>
                            <td data-label="Revoke Access" style="text-align: center;">
                                <form method="POST" class="inline-action-form" onsubmit="return confirm('Critical Action: Are you entirely sure you want to permanently delete user account: <?php echo htmlspecialchars($user_row['username']); ?>? This process cannot be reversed.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">
                                    <input type="hidden" name="target_user_id" value="<?php echo $user_row['id']; ?>">
                                    <button type="submit" name="delete_account" class="admin-destructive-button">Delete Account</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>