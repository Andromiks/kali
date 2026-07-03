<?php
/**
 * Personality Presets API
 * Save, load, list, delete personality presets
 * Stored in auth.db alongside user management
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/db.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['error' => 'Not authenticated']);
    exit;
}

header('Content-Type: application/json');

$db = getAuthDB();
if (!$db) { echo json_encode(['error' => 'Database unavailable']); exit; }

// Ensure presets table exists
$db->exec('
    CREATE TABLE IF NOT EXISTS personality_presets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        is_default INTEGER DEFAULT 0,
        settings TEXT NOT NULL,
        created_by INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
');

// Read current personality settings from settings.json
function getCurrentPersonality() {
    $settingsPath = dirname(__DIR__) . '/settings.json';
    if (!file_exists($settingsPath)) return [];
    $settings = json_decode(file_get_contents($settingsPath), true);
    return [
        'personality' => $settings['personality'] ?? [],
        'behavior' => $settings['behavior'] ?? [],
    ];
}

// ── GET ──
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';

    if ($action === 'list') {
        $presets = $db->query("SELECT id, name, is_default, created_at, updated_at FROM personality_presets ORDER BY is_default DESC, name ASC")->fetchAll();
        echo json_encode(['success' => true, 'presets' => $presets]);
        exit;
    }

    if ($action === 'get' && isset($_GET['id'])) {
        $stmt = $db->prepare("SELECT * FROM personality_presets WHERE id = ?");
        $stmt->execute([(int)$_GET['id']]);
        $preset = $stmt->fetch();
        if ($preset) {
            $preset['settings'] = json_decode($preset['settings'], true);
            echo json_encode(['success' => true, 'preset' => $preset]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Preset not found']);
        }
        exit;
    }

    if ($action === 'current') {
        echo json_encode(['success' => true, 'settings' => getCurrentPersonality()]);
        exit;
    }

    echo json_encode(['error' => 'Unknown action']);
    exit;
}

// ── POST ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) { echo json_encode(['error' => 'Invalid JSON']); exit; }

    $action = $input['action'] ?? '';

    // Save current settings as a new preset
    if ($action === 'save') {
        $name = trim($input['name'] ?? '');
        if (strlen($name) < 1 || strlen($name) > 100) {
            echo json_encode(['success' => false, 'error' => 'Name must be 1-100 characters']);
            exit;
        }

        // Check for duplicate name
        $check = $db->prepare("SELECT id FROM personality_presets WHERE name = ? AND is_default = 0");
        $check->execute([$name]);
        if ($check->fetch()) {
            // Update existing
            $settings = json_encode(getCurrentPersonality());
            $db->prepare("UPDATE personality_presets SET settings = ?, updated_at = ? WHERE name = ? AND is_default = 0")
               ->execute([$settings, date('Y-m-d H:i:s'), $name]);
            echo json_encode(['success' => true, 'message' => 'Preset updated']);
            exit;
        }

        $settings = json_encode(getCurrentPersonality());
        $db->prepare("INSERT INTO personality_presets (name, settings, created_by) VALUES (?, ?, ?)")
           ->execute([$name, $settings, $_SESSION['user_id'] ?? 0]);
        echo json_encode(['success' => true, 'id' => $db->lastInsertId()]);
        exit;
    }

    // Save current as the default (locked)
    if ($action === 'save_default') {
        $settings = json_encode(getCurrentPersonality());
        // Check if default exists
        $existing = $db->query("SELECT id FROM personality_presets WHERE is_default = 1")->fetch();
        if ($existing) {
            $db->prepare("UPDATE personality_presets SET settings = ?, updated_at = ? WHERE id = ?")
               ->execute([$settings, date('Y-m-d H:i:s'), $existing['id']]);
        } else {
            $db->prepare("INSERT INTO personality_presets (name, is_default, settings, created_by) VALUES ('Default', 1, ?, ?)")
               ->execute([$settings, $_SESSION['user_id'] ?? 0]);
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // Load a preset (apply it to settings.json)
    if ($action === 'load') {
        $presetId = (int)($input['id'] ?? 0);
        if ($presetId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid preset ID']); exit; }

        $stmt = $db->prepare("SELECT settings FROM personality_presets WHERE id = ?");
        $stmt->execute([$presetId]);
        $preset = $stmt->fetch();
        if (!$preset) { echo json_encode(['success' => false, 'error' => 'Preset not found']); exit; }

        $presetSettings = json_decode($preset['settings'], true);
        if (!$presetSettings) { echo json_encode(['success' => false, 'error' => 'Invalid preset data']); exit; }

        // Apply to settings.json
        $settingsPath = dirname(__DIR__) . '/settings.json';
        $settings = json_decode(file_get_contents($settingsPath), true) ?: [];

        if (isset($presetSettings['personality'])) {
            $settings['personality'] = $presetSettings['personality'];
        }
        if (isset($presetSettings['behavior'])) {
            $settings['behavior'] = $presetSettings['behavior'];
        }

        file_put_contents($settingsPath, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        echo json_encode(['success' => true, 'settings' => $presetSettings]);
        exit;
    }

    // Delete a preset
    if ($action === 'delete') {
        $presetId = (int)($input['id'] ?? 0);
        if ($presetId <= 0) { echo json_encode(['success' => false, 'error' => 'Invalid preset ID']); exit; }

        // Can't delete the default
        $check = $db->prepare("SELECT is_default FROM personality_presets WHERE id = ?");
        $check->execute([$presetId]);
        $row = $check->fetch();
        if ($row && $row['is_default']) {
            echo json_encode(['success' => false, 'error' => 'Cannot delete the default preset']);
            exit;
        }

        $db->prepare("DELETE FROM personality_presets WHERE id = ? AND is_default = 0")->execute([$presetId]);
        echo json_encode(['success' => true]);
        exit;
    }

    // Rename a preset
    if ($action === 'rename') {
        $presetId = (int)($input['id'] ?? 0);
        $newName = trim($input['name'] ?? '');
        if ($presetId <= 0 || strlen($newName) < 1) { echo json_encode(['success' => false, 'error' => 'Invalid input']); exit; }

        $check = $db->prepare("SELECT is_default FROM personality_presets WHERE id = ?");
        $check->execute([$presetId]);
        $row = $check->fetch();
        if ($row && $row['is_default']) { echo json_encode(['success' => false, 'error' => 'Cannot rename the default preset']); exit; }

        $db->prepare("UPDATE personality_presets SET name = ?, updated_at = ? WHERE id = ?")->execute([$newName, date('Y-m-d H:i:s'), $presetId]);
        echo json_encode(['success' => true]);
        exit;
    }

    echo json_encode(['error' => 'Unknown action']);
}
