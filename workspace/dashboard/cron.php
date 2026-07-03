<?php
require_once 'config.php';
requireLogin();

$page_title = '🕐 Cron Jobs';

// Load jobs from cron/jobs.json directly (more reliable than openclaw CLI)
$cronFile = '/home/kali/.openclaw/cron/jobs.json';
$jobs = [];
if (file_exists($cronFile)) {
    $data = json_decode(file_get_contents($cronFile), true);
    $jobs = $data['jobs'] ?? [];
}

// System crontab — with human-readable descriptions
$system_crons = [];
$crontab = @shell_exec('crontab -l 2>/dev/null');
if ($crontab) {
    // Known script descriptions
    $descriptions = [
        'kali_trade_watcher'    => 'Crypto trade watcher — monitors open positions',
        'kali_crypto_monitor'   => 'Crypto price monitor — checks market status',
        'unified_memory_sync'   => 'Memory backfill — syncs conversation history to DB',
        'kali_crypto_news'      => 'Crypto news fetcher — pulls latest market news',
        'kali_network_guardian' => 'Network guardian — scans LAN for new devices',
        'kali_email_checker'    => 'Email checker — polls inbox for new messages',
        'kali_autodream'        => 'Autodream — nightly memory consolidation',
    ];
    foreach (explode("\n", trim($crontab)) as $line) {
        $line = trim($line);
        if (!$line || $line[0] === '#') continue;
        $desc = '';
        foreach ($descriptions as $key => $label) {
            if (strpos($line, $key) !== false) { $desc = $label; break; }
        }
        $system_crons[] = ['raw' => $line, 'desc' => $desc];
    }
}

// Handle toggle/run actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    $act = $input['action'] ?? '';

    if ($act === 'toggle' && !empty($input['id'])) {
        $data = json_decode(file_get_contents($cronFile), true);
        foreach ($data['jobs'] as &$j) {
            if ($j['id'] === $input['id']) {
                $j['enabled'] = !($j['enabled'] ?? true);
                $j['updatedAtMs'] = round(microtime(true) * 1000);
                echo json_encode(['success' => true, 'enabled' => $j['enabled']]);
                file_put_contents($cronFile, json_encode($data, JSON_PRETTY_PRINT));
                exit;
            }
        }
        echo json_encode(['success' => false, 'error' => 'not found']); exit;
    }

    if ($act === 'run_now' && !empty($input['id'])) {
        $out = shell_exec('/home/kali/.kali/bin/kali cron run ' . escapeshellarg($input['id']) . ' 2>&1') ?? '';
        echo json_encode(['success' => true, 'output' => trim($out)]); exit;
    }

    echo json_encode(['success' => false]); exit;
}

// Helper: format schedule
function fmtSchedule($s) {
    if (!$s) return '—';
    $kind = $s['kind'] ?? '';
    if ($kind === 'cron')  return cronHuman($s['expr'] ?? '') ?: '<code>' . htmlspecialchars($s['expr'] ?? '') . '</code>';
    if ($kind === 'every') {
        $ms = (int)($s['everyMs'] ?? 0);
        $sec = round($ms / 1000);
        if ($sec < 60)   return "Every {$sec}s";
        if ($sec < 3600) return "Every " . round($sec/60) . "m";
        return "Every " . round($sec/3600, 1) . "h";
    }
    if ($kind === 'at') {
        $ts = strtotime($s['at'] ?? '');
        return $ts ? date('M j, Y g:i A', $ts) : htmlspecialchars($s['at'] ?? '');
    }
    return htmlspecialchars($kind);
}

// Helper: human-readable cron expression
function cronHuman($expr) {
    $parts = preg_split('/\s+/', trim($expr));
    if (count($parts) < 5) return $expr;
    [$min, $hour, $dom, $mon, $dow] = $parts;
    $days   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    $time   = ($hour !== '*' && $min !== '*')
        ? sprintf('%d:%02d %s', (int)$hour % 12 ?: 12, (int)$min, (int)$hour >= 12 ? 'PM' : 'AM')
        : null;

    // Every minute
    if ($min === '*' && $hour === '*' && $dom === '*' && $mon === '*' && $dow === '*') return 'Every minute';
    // Every N minutes
    if (strpos($min, '*/') === 0 && $hour === '*') return 'Every ' . substr($min,2) . ' min';
    // Daily
    if ($dom === '*' && $mon === '*' && $dow === '*' && $time) return "Daily at $time";
    // Specific weekday
    if ($dom === '*' && $mon === '*' && $dow !== '*' && $time) {
        $dayNames = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        $dayName = $dayNames[(int)$dow] ?? "Day $dow";
        return "{$dayName}s at $time";
    }
    // Weekly (Sunday = 0)
    if ($dom === '*' && $mon === '*' && $dow === '0' && $time) return "Sundays at $time";
    // Monthly
    if ($dom !== '*' && $mon === '*' && $dow === '*' && $time) return "Monthly (day $dom) at $time";
    return $time ? "At $time" : $expr;
}

