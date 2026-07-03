<?php
/**
 * SECURITY & REPORTS — Kali's Shield Command Center
 * Network surveillance, security alerts, device tracking, port scans
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '🛡️ Security & Reports';
$tab = $_GET['tab'] ?? 'overview';

// === ALL DATA ===
$net = ['total' => 0, 'active' => 0, 'inactive' => 0, 'unauthorized' => 0, 'authorized' => 0, 'new_today' => 0, 'last_scan' => null, 'total_scans' => 0];
$devices = [];
$scans = [];
$alerts = [];
$ports = [];

if (file_exists(DB_NETWORK)) {
    $net['total']        = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices") ?? 0);
    $net['active']       = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE status='active'") ?? 0);
    $net['inactive']     = $net['total'] - $net['active'];
    $net['unauthorized'] = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE is_authorized=0") ?? 0);
    $net['authorized']   = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE is_authorized=1") ?? 0);
    $net['new_today']    = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_devices WHERE date(first_seen)=date('now')") ?? 0);
    $net['last_scan']    = dbScalar(DB_NETWORK, "SELECT MAX(scan_end) FROM kali_scans");
    $net['total_scans']  = (int)(dbScalar(DB_NETWORK, "SELECT COUNT(*) FROM kali_scans") ?? 0);

    $devices = dbRows(DB_NETWORK,
        "SELECT ip_address, mac_address, hostname, vendor, status, first_seen, last_seen, is_authorized, risk_level, open_ports,
                CASE WHEN date(first_seen) = date('now') THEN 1 ELSE 0 END as is_new
         FROM kali_devices ORDER BY status DESC, is_authorized ASC, ip_address");

    $scans = dbRows(DB_NETWORK,
        "SELECT scan_start, scan_end, devices_found, new_devices FROM kali_scans ORDER BY scan_start DESC LIMIT 30");

    $alerts = dbRows(DB_NETWORK,
        "SELECT alert_type, severity, ip_address, mac_address, description, created_at, acknowledged, action_taken
         FROM security_alerts ORDER BY created_at DESC LIMIT 50");

    $ports = dbRows(DB_NETWORK,
        "SELECT ps.port, ps.protocol, ps.service, ps.state, ps.scanned_at, d.ip_address
         FROM port_scans ps LEFT JOIN devices d ON ps.device_id = d.id
         ORDER BY ps.scanned_at DESC LIMIT 30");
}

$unack_alerts = count(array_filter($alerts, fn($a) => !$a['acknowledged']));

// Vendor breakdown
$vendors = [];
foreach ($devices as $d) {
    $v = $d['vendor'] ?: 'Unknown';
    $vendors[$v] = ($vendors[$v] ?? 0) + 1;
}
arsort($vendors);

require_once 'includes/header.php';
?>

<style>
/* Shield page styles */
.shield-tabs {
    display: flex; gap: 6px; margin-bottom: 16px; flex-wrap: wrap;
}
.shield-tab {
    padding: 7px 16px; border: 1px solid var(--border); background: var(--bg-card);
    color: var(--text-secondary); border-radius: 20px; cursor: pointer;
    font-size: 0.8rem; text-decoration: none; transition: all 0.15s ease;
    display: inline-flex; align-items: center; gap: 5px;
}
.shield-tab:hover { border-color: var(--border-accent); color: var(--accent); }
.shield-tab.active { background: var(--accent-dim); border-color: var(--border-accent); color: var(--accent); font-weight: 600; }
.shield-tab .tab-count {
    font-size: 0.68rem; padding: 1px 6px; border-radius: 8px;
    background: rgba(255,255,255,0.08); font-weight: 700;
}

.shield-stats {
    display: grid; grid-template-columns: repeat(6, 1fr); gap: 10px; margin-bottom: 16px;
}
.shield-stat-card {
    text-align: center; padding: 16px 8px;
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg); transition: border-color 0.15s;
}
.shield-stat-card:hover { border-color: rgba(255,255,255,0.1); }
.ssc-val { font-size: 1.5rem; font-weight: 700; }
.ssc-lbl { font-size: 0.65rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }

