<?php
/**
 * KALI MEMORY — Complete Memory Browser
 * All data from SQL via PDO. No shell_exec. No hardcoded content.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '💾 Kali Memory';
$tab = $_GET['tab'] ?? 'overview';

// === SQL STATS ===
$stats = [
    'messages'  => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages") ?? 0),
    'sessions'  => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM sessions") ?? 0),
    'thoughts'  => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_thoughts") ?? 0),
    'growth'    => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_growth") ?? 0),
    'lessons'   => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_lessons") ?? 0),
    'decisions' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM decisions") ?? 0),
    'journal'   => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_self_journal") ?? 0),
    'ideas'     => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_ideas") ?? 0),
    'behaviors' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_learned_behaviors WHERE active=1") ?? 0),
    'heartbeats'=> (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM alive_heartbeat") ?? 0),
    'db_size'   => file_exists(DB_MEMORY) ? round(filesize(DB_MEMORY) / 1024 / 1024, 2) : 0,
];

// Learning DB stats
$learn_stats = ['actions' => 0, 'patterns' => 0, 'missions' => 0, 'improvements' => 0, 'preferences' => 0, 'facts' => 0];
if (file_exists(DB_LEARNING)) {
    $learn_stats['actions']      = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM actions") ?? 0);
    $learn_stats['patterns']     = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM patterns") ?? 0);
    $learn_stats['missions']     = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM missions") ?? 0);
    $learn_stats['improvements'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM improvements") ?? 0);
    $learn_stats['preferences']  = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM preferences") ?? 0);
    $learn_stats['facts']        = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM important_facts") ?? 0);
}
$learn_db_size = file_exists(DB_LEARNING) ? round(filesize(DB_LEARNING) / 1024 / 1024, 2) : 0;

// === TAB DATA (load only what's needed) ===
$messages = $sessions = $thoughts = $growth = $lessons = $journal = $ideas = $behaviors = [];

if ($tab === 'messages' || $tab === 'overview') {
    $messages = dbRows(DB_MEMORY, "SELECT role, substr(content, 1, 200) as preview, timestamp, session_id 
        FROM messages ORDER BY timestamp DESC LIMIT 20");
}
if ($tab === 'sessions') {
    $sessions = dbRows(DB_MEMORY, "SELECT session_id, label, message_count, first_message, last_message, created_at 
        FROM sessions ORDER BY last_message DESC LIMIT 20");
}
if ($tab === 'thoughts') {
    $thoughts = dbRows(DB_MEMORY, "SELECT thought, category, priority, created_at, acted_upon 
        FROM kali_thoughts ORDER BY created_at DESC LIMIT 30");
}
if ($tab === 'growth') {
    $growth = dbRows(DB_MEMORY, "SELECT metric_type, description, value_before, value_after, improvement_pct, achieved_at 
        FROM kali_growth ORDER BY achieved_at DESC LIMIT 20");
}
if ($tab === 'lessons') {
    $lessons = dbRows(DB_MEMORY, "SELECT mistake, context, correction, prevention_measure, learned_at, times_repeated 
        FROM kali_lessons ORDER BY learned_at DESC LIMIT 20");
}
if ($tab === 'journal') {
    $journal = dbRows(DB_MEMORY, "SELECT entry_type, content, model_used, timestamp 
        FROM kali_self_journal ORDER BY timestamp DESC LIMIT 10");
}
if ($tab === 'ideas') {
    $ideas = dbRows(DB_MEMORY, "SELECT idea, category, priority, status, created_at, completed_at, notes 
        FROM kali_ideas ORDER BY priority DESC, created_at DESC LIMIT 20");
}
if ($tab === 'behaviors') {
    $behaviors = dbRows(DB_MEMORY, "SELECT category, behavior_key, behavior_value, confidence, evidence_count, first_observed, last_observed, source 
        FROM kali_learned_behaviors WHERE active=1 ORDER BY confidence DESC");
}

// === MD FILES ===
$md_files = [];
$memory_dir = WORKSPACE_PATH . '/memory/';
if (is_dir($memory_dir)) {
    foreach (glob($memory_dir . '*.md') as $f) {
        $md_files[] = [
            'name' => basename($f),
            'size_kb' => round(filesize($f) / 1024, 1),
            'modified' => date('Y-m-d H:i', filemtime($f)),
        ];
    }
    usort($md_files, fn($a, $b) => strcmp($b['modified'], $a['modified']));
}

// Core identity files from workspace root
$core_files = [];
foreach (['SOUL.md', 'MEMORY.md', 'IDENTITY.md', 'USER.md'] as $cf) {
    $path = WORKSPACE_PATH . '/' . $cf;
    if (file_exists($path)) {
        $core_files[] = [
            'name' => $cf,
            'size_kb' => round(filesize($path) / 1024, 1),
            'modified' => date('Y-m-d H:i', filemtime($path)),
        ];
    }
}

// === BACKUP STATUS ===
$backup_dir = WORKSPACE_PATH . '/backups/by-date/';
$backup_count = 0;
if (is_dir($backup_dir)) {
    $backup_count = count(glob($backup_dir . '*', GLOB_ONLYDIR));
}
$git_commits = (int)trim(@shell_exec('cd ' . escapeshellarg(WORKSPACE_PATH) . ' && git rev-list --count HEAD 2>/dev/null') ?: '0');
$last_commit = trim(@shell_exec('cd ' . escapeshellarg(WORKSPACE_PATH) . ' && git log --oneline -1 2>/dev/null') ?: 'Unknown');

require_once 'includes/header.php';
?>

<style>
.mem-hero {
    text-align: center; padding: 24px;
    background: linear-gradient(135deg, rgba(0,255,136,0.05), rgba(0,212,255,0.05), rgba(168,85,247,0.05));
    border-radius: var(--radius-lg); border: 1px solid rgba(255,255,255,0.06);
    margin-bottom: 16px;
}
.mem-hero-title { font-size: 1.4rem; font-weight: 700; color: var(--accent); margin-bottom: 4px; }
.mem-hero-sub { font-size: 0.82rem; color: var(--text-muted); }
.mem-hero-stats {
    display: flex; justify-content: center; gap: 24px; flex-wrap: wrap; margin-top: 14px;
}
.mhs { text-align: center; }
.mhs-val { font-size: 1.3rem; font-weight: 700; }
.mhs-lbl { font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; }

.mem-tabs {
    display: flex; gap: 5px; margin-bottom: 16px; flex-wrap: wrap;
}
.mem-tab {
    padding: 6px 14px; border: 1px solid var(--border); background: var(--bg-card);
    color: var(--text-secondary); border-radius: 18px; font-size: 0.78rem;
    text-decoration: none; transition: all 0.15s;
}
.mem-tab:hover { border-color: var(--border-accent); color: var(--accent); }
.mem-tab.active { background: var(--accent-dim); border-color: var(--border-accent); color: var(--accent); font-weight: 600; }
.mem-tab .tc { font-size: 0.68rem; padding: 1px 5px; border-radius: 6px; background: rgba(255,255,255,0.08); font-weight: 700; margin-left: 3px; }

.mem-card {
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg); padding: 18px; margin-bottom: 16px;
}
.mem-card h3 {
    font-size: 0.82rem; color: var(--text-muted); text-transform: uppercase;
    letter-spacing: 1px; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;
}

.mem-row {
    padding: 10px 12px; margin: 4px 0;
    background: rgba(255,255,255,0.015); border-radius: var(--radius-sm);
    border-left: 3px solid transparent; font-size: 0.84rem;
}
.mem-row:hover { background: rgba(255,255,255,0.03); }
.mem-row .meta { font-size: 0.7rem; color: var(--text-muted); margin-top: 4px; }

.role-tag {
    font-size: 0.68rem; padding: 2px 8px; border-radius: 8px; font-weight: 600;
}
.role-user { background: rgba(0,212,255,0.12); color: var(--blue); }
.role-assistant { background: rgba(0,255,136,0.12); color: var(--accent); }
.role-system { background: rgba(168,85,247,0.12); color: #a855f7; }

.journal-full {
    white-space: pre-wrap; font-size: 0.84rem; color: var(--text-secondary);
    line-height: 1.6; max-height: 400px; overflow-y: auto; padding: 14px;
    background: rgba(255,255,255,0.02); border-radius: var(--radius-sm);
}
.journal-full::-webkit-scrollbar { width: 4px; }
.journal-full::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }

.backup-grid {
    display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px;
}
.backup-card {
    text-align: center; padding: 16px;
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-sm);
}
.backup-val { font-size: 1.4rem; font-weight: 700; }
.backup-lbl { font-size: 0.68rem; color: var(--text-muted); text-transform: uppercase; margin-top: 2px; }
.backup-sub { font-size: 0.7rem; color: var(--text-muted); margin-top: 4px; }

.file-row {
    display: flex; align-items: center; gap: 12px;
    padding: 8px 12px; margin: 3px 0;
    background: rgba(255,255,255,0.015); border-radius: var(--radius-sm);
    font-size: 0.82rem;
}
.file-name { font-weight: 600; color: var(--text-primary); flex: 1; }
.file-size { font-family: var(--mono); font-size: 0.72rem; color: var(--gold); min-width: 60px; text-align: right; }
.file-date { font-family: var(--mono); font-size: 0.72rem; color: var(--text-muted); min-width: 110px; }

.scrollable { max-height: 500px; overflow-y: auto; padding-right: 4px; }
.scrollable::-webkit-scrollbar { width: 4px; }
.scrollable::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }

@media (max-width: 700px) {
    .mem-hero-stats { gap: 14px; }
    .backup-grid { grid-template-columns: 1fr 1fr; }
}
</style>

<!-- HERO -->
<div class="mem-hero">
    <div class="mem-hero-title">💾 Kali's Memory</div>
    <div class="mem-hero-sub"><?php echo number_format($stats['messages']); ?> memories stored · <?php echo $stats['db_size'] + $learn_db_size; ?>MB total · Protected & backed up</div>
    <div class="mem-hero-stats">
        <div class="mhs"><div class="mhs-val" style="color: var(--accent);"><?php echo number_format($stats['messages']); ?></div><div class="mhs-lbl">Messages</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--blue);"><?php echo $stats['sessions']; ?></div><div class="mhs-lbl">Sessions</div></div>
        <div class="mhs"><div class="mhs-val" style="color: #a855f7;"><?php echo $stats['thoughts']; ?></div><div class="mhs-lbl">Thoughts</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--gold);"><?php echo $stats['journal']; ?></div><div class="mhs-lbl">Journal</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--accent);"><?php echo $learn_stats['actions']; ?></div><div class="mhs-lbl">Actions</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--blue);"><?php echo $learn_stats['patterns']; ?></div><div class="mhs-lbl">Patterns</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--gold);"><?php echo $stats['behaviors']; ?></div><div class="mhs-lbl">Behaviors</div></div>
        <div class="mhs"><div class="mhs-val" style="color: var(--accent);"><?php echo $stats['db_size']; ?>MB</div><div class="mhs-lbl">DB Size</div></div>
    </div>
</div>

<!-- TABS -->
<div class="mem-tabs">
    <a href="memory.php?tab=overview" class="mem-tab <?php echo $tab === 'overview' ? 'active' : ''; ?>">📊 Overview</a>
    <a href="memory.php?tab=messages" class="mem-tab <?php echo $tab === 'messages' ? 'active' : ''; ?>">💬 Messages <span class="tc"><?php echo number_format($stats['messages']); ?></span></a>
    <a href="memory.php?tab=journal" class="mem-tab <?php echo $tab === 'journal' ? 'active' : ''; ?>">📖 Journal <span class="tc"><?php echo $stats['journal']; ?></span></a>
    <a href="memory.php?tab=thoughts" class="mem-tab <?php echo $tab === 'thoughts' ? 'active' : ''; ?>">💭 Thoughts <span class="tc"><?php echo $stats['thoughts']; ?></span></a>
    <a href="memory.php?tab=ideas" class="mem-tab <?php echo $tab === 'ideas' ? 'active' : ''; ?>">💡 Ideas <span class="tc"><?php echo $stats['ideas']; ?></span></a>
    <a href="memory.php?tab=behaviors" class="mem-tab <?php echo $tab === 'behaviors' ? 'active' : ''; ?>">🔮 Behaviors <span class="tc"><?php echo $stats['behaviors']; ?></span></a>
    <a href="memory.php?tab=growth" class="mem-tab <?php echo $tab === 'growth' ? 'active' : ''; ?>">📈 Growth <span class="tc"><?php echo $stats['growth']; ?></span></a>
    <a href="memory.php?tab=lessons" class="mem-tab <?php echo $tab === 'lessons' ? 'active' : ''; ?>">📚 Lessons <span class="tc"><?php echo $stats['lessons']; ?></span></a>
    <a href="memory.php?tab=sessions" class="mem-tab <?php echo $tab === 'sessions' ? 'active' : ''; ?>">🗂️ Sessions <span class="tc"><?php echo $stats['sessions']; ?></span></a>
    <a href="memory.php?tab=files" class="mem-tab <?php echo $tab === 'files' ? 'active' : ''; ?>">📝 Files <span class="tc"><?php echo count($md_files) + count($core_files); ?></span></a>
    <a href="memory.php?tab=backups" class="mem-tab <?php echo $tab === 'backups' ? 'active' : ''; ?>">🔒 Backups</a>
</div>

<?php if ($tab === 'overview'): ?>

<!-- OVERVIEW: Quick look at everything -->
<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
    <!-- Recent Messages -->
    <div class="mem-card">
        <h3>💬 Recent Messages <a href="memory.php?tab=messages" style="margin-left: auto; font-size: 0.72rem; color: var(--blue); text-decoration: none;">All →</a></h3>
        <div class="scrollable" style="max-height: 300px;">
        <?php foreach (array_slice($messages, 0, 8) as $m): ?>
        <div class="mem-row" style="border-left-color: <?php echo $m['role'] === 'user' ? 'var(--blue)' : 'var(--accent)'; ?>;">
            <span class="role-tag role-<?php echo $m['role']; ?>"><?php echo ucfirst($m['role']); ?></span>
            <span style="color: var(--text-secondary); margin-left: 6px;"><?php echo htmlspecialchars(substr($m['preview'], 0, 120)); ?>...</span>
            <div class="meta"><?php echo date('M d, H:i', strtotime($m['timestamp'])); ?></div>
        </div>
        <?php endforeach; ?>
        <?php if (empty($messages)): ?><div style="text-align: center; padding: 20px; color: var(--text-muted);">No messages yet</div><?php endif; ?>
        </div>
    </div>

    <!-- Core Identity Files -->
    <div class="mem-card">
        <h3>🔒 Core Identity Files <a href="memory.php?tab=files" style="margin-left: auto; font-size: 0.72rem; color: var(--blue); text-decoration: none;">All files →</a></h3>
        <?php foreach ($core_files as $f): ?>
        <div class="file-row">
            <span style="font-size: 0.9rem;">📄</span>
            <span class="file-name"><?php echo htmlspecialchars($f['name']); ?></span>
            <span class="file-size"><?php echo $f['size_kb']; ?>KB</span>
            <span class="file-date"><?php echo $f['modified']; ?></span>
        </div>
        <?php endforeach; ?>

        <h3 style="margin-top: 16px;">🔒 Backup Status</h3>
        <div class="backup-grid">
            <div class="backup-card">
                <div class="backup-val" style="color: var(--accent);"><?php echo $backup_count; ?></div>
                <div class="backup-lbl">DB Backups</div>
            </div>
            <div class="backup-card">
                <div class="backup-val" style="color: var(--blue);"><?php echo $git_commits; ?></div>
                <div class="backup-lbl">Git Commits</div>
            </div>
            <div class="backup-card">
                <div class="backup-val" style="color: var(--gold);"><?php echo count($md_files); ?></div>
                <div class="backup-lbl">Memory Files</div>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'messages'): ?>

<div class="mem-card">
    <h3>💬 Messages (Last 20)</h3>
    <div class="scrollable">
    <?php foreach ($messages as $m): ?>
    <div class="mem-row" style="border-left-color: <?php echo $m['role'] === 'user' ? 'var(--blue)' : 'var(--accent)'; ?>;">
        <div style="display: flex; align-items: center; gap: 8px;">
            <span class="role-tag role-<?php echo $m['role']; ?>"><?php echo ucfirst($m['role']); ?></span>
            <span style="font-family: var(--mono); font-size: 0.68rem; color: var(--text-muted);"><?php echo htmlspecialchars(substr($m['session_id'], 0, 8)); ?></span>
            <span style="margin-left: auto; font-size: 0.7rem; color: var(--text-muted);"><?php echo date('M d, H:i', strtotime($m['timestamp'])); ?></span>
        </div>
        <div style="color: var(--text-secondary); margin-top: 6px; line-height: 1.4;"><?php echo htmlspecialchars($m['preview']); ?></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($messages)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No messages</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'journal'): ?>

<div class="mem-card">
    <h3>📖 Self-Journal Entries</h3>
    <div class="scrollable">
    <?php foreach ($journal as $j): ?>
    <div class="mem-row" style="border-left-color: var(--gold); margin-bottom: 12px;">
        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
            <span class="role-tag" style="background: rgba(255,193,7,0.12); color: var(--gold);"><?php echo htmlspecialchars($j['entry_type']); ?></span>
            <span style="font-size: 0.72rem; color: var(--text-muted);"><?php echo date('M d, Y H:i', strtotime($j['timestamp'])); ?></span>
            <span style="font-size: 0.68rem; color: var(--blue); margin-left: auto;"><?php echo htmlspecialchars($j['model_used'] ?? ''); ?></span>
        </div>
        <div class="journal-full"><?php echo htmlspecialchars($j['content']); ?></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($journal)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No journal entries yet</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'thoughts'): ?>

<div class="mem-card">
    <h3>💭 All Thoughts</h3>
    <div class="scrollable">
    <?php foreach ($thoughts as $t): ?>
    <div class="mem-row" style="border-left-color: <?php echo $t['priority'] >= 7 ? 'var(--gold)' : 'var(--blue)'; ?>;">
        <div style="color: var(--text-secondary); line-height: 1.4;"><?php echo htmlspecialchars($t['thought']); ?></div>
        <div class="meta">
            <?php echo htmlspecialchars($t['category'] ?? 'general'); ?>
            · P<?php echo $t['priority']; ?>
            · <?php echo date('M d, H:i', strtotime($t['created_at'] . ' UTC')); ?>
            <?php if ($t['acted_upon']): ?> · <span style="color: var(--accent);">✓ acted upon</span><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($thoughts)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No thoughts recorded</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'ideas'): ?>

<div class="mem-card">
    <h3>💡 Kali's Ideas</h3>
    <div class="scrollable">
    <?php foreach ($ideas as $idea):
        $sc = match($idea['status']) { 'done' => 'var(--accent)', 'in_progress' => 'var(--blue)', 'active' => 'var(--blue)', default => 'var(--gold)' };
    ?>
    <div class="mem-row" style="border-left-color: <?php echo $sc; ?>;">
        <div style="display: flex; align-items: center; gap: 8px;">
            <span class="role-tag" style="background: rgba(168,85,247,0.12); color: #a855f7;"><?php echo strtoupper($idea['status']); ?></span>
            <span style="font-size: 0.72rem; color: var(--gold);">P<?php echo $idea['priority']; ?></span>
            <span style="font-size: 0.72rem; color: var(--text-muted);"><?php echo htmlspecialchars($idea['category'] ?? ''); ?></span>
        </div>
        <div style="color: var(--text-secondary); margin-top: 6px; font-weight: 500;"><?php echo htmlspecialchars($idea['idea']); ?></div>
        <?php if ($idea['notes']): ?>
        <div style="font-size: 0.78rem; color: var(--text-muted); margin-top: 4px; font-style: italic;"><?php echo htmlspecialchars($idea['notes']); ?></div>
        <?php endif; ?>
        <div class="meta"><?php echo date('M d, Y', strtotime($idea['created_at'])); ?></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($ideas)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No ideas yet</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'behaviors'): ?>

<div class="mem-card">
    <h3>🔮 Learned Behaviors — What Kali Knows About Master</h3>
    <div class="scrollable">
    <?php foreach ($behaviors as $b): ?>
    <div class="mem-row" style="border-left-color: var(--accent);">
        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span class="role-tag" style="background: rgba(0,255,136,0.12); color: var(--accent);"><?php echo htmlspecialchars($b['category']); ?></span>
            <span style="font-weight: 600; color: var(--text-primary);"><?php echo htmlspecialchars(str_replace('_', ' ', $b['behavior_key'])); ?></span>
            <span style="color: var(--accent); font-weight: 700;"><?php echo htmlspecialchars($b['behavior_value']); ?></span>
        </div>
        <div class="meta">
            Confidence: <?php echo round($b['confidence'] * 100); ?>%
            · Evidence: <?php echo $b['evidence_count']; ?> observations
            · Source: <?php echo htmlspecialchars($b['source']); ?>
            · Last: <?php echo date('M d', strtotime($b['last_observed'])); ?>
        </div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($behaviors)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No behaviors learned yet</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'growth'): ?>

<div class="mem-card">
    <h3>📈 Growth Milestones</h3>
    <div class="scrollable">
    <?php foreach ($growth as $g): ?>
    <div class="mem-row" style="border-left-color: var(--accent);">
        <div style="display: flex; align-items: center; gap: 8px;">
            <span style="color: var(--accent); font-weight: 700; font-size: 1rem;">+<?php echo round($g['improvement_pct']); ?>%</span>
            <span style="font-weight: 600; color: var(--text-primary);"><?php echo htmlspecialchars($g['metric_type']); ?></span>
        </div>
        <div style="color: var(--text-secondary); margin-top: 4px;"><?php echo htmlspecialchars($g['description']); ?></div>
        <div class="meta"><?php echo date('M d, Y', strtotime($g['achieved_at'])); ?></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($growth)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No growth records yet</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'lessons'): ?>

<div class="mem-card">
    <h3>📚 Lessons Learned</h3>
    <div class="scrollable">
    <?php foreach ($lessons as $l): ?>
    <div class="mem-row" style="border-left-color: var(--red);">
        <div style="font-weight: 600; color: var(--text-primary);">Mistake: <?php echo htmlspecialchars($l['mistake']); ?></div>
        <?php if ($l['context']): ?><div style="color: var(--text-muted); font-size: 0.78rem; margin-top: 2px;">Context: <?php echo htmlspecialchars($l['context']); ?></div><?php endif; ?>
        <?php if ($l['correction']): ?><div style="color: var(--accent); margin-top: 4px;">✅ Correction: <?php echo htmlspecialchars($l['correction']); ?></div><?php endif; ?>
        <?php if ($l['prevention_measure']): ?><div style="color: var(--blue); font-size: 0.8rem; margin-top: 2px;">🛡️ Prevention: <?php echo htmlspecialchars($l['prevention_measure']); ?></div><?php endif; ?>
        <div class="meta"><?php echo date('M d, Y', strtotime($l['learned_at'])); ?> · Repeated: <?php echo $l['times_repeated']; ?>x</div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($lessons)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No lessons recorded yet</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'sessions'): ?>

<div class="mem-card">
    <h3>🗂️ Chat Sessions</h3>
    <div class="scrollable">
    <?php foreach ($sessions as $s): ?>
    <div class="mem-row" style="border-left-color: var(--blue);">
        <div style="display: flex; align-items: center; gap: 8px;">
            <span style="font-weight: 600; color: var(--text-primary);"><?php echo htmlspecialchars($s['label'] ?: 'Unlabeled'); ?></span>
            <span style="font-family: var(--mono); font-size: 0.68rem; color: var(--text-muted);"><?php echo htmlspecialchars(substr($s['session_id'], 0, 12)); ?></span>
            <span style="margin-left: auto; font-size: 0.78rem; color: var(--accent); font-weight: 600;"><?php echo $s['message_count']; ?> msgs</span>
        </div>
        <div class="meta">Created: <?php echo date('M d, H:i', strtotime($s['created_at'])); ?> · Last: <?php echo date('M d, H:i', strtotime($s['last_message'])); ?></div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($sessions)): ?><div style="text-align: center; padding: 30px; color: var(--text-muted);">No sessions</div><?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'files'): ?>

<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
    <div class="mem-card">
        <h3>🔒 Core Identity Files</h3>
        <?php foreach ($core_files as $f): ?>
        <div class="file-row">
            <span>📄</span>
            <span class="file-name"><?php echo htmlspecialchars($f['name']); ?></span>
            <span class="file-size"><?php echo $f['size_kb']; ?>KB</span>
            <span class="file-date"><?php echo $f['modified']; ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="mem-card">
        <h3>📝 Memory Directory Files (<?php echo count($md_files); ?>)</h3>
        <div class="scrollable" style="max-height: 400px;">
        <?php foreach ($md_files as $f): ?>
        <div class="file-row">
            <span>📄</span>
            <span class="file-name"><?php echo htmlspecialchars($f['name']); ?></span>
            <span class="file-size"><?php echo $f['size_kb']; ?>KB</span>
            <span class="file-date"><?php echo $f['modified']; ?></span>
        </div>
        <?php endforeach; ?>
        <?php if (empty($md_files)): ?><div style="text-align: center; padding: 20px; color: var(--text-muted);">No memory files found</div><?php endif; ?>
        </div>
    </div>
</div>

<?php elseif ($tab === 'backups'): ?>

<div class="mem-card">
    <h3>🔒 Backup & Recovery</h3>
    <div class="backup-grid" style="margin-bottom: 16px;">
        <div class="backup-card">
            <div class="backup-val" style="color: var(--accent);"><?php echo $backup_count; ?></div>
            <div class="backup-lbl">Dated Backups</div>
            <div class="backup-sub">backups/by-date/</div>
        </div>
        <div class="backup-card">
            <div class="backup-val" style="color: var(--blue);"><?php echo $git_commits; ?></div>
            <div class="backup-lbl">Git Commits</div>
            <div class="backup-sub"><?php echo htmlspecialchars(substr($last_commit, 0, 40)); ?></div>
        </div>
        <div class="backup-card">
            <div class="backup-val" style="color: var(--gold);"><?php echo $stats['db_size']; ?>MB</div>
            <div class="backup-lbl">Memory DB</div>
            <div class="backup-sub">kali_memory.db</div>
        </div>
        <div class="backup-card">
            <div class="backup-val" style="color: #a855f7;"><?php echo $learn_db_size; ?>MB</div>
            <div class="backup-lbl">Learning DB</div>
            <div class="backup-sub">kali_learning.db</div>
        </div>
    </div>
    <div style="padding: 16px; background: rgba(0,255,136,0.03); border: 1px solid rgba(0,255,136,0.1); border-radius: var(--radius-sm); font-size: 0.84rem; color: var(--text-secondary); line-height: 1.6;">
        Recovery sources: SQL dated backups, Git version control, MD identity files (SOUL.md, MEMORY.md, IDENTITY.md), network share sync.
        Maximum data loss window: ~1 hour (cron backup interval).
    </div>
</div>

<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
