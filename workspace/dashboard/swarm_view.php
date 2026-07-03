<?php
/**
 * swarm_view.php — serves workspace/widgets/swarm_widget.html inside an
 * authenticated HTTPS page so the chat_window swarm panel can embed it.
 */
require_once 'config.php';
requireLogin();

$path = '/home/kali/.openclaw/workspace/widgets/swarm_widget.html';
if (!file_exists($path)) {
    http_response_code(404);
    exit('Swarm widget not found');
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
readfile($path);