.shield-hero {
    text-align: center; padding: 20px;
    background: linear-gradient(135deg, var(--accent-dim), rgba(255,193,7,0.04));
    border-radius: var(--radius-lg); border: 1px solid rgba(255,255,255,0.06);
    margin-bottom: 16px;
}
.shield-hero-icon { font-size: 2.5rem; margin-bottom: 6px; }
.shield-hero-title { font-size: 1.3rem; font-weight: 700; color: var(--accent); }
.shield-hero-sub { font-size: 0.82rem; color: var(--text-muted); margin-top: 4px; }
.shield-hero-badges { display: flex; justify-content: center; gap: 8px; margin-top: 10px; flex-wrap: wrap; }
.shield-badge {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 4px 12px; border-radius: 16px; font-size: 0.72rem; font-weight: 600;
}
.sb-green { background: var(--green-dim); color: var(--accent); border: 1px solid var(--accent-glow); }
.sb-red { background: rgba(255,68,68,0.1); color: var(--red); border: 1px solid rgba(255,68,68,0.2); }
.sb-gold { background: rgba(255,193,7,0.1); color: var(--gold); border: 1px solid rgba(255,193,7,0.2); }
.sb-blue { background: rgba(0,212,255,0.1); color: var(--blue); border: 1px solid rgba(0,212,255,0.2); }

/* Device cards */
.device-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 10px; }
.device-card {
    padding: 14px; background: rgba(255,255,255,0.015);
    border: 1px solid rgba(255,255,255,0.06); border-radius: var(--radius-sm);
    border-left: 3px solid transparent; transition: all 0.15s;
}
.device-card:hover { background: rgba(255,255,255,0.03); border-color: rgba(255,255,255,0.1); }
.device-card.authorized { border-left-color: var(--accent); }
.device-card.unauthorized { border-left-color: var(--red); }
.device-card.new-device { border-left-color: var(--gold); background: rgba(255,193,7,0.03); }
.device-ip { font-family: var(--mono); font-weight: 700; font-size: 0.9rem; color: var(--text-primary); }
.device-mac { font-family: var(--mono); font-size: 0.7rem; color: var(--text-muted); }
.device-vendor { font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px; }
.device-meta { display: flex; gap: 8px; margin-top: 6px; flex-wrap: wrap; align-items: center; }
.device-tag {
    font-size: 0.65rem; padding: 2px 8px; border-radius: 8px; font-weight: 600;
}
.dt-active { background: var(--green-dim); color: var(--accent); }
.dt-inactive { background: rgba(255,255,255,0.06); color: var(--text-muted); }
.dt-auth { background: var(--green-dim); color: var(--accent); }
.dt-unauth { background: rgba(255,68,68,0.1); color: var(--red); }
.dt-new { background: rgba(255,193,7,0.15); color: var(--gold); }
.device-time { font-size: 0.68rem; color: var(--text-muted); font-family: var(--mono); }

/* Alert items */
.alert-item {
    display: flex; align-items: flex-start; gap: 10px;
    padding: 12px 14px; margin: 4px 0;
    background: rgba(255,255,255,0.015); border-radius: var(--radius-sm);
    border-left: 3px solid transparent;
}
.alert-item.sev-critical { border-left-color: var(--red); background: rgba(255,68,68,0.03); }
.alert-item.sev-warning { border-left-color: var(--gold); background: rgba(255,193,7,0.02); }
.alert-item.sev-info { border-left-color: var(--blue); }
.alert-icon { font-size: 1rem; flex-shrink: 0; }
.alert-body { flex: 1; min-width: 0; }
.alert-header { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.alert-sev {
    font-size: 0.65rem; padding: 2px 8px; border-radius: 8px; font-weight: 700; text-transform: uppercase;
}
.as-critical { background: rgba(255,68,68,0.15); color: var(--red); }
.as-warning { background: rgba(255,193,7,0.15); color: var(--gold); }
.as-info { background: rgba(0,212,255,0.1); color: var(--blue); }
.alert-desc { font-size: 0.82rem; color: var(--text-secondary); margin-top: 4px; }
.alert-meta { font-size: 0.7rem; color: var(--text-muted); margin-top: 4px; }
.alert-ack { font-size: 0.65rem; padding: 2px 8px; border-radius: 8px; background: var(--green-dim); color: var(--accent); }

/* Vendor chips */
.vendor-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 16px; }
.vendor-chip {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 12px; border-radius: 14px; font-size: 0.75rem;
    background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.06);
}
.vendor-chip-count { font-weight: 700; color: var(--accent); }

/* Scan history */
.scan-row {
    display: flex; align-items: center; gap: 12px;
    padding: 8px 12px; margin: 3px 0;
    background: rgba(255,255,255,0.015); border-radius: var(--radius-sm);
    font-size: 0.8rem;
}
.scan-time { font-family: var(--mono); font-size: 0.72rem; color: var(--text-muted); min-width: 110px; }
.scan-found { color: var(--text-secondary); }
.scan-new { color: var(--gold); font-weight: 600; }

