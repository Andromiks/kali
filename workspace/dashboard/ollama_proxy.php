<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$response = @file_get_contents('http://127.0.0.1:11434/api/tags');

if ($response === false) {
    http_response_code(503);
    echo json_encode(['error' => 'Ollama server offline']);
    exit;
}

echo $response;
