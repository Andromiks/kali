<?php
/**
 * ACTION LOG — Everything Kali has done
 * Pulls from both kali_learning.db (autonomous actions) and kali_memory.db (dashboard actions)
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '⚡ Action Log';

// Filters
$filter_type = $_GET['type'] ?? 'all';
$filter_status = $_GET['status'] ?? 'all';
$filter_range = $_GET['range'] ?? '24h';

$range_sql = match($filter_range) {
    '1h'  => "datetime('now', '-1 hour')",
    '6h'  => "datetime('now', '-6 hours')",
    '24h' => "datetime('now', '-24 hours')",
    '7d'  => "datetime('now', '-7 days')",
    'all' => "'2020-01-01'",
    default => "datetime('now', '-24 hours')",
};

// === Learning DB actions (the big one: network_scan, git_commit, backup, system) ===
$learning_actions = [];
if (file_exists(DB_LEARNING)) {
    $type_filter = ($filter_type !== 'all' && $filter_type !== 'dashboard')
        ? "AND action_type = " . (new PDO('sqlite:' . DB_LEARNING))->quote($filter_type)
        : "";
    $status_filter = match($filter_status) {
        'ok'   => "AND success = 1",
        'fail' => "AND success = 0",
        default => "",
    };

    $learning_actions = dbRows(DB_LEARNING,
        "SELECT action_type, success, outcome, timestamp, 'learning' as source
         FROM actions
         WHERE timestamp >= $range_sql $type_filter $status_filter
         ORDER BY timestamp DESC LIMIT 200");
}

// === Dashboard actions (tool calls, logins, etc.) ===
$dash_filter_type = ($filter_type === 'dashboard')
    ? "" : ($filter_type !== 'all' ? "AND action_type = '" . addslashes($filter_type) . "'" : "");
$dash_filter_status = match($filter_status) {
    'ok'   => "AND status = 'success'",
    'fail' => "AND status = 'error'",
    default => "",
};

$dashboard_actions = dbRows(DB_MEMORY,
    "SELECT action_type, action_name, input, output, status, execution_time_ms, created_at, 'dashboard' as source
     FROM dashboard_actions
     WHERE created_at >= $range_sql $dash_filter_type $dash_filter_status
     ORDER BY created_at DESC LIMIT 100");

// === Merge and sort ===
$all_actions = [];
foreach ($learning_actions as $a) {
    $all_actions[] = [
        'type' => $a['action_type'],
        'name' => $a['action_type'],
        'detail' => $a['outcome'] ?? '',
        'ok' => (bool)$a['success'],
        'time' => $a['timestamp'],
        'source' => 'autonomous',
    ];
}
foreach ($dashboard_actions as $a) {
    $all_actions[] = [
        'type' => $a['action_type'],
        'name' => $a['action_name'] ?? $a['action_type'],
        'detail' => $a['input'] ?? $a['output'] ?? '',
        'ok' => $a['status'] === 'success',
        'time' => $a['created_at'],
        'source' => 'dashboard',
    ];
}
usort($all_actions, fn($a, $b) => strcmp($b['time'], $a['time']));

// === Stats ===
$total = count($all_actions);
$ok_count = count(array_filter($all_actions, fn($a) => $a['ok']));
$fail_count = $total - $ok_count;
$success_rate = $total > 0 ? round(($ok_count / $total) * 100, 1) : 100;

// Type breakdown
$type_counts = [];
foreach ($all_actions as $a) {
    $t = $a['type'];
    $type_counts[$t] = ($type_counts[$t] ?? 0) + 1;
}
arsort($type_counts);

// Distinct types for filter
$all_types = [];
if (file_exists(DB_LEARNING)) {
    $rows = dbRows(DB_LEARNING, "SELECT DISTINCT action_type FROM actions ORDER BY action_type");
    foreach ($rows as $r) $all_types[] = $r['action_type'];
}

require_once 'includes/header.php';
?>

<style>
.action-filters {
    display: flex; gap: 8px; margin-bottom: 16px; flex-wrap: wrap; align-items: center;
}
.filter-group { display: flex; gap: 4px; align-items: center; }
.filter-group label { font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-right: 4px; }
.filter-pill {
    padding: 5px 14px; border: 1px solid var(--border); background: var(--bg-card);
    color: var(--text-secondary); border-radius: 20px; cursor: pointer;
    font-size: 0.78rem; text-decoration: none; transition: all 0.15s ease;
}
.filter-pill:hover { border-color: var(--border-accent); color: var(--accent); }
.filter-pill.active { background: var(--accent-dim); border-color: var(--border-accent); color: var(--accent); font-weight: 600; }

.action-stats {
    display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px;
}
.action-stat {
    text-align: center; padding: 16px 12px;
    background: rgba(255,255,255,0.02); border: 1px solid var(--glass-border, rgba(255,255,255,0.06));
    border-radius: var(--radius-lg);
}
.action-stat-val { font-size: 1.6rem; font-weight: 700; }
.action-stat-lbl { font-size: 0.68rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }

.type-bar { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 16px; }
.type-chip {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 10px; border-radius: 12px; font-size: 0.72rem; font-weight: 600;
    background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.06);
}
.type-chip-count { color: var(--accent); }

.action-row {
    display: flex; align-items: flex-start; gap: 12px;
    padding: 12px 14px; margin: 4px 0;
    background: rgba(255,255,255,0.015); border-radius: var(--radius-sm);
    border-left: 3px solid transparent; transition: background 0.15s ease;
}
.action-row:hover { background: rgba(255,255,255,0.03); }
.action-row.ok { border-left-color: var(--accent); }
.action-row.fail { border-left-color: var(--red); }

.action-icon { font-size: 1rem; flex-shrink: 0; margin-top: 1px; }
.action-body { flex: 1; min-width: 0; }
.action-header { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.action-type-badge {
    font-size: 0.7rem; font-weight: 700; padding: 2px 8px;
    border-radius: 8px; text-transform: uppercase; letter-spacing: 0.3px;
}
.atb-network_scan { background: rgba(0,212,255,0.1); color: var(--blue); }
.atb-git_commit { background: rgba(0,255,136,0.1); color: var(--accent); }
.atb-backup { background: rgba(255,193,7,0.1); color: var(--gold); }
.atb-system { background: rgba(168,85,247,0.1); color: #a855f7; }
.atb-exec { background: rgba(255,105,180,0.1); color: #ff69b4; }
.atb-default { background: rgba(255,255,255,0.06); color: var(--text-secondary); }

.action-name { font-weight: 600; font-size: 0.84rem; color: var(--text-primary); }
.action-time { font-family: var(--mono); font-size: 0.7rem; color: var(--text-muted); margin-left: auto; flex-shrink: 0; }
.action-detail {
    font-size: 0.78rem; color: var(--text-muted); margin-top: 4px;
    line-height: 1.4; max-height: 60px; overflow: hidden;
    text-overflow: ellipsis; white-space: pre-wrap; word-break: break-word;
}
.action-source {
    font-size: 0.62rem; padding: 1px 6px; border-radius: 6px;
    background: rgba(255,255,255,0.04); color: var(--text-muted);
}

.action-list { max-height: 70vh; overflow-y: auto; padding-right: 4px; }
.action-list::-webkit-scrollbar { width: 4px; }
.action-list::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }

@media (max-width: 700px) {
    .action-stats { grid-template-columns: 1fr 1fr; }
    .action-time { display: none; }
}
</style>

<!-- STATS -->
<div class="action-stats">
    <div class="action-stat">
        <div class="action-stat-val" style="color: var(--accent);"><?php echo number_format($total); ?></div>
        <div class="action-stat-lbl">Total Actions</div>
    </div>
    <div class="action-stat">
        <div class="action-stat-val" style="color: var(--accent);"><?php echo number_format($ok_count); ?></div>
        <div class="action-stat-lbl">Successful</div>
    </div>
    <div class="action-stat">
        <div class="action-stat-val" style="color: <?php echo $fail_count > 0 ? 'var(--red)' : 'var(--accent)'; ?>;"><?php echo $fail_count; ?></div>
        <div class="action-stat-lbl">Failed</div>
    </div>
    <div class="action-stat">
        <div class="action-stat-val" style="color: var(--gold);"><?php echo $success_rate; ?>%</div>
        <div class="action-stat-lbl">Success Rate</div>
    </div>
</div>

<!-- TYPE BREAKDOWN -->
<?php if (!empty($type_counts)): ?>
<div class="type-bar">
    <?php foreach ($type_counts as $type => $cnt): ?>
    <span class="type-chip">
        <span style="color: var(--text-secondary);"><?php echo htmlspecialchars($type); ?></span>
        <span class="type-chip-count"><?php echo $cnt; ?></span>
    </span>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- FILTERS -->
<div class="action-filters">
    <div class="filter-group">
        <label>Time:</label>
        <?php foreach (['1h' => '1h', '6h' => '6h', '24h' => '24h', '7d' => '7d', 'all' => 'All'] as $k => $v): ?>
        <a href="?range=<?php echo $k; ?>&type=<?php echo urlencode($filter_type); ?>&status=<?php echo $filter_status; ?>"
           class="filter-pill <?php echo $filter_range === $k ? 'active' : ''; ?>"><?php echo $v; ?></a>
        <?php endforeach; ?>
    </div>
    <div class="filter-group">
        <label>Type:</label>
        <a href="?range=<?php echo $filter_range; ?>&type=all&status=<?php echo $filter_status; ?>"
           class="filter-pill <?php echo $filter_type === 'all' ? 'active' : ''; ?>">All</a>
        <?php foreach ($all_types as $t): ?>
        <a href="?range=<?php echo $filter_range; ?>&type=<?php echo urlencode($t); ?>&status=<?php echo $filter_status; ?>"
           class="filter-pill <?php echo $filter_type === $t ? 'active' : ''; ?>"><?php echo htmlspecialchars($t); ?></a>
        <?php endforeach; ?>
    </div>
    <div class="filter-group">
        <label>Status:</label>
        <a href="?range=<?php echo $filter_range; ?>&type=<?php echo urlencode($filter_type); ?>&status=all"
           class="filter-pill <?php echo $filter_status === 'all' ? 'active' : ''; ?>">All</a>
        <a href="?range=<?php echo $filter_range; ?>&type=<?php echo urlencode($filter_type); ?>&status=ok"
           class="filter-pill <?php echo $filter_status === 'ok' ? 'active' : ''; ?>">✅ OK</a>
        <a href="?range=<?php echo $filter_range; ?>&type=<?php echo urlencode($filter_type); ?>&status=fail"
           class="filter-pill <?php echo $filter_status === 'fail' ? 'active' : ''; ?>">❌ Fail</a>
    </div>
</div>

<!-- ACTION LIST -->
<div class="action-list">
    <?php if (empty($all_actions)): ?>
        <div style="text-align: center; padding: 40px; color: var(--text-muted);">
            <div style="font-size: 2rem; margin-bottom: 8px;">📭</div>
            No actions found for this filter
        </div>
    <?php else: ?>
        <?php foreach ($all_actions as $a):
            $icon = $a['ok'] ? '✅' : '❌';
            $type = $a['type'];
            $badge_class = match($type) {
                'network_scan' => 'atb-network_scan',
                'git_commit' => 'atb-git_commit',
                'backup' => 'atb-backup',
                'system' => 'atb-system',
                'exec' => 'atb-exec',
                default => 'atb-default',
            };
            $ts = strtotime($a['time']);
            $now = time();
            $diff = $now - $ts;
            if ($diff < 60) $ago = $diff . 's ago';
            elseif ($diff < 3600) $ago = floor($diff / 60) . 'm ago';
            elseif ($diff < 86400) $ago = floor($diff / 3600) . 'h ago';
            else $ago = floor($diff / 86400) . 'd ago';
        ?>
        <div class="action-row <?php echo $a['ok'] ? 'ok' : 'fail'; ?>">
            <span class="action-icon"><?php echo $icon; ?></span>
            <div class="action-body">
                <div class="action-header">
                    <span class="action-type-badge <?php echo $badge_class; ?>"><?php echo htmlspecialchars($type); ?></span>
                    <span class="action-name"><?php echo htmlspecialchars($a['name']); ?></span>
                    <span class="action-source"><?php echo $a['source']; ?></span>
                    <span class="action-time" title="<?php echo htmlspecialchars($a['time']); ?>"><?php echo $ago; ?> · <?php echo $ts ? date('H:i:s', $ts) : ''; ?></span>
                </div>
                <?php if (!empty($a['detail'])): ?>
                <div class="action-detail"><?php echo htmlspecialchars(substr($a['detail'], 0, 200)); ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div style="text-align: center; margin-top: 12px; font-size: 0.72rem; color: var(--text-muted);">
    Showing <?php echo count($all_actions); ?> actions
    · Dashboard actions expire after 7 days
    · Learning actions are permanent
</div>

<?php require_once 'includes/footer.php'; ?>
