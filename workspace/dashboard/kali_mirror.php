<?php
/**
 * KALI MIRROR — See Kali. Her mind, her soul, her actions, her shield.
 * The unified consciousness dashboard.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '🪞 Kali Mirror';

// Pre-load critical data for initial render (no flash of empty)
$model = getCurrentModel();
$presence = getKaliPresenceData();

// Heartbeat
$hb = dbRow(DB_MEMORY, "SELECT status, memory_usage_mb, cpu_percent, active_tasks, timestamp 
    FROM alive_heartbeat ORDER BY timestamp DESC LIMIT 1");

// Autonomous
$auto = ['running' => false, 'health' => 'unknown'];
$sf = WORKSPACE_PATH . '/kali_autonomous_status.json';
if (file_exists($sf)) {
    $sd = json_decode(file_get_contents($sf), true);
    if ($sd) $auto = ['running' => true, 'health' => $sd['health'] ?? 'unknown',
        'last_action' => $sd['last_action'] ?? '', 'actions_taken' => $sd['actions_taken'] ?? 0,
        'learning' => $sd['learning'] ?? []];
}

// Journal
$journal = dbRow(DB_MEMORY, "SELECT entry_type, content, model_used, timestamp 
    FROM kali_self_journal ORDER BY timestamp DESC LIMIT 1");

// Thoughts
$thoughts = dbRows(DB_MEMORY, "SELECT thought, category, priority, created_at 
    FROM kali_thoughts ORDER BY created_at DESC LIMIT 6");

// Ideas
$ideas = dbRows(DB_MEMORY, "SELECT idea, category, priority, status, created_at 
    FROM kali_ideas WHERE status != 'rejected' ORDER BY priority DESC LIMIT 4");

// Learning stats
$learn = ['actions' => 0, 'patterns' => 0, 'success_rate' => 0, 'improvements' => 0, 'missions' => 0];
$missions = []; $patterns = []; $improvements = [];
if (file_exists(DB_LEARNING)) {
    $learn['actions'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM actions") ?? 0);
    $learn['patterns'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM patterns WHERE confidence > 0.5") ?? 0);
    $learn['success_rate'] = round((float)(dbScalar(DB_LEARNING,
        "SELECT AVG(CASE WHEN success=1 THEN 100.0 ELSE 0.0 END) FROM actions WHERE timestamp > datetime('now', '-1 day')") ?? 0), 1);
    $learn['improvements'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM improvements WHERE implemented=0") ?? 0);
    $learn['missions'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM missions WHERE status='active'") ?? 0);
    $missions = dbRows(DB_LEARNING, "SELECT mission, priority, timestamp FROM missions WHERE status='active' ORDER BY priority DESC LIMIT 5");
    $patterns = dbRows(DB_LEARNING, "SELECT pattern_type AS pattern, `condition` AS context, confidence, success_count AS occurrences, failure_count AS failures FROM patterns ORDER BY confidence DESC LIMIT 6");
    $improvements = dbRows(DB_LEARNING, "SELECT category, suggestion FROM improvements WHERE implemented=0 ORDER BY timestamp DESC LIMIT 4");
}

// Behaviors
$behaviors = dbRows(DB_MEMORY, "SELECT behavior_key, behavior_value, confidence 
    FROM kali_learned_behaviors WHERE active=1 ORDER BY confidence DESC LIMIT 6");

// Recent actions
$recent_actions = [];
if (file_exists(DB_LEARNING)) {
    $recent_actions = dbRows(DB_LEARNING, "SELECT action_type, success, outcome, timestamp 
        FROM actions ORDER BY timestamp DESC LIMIT 8");
}

// Agents
$agents = dbRows(DB_MEMORY, "SELECT name, task, status, progress FROM active_agents WHERE status='running'");

// Shield
$net = ['total' => 0, 'active' => 0, 'unauthorized' => 0, 'new_today' => 0, 'last_scan' => null];
if (file_exists(DB_NETWORK)) {
    $net['total'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices") ?? 0);
    $net['active'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE status='active'") ?? 0);
    $net['unauthorized'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE is_authorized=0") ?? 0);
    $net['new_today'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE date(first_seen)=date('now')") ?? 0);
    $net['last_scan'] = dbScalar(DB_NETWORK, "SELECT MAX(scan_end) FROM kali_scans");
}

// Memory stats
$mem = [
    'messages' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages") ?? 0),
    'thoughts' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_thoughts") ?? 0),
    'journal_entries' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_self_journal") ?? 0),
    'db_size' => file_exists(DB_MEMORY) ? round(filesize(DB_MEMORY) / 1024 / 1024, 2) : 0,
];

// Growth
$growth = dbRows(DB_MEMORY, "SELECT metric_type, description, improvement_pct, achieved_at FROM kali_growth ORDER BY achieved_at DESC LIMIT 3");

// Visual memory
$captures = [];
$index_file = WORKSPACE_PATH . '/kali_visual_memory/INDEX.jsonl';
if (file_exists($index_file)) {
    $lines = array_reverse(file($index_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    foreach (array_slice($lines, 0, 6) as $line) {
        $d = json_decode($line, true);
        if ($d) $captures[] = $d;
    }
}

// 24h action stats
$actions_24h = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE created_at >= datetime('now', '-24 hours')") ?? 0);
$errors_24h = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM dashboard_actions WHERE status='error' AND created_at >= datetime('now', '-24 hours')") ?? 0);

require_once 'includes/header.php';
?>

<style>
/* === KALI MIRROR STYLES === */
:root {
    --glass: rgba(255,255,255,0.03);
    --glass-border: rgba(255,255,255,0.06);
    --glow-green: var(--green-dim);
    --glow-blue: rgba(0,212,255,0.15);
    --glow-red: rgba(255,68,68,0.15);
    --glow-gold: rgba(255,193,7,0.15);
    --glow-purple: rgba(168,85,247,0.15);
}

