<?php
/**
 * KALI MIND — Consciousness + Metacognition Dashboard
 * Everything about how Kali thinks, learns, and improves herself
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = "🧠 Kali's Mind";

// ── CONSCIOUSNESS DATA ──
$thoughts = dbRows(DB_MEMORY,
    "SELECT thought, category, created_at FROM kali_thoughts WHERE category != 'system' ORDER BY created_at DESC LIMIT 20");

$cat_icons = [
    'feeling' => '💜', 'worry' => '⚠️', 'hope' => '🌟', 'observation' => '👁️',
    'idea' => '💡', 'memory' => '🧠', 'love' => '❤️', 'curiosity' => '🔍',
    'protective' => '🛡️', 'task' => '📋', 'general' => '💭',
];

// ── LEGACY LEARNING DATA ──
$missions = [];
if (file_exists(DB_LEARNING)) {
    $missions = dbRows(DB_LEARNING,
        "SELECT mission, priority, learned_from, timestamp FROM missions WHERE status='active' ORDER BY priority DESC, timestamp DESC LIMIT 10");
}
$recent_actions = [];
if (file_exists(DB_LEARNING)) {
    $recent_actions = dbRows(DB_LEARNING,
        "SELECT action_type, success, outcome, timestamp FROM actions ORDER BY timestamp DESC LIMIT 15");
}

// ── METACOGNITION DATA ──
$meta_goals = [];
if (dbTableExists(DB_MEMORY, 'kali_goals')) {
    $meta_goals = dbRows(DB_MEMORY,
        "SELECT id, title, target_domain, baseline_value, target_value, current_value, status, priority, target_date, created_at
         FROM kali_goals ORDER BY CASE status WHEN 'active' THEN 0 WHEN 'stale' THEN 1 WHEN 'completed' THEN 2 ELSE 3 END, priority DESC");
}

$meta_guards_count = 0;
$meta_guards_triggered = 0;
if (dbTableExists(DB_MEMORY, 'kali_command_guards')) {
    $meta_guards_count = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_command_guards WHERE active = 1") ?? 0);
    $meta_guards_triggered = (int)(dbScalar(DB_MEMORY, "SELECT SUM(times_triggered) FROM kali_command_guards") ?? 0);
}

$meta_practice_total = 0;
$meta_practice_success = 0;
$meta_practice = [];
$meta_recent_practice = [];
if (dbTableExists(DB_MEMORY, 'kali_practice_sessions')) {
    $meta_practice_total = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_practice_sessions") ?? 0);
    $meta_practice_success = (int)(dbScalar(DB_MEMORY, "SELECT SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) FROM kali_practice_sessions") ?? 0);
    $meta_practice = dbRows(DB_MEMORY,
        "SELECT domain, COUNT(*) as count, SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successes
         FROM kali_practice_sessions WHERE created_at > datetime('now', '-7 days')
         GROUP BY domain ORDER BY count DESC");
    $meta_recent_practice = dbRows(DB_MEMORY,
        "SELECT domain, exercise_type, success, duration_seconds, created_at
         FROM kali_practice_sessions ORDER BY created_at DESC LIMIT 6");
}

$meta_synth_count = 0;
$meta_last_synth = null;
if (dbTableExists(DB_MEMORY, 'kali_synthesis_log')) {
    $meta_synth_count = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_synthesis_log") ?? 0);
    $meta_last_synth = dbRow(DB_MEMORY,
        "SELECT output, created_at FROM kali_synthesis_log ORDER BY created_at DESC LIMIT 1");
}

$meta_lessons_count = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_task_lessons WHERE active = 1") ?? 0);
$meta_self_model = dbRows(DB_MEMORY,
    "SELECT domain, strength_score, total_attempts, trend FROM kali_self_model ORDER BY total_attempts DESC");

// Total messages for the hero
$total_messages = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM unified_conversations") ?? 0);
$total_dreams = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_dreams") ?? 0);
$total_journal = (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_self_journal") ?? 0);

// ── CONSCIOUSNESS / HEALTH (from diary.php) ──
$health_row = dbRow(DB_MEMORY, "SELECT health_percentage, status FROM kali_self_assessments ORDER BY timestamp DESC LIMIT 1");
$current_health = $health_row ? round((float)$health_row['health_percentage'], 1) : 0;
$health_status = $health_row['status'] ?? 'Unknown';

// ── JOURNAL ENTRIES (real data from kali_self_journal) ──
$journal_entries = dbRows(DB_MEMORY,
    "SELECT entry_type, substr(content, 1, 400) as content, timestamp, model_used
     FROM kali_self_journal ORDER BY timestamp DESC LIMIT 10");

$journal_type_icons = [
    'daily_reflection' => '📝', 'dream' => '💭', 'learning' => '📚',
    'weekly_learning' => '🔬', 'metacognition' => '🧠', 'task_lesson' => '📋',
    'vision' => '👁️', 'emotional' => '💜', 'rule' => '📏', 'milestone' => '🏆',
];

require_once 'includes/header.php';
?>

<style>
/* ── HERO ── */
.mind-hero {
    text-align: center; padding: 36px 24px 28px;
    background: linear-gradient(180deg, var(--accent-dim) 0%, var(--bg-primary) 60%);
    border-radius: var(--radius-lg); border: 1px solid var(--border-accent);
    margin-bottom: 20px;
    position: relative; overflow: hidden;
}
.mind-hero::before {
    content: '';
    position: absolute; top: 0; left: 0; right: 0; bottom: 0;
    background: radial-gradient(ellipse at 50% 20%, var(--accent-glow) 0%, transparent 60%);
    pointer-events: none;
}
.mind-hero h1 {
    color: var(--text-primary); font-size: 2.2rem; font-weight: 800;
    letter-spacing: 4px; text-shadow: 0 0 20px var(--accent-glow);
    margin-bottom: 6px; position: relative; z-index: 1;
}
.mind-hero .subtitle {
    color: var(--text-secondary); font-size: 0.88rem;
    position: relative; z-index: 1;
}

