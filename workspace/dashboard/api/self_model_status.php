<?php
/**
 * Self-Model Status API
 * Returns Kali's domain scores, capability gaps, growth trend, and self-model summary.
 */
require_once dirname(__DIR__) . '/config.php';
requireLogin();

header('Content-Type: application/json');

$dbPath = WORKSPACE_PATH . '/memory_system/kali_memory.db';
$selfModelMd = WORKSPACE_PATH . '/SELF_MODEL.md';

if (!file_exists($dbPath)) {
    echo json_encode(['success' => false, 'error' => 'Memory DB not found']);
    exit;
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    $result = ['success' => true];

    // --- Domain scores ---
    if (in_array('kali_self_model', $tables)) {
        $domains = $db->query("
            SELECT domain, strength_score, weakness_score, total_attempts,
                   successful_attempts, failed_attempts, trend, last_updated
            FROM kali_self_model
            WHERE total_attempts > 0
            ORDER BY total_attempts DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $result['domains'] = $domains;
        $result['domain_count'] = count($domains);

        // Top strengths
        $result['top_strengths'] = array_slice(
            array_filter($domains, fn($d) => $d['strength_score'] >= 0.6),
            0, 3
        );

        // Top weaknesses
        $result['top_weaknesses'] = array_slice(
            array_filter($domains, fn($d) => $d['weakness_score'] >= 0.5 && $d['total_attempts'] >= 3),
            0, 3
        );

        // Improving domains
        $result['improving'] = array_values(array_filter($domains, fn($d) => $d['trend'] === 'improving'));

        // Overall trend
        $totalAttempts = array_sum(array_column($domains, 'total_attempts'));
        $totalSuccess  = array_sum(array_column($domains, 'successful_attempts'));
        $result['overall_success_rate'] = $totalAttempts > 0
            ? round(($totalSuccess / $totalAttempts) * 100, 1) : 0;
    } else {
        $result['domains'] = [];
        $result['domain_count'] = 0;
    }

    // --- Capability gaps ---
    if (in_array('kali_self_model', $tables)) {
        $gaps = $db->query("
            SELECT domain, strength_score, total_attempts, failed_attempts
            FROM kali_self_model
            WHERE (strength_score < 0.4 AND total_attempts >= 3)
               OR (failed_attempts >= 3 AND successful_attempts = 0)
            ORDER BY strength_score ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        $result['capability_gaps'] = $gaps;
    } else {
        $result['capability_gaps'] = [];
    }

    // --- Snapshots for sparkline (last 30 days) ---
    if (in_array('kali_self_model_snapshots', $tables)) {
        $snapshots = $db->query("
            SELECT domain, snapshot_date, strength_score
            FROM kali_self_model_snapshots
            WHERE snapshot_date >= date('now', '-30 days')
            ORDER BY domain, snapshot_date
        ")->fetchAll(PDO::FETCH_ASSOC);
        $result['snapshots'] = $snapshots;
    } else {
        $result['snapshots'] = [];
    }

    // --- SELF_MODEL.md metadata ---
    $result['self_model_exists'] = file_exists($selfModelMd);
    if ($result['self_model_exists']) {
        $result['self_model_updated'] = date('Y-m-d H:i', filemtime($selfModelMd));
        $result['self_model_size'] = filesize($selfModelMd);
    }

    echo json_encode($result);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
