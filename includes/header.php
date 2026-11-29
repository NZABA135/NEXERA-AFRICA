<?php
// includes/header.php
//
// The session is started ONLY by the central bootstrap (config/session.php),
// loaded through config/db.php below. This file no longer calls
// session_start() itself (that bypassed the central cookie configuration -
// the root cause of the historical CSRF failures).

// Ensure correct path resolution across distinct hosting directory trees
$base_path = dirname(__DIR__);

if (file_exists($base_path . '/config/db.php')) {
    require_once $base_path . '/config/db.php';
}
if (file_exists(__DIR__ . '/functions.php')) {
    require_once __DIR__ . '/functions.php';
}

// Language Logic Context Switcher
if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'rw', 'sw', 'fr'])) {
    $_SESSION['lang'] = $_GET['lang'];
    $clean_url = strtok($_SERVER['REQUEST_URI'], '?');
    header("Location: $clean_url");
    exit();
}

if (!isset($_SESSION['lang'])) {
    $_SESSION['lang'] = 'en';
}

// Load Localization Files
$lang_file = $base_path . '/languages/lang_' . $_SESSION['lang'] . '.php';
if (file_exists($lang_file)) {
    require_once $lang_file;
} else {
    $lang = ['home' => 'Home', 'marketplace' => 'Marketplace', 'select_language' => 'Language'];
}