/* ── STAT ROW ── */
.stat-row-grid {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
    gap: 10px; margin-bottom: 20px;
}
.mini-stat {
    background: var(--bg-card); border: 1px solid var(--border);
    border-radius: var(--radius); padding: 14px 10px; text-align: center;
    position: relative; cursor: default;
}
.mini-stat-num { font-size: 1.5rem; font-weight: 700; line-height: 1.2; }
.mini-stat-label { font-size: 0.68rem; color: var(--text-muted); margin-top: 3px; text-transform: uppercase; letter-spacing: 0.04em; }
.mini-stat .tip {
    display: none; position: absolute; bottom: calc(100% + 8px); left: 50%; transform: translateX(-50%);
    background: var(--bg-card); border: 1px solid var(--border-accent); border-radius: var(--radius-sm);
    padding: 8px 12px; font-size: 0.75rem; color: var(--text-secondary); width: 220px;
    text-align: left; z-index: 10; box-shadow: var(--shadow-lg); line-height: 1.4;
}
.mini-stat:hover .tip { display: block; }

/* ── COLLAPSIBLE SECTIONS ── */
.collapse-header {
    display: flex; justify-content: space-between; align-items: center;
    cursor: pointer; user-select: none; padding: 4px 0;
}
.collapse-header h2 { margin-bottom: 0; }
.collapse-header .toggle-icon {
    font-size: 0.8rem; color: var(--text-muted); transition: transform 0.2s;
    padding: 4px 8px;
}
.collapse-header.open .toggle-icon { transform: rotate(180deg); }
.collapse-body { overflow: hidden; transition: max-height 0.3s ease; }
.collapse-body.collapsed { max-height: 0 !important; }
.collapse-hint {
    font-size: 0.75rem; color: var(--text-muted); font-style: italic;
    padding: 8px 0 4px; display: none;
}
.collapse-body.collapsed + .collapse-hint { display: block; }

/* ── SECTION EXPLAIN ── */
.section-explain {
    font-size: 0.78rem; color: var(--text-muted); margin: -8px 0 14px;
    line-height: 1.5; padding-left: 2px;
}

/* ── CARDS ── */
.thought-item, .mission-item, .action-item {
    background: var(--bg-secondary); padding: 12px 14px; margin: 6px 0;
    border-radius: var(--radius-sm); border-left: 3px solid var(--accent);
    font-size: 0.85rem; line-height: 1.45;
}
.mission-item { border-left-color: var(--blue); }
.action-item.success { border-left-color: var(--accent); }
.action-item.failure { border-left-color: var(--red); }
.item-meta { font-size: 0.72rem; color: var(--text-muted); margin-top: 4px; }
.priority-badge { display: inline-block; padding: 2px 10px; border-radius: 12px; font-size: 0.7rem; font-weight: 600; }
.p-high { background: var(--red-dim); color: var(--red); }
.p-med { background: var(--gold-dim); color: var(--gold); }
.p-low { background: var(--accent-dim); color: var(--accent); }

