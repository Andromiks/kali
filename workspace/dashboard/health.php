<?php
/**
 * health.php — System Health page.
 *
 * Wave 5 of github-publishable-onboarding.
 *
 * Lists every enabled AI provider, every enabled messaging channel, and every
 * service with a non-empty host/path. Renders a row per target with a gray
 * placeholder dot, then JS fires parallel POST requests to api/probe.php
 * — one per row — and updates each row as its result arrives.
 *
 * Color rules (uniform with Settings page):
 *   green = ok
 *   yellow = ok=false AND code=timeout
 *   red = ok=false AND any other code
 *
 * Re-run-all button has a 5-second debounce.
 *
 * Secrets that leak into validator_result.detail are masked server-side
 * by api/probe.php before render.
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

require_once 'config.php';
requireLogin();
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/settings_manager.php';
require_once __DIR__ . '/includes/csrf.php';

$page_title = '🩺 System Health';

// Build the row list from current config
$cfg  = sm_load_config();
$rows = [];

foreach (($cfg['ai_providers'] ?? []) as $pid => $p) {
    if (empty($p['enabled'])) continue;
    $rows[] = [
        'kind'  => 'ai_providers',
        'id'    => $pid,
        'label' => '🤖 ' . str_replace('_', ' ', $pid),
        'detail_static' => $p['base_url'] ?? '',
    ];
}
foreach (($cfg['messaging'] ?? []) as $cid => $c) {
    if (empty($c['enabled'])) continue;
    $rows[] = [
        'kind'  => 'messaging',
        'id'    => $cid,
        'label' => '💬 ' . ucfirst($cid),
        'detail_static' => '',
    ];
}
foreach (($cfg['services'] ?? []) as $sid => $s) {
    $val = $s['base_url'] ?? $s['binary_path'] ?? $s['host'] ?? '';
    // Only render services that look configured (non-default-template)
    $skip_defaults = [
        'imap.example.com', 'smtp.example.com',
    ];
    if (!$val || in_array($val, $skip_defaults, true)) continue;
    $rows[] = [
        'kind'  => 'services',
        'id'    => $sid,
        'label' => '⚙️ ' . str_replace('_', ' ', $sid),
        'detail_static' => $val,
    ];
}

$h_csrf = csrf_token();

require __DIR__ . '/includes/header.php';
?>

<style>
.health-wrap { padding: 20px 28px; }
.health-controls { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
.health-controls h1 { margin: 0; font-size: 1.4rem; color: var(--text-primary, #e6edf7); }
.health-rerun { padding: 9px 18px; border-radius: 9px; background: linear-gradient(135deg, #00b4d8, #00d4ff); color: #061018; border: none; font-weight: 600; cursor: pointer; transition: all .2s; }
.health-rerun:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(0,212,255,0.25); }
.health-rerun:disabled { opacity: 0.5; cursor: not-allowed; transform: none; box-shadow: none; }

.health-table { width: 100%; border-collapse: collapse; background: var(--bg-card, rgba(15,18,30,0.5)); border: 1px solid rgba(255,255,255,0.06); border-radius: 12px; overflow: hidden; }
.health-table th { text-align: left; padding: 14px 18px; background: rgba(255,255,255,0.025); font-size: 0.78rem; text-transform: uppercase; letter-spacing: 1px; color: var(--text-muted, #94a3b8); font-weight: 600; }
.health-table td { padding: 14px 18px; border-top: 1px solid rgba(255,255,255,0.05); font-size: 0.9rem; vertical-align: middle; }
.health-table tr:hover td { background: rgba(255,255,255,0.015); }

.dot { display: inline-block; width: 12px; height: 12px; border-radius: 50%; vertical-align: middle; margin-right: 8px; transition: all .2s; }
.dot-pending { background: #4a5568; animation: dot-pulse 1.4s ease-in-out infinite; }
.dot-ok      { background: #3dd88e; box-shadow: 0 0 8px rgba(61,216,142,0.5); }
.dot-warn    { background: #fbbf24; box-shadow: 0 0 8px rgba(251,191,36,0.5); }
.dot-err     { background: #ff7a87; box-shadow: 0 0 8px rgba(255,122,135,0.5); }
@keyframes dot-pulse { 0%, 100% { opacity: 0.4; } 50% { opacity: 1; } }

.h-detail { color: var(--text-muted, #94a3b8); font-size: 0.83rem; font-family: 'JetBrains Mono', monospace; max-width: 380px; overflow-wrap: break-word; }
.h-latency { color: var(--text-muted, #94a3b8); font-size: 0.78rem; font-family: 'JetBrains Mono', monospace; white-space: nowrap; }
.h-version { color: #c4b5fd; font-size: 0.78rem; font-family: 'JetBrains Mono', monospace; white-space: nowrap; }

.empty-state { padding: 40px; text-align: center; color: var(--text-muted, #94a3b8); }
.empty-state a { color: #00d4ff; text-decoration: none; }
.empty-state a:hover { text-decoration: underline; }
</style>

<div class="health-wrap">
    <div class="health-controls">
        <h1>🩺 System Health</h1>
        <button class="health-rerun" id="health-rerun-btn" onclick="health_runAll()">↻ Re-run all</button>
    </div>

    <?php if (empty($rows)): ?>
        <div class="empty-state">
            No services configured yet. Visit <a href="settings.php">Settings</a> to enable AI providers, messaging channels, or services — then come back here to check their health.
        </div>
    <?php else: ?>
    <table class="health-table">
        <thead>
            <tr>
                <th style="width: 25%;">Target</th>
                <th style="width: 40%;">Detail</th>
                <th style="width: 12%;">Latency</th>
                <th style="width: 23%;">Version</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $i => $row): ?>
            <tr data-kind="<?= htmlspecialchars($row['kind']) ?>" data-id="<?= htmlspecialchars($row['id']) ?>">
                <td>
                    <span class="dot dot-pending" id="h-dot-<?= $i ?>"></span>
                    <strong><?= htmlspecialchars($row['label']) ?></strong>
                </td>
                <td class="h-detail" id="h-detail-<?= $i ?>">checking...
                    <?php if (!empty($row['detail_static'])): ?>
                        <div style="color: #475569; font-size: 0.78rem; margin-top: 2px;"><?= htmlspecialchars($row['detail_static']) ?></div>
                    <?php endif; ?>
                </td>
                <td class="h-latency" id="h-latency-<?= $i ?>">—</td>
                <td class="h-version" id="h-version-<?= $i ?>">—</td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<script>
const HEALTH_CSRF = <?= json_encode($h_csrf) ?>;
const HEALTH_ROWS = <?= json_encode(array_values($rows)) ?>;
let _healthRerunBlockedUntil = 0;

async function health_probeOne(idx, kind, id) {
    const dot = document.getElementById('h-dot-' + idx);
    const det = document.getElementById('h-detail-' + idx);
    const lat = document.getElementById('h-latency-' + idx);
    const ver = document.getElementById('h-version-' + idx);

    dot.className = 'dot dot-pending';
    det.innerHTML = 'checking...';
    lat.textContent = '—';
    ver.textContent = '—';

    try {
        const r = await fetch('api/probe.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf: HEALTH_CSRF, target_kind: kind, target_id: id }),
        });
        const j = await r.json();
        if (!j.ok || !j.validator_result) {
            dot.className = 'dot dot-err';
            det.textContent = j.error || 'probe failed';
            return;
        }
        const vr = j.validator_result;
        if (vr.ok) {
            dot.className = 'dot dot-ok';
            det.textContent = vr.detail || 'ok';
        } else if (vr.code === 'timeout') {
            dot.className = 'dot dot-warn';
            det.textContent = vr.detail || 'timeout';
        } else {
            dot.className = 'dot dot-err';
            det.textContent = vr.detail || vr.code;
        }
        lat.textContent = vr.latency_ms + 'ms';
        ver.textContent = vr.version || '—';
    } catch (err) {
        dot.className = 'dot dot-err';
        det.textContent = 'fetch failed: ' + err.message;
    }
}

function health_runAll() {
    const btn = document.getElementById('health-rerun-btn');
    const now = Date.now();
    if (now < _healthRerunBlockedUntil) return;
    _healthRerunBlockedUntil = now + 5000;
    btn.disabled = true;
    setTimeout(() => { btn.disabled = false; }, 5000);

    HEALTH_ROWS.forEach((row, i) => health_probeOne(i, row.kind, row.id));
}

document.addEventListener('DOMContentLoaded', health_runAll);
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
