<?php
/**
 * KALI HOME - Dynamic Command Center
 * All data pulled live from databases, no hardcoded values
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '🤖 KALI Home';

// === MEMORY STATS ===
$mem = [
    'messages' => (int)dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages") ?: 0,
    'sessions' => (int)dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM sessions") ?: 0,
    'thoughts' => (int)dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_thoughts") ?: 0,
    'lessons'  => (int)dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_task_lessons WHERE active = 1") ?: 0,
    'db_size'  => file_exists(DB_MEMORY) ? round(filesize(DB_MEMORY) / 1024 / 1024, 2) : 0,
];

// === NETWORK SURVEILLANCE ===
$net = ['total' => 0, 'active' => 0, 'new_today' => 0, 'last_scan' => 'Never'];
$devices = [];

if (file_exists(DB_NETWORK)) {
    $net['total']     = (int)dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices") ?: 0;
    $net['active']    = (int)dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE status='active'") ?: 0;
    $net['new_today'] = (int)dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE date(first_seen) = date('now')") ?: 0;
    $net['last_scan'] = dbScalar(DB_NETWORK, "SELECT MAX(scan_end) FROM kali_scans") ?: 'Never';

    $devices = dbRows(DB_NETWORK,
        "SELECT ip_address, mac_address, vendor, status, first_seen, is_authorized,
                CASE WHEN date(first_seen) = date('now') THEN 1 ELSE 0 END as is_new
         FROM kali_devices ORDER BY status DESC, ip_address LIMIT 50");
}

// === LEARNING STATS ===
$learn = ['patterns' => 0, 'success_rate' => 0, 'missions' => 0, 'actions' => 0];
if (file_exists(DB_LEARNING)) {
    $learn['patterns']     = (int)dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM patterns WHERE confidence > 0.7") ?: 0;
    $learn['success_rate'] = round((float)(dbScalar(DB_LEARNING, "SELECT AVG(CASE WHEN success=1 THEN 100.0 ELSE 0.0 END) FROM actions WHERE timestamp > datetime('now', '-1 day')") ?: 0), 1);
    $learn['missions']     = (int)dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM missions WHERE status='active'") ?: 0;
    $learn['actions']      = (int)dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM actions") ?: 0;
}

// === RECENT THOUGHTS ===
$thoughts = dbRows(DB_MEMORY,
    "SELECT thought, category, created_at FROM kali_thoughts ORDER BY created_at DESC LIMIT 5");

// === AUTONOMOUS STATUS ===
$auto_status = ['running' => false, 'health' => 'unknown', 'last_action' => 'None'];
$status_file = WORKSPACE_PATH . '/kali_autonomous_status.json';
if (file_exists($status_file)) {
    $sd = json_decode(file_get_contents($status_file), true);
    if ($sd) {
        $auto_status = [
            'running'     => true,
            'health'      => $sd['health'] ?? 'unknown',
            'last_action' => $sd['last_action'] ?? 'None',
            'actions_taken' => $sd['actions_taken'] ?? 0,
        ];
    }
}

// === RECENT ACTIONS (last 24h) ===
$recent_actions_count = (int)dbScalar(DB_MEMORY,
    "SELECT COUNT(*) FROM dashboard_actions WHERE created_at >= datetime('now', '-24 hours')") ?: 0;
$recent_errors = (int)dbScalar(DB_MEMORY,
    "SELECT COUNT(*) FROM dashboard_actions WHERE status='error' AND created_at >= datetime('now', '-24 hours')") ?: 0;

// === CRON STATUS ===
$cron_active = false;
$cron_output = @shell_exec('crontab -l 2>/dev/null');
if ($cron_output && strpos($cron_output, 'kali_scan') !== false) {
    $cron_active = true;
}

// === CURRENT MODEL ===
$model = getCurrentModel();

// === METACOGNITION SUMMARY ===
$meta_goals_active = 0;
$meta_guards_count = 0;
$meta_practice_total = 0;
$meta_practice_success = 0;
if (dbTableExists(DB_MEMORY, 'kali_goals')) {
    $meta_goals_active = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_goals WHERE status = 'active'") ?? 0);
}
if (dbTableExists(DB_MEMORY, 'kali_command_guards')) {
    $meta_guards_count = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_command_guards WHERE active = 1") ?? 0);
    $meta_guards_triggered = (int)(dbScalar(DB_MEMORY, "SELECT SUM(times_triggered) FROM kali_command_guards") ?? 0);
}
if (dbTableExists(DB_MEMORY, 'kali_practice_sessions')) {
    $meta_practice_total = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_practice_sessions") ?? 0);
    $meta_practice_success = (int)(dbScalar(DB_MEMORY, "SELECT SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) FROM kali_practice_sessions") ?? 0);
}
$meta_goals_summary = [];
if (dbTableExists(DB_MEMORY, 'kali_goals')) {
    $meta_goals_summary = dbRows(DB_MEMORY,
        "SELECT title, target_domain, baseline_value, target_value, current_value, status
         FROM kali_goals WHERE status = 'active' ORDER BY priority DESC LIMIT 4");
}

// === SECURITY MODE ===
$security_mode  = 'NORMAL';
$security_color = 'green';
$security_level = 0;
$security_since = null;
$state_file = '/home/kali/Desktop/KNOWLEDGE/Security/state/current_mode.json';
if (file_exists($state_file)) {
    $sd = json_decode(file_get_contents($state_file), true);
    if ($sd) {
        $security_mode  = strtoupper($sd['mode']  ?? 'NORMAL');
        $security_color = $sd['color'] ?? 'green';
        $security_level = (int)($sd['level'] ?? 0);
        $security_since = $sd['since'] ?? null;
    }
}
$security_icons  = ['NORMAL' => '🟢', 'VIGILANT' => '🟡', 'RESTRICTED' => '🟠', 'BLACKOUT' => '🔴'];
$security_icon   = $security_icons[$security_mode] ?? '🟢';
$security_css    = ['NORMAL' => '#10b981', 'VIGILANT' => '#f59e0b', 'RESTRICTED' => '#f97316', 'BLACKOUT' => '#ef4444'];
$security_hex    = $security_css[$security_mode] ?? '#10b981';

require_once 'includes/header.php';
?>

<style>
/* ── HERO — logo+name left, stats right ── */
.home-hero {
    display: grid;
    grid-template-columns: minmax(auto, max-content) 1fr;
    align-items: center;
    gap: 20px;
    text-align: left;
    padding: 20px 24px;
    background: linear-gradient(180deg, var(--accent-dim) 0%, var(--bg-primary) 60%);
    border-radius: var(--radius-lg);
    border: 1px solid var(--border-accent);
    margin-bottom: 20px;
    position: relative;
    overflow: hidden;
}
.home-hero::before {
    content: '';
    position: absolute; top: 0; left: 0; right: 0; bottom: 0;
    background: radial-gradient(ellipse at 20% 30%, var(--accent-glow) 0%, transparent 55%);
    pointer-events: none;
}
.home-hero-left {
    display: flex; align-items: center; gap: 18px;
    position: relative; z-index: 1;
    min-width: 0;
}
.home-hero-avatar {
    position: relative;
    z-index: 1;
    flex-shrink: 0;
    margin: 0;
}
.home-hero-avatar img {
    width: 140px;
    height: auto;
    max-width: 140px;
    filter: drop-shadow(0 0 24px var(--accent-glow));
    animation: home-logo-float 5s ease-in-out infinite, home-logo-glow 4s ease-in-out infinite;
    transition: transform 0.3s ease;
}
.home-hero-avatar img:hover {
    transform: scale(1.05);
}
@keyframes home-logo-float {
    0%, 100% { transform: translateY(0px); }
    50%      { transform: translateY(-8px); }
}
@keyframes home-logo-glow {
    0%, 100% { filter: drop-shadow(0 0 18px var(--accent-glow)) drop-shadow(0 0 4px rgba(0,212,255,0.4)); }
    50%      { filter: drop-shadow(0 0 32px var(--accent-glow)) drop-shadow(0 0 12px rgba(0,212,255,0.7)); }
}
.home-hero-title {
    display: flex; flex-direction: column; gap: 6px;
    min-width: 0;
}
.home-hero h1 {
    color: var(--text-primary);
    font-size: 2.2rem;
    font-weight: 800;
    letter-spacing: 4px;
    text-shadow: 0 0 20px var(--accent-glow);
    margin: 0;
    line-height: 1;
}
.home-hero-sub {
    color: var(--text-secondary);
    font-size: 0.92rem;
    margin: 0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.home-hero-stats {
    display: grid;
    grid-template-columns: repeat(5, 1fr);
    gap: 10px;
    font-size: 0.88rem;
    position: relative; z-index: 1;
    padding-left: 22px;
    border-left: 1px solid var(--border);
    width: 100%;
    min-width: 0;
}
.home-hero-stats span {
    display: flex; align-items: center; gap: 6px;
    padding: 10px 12px;
    border-radius: 10px;
    background: rgba(255,255,255,0.02);
    border: 1px solid var(--border);
    color: var(--text-secondary);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    transition: transform .15s ease, border-color .15s ease, background .15s ease;
}
.home-hero-stats span:hover {
    transform: translateY(-1px);
    border-color: var(--border-accent);
    background: var(--accent-dim);
}
.home-hero-stats strong { color: var(--accent); }

@media (max-width: 1100px) {
    .home-hero-stats { grid-template-columns: repeat(3, 1fr); }
}
@media (max-width: 900px) {
    .home-hero { grid-template-columns: 1fr; }
    .home-hero-left { justify-content: center; text-align: center; flex-direction: column; }
    .home-hero-stats { grid-template-columns: repeat(2, 1fr); border-left: none; padding-left: 0; padding-top: 16px; border-top: 1px solid var(--border); }
}

.home-quick-stats { margin-bottom: 20px; }

/* ── THOUGHT CARDS ── */
.thought-card {
    background: var(--accent-dim);
    border-left: 3px solid var(--accent);
    padding: 12px 16px;
    margin: 8px 0;
    border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
    font-size: 0.88rem;
}
.thought-card .thought-meta { font-size: 0.75rem; color: var(--text-muted); margin-top: 4px; }

.device-row-new { background: var(--gold-dim) !important; }
.auth-unknown { color: var(--red); }
.auth-ok { color: var(--green); }

/* ── QUICK LINKS ── */
.quick-link {
    display: flex; flex-direction: column; align-items: center; gap: 4px;
    padding: 10px 10px;
    text-decoration: none;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-md);
    transition: all 0.2s ease;
    text-align: center;
    min-height: auto;
}
.quick-link:hover {
    border-color: var(--border-accent);
    transform: translateY(-2px);
    box-shadow: var(--shadow-glow);
}
.quick-link-icon { font-size: 1.2rem; line-height: 1; }
.quick-link-label { font-weight: 600; font-size: 0.78rem; color: var(--text-primary); }
.quick-link-desc { font-size: 0.66rem; color: var(--text-muted); }