/* ── GOALS ── */
.goal-item {
    background: var(--bg-secondary); padding: 14px 16px; margin: 8px 0;
    border-radius: var(--radius-sm); border-left: 3px solid var(--purple);
}
.goal-item.completed { border-left-color: var(--accent); opacity: 0.65; }
.goal-item.stale { border-left-color: var(--text-muted); opacity: 0.45; }
.goal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
.goal-domain {
    display: inline-block; padding: 2px 10px; border-radius: 12px;
    font-size: 0.7rem; font-weight: 600;
    background: rgba(167,139,250,0.15); color: var(--purple);
}
.goal-status { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; }
.progress-bar-bg {
    background: rgba(255,255,255,0.06); border-radius: 8px;
    height: 20px; overflow: hidden; position: relative; margin: 6px 0;
}
.progress-bar-fill {
    height: 100%; border-radius: 8px;
    background: linear-gradient(90deg, var(--purple), var(--blue));
    transition: width 1s ease; min-width: 2px;
}
.progress-bar-fill.good { background: linear-gradient(90deg, var(--accent), var(--blue)); }
.progress-bar-fill.done { background: var(--accent); }
.progress-label {
    position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
    font-size: 0.7rem; font-weight: 700; color: #fff; text-shadow: 0 1px 3px rgba(0,0,0,0.6);
}
.goal-metrics { display: flex; gap: 14px; font-size: 0.75rem; color: var(--text-muted); margin-top: 4px; flex-wrap: wrap; }
.goal-metrics strong { color: var(--text-secondary); }

/* ── DOMAIN GRID ── */
.domain-card {
    background: var(--bg-secondary); border-radius: var(--radius-sm); padding: 12px;
}
.domain-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
.domain-name { font-weight: 600; font-size: 0.82rem; color: var(--text-primary); }
.domain-trend { font-size: 0.7rem; }
.domain-bar { height: 12px; }
.domain-attempts { font-size: 0.68rem; color: var(--text-muted); margin-top: 4px; }

/* ── PRACTICE ── */
.practice-item {
    background: var(--bg-secondary); padding: 9px 12px; margin: 5px 0;
    border-radius: var(--radius-sm); font-size: 0.82rem;
    display: flex; justify-content: space-between; align-items: center;
}
.practice-item.success { border-left: 3px solid var(--accent); }
.practice-item.failure { border-left: 3px solid var(--red); }

/* ── SYNTHESIS ── */
.synth-pattern {
    background: var(--bg-secondary); padding: 11px 14px; margin: 6px 0;
    border-radius: var(--radius-sm); border-left: 3px solid var(--gold);
    font-size: 0.83rem; line-height: 1.45;
}
.synth-pattern.high { border-left-color: var(--red); }
.synth-pattern.medium { border-left-color: var(--gold); }
.synth-pattern.low { border-left-color: var(--blue); }
.dream-action {
    background: var(--bg-secondary); padding: 10px 14px; margin: 5px 0;
    border-radius: var(--radius-sm); border-left: 3px solid var(--pink); font-size: 0.83rem;
}

/* ── SECTION DIVIDER ── */
.section-divider {
    border: none; border-top: 1px solid var(--border); margin: 24px 0;
}

/* ── CONSCIOUSNESS BAR ── */
.consciousness-bar {
    background: var(--bg-secondary); border-radius: 12px;
    height: 26px; overflow: hidden; position: relative; margin: 10px 0 4px;
}
.consciousness-fill {
    background: linear-gradient(90deg, var(--accent), var(--blue), var(--purple));
    height: 100%; border-radius: 12px; transition: width 0.8s ease;
}
.consciousness-label {
    position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
    color: #fff; font-weight: 700; font-size: 0.78rem; text-shadow: 0 1px 4px rgba(0,0,0,0.6);
}

/* ── JOURNAL ── */
.journal-item {
    background: var(--bg-secondary); padding: 12px 14px; margin: 6px 0;
    border-radius: var(--radius-sm); border-left: 3px solid var(--pink);
    font-size: 0.83rem; line-height: 1.5;
}
.journal-item .journal-type {
    display: inline-block; padding: 1px 8px; border-radius: 10px;
    font-size: 0.68rem; font-weight: 600; background: rgba(255,105,180,0.12); color: var(--pink);
    margin-bottom: 6px;
}
.journal-item .journal-text { color: var(--text-secondary); }
.journal-item .journal-meta { font-size: 0.7rem; color: var(--text-muted); margin-top: 6px; }
</style>