.section-card {
    background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.06);
    border-radius: var(--radius-lg); padding: 18px; margin-bottom: 16px;
}
.section-card h3 {
    font-size: 0.82rem; color: var(--text-muted); text-transform: uppercase;
    letter-spacing: 1px; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;
}
.scrollable { max-height: 400px; overflow-y: auto; padding-right: 4px; }
.scrollable::-webkit-scrollbar { width: 4px; }
.scrollable::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.1); border-radius: 2px; }

@media (max-width: 800px) {
    .shield-stats { grid-template-columns: repeat(3, 1fr); }
    .device-grid { grid-template-columns: 1fr; }
}
</style>

<!-- SHIELD HERO -->
<div class="shield-hero">
    <div class="shield-hero-icon">🛡️</div>
    <div class="shield-hero-title">THE SHIELD</div>
    <div class="shield-hero-sub">Network Guardian · 192.168.0.0/24 · <?php echo $net['total_scans']; ?> scans completed</div>
    <div class="shield-hero-badges">
        <?php if ($net['unauthorized'] === 0): ?>
            <span class="shield-badge sb-green">✓ All Devices Accounted For</span>
        <?php else: ?>
            <span class="shield-badge sb-red">⚠ <?php echo $net['unauthorized']; ?> Unauthorized</span>
        <?php endif; ?>
        <?php if ($net['new_today'] > 0): ?>
            <span class="shield-badge sb-gold">🆕 <?php echo $net['new_today']; ?> New Today</span>
        <?php endif; ?>
        <?php if ($unack_alerts > 0): ?>
            <span class="shield-badge sb-red">🔔 <?php echo $unack_alerts; ?> Unacknowledged Alerts</span>
        <?php else: ?>
            <span class="shield-badge sb-green">✓ No Pending Alerts</span>
        <?php endif; ?>
        <span class="shield-badge sb-blue">📡 <?php echo $net['last_scan'] ? date('M d H:i', strtotime($net['last_scan'])) : 'No scans'; ?></span>
    </div>
</div>

<!-- STATS -->
<div class="shield-stats">
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: var(--accent);"><?php echo $net['total']; ?></div>
        <div class="ssc-lbl">Total Devices</div>
    </div>
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: var(--blue);"><?php echo $net['active']; ?></div>
        <div class="ssc-lbl">Active</div>
    </div>
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: var(--text-muted);"><?php echo $net['inactive']; ?></div>
        <div class="ssc-lbl">Inactive</div>
    </div>
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: var(--accent);"><?php echo $net['authorized']; ?></div>
        <div class="ssc-lbl">Authorized</div>
    </div>
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: <?php echo $net['unauthorized'] > 0 ? 'var(--red)' : 'var(--accent)'; ?>;"><?php echo $net['unauthorized']; ?></div>
        <div class="ssc-lbl">Unauthorized</div>
    </div>
    <div class="shield-stat-card">
        <div class="ssc-val" style="color: var(--gold);"><?php echo $net['total_scans']; ?></div>
        <div class="ssc-lbl">Total Scans</div>
    </div>
</div>

<!-- TABS -->
<div class="shield-tabs">
    <a href="reports.php?tab=overview" class="shield-tab <?php echo $tab === 'overview' ? 'active' : ''; ?>">📊 Overview</a>
    <a href="reports.php?tab=devices" class="shield-tab <?php echo $tab === 'devices' ? 'active' : ''; ?>">🖥️ Devices <span class="tab-count"><?php echo $net['total']; ?></span></a>
    <a href="reports.php?tab=alerts" class="shield-tab <?php echo $tab === 'alerts' ? 'active' : ''; ?>">🔔 Alerts <span class="tab-count"><?php echo count($alerts); ?></span></a>
    <a href="reports.php?tab=scans" class="shield-tab <?php echo $tab === 'scans' ? 'active' : ''; ?>">📡 Scan History <span class="tab-count"><?php echo $net['total_scans']; ?></span></a>
</div>

<?php if ($tab === 'overview'): ?>

