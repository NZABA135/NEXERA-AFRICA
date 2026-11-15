<?php
/**
 * NEXERA AFRICA - Registration System (SQLite)
 * ------------------------------------------------------------------
 * CSRF FIX: this page previously called session_start() BEFORE loading
 * config/db.php, which bypassed the central session cookie configuration
 * and produced "Security violation: Invalid CSRF token." The session is
 * now started exclusively by the central bootstrap (config/session.php)
 * loaded through config/bootstrap.php, in the correct order:
 *     env -> session config -> session_start -> DB -> functions -> page.
 *
 * SECURITY FIX: self-registration as "admin" is no longer possible.
 * The admin role can only be chosen when the deployment owner has set
 * ADMIN_REG_KEY in .env AND the registrant supplies that key. Regular
 * admins are created with tools/create_admin.php (CLI).
 *
 * v2.7 - SESSION/CSRF LIFECYCLE CONTRACT (Pi Browser registration fix):
 *   1. GET  renders the form exactly ONCE per load with the token that is
 *      stored in the session; the token is NOT regenerated between the
 *      page load and the POST, and the session is never destroyed or
 *      recreated during registration.
 *   2. POST verifies the submitted token against the SAME session with
 *      hash_equals() (central validate_csrf_token).
 *   3. A failed verification is reported with its TRUE root cause
 *      (no_cookie / session_lost / session_unavailable / expired /
 *      mismatch) instead of a blanket "session expired" message - a
 *      normal Pi Browser submission is never misreported as expired.
 *   4. If the server session layer is down, the form is NOT rendered with
 *      a dead token: the page shows the honest SESSION-STORAGE error.
 */

require_once __DIR__ . '/config/bootstrap.php';

// 1. Load language BEFORE registration logic
$current_lang = $_SESSION['lang'] ?? 'en';
$lang_file = __DIR__ . "/languages/lang_{$current_lang}.php";

if (file_exists($lang_file)) {
    include $lang_file;
} else {
    $lang = [];
}

define('MAX_ADMINS', 3);
$message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF Validation (central implementation, constant-time compare).
    // v2.7: a failure renders the HONEST cause (see csrf_failure_user_message)
    // with the matching HTTP status - 503 when the server session layer is
    // down, 403 for genuine verification failures.
    if (!csrf_require_post()) {
        http_response_code(csrf_failure_http_status());
        $message = nexera_csrf_error_block();
    } elseif ($_POST['password'] !== $_POST['confirm_password']) {
        $err_pass = $lang['error_pass_match'] ?? 'Passwords do not match!';
        $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_pass</div>";
    } elseif (!isset($_POST['accept_terms']) || $_POST['accept_terms'] !== '1') {
        $err_terms = $lang['error_terms'] ?? 'Please accept the Terms.';
        $message = "<div style='background:#fff3cd; color:#856404; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_terms</div>";
    } else {
        // Sanitize Input
        $username = sanitize_input($_POST['username']);
        $email    = sanitize_input($_POST['email']);
        $phone    = sanitize_input($_POST['phone']);
        $role     = sanitize_input($_POST['role']);
        $hashed_password = password_hash($_POST['password'], PASSWORD_BCRYPT);

        // ---- Admin self-registration guard -------------------------------
        $adminRegKey = (string) env('ADMIN_REG_KEY', '');
        if ($role === 'admin') {
            $providedKey = (string) ($_POST['admin_key'] ?? '');
            if ($adminRegKey === '' || $providedKey === '' || !hash_equals($adminRegKey, $providedKey)) {
                security_log('register_admin_key_rejected', ['username' => $username]);
                $err_limit = $lang['error_admin_limit'] ?? 'Administrator registration is not permitted.';
                $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_limit</div>";
                $role = null;
            }
        }

        // Allowed roles for public self-service registration
        if ($role !== null && !in_array($role, ['user', 'vendor', 'admin'], true)) {
            $role = 'user';
        }

        // Admin Limit Check
        if ($role === 'admin') {
            $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin'");
            $stmt->execute();
            if ($stmt->fetchColumn() >= MAX_ADMINS) {
                $err_limit = $lang['error_admin_limit'] ?? 'Administrator limit reached.';
                $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_limit</div>";
                $role = null;
            }
        }

        if ($role) {
            // v2.3: registration writes to SQLite - refuse honestly when the
            // database is read-only instead of failing with a raw PDO error.
            if (!nexera_db_require_writable('registration')) {
                $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>"
                    . htmlspecialchars(nexera_db_unavailable_note()) . "</div>";
            } else {
            try {
                // Check if email exists
                $check_stmt = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                $check_stmt->execute([$email]);

                if ($check_stmt->fetch()) {
                    $err_exists = $lang['error_email_exists'] ?? 'Email already registered.';
                    $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_exists</div>";
                } else {
                    // Insert into users table (Verified set to 1 by default for now)
                    $insert = $db->prepare("INSERT INTO users (username, email, phone, password, role, verified) VALUES (?, ?, ?, ?, ?, 1)");
                    if ($insert->execute([$username, $email, $phone, $hashed_password, $role])) {
                        security_log('register_success', ['username' => $username, 'role' => $role]);
                        header('Location: login.php?msg=success');
                        exit;
                    }
                }
            } catch (PDOException $e) {
                // Details go to the server log only - never shown to users.
                error_log('[NEXERA] registration DB error: ' . $e->getMessage());
                security_log('register_db_error', ['username' => $username]);
                $err_db = $lang['error_db'] ?? 'A temporary error occurred. Please try again.';
                $message = "<div style='background:#f8d7da; color:#721c24; padding:10px; border-radius:5px; margin-bottom:15px; text-align:center;'>$err_db</div>";
            }
            }
        }
    }
}