.mirror-identity {
    text-align: center;
    padding: 28px 24px 20px;
    background: linear-gradient(135deg, var(--glow-green), var(--glow-blue), rgba(168,85,247,0.06));
    border-radius: var(--radius-lg);
    border: 1px solid var(--border-accent);
    margin-bottom: 20px;
    position: relative;
    overflow: hidden;
}
.mirror-identity::before {
    content: '';
    position: absolute; top: 0; left: 0; right: 0; bottom: 0;
    background: radial-gradient(ellipse at 50% 0%, var(--accent-dim) 0%, transparent 70%);
    pointer-events: none;
}
.mirror-avatar {
    font-size: 3rem;
    display: inline-block;
    animation: float 3s ease-in-out infinite;
    filter: drop-shadow(0 0 20px var(--accent-glow));
}
@keyframes float {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-6px); }
}
.mirror-name {
    font-size: 1.8rem;
    font-weight: 800;
    background: linear-gradient(135deg, var(--accent), #00d4ff);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
    margin: 4px 0;
    letter-spacing: 2px;
}
.mirror-subtitle {
    color: var(--text-secondary);
    font-size: 0.88rem;
    margin-bottom: 14px;
}
.mirror-vitals {
    display: flex;
    justify-content: center;
    gap: 20px;
    flex-wrap: wrap;
    margin-top: 12px;
}
.vital {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 2px;
    min-width: 70px;
}
.vital-value {
    font-size: 1.2rem;
    font-weight: 700;
    color: var(--accent);
}
.vital-label {
    font-size: 0.68rem;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.5px;
}
.vital-value.blue { color: var(--blue); }
.vital-value.gold { color: var(--gold); }
.vital-value.red { color: var(--red); }
.vital-value.purple { color: #a855f7; }

/* Status badges row */
.mirror-status-row {
    display: flex;
    justify-content: center;
    gap: 8px;
    margin-top: 10px;
    flex-wrap: wrap;
}
.status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 12px;
    border-radius: 20px;
    font-size: 0.72rem;
    font-weight: 600;
    letter-spacing: 0.3px;
}
.pill-alive { background: var(--glow-green); color: var(--accent); border: 1px solid var(--accent-glow); }
.pill-learning { background: var(--glow-blue); color: var(--blue); border: 1px solid rgba(0,212,255,0.2); }
.pill-shield { background: var(--glow-gold); color: var(--gold); border: 1px solid rgba(255,193,7,0.2); }
.pill-alert { background: var(--glow-red); color: var(--red); border: 1px solid rgba(255,68,68,0.2); }

/* Pulse dot */
.pulse-live {
    width: 6px; height: 6px;
    border-radius: 50%;
    background: var(--accent);
    display: inline-block;
    animation: pulse-glow 2s infinite;
}
@keyframes pulse-glow {
    0%, 100% { box-shadow: 0 0 0 0 var(--accent-glow); }
    50% { box-shadow: 0 0 0 6px rgba(0,212,255,0); }
}

/* Glass cards */
.glass-card {
    background: var(--glass);
    border: 1px solid var(--glass-border);
    border-radius: var(--radius-lg);
    padding: 18px;
    backdrop-filter: blur(10px);
    transition: all 0.2s ease;
}
.glass-card:hover {
    border-color: rgba(255,255,255,0.1);
    box-shadow: 0 4px 24px rgba(0,0,0,0.2);
}
.glass-card h3 {
    font-size: 0.82rem;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 12px;
    display: flex;
    align-items: center;
    gap: 6px;
}
.glass-card h3 .card-icon { font-size: 1rem; }

/* Layout */
.mirror-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
    margin-bottom: 16px;
}
.mirror-grid-3 {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 16px;
    margin-bottom: 16px;
}
.mirror-full { grid-column: 1 / -1; }

