<?php
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '📊 Dashboard';

$total   = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE created_at >= datetime('now', '-24 hours')") ?? 0);
$errors  = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE status = 'error' AND created_at >= datetime('now', '-24 hours')") ?? 0);
$success = $total > 0 ? round((($total - $errors) / $total) * 100) : 100;
$model   = getCurrentModel();

require_once 'includes/header.php';
?>

<div class="grid">
    <div class="card">
        <h2>System Status</h2>
        <span class="badge badge-green">ONLINE</span>
        <p>Dashboard: HTTPS :8443</p>
        <p>Memory: 7-day retention</p>
        <p>Model: <span class="font-mono text-blue"><?php echo htmlspecialchars($model); ?></span></p>
    </div>

    <div class="card">
        <h2>Recent Activity (24h)</h2>
        <div class="stat-row"><span>Total Actions:</span> <span class="stat-value"><?php echo $total; ?></span></div>
        <div class="stat-row"><span>Success Rate:</span> <span class="stat-value"><?php echo $success; ?>%</span></div>
        <div class="stat-row"><span>Errors:</span> <span class="stat-value" style="color: <?php echo $errors > 0 ? 'var(--red)' : 'var(--accent)'; ?>;"><?php echo $errors; ?></span></div>
        <a href="actions.php">View all actions →</a>
    </div>

    <div class="card">
        <h2>Memory</h2>
        <p>SQL database backend</p>
        <p>Auto-compaction: 7 days</p>
        <a href="memory.php">View memory →</a>
    </div>

    <div class="card">
        <h2>Kali Live</h2>
        <p>Real-time activity monitoring</p>
        <p>System stats &amp; thoughts</p>
        <a href="kalilive.php" class="btn btn-gold btn-sm mt-1">Open Live →</a>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
