<?php
// login.php - Logic MUST come before any HTML output.
// Central bootstrap: env -> session config -> session_start -> DB -> functions.
// (This page previously started the session itself after db.php; the order
// is now centralized and deterministic.)
// v2.7: CSRF failures are reported with their TRUE root cause (no_cookie /
// session_lost / session_unavailable / expired / mismatch) instead of a
// blanket "Your session expired" - and the login form is never rendered
// with a dead token when the server session layer is down.
// v2.9: Pi Sign-in (OAuth implicit flow, new Pi Browser ecosystem) - users
// can log in / sign up with their Pi account via the button below; the
// password form stays fully functional for existing accounts.
require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/includes/pi_signin_lib.php';

$error_message = "";

// --- Handle Login Logic ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validate_csrf_token($_POST['csrf_token'])) {
        http_response_code(csrf_failure_http_status());
        $error_message = csrf_failure_user_message();
    } else {
        $username = sanitize_input($_POST['username']);
        $password = (string) ($_POST['password'] ?? '');

        // Generic failure message (no user enumeration; attempts logged server-side).
        $fail = "Invalid username or password.";

        // Fetch user details
        $stmt = $db->prepare("SELECT id, username, password, role, blocked FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {

            if ($user['blocked']) {
                security_log('login_blocked_account', ['username' => $username]);
                $error_message = "Your account has been blocked. Please contact support.";
            } else {
                // Anti session-fixation: fresh session ID after privilege change.
                session_regenerate_id(true);

                // Clear any stale CSRF token / wallet link from the pre-login
                // session; post-login pages issue a fresh token.
                unset($_SESSION['csrf_token'], $_SESSION['csrf_token_time'], $_SESSION['pi_uid']);

                // Success: Set session variables
                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['role'] = $user['role'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['login_success'] = true; // Trigger for the Welcome Pop-up

                security_log('login_success', ['user_id' => (int) $user['id']]);

                // Role-based redirection
                if ($user['role'] === 'admin') {
                    header("Location: admin_dashboard.php");
                    exit;
                } else {
                    header("Location: marketplace.php");
                    exit;
                }
            }
        } else {
            security_log('login_failed', ['username' => $username]);
            $error_message = $fail;
        }
    }
}

// NOW we include the header because we know no redirection is happening
include 'includes/header.php';

// v2.7: never render a login form whose CSRF token cannot possibly validate
// (server session layer down) - show the honest SESSION-STORAGE error.
$sessionLayerOk = nexera_session_is_active() && !defined('NEXERA_SESSION_UNAVAILABLE');
?>

<div style="max-width:450px; margin:50px auto; padding:20px; font-family: Arial, sans-serif;">
    <h2 style="text-align:center; color:Green;">Login to NEXERA</h2>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'success'): ?>
        <div style="background:#d4edda; color:#155724; padding:15px; border-radius:5px; border:1px solid #c3e6cb; margin-bottom:20px; text-align:center;">
            <strong>Registration Successful!</strong><br>Please log in with your credentials.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'login_required'): ?>
        <div style="background:#fff3cd; color:#856404; padding:15px; border-radius:5px; border:1px solid #ffeeba; margin-bottom:20px; text-align:center;">
            <strong>Please log in to continue to checkout.</strong><br>
            Tip: the Pi button below signs you in with one tap.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'signin_failed'): ?>
        <div style="background:#f8d7da; color:#721c24; padding:15px; border-radius:5px; border:1px solid #f5c6cb; margin-bottom:20px; text-align:center;">
            <strong>Pi Sign-in failed.</strong><br><?php echo htmlspecialchars((string) ($_GET['reason'] ?? 'Please try again.'), ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if ($error_message): ?>
        <div style="background:#f8d7da; color:#721c24; padding:15px; border-radius:5px; border:1px solid #f5c6cb; margin-bottom:20px; text-align:center;">
            <?php echo $error_message; ?>
        </div>
    <?php endif; ?>

    <?php if (!$sessionLayerOk): ?>
    <div style="background:#fff; padding:30px; border-radius:8px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); overflow: hidden;">
        <div style='background:#f8d7da; color:#721c24; padding:15px; border-radius:8px; line-height:1.6; text-align:center;'>
            <strong>Login is temporarily unavailable</strong><br>
            The server cannot store sessions right now, so the security token for this form
            cannot be created (nothing you do in the browser will fix this).<br>
            <span style='font-size:12px;'>Server code: <strong>SESSION-STORAGE</strong> &middot;
            the administrator should run <code>db_check.php</code> (Sessions section) and make the
            PHP session directory writable, then reload this page.</span>
        </div>
        <p style="text-align:center; margin-top:20px; font-size:0.9rem;">
            Don't have an account? <a href="register.php" style="color:#1e88e5; text-decoration:none; font-weight:bold;">Register Here</a>
        </p>
    </div>
    <?php else: ?>
    <?php
        // Pi Sign-in (one-tap OAuth login). Renders nothing when disabled.
        // Honors ?return=<relative target> so checkout can send the user
        // straight back after signing in.
        $piSigninReturnTo = (string) ($_GET['return'] ?? '');
        include __DIR__ . '/includes/pi_signin_button.php';
    ?>
    <form method="POST" action="" style="background:#fff; padding:30px; border-radius:8px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); overflow: hidden;">
        <input type="hidden" name="csrf_token" value="<?php echo generate_csrf_token(); ?>">

        <div style="margin-bottom:20px; width: 100%;">
            <label style="display:block; margin-bottom:8px; font-weight:bold; color: #333;"><?php echo $lang['username']; ?>:</label>
            <input type="text" name="username" required
                   style="width:100%; padding:12px; border:1px solid #ccc; border-radius:4px; box-sizing: border-box; display: block;">
        </div>

        <div style="margin-bottom:25px; width: 100%;">
            <label style="display:block; margin-bottom:8px; font-weight:bold; color: #333;"><?php echo $lang['password']; ?>:</label>
            <input type="password" name="password" required
                   style="width:100%; padding:12px; border:1px solid #ccc; border-radius:4px; box-sizing: border-box; display: block;">
        </div>

        <button type="submit" style="width:100%; padding:12px; background:#ff9800; color:#fff; border:none; border-radius:4px; cursor:pointer; font-size:1rem; font-weight:bold; transition: background 0.3s;">
            <?php echo $lang['login']; ?>
        </button>

        <p style="text-align:center; margin-top:20px; font-size:0.9rem;">
            Don't have an account? <a href="register.php" style="color:#1e88e5; text-decoration:none; font-weight:bold;">Register Here</a>
        </p>
    </form>
    <?php endif; ?>
</div>

<?php include 'includes/footer.php'; ?>