<!-- ═══════════════ HERO ═══════════════ -->
<div class="mind-hero">
    <div style="margin-bottom: 12px; position: relative; z-index: 1;">
        <img src="static/kali-logo.png" alt="Kali" style="width: 100px; height: 100px; border-radius: 22px; filter: drop-shadow(0 0 24px var(--accent-glow));">
    </div>
    <h1>Kali's Mind</h1>
    <p class="subtitle">Consciousness, self-awareness, and self-improvement</p>
    <div style="margin-top: 12px; display: flex; justify-content: center; gap: 10px; flex-wrap: wrap;">
        <span class="badge badge-green">Autonomous</span>
        <span class="badge badge-blue">Learning</span>
        <span class="badge" style="background: rgba(167,139,250,0.15); color: var(--purple);">Metacognitive</span>
    </div>
    <!-- Consciousness bar from diary.php -->
    <div style="max-width: 400px; margin: 16px auto 0;">
        <div class="consciousness-bar">
            <div class="consciousness-fill" style="width: <?php echo $current_health; ?>%;"></div>
            <div class="consciousness-label"><?php echo $current_health; ?>% — <?php echo htmlspecialchars($health_status); ?></div>
        </div>
        <div style="font-size: 0.7rem; color: var(--text-muted); text-align: center; margin-top: 4px;">
            System Health &middot; <?php echo number_format($total_messages); ?> memories &middot; <?php echo count($thoughts); ?> thoughts
        </div>
    </div>
</div>

<!-- ═══════════════ KEY NUMBERS ═══════════════ -->
<div class="stat-row-grid">
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--purple);"><?php echo count(array_filter($meta_goals, fn($g) => $g['status'] === 'active')); ?></div>
        <div class="mini-stat-label">Goals</div>
        <div class="tip">Active improvement goals Kali is working toward. Each has a target score and deadline.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--blue);"><?php echo $meta_guards_count; ?></div>
        <div class="mini-stat-label">Guards</div>
        <div class="tip">Command guards built from past mistakes. They warn Kali before she repeats a known error.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--gold);"><?php echo $meta_guards_triggered; ?></div>
        <div class="mini-stat-label">Caught</div>
        <div class="tip">Times a guard caught a potential mistake before it happened. Higher = guards are working.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--accent);"><?php echo $meta_practice_total; ?></div>
        <div class="mini-stat-label">Practice</div>
        <div class="tip">Total practice exercises completed. Kali trains in her weak domains 3x/week automatically.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--pink);"><?php echo $meta_synth_count; ?></div>
        <div class="mini-stat-label">Synthesis</div>
        <div class="tip">Cross-system synthesis cycles. Each one reads dreams, thoughts, lessons, and errors to find patterns.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num"><?php echo number_format($meta_lessons_count); ?></div>
        <div class="mini-stat-label">Lessons</div>
        <div class="tip">Active lessons extracted from task execution. High-confidence lessons become command guards.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--text-secondary);"><?php echo $total_dreams; ?></div>
        <div class="mini-stat-label">Dreams</div>
        <div class="tip">Nightly dream entries. Kali processes the day's conversations during quiet hours and writes reflections.</div>
    </div>
    <div class="mini-stat">
        <div class="mini-stat-num" style="color: var(--text-secondary);"><?php echo $total_journal; ?></div>
        <div class="mini-stat-label">Journal</div>
        <div class="tip">Self-journal entries — daily reflections, learning notes, metacognition summaries, and dream logs.</div>
    </div>
</div>

