<?php
/**
 * NEXERA AFRICA - Pi Sign-in OAuth Callback (redirect URI target)
 * ==================================================================
 * Register EXACTLY this URL as a Redirect URI in the Pi Developer Portal:
 *
 *      https://nexeraafrica.com/pi_signin_callback.php
 *
 * Pi returns from the consent screen with the result in the URL FRAGMENT
 * (the part after '#'), e.g.:
 *
 *   success: #access_token=...&token_type=Bearer&expires_in=3600&state=...
 *   failure: #error=access_denied&state=...
 *
 * Fragments are never sent to PHP by the browser, so JavaScript on this
 * page parses them, re-verifies the state against the value the login
 * page stored in sessionStorage (official docs requirement - the PHP
 * session check on the verify endpoint remains the authoritative one),
 * then POSTs the access token to api/pi_signin.php?action=verify.
 * The server verifies the token against /v2/me, opens/creates the
 * account and returns the post-login redirect target.
 *
 * The token is wiped from the address bar (history.replaceState) as the
 * official guide requires, and no tokens are ever written to this page's
 * HTML.
 * ==================================================================
 */

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/includes/pi_signin_lib.php';

$enabled    = pi_signin_enabled();
$verifyUrl  = 'api/pi_signin.php?action=verify';
$loginUrl   = 'login.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nexera Africa - Signing in with Pi</title>
    <meta name="robots" content="noindex, nofollow">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            display: flex; align-items: center; justify-content: center; padding: 20px; color: #fff;
        }
        .card {
            width: 100%; max-width: 430px; background: #1e293b; border-radius: 16px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.4); border: 1px solid #334155; padding: 36px 30px; text-align: center;
        }
        .logo { font-size: 1.4rem; font-weight: 800; letter-spacing: 1px; color: #f59e0b; margin-bottom: 4px; }
        .sub { color: #94a3b8; font-size: 0.9rem; margin-bottom: 28px; }
        .spinner {
            width: 46px; height: 46px; margin: 6px auto 18px auto; border-radius: 50%;
            border: 4px solid #334155; border-top-color: #f59e0b; animation: spin 0.9s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        .msg { color: #cbd5e1; font-size: 0.95rem; line-height: 1.6; }
        .msg.error { color: #fca5a5; }
        .msg.success { color: #86efac; }
        .actions { margin-top: 26px; }
        .btn {
            display: inline-block; padding: 12px 26px; border-radius: 10px; text-decoration: none;
            font-weight: bold; font-size: 0.95rem; border: none; cursor: pointer;
        }
        .btn-orange { background: #ff9800; color: #fff; }
        .btn-orange:hover { background: #fb8c00; }
        .hidden { display: none; }
    </style>
</head>
<body>
    <div class="card">
        <div class="logo">NEXERA AFRICA</div>
        <div class="sub">Pi Sign-in</div>

        <?php if (!$enabled): ?>
            <div class="msg error">
                <strong>Pi Sign-in is not available.</strong><br>
                The deployment owner has not enabled it yet (PI_OAUTH_CLIENT_ID / PI_SIGNIN_ENABLED in .env).
            </div>
            <div class="actions">
                <a class="btn btn-orange" href="<?php echo htmlspecialchars($loginUrl); ?>">Back to login</a>
            </div>
        <?php else: ?>
            <div id="pi-cb-spin" class="spinner"></div>
            <div id="pi-cb-msg" class="msg">Finishing sign-in with Pi...</div>
            <div class="actions">
                <a id="pi-cb-login" class="btn btn-orange hidden" href="<?php echo htmlspecialchars($loginUrl); ?>">Back to login</a>
            </div>

            <noscript>
                <div class="msg error">
                    JavaScript is required to finish Pi Sign-in (the Pi access token
                    arrives in the URL fragment, which only JavaScript can read).
                </div>
            </noscript>
        <?php endif; ?>
    </div>

<?php if ($enabled): ?>
    <script>
        (function () {
            var VERIFY_URL = <?php echo json_encode($verifyUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
            var spin  = document.getElementById('pi-cb-spin');
            var msg   = document.getElementById('pi-cb-msg');
            var login = document.getElementById('pi-cb-login');

            function show(text, cls) {
                if (msg) { msg.innerHTML = text; msg.className = 'msg ' + (cls || ''); }
                if (spin) { spin.className = (cls === 'error' || cls === 'success') ? 'hidden' : 'spinner'; }
                if (login && cls === 'error') { login.classList.remove('hidden'); }
            }

            // 1) Parse the OAuth result from the URL fragment (never sent to PHP).
            var params = new URLSearchParams(window.location.hash.slice(1));
            var state  = params.get('state') || '';
            var error  = params.get('error') || '';

            // 2) Client-side state check per the official Pi Sign-in guide:
            //    compare against the value the login page stored in sessionStorage.
            var expectedState = null;
            try { expectedState = sessionStorage.getItem('pi_oauth_state'); } catch (e) {}
            try { sessionStorage.removeItem('pi_oauth_state'); } catch (e) {}
            if (expectedState && state && expectedState !== state) {
                show('<strong>Sign-in aborted.</strong><br>State mismatch - possible CSRF. '
                    + 'Please start the sign-in again.', 'error');
                return;
            }

            // 3) Pi-reported failures (user declined, timeout, ...).
            if (error) {
                var human = {
                    'access_denied': 'You declined the sign-in on the consent screen.',
                    'expired':       'The sign-in request expired. Please try again.',
                    'cancelled':     'The sign-in was cancelled.',
                    'server_error':  'Pi had a temporary problem. Please try again.'
                };
                show('<strong>Pi Sign-in failed.</strong><br>'
                    + (human[error] || ('Pi returned: ' + error)), 'error');
                history.replaceState(null, '', window.location.pathname);
                return;
            }

            var accessToken = params.get('access_token') || '';
            if (!accessToken) {
                show('<strong>Invalid sign-in link.</strong><br>No Pi access token was returned. '
                    + 'Please start the sign-in again from the login page.', 'error');
                return;
            }

            // 4) Hand the token to our server for verification + session minting.
            //    (PHP cannot see the fragment, so the browser forwards it once.)
            fetch(VERIFY_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ accessToken: accessToken, state: state })
            })
            .then(function (res) {
                return res.json().catch(function () { throw new Error('Server error (HTTP ' + res.status + ')'); })
                    .then(function (data) { return { ok: res.ok, data: data }; });
            })
            .then(function (r) {
                if (!r.ok || r.data.status !== 'ok') {
                    throw new Error(r.data.error || 'Verification failed.');
                }
                show('Welcome, <strong>@' + (r.data.pi || r.data.username || 'pioneer') + '</strong>! Redirecting...', 'success');
                // 5) Wipe the token from the URL, then continue to the destination.
                history.replaceState(null, '', window.location.pathname);
                var target = r.data.redirect || 'marketplace.php';
                window.location.replace(target);
            })
            .catch(function (err) {
                console.error('[Pi Sign-in]', err);
                show('<strong>Sign-in failed.</strong><br>' + (err.message || err), 'error');
                history.replaceState(null, '', window.location.pathname);
            });
        })();
    </script>
<?php endif; ?>
</body>
</html>