/* ── ALERTS ── */
.alert-banner {
    background: var(--red-dim);
    border: 1px solid rgba(255,68,68,0.4);
    border-radius: var(--radius);
    padding: 14px 20px;
    margin-bottom: 16px;
    display: flex; align-items: center; gap: 10px;
}
.alert-banner-icon { font-size: 1.3rem; }
.alert-banner-text { font-size: 0.9rem; }
.alert-banner-text strong { color: var(--red); }

/* ── SECTIONS ── */
.home-section { margin-bottom: 20px; }
.home-section-header {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 12px; padding-bottom: 8px;
    border-bottom: 1px solid var(--border);
}
.home-section-title { color: var(--accent); font-size: 1rem; font-weight: 600; }
.home-section-link { font-size: 0.8rem; color: var(--accent); text-decoration: none; opacity: 0.7; }
.home-section-link:hover { text-decoration: underline; opacity: 1; }

/* ── SYSTEM STATUS ── */
.sys-status-row {
    display: flex; justify-content: space-between; align-items: center;
    padding: 8px 0; border-bottom: 1px solid var(--border); font-size: 0.88rem;
}
.sys-status-row:last-child { border-bottom: none; }
.sys-status-label { color: var(--text-secondary); }
.sys-status-value { font-weight: 600; }
.sys-online { color: var(--green); }
.sys-offline { color: var(--red); }

