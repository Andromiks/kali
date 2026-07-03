<?php
/**
 * KALI CODING API
 * Backend API for the Coding Page — project management, file operations,
 * chat persistence, and terminal execution.
 * Tables stored in kali_memory.db, isolated from main memory.
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

header('Content-Type: application/json');

// ── Projects base directory (VM projects) ──
define('PROJECTS_BASE', '/home/kali/projects');

// ── Initialize database tables ──
function initCodingTables(): void {
    $db = getDB(DB_MEMORY);
    if (!$db) return;

    // Project registry
    $db->exec("CREATE TABLE IF NOT EXISTS coding_projects (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        type TEXT NOT NULL CHECK(type IN ('vm', 'local')),
        path TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_opened_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    // Coding chat sessions (per-project)
    $db->exec("CREATE TABLE IF NOT EXISTS coding_sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        title TEXT DEFAULT 'New Session',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (project_id) REFERENCES coding_projects(id) ON DELETE CASCADE
    )");

    // Coding chat messages (isolated from main memory)
    $db->exec("CREATE TABLE IF NOT EXISTS coding_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id INTEGER NOT NULL,
        role TEXT NOT NULL CHECK(role IN ('user', 'assistant', 'system')),
        content TEXT NOT NULL,
        file_context TEXT,
        model TEXT,
        tokens INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (session_id) REFERENCES coding_sessions(id) ON DELETE CASCADE
    )");

    // Indexes for fast lookups
    $db->exec("CREATE INDEX IF NOT EXISTS idx_coding_messages_session
        ON coding_messages(session_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_coding_sessions_project
        ON coding_sessions(project_id, updated_at DESC)");
}

initCodingTables();

// ── Read JSON POST body ──
$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? ($_REQUEST['action'] ?? '');

// ── Helper: send JSON response with HTTP status ──
function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// ── Helper: sanitize project name ──
function sanitizeProjectName(string $name): string {
    $name = trim($name);
    $name = preg_replace('/[^a-zA-Z0-9_\-\. ]/', '_', $name);
    return $name;
}

// ── Helper: get project by ID or fail ──
function getProjectOrFail(int $id): array {
    $project = dbRow(DB_MEMORY, "SELECT * FROM coding_projects WHERE id = ?", [$id]);
    if (!$project) {
        jsonResponse(['error' => 'Project not found'], 404);
    }
    return $project;
}

// ── Helper: validate file path is within project root (security) ──
function validateProjectPath(int $projectId, string $relativePath): array {
    $project = getProjectOrFail($projectId);

    // Reject paths with '..' segments
    if (preg_match('/(?:^|[\\/])\.\.(?:[\\/]|$)/', $relativePath)) {
        jsonResponse(['error' => 'Access denied: path outside project root'], 403);
    }

    // Reject absolute paths
    if (strpos($relativePath, '/') === 0 || preg_match('/^[A-Za-z]:/', $relativePath)) {
        jsonResponse(['error' => 'Access denied: path outside project root'], 403);
    }

    $projectRoot = realpath($project['path']);
    if (!$projectRoot) {
        jsonResponse(['error' => 'Project root directory not found'], 404);
    }

    $fullPath = $projectRoot . '/' . $relativePath;

    // For existing files/dirs, use realpath directly
    $resolved = realpath($fullPath);
    if ($resolved !== false) {
        if (strpos($resolved, $projectRoot) !== 0) {
            jsonResponse(['error' => 'Access denied: path outside project root'], 403);
        }
        return ['path' => $resolved, 'project' => $project, 'root' => $projectRoot];
    }

    // For non-existing files (create operations), validate the parent directory
    $parentDir = dirname($fullPath);
    $resolvedParent = realpath($parentDir);
    if ($resolvedParent === false) {
        jsonResponse(['error' => 'Parent directory not found'], 404);
    }
    if (strpos($resolvedParent, $projectRoot) !== 0) {
        jsonResponse(['error' => 'Access denied: path outside project root'], 403);
    }

    // Construct the full path from the resolved parent + basename
    $validatedPath = $resolvedParent . '/' . basename($fullPath);
    return ['path' => $validatedPath, 'project' => $project, 'root' => $projectRoot];
}

// ── Helper: detect language from file extension (Monaco language IDs) ──
function detectLanguage(string $filename): string {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $map = [
        'js'    => 'javascript',
        'mjs'   => 'javascript',
        'cjs'   => 'javascript',
        'jsx'   => 'javascript',
        'ts'    => 'typescript',
        'tsx'   => 'typescript',
        'py'    => 'python',
        'pyw'   => 'python',
        'php'   => 'php',
        'html'  => 'html',
        'htm'   => 'html',
        'css'   => 'css',
        'scss'  => 'scss',
        'sass'  => 'scss',
        'less'  => 'less',
        'json'  => 'json',
        'xml'   => 'xml',
        'svg'   => 'xml',
        'yaml'  => 'yaml',
        'yml'   => 'yaml',
        'md'    => 'markdown',
        'markdown' => 'markdown',
        'sql'   => 'sql',
        'sh'    => 'shell',
        'bash'  => 'shell',
        'zsh'   => 'shell',
        'bat'   => 'bat',
        'cmd'   => 'bat',
        'ps1'   => 'powershell',
        'rb'    => 'ruby',
        'java'  => 'java',
        'c'     => 'c',
        'h'     => 'c',
        'cpp'   => 'cpp',
        'cc'    => 'cpp',
        'cxx'   => 'cpp',
        'hpp'   => 'cpp',
        'cs'    => 'csharp',
        'go'    => 'go',
        'rs'    => 'rust',
        'swift' => 'swift',
        'kt'    => 'kotlin',
        'kts'   => 'kotlin',
        'r'     => 'r',
        'lua'   => 'lua',
        'pl'    => 'perl',
        'pm'    => 'perl',
        'ini'   => 'ini',
        'toml'  => 'ini',
        'conf'  => 'ini',
        'cfg'   => 'ini',
        'dockerfile' => 'dockerfile',
        'makefile'   => 'makefile',
        'graphql'    => 'graphql',
        'gql'        => 'graphql',
        'vue'   => 'html',
        'svelte'=> 'html',
        'tf'    => 'hcl',
        'dart'  => 'dart',
        'ex'    => 'elixir',
        'exs'   => 'elixir',
    ];

    // Handle special filenames (no extension)
    $basename = strtolower(basename($filename));
    $nameMap = [
        'dockerfile' => 'dockerfile',
        'makefile'   => 'makefile',
        'gemfile'    => 'ruby',
        'rakefile'   => 'ruby',
        '.gitignore' => 'ini',
        '.env'       => 'ini',
    ];

    if (isset($nameMap[$basename])) {
        return $nameMap[$basename];
    }

    return $map[$ext] ?? 'plaintext';
}

// ── Route actions ──
switch ($action) {

    // ═══════════════════════════════════════════
    // PROJECT CRUD
    // ═══════════════════════════════════════════

    // ── Create Project ──
    case 'create_project':
        $name = sanitizeProjectName($input['name'] ?? '');
        $type = $input['type'] ?? '';

        if (!$name) {
            jsonResponse(['error' => 'Project name is required'], 400);
        }
        if (!in_array($type, ['vm', 'local'])) {
            jsonResponse(['error' => 'Project type must be "vm" or "local"'], 400);
        }

        $path = '';
        if ($type === 'vm') {
            // Create directory under /home/kali/projects/
            $path = PROJECTS_BASE . '/' . $name;

            // Ensure base projects directory exists
            if (!is_dir(PROJECTS_BASE)) {
                @mkdir(PROJECTS_BASE, 0755, true);
            }

            if (is_dir($path)) {
                jsonResponse(['error' => 'A project directory with that name already exists'], 400);
            }

            if (!@mkdir($path, 0755, true)) {
                jsonResponse(['error' => 'Failed to create project directory'], 500);
            }
        } else {
            // Local projects — path is managed client-side via File System Access API
            $localFolder = trim($input['local_folder'] ?? $name);
            $path = 'local://' . $localFolder;
        }

        try {
            $db = getDB(DB_MEMORY);
            $stmt = $db->prepare("INSERT INTO coding_projects (name, type, path) VALUES (?, ?, ?)");
            $stmt->execute([$name, $type, $path]);
            $projectId = (int)$db->lastInsertId();

            jsonResponse([
                'ok'         => true,
                'project_id' => $projectId,
                'path'       => $path,
                'message'    => "Project '{$name}' created"
            ]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }
        break;

    // ── List Projects ──
    case 'list_projects':
        $projects = dbRows(DB_MEMORY,
            "SELECT id, name, type, path, created_at, last_opened_at
             FROM coding_projects
             ORDER BY last_opened_at DESC"
        );

        jsonResponse(['ok' => true, 'projects' => $projects]);
        break;

    // ── Open Project (update last_opened_at, return project data) ──
    case 'open_project':
        $projectId = (int)($input['project_id'] ?? 0);
        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }

        $project = getProjectOrFail($projectId);

        // Update last_opened_at timestamp
        try {
            $db = getDB(DB_MEMORY);
            $db->prepare("UPDATE coding_projects SET last_opened_at = CURRENT_TIMESTAMP WHERE id = ?")
               ->execute([$projectId]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }

        // Refresh project data after update
        $project = dbRow(DB_MEMORY, "SELECT * FROM coding_projects WHERE id = ?", [$projectId]);

        jsonResponse([
            'ok'      => true,
            'project' => $project
        ]);
        break;

    // ── Delete Project ──
    case 'delete_project':
        $projectId = (int)($input['project_id'] ?? 0);
        $deleteFiles = (bool)($input['delete_files'] ?? false);

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }

        $project = getProjectOrFail($projectId);

        // Optionally delete VM project files from disk
        if ($deleteFiles && $project['type'] === 'vm' && !empty($project['path'])) {
            $realPath = realpath($project['path']);
            $realBase = realpath(PROJECTS_BASE);

            // Safety: only delete if path is under PROJECTS_BASE
            if ($realPath && $realBase && strpos($realPath, $realBase) === 0 && $realPath !== $realBase) {
                // Use rm -rf with escaped path
                shell_exec('rm -rf ' . escapeshellarg($realPath) . ' 2>&1');
            }
        }

        // Delete project record (cascades to sessions and messages via FK)
        try {
            $db = getDB(DB_MEMORY);
            // Delete messages for all sessions of this project
            $db->prepare("DELETE FROM coding_messages WHERE session_id IN
                (SELECT id FROM coding_sessions WHERE project_id = ?)")
               ->execute([$projectId]);
            // Delete sessions
            $db->prepare("DELETE FROM coding_sessions WHERE project_id = ?")
               ->execute([$projectId]);
            // Delete project
            $db->prepare("DELETE FROM coding_projects WHERE id = ?")
               ->execute([$projectId]);

            jsonResponse([
                'ok'      => true,
                'message' => "Project '{$project['name']}' deleted"
            ]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }
        break;

    // ═══════════════════════════════════════════
    // FILE OPERATIONS
    // ═══════════════════════════════════════════

    // ── List Directory ──
    case 'list_directory':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '.';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }

        // For root listing, validate the project root itself
        if ($relativePath === '' || $relativePath === '.' || $relativePath === './') {
            $project = getProjectOrFail($projectId);
            $projectRoot = realpath($project['path']);
            if (!$projectRoot || !is_dir($projectRoot)) {
                jsonResponse(['error' => 'Project root directory not found'], 404);
            }
            $dirPath = $projectRoot;
        } else {
            $validated = validateProjectPath($projectId, $relativePath);
            $dirPath = $validated['path'];
        }

        if (!is_dir($dirPath)) {
            jsonResponse(['error' => 'Not a directory: ' . $relativePath], 400);
        }

        $entries = @scandir($dirPath);
        if ($entries === false) {
            jsonResponse(['error' => 'Failed to read directory'], 500);
        }

        $dirs = [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;

            $entryPath = $dirPath . '/' . $entry;
            $isDir = is_dir($entryPath);
            $stat = @stat($entryPath);

            $item = [
                'name'     => $entry,
                'type'     => $isDir ? 'dir' : 'file',
                'size'     => $stat ? $stat['size'] : 0,
                'modified' => $stat ? date('c', $stat['mtime']) : null,
            ];

            if ($isDir) {
                $dirs[] = $item;
            } else {
                $files[] = $item;
            }
        }

        // Sort alphabetically within each group
        usort($dirs, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        usort($files, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        // Directories first, then files
        jsonResponse(['ok' => true, 'files' => array_merge($dirs, $files)]);
        break;

    // ── Read File ──
    case 'read_file':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$relativePath) {
            jsonResponse(['error' => 'path is required'], 400);
        }

        $validated = validateProjectPath($projectId, $relativePath);
        $filePath = $validated['path'];

        if (!is_file($filePath)) {
            jsonResponse(['error' => 'File not found: ' . $relativePath], 404);
        }

        $content = @file_get_contents($filePath);
        if ($content === false) {
            jsonResponse(['error' => 'Failed to read file'], 500);
        }

        $language = detectLanguage($filePath);
        $size = strlen($content);

        jsonResponse([
            'ok'       => true,
            'content'  => $content,
            'language' => $language,
            'size'     => $size,
        ]);
        break;

    // ── Write File ──
    case 'write_file':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '';
        $content = $input['content'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$relativePath) {
            jsonResponse(['error' => 'path is required'], 400);
        }

        $validated = validateProjectPath($projectId, $relativePath);
        $filePath = $validated['path'];

        if (!is_file($filePath)) {
            jsonResponse(['error' => 'File not found: ' . $relativePath], 404);
        }

        $bytes = @file_put_contents($filePath, $content);
        if ($bytes === false) {
            jsonResponse(['error' => 'Write failed: unable to write to file'], 500);
        }

        jsonResponse(['ok' => true, 'size' => $bytes]);
        break;

    // ── Create File ──
    case 'create_file':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '';
        $content = $input['content'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$relativePath) {
            jsonResponse(['error' => 'path is required'], 400);
        }

        $validated = validateProjectPath($projectId, $relativePath);
        $filePath = $validated['path'];

        if (file_exists($filePath)) {
            jsonResponse(['error' => 'File already exists: ' . $relativePath], 400);
        }

        $bytes = @file_put_contents($filePath, $content);
        if ($bytes === false) {
            jsonResponse(['error' => 'Write failed: unable to create file'], 500);
        }

        jsonResponse(['ok' => true]);
        break;

    // ── Create Folder ──
    case 'create_folder':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$relativePath) {
            jsonResponse(['error' => 'path is required'], 400);
        }

        $validated = validateProjectPath($projectId, $relativePath);
        $folderPath = $validated['path'];

        if (file_exists($folderPath)) {
            jsonResponse(['error' => 'Path already exists: ' . $relativePath], 400);
        }

        if (!@mkdir($folderPath, 0755, true)) {
            jsonResponse(['error' => 'Failed to create folder'], 500);
        }

        jsonResponse(['ok' => true]);
        break;

    // ── Rename File/Folder ──
    case 'rename':
        $projectId = (int)($input['project_id'] ?? 0);
        $oldRelPath = $input['old_path'] ?? '';
        $newRelPath = $input['new_path'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$oldRelPath || !$newRelPath) {
            jsonResponse(['error' => 'old_path and new_path are required'], 400);
        }

        $validatedOld = validateProjectPath($projectId, $oldRelPath);
        $validatedNew = validateProjectPath($projectId, $newRelPath);
        $oldPath = $validatedOld['path'];
        $newPath = $validatedNew['path'];

        if (!file_exists($oldPath)) {
            jsonResponse(['error' => 'Source not found: ' . $oldRelPath], 404);
        }
        if (file_exists($newPath)) {
            jsonResponse(['error' => 'Destination already exists: ' . $newRelPath], 400);
        }

        if (!@rename($oldPath, $newPath)) {
            jsonResponse(['error' => 'Rename failed'], 500);
        }

        jsonResponse(['ok' => true]);
        break;

    // ── Delete File/Folder ──
    case 'delete':
        $projectId = (int)($input['project_id'] ?? 0);
        $relativePath = $input['path'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$relativePath) {
            jsonResponse(['error' => 'path is required'], 400);
        }

        $validated = validateProjectPath($projectId, $relativePath);
        $targetPath = $validated['path'];
        $projectRoot = $validated['root'];

        if (!file_exists($targetPath)) {
            jsonResponse(['error' => 'Path not found: ' . $relativePath], 404);
        }

        // Prevent deleting the project root itself
        if (realpath($targetPath) === realpath($projectRoot)) {
            jsonResponse(['error' => 'Cannot delete project root'], 403);
        }

        if (is_file($targetPath) || is_link($targetPath)) {
            if (!@unlink($targetPath)) {
                jsonResponse(['error' => 'Failed to delete file'], 500);
            }
        } elseif (is_dir($targetPath)) {
            // Try rmdir first (works for empty directories)
            if (!@rmdir($targetPath)) {
                // Non-empty directory: use rm -rf with escaped path
                $result = shell_exec('rm -rf ' . escapeshellarg($targetPath) . ' 2>&1');
                if (is_dir($targetPath)) {
                    jsonResponse(['error' => 'Failed to delete directory'], 500);
                }
            }
        }

        jsonResponse(['ok' => true]);
        break;

    // ═══════════════════════════════════════════
    // TERMINAL
    // ═══════════════════════════════════════════

    // ── Execute Command ──
    case 'exec_command':
        $projectId = (int)($input['project_id'] ?? 0);
        $command = $input['command'] ?? '';

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }
        if (!$command) {
            jsonResponse(['error' => 'command is required'], 400);
        }

        $project = getProjectOrFail($projectId);

        // Determine working directory for VM projects
        $cwd = null;
        if ($project['type'] === 'vm' && !empty($project['path'])) {
            $realPath = realpath($project['path']);
            if ($realPath && is_dir($realPath)) {
                $cwd = $realPath;
            }
        }

        $execStart = microtime(true);

        // Build the command with timeout and proper escaping
        // Wrap user command in `timeout 300 bash -c <command>` with stdin redirected from /dev/null
        $escapedCmd = escapeshellarg($command);
        $fullCmd = "timeout 300 bash -c {$escapedCmd} </dev/null 2>&1";

        // Prepend cd to project directory for VM projects
        if ($cwd) {
            $fullCmd = "cd " . escapeshellarg($cwd) . " && " . $fullCmd;
        }

        // Execute using proc_open with pipes for stdout/stderr capture
        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        $process = proc_open($fullCmd, $descriptors, $pipes);

        if (!is_resource($process)) {
            jsonResponse(['error' => 'Failed to execute command'], 500);
        }

        // Close stdin immediately
        fclose($pipes[0]);

        // Read stdout and stderr
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        $duration = round(microtime(true) - $execStart, 2);

        // Combine output (stderr appended to stdout)
        $output = $stdout;
        if (!empty($stderr)) {
            $output .= ($output ? "\n" : '') . $stderr;
        }

        // Exit code 124 = timeout command killed the process
        if ($exitCode === 124) {
            jsonResponse([
                'error' => 'Command timed out after 300 seconds',
                'output' => $output,
                'exit_code' => 124,
                'duration' => $duration,
            ], 408);
        }

        jsonResponse([
            'ok' => true,
            'output' => $output,
            'exit_code' => $exitCode,
            'duration' => $duration,
        ]);
        break;

    // ═══════════════════════════════════════════
    // CHAT PERSISTENCE
    // ═══════════════════════════════════════════

    // ── Create Session ──
    case 'create_session':
        $projectId = (int)($input['project_id'] ?? 0);
        $title = trim($input['title'] ?? 'New Session');

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }

        // Verify project exists
        getProjectOrFail($projectId);

        if (!$title) {
            $title = 'New Session';
        }

        try {
            $db = getDB(DB_MEMORY);
            $stmt = $db->prepare("INSERT INTO coding_sessions (project_id, title) VALUES (?, ?)");
            $stmt->execute([$projectId, $title]);
            $sessionId = (int)$db->lastInsertId();

            jsonResponse([
                'ok' => true,
                'session_id' => $sessionId,
            ]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }
        break;

    // ── List Sessions ──
    case 'list_sessions':
        $projectId = (int)($input['project_id'] ?? 0);

        if (!$projectId) {
            jsonResponse(['error' => 'project_id is required'], 400);
        }

        $sessions = dbRows(DB_MEMORY,
            "SELECT id, project_id, title, created_at, updated_at
             FROM coding_sessions
             WHERE project_id = ?
             ORDER BY updated_at DESC",
            [$projectId]
        );

        jsonResponse(['ok' => true, 'sessions' => $sessions]);
        break;

    // ── Load Session ──
    case 'load_session':
        $sessionId = (int)($input['session_id'] ?? 0);

        if (!$sessionId) {
            jsonResponse(['error' => 'session_id is required'], 400);
        }

        $messages = dbRows(DB_MEMORY,
            "SELECT id, session_id, role, content, file_context, model, tokens, created_at
             FROM coding_messages
             WHERE session_id = ?
             ORDER BY created_at ASC",
            [$sessionId]
        );

        jsonResponse(['ok' => true, 'messages' => $messages]);
        break;

    // ── Send Message ──
    case 'send_message':
        $sessionId = (int)($input['session_id'] ?? 0);
        $role = $input['role'] ?? '';
        $content = $input['content'] ?? '';
        $fileContext = $input['file_context'] ?? null;
        $model = $input['model'] ?? null;
        $tokens = (int)($input['tokens'] ?? 0);

        if (!$sessionId) {
            jsonResponse(['error' => 'session_id is required'], 400);
        }
        if (!in_array($role, ['user', 'assistant', 'system'])) {
            jsonResponse(['error' => 'role must be user, assistant, or system'], 400);
        }
        if ($content === '') {
            jsonResponse(['error' => 'content is required'], 400);
        }

        try {
            $db = getDB(DB_MEMORY);

            // Insert message into coding_messages only (isolated from main memory)
            $stmt = $db->prepare(
                "INSERT INTO coding_messages (session_id, role, content, file_context, model, tokens)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$sessionId, $role, $content, $fileContext, $model, $tokens]);
            $messageId = (int)$db->lastInsertId();

            // Update session's updated_at timestamp
            $db->prepare("UPDATE coding_sessions SET updated_at = CURRENT_TIMESTAMP WHERE id = ?")
               ->execute([$sessionId]);

            jsonResponse([
                'ok' => true,
                'message_id' => $messageId,
            ]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }
        break;

    // ═══════════════════════════════════════════
    // OPEN EXISTING FOLDER
    // ═══════════════════════════════════════════

    // ── List VM Folders (for "Open Project" dialog) ──
    case 'list_vm_folders':
        $folders = [];
        if (is_dir(PROJECTS_BASE)) {
            $entries = @scandir(PROJECTS_BASE);
            if ($entries) {
                // Get list of already-registered project paths
                $registeredPaths = [];
                $rows = dbRows(DB_MEMORY, "SELECT path FROM coding_projects WHERE type = 'vm'");
                foreach ($rows as $row) {
                    $registeredPaths[] = $row['path'];
                }

                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') continue;
                    $fullPath = PROJECTS_BASE . '/' . $entry;
                    if (is_dir($fullPath)) {
                        $folders[] = [
                            'name' => $entry,
                            'path' => $fullPath,
                            'registered' => in_array($fullPath, $registeredPaths),
                        ];
                    }
                }
                usort($folders, fn($a, $b) => strcasecmp($a['name'], $b['name']));
            }
        }
        jsonResponse(['ok' => true, 'folders' => $folders]);
        break;

    // ── Open Existing VM Folder as Project ──
    case 'open_existing_folder':
        $name = sanitizeProjectName($input['name'] ?? '');
        $path = trim($input['path'] ?? '');

        if (!$name) {
            jsonResponse(['error' => 'Project name is required'], 400);
        }
        if (!$path) {
            jsonResponse(['error' => 'Path is required'], 400);
        }

        // Validate the path exists and is a directory
        $realPath = realpath($path);
        if (!$realPath || !is_dir($realPath)) {
            jsonResponse(['error' => 'Directory not found: ' . $path], 404);
        }

        // Security: path must be under /home/kali/ (allow projects outside /home/kali/projects/ but within home)
        if (strpos($realPath, '/home/kali/') !== 0) {
            jsonResponse(['error' => 'Access denied: path must be under /home/kali/'], 403);
        }

        // Check if already registered
        $existing = dbRow(DB_MEMORY, "SELECT id FROM coding_projects WHERE type = 'vm' AND path = ?", [$realPath]);
        if ($existing) {
            jsonResponse(['ok' => true, 'project_id' => (int)$existing['id'], 'message' => 'Project already registered']);
            break;
        }

        try {
            $db = getDB(DB_MEMORY);
            $stmt = $db->prepare("INSERT INTO coding_projects (name, type, path) VALUES (?, 'vm', ?)");
            $stmt->execute([$name, $realPath]);
            $projectId = (int)$db->lastInsertId();

            jsonResponse([
                'ok'         => true,
                'project_id' => $projectId,
                'path'       => $realPath,
                'message'    => "Project '{$name}' registered from existing folder"
            ]);
        } catch (PDOException $e) {
            jsonResponse(['error' => 'Database error: ' . $e->getMessage()], 500);
        }
        break;

    // ═══════════════════════════════════════════
    // DEFAULT — Unknown action
    // ═══════════════════════════════════════════

    default:
        jsonResponse(['error' => 'Unknown action: ' . $action], 400);
}
