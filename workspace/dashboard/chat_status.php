<?php
// Real-time status API for chat.php
// Checks if OpenClaw is currently processing

header('Content-Type: application/json');
header('Cache-Control: no-cache');

date_default_timezone_set('America/Toronto');

$status = [
    'active' => false,
    'state' => 'idle',
    'elapsed' => 0,
    'message' => ''
];

// Check bridge log for recent activity
$bridge_log = '/tmp/openclaw_bridge.log';
if (file_exists($bridge_log)) {
    $log_content = file_get_contents($bridge_log);
    $lines = explode("\n", $log_content);
    $recent_lines = array_slice($lines, -50);
    
    $last_status = 'idle';
    $last_status_time = 0;
    
    foreach ($recent_lines as $line) {
        // Extract timestamp and status
        if (preg_match('/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}).*STATUS:(THINKING|RESPONDING|PROCESSING|COMPLETE)/', $line, $matches)) {
            $last_status = strtolower($matches[2]);
            $last_status_time = strtotime($matches[1]);
        }
    }
    
    // If status is not COMPLETE and recent (within 120 seconds)
    if ($last_status !== 'complete' && $last_status_time > 0) {
        $elapsed = time() - $last_status_time;
        
        if ($elapsed < 120) {
            $status['active'] = true;
            $status['state'] = $last_status;
            $status['elapsed'] = $elapsed;
            $status['message'] = match($last_status) {
                'thinking' => 'Kali is thinking...',
                'responding' => 'Kali is writing her response...',
                'processing' => 'Kali is processing...',
                default => 'Kali is working...',
            };
        }
    }
    
    // Also report if recently completed (within 3 seconds) so frontend knows
    if ($last_status === 'complete' && $last_status_time > 0) {
        $elapsed = time() - $last_status_time;
        if ($elapsed < 3) {
            $status['recently_completed'] = true;
            $status['completed_ago'] = $elapsed;
        }
    }
}

// Include live activity feed entries
$activityFile = '/tmp/openclaw_bridge_activity.json';
if (file_exists($activityFile)) {
    $activity = json_decode(file_get_contents($activityFile), true);
    if ($activity && !empty($activity['entries'])) {
        $status['activity'] = $activity['entries'];
        $status['activity_count'] = $activity['count'] ?? count($activity['entries']);
    }
}

echo json_encode($status);