/* Security Mode Badge */
.security-badge {
    display: flex; align-items: center; gap: 10px;
    padding: 12px 16px;
    border-radius: var(--radius);
    border: 1px solid var(--border-accent);
    background: var(--bg-secondary);
    margin-bottom: 16px;
    transition: all 0.4s ease;
}
.security-badge-icon { font-size: 1.4rem; }
.security-badge-info { flex: 1; }
.security-badge-label { font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.08em; }
.security-badge-mode { font-size: 1rem; font-weight: 700; }
.security-badge-since { font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; }
.security-badge-controls { display: flex; gap: 6px; flex-wrap: wrap; }
.sec-btn {
    padding: 4px 10px; border-radius: 5px; border: 1px solid var(--border);
    background: var(--bg-card); color: var(--text-secondary);
    font-size: 0.72rem; cursor: pointer; transition: all 0.2s;
    font-weight: 600;
}
.sec-btn:hover { border-color: var(--border-accent); color: var(--text-primary); }
.sec-btn.active { border-color: currentColor; }
.sec-btn-normal   { color: #10b981; }
.sec-btn-vigilant { color: #f59e0b; }
.sec-btn-restricted { color: #f97316; }
.sec-btn-blackout { color: #ef4444; }
.sec-btn-revert   { color: var(--blue); }

/* Metacognition compact widget */
.meta-compact-goal {
    display: flex; align-items: center; gap: 10px;
    padding: 8px 0; border-bottom: 1px solid var(--border);
    font-size: 0.82rem;
}
.meta-compact-goal:last-child { border-bottom: none; }
.meta-compact-domain {
    font-size: 0.68rem; font-weight: 600; padding: 2px 8px;
    border-radius: 10px; background: rgba(167,139,250,0.12); color: var(--purple);
    min-width: 60px; text-align: center;
}
.meta-compact-bar {
    flex: 1; height: 8px; background: rgba(255,255,255,0.06);
    border-radius: 4px; overflow: hidden;
    position: relative;
}
.meta-compact-fill {
    height: 100%; border-radius: 4px;
    background: linear-gradient(90deg, var(--purple), var(--blue));
    position: relative;
    width: 0;
    animation: metaBarFill 1.4s cubic-bezier(.19,1,.22,1) forwards;
    box-shadow: 0 0 12px rgba(167,139,250,0.35);
}
.meta-compact-fill::after {
    content: '';
    position: absolute; top: 0; left: 0; right: 0; bottom: 0;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.35), transparent);
    animation: metaBarShimmer 2.8s ease-in-out infinite;
    animation-delay: 1.2s;
}
@keyframes metaBarFill {
    from { width: 0; }
    to   { width: var(--fill, 0%); }
}
@keyframes metaBarShimmer {
    0%   { transform: translateX(-100%); }
    60%  { transform: translateX(260%); }
    100% { transform: translateX(260%); }
}
.meta-compact-pct {
    font-size: 0.75rem; font-weight: 700; color: var(--text-secondary);
    min-width: 36px; text-align: right;
    font-variant-numeric: tabular-nums;
}

/* Priority Row — make all 3 cards equal height with content flexing */
.priority-card {
    display: flex;
    flex-direction: column;
    height: 100%;
}

/* Security badge — scanning line + hover lift */
.security-badge {
    position: relative;
    overflow: hidden;
    transition: transform .15s ease, box-shadow .2s ease;
}
.security-badge:hover {
    transform: translateY(-1px);
    box-shadow: 0 4px 18px rgba(0,0,0,0.35);
}
.security-badge::after {
    content: '';
    position: absolute; top: 0; bottom: 0; left: -40%;
    width: 40%;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.06) 50%, transparent);
    animation: secScan 4.5s cubic-bezier(.4,0,.4,1) infinite;
    pointer-events: none;
}
@keyframes secScan {
    0%   { left: -40%; opacity: 0; }
    10%  { opacity: 1; }
    50%  { left: 100%; opacity: 1; }
    60%  { opacity: 0; }
    100% { left: 100%; opacity: 0; }
}
.security-badge-icon {
    font-size: 1.4rem;
    animation: secPulse 2.4s ease-in-out infinite;
    display: inline-block;
}
@keyframes secPulse {
    0%, 100% { transform: scale(1); filter: drop-shadow(0 0 4px currentColor); }
    50%      { transform: scale(1.1); filter: drop-shadow(0 0 10px currentColor); }
}
.sec-btn {
    transition: all .15s ease;
}
.sec-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 2px 8px rgba(0,0,0,0.25);
}
.sec-btn.active {
    animation: secBtnActive 2s ease-in-out infinite;
}
@keyframes secBtnActive {
    0%, 100% { box-shadow: 0 0 0 0 currentColor; }
    50%      { box-shadow: 0 0 0 3px rgba(255,255,255,0.05); }
}
</style>