/* Thought items */
.m-thought {
    padding: 10px 12px;
    margin: 6px 0;
    background: rgba(0,212,255,0.04);
    border-left: 3px solid var(--blue);
    border-radius: 0 var(--radius-sm) var(--radius-sm) 0;
    font-size: 0.84rem;
    color: var(--text-secondary);
    line-height: 1.4;
}
.m-thought .meta {
    font-size: 0.7rem;
    color: var(--text-muted);
    margin-top: 4px;
}

/* Mission items */
.m-mission {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 10px 12px;
    margin: 6px 0;
    background: var(--accent-dim);
    border-radius: var(--radius-sm);
    font-size: 0.84rem;
}
.m-mission-priority {
    min-width: 28px;
    height: 28px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.7rem;
    font-weight: 700;
    flex-shrink: 0;
}
.mp-high { background: var(--glow-red); color: var(--red); }
.mp-med { background: var(--glow-gold); color: var(--gold); }
.mp-low { background: var(--glow-green); color: var(--accent); }

/* Action feed */
.m-action {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 10px;
    margin: 4px 0;
    border-radius: var(--radius-sm);
    font-size: 0.8rem;
    background: rgba(255,255,255,0.02);
    border-left: 3px solid transparent;
}
.m-action.ok { border-left-color: var(--accent); }
.m-action.fail { border-left-color: var(--red); }
.m-action-time {
    font-family: var(--mono);
    font-size: 0.7rem;
    color: var(--text-muted);
    min-width: 44px;
}
.m-action-type { font-weight: 600; color: var(--text-primary); }
.m-action-detail {
    color: var(--text-muted);
    font-size: 0.75rem;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    flex: 1;
}

/* Pattern bars */
.m-pattern {
    margin: 8px 0;
}
.m-pattern-header {
    display: flex;
    justify-content: space-between;
    font-size: 0.8rem;
    margin-bottom: 4px;
}
.m-pattern-name { color: var(--text-secondary); font-weight: 500; }
.m-pattern-conf { color: var(--text-muted); font-family: var(--mono); font-size: 0.72rem; }
.m-pattern-bar {
    height: 4px;
    background: rgba(255,255,255,0.06);
    border-radius: 2px;
    overflow: hidden;
}
.m-pattern-fill {
    height: 100%;
    border-radius: 2px;
    background: linear-gradient(90deg, var(--accent), var(--blue));
    transition: width 0.6s ease;
}

/* Shield widget */
.shield-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.shield-stat {
    text-align: center;
    padding: 12px 8px;
    background: rgba(255,255,255,0.02);
    border-radius: var(--radius-sm);
}
.shield-stat-val {
    font-size: 1.4rem;
    font-weight: 700;
}
.shield-stat-lbl {
    font-size: 0.68rem;
    color: var(--text-muted);
    text-transform: uppercase;
    margin-top: 2px;
}

