<?php
header('Content-Type: application/json');

require_once __DIR__ . '/includes/db.php';

// getCurrentModel() reads from settings.json first (default_model + default_source),
// then falls back to the legacy native Kali CLI if installed. See db.php for full logic.
$model = getCurrentModel();

echo json_encode(['model' => $model === 'Unknown' ? '' : $model]);