<!-- HERO -->
<div class="home-hero">
    <div class="home-hero-left">
        <div class="home-hero-avatar">
            <img src="static/kali-logo.png" alt="Kali">
        </div>
        <div class="home-hero-title">
            <p class="home-hero-sub" style="font-size: 1.05rem; color: var(--text-primary); font-weight: 500; margin-bottom: 4px;">
                <?php
                if ($auto_status['running']) {
                    echo 'Autonomous &amp; Active';
                } elseif ($mem['messages'] === 0) {
                    echo 'Ready when you are';
                } else {
                    echo 'Standing by';
                }
                ?>
            </p>
            <p class="home-hero-sub">
                <span class="font-mono" style="color: var(--accent);"><?php echo htmlspecialchars($model); ?></span>
            </p>
        </div>
    </div>
    <div class="home-hero-stats">
        <span title="Total messages stored in memory">🧠 <strong><?php echo number_format($mem['messages']); ?></strong> Memories</span>
        <?php if ($net['active'] > 0 || $net['total'] > 0): ?>
        <span title="Devices on your network (last scan)">🛡️ <strong><?php echo $net['active']; ?></strong> Devices</span>
        <?php else: ?>
        <span title="Run a network scan to populate this">🛡️ <span style="color: var(--text-muted); font-weight: normal;">Network not scanned yet</span></span>
        <?php endif; ?>
        <?php if ($learn['missions'] > 0): ?>
        <span>🎯 <strong><?php echo $learn['missions']; ?></strong> Missions</span>
        <?php endif; ?>
        <?php if ($learn['actions'] > 0): ?>
        <span>📈 <strong><?php echo $learn['success_rate']; ?>%</strong> Success (24h)</span>
        <?php endif; ?>
        <span>⚡ <strong><?php echo number_format($recent_actions_count); ?></strong> Actions (24h)</span>
    </div>
</div>

<!-- ALERTS -->
<?php
// First-run welcome — shows once when there's basically zero data.
// Disappears as soon as Kali has been used (10+ messages = "got going").
$is_first_run = ($mem['messages'] < 10 && $mem['lessons'] === 0 && $recent_actions_count === 0);
if ($is_first_run):
?>
<div class="card" style="margin-bottom: 18px; padding: 18px 22px; background: linear-gradient(135deg, rgba(0, 212, 255, 0.06), rgba(167, 139, 250, 0.06)); border: 1px solid rgba(0, 212, 255, 0.25); border-radius: 14px;">
    <div style="display: flex; align-items: flex-start; gap: 16px; flex-wrap: wrap;">
        <div style="font-size: 2rem; line-height: 1;">👋</div>
        <div style="flex: 1; min-width: 280px;">
            <div style="font-size: 1.05rem; font-weight: 600; color: var(--text-primary); margin-bottom: 4px;">
                Welcome to your Kali. Let's get her acquainted with you.
            </div>
            <div style="font-size: 0.9rem; color: var(--text-muted); line-height: 1.55;">
                The dashboard's quiet right now because she hasn't done anything yet. Talk to her in chat, ask her to learn something, run a network scan — every interaction fills in these panels. Your privacy: everything stays on this machine.
            </div>
            <div style="margin-top: 12px; display: flex; gap: 8px; flex-wrap: wrap;">
                <a href="chat_window.php" class="btn btn-primary" style="font-size: 0.85rem;">💬 Say hi to Kali</a>
                <a href="settings.php" class="btn" style="font-size: 0.85rem;">⚙️ Configure her</a>
                <a href="kali_mind.php" class="btn" style="font-size: 0.85rem;">🧠 See inside her mind</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($net['new_today'] > 0): ?>
<div class="alert-banner">
    <span class="alert-banner-icon">🚨</span>
    <div class="alert-banner-text">
        <strong>Network Alert:</strong> <?php echo $net['new_today']; ?> new device(s) detected today. <a href="reports.php?page=network" style="color: var(--red);">Review →</a>
    </div>
</div>
<?php endif; ?>

<?php if ($recent_errors > 0): ?>
<div class="alert-banner">
    <span class="alert-banner-icon">⚠️</span>
    <div class="alert-banner-text">
        <strong><?php echo $recent_errors; ?> error(s)</strong> in the last 24 hours. <a href="actions.php" style="color: var(--red);">View log →</a>
    </div>
</div>
<?php endif; ?>

<!-- QUICK STATS -->
<div class="grid-4 home-quick-stats">
    <div class="stat-box" style="border: 1px solid var(--border-accent);">
        <?php if ($net['active'] > 0 || $net['total'] > 0): ?>
            <div class="stat-number" style="color: var(--accent);"><?php echo $net['active']; ?></div>
            <div class="stat-label">Active Devices</div>
        <?php else: ?>
            <div class="stat-number" style="color: var(--text-muted);">—</div>
            <div class="stat-label">No Network Scan Yet</div>
        <?php endif; ?>
    </div>
    <div class="stat-box" style="border: 1px solid var(--border-accent);">
        <div class="stat-number" style="color: var(--text-primary);"><?php echo number_format($mem['lessons']); ?></div>
        <div class="stat-label"><?php echo $mem['lessons'] === 0 ? 'No Lessons Yet' : 'Active Lessons'; ?></div>
    </div>
    <div class="stat-box" style="border: 1px solid var(--border-accent);">
        <?php if ($learn['actions'] > 0): ?>
            <div class="stat-number" style="color: var(--accent);"><?php echo $learn['success_rate']; ?>%</div>
            <div class="stat-label">Success Rate</div>
        <?php else: ?>
            <div class="stat-number" style="color: var(--text-muted);">—</div>
            <div class="stat-label">No Tasks Yet</div>
        <?php endif; ?>
    </div>
    <div class="stat-box" style="border: 1px solid var(--border-accent);">
        <div class="stat-number" style="color: var(--purple);"><?php echo number_format($mem['thoughts']); ?></div>
        <div class="stat-label"><?php echo $mem['thoughts'] === 0 ? 'No Thoughts Yet' : 'Thoughts'; ?></div>
    </div>
