<?php
/**
 * NEXERA AFRICA - Pi Test Admin Panel
 *
 * Lists all Pi Test (testnet) transactions, shows backend health,
 * and provides a "Reset Test Data" button (only works in test mode).
 */
// Central bootstrap (env -> session -> DB -> functions)
require_once __DIR__ . '/config/bootstrap.php';

// SECURITY: this panel lists payment transactions - admin only.
// (The old admin check was commented out, leaving the page public.)
require_admin();

// Fetch data
$payments = [];
$stats    = ['total' => 0, 'completed' => 0, 'approved' => 0, 'initialized' => 0, 'failed' => 0, 'test' => 0, 'mainnet' => 0];
$health   = null;

try {
    $stmt = $db->query("
        SELECT id, order_id, payment_id, user_uid, amount, txid, status, mode, created_at, updated_at
        FROM pi_payments
        ORDER BY created_at DESC
        LIMIT 200
    ");
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $statsStmt = $db->query("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN status='approved'  THEN 1 ELSE 0 END) AS approved,
            SUM(CASE WHEN status='initialized' THEN 1 ELSE 0 END) AS initialized,
            SUM(CASE WHEN status IN ('failed','cancelled','interrupted') THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN mode='test' THEN 1 ELSE 0 END) AS test,
            SUM(CASE WHEN mode='mainnet' THEN 1 ELSE 0 END) AS mainnet
        FROM pi_payments
    ");
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: $stats;
} catch (Throwable $e) {
    $error = $e->getMessage();
}

// Fetch health info by calling our own API
$healthUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
    . dirname($_SERVER['SCRIPT_NAME'] ?? '')
    . '/api/pi_payment.php?action=health';
$ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
$raw = @file_get_contents($healthUrl, false, $ctx);
if ($raw) {
    $health = json_decode($raw, true);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Pi Test Admin - Nexera Africa</title>
    <?php echo csrf_meta_tag(); ?>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #f1f5f9;
            color: #1e293b;
            padding: 20px;
        }
        .container { max-width: 1100px; margin: 0 auto; }
        .header {
            background: #1e293b;
            color: #fff;
            padding: 20px 24px;
            border-radius: 10px 10px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header h1 { margin: 0; font-size: 1.3rem; }
        .header .badge {
            background: #fbbf24;
            color: #1e293b;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 0.78rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }
        .header .badge.mainnet {
            background: #ef4444;
            color: #fff;
        }
        .cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
            margin: 20px 0;
        }
        .card {
            background: #fff;
            border-radius: 8px;
            padding: 16px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.05);
            border-left: 4px solid #667eea;
        }
        .card.test      { border-left-color: #f59e0b; }
        .card.mainnet   { border-left-color: #ef4444; }
        .card.completed { border-left-color: #10b981; }
        .card.failed    { border-left-color: #ef4444; }
        .card .lbl {
            font-size: 0.7rem;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 4px;
        }
        .card .val {
            font-size: 1.6rem;
            font-weight: 800;
            color: #1e293b;
        }
        .panel {
            background: #fff;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }
        .panel h2 {
            margin: 0 0 12px 0;
            font-size: 1.05rem;
            color: #1e293b;
        }
        .health-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 10px;
            font-size: 0.85rem;
        }
        .health-item {
            background: #f8fafc;
            padding: 10px 12px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }
        .health-item .k { color: #64748b; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.5px; }
        .health-item .v { color: #1e293b; font-weight: 600; margin-top: 4px; word-break: break-all; }
        .health-item .v.ok    { color: #10b981; }
        .health-item .v.fail  { color: #ef4444; }
        .health-item .v.warn  { color: #f59e0b; }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.82rem;
        }
        th, td {
            text-align: left;
            padding: 10px 8px;
            border-bottom: 1px solid #e2e8f0;
            word-break: break-all;
            vertical-align: top;
        }
        th {
            background: #f8fafc;
            font-size: 0.7rem;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        tr:hover { background: #f8fafc; }
        .pill {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }
        .pill.completed { background: #dcfce7; color: #166534; }
        .pill.approved  { background: #dbeafe; color: #1e40af; }
        .pill.initialized { background: #f1f5f9; color: #475569; }
        .pill.failed,
        .pill.cancelled,
        .pill.interrupted { background: #fee2e2; color: #b91c1c; }
        .pill.test    { background: #fef3c7; color: #92400e; }
        .pill.mainnet { background: #fee2e2; color: #b91c1c; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
        .btn {
            padding: 8px 14px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            font-weight: 600;
            font-size: 0.82rem;
            text-decoration: none;
            display: inline-block;
        }
        .btn-primary { background: #667eea; color: #fff; }
        .btn-primary:hover { background: #5a6fd6; }
        .btn-danger  { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; }
        .btn-danger:hover { background: #fecaca; }
        .btn-secondary { background: #e2e8f0; color: #1e293b; }
        .btn-secondary:hover { background: #cbd5e1; }
        .note {
            background: #fef3c7;
            border-left: 4px solid #f59e0b;
            padding: 10px 14px;
            font-size: 0.85rem;
            color: #92400e;
            border-radius: 4px;
            margin-top: 12px;
        }
        .empty-row td {
            text-align: center;
            color: #94a3b8;
            padding: 30px;
            font-style: italic;
        }
        .log {
            background: #1e293b;
            color: #cbd5e1;
            padding: 12px;
            border-radius: 6px;
            font-family: 'SFMono-Regular', Menlo, Consolas, monospace;
            font-size: 0.78rem;
            max-height: 300px;
            overflow-y: auto;
            white-space: pre-wrap;
        }
        @media (max-width: 640px) {
            .header { border-radius: 10px; }
            .panel  { padding: 14px; }
            th, td  { font-size: 0.75rem; padding: 6px 4px; }
        }
    </style>
</head>
<body>
<div class="container">
    <!-- Header -->
    <div class="header">
        <div>
            <h1>Pi Test Admin Panel</h1>
            <div style="opacity:0.7; font-size:0.85rem; margin-top:4px;">Nexera Africa · Pi Payment Management</div>
        </div>
        <div>
            <span class="badge <?php echo defined('PI_SANDBOX_MODE') && PI_SANDBOX_MODE ? '' : 'mainnet'; ?>">
                <?php echo (defined('PI_SANDBOX_MODE') && PI_SANDBOX_MODE) ? 'Pi Test Mode (Sandbox)' : 'Pi Mainnet Mode'; ?>
            </span>
        </div>
    </div>

    <!-- Stats -->
    <div class="cards">
        <div class="card">
            <div class="lbl">Total Transactions</div>
            <div class="val"><?php echo (int)($stats['total'] ?? 0); ?></div>
        </div>
        <div class="card completed">
            <div class="lbl">Completed</div>
            <div class="val"><?php echo (int)($stats['completed'] ?? 0); ?></div>
        </div>
        <div class="card">
            <div class="lbl">Approved (pending)</div>
            <div class="val"><?php echo (int)($stats['approved'] ?? 0); ?></div>
        </div>
        <div class="card failed">
            <div class="lbl">Failed / Cancelled</div>
            <div class="val"><?php echo (int)($stats['failed'] ?? 0); ?></div>
        </div>
        <div class="card test">
            <div class="lbl">Test-Mode</div>
            <div class="val"><?php echo (int)($stats['test'] ?? 0); ?></div>
        </div>
        <div class="card mainnet">
            <div class="lbl">Mainnet-Mode</div>
            <div class="val"><?php echo (int)($stats['mainnet'] ?? 0); ?></div>
        </div>
    </div>

    <!-- Health Check -->
    <div class="panel">
        <h2>Backend Health Check</h2>
        <?php if (!empty($health)): ?>
            <div class="health-grid">
                <div class="health-item">
                    <div class="k">Overall Status</div>
                    <div class="v <?php echo ($health['status'] ?? '') === 'ok' ? 'ok' : 'fail'; ?>">
                        <?php echo htmlspecialchars(strtoupper($health['status'] ?? 'unknown')); ?>
                    </div>
                </div>
                <div class="health-item">
                    <div class="k">Mode</div>
                    <div class="v warn"><?php echo htmlspecialchars($health['mode'] ?? 'unknown'); ?></div>
                </div>
                <div class="health-item">
                    <div class="k">API Key Configured</div>
                    <div class="v <?php echo !empty($health['checks']['api_key_configured']) ? 'ok' : 'fail'; ?>">
                        <?php echo !empty($health['checks']['api_key_configured']) ? 'Yes' : 'No'; ?>
                    </div>
                </div>
                <div class="health-item">
                    <div class="k">DB Connected</div>
                    <div class="v <?php echo !empty($health['checks']['db_connected']) ? 'ok' : 'fail'; ?>">
                        <?php echo !empty($health['checks']['db_connected']) ? 'Yes' : 'No'; ?>
                    </div>
                </div>
                <div class="health-item">
                    <div class="k">Pi API URL</div>
                    <div class="v"><?php echo htmlspecialchars($health['checks']['api_url'] ?? '-'); ?></div>
                </div>
                <div class="health-item">
                    <div class="k">PHP Version</div>
                    <div class="v"><?php echo htmlspecialchars($health['checks']['php_version'] ?? '-'); ?></div>
                </div>
                <div class="health-item">
                    <div class="k">Server Time</div>
                    <div class="v"><?php echo htmlspecialchars($health['checks']['server_time'] ?? '-'); ?></div>
                </div>
                <div class="health-item">
                    <div class="k">Message</div>
                    <div class="v"><?php echo htmlspecialchars($health['message'] ?? '-'); ?></div>
                </div>
            </div>
        <?php else: ?>
            <div class="note">Could not reach backend health endpoint. Check that <code>/api/pi_payment.php</code> is reachable.</div>
        <?php endif; ?>

        <div class="actions">
            <a class="btn btn-primary" href="pi-test-checkout.html">Open Pi Test Checkout</a>
            <a class="btn btn-secondary" href="?refresh=1">Refresh</a>
            <?php if (defined('PI_SANDBOX_MODE') && PI_SANDBOX_MODE): ?>
            <button class="btn btn-danger" onclick="resetTestData()">Reset Test Data</button>
            <?php endif; ?>
        </div>

        <?php if (!defined('PI_API_KEY') || PI_API_KEY === '' || PI_API_KEY === 'YOUR_PI_API_KEY_HERE'): ?>
            <div class="note">
                <strong>API key not configured.</strong>
                Create a <code>.env</code> file in the project root with:
                <code>PI_API_KEY=your_test_api_key_here</code>
                (Get a test key from <a href="https://develop.pi" target="_blank">Pi Developer Portal</a>.)
            </div>
        <?php endif; ?>
    </div>

    <!-- Transactions table -->
    <div class="panel">
        <h2>Recent Transactions (last 200)</h2>
        <?php if (empty($payments)): ?>
            <div class="empty-row" style="text-align:center; color:#94a3b8; padding:30px; font-style:italic;">
                No transactions yet. Open the <a href="pi-test-checkout.html">Pi Test Checkout</a> page in Pi Browser to make your first test payment.
            </div>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Order ID</th>
                    <th>Payment ID</th>
                    <th>User</th>
                    <th>Amount</th>
                    <th>TXID</th>
                    <th>Status</th>
                    <th>Mode</th>
                    <th>Created</th>
                    <th>Updated</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($payments as $p): ?>
                <tr>
                    <td><?php echo (int)$p['id']; ?></td>
                    <td><code><?php echo htmlspecialchars($p['order_id']); ?></code></td>
                    <td><code><?php echo htmlspecialchars($p['payment_id'] ?: '-'); ?></code></td>
                    <td><?php echo htmlspecialchars($p['user_uid'] ?: '-'); ?></td>
                    <td><?php echo htmlspecialchars(number_format((float)$p['amount'], 6)); ?></td>
                    <td><code style="font-size:0.72rem;"><?php echo htmlspecialchars($p['txid'] ?: '-'); ?></code></td>
                    <td><span class="pill <?php echo htmlspecialchars($p['status']); ?>"><?php echo htmlspecialchars($p['status']); ?></span></td>
                    <td><span class="pill <?php echo htmlspecialchars($p['mode']); ?>"><?php echo htmlspecialchars($p['mode']); ?></span></td>
                    <td style="font-size:0.72rem;"><?php echo htmlspecialchars($p['created_at']); ?></td>
                    <td style="font-size:0.72rem;"><?php echo htmlspecialchars($p['updated_at']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- Recent log tail -->
    <div class="panel">
        <h2>Recent Payment Log (last 50 lines)</h2>
        <?php
        $logPath = dirname(__DIR__) . '/logs/pi_payments.log';
        // fall back to local logs dir
        if (!file_exists($logPath)) {
            $logPath = __DIR__ . '/logs/pi_payments.log';
        }
        if (file_exists($logPath)):
            $logLines = file($logPath);
            $tail = implode('', array_slice($logLines, -50));
        ?>
            <pre class="log"><?php echo htmlspecialchars($tail); ?></pre>
        <?php else: ?>
            <div class="empty-row" style="text-align:center; color:#94a3b8; padding:20px; font-style:italic;">
                No log file yet. Log will be created at <code>/logs/pi_payments.log</code> once the first request hits the API.
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function resetTestData() {
    if (!confirm('Delete ALL test-mode transactions? This cannot be undone.')) return;
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    fetch('/api/pi_payment.php?action=reset_test', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }
    })
        .then(r => r.json())
        .then(d => {
            alert(d.message || d.error || 'Done');
            location.reload();
        })
        .catch(e => alert('Reset failed: ' + e.message));
}
</script>
</body>
</html>