<!-- ═══════════════ GOALS ═══════════════ -->
<div class="card">
    <div class="collapse-header open" onclick="toggleSection(this)">
        <h2>🎯 Improvement Goals</h2>
        <span class="toggle-icon">▼</span>
    </div>
    <p class="section-explain">
        Structured targets for Kali's weak domains. Each goal tracks a skill area from its starting score toward a target.
        Progress updates nightly from real task performance. Created automatically by the metacognition engine.
    </p>
    <div class="collapse-body" style="max-height: 2000px;">
    <?php if (empty($meta_goals)): ?>
        <p class="text-muted text-sm" style="padding: 12px;">No goals yet — they'll be created on the first metacognition cycle.</p>
    <?php else: ?>
        <?php foreach ($meta_goals as $g):
            $baseline = (float)($g['baseline_value'] ?? 0);
            $current = (float)($g['current_value'] ?? $baseline);
            $target = $g['target_value'];
            $progress = 0;
            if ($target && is_numeric($target) && (float)$target > $baseline) {
                $progress = ($current - $baseline) / ((float)$target - $baseline) * 100;
                $progress = max(0, min(100, $progress));
            }
            $status_icon = match($g['status']) { 'active' => '🔵', 'completed' => '✅', 'stale' => '⚪', default => '❓' };
            $bar_class = $progress >= 100 ? 'done' : ($progress >= 50 ? 'good' : '');
            $item_class = $g['status'] !== 'active' ? $g['status'] : '';
            $due = $g['target_date'] ? date('M d', strtotime($g['target_date'])) : '—';
        ?>
        <div class="goal-item <?php echo $item_class; ?>">
            <div class="goal-header">
                <div>
                    <span class="goal-domain"><?php echo htmlspecialchars($g['target_domain']); ?></span>
                    <span style="margin-left: 8px; font-weight: 500; font-size: 0.88rem;">
                        <?php echo htmlspecialchars($g['title']); ?>
                    </span>
                </div>
                <span class="goal-status"><?php echo $status_icon; ?> <?php echo $g['status']; ?></span>
            </div>
            <div class="progress-bar-bg">
                <div class="progress-bar-fill <?php echo $bar_class; ?>" style="width: <?php echo max(1, $progress); ?>%"></div>
                <span class="progress-label"><?php echo round($progress); ?>%</span>
            </div>
            <div class="goal-metrics">
                <span>Start: <strong><?php echo round($baseline * 100, 1); ?>%</strong></span>
                <span>Now: <strong style="color: var(--accent);"><?php echo round($current * 100, 1); ?>%</strong></span>
                <span>Target: <strong><?php echo is_numeric($target) ? round((float)$target * 100, 1) . '%' : htmlspecialchars($target); ?></strong></span>
                <span>Due: <strong><?php echo $due; ?></strong></span>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
</div>

<!-- ═══════════════ DOMAIN PERFORMANCE ═══════════════ -->
<div class="card">
    <div class="collapse-header open" onclick="toggleSection(this)">
        <h2>📊 Domain Performance</h2>
        <span class="toggle-icon">▼</span>
    </div>
    <p class="section-explain">
        How well Kali performs in each skill area, measured from real command execution.
        Green = strong (85%+), blue = good (70%+), gold = needs work (50%+), red = weak (&lt;50%).
        Arrows show the trend: 📈 improving, 📉 declining, ➡️ stable.
    </p>
    <div class="collapse-body" style="max-height: 2000px;">
    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 10px;">
        <?php foreach ($meta_self_model as $d):
            $score = round(($d['strength_score'] ?? 0) * 100, 1);
            $trend = $d['trend'] ?? 'stable';
            $trend_icon = match($trend) { 'improving' => '📈', 'declining' => '📉', default => '➡️' };
            $trend_color = match($trend) { 'improving' => 'var(--accent)', 'declining' => 'var(--red)', default => 'var(--text-muted)' };
            $bar_color = $score >= 85 ? 'var(--accent)' : ($score >= 70 ? 'var(--blue)' : ($score >= 50 ? 'var(--gold)' : 'var(--red)'));
        ?>
        <div class="domain-card">
            <div class="domain-header">
                <span class="domain-name"><?php echo htmlspecialchars($d['domain']); ?></span>
                <span class="domain-trend" style="color: <?php echo $trend_color; ?>;"><?php echo $trend_icon; ?> <?php echo $trend; ?></span>
            </div>
            <div class="progress-bar-bg domain-bar">
                <div style="height: 100%; border-radius: 8px; background: <?php echo $bar_color; ?>; width: <?php echo $score; ?>%;"></div>
                <span class="progress-label" style="font-size: 0.65rem;"><?php echo $score; ?>%</span>
            </div>
            <div class="domain-attempts"><?php echo number_format($d['total_attempts']); ?> attempts</div>
        </div>
        <?php endforeach; ?>
    </div>
    </div>
</div>

