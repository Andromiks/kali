<?php
/**
 * browser_vnc.php — Start/stop x11vnc + noVNC for browser widget "Take Over" mode
 * Gives Master live desktop control when Kali needs help (e.g. CAPTCHA)
 */
require_once 'config.php';
requireLogin();
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

$action   = $_GET['action'] ?? ($_POST['action'] ?? 'status');
$VNC_PORT  = 5900;
$NOVNC_PORT = 6080;
$DISPLAY   = ':0';
$NOVNC_DIR = '/usr/share/novnc';
$PID_DIR   = '/tmp/kali_browser';
$VNC_PID   = $PID_DIR . '/x11vnc.pid';
$NOVNC_PID = $PID_DIR . '/novnc.pid';

@mkdir($PID_DIR, 0755, true);

function isRunning($pidFile) {
    if (!file_exists($pidFile)) return false;
    $pid = (int)trim(file_get_contents($pidFile));
    if ($pid <= 0) return false;
    return file_exists("/proc/$pid");
}

function killPid($pidFile) {
    if (!file_exists($pidFile)) return;
    $pid = (int)trim(file_get_contents($pidFile));
    if ($pid > 0) @shell_exec("kill $pid 2>/dev/null");
    @unlink($pidFile);
}

// ── STATUS ────────────────────────────────────────────────────────────────────
if ($action === 'status') {
    $vncRunning   = isRunning($VNC_PID);
    $novncRunning = isRunning($NOVNC_PID);
    echo json_encode([
        'success'       => true,
        'vnc_running'   => $vncRunning,
        'novnc_running' => $novncRunning,
        'ready'         => $vncRunning && $novncRunning,
        'novnc_url'     => "https://{$_SERVER['HTTP_HOST']}/novnc/?host={$_SERVER['SERVER_NAME']}&port={$NOVNC_PORT}&autoconnect=1&resize=scale&show_dot=1",
        'novnc_port'    => $NOVNC_PORT,
        'vnc_port'      => $VNC_PORT,
    ]);
    exit;
}

// ── INSTALL ───────────────────────────────────────────────────────────────────
if ($action === 'install') {
    $out = shell_exec('sudo apt-get install -y x11vnc novnc 2>&1') ?? '';
    $x11ok   = (bool)shell_exec('which x11vnc 2>/dev/null');
    $novncok = file_exists($NOVNC_DIR . '/vnc.html') || (bool)shell_exec('which novnc 2>/dev/null');
    echo json_encode([
        'success'      => $x11ok,
        'x11vnc'       => $x11ok,
        'novnc'        => $novncok,
        'novnc_dir'    => $NOVNC_DIR,
        'output'       => substr($out, 0, 1000),
    ]);
    exit;
}

// ── START ─────────────────────────────────────────────────────────────────────
if ($action === 'start') {
    // Check tools installed
    $x11vnc = trim(shell_exec('which x11vnc 2>/dev/null') ?? '');
    if (!$x11vnc) {
        echo json_encode(['success' => false, 'error' => 'x11vnc not installed. Call action=install first.']);
        exit;
    }

    // Find noVNC
    $novncBin = trim(shell_exec('which novnc 2>/dev/null') ?? '');
    $novncLaunch = '';
    if ($novncBin) {
        $novncLaunch = $novncBin;
    } elseif (file_exists('/usr/share/novnc/utils/novnc_proxy')) {
        $novncLaunch = '/usr/share/novnc/utils/novnc_proxy';
    } elseif (file_exists('/usr/share/novnc/utils/launch.sh')) {
        $novncLaunch = '/usr/share/novnc/utils/launch.sh';
    }
    if (!$novncLaunch) {
        echo json_encode(['success' => false, 'error' => 'noVNC not found. Call action=install first.']);
        exit;
    }

    // Kill any existing instances
    killPid($VNC_PID);
    killPid($NOVNC_PID);
    shell_exec("pkill -f 'x11vnc.*:{$VNC_PORT}' 2>/dev/null");
    shell_exec("pkill -f 'novnc.*{$NOVNC_PORT}' 2>/dev/null");
    sleep(1);

    // Start x11vnc — no password, localhost only, view+control
    $vncCmd = "DISPLAY={$DISPLAY} {$x11vnc} -display {$DISPLAY} -rfbport {$VNC_PORT} -localhost -nopw -forever -shared -bg -o /tmp/kali_browser/x11vnc.log -rfbauth /dev/null 2>/dev/null";
    shell_exec($vncCmd);
    sleep(1);

    // Get x11vnc PID
    $vncPid = trim(shell_exec("pgrep -f 'x11vnc.*:{$VNC_PORT}' 2>/dev/null") ?? '');
    if (!$vncPid) {
        // Try without -rfbauth flag
        $vncCmd2 = "DISPLAY={$DISPLAY} {$x11vnc} -display {$DISPLAY} -rfbport {$VNC_PORT} -localhost -nopw -forever -shared -bg -o /tmp/kali_browser/x11vnc.log 2>/dev/null";
        shell_exec($vncCmd2);
        sleep(1);
        $vncPid = trim(shell_exec("pgrep -f 'x11vnc' 2>/dev/null") ?? '');
    }
    if ($vncPid) file_put_contents($VNC_PID, $vncPid);

    // Start noVNC proxy
    $novncCmd = "{$novncLaunch} --listen {$NOVNC_PORT} --vnc localhost:{$VNC_PORT} > /tmp/kali_browser/novnc.log 2>&1 &";
    shell_exec($novncCmd);
    sleep(2);

    $novncPid = trim(shell_exec("pgrep -f 'novnc.*{$NOVNC_PORT}' 2>/dev/null") ?? '');
    if (!$novncPid) $novncPid = trim(shell_exec("pgrep -f 'websockify.*{$NOVNC_PORT}' 2>/dev/null") ?? '');
    if ($novncPid) file_put_contents($NOVNC_PID, $novncPid);

    $vncOk   = isRunning($VNC_PID) || (bool)$vncPid;
    $novncOk = isRunning($NOVNC_PID) || (bool)$novncPid;

    // Build the noVNC URL — use server hostname so it works from your browser
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8443';
    $hostname = explode(':', $host)[0]; // strip port
    $novncUrl = "http://{$hostname}:{$NOVNC_PORT}/vnc.html?host={$hostname}&port={$NOVNC_PORT}&autoconnect=1&resize=scale";

    echo json_encode([
        'success'     => $vncOk,
        'vnc_ok'      => $vncOk,
        'novnc_ok'    => $novncOk,
        'vnc_pid'     => $vncPid,
        'novnc_pid'   => $novncPid,
        'novnc_url'   => $novncUrl,
        'novnc_port'  => $NOVNC_PORT,
        'error'       => !$vncOk ? 'x11vnc failed to start — check /tmp/kali_browser/x11vnc.log' : null,
    ]);
    exit;
}

// ── STOP ──────────────────────────────────────────────────────────────────────
if ($action === 'stop') {
    killPid($VNC_PID);
    killPid($NOVNC_PID);
    shell_exec("pkill -f 'x11vnc' 2>/dev/null");
    shell_exec("pkill -f 'novnc_proxy\|novnc\|websockify.*{$NOVNC_PORT}' 2>/dev/null");
    echo json_encode(['success' => true, 'message' => 'VNC stopped. Kali has control back.']);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action: ' . $action]);
