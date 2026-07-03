<?php
/**
 * activity_feed.php — "Things Kali is doing for you right now"
 *
 * Single aggregated feed for the Tasks pane in chat_window.php. Pulls from:
 *   - kali_task_queue (with noise filter on garbage command extractions)
 *   - Swarm status (/tmp/kali_swarm_status.json)
 *   - @-tool status (/tmp/kali_at_tool_*.json)
 *
 * Returns three buckets:
 *   active[]    — running right now (clickable to jump to widget)
 *   recent[]    — last ~10 completed items worth remembering
 *   hidden_count — how many junk entries we filtered out (for the UI toggle)
 *
 * The old task_list action in chat2.php just dumped kali_task_queue raw,
 * which was 90% parser-extraction noise ("sudo apt install -y 'it'"). This
 * endpoint is the Option B rewrite Master asked for: actionable, honest,
 * quiet by default.
 */
require_once __DIR__ . '/../config.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$showDebug = !empty($_GET['debug']);  // ?debug=1 to include filtered noise

$result = [
    'success'      => true,
    'ts'           => date('c'),
    'active'       => [],
    'recent'       => [],
    'hidden_count' => 0,
];

// ────────────────────────────────────────────────────────────────────────
// 1) kali_task_queue — the long-running shell commands Kali backgrounded
// ────────────────────────────────────────────────────────────────────────

/**
 * Decide whether a task_queue row is real work vs parser noise.
 * We're liberal about keeping anything that looks like a real command
 * and strict about dropping single-word/prose/placeholder junk.
 */
function isRealCommand(string $cmd): bool {
    $cmd = trim($cmd);
    if ($cmd === '') return false;
    if (strlen($cmd) < 5) return false;

    // Drop quoted-word-only installs like `sudo apt install -y 'it'`
    if (preg_match("/^sudo\s+apt(-get)?\s+install\s+-y?\s*['\"]([a-zA-Z]{1,6})['\"]\s*$/i", $cmd)) return false;

    // Drop rows containing placeholder tokens like <target IP>, <your-token>, etc.
    if (preg_match('/<[a-zA-Z ]+>/', $cmd)) return false;

    // Drop obvious prose (sentences, not commands)
    //  - starts with a capital "proper sentence" opener
    //  - contains conversational phrasing
    if (preg_match('/^(To |You can |In order |If you |Here is |This is |The following)/i', $cmd)) return false;
    if (preg_match('/\b(you can|in order|as shown|please note|make sure)\b/i', $cmd)) return false;

    // Drop bare prose without any shell-y characters (no /, no -, no =, no &&, no |)
    if (!preg_match('/[\/\-=&|$`]/', $cmd) && str_word_count($cmd) > 6) return false;

    return true;
}