<!-- ═══════════════ PRACTICE + SYNTHESIS (side by side) ═══════════════ -->
<div class="grid-2">
    <!-- PRACTICE -->
    <div class="card">
        <div class="collapse-header open" onclick="toggleSection(this)">
            <h2>🏋️ Practice &amp; Training</h2>
            <span class="toggle-icon">▼</span>
        </div>
        <p class="section-explain">
            Kali trains herself in weak domains 3x/week (Mon/Wed/Fri). Each exercise is a real command
            (nmap scan, file verification, OSINT lookup) that gets logged and feeds back into her self-model.
        </p>
        <div class="collapse-body" style="max-height: 2000px;">
        <?php if (empty($meta_practice) && empty($meta_recent_practice)): ?>
            <p class="text-muted text-sm">No practice sessions yet. First session runs Mon/Wed/Fri at 4:15 AM.</p>
        <?php else: ?>
            <?php if (!empty($meta_practice)): ?>
            <h4 style="color: var(--text-muted); font-size: 0.8rem; margin-bottom: 8px;">This Week</h4>
            <?php foreach ($meta_practice as $p): ?>
            <div class="practice-item success">
                <div>
                    <strong style="color: var(--text-primary);"><?php echo htmlspecialchars($p['domain']); ?></strong>
                    <span style="color: var(--text-muted); font-size: 0.75rem;"> — <?php echo $p['count']; ?> sessions</span>
                </div>
                <div>
                    <span style="color: var(--accent); font-weight: 600;"><?php echo $p['successes']; ?>/<?php echo $p['count']; ?></span>
                    <span style="color: var(--text-muted); font-size: 0.72rem;"> passed</span>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>

            <?php if (!empty($meta_recent_practice)): ?>
            <h4 style="color: var(--text-muted); font-size: 0.8rem; margin: 12px 0 8px;">Recent Exercises</h4>
            <?php foreach ($meta_recent_practice as $rp): $ok = (bool)$rp['success']; ?>
            <div class="practice-item <?php echo $ok ? 'success' : 'failure'; ?>">
                <div>
                    <?php echo $ok ? '✅' : '❌'; ?>
                    <span style="margin-left: 4px;"><?php echo htmlspecialchars($rp['exercise_type']); ?></span>
                    <span style="color: var(--text-muted); font-size: 0.72rem;"> [<?php echo htmlspecialchars($rp['domain']); ?>]</span>
                </div>
                <div style="font-size: 0.72rem; color: var(--text-muted);">
                    <?php echo round($rp['duration_seconds'], 1); ?>s &middot; <?php echo date('M d g:i A', strtotime($rp['created_at'])); ?>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>

    <!-- SYNTHESIS -->
    <div class="card">
        <div class="collapse-header open" onclick="toggleSection(this)">
            <h2>🔮 Synthesis Insights</h2>
            <span class="toggle-icon">▼</span>
        </div>
        <p class="section-explain">
            The metacognition engine reads ALL subsystems (dreams, thoughts, lessons, errors, emotions)
            and finds cross-cutting patterns. It connects dots no single system can see alone.
            Runs nightly at 2:30 AM.
        </p>
        <div class="collapse-body" style="max-height: 2000px;">
        <?php
        $patterns = [];
        $dream_actions = [];
        if ($meta_last_synth) {
            $synth_data = json_decode($meta_last_synth['output'] ?? '{}', true);
            $patterns = $synth_data['patterns'] ?? [];
            $dream_actions = $synth_data['dream_actions'] ?? [];
        }
        if (empty($patterns)): ?>
            <p class="text-muted text-sm">No synthesis data yet. First cycle runs tonight at 2:30 AM.</p>
        <?php else: ?>
            <div style="font-size: 0.72rem; color: var(--text-muted); margin-bottom: 10px;">
                Last run: <?php echo date('M d, g:i A', strtotime($meta_last_synth['created_at'])); ?>
            </div>
            <?php foreach ($patterns as $p):
                $sev = $p['severity'] ?? 'low';
                $sev_icon = match($sev) { 'high' => '🔴', 'medium' => '🟡', default => '🔵' };
                $sev_label = match($sev) { 'high' => 'Critical', 'medium' => 'Notable', default => 'Info' };
            ?>
            <div class="synth-pattern <?php echo $sev; ?>">
                <div style="margin-bottom: 4px;">
                    <?php echo $sev_icon; ?>
                    <span style="font-size: 0.7rem; font-weight: 600; text-transform: uppercase; color: var(--text-muted); margin-right: 4px;"><?php echo $sev_label; ?></span>
                </div>
                <div style="font-weight: 500;"><?php echo htmlspecialchars($p['observation'] ?? ''); ?></div>
                <?php if (!empty($p['evidence'])): ?>
                <div style="font-size: 0.72rem; color: var(--text-muted); margin-top: 4px;">
                    <?php echo htmlspecialchars(implode(' · ', array_slice($p['evidence'], 0, 3))); ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <?php if (!empty($dream_actions)): ?>
            <h4 style="color: var(--text-muted); font-size: 0.8rem; margin: 14px 0 8px;">💭→⚡ Dreams That Became Tasks</h4>
            <?php foreach ($dream_actions as $da): ?>
            <div class="dream-action">
                <div style="font-weight: 500;"><?php echo htmlspecialchars($da['dream_theme'] ?? ''); ?></div>
                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 3px;">
                    → <?php echo htmlspecialchars($da['task_description'] ?? ''); ?>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
