<?php
/**
 * KALI PRESENCE API - Returns live status as JSON
 * Called via AJAX every 30 seconds from all dashboard pages
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache');

require_once __DIR__ . '/../includes/db.php';

$response = getKaliPresenceData();
$response['timestamp'] = date('H:i:s');

echo json_encode($response);