/** Produce a short, clean label and an emoji hint for a command */
function taskHint(string $cmd): array {
    $cmd = trim($cmd);

    // Special-case high-value patterns first — make them immediately recognizable
    if (stripos($cmd, 'kali_image_generator') !== false) {
        // Try to extract the prompt
        if (preg_match('/--prompt\s+["\']?([^"\']{3,80})/', $cmd, $m)) {
            return ['emoji' => '🎨', 'label' => 'Image: ' . trim($m[1]), 'bin' => 'comfyui'];
        }
        return ['emoji' => '🎨', 'label' => 'ComfyUI image generation', 'bin' => 'comfyui'];
    }
    if (stripos($cmd, 'kali_image_analyzer') !== false) {
        return ['emoji' => '👁️', 'label' => 'Image analysis (vision)', 'bin' => 'vision'];
    }
    if (stripos($cmd, 'kali_rich_search') !== false) {
        if (preg_match('/kali_rich_search\.py\s+(?:--\w+\s+)*["\']?([^"\']{2,60})/', $cmd, $m)) {
            return ['emoji' => '🔎', 'label' => 'Search: ' . trim($m[1]), 'bin' => 'search'];
        }
        return ['emoji' => '🔎', 'label' => 'Rich search', 'bin' => 'search'];
    }
    if (stripos($cmd, 'agent-browser') !== false) {
        if (preg_match('/agent-browser\s+(\w+)/', $cmd, $m)) {
            return ['emoji' => '🌐', 'label' => 'Browser: ' . $m[1], 'bin' => 'browser'];
        }
        return ['emoji' => '🌐', 'label' => 'Browser action', 'bin' => 'browser'];
    }
    if (stripos($cmd, 'kali_news') !== false || stripos($cmd, '@news') !== false) {
        return ['emoji' => '📰', 'label' => 'News briefing', 'bin' => 'news'];
    }
    if (stripos($cmd, 'kali_osint') !== false || stripos($cmd, 'maigret ') !== false || stripos($cmd, 'sherlock ') !== false) {
        return ['emoji' => '🔍', 'label' => 'OSINT recon', 'bin' => 'osint'];
    }
    if (stripos($cmd, 'kali_swarm') !== false) {
        return ['emoji' => '🐟', 'label' => 'Swarm prediction', 'bin' => 'swarm'];
    }
    if (stripos($cmd, 'piper') !== false || stripos($cmd, 'tts') !== false) {
        return ['emoji' => '🔊', 'label' => 'TTS speech', 'bin' => 'tts'];
    }
    if (stripos($cmd, 'whisper') !== false) {
        return ['emoji' => '🎤', 'label' => 'Whisper transcription', 'bin' => 'whisper'];
    }

    // Generic — first token tells us what kind of work this is
    if (preg_match('/^(\w+)/', $cmd, $m)) {
        $bin = strtolower($m[1]);
    } else {
        $bin = '';
    }
    $emjMap = [
        'sudo'    => '🛡️',
        'apt'     => '📦', 'apt-get' => '📦',
        'wget'    => '⬇️', 'curl' => '🌐',
        'python'  => '🐍', 'python3' => '🐍',
        'nmap'    => '🛰️', 'nikto' => '🛰️', 'masscan' => '🛰️',
        'git'     => '🔀',
        'docker'  => '🐳',
        'ffmpeg'  => '🎞️',
        'rsync'   => '🔁', 'scp' => '🔁',
        'ssh'     => '🔐',
        'find'    => '🔎', 'grep' => '🔎', 'rg' => '🔎',
        'ls'      => '📁',
        'cat'     => '📄', 'less' => '📄', 'head' => '📄', 'tail' => '📄',
        'tar'     => '🗜️', 'zip' => '🗜️', 'unzip' => '🗜️',
        'echo'    => '📝',
        'sqlite3' => '🗄️',
        'systemctl' => '⚙️',
    ];
    $emj = $emjMap[$bin] ?? '⚙️';

    // Short label: first ~70 chars of command, one-line
    $label = preg_replace('/\s+/', ' ', $cmd);
    if (strlen($label) > 70) $label = substr($label, 0, 67) . '…';

    return ['emoji' => $emj, 'label' => $label, 'bin' => $bin];
}