</div>

<!-- PRIORITY ROW: Learning + Self-Improvement + System Status (moved above) -->
<div class="grid-3" style="margin-bottom: 20px; align-items: stretch;">
    <!-- LEARNING -->
    <div class="home-section priority-card" style="margin-bottom: 0;">
        <div class="home-section-header">
            <span class="home-section-title">📚 Learning</span>
            <a href="kali_mind.php" class="home-section-link">Details →</a>
        </div>
        <div class="grid-2" style="gap: 10px;">
            <div class="stat-box" style="padding: 14px; display:flex; flex-direction:column; justify-content:center;">
                <div class="stat-number" style="font-size: 1.5rem;"><?php echo number_format($mem['lessons']); ?></div>
                <div class="stat-label"><?php echo $mem['lessons'] === 0 ? 'No Lessons Yet' : 'Active Lessons'; ?></div>
            </div>
            <div class="stat-box" style="padding: 14px; display:flex; flex-direction:column; justify-content:center;">
                <div class="stat-number" style="font-size: 1.5rem; color: var(--blue);"><?php echo $learn['patterns']; ?></div>
                <div class="stat-label"><?php echo $learn['patterns'] === 0 ? 'No Patterns Yet' : 'Patterns'; ?></div>
            </div>
        </div>
        <div class="card meta-goals-card" style="padding: 12px 14px; margin-top: 12px; flex: 1 1 0; display:flex; flex-direction:column; justify-content:space-around; min-height: 0;">
            <div class="meta-compact-goal">
                <span class="meta-compact-domain">success</span>
                <div class="meta-compact-bar"><div class="meta-compact-fill" style="--fill: <?php echo max(1, min(100, (float)$learn['success_rate'])); ?>%;"></div></div>
                <span class="meta-compact-pct"><?php echo round($learn['success_rate']); ?>%</span>
            </div>
            <div class="meta-compact-goal">
                <span class="meta-compact-domain">missions</span>
                <div class="meta-compact-bar"><div class="meta-compact-fill" style="--fill: <?php echo max(1, min(100, (int)$learn['missions'] * 10)); ?>%;"></div></div>
                <span class="meta-compact-pct"><?php echo (int)$learn['missions']; ?></span>
            </div>
            <div class="meta-compact-goal">
                <span class="meta-compact-domain">thoughts</span>
                <?php
                  $thoughts_cap = 500;
                  $thoughts_pct = max(1, min(100, (int)$mem['thoughts'] / $thoughts_cap * 100));
                ?>
                <div class="meta-compact-bar"><div class="meta-compact-fill" style="--fill: <?php echo $thoughts_pct; ?>%;"></div></div>
                <span class="meta-compact-pct"><?php echo number_format((int)$mem['thoughts']); ?></span>
            </div>
            <div class="meta-compact-goal">
                <span class="meta-compact-domain">actions</span>
                <?php
                  $actions_cap = 100;
                  $actions_pct = max(1, min(100, (int)$recent_actions_count / $actions_cap * 100));
                ?>
                <div class="meta-compact-bar"><div class="meta-compact-fill" style="--fill: <?php echo $actions_pct; ?>%;"></div></div>
                <span class="meta-compact-pct"><?php echo (int)$recent_actions_count; ?></span>
            </div>
        </div>
    </div>

    <!-- SELF-IMPROVEMENT / METACOGNITION -->
    <?php if ($meta_goals_active > 0 || $meta_guards_count > 0): ?>
    <div class="home-section self-improve-section priority-card" style="margin-bottom: 0;">
        <div class="home-section-header">
            <span class="home-section-title">🧠 Self-Improvement</span>
            <a href="kali_mind.php" class="home-section-link">Full view →</a>
        </div>
        <div class="grid-3" style="gap: 10px; margin-bottom: 12px;">
            <div class="stat-box" style="padding: 14px; display:flex; flex-direction:column; justify-content:center;">
                <div class="stat-number" style="font-size: 1.5rem; color: var(--purple);"><?php echo $meta_goals_active; ?></div>
                <div class="stat-label">Goals</div>
            </div>
            <div class="stat-box" style="padding: 14px; display:flex; flex-direction:column; justify-content:center;">
                <div class="stat-number" style="font-size: 1.5rem; color: var(--blue);"><?php echo $meta_guards_count; ?></div>
                <div class="stat-label">Guards</div>
            </div>
            <div class="stat-box" style="padding: 14px; display:flex; flex-direction:column; justify-content:center;">
                <div class="stat-number" style="font-size: 1.5rem; color: var(--accent);"><?php echo $meta_practice_total; ?></div>
                <div class="stat-label">Practice</div>
            </div>
        </div>
        <?php if (!empty($meta_goals_summary)): ?>
        <div class="card meta-goals-card" style="padding: 12px 14px; flex: 1 1 0; display:flex; flex-direction:column; justify-content:space-around; min-height: 0;">
            <?php foreach ($meta_goals_summary as $g):
                $baseline = (float)($g['baseline_value'] ?? 0);
                $current = (float)($g['current_value'] ?? $baseline);
                $target = $g['target_value'];
                $progress = 0;
                if ($target && is_numeric($target) && (float)$target > $baseline) {
                    $progress = ($current - $baseline) / ((float)$target - $baseline) * 100;
                    $progress = max(0, min(100, $progress));
                }
            ?>
            <div class="meta-compact-goal">
                <span class="meta-compact-domain"><?php echo htmlspecialchars($g['target_domain']); ?></span>
                <div class="meta-compact-bar">
                    <div class="meta-compact-fill" style="--fill: <?php echo max(1, $progress); ?>%;"></div>
                </div>
                <span class="meta-compact-pct"><?php echo round($progress); ?>%</span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="home-section priority-card" style="margin-bottom: 0;">
        <div class="home-section-header">
            <span class="home-section-title">🧠 Self-Improvement</span>
            <a href="kali_mind.php" class="home-section-link">Full view →</a>
        </div>
        <p class="text-muted text-sm" style="padding: 8px 0;">No active goals yet. Set one in Mind → Goals.</p>
    </div>
    <?php endif; ?>

    <!-- SYSTEM STATUS (moved from right column) -->
    <div class="home-section priority-card" style="margin-bottom: 0;">
        <div class="home-section-header">
            <span class="home-section-title">📈 System Status</span>
        </div>

        <!-- SECURITY MODE BADGE -->
        <div class="security-badge" id="securityBadge" style="border-color: <?php echo $security_hex; ?>44;">
            <span class="security-badge-icon" id="secIcon"><?php echo $security_icon; ?></span>
            <div class="security-badge-info">
                <div class="security-badge-label">Security Mode</div>
                <div class="security-badge-mode" id="secMode" style="color: <?php echo $security_hex; ?>;">
                    <?php echo htmlspecialchars($security_mode); ?>
                </div>
                <?php if ($security_since): ?>
                <div class="security-badge-since" id="secSince">Since: <?php echo htmlspecialchars($security_since); ?></div>
                <?php else: ?>
                <div class="security-badge-since" id="secSince"></div>
                <?php endif; ?>
                <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;" id="secDesc">
                    <?php
                    $descs = ['NORMAL'=>'Full autonomy. All systems nominal.',
                              'VIGILANT'=>'Heightened awareness. Security alerts active.',
                              'RESTRICTED'=>'Reduced autonomy. Plan approval required.',
                              'BLACKOUT'=>'Autonomy suspended. No proactive actions.'];
                    echo htmlspecialchars($descs[$security_mode] ?? '');
                    ?>
                </div>
            </div>
            <div class="security-badge-controls">
                <button class="sec-btn sec-btn-normal"     onclick="setSecMode('NORMAL')"     title="Normal">🟢</button>
                <button class="sec-btn sec-btn-vigilant"   onclick="setSecMode('VIGILANT')"   title="Vigilant">🟡</button>
                <button class="sec-btn sec-btn-restricted" onclick="setSecMode('RESTRICTED')" title="Restricted">🟠</button>
                <button class="sec-btn sec-btn-blackout"   onclick="setSecMode('BLACKOUT')"   title="Blackout">🔴</button>
                <button class="sec-btn sec-btn-revert"     onclick="setSecMode('REVERT')"     title="Revert">↩️</button>
            </div>
        </div>
        <div class="card" style="padding: 12px 14px;">
            <div class="sys-status-row">
                <span class="sys-status-label">🤖 Kali</span>
                <span class="sys-status-value <?php echo $auto_status['running'] ? 'sys-online' : 'sys-offline'; ?>">
                    ● <?php echo $auto_status['running'] ? 'ONLINE' : 'OFFLINE'; ?>
                </span>
            </div>
            <div class="sys-status-row">
                <span class="sys-status-label">🧠 Model</span>
                <span class="sys-status-value font-mono text-blue" style="font-size: 0.78rem;"><?php echo htmlspecialchars($model); ?></span>
            </div>
            <div class="sys-status-row">
                <span class="sys-status-label">🛡️ Network</span>
                <span class="sys-status-value <?php echo $cron_active ? 'sys-online' : 'sys-offline'; ?>">
                    ● <?php echo $cron_active ? 'ACTIVE' : 'INACTIVE'; ?>
                </span>
            </div>
            <div class="sys-status-row">
                <span class="sys-status-label">💾 Memory</span>
                <span class="sys-status-value text-accent"><?php echo $mem['db_size']; ?> MB</span>
            </div>
            <div class="sys-status-row">
                <span class="sys-status-label">⚡ Actions (24h)</span>
                <span class="sys-status-value"><?php echo number_format($recent_actions_count); ?>
                    <?php if ($recent_errors > 0): ?>
                        <span class="text-red">(<?php echo $recent_errors; ?> err)</span>
                    <?php endif; ?>
                </span>
            </div>
        </div>
    </div>
