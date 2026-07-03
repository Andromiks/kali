<?php
/**
 * includes/whats_new_modal.php
 *
 * Shared "What's New" modal — included once by includes/header.php so every
 * page that uses the standard header gets the modal + the click-to-open
 * behavior on the version pill.
 *
 * Pages that have their own custom header (chat_window.php) define their
 * own version pill but call the same global function showWhatsNewModal()
 * exposed below, so behavior stays consistent.
 *
 * To cut a new release: bump the repo-root VERSION file (see version.php).
 * The dashboard version reflects it everywhere. Update this file's
 * KALI_VERSION_HISTORY array with the changelog block for the release, and
 * keep dashboard/CHANGELOG.md in sync as the durable record.
 */
require_once __DIR__ . '/version.php';
?>
<style>
  /* Local dark-theme overrides for SweetAlert — matches kali-swal-popup but
     scoped so it doesn't fight any pages that already define theirs. */
  .kali-whatsnew-popup.kali-whatsnew-popup {
    background: rgba(10, 15, 26, 0.98) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 14px !important;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.5) !important;
    color: #e6edf7 !important;
    font-family: 'Inter', -apple-system, sans-serif !important;
  }
  .kali-whatsnew-popup .swal2-title { color: #e6edf7 !important; font-weight: 600 !important; }
  .kali-whatsnew-popup .swal2-html-container { color: #cbd5e1 !important; font-size: 14px !important; text-align: left !important; }
  .kali-whatsnew-popup code {
    background: rgba(0, 212, 255, 0.10) !important;
    color: #00d4ff !important;
    padding: 2px 8px !important;
    border-radius: 4px !important;
    font-size: 0.85rem !important;
  }
  .kali-whatsnew-popup .swal2-confirm {
    background: linear-gradient(135deg, #00d4ff, #0078a3) !important;
    color: #04141a !important;
    font-weight: 600 !important;
    border-radius: 8px !important;
  }
  .kali-whatsnew-popup .swal2-close { color: #94a3b8 !important; }
  .kali-whatsnew-popup .swal2-close:hover { color: #e6edf7 !important; }

  /* ── Update-available indicator on version pill ───────────── */
  .has-update {
    position: relative;
    opacity: 1 !important;
    color: #3dd88e !important;
  }
  .has-update::after {
    content: '';
    position: absolute;
    top: -2px;
    right: -8px;
    width: 8px;
    height: 8px;
    background: #ff7a87;
    border: 2px solid rgba(10, 15, 26, 0.98);
    border-radius: 50%;
    box-shadow: 0 0 8px rgba(255,122,135,0.6);
    animation: kaliUpdatePulse 2.4s ease-in-out infinite;
  }
  @keyframes kaliUpdatePulse {
    0%, 100% { opacity: 1;   transform: scale(1); }
    50%      { opacity: 0.6; transform: scale(1.2); }
  }

  /* ── Update banner inside the What's New modal ────────────── */
  .kali-update-banner {
    margin-bottom: 16px;
    padding: 14px 16px;
    background: linear-gradient(135deg, rgba(61,216,142,0.10), rgba(0,212,255,0.06));
    border: 1px solid rgba(61,216,142,0.35);
    border-radius: 10px;
  }
  .kub-header {
    display: flex;
    align-items: baseline;
    gap: 10px;
    margin-bottom: 8px;
    flex-wrap: wrap;
  }
  .kub-badge {
    background: rgba(61,216,142,0.2);
    color: #3dd88e;
    padding: 3px 10px;
    border-radius: 12px;
    font-size: 0.76rem;
    font-weight: 600;
  }
  .kub-vs { color: #e6edf7; font-size: 0.9rem; }
  .kub-vs .kub-new { color: #3dd88e; font-weight: 700; }
  .kub-date { color: #94a3b8; font-size: 0.76rem; margin-left: auto; }
  .kub-notes {
    margin: 6px 0 12px;
    padding: 8px 10px;
    background: rgba(0,0,0,0.25);
    border-left: 2px solid rgba(61,216,142,0.4);
    border-radius: 4px;
    font-size: 0.8rem;
    color: #cbd5e1;
    max-height: 120px;
    overflow-y: auto;
    white-space: pre-wrap;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    line-height: 1.5;
  }
  .kub-tabs {
    display: flex;
    gap: 2px;
    margin: 10px 0 0;
    border-bottom: 1px solid rgba(255,255,255,0.08);
  }
  .kub-tab {
    background: none;
    border: none;
    color: #94a3b8;
    padding: 7px 12px;
    font-size: 0.82rem;
    cursor: pointer;
    border-bottom: 2px solid transparent;
    transition: all 0.15s;
    outline: none;
  }
  .kub-tab:hover { color: #e2e8f0; }
  .kub-tab.active { color: #3dd88e; border-bottom-color: #3dd88e; }
  .kub-cmd {
    display: none;
    margin: 10px 0 0;
    padding: 10px 12px;
    background: rgba(0,0,0,0.4);
    border: 1px solid rgba(61,216,142,0.25);
    border-radius: 6px;
    color: #3dd88e !important;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 0.8rem;
    white-space: pre-wrap;
    cursor: pointer;
    line-height: 1.55;
    user-select: all;
    transition: all 0.15s;
  }
  .kub-cmd.active { display: block; }
  .kub-cmd:hover  { border-color: rgba(61,216,142,0.55); background: rgba(0,0,0,0.55); }
  .kub-footer {
    display: flex;
    gap: 12px;
    align-items: center;
    margin-top: 12px;
    font-size: 0.78rem;
    flex-wrap: wrap;
  }
  .kub-footer a { color: #00d4ff; text-decoration: none; font-weight: 500; }
  .kub-footer a:hover { text-decoration: underline; }
  .kub-dismiss {
    margin-left: auto;
    background: none;
    border: 1px solid rgba(255,122,135,0.4);
    color: #ff7a87;
    padding: 4px 10px;
    border-radius: 6px;
    font-size: 0.72rem;
    cursor: pointer;
    transition: all 0.15s;
  }
  .kub-dismiss:hover {
    background: rgba(255,122,135,0.1);
    border-color: rgba(255,122,135,0.7);
  }

  /* ─── Reusable instant tooltip — any element with data-hint="..." ───
     Lighter, faster, dark-themed. Use data-hint-pos="top|bottom|left|right"
     to override the default (top). Replaces slow native browser tooltips. */
  [data-hint] { position: relative; }
  [data-hint]::before, [data-hint]::after {
    position: absolute;
    pointer-events: none;
    opacity: 0;
    transition: opacity .12s ease, transform .12s ease;
    z-index: 9999;
  }
  [data-hint]::before {
    content: attr(data-hint);
    bottom: calc(100% + 10px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    background: rgba(10, 15, 26, 0.97);
    color: #e6edf7;
    border: 1px solid rgba(0, 212, 255, 0.30);
    border-radius: 8px;
    padding: 8px 12px;
    font-size: 12px;
    font-weight: 500;
    line-height: 1.45;
    font-family: 'Inter', -apple-system, sans-serif;
    white-space: pre;
    max-width: 320px;
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.6), 0 0 0 1px rgba(0, 0, 0, 0.4);
    text-align: left;
  }
  [data-hint]::after {
    content: '';
    bottom: calc(100% + 4px);
    left: 50%;
    transform: translateX(-50%) translateY(4px);
    border: 6px solid transparent;
    border-top-color: rgba(0, 212, 255, 0.30);
  }
  [data-hint]:hover::before, [data-hint]:hover::after,
  [data-hint]:focus::before, [data-hint]:focus::after {
    opacity: 1;
    transform: translateX(-50%) translateY(0);
  }
  /* Bottom variant — for elements at the very top of the page */
  [data-hint][data-hint-pos="bottom"]::before {
    bottom: auto;
    top: calc(100% + 10px);
    transform: translateX(-50%) translateY(-4px);
  }
  [data-hint][data-hint-pos="bottom"]::after {
    bottom: auto;
    top: calc(100% + 4px);
    transform: translateX(-50%) translateY(-4px);
    border-top-color: transparent;
    border-bottom-color: rgba(0, 212, 255, 0.30);
  }
  [data-hint][data-hint-pos="bottom"]:hover::before,
  [data-hint][data-hint-pos="bottom"]:hover::after {
    transform: translateX(-50%) translateY(0);
  }
  /* Left variant */
  [data-hint][data-hint-pos="left"]::before {
    bottom: auto; top: 50%;
    left: auto; right: calc(100% + 10px);
    transform: translateY(-50%) translateX(4px);
  }
  [data-hint][data-hint-pos="left"]::after {
    bottom: auto; top: 50%;
    left: auto; right: calc(100% + 4px);
    transform: translateY(-50%) translateX(4px);
    border-top-color: transparent;
    border-left-color: rgba(0, 212, 255, 0.30);
  }
  [data-hint][data-hint-pos="left"]:hover::before,
  [data-hint][data-hint-pos="left"]:hover::after {
    transform: translateY(-50%) translateX(0);
  }
</style>
<script>
(function() {
  // Version comes from the repo-root VERSION file via includes/version.php.
  // To cut a new release: edit VERSION at the repo root. The pill in the
  // topbar, this modal, the login footer, and the chat sidebar all update
  // from that one file.
  window.KALI_DASHBOARD_VERSION      = <?= json_encode(KALI_VERSION_DISPLAY) ?>;
  window.KALI_DASHBOARD_VERSION_DATE = 'July 3, 2026';

  // Version history — newest first. Each entry is rendered as a
  // collapsible card in the "Previous versions" section of the modal.
  // When shipping a new version, MOVE the current top section to the
  // history array and write a fresh "what's new" block at the top of
  // showWhatsNewModal() below.
  window.KALI_VERSION_HISTORY = [
    {
      version: 'v10.7.4', date: 'June 1, 2026',
      title: 'Kali Coach + Animated Orb + 9-Layer Attribution',
      bullets: [
        '✨ Kali Coach — click the orb or 💡 Tip badge for a context-aware coaching popup',
        '🌀 Animated welcome orb (Web Animations API) — 3 counter-rotating rings + particle burst',
        '🧩 4-pillar feature cards on welcome screen',
        '🔑 9-layer Andromiks attribution system + verify-provenance.sh',
        '🎨 Login redesign, home polish, in-app help center, password-reset CLI',
      ],
    },
    {
      version: 'v10.7.3', date: 'May 31, 2026',
      title: 'Major PII Scrub + Template/Override Pattern + Attribution',
      bullets: [
        '🔥 Fresh-install PII leak discovered and fixed — 52 personal-data files wiped from publish source',
        '📄 Template + override pattern for vow-protected identity files (.example.md versions)',
        '🧹 Massive package-for-test.sh exclude expansion + expanded PII scanner',
        '👤 Wizard-driven user display name flows into system prompt',
      ],
    },
    {
      version: 'v10.7.2', date: 'May 24, 2026',
      title: 'Telegram End-to-End on Fresh Installs',
      bullets: [
        '📨 Three layered bugs fixed — kali_message.py reading wrong config path, kali_settings.py hardcoded paths, kali wrapper looking at non-existent dir',
        '📂 IDENTITY_CORE.md path-relative sweep (49 rewrites) — every $KALI_WORKSPACE reference replaces hardcoded paths',
        '🛡️ Strict messaging rules for small models — explicit "ONE [CMD] block per send, then STOP" with error→message lookup table',
        '🔒 PII scrub from IDENTITY_CORE.md (chat ID + email)',
        '📖 Step-by-step Telegram/WhatsApp/Signal help guides in setup wizard + Settings → Messaging',
        '✅ Verified end-to-end: real bot → wizard → Kali sends message → phone buzzes',
      ],
    },
    {
      version: 'v10.7.1', date: 'May 23, 2026',
      title: 'Test-VM Hardening: [LEARN] Pipeline + Path-Relative I/O',
      bullets: [
        '📘 Live [LEARN] pipeline now works on fresh installs — three hidden bugs were silently breaking it on installs ≠ Master\'s dev box',
        '🧬 Idempotent DB schema upgrades — ensureMemoryDb() always runs CREATE TABLE IF NOT EXISTS so schema grows with code',
        '🛡️ Belt-and-suspenders inline schema in api/learn_lesson.php',
        '✨ Naming modal copy: gender-neutral, first-person ("What should you call me?")',
        '📂 Path-relative I/O across chat pipeline (chat2.php, kali_context_retriever.php, config.php, includes/db.php, learn_lesson.php, ai_system_status.php)',
      ],
    },
    {
      version: 'v10.7.0', date: 'May 17, 2026',
      title: 'GitHub-Publishable Onboarding (45/45 tasks across 9 waves)',
      bullets: [
        '⚙️ Settings_Manager + CSRF foundation — settings.json + secrets.json split, atomic writes, mode 0600 secrets, mask round-trip',
        '🔬 Probes module — universal HTTP helper with SSRF guard, provider/channel/service probes',
        '🎨 5 new Settings tabs — Search & Web, AI Providers, Messaging, Services, Security',
        '🧙 First-run setup wizard at /setup.php — 5-step flow with inline probes',
        '🩺 System Health page — parallel probes, color-coded status',
        '🐍 Python settings reader — kali_settings.py with convenience accessors',
        '🔧 Migration sweep — 18 Python + 12 PHP files migrated to settings-driven hosts',
        '✅ Verification scripts — vow-untouched + no-hardcoded-literals checks',
      ],
    },
    {
      version: 'v10.6.0', date: 'May 16, 2026',
      title: 'Wave 4 — Skill Compiler + Project Executor + Proactive Companion',
      bullets: [
        '🧠 Skill compiler — DSPy-style optimizer for SKILL.md files. Weekly Sun 04:30. Skips Pocock external skills.',
        '📁 Multi-day project executor — graduates user goals (mentions ≥3) into projects with checkpoints. Auto-pauses at 14d idle.',
        '💬 Proactive companion — decides when to reach out. Stays silent on quiet hours / inbox overload / irritated tone / 90-min rate limit. Tone-aligned phrasing.',
        'New tables: kali_skill_versions, kali_skill_evals, kali_projects, kali_project_checkpoints, kali_companion_decisions',
        '4 new crons: Kali_Skill_Compiler (Sun 04:30), Kali_Project_Propose (12h), Kali_Project_Advance (8h), Kali_Proactive_Companion (2h)',
        'Live: project #1 graduated from "get better at network scanning" goal',
      ],
    },
    {
      version: 'v10.5.0', date: 'May 16, 2026',
      title: 'Wave 3 — Curiosity + Practice + User Goals + Inner Committee',
      bullets: [
        '🌱 Curiosity engine — picks topic, SearXNG + agent-browser deep research, scores 0-10, surfaces score-8+ to inbox. Cron every 4h, skips quiet hours.',
        '🎯 Practice scheduler now actually fires — cron had empty message, fixed. Added exercise sets for 5 missing domains (database, system_admin, general, web_research, coding).',
        '📌 Long-horizon user goals — extracts "I want to / plan to / should / need to..." patterns from messages. Daily advance picks one small action per goal. Cron every 6h.',
        '🏛️ Inner committee — Skeptic + Pragmatist + Guardian deliberate before irreversible decisions. Hard-overrides on Guardian VOW_VIOLATION / LOCKDOWN_VIOLATION and Skeptic RISK_CRITICAL.',
        'Live extract: 1 real goal captured ("get better at network scanning"), 5 reinforced from message history.',
      ],
    },
    {
      version: 'v10.4.0', date: 'May 16, 2026',
      title: 'Wave 2 — Hybrid Memory + User Model + Dream→Action + Safe Auto-Exec',
      bullets: [
        '🔍 Hybrid memory recall (FTS5 + qwen3-embedding:8b semantic) — solves paraphrase failures',
        '📚 User model on real cron — Sunday 03:13, drift logged to history table',
        '💭 Dream → action pipeline — score 0-10, score-7+ becomes enhancement_proposal',
        '⚙️ Safe proposal auto-executor with self-mod gate enforcement',
        'Bugs fixed: column-name typo in user_modeler (silently failing since April), kali_proactive_inbox priority column',
        'Backfill: 110 dreams scored, 19 actionable, 19 new proposals',
      ],
    },
    {
      version: 'v10.3.0', date: 'May 16, 2026',
      title: 'Pocock Skills Integration + Skill Creator Upgrade',
      bullets: [
        '🛠️ 5 hand-picked Pocock skills symlinked into workspace/skills/external/pocock/',
        '🎯 Skill creator now generates Pocock-format SKILL.md (frontmatter, "Use when [trigger]", 100-line ceiling)',
        '📚 IDENTITY_CORE.md updated with External Skills Reference section (procedural, not identity)',
      ],
    },
    {
      version: 'v10.2.0', date: 'May 16, 2026',
      title: 'Wave 1 — Continuous Learning + Runtime Guards + Polish',
      bullets: [
        '🧠 Continuous learning loop — every 6 turns / 5 min, background review writes lessons + preferences + guards',
        '🛡️ Runtime guards — 45+ command guards intercept every [CMD] before exec on chat_window and Telegram',
        '🎯 Skill creator unlocked — session_id propagation fixes the 1-skill-in-9207-tasks bug',
        '🔐 Self-mod scope dial — Settings → Evolution → top card. Three tiers (Narrow / Medium / Wide)',
        '🌐 Browser widget — single-instance + auto-load + history strip',
        '⚡ Live model badge in header — pulses purple per token',
        '📊 Session token total — running sum next to message count',
        '🎯 Smart model helper — data-driven recommendations from Ollama metadata; cloud profiles; revert button',
        '📋 What\'s New modal — ❓ help icon in footer + clickable version pill',
      ],
    },
    {
      version: 'v10.1.0', date: 'May 3, 2026',
      title: 'Kali Coding Page',
      bullets: [
        '💻 NEW: dedicated IDE-like coding environment at coding.php with Monaco editor',
        'Four-panel layout: file tree / editor / Kali coding chat / terminal',
        'Strict project path enforcement — Kali is locked to project folder',
        'Three new SQL tables for coding session isolation',
        'File System Access API for local folder editing',
      ],
    },
    {
      version: 'v10.0.0', date: 'May 2, 2026',
      title: 'Metacognition Engine + Dashboard Overhaul + Auth System',
      bullets: [
        'Metacognition engine — Synthesizer, LessonEnforcer, PracticeScheduler, GoalTracker',
        'Command guards table created (45+ guards seeded from existing lessons)',
        'Dashboard overhaul — header restructure, kali_home redesign',
        'Auth system — login.php with config.php session management',
      ],
    },
    {
      version: 'v9.1.0', date: 'May 1, 2026',
      title: 'Chain Step Fix + Vision Browser + Stop Button',
      bullets: [
        'Tool chain loop fix — pinned ORIGINAL_TASK at start + end of follow-up prompts',
        'Vision-enabled browser snapshots — automatic VLM analysis of screenshots',
        '⏹ Stop button — abort streaming + kill server-side commands mid-chain',
      ],
    },
    {
      version: 'v9.0.2', date: 'Apr 29, 2026',
      title: 'Image Analysis Fix + Model Help System',
      bullets: [
        'Fixed image_analysis routing to actual vision model (was qwen3-coder by mistake)',
        'Smart fallback when task routing fails — explicit "couldn\'t process image" message',
        '? help icons on all 8 model selectors with recommendations',
      ],
    },
    {
      version: 'v9.0.1', date: 'Apr 28, 2026',
      title: 'Smart Auto-Scroll',
      bullets: [
        'Chat no longer yanks view to bottom while user reads earlier messages',
        '_userScrolledUp flag with 80px threshold; auto-scroll re-engages when user returns to bottom',
      ],
    },
  ];

  window.showWhatsNewModal = function() {
    if (typeof Swal === 'undefined') {
      window.open('CHANGELOG.md', '_blank');
      return;
    }

    // Build version history HTML (collapsed by default — click to expand)
    const historyHtml = window.KALI_VERSION_HISTORY.map(function(v, idx) {
      const bullets = v.bullets.map(function(b) {
        return '<li style="margin-bottom:3px;color:#cbd5e1;font-size:0.82rem;">' + b + '</li>';
      }).join('');
      return ''
        + '<details style="margin-bottom:6px;background:rgba(255,255,255,0.025);border:1px solid rgba(255,255,255,0.06);border-radius:6px;padding:8px 12px;">'
        +   '<summary style="cursor:pointer;color:#e6edf7;font-size:0.86rem;outline:none;list-style:none;display:flex;align-items:center;gap:8px;">'
        +     '<span style="color:#94a3b8;font-family:\'JetBrains Mono\',monospace;font-size:0.78rem;">' + v.version + '</span>'
        +     '<span style="color:#94a3b8;font-size:0.74rem;">' + v.date + '</span>'
        +     '<span>' + v.title + '</span>'
        +   '</summary>'
        +   '<ul style="margin:8px 0 4px 0;padding-left:20px;line-height:1.5;">' + bullets + '</ul>'
        + '</details>';
    }).join('');

    // If GitHub says there's a newer release, this returns a banner HTML block
    // (with "How to update" tabs + release notes). Otherwise it returns ''.
    const updateBanner = (window.__kaliRenderUpdateBanner ? window.__kaliRenderUpdateBanner() : '');

    const html = `
      <div style="text-align:left;font-size:0.9rem;line-height:1.55;color:#cbd5e1;">
        ${updateBanner}
        <div style="margin-bottom:14px;padding:10px 12px;background:rgba(0,212,255,0.05);border:1px solid rgba(0,212,255,0.22);border-radius:8px;">
          <strong style="color:#e6edf7;">Kali Dashboard ${window.KALI_DASHBOARD_VERSION}</strong>
          <span style="color:#94a3b8;font-size:0.78rem;margin-left:6px;">${window.KALI_DASHBOARD_VERSION_DATE}</span>
        </div>

        <div style="margin-bottom:14px;">
          <strong style="color:#e6edf7;">🐳 Kali Linux Docker — The New Default</strong>
          <p style="margin:4px 0 0 0;">Kali now runs in a real Kali Linux container. The Dockerfile is based on <code>kalilinux/kali-rolling</code>, ships PHP, Python, sqlite, plus core networking utilities. The full Kali APT repo is one <code>apt install</code> away from any of the 600+ Kali security tools. Default image stays lean (~500 MB); power users add nmap, hashcat, sqlmap, maigret, etc. on demand. Same image runs identically on Linux, Mac, and Windows-via-Docker-Desktop.</p>
        </div>

        <div style="margin-bottom:14px;">
          <strong style="color:#e6edf7;">🪟 Windows Native — Removed</strong>
          <p style="margin:4px 0 0 0;">Kali's <code>[CMD]</code> execution path, security toolchain, and autonomous daemons all expect Linux. Maintaining a parallel Windows-native install was creating a degraded experience and constant friction (php.ini, cacert.pem, line endings, shell incompatibility). <strong>Windows users now use Docker Desktop</strong> — same Kali Linux experience, no compromises. The old start.bat / start.ps1 / Install_Kali.bat scripts have been retired.</p>
        </div>

        <div style="margin-bottom:14px;">
          <strong style="color:#e6edf7;">📚 HowToInstall.md Rewritten</strong>
          <p style="margin:4px 0 0 0;">Two clean paths: Docker (recommended for everyone) and Linux native (for Kali / Debian / Ubuntu users on bare metal). Step-by-step install, AI provider table, troubleshooting, update / uninstall instructions. No more Windows-native maze.</p>
        </div>

        <div style="margin-bottom:14px;">
          <strong style="color:#e6edf7;">🧹 Persistent Volume Architecture</strong>
          <p style="margin:4px 0 0 0;">All runtime data (login DB, settings, secrets, chat sessions, logs, memory) persists in one Docker volume <code>kali_data</code>. Survives container rebuilds, image upgrades, and <code>docker compose down</code>. Wipe everything with <code>docker compose down -v</code>. The image itself stays stateless and disposable.</p>
        </div>

        <div style="margin-bottom:14px;padding:10px 12px;background:rgba(167,139,250,0.06);border:1px solid rgba(167,139,250,0.25);border-radius:8px;">
          <strong style="color:#c4b5fd;">📊 Key files:</strong>
          <ul style="margin:6px 0 0 0;padding-left:20px;font-size:0.83rem;line-height:1.55;color:#cbd5e1;">
            <li><code>Dockerfile</code> — NEW base: <code>kalilinux/kali-rolling</code></li>
            <li><code>docker-compose.yml</code> — single <code>kali_data</code> persistent volume + host.docker.internal mapping</li>
            <li><code>docker/entrypoint.sh</code> — symlinks runtime files into <code>/data</code></li>
            <li><code>HowToInstall.md</code> — rewritten for Docker + Linux native</li>
            <li><code>scripts/package-for-test.sh</code> — excludes <code>_archive/</code></li>
            <li><code>_archive/</code> — old Windows scripts (kept for reference, not shipped)</li>
          </ul>
        </div>

        <hr style="border:none;border-top:1px solid rgba(255,255,255,0.08);margin:18px 0;">

        <details>
          <summary style="cursor:pointer;color:#c4b5fd;font-weight:600;font-size:0.9rem;outline:none;list-style:none;">
            ▸ Previous versions (${window.KALI_VERSION_HISTORY.length})
          </summary>
          <div style="margin-top:10px;">
            ${historyHtml}
          </div>
        </details>

        <div style="margin-top:18px;padding:10px 12px;background:rgba(167,139,250,0.06);border:1px solid rgba(167,139,250,0.25);border-radius:8px;">
          <strong style="color:#c4b5fd;">Status bar legend (chat_window footer):</strong>
          <div style="margin-top:6px;font-family:'JetBrains Mono',monospace;font-size:0.78rem;color:#94a3b8;line-height:1.7;">
            <div><span style="color:#00d4ff;">Local / Host PC / Cloud</span> — which Ollama backend is in use</div>
            <div><span style="color:#00d4ff;">model name</span> — currently configured default model</div>
            <div><span style="color:#3dd88e;">Autonomous</span> — Kali's daemon is running</div>
            <div><span style="color:#c4b5fd;">🧠 N tok · X tok/s</span> — last reply's token count + rate</div>
            <div><span style="color:#94a3b8;">N ctx</span> — context window in tokens</div>
            <div>
              <span style="color:#3dd88e;">Healthy</span> /
              <span style="color:#fbbf24;">Slow</span> /
              <span style="color:#ff7a87;">Offline</span>
              — backend connection status (probed every 30s)
            </div>
          </div>
        </div>

        <div style="margin-top:14px;padding:10px 12px;background:rgba(255,255,255,0.03);border:1px solid rgba(255,255,255,0.08);border-radius:8px;font-size:0.78rem;color:#94a3b8;">
          Full version history: <a href="CHANGELOG.md" target="_blank" style="color:#00d4ff;text-decoration:none;">CHANGELOG.md</a>
        </div>
      </div>`;

    Swal.fire({
      title: '✨ What\'s New',
      html: html,
      width: 660,
      confirmButtonText: 'Got it',
      showCloseButton: true,
      customClass: { popup: 'kali-whatsnew-popup' },
    });
  };

  // ── Update-check integration ────────────────────────────────
  // On every page load, ask api/check_updates.php whether GitHub has a
  // newer release. If yes, add a red dot to the version pill and enable
  // an "update available" banner at the top of the What's New modal.
  // The backend caches the GitHub API response for 24h, so this fetch is
  // essentially free from the second call onward.
  //
  // Fails silently — a transient network issue should never show a red
  // banner or console error to a normal user.
  async function kali_checkForUpdates() {
    try {
      const r = await fetch('api/check_updates.php', { credentials: 'same-origin' });
      if (!r.ok) return;
      const data = await r.json();
      if (!data || !data.ok || !data.is_newer) return;

      // Honor per-version dismissal
      const dismissed = (localStorage.getItem('kali_update_dismissed_until') || '').trim();
      if (dismissed === data.latest) return;

      window.KALI_UPDATE_INFO = data;

      // Red dot on every version pill in the page
      document.querySelectorAll('#globalVersion, .topbar-version, #cwVersion').forEach(function(el) {
        el.classList.add('has-update');
        el.title = 'Update available: ' + data.latest + ' — click for details';
      });
    } catch (e) { /* silent */ }
  }

  // Escape user-facing text before injecting into modal HTML
  function _kaliEsc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }

  // Called from showWhatsNewModal(). Returns the update banner HTML if an
  // update is available, or an empty string when there's nothing to show.
  window.__kaliRenderUpdateBanner = function() {
    var u = window.KALI_UPDATE_INFO;
    if (!u || !u.is_newer) return '';

    var notes = (u.release_notes || '').trim();
    if (!notes) notes = 'A new release is available. See the GitHub page for full notes.';
    if (notes.length > 380) notes = notes.slice(0, 380).trim() + '…';

    var ago = '';
    if (u.published_at) {
      try {
        var d = new Date(u.published_at);
        var days = Math.max(0, Math.floor((Date.now() - d.getTime()) / 86400000));
        ago = days === 0 ? 'today' :
              days === 1 ? '1 day ago' :
              days < 30  ? days + ' days ago' :
                           d.toLocaleDateString();
      } catch (e) {}
    }

    var htmlUrl = _kaliEsc(u.html_url);
    return ''
      + '<div class="kali-update-banner">'
      +   '<div class="kub-header">'
      +     '<span class="kub-badge">🎉 Update available</span>'
      +     '<span class="kub-vs">' + _kaliEsc(u.current) + ' → '
      +       '<span class="kub-new">' + _kaliEsc(u.latest) + '</span></span>'
      +     (ago ? '<span class="kub-date">' + _kaliEsc(ago) + '</span>' : '')
      +   '</div>'
      +   '<div class="kub-notes">' + _kaliEsc(notes) + '</div>'
      +   '<div class="kub-tabs">'
      +     '<button type="button" class="kub-tab active" data-method="docker"  onclick="kali_updateShowTab(event,\'docker\')">🐳 Docker</button>'
      +     '<button type="button" class="kub-tab"        data-method="git"     onclick="kali_updateShowTab(event,\'git\')">🐧 git clone</button>'
      +     '<button type="button" class="kub-tab"        data-method="tarball" onclick="kali_updateShowTab(event,\'tarball\')">📦 Tarball</button>'
      +   '</div>'
      +   '<code class="kub-cmd active" data-method="docker" onclick="kali_updateCopy(this)" title="Click to copy">'
      +     'git pull &amp;&amp; docker compose up -d --build'
      +   '</code>'
      +   '<code class="kub-cmd" data-method="git" onclick="kali_updateCopy(this)" title="Click to copy">'
      +     'git pull\n# then restart your php -S 127.0.0.1:8081 (Ctrl+C, up-arrow, Enter)'
      +   '</code>'
      +   '<code class="kub-cmd" data-method="tarball" onclick="kali_updateCopy(this)" title="Click to copy">'
      +     '# 1. Download the latest tarball from\n#    ' + htmlUrl + '\n'
      +     '# 2. Extract on top of your existing kali/ folder\n'
      +     '# 3. Restart ./start.sh'
      +   '</code>'
      +   '<div class="kub-footer">'
      +     '<a href="' + htmlUrl + '" target="_blank" rel="noopener">View release on GitHub ↗</a>'
      +     '<button type="button" class="kub-dismiss" onclick="kali_updateDismiss(\'' + _kaliEsc(u.latest) + '\')">Dismiss until next version</button>'
      +   '</div>'
      + '</div>';
  };

  window.kali_updateShowTab = function(ev, method) {
    if (ev && ev.preventDefault) ev.preventDefault();
    document.querySelectorAll('.kub-tab').forEach(function(b) {
      b.classList.toggle('active', b.dataset.method === method);
    });
    document.querySelectorAll('.kub-cmd').forEach(function(c) {
      c.classList.toggle('active', c.dataset.method === method);
    });
  };

  window.kali_updateCopy = function(el) {
    var cmd = el.textContent.trim();
    if (!navigator.clipboard) return;
    navigator.clipboard.writeText(cmd).then(function() {
      el.style.borderColor = 'rgba(226, 232, 240, 0.5)';
      el.style.background  = 'rgba(226, 232, 240, 0.05)';
      setTimeout(function() {
        el.style.borderColor = '';
        el.style.background  = '';
      }, 900);
    });
  };

  window.kali_updateDismiss = function(version) {
    try { localStorage.setItem('kali_update_dismissed_until', version); } catch (e) {}
    document.querySelectorAll('.has-update').forEach(function(el) {
      el.classList.remove('has-update');
      el.title = "Click for what's new — built by Andromiks";
    });
    if (window.Swal && window.Swal.close) window.Swal.close();
  };

  // Auto-wire any element with id="globalVersion" or class="topbar-version"
  // so every page that uses the shared header gets the click handler for free.
  document.addEventListener('DOMContentLoaded', function() {
    var pills = document.querySelectorAll('#globalVersion, .topbar-version, #cwVersion');
    pills.forEach(function(el) {
      if (el.dataset.whatsnewBound === '1') return;
      el.dataset.whatsnewBound = '1';
      el.style.cursor = 'pointer';
      el.addEventListener('click', function(e) {
        e.preventDefault();
        window.showWhatsNewModal();
      });
    });

    // Kick off the async GitHub check. Result populates window.KALI_UPDATE_INFO
    // and, if there's a newer release, adds a red dot to the version pill.
    kali_checkForUpdates();
  });
})();
</script>