// Helper: next run for cron expression
function nextCronRun($expr) {
    // Use system to calculate next run
    $out = @shell_exec('python3 -c "
import sys
try:
    from croniter import croniter
    from datetime import datetime
    c = croniter(' . json_encode($expr) . ', datetime.now())
    n = c.get_next(datetime)
    diff = int((n - datetime.now()).total_seconds())
    print(diff)
except: print(-1)
" 2>/dev/null');
    $sec = (int)trim($out ?? '-1');
    if ($sec < 0) return '—';
    if ($sec < 60)    return "in {$sec}s";
    if ($sec < 3600)  return "in " . round($sec/60) . "m";
    if ($sec < 86400) return "in " . round($sec/3600, 1) . "h";
    return "in " . round($sec/86400) . "d";
}

// Helper: next run
function fmtNext($state) {
    $ms = $state['nextRunAtMs'] ?? 0;
    if (!$ms) return '—';
    $sec = round(($ms/1000) - time());
    if ($sec < 0)    return '<span style="color:#f87171">overdue</span>';
    if ($sec < 60)   return "in {$sec}s";
    if ($sec < 3600) return "in " . round($sec/60) . "m";
    if ($sec < 86400) return "in " . round($sec/3600, 1) . "h";
    return "in " . round($sec/86400) . "d";
}

// Helper: last run
function fmtLast($state) {
    $ms = $state['lastRunAtMs'] ?? 0;
    if (!$ms) return '—';
    $sec = time() - round($ms/1000);
    $status = $state['lastStatus'] ?? 'ok';
    $color = $status === 'ok' ? '#4ade80' : '#f87171';
    $label = $status === 'ok' ? '✅' : '⚠️';
    if ($sec < 60)    $ago = "{$sec}s ago";
    elseif ($sec < 3600) $ago = round($sec/60) . "m ago";
    elseif ($sec < 86400) $ago = round($sec/3600, 1) . "h ago";
    else $ago = round($sec/86400) . "d ago";
    $dur = isset($state['lastDurationMs']) ? round($state['lastDurationMs']/1000, 1) . 's' : '';
    return "<span style='color:{$color}'>{$label}</span> {$ago}" . ($dur ? " <span style='color:#6b7280;font-size:0.75em'>({$dur})</span>" : '');
}

require_once 'includes/header.php';
?>

<style>
.cron-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:18px; padding-top:16px; }
.cron-header h2 { font-size:1.2rem; color:var(--text-primary); margin:0; }
.cron-stats { display:flex; gap:12px; }
.cron-stat { background:var(--card-bg); border:1px solid var(--border); border-radius:8px; padding:8px 16px; text-align:center; }
.cron-stat .val { font-size:1.4rem; font-weight:700; color:var(--accent); }
.cron-stat .lbl { font-size:0.68rem; color:var(--text-muted); }
.cron-table { width:100%; border-collapse:collapse; table-layout:fixed; }
.cron-table th { text-align:left; padding:8px 12px; font-size:0.72rem; color:var(--text-muted); text-transform:uppercase; letter-spacing:0.05em; border-bottom:1px solid var(--border); }
.cron-table td { padding:10px 12px; border-bottom:1px solid rgba(255,255,255,0.04); vertical-align:middle; font-size:0.82rem; overflow:hidden; }
.cron-table tr:hover td { background:rgba(255,255,255,0.02); }
.cron-table th:nth-child(1), .cron-table td:nth-child(1) { width:38%; }
.cron-table th:nth-child(2), .cron-table td:nth-child(2) { width:18%; }
.cron-table th:nth-child(3), .cron-table td:nth-child(3) { width:10%; }
.cron-table th:nth-child(4), .cron-table td:nth-child(4) { width:14%; }
.cron-table th:nth-child(5), .cron-table td:nth-child(5) { width:10%; }
.cron-table th:nth-child(6), .cron-table td:nth-child(6) { width:10%; }
.cron-name { font-weight:600; color:var(--text-primary); }
.cron-desc { font-size:0.72rem; color:var(--text-muted); margin-top:2px; }
.cron-badge { display:inline-block; padding:2px 8px; border-radius:10px; font-size:0.68rem; font-weight:600; }
.badge-green { background:rgba(74,222,128,0.12); color:#4ade80; border:1px solid rgba(74,222,128,0.25); }
.badge-red   { background:rgba(248,113,113,0.12); color:#f87171; border:1px solid rgba(248,113,113,0.25); }
.badge-gray  { background:rgba(107,114,128,0.12); color:#9ca3af; border:1px solid rgba(107,114,128,0.25); }
.cron-toggle { position:relative; display:inline-block; width:36px; height:20px; cursor:pointer; }
.cron-toggle input { opacity:0; width:0; height:0; }
.cron-slider { position:absolute; inset:0; background:#374151; border-radius:20px; transition:0.2s; }
.cron-slider:before { content:''; position:absolute; width:14px; height:14px; left:3px; bottom:3px; background:#fff; border-radius:50%; transition:0.2s; }
input:checked + .cron-slider { background:#a78bfa; }
input:checked + .cron-slider:before { transform:translateX(16px); }
.cron-btn { background:rgba(167,139,250,0.1); border:1px solid rgba(167,139,250,0.25); color:#a78bfa; border-radius:5px; padding:3px 10px; font-size:0.72rem; cursor:pointer; transition:background 0.15s; }
.cron-btn:hover { background:rgba(167,139,250,0.2); }
.cron-error { font-size:0.7rem; color:#f87171; margin-top:2px; }
.cron-section { margin-bottom:24px; }
.cron-section-title { font-size:0.8rem; font-weight:600; color:var(--text-muted); text-transform:uppercase; letter-spacing:0.08em; margin-bottom:10px; padding-bottom:6px; border-bottom:1px solid var(--border); }
.cron-msg-preview { font-size:0.7rem; color:#6b7280; width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; cursor:pointer; display:block; }
.cron-msg-preview:hover { color:#a78bfa; }
</style>

<?php
$total   = count($jobs);
$active  = count(array_filter($jobs, fn($j) => $j['enabled'] ?? true));
$errors  = count(array_filter($jobs, fn($j) => ($j['state']['consecutiveErrors'] ?? 0) > 0));
?>

<div class="cron-header">
    <h2>🕐 Cron Jobs</h2>
    <div class="cron-stats">
        <div class="cron-stat"><div class="val"><?= $total ?></div><div class="lbl">Total</div></div>
        <div class="cron-stat"><div class="val" style="color:#4ade80"><?= $active ?></div><div class="lbl">Active</div></div>
        <div class="cron-stat"><div class="val" style="color:#f87171"><?= $errors ?></div><div class="lbl">Errors</div></div>
    </div>
</div>

<div class="cron-section">
    <div class="cron-section-title">OpenClaw Jobs</div>
    <table class="cron-table">
        <thead>
            <tr>
                <th>Job</th>
                <th>Schedule</th>
                <th>Next Run</th>
                <th>Last Run</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($jobs)): ?>
            <tr><td colspan="6" style="text-align:center;color:var(--text-muted);padding:30px;">No jobs found</td></tr>
        <?php endif; ?>
        <?php foreach ($jobs as $job):
            $enabled = $job['enabled'] ?? true;
            $state   = $job['state'] ?? [];
            $errors  = (int)($state['consecutiveErrors'] ?? 0);
            $lastErr = $state['lastError'] ?? '';
        ?>
        <tr>
            <td>
                <div class="cron-name"><?= htmlspecialchars($job['name'] ?? 'Unnamed') ?></div>
                <?php if (!empty($job['description'])): ?>
                    <div class="cron-desc"><?= htmlspecialchars($job['description']) ?></div>
                <?php endif; ?>
                <?php if (!empty($job['payload']['message'])): ?>
                    <div class="cron-msg-preview" onclick="showJobPrompt(<?= htmlspecialchars(json_encode($job['payload']['message'])) ?>)" title="Click to view full prompt">
                        📝 <?= htmlspecialchars(substr($job['payload']['message'], 0, 80)) ?>...
                    </div>
                <?php endif; ?>
                <?php if ($errors > 0 && $lastErr): ?>
                    <div class="cron-error">⚠️ <?= htmlspecialchars(substr($lastErr, 0, 80)) ?></div>
                <?php endif; ?>
            </td>
            <td><?= fmtSchedule($job['schedule'] ?? []) ?></td>
            <td style="color:#a78bfa;white-space:nowrap;"><?= fmtNext($state) ?></td>
            <td style="white-space:nowrap;"><?= fmtLast($state) ?></td>
            <td>
                <span class="cron-badge <?= $enabled ? 'badge-green' : 'badge-gray' ?>">
                    <?= $enabled ? 'Active' : 'Disabled' ?>
                </span>
                <?php if ($errors > 0): ?>
                    <span class="cron-badge badge-red" style="margin-left:4px;"><?= $errors ?> err</span>
                <?php endif; ?>
            </td>
            <td style="white-space:nowrap;">
                <label class="cron-toggle" title="<?= $enabled ? 'Disable' : 'Enable' ?>">
                    <input type="checkbox" <?= $enabled ? 'checked' : '' ?> onchange="toggleJob('<?= htmlspecialchars($job['id']) ?>', this)">
                    <span class="cron-slider"></span>
                </label>
                <button class="cron-btn" style="margin-left:6px;" onclick="runNow('<?= htmlspecialchars($job['id']) ?>', '<?= htmlspecialchars($job['name'] ?? '') ?>')">▶ Run</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if (!empty($system_crons)): ?>
<div class="cron-section">
    <div class="cron-section-title">System Crontab</div>
    <table class="cron-table">
        <thead>
            <tr>
                <th>Job</th>
                <th>Schedule</th>
                <th>Next Run</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($system_crons as $cron):
            // Parse cron expression from raw line
            $parts = preg_split('/\s+/', trim($cron['raw']));
            $expr = implode(' ', array_slice($parts, 0, 5));
            $cmd  = implode(' ', array_slice($parts, 5));
            // Extract script name
            preg_match('/(\w+\.py)/', $cmd, $m);
            $script = $m[1] ?? basename(explode(' ', $cmd)[0]);
        ?>
        <tr>
            <td>
                <div class="cron-name"><?= htmlspecialchars($script) ?></div>
                <?php if ($cron['desc']): ?>
                    <div class="cron-desc"><?= htmlspecialchars($cron['desc']) ?></div>
                <?php endif; ?>
                <div class="cron-msg-preview" onclick="Swal.fire({title:'Command',html:'<pre style=\'text-align:left;white-space:pre-wrap;font-size:0.78rem;color:#e5e7eb;\'><?= htmlspecialchars(addslashes($cron['raw'])) ?></pre>',background:'#1a1f2e',color:'#e5e7eb',showCloseButton:true,showConfirmButton:false})" title="Click to view full command">
                    <?= htmlspecialchars(substr($cmd, 0, 80)) ?>
                </div>
            </td>
            <td>
                <span style="color:#a78bfa;font-weight:500;"><?= cronHuman($expr) ?: htmlspecialchars($expr) ?></span>
                <div style="font-size:0.7rem;color:#4b5563;font-family:var(--mono);margin-top:2px;"><?= htmlspecialchars($expr) ?></div>
            </td>
            <td style="color:#a78bfa"><?= nextCronRun($expr) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<script>
async function toggleJob(id, checkbox) {
    const was = !checkbox.checked;
    try {
        const r = await fetch('cron.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'toggle', id})});
        const d = await r.json();
        if (!d.success) { checkbox.checked = was; Swal.fire({icon:'error',title:'Failed',text:d.error||'Unknown error',timer:2000,showConfirmButton:false,background:'#1a1f2e'}); }
        else {
            const row = checkbox.closest('tr');
            const badge = row.querySelector('.cron-badge');
            if (d.enabled) { badge.textContent='Active'; badge.className='cron-badge badge-green'; }
            else           { badge.textContent='Disabled'; badge.className='cron-badge badge-gray'; }
        }
    } catch(e) { checkbox.checked = was; }
}

async function runNow(id, name) {
    const btn = event.target;
    btn.disabled = true; btn.textContent = '⏳';
    try {
        const r = await fetch('cron.php', {method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({action:'run_now', id})});
        const d = await r.json();
        Swal.fire({icon:'success', title:'Job triggered', text: name + ' started', timer:2500, showConfirmButton:false, background:'#1a1f2e'});
    } catch(e) {
        Swal.fire({icon:'error', title:'Failed', text:e.message, timer:2000, showConfirmButton:false, background:'#1a1f2e'});
    } finally { btn.disabled=false; btn.textContent='▶ Run'; }
}

function showJobPrompt(msg) {
    Swal.fire({
        title: '📝 Job Prompt',
        html: '<pre style="text-align:left;white-space:pre-wrap;font-size:0.78rem;color:#e5e7eb;max-height:400px;overflow-y:auto;">' + msg.replace(/</g,'&lt;') + '</pre>',
        background: '#1a1f2e',
        color: '#e5e7eb',
        width: '700px',
        showConfirmButton: false,
        showCloseButton: true,
    });
}
</script>

<?php require_once 'includes/footer.php'; ?>