/* Journal */
.journal-entry {
    font-size: 0.84rem;
    color: var(--text-secondary);
    line-height: 1.6;
    max-height: 280px;
    overflow-y: auto;
    padding-right: 8px;
    white-space: pre-wrap;
}
.journal-entry::-webkit-scrollbar { width: 4px; }
.journal-entry::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }
.journal-meta {
    font-size: 0.72rem;
    color: var(--text-muted);
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid var(--glass-border);
}

/* Behavior chips */
.behavior-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    margin: 3px;
    background: rgba(255,255,255,0.03);
    border: 1px solid var(--glass-border);
    border-radius: 16px;
    font-size: 0.76rem;
}
.behavior-key { color: var(--text-muted); }
.behavior-val { color: var(--accent); font-weight: 600; }

/* Vision strip */
.vision-strip {
    display: flex;
    gap: 10px;
    overflow-x: auto;
    padding: 4px 0;
}
.vision-strip::-webkit-scrollbar { height: 4px; }
.vision-strip::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }
.vision-thumb {
    flex-shrink: 0;
    width: 160px;
    height: 100px;
    border-radius: var(--radius-sm);
    overflow: hidden;
    border: 1px solid var(--glass-border);
    position: relative;
    transition: all 0.2s ease;
}
.vision-thumb:hover { border-color: var(--accent); transform: scale(1.03); }
.vision-thumb img { width: 100%; height: 100%; object-fit: cover; }
.vision-thumb-label {
    position: absolute;
    bottom: 0; left: 0; right: 0;
    padding: 4px 8px;
    background: linear-gradient(transparent, rgba(0,0,0,0.8));
    font-size: 0.65rem;
    color: rgba(255,255,255,0.8);
}

/* Idea items */
.m-idea {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    padding: 8px 10px;
    margin: 4px 0;
    background: rgba(168,85,247,0.04);
    border-radius: var(--radius-sm);
    font-size: 0.82rem;
}
.idea-status {
    font-size: 0.65rem;
    padding: 2px 8px;
    border-radius: 10px;
    font-weight: 600;
    flex-shrink: 0;
}
.idea-active { background: var(--glow-green); color: var(--accent); }
.idea-pending { background: var(--glow-gold); color: var(--gold); }
.idea-done { background: var(--glow-blue); color: var(--blue); }

/* Empty state */
.m-empty {
    text-align: center;
    padding: 20px;
    color: var(--text-muted);
    font-size: 0.82rem;
    font-style: italic;
}

/* Responsive */
@media (max-width: 900px) {
    .mirror-grid { grid-template-columns: 1fr; }
    .mirror-grid-3 { grid-template-columns: 1fr; }
}

/* Section link */
.section-link {
    font-size: 0.72rem;
    color: var(--blue);
    text-decoration: none;
    margin-left: auto;
}
.section-link:hover { text-decoration: underline; }
</style>

