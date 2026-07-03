<?php
/**
 * setup.php — First-run setup wizard (5 steps).
 *
 * Wave 4 of github-publishable-onboarding.
 *
 * Steps:
 *   1. Admin Account       — uses existing createUser()
 *   2. AI Provider         — pick one + configure + non-blocking probe
 *   3. Messaging Channel   — pick one + configure + non-blocking probe
 *   4. Optional Services   — opt-in checkboxes for SearXNG, embeddings, etc.
 *   5. Review & Finish     — summary, mark setup.completed=true, redirect to login
 *
 * Resume logic: if auth.db has at least one user but setup.completed != true,
 * the wizard resumes at $cfg['setup']['last_step']. The user can revisit any
 * step <= last_step. Forward leaps are blocked.
 *
 * Probes: each step submits, the action endpoint persists, then the probe
 * runs in parallel via JS so wizard navigation is never blocked by network I/O.
 *
 * @author Andromiks (https://github.com/Andromiks)
 * @project Kali — https://github.com/Andromiks/kali
 */

require_once 'config.php';
require_once __DIR__ . '/includes/settings_manager.php';
require_once __DIR__ . '/includes/csrf.php';

// ────────────────────────────────────────────────────────────────────────
// State derivation
// ────────────────────────────────────────────────────────────────────────
$cfg = sm_load_settings();
if (!empty($cfg['setup']['completed'])) {
    header('Location: login.php');
    exit;
}

$has_users  = function_exists('hasUsers') ? hasUsers() : false;
$last_step  = (int)($cfg['setup']['last_step'] ?? 1);
$requested  = (int)($_GET['step'] ?? 0);
$effective  = $has_users ? max(2, $last_step) : 1;

if ($requested > 0) {
    if ($requested > $effective) {
        header("Location: setup.php?step=$effective");
        exit;
    }
    $effective = max(1, min(5, $requested));
}

// ────────────────────────────────────────────────────────────────────────
// Step 1 — admin account creation (POST handled here, others go to api/setup_step.php)
// ────────────────────────────────────────────────────────────────────────
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['step'] ?? 0) === 1) {
    csrf_verify($_POST['csrf'] ?? null);

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';
    $display  = trim($_POST['display_name'] ?? '') ?: $username;

    if (strlen($username) < 2)               $error = 'Username must be at least 2 characters.';
    elseif (strlen($password) < 6)           $error = 'Password must be at least 6 characters.';
    elseif ($password !== $confirm)          $error = 'Passwords do not match.';
    elseif (!createUser($username, $password, $display, 'admin')) {
        $error = 'Failed to create account. Username may already exist.';
    } else {
        // Save the display name into settings.json so Kali knows what to call
        // the user. Without this, IDENTITY_CORE.md falls back to "Master" which
        // is hardcoded for the project owner — wrong for fresh-install users.
        sm_save_settings([
            'setup' => ['last_step' => 2],
            'user' => [
                'username'     => $username,
                'display_name' => $display,
            ],
        ]);
        header('Location: setup.php?step=2');
        exit;
    }
}

$ob_csrf = csrf_token();

