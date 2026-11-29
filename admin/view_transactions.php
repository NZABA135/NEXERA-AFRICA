<?php
/**
 * NEXERA AFRICA - View Transactions (SQLite)
 * ------------------------------------------------------------------
 * Admin page showing all Pi payment transactions from the AUTHORITATIVE
 * pi_payments table (server-verified states only - the admin panel can
 * never show "paid" based on frontend claims).
 * SECURITY: admin-only (role re-verified in the DB).
 */

// SECURITY: authorize BEFORE any output (header include) so redirects work.
require_once dirname(__DIR__) . '/includes/functions.php';
require_admin();
include '../includes/header.php';

// Query pi_payments joined with users (app account) and the item title
try {
    $stmt = $db->query("
        SELECT
            p.id, p.order_id, p.payment_id, p.user_uid, p.user_id,
            p.item_type, p.item_id, p.amount, p.txid, p.status, p.mode,
            p.created_at, p.updated_at,
            u.username AS buyer,
            pr.title   AS product_title,
            l.title    AS listing_title
        FROM pi_payments p
        LEFT JOIN users u ON u.id = p.user_id
        LEFT JOIN products pr ON p.item_type = 'product' AND pr.id = p.item_id
        LEFT JOIN listings l ON p.item_type = 'listing' AND l.id = p.item_id
        ORDER BY p.created_at DESC
        LIMIT 100
    ");
    $transactions = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('[NEXERA] view_transactions query failed: ' . $e->getMessage());
    $transactions = [];
    $error_msg = 'Transactions could not be loaded. The administrator has been notified.';
}

// Also surface paid orders (authoritative order state)
$paid_orders = [];
try {
    $orders_stmt = $db->query("
        SELECT o.*, u.username AS buyer
          FROM orders o
          LEFT JOIN users u ON u.id = o.user_id
         WHERE o.status = 'paid'
         ORDER BY o.created_at DESC
         LIMIT 25
    ");
    $paid_orders = $orders_stmt->fetchAll();
} catch (Throwable $e) {
    error_log('[NEXERA] view_transactions orders query failed: ' . $e->getMessage());
}
?>
<style>
    .tx-table { width: 100%; border-collapse: collapse; margin-top: 20px; font-size: 0.9rem; }
    .tx-table th { background: #f1f5f9; padding: 12px; text-align: left; border-bottom: 2px solid #cbd5e1; }
    .tx-table td { padding: 12px; border-bottom: 1px solid #e5e7eb; }
</style>

<h1><?php echo $lang['view_transactions'] ?? 'Payment Transactions'; ?></h1>

<?php if (isset($error_msg)): ?>
<div style="background:#fee2e2; color:#b91c1c; padding:15px; border-radius:8px; margin-bottom:20px;">
    <?php echo htmlspecialchars($error_msg); ?>
</div>
<?php endif; ?>

<?php if (!empty($transactions)): ?>
<div style="overflow-x:auto;">
<table class="tx-table">
    <tr>
        <th>Order ID</th>
        <th>Buyer</th>
        <th>Item</th>
        <th>Amount (Pi)</th>
        <th>Status</th>
        <th>Mode</th>
        <th>TxID</th>
        <th><?php echo $lang['created_at'] ?? 'Created'; ?></th>
    </tr>
    <?php foreach ($transactions as $tx): ?>
        <tr>
            <td>
                <code style="font-size:0.8rem;"><?php echo htmlspecialchars($tx['order_id'] ?? 'N/A'); ?></code>
            </td>
            <td>
                <?php if (!empty($tx['buyer'])): ?>
                    <?php echo htmlspecialchars($tx['buyer']); ?>
                <?php elseif (!empty($tx['user_uid'])): ?>
                    <code style="font-size:0.75rem;" title="Pi wallet identity (legacy record)"><?php echo htmlspecialchars(substr($tx['user_uid'], 0, 8)); ?>…</code>
                <?php else: ?>
                    <em style="color:#999;">legacy</em>
                <?php endif; ?>
            </td>
            <td>
                <?php
                    $itemTitle = $tx['product_title'] ?? ($tx['listing_title'] ?? null);
                    if ($itemTitle) {
                        echo htmlspecialchars($itemTitle);
                    } else {
                        echo '<em style="color:#999;">' . htmlspecialchars($tx['item_type'] ?? 'item') . ' #' . (int) ($tx['item_id'] ?? 0) . '</em>';
                    }
                ?>
            </td>
            <td style="font-weight:bold; color:#d97706;">
                <?php echo number_format((float) ($tx['amount'] ?? 0), 5); ?> π
            </td>
            <td>
                <?php
                $status = $tx['status'] ?? 'unknown';
                $statusColors = [
                    'initialized' => '#e0e7ff',
                    'approved'    => '#dcfce7',
                    'completed'   => '#166534',
                    'interrupted' => '#fef3c7',
                    'cancelled'   => '#fee2e2',
                    'failed'      => '#fecaca'
                ];
                $color = $statusColors[$status] ?? '#f1f5f9';
                $textColor = in_array($status, ['completed'], true) ? '#fff' : '#333';
                ?>
                <span style="background:<?php echo $color; ?>; color:<?php echo $textColor; ?>; padding:4px 10px; border-radius:12px; font-size:0.8rem; font-weight:600;">
                    <?php echo ucfirst(htmlspecialchars($status)); ?>
                </span>
            </td>
            <td>
                <span style="background:<?php echo (($tx['mode'] ?? '') === 'test') ? '#fef3c7' : '#dcfce7'; ?>; padding:4px 8px; border-radius:4px; font-size:0.8rem;">
                    <?php echo strtoupper(htmlspecialchars($tx['mode'] ?? 'N/A')); ?>
                </span>
            </td>
            <td>
                <?php if (!empty($tx['txid'])): ?>
                    <code style="font-size:0.72rem;"><?php echo htmlspecialchars(substr($tx['txid'], 0, 16)); ?>…</code>
                <?php else: ?>
                    <em style="color:#999;">Pending</em>
                <?php endif; ?>
            </td>
            <td style="font-size:0.85rem; color:#64748b;">
                <?php echo htmlspecialchars($tx['created_at'] ?? 'N/A'); ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
</div>
<?php else: ?>
<p style="color:#64748b; text-align:center; padding:40px;">No transactions found yet.</p>
<?php endif; ?>

<?php if (!empty($paid_orders)): ?>
<h2 style="margin-top:40px;">🧾 Paid Orders (authoritative)</h2>
<p style="color:#64748b;font-size:0.9rem;">Orders are marked <strong>paid</strong> exclusively by the backend after the Pi Network confirms the transaction.</p>
<div style="overflow-x:auto;">
<table class="tx-table">
    <tr>
        <th>Order</th>
        <th>Buyer</th>
        <th>Item</th>
        <th>Amount (Pi)</th>
        <th>TxID</th>
        <th>Paid At</th>
    </tr>
    <?php foreach ($paid_orders as $o): ?>
        <tr>
            <td><code style="font-size:0.8rem;"><?php echo htmlspecialchars($o['pi_payment_id'] ?? $o['id']); ?></code></td>
            <td><?php echo htmlspecialchars($o['buyer'] ?? ('user #' . (int) $o['user_id'])); ?></td>
            <td><em>item #<?php echo (int) $o['listing_id']; ?></em></td>
            <td style="font-weight:bold;color:#d97706;"><?php echo number_format((float) $o['amount'], 5); ?> π</td>
            <td><code style="font-size:0.72rem;"><?php echo !empty($o['txid']) ? htmlspecialchars(substr($o['txid'], 0, 16)) . '…' : '—'; ?></code></td>
            <td style="color:#64748b;font-size:0.85rem;"><?php echo htmlspecialchars($o['created_at'] ?? ''); ?></td>
        </tr>
    <?php endforeach; ?>
</table>
</div>
<?php endif; ?>

<p style="margin-top:30px; font-size:0.85rem; color:#94a3b8;">
    <strong>Note:</strong> Payment states shown here are server-verified records from the pi_payments/orders tables. Frontend states are never trusted.
</p>

<?php include '../includes/footer.php'; ?>