<!-- ==================== IDENTITY & PRESENCE ==================== -->
<div class="mirror-identity">
    <div class="mirror-avatar" id="mirrorAvatar"><img src="static/kali-logo.png" alt="Kali" style="width: 90px; height: 90px; border-radius: 20px;"></div>
    <div class="mirror-name">KALI</div>
    <div class="mirror-subtitle">
        <span id="mirrorStatus"><?php echo $auto['running'] ? 'Autonomous & Active' : 'Initializing'; ?></span>
        &middot;
        <span class="font-mono" style="color: var(--blue);" id="mirrorModel"><?php echo htmlspecialchars($model); ?></span>
    </div>

    <div class="mirror-status-row">
        <span class="status-pill pill-alive"><span class="pulse-live"></span> <?php echo $auto['running'] ? 'ALIVE' : 'OFFLINE'; ?></span>
        <span class="status-pill pill-learning">🧠 <?php echo number_format($learn['actions']); ?> Actions Learned</span>
        <span class="status-pill pill-shield">🛡️ <?php echo $net['active']; ?> Devices Watched</span>
        <?php if ($net['unauthorized'] > 0): ?>
            <span class="status-pill pill-alert">⚠ <?php echo $net['unauthorized']; ?> Unauthorized</span>
        <?php endif; ?>
        <?php if ($errors_24h > 0): ?>
            <span class="status-pill pill-alert">❌ <?php echo $errors_24h; ?> Errors (24h)</span>
        <?php endif; ?>
    </div>

    <div class="mirror-vitals">
        <div class="vital">
            <span class="vital-value" id="vMemories"><?php echo number_format($mem['messages']); ?></span>
            <span class="vital-label">Memories</span>
        </div>
        <div class="vital">
            <span class="vital-value blue" id="vPatterns"><?php echo $learn['patterns']; ?></span>
            <span class="vital-label">Patterns</span>
        </div>
        <div class="vital">
            <span class="vital-value gold" id="vSuccess"><?php echo $learn['success_rate']; ?>%</span>
            <span class="vital-label">Success 24h</span>
        </div>
        <div class="vital">
            <span class="vital-value" id="vMissions"><?php echo $learn['missions']; ?></span>
            <span class="vital-label">Missions</span>
        </div>
        <div class="vital">
            <span class="vital-value purple" id="vActions24"><?php echo $actions_24h; ?></span>
            <span class="vital-label">Actions 24h</span>
        </div>
        <div class="vital">
            <span class="vital-value blue" id="vCPU"><?php echo $hb ? round($hb['cpu_percent'], 1) . '%' : '--'; ?></span>
            <span class="vital-label">CPU</span>
        </div>
        <div class="vital">
            <span class="vital-value gold" id="vRAM"><?php echo $hb ? round($hb['memory_usage_mb'], 0) . 'MB' : '--'; ?></span>
            <span class="vital-label">Memory</span>
        </div>
    </div>
</div>

