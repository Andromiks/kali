<?php
/**
 * KALI KNOWLEDGE API
 * Browse, search, tag, and manage the knowledge base from the dashboard.
 * Files live in ~/Desktop/KNOWLEDGE/, metadata in kali_memory.db.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

header('Content-Type: application/json');

$db = getDB(DB_MEMORY);
if ($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS kali_knowledge (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename TEXT NOT NULL,
        filepath TEXT NOT NULL,
        file_type TEXT NOT NULL,
        file_size INTEGER DEFAULT 0,
        file_hash TEXT,
        topic TEXT,
        tags TEXT DEFAULT '',
        summary TEXT,
        extracted_text TEXT,
        char_count INTEGER DEFAULT 0,
        word_count INTEGER DEFAULT 0,
        status TEXT DEFAULT 'inbox',
        scanned_at DATETIME,
        sorted_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_knowledge_topic ON kali_knowledge(topic)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_knowledge_status ON kali_knowledge(status)");
}

$action = $_REQUEST['action'] ?? '';

// ── Helper: recursively scan disk folders ──
function scanFolderTree($baseDir, $relPath = '') {
    $fullPath = $relPath ? $baseDir . '/' . $relPath : $baseDir;
    if (!is_dir($fullPath)) return [];

    $result = [];
    $items = @scandir($fullPath);
    if (!$items) return [];

    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item[0] === '.') continue;
        $itemFull = $fullPath . '/' . $item;
        if (!is_dir($itemFull)) continue;

        $itemRel = $relPath ? $relPath . '/' . $item : $item;

        // Count files directly in this folder
        $directFiles = 0;
        $subItems = @scandir($itemFull) ?: [];
        foreach ($subItems as $f) {
            if ($f === '.' || $f === '..') continue;
            if (is_file($itemFull . '/' . $f)) $directFiles++;
        }

        $children = scanFolderTree($baseDir, $itemRel);

        $totalFiles = $directFiles;
        foreach ($children as $child) $totalFiles += $child['total_files'];

        $result[] = [
            'name'         => $item,
            'path'         => $itemRel,
            'direct_files' => $directFiles,
            'total_files'  => $totalFiles,
            'created_at'   => date('Y-m-d H:i', filectime($itemFull)),
            'modified_at'  => date('Y-m-d H:i', filemtime($itemFull)),
            'children'     => $children,
        ];
    }

    usort($result, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $result;
}

switch ($action) {

    // ── LIST FILES (DB-based, with subfolder path matching) ──
    case 'list':
        $topic = $_GET['topic'] ?? '';
        $type = $_GET['type'] ?? '';
        $status = $_GET['status'] ?? '';
        $search = $_GET['search'] ?? '';

        $where = "WHERE 1=1";
        $params = [];

        if ($topic !== '' && $topic !== 'all') {
            if ($topic === 'inbox') {
                $where .= " AND status = 'inbox'";
            } elseif ($topic === 'untagged') {
                $where .= " AND (tags IS NULL OR tags = '')";
            } else {
                $where .= " AND (topic = ? OR topic LIKE ?)";
                $params[] = $topic;
                $params[] = $topic . '/%';
            }
        }
        if ($type) { $where .= " AND file_type = ?"; $params[] = $type; }
        if ($search) {
            $where .= " AND (filename LIKE ? OR tags LIKE ? OR summary LIKE ? OR extracted_text LIKE ?)";
            $s = "%{$search}%";
            $params = array_merge($params, [$s, $s, $s, $s]);
        }

        $files = dbRows(DB_MEMORY,
            "SELECT id, filename, filepath, file_type, file_size, topic, tags, summary, word_count, status, scanned_at, sorted_at
             FROM kali_knowledge $where ORDER BY status ASC, sorted_at DESC, scanned_at DESC",
            $params);

        // Enrich with disk dates
        foreach ($files as &$f) {
            if (!empty($f['filepath']) && file_exists($f['filepath'])) {
                $f['created_at'] = date('Y-m-d H:i', filectime($f['filepath']));
                $f['modified_at'] = date('Y-m-d H:i', filemtime($f['filepath']));
            } else {
                $f['created_at'] = $f['scanned_at'] ?? null;
                $f['modified_at'] = $f['sorted_at'] ?? $f['scanned_at'] ?? null;
            }
        }
        unset($f);

        echo json_encode(['ok' => true, 'files' => $files]);
        break;

    // ── BROWSE DISK FOLDER (returns files on disk, enriched with DB metadata) ──
    case 'browse':
        $relPath = trim($_GET['path'] ?? '', '/');
        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $targetDir = $relPath ? $knowledgeDir . '/' . $relPath : $knowledgeDir;

        // Security: ensure path stays within knowledgeDir
        $realTarget = realpath($targetDir);
        $realBase   = realpath($knowledgeDir);
        if (!$realTarget || !$realBase || strpos($realTarget, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid path']); break;
        }

        $items = @scandir($realTarget) ?: [];
        $diskFiles = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $fullPath = $realTarget . '/' . $item;
            if (!is_file($fullPath)) continue;
            $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
            $diskFiles[] = [
                'filename'  => $item,
                'filepath'  => $fullPath,
                'file_size' => filesize($fullPath),
                'file_type' => $ext ?: 'other',
                'created_at' => date('Y-m-d H:i', filectime($fullPath)),
                'modified_at' => date('Y-m-d H:i', filemtime($fullPath)),
                'on_disk'   => true,
            ];
        }

        // Enrich with DB metadata where filepath matches
        $filepaths = array_column($diskFiles, 'filepath');
        $dbMeta = [];
        if ($filepaths) {
            $placeholders = implode(',', array_fill(0, count($filepaths), '?'));
            $rows = dbRows(DB_MEMORY,
                "SELECT id, filepath, file_type, topic, tags, summary, word_count, status, scanned_at
                 FROM kali_knowledge WHERE filepath IN ($placeholders)", $filepaths);
            foreach ($rows as $row) $dbMeta[$row['filepath']] = $row;
        }

        foreach ($diskFiles as &$f) {
            $meta = $dbMeta[$f['filepath']] ?? null;
            $f['id']         = $meta['id'] ?? null;
            $f['topic']      = $meta['topic'] ?? ($relPath ?: null);
            $f['tags']       = $meta['tags'] ?? '';
            $f['summary']    = $meta['summary'] ?? '';
            $f['word_count'] = $meta['word_count'] ?? 0;
            $f['status']     = $meta['status'] ?? 'untracked';
            $f['scanned_at'] = $meta['scanned_at'] ?? null;
            $f['in_db']      = $meta !== null;
        }
        unset($f);

        usort($diskFiles, fn($a, $b) => strcmp($a['filename'], $b['filename']));
        echo json_encode(['ok' => true, 'files' => $diskFiles, 'path' => $relPath]);
        break;

    // ── GET SINGLE FILE ──
    case 'get':
        $id = (int)($_GET['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $file = dbRow(DB_MEMORY, "SELECT * FROM kali_knowledge WHERE id = ?", [$id]);
        if (!$file) { echo json_encode(['ok' => false, 'error' => 'Not found']); break; }
        // Truncate extracted text for API response
        if ($file['extracted_text'] && strlen($file['extracted_text']) > 5000) {
            $file['extracted_text'] = substr($file['extracted_text'], 0, 5000) . '...';
        }
        echo json_encode(['ok' => true, 'file' => $file]);
        break;

    // ── TOPICS LIST (DB-based, for stats/counts) ──
    case 'topics':
        $topics = dbRows(DB_MEMORY,
            "SELECT topic, COUNT(*) as file_count, SUM(file_size) as total_size
             FROM kali_knowledge WHERE topic IS NOT NULL AND topic != ''
             GROUP BY topic ORDER BY file_count DESC");
        $inbox = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_knowledge WHERE status = 'inbox'");
        $total = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_knowledge");
        echo json_encode(['ok' => true, 'topics' => $topics, 'inbox_count' => (int)$inbox, 'total' => (int)$total]);
        break;

    // ── FOLDERS (disk-based tree) ──
    case 'folders':
        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';

        if (!is_dir($knowledgeDir)) {
            echo json_encode(['ok' => false, 'error' => 'Knowledge directory not found: ' . $knowledgeDir]);
            break;
        }

        // Count inbox files on disk
        $inboxDir = $knowledgeDir . '/inbox';
        $inboxCount = 0;
        if (is_dir($inboxDir)) {
            $inboxItems = @scandir($inboxDir) ?: [];
            foreach ($inboxItems as $f) {
                if ($f !== '.' && $f !== '..' && $f[0] !== '.' && is_file($inboxDir . '/' . $f)) $inboxCount++;
            }
        }

        // Count files directly in root (not in subfolders)
        $rootFiles = 0;
        $rootItems = @scandir($knowledgeDir) ?: [];
        foreach ($rootItems as $f) {
            if ($f !== '.' && $f !== '..' && $f[0] !== '.' && is_file($knowledgeDir . '/' . $f)) $rootFiles++;
        }

        $tree = scanFolderTree($knowledgeDir);

        // Total = sum of all top-level folder file counts
        $totalOnDisk = $inboxCount;
        foreach ($tree as $t) $totalOnDisk += $t['total_files'];

        echo json_encode([
            'ok'          => true,
            'tree'        => $tree,
            'inbox_count' => $inboxCount,
            'root_files'  => $rootFiles,
            'total'       => $totalOnDisk,
            'base_dir'    => $knowledgeDir,
        ]);
        break;

    // ── TAG FILE ──
    case 'tag':
        $id = (int)($_POST['id'] ?? 0);
        $tags = trim($_POST['tags'] ?? '');
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("UPDATE kali_knowledge SET tags = ? WHERE id = ?")->execute([$tags, $id]);
        echo json_encode(['ok' => true, 'message' => 'Tags updated']);
        break;

    // ── SET SUMMARY ──
    case 'summarize':
        $id = (int)($_POST['id'] ?? 0);
        $summary = trim($_POST['summary'] ?? '');
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("UPDATE kali_knowledge SET summary = ? WHERE id = ?")->execute([$summary, $id]);
        echo json_encode(['ok' => true, 'message' => 'Summary updated']);
        break;

    // ── SORT (move to topic, supports subfolders like "security/tools") ──
    case 'sort':
        $id = (int)($_POST['id'] ?? 0);
        $topic = trim($_POST['topic'] ?? '');
        // Sanitize: allow letters, numbers, hyphens, underscores, forward slashes
        $topic = preg_replace('/[^a-zA-Z0-9_\-\/]/', '_', $topic);
        $topic = trim($topic, '/');
        if (!$id || !$topic) { echo json_encode(['ok' => false, 'error' => 'ID and topic required']); break; }

        $file = dbRow(DB_MEMORY, "SELECT * FROM kali_knowledge WHERE id = ?", [$id]);
        if (!$file) { echo json_encode(['ok' => false, 'error' => 'Not found']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $topicDir = $knowledgeDir . '/' . $topic;
        if (!is_dir($topicDir)) mkdir($topicDir, 0755, true);

        $oldPath = $file['filepath'];
        $newPath = $topicDir . '/' . $file['filename'];

        if (file_exists($oldPath) && $oldPath !== $newPath) {
            // Handle collision
            if (file_exists($newPath)) {
                $info = pathinfo($file['filename']);
                $i = 1;
                do {
                    $newPath = $topicDir . '/' . $info['filename'] . "_{$i}." . $info['extension'];
                    $i++;
                } while (file_exists($newPath));
            }
            rename($oldPath, $newPath);
        }

        $db->prepare("UPDATE kali_knowledge SET topic=?, filepath=?, status='sorted', sorted_at=datetime('now') WHERE id=?")
            ->execute([$topic, $newPath, $id]);
        echo json_encode(['ok' => true, 'message' => "Moved to {$topic}/"]);
        break;

    // ── DELETE (DB entry only) ──
    case 'delete':
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $db->prepare("DELETE FROM kali_knowledge WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'message' => 'Removed from knowledge base']);
        break;

    // ── CREATE FOLDER ──
    case 'create_folder':
        $parentPath = trim($_POST['parent'] ?? '', '/');
        $folderName = trim($_POST['name'] ?? '');
        $folderName = preg_replace('/[^a-zA-Z0-9_\-\. ]/', '_', $folderName);
        if (!$folderName) { echo json_encode(['ok' => false, 'error' => 'Folder name required']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $targetDir = $parentPath ? $knowledgeDir . '/' . $parentPath . '/' . $folderName : $knowledgeDir . '/' . $folderName;

        $realBase = realpath($knowledgeDir);
        // Parent must exist or be base
        $parentFull = $parentPath ? realpath($knowledgeDir . '/' . $parentPath) : $realBase;
        if (!$parentFull || strpos($parentFull, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid parent path']); break;
        }
        if (is_dir($targetDir)) { echo json_encode(['ok' => false, 'error' => 'Folder already exists']); break; }

        if (mkdir($targetDir, 0755, true)) {
            echo json_encode(['ok' => true, 'message' => "Created folder: $folderName"]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Failed to create folder']);
        }
        break;

    // ── CREATE FILE ──
    case 'create_file':
        $parentPath = trim($_POST['parent'] ?? '', '/');
        $fileName = trim($_POST['name'] ?? '');
        $content = $_POST['content'] ?? '';
        $fileName = preg_replace('/[^a-zA-Z0-9_\-\. ]/', '_', $fileName);
        if (!$fileName) { echo json_encode(['ok' => false, 'error' => 'File name required']); break; }
        // Add .md extension if none
        if (!pathinfo($fileName, PATHINFO_EXTENSION)) $fileName .= '.md';

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $targetDir = $parentPath ? $knowledgeDir . '/' . $parentPath : $knowledgeDir;
        $targetFile = $targetDir . '/' . $fileName;

        $realBase = realpath($knowledgeDir);
        $realTarget = realpath($targetDir);
        if (!$realTarget || strpos($realTarget, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid path']); break;
        }
        if (file_exists($targetFile)) { echo json_encode(['ok' => false, 'error' => 'File already exists']); break; }

        if (file_put_contents($targetFile, $content) !== false) {
            echo json_encode(['ok' => true, 'message' => "Created: $fileName"]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Failed to create file']);
        }
        break;

    // ── RENAME FILE OR FOLDER ──
    case 'rename':
        $oldPath = trim($_POST['path'] ?? '');
        $newName = trim($_POST['new_name'] ?? '');
        $newName = preg_replace('/[^a-zA-Z0-9_\-\. ]/', '_', $newName);
        if (!$oldPath || !$newName) { echo json_encode(['ok' => false, 'error' => 'Path and new name required']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $fullOld = $knowledgeDir . '/' . $oldPath;
        $realBase = realpath($knowledgeDir);
        $realOld = realpath($fullOld);
        if (!$realOld || strpos($realOld, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid path']); break;
        }

        $parentDir = dirname($realOld);
        $fullNew = $parentDir . '/' . $newName;
        if (file_exists($fullNew)) { echo json_encode(['ok' => false, 'error' => 'Name already exists']); break; }

        if (rename($realOld, $fullNew)) {
            // Update DB filepaths if it was a file
            if (is_file($fullNew)) {
                $db->prepare("UPDATE kali_knowledge SET filename=?, filepath=? WHERE filepath=?")->execute([$newName, $fullNew, $realOld]);
            } else {
                // Folder rename — update all files under old path
                $stmt = $db->prepare("UPDATE kali_knowledge SET filepath = REPLACE(filepath, ?, ?), topic = REPLACE(topic, ?, ?) WHERE filepath LIKE ?");
                $oldRel = ltrim(str_replace($realBase, '', $realOld), '/');
                $newRel = ltrim(str_replace($realBase, '', $fullNew), '/');
                $stmt->execute([$realOld, $fullNew, $oldRel, $newRel, $realOld . '%']);
            }
            echo json_encode(['ok' => true, 'message' => "Renamed to: $newName"]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Rename failed']);
        }
        break;

    // ── MOVE FILE OR FOLDER ──
    case 'move':
        $sourcePath = trim($_POST['source'] ?? '');
        $destPath = trim($_POST['dest'] ?? '', '/');
        if (!$sourcePath) { echo json_encode(['ok' => false, 'error' => 'Source path required']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $realBase = realpath($knowledgeDir);
        $fullSource = realpath($knowledgeDir . '/' . $sourcePath);
        if (!$fullSource || strpos($fullSource, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid source']); break;
        }

        $destDir = $destPath ? $knowledgeDir . '/' . $destPath : $knowledgeDir;
        if (!is_dir($destDir)) mkdir($destDir, 0755, true);
        $realDest = realpath($destDir);
        if (!$realDest || strpos($realDest, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid destination']); break;
        }

        $baseName = basename($fullSource);
        $newFull = $realDest . '/' . $baseName;
        if (file_exists($newFull)) { echo json_encode(['ok' => false, 'error' => "$baseName already exists in destination"]); break; }

        if (rename($fullSource, $newFull)) {
            // Update DB
            if (is_file($newFull)) {
                $newTopic = $destPath ?: null;
                $db->prepare("UPDATE kali_knowledge SET filepath=?, topic=? WHERE filepath=?")->execute([$newFull, $newTopic, $fullSource]);
            } else {
                $oldRel = ltrim(str_replace($realBase, '', $fullSource), '/');
                $newRel = ltrim(str_replace($realBase, '', $newFull), '/');
                $stmt = $db->prepare("UPDATE kali_knowledge SET filepath = REPLACE(filepath, ?, ?), topic = REPLACE(topic, ?, ?) WHERE filepath LIKE ?");
                $stmt->execute([$fullSource, $newFull, $oldRel, $newRel, $fullSource . '%']);
            }
            echo json_encode(['ok' => true, 'message' => "Moved to: " . ($destPath ?: 'root')]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Move failed']);
        }
        break;

    // ── COPY FILE OR FOLDER ──
    case 'copy':
        $sourcePath = trim($_POST['source'] ?? '');
        $destPath = trim($_POST['dest'] ?? '', '/');
        if (!$sourcePath) { echo json_encode(['ok' => false, 'error' => 'Source path required']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $realBase = realpath($knowledgeDir);
        $fullSource = realpath($knowledgeDir . '/' . $sourcePath);
        if (!$fullSource || strpos($fullSource, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid source']); break;
        }

        $destDir = $destPath ? $knowledgeDir . '/' . $destPath : $knowledgeDir;
        if (!is_dir($destDir)) mkdir($destDir, 0755, true);
        $realDest = realpath($destDir);
        if (!$realDest || strpos($realDest, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid destination']); break;
        }

        $baseName = basename($fullSource);
        $newFull = $realDest . '/' . $baseName;
        // Handle collision
        if (file_exists($newFull)) {
            $info = pathinfo($baseName);
            $i = 1;
            do {
                $newName = ($info['extension'] ?? '')
                    ? $info['filename'] . "_copy{$i}." . $info['extension']
                    : $baseName . "_copy{$i}";
                $newFull = $realDest . '/' . $newName;
                $i++;
            } while (file_exists($newFull));
        }

        if (is_file($fullSource)) {
            $ok = copy($fullSource, $newFull);
        } else {
            // Recursive folder copy
            $ok = false;
            $output = shell_exec("cp -r " . escapeshellarg($fullSource) . " " . escapeshellarg($newFull) . " 2>&1");
            $ok = is_dir($newFull);
        }

        if ($ok) {
            echo json_encode(['ok' => true, 'message' => "Copied to: " . basename($newFull)]);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Copy failed']);
        }
        break;

    // ── DELETE FROM DISK ──
    case 'delete_disk':
        $path = trim($_POST['path'] ?? '');
        if (!$path) { echo json_encode(['ok' => false, 'error' => 'Path required']); break; }

        $knowledgeDir = getenv('HOME') . '/Desktop/KNOWLEDGE';
        $realBase = realpath($knowledgeDir);
        $fullPath = realpath($knowledgeDir . '/' . $path);
        if (!$fullPath || strpos($fullPath, $realBase) !== 0 || $fullPath === $realBase) {
            echo json_encode(['ok' => false, 'error' => 'Invalid path']); break;
        }

        if (is_file($fullPath)) {
            unlink($fullPath);
            $db->prepare("DELETE FROM kali_knowledge WHERE filepath = ?")->execute([$fullPath]);
            echo json_encode(['ok' => true, 'message' => 'File deleted']);
        } elseif (is_dir($fullPath)) {
            shell_exec("rm -rf " . escapeshellarg($fullPath) . " 2>&1");
            // Remove all DB entries under this folder
            $db->prepare("DELETE FROM kali_knowledge WHERE filepath LIKE ?")->execute([$fullPath . '%']);
            echo json_encode(['ok' => true, 'message' => 'Folder deleted']);
        } else {
            echo json_encode(['ok' => false, 'error' => 'Not found']);
        }
        break;

    // ── SCAN (trigger CLI scan) ──
    case 'scan':
        $flag = ($_POST['scope'] ?? 'inbox') === 'all' ? '--all' : '--inbox';
        $output = shell_exec("python3 /home/kali/.openclaw/workspace/kali_knowledge_manager.py scan {$flag} 2>&1");
        echo json_encode(['ok' => true, 'output' => $output]);
        break;

    // ── STATS ──
    case 'stats':
        $total = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_knowledge");
        $inbox = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_knowledge WHERE status = 'inbox'");
        $sorted = dbScalar(DB_MEMORY, "SELECT COUNT(*) FROM kali_knowledge WHERE status = 'sorted'");
        $totalSize = dbScalar(DB_MEMORY, "SELECT COALESCE(SUM(file_size), 0) FROM kali_knowledge");
        $totalWords = dbScalar(DB_MEMORY, "SELECT COALESCE(SUM(word_count), 0) FROM kali_knowledge");
        $topics = dbScalar(DB_MEMORY, "SELECT COUNT(DISTINCT topic) FROM kali_knowledge WHERE topic IS NOT NULL AND topic != ''");
        $types = dbRows(DB_MEMORY, "SELECT file_type, COUNT(*) as cnt FROM kali_knowledge GROUP BY file_type ORDER BY cnt DESC");

        echo json_encode(['ok' => true, 'stats' => [
            'total' => (int)$total, 'inbox' => (int)$inbox, 'sorted' => (int)$sorted,
            'total_size' => (int)$totalSize, 'total_words' => (int)$totalWords,
            'topics' => (int)$topics, 'types' => $types
        ]]);
        break;

    // ── OPEN / SERVE FILE BY PATH (untracked files) ──
    case 'open_path':
        $path = $_GET['path'] ?? '';
        $realBase = realpath(getenv('HOME') . '/Desktop/KNOWLEDGE');
        $realPath = realpath($path);
        if (!$realPath || !$realBase || strpos($realPath, $realBase) !== 0) {
            echo json_encode(['ok' => false, 'error' => 'Invalid path']); break;
        }
        if (!file_exists($realPath)) { echo json_encode(['ok' => false, 'error' => 'File not found']); break; }
        $ext  = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        $mimes = [
            'pdf'=>'application/pdf','txt'=>'text/plain','md'=>'text/plain',
            'html'=>'text/html','json'=>'application/json','csv'=>'text/csv',
            'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg',
            'gif'=>'image/gif','webp'=>'image/webp',
            'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ];
        $mime = $mimes[$ext] ?? 'application/octet-stream';
        $inline = in_array($ext, ['pdf','txt','md','html','json','csv','png','jpg','jpeg','gif','webp']);
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addslashes(basename($realPath)) . '"');
        header('Content-Length: ' . filesize($realPath));
        header('Cache-Control: private, max-age=3600');
        readfile($realPath);
        exit;

    // ── OPEN / SERVE FILE ──
    case 'open':
        $id = (int)($_GET['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'error' => 'ID required']); break; }
        $file = dbRow(DB_MEMORY, "SELECT filepath, filename, file_type FROM kali_knowledge WHERE id = ?", [$id]);
        if (!$file) { echo json_encode(['ok' => false, 'error' => 'Not found']); break; }
        $path = $file['filepath'];
        if (!file_exists($path)) { echo json_encode(['ok' => false, 'error' => 'File not found on disk']); break; }

        // Determine MIME type
        $mimes = [
            'pdf' => 'application/pdf', 'txt' => 'text/plain', 'md' => 'text/plain',
            'html' => 'text/html', 'json' => 'application/json', 'csv' => 'text/csv',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif', 'webp' => 'image/webp',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = $mimes[$ext] ?? 'application/octet-stream';

        // Inline for viewable types, attachment for others
        $inline = in_array($ext, ['pdf', 'txt', 'md', 'html', 'json', 'csv', 'png', 'jpg', 'jpeg', 'gif', 'webp']);
        $disposition = $inline ? 'inline' : 'attachment';

        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($file['filename']) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;

    default:
        echo json_encode(['ok' => false, 'error' => 'Unknown action: ' . $action]);
}
