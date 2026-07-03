<?php
/**
 * KALI MIRROR - Unified Data API
 * Single endpoint that feeds the entire Kali Mirror dashboard
 * Pulls from all SQL databases + status files
 */
require_once __DIR__ . '/../config.php';
requireLogin();
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache');

$section = $_GET['section'] ?? 'all';

$data = [];

// === IDENTITY & PRESENCE ===
if ($section === 'all' || $section === 'identity') {
    $model = getCurrentModel();
    $presence = getKaliPresenceData();

    // Latest heartbeat
    $hb = dbRow(DB_MEMORY, "SELECT status, memory_usage_mb, cpu_percent, active_tasks, timestamp 
        FROM alive_heartbeat ORDER BY timestamp DESC LIMIT 1");

    // Autonomous status
    $auto = ['running' => false, 'health' => 'unknown', 'last_action' => 'None', 'actions_taken' => 0];
    $sf = WORKSPACE_PATH . '/kali_autonomous_status.json';
    if (file_exists($sf)) {
        $sd = json_decode(file_get_contents($sf), true);
        if ($sd) {
            $auto = [
                'running' => true,
                'health' => $sd['health'] ?? 'unknown',
                'last_action' => $sd['last_action'] ?? 'None',
                'actions_taken' => $sd['actions_taken'] ?? 0,
                'started' => $sd['started'] ?? null,
                'learning' => $sd['learning'] ?? [],
            ];
        }
    }

    $data['identity'] = [
        'model' => $model,
        'presence' => $presence,
        'heartbeat' => $hb ?: null,
        'autonomous' => $auto,
        'uptime' => trim(@shell_exec('uptime -p 2>/dev/null') ?: 'unknown'),
    ];
}

// === SOUL & DIARY ===
if ($section === 'all' || $section === 'soul') {
    // Latest journal entry
    $journal = dbRow(DB_MEMORY, "SELECT entry_type, content, model_used, timestamp 
        FROM kali_self_journal ORDER BY timestamp DESC LIMIT 1");

    // Thoughts
    $thoughts = dbRows(DB_MEMORY, "SELECT thought, category, priority, created_at, acted_upon 
        FROM kali_thoughts ORDER BY created_at DESC LIMIT 8");

    // Ideas
    $ideas = dbRows(DB_MEMORY, "SELECT idea, category, priority, status, created_at, notes 
        FROM kali_ideas ORDER BY priority DESC, created_at DESC LIMIT 5");

    // Growth milestones
    $growth = dbRows(DB_MEMORY, "SELECT metric_type, description, value_before, value_after, improvement_pct, achieved_at 
        FROM kali_growth ORDER BY achieved_at DESC LIMIT 5");

    $data['soul'] = [
        'journal' => $journal ?: null,
        'thoughts' => $thoughts,
        'ideas' => $ideas,
        'growth' => $growth,
    ];
}

// === MIND & LEARNING ===
if ($section === 'all' || $section === 'mind') {
    $learn = ['actions' => 0, 'patterns' => 0, 'success_rate' => 0, 'improvements' => 0, 'missions' => 0];
    $missions = [];
    $patterns = [];
    $improvements = [];

    if (file_exists(DB_LEARNING)) {
        $learn['actions'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM actions") ?? 0);
        $learn['patterns'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM patterns WHERE confidence > 0.5") ?? 0);
        $learn['success_rate'] = round((float)(dbScalar(DB_LEARNING, 
            "SELECT AVG(CASE WHEN success=1 THEN 100.0 ELSE 0.0 END) FROM actions WHERE timestamp > datetime('now', '-1 day')") ?? 0), 1);
        $learn['improvements'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM improvements WHERE implemented=0") ?? 0);
        $learn['missions'] = (int)(dbScalar(DB_LEARNING, "SELECT COUNT(*) FROM missions WHERE status='active'") ?? 0);

        $missions = dbRows(DB_LEARNING, "SELECT mission, priority, learned_from, timestamp 
            FROM missions WHERE status='active' ORDER BY priority DESC LIMIT 5");

        $patterns = dbRows(DB_LEARNING, "SELECT pattern, context, decision, confidence, occurrences, failures, timestamp 
            FROM patterns ORDER BY confidence DESC LIMIT 8");

        $improvements = dbRows(DB_LEARNING, "SELECT category, suggestion, implemented, timestamp 
            FROM improvements WHERE implemented=0 ORDER BY timestamp DESC LIMIT 5");
    }

    // Learned behaviors
    $behaviors = dbRows(DB_MEMORY, "SELECT category, behavior_key, behavior_value, confidence, evidence_count, last_observed 
        FROM kali_learned_behaviors WHERE active=1 ORDER BY confidence DESC LIMIT 10");

    // Lessons
    $lessons = dbRows(DB_MEMORY, "SELECT mistake, correction, prevention_measure, learned_at 
        FROM kali_lessons ORDER BY learned_at DESC LIMIT 5");

    $data['mind'] = [
        'stats' => $learn,
        'missions' => $missions,
        'patterns' => $patterns,
        'improvements' => $improvements,
        'behaviors' => $behaviors,
        'lessons' => $lessons,
    ];
}

// === ACTIONS & ACTIVITY ===
if ($section === 'all' || $section === 'actions') {
    // Recent actions from learning DB
    $recent_actions = [];
    if (file_exists(DB_LEARNING)) {
        $recent_actions = dbRows(DB_LEARNING, "SELECT action_type, success, outcome, timestamp 
            FROM actions ORDER BY timestamp DESC LIMIT 10");
    }

    // Dashboard actions (tool calls)
    $dash_actions = dbRows(DB_MEMORY, "SELECT action_type, action_name, status, input, created_at 
        FROM dashboard_actions ORDER BY created_at DESC LIMIT 10");

    // Active agents
    $agents = dbRows(DB_MEMORY, "SELECT id, name, task, started_at, status, progress, last_update 
        FROM active_agents WHERE status='running' ORDER BY started_at DESC");

    // Cron history
    $crons = dbRows(DB_MEMORY, "SELECT job_name, schedule, action_type, last_run_at, status, run_count, last_result 
        FROM cron_history WHERE status='active' ORDER BY last_run_at DESC LIMIT 5");

    // 24h stats
    $actions_24h = (int)(dbScalar(DB_MEMORY, 
        "SELECT COUNT(*) FROM dashboard_actions WHERE created_at >= datetime('now', '-24 hours')") ?? 0);
    $errors_24h = (int)(dbScalar(DB_MEMORY, 
        "SELECT COUNT(*) FROM dashboard_actions WHERE status='error' AND created_at >= datetime('now', '-24 hours')") ?? 0);

    $data['actions'] = [
        'recent_learning' => $recent_actions,
        'recent_dashboard' => $dash_actions,
        'agents' => $agents,
        'crons' => $crons,
        'actions_24h' => $actions_24h,
        'errors_24h' => $errors_24h,
    ];
}

// === SHIELD (Network) ===
if ($section === 'all' || $section === 'shield') {
    $net = ['total' => 0, 'active' => 0, 'unauthorized' => 0, 'new_today' => 0, 'last_scan' => null];

    if (file_exists(DB_NETWORK)) {
        $net['total'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices") ?? 0);
        $net['active'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE status='active'") ?? 0);
        $net['unauthorized'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE is_authorized=0") ?? 0);
        $net['new_today'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE date(first_seen)=date('now')") ?? 0);
        $net['last_scan'] = dbScalar(DB_NETWORK, "SELECT MAX(scan_end) FROM kali_scans");
    }

    $data['shield'] = $net;
}

// === MEMORY STATS ===
if ($section === 'all' || $section === 'memory') {
    $data['memory'] = [
        'messages' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM messages") ?? 0),
        'sessions' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM sessions") ?? 0),
        'thoughts' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_thoughts") ?? 0),
        'lessons' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_lessons") ?? 0),
        'decisions' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM decisions") ?? 0),
        'journal_entries' => (int)(dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_self_journal") ?? 0),
        'db_size_mb' => file_exists(DB_MEMORY) ? round(filesize(DB_MEMORY) / 1024 / 1024, 2) : 0,
    ];
}

// === VISUAL MEMORY ===
if ($section === 'all' || $section === 'vision') {
    $captures = [];
    $index_file = WORKSPACE_PATH . '/kali_visual_memory/INDEX.jsonl';
    if (file_exists($index_file)) {
        $lines = file($index_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $lines = array_reverse($lines);
        foreach (array_slice($lines, 0, 6) as $line) {
            $d = json_decode($line, true);
            if ($d) $captures[] = $d;
        }
    }
    $data['vision'] = $captures;
}

// === ENGAGEMENT & SCHEDULE ===
if ($section === 'all' || $section === 'engagement') {
    $schedule = dbRows(DB_MEMORY, "SELECT day_of_week, hour, avg_messages, active_probability 
        FROM kali_activity_schedule ORDER BY active_probability DESC LIMIT 10");

    $engagement = dbRows(DB_MEMORY, "SELECT message_type, topic, engagement_score, sent_at 
        FROM kali_engagement_scores ORDER BY sent_at DESC LIMIT 10");

    $data['engagement'] = [
        'schedule' => $schedule,
        'scores' => $engagement,
    ];
}

$data['timestamp'] = date('c');
echo json_encode($data, JSON_PRETTY_PRINT);