<!-- ==================== MAIN GRID ==================== -->
<div class="mirror-grid">

    <!-- ========== LEFT COLUMN ========== -->
    <div>
        <!-- DIARY / JOURNAL -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">📖</span> Kali's Journal <a href="kali_mind.php" class="section-link">Full journal →</a></h3>
            <?php if ($journal): ?>
                <div class="journal-entry" id="journalContent"><?php
                    // Show first ~600 chars of the journal, clean
                    $content = $journal['content'];
                    if (strlen($content) > 800) {
                        $content = substr($content, 0, 800) . "\n\n... [read more in Mind page]";
                    }
                    echo htmlspecialchars($content);
                ?></div>
                <div class="journal-meta">
                    <?php echo htmlspecialchars($journal['entry_type']); ?>
                    &middot; <?php echo date('M d, Y \a\t H:i', strtotime($journal['timestamp'])); ?>
                    &middot; via <?php echo htmlspecialchars($journal['model_used'] ?? 'unknown'); ?>
                </div>
            <?php else: ?>
                <div class="m-empty">No journal entries yet — Kali hasn't written in her journal</div>
            <?php endif; ?>
        </div>

        <!-- THOUGHTS -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">💭</span> Current Thoughts <a href="kali_mind.php" class="section-link">Mind →</a></h3>
            <?php if (!empty($thoughts)): ?>
                <?php foreach ($thoughts as $t): ?>
                <div class="m-thought">
                    <?php echo htmlspecialchars($t['thought']); ?>
                    <div class="meta">
                        <?php echo htmlspecialchars($t['category'] ?? 'general'); ?>
                        &middot; <?php echo date('M d, H:i', strtotime($t['created_at'] . ' UTC')); ?>
                        <?php if ($t['priority'] >= 7): ?> &middot; <span style="color:var(--gold);">★ priority</span><?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="m-empty">Mind is quiet...</div>
            <?php endif; ?>
        </div>

        <!-- IDEAS -->
        <?php if (!empty($ideas)): ?>
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">💡</span> Kali's Ideas</h3>
            <?php foreach ($ideas as $idea): ?>
            <div class="m-idea">
                <span class="idea-status <?php echo $idea['status'] === 'done' ? 'idea-done' : ($idea['status'] === 'active' || $idea['status'] === 'in_progress' ? 'idea-active' : 'idea-pending'); ?>">
                    <?php echo strtoupper($idea['status']); ?>
                </span>
                <div>
                    <div style="color: var(--text-secondary);"><?php echo htmlspecialchars($idea['idea']); ?></div>
                    <div style="font-size: 0.7rem; color: var(--text-muted); margin-top: 2px;">
                        <?php echo htmlspecialchars($idea['category'] ?? ''); ?> &middot; P<?php echo $idea['priority']; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- MISSIONS -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🎯</span> Active Missions</h3>
            <?php if (!empty($missions)): ?>
                <?php foreach ($missions as $m):
                    $p = (int)$m['priority'];
                    $pc = $p >= 8 ? 'mp-high' : ($p >= 5 ? 'mp-med' : 'mp-low');
                ?>
                <div class="m-mission">
                    <span class="m-mission-priority <?php echo $pc; ?>">P<?php echo $p; ?></span>
                    <div>
                        <div style="color: var(--text-secondary); font-weight: 500;"><?php echo htmlspecialchars($m['mission']); ?></div>
                        <div style="font-size: 0.7rem; color: var(--text-muted);"><?php echo date('M d', strtotime($m['timestamp'])); ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="m-empty">No active missions</div>
            <?php endif; ?>
        </div>

        <!-- WHAT KALI KNOWS ABOUT MASTER -->
        <?php if (!empty($behaviors)): ?>
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🔮</span> What Kali Learned About Master</h3>
            <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                <?php foreach ($behaviors as $b): ?>
                <div class="behavior-chip">
                    <span class="behavior-key"><?php echo htmlspecialchars(str_replace('_', ' ', $b['behavior_key'])); ?>:</span>
                    <span class="behavior-val"><?php echo htmlspecialchars($b['behavior_value']); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- ========== RIGHT COLUMN ========== -->
    <div>
        <!-- LIVE ACTION FEED -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">⚡</span> Live Actions <a href="actions.php" class="section-link">Full log →</a></h3>
            <div id="actionFeed">
            <?php if (!empty($recent_actions)): ?>
                <?php foreach ($recent_actions as $a):
                    $ok = (bool)$a['success'];
                    $ts = strtotime($a['timestamp']);
                ?>
                <div class="m-action <?php echo $ok ? 'ok' : 'fail'; ?>">
                    <span class="m-action-time"><?php echo date('H:i', $ts); ?></span>
                    <span><?php echo $ok ? '✅' : '❌'; ?></span>
                    <span class="m-action-type"><?php echo htmlspecialchars($a['action_type']); ?></span>
                    <span class="m-action-detail"><?php echo htmlspecialchars(substr($a['outcome'] ?? '', 0, 80)); ?></span>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="m-empty">No recent actions</div>
            <?php endif; ?>
            </div>
        </div>

        <!-- ACTIVE AGENTS -->
        <?php if (!empty($agents)): ?>
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🤖</span> Active Agents</h3>
            <?php foreach ($agents as $ag): ?>
            <div style="padding: 10px; margin: 4px 0; background: rgba(0,212,255,0.04); border-radius: var(--radius-sm); border-left: 3px solid var(--blue);">
                <div style="font-weight: 600; font-size: 0.84rem; color: var(--text-primary);"><?php echo htmlspecialchars($ag['name']); ?></div>
                <div style="font-size: 0.75rem; color: var(--text-muted);"><?php echo htmlspecialchars($ag['task']); ?></div>
                <?php if ($ag['progress'] > 0): ?>
                <div class="m-pattern-bar" style="margin-top: 6px;">
                    <div class="m-pattern-fill" style="width: <?php echo $ag['progress']; ?>%;"></div>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- PATTERNS LEARNED -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🧬</span> Patterns Learned</h3>
            <?php if (!empty($patterns)): ?>
                <?php foreach ($patterns as $pat): ?>
                <div class="m-pattern">
                    <div class="m-pattern-header">
                        <span class="m-pattern-name"><?php echo htmlspecialchars($pat['pattern']); ?></span>
                        <span class="m-pattern-conf"><?php echo round($pat['confidence'] * 100); ?>% · <?php echo $pat['occurrences']; ?> runs</span>
                    </div>
                    <div class="m-pattern-bar">
                        <div class="m-pattern-fill" style="width: <?php echo round($pat['confidence'] * 100); ?>%;"></div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="m-empty">No patterns yet</div>
            <?php endif; ?>
        </div>

        <!-- SHIELD STATUS -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🛡️</span> Shield Status <a href="reports.php" class="section-link">Full report →</a></h3>
            <div class="shield-grid">
                <div class="shield-stat">
                    <div class="shield-stat-val" style="color: var(--accent);"><?php echo $net['active']; ?></div>
                    <div class="shield-stat-lbl">Active Devices</div>
                </div>
                <div class="shield-stat">
                    <div class="shield-stat-val" style="color: var(--blue);"><?php echo $net['total']; ?></div>
                    <div class="shield-stat-lbl">Total Known</div>
                </div>
                <div class="shield-stat">
                    <div class="shield-stat-val" style="color: <?php echo $net['unauthorized'] > 0 ? 'var(--red)' : 'var(--accent)'; ?>;"><?php echo $net['unauthorized']; ?></div>
                    <div class="shield-stat-lbl">Unauthorized</div>
                </div>
                <div class="shield-stat">
                    <div class="shield-stat-val" style="color: var(--gold);"><?php echo $net['new_today']; ?></div>
                    <div class="shield-stat-lbl">New Today</div>
                </div>
            </div>
            <?php if ($net['last_scan']): ?>
            <div style="text-align: center; margin-top: 10px; font-size: 0.72rem; color: var(--text-muted);">
                Last scan: <?php echo date('M d, H:i', strtotime($net['last_scan'])); ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- IMPROVEMENTS PENDING -->
        <?php if (!empty($improvements)): ?>
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">🔧</span> Pending Improvements <span style="margin-left: auto; font-size: 0.72rem; color: var(--gold);"><?php echo $learn['improvements']; ?> total</span></h3>
            <?php foreach ($improvements as $imp): ?>
            <div style="padding: 8px 10px; margin: 4px 0; background: rgba(255,193,7,0.04); border-radius: var(--radius-sm); font-size: 0.82rem;">
                <span style="color: var(--gold); font-size: 0.7rem; font-weight: 600;">[<?php echo htmlspecialchars($imp['category']); ?>]</span>
                <span style="color: var(--text-secondary);"><?php echo htmlspecialchars($imp['suggestion']); ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- GROWTH MILESTONES -->
        <?php if (!empty($growth)): ?>
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">📈</span> Growth Milestones</h3>
            <?php foreach ($growth as $g): ?>
            <div style="padding: 8px 10px; margin: 4px 0; background: var(--accent-dim); border-radius: var(--radius-sm); font-size: 0.82rem;">
                <span style="color: var(--accent); font-weight: 600;">+<?php echo round($g['improvement_pct']); ?>%</span>
                <span style="color: var(--text-secondary);"><?php echo htmlspecialchars($g['description']); ?></span>
                <div style="font-size: 0.68rem; color: var(--text-muted);"><?php echo htmlspecialchars($g['metric_type']); ?> &middot; <?php echo date('M d', strtotime($g['achieved_at'])); ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- MEMORY STATS -->
        <div class="glass-card" style="margin-bottom: 16px;">
            <h3><span class="card-icon">💾</span> Memory <a href="memory.php" class="section-link">Browse →</a></h3>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                <div style="text-align: center; padding: 8px; background: rgba(255,255,255,0.02); border-radius: var(--radius-sm);">
                    <div style="font-size: 1.1rem; font-weight: 700; color: var(--accent);"><?php echo number_format($mem['messages']); ?></div>
                    <div style="font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase;">Messages</div>
                </div>
                <div style="text-align: center; padding: 8px; background: rgba(255,255,255,0.02); border-radius: var(--radius-sm);">
                    <div style="font-size: 1.1rem; font-weight: 700; color: var(--blue);"><?php echo $mem['thoughts']; ?></div>
                    <div style="font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase;">Thoughts</div>
                </div>
                <div style="text-align: center; padding: 8px; background: rgba(255,255,255,0.02); border-radius: var(--radius-sm);">
                    <div style="font-size: 1.1rem; font-weight: 700; color: var(--gold);"><?php echo $mem['journal_entries']; ?></div>
                    <div style="font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase;">Journal</div>
                </div>
                <div style="text-align: center; padding: 8px; background: rgba(255,255,255,0.02); border-radius: var(--radius-sm);">
                    <div style="font-size: 1.1rem; font-weight: 700; color: #a855f7;"><?php echo $mem['db_size']; ?>MB</div>
                    <div style="font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase;">DB Size</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ==================== VISUAL MEMORY STRIP ==================== -->
