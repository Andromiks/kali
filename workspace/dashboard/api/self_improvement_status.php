<?php
/**
 * Self-Improvement System Status API
 * Returns task retrospective stats, recent lessons, error fixes, and auto-skills.
 * Used by the dashboard home page and future settings panel.
 */
require_once dirname(__DIR__) . '/config.php';
requireLogin();

header('Content-Type: application/json');

$dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';

if (!file_exists($dbPath)) {
    echo json_encode(['success' => false, 'error' => 'Memory DB not found']);
    exit;
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $result = [];

    // --- Task log stats ---
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('kali_task_log', $tables)) {
        $row = $db->query("
            SELECT
                COUNT(*) as total_tasks,
                SUM(CASE WHEN exit_code = 0 THEN 1 ELSE 0 END) as successful,
                SUM(CASE WHEN exit_code != 0 THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN had_recovery = 1 THEN 1 ELSE 0 END) as recovered,
                ROUND(AVG(duration_seconds), 1) as avg_duration,
                MAX(created_at) as last_task_at
            FROM kali_task_log
            WHERE created_at >= datetime('now', '-7 days')
        ")->fetch(PDO::FETCH_ASSOC);
        $result['task_stats'] = $row;
        $result['task_stats']['success_rate'] = $row['total_tasks'] > 0
            ? round(($row['successful'] / $row['total_tasks']) * 100, 1) : 0;
    } else {
        $result['task_stats'] = null;
    }

    // --- Recent lessons ---
    if (in_array('kali_task_lessons', $tables)) {
        $lessons = $db->query("
            SELECT category, lesson, confidence, times_confirmed, last_confirmed
            FROM kali_task_lessons
            WHERE active = 1 AND confidence >= 0.5
            ORDER BY confidence DESC, times_confirmed DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);
        $result['recent_lessons'] = $lessons;
        $result['lesson_count'] = (int)$db->query("SELECT COUNT(*) FROM kali_task_lessons WHERE active = 1")->fetchColumn();
    } else {
        $result['recent_lessons'] = [];
        $result['lesson_count'] = 0;
    }

    // --- Error fixes ---
    if (in_array('kali_error_fixes', $tables)) {
        $result['error_fix_count'] = (int)$db->query("SELECT COUNT(*) FROM kali_error_fixes WHERE active = 1")->fetchColumn();
        $topErrors = $db->query("
            SELECT error_pattern, times_seen, fix_description, confidence
            FROM kali_error_fixes
            WHERE active = 1
            ORDER BY times_seen DESC
            LIMIT 3
        ")->fetchAll(PDO::FETCH_ASSOC);
        $result['top_errors'] = $topErrors;
    } else {
        $result['error_fix_count'] = 0;
        $result['top_errors'] = [];
    }

    // --- Auto-skills ---
    if (in_array('kali_auto_skills', $tables)) {
        $result['auto_skill_count'] = (int)$db->query("SELECT COUNT(*) FROM kali_auto_skills")->fetchColumn();
        $skills = $db->query("
            SELECT skill_name, description, confidence, times_used, promoted, created_at
            FROM kali_auto_skills
            ORDER BY confidence DESC, times_used DESC
            LIMIT 5
        ")->fetchAll(PDO::FETCH_ASSOC);
        $result['auto_skills'] = $skills;
    } else {
        $result['auto_skill_count'] = 0;
        $result['auto_skills'] = [];
    }

    $result['success'] = true;
    echo json_encode($result);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