<!-- VENDOR BREAKDOWN -->
<?php if (!empty($vendors)): ?>
<div class="section-card">
    <h3>🏭 Vendor Breakdown</h3>
    <div class="vendor-bar">
        <?php foreach (array_slice($vendors, 0, 12, true) as $v => $cnt): ?>
        <span class="vendor-chip">
            <span style="color: var(--text-secondary);"><?php echo htmlspecialchars($v); ?></span>
            <span class="vendor-chip-count"><?php echo $cnt; ?></span>
        </span>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
    <!-- RECENT ALERTS -->
    <div class="section-card">
        <h3>🔔 Recent Alerts <a href="reports.php?tab=alerts" style="margin-left: auto; font-size: 0.72rem; color: var(--blue); text-decoration: none;">All →</a></h3>
        <div class="scrollable" style="max-height: 300px;">
        <?php if (empty($alerts)): ?>
            <div style="text-align: center; padding: 30px; color: var(--text-muted); font-size: 0.82rem;">No security alerts</div>
        <?php else: ?>
            <?php foreach (array_slice($alerts, 0, 8) as $a):
                $sev = $a['severity'] ?? 'info';
                $icon = match($sev) { 'critical' => '🔴', 'warning' => '🟡', default => '🔵' };
            ?>
            <div class="alert-item sev-<?php echo $sev; ?>">
                <span class="alert-icon"><?php echo $icon; ?></span>
                <div class="alert-body">
                    <div class="alert-header">
                        <span class="alert-sev as-<?php echo $sev; ?>"><?php echo strtoupper($sev); ?></span>
                        <?php if ($a['ip_address']): ?>
                            <span class="font-mono" style="font-size: 0.78rem; color: var(--text-primary);"><?php echo htmlspecialchars($a['ip_address']); ?></span>
                        <?php endif; ?>
                        <?php if ($a['acknowledged']): ?>
                            <span class="alert-ack">ACK</span>
                        <?php endif; ?>
                    </div>
                    <div class="alert-desc"><?php echo htmlspecialchars($a['description']); ?></div>
                    <div class="alert-meta"><?php echo date('M d, H:i', strtotime($a['created_at'])); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
        </div>
    </div>

    <!-- RECENT SCANS -->
    <div class="section-card">
        <h3>📡 Recent Scans <a href="reports.php?tab=scans" style="margin-left: auto; font-size: 0.72rem; color: var(--blue); text-decoration: none;">All →</a></h3>
        <div class="scrollable" style="max-height: 300px;">
        <?php if (empty($scans)): ?>
            <div style="text-align: center; padding: 30px; color: var(--text-muted); font-size: 0.82rem;">No scans yet</div>
        <?php else: ?>
            <?php foreach (array_slice($scans, 0, 10) as $s): ?>
            <div class="scan-row">
                <span class="scan-time"><?php echo date('M d H:i', strtotime($s['scan_start'])); ?></span>
                <span class="scan-found"><?php echo (int)$s['devices_found']; ?> devices</span>
                <?php if ((int)($s['new_devices'] ?? 0) > 0): ?>
                    <span class="scan-new">+<?php echo (int)$s['new_devices']; ?> new</span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
        </div>
    </div>
</div>

<!-- UNAUTHORIZED DEVICES (if any) -->
<?php
$unauth_devices = array_filter($devices, fn($d) => !$d['is_authorized']);
if (!empty($unauth_devices)):
?>
<div class="section-card" style="border-color: rgba(255,68,68,0.2);">
    <h3 style="color: var(--red);">⚠️ Unauthorized Devices (<?php echo count($unauth_devices); ?>)</h3>
    <div class="device-grid">
        <?php foreach (array_slice($unauth_devices, 0, 12) as $d): ?>
        <div class="device-card unauthorized">
            <div style="display: flex; justify-content: space-between; align-items: center;">
                <span class="device-ip"><?php echo htmlspecialchars($d['ip_address']); ?></span>
                <span class="device-tag dt-unauth">UNAUTHORIZED</span>
            </div>
            <div class="device-mac"><?php echo htmlspecialchars($d['mac_address'] ?: '—'); ?></div>
            <div class="device-vendor"><?php echo htmlspecialchars($d['vendor'] ?: 'Unknown vendor'); ?></div>
            <div class="device-meta">
                <span class="device-tag <?php echo $d['status'] === 'active' ? 'dt-active' : 'dt-inactive'; ?>"><?php echo strtoupper($d['status']); ?></span>
                <span class="device-time">First: <?php echo date('M d', strtotime($d['first_seen'])); ?></span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'devices'): ?>