// Pre-load merged config (for any step that prefills values)
$merged = sm_load_config();
$merged_masked = sm_apply_mask($merged);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Setup — Kali Dashboard</title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
    .login-bg { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: #060910; overflow: hidden; z-index: 0; }
    .orb { position: absolute; border-radius: 50%; filter: blur(80px); opacity: 0.15; animation: drift 20s ease-in-out infinite; }
    .orb-1 { width: 400px; height: 400px; background: radial-gradient(circle, #a78bfa, transparent 70%); top: -100px; right: -100px; animation-duration: 25s; }
    .orb-2 { width: 350px; height: 350px; background: radial-gradient(circle, #00d4ff, transparent 70%); bottom: -80px; left: -80px; animation-duration: 30s; }
    @keyframes drift { 0%, 100% { transform: translate(0, 0) scale(1); } 50% { transform: translate(-20px, 30px) scale(0.95); } }
    .grid-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background-image: linear-gradient(rgba(167,139,250,0.03) 1px, transparent 1px), linear-gradient(90deg, rgba(167,139,250,0.03) 1px, transparent 1px); background-size: 60px 60px; }
    .setup-body { display: flex; justify-content: center; align-items: flex-start; min-height: 100vh; padding: 40px 20px; position: relative; z-index: 1; }
    .setup-card { background: rgba(15, 18, 30, 0.92); backdrop-filter: blur(20px); border: 1px solid rgba(167,139,250,0.2); border-radius: 20px; padding: 36px 36px 30px; width: 560px; max-width: 100%; position: relative; overflow: hidden; animation: card-enter 0.6s ease-out; box-shadow: 0 20px 60px rgba(0,0,0,0.5); }
    @keyframes card-enter { 0% { opacity: 0; transform: translateY(20px); } 100% { opacity: 1; transform: translateY(0); } }
    .setup-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 1px; background: linear-gradient(90deg, transparent, #a78bfa, transparent); opacity: 0.5; }
    .setup-card h1 { color: #e2e8f0; font-size: 1.5rem; font-weight: 700; letter-spacing: 1.5px; margin-bottom: 6px; text-align: center; }
    .setup-card .tagline { color: #64748b; font-size: 0.85rem; margin-bottom: 22px; text-align: center; }

    /* Progress strip */
    .wizard-progress { display: flex; align-items: center; justify-content: center; gap: 8px; margin: 18px 0 28px; }
    .wpdot { width: 10px; height: 10px; border-radius: 50%; background: rgba(167,139,250,0.18); transition: all 0.2s; }
    .wpdot.done { background: #3dd88e; }
    .wpdot.current { background: #a78bfa; transform: scale(1.4); box-shadow: 0 0 8px rgba(167,139,250,0.6); }
    .wpline { flex: 1; max-width: 28px; height: 2px; background: rgba(167,139,250,0.18); }
    .wpline.done { background: #3dd88e; }
    .wpcaption { color: #94a3b8; font-size: 0.75rem; text-align: center; margin-top: -16px; margin-bottom: 18px; }

    /* Form */
    .input-group { margin-bottom: 14px; }
    .input-group label { display: block; font-size: 0.78rem; color: #94a3b8; margin-bottom: 4px; font-weight: 500; }
    .input-group input, .input-group select {
        width: 100%; padding: 12px 14px;
        background: rgba(0,0,0,0.3);
        border: 1px solid rgba(255,255,255,0.08);
        border-radius: 10px;
        color: #e2e8f0; font-size: 0.92rem;
        transition: all 0.2s; outline: none;
        color-scheme: dark; /* tells browser to render native UI (dropdown popup) in dark */
    }
    .input-group select {
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none;
        background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%23a78bfa' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'><polyline points='6 9 12 15 18 9'/></svg>");
        background-repeat: no-repeat;
        background-position: right 14px center;
        padding-right: 38px;
        cursor: pointer;
    }
    .input-group select option {
        background: #0f1220;
        color: #e2e8f0;
        padding: 10px;
    }
    .input-group select option:checked,
    .input-group select option:hover {
        background: linear-gradient(135deg, #8b5cf6, #a78bfa);
        color: #fff;
    }
    .input-group input:focus, .input-group select:focus { border-color: #a78bfa; box-shadow: 0 0 0 3px rgba(167,139,250,0.1); }
    .input-group input::placeholder { color: #475569; }
    .hint { font-size: 0.72rem; color: #64748b; margin-top: 4px; }

    /* ── Collapsible "How to set this up" help blocks ── */
    .wiz-help {
        margin-top: 14px;
        background: rgba(167,139,250,0.04);
        border: 1px solid rgba(167,139,250,0.18);
        border-radius: 8px;
        text-align: left;
    }
    .wiz-help summary {
        padding: 10px 14px;
        cursor: pointer;
        font-size: 0.85rem;
        font-weight: 600;
        color: #c4b5fd;
        outline: none;
        list-style: none;
        user-select: none;
    }
    .wiz-help summary::-webkit-details-marker { display: none; }
    .wiz-help summary::before { content: '▸ '; transition: transform .2s; display: inline-block; }
    .wiz-help[open] summary::before { content: '▾ '; }
    .wiz-help summary:hover { color: #a78bfa; }
    .wiz-help-body {
        padding: 4px 16px 14px;
        font-size: 0.83rem;
        color: #cbd5e1;
        line-height: 1.65;
    }
    .wiz-help-body p { margin: 0 0 8px 0; }
    .wiz-help-body ol, .wiz-help-body ul { margin: 4px 0 8px 22px; padding: 0; }
    .wiz-help-body li { margin-bottom: 4px; }
    .wiz-help-body code {
        background: rgba(255,255,255,0.07);
        padding: 1px 6px;
        border-radius: 4px;
        font-family: 'JetBrains Mono', ui-monospace, monospace;
        font-size: 0.78rem;
    }
    .wiz-help-body pre {
        margin: 4px 0 8px 0;
        padding: 8px 12px;
        background: rgba(0,0,0,0.4);
        border-radius: 6px;
        font-family: 'JetBrains Mono', ui-monospace, monospace;
        font-size: 0.76rem;
        color: #94a3b8;
        word-break: break-all;
        white-space: pre-wrap;
    }
    .wiz-help-body a { color: #a78bfa; text-decoration: none; }
    .wiz-help-body a:hover { text-decoration: underline; }
    .wiz-help-step {
        margin-bottom: 14px;
    }
    .wiz-help-step-title {
        font-weight: 600;
        color: #e2e8f0;
        margin-bottom: 4px;
        font-size: 0.88rem;
    }
    .wiz-help-step-body {
        padding: 4px 0 4px 12px;
        border-left: 2px solid rgba(167,139,250,0.3);
    }
    .wiz-help-action {
        color: #6ee7b7;
        font-weight: 600;
    }
    .wiz-help-tip {
        margin-top: 8px !important;
        padding: 8px 10px;
        background: rgba(255,255,255,0.03);
        border-radius: 6px;
        font-size: 0.78rem;
        color: #94a3b8;
    }
    .wiz-help-warn {
        margin-top: 12px;
        padding: 10px 12px;
        background: rgba(255,193,7,0.06);
        border: 1px solid rgba(255,193,7,0.22);
        border-radius: 6px;
        font-size: 0.78rem;
        color: #fde68a;
        line-height: 1.55;
    }
    .wiz-help-placeholder { color: #fbbf24; }
    .wiz-help-highlight { color: #6ee7b7; font-weight: 600; }

    .wizbtn-row { display: flex; gap: 10px; margin-top: 22px; align-items: center; }
    .wizbtn { padding: 12px 22px; border-radius: 11px; font-size: 0.95rem; font-weight: 600; letter-spacing: 0.5px; cursor: pointer; transition: all 0.25s; border: none; }
    .wizbtn-primary { flex: 1; background: linear-gradient(135deg, #8b5cf6, #a78bfa); color: #fff; }
    .wizbtn-primary:hover { transform: translateY(-2px); box-shadow: 0 8px 30px rgba(167,139,250,0.3); }
    .wizbtn-skip { background: transparent; color: #94a3b8; border: 1px solid rgba(255,255,255,0.12); }
    .wizbtn-skip:hover { background: rgba(255,255,255,0.05); color: #e2e8f0; }
    .wizbtn-back { background: rgba(255,255,255,0.04); color: #94a3b8; border: 1px solid rgba(255,255,255,0.12); padding: 12px 18px; }
    .wizbtn-back:hover { background: rgba(167,139,250,0.10); color: #a78bfa; border-color: rgba(167,139,250,0.35); }

    .vr-banner { padding: 10px 14px; border-radius: 10px; font-size: 0.85rem; margin: 14px 0; display: none; }
    .vr-ok { background: rgba(61,216,142,0.10); border: 1px solid rgba(61,216,142,0.35); color: #3dd88e; }
    .vr-warn { background: rgba(251,191,36,0.10); border: 1px solid rgba(251,191,36,0.35); color: #fbbf24; }
    .vr-err { background: rgba(255,122,135,0.10); border: 1px solid rgba(255,122,135,0.35); color: #ff7a87; }
    .setup-error { color: #ff7a87; font-size: 0.85rem; margin-top: 12px; padding: 10px 14px; background: rgba(255,68,68,0.08); border-radius: 10px; border: 1px solid rgba(255,68,68,0.25); }

    .svc-row { display: grid; grid-template-columns: auto 1fr; gap: 10px 14px; align-items: center; padding: 10px; border: 1px solid rgba(255,255,255,0.06); border-radius: 10px; margin-bottom: 8px; background: rgba(0,0,0,0.2); }
    .svc-row label { font-size: 0.85rem; color: #cbd5e1; cursor: pointer; }
    .svc-row .svc-detail { color: #64748b; font-size: 0.72rem; }

    .review-row { display: flex; justify-content: space-between; padding: 8px 12px; border-bottom: 1px solid rgba(255,255,255,0.05); font-size: 0.88rem; }
    .review-row:last-child { border-bottom: 0; }
    .review-row .key { color: #94a3b8; }
    .review-row .val { color: #e2e8f0; font-family: 'JetBrains Mono', monospace; font-size: 0.82rem; }

    /* Test / Copy buttons next to Base URL */
    .wiz-url-btn {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 0 14px;
        background: rgba(167,139,250,0.10);
        border: 1px solid rgba(167,139,250,0.25);
        color: #a78bfa;
        border-radius: 10px;
        font-size: 0.82rem; font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
        white-space: nowrap;
    }
    .wiz-url-btn:hover { background: rgba(167,139,250,0.18); border-color: rgba(167,139,250,0.45); color: #c4b5fd; }
    .wiz-url-btn.copied { background: rgba(61,216,142,0.10); border-color: rgba(61,216,142,0.4); color: #3dd88e; }
    .wiz-url-btn-icon { font-size: 0.95rem; }

    /* SweetAlert2 — dark theme to match the wizard */
    .kali-swal-popup {
        background: #0f1220 !important;
        border: 1px solid rgba(167,139,250,0.25) !important;
        border-radius: 18px !important;
        color: #e2e8f0 !important;
        box-shadow: 0 30px 80px rgba(0,0,0,0.6), 0 0 60px rgba(167,139,250,0.1) !important;
    }
    .kali-swal-title { color: #e2e8f0 !important; font-weight: 700 !important; letter-spacing: 0.3px !important; }
    .kali-swal-html { color: #94a3b8 !important; line-height: 1.55 !important; }
    .kali-swal-confirm {
        background: linear-gradient(135deg, #8b5cf6, #a78bfa) !important;
        color: #fff !important;
        border-radius: 10px !important;
        padding: 10px 22px !important;
        font-weight: 600 !important;
        box-shadow: 0 6px 20px rgba(167,139,250,0.3) !important;
    }
    .kali-swal-confirm:focus { box-shadow: 0 6px 20px rgba(167,139,250,0.3), 0 0 0 3px rgba(167,139,250,0.25) !important; }
    .kali-swal-deny, .kali-swal-cancel {
        background: rgba(255,255,255,0.05) !important;
        color: #94a3b8 !important;
        border: 1px solid rgba(255,255,255,0.1) !important;
        border-radius: 10px !important;
        padding: 10px 22px !important;
        font-weight: 500 !important;
    }
    .kali-swal-close { color: #94a3b8 !important; }
    .kali-swal-close:hover { color: #ff7a87 !important; }
    .swal2-html-container .rec-card {
        background: rgba(0,0,0,0.3);
        border: 1px solid rgba(255,255,255,0.06);
        border-radius: 12px;
        padding: 14px;
        text-align: left;
        margin-bottom: 10px;
        transition: all 0.25s;
    }
    .swal2-html-container .rec-card:hover {
        border-color: rgba(167,139,250,0.4);
        background: rgba(167,139,250,0.04);
        transform: translateY(-2px);
    }
    .swal2-html-container .rec-card .rc-name {
        font-family: 'JetBrains Mono', monospace;
        font-size: 0.95rem;
        color: #a78bfa;
        font-weight: 600;
        margin-bottom: 4px;
    }
    .swal2-html-container .rec-card .rc-desc {
        font-size: 0.82rem;
        color: #94a3b8;
        line-height: 1.5;
        margin-bottom: 10px;
    }
    .swal2-html-container .rec-card .rc-cmd {
        display: block;
        font-family: 'JetBrains Mono', monospace;
        font-size: 0.78rem;
        color: #3dd88e;
        background: rgba(0,0,0,0.5);
        padding: 7px 10px;
        border-radius: 7px;
        margin-bottom: 8px;
        cursor: pointer;
        position: relative;
        transition: background 0.2s;
    }
    .swal2-html-container .rec-card .rc-cmd:hover { background: rgba(61,216,142,0.08); }
    .swal2-html-container .rec-card .rc-cmd::after {
        content: '📋'; position: absolute; right: 10px; opacity: 0.5; font-size: 0.78rem;
    }
    .swal2-html-container .rec-card .rc-cmd:hover::after { opacity: 1; }
    .swal2-html-container .rec-card .rc-link {
        font-size: 0.76rem;
        color: #00d4ff;
        text-decoration: none;
    }
    .swal2-html-container .rec-card .rc-link:hover { text-decoration: underline; }
    .swal2-html-container .rec-footer {
        margin-top: 12px;
        padding-top: 12px;
        border-top: 1px solid rgba(255,255,255,0.05);
        font-size: 0.76rem;
        color: #64748b;
        text-align: left;
    }
    .swal2-html-container .rec-footer a { color: #00d4ff; }

    .swal2-html-container .rec-section-label {
        display: flex; align-items: center; gap: 10px;
        margin: 0 0 6px;
        padding: 0 2px;
    }
    .swal2-html-container .rsl-icon { font-size: 1.1rem; }
    .swal2-html-container .rsl-title {
        color: #e2e8f0; font-weight: 700;
        font-size: 0.92rem; letter-spacing: 0.3px;
    }
    .swal2-html-container .rsl-badge {
        font-family: 'JetBrains Mono', monospace;
        font-size: 0.62rem;
        padding: 2px 8px;
        background: rgba(0,212,255,0.08);
        border: 1px solid rgba(0,212,255,0.2);
        color: #00d4ff;
        border-radius: 999px;
        letter-spacing: 1px;
        text-transform: uppercase;
    }
    .swal2-html-container .rsl-badge.alt {
        background: rgba(167,139,250,0.08);
        border-color: rgba(167,139,250,0.2);
        color: #a78bfa;
    }
    .swal2-html-container .rec-section-note {
        font-size: 0.76rem; color: #64748b;
        margin: 0 0 10px 2px;
        line-height: 1.5;
    }
    .swal2-html-container .rec-section-note a { color: #00d4ff; }

    /* ── Ollama install OS-picker (Step 2) ────────────────────────── */
    .ollama-install-block {
        margin: 4px 0 12px;
        padding: 14px 14px 4px;
        background: linear-gradient(135deg, rgba(167,139,250,0.05), rgba(0,212,255,0.03));
        border: 1px solid rgba(167,139,250,0.22);
        border-radius: 12px;
    }
    .oib-header {
        display: flex; align-items: baseline; justify-content: space-between;
        gap: 10px; margin-bottom: 10px;
    }
    .oib-title    { color: #e2e8f0; font-size: 0.9rem; font-weight: 600; }
    .oib-sub      { color: #64748b; font-size: 0.74rem; letter-spacing: 0; }

    .oib-os-tabs {
        display: flex; gap: 6px; margin-bottom: 12px;
    }
    .oib-os-tab {
        flex: 1; padding: 9px 8px;
        background: rgba(0,0,0,0.25);
        border: 1px solid rgba(255,255,255,0.06);
        border-radius: 8px;
        color: #94a3b8; font-size: 0.83rem; font-weight: 500;
        cursor: pointer; transition: all 0.18s;
    }
    .oib-os-tab:hover { color: #e2e8f0; border-color: rgba(167,139,250,0.3); }
    .oib-os-tab.active {
        background: linear-gradient(135deg, rgba(167,139,250,0.18), rgba(0,212,255,0.10));
        border-color: rgba(167,139,250,0.5);
        color: #e2e8f0;
        box-shadow: 0 0 0 1px rgba(167,139,250,0.25);
    }

    .oib-panel { padding: 4px 0 6px; }
    .oib-step {
        display: flex; gap: 10px;
        margin-bottom: 10px;
        font-size: 0.82rem; line-height: 1.55;
        color: #cbd5e1;
    }
    .oib-step-num {
        flex-shrink: 0;
        width: 22px; height: 22px;
        background: rgba(167,139,250,0.15);
        border: 1px solid rgba(167,139,250,0.35);
        border-radius: 50%;
        color: #a78bfa; font-size: 0.75rem; font-weight: 600;
        display: flex; align-items: center; justify-content: center;
    }
    .oib-step-body { flex: 1; }
    .oib-step-body strong { color: #e2e8f0; }
    .oib-step-body code { color: #a78bfa; font-size: 0.78rem; }

    .oib-cmd {
        display: inline-block;
        margin-top: 4px; padding: 6px 10px;
        background: rgba(0,0,0,0.4);
        border: 1px solid rgba(167,139,250,0.2);
        border-radius: 6px;
        color: #a78bfa !important;
        font-family: 'SF Mono', Monaco, monospace;
        font-size: 0.78rem;
        cursor: pointer;
        transition: all 0.15s;
        user-select: all;
    }
    .oib-cmd:hover  { border-color: rgba(167,139,250,0.5); background: rgba(0,0,0,0.5); }
    .oib-cmd.copied { color: #3dd88e !important; border-color: rgba(61,216,142,0.5); }

    .oib-link {
        color: #a78bfa; font-weight: 600;
        text-decoration: none; border-bottom: 1px dashed rgba(167,139,250,0.4);
    }
    .oib-link:hover { color: #c4b5fd; border-bottom-color: rgba(196,181,253,0.6); }

    .oib-footer {
        display: flex; align-items: center; gap: 8px;
        padding: 10px 0 4px;
        margin-top: 6px;
        border-top: 1px solid rgba(167,139,250,0.12);
        font-size: 0.76rem; color: #64748b;
    }
    .oib-footer-icon { opacity: 0.8; }
    .oib-footer a    { color: #00d4ff; text-decoration: none; }
    .oib-footer a:hover { text-decoration: underline; }

    .oib-models-btn {
        display: flex; align-items: center; gap: 10px;
        width: 100%; margin: 6px 0 14px;
        padding: 13px 16px;
        background: linear-gradient(135deg, rgba(167,139,250,0.10), rgba(0,212,255,0.08));
        border: 1px solid rgba(167,139,250,0.28);
        border-radius: 12px;
        color: #e2e8f0; font-size: 0.88rem; font-weight: 500;
        cursor: pointer; transition: all 0.25s; text-align: left;
    }
    .oib-models-btn:hover {
        border-color: rgba(167,139,250,0.5);
        transform: translateY(-1px);
    }
    </style>
</head>
<body>
<div class="login-bg">
    <div class="orb orb-1"></div><div class="orb orb-2"></div>
    <div class="grid-overlay"></div>
</div>
<div class="setup-body">
<div class="setup-card">
    <div style="text-align: center; margin-bottom: 16px;">
        <img src="static/kali-logo.png" alt="Kali" style="width: 60px; height: 60px; border-radius: 14px; filter: drop-shadow(0 0 20px rgba(167,139,250,0.4));" onerror="this.style.display='none'">
    </div>

    <!-- Progress strip -->
    <div class="wizard-progress">
        <?php for ($i = 1; $i <= 5; $i++): ?>
            <div class="wpdot <?= $i < $effective ? 'done' : ($i === $effective ? 'current' : '') ?>"></div>
            <?php if ($i < 5): ?><div class="wpline <?= $i < $effective ? 'done' : '' ?>"></div><?php endif; ?>
        <?php endfor; ?>
    </div>
    <div class="wpcaption">Step <?= $effective ?> of 5</div>
    <div style="text-align:center; margin: -8px 0 14px; font-size: 0.78rem; letter-spacing: 0.5px;">
        <a href="welcome.php?force=1" style="color: #64748b; text-decoration: none; transition: color 0.2s;"
           onmouseover="this.style.color='#a78bfa'" onmouseout="this.style.color='#64748b'">
            ← Watch intro again
        </a>
        <span style="color:#334155; margin: 0 10px;">·</span>
        <a href="#" onclick="wiz_startOver(event)" style="color: #64748b; text-decoration: none; transition: color 0.2s;"
           onmouseover="this.style.color='#ff7a87'" onmouseout="this.style.color='#64748b'">
            ↻ Start over
        </a>
    </div>

<?php if ($effective === 1): /* ── STEP 1: Admin Account ─────────────── */ ?>

    <h1>Welcome to Kali</h1>
    <p class="tagline">Let's set up your admin account.</p>

    <form method="POST" action="setup.php" autocomplete="off">
        <input type="hidden" name="step" value="1">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($ob_csrf) ?>">

        <div class="input-group">
            <label>Username</label>
            <input type="text" name="username" placeholder="Choose a username" required minlength="2" maxlength="50"
                   value="<?= htmlspecialchars($_POST['username'] ?? 'User') ?>">
            <div class="hint">Default is <code>User</code> — change it if you want.</div>
        </div>
        <div class="input-group">
            <label>Display name <span style="color: #475569;">(optional)</span></label>
            <input type="text" name="display_name" placeholder="How Kali should address you"
                   value="<?= htmlspecialchars($_POST['display_name'] ?? '') ?>">
        </div>
        <div class="input-group">
            <label>Password</label>
            <input type="password" name="password" placeholder="At least 6 characters" required minlength="6">
            <div class="hint">Strong passwords protect your entire dashboard.</div>
        </div>
        <div class="input-group">
            <label>Confirm password</label>
            <input type="password" name="confirm" placeholder="Type it again" required>
        </div>

        <div class="wizbtn-row">
            <button type="submit" class="wizbtn wizbtn-primary">Create Account →</button>
        </div>
        <?php if ($error): ?>
            <p class="setup-error"><?= htmlspecialchars($error) ?></p>
        <?php endif; ?>
    </form>

<?php elseif ($effective === 2): /* ── STEP 2: AI Provider ─────────────── */ ?>

    <h1>Connect an AI Model</h1>
    <p class="tagline">Pick a provider so Kali has a brain. You can add more later.</p>

    <div class="input-group">
        <label>Provider</label>
        <select id="wiz-provider" onchange="wiz_renderProviderFields()">
            <option value="ollama_local">Ollama (running on this machine)</option>
            <option value="ollama_host">Ollama (running on another machine)</option>
            <option value="openai">OpenAI</option>
            <option value="anthropic">Anthropic (Claude)</option>
            <option value="openrouter">OpenRouter</option>
            <option value="custom_openai_compatible">Custom OpenAI-compatible</option>
        </select>
    </div>

    <div id="wiz-provider-fields"></div>

    <div id="wiz-step2-result" class="vr-banner"></div>

    <div class="wizbtn-row">
        <button type="button" class="wizbtn wizbtn-back" onclick="wiz_back(2)">← Back</button>
        <button type="button" class="wizbtn wizbtn-skip" onclick="wiz_skip(2)">Skip for now</button>
        <button type="button" class="wizbtn wizbtn-primary" onclick="wiz_step2_submit()">Save & Continue →</button>
    </div>

<?php elseif ($effective === 3): /* ── STEP 3: Messaging Channel ────────── */ ?>

    <h1>How should Kali reach you?</h1>
    <p class="tagline">Pick a channel for proactive messages and alerts. Optional — Kali still works without one.</p>

    <div class="input-group">
        <label>Channel</label>
        <select id="wiz-channel" onchange="wiz_renderChannelFields()">
            <option value="telegram">Telegram</option>
            <option value="whatsapp">WhatsApp Business</option>
            <option value="signal">Signal (signal-cli)</option>
        </select>
    </div>

    <div id="wiz-channel-fields"></div>

    <div id="wiz-step3-result" class="vr-banner"></div>

    <div class="wizbtn-row">
        <button type="button" class="wizbtn wizbtn-back" onclick="wiz_back(3)">← Back</button>
        <button type="button" class="wizbtn wizbtn-skip" onclick="wiz_skip(3)">Skip for now</button>
        <button type="button" class="wizbtn wizbtn-primary" onclick="wiz_step3_submit()">Save & Continue →</button>
    </div>

<?php elseif ($effective === 4): /* ── STEP 4: Optional Services ────────── */ ?>

    <h1>Optional Services</h1>
    <p class="tagline">Enable only what you have running. You can always come back to Settings → Services later.</p>

    <div id="wiz-svc-list">
        <?php
        $svc_options = [
            ['searxng',      '🔎 SearXNG search',     'Self-hosted privacy search'],
            ['comfyui',      '🎨 ComfyUI image gen',  'Local image generation'],
            ['whisper_asr',  '🎤 Whisper ASR',        'Speech-to-text'],
            ['piper_tts',    '🔊 Piper TTS',          'Text-to-speech'],
            ['embeddings',   '🧠 Embeddings (Ollama)','Semantic memory recall'],
            ['agent_browser','🌐 agent-browser',      'Headless browser for research'],
        ];
        foreach ($svc_options as [$sid, $label, $desc]):
        ?>
        <div class="svc-row">
            <input type="checkbox" id="wiz-svc-<?= $sid ?>" data-service="<?= $sid ?>">
            <div>
                <label for="wiz-svc-<?= $sid ?>"><?= $label ?></label>
                <div class="svc-detail"><?= $desc ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div id="wiz-step4-fields" style="margin-top: 14px; display: none; padding: 14px; background: rgba(167,139,250,0.05); border: 1px solid rgba(167,139,250,0.2); border-radius: 10px;"></div>

    <div id="wiz-step4-result" class="vr-banner"></div>

    <div class="wizbtn-row">
        <button type="button" class="wizbtn wizbtn-back" onclick="wiz_back(4)">← Back</button>
        <button type="button" class="wizbtn wizbtn-skip" onclick="wiz_skip(4)">Skip all</button>
        <button type="button" class="wizbtn wizbtn-primary" onclick="wiz_step4_submit()">Save & Continue →</button>
    </div>

<?php elseif ($effective === 5): /* ── STEP 5: Review & Finish ──────────── */ ?>

    <h1>Review & Finish</h1>
    <p class="tagline">Here's what you've set up. Click Finish to land on the dashboard.</p>

    <div style="background: rgba(0,0,0,0.25); border: 1px solid rgba(255,255,255,0.06); border-radius: 12px; padding: 6px 0; margin: 12px 0;">
    <?php
    $rows = [
        ['Search engine',  ($merged['search']['engine_type'] ?? '—') . ' @ ' . ($merged['search']['base_url'] ?? '—')],
    ];
    foreach (($merged['ai_providers'] ?? []) as $pid => $p) {
        if (!empty($p['enabled'])) {
            $key_display = '';
            if (in_array($pid, ['openai','anthropic','openrouter','custom_openai_compatible'], true)) {
                $k = sm_dotted_get(sm_load_secrets(), "ai_providers.$pid.api_key");
                $key_display = $k ? ' (key: ' . sm_mask($k) . ')' : ' (no key)';
            }
            $rows[] = ["AI: $pid", ($p['base_url'] ?? '') . $key_display];
        }
    }
    foreach (($merged['messaging'] ?? []) as $cid => $c) {
        if (!empty($c['enabled'])) {
            $rows[] = ["Messaging: $cid", 'enabled'];
        }
    }
    foreach (($merged['services'] ?? []) as $sid => $s) {
        $val = $s['base_url'] ?? $s['binary_path'] ?? $s['host'] ?? '';
        if ($val && $val !== 'imap.example.com' && $val !== 'smtp.example.com'
                 && $val !== 'http://127.0.0.1:8888' && $val !== 'http://127.0.0.1:8188'
                 && $val !== 'http://127.0.0.1:6000' && $val !== 'http://127.0.0.1:5500') {
            $rows[] = ["Service: $sid", $val];
        }
    }
    $rows[] = ['Allow local-network probes', !empty($merged['security']['allow_local_targets']) ? 'yes' : 'no'];

    foreach ($rows as [$k, $v]):
    ?>
        <div class="review-row"><span class="key"><?= htmlspecialchars($k) ?></span><span class="val"><?= htmlspecialchars($v) ?></span></div>
    <?php endforeach; ?>
    </div>

    <div class="wizbtn-row">
        <button type="button" class="wizbtn wizbtn-back" onclick="wiz_back(5)">← Back</button>
        <button type="button" class="wizbtn wizbtn-primary" onclick="wiz_finish()">Finish & Log In ✨</button>
    </div>

<?php endif; ?>
</div>
</div>

<script>
const WIZ_CSRF = <?= json_encode($ob_csrf) ?>;
const WIZ_CFG  = <?= json_encode($merged_masked) ?>;

async function wiz_post(endpoint, payload) {
    const r = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(Object.assign({ csrf: WIZ_CSRF }, payload || {})),
    });
    return r.json();
}

function wiz_showResult(elId, vr) {
    const el = document.getElementById(elId);
    if (!el) return;
    if (!vr) { el.style.display = 'none'; return; }
    const cls = vr.ok ? 'vr-ok' : (vr.code === 'timeout' ? 'vr-warn' : 'vr-err');
    const dot = vr.ok ? '✅' : (vr.code === 'timeout' ? '⏱' : '❌');
    el.className = 'vr-banner ' + cls;
    el.style.display = 'block';
    el.textContent = dot + ' ' + (vr.detail || vr.code) + ' (' + vr.latency_ms + 'ms)';
}

async function wiz_skip(step) {
    await wiz_post('api/setup_step.php', { step, action: 'skip' });
    window.location.href = `setup.php?step=${step + 1}`;
}

// Go back to the previous wizard step (no save, just navigate)
function wiz_back(step) {
    const prev = Math.max(1, step - 1);
    window.location.href = `setup.php?step=${prev}`;
}

// Copy the Base URL to clipboard, briefly flash the button green
function wiz_copyUrl(btn) {
    const url = document.getElementById('wiz-base-url').value;
    if (!url) return;
    navigator.clipboard.writeText(url).then(() => {
        const labelEl = btn.querySelector('span:last-child');
        const iconEl  = btn.querySelector('.wiz-url-btn-icon');
        const oldLabel = labelEl ? labelEl.textContent : '';
        const oldIcon  = iconEl  ? iconEl.textContent  : '';
        if (labelEl) labelEl.textContent = 'Copied';
        if (iconEl)  iconEl.textContent  = '✓';
        btn.classList.add('copied');
        setTimeout(() => {
            if (labelEl) labelEl.textContent = oldLabel;
            if (iconEl)  iconEl.textContent  = oldIcon;
            btn.classList.remove('copied');
        }, 1500);
    });
}

// Open the Base URL in a new tab so the user can confirm Ollama is reachable
function wiz_testUrl() {
    const url = document.getElementById('wiz-base-url').value;
    if (!url) return;
    window.open(url, '_blank', 'noopener');
}

// Ollama install OS-picker: show one OS panel at a time
function wiz_ollamaShowOS(os) {
    ['mac','windows','linux'].forEach(x => {
        const panel = document.getElementById('oib-panel-' + x);
        if (panel) panel.style.display = (x === os) ? 'block' : 'none';
    });
    document.querySelectorAll('.oib-os-tab').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.os === os);
    });
}

// Detect user's OS from userAgent and open the matching Ollama panel
function wiz_ollamaDetectOS() {
    if (!document.getElementById('oib-os-tabs')) return;
    const ua = (navigator.userAgent || '').toLowerCase();
    let os = 'linux';
    if (ua.includes('mac'))          os = 'mac';
    else if (ua.includes('win'))     os = 'windows';
    else if (ua.includes('linux'))   os = 'linux';
    wiz_ollamaShowOS(os);
}

// Click a code snippet in the OS-picker to copy it; flash green briefly
function wiz_copyCmd(el) {
    const cmd = el.textContent.trim();
    navigator.clipboard.writeText(cmd).then(() => {
        el.classList.add('copied');
        const original = el.textContent;
        el.textContent = '✓ Copied — ' + original;
        setTimeout(() => {
            el.classList.remove('copied');
            el.textContent = original;
        }, 1400);
    });
}

// Recommended Ollama models popup (SweetAlert2)
function wiz_showRecommendedModels() {
    if (typeof Swal === 'undefined') {
        window.open('https://ollama.com/library', '_blank');
        return;
    }
    const local = [
        {
            name: 'gemma4',
            desc: "Google's latest open weights. Strong at chat, code, and reasoning.",
            cmd: 'ollama pull gemma4',
            url: 'https://ollama.com/library/gemma4'
        },
        {
            name: 'nemotron-cascade-2',
            desc: "NVIDIA's reasoning specialist. Excellent for multi-step tasks.",
            cmd: 'ollama pull nemotron-cascade-2',
            url: 'https://ollama.com/library/nemotron-cascade-2'
        },
        {
            name: 'qwen3.5',
            desc: "Alibaba's flagship. Long context, multilingual, excellent at code.",
            cmd: 'ollama pull qwen3.5',
            url: 'https://ollama.com/library/qwen3.5'
        }
    ];
    const cloud = [
        {
            name: 'glm-5.2:cloud',
            desc: "Recommended. Z.ai's flagship — 1M-token context, top-tier reasoning, no GPU required.",
            cmd: 'ollama pull glm-5.2:cloud',
            url: 'https://ollama.com/library/glm-5.2'
        }
    ];

    const card = (m) => `
        <div class="rec-card">
            <div class="rc-name">${m.name}</div>
            <div class="rc-desc">${m.desc}</div>
            <code class="rc-cmd" data-cmd="${m.cmd}" onclick="navigator.clipboard.writeText(this.dataset.cmd); this.style.color='#a78bfa'; setTimeout(()=>this.style.color='', 1200);">${m.cmd}</code>
            <a class="rc-link" href="${m.url}" target="_blank" rel="noopener">View on Ollama ↗</a>
        </div>
    `;

    Swal.fire({
        title: '⭐ Recommended Models',
        html: `
            <div style="text-align:left; margin-bottom:14px; color:#94a3b8; font-size:0.86rem; line-height:1.55;">
                Tested with Kali. <strong style="color:#e2e8f0;">Click any command to copy.</strong> Switch or add more later in Settings → AI Providers.
            </div>

            <div class="rec-section-label">
                <span class="rsl-icon">☁️</span>
                <span class="rsl-title">Cloud models</span>
                <span class="rsl-badge">no GPU needed</span>
            </div>
            <div class="rec-section-note">
                Run on Ollama Cloud servers. Works on any laptop.
                <div style="margin-top:6px; padding:8px 10px; background:rgba(0,212,255,0.06); border-left:2px solid rgba(0,212,255,0.35); border-radius:4px; font-size:0.8rem; color:#cbd5e1;">
                    <strong style="color:#e2e8f0;">One-time setup:</strong>
                    <ol style="margin:4px 0 2px 20px; padding:0; color:#94a3b8;">
                        <li>Create a free account at <a href="https://ollama.com/signup" target="_blank" rel="noopener" style="color:#00d4ff;">ollama.com/signup ↗</a></li>
                        <li>Sign in from your terminal: <code style="color:#a78bfa;">ollama signin</code></li>
                        <li>Then run the pull command below.</li>
                    </ol>
                </div>
            </div>
            ${cloud.map(card).join('')}

            <div class="rec-section-label" style="margin-top:18px;">
                <span class="rsl-icon">💻</span>
                <span class="rsl-title">Local models</span>
                <span class="rsl-badge alt">runs on your hardware</span>
            </div>
            <div class="rec-section-note">Fully offline. Free forever. Pick one based on your VRAM and RAM.</div>
            ${local.map(card).join('')}

            <div class="rec-footer">
                Browse the full library: <a href="https://ollama.com/library" target="_blank" rel="noopener">ollama.com/library ↗</a>
            </div>
        `,
        showCloseButton: true,
        confirmButtonText: 'Got it',
        width: 600,
        background: '#0f1220',
        customClass: {
            popup:        'kali-swal-popup',
            title:        'kali-swal-title',
            htmlContainer:'kali-swal-html',
            confirmButton:'kali-swal-confirm',
            closeButton:  'kali-swal-close'
        }
    });
}

// Start the whole setup over: confirm, then reset setup.last_step + welcome flag
async function wiz_startOver(ev) {
    if (ev) ev.preventDefault();
    const ok = confirm("Start the setup over from the beginning?\n\n" +
                       "Anything you've saved so far will stay (you can change it later in Settings),\n" +
                       "but you'll be sent back to the welcome screen.");
    if (!ok) return;
    try {
        await wiz_post('api/setup_step.php', { step: 0, action: 'reset' });
    } catch (e) { /* fall through; the reset endpoint will just bounce us */ }
    window.location.href = 'welcome.php?force=1';
}

// ── Step 2: AI Provider ────────────────────────────────────────────
function wiz_renderProviderFields() {
    const sel = document.getElementById('wiz-provider').value;
    const w = document.getElementById('wiz-provider-fields');
    const aip = WIZ_CFG.ai_providers || {};
    const cur = aip[sel] || {};
    let html = '';
    const needsKey = ['openai','anthropic','openrouter','custom_openai_compatible'].includes(sel);
    const baseDefault = (sel === 'ollama_local')                ? 'http://127.0.0.1:11434'
                      : (sel === 'ollama_host')                 ? 'http://192.168.1.100:11434'
                      : (sel === 'openai')                      ? 'https://api.openai.com/v1'
                      : (sel === 'anthropic')                   ? 'https://api.anthropic.com/v1'
                      : (sel === 'openrouter')                  ? 'https://openrouter.ai/api/v1'
                      : '';
    // Per-provider description for the Base URL field
    const urlDesc = (sel === 'ollama_local')              ? 'Ollama running on this same machine'
                  : (sel === 'ollama_host')               ? 'IP address where Ollama is installed'
                  : (sel === 'openai')                    ? "OpenAI's API endpoint (rarely changed)"
                  : (sel === 'anthropic')                 ? "Anthropic's API endpoint (rarely changed)"
                  : (sel === 'openrouter')                ? "OpenRouter's API endpoint (rarely changed)"
                  : (sel === 'custom_openai_compatible')  ? 'Endpoint root, must end in /v1'
                  : '';

    html += `<div class="input-group">
        <label style="display:flex; align-items:baseline; justify-content:space-between; gap:8px;">
            <span>Base URL</span>
            ${urlDesc ? `<span style="font-size:0.72rem; font-weight:400; color:#64748b; letter-spacing:0;">— ${urlDesc}</span>` : ''}
        </label>
        <div style="display:flex; gap:8px;">
            <input type="text" id="wiz-base-url" value="${cur.base_url || baseDefault}" style="flex:1;">
            <button type="button" class="wiz-url-btn" onclick="wiz_testUrl()" title="Open in a new tab to test the connection">
                <span class="wiz-url-btn-icon">↗</span>
                <span>Test</span>
            </button>
            <button type="button" class="wiz-url-btn" onclick="wiz_copyUrl(this)" title="Copy this URL">
                <span class="wiz-url-btn-icon">📋</span>
                <span>Copy</span>
            </button>
        </div>
    </div>`;

    // For "Ollama on another machine", show a connection-test help block
    if (sel === 'ollama_host') {
        html += `<div style="margin:-4px 0 14px; padding:11px 14px; background:rgba(0,212,255,0.05); border:1px solid rgba(0,212,255,0.18); border-radius:10px;">
            <div style="display:flex; align-items:flex-start; gap:10px;">
                <span style="font-size:1.1rem; flex-shrink:0;">💡</span>
                <div style="font-size:0.8rem; line-height:1.55; color:#cbd5e1;">
                    <strong style="color:#e2e8f0;">Quick test:</strong> click <strong style="color:#00d4ff;">Test ↗</strong> above (or copy the URL and paste it into your browser).
                    If you see <code style="color:#a78bfa;">"Ollama is running"</code>, you're good to go. If the page won't load, jump to the network setup steps below.
                </div>
            </div>
        </div>`;
    }

    // Help text per provider
    if (sel === 'ollama_local') {
        html += `<div class="ollama-install-block">
            <div class="oib-header">
                <span class="oib-title">Don't have Ollama yet?</span>
                <span class="oib-sub">Pick your OS — 30 seconds to install</span>
            </div>
            <div class="oib-os-tabs" id="oib-os-tabs">
                <button type="button" class="oib-os-tab" data-os="mac"     onclick="wiz_ollamaShowOS('mac')">🍎 Mac</button>
                <button type="button" class="oib-os-tab" data-os="windows" onclick="wiz_ollamaShowOS('windows')">🪟 Windows</button>
                <button type="button" class="oib-os-tab" data-os="linux"   onclick="wiz_ollamaShowOS('linux')">🐧 Linux</button>
            </div>
            <div class="oib-panel" id="oib-panel-mac" style="display:none;">
                <div class="oib-step">
                    <div class="oib-step-num">1</div>
                    <div class="oib-step-body">
                        <strong>Download the installer</strong> —
                        <a href="https://ollama.com/download/mac" target="_blank" rel="noopener" class="oib-link">Ollama-darwin.dmg ↗</a>
                        (~200 MB, works on Intel + Apple Silicon)
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">2</div>
                    <div class="oib-step-body">
                        <strong>Open the .dmg</strong>, drag Ollama to Applications, then launch it once. It runs quietly in the menu bar.
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">3</div>
                    <div class="oib-step-body">
                        Alternatively, install via Terminal:
                        <code class="oib-cmd" onclick="wiz_copyCmd(this)" title="Click to copy">brew install ollama</code>
                    </div>
                </div>
            </div>
            <div class="oib-panel" id="oib-panel-windows" style="display:none;">
                <div class="oib-step">
                    <div class="oib-step-num">1</div>
                    <div class="oib-step-body">
                        <strong>Download the installer</strong> —
                        <a href="https://ollama.com/download/windows" target="_blank" rel="noopener" class="oib-link">OllamaSetup.exe ↗</a>
                        (~500 MB, Windows 10/11)
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">2</div>
                    <div class="oib-step-body">
                        <strong>Run the installer</strong>. It sets up the Ollama service and adds <code>ollama</code> to your PATH.
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">3</div>
                    <div class="oib-step-body">
                        Verify from PowerShell or CMD:
                        <code class="oib-cmd" onclick="wiz_copyCmd(this)" title="Click to copy">ollama --version</code>
                    </div>
                </div>
            </div>
            <div class="oib-panel" id="oib-panel-linux" style="display:none;">
                <div class="oib-step">
                    <div class="oib-step-num">1</div>
                    <div class="oib-step-body">
                        <strong>Run the official installer</strong> — works on every major distro:
                        <code class="oib-cmd" onclick="wiz_copyCmd(this)" title="Click to copy">curl -fsSL https://ollama.com/install.sh | sh</code>
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">2</div>
                    <div class="oib-step-body">
                        It creates a systemd service, adds an <code>ollama</code> user, and starts the daemon on <code>127.0.0.1:11434</code>.
                    </div>
                </div>
                <div class="oib-step">
                    <div class="oib-step-num">3</div>
                    <div class="oib-step-body">
                        Verify:
                        <code class="oib-cmd" onclick="wiz_copyCmd(this)" title="Click to copy">ollama --version</code>
                    </div>
                </div>
            </div>
            <div class="oib-footer">
                <span class="oib-footer-icon">🔗</span>
                <span>All downloads: <a href="https://ollama.com/download" target="_blank" rel="noopener">ollama.com/download ↗</a></span>
            </div>
        </div>

        <button type="button" onclick="wiz_showRecommendedModels()" class="oib-models-btn">
            <span style="font-size:1.2rem;">⭐</span>
            <span style="flex:1;">
                <strong style="color:#a78bfa;">View recommended models for Kali</strong><br>
                <span style="font-size:0.76rem; color:#94a3b8;">Local models (free, offline) + cloud flagships (no GPU needed)</span>
            </span>
            <span style="color:#a78bfa; font-size:1.2rem;">→</span>
        </button>`;
    } else if (sel === 'ollama_host') {
        html += `<div class="hint" style="margin-top:-4px; margin-bottom:14px; line-height:1.6;">
            <strong style="color:#e2e8f0;">Make sure Ollama is reachable on your network</strong> before continuing:
            <ol style="margin:6px 0 4px 18px; padding:0;">
                <li>On the host machine, set <code style="color:#a78bfa">OLLAMA_HOST=0.0.0.0:11434</code> and restart Ollama (it binds to localhost by default). On Mac with Ollama Desktop: Settings → Network → "Expose Ollama to the network".</li>
                <li>Open port <code style="color:#a78bfa">11434</code> in the host's firewall.</li>
                <li>From this machine, test it: <code style="color:#a78bfa">curl http://&lt;host-ip&gt;:11434/api/tags</code> — you should get a JSON list of models.</li>
            </ol>
            Replace the example above with the host's real LAN IP (e.g. <code>192.168.1.50</code>).
            <div style="margin-top:8px;">Need to install Ollama on the host first? <a href="https://ollama.com/download" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">Download Ollama ↗</a> · Learn more: <a href="https://ollama.com" target="_blank" rel="noopener" style="color:#00d4ff;">ollama.com ↗</a></div>
        </div>`;
    } else if (sel === 'openai') {
        html += `<div class="hint" style="margin-top:-4px; margin-bottom:14px; line-height:1.6;">
            <strong style="color:#e2e8f0;">Need a key?</strong> Sign up at <a href="https://platform.openai.com/signup" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">OpenAI Platform ↗</a>, then create one at <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">platform.openai.com/api-keys ↗</a>. Keys start with <code>sk-</code>.
            <div style="margin-top:6px;">You'll need a few dollars on file. Pay-as-you-go, no subscription. <a href="https://openai.com/api/pricing/" target="_blank" rel="noopener" style="color:#00d4ff;">Pricing ↗</a></div>
        </div>`;
    } else if (sel === 'anthropic') {
        html += `<div class="hint" style="margin-top:-4px; margin-bottom:14px; line-height:1.6;">
            <strong style="color:#e2e8f0;">Need a key?</strong> Sign up at <a href="https://console.anthropic.com/" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">Anthropic Console ↗</a>, then create one under <a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">Settings → API Keys ↗</a>. Keys start with <code>sk-ant-</code>.
            <div style="margin-top:6px;">Pay-as-you-go, no subscription required. <a href="https://www.anthropic.com/pricing" target="_blank" rel="noopener" style="color:#00d4ff;">Pricing ↗</a></div>
        </div>`;
    } else if (sel === 'openrouter') {
        html += `<div class="hint" style="margin-top:-4px; margin-bottom:14px; line-height:1.6;">
            <strong style="color:#e2e8f0;">One key, hundreds of models.</strong> OpenRouter routes to Claude, GPT-4, Gemini, Llama, Mistral, and more — all via one API.
            <div style="margin-top:6px;">Sign up and grab a key at <a href="https://openrouter.ai/keys" target="_blank" rel="noopener" style="color:#a78bfa; font-weight:600;">openrouter.ai/keys ↗</a>. Keys start with <code>sk-or-</code>. Some free models available, paid ones are pay-as-you-go.</div>
            <div style="margin-top:6px;">Browse models: <a href="https://openrouter.ai/models" target="_blank" rel="noopener" style="color:#00d4ff;">openrouter.ai/models ↗</a></div>
        </div>`;
    } else if (sel === 'custom_openai_compatible') {
        html += `<div class="hint" style="margin-top:-4px; margin-bottom:14px; line-height:1.6;">
            <strong style="color:#e2e8f0;">Use any OpenAI-compatible endpoint.</strong> Works with Together AI, Groq, Fireworks, LM Studio, vLLM, llama.cpp server, or any custom inference server that speaks the OpenAI API spec.
            <div style="margin-top:6px;">Set Base URL to the endpoint root (it should end in <code style="color:#a78bfa">/v1</code>). Provide a key if the server requires one — leave blank if not.</div>
        </div>`;
    }

    if (needsKey) {
        html += `<div class="input-group"><label>API key</label><input type="text" id="wiz-api-key" placeholder="${cur.api_key ? '(unchanged if blank)' : 'paste your key'}"><div class="hint">Stored locally only. Never logged.</div></div>`;
    }
    w.innerHTML = html;
    // If we just rendered the ollama_local install block, auto-select the user's OS tab
    if (sel === 'ollama_local') wiz_ollamaDetectOS();
}
if (document.getElementById('wiz-provider')) { wiz_renderProviderFields(); wiz_ollamaDetectOS(); }

async function wiz_step2_submit() {
    const provider = document.getElementById('wiz-provider').value;
    const payload = {
        step: 2, action: 'save',
        data: {
            provider, enabled: true,
            base_url: document.getElementById('wiz-base-url').value,
        }
    };
    const k = document.getElementById('wiz-api-key');
    if (k && k.value !== '') payload.data.api_key = k.value;
    const r = await wiz_post('api/setup_step.php', payload);
    if (r.ok && r.next_step) {
        // Show banner briefly so user sees the result, then navigate
        if (r.validator_result) wiz_showResult('wiz-step2-result', r.validator_result);
        setTimeout(() => { window.location.href = `setup.php?step=${r.next_step}`; }, r.validator_result && !r.validator_result.ok ? 1800 : 600);
    } else {
        wiz_showResult('wiz-step2-result', { ok: false, code: 'unknown', detail: r.error || 'save failed', latency_ms: 0 });
    }
}

// ── Step 3: Messaging ──────────────────────────────────────────────
function wiz_renderChannelFields() {
    const sel = document.getElementById('wiz-channel').value;
    const w = document.getElementById('wiz-channel-fields');
    const msg = WIZ_CFG.messaging || {};
    const cur = msg[sel] || {};
    let html = '';
    if (sel === 'telegram') {
        html = `<div class="input-group"><label>Bot token</label><input type="text" id="wiz-tg-token" placeholder="paste the long token from @BotFather"></div>
                <div class="input-group"><label>Chat ID</label><input type="text" id="wiz-tg-chat" placeholder="9-10 digit number from /getUpdates" value="${cur.chat_id||''}"></div>
                <div class="hint">Need help? Click the guide below for step-by-step instructions.</div>
                <details class="wiz-help">
                    <summary>📖 Show me how to set up Telegram (2 minutes, step by step)</summary>
                    <div class="wiz-help-body">
                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 1 — Make a Telegram bot</div>
                            <div class="wiz-help-step-body">
                                <p>In Telegram, search for <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather ↗</a> and tap <strong>Start</strong>.</p>
                                <p>Send the message <code>/newbot</code></p>
                                <p>It'll ask for two things:</p>
                                <ol>
                                    <li>A <strong>name</strong> for the bot (anything you want, e.g. <em>"My Kali"</em>)</li>
                                    <li>A <strong>username</strong> — must end in <code>bot</code> (e.g. <code>my_kali_bot</code>)</li>
                                </ol>
                                <p>BotFather replies with a long token like:</p>
                                <pre>123456789:ABC-DEF1234ghIkl-zyx57W2v1u123ew11</pre>
                                <p class="wiz-help-action">→ Copy it into the <strong>Bot token</strong> field above.</p>
                            </div>
                        </div>
                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 2 — Find your Chat ID</div>
                            <div class="wiz-help-step-body">
                                <p>Search Telegram for the bot you just made, open it, and tap <strong>Start</strong> (or send any message like "hi").</p>
                                <p>In your browser, paste this URL — <strong>swap in your token</strong>:</p>
                                <pre>https://api.telegram.org/bot<span class="wiz-help-placeholder">YOUR_TOKEN</span>/getUpdates</pre>
                                <p>Look for a number after <code>"chat":{"id":</code> — it'll be 9-10 digits:</p>
                                <pre>"chat":{"id":<span class="wiz-help-highlight">987654321</span>,"first_name":...</pre>
                                <p class="wiz-help-action">→ Copy that number into the <strong>Chat ID</strong> field above.</p>
                                <p class="wiz-help-tip"><strong>If you see <code>"result":[]</code>:</strong> you didn't message the bot yet. Send it any message in Telegram first, then refresh the URL.</p>
                            </div>
                        </div>
                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 3 — Save</div>
                            <div class="wiz-help-step-body">
                                <p>Click <strong>Save &amp; Continue →</strong>. Kali will validate the token with Telegram. If it works, you're done.</p>
                            </div>
                        </div>
                        <div class="wiz-help-warn">🔒 Keep your bot token private. Anyone with it can send messages as your bot. Kali stores it encrypted in <code>secrets.json</code> with strict file permissions.</div>
                    </div>
                </details>`;
    } else if (sel === 'whatsapp') {
        html = `<div class="input-group"><label>Access token</label><input type="text" id="wiz-wa-token" placeholder="EAA... (from Meta dashboard)"></div>
                <div class="input-group"><label>Phone number ID</label><input type="text" id="wiz-wa-phid" value="${cur.phone_number_id||''}" placeholder="numeric ID from WhatsApp setup screen"></div>
                <div class="input-group"><label>Phone number</label><input type="text" id="wiz-wa-phone" value="${cur.phone_number||''}" placeholder="+15551234567"></div>
                <div class="hint">Need help? Click the guide below for step-by-step instructions.</div>
                <details class="wiz-help">
                    <summary>📖 Show me how to set up WhatsApp (10 minutes, step by step)</summary>
                    <div class="wiz-help-body">
                        <p>WhatsApp uses Meta's <strong>WhatsApp Business Platform</strong>. It's free for testing, but requires a Facebook account and more setup than Telegram. If you don't already use WhatsApp daily, just <strong>Skip for now</strong> — Telegram is the easier path.</p>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 1 — Create a Meta developer account</div>
                            <div class="wiz-help-step-body">
                                <p>Go to <a href="https://developers.facebook.com/" target="_blank" rel="noopener">developers.facebook.com ↗</a> and sign in with your Facebook account. If you've never registered as a developer, accept the terms.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 2 — Create a Business app</div>
                            <div class="wiz-help-step-body">
                                <p>Go to <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener">My Apps ↗</a> and click <strong>Create App</strong>.</p>
                                <ol>
                                    <li>App type: <strong>Business</strong></li>
                                    <li>Name: anything (e.g. <em>"Kali Notifications"</em>)</li>
                                    <li>Contact email: your email</li>
                                </ol>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 3 — Add the WhatsApp product</div>
                            <div class="wiz-help-step-body">
                                <p>On your app's dashboard, find <strong>WhatsApp</strong> in the products list and click <strong>Set up</strong>.</p>
                                <p>Meta will provision a test phone number for you automatically. You'll land on the <strong>API Setup</strong> screen.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 4 — Copy three values</div>
                            <div class="wiz-help-step-body">
                                <p>The API Setup screen shows everything you need:</p>
                                <ol>
                                    <li><strong>Temporary access token</strong> — long string starting with <code>EAA...</code></li>
                                    <li><strong>Phone number ID</strong> — the long numeric ID for the test number Meta gave you (NOT the phone number itself)</li>
                                    <li><strong>From</strong> — the actual phone number with country code (e.g. <code>+15551234567</code>)</li>
                                </ol>
                                <p class="wiz-help-action">→ Paste each into the matching field above.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 5 — Add your real phone as a test recipient</div>
                            <div class="wiz-help-step-body">
                                <p>Meta only delivers messages to <strong>verified test numbers</strong> while you're using a temporary token.</p>
                                <p>On the API Setup page, find <strong>To</strong> → <strong>Manage phone number list</strong> → add your real phone number → verify with the SMS code Meta sends you.</p>
                                <p class="wiz-help-tip">Without this step, Kali can send the message but you'll never receive it.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 6 — Save</div>
                            <div class="wiz-help-step-body">
                                <p>Click <strong>Save &amp; Continue →</strong>. Kali validates the token by hitting Meta's Graph API. Green ✓ means you're connected.</p>
                            </div>
                        </div>

                        <div class="wiz-help-warn">⚠️ <strong>The temporary access token expires after 24 hours.</strong> For permanent use, you'll need to create a <strong>System User</strong> in Business Settings → <strong>Generate token</strong> with <code>whatsapp_business_messaging</code> permission. That token doesn't expire. Worth doing once you confirm Kali can reach you.</div>
                    </div>
                </details>`;
    } else if (sel === 'signal') {
        html = `<div class="input-group"><label>Phone number</label><input type="text" id="wiz-sg-phone" value="${cur.phone_number||''}" placeholder="+15551234567"></div>
                <div class="input-group"><label>signal-cli path</label><input type="text" id="wiz-sg-cli" value="${cur.cli_path||'/usr/local/bin/signal-cli'}" placeholder="/usr/local/bin/signal-cli"></div>
                <div class="hint">Need help? Click the guide below for step-by-step instructions.</div>
                <details class="wiz-help">
                    <summary>📖 Show me how to set up Signal (5 minutes, step by step)</summary>
                    <div class="wiz-help-body">
                        <p>Signal uses <strong>signal-cli</strong> — a command-line tool that runs on your machine and registers itself as a Signal device. Most private of the three options, but requires a few terminal commands.</p>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 1 — Install signal-cli</div>
                            <div class="wiz-help-step-body">
                                <p>Download the latest release from <a href="https://github.com/AsamK/signal-cli/releases" target="_blank" rel="noopener">github.com/AsamK/signal-cli/releases ↗</a> (the <code>signal-cli-X.Y.Z.tar.gz</code> file).</p>
                                <p>Extract it and put the <code>signal-cli</code> binary in your PATH:</p>
                                <pre>tar -xzf signal-cli-*.tar.gz
sudo mv signal-cli-*/bin/signal-cli /usr/local/bin/
sudo mv signal-cli-*/lib /usr/local/lib/signal-cli</pre>
                                <p>Verify it's installed:</p>
                                <pre>signal-cli --version</pre>
                                <p class="wiz-help-action">→ Should print a version number like <code>0.13.x</code>.</p>
                                <p class="wiz-help-tip"><strong>Need Java?</strong> signal-cli needs Java 17+. Install with <code>sudo apt install openjdk-17-jre-headless</code> on Debian/Kali, or <code>brew install openjdk@17</code> on macOS.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 2 — Register your phone number</div>
                            <div class="wiz-help-step-body">
                                <p>Pick a phone number Kali will use. <strong>It must be different from the one on your main Signal app</strong> (Signal allows only one primary device per number — see the warning below for workarounds).</p>
                                <p>From your terminal:</p>
                                <pre>signal-cli -u <span class="wiz-help-placeholder">+15551234567</span> register</pre>
                                <p>Signal sends a verification code via SMS or voice call. Enter it with:</p>
                                <pre>signal-cli -u <span class="wiz-help-placeholder">+15551234567</span> verify <span class="wiz-help-placeholder">123456</span></pre>
                                <p class="wiz-help-tip"><strong>Captcha required?</strong> If Signal asks for a captcha, open <a href="https://signalcaptchas.org/registration/generate" target="_blank" rel="noopener">signalcaptchas.org/registration/generate ↗</a>, solve it, copy the resulting URL token, and pass it: <code>signal-cli -u +YOUR_NUMBER register --captcha YOUR_TOKEN</code></p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 3 — Test it works</div>
                            <div class="wiz-help-step-body">
                                <p>Send yourself a test message:</p>
                                <pre>signal-cli -u <span class="wiz-help-placeholder">+15551234567</span> send -m "Hello from Kali" <span class="wiz-help-placeholder">+15559876543</span></pre>
                                <p class="wiz-help-action">→ If your other phone gets the message, you're live.</p>
                            </div>
                        </div>

                        <div class="wiz-help-step">
                            <div class="wiz-help-step-title">🟦 Step 4 — Fill in the fields above</div>
                            <div class="wiz-help-step-body">
                                <p>Use the same phone number you just registered, and the path <code>/usr/local/bin/signal-cli</code> (or wherever you installed it).</p>
                                <p>Click <strong>Save &amp; Continue →</strong>. Kali runs <code>signal-cli --version</code> to confirm it can reach the binary.</p>
                            </div>
                        </div>

                        <div class="wiz-help-warn">⚠️ <strong>Signal limits one primary device per phone number.</strong> If your daily-driver Signal app is on that number, registering signal-cli will kick the app off. Two ways around it:
                            <ul style="margin: 6px 0 0 20px;">
                                <li><strong>Use a separate number</strong> (Google Voice, Twilio, secondary SIM) — cleanest option.</li>
                                <li><strong>Link signal-cli as a secondary device</strong> instead of registering — your phone stays the primary. Run <code>signal-cli link -n "kali"</code> and scan the QR code with your phone's Signal app (Settings → Linked devices).</li>
                            </ul>
                        </div>
                    </div>
                </details>`;
    }
    w.innerHTML = html;
}
if (document.getElementById('wiz-channel')) wiz_renderChannelFields();

async function wiz_step3_submit() {
    const channel = document.getElementById('wiz-channel').value;
    const payload = { step: 3, action: 'save', data: { channel, enabled: true } };
    if (channel === 'telegram') {
        const tk = document.getElementById('wiz-tg-token').value;
        if (tk) payload.data.bot_token = tk;
        payload.data.chat_id = document.getElementById('wiz-tg-chat').value;
    } else if (channel === 'whatsapp') {
        const tk = document.getElementById('wiz-wa-token').value;
        if (tk) payload.data.access_token = tk;
        payload.data.phone_number_id = document.getElementById('wiz-wa-phid').value;
        payload.data.phone_number    = document.getElementById('wiz-wa-phone').value;
    } else if (channel === 'signal') {
        payload.data.phone_number = document.getElementById('wiz-sg-phone').value;
        payload.data.cli_path     = document.getElementById('wiz-sg-cli').value;
    }
    const r = await wiz_post('api/setup_step.php', payload);
    if (r.ok && r.next_step) {
        if (r.validator_result) wiz_showResult('wiz-step3-result', r.validator_result);
        setTimeout(() => { window.location.href = `setup.php?step=${r.next_step}`; }, r.validator_result && !r.validator_result.ok ? 1800 : 600);
    } else {
        wiz_showResult('wiz-step3-result', { ok: false, code: 'unknown', detail: r.error || 'save failed', latency_ms: 0 });
    }
}

// ── Step 4: Optional Services ─────────────────────────────────────
function wiz_renderStep4Fields() {
    const fields = document.getElementById('wiz-step4-fields');
    const opts = document.querySelectorAll('#wiz-svc-list input[type=checkbox]');
    const enabled = Array.from(opts).filter(c => c.checked).map(c => c.dataset.service);
    if (!enabled.length) { fields.style.display = 'none'; return; }
    let html = '';
    enabled.forEach(sid => {
        const cur = (WIZ_CFG.services || {})[sid] || {};
        const placeholders = {
            searxng:      'http://127.0.0.1:8888',
            comfyui:      'http://127.0.0.1:8188',
            whisper_asr:  'http://127.0.0.1:6000',
            piper_tts:    'http://127.0.0.1:5500',
            embeddings:   'http://127.0.0.1:11434',
            agent_browser:'/usr/local/bin/agent-browser',
        };
        const fieldName = (sid === 'agent_browser') ? 'binary_path' : 'base_url';
        html += `<div style="margin-bottom: 10px;">
                   <label style="font-size: 0.8rem; color: #94a3b8;">${sid}</label>
                   <input type="text" id="wiz-svc-${sid}-${fieldName}" placeholder="${placeholders[sid]}" value="${cur[fieldName] || ''}" style="width: 100%; padding: 10px; background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; color: #e2e8f0;">`;
        if (sid === 'embeddings') {
            html += `<input type="text" id="wiz-svc-embeddings-model" placeholder="qwen3-embedding:8b" value="${cur.model || ''}" style="width: 100%; margin-top: 6px; padding: 10px; background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; color: #e2e8f0;">`;
        }
        html += `</div>`;
    });
    fields.innerHTML = html;
    fields.style.display = 'block';
}
document.querySelectorAll('#wiz-svc-list input[type=checkbox]').forEach(c => c.addEventListener('change', wiz_renderStep4Fields));

async function wiz_step4_submit() {
    const opts = document.querySelectorAll('#wiz-svc-list input[type=checkbox]');
    const services = [];
    opts.forEach(c => {
        if (!c.checked) return;
        const sid = c.dataset.service;
        const fieldName = (sid === 'agent_browser') ? 'binary_path' : 'base_url';
        const val = document.getElementById(`wiz-svc-${sid}-${fieldName}`)?.value || '';
        const item = { service: sid, [fieldName]: val };
        if (sid === 'embeddings') {
            item.model = document.getElementById('wiz-svc-embeddings-model')?.value || '';
        }
        services.push(item);
    });
    const r = await wiz_post('api/setup_step.php', { step: 4, action: 'save', data: { services } });
    if (r.ok && r.next_step) {
        window.location.href = `setup.php?step=${r.next_step}`;
    } else {
        wiz_showResult('wiz-step4-result', { ok: false, code: 'unknown', detail: r.error || 'save failed', latency_ms: 0 });
    }
}

// ── Step 5: Finish ────────────────────────────────────────────────
async function wiz_finish() {
    const btn = event && event.target ? event.target.closest('button') : null;
    if (btn) { btn.disabled = true; btn.style.opacity = '0.7'; }

    const r = await wiz_post('api/setup_step.php', { step: 5, action: 'save' });
    if (!r.ok) {
        if (btn) { btn.disabled = false; btn.style.opacity = ''; }
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Setup failed',
                text: r.error || 'unknown error',
                icon: 'error',
                background: '#0f1220',
                customClass: { popup: 'kali-swal-popup', title: 'kali-swal-title', htmlContainer: 'kali-swal-html', confirmButton: 'kali-swal-confirm' }
            });
        } else {
            alert('Setup completion failed: ' + (r.error || 'unknown'));
        }
        return;
    }

    const dest = r.redirect || 'login.php';
    if (typeof Swal !== 'undefined') {
        await Swal.fire({
            title: '🎉 You\'re all set!',
            html: `
                <div style="text-align:left; line-height:1.7; color:#94a3b8;">
                    <p style="margin-bottom:14px; color:#e2e8f0;">Kali is configured and ready.</p>
                    <ul style="list-style:none; padding:0; font-size:0.92rem;">
                        <li style="padding:6px 0 6px 26px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> Admin account created</li>
                        <li style="padding:6px 0 6px 26px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> AI provider connected</li>
                        <li style="padding:6px 0 6px 26px; position:relative;"><span style="position:absolute; left:0; color:#3dd88e;">✓</span> Settings saved</li>
                    </ul>
                    <p style="margin-top:14px; font-size:0.85rem; color:#64748b;">Sign in to start using the dashboard. You can change anything later under Settings.</p>
                </div>
            `,
            confirmButtonText: 'Sign in →',
            background: '#0f1220',
            allowOutsideClick: false,
            customClass: {
                popup: 'kali-swal-popup',
                title: 'kali-swal-title',
                htmlContainer: 'kali-swal-html',
                confirmButton: 'kali-swal-confirm'
            }
        });
    }
    window.location.href = dest;
}
</script>
</body>
</html>