// Admin self-registration is only offered when the deployment owner has
// configured an admin registration key in .env (ADMIN_REG_KEY=...).
$adminRegEnabled = ((string) env('ADMIN_REG_KEY', '')) !== '';

// v2.7: never render a form whose token cannot possibly validate. If the
// server session layer could not start (storage problem), the CSRF token
// would exist only for THIS request and the submission would always fail -
// the old behavior silently produced "session expired" on every attempt.
// Instead the page states the real problem and how to fix it.
$sessionLayerOk = nexera_session_is_active() && !defined('NEXERA_SESSION_UNAVAILABLE');

$current_token = $sessionLayerOk ? generate_csrf_token() : '';
include 'includes/header.php';
?>

<style>
    .reg-page-wrapper { width: 100%; min-height: 100vh; padding: 60px 15px 100px 15px; background: #f0f2f5; display: flex; justify-content: center; align-items: flex-start; box-sizing: border-box; }
    .reg-card { width: 100%; max-width: 500px; background: #fff; padding: 35px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); box-sizing: border-box; }
    .reg-title { text-align: center; margin: 0 0 10px 0; color: #222; font-size: 28px; font-weight: 800; }
    .reg-subtitle { text-align: center; color: #777; margin-bottom: 25px; font-size: 14px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #444; }
    .form-group input, .form-group select { width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 8px; box-sizing: border-box; }
    .terms-container { background: #f9f9f9; border: 1px solid #eee; padding: 15px; border-radius: 8px; max-height: 120px; overflow-y: auto; font-size: 12px; color: #666; line-height: 1.6; margin-bottom: 15px; }
    .terms-row { display: flex; align-items: flex-start; gap: 10px; margin: 20px 0; cursor: pointer; }
    .terms-row input { width: 18px; height: 18px; flex-shrink: 0; margin-top: 2px; }
    .terms-text { font-size: 13px; color: #555; line-height: 1.4; }
    .btn-submit { width: 100%; padding: 15px; background: #FF9800; color: #fff; border: none; border-radius: 8px; font-size: 18px; font-weight: bold; cursor: pointer; margin-bottom: 15px; }
    .login-footer { text-align: center; margin-top: 15px; font-size: 14px; color: #666; display: block; }
    .login-footer a { color: #FF9800; text-decoration: none; font-weight: bold; }
</style>

<div class="reg-page-wrapper">
    <div class="reg-card">
        <h1 class="reg-title">NEXERA AFRICA</h1>
        <p class="reg-subtitle"><?php echo $lang['join_ecosystem'] ?? 'Join our Pi-powered digital ecosystem'; ?></p>

        <?php echo $message; ?>

        <?php if (!$sessionLayerOk): ?>
        <div style='background:#f8d7da; color:#721c24; padding:15px; border-radius:8px; line-height:1.6; text-align:center;'>
            <strong>Registration is temporarily unavailable</strong><br>
            The server cannot store sessions right now, so the security token for this form
            cannot be created (nothing you do in the browser will fix this).<br>
            <span style='font-size:12px;'>Server code: <strong>SESSION-STORAGE</strong> &middot;
            the administrator should run <code>db_check.php</code> (Sessions section) and make the
            PHP session directory writable, then reload this page.</span>
        </div>
        <?php else: ?>

        <?php
        // v2.9: Pi Sign-up (one-tap OAuth account creation, new Pi Browser
        // ecosystem). A Pi pioneer who signs this way gets an account keyed
        // on their app-specific Pi uid instantly - no form needed. Renders
        // nothing when Pi Sign-in is disabled.
        $piSigninLabel    = 'Sign up instantly with Pi';
        $piSigninReturnTo = (string) ($_GET['return'] ?? '');
        include __DIR__ . '/includes/pi_signin_button.php';
        ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $current_token; ?>">

            <div class="form-group">
                <label><?php echo $lang['full_name'] ?? 'Full Name'; ?></label>
                <input type="text" name="username" required>
            </div>

            <div class="form-group">
                <label><?php echo $lang['email'] ?? 'Email Address'; ?></label>
                <input type="email" name="email" required>
            </div>

            <div class="form-group">
                <label><?php echo $lang['phone'] ?? 'Phone Number'; ?></label>
                <input type="text" name="phone" required>
            </div>

            <div class="form-group">
                <label><?php echo $lang['password'] ?? 'Password'; ?></label>
                <input type="password" name="password" required>
            </div>

            <div class="form-group">
                <label><?php echo $lang['confirm_password'] ?? 'Confirm Password'; ?></label>
                <input type="password" name="confirm_password" required>
            </div>

            <div class="form-group">
                <label><?php echo $lang['account_type'] ?? 'Account Type'; ?></label>
                <select name="role" id="role-select" onchange="toggleAdminKey()">
                    <option value="user"><?php echo $lang['normal_user'] ?? 'User'; ?></option>
                    <option value="vendor"><?php echo $lang['vendor'] ?? 'Vendor'; ?></option>
                    <?php if ($adminRegEnabled): ?>
                    <option value="admin"><?php echo $lang['admin'] ?? 'Admin'; ?></option>
                    <?php endif; ?>
                </select>
            </div>

            <?php if ($adminRegEnabled): ?>
            <div class="form-group" id="admin-key-group" style="display:none;">
                <label>Administrator Registration Key</label>
                <input type="password" name="admin_key" autocomplete="off" placeholder="Provided by the deployment owner">
            </div>
            <?php endif; ?>

            <div class="terms-container">
                <strong><?php echo $lang['terms_title'] ?? 'Terms & Conditions'; ?></strong><br>
                <?php echo $lang['terms_body'] ?? 'Please agree to the terms.'; ?><br><br>
                <strong><?php echo $lang['products_listing'] ?? 'Rules'; ?></strong><br>
                <?php echo $lang['products_listing_body'] ?? 'No fraudulent behavior.'; ?>
            </div>

            <label class="terms-row">
                <input type="checkbox" name="accept_terms" value="1" required>
                <span class="terms-text"><?php echo $lang['accept_checkbox'] ?? 'I agree to the terms'; ?></span>
            </label>

            <button type="submit" class="btn-submit"><?php echo $lang['register_now'] ?? 'Register Now'; ?></button>
            
            <div class="login-footer">
                <?php echo $lang['already_have_account'] ?? 'Have an account?'; ?>
                <a href="login.php"><?php echo $lang['login_here'] ?? 'Login'; ?></a>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<script>
    function toggleAdminKey() {
        var group = document.getElementById('admin-key-group');
        var select = document.getElementById('role-select');
        if (group && select) {
            group.style.display = (select.value === 'admin') ? 'block' : 'none';
        }
    }
</script>

<?php include 'includes/footer.php'; ?>