$current_page = basename($_SERVER['PHP_SELF']);
$is_vendor_dash = ($current_page === 'vendor_dashboard.php');
$is_admin_dash = ($current_page === 'admin_dashboard.php');
?>
<!DOCTYPE html>
<html lang="<?php echo $_SESSION['lang']; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NEXERA AFRICA</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .account-wrapper { position: relative; display: inline-block; }
        .user-icon {
            display: inline-block; width: 35px; height: 35px;
            background: #ff9800; color: white; border-radius: 50%;
            text-align: center; line-height: 35px; font-weight: bold;
            cursor: pointer; vertical-align: middle; border: 2px solid transparent; transition: 0.3s;
        }
        .user-icon:hover { border-color: #e65100; background: #fb8c00; }
        .account-dropdown {
            display: none; position: absolute; right: 0; top: 45px;
            background-color: white; min-width: 200px;
            box-shadow: 0px 8px 16px rgba(0,0,0,0.15); border-radius: 8px;
            z-index: 1001; overflow: hidden; border: 1px solid #dee2e6;
        }
        .account-dropdown a { color: #333; padding: 12px 16px; text-decoration: none; display: block; font-size: 14px; }
        .account-dropdown a:hover { background-color: #f8f9fa; }
        .dropdown-info { padding: 12px 16px; background: #f8f9fa; border-bottom: 1px solid #eee; font-size: 13px; color: #555; }
        .show { display: block !important; }
        #welcome-popup {
            display: none; position: fixed; top: 20px; right: 20px;
            background: #2e7d32; color: white; padding: 15px 25px;
            border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            z-index: 1000; animation: slideIn 0.5s ease-out;
        }
        @keyframes slideIn { from { transform: translateX(100%); } to { transform: translateX(0); } }
    </style>
</head>
<body>
    <div id="welcome-popup">
        <?php 
            $welcome_msg = ($lang['login_success'] ?? 'Welcome back, %s! Login successful.');
            echo sprintf($welcome_msg, '<strong>' . (isset($_SESSION['username']) ? htmlspecialchars($_SESSION['username']) : '') . '</strong>'); 
        ?>
    </div>

    <header style="background: #222; color: white; padding: 12px 0; box-shadow: 0 2px 10px rgba(0,0,0,0.1);">
        <nav style="display: flex; justify-content: space-around; align-items: center; max-width: 1400px; margin: auto; padding: 0 20px;">
            <div class="logo" style="font-weight: bold; font-size: 1.5rem; letter-spacing: 0.5px;">NEXERA AFRICA</div>
            <ul style="list-style: none; display: flex; gap: 20px; margin: 0; padding: 0; align-items: center;">
                <li><a href="index.php" style="color: white; text-decoration: none; font-weight: 500;"><?php echo $lang['home'] ?? 'Home'; ?></a></li>

                <?php if (!$is_vendor_dash && !$is_admin_dash): ?>
                    <li><a href="marketplace.php" style="color: white; text-decoration: none;"><?php echo $lang['marketplace'] ?? 'Marketplace'; ?></a></li>
                    <li><a href="electronics.php" style="color: white; text-decoration: none;"><?php echo $lang['electronics'] ?? 'Electronics'; ?></a></li>
                    <li><a href="apartments.php" style="color: white; text-decoration: none;"><?php echo $lang['apartments'] ?? 'Apartments'; ?></a></li>
                    <li><a href="real_estates.php" style="color: white; text-decoration: none;"><?php echo $lang['real_estates'] ?? 'Real Estates'; ?></a></li>
                    <li><a href="other_services.php" style="color: white; text-decoration: none;"><?php echo $lang['other_services'] ?? 'Other Services'; ?></a></li>
                <?php endif; ?>

                <?php if (isset($_SESSION['user_id'])): ?>
                    <li class="account-wrapper">
                        <div class="user-icon" onclick="toggleUserMenu()">
                            <?php echo strtoupper(substr($_SESSION['username'], 0, 1)); ?>
                        </div>
                        <div id="userDropdown" class="account-dropdown">
                            <div class="dropdown-info">
                                <strong><?php echo htmlspecialchars($_SESSION['username']); ?></strong><br>
                                <small style="color: #6c757d; font-weight: 600;"><?php echo isset($_SESSION['role']) ? strtoupper($_SESSION['role']) : 'USER'; ?></small>
                            </div>
                            <a href="profile.php"><?php echo $lang['my_profile'] ?? 'My Profile'; ?></a>
                            
                            <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                <a href="category_manage.php"><?php echo $lang['category_management'] ?? 'Manage Categories'; ?></a>
                                <a href="admin_dashboard.php" style="font-weight: bold; color: #007bff;">⚙️ Admin Dashboard</a>
                            <?php endif; ?>
                            
                            <?php if (isset($_SESSION['role']) && ($_SESSION['role'] === 'vendor' || $_SESSION['role'] === 'admin')): ?>
                                <a href="vendor_dashboard.php" style="font-weight: bold; color: #ff9800;">🏬 Vendor Dashboard</a>
                            <?php endif; ?>
                            
                            <a href="logout.php" style="color: #dc3545; border-top: 1px solid #dee2e6;"><?php echo $lang['logout'] ?? 'Logout'; ?></a>
                        </div>
                    </li>
                <?php else: ?>
                    <li><a href="login.php" style="color: white; text-decoration: none;"><?php echo $lang['login'] ?? 'Login'; ?></a></li>
                    <li><a href="register.php" style="color: white; text-decoration: none;"><?php echo $lang['register'] ?? 'Register'; ?></a></li>
                <?php endif; ?>
            </ul>

            <select onchange="window.location.href = '?lang=' + this.value;" style="padding: 6px 10px; border-radius: 4px; border: 1px solid #444; background: #333; color: white; cursor: pointer;">
                <option value=""><?php echo $lang['select_language'] ?? 'Language'; ?></option>
                <option value="en" <?php echo $_SESSION['lang'] == 'en' ? 'selected' : ''; ?>>English</option>
                <option value="fr" <?php echo $_SESSION['lang'] == 'fr' ? 'selected' : ''; ?>>French</option>
                <option value="rw" <?php echo $_SESSION['lang'] == 'rw' ? 'selected' : ''; ?>>Kinyarwanda</option>
                <option value="sw" <?php echo $_SESSION['lang'] == 'sw' ? 'selected' : ''; ?>>Kiswahili</option>
            </select>
        </nav>
    </header>

    <script>
        function toggleUserMenu() {
            document.getElementById("userDropdown").classList.toggle("show");
        }
        window.onclick = function(event) {
            if (!event.target.matches('.user-icon')) {
                var dropdowns = document.getElementsByClassName("account-dropdown");
                for (var i = 0; i < dropdowns.length; i++) {
                    if (dropdowns[i].classList.contains('show')) dropdowns[i].classList.remove('show');
                }
            }
        }
        <?php if (isset($_SESSION['login_success'])): ?>
            const popup = document.getElementById('welcome-popup');
            popup.style.display = 'block';
            setTimeout(() => { popup.style.display = 'none'; }, 4000);
            <?php unset($_SESSION['login_success']); ?>
        <?php endif; ?>
    </script>
    <main style="min-height: 80px; background: #fdfdfd;">