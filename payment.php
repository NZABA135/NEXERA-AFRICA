<?php
/**
 * NEXERA AFRICA - Listing Payment Page (SECURE FLOW)
 * ------------------------------------------------------------------
 * Security changes (UI unchanged):
 *   - Central bootstrap (env -> session -> DB) BEFORE login check.
 *   - The displayed price comes from the DB, and the PAYABLE amount is
 *     returned by the server's `create` action (never from the browser).
 *     The frontend no longer sends an amount to the backend at all.
 *   - Pi SDK sandbox flag comes from the server (no frontend/backend
 *     mode drift).
 *   - All payment API calls carry the X-CSRF-Token header.
 *   - The Pi wallet is linked to the account (ownership validation) via
 *     Pi.authenticate -> action=auth BEFORE createPayment.
 */

require_once __DIR__ . '/config/bootstrap.php';
require_once __DIR__ . '/config/pi.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$listing_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

try {
    $stmt = $db->prepare("SELECT * FROM listings WHERE id = ? AND status = 'active'");
    $stmt->execute([$listing_id]);
    $listing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$listing) {
        die("<div class='container'><div style='background: #fee2e2; padding: 20px; border-radius: 8px; color: #b91c1c;'><h3>Listing not found</h3><p>The listing you're trying to purchase is not available.</p></div></div>");
    }
} catch (Exception $e) {
    error_log('[NEXERA] payment.php listing load failed: ' . $e->getMessage());
    die("<div class='container'><div style='background: #fee2e2; padding: 20px; border-radius: 8px; color: #b91c1c;'><h3>Error</h3><p>The listing could not be loaded. Please try again.</p></div></div>");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Listing - Nexera Africa</title>
    <script src="https://sdk.minepi.com/pi-sdk.js"></script>
    <?php echo csrf_meta_tag(); ?>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f1f5f9; margin: 0; padding: 20px; }
        .container { max-width: 600px; margin: 40px auto; background: white; border-radius: 12px; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1); overflow: hidden; }
        .header { background: #1e293b; color: white; padding: 30px; text-align: center; }
        .header h1 { margin: 0; font-size: 1.8rem; }
        .header p { margin: 5px 0 0 0; opacity: 0.9; }
        .body { padding: 30px; }
        .listing-info { background: #f8fafc; border-radius: 8px; padding: 20px; margin-bottom: 20px; }
        .listing-info h3 { margin: 0 0 15px 0; font-size: 1.2rem; color: #1e293b; }
        .info-row { display: flex; justify-content: space-between; padding: 10px 0; border-bottom: 1px solid #e2e8f0; }
        .info-row:last-child { border-bottom: none; }
        .info-label { color: #64748b; font-weight: 600; }
        .info-value { color: #1e293b; font-weight: 600; }
        .amount-box { background: #fffbeb; border: 2px solid #fbbf24; border-radius: 8px; padding: 20px; margin: 20px 0; text-align: center; }
        .amount-box p { margin: 0; font-size: 0.85rem; color: #b45309; text-transform: uppercase; font-weight: 700; margin-bottom: 10px; }
        .amount { font-size: 2.5rem; font-weight: 800; color: #d97706; margin: 0; }
        .amount span { font-size: 1.5rem; margin-left: 8px; }
        .button { width: 100%; padding: 16px; border: none; border-radius: 8px; font-size: 1rem; font-weight: 700; cursor: pointer; transition: all 0.2s; }
        .button-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; }
        .button-primary:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102, 126, 234, 0.4); }
        .button:disabled { opacity: 0.6; cursor: not-allowed; }
        .status { margin-top: 15px; padding: 15px; border-radius: 8px; font-size: 0.9rem; line-height: 1.5; min-height: 40px; display: flex; align-items: center; }
        .status.info { background: #e0e7ff; border: 1px solid #a5b4fc; color: #3730a3; }
        .status.success { background: #dcfce7; border: 1px solid #86efac; color: #166534; }
        .status.error { background: #fee2e2; border: 1px solid #fca5a5; color: #b91c1c; }
        .status.warn { background: #fef3c7; border: 1px solid #f59e0b; color: #92400e; }
        #piFallbackModal { display: none; position: fixed; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.6); align-items: center; justify-content: center; z-index: 9999; }
        #piFallbackModal > div { background: #fff; border-radius: 12px; padding: 20px; max-width: 420px; width: 90%; text-align: center; }
        #piFallbackModal h3 { margin-top: 0; }
        #piFallbackQr { width: 200px; height: 200px; margin: 12px 0; }
        #piFallbackLink { color: #065f46; word-break: break-word; font-size: 0.9rem; }
    </style>
</head>
<body>
    <div id="piFallbackModal">
        <div>
            <h3>Pi Browser App Required</h3>
            <p>This payment requires the <strong>Pi Browser app</strong>. Download it from the Google Play Store (Android) or Apple App Store (iOS), then return here to pay.</p>
            <img id="piFallbackQr" src="" alt="QR to open in Pi Browser">
            <div style="margin-top: 8px; word-break: break-word; font-size: 0.9rem; color: #065f46;">
                <a id="piFallbackLink" href="#" target="_blank"></a>
            </div>
            <div style="margin-top: 18px; display: flex; gap: 10px; justify-content: center;">
                <button onclick="document.getElementById('piFallbackModal').style.display='none'" style="padding: 10px 14px; border-radius: 8px; border: none; background: #e5e7eb;">Close</button>
                <a href="https://www.pi.network/browser" target="_blank" style="padding: 10px 14px; border-radius: 8px; background: #374151; color: #fff; text-decoration: none;">Get Pi Browser</a>
            </div>
        </div>
    </div>

    <div class="container">
        <div class="header">
            <h1>Complete Purchase</h1>
            <p>Nexera Africa Marketplace</p>
        </div>

        <div class="body">
            <div class="listing-info">
                <h3><?php echo htmlspecialchars($listing['title'] ?? 'Listing'); ?></h3>
                <div class="info-row">
                    <span class="info-label">Description</span>
                    <span class="info-value"><?php echo htmlspecialchars(substr($listing['description'] ?? '', 0, 80)); ?></span>
                </div>
            </div>

            <div class="amount-box">
                <p>Total Price</p>
                <p class="amount"><?php echo number_format($listing['price'] ?? 0, 5); ?> <span>Pi</span></p>
            </div>

            <button class="button button-primary" id="pay-btn" onclick="initiatePayment()">
                Pay with Pi Wallet
            </button>

            <div class="status info" id="status-display">
                Click the button above to begin payment process
            </div>
        </div>
    </div>

    <script>
        // ============== Server-provided security context ==============
        const API_URL    = 'api/pi_payment.php';
        const LISTING_ID = <?php echo (int) $listing_id; ?>;
        const CSRF_TOKEN = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
        const PI_SANDBOX = <?php echo PI_SANDBOX_MODE ? 'true' : 'false'; ?>; // server-driven: no frontend/backend mode drift

        let currentOrderId = null;
        let approvalTimer  = null;

        function piHeaders() {
            return {
                'Content-Type': 'application/json',
                'X-CSRF-Token': CSRF_TOKEN   // CSRF protection for JSON calls
            };
        }

        try {
            // Sandbox flag is SERVER-DRIVEN (matches backend mode exactly).
            Pi.init({ version: "2.0", sandbox: PI_SANDBOX });
        } catch (e) {
            console.error('Pi SDK init failed', e);
        }

        function isPiBrowser() {
            try {
                if (window.Pi && typeof window.Pi.isPiBrowser !== 'undefined' && window.Pi.isPiBrowser) {
                    return true;
                }
                const ua = navigator.userAgent || '';
                if (/Pi Browser|PiBrowser|Pi Wallet|Pi Network/i.test(ua)) return true;
                return !!(window.Pi && typeof window.Pi.createPayment === 'function');
            } catch (e) {
                return false;
            }
        }

        // BOUNDED waits: the Pi SDK script can load in ANY browser, but
        // Pi.authenticate() can only complete inside the real Pi Browser.
        // Outside it the promise may never resolve - every await on a Pi
        // wallet operation is therefore raced against a timeout so the UI
        // can never hang on "Connecting your Pi Wallet..." forever.
        function withPiTimeout(promise, ms, label) {
            return Promise.race([
                promise,
                new Promise(function (_, reject) {
                    setTimeout(function () {
                        reject(new Error(label || 'Pi Wallet operation timed out'));
                    }, ms);
                })
            ]);
        }

        function showFallbackModal() {
            const modal = document.getElementById('piFallbackModal');
            const link  = window.location.href;
            const qr    = document.getElementById('piFallbackQr');
            const a     = document.getElementById('piFallbackLink');
            a.href = link;
            a.textContent = link;
            qr.src = 'https://chart.googleapis.com/chart?cht=qr&chs=300x300&chl=' + encodeURIComponent(link);
            modal.style.display = 'flex';
        }

        function updateStatus(message, type) {
            type = type || 'info';
            const box = document.getElementById('status-display');
            box.textContent = message;
            box.className = 'status ' + type;
        }

        function startApprovalCountdown(seconds) {
            stopApprovalCountdown();
            let remaining = seconds;
            const tick = () => {
                if (remaining <= 0) {
                    updateStatus('Payment window expired. Please restart the purchase.', 'error');
                    const btn = document.getElementById('pay-btn');
                    if (btn) { btn.disabled = false; btn.textContent = 'Pay with Pi Wallet'; }
                    return;
                }
                updateStatus('Awaiting your approval in the Pi Wallet. Time remaining: ' + remaining + 's', 'warn');
                remaining -= 1;
            };
            tick();
            approvalTimer = setInterval(tick, 1000);
        }
        function stopApprovalCountdown() {
            if (approvalTimer) { clearInterval(approvalTimer); approvalTimer = null; }
        }

        async function linkPiWallet() {
            // SECURITY: Pi.authenticate returns an accessToken that the BACKEND
            // verifies with the Pi API (action=auth) before linking the wallet
            // to this account. Payment ownership checks rely on this link.
            const scopes = ['username', 'payments'];
            const auth = await Pi.authenticate(scopes, onIncompletePaymentFound);
            const res = await fetch(API_URL + '?action=auth', {
                method: 'POST',
                headers: piHeaders(),
                credentials: 'same-origin',
                body: JSON.stringify({ accessToken: auth.accessToken })
            });
            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.error || 'Pi wallet verification failed');
            }
            return auth;
        }

        async function initiatePayment() {
            const btn = document.getElementById('pay-btn');
            btn.disabled = true;
            btn.textContent = 'Processing...';

            if (!isPiBrowser()) {
                btn.disabled = false;
                btn.textContent = 'Pay with Pi Wallet';
                showFallbackModal();
                return;
            }

            try {
                // Step 1: link/verify the Pi wallet for payment ownership.
                updateStatus('Connecting your Pi Wallet...', 'info');
                await withPiTimeout(linkPiWallet(), 45000,
                    'Pi Wallet connection timed out. Open this page inside the Pi Browser app to pay.');

                // Step 2: create the order SERVER-SIDE. The server loads the
                // authoritative price from the database; no amount is sent
                // from the browser (price manipulation impossible).
                updateStatus('Creating order...', 'info');
                const createRes = await fetch(API_URL + '?action=create', {
                    method: 'POST',
                    headers: piHeaders(),
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        item_type: 'listing',
                        item_id: LISTING_ID,
                        metadata: { listing_id: LISTING_ID }
                    })
                });
                if (!createRes.ok) {
                    const err = await createRes.json().catch(() => ({}));
                    throw new Error(err.error || 'Failed to create order');
                }
                const createData = await createRes.json();
                if (!createData.orderId) throw new Error('No order ID returned');
                currentOrderId = createData.orderId;
                // SERVER-AUTHORITATIVE amount: this is what Pi will charge.
                const serverAmount = createData.amount;

                updateStatus('Order created. Opening Pi Wallet...', 'info');
                startApprovalCountdown(createData.approvalWindowSeconds || 180);

                // Step 3: Pi payment using the server-approved amount.
                await Pi.createPayment({
                    amount: serverAmount,
                    memo: createData.memo || 'Purchase',
                    metadata: { orderId: currentOrderId, listing_id: LISTING_ID }
                }, {
                    onReadyForServerApproval: async (paymentId) => {
                        stopApprovalCountdown();
                        await handleApproval(paymentId);
                    },
                    onReadyForServerCompletion: async (paymentId, txid) => {
                        await handleCompletion(paymentId, txid);
                    },
                    onCancel: (paymentId) => {
                        stopApprovalCountdown();
                        updateStatus('Payment cancelled', 'error');
                        const b = document.getElementById('pay-btn');
                        if (b) { b.disabled = false; b.textContent = 'Pay with Pi Wallet'; }
                        fetch(API_URL + '?action=cancel', {
                            method: 'POST',
                            headers: piHeaders(),
                            credentials: 'same-origin',
                            body: JSON.stringify({ paymentId: paymentId, orderId: currentOrderId })
                        }).catch(() => {});
                    },
                    onError: (error) => {
                        stopApprovalCountdown();
                        updateStatus('Payment error: ' + (error.message || error), 'error');
                        const b = document.getElementById('pay-btn');
                        if (b) { b.disabled = false; b.textContent = 'Pay with Pi Wallet'; }
                    }
                });
            } catch (error) {
                stopApprovalCountdown();
                updateStatus('Error: ' + (error.message || error), 'error');
                btn.disabled = false;
                btn.textContent = 'Pay with Pi Wallet';
            }
        }

        async function handleApproval(paymentId) {
            try {
                updateStatus('Approving payment...', 'info');
                const res = await fetch(API_URL + '?action=approve', {
                    method: 'POST',
                    headers: piHeaders(),
                    credentials: 'same-origin',
                    body: JSON.stringify({ paymentId: paymentId, orderId: currentOrderId })
                });
                if (!res.ok) {
                    const err = await res.json().catch(() => ({}));
                    throw new Error(err.error || 'Approval failed');
                }
                updateStatus('Payment approved. Waiting for blockchain confirmation...', 'success');
                return await res.json();
            } catch (error) {
                updateStatus('Approval failed: ' + (error.message || error), 'error');
                throw error;
            }
        }

        async function handleCompletion(paymentId, txid) {
            try {
                updateStatus('Finalizing payment...', 'info');
                const res = await fetch(API_URL + '?action=complete', {
                    method: 'POST',
                    headers: piHeaders(),
                    credentials: 'same-origin',
                    body: JSON.stringify({ paymentId: paymentId, txid: txid, orderId: currentOrderId })
                });
                if (!res.ok) {
                    const err = await res.json().catch(() => ({}));
                    throw new Error(err.error || 'Completion failed');
                }
                updateStatus('Payment completed! Order ID: ' + currentOrderId, 'success');
                const btn = document.getElementById('pay-btn');
                if (btn) { btn.disabled = true; btn.textContent = 'Payment Complete'; }
                setTimeout(() => { window.location.href = 'order_success.php'; }, 1500);
                return await res.json();
            } catch (error) {
                updateStatus('Completion failed: ' + (error.message || error), 'error');
                throw error;
            }
        }

        async function onIncompletePaymentFound(payment) {
            try {
                await fetch(API_URL + '?action=incomplete', {
                    method: 'POST',
                    headers: piHeaders(),
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        paymentId: payment.identifier,
                        transaction: payment.transaction || { txid: null }
                    })
                });
            } catch (e) {
                console.warn('[Pi] Incomplete callback failed:', e);
            }
        }
    </script>
</body>
</html>