</div>

<div class="grid-2">
    <!-- LEFT COLUMN -->
    <div>
        <!-- THOUGHTS -->
        <div class="home-section">
            <div class="home-section-header">
                <span class="home-section-title">💭 Current Thoughts</span>
                <a href="kali_mind.php" class="home-section-link">See all →</a>
            </div>
            <?php if (!empty($thoughts)): ?>
                <?php foreach ($thoughts as $t): ?>
                <div class="thought-card">
                    <?php echo htmlspecialchars($t['thought']); ?>
                    <div class="thought-meta">
                        <?php echo htmlspecialchars($t['category'] ?? 'general'); ?>
                        &middot; <?php echo date('M d, g:i A', strtotime($t['created_at'] . ' UTC')); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted text-sm">No thoughts recorded yet.</p>
            <?php endif; ?>
        </div>

        <!-- Network Surveillance removed (view at reports.php?page=network) -->
    </div>

    <!-- RIGHT COLUMN -->
    <div>
        <!-- PENDING PLANS WIDGET -->
        <div class="home-section" id="pendingPlansSection" style="display:none;">
            <div class="home-section-header">
                <span class="home-section-title">📋 Pending Plans <span id="plansBadge" style="background:#ef4444;color:#fff;border-radius:10px;padding:1px 7px;font-size:0.75rem;margin-left:6px;"></span></span>
            </div>
            <div id="pendingPlansList"></div>
        </div>

        <!-- CALENDAR WIDGET -->
        <div class="home-section">
            <div class="home-section-header">
                <span class="home-section-title">📅 Today's Schedule</span>
                <a href="calendar.php" class="home-section-link">Full calendar →</a>
            </div>
            <div id="homeCalWidget" style="min-height: 60px;">
                <p class="text-muted text-sm">Loading...</p>
            </div>
        </div>

        <!-- QUICK ACTIONS -->
        <div class="home-section">
            <div class="home-section-header">
                <span class="home-section-title">⚡ Quick Actions</span>
            </div>
            <div class="grid-3" style="gap: 10px;">
                <a href="chat_window.php" class="quick-link">
                    <span class="quick-link-icon">💬</span>
                    <span class="quick-link-label">Chat</span>
                    <span class="quick-link-desc">Talk to Kali</span>
                </a>
                <a href="kali_mind.php" class="quick-link" style="border-color: rgba(167,139,250,0.3);">
                    <span class="quick-link-icon">🧠</span>
                    <span class="quick-link-label" style="color: var(--purple);">Mind</span>
                    <span class="quick-link-desc">Goals, Practice & Journal</span>
                </a>
                <a href="memory.php" class="quick-link">
                    <span class="quick-link-icon">💾</span>
                    <span class="quick-link-label">Memory</span>
                    <span class="quick-link-desc">Search memories</span>
                </a>
                <a href="knowledge.php" class="quick-link" style="border-color: rgba(255,193,7,0.3);">
                    <span class="quick-link-icon">📚</span>
                    <span class="quick-link-label text-gold">Knowledge</span>
                    <span class="quick-link-desc">Files & Research</span>
                </a>
                <a href="calendar.php" class="quick-link" style="border-color: var(--accent-glow);">
                    <span class="quick-link-icon">📅</span>
                    <span class="quick-link-label text-accent">Calendar</span>
                    <span class="quick-link-desc">Tasks & Reminders</span>
                </a>
            </div>
        </div>

        <!-- SYSTEM STATUS moved up into the priority row -->

        <!-- Learning + Self-Improvement moved above, after the hero -->
    </div>