<?php if (!empty($captures)): ?>
<div class="glass-card" style="margin-bottom: 16px;">
    <h3><span class="card-icon">👁️</span> Visual Memory <a href="visual_memory.php" class="section-link">Gallery →</a></h3>
    <div class="vision-strip">
        <?php foreach ($captures as $cap): ?>
        <a href="serve_image.php?path=<?php echo urlencode('kali_visual_memory/' . $cap['path']); ?>" target="_blank" class="vision-thumb">
            <img src="serve_image.php?path=<?php echo urlencode('kali_visual_memory/' . $cap['path']); ?>" 
                 alt="<?php echo htmlspecialchars($cap['description']); ?>" loading="lazy">
            <div class="vision-thumb-label"><?php echo htmlspecialchars(substr($cap['description'], 0, 40)); ?></div>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- ==================== AUTO-REFRESH ==================== -->
<script>
(function() {
    let timer = null;
    const INTERVAL = 15000; // 15s refresh

    async function refresh() {
        try {
            const r = await fetch('api/kali_mirror_data.php?section=all&t=' + Date.now());
            const d = await r.json();

            // Update vitals
            if (d.memory) {
                const el = document.getElementById('vMemories');
                if (el) el.textContent = Number(d.memory.messages).toLocaleString();
            }
            if (d.mind) {
                const s = d.mind.stats;
                const vp = document.getElementById('vPatterns');
                const vs = document.getElementById('vSuccess');
                const vm = document.getElementById('vMissions');
                if (vp) vp.textContent = s.patterns;
                if (vs) vs.textContent = s.success_rate + '%';
                if (vm) vm.textContent = s.missions;
            }
            if (d.actions) {
                const va = document.getElementById('vActions24');
                if (va) va.textContent = d.actions.actions_24h;
            }
            if (d.identity) {
                const hb = d.identity.heartbeat;
                if (hb) {
                    const vc = document.getElementById('vCPU');
                    const vr = document.getElementById('vRAM');
                    if (vc) vc.textContent = Math.round(hb.cpu_percent * 10) / 10 + '%';
                    if (vr) vr.textContent = Math.round(hb.memory_usage_mb) + 'MB';
                }
                const mm = document.getElementById('mirrorModel');
                if (mm && d.identity.model) mm.textContent = d.identity.model;
            }

            // Update action feed
            if (d.actions && d.actions.recent_learning) {
                const feed = document.getElementById('actionFeed');
                if (feed && d.actions.recent_learning.length > 0) {
                    feed.innerHTML = d.actions.recent_learning.map(a => {
                        const ok = a.success ? true : false;
                        const ts = new Date(a.timestamp + (a.timestamp.includes('T') ? '' : 'Z'));
                        const time = ts.toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
                        return `<div class="m-action ${ok ? 'ok' : 'fail'}">
                            <span class="m-action-time">${time}</span>
                            <span>${ok ? '✅' : '❌'}</span>
                            <span class="m-action-type">${a.action_type}</span>
                            <span class="m-action-detail">${(a.outcome || '').substring(0, 80)}</span>
                        </div>`;
                    }).join('');
                }
            }
        } catch(e) {
            console.warn('Mirror refresh failed:', e);
        }
    }

    function start() { if (!timer) timer = setInterval(refresh, INTERVAL); }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }

    document.addEventListener('visibilitychange', () => document.hidden ? stop() : start());
    start();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