$dbPath = $DB_PATH ?? '/home/kali/.openclaw/workspace/memory_system/kali_memory.db';
if (file_exists($dbPath)) {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // ── Source A: kali_task_log (RICH — every command Kali runs through chat) ──
        // This table captures the real activity: image gens, curl calls, python
        // scripts, etc. Far better signal than kali_task_queue.
        $checkLog = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_task_log'");
        if ($checkLog->fetch()) {
            $rows = $db->query("
                SELECT id, task_type, command, exit_code, duration_seconds, channel, created_at
                FROM kali_task_log
                WHERE created_at > datetime('now', '-3 days')
                ORDER BY id DESC LIMIT 60
            ")->fetchAll(PDO::FETCH_ASSOC);

            $shown = 0;
            foreach ($rows as $t) {
                $cmd = (string)($t['command'] ?? '');
                if (!$showDebug && !isRealCommand($cmd)) { $result['hidden_count']++; continue; }
                if ($shown >= 12) { $result['hidden_count']++; continue; }
                $hint = taskHint($cmd);
                $exitCode = $t['exit_code'];
                $status = ($exitCode === 0 || $exitCode === '0') ? 'done' : 'failed';
                $dur = $t['duration_seconds'] ? round((float)$t['duration_seconds'], 1) . 's' : '';
                $sub = trim('chat · ' . $dur);
                $result['recent'][] = [
                    'kind'      => 'task_log',
                    'id'        => 'tlog_' . $t['id'],
                    'emoji'     => $hint['emoji'],
                    'title'     => $hint['label'],
                    'subtitle'  => $sub,
                    'status'    => $status,
                    'completed' => $t['created_at'],
                ];
                $shown++;
            }
        }

        // ── Source B: kali_task_queue (long-running background commands) ──
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='kali_task_queue'");
        if ($check->fetch()) {
            // Running / pending
            $running = $db->query("
                SELECT task_id, description, status, progress, created_at
                FROM kali_task_queue
                WHERE status IN ('pending','in_progress')
                ORDER BY created_at DESC LIMIT 20
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($running as $t) {
                $cmd = (string)($t['description'] ?? '');
                if (!$showDebug && !isRealCommand($cmd)) { $result['hidden_count']++; continue; }
                $hint = taskHint($cmd);
                $result['active'][] = [
                    'kind'     => 'task_queue',
                    'id'       => $t['task_id'],
                    'emoji'    => $hint['emoji'],
                    'title'    => $hint['label'],
                    'subtitle' => 'background command',
                    'status'   => $t['status'],
                    'started'  => $t['created_at'],
                ];
            }
        }
    } catch (Throwable $e) {
        // fail-soft — other sources still work
    }
}

// ────────────────────────────────────────────────────────────────────────
// 2) Swarm — single running swarm if any
// ────────────────────────────────────────────────────────────────────────
$swarmStatusFile = '/tmp/kali_swarm_status.json';
if (file_exists($swarmStatusFile)) {
    $s = json_decode(@file_get_contents($swarmStatusFile), true);
    if (is_array($s) && !empty($s['running'])) {
        $total = (int)($s['total_agents'] ?? 0);
        $done = 0;
        if (!empty($s['agents']) && is_array($s['agents'])) {
            foreach ($s['agents'] as $a) {
                if (strtolower($a['status'] ?? '') === 'done') $done++;
            }
        }
        $result['active'][] = [
            'kind'     => 'swarm',
            'id'       => (string)($s['prediction_id'] ?? 'swarm'),
            'emoji'    => '🐟',
            'title'    => 'Swarm: ' . substr((string)($s['question'] ?? 'prediction'), 0, 60),
            'subtitle' => $total > 0 ? "$done/$total agents" : 'starting…',
            'status'   => 'in_progress',
            'started'  => $s['started_at'] ?? null,
            'domain'   => $s['domain'] ?? null,
        ];
    } elseif (is_array($s) && !empty($s['completed'])) {
        // Recent completion (if within 5 minutes)
        $finishedTs = isset($s['finished_at']) ? strtotime($s['finished_at']) : 0;
        if ($finishedTs && (time() - $finishedTs) < 300) {
            $prob = round(100 * (float)($s['final_probability'] ?? 0.5));
            $dir  = $s['final_direction'] ?? 'uncertain';
            $result['recent'][] = [
                'kind'      => 'swarm',
                'id'        => (string)($s['prediction_id'] ?? 'swarm'),
                'emoji'     => '🐟',
                'title'     => 'Swarm: ' . substr((string)($s['question'] ?? 'prediction'), 0, 60),
                'subtitle'  => "$prob% $dir",
                'status'    => 'done',
                'completed' => $s['finished_at'] ?? null,
            ];
        }
    }
}

// ────────────────────────────────────────────────────────────────────────
// 3) @-tool status files (OSINT, News, Pentest, Trading, Shopping, Social)
// ────────────────────────────────────────────────────────────────────────
$atToolMap = [
    'osint'    => ['🔍', 'OSINT Recon'],
    'news'     => ['📰', 'News Briefing'],
    'trading'  => ['📈', 'Trading Analysis'],
    'shopping' => ['🛒', 'Shopping Research'],
    'pentest'  => ['🛡️', 'Pentest Scan'],
    'social'   => ['🌐', 'Social Intel'],
];
foreach ($atToolMap as $tool => [$emj, $title]) {
    $f = "/tmp/kali_at_tool_{$tool}.json";
    if (!file_exists($f)) continue;
    $td = json_decode(@file_get_contents($f), true);
    if (!is_array($td)) continue;
    if (!empty($td['running'])) {
        $totalAgents = (int)($td['total_agents'] ?? 0);
        $doneAgents = 0;
        if (!empty($td['agents']) && is_array($td['agents'])) {
            foreach ($td['agents'] as $a) {
                if (strtolower($a['status'] ?? '') === 'done') $doneAgents++;
            }
        }
        $result['active'][] = [
            'kind'     => 'at_tool',
            'id'       => $tool,
            'emoji'    => $emj,
            'title'    => $title . ': ' . substr((string)($td['query'] ?? ''), 0, 50),
            'subtitle' => $totalAgents > 0 ? "$doneAgents/$totalAgents agents" : 'running',
            'status'   => 'in_progress',
            'started'  => $td['started_at'] ?? null,
        ];
    }
}

echo json_encode($result, JSON_UNESCAPED_SLASHES);