</div>

<script>
// Calendar widget on home page
(function() {
    fetch('calendar_api.php?action=today')
        .then(r => r.json())
        .then(d => {
            if (!d.ok) return;
            const el = document.getElementById('homeCalWidget');
            if (!el) return;

            let html = '';
            const today = d.today || [];
            const upcoming = d.upcoming || [];

            if (today.length === 0 && upcoming.length === 0) {
                html = '<p class="text-muted text-sm">No events today. <a href="calendar.php" style="color:var(--accent);">Add one →</a></p>';
            } else {
                today.forEach(ev => {
                    const icon = ev.event_type === 'task' ? '📋' : ev.event_type === 'event' ? '📅' : '⏰';
                    const time = ev.event_time ? ev.event_time.substring(0,5) : 'All day';
                    const pColor = ev.priority === 'high' ? 'var(--red)' : ev.priority === 'low' ? 'var(--text-muted)' : 'var(--blue)';
                    html += `<div style="display:flex;align-items:center;gap:8px;padding:6px 0;border-bottom:1px solid var(--border);font-size:0.85rem;">
                        <span style="color:${pColor};font-family:var(--mono);font-size:0.78rem;min-width:50px;">${time}</span>
                        <span>${icon} ${ev.title}</span>
                        ${!ev.active ? '<span class="badge badge-red" style="font-size:0.6rem;">OFF</span>' : ''}
                        ${ev.status === 'completed' ? '<span class="badge badge-green" style="font-size:0.6rem;">DONE</span>' : ''}
                    </div>`;
                });
                if (upcoming.length > 0) {
                    html += '<div style="margin-top:10px;font-size:0.75rem;color:var(--text-muted);font-weight:600;">UPCOMING</div>';
                    upcoming.slice(0, 3).forEach(ev => {
                        const icon = ev.event_type === 'task' ? '📋' : '⏰';
                        html += `<div style="display:flex;align-items:center;gap:8px;padding:4px 0;font-size:0.8rem;color:var(--text-secondary);">
                            <span style="font-family:var(--mono);font-size:0.72rem;min-width:80px;">${ev.event_date}</span>
                            <span>${icon} ${ev.title}</span>
                        </div>`;
                    });
                }
            }
            el.innerHTML = html;
        })
        .catch(() => {
            const el = document.getElementById('homeCalWidget');
            if (el) el.innerHTML = '<p class="text-muted text-sm">Calendar loading...</p>';
        });
})();

// Auto-refresh dynamic sections every 30s (pauses when tab hidden)
(function() {
    let timer = null;

    function refresh() {
        fetch('api/kali_home_data.php?t=' + Date.now())
            .then(r => r.json())
            .then(d => {
                // Update hero stats
                if (d.messages !== undefined) {
                    document.querySelectorAll('.home-hero-stats strong').forEach((el, i) => {
                        const vals = [d.messages, d.active_devices, d.missions, d.success_rate + '%', d.actions_24h];
                        if (vals[i] !== undefined) el.textContent = vals[i].toLocaleString ? vals[i].toLocaleString() : vals[i];
                    });
                }
            })
            .catch(() => {});
    }

    function start() { if (!timer) timer = setInterval(refresh, 30000); }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }

    document.addEventListener('visibilitychange', () => document.hidden ? stop() : start());
    start();
})();