<!-- ALL DEVICES -->
<div class="section-card">
    <h3>🖥️ All Network Devices</h3>
    <div class="device-grid scrollable" style="max-height: 70vh;">
        <?php if (empty($devices)): ?>
            <div style="text-align: center; padding: 40px; color: var(--text-muted); grid-column: 1/-1;">No devices discovered yet</div>
        <?php else: ?>
            <?php foreach ($devices as $d):
                $auth_class = $d['is_authorized'] ? 'authorized' : 'unauthorized';
                if ($d['is_new']) $auth_class = 'new-device';
            ?>
            <div class="device-card <?php echo $auth_class; ?>">
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <span class="device-ip"><?php echo htmlspecialchars($d['ip_address']); ?></span>
                    <div style="display: flex; gap: 4px;">
                        <?php if ($d['is_new']): ?><span class="device-tag dt-new">NEW</span><?php endif; ?>
                        <span class="device-tag <?php echo $d['is_authorized'] ? 'dt-auth' : 'dt-unauth'; ?>">
                            <?php echo $d['is_authorized'] ? '✓ AUTH' : '⚠ UNAUTH'; ?>
                        </span>
                    </div>
                </div>
                <div class="device-mac"><?php echo htmlspecialchars($d['mac_address'] ?: '—'); ?></div>
                <div class="device-vendor"><?php echo htmlspecialchars($d['vendor'] ?: 'Unknown vendor'); ?></div>
                <?php if ($d['hostname']): ?>
                    <div style="font-size: 0.75rem; color: var(--blue);"><?php echo htmlspecialchars($d['hostname']); ?></div>
                <?php endif; ?>
                <div class="device-meta">
                    <span class="device-tag <?php echo $d['status'] === 'active' ? 'dt-active' : 'dt-inactive'; ?>"><?php echo strtoupper($d['status']); ?></span>
                    <span class="device-time">First: <?php echo date('M d H:i', strtotime($d['first_seen'])); ?></span>
                    <span class="device-time">Last: <?php echo date('M d H:i', strtotime($d['last_seen'])); ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'alerts'): ?>

<!-- ALL ALERTS -->
<div class="section-card">
    <h3>🔔 Security Alerts</h3>
    <div class="scrollable" style="max-height: 70vh;">
    <?php if (empty($alerts)): ?>
        <div style="text-align: center; padding: 40px; color: var(--text-muted);">No security alerts recorded</div>
    <?php else: ?>
        <?php foreach ($alerts as $a):
            $sev = $a['severity'] ?? 'info';
            $icon = match($sev) { 'critical' => '🔴', 'warning' => '🟡', default => '🔵' };
        ?>
        <div class="alert-item sev-<?php echo $sev; ?>">
            <span class="alert-icon"><?php echo $icon; ?></span>
            <div class="alert-body">
                <div class="alert-header">
                    <span class="alert-sev as-<?php echo $sev; ?>"><?php echo strtoupper($sev); ?></span>
                    <span style="font-size: 0.78rem; color: var(--text-secondary);"><?php echo htmlspecialchars($a['alert_type']); ?></span>
                    <?php if ($a['ip_address']): ?>
                        <span class="font-mono" style="font-size: 0.78rem; color: var(--text-primary);"><?php echo htmlspecialchars($a['ip_address']); ?></span>
                    <?php endif; ?>
                    <?php if ($a['acknowledged']): ?>
                        <span class="alert-ack">ACK</span>
                    <?php endif; ?>
                </div>
                <div class="alert-desc"><?php echo htmlspecialchars($a['description']); ?></div>
                <div class="alert-meta">
                    <?php echo date('M d, Y H:i:s', strtotime($a['created_at'])); ?>
                    <?php if ($a['action_taken']): ?>
                        · Action: <?php echo htmlspecialchars($a['action_taken']); ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
</div>

<?php elseif ($tab === 'scans'): ?>

<!-- SCAN HISTORY -->
<div class="section-card">
    <h3>📡 Scan History</h3>
    <div class="scrollable" style="max-height: 70vh;">
    <?php if (empty($scans)): ?>
        <div style="text-align: center; padding: 40px; color: var(--text-muted);">No scans recorded</div>
    <?php else: ?>
        <?php foreach ($scans as $s):
            $duration = '';
            if ($s['scan_start'] && $s['scan_end']) {
                $d = strtotime($s['scan_end']) - strtotime($s['scan_start']);
                $duration = $d > 60 ? floor($d/60) . 'm ' . ($d%60) . 's' : $d . 's';
            }
        ?>
        <div class="scan-row">
            <span class="scan-time"><?php echo date('M d H:i', strtotime($s['scan_start'])); ?></span>
            <span class="scan-found"><?php echo (int)$s['devices_found']; ?> devices found</span>
            <?php if ((int)($s['new_devices'] ?? 0) > 0): ?>
                <span class="scan-new">+<?php echo (int)$s['new_devices']; ?> new</span>
            <?php endif; ?>
            <?php if ($duration): ?>
                <span style="font-size: 0.72rem; color: var(--text-muted); margin-left: auto;"><?php echo $duration; ?></span>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
</div>

<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
