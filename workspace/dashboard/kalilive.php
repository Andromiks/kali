<?php
require_once 'config.php';
requireLogin();

$page_title = '📡 Kali LIVE';

require_once 'includes/header.php';
?>

<div class="grid" style="margin-bottom: 16px;">
    <div class="card">
        <h2>System</h2>
        <div class="sys-status-row">
            <span class="sys-status-label">Status</span>
            <span id="sysStatus" class="sys-status-value text-muted">Loading...</span>
        </div>
        <div class="sys-status-row">
            <span class="sys-status-label">Memory</span>
            <span id="sysMem" class="sys-status-value">-</span>
        </div>
        <div class="sys-status-row">
            <span class="sys-status-label">CPU</span>
            <span id="sysCpu" class="sys-status-value">-</span>
        </div>
        <div class="sys-status-row">
            <span class="sys-status-label">Model</span>
            <span id="sysModel" class="sys-status-value font-mono text-blue text-sm">-</span>
        </div>
    </div>

    <div class="card">
        <h2>Actions Today</h2>
        <div id="todayActions" style="font-size: 2.5rem; font-weight: 700; color: var(--accent);">-</div>
    </div>

    <div class="card">
        <h2>Active Agents</h2>
        <div id="activeAgents"><p class="text-muted text-sm">No agents running</p></div>
    </div>

    <div class="card">
        <h2>Thoughts</h2>
        <div id="thoughts"><p class="text-muted text-sm">Loading...</p></div>
    </div>
</div>

<div class="card">
    <h2>Live Activity Stream</h2>
    <div id="activityStream" style="background: var(--bg-primary); border-radius: var(--radius); padding: 12px; max-height: 350px; overflow-y: auto; font-family: var(--mono); font-size: 0.82rem;">
        <div style="padding: 6px 0; border-bottom: 1px solid var(--border); color: var(--text-muted);">
            <span style="color: var(--text-muted);">--:--</span>
            <span style="color: var(--accent); margin: 0 8px;">[+]</span>
            Kali Live connected — waiting for activity...
        </div>
    </div>
</div>

<script>
const icons = { tool:'[T]', exec:'[E]', file:'[F]', read:'[R]', write:'[W]', think:'[*]', complete:'[OK]', error:'[X]', chat:'[C]', default:'[*]' };
let prevActions = 0;

function addActivity(time, type, details) {
    const s = document.getElementById('activityStream');
    const d = document.createElement('div');
    d.style.cssText = 'padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.04);display:flex;align-items:center;gap:8px;';
    d.innerHTML = `<span style="color:var(--text-muted);min-width:50px;">${time}</span><span style="color:var(--accent);">${icons[type]||icons.default}</span><span style="color:var(--text-secondary);flex:1;">${details}</span>`;
    s.insertBefore(d, s.firstChild);
    while (s.children.length > 30) s.removeChild(s.lastChild);
}

let pollTimer = null;

async function updateStats() {
    try {
        const r = await fetch('api/live_stats.php?t=' + Date.now());
        const d = await r.json();

        document.getElementById('sysMem').textContent = (d.memory || '-') + ' MB';
        document.getElementById('sysCpu').textContent = (d.cpu || '-') + '%';
        document.getElementById('sysModel').textContent = d.model || '-';
        document.getElementById('todayActions').textContent = d.actions_today || '-';
        document.getElementById('sysStatus').innerHTML = '<span style="color:var(--accent);font-weight:600;">ACTIVE</span>';

        const agents = document.getElementById('activeAgents');
        agents.innerHTML = d.agents && d.agents.length > 0
            ? d.agents.map(a => `<div style="background:var(--bg-secondary);padding:10px;margin:6px 0;border-radius:var(--radius-sm);border-left:3px solid var(--blue);"><strong>${a.name}</strong><div class="text-xs text-muted">${a.status}</div></div>`).join('')
            : '<p class="text-muted text-sm">No agents running</p>';

        const thoughts = document.getElementById('thoughts');
        thoughts.innerHTML = d.thoughts && d.thoughts.length > 0
            ? d.thoughts.map(t => `<div style="background:var(--bg-secondary);padding:10px;margin:6px 0;border-radius:var(--radius-sm);border-left:3px solid var(--accent);">${t}</div>`).join('')
            : '<p class="text-muted text-sm">No recent thoughts</p>';

        if (d.actions_today > prevActions && prevActions > 0) {
            addActivity(new Date().toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}), 'tool', 'New action recorded');
        }
        prevActions = d.actions_today || 0;
    } catch(e) {
        document.getElementById('sysStatus').innerHTML = '<span style="color:var(--red);">DISCONNECTED</span>';
    }
}

function startPoll() { if (!pollTimer) pollTimer = setInterval(updateStats, 3000); }
function stopPoll() { if (pollTimer) { clearInterval(pollTimer); pollTimer = null; } }

document.addEventListener('visibilitychange', () => document.hidden ? stopPoll() : startPoll());
updateStats();
startPoll();
addActivity(new Date().toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}), 'complete', 'Kali Live initialized');
</script>

<?php require_once 'includes/footer.php'; ?>
