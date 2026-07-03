<?php
/**
 * API: Personality Engine Status
 * Returns current personality state, budget, quiet hours, master context.
 */
require_once __DIR__ . '/../config.php';
requireLogin();

header('Content-Type: application/json');

$settings_file = __DIR__ . '/../settings.json';
$settings = file_exists($settings_file) ? json_decode(file_get_contents($settings_file), true) : [];

$personality = $settings['personality'] ?? [
    'warmth' => 7, 'humor' => 5, 'directness' => 8, 'curiosity' => 7,
    'formality' => 4, 'confidence' => 7, 'emotional_depth' => 6, 'protectiveness' => 9
];

$behavior = $settings['behavior'] ?? [
    'autonomy_level' => 6, 'proactiveness' => 6, 'message_budget' => 5,
    'detail_level' => 6, 'obedience_mode' => true,
    'quiet_hours' => ['enabled' => true, 'start' => '23:00', 'end' => '07:00'],
    'preferred_channel' => 'telegram',
    'pinned_model' => ['model' => '', 'source' => '', 'fallback_enabled' => true]
];

// Check quiet hours
$qh = $behavior['quiet_hours'] ?? ['enabled' => true, 'start' => '23:00', 'end' => '07:00'];
$quiet_active = false;
if (!empty($qh['enabled'])) {
    $now_min = (int)date('H') * 60 + (int)date('i');
    $parts_s = explode(':', $qh['start'] ?? '23:00');
    $parts_e = explode(':', $qh['end'] ?? '07:00');
    $start_min = (int)$parts_s[0] * 60 + (int)($parts_s[1] ?? 0);
    $end_min = (int)$parts_e[0] * 60 + (int)($parts_e[1] ?? 0);

    if ($start_min <= $end_min) {
        $quiet_active = ($now_min >= $start_min && $now_min < $end_min);
    } else {
        $quiet_active = ($now_min >= $start_min || $now_min < $end_min);
    }
}

// Message budget from DB
$budget_used = 0;
$db_path = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';
if (file_exists($db_path)) {
    try {
        $pdo = new PDO('sqlite:' . $db_path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Check if table exists
        $check = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_message_budget'");
        if ($check->fetch()) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM kali_message_budget WHERE date(timestamp) = date('now', 'localtime') AND bypassed_budget = 0");
            $stmt->execute();
            $budget_used = (int)$stmt->fetchColumn();
        }
    } catch (Exception $e) {
        // Ignore DB errors
    }
}

$budget_limit = (int)($behavior['message_budget'] ?? 5);
$budget_remaining = max(0, $budget_limit - $budget_used);

echo json_encode([
    'personality' => $personality,
    'behavior' => $behavior,
    'quiet_hours_active' => $quiet_active,
    'budget_used' => $budget_used,
    'budget_limit' => $budget_limit,
    'budget_remaining' => $budget_remaining,
    'can_send_proactive' => !$quiet_active && $budget_remaining > 0,
    'timestamp' => date('Y-m-d H:i:s T')
]);
