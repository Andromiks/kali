<?php
/**
 * KALI CONTACTS API
 * CRUD for contacts with categories, multiple contact methods, and notes.
 * Stored in kali_memory.db alongside calendar and other data.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

header('Content-Type: application/json');

// Ensure tables exist
$db = getDB(DB_MEMORY);
if ($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS kali_contacts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        nickname TEXT,
        category_id INTEGER,
        company TEXT,
        job_title TEXT,
        notes TEXT,
        avatar_color TEXT DEFAULT '#6366f1',
        favorite INTEGER DEFAULT 0,
        created_by TEXT DEFAULT 'Master',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS kali_contact_details (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id INTEGER NOT NULL,
        detail_type TEXT NOT NULL,
        label TEXT DEFAULT '',
        value TEXT NOT NULL,
        is_primary INTEGER DEFAULT 0,
        FOREIGN KEY (contact_id) REFERENCES kali_contacts(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS kali_contact_categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        color TEXT DEFAULT '#6366f1',
        icon TEXT DEFAULT '👤',
        sort_order INTEGER DEFAULT 0
    )");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_contacts_cat ON kali_contacts(category_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_contacts_fav ON kali_contacts(favorite)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_details_cid ON kali_contact_details(contact_id)");

    // Add new columns if they don't exist (safe migration)
    try { $db->exec("ALTER TABLE kali_contacts ADD COLUMN birthday TEXT"); } catch(Exception $e) {}
    try { $db->exec("ALTER TABLE kali_contacts ADD COLUMN location TEXT"); } catch(Exception $e) {}
    try { $db->exec("ALTER TABLE kali_contacts ADD COLUMN photo TEXT"); } catch(Exception $e) {}

    // Seed default categories if empty
    $count = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_contact_categories");
    if ($count == 0) {
        $defaults = [
            ['Personal', '#10b981', '👤', 1],
            ['Work', '#3b82f6', '💼', 2],
            ['Family', '#f59e0b', '👨‍👩‍👧‍👦', 3],
            ['Services', '#8b5cf6', '🔧', 4],
            ['OSINT', '#ef4444', '🔍', 5],
        ];
        $stmt = $db->prepare("INSERT INTO kali_contact_categories (name, color, icon, sort_order) VALUES (?, ?, ?, ?)");
        foreach ($defaults as $cat) { $stmt->execute($cat); }
    }
}

$action = $_REQUEST['action'] ?? '';

switch ($action) {

    // ── LIST CONTACTS ──
    case 'list':
        $category = $_GET['category'] ?? '';
        $search = $_GET['search'] ?? '';
        $favOnly = ($_GET['favorites'] ?? '') === '1';

        $where = "WHERE 1=1";
        $params = [];

        if ($category !== '' && $category !== 'all') {
            $where .= " AND c.category_id = ?";
            $params[] = (int)$category;
        }
        if ($favOnly) {
            $where .= " AND c.favorite = 1";
        }
        if ($search !== '') {
            $where .= " AND (c.name LIKE ? OR c.nickname LIKE ? OR c.company LIKE ? OR d.value LIKE ?)";
            $s = "%{$search}%";
            $params = array_merge($params, [$s, $s, $s, $s]);
        }

        if ($search !== '') {
            $sql = "SELECT DISTINCT c.*, cat.name AS category_name, cat.color AS category_color, cat.icon AS category_icon
                    FROM kali_contacts c
                    LEFT JOIN kali_contact_categories cat ON c.category_id = cat.id
                    LEFT JOIN kali_contact_details d ON d.contact_id = c.id
                    $where ORDER BY c.favorite DESC, c.name ASC";
        } else {
            $sql = "SELECT c.*, cat.name AS category_name, cat.color AS category_color, cat.icon AS category_icon
                    FROM kali_contacts c
                    LEFT JOIN kali_contact_categories cat ON c.category_id = cat.id
                    $where ORDER BY c.favorite DESC, c.name ASC";
        }

        $contacts = dbRows(DB_MEMORY, $sql, $params);

        // Attach details to each contact
        foreach ($contacts as &$contact) {
            $contact['details'] = dbRows(DB_MEMORY,
                "SELECT * FROM kali_contact_details WHERE contact_id = ? ORDER BY is_primary DESC, detail_type ASC",
                [(int)$contact['id']]);
        }

        echo json_encode(['ok' => true, 'contacts' => $contacts]);
        break;

    // ── GET SINGLE CONTACT ──
    case 'get':
        $id = (int)($_GET['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }

        $contact = dbRow(DB_MEMORY,
            "SELECT c.*, cat.name AS category_name, cat.color AS category_color, cat.icon AS category_icon
             FROM kali_contacts c LEFT JOIN kali_contact_categories cat ON c.category_id = cat.id WHERE c.id = ?", [$id]);
        if (!$contact) { echo json_encode(['ok' => false, 'error' => 'Not found']); break; }

        $contact['details'] = dbRows(DB_MEMORY,
            "SELECT * FROM kali_contact_details WHERE contact_id = ? ORDER BY is_primary DESC, detail_type ASC", [$id]);

        echo json_encode(['ok' => true, 'contact' => $contact]);
        break;

    // ── CREATE CONTACT ──
    case 'create':
        $name = trim($_POST['name'] ?? '');
        if (!$name) { echo json_encode(['ok' => false, 'error' => 'Name required']); break; }

        $stmt = $db->prepare("INSERT INTO kali_contacts
            (name, nickname, category_id, company, job_title, birthday, location, notes, avatar_color, favorite, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            $name,
            $_POST['nickname'] ?? '',
            !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null,
            $_POST['company'] ?? '',
            $_POST['job_title'] ?? '',
            $_POST['birthday'] ?? null,
            $_POST['location'] ?? '',
            $_POST['notes'] ?? '',
            $_POST['avatar_color'] ?? '#6366f1',
            (int)($_POST['favorite'] ?? 0),
            $_POST['created_by'] ?? 'Master',
        ]);
        $contactId = $db->lastInsertId();

        // Insert details
        $details = json_decode($_POST['details'] ?? '[]', true);
        if (is_array($details)) {
            $dStmt = $db->prepare("INSERT INTO kali_contact_details (contact_id, detail_type, label, value, is_primary) VALUES (?,?,?,?,?)");
            foreach ($details as $d) {
                if (empty($d['value'])) continue;
                $dStmt->execute([$contactId, $d['type'] ?? 'other', $d['label'] ?? '', $d['value'], (int)($d['is_primary'] ?? 0)]);
            }
        }

        echo json_encode(['ok' => true, 'id' => $contactId, 'message' => 'Contact created']);
        break;

    // ── UPDATE CONTACT ──
    case 'update':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }

        $name = trim($_POST['name'] ?? '');
        if (!$name) { echo json_encode(['ok' => false, 'error' => 'Name required']); break; }

        $db->prepare("UPDATE kali_contacts SET
            name=?, nickname=?, category_id=?, company=?, job_title=?, birthday=?, location=?, notes=?, avatar_color=?, favorite=?, updated_at=datetime('now')
            WHERE id=?")->execute([
            $name,
            $_POST['nickname'] ?? '',
            !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null,
            $_POST['company'] ?? '',
            $_POST['job_title'] ?? '',
            $_POST['birthday'] ?? null,
            $_POST['location'] ?? '',
            $_POST['notes'] ?? '',
            $_POST['avatar_color'] ?? '#6366f1',
            (int)($_POST['favorite'] ?? 0),
            $id,
        ]);

        // Replace details: delete old, insert new
        $db->prepare("DELETE FROM kali_contact_details WHERE contact_id = ?")->execute([$id]);
        $details = json_decode($_POST['details'] ?? '[]', true);
        if (is_array($details)) {
            $dStmt = $db->prepare("INSERT INTO kali_contact_details (contact_id, detail_type, label, value, is_primary) VALUES (?,?,?,?,?)");
            foreach ($details as $d) {
                if (empty($d['value'])) continue;
                $dStmt->execute([$id, $d['type'] ?? 'other', $d['label'] ?? '', $d['value'], (int)($d['is_primary'] ?? 0)]);
            }
        }

        echo json_encode(['ok' => true, 'message' => 'Contact updated']);
        break;

    // ── DELETE CONTACT ──
    case 'delete':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("DELETE FROM kali_contact_details WHERE contact_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM kali_contacts WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'message' => 'Contact deleted']);
        break;

    // ── TOGGLE FAVORITE ──
    case 'toggle_favorite':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("UPDATE kali_contacts SET favorite = CASE WHEN favorite=1 THEN 0 ELSE 1 END, updated_at=datetime('now') WHERE id=?")->execute([$id]);
        $newFav = dbScalar(DB_MEMORY, "SELECT favorite FROM kali_contacts WHERE id = ?", [$id]);
        echo json_encode(['ok' => true, 'favorite' => (int)$newFav]);
        break;

    // ── LIST CATEGORIES ──
    case 'categories':
        $cats = dbRows(DB_MEMORY, "SELECT c.*, (SELECT COUNT(*) FROM kali_contacts WHERE category_id = c.id) AS contact_count FROM kali_contact_categories c ORDER BY c.sort_order ASC");
        $total = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_contacts");
        echo json_encode(['ok' => true, 'categories' => $cats, 'total' => (int)$total]);
        break;

    // ── ADD CATEGORY ──
    case 'add_category':
        $name = trim($_POST['name'] ?? '');
        if (!$name) { echo json_encode(['ok' => false, 'error' => 'Name required']); break; }
        $maxOrder = dbScalar(DB_MEMORY, "SELECT MAX(sort_order) FROM kali_contact_categories") ?? 0;
        $db->prepare("INSERT INTO kali_contact_categories (name, color, icon, sort_order) VALUES (?,?,?,?)")->execute([
            $name,
            $_POST['color'] ?? '#6366f1',
            $_POST['icon'] ?? '👤',
            $maxOrder + 1,
        ]);
        echo json_encode(['ok' => true, 'id' => $db->lastInsertId(), 'message' => 'Category created']);
        break;

    // ── UPDATE CATEGORY ──
    case 'update_category':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $fields = []; $params = [];
        foreach (['name','color','icon'] as $f) {
            if (isset($_POST[$f])) { $fields[] = "$f = ?"; $params[] = $_POST[$f]; }
        }
        if (empty($fields)) { echo json_encode(['ok' => false, 'error' => 'No fields']); break; }
        $params[] = $id;
        $db->prepare("UPDATE kali_contact_categories SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        echo json_encode(['ok' => true, 'message' => 'Category updated']);
        break;

    // ── DELETE CATEGORY ──
    case 'delete_category':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("UPDATE kali_contacts SET category_id = NULL WHERE category_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM kali_contact_categories WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'message' => 'Category deleted']);
        break;

    // ── UPLOAD PHOTO ──
    case 'upload_photo':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        if (empty($_FILES['photo'])) { echo json_encode(['ok' => false, 'error' => 'No file']); break; }

        $file = $_FILES['photo'];
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $mime = mime_content_type($file['tmp_name']);
        if (!in_array($mime, $allowed)) { echo json_encode(['ok' => false, 'error' => 'Invalid file type']); break; }
        if ($file['size'] > 5 * 1024 * 1024) { echo json_encode(['ok' => false, 'error' => 'File too large (max 5MB)']); break; }

        $ext = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'][$mime];
        $photoDir = __DIR__ . '/contact_photos/';
        if (!is_dir($photoDir)) mkdir($photoDir, 0755, true);

        // Remove old photo
        $old = dbScalar(DB_MEMORY, "SELECT photo FROM kali_contacts WHERE id = ?", [$id]);
        if ($old && file_exists($photoDir . $old)) unlink($photoDir . $old);

        // Resize to max 400x400 using GD
        $filename = "contact_{$id}_{$ext}." . $ext;
        $dest = $photoDir . $filename;

        $src = match($mime) {
            'image/jpeg' => imagecreatefromjpeg($file['tmp_name']),
            'image/png'  => imagecreatefrompng($file['tmp_name']),
            'image/gif'  => imagecreatefromgif($file['tmp_name']),
            'image/webp' => imagecreatefromwebp($file['tmp_name']),
        };
        $ow = imagesx($src); $oh = imagesy($src);
        $max = 400;
        if ($ow > $max || $oh > $max) {
            $ratio = min($max/$ow, $max/$oh);
            $nw = (int)($ow * $ratio); $nh = (int)($oh * $ratio);
        } else { $nw = $ow; $nh = $oh; }

        // Square crop from center
        $size = min($ow, $oh);
        $cx = (int)(($ow - $size) / 2); $cy = (int)(($oh - $size) / 2);
        $canvas = imagecreatetruecolor($max, $max);
        imagecopyresampled($canvas, $src, 0, 0, $cx, $cy, $max, $max, $size, $size);

        imagejpeg($canvas, $dest, 90);
        imagedestroy($src); imagedestroy($canvas);

        $db->prepare("UPDATE kali_contacts SET photo = ?, updated_at = datetime('now') WHERE id = ?")->execute([$filename, $id]);
        echo json_encode(['ok' => true, 'photo' => $filename, 'url' => "contact_photos/{$filename}"]);
        break;

    // ── DELETE PHOTO ──
    case 'delete_photo':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $old = dbScalar(DB_MEMORY, "SELECT photo FROM kali_contacts WHERE id = ?", [$id]);
        if ($old) { $f = __DIR__ . '/contact_photos/' . $old; if (file_exists($f)) unlink($f); }
        $db->prepare("UPDATE kali_contacts SET photo = NULL, updated_at = datetime('now') WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true]);
        break;

    default:
        echo json_encode(['ok' => false, 'error' => 'Unknown action: ' . $action]);
}
