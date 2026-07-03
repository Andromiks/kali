<?php
header('Content-Type: application/json');
header('Cache-Control: no-cache');

// Memory
$meminfo = file_get_contents('/proc/meminfo');
preg_match('/MemTotal:\s+(\d+)/', $meminfo, $mt);
preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $ma);
preg_match('/SwapTotal:\s+(\d+)/', $meminfo, $st);
preg_match('/SwapFree:\s+(\d+)/', $meminfo, $sf);

$mem_total = round($mt[1] / 1024 / 1024, 1);
$mem_available = round($ma[1] / 1024 / 1024, 1);
$mem_used = round($mem_total - $mem_available, 1);
$mem_percent = $mem_total > 0 ? round(($mem_used / $mem_total) * 100, 1) : 0;

$swap_total = round($st[1] / 1024 / 1024, 1);
$swap_free = round($sf[1] / 1024 / 1024, 1);
$swap_used = round($swap_total - $swap_free, 1);
$swap_percent = $swap_total > 0 ? round(($swap_used / $swap_total) * 100, 1) : 0;

// Disk - parse df output line by line for reliability
$df_lines = explode("\n", trim(shell_exec('df -h / 2>/dev/null')));
$dm = [];
if (count($df_lines) >= 2) { $dm = preg_split('/\s+/', trim($df_lines[1])); }
$disk_total = $dm[1] ?? 'N/A';
$disk_used = $dm[2] ?? 'N/A';
$disk_avail = $dm[3] ?? 'N/A';
$disk_percent = $dm[4] ?? 'N/A';

// Also check /home partition
$dfh_lines = explode("\n", trim(shell_exec('df -h /home 2>/dev/null')));
$dh = [];
if (count($dfh_lines) >= 2) { $dh = preg_split('/\s+/', trim($dfh_lines[1])); }
$home_total = $dh[1] ?? $disk_total;
$home_used = $dh[2] ?? $disk_used;
$home_avail = $dh[3] ?? $disk_avail;
$home_percent = $dh[4] ?? $disk_percent;

// CPU
$load = sys_getloadavg();
$cpu_count = shell_exec('nproc 2>/dev/null') ?: 1;
$cpu_count = trim($cpu_count);
$load_percent = $cpu_count > 0 ? round(($load[0] / $cpu_count) * 100, 1) : 0;

// CPU usage per-core from /proc/stat
$stat1 = file_get_contents('/proc/stat');
usleep(200000); // 200ms sample
$stat2 = file_get_contents('/proc/stat');

function parseCpuLine($line) {
    $parts = preg_split('/\s+/', trim($line));
    $total = 0;
    for ($i = 1; $i <= 8; $i++) $total += isset($parts[$i]) ? $parts[$i] : 0;
    $idle = isset($parts[4]) ? $parts[4] : 0;
    return ['total' => $total, 'idle' => $idle];
}

$cpu_cores = [];
preg_match_all('/cpu(\d+)\s+(.+)/', $stat1, $matches1);
preg_match_all('/cpu(\d+)\s+(.+)/', $stat2, $matches2);

for ($i = 0; $i < count($matches1[1]); $i++) {
    $core_num = $matches1[1][$i];
    $p1 = parseCpuLine("cpu" . $matches1[1][$i] . " " . $matches1[2][$i]);
    $key = array_search($core_num, $matches2[1]);
    if ($key !== false) {
        $p2 = parseCpuLine("cpu" . $matches2[1][$key] . " " . $matches2[2][$key]);
        $dtotal = $p2['total'] - $p1['total'];
        $didle = $p2['idle'] - $p1['idle'];
        $usage = $dtotal > 0 ? round((1 - $didle / $dtotal) * 100, 1) : 0;
        $cpu_cores[] = ['core' => (int)$core_num, 'usage' => $usage];
    }
}

// Top processes
$ps = shell_exec('ps aux --sort=-%cpu 2>/dev/null | head -8');
$processes = [];
$lines = explode("\n", trim($ps));
for ($i = 1; $i < count($lines); $i++) {
    $parts = preg_split('/\s+/', trim($lines[$i]), 11);
    if (count($parts) >= 11) {
        $processes[] = [
            'user' => $parts[0],
            'pid' => $parts[1],
            'cpu' => $parts[2],
            'mem' => $parts[3],
            'command' => $parts[10] ?? $parts[9] ?? ''
        ];
    }
}

// Network
$net_dev = file_get_contents('/proc/net/dev');
preg_match_all('/\s*(\w+):\s*(\d+)\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+(\d+)/', $net_dev, $nm);
$net_ifaces = [];
for ($i = 0; $i < count($nm[1]); $i++) {
    $iface = $nm[1][$i];
    if ($iface === 'lo') continue;
    $net_ifaces[$iface] = [
        'rx_bytes' => (int)$nm[2][$i],
        'tx_bytes' => (int)$nm[3][$i]
    ];
}

// Uptime
$uptime_s = (int)shell_exec('cat /proc/uptime | cut -d. -f1');
$days = floor($uptime_s / 86400);
$hours = floor(($uptime_s % 86400) / 3600);
$mins = floor(($uptime_s % 3600) / 60);

// Temperature
$temp = shell_exec('cat /sys/class/thermal/thermal_zone0/temp 2>/dev/null');
$temp_c = $temp ? round(intval(trim($temp)) / 1000, 1) : null;

echo json_encode([
    'memory' => [
        'total_gb' => $mem_total,
        'used_gb' => $mem_used,
        'available_gb' => $mem_available,
        'percent' => $mem_percent,
        'swap_total_gb' => $swap_total,
        'swap_used_gb' => $swap_used,
        'swap_percent' => $swap_percent
    ],
    'disk' => [
        'total' => $disk_total,
        'used' => $disk_used,
        'available' => $disk_avail,
        'percent' => $disk_percent,
        'home_total' => $home_total,
        'home_used' => $home_used,
        'home_available' => $home_avail,
        'home_percent' => $home_percent
    ],
    'cpu' => [
        'load_1m' => round($load[0], 2),
        'load_5m' => round($load[1], 2),
        'load_15m' => round($load[2], 2),
        'cores' => (int)$cpu_count,
        'percent' => $load_percent,
        'per_core' => $cpu_cores,
        'top_processes' => $processes
    ],
    'network' => $net_ifaces,
    'uptime' => [
        'days' => $days,
        'hours' => $hours,
        'minutes' => $mins
    ],
    'temperature' => $temp_c,
    'timestamp' => date('Y-m-d H:i:s')
]);