// Pending Plans widget
(function() {
    function loadPlans() {
        fetch('api/pending_plans.php?action=list&status=pending')
            .then(r => r.json())
            .then(d => {
                const section = document.getElementById('pendingPlansSection');
                const list    = document.getElementById('pendingPlansList');
                const badge   = document.getElementById('plansBadge');
                if (!section || !list) return;

                const plans = d.plans || [];
                if (plans.length === 0) {
                    section.style.display = 'none';
                    return;
                }

                section.style.display = '';
                badge.textContent = plans.length;

                list.innerHTML = plans.map(p => {
                    const rev = p.reversible ? '<span style="color:#10b981;font-size:0.75rem;">↩️ Reversible</span>'
                                             : '<span style="color:#ef4444;font-size:0.75rem;">⚠️ Irreversible</span>';
                    const steps = (p.steps || []).map((s,i) => `<li style="margin:2px 0;">${i+1}. ${escHtml(s)}</li>`).join('');
                    const stepsHtml = steps ? `<ol style="margin:6px 0 0 16px;padding:0;font-size:0.8rem;color:var(--text-muted);">${steps}</ol>` : '';
                    const reason = p.reason ? `<div style="font-size:0.78rem;color:var(--text-muted);margin-top:4px;">Reason: ${escHtml(p.reason)}</div>` : '';
                    const risks  = p.risks  ? `<div style="font-size:0.78rem;color:#f59e0b;margin-top:2px;">⚠️ ${escHtml(p.risks)}</div>` : '';
                    const scope  = p.scope  ? `<div style="font-size:0.78rem;color:var(--text-muted);margin-top:2px;">Scope: ${escHtml(p.scope)}</div>` : '';

                    return `<div style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;margin-bottom:10px;background:var(--bg-card);">
                        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;">
                            <div style="font-size:0.88rem;font-weight:600;color:var(--text-primary);">${escHtml(p.action)}</div>
                            ${rev}
                        </div>
                        ${scope}${reason}${risks}${stepsHtml}
                        <div style="display:flex;gap:8px;margin-top:10px;align-items:center;">
                            <button onclick="planAction('approve','${escHtml(p.plan_id)}')"
                                style="padding:5px 14px;border-radius:6px;border:none;background:#10b981;color:#fff;font-size:0.8rem;cursor:pointer;font-weight:600;">
                                ✅ Approve
                            </button>
                            <button onclick="planAction('reject','${escHtml(p.plan_id)}')"
                                style="padding:5px 14px;border-radius:6px;border:none;background:#ef4444;color:#fff;font-size:0.8rem;cursor:pointer;font-weight:600;">
                                ❌ Reject
                            </button>
                            <span style="font-size:0.72rem;color:var(--text-muted);">${escHtml(p.plan_id)}</span>
                        </div>
                    </div>`;
                }).join('');
            })
            .catch(() => {});
    }

    window.planAction = function(action, planId) {
        const note = action === 'reject' ? (prompt('Rejection reason (optional):') || '') : '';
        fetch('api/pending_plans.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action, plan_id: planId, note})
        })
        .then(r => r.json())
        .then(d => { if (d.success) loadPlans(); })
        .catch(() => {});
    };

    function escHtml(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    loadPlans();
    setInterval(loadPlans, 30000); // refresh every 30s
})();

// Security Mode Controls
(function() {
    const COLORS = {
        NORMAL: '#10b981', VIGILANT: '#f59e0b',
        RESTRICTED: '#f97316', BLACKOUT: '#ef4444'
    };
    const ICONS = {
        NORMAL: '🟢', VIGILANT: '🟡', RESTRICTED: '🟠', BLACKOUT: '🔴'
    };

    const DESCS = {
        NORMAL:     'Full autonomy. All systems nominal.',
        VIGILANT:   'Heightened awareness. Security alerts active.',
        RESTRICTED: 'Reduced autonomy. Plan approval required.',
        BLACKOUT:   'Autonomy suspended. No proactive actions.',
    };

    window.setSecMode = function(mode) {
        // Confirm destructive modes
        if (mode === 'BLACKOUT' && !confirm('Engage BLACKOUT? This will suspend Kali\'s autonomy.')) return;
        fetch('api/lockdown.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: mode})
        })
        .then(r => r.json())
        .then(d => {
            if (d.success) updateSecBadge(d.mode, d.color, d.since, d.desc);
        })
        .catch(() => {});
    };

    function updateSecBadge(mode, color, since, desc) {
        const hex     = COLORS[mode] || color || '#10b981';
        const icon    = ICONS[mode]  || '🟢';
        const badge   = document.getElementById('securityBadge');
        const modeEl  = document.getElementById('secMode');
        const iconEl  = document.getElementById('secIcon');
        const sinceEl = document.getElementById('secSince');
        const descEl  = document.getElementById('secDesc');
        if (!badge) return;
        badge.style.borderColor = hex + '44';
        if (modeEl)  { modeEl.textContent = mode; modeEl.style.color = hex; }
        if (iconEl)  { iconEl.textContent = icon; }
        if (sinceEl && since) { sinceEl.textContent = 'Since: ' + since; }
        if (descEl)  { descEl.textContent = desc || DESCS[mode] || ''; }
    }

    // Poll for changes every 10s
    function pollSec() {
        fetch('api/lockdown.php?action=status')
            .then(r => r.json())
            .then(d => { if (d.mode) updateSecBadge(d.mode, d.color, d.since, d.desc); })
            .catch(() => {});
    }
    setInterval(pollSec, 10000);
})();
</script>

<?php require_once 'includes/footer.php'; ?>
