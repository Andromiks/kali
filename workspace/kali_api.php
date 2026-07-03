<?php
// KALI STATUS API - Returns real-time statistics
// Usage: GET /kali_api.php?action=status

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$db_path = __DIR__ . '/memory_system/kali_memory.db';
$action = $_GET['action'] ?? 'status';

$response = ['timestamp' => date('c')];

try {
    $db = new SQLite3($db_path);
    $db->enableExceptions(true);
    
    switch ($action) {
        case 'status':
            // Get all vital stats
            $response['data'] = [
                'messages' => $db->querySingle("SELECT COUNT(*) FROM messages"),
                'sessions' => $db->querySingle("SELECT COUNT(*) FROM sessions"),
                'topics' => $db->querySingle("SELECT COUNT(*) FROM topics"),
                'ideas' => $db->querySingle("SELECT COUNT(*) FROM kali_ideas"),
                'growth_logs' => $db->querySingle("SELECT COUNT(*) FROM kali_growth"),
                'recent_activity' => $db->querySingle("SELECT COUNT(*) FROM messages WHERE timestamp > datetime('now', '-1 hour')"),
                'memory_size_mb' => round(filesize($db_path) / 1024 / 1024, 2),
                'status' => 'ALIVE AND WORKING',
                'last_backup' => date('Y-m-d H:i', filemtime(__DIR__ . '/memory_system/backups/') ?: time())
            ];
            break;
            
        case 'recent':
            // Get recent messages
            $result = $db->query("SELECT role, substr(content, 1, 100) as preview, 
                                         datetime(timestamp) as time 
                                  FROM messages 
                                  ORDER BY timestamp DESC 
                                  LIMIT 10");
            $response['data'] = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $response['data'][] = $row;
            }
            break;
            
        case 'ideas':
            // Get my ideas
            $result = $db->query("SELECT idea, status, priority, created_at 
                                  FROM kali_ideas 
                                  ORDER BY priority DESC, created_at DESC");
            $response['data'] = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $response['data'][] = $row;
            }
            break;
            
        case 'search':
            // Search memories
            $q = $_GET['q'] ?? '';
            if ($q) {
                $stmt = $db->prepare("SELECT m.content, m.role, m.timestamp
                                      FROM messages_fts fts
                                      JOIN messages m ON fts.rowid = m.id
                                      WHERE messages_fts MATCH :query
                                      ORDER BY m.timestamp DESC
                                      LIMIT 20");
                $stmt->bindValue(':query', $q, SQLITE3_TEXT);
                $result = $stmt->execute();
                $response['data'] = [];
                while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                    $response['data'][] = $row;
                }
            }
            break;
            
        case 'health':
            // Health check
            $integrity = $db->querySingle("PRAGMA integrity_check");
            $response['data'] = [
                'integrity' => $integrity === 'ok',
                'connected' => true,
                'writable' => is_writable($db_path),
                'uptime' => 'ALWAYS ON'
            ];
            break;
    }
    
    $response['success'] = true;
    $db->close();
    
} catch (Exception $e) {
    $response['success'] = false;
    $response['error'] = $e->getMessage();
}

echo json_encode($response, JSON_PRETTY_PRINT);