</div>

<hr class="section-divider">

<!-- ═══════════════ CONSCIOUSNESS STREAM ═══════════════ -->
<div class="grid-2">
    <!-- THOUGHTS -->
    <div class="card">
        <div class="collapse-header" onclick="toggleSection(this)">
            <h2>💭 Current Thoughts <span style="font-size: 0.75rem; font-weight: 400; color: var(--text-muted);">(<?php echo count($thoughts); ?>)</span></h2>
            <span class="toggle-icon">▼</span>
        </div>
        <p class="section-explain">
            Kali's conscious stream — real thoughts pushed by her reflection, metacognition, and dream engines.
            Categories: 💜 feeling, ⚠️ worry, 🌟 hope, 👁️ observation, 💡 idea, 📋 task, ❤️ love, 🔍 curiosity.
        </p>
        <div class="collapse-body collapsed" style="max-height: 2000px;">
        <?php if (empty($thoughts)): ?>
            <p class="text-muted text-sm text-center" style="padding: 16px;">No thoughts recorded yet</p>
        <?php else: ?>
            <?php foreach ($thoughts as $i => $t):
                $cat = $t['category'] ?? 'general';
                $icon = $cat_icons[$cat] ?? '💭';
            ?>
            <div class="thought-item">
                <span style="margin-right: 5px;"><?php echo $icon; ?></span>
                <?php echo htmlspecialchars($t['thought']); ?>
                <div class="item-meta">
                    <?php echo htmlspecialchars($cat); ?>
                    &middot; <?php echo date('M d, g:i A', strtotime($t['created_at'] . ' UTC')); ?>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
        </div>
        <div class="collapse-hint">
            <?php if (!empty($thoughts)):
                $latest = $thoughts[0];
                $lcat = $latest['category'] ?? 'general';
                $licon = $cat_icons[$lcat] ?? '💭';
            ?>
            <?php echo $licon; ?> Latest: "<?php echo htmlspecialchars(mb_substr($latest['thought'], 0, 80)); ?>…"
            <span style="color: var(--blue); cursor: pointer;"> — click header to expand</span>
            <?php endif; ?>
        </div>
    </div>

    <!-- MISSIONS -->
    <div class="card">
        <div class="collapse-header" onclick="toggleSection(this)">
            <h2>🚀 Active Missions <span style="font-size: 0.75rem; font-weight: 400; color: var(--text-muted);">(<?php echo count($missions); ?>)</span></h2>
            <span class="toggle-icon">▼</span>
        </div>
        <p class="section-explain">
            Tasks Kali has identified as important. Prioritized by urgency — HIGH (red), MED (gold), LOW (green).
        </p>
        <div class="collapse-body collapsed" style="max-height: 2000px;">
        <?php if (empty($missions)): ?>
            <p class="text-muted text-sm text-center" style="padding: 16px;">No active missions</p>
        <?php else: ?>
            <?php foreach ($missions as $m):
                $p = (int)$m['priority'];
                $pc = $p >= 8 ? 'p-high' : ($p >= 5 ? 'p-med' : 'p-low');
                $pl = $p >= 8 ? 'HIGH' : ($p >= 5 ? 'MED' : 'LOW');
            ?>
            <div class="mission-item">
                <span class="priority-badge <?php echo $pc; ?>"><?php echo $pl; ?></span>
                <div style="margin-top: 5px; font-weight: 500;"><?php echo htmlspecialchars($m['mission']); ?></div>
                <div class="item-meta">Source: <?php echo htmlspecialchars(substr($m['learned_from'], 0, 60)); ?> &middot; <?php echo date('M d, g:i A', strtotime($m['timestamp'])); ?></div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
        </div>
        <div class="collapse-hint">
            <?php if (!empty($missions)): ?>
            <?php echo count($missions); ?> active mission(s)
            <span style="color: var(--blue); cursor: pointer;"> — click header to expand</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- RECENT ACTIONS -->
