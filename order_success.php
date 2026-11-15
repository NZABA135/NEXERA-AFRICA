<?php
/**
 * NEXERA AFRICA - Order Success Page
 * ------------------------------------------------------------------
 * Previously this file included a non-existent includes/db.php (fatal error)
 * and contained a placeholder Pi API key. It now works properly: it requires
 * login and displays the user's most recent PAID order straight from the
 * authoritative SQLite records (never from frontend state).
 */

require_once __DIR__ . '/config/bootstrap.php';
require_login();

$recentOrder = null;
try {
    $stmt = $db->prepare(
        "SELECT o.*, l.title AS listing_title
           FROM orders o
           LEFT JOIN pi_payments p ON p.order_id = o.pi_payment_id
           LEFT JOIN listings l ON l.id = o.listing_id AND p.item_type = 'listing'
          WHERE o.user_id = ? AND o.status = 'paid'
          ORDER BY o.created_at DESC, o.id DESC
          LIMIT 1"
    );
    $stmt->execute([(int) $_SESSION['user_id']]);
    $recentOrder = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[NEXERA] order_success query failed: ' . $e->getMessage());
}

include 'includes/header.php';
?>

<div style="max-width: 620px; margin: 40px auto; font-family: Arial, sans-serif; padding: 20px;">
    <div style="background: #fff; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); overflow: hidden;">
        <div style="background: #16a34a; color: #fff; padding: 28px; text-align: center;">
            <h1 style="margin: 0; font-size: 1.6rem;">✅ Payment Successful</h1>
            <p style="margin: 6px 0 0 0; opacity: .9;">Thank you for your purchase on Nexera Africa</p>
        </div>

        <div style="padding: 28px;">
            <?php if ($recentOrder): ?>
                <div style="background: #f8fafc; border-radius: 8px; padding: 18px; margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e2e8f0;">
                        <span style="color: #64748b; font-weight: 600;">Order</span>
                        <code style="font-size: .85rem;"><?php echo htmlspecialchars($recentOrder['pi_payment_id'] ?? $recentOrder['id']); ?></code>
                    </div>
                    <?php if (!empty($recentOrder['listing_title'])): ?>
                    <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e2e8f0;">
                        <span style="color: #64748b; font-weight: 600;">Item</span>
                        <span style="font-weight: 600;"><?php echo htmlspecialchars($recentOrder['listing_title']); ?></span>
                    </div>
                    <?php endif; ?>
                    <div style="display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e2e8f0;">
                        <span style="color: #64748b; font-weight: 600;">Amount</span>
                        <span style="font-weight: 700; color: #d97706;"><?php echo number_format((float) $recentOrder['amount'], 5); ?> π</span>
                    </div>
                    <?php if (!empty($recentOrder['txid'])): ?>
                    <div style="display: flex; justify-content: space-between; padding: 8px 0;">
                        <span style="color: #64748b; font-weight: 600;">Transaction</span>
                        <code style="font-size: .78rem;"><?php echo htmlspecialchars(substr($recentOrder['txid'], 0, 18)); ?>…</code>
                    </div>
                    <?php endif; ?>
                </div>
                <p style="color: #475569; font-size: .92rem; line-height: 1.6;">
                    Your payment has been verified by the Pi Network and recorded. The seller has been notified of your order.
                </p>
            <?php else: ?>
                <p style="color: #475569; text-align: center; padding: 20px 0;">
                    No completed order was found for your account yet.
                </p>
            <?php endif; ?>

            <div style="text-align: center; margin-top: 18px;">
                <a href="marketplace.php" style="display: inline-block; background: #ff9800; color: #fff; padding: 12px 26px; border-radius: 8px; text-decoration: none; font-weight: bold;">Continue Shopping</a>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
