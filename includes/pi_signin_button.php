<?php
/**
 * NEXERA AFRICA - "Sign in with Pi" button (new Pi Browser ecosystem)
 * ==================================================================
 * Reusable OAuth implicit-flow launcher. Include it from any page that has
 * already loaded config/bootstrap.php, e.g.:
 *
 *     $piSigninLabel    = 'Sign in with Pi';   // optional
 *     $piSigninReturnTo = $_GET['return'] ?? ''; // optional
 *     include __DIR__ . '/pi_signin_button.php';
 *
 * What it does:
 *   - Issues a single-use, session-bound OAuth state (CSRF protection) and
 *     embeds the public sign-in configuration for the click handler.
 *   - Renders a branded button that redirects the browser to
 *     https://accounts.pinet.com/oauth/authorize (response_type=token).
 *   - Pi redirects back to pi_signin_callback.php, which finishes the
 *     login server-side (token verified via /v2/me).
 *   - Renders nothing (no button, no state) when Pi Sign-in is disabled.
 * ==================================================================
 */

if (!defined('NEXERA_BOOTSTRAP_LOADED')) {
    // Safety: the parent page must boot the app first.
    require_once __DIR__ . '/../config/bootstrap.php';
}
require_once __DIR__ . '/pi_signin_lib.php';

if (!pi_signin_enabled()) {
    return; // disabled: render nothing
}

$piSigninLabel    = (string) ($piSigninLabel ?? 'Sign in with Pi');
$piSigninReturnTo = pi_signin_issue_state((string) ($piSigninReturnTo ?? ''));

$piSigninCfg = [
    'clientId'     => PI_OAUTH_CLIENT_ID,
    'redirectUri'  => pi_signin_redirect_uri(),
    'scopes'       => pi_signin_scopes(),
    'authorizeUrl' => pi_signin_authorize_url(),
    'state'        => $piSigninReturnTo,
];
?>
<div style="margin-bottom:18px; text-align:center;">
    <button type="button" id="pi-signin-btn" onclick="nexeraPiSignin(event)"
            style="width:100%; padding:14px; background:linear-gradient(135deg,#7d3cb5,#5b2d91); color:#fff; border:none; border-radius:8px; cursor:pointer; font-size:1.05rem; font-weight:bold; box-shadow:0 4px 12px rgba(109,40,217,0.35); transition: filter 0.3s;">
        &#960; <?php echo htmlspecialchars($piSigninLabel, ENT_QUOTES, 'UTF-8'); ?>
    </button>
    <script id="pi-signin-cfg" type="application/json"><?php echo json_encode($piSigninCfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
</div>
<div style="display:flex; align-items:center; gap:10px; margin-bottom:18px; color:#999; font-size:0.85rem;">
    <span style="flex:1; height:1px; background:#ddd;"></span>
    or continue with username &amp; password
    <span style="flex:1; height:1px; background:#ddd;"></span>
</div>
<script>
    function nexeraPiSignin(ev) {
        if (ev) { ev.preventDefault(); }
        try {
            var raw = document.getElementById('pi-signin-cfg').textContent;
            var cfg = JSON.parse(raw);

            // Official guide: carry the state through sessionStorage so the
            // callback page can re-verify it client-side as well. The server
            // keeps its own authoritative copy in the PHP session.
            try { sessionStorage.setItem('pi_oauth_state', cfg.state); } catch (e) {}

            var url = new URL(cfg.authorizeUrl);
            url.searchParams.set('response_type', 'token');
            url.searchParams.set('client_id', cfg.clientId);
            url.searchParams.set('redirect_uri', cfg.redirectUri);
            url.searchParams.set('scope', cfg.scopes.join(' '));
            url.searchParams.set('state', cfg.state);
            window.location.assign(url.toString());
        } catch (e) {
            alert('Pi Sign-in is temporarily unavailable. Please try the username login.');
        }
    }
</script>