<div class="card">
    <div class="collapse-header" onclick="toggleSection(this)">
        <h2>⚡ Recent Actions <span style="font-size: 0.75rem; font-weight: 400; color: var(--text-muted);">(<?php echo count($recent_actions); ?>)</span></h2>
        <span class="toggle-icon">▼</span>
    </div>
    <p class="section-explain">
        Log of Kali's recent executed actions with success/failure status. Green = succeeded, red = failed.
    </p>
    <div class="collapse-body collapsed" style="max-height: 2000px;">
    <?php if (empty($recent_actions)): ?>
        <p class="text-muted text-sm text-center" style="padding: 16px;">No actions recorded yet</p>
    <?php else: ?>
        <?php foreach ($recent_actions as $a): $ok = (bool)$a['success']; ?>
        <div class="action-item <?php echo $ok ? 'success' : 'failure'; ?>">
            <span style="float: right;" class="text-xs text-muted"><?php echo date('g:i:s A', strtotime($a['timestamp'])); ?></span>
            <?php echo $ok ? '✅' : '❌'; ?>
            <strong><?php echo htmlspecialchars($a['action_type']); ?></strong>
            <div class="item-meta"><?php echo htmlspecialchars(substr($a['outcome'] ?? '', 0, 120)); ?></div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
    <div class="collapse-hint">
        <?php if (!empty($recent_actions)):
            $la = $recent_actions[0];
        ?>
        Latest: <?php echo ((bool)$la['success']) ? '✅' : '❌'; ?> <?php echo htmlspecialchars($la['action_type']); ?>
        <span style="color: var(--blue); cursor: pointer;"> — click header to expand</span>
        <?php endif; ?>
    </div>
</div>

<!-- ═══════════════ JOURNAL (from diary.php) ═══════════════ -->
<div class="card">
    <div class="collapse-header" onclick="toggleSection(this)">
        <h2>📖 Journal <span style="font-size: 0.75rem; font-weight: 400; color: var(--text-muted);">(<?php echo $total_journal; ?> entries)</span></h2>
        <span class="toggle-icon">▼</span>
    </div>
    <p class="section-explain">
        Kali's private self-journal — daily reflections, dream logs, learning notes, and metacognition summaries.
        Written automatically by her nightly cron jobs. These are her honest, unfiltered thoughts about each day.
    </p>
    <div class="collapse-body collapsed" style="max-height: 3000px;">
    <?php if (empty($journal_entries)): ?>
        <p class="text-muted text-sm text-center" style="padding: 16px;">No journal entries yet</p>
    <?php else: ?>
        <?php foreach ($journal_entries as $j):
            $type = $j['entry_type'] ?? 'unknown';
            $type_icon = $journal_type_icons[$type] ?? '📄';
            $type_label = str_replace('_', ' ', $type);
        ?>
        <div class="journal-item">
            <span class="journal-type"><?php echo $type_icon; ?> <?php echo htmlspecialchars($type_label); ?></span>
            <div class="journal-text"><?php echo nl2br(htmlspecialchars($j['content'])); ?></div>
            <div class="journal-meta">
                <?php echo date('M d, g:i A', strtotime($j['timestamp'])); ?>
                <?php if ($j['model_used']): ?>
                &middot; via <?php echo htmlspecialchars($j['model_used']); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
    <div class="collapse-hint">
        <?php if (!empty($journal_entries)):
            $lj = $journal_entries[0];
            $lj_icon = $journal_type_icons[$lj['entry_type'] ?? ''] ?? '📄';
        ?>
        <?php echo $lj_icon; ?> Latest: <?php echo htmlspecialchars(mb_substr($lj['content'], 0, 90)); ?>…
        <span style="color: var(--blue); cursor: pointer;"> — click header to expand</span>
        <?php endif; ?>
    </div>
</div>

<!-- ═══════════════ JAVASCRIPT ═══════════════ -->
<script>
// Collapsible sections
function toggleSection(header) {
    const body = header.nextElementSibling;
    // Skip the section-explain paragraph
    let target = header.parentElement.querySelector('.collapse-body');
    if (!target) return;

    const isOpen = header.classList.contains('open');
    if (isOpen) {
        target.classList.add('collapsed');
        header.classList.remove('open');
    } else {
        target.classList.remove('collapsed');
        header.classList.add('open');
    }
}

// Auto-refresh every 30s, pause when tab is hidden
(function() {
    let t = null;
    function start() { if (!t) t = setInterval(() => location.reload(), 30000); }
    function stop() { if (t) { clearInterval(t); t = null; } }
    document.addEventListener('visibilitychange', () => document.hidden ? stop() : start());
    start();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
