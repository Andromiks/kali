<?php
/**
 * AUTH TEST - Check session status
 */
require_once 'config.php';

header('Content-Type: text/plain');

echo "Session Status:\n";
echo "===============\n";
echo "Session ID: " . session_id() . "\n";
echo "Logged in: " . (isset($_SESSION['logged_in']) ? 'YES' : 'NO') . "\n";
if (isset($_SESSION['logged_in'])) {
    echo "Username: " . ($_SESSION['username'] ?? 'unknown') . "\n";
}
echo "\n";

// Test write permission
$test_file = '/home/kali/.openclaw/workspace/dashboard_chat_history.json';
echo "Chat file: " . $test_file . "\n";
echo "File exists: " . (file_exists($test_file) ? 'YES' : 'NO') . "\n";
echo "Writable: " . (is_writable($test_file) ? 'YES' : 'NO') . "\n";
echo "Directory writable: " . (is_writable(dirname($test_file)) ? 'YES' : 'NO') . "\n";
