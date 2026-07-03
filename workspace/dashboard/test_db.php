<?php
// Test database connection using SQLite3
$db_path = '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';

echo "Testing database connection...\n";
echo "Path: $db_path\n";
echo "File exists: " . (file_exists($db_path) ? 'YES' : 'NO') . "\n";
echo "File readable: " . (is_readable($db_path) ? 'YES' : 'NO') . "\n\n";

try {
    $db = new SQLite3($db_path);
    
    // Get all tables
    $tables_result = $db->query("SELECT name FROM sqlite_master WHERE type='table'");
    $tables = [];
    while ($row = $tables_result->fetchArray(SQLITE3_ASSOC)) {
        $tables[] = $row['name'];
    }
    echo "Tables found: " . count($tables) . "\n";
    
    // Get counts
    $result = $db->query("SELECT COUNT(*) as count FROM sessions");
    $sessions = $result->fetchArray(SQLITE3_ASSOC)['count'];
    
    $result = $db->query("SELECT COUNT(*) as count FROM messages");
    $messages = $result->fetchArray(SQLITE3_ASSOC)['count'];
    
    $result = $db->query("SELECT COUNT(*) as count FROM dashboard_actions");
    $actions = $result->fetchArray(SQLITE3_ASSOC)['count'];
    
    $result = $db->query("SELECT COUNT(*) as count FROM cron_history");
    $cron = $result->fetchArray(SQLITE3_ASSOC)['count'];
    
    echo "\nCounts:\n";
    echo "Sessions: $sessions\n";
    echo "Messages: $messages\n";
    echo "Actions: $actions\n";
    echo "Cron: $cron\n";
    
    $db->close();
    
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
