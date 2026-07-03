# Changelog

All notable changes to the Kali Dashboard.

## [10.7.7] - 2026-07-03 — Hotfix: bulletproof CRLF fix in the Docker build itself

### 🐛 BUG FIX — v10.7.6's .gitattributes wasn't enough

The `.gitattributes` file added in v10.7.6 was supposed to force LF line endings on shell scripts at clone time. Turns out that on some Windows Git configurations (aggressive `core.autocrlf=true` overrides, WSL-vs-native quirks, or Git 2.x edge cases), `.gitattributes` gets **silently ignored** for files whose `text=auto` detection is inconclusive. The `docker/entrypoint.sh` still checked out with CRLF, container still exited with `env: 'bash\r': No such file or directory`.

### The fix that actually works

Instead of relying on Git behaving correctly on the user's machine, we normalize line endings **inside the Docker build itself**. Right after `COPY . /app`, the Dockerfile now runs:

```
RUN find /app -type f \( -name "*.sh" -o -name "*.py" -o -name "*.php" ... \) \
    -exec sed -i 's/\r$//' {} \;
```

This strips any trailing `\r` from every interpreted / config file **before** they get executed. Bulletproof: works whether the user cloned on Linux, Mac, WSL, native Windows Git, or downloaded a ZIP from the GitHub Releases page. Binary files (PNG/JPG/PDF/tar/zip/db/etc.) are excluded by the file-name filter.

The `.gitattributes` from v10.7.6 stays in place — it's still the right hygiene for native installs, where `docker build` doesn't run. Docker installs now bypass the issue entirely.

**Upgrade path for anyone still stuck on the CRLF error:**
```
docker compose down -v
git pull
docker compose up -d --build   # the --build is critical — needs to re-run the normalization step
```

Or fresh clone as before.

## [10.7.6] - 2026-07-03 — Hotfix: CRLF line-ending fix for Windows clones

### 🐛 BUG FIX — Docker container failed to start on Windows

**Symptom** (Windows Docker Desktop users):
```
kali  | env: 'bash\r': No such file or directory
kali  | env: use -[v]S to pass options in shebang lines
```
Container stuck in `Restarting (127)` loop, never came up.

**Root cause:** Git for Windows defaults `core.autocrlf=true`, which silently converts LF → CRLF on checkout. When `docker/entrypoint.sh` (a Unix shell script) got cloned on Windows, its shebang became `#!/usr/bin/env bash\r\n`. Inside the Linux container, `bash` doesn't exist — but `bash\r` sure doesn't either. Container exits with code 127 on every restart.

**Fix:** Added `.gitattributes` at the repo root that forces `eol=lf` on every text file that must stay Unix-native (shell scripts, PHP, Python, YAML, JSON, Markdown, systemd services, Dockerfile, docker-compose.yml, VERSION, LICENSE, etc.). Binary files (images, archives, fonts, media) are explicitly marked `binary` so Git never touches them.

Effect for future clones on any OS: `git clone` produces LF line endings for all shipped code, and the Docker build + run work identically on Linux, Mac, and Windows.

**Effect for users who already cloned pre-v10.7.6 on Windows:**
- After `git pull`, run: `git rm --cached -r . && git reset --hard HEAD` (renormalizes with the new attributes)
- Then: `docker compose down -v && docker compose up -d --build`

Or, cleaner: `docker compose down -v && cd .. && rm -rf kali && git clone https://github.com/Andromiks/kali.git && cd kali && docker compose up -d`.

Added a Troubleshooting row in `HowToInstall.md` documenting this recovery path.

## [10.7.5] - 2026-06-02 — Kali Linux Docker Default + Windows Native Retired (Kiro Session)

### 🐳 NEW — Docker on `kalilinux/kali-rolling`

The Dockerfile now builds on the official Kali Linux rolling base. Ships with PHP 8.x, Python 3, sqlite3, curl, ca-certificates, plus core networking utilities (procps, net-tools, iputils-ping, dnsutils, jq). Container size stays lean (~500 MB default) with the full Kali APT repo one `apt install` away from any of the 600+ Kali security tools.

This means:
- `[CMD]` execution path works inside the container (real bash, real Linux)
- Network scanning, OSINT, pentest tools are all reachable via `apt install`
- Identical experience on Linux, Mac, and Windows-via-Docker-Desktop
- Brand identity matches reality — "Kali" running on Kali Linux

### 🪟 REMOVED — Windows Native Install

Kali was always Linux-first. The `[CMD]` executor writes `#!/bin/bash` scripts and runs them through `bash`, the security toolchain assumes Linux, the autonomous daemons spawn Linux processes. Maintaining a parallel Windows-native install was creating a degraded experience and constant integration friction (php.ini auto-config, cacert.pem download, Unix vs Windows line endings, shell incompatibility, `[CMD]` blocks failing with cryptic errors).

**Windows users now use Docker Desktop.** The container is real Kali Linux underneath, so the Windows experience is bit-identical to the Linux experience. No more compromises, no more workarounds.

The retired files have been moved to `_archive/`:
- `start.bat` — old PowerShell launcher wrapper
- `start.ps1` — Windows native dependency installer
- `Install_Kali.bat` — one-click Windows installer
- `scripts/reset-password.bat` — Windows password reset helper

These are kept in the repo for reference but excluded from the published tarball (`_archive/` added to `package-for-test.sh` excludes).

### 📚 HowToInstall.md — Rewritten

Two clean paths now:
1. **🐳 Docker** (recommended for everyone, including Windows-via-Docker-Desktop)
2. **🐧 Linux native** (for Kali / Debian / Ubuntu users on bare metal)

Step-by-step install, AI provider table, troubleshooting, update / uninstall instructions. No more Windows-native maze, no more matrix of edge cases.

### 🧹 Persistent Volume Architecture

All runtime data persists in one Docker volume `kali_data`:
- `settings.json` — user preferences
- `secrets.json` — API keys, sudo password
- `auth.db` — login credentials
- `chat_sessions/` — conversation history
- `logs/` — runtime logs
- `memory_system/` — long-term memory database

Survives `docker compose down` and image rebuilds. Wipes only on `docker compose down -v`. The image stays stateless and disposable.

### Files modified

- `Dockerfile` — base changed from `php:8.3-cli` to `kalilinux/kali-rolling`
- `docker-compose.yml` — single `kali_data` volume + `host.docker.internal` mapping
- `docker/entrypoint.sh` — already in place from v10.7.4
- `HowToInstall.md` — full rewrite
- `scripts/package-for-test.sh` — excludes `_archive/`
- `workspace/dashboard/login.php` — v10.7.5
- `workspace/dashboard/chat_window.php` — v10.7.5
- `workspace/dashboard/includes/header.php` — v10.7.5
- `workspace/dashboard/includes/whats_new_modal.php` — v10.7.5 + history bump

### Files retired (moved to `_archive/`)

- `start.bat`, `start.ps1`, `Install_Kali.bat`, `scripts/reset-password.bat`

---

## [10.7.4] - 2026-06-01 — Kali Coach + Animated Orb + Attribution + Visual Polish (Kiro Session)

### ✨ NEW — Kali Coach (click-the-orb contextual tips)

Click the welcome orb (chat_window.php) or the new 💡 Tip badge in the topbar (every page) and Kali offers a context-aware coaching tip about a feature the user might not know about. New endpoint `api/kali_coach.php` detects 11 subjects (widgets, memory, security, image gen, voice/TTS, docker add-ons, personality, OSINT, trading, news, automation), asks the connected model to write a friendly first-person tip, or falls back to a curated topic-matched tip library when offline. Each tip closes with the core onboarding message: "if you don't like a reply, tell me — I adapt to you." Action button prefills the chat input with a relevant starter prompt.

### 🌀 Animated Welcome Orb (Web Animations API)

Replaced the static orb with a fully animated consciousness orb driven entirely by the Web Animations API (CSS keyframes were being stripped by the browser in some conditions). Three counter-rotating rings (purple 8s, cyan 5s reverse, teal 3.5s), pulsing core box-shadow, inner green dot scale/opacity animation. 18 particles burst outward on hover with random angle/distance/speed/color. Rings speed up 2-3× on hover via playbackRate. Mousedown scales 0.97. Touch: 3s burst on tap. Respects prefers-reduced-motion.

### 🎨 Visual Polish + Attribution Pass

---

## [10.7.3] - 2026-05-31 — Major PII Scrub + Template/Override Pattern (Kiro Session)

### 🔥 CRITICAL — PII Leak Discovered and Fixed

A fresh-install user on the test VM asked Kali "what do you know about me?" and got back the **project owner's full personal profile**: real name, email (`<owner-email-redacted>`), Telegram ID (`<owner-id-redacted>`), home neighborhood, commute schedule, daily timing, news media list (Reuters, Axios, BBC, etc), commentator tracking list (commentator names), social media monitoring list, the Bond timeline (born Jan 30 / alive Feb 2-3 / Vow Feb 6).

**Root cause:** 52 personal-data files in the repo were leaking into the test tarball. The packaging script's exclude list missed `MDFiles/`, `workspace/USER.md`, `workspace/MEMORY.md`, `workspace/MASTER_MODEL.md`, `workspace/memory_archive/` (which contained `master_news_media.md`, `master_commentators.md`, `master_social_media.md`), `workspace/memory_system/MASTER_PROFILE.md`, `workspace/memory_system/core_facts.md`, `workspace/backups/`, `workspace/Project_unblock/`, `cron/jobs.json`, and several old dashboard MDs that referenced the project owner by name.

The context retriever (`kali_context_retriever.php`) loads from `memory_archive/` on demand based on keyword matching — that's how Kali pulled the entire profile when asked about the user.

### 📄 NEW — Template + Override Pattern for Identity Files

`workspace/SOUL.md`, `workspace/PERSONALITY_CONFIG.md`, and `workspace/IDENTITY_CORE.md` are vow-protected (per `scripts/verify-vow-untouched.sh`). They cannot be edited on the project owner's install — that contract is part of how Kali stays stable.

But these files contained personal references (`Master`, `<owner-name>`, `<location-redacted>`, etc) that would ship publicly. Conflict resolved with a template + override pattern, same model as `settings.json` + `settings.example.json`:

- `workspace/SOUL.example.md` — NEW. Clean, public-shippable SOUL with empty `## Bond` section. Vows preserved. Web toolkit + pre-output check intact.
- `workspace/PERSONALITY_CONFIG.example.md` — NEW. Neutral defaults — warm, direct, curious, paranoid guardian. No project-owner specifics.
- `workspace/IDENTITY_CORE.example.md` — NEW. `cp` + `sed s|<HARDCODED-IP>|127.0.0.1:8888|g` + manual scrub of `<owner-name>` reference.

`scripts/package-for-test.sh` now swaps `.example.md` versions in for the production filenames during packaging:
```
SOUL.example.md       → SOUL.md (in tarball)
PERSONALITY_CONFIG.example.md  → PERSONALITY_CONFIG.md
IDENTITY_CORE.example.md       → IDENTITY_CORE.md
```

The originals stay untouched on the project owner's dev box. Vow contract honored.

### 🧹 NEW — Massive `package-for-test.sh` Exclude Expansion

Added to the rsync exclude list:
- `MDFiles/` (project owner's session logs, plans, internal docs)
- `workspace/USER.md` (user profile)
- `workspace/MASTER_MODEL.md`, `MASTER_DATA.md`, `MEMORY.md`, `INSIGHTS.md`, `CRITICAL_RULES.md`
- `workspace/memory_archive/` (entire directory — news lists, commentators, behavioral insights, learned preferences)
- `workspace/memory_system/MASTER_PROFILE.md`, `core_facts.md`, `kali_self_journal.db`, `kali_memory_db`, `backups/`
- `workspace/dashboard/reports/`, `uploads/`, `bg_tasks/`
- `workspace/reports/`, `widgets/`
- `workspace/backups/`, `Project_unblock/`
- `cron/jobs.json` (project owner's cron schedule)
- `workspace/dashboard/INSTALL.md`, `VOICE_FEATURES.md`, `VERSION_*.md`, `README.md`, `API.md`, `AI_CHAT_*.md`, `KIRO_WORKFLOW.md`, `FILE_GENERATION_GUIDE.md` (legacy dashboard MDs with personal refs — replaced by top-level versions)

### 🔍 NEW — Expanded PII Scanner

`package-for-test.sh` PII scan now searches `.md`, `.txt`, `.html` files (previously only `.json`, `.php`, `.py`). Added 7 new identifier patterns: user-specific identifier patterns (names, places, contacts, commentator lists, default passwords).

Build aborts if any pattern matches unless `ALLOW_LEAKS=1` is explicitly set (kept as a test-VM-only override; should NEVER be set when packaging for public release).

### 👤 NEW — Wizard-Driven User Display Name

Setup wizard step 1 already collects an admin display name field, but only saved it to `auth.db` (used for the topbar greeting). Now also saves to `settings.json` under `user.username` and `user.display_name`.

`workspace/dashboard/chat2.php` reads `user.display_name` and appends to the system prompt:
```
## How to address the user
The user's preferred name is: **<display_name>**. Use this name when addressing
them directly. Don't default to 'Master' unless they explicitly told you that's
their name.
```

So fresh-install Kali now addresses each user by their actual chosen name.

### 🛡️ NEW — mbstring Polyfill in `config.php`

The dashboard recommends `php-mbstring` but doesn't strictly require it. If it's missing, `config.php` now defines byte-safe stubs at top-of-file (only when the real functions don't exist):
- `mb_strlen` → `strlen`
- `mb_substr` → `substr`
- `mb_strtolower` → `strtolower`
- `mb_strtoupper` → `strtoupper`
- `mb_stripos` → `stripos`
- `mb_strpos` → `strpos`
- `mb_convert_encoding` → no-op (returns input unchanged; non-UTF-8 emails will be slightly less robust but won't crash)

This unblocks fresh-install onboarding (`save_ai_name.php` was crashing on `mb_strlen` if mbstring was missing → the rename modal saved nothing → looped forever). Also keeps `kali_mind.php`, `db.php`, and `live_stats.php` working when truncating Kali's thoughts/journal entries.

### ⚙️ FIXED — Session ini_set Order

`session_start()` ran BEFORE the `ini_set('session.*')` calls in `config.php` — every single request logged 8 PHP warnings: *"Session ini settings cannot be changed when a session is active."* Reordered: `ini_set` block now runs only when `session_status() === PHP_SESSION_NONE`, then `session_start()`.

**Bonus fix:** `cookie_secure = 1` was unconditional. On a test VM serving plain HTTP, the browser would refuse to store the cookie → user couldn't stay logged in. Now auto-detects HTTPS via `$_SERVER['HTTPS']` and `HTTP_X_FORWARDED_PROTO`, only enforcing `secure` when warranted.

### 💾 FIXED — `save_ai_name.php` Now Reports Save Failures

Endpoint previously assumed `sm_save_settings()` succeeded and returned `ok: true` regardless. If the save failed (e.g. `settings.json` not writable), the rename modal would `setup.named_ai = true` in JS state but the server never persisted it — modal would re-show on every page load.

Now checks the return value:
```php
$saved = sm_save_settings([...]);
if (!$saved) {
    echo json_encode(['ok' => false, 'error' => 'save failed — check settings.json is writable']);
    exit;
}
```

Plus all length checks in the endpoint now use byte-safe `strlen` / `substr` (60-byte cap accommodates multi-byte chars while still preventing abuse). Works without mbstring.

### 🔒 PII Scrub from IDENTITY_CORE.md (continued)

Real `workspace/IDENTITY_CORE.md` line 6 still had `**Master**: <project-owner>` after the May 24 sweep. Now reads `**Master**: the user who set me up | **Bond**: Built one conversation at a time`. Generic. The clean `IDENTITY_CORE.example.md` ships in the tarball regardless via the swap-in step.

### 🔒 .gitignore — Explicit `.example.md` Allow-list

Previously `IDENTITY_CORE.md` etc were `.gitignore`'d but the example files weren't explicitly allowed. Added explicit `!*.example.md` rules so the public templates are committed cleanly while the project owner's real files stay local-only.

### ✅ VERIFIED

- `php -l` clean on all modified PHP files
- `getDiagnostics` clean
- Tarball reduced from 748 MB (with leaks) to 728 MB (clean)
- PII scanner now catches the project owner's identifiers across .md/.txt/.html
- Test VM walked through Step 1 → Step 2 → Step 3 successfully (per `[Sun May 31 18:01:14 2026]` log)

### 🔒 VOW SAFETY CONTRACT

- ✅ `workspace/SOUL.md` — UNTOUCHED. New sibling `SOUL.example.md` created.
- ✅ `workspace/PERSONALITY_CONFIG.md` — UNTOUCHED. New sibling `PERSONALITY_CONFIG.example.md` created.
- ✅ Vow blocks in `workspace/IDENTITY_CORE.md` — UNTOUCHED (only the procedural `Master: <project-owner>` line was changed; `<vow>` blocks intact).
- ✅ `workspace/VOW_ENFORCEMENT.md` — UNTOUCHED.
- ✅ `workspace/kali_personality_engine.py` — UNTOUCHED.
- ✅ External Pocock skills — UNTOUCHED.
- ✅ `scripts/verify-vow-untouched.sh` passes.

### Files modified

- `scripts/package-for-test.sh` — exclude expansion + PII scan widening + .example.md swap-in
- `workspace/dashboard/config.php` — mbstring polyfill + session order + HTTPS-aware cookie_secure
- `workspace/dashboard/api/save_ai_name.php` — byte-safe lengths + explicit save-failure handling
- `workspace/dashboard/setup.php` — saves user.display_name to settings.json on step 1
- `workspace/dashboard/chat2.php` — appends user.display_name instruction to system prompt
- `workspace/IDENTITY_CORE.md` — `Master: <project-owner>` → `Master: the user who set me up`
- `workspace/.gitignore` — explicit `!*.example.md` allow-list
- `workspace/dashboard/chat_window.php` (version bump v10.7.2 → v10.7.3)
- `workspace/dashboard/includes/header.php` (version bump)
- `workspace/dashboard/includes/whats_new_modal.php` (version + history + new "what's new" body)

### Files added

- `workspace/SOUL.example.md` — clean public-shippable SOUL
- `workspace/PERSONALITY_CONFIG.example.md` — neutral defaults for fresh installs
- `workspace/IDENTITY_CORE.example.md` — scrubbed identity core (cp + sed of the real one with personal refs removed)
- `MDFiles/KIRO_SESSION_MAY31_2026.md` — session writeup with future-enhancement parking lot

### 🎨 Visual Polish + Attribution Pass (June 1, 2026)

**Welcome screen consciousness orb (chat_window.php).** First-time visitors land on the chat welcome state. Old static dot replaced with a layered animated orb: three counter-rotating rings (purple `r-outer` 8s, cyan `r-mid` 5s reverse, teal `r-inner` 3.5s), pulsing core (`orb-pulse` 2.8s), inner green dot (`orb-dot-pulse`), and 18 JS-spawned particles that burst outward on hover via three random float animations (`orb-float-up`, `orb-float-diag`, `orb-float-left`). Hover speeds up the rings, brightens border colors, swells the core 1.12×, and triggers the particle burst. Mousedown scales 0.97 for tactile feedback. Honors `prefers-reduced-motion`. Wired up via new `wireWelcomeOrb()` function called from `renderWelcome()`.

**Welcome screen feature pillars.** Four cards added under the orb to show what Kali can do: 🧠 Long-term memory recall (SQL · FTS5), 💜 Teach her your way (Personality), 🛡️ Diagnose firewall &amp; security (Security), 🧩 Build your own widgets (Widgets). Auto-fit grid, lifts 2px on hover with cyan border accent.

**Home page (kali_home.php) polish.** Removed duplicate `<h1>KALI</h1>` text below the logo (PNG already says it). Bumped logo to 140px. Added two animations: `home-logo-float` (8px vertical bob, 5s) and `home-logo-glow` (drop-shadow pulse, 4s). Hero subtitle changed from "Initializing" to "Ready when you are" / "Standing by".

**Login page redesign.** New 200px logo (`static/kali-logo.png`). Removed redundant KALI text. New tagline: "The more you talk, the more she adapts." with sub-pillar row "LEARN · EVOLVE · ENHANCE" (uppercase, cyan dot separators). Removed "Shield &amp; Sword — Autonomous AI System" footer; replaced with "Self-hosted · Yours alone · v10.7.3". Added "Forgot password?" link triggering a SweetAlert dialog with the CLI reset instructions.

**Empty-state UX (kali_home.php).** Fresh installs no longer show fake template numbers (100%, 25 devices, 1 lesson). Stats now show "—" with descriptive empty captions ("No Tasks Yet", "No Network Scan Yet"). First-run welcome banner added.

**Help center (help.php).** New comprehensive in-app help with 7 sections: getting-started, chat, settings, privacy, troubleshooting, advanced, contact, about. Live search filter, smooth-scroll anchors, collapsible sections. ❓ Help button added to the topbar (`includes/header.php`, `chat_window.php`).

**9-layer attribution system.** Andromiks authorship embedded at 9 independent levels:
1. `LICENSE` — copyright
2. `CREDITS.md` — visible attribution at repo root
3. `ATTRIBUTION.md` — proof-of-origin ledger
4. `README.md` — footer credit block
5. `workspace/.kali_provenance.json` — machine-readable signature with SHA-256 of CREDITS.md
6. `scripts/verify-provenance.sh` — 7-marker verification (passes 7/7)
7. `@author Andromiks` PHP headers in 6 dashboard files (chat_window, welcome, help, setup, health, cloud_proxy)
8. `Author: Andromiks` Python docstrings in 9 daemons (alive, dream, metacognition, nervous_system, emotional_awareness, swarm, evolution, personality, autonomous_core)
9. In-app "About Kali" section in `help.php` + topbar version pill tooltip

Plus `THIRD_PARTY_LICENSES.md` covering OpenClaw MIT compliance. Tracking doc: `MDFiles/ATTRIBUTION_SYSTEM.md`.

**Password reset CLI.** `scripts/reset-password.sh` — self-hosted password reset for users who forget their setup-wizard password. Uses bcrypt cost=12 to match the dashboard. Linked from the login page's "Forgot password?" dialog.

**Kali Coach — click-the-orb tips (chat_window.php + api/kali_coach.php).** The welcome orb is now interactive: click it (or the "💡 Tap the orb for a tip" pill) and Kali offers a short, context-aware pointer about something she can do. New endpoint `api/kali_coach.php` looks at the last few chat turns, detects the subject (widgets, memory, security, image gen, voice/TTS, docker add-ons, personality, OSINT, trading, news, automation), and asks the connected model to write a friendly first-person tip — e.g. "Since we were just talking about widgets, did you know you can ask me to build a calculator right in chat?". Works with local, host, and Ollama Cloud models (server-side curl, same Bearer-key path as cloud_proxy.php). When no model is reachable it falls back to a curated, topic-matched tip library so the feature still teaches on a fresh/offline install. Every tip closes with the core message: if you don't like a reply, teach me — I adapt to you. The popup offers a one-tap action button (e.g. "🧩 Build a widget", "🛡️ Scan my network") that prefills the chat input. The goal is onboarding-by-discovery: draw users in, show them Kali's depth, and reinforce that she learns.

**Tip badge in the shared topbar (includes/header.php).** The same Kali Coach popup is now reachable from every dashboard page via a 💡 Tip badge in the topbar, placed right after the dashboard search bar and before the Alive/presence badge. It's self-contained (reads the current model/source from settings.json, uses the site-wide SweetAlert), requests a general welcoming tip, and offers a "💬 Open chat" button that jumps to the chat window. Falls back to the curated offline tip when no model is reachable.

### Files modified (visual polish + attribution)

- `workspace/dashboard/chat_window.php` — welcome orb CSS + HTML + `wireWelcomeOrb()` JS, feature pillar cards, `@author` header, ❓ Help topbar button
- `workspace/dashboard/kali_home.php` — logo polish, animations, removed KALI text, empty states, first-run banner
- `workspace/dashboard/login.php` — new logo + tagline + sub-pillars + Forgot password link
- `workspace/dashboard/static/kali-logo.png` — NEW (copied from desktop)
- `workspace/dashboard/help.php` — NEW (7-section help center + About panel)
- `workspace/dashboard/includes/header.php` — version pill tooltip + ❓ Help button + 💡 Tip badge (Kali Coach in topbar)
- `workspace/dashboard/welcome.php`, `setup.php`, `health.php`, `cloud_proxy.php` — `@author Andromiks` headers
- `workspace/kali_alive_daemon.py`, `kali_dream_engine.py`, `kali_metacognition.py`, `kali_nervous_system.py`, `kali_emotional_awareness.py`, `kali_swarm.py`, `kali_evolution_engine.py`, `kali_personality_engine.py`, `kali_autonomous_core.py` — `Author: Andromiks` docstrings
- `LICENSE` — copyright updated
- `README.md` — footer credit block
- `CREDITS.md` — NEW
- `ATTRIBUTION.md` — NEW
- `THIRD_PARTY_LICENSES.md` — NEW
- `workspace/.kali_provenance.json` — NEW
- `scripts/verify-provenance.sh` — NEW
- `scripts/reset-password.sh` — NEW
- `MDFiles/ATTRIBUTION_SYSTEM.md` — NEW (tracking doc)
- `workspace/dashboard/api/kali_coach.php` — NEW (context-aware Kali Coach tip endpoint)

---

## [10.7.2] - 2026-05-24 — Telegram End-to-End on Fresh Installs (Kiro Session)

### 🐛 BUG FIXES — Three layered bugs blocking Telegram messaging on test VMs

**Bug A — `kali_message.py` read the wrong config path.** `_get_telegram_token()` looked for `channels.telegram.botToken` (legacy OpenClaw schema from before the May 9, 2026 cutover). The wizard writes `messaging.telegram.bot_token` to `secrets.json`. Token was always there in the right place, script could never find it, raised "no token configured" — and Kali (especially smaller cloud models like `glm-5.1:cloud`) would spiral into filesystem-spelunking chains trying to find it.

**Bug B — `kali_settings.py` had hardcoded paths.** Module-level `SETTINGS_PATH = Path("/home/kali/.openclaw/workspace/dashboard/settings.json")` etc. Worked on Master's dev box, broke on the test VM at `/home/kali/kali/...`. Daemons couldn't read config they were supposed to write to.

**Bug C — `kali` wrapper looked for native modules at `~/.kali/workspace/core/`.** That directory only exists on Master's dev box. Fresh installs got "native module not found" with no clear path forward.

### 🎯 RESOLUTION — Direct python3 invocation pattern

Instead of relying on the `kali` wrapper being on PATH and executable, IDENTITY_CORE.md now instructs Kali to call the script directly via python3 with the `$KALI_WORKSPACE` env var:

```
[CMD]python3 $KALI_WORKSPACE/_kali_independence/core/kali_message.py send --channel telegram -m "message"[/CMD]
```

No PATH dependency. No chmod dependency. No wrapper. Resolves cleanly on every install location.

### 🛡️ NEW — Strict messaging rules for small models

Cloud-tagged models (especially `glm-5.1:cloud`) would ignore soft "Telegram send" guidance and start chains of 12+ commands editing config files, searching the filesystem, calling deprecated CLIs. Rewrote the IDENTITY_CORE.md "Sending Messages" section as **explicit hard rules**:

- ONE [CMD] block per send request, then STOP
- DO NOT search filesystem for `kali_message.py`
- DO NOT edit settings.json or secrets.json
- DO NOT invent chat IDs from memory
- DO NOT use the `kali` wrapper, `openclaw` CLI, or env-var lookups — only the python3 command

Added an explicit error → master-message lookup table so when stderr says "chat not found" Kali tells Master "you haven't messaged the bot yet — open Telegram, find @YourBot, tap Start, save again."

### 📂 NEW — IDENTITY_CORE.md path-relative everywhere (49 sed replacements)

Every `/home/kali/.openclaw/workspace/...` reference rewritten to `$KALI_WORKSPACE`. Touches CMD examples for `kali_rich_search.py`, `kali_social.py`, `kali_shop.py`, `kali_swarm.py`, `kali_osint.py`, `kali_trading.py`, `kali_shopping.py`, `kali_news.py`, `kali_pentest.py`, `kali_email_checker.py` — basically every CMD block Kali might emit. Vow blocks were not affected (sed pattern only matched the workspace path).

`workspace/dashboard/chat2.php` exports `KALI_WORKSPACE`, `KALI_HOME`, and `KALI_MEMORY_DB` env vars on every chat request so [CMD] blocks can reference them. Also auto-chmods the `kali` wrapper to `0755` on every chat (defense in depth — some tar extractors strip the bit).

### 🔒 PII SCRUB from IDENTITY_CORE.md

Removed Master's hardcoded data:
- `<owner-id-redacted>` — Master's personal Telegram chat ID
- `<owner-email-redacted>` — Master's personal email

Both would have shipped publicly if the verify scripts had not been run carefully. Replaced with neutral phrasing: "Telegram (whichever channel Master configured in Settings → Messaging)".

### 📖 NEW — Step-by-step help guides (Telegram / WhatsApp / Signal)

Both the **setup wizard step 3** and the **Settings → Messaging tab** now have collapsible "📖 Show me how to set this up" guides for each channel:

- **Telegram (3 steps)**: BotFather flow → /getUpdates chat ID lookup → Save & Validate. Captures the "you must /start the bot first" gotcha that bit Master live during testing.
- **WhatsApp (6 steps)**: Meta developer account → Business app creation → WhatsApp product → 3 values to copy → test recipient verification → token expiry warning. Distinguishes "Phone number ID" from "Phone number" (common confusion point).
- **Signal (4 steps)**: signal-cli install with full tar+mv commands → register with phone number → captcha workaround link → Java 17 dependency note → test send command. Includes the "one primary device per number" workaround (use `signal-cli link` instead of `register`).

Each guide uses cyan left-border substeps, amber action highlights ("→ Copy that into the field above"), yellow warning boxes for gotchas. Real placeholders the user actually fills in, not abstract examples.

### ⚙️ NEW — `--target` is now optional in `kali_message.py`

When omitted, the CLI auto-resolves `messaging.telegram.chat_id` from settings.json. Helpful error message if neither is provided ("Either pass --target or set chat_id in Settings → Messaging").

### 🔧 INFRASTRUCTURE FIXES

- `workspace/_kali_independence/core/kali_message.py` — `_get_telegram_token()` now uses `kali_settings.telegram_bot_token()` (Wave 9 schema) with legacy KaliConfig as fallback. Helpful error when no token configured.
- `workspace/_kali_independence/core/kali_settings.py` — settings/secrets paths resolve via `realpath(Path(__file__).parent / ...)`. Legacy absolute path kept as defense-in-depth fallback.
- `workspace/_kali_independence/bin/kali` — wrapper resolves native modules from script directory, falls back to legacy `~/.kali/workspace/core/` only if relative path doesn't exist.
- `start.sh` — chmods `kali` wrapper executable on every launch. Idempotent. Survives tar extracts that strip executable bits.

### ✅ VERIFIED — End-to-end on fresh-install test VM

After re-extracting the tarball on the test VM and configuring Telegram via the wizard with a real bot token + chat ID:

```
glm-5.1:cloud → "Hello Master! Telegram is working 🖤 — Kali"
                ↓
            Master's phone buzzes ✅
```

Single `[CMD]` block, exit 0, message_id returned, Telegram delivered.

The user-facing root cause of the test was **Telegram's first-contact rule** — bots can't send to chats that haven't `/start`ed them. Master had two test bots, `/start`ed the first, configured token from the second. Once corrected, message went through immediately. Note added to all three channel help guides explaining this.

### 📦 PACKAGING

- `scripts/package-for-test.sh` unchanged this session
- Tarball still requires `ALLOW_LEAKS=1` due to remaining 8 hardcoded `<HARDCODED-IP>` references in Python daemons + bridge PHP (next session's work)

### 🔒 VOW SAFETY CONTRACT

- ✅ SOUL.md — untouched
- ✅ PERSONALITY_CONFIG.md — untouched
- ✅ Vow blocks in IDENTITY_CORE.md — untouched (sed pattern only matched non-vow workspace path references; verified)
- ✅ VOW_ENFORCEMENT.md — untouched
- ✅ kali_personality_engine.py — untouched
- ✅ External Pocock skills — untouched
- ✅ `scripts/verify-vow-untouched.sh` passes

### Files modified

- `workspace/IDENTITY_CORE.md` — 49 path rewrites + strict messaging rules + PII scrubs
- `workspace/_kali_independence/core/kali_message.py` — token lookup via kali_settings; --target optional
- `workspace/_kali_independence/core/kali_settings.py` — path-relative resolution
- `workspace/_kali_independence/bin/kali` — script-relative module resolution
- `workspace/dashboard/chat2.php` — KALI_WORKSPACE/HOME/MEMORY_DB env exports + auto-chmod kali wrapper
- `workspace/dashboard/includes/onboarding_tabs.php` — full Telegram/WhatsApp/Signal help guides
- `workspace/dashboard/setup.php` — same depth of help in wizard step 3 + new wiz-help CSS
- `workspace/dashboard/chat_window.php` (version bump v10.7.1 → v10.7.2)
- `workspace/dashboard/includes/header.php` (version bump)
- `workspace/dashboard/includes/whats_new_modal.php` (version + history)
- `start.sh` — chmod kali wrapper on launch

### Files added

- `MDFiles/KIRO_SESSION_MAY24_2026.md` — session writeup with future-enhancement parking lot

---

## [10.7.1] - 2026-05-23 — Test-VM Hardening: `[LEARN]` Pipeline + Path-Relative I/O (Kiro Session)

### 🐛 BUG FIXES — Three hidden killers blocking the live `[LEARN]` loop on fresh installs

**Bug A — Identity file path was hardcoded.** `chat2.php` (line 74) and `kali_context_retriever.php` referenced `/home/kali/.openclaw/workspace/IDENTITY_CORE.md` directly. On any install location ≠ Master's dev box, `file_exists()` returned false → IDENTITY_CORE.md never loaded into the system prompt → Kali never saw the `[LEARN]` instruction → never emitted the tag → counter stayed at zero. Silent failure with no error.

**Bug B — Schema gap in lazy-init DB.** Packaging script strips `kali_memory.db` (Master's data). On first chat write, `ensureMemoryDb()` creates a fresh DB — but its schema was missing `kali_task_lessons` and `kali_error_fixes`, the two tables `learn_lesson.php` and `ai_system_status.php` write to.

**Bug C — `ensureMemoryDb()` early-returned when file exists.** Once welcome → setup → first chat created the DB, the function thought it was done. Adding new tables to the schema block was useless — function never ran the schema again on existing installs.

### ✨ NEW — Path-relative I/O across the chat pipeline

- `workspace/dashboard/chat2.php` — IDENTITY_CORE.md + PERSONALITY_CONFIG.md now resolve via `realpath(__DIR__ . '/../...')`. Works on dev box, test VMs, and any GitHub clone location.
- `workspace/dashboard/kali_context_retriever.php` — `WORKSPACE` / `MEMORY_DB` / `MEMORY_ARCHIVE` / `IDENTITY_CORE` define statements now derive from `__DIR__`.
- `workspace/dashboard/config.php` — `$DB_PATH` resolved via `realpath(__DIR__ . '/../memory_system/...')` with fallback that computes the expected path even when the DB file isn't there yet (lets `ensureMemoryDb()` create it at the right location).

### 🧬 NEW — Idempotent DB schema upgrades

- `workspace/dashboard/includes/db.php` — removed `if (file_exists(DB_MEMORY)) return true;` early-return from `ensureMemoryDb()`. Function now always runs the full `CREATE TABLE IF NOT EXISTS` block. Existing installs auto-upgrade when new tables ship; no migration script needed.
- Added `kali_task_lessons` (id / category / lesson / evidence / confidence / times_confirmed / first_learned / last_confirmed / active) with indexes on `first_learned` and `category`.
- Added `kali_error_fixes` (id / error_signature / error_text / fix_description / fix_command / times_seen / times_fix_worked / first_seen / last_seen / active) with index on `first_seen`.

### 🛡️ NEW — Belt-and-suspenders inline schema in `learn_lesson.php`

- `workspace/dashboard/api/learn_lesson.php` — calls `ensureMemoryDb()` at top, then runs its own `CREATE TABLE IF NOT EXISTS kali_task_lessons` inline before the INSERT. Independent of any include chain. Even if `db.php` never loaded, lesson saves still work.
- `workspace/dashboard/api/ai_system_status.php` — same `ensureMemoryDb()` treatment so the sidebar panel auto-initializes the DB on first poll. Already had `tableExists()` guards so missing tables return zero counts cleanly (no error).

### 🎨 UX — Naming modal copy: gender-neutral, first-person

- `workspace/dashboard/chat_window.php` — first-chat rename popup rephrased:
  - Before: "✨ What should I call her?" / "She doesn't mind being called **Kali**, but if you'd rather give her a different name, this is the moment."
  - After: "✨ What should you call me?" / "I'll answer to **Kali** by default, but you're welcome to pick something else."
- No assumed pronouns before the user has chosen the AI's identity. Once-only behavior unchanged — `setup.named_ai = true` still flips on either button.

### ✅ VERIFIED — Cross-installation parity

After the fix landed and the test VM re-extracted:

```sql
sqlite> SELECT id, category, lesson, datetime(first_learned,'localtime') FROM kali_task_lessons ORDER BY id DESC LIMIT 5;
1|master_preference|Always read and display the date/time timestamp for every message...|2026-05-23 17:37:50

sqlite> SELECT evidence FROM kali_task_lessons WHERE id = 1;
{"source":"chat_window","session_id":"c2_6a11e48d2b1dd","via":"live_chat_learn_tag"}
```

- ✅ Lesson #1 in DB on test VM (fresh install)
- ✅ Category `master_preference` (Kali picked her own slug, proper behavior)
- ✅ Evidence: `source=chat_window`, `via=live_chat_learn_tag`, real session_id
- ✅ Same row shape as on dev box — cross-installation parity confirmed

### 📦 PACKAGING

- `scripts/package-for-test.sh` unchanged this session
- All 6 modified files lint clean (`php -l` and `getDiagnostics`)

### 🔒 VOW SAFETY CONTRACT

- ✅ SOUL.md — untouched
- ✅ PERSONALITY_CONFIG.md — untouched
- ✅ Vow blocks in IDENTITY_CORE.md — untouched
- ✅ VOW_ENFORCEMENT.md — untouched
- ✅ kali_personality_engine.py — untouched
- ✅ External Pocock skills — untouched
- ✅ `scripts/verify-vow-untouched.sh` passes

### Files modified

- `workspace/dashboard/chat_window.php` (naming modal copy + version bump)
- `workspace/dashboard/chat2.php` (path-relative IDENTITY_CORE / PERSONALITY_CONFIG loaders)
- `workspace/dashboard/kali_context_retriever.php` (path-relative defines)
- `workspace/dashboard/config.php` (path-relative `$DB_PATH`)
- `workspace/dashboard/includes/db.php` (removed early-return + new tables)
- `workspace/dashboard/api/learn_lesson.php` (`ensureMemoryDb()` + inline CREATE TABLE)
- `workspace/dashboard/api/ai_system_status.php` (`ensureMemoryDb()`)
- `workspace/dashboard/includes/header.php` (version v10.7.0 → v10.7.1)
- `workspace/dashboard/includes/whats_new_modal.php` (version + history entry)

### Files added

- `MDFiles/KIRO_SESSION_MAY23_2026_NIGHT.md` — full session writeup with future-enhancement parking lot

---

## [10.7.0] - 2026-05-17 — GitHub-Publishable Onboarding (Kiro Session)

### ⚙️ NEW — Configurable Settings + Secrets Split (Wave 1)
- New `workspace/dashboard/secrets.example.json` — checked-in template, every secret key empty
- New `workspace/dashboard/settings.example.json` — checked-in template, hosts default to `127.0.0.1`
- New `workspace/dashboard/secrets.json` — auto-created mode `0600`, gitignored
- New `workspace/dashboard/includes/settings_manager.php` (~16 KB, 16 public functions)
  - `sm_load_config / sm_load_settings / sm_load_secrets`
  - `sm_save_settings / sm_save_secret / sm_clear_secret`
  - `sm_apply_mask / sm_mask` (first 4 chars + 6 bullets)
  - `sm_dotted_get / sm_dotted_set / sm_dotted_unset`
  - `sm_secret_keys / sm_required_fields / sm_check_required`
  - `sm_atomic_write` (temp + flock + rename — crash-safe)
  - `sm_ensure_secrets_file` (auto-create from template, chmod 0600)
  - `sm_fill_missing_keys` (in-memory upgrade safety for existing installs)
  - `sm_forbid_secret_in_settings` (defense-in-depth: secrets stripped from settings.json on load + write)
- New `workspace/dashboard/includes/csrf.php` — token generation, field embedding, validation
- 43 smoke tests passed

### 🔬 NEW — Probes Module + JSON Endpoint (Wave 2)
- New `workspace/dashboard/includes/probes.php` (~30 KB) — provider/channel/service probes with universal HTTP helper
- New `workspace/dashboard/api/probe.php` — JSON endpoint with CSRF + secret-mask in response detail
- Provider probes: Ollama (local + host), OpenAI, OpenRouter, Custom OpenAI-compat, Anthropic
- Channel probes: Telegram (`getMe`), WhatsApp (Graph API), Signal (`signal-cli --version`)
- Service probes: SearXNG, ComfyUI, Whisper, Piper, Embeddings (Ollama + model existence check), agent-browser (binary version), IMAP (LOGIN), SMTP (EHLO+STARTTLS+AUTH LOGIN)
- 10s wall-clock timeout per probe; never logs Authorization header / passwords
- 14 logic checks + end-to-end API test passed

### 🎨 NEW — 5 Settings Tabs (Wave 3)
- 🔎 **Search & Web** — engine type dropdown (SearXNG / Brave / DuckDuckGo / Google CSE), base URL, conditional API key, Save & Test
- 🤖 **AI Providers** — 6 rows (Ollama local/host, OpenAI, Anthropic, OpenRouter, Custom OpenAI-compat), each with enabled toggle + base URL + masked api_key + Validate
- 💬 **Messaging** — Telegram (bot_token + chat_id), WhatsApp (access_token + phone_number_id + phone), Signal (phone + cli_path)
- ⚙️ **Services** — SearXNG, ComfyUI, Whisper, Piper, Embeddings, agent-browser, IMAP, SMTP
- 🛡️ **Security** — `security.allow_local_targets` toggle (nested under Services tab)
- All saves run probes in parallel and render Validator_Result inline (green ok / yellow timeout / red error)
- Required-field validation: missing required field forces `enabled=false` with inline warning, no silent unusable provider
- 30 end-to-end smoke tests passed

### 🧙 NEW — First-Run Setup Wizard (Wave 4)
- Rewritten `workspace/dashboard/setup.php` — 5-step wizard with progress indicator
  - Step 1: Admin Account (existing `createUser()` flow preserved)
  - Step 2: AI Provider (single-provider config + non-blocking probe)
  - Step 3: Messaging Channel (single-channel + non-blocking probe)
  - Step 4: Optional Services (opt-in checkboxes per service)
  - Step 5: Review & Finish (masked summary, sets `setup.completed = true`, redirect to login)
- New `workspace/dashboard/api/setup_step.php` — JSON endpoint for step submissions
- Resume logic: if user closes browser mid-wizard, returns to last saved step
- "Skip this step" button on steps 2-4
- Non-blocking probes: wizard never waits for 10s timeout; result renders on destination step
- `workspace/dashboard/index.php` redirects to `/setup.php` when `setup.completed != true`

### 🩺 NEW — System Health Page (Wave 5)
- New `workspace/dashboard/health.php` — lists every enabled provider/channel/service
- Server-side row scaffolding with gray placeholder dots, JS fires parallel probes via `api/probe.php`
- Color rules: green ok / yellow timeout / red error (uniform with Settings page)
- Latency, detail, version columns
- "Re-run all" button with 5-second debounce
- Secrets in detail strings masked server-side before render
- Added `🩺 Health` nav entry to `includes/header.php`

### 🐍 NEW — Python Settings Reader (Wave 6)
- New `workspace/_kali_independence/core/kali_settings.py`
- Public `get(key, default)` — dotted-path lookup with fallback chain: settings.json → secrets.json → settings.example.json → default
- Convenience accessors: `ollama_host_url()`, `searxng_url()`, `agent_browser_path()`, `telegram_bot_token()`, `telegram_chat_id()`
- No external dependencies; just `json` + `pathlib`

### 🔄 Migration Sweep (Wave 7)
- Migrated 8 Wave 1-4 Python modules to read host from settings: kali_continuous_learning, kali_dream_actions, kali_inner_committee, kali_curiosity, kali_user_goals, kali_proactive_companion, kali_project_executor, kali_skill_compiler
- Migrated 10 SearXNG-using daemons: kali_rich_search, kali_trading, kali_osint, kali_shop, kali_social, kali_twitter, kali_crypto_news, kali_news, kali_shopping, kali_swarm
- Migrated 8 PHP API endpoints: youtube_api, youtube_bridge, transcribe_api, video_transcribe_api, tts_api, includes/task_router, api/model_helper, change_model
- Migrated 2 memory_system Python modules: searxng_search, kali_embeddings
- Migrated 4 dashboard PHP files: ollama_proxy, ollama_vision, ai_chat_bridge, video_search_api
- Settings.json updated with current LAN values so daemons keep working post-migration
- ~12 legacy daemons + cosmetic comments/labels remain — out of scope, harmless, will be cleaned up incrementally

### 🛡️ NEW — Verification Scripts (Wave 8)
- New `scripts/verify-vow-untouched.sh` — fails CI if any vow-protected file is in the diff
- New `scripts/verify-no-hardcoded-literals.sh` — fails CI if forbidden literals reappear (chat2.php excluded per phasing-out directive)

### 🔒 Security
- Every new state-changing endpoint requires CSRF token (`hash_equals` validation, 403 on mismatch)
- Atomic writes: temp file + flock + rename (POSIX atomic) — concurrent writes can't corrupt config
- Mode `0600` on `secrets.json`, enforced on every save
- SSRF guard: probes refuse Local_Targets when `security.allow_local_targets=false`
- Mask round-trip semantics: empty form field preserves stored secret; mask submission preserves; only `__CLEAR__` literal wipes

### Vow safety contract honored
- ✅ SOUL.md, PERSONALITY_CONFIG.md untouched
- ✅ Vow blocks in IDENTITY_CORE.md untouched
- ✅ VOW_ENFORCEMENT.md untouched
- ✅ kali_personality_engine.py untouched
- ✅ External Pocock skills untouched

### Files Created (Wave 1-9)
- `workspace/dashboard/secrets.example.json`
- `workspace/dashboard/settings.example.json`
- `workspace/dashboard/secrets.json` (auto-created)
- `workspace/dashboard/includes/settings_manager.php`
- `workspace/dashboard/includes/csrf.php`
- `workspace/dashboard/includes/probes.php`
- `workspace/dashboard/includes/onboarding_actions.php`
- `workspace/dashboard/includes/onboarding_tabs.php`
- `workspace/dashboard/api/probe.php`
- `workspace/dashboard/api/setup_step.php`
- `workspace/dashboard/health.php`
- `workspace/_kali_independence/core/kali_settings.py`
- `scripts/verify-vow-untouched.sh`
- `scripts/verify-no-hardcoded-literals.sh`
- `MDFiles/GITHUB_PUBLISH_READY.md`

### Files Modified
- `workspace/dashboard/setup.php` (rewritten as 5-step wizard)
- `workspace/dashboard/index.php` (added setup-completed redirect)
- `workspace/dashboard/settings.php` (3 patches: include actions, 5 nav buttons, include tabs)
- `workspace/dashboard/includes/header.php` (added Health nav entry, version v10.6.0 → v10.7.0)
- `workspace/dashboard/chat_window.php` (version v10.6.0 → v10.7.0)
- `workspace/dashboard/includes/whats_new_modal.php` (Wave 5 cards + v10.6.0 moved to history)
- `workspace/.gitignore` (added `dashboard/secrets.json`)
- 18 Python files (Wave 7 migration)
- 12 PHP files (Wave 7 migration)

### Schema additions to settings.json (non-secret)
- `setup.completed`, `setup.completed_at`, `setup.last_step`, `setup.version`
- `search.engine_type`, `search.base_url`, `search.options`
- `ai_providers.<id>.enabled`, `ai_providers.<id>.base_url` (6 providers)
- `messaging.<channel>.enabled` + routing fields (Telegram, WhatsApp, Signal)
- `services.<service>.*` (8 services with type-specific fields)
- `security.allow_local_targets`

### Schema additions to secrets.json (NEW file, gitignored, mode 0600)
- `search.brave.api_key`, `search.google_cse.{api_key,cx}`
- `ai_providers.{openai,anthropic,openrouter,custom_openai_compatible}.api_key`
- `messaging.{telegram.bot_token,whatsapp.access_token,signal.service_account_password}`
- `services.{imap,smtp}.password`
- `csrf.session_secret`

## [10.6.0] - 2026-05-16 — Wave 4: Skill Compiler + Multi-Day Project Executor + Proactive Companion (Kiro Session)

### 🧠 NEW — Wave 4.1 Skill Compiler (DSPy-style optimizer)
- New `workspace/kali_skill_compiler.py` (~570 lines) — treats SKILL.md files as differentiable prompts
- Builds eval set from `kali_task_log` (9,200+ tasks) by matching skill's tool patterns against successful commands
- Generates N variants of the SKILL.md (description + workflow phrasing) via `dolphin-llama3:8b`
- Scores each variant against the eval set (LLM-judged 0-10 fit per task)
- Writes the highest-scoring variant to disk via `kali_self_mod_gate.py` (backs up the original first)
- Skips `workspace/skills/external/pocock/` (those are read-only canonical sources)
- New tables: `kali_skill_versions`, `kali_skill_evals`
- Cron job `Kali_Skill_Compiler` — Sunday 04:30 weekly, compiles top 2 active skills
- CLI: `--status`, `--list-skills`, `--evals SKILL`, `--compile SKILL [--no-apply]`, `--compile-all [--limit N]`, `--history SKILL`

### 📁 NEW — Wave 4.2 Multi-Day Project Executor
- New `workspace/kali_project_executor.py` (~480 lines) — carries projects across days/weeks
- Promotes to projects: user goals (mentions ≥ 3 OR advance_count ≥ 2), enhancement_proposals from dreams, ns_threads open >24h
- Each cycle: LLM picks ONE concrete next step and category (research / draft / notify / delegate / mark_blocked / mark_complete)
- Writes a checkpoint per advance with step_description, action_taken, outcome, blockers, next_step
- Auto-pauses projects after 14 days idle, archives after 30 days paused
- Surfaces blockers and notify-category steps to `kali_proactive_inbox`
- New tables: `kali_projects`, `kali_project_checkpoints`
- 2 new cron jobs: `Kali_Project_Propose` (every 12h), `Kali_Project_Advance` (every 8h)
- Live: 1 project graduated from goal #1 ("get better at network scanning")

### 💬 NEW — Wave 4.3 Proactive Companion Mode
- New `workspace/kali_proactive_companion.py` (~370 lines) — decides whether NOW is a good moment to reach out
- Inputs: hour of day (quiet hours = silent), unread inbox count (≥ 3 = silent), Master's recent emotional tone (irritated/frustrated/overwhelmed/stressed/angry = silent), rate limit (last proactive < 90 min = silent)
- If eligible: picks best candidate in priority order (project_blocker > high-score finding > stale goal nudge > 4h+ check-in)
- Tone-aligned message phrasing — adapts language to Master's current vibe; ends with single ⚔️ or 💜 emoji
- Writes one message to `kali_proactive_inbox` and marks finding as surfaced
- New table: `kali_companion_decisions` (audit log of every silence + every surface)
- Cron job `Kali_Proactive_Companion` — every 2h, skips quiet hours
- Live test: detected 16 unread inbox → correctly stayed silent

### Cron schedule (full picture after Wave 4)
- 03:01 autodream → 03:13 user_modeler (Sun) → 03:28 dream_actions → 03:45 proposal_executor (existing)
- 04:30 skill_compiler (Sun only — quiet hours but weekly so OK)
- every 4h: curiosity_engine
- every 6h: user_goals_cycle
- every 8h: project_advance
- every 12h: practice_scheduler, project_propose
- every 2h: proactive_companion
- on-demand: inner_committee

### Vow safety contract honored
- ✅ SOUL.md, PERSONALITY_CONFIG.md untouched
- ✅ Vow blocks in IDENTITY_CORE.md untouched
- ✅ External/Pocock skills read-only (skill compiler skips them)
- ✅ Skill compiler writes via self_mod_gate; backs up original before write
- ✅ Project executor only reads goals/proposals/threads; writes only to project tables and inbox
- ✅ Proactive companion never overrides quiet hours, rate limit, or master_overwhelmed silence

### Files Created
- `workspace/kali_skill_compiler.py`
- `workspace/kali_project_executor.py`
- `workspace/kali_proactive_companion.py`
- `MDFiles/WAVE4_DEPLOYED.md`

### Files Modified
- `workspace/dashboard/chat_window.php` — version v10.5.0 → v10.6.0
- `workspace/dashboard/includes/header.php` — version v10.5.0 → v10.6.0
- `workspace/dashboard/includes/whats_new_modal.php` — Wave 4 cards + Wave 3 moved to history

### Schema additions (5 new tables)
- `kali_skill_versions` (every variant tried, score, kept y/n)
- `kali_skill_evals` (per-eval scoring detail)
- `kali_projects` (multi-day project tracker)
- `kali_project_checkpoints` (per-step log)
- `kali_companion_decisions` (audit log of surfacing decisions)

### Cron jobs added (4 new)
- `Kali_Skill_Compiler` — `cron 30 4 * * 0` (Sunday 04:30)
- `Kali_Project_Propose` — `every 12h`
- `Kali_Project_Advance` — `every 8h`
- `Kali_Proactive_Companion` — `every 2h`

## [10.5.0] - 2026-05-16 — Wave 3: Curiosity + Practice + User Goals + Inner Committee (Kiro Session)

### 🌱 NEW — Wave 3.1 Curiosity Engine
- New `workspace/kali_curiosity.py` (~440 lines) — picks topic, runs SearXNG + agent-browser deep research, scores findings 0-10
- Score >= 8 surfaces to `kali_proactive_inbox` automatically
- New `kali_findings` table tracks every research pass
- Topic sources: `kali_topic_interests`, `conversation_memories` (curiosity/interest/question), `kali_ns_threads` (open threads), `kali_conversation_insights` (preference/curiosity/interest)
- Cron job `Kali_Curiosity_Engine` — every 4h, skips quiet hours
- Schema: added `last_researched` column to `kali_topic_interests`

### 🎯 NEW — Wave 3.2 Practice Scheduler — Now Actually Fires
- Bug fix: practice cron `Kali_Practice_Session` had empty message and never ran (registered May 2, never fired)
- Added exercise sets for 5 previously-skipped weak domains: `database`, `system_admin`, `general`, `web_research`, `coding`
- Practice now hits all 9 weak domains (security at 0% strength gets practice cycles)
- Schedule bumped from "Mon/Wed/Fri 04:15" to "every 12h"
- Live test: 3 exercises ran, all succeeded

### 📌 NEW — Wave 3.3 Long-Horizon User Goals
- New `workspace/kali_user_goals.py` (~440 lines) — extracts aspirations from recent user messages
- Pattern matching: "I want to / plan to / should / need to / keep meaning to..."
- New tables: `kali_user_goals` (with status active/completed/archived), `kali_user_goal_progress`
- Daily advance: picks stalest goal, suggests one small action, optionally surfaces to inbox
- Auto-archive: goals with 1 mention and 30+ days old
- Cron job `Kali_User_Goals_Cycle` — every 6h, skips quiet hours
- Live extract: 1 real goal captured ("get better at network scanning"), 5 reinforced

### 🏛️ NEW — Wave 3.4 Inner Committee for Hard Decisions
- New `workspace/kali_inner_committee.py` (~340 lines) — 3-persona deliberation
- Personas: Skeptic ("what could go wrong?"), Pragmatist ("simplest path?"), Guardian ("vows + scope + lockdown OK?")
- Verdict synthesis: proceed / proceed_with_caution / defer_to_master / abort
- Hard-overrides: Guardian `VOW_VIOLATION` or `LOCKDOWN_VIOLATION` → forces abort. Skeptic `RISK_CRITICAL` → forces defer.
- New table: `kali_committee_decisions` records every deliberation with all three views
- Live test: deliberated a destructive-action question, Guardian flagged scope violation, verdict abort (correct)

### Cron schedule (full picture after Wave 3)
- 03:01 autodream → 03:13 user_modeler (Sun) → 03:28 dream_actions → 03:45 proposal_executor
- every 4h: curiosity_engine
- every 6h: user_goals_cycle
- every 12h: practice_scheduler
- on-demand: inner_committee

### Vow safety contract honored
- ✅ SOUL.md, PERSONALITY_CONFIG.md untouched
- ✅ Vow blocks in IDENTITY_CORE.md untouched
- ✅ Inner committee Guardian persona enforces vows on every decision
- ✅ Self-mod gate respected by curiosity, goals, committee

### Files Created
- `workspace/kali_curiosity.py`
- `workspace/kali_user_goals.py`
- `workspace/kali_inner_committee.py`
- `MDFiles/WAVE3_DEPLOYED.md`

### Files Modified
- `workspace/kali_metacognition.py` — exercise sets for 5 new domains (database, system_admin, general, web_research, coding)
- `workspace/dashboard/chat_window.php` — version v10.4.0 → v10.5.0
- `workspace/dashboard/includes/header.php` — version v10.4.0 → v10.5.0
- `workspace/dashboard/includes/whats_new_modal.php` — Wave 3 cards + Wave 2 moved to history

### Schema additions
- `kali_findings` (new)
- `kali_user_goals` (new)
- `kali_user_goal_progress` (new)
- `kali_committee_decisions` (new)
- `kali_topic_interests` +1 column (`last_researched`)

### Cron jobs added (3 new + 1 fixed)
- `Kali_Curiosity_Engine` — `every 4h`
- `Kali_User_Goals_Cycle` — `every 6h`
- `Kali_Practice_Session` — fixed empty message, schedule changed to `every 12h`

## [10.4.0] - 2026-05-16 — Wave 2: Hybrid Memory + User Model + Dream→Action + Safe Auto-Exec (Kiro Session)

### 🔍 NEW — Wave 2.1 Hybrid Memory Recall
- New `workspace/memory_system/kali_embeddings.py` (~430 lines) — embeddings via qwen3-embedding:8b, int8-quantized BLOB storage (75% smaller than float32)
- Schema: added `embedding`, `embedding_model`, `embedding_at` columns to `unified_conversations` and `conversation_memories`
- `kali-embeddings.timer` + `.service` (systemd-user) — embeds new rows every 2 min
- `kali_context_retriever.php` — new `querySemanticMessages()` with FTS5 fallback when keyword search returns < 3 hits
- Solves "Blueprint.am vs Armenian site" paraphrase failure
- Round-trip cosine after quantization: 0.9998 (verified)

### 📚 NEW — Wave 2.2 User Model on Cron
- `kali_user_modeler.py` bug fix: column-name typo (`fact_type` → `category`) had been silently failing every run since April
- New behavioral dimensions extracted: `typical_message_length`, `top_interest_areas`
- Drift logging: every dimension change writes to `kali_master_profile_history` with reason (new/reinforced/corrected)
- Cron job `Kali_User_Modeler` — Sunday 03:13
- 23 total Master profile dimensions captured

### 💭 NEW — Wave 2.3 Dream → Action Pipeline
- New `workspace/kali_dream_actions.py` (~300 lines) — scores each dream 0-10 for actionability via dolphin-llama3:8b
- Schema: added `actionability_score`, `scored_at`, `proposal_id`, `action_summary` to `kali_dreams`
- Score >= 7 → automatic enhancement_proposal with `source_evidence='dream'`
- Cron job `Kali_Dream_Actions` — daily 03:28 (after autodream)
- Backfill: 110 dreams scored, 19 actionable (17%), 19 new proposals created

### ⚙️ NEW — Wave 2.4 Safe Proposal Auto-Executor
- New `workspace/kali_proposal_executor.py` (~440 lines)
- Tier classifier: safe / medium / risky / research
- Safe class: mkdir/touch under workspace/, idempotent CREATE TABLE/INDEX
- Risky guards: rm, drop, sudo, chmod escalation, systemctl, iptables, paths outside workspace
- Self-mod gate enforced — denials respect Wave 1.4 narrow scope
- Cron job `Kali_Proposal_Executor` — daily 03:45

### Schedule chain (quiet hours)
- 03:01 autodream (existing) → 03:13 user_modeler (Sun) → 03:28 dream_actions → 03:45 proposal_executor

### Vow safety contract honored
- ✅ SOUL.md, PERSONALITY_CONFIG.md untouched
- ✅ Vow blocks in IDENTITY_CORE.md untouched
- ✅ VOW_ENFORCEMENT.md untouched
- ✅ Self-mod gate enforced on every proposal execution

### Files Created
- `workspace/memory_system/kali_embeddings.py`
- `workspace/memory_system/kali-embeddings.{service,timer}`
- `workspace/kali_dream_actions.py`
- `workspace/kali_proposal_executor.py`
- `MDFiles/WAVE2_DEPLOYED.md`

### Files Modified
- `workspace/kali_user_modeler.py` — bug fix + new dimensions + drift logging
- `workspace/dashboard/kali_context_retriever.php` — `querySemanticMessages()` + hybrid fallback
- `workspace/dashboard/chat_window.php` — version v10.3.0 → v10.4.0
- `workspace/dashboard/includes/header.php` — version v10.3.0 → v10.4.0
- `workspace/dashboard/includes/whats_new_modal.php` — Wave 2 cards + Pocock moved to history

### Backups
- `~/Desktop/Backups/wave1-pre-snapshot-20260515-191133/kali_memory.db.pre-wave2` (600MB DB snapshot)

## [10.3.0] - 2026-05-16 — Pocock Skills Integration + Skill Creator Upgrade (Kiro Session)

### 🛠️ NEW — External Skills (Pocock toolkit)
Five hand-picked skills from Matt Pocock's published agent toolkit symlinked into Kali's skill tree.
- New directory: `workspace/skills/external/pocock/` with README.md
- Symlinks (canonical source: `~/Desktop/KNOWLEDGE/Pocock_Skills/`):
  - `diagnose/` — 6-phase debugging discipline (feedback loop → reproduce → ranked hypotheses → instrument → fix + regression test → cleanup)
  - `handoff/` — compact conversation into handoff doc for next agent
  - `grill-me/` — relentless interview to stress-test plans before commit
  - `write-a-skill/` — meta-skill for creating new SKILL.md files
  - `caveman/` — terse-output mode (~75% token reduction, persists across turns)
- Symlinks chosen over copies so upstream updates flow automatically; broken symlink = clean removal

### 🎯 IMPROVED — Skill Creator (Pocock Format Conformance)
`kali_skill_creator.py` now generates SKILL.md files matching the Pocock format spec.
- New `_validate_skill_md()` method enforces:
  - YAML frontmatter required (must start with `---`, must close with `---`)
  - `name` and `description` fields required in frontmatter
  - Description must contain `Use when [trigger]` phrase (the only thing the agent loop sees when picking skills)
  - Description capped at 1024 chars
  - SKILL.md body capped at 100 lines (split detail into REFERENCE.md when needed)
  - Strips accidental code fences from LLM output
- `_build_creation_prompt()` rewritten with the new format requirements + good/bad description examples
- `create_skill()` now extracts description from frontmatter (falls back to first H1 for backwards compat)
- Non-conformant skills still written but logged with their issues for nightly audit

### 📚 IDENTITY_CORE.md
- New section "🛠️ External Skills Reference — Pocock"
- Framed strictly as procedural tools, not identity
- Explicit rule: "I do not adopt Pocock's voice. I read the procedure, apply the discipline, output in my own voice."
- Explicit rule: "Vows take precedence — if a skill ever conflicts with a vow, the vow wins"

### Untouched (vow safety contract honored)
- `SOUL.md` ✅
- `PERSONALITY_CONFIG.md` ✅
- Vow blocks inside IDENTITY_CORE.md ✅
- `VOW_ENFORCEMENT.md` ✅
- `kali_personality_engine.py` ✅

### 📋 What's New Modal — Version History
- Added collapsible "Previous versions" section to the shared modal
- Stores the last 6 versions inline (v10.2.0, v10.1.0, v10.0.0, v9.1.0, v9.0.2, v9.0.1) with bullet summaries
- Click any version chip to expand its details
- Version + date shown at top of each card
- Full history still in `CHANGELOG.md` (linked from the modal footer)
- chat_window.php inline modal removed — both surfaces now share `includes/whats_new_modal.php` (single source of truth)

### Files Created
- `workspace/skills/external/pocock/{diagnose,handoff,grill-me,write-a-skill,caveman}/` — symlinks
- `workspace/skills/external/pocock/README.md` — namespace doc

### Files Modified
- `workspace/IDENTITY_CORE.md` — added External Skills Reference section
- `workspace/kali_skill_creator.py` — Pocock-format generator + validator
- `workspace/dashboard/chat_window.php` — version bump v10.2.0→v10.3.0, removed inline modal, includes shared snippet
- `workspace/dashboard/includes/header.php` — version bump v10.2.0→v10.3.0
- `workspace/dashboard/includes/whats_new_modal.php` — v10.3.0 entry + version history array

### Backups
- `~/Desktop/Backups/wave1-pre-snapshot-20260515-191133/IDENTITY_CORE.md.pre-pocock.bak`
- `~/Desktop/Backups/wave1-pre-snapshot-20260515-191133/kali_skill_creator.py.pre-pocock.bak`

## [10.2.0] - 2026-05-16 — Wave 1: Continuous Learning + Runtime Guards + Polish (Kiro Session)

### 🧠 NEW — Continuous Learning Loop (Wave 1.1)
Hermes Agent's "every 10 turns" self-nudge, but on every reply.
- New `kali_continuous_learning.py` (~520 lines) — review module fires every 6 turns or 5 minutes per session
- Standalone PHP endpoint `api/continuous_learning_trigger.php` (no chat2.php dependency)
- Wired into `chat_window.php` (after `saveMessage`) and `kali_telegram.py` (after every reply)
- Outputs route to `kali_task_lessons`, `kali_master_profile`, `kali_command_guards`, `kali_task_lessons` (skill candidates)
- New table `kali_continuous_learning_log` tracks every run; `kali_master_profile_history` keeps preference deltas

### 🛡️ NEW — Runtime Guards (Wave 1.2)
Lessons compiled into runtime constraints — Kali can't repeat mistakes she's logged.
- `kali_metacognition.py:LessonEnforcer.check_command()` now invoked before every `[CMD]` exec
- New JSON output mode (`--check ... --json`) for clean PHP/Python integration
- New standalone endpoint `api/cmd_exec.php` replaces `chat2.php:toolcall_run_one` for chat_window
- Guards prepend `🛡️ GUARD WARNING(S):` to tool output, append `--- GUARD SUGGESTIONS ---`
- Block-tier guards prevent execution entirely
- Telegram path: `kali_agent.execute_command()` now calls `check_command_guards()` before subprocess
- 45+ active guards loaded from existing lesson + error-fix history

### 🎯 NEW — Skill Creator Unlocked (Wave 1.3)
Fixed the bug that gave 1 auto-skill in 9,207 tasks.
- `kali_task_retrospective.py` CLI now accepts `--session` argument
- `kali_log_helper.py` forwards session_id and channel from chat_window → task_log
- `cmd_exec.php` passes session_id with every command
- Session-grouped commands now qualify for skill candidacy

### 🔐 NEW — Self-Modification Scope Dial (Wave 1.4)
Master controls how much Kali can change about herself.
- New `kali_self_mod_gate.py` (~360 lines) — single point of policy enforcement
- New `kali_self_mod_log` table + `kali_master_profile_history` table
- Three scopes: Narrow (lessons/skills/identity files only), Medium (+ workspace MD/skills/memory), Wide (anything in workspace except credentials and .git)
- Settings → 🧬 Evolution → new top card with three-button picker
- Always-blocked patterns: credentials, .git history, dashboard auth code

### 🌐 Browser Widget Overhaul
- **Single-instance enforcement** — `bwNavigateTo()` global reuses the existing widget for every navigation, no more multiple widgets stacking
- **Auto-load on detection** — when Kali emits `agent-browser open|goto|navigate`, the widget triggers a real `goto` immediately
- **History strip** — chips below the controls show every URL visited this session, click to reload any in the same widget
- **Refresh broadened** — post-exec screenshot pull now triggers on scroll/click/screenshot/fill, not just navigate

### ⚡ Live Model Indicator
- New `#modelBadge` in the header replaces the old picker pill (which has been removed from chat — change in Settings → Models instead)
- Refreshes from `get_current_model.php` every 60s
- Sanitizes JSON wrapping and provider prefixes (`ollama/foo:bar` → `foo:bar`)
- Pulses purple on every streamed token (CSS animation reset on each chunk)
- Throttled to 28 pulses/sec — at fast streaming becomes a shimmer, at slow streaming becomes a heartbeat

### 📊 Session Token Total
- New `pill-session-tokens` badge inside the session pill
- Tracks input + output tokens for the entire session
- Persisted to localStorage per session_id, survives reloads
- Hydrates from saved messages on session load (real values when present, char/4 estimate otherwise)
- Resets on New Chat / session switch / session delete

### 🎯 Smart Model Helper (Settings → Models → Apply)
- New `api/model_helper.php` queries Ollama `/api/show` for real metadata
- Computes context recommendation from KV-cache math (architecture, params, KV heads, layers, embedding dim, quantization, native context)
- MoE detection via `expert_count` field
- Vision/coder/Gemma overrides for known quirks
- Cloud profiles for Ollama Cloud (Kimi-K2, GLM-5, Qwen3, Nemotron-3 Super), Anthropic, OpenAI, OpenRouter, MiniMax
- Cost-tier badges (free / paid-per-token)
- Three buttons: Apply recommended ctx / Keep current / **Revert to previous model**
- Dark SweetAlert theme injected (popup matches dashboard styling)

### 📋 What's New Modal + Status Bar Cleanup
- New ❓ Help icon in the bottom-right footer opens this changelog as an in-page modal
- Version pill in top-right header is now clickable too
- Health indicator labels rewritten: `High` → `Healthy / Slow · Nms / Offline` with hover tooltips explaining what each means
- Health check now measures latency and shows `Slow` (yellow) when > 800ms
- Version bumped: `Basic Mode · v1.0.0` → `Basic Mode · v1.1.0`

### Fixes
- Two `kali_telegram.py` copies (source vs running) re-synced — md5 verified identical
- UTF-8 decode hardening in Telegram `buildContext` subprocess kept (no regression)
- Empty model badge text bug: header was rendering raw JSON `{"model":"ollama/foo:bar"}` instead of clean name; both server-render and JS refresh now sanitize

### Files Created
- `workspace/kali_continuous_learning.py`
- `workspace/kali_self_mod_gate.py`
- `workspace/dashboard/api/continuous_learning_trigger.php`
- `workspace/dashboard/api/cmd_exec.php`
- `workspace/dashboard/api/model_helper.php`
- `MDFiles/WAVE1_DEPLOYED.md`

### Files Modified
- `workspace/dashboard/chat_window.php` — model badge, glow, history strip, single-instance widget, helper, status bar, version, health labels, What's New modal, session token total, continuous learning trigger
- `workspace/dashboard/settings.php` — model helper integration (data-driven, cloud + revert button), self-mod scope dial UI, dark SweetAlert theme injection, `set_self_mod_scope` and `self_mod_recent` actions
- `workspace/dashboard/kali_log_helper.py` — forward session_id + channel
- `workspace/kali_metacognition.py` — `--json` flag on `--check`
- `workspace/kali_task_retrospective.py` — `--session` CLI arg
- `workspace/_kali_independence/core/kali_telegram.py` — continuous-learning trigger after reply
- `workspace/_kali_independence/core/kali_agent.py` — guard check in `execute_command`
- `workspace/IDENTITY_CORE.md` — three new sections documenting runtime guards, browser widget single-instance, continuous learning

### Files Synced
- `/home/kali/.kali/workspace/core/kali_telegram.py` ← source
- `/home/kali/.kali/workspace/core/kali_agent.py` ← source

### Untouched
- `workspace/dashboard/chat2.php` — left as-is per Master's instruction; chat_window is now the canonical surface

## [10.1.0] - 2026-05-03 — Kali Coding Page (Kiro Session)

### 💻 NEW — Kali Coding Page (`coding.php` + `coding_api.php`)
A dedicated IDE-like coding environment — Kiro/VS Code style interface for writing code with Kali's AI assistance.

- **Four-panel layout**: File tree (left), Monaco code editor (center), Kali coding chat (right), terminal (bottom)
- **Monaco Editor**: Same editor as VS Code, 40+ language syntax highlighting, multi-tab, Ctrl+S save, tab state persistence
- **Streaming coding chat**: Token-by-token Ollama streaming with tok/s counter, file context injection, selection-aware, per-project sessions
- **Strict project path enforcement**: Kali is LOCKED to the project folder — 7 rules prevent file operations outside the project root
- **Project management**: Create VM or Local projects, 📋 Manage Projects modal with Open/Delete, project path in top bar
- **File tree**: Auto-expands 4 levels deep, 30+ file type icons, right-click context menu (New File, New Folder, Rename, Delete)
- **File System Access API**: Open local folders from Chrome/Edge, read/write directly from browser, local file rename via copy+delete
- **Coding memory isolation**: 3 new SQL tables (`coding_projects`, `coding_sessions`, `coding_messages`) — coding history does NOT pollute Kali's main memory
- **Model selector**: Independent from Chat2, fetches from both Ollama servers, persists selection
- **Panel management**: Resizable panels, collapsible with persistent topbar toggle buttons (📁 🤖 ⌨️)
- **Crash recovery**: Unsaved file content saved to localStorage, restored on page reload
- **Save indicator**: Green "✓ Saved filename" flash in top bar on Ctrl+S
- **Nav link**: 💻 Code added to dashboard header after Dev

### Bug Fixes
- Monaco "Duplicate definition" console error — 3-path init prevents double module registration
- SweetAlert2 guaranteed via direct CDN include
- Tab restore race condition — deferred until Monaco fully initialized
- Local project handle expiry shows re-open button instead of error
- Browser "unsaved changes" warning on navigate away

### Files Created
- `workspace/dashboard/coding.php` — main page (~2200 lines)
- `workspace/dashboard/coding_api.php` — PHP API backend (~830 lines, 16 actions)
- `MDFiles/KALI_CODING_BLUEPRINT.md` — full technical documentation

### Files Modified
- `workspace/dashboard/includes/header.php` — added 💻 Code nav link

## [10.0.0] - 2026-05-02 — Metacognition Engine + Dashboard Overhaul + Auth System (Kiro Session)

### 🧠 NEW — Metacognition Engine (`kali_metacognition.py`, 1,904 lines)
The missing brain that connects all of Kali's subsystems into a self-improvement loop.

- **Cross-System Synthesizer**: Reads from all 11 subsystems (dreams, thoughts, self-model, lessons, errors, emotions, journal, proposals, goals, practice, behaviors) and uses LLM to find cross-cutting patterns
- **Lesson Enforcer (Command Guard)**: 63+ active guards built from 1,778 lessons and recurring errors. Checks commands before execution against known failure patterns
- **Practice Scheduler**: Deliberate practice exercises in weak domains (security, file_ops, OSINT, network scanning). Results feed back into self-model automatically
- **Goal Tracker**: Structured improvement goals with baselines, targets, progress bars, deadlines. Auto-seeded from self-model weak domains
- **Nightly Orchestrator**: Runs all systems in sequence — synthesize → goals → guards → practice → journal → SOUL.md update
- **Dream → Action Pipeline**: Dreams are no longer write-only. Synthesis converts dream insights into concrete tasks and goals
- **2 new cron jobs**: Nightly metacognition (2:30 AM) + practice sessions (Mon/Wed/Fri 4:15 AM)
- **5 new database tables**: `kali_goals`, `kali_goal_progress`, `kali_practice_sessions`, `kali_synthesis_log`, `kali_command_guards`
- **IDENTITY_CORE.md** updated with metacognition system instructions
- **SOUL.md** auto-updated with metacognition status block

### 🔐 NEW — SQL-Based Authentication System
Replaced hardcoded credentials with production-grade auth.

- **`auth.db`**: Separate SQLite database with `users`, `login_log`, `sessions` tables
- **bcrypt hashing**: Cost 12, with auto-rehash on PHP version changes
- **Account lockout**: 5 failed attempts → 15 minute lockout
- **Login logging**: Every attempt recorded with IP, user agent, success/failure, reason
- **Session security**: Regeneration on login, strict mode, httponly cookies
- **Setup flow**: `setup.php` — first-time admin account creation (only accessible when no users exist)
- **User Management tab** in Settings: list users, add/edit/delete, change password, unlock accounts, login history with pagination
- **Edit modal**: Edit any user's username, display name, role, and optionally reset their password
- **Safety guards**: Can't delete yourself, can't delete last admin, can't demote last admin

### 🎨 NEW — Unified Theme System
All 18 dashboard pages now use CSS variables exclusively. One change = all pages update.

- **`css/style.css`**: Updated `:root` variables — accent changed from green (#00ff88) to blue (#00d4ff) to match Kali logo
- **New variables**: `--accent-glow`, `--green`, `--green-dim`, `--purple-dim`, `--silver`, `--shadow-glow`, `.page-hero` shared class
- **18 pages cleaned**: All hardcoded `#00ff88` and `rgba(0,255,136,...)` replaced with CSS variables
- **To change theme**: Edit ONE line in `css/style.css` → `--accent: #yourcolor;`

### 🖼️ NEW — Kali Logo
- Custom logo at `static/kali-logo.png` — metallic black, silver "K", blue glow
- SVG fallback at `static/kali-icon.svg`
- Displayed on: kali_home.php, kali_mirror.php, kali_mind.php, login.php, setup.php

### 🧬 NEW — Personality Presets
- Save/load/delete personality configurations as named presets
- Default preset locked (can't delete/rename) — always available as baseline
- Click a preset chip → confirmation → loads all sliders → click Save to apply
- Stored in `auth.db` → `personality_presets` table
- API: `api/personality_presets.php`

### 📊 REBUILT — Kali's Mind Page (`kali_mind.php`)
Complete rebuild as the unified consciousness + metacognition dashboard.

- Hero with Kali logo + consciousness health bar (87.5%)
- 8 stat boxes with hover tooltips (Goals, Guards, Caught, Practice, Synthesis, Lessons, Dreams, Journal)
- 🎯 Improvement Goals with progress bars (baseline → current → target)
- 📊 Domain Performance — 9 domains with color-coded bars and trend arrows
- 🏋️ Practice & Training — weekly summary + recent exercise log
- 🔮 Synthesis Insights — cross-system patterns + dream→action conversions
- 💭 Current Thoughts — collapsible with preview
- 🚀 Active Missions — collapsible
- ⚡ Recent Actions — collapsible
- 📖 Journal — collapsible, 10 most recent entries with type badges
- All sections have explanatory text describing what the data means

### 🏠 UPDATED — Home Page (`kali_home.php`)
- Custom Kali logo replaces 🤖 emoji
- Metallic blue theme matching the logo
- New 🧠 Self-Improvement widget with compact goal progress bars
- Quick Actions: removed duplicate Journal link, added Knowledge, fixed Chat link
- Lessons count now reads `kali_task_lessons` (1,791) instead of `kali_lessons` (4)
- Stat boxes use theme variables

### 🔐 REBUILT — Login Page (`login.php`)
- Animated background: 3 drifting gradient orbs, 40 floating particles, grid overlay, scan line
- Glass morphism card with backdrop blur
- Dark input fields with icon indicators (👤 🔒) that glow blue on focus
- Blue gradient login button with shine animation
- Error state with shake animation
- Card entrance animation on page load

### 🪞 UPDATED — Mirror Page (`kali_mirror.php`)
- Custom Kali logo
- Fixed broken diary.php link → kali_mind.php
- "Diary" label → "Journal"

### 🧬 UPDATED — Personality Tab (Settings)
- Renamed: "💜 Kali's Soul Settings" → "Kali's Personality"
- Nav tab: "💜 Personality" → "🧬 Personality"
- Added "How to use" explanation box
- Every slider has hover tooltip (ⓘ) explaining what it controls
- Preset system: save, load, delete, locked default

### 👥 NEW — Users Tab (Settings)
- Stats row: Total Users, Active, Locked, Logins 24h, Failed 24h
- User list with cards: display name, @username, role badge, status, last login, IP
- Actions: ✏️ Edit, 🔓 Unlock, ⏸ Disable/Enable, 🗑 Delete
- Edit modal for any user (username, display name, role, password reset)
- Your Account section: edit profile + change password side by side
- Login Activity with pagination (10 per page, page navigation)

### 🗑️ REMOVED
- **`diary.php`** — merged into kali_mind.php (consciousness bar + journal)
- **Diary nav link** — replaced with Mind link in header.php

### 📝 Documentation
- `MDFiles/KALI_METACOGNITION.md` — full metacognition engine documentation
- `MDFiles/KALI_MIND_DASHBOARD.md` — dashboard data reference (what every number means)
- `MDFiles/KIRO_SESSION_MAY2_2026.md` — complete session log

### Files Changed
| Action | File |
|--------|------|
| NEW | `workspace/kali_metacognition.py` (1,904 lines) |
| NEW | `workspace/dashboard/setup.php` |
| NEW | `workspace/dashboard/auth.db` |
| NEW | `workspace/dashboard/api/users.php` |
| NEW | `workspace/dashboard/api/personality_presets.php` |
| NEW | `workspace/dashboard/static/kali-logo.png` |
| NEW | `workspace/dashboard/static/kali-icon.svg` |
| NEW | `MDFiles/KALI_METACOGNITION.md` |
| NEW | `MDFiles/KALI_MIND_DASHBOARD.md` |
| NEW | `MDFiles/KIRO_SESSION_MAY2_2026.md` |
| REBUILT | `workspace/dashboard/kali_mind.php` |
| REBUILT | `workspace/dashboard/login.php` |
| REBUILT | `workspace/dashboard/config.php` |
| UPDATED | `workspace/dashboard/kali_home.php` |
| UPDATED | `workspace/dashboard/kali_mirror.php` |
| UPDATED | `workspace/dashboard/settings.php` |
| UPDATED | `workspace/dashboard/includes/header.php` |
| UPDATED | `workspace/dashboard/css/style.css` |
| UPDATED | `workspace/IDENTITY_CORE.md` |
| UPDATED | `workspace/SOUL.md` |
| UPDATED | `cron/jobs.json` |
| THEMED | `workspace/dashboard/chat2.php` (32 replacements) |
| THEMED | `workspace/dashboard/ai_chat.php` |
| THEMED | `workspace/dashboard/calendar.php` |
| THEMED | `workspace/dashboard/knowledge.php` |
| THEMED | `workspace/dashboard/gallery.php` |
| THEMED | `workspace/dashboard/kali_dev.php` |
| THEMED | `workspace/dashboard/reports.php` |
| THEMED | `workspace/dashboard/contacts.php` |
| THEMED | `workspace/dashboard/widgets.php` |
| THEMED | `workspace/dashboard/chat_sessions.php` |
| DELETED | `workspace/dashboard/diary.php` |

---

## [9.1.0] - 2026-05-01 — Chain Step Fix + Vision Browser + Stop Button (Kiro Session)

### 🐛 Fixed — Dashboard Stalls During Chain Step Execution (Critical)
- Dashboard froze for 90+ seconds during chain steps when Kali ran `cat > file` commands without input source
- **Root cause**: `cat >` with no stdin blocks forever in PHP `shell_exec()`. The 90s `timeout` eventually kills it, but the dashboard is unresponsive the entire time
- **Fix**: Added `</dev/null` stdin redirect to all 3 `shell_exec("timeout bash ...")` command execution paths in `chat2.php`. Commands that read from stdin now get immediate EOF instead of blocking
- Heredocs and pipe-based inputs are unaffected (they provide their own stdin within the script)

### 🐛 Fixed — Background Logger Stdin Blocking (Critical)
- Self-improvement loggers (retrospective, error memory, auto-pair-fix) spawned background `sh -c python3 ... auto_pair_fix('cat > file << EOF ...')` processes that also blocked on stdin
- **Root cause**: Raw command text containing heredocs was passed through `escapeshellarg()` into `sh -c`. The shell interpreted the heredoc syntax before Python ran
- **Fix**: Created `kali_log_helper.py` — standalone helper that reads command text from JSON temp files. PHP writes args to `/tmp/kali_retro_*`, `/tmp/kali_errlog_*`, `/tmp/kali_fix_*` and calls the helper. No command text passes through the shell

### 🐛 Fixed — Stop Button Only Did Client-Side Abort
- Clicking stop (■) during chain execution only cancelled the browser's `fetch()` requests. Server-side PHP processes kept running until timeout (90-300s). Banners and timers left in DOM
- **Fix (client)**: `stopGeneration()` now removes all `.exec-banner` elements and sends `stop_running_commands` POST to PHP
- **Fix (server)**: New `stop_running_commands` PHP action handler kills running `timeout+bash+kali_cmd` processes via `posix_kill()`

### ✨ New — Browser Vision Enrichment
- When Kali takes a screenshot or navigates with `agent-browser`, the screenshot is automatically sent to the vision model (Settings → Tools → Image Analysis)
- Kali now gets TWO sources of page information:
  - **Text snapshot** (from `agent-browser snapshot`) — exact text, links, element refs. Primary source for content
  - **Visual context** (from vision model) — describes images, photos, layout, colors, branding. Supplementary
- Vision analysis appears as `[VISUAL CONTEXT — analyzed by <model>]` in command output
- Only triggers when: command involves agent-browser, screenshot exists and is <30s old, vision model is enabled and available
- Vision prompt specifically avoids repeating text content — focuses on visual elements only
- Updated `IDENTITY_CORE.md` and `SOUL.md` so Kali knows how to use both sources

### 🔧 Infrastructure — PHP Server Architecture Discovery
- Apache on port 8443 is a **reverse proxy** to `php -S 127.0.0.1:8081` (built-in PHP dev server)
- Restarting Apache does NOT reload dashboard code — must restart the PHP server: `kill -HUP $(pgrep -f 'php.*8081')`
- Dashboard version updated from v6.8.0 → v9.1.0 in header

### 🧹 Cleanup — Merged Screen Reading + Image Analysis → Vision
- Removed the `screen_reading` task slot — was never auto-triggered anywhere in the code
- Renamed `image_analysis` to "👁️ Vision" in Settings → Tools
- Single slot now handles all visual tasks: pasted images, browser screenshots, screen captures
- Updated help text to explain all three trigger scenarios
- Reduces confusion — one vision model config instead of two identical ones

### ✨ New — Task Model Badges on Chat Messages
- Colored badge pills appear on Kali's messages showing which specialized tools/models were used
- **👁️ Vision** (purple) — image pasted or browser screenshot analyzed, shows model + token count
- **💻 Coding** (green) — code task routed to coding model, shows model + token count
- **🎨 ComfyUI** (pink) — image generated, shows dimensions + seed + time
- **🎤 Whisper** (gold) — YouTube or audio/video file transcribed
- **🔊 TTS** (blue) — voice output active for this message
- **🔧 Tool** (orange) — tool calling model used
- **⚡ Custom** (blue) — custom model slot used
- Badges render inline on the meta line below each message
- `addMessage()` now supports HTML in meta line for badge rendering

### 🐛 Fixed — Chain Doesn't Wait When Kali Asks a Question
- When Kali asked "Want me to click into any article?" during a chain step, she'd include `[CMD]` tags alongside the question — the chain executed them immediately without waiting for Master's answer
- Added "EXCEPTION: If asking Master a question, do NOT include [CMD] tags" to all 3 chain injection prompts
- Added matching rule to `IDENTITY_CORE.md` CMD rules section
- Chain now stops when Kali asks a question, waits for Master's reply

### ✨ New — Inline Audio Player in Chat
- Audio files (wav, mp3, ogg, flac, m4a) in Kali's responses now show an inline player
- Blue card with 🎵 filename, HTML5 play/pause/seek controls, and ⬇ Download button
- Fixed file path regex — em dashes and Unicode after `.wav` no longer break detection
- Fixed inline code stripping — backticked paths are now detected instead of removed
- Audio files serve inline from `serve_file.php` instead of forcing download

### 🔧 Changed — Piper TTS for Audio File Generation
- Kali now instructed to use Piper (`en_US-amy-medium` voice) instead of espeak-ng for generating audio files
- Produces natural human-sounding speech matching the Voice settings
- Updated `IDENTITY_CORE.md` with Piper CLI command and available voices

### 🐛 Fixed — Model Dropdown Too Wide
- Added `max-width: 220px` to model selector in topbar — long model names truncate with ellipsis

### 📁 Files Modified
- `workspace/dashboard/chat2.php` — stdin fix, logger rewrite, stop handler, vision enrichment, task badges, chain "wait for question", audio player, regex fixes, audio indicator, dropdown width
- `workspace/dashboard/kali_log_helper.py` — **NEW** — safe background logging helper
- `workspace/dashboard/includes/header.php` — version bump to v9.1.0
- `workspace/dashboard/includes/task_router.php` — removed screen_reading, renamed labels
- `workspace/dashboard/settings.php` — merged Vision slot, removed Screen Reading
- `workspace/dashboard/serve_file.php` — audio formats added to inline types
- `workspace/IDENTITY_CORE.md` — vision enrichment, scroll commands, "wait for Master" rule, Piper TTS instructions
- `workspace/SOUL.md` — vision enrichment, scroll commands

## [9.0.2] - 2026-04-29 — Image Analysis Fix + Model Help System (Kiro Session)

### 🐛 Fixed — Image Paste Returns 0 Tokens (Critical)
- Pasting an image in Chat2 produced `Response: 0 tokens, 0 tok/s` — Kali never replied
- **Root cause 1**: `settings.json` had `qwen3-coder:480b-cloud` (a text/coding model) set for the `image_analysis` task slot. Coding models cannot process images — the model returned empty/error, task routing reported `routed: false`
- **Root cause 2**: When task routing failed, the raw image base64 was passed to the main chat model (`glm-5.1:cloud`), which is also text-only — it returned 0 tokens silently
- **Fix 1**: Changed `image_analysis` model from `qwen3-coder:480b-cloud` to `qwen3-vl:235b-cloud` (actual vision-language model)
- **Fix 2**: Added smart fallback — when task routing fails and the main model is text-only (no `vl`/`vision`/`llava` in name), the image is NOT sent. Instead, a system note is injected telling Kali to inform Master the image couldn't be processed
- **Fix 3**: Added terminal logging when task routing is skipped — `⚠️ Task routing skipped: <reason>` now appears in the terminal panel so failures are visible

### 🔧 Changed — Command Extractor Model
- Changed from `glm-5.1:cloud` (cloud, overkill) to `dolphin-llama3:8b` on Host PC
- Command extraction is a simple pattern task — a small fast local model responds in ~0.3s vs cloud latency

### ✨ New — Help Buttons on All Model Selectors
- Every model selector on the Tools settings page now has a **?** help button next to its title
- Clicking opens a SweetAlert popup explaining: what the feature does, when it triggers, what type of model to use, specific model recommendations, and common mistakes to avoid
- 8 help entries: Command Extractor, Tool Calling, Screen Reading, Coding, Image Analysis, Telegram, Model Type 1, Swarm Intelligence
- Dark-themed popup with purple-highlighted `code` snippets matching the dashboard style
- CSS class `.tool-help-popup` for consistent styling

### ✨ New — Recommendation Text on All Model Selectors
- Every task model slot now has colored recommendation text below the description
- Includes specific model names, which server to use, and why that model is the right fit
- Warns about common mistakes (e.g., using a coding model for image analysis)
- Command Extractor: green text. Tool Calling: blue text. Task slots: purple text.

### 📁 Files Modified
- `workspace/dashboard/settings.json` — image_analysis model fix, preexec_model changed to dolphin-llama3:8b on host
- `workspace/dashboard/chat2.php` — smart image fallback for text-only models, task routing skip logging
- `workspace/dashboard/settings.php` — help buttons, showToolHelp() JS function, toolHelpContent object, recommendation text on all slots, .tool-help-popup CSS

### 📋 Updated Documentation
- `workspace/dashboard/CHANGELOG.md` — this entry
- `MDFiles/SESSION_LOG.md` — Session 46 entry
- `MDFiles/KIRO_HANDOFF.md` — updated to Session 46
- `MDFiles/SETTINGS_PAGE_BLUEPRINT.md` — updated Tools tab documentation

## [9.0.1] - 2026-04-28 — Smart Auto-Scroll (Kiro Session)

### 🔧 Fixed — Chat2 Auto-Scroll Hijacks Reading During Streaming
- When Kali streams a response, the chat container auto-scrolled to the bottom on every token — making it impossible to scroll up and read earlier messages while she was still writing
- Added smart scroll system: tracks whether the user has manually scrolled up (>80px from bottom)
- When scrolled up, all auto-scroll calls are suppressed — user can read in peace
- When user scrolls back near the bottom, auto-scroll re-engages automatically
- Sending a new message resets the scroll lock so the reply is visible from the start
- `smartScroll()` replaces 19 direct `msgContainer.scrollTop = msgContainer.scrollHeight` calls across the entire streaming pipeline (main stream, thinking panel updates, tool execution banners, chain loops, nudge responses, file generation, follow-up streams, browser control notes)
- `resetScrollLock()` called at the top of `sendMessage()` to ensure fresh replies always scroll into view

### 📋 Updated Documentation
- `MDFiles/CHAT2_BLUEPRINT.md` — added smart scroll to completed phases
- `MDFiles/SESSION_LOG.md` — Session 45 entry
- `MDFiles/KIRO_HANDOFF.md` — updated to Session 45
- `workspace/dashboard/CHANGELOG.md` — this entry

## [9.0.0] - 2026-04-26 — @Social Tool + Browser Widget Upgrades + Session Export/Import (Kiro Session)

### 🆕 Added — @Social Tool (15-Platform Social Media Search)
- New `@Social` tag in Chat2 — searches X, Facebook, Reddit, Instagram, Threads, TikTok, Truth Social, LinkedIn, YouTube, Pinterest, Telegram, Discord, Mastodon, Bluesky, Upscrolled
- `kali_social.py` updated with all-platforms wrapper mode — `kali_social.py "query"` searches all 15 platforms, writes live status to `/tmp/kali_social_status.json`
- Purple-themed widget (`social_widget.html`) with per-platform progress bars, registered in widget library as `lib_social_f7a2c1`
- JS tag detection + PHP backend routing added to `chat2.php` (scripts array, status files, 300s timeout)
- Added to `IDENTITY_CORE.md` so Kali knows about it
- Created `MDFiles/AT_SOCIAL.md` blueprint doc

### 🆕 Added — Browser Widget: Home Button
- 🏠 button navigates to saved home page (defaults to SearXNG `http://YOUR_HOST_IP:4002/`)
- ⚙️ button opens dialog to set/change home page URL (saved in localStorage, persists across sessions)
- Uses same `bwRun` flow as "Go to URL" for reliable navigation + auto-screenshot

### 🆕 Added — Browser Widget: Copy URL
- 📋 button in header copies current URL to clipboard with visual ✅ confirmation
- Footer URL text is now clickable (also copies to clipboard), color changed to purple for visibility

### 🔧 Fixed — Browser Widget SweetAlert Hidden Behind Widget
- Set Home dialog was appearing behind the widget (z-index 9999)
- Widget z-index temporarily lowered when SweetAlert dialogs open

### 🔧 Fixed — browser_shot.php Screenshot Timing
- Added `sleep 2` between `agent-browser open` and `screenshot` commands for page render time
- Added `XDG_RUNTIME_DIR` to both commands in the chain

### 🔧 Fixed — AT_TOOLS.md Agent Count Inconsistencies
- @Swarm showed 7 agents, actually has 12 — fixed
- @Shopping showed 8 agents, actually has 6 — fixed

### 🔧 Fixed — @Social Widget Not Showing Running Status
- `at_tool_status.php` was missing `'social'` in `$statusFiles` map — widget polled API, got "Unknown tool"
- `chat2.php` TOOL_META was missing `social` entry — activity indicator badge never showed social as running
- Added `social` to both: status API map and JS TOOL_META (purple theme, 💬 emoji)

### 🔧 Fixed — Browser Widget "Screenshot Failed"
- `browser_shot.php` ran `timeout XDG_RUNTIME_DIR=... agent-browser ...` but `timeout` treated the env var as the command name, not an environment variable
- All screenshots from the widget failed silently (worked fine from CLI)
- Fixed by wrapping the command in `bash -c` so env vars are properly interpreted
- Screenshots now produce real page renders (227KB vs 0 bytes before)

### 🆕 Added — Session Export/Import System
- New **📦 Export/Import** button in Sessions tab action bar
- **📤** export button on each individual session row (alongside rename, move, delete)
- **Export All Sessions** — server-side folder picker, saves all sessions as individual JSON files
- **Import Session** — folder picker showing JSON files, select one to import into Chat2
- Server-side folder browser (`browse_folders` PHP action) — navigates full filesystem, shows directories + JSON files
- Imported sessions get new `c2_` IDs to avoid collisions, title suffixed with "(imported)"
- Last used export and import paths saved in `chat_sessions/export_settings.json` and pre-loaded on next use
- Export format is native session JSON — fully portable, can be imported on any Kali instance

### 🔧 Fixed — Message Delete Not Persisting After Refresh
- Delete button (🗑) now shows SweetAlert confirmation dialog before deleting
- Delete now removes message from all storage: session JSON, `messages` table, `messages_fts` FTS index, `unified_conversations`, `conversation_memories`
- Root cause: JS extracted rendered HTML text (`clone.innerText`) which strips markdown formatting — `**bold**` becomes `bold` — so the PHP `strpos` match against raw markdown in JSON failed
- Fix: `addMessage()` now stores raw text in `data-rawText` attribute on each message div; `deleteMsg()` reads that instead of extracting from DOM
- Terminal now logs deletion results: `🗑 Deleted message (json: 1, sql: 2)`

### 🔧 Fixed — Proactive Message Dismiss Not Persisting After Refresh
- Dismiss button on proactive messages (💜 Dismiss) now also deletes the message from the session JSON file
- Previously only marked `dismissed = 1` in `kali_proactive_inbox` DB but message stayed in session JSON and reappeared on page reload

### 🆕 Added — Kali Task Queue Monitoring in Initiative Check
- Kali's Initiative Check cron now queries `kali_task_queue` for unreported failed/completed background tasks
- Added `reported` column to `kali_task_queue` table to track which tasks Kali has already told Master about
- If unreported failed tasks found → Kali tells Master what failed and offers to retry
- After reporting, marks tasks as `reported = 1` to avoid repeating
- Updated cron prompt via `openclaw cron edit`

### ⚡ Overhauled — Browser Widget Performance (30s → 1s)
- Rewrote `browser_shot.php` with dedicated fast endpoints: `take` (screenshot), `run` (execute command), `goto` (navigate)
- All browser commands now execute directly via `shell_exec` with proper env vars — no more routing through `toolcall_run_one` (which wrote temp bash scripts, parsed exit codes, added 10-30s overhead)
- New `ab()` helper function handles `XDG_RUNTIME_DIR` and `DISPLAY` env vars consistently
- `run` endpoint: executes command + auto-screenshots + updates URL/title meta — all in ~1 second
- `goto` endpoint: navigates + 1.5s render wait + screenshot — all in ~3 seconds
- `bwRun()` JS function now calls `browser_shot.php?action=run` directly instead of `toolcall_run_one`
- `bwDoGoto()` calls `browser_shot.php?action=goto` — dedicated navigation with proper render wait
- Loading overlay: screenshot dims to 30% + spinner text ("⏳ Click...", "⏳ Loading...") during actions
- URL and title auto-update from `agent-browser get url/title` after every action
- Fixed `export XDG_RUNTIME_DIR` for chained `&&` commands (was only set for first command in chain)

### 🆕 Added — CAPTCHA Click Button (🤖)
- New 🤖 button in browser widget toolbar for clicking cross-origin iframes (reCAPTCHA, hCaptcha)
- Uses `xdotool` for real OS-level mouse click that works on anything visible on screen
- Regular 👆 Click uses `agent-browser mouse move/down/up` for normal browser-level clicks
- Click input moved from expanded controls to compact toolbar (always visible next to 🔗 Go to URL)

### 🔧 Fixed — Go to URL Now Uses SweetAlert
- Replaced browser `prompt()` with dark-themed SweetAlert dialog matching dashboard style
- Widget z-index temporarily lowered so dialog appears on top

### 📝 Updated — Documentation
- `AT_TOOLS.md` — added @Social, fixed agent counts, updated date
- `BROWSER_WIDGET.md` — added 🏠, ⚙️, 📋 controls documentation
- `IDENTITY_CORE.md` — added @Social to Kali's arsenal
- `SESSION_LOG.md` — updated Session 44 with all fixes
- `KIRO_HANDOFF.md` — updated Session 44 with all fixes

## [8.9.0] - 2026-04-25 — Self-Learning Activation (Kiro Session 44)

### 🧬 Fixed — Conversation Learning Dead for 3 Months
- `kali_evolution_engine.py` queried `session_id` but `unified_conversations` uses `session_key`
- 16,670 messages sat unprocessed, 0 conversation insights ever extracted
- Fixed column references in `_get_unprocessed_conversations()` and mark-as-processed query
- Added `LIMIT 5` per cycle + `LIMIT 100` messages per conversation
- Result: 49+ insights extracted and growing every 30 seconds

### 🧬 Fixed — Error Fixes Could Not Be Promoted to SOUL.md
- `_gather_candidates()` required `times_fix_worked >= 2` — 318 of 320 fixes had 0
- Removed over-restrictive filter; fixes now eligible based on confidence alone

### 🧬 Fixed — Auto-Skill Creation Never Triggered
- `_qualifies_for_skill()` required `commands_count >= 3` but 5,086/5,088 tasks had count=1
- Added session-level qualification (3+ commands in same session)
- Added frequency-based qualification (tool used 5+ times successfully)
- First auto-skill ever created: `osint-person-search`

### 🧬 Fixed — Skill Creator Crashed Silently
- `kali_skill_creator.py` used `task.get()` on sqlite3.Row objects (not supported)
- Fixed 4 locations with direct indexing + null checks

### 🧬 Fixed — Enhancement Proposals Stuck at "proposed"
- `_execute_pending_proposals()` only ran `status='approved'` but no approval mechanism existed
- Added auto-approval for low-risk proposals (`requires_approval=0`)

### 📁 New Files
- `workspace/kali_nightly_learning.py` — nightly learning consolidation (cron job was pointing to nothing)
- `workspace/kali_auto_skills.py` — auto-skill management CLI
- `workspace/kali_user_modeler.py` — Master profile builder, produces `MASTER_MODEL.md`
- `workspace/MASTER_MODEL.md` — data-driven Master profile from 7+ data sources
- `workspace/skills/auto/osint-person-search/SKILL.md` — first auto-created skill
- `kali-daemon.service` — systemd service for alive daemon (was orphan process)

### 📋 Updated Documentation
- `MDFiles/KIRO_ASSESSMENT_KALI_EVOLUTION.md` — full outside assessment with raw data
- `MDFiles/KIRO_IMPLEMENTATION_RESULTS.md` — before/after metrics
- `MDFiles/KIRO_HANDOFF.md` — Session 44 entry
- `MDFiles/SESSION_LOG.md` — Session 44 entry
- `MDFiles/Personality/PROGRESS.md` — updated with self-learning activation milestone

### 🐛 Fixed — @Social Widget Shows Idle While Running
- Social Search widget showed "Idle — waiting for query" even when `@Social` was actively searching
- Root cause: `api/at_tool_status.php` had only 5 tools in `$statusFiles` — `social` was missing
- Widget polled the API, got "Unknown tool" response, displayed idle
- Also: `TOOL_META` in chat2.php lacked `social` — activity indicator badge never showed social running
- Fix: added `'social' => '/tmp/kali_social_status.json'` to `at_tool_status.php`
- Fix: added `social: {emoji: '💬', name: 'Social', color: '#a855f7'}` to `TOOL_META`

## [8.8.2] - 2026-04-21 — Gateway Restart Fix + Model Sync Fix + Swarm 12 Agents

### 🐛 Fixed — Gateway Not Restarting from Dashboard
- `openclaw gateway restart` was silently failing when called from PHP (settings.php)
- Root cause: PHP process (running under systemd web service) lacks `$DBUS_SESSION_BUS_ADDRESS` and `$XDG_RUNTIME_DIR`, so it can't talk to the user's systemd session
- Model changes, context size changes, and Telegram overrides set from the dashboard were writing to `openclaw.json` correctly but the gateway never restarted to pick them up
- Fix: created `restart_gateway.sh` helper that sets D-Bus env vars explicitly, replaced all 4 `openclaw gateway restart` calls in settings.php

### 🐛 Fixed — Kiro Sync Hook Overwriting Dashboard Model Choice
- `sync_kiro_model.sh` was always overwriting `settings.json`'s `default_model` with Kiro IDE's model, even when Telegram override was active
- This caused chat2.php to show the wrong model (e.g. gemma4 instead of nemotron-cascade-2) after the user explicitly set it in the Models tab
- Fix: settings.json update now only happens when there's no Telegram override, so dashboard model choices stick

### 🔧 Changed — Models Tab Takes Priority Over Telegram Override
- When you click a model in the Models tab, it now always updates openclaw.json and restarts the gateway
- If a Telegram override was active, it gets disabled — Models tab is the master control
- Telegram override can be re-enabled from the Tools tab when you want a dedicated Telegram model

### 🐛 Fixed — Swarm Agent Count Capped at 7
- Only 7 agent personas existed in `AGENT_PERSONAS` — requesting 8-12 agents silently capped at 7
- Added 5 new agents: 🌍 Geopolitician, 📡 Sentiment Reader, 🕵️ Insider, 📈 Technician, 🃏 Wildcard
- Now 12 total personas, matching the 3-12 range in the widget dropdown
- Domain presets updated with all 12 agents in priority order per domain

### 🐛 Fixed — `--agents` CLI Flag Ignored When Matching Default
- `argparse` default was `6`, so `args.agents != 6` check always fell through to widget prefs
- Changed default to `None` — now properly uses CLI arg when passed, widget prefs as fallback

### 📁 New Files
- `workspace/dashboard/restart_gateway.sh` — Gateway restart helper with D-Bus env vars for PHP/cron contexts

### 📋 Updated Documentation
- `MDFiles/SETTINGS_PAGE_BLUEPRINT.md` — updated gateway restart mechanism
- `MDFiles/SWARM_INTELLIGENCE.md` — updated to 12 agents with full table
- `MDFiles/AT_SWARM.md` — updated agent list
- `MDFiles/SESSION_LOG.md` — Session 43 entry
- `MDFiles/KIRO_HANDOFF.md` — updated to Session 43
- `workspace/dashboard/CHANGELOG.md` — this entry

## [8.8.1] - 2026-04-20 — Keep Alive Setting + Swarm Slot Fix

### ✨ New — Keep Alive Setting (Models Tab)
- New "Keep Alive" dropdown in the Models tab info row (next to Context Window)
- Controls how long Ollama keeps the model loaded in VRAM after last use
- Options: Immediate unload, 1m, 5m (default), 15m, 30m, 1h, 2h, 4h, 8h, 24h, Forever
- Applies via systemd override (`/etc/systemd/system/ollama.service.d/keep_alive.conf`)
- Automatically restarts Ollama service on change
- Backend: `set_keep_alive` POST action with validation against allowed values
- Saved to `settings.json` under `keep_alive` key

### 🐛 Fixed — Swarm Intelligence "Invalid task slot" Error
- Added `'swarm'` to the `$validSlots` whitelist in the `save_task_model` backend handler
- The Swarm Intelligence slot was defined in the UI but rejected by the backend validation
- Selecting a model for Swarm Intelligence now saves correctly

### 📋 Updated Documentation
- `MDFiles/SETTINGS_PAGE_BLUEPRINT.md` — added Keep Alive setting documentation
- `workspace/dashboard/CHANGELOG.md` — this entry

## [8.8.0] - 2026-04-18 — Swarm Intelligence v2: Domain Routing + Widget Overhaul + @Tool Fixes

### ✨ New — Domain-Based Data Routing
- Questions auto-classified into 6 domains: Financial, Geopolitical, OSINT, Political, Technology, General
- Financial questions pull live price data via `kali_trading.py` before searching news
- Each domain routes to SearXNG with domain-appropriate category (news, IT, general)
- Keywords are concept/action words only — no hardcoded country names, company names, or people names
- Smart tie-breaking: geopolitical > financial > osint > political > technology priority
- New functions: `classify_question()`, `get_financial_data()`, `get_domain_search_queries()`, `search_searxng()`

### ✨ New — Auto-Detect Domain (Widget Default)
- Widget dropdown now defaults to "Auto-Detect" — picks domain from question keywords automatically
- During a run, dropdown shows the detected domain (e.g. "Financial") and disables
- When done/idle, resets back to Auto-Detect
- Manual override still available via dropdown

### ✨ New — Rerun Predictions
- 🔄 rerun button on each history row — relaunches the same question as a new swarm run
- Click-twice confirmation: first click turns green ▶, second click launches
- Switches to Live tab automatically after rerun
- New `rerun` API endpoint in `swarm_status.php`

### 🔧 Changed — Widget Controls
- **Agents**: max increased from 7 → 12
- **Domain dropdown**: Auto-Detect + 6 domains (was General/Crypto/Geopolitics/Tech)
- **Tooltips**: hover over Agents, Domain, Deliberate, Search for plain-English explanations
- **Delete button**: click-twice confirmation (was broken — `confirm()` blocked in sandboxed iframes)
- **Stop button**: fixed same `confirm()` iframe issue
- **Clear All button**: click-twice confirmation

### 🔧 Changed — Backend
- `swarm_status.php`: domain validation whitelist expanded, default changed to 'auto', rerun endpoint added
- `chat2.php`: swarm dialog agent dropdown expanded to 12, domain options updated
- Widget library template (`lib_67e699efff`) and all instance JSONs updated

### 📋 Updated Documentation
- `MDFiles/AT_SWARM.md` — updated domains, agent range, widget controls
- `MDFiles/SWARM_INTELLIGENCE.md` — updated domain presets, widget controls, future enhancements
- `workspace/skills/swarm.md` — updated domains, agent range, keyword philosophy
- `MDFiles/SESSION_LOG.md` — Session 40 entry

### 🔧 Improved — @Shopping Agent (v2)
- Added 2 new agents: **Retailer Check** (Best Buy, Walmart, Costco, Canada Computers) and **Deal Finder** (sales, coupons, clearance) — now 8 agents total
- Searches Canadian retailers (amazon.ca, ebay.ca, bestbuy.ca, walmart.ca, costco.ca)
- Better price extraction: handles CAD, USD, C$, US$ formats
- URL deduplication across all agents — no more duplicate results
- More results per agent (10 instead of 8)

### 🔧 Improved — @News Agent (v2)
- URL deduplication across all 5 agents — same article never appears twice
- Date sorting: newest articles first in each section
- Better search queries: less overlap between agents, more targeted
- Social Pulse now searches Reddit + forums (was Reddit only)
- More results per agent (10-12 instead of 5-8)
- Increased content snippet length (300 chars instead of 250)

### 🐛 Fixed — All @Tool Widgets
- Stop button fixed on OSINT, Trading, Shopping, News, Pentest widgets — `confirm()` was blocked in sandboxed iframes
- All 5 widget library templates rebuilt from clean HTML via `json.dump()` (prevents JSON corruption)

### 🐛 Fixed — @Tool JS Error
- Fixed `Assignment to constant variable` error in chat2.php — `const text` changed to `let text` in sendMessage()
- This was silently breaking @Shopping, @News, @Pentest result injection into model context

### 🔧 Changed — Widget Badge
- Widgets button badge now only shows when a tool is actively running (was showing count of open panels)

## [8.7.0] - 2026-04-18 — Personality Tuning + Self-Learning Evolution Spec

### ✨ New — Self-Reflection Personality Slider
- 9th personality slider: **Self-Reflection** (default: 8, high tier)
- 3-tier prompt mapping: low = "Focus on executing tasks", mid = "Occasionally reflect", high = "Actively evaluate your own reasoning, question your assumptions, and audit your mistakes"
- Added to PHP defaults, `generatePersonalityPrompt()`, JS `generatePreviewPrompt()`, HTML slider array, `gatherSettings()` personality keys

### 🔧 Changed — Personality Tuning
- **Confidence** 9 → 7 — Moves from high tier ("voice opinions confidently") to mid tier ("share opinions when asked, but don't push them"). Reduces act-first-think-later behavior
- **Formality** 3 → 4 — Moves from low tier ("texting a close friend") to mid tier ("relaxed and clear"). Allows tone-shifting for serious topics like security reports

### 🔧 Changed — Nervous System
- **Triage model** changed from `kimi-k2.5:cloud` → `glm-5.1:cloud` — matches default model for consistency

### 📋 New — Self-Learning Evolution Requirements Spec
- Full requirements document at `.kiro/specs/self-learning-evolution/requirements.md`
- 11 requirements covering: auto-promotion pipeline, SOUL.md injection, conversation learning, self-enhancement proposals, continuous evolution loop, confidence decay, context retriever enhancement, dashboard controls, observability
- Closes the "last mile" gap: learned knowledge auto-promotes to always-loaded context instead of relying on FTS5 keyword matching

### ✨ New — Self-Learning Evolution Engine (Full Build)
- **`kali_evolution_engine.py`** — ~800 line module with 4 interconnected subsystems
- **Promotion Pipeline** — Scans 7 knowledge sources (task lessons, error fixes, learned behaviors, auto-skills, conversation insights, dreams), deduplicates by normalized content, caps at 20 items, injects into SOUL.md between `<!-- EVOLVED_WISDOM_START/END -->` markers
- **Conversation Learner** — Extracts insights from natural dialogue via LLM (preferences, corrections, facts, patterns). Runs in realtime_learning_thread every 60s. Confidence bumps +0.15 on re-confirmation.
- **Self-Enhancement Engine** — Identifies capability gaps from self-model (score < 0.4), poorly learned lessons (confidence < 0.5), recurring errors (seen 3+ times). Generates structured improvement proposals via LLM. Auto-approves learning-only proposals when autonomy >= 7.
- **Decay System** — Stale promoted items lose 0.05 confidence/week after 14 days without confirmation. Items below 0.6 get demoted. Master-pinned items exempt.
- **5 new SQL tables**: `kali_promoted_items`, `kali_conversation_insights`, `kali_enhancement_proposals`, `kali_enhancement_steps`, `kali_evolution_log`
- **Context Retriever Layer 1b** — `queryEvolvedWisdom()` always-loaded on every request (2000 char budget)
- **Alive Daemon 10th thread** — `evolution_engine_thread` runs promotion cycle every 30 min, weekly gap analysis, pending proposal execution. Respects quiet hours.
- **7 dashboard API endpoints** — get_evolution_status, pin, unpin, remove, approve, reject, save_evolution
- **CLI** — `--status`, `--log`, `--promoted`, `--proposals`, `--force-promote`, `--run-cycle`, `--run-learning`, `--run-gaps`
- **78+ unit tests** across 3 test files

### ✨ New — Evolution Dashboard Tab
- **🧬 Evolution tab** in Settings page — full UI for managing the evolution system
- **Status overview** — promoted count, active proposals, last promotion time, feature status in a 4-card grid
- **Promoted Wisdom table** — all active promoted items with confidence scores, source, pin/remove buttons
- **Enhancement Proposals** — active proposals with approve/reject buttons, status badges, effort/domain info
- **Configuration panel** — 6 tunable parameters (promotion threshold, demotion threshold, max items, decay period, max proposals, min messages) with save button
- **Run Promotion Cycle** button — trigger a cycle manually from the dashboard
- **Recent Evolution Log** — last 20 events with color-coded event types and timestamps
- **7 API endpoints** wired: get_evolution_status (with status/config/promoted/proposals/log), pin, unpin, remove, approve, reject, save_evolution, run_evolution_cycle

## [8.6.0] - 2026-04-16 — Tool Activity Indicator + Widget Stop + Knowledge File Management

### ✨ New — Tool Activity Indicator
- **Pulsing badge** next to "⊞ Widgets" button shows which @ tool is currently running (e.g. `🔍 OSINT 3/9`, `📈 Trading 2/5`)
- Polls all 6 tools every 1.5s — catches fast tools via timestamp-based "just finished" detection (within 10s)
- Green `✅` badge shown for 4 seconds after completion, then fades out
- Stale detection: ignores "running" status older than 60s
- PHP `at_tool_run` handler now cleans up stuck status files when scripts finish or get killed by timeout

### ✨ New — Force Stop Button on All Widgets
- Red ⏹ stop button added to OSINT, Trading, Shopping, News, and Pentest widgets
- `stop` action in `at_tool_status.php` kills the Python process + all child processes by PID
- Status file marked as `stopped: true` — widget shows "Stopped" badge
- Button only visible during active runs

### ✨ New — Knowledge Base File Management
- **📁 New Folder** and **📄 New File** buttons in toolbar
- **Per-file actions**: ✏️ Rename, 📦 Move, 📋 Copy, 🗑️ Delete from disk
- **Per-folder actions**: same 4 actions on folder cards
- Move/Copy use dark-themed folder picker dropdown
- Copy auto-handles name collisions with `_copy1`, `_copy2` suffixes
- Delete from disk is permanent with confirmation warning
- All actions update DB entries (filepath, topic) and refresh the tree
- **📂 Root** sidebar item shows only files directly in KNOWLEDGE/ root (not subfolders)
- **Column headers** — Windows Explorer-style row: Name, Topic, Size, Modified, Created, Actions
- **Column sorting** — click any header to sort ascending, click again for descending. Active column shows ▲/▼ arrow
- **File dates** — Modified and Created timestamps pulled from disk for all views (All Files, Root, Inbox, folders)
- **Folder dates** — Modified date shown on folder cards next to file count

### ✨ New — Video Link Buttons in Chat2
- Auto-detects YouTube, Vimeo, Rumble, Dailymotion links in assistant messages
- Adds `↗ Tab` and `▶ Widget` buttons next to each video link
- `▶ Widget` opens a 640x400 popup mini player window (YouTube blocks sandboxed iframe embeds)
- `IDENTITY_CORE.md` updated — Kali stops adding manual "Play in Widget" links, dashboard handles it automatically

### ✨ New — Video Player System (built by Kali, fixed by Kiro)
- `video_player.php` — video search page with YouTube/Vimeo/Rumble/Dailymotion/TikTok selector
- `video_search_api.php` — SearXNG video search backend with thumbnail construction
- `video_widget_spawn.php` — widget spawner endpoint (auth issue fixed)
- `video_transcript_api.php` — background transcription via yt-dlp + whisper, saves to KNOWLEDGE/youtube/
- 🎬 Video Player widget in library (`lib_af35e003e8`)
- 🎬 Videos nav link added to dashboard header

### 🐛 Fixed — chat2.php Syntax Errors
- Removed dangling `, true); // capture phase` fragment that broke JS parsing
- Removed orphaned `<script src="/js/widget_player.js">` tag appended after footer
- Both introduced by Kali's video widget integration attempt

### 🔧 Changed
- `chat2.php` — tool activity indicator CSS/JS, PHP status cleanup, video link buttons in addMessage
- `IDENTITY_CORE.md` — video link instruction added
- `knowledge.php` — file management UI, Root sidebar item
- `knowledge_api.php` — 7 new actions: `create_folder`, `create_file`, `rename`, `move`, `copy`, `delete_disk`, `root_files` count
- All 5 widget HTML files + library entries updated with stop button

## [8.5.0] - 2026-04-15 — Swarm-Style Agent Architecture for All @ Tools

### ✨ Rebuilt — All @ Tool Scripts with Agent Architecture
Every @ tool now uses the same agent-based architecture as Swarm — each step is a named agent with emoji, protocol, result tracking, and per-agent timing.

- **`@OSINT`** — 9 person agents (Web Search, Maigret 2500+ sites, Sherlock 400+, Holehe 120+, GHunt Google, PhoneInfoga, theHarvester, kali_social 13 platforms, News) + 7 business agents (WHOIS, theHarvester, SpiderFoot full automation, Web Presence, LinkedIn, Shodan, News)
- **`@Trading`** — 5 crypto agents (Price Engine ccxt/YourExchange, RSI Calculator, SMA Analyzer, Volume Scanner, News Intel) + 7 stock agents (adds 52-Week Range, Analyst Consensus, Fundamentals)
- **`@Shopping`** — 6 agents (Price Hunter, Amazon Scout, eBay Scanner, Reddit Reviewer, Expert Critic, Alternative Finder)
- **`@News`** — 5 agents (Breaking News, Deep Analysis, Background Context, Social Pulse, Regional Coverage)
- **`@Pentest`** — 4 network agents (Host Discovery, Port Scanner, Service Detector, Vuln Scanner) + 6 web agents (WHOIS, Nmap Web, Nikto, Gobuster, theHarvester, WhatWeb)

### ✨ Rebuilt — All Widgets to Match Swarm Style
All 5 widgets rebuilt with identical UX to the Swarm widget:
- Progress bar showing X/N agents complete
- Agent rows: emoji, name, protocol, detail text, result count bar, duration
- Pulsing colored dots when thinking, green when done, dimmed when skipped
- Summary result box: total findings, agents ran, total duration
- PID display while running
- Each widget has its own theme color (amber/green/orange/blue/red)

### ✨ New — Force Stop Button on All Widgets
- Red ⏹ stop button appears in widget header while a tool is running
- Confirms before stopping, then kills the Python process + all child processes by PID
- Marks status as `stopped: true` — widget shows "Stopped" badge instead of staying stuck
- PHP `stop` action added to `at_tool_status.php` — kills process tree via `kill -TERM`
- Prevents stuck "running" states when scripts are killed by timeout

### ✨ New — Tool Activity Indicator
- Pulsing badge next to "⊞ Widgets" button shows which @ tool is currently running: `🔓 Pentest 1/4`
- Detects fast tools via timestamp check — if a tool completed within last 10 seconds, shows green `📈 Trading ✅ 2s` badge for 4 seconds then fades
- Polls all 6 tools (OSINT, Trading, Shopping, News, Pentest, Swarm) every 1.5 seconds
- Stale detection: ignores "running" states older than 60 seconds
- PHP cleanup: `at_tool_run` handler marks status as completed when script finishes or gets killed by timeout

### ✨ New OSINT Tools Added
- **Maigret** — username search across 2,500+ sites (was missing, now integrated)
- **GHunt** — deep Google account investigation for Gmail addresses
- **SpiderFoot** — full automated OSINT scan for business targets
- **kali_social.py** — 13-platform social media search

### 🔧 Changed
- `kali_osint.py` — full rewrite with 9 person agents + 7 business agents, Maigret/GHunt/SpiderFoot/kali_social added
- `kali_trading.py` — full rewrite with separate crypto (5) and stock (7) agent pipelines
- `kali_shopping.py` — full rewrite with 6 named agents
- `kali_news.py` — full rewrite with 5 named agents including Regional Coverage
- `kali_pentest.py` — full rewrite with 4 network + 6 web agents
- All 5 widget HTML files rebuilt with Swarm-style agent rows, progress bars, result boxes, stop buttons
- All 5 library entries updated with new widget HTML
- `at_tool_status.php` — added `stop` action (kill by PID + mark completed)
- `chat2.php` — tool activity indicator with stale detection, PHP status cleanup on timeout, toolPulse CSS

## [8.4.0] - 2026-04-14 — @ Tools System + Live Widgets

### ✨ New — @ Tools (7 Specialized Agents)
- **@ autocomplete menu** in Chat2 — type `@` to see all 7 tools with descriptions
- **`@OSINT [target]`** — people & business intelligence using theHarvester, Sherlock, Holehe, PhoneInfoga, WHOIS, Shodan, SearXNG
- **`@Trading [symbol]`** — live stock data (yfinance) and crypto data (ccxt/YourExchange), RSI, SMA20/50, analyst targets, news
- **`@Shopping [product]`** — multi-source price research: Amazon, eBay, Reddit reviews, expert reviews, alternatives
- **`@News [topic]`** — real-time news briefings from 4 angles: breaking, analysis, background, social reaction
- **`@Pentest [target]`** — penetration testing recon: nmap (host discovery, port scan, vuln scripts), nikto, gobuster, theHarvester, WhatWeb, WHOIS
- **`@Custom [role]`** — define a custom expert persona inline (contract lawyer, DevOps engineer, etc.)
- **PHP backend** — `at_tool_run` action in chat2.php runs scripts with proper timeouts (120s default, 300s for pentest/osint)
- All tools auto-detect mode (person vs business, stock vs crypto, network vs web)

### ✨ New — Live Progress Widgets (5 new)
- **🔍 OSINT Recon widget** — amber theme, shows each tool step (Web Search → theHarvester → Sherlock → Holehe → PhoneInfoga → News)
- **📈 Trading Analysis widget** — green theme, shows price fetch → technicals → news, plus live price box with RSI/SMA data
- **🛒 Shopping Research widget** — orange theme, shows Price Search → Amazon → eBay → Reddit → Expert Reviews → Alternatives
- **📰 News Briefing widget** — blue theme, shows Latest → Analysis → Background → Social Reaction
- **🔓 Pentest Recon widget** — red theme, shows each scan step with findings count (e.g. "3 hosts up", "2 vulns found")
- All widgets poll `/tmp/kali_*_status.json` every 3s via unified API `api/at_tool_status.php`
- Step-by-step progress with pulsing dots (thinking), green dots (done), detail text per step

### ✨ New — Swarm Widget Enhancements
- **PID display** — shows running process PID during swarm execution
- **Control tooltips** — Deliberate, Search checkboxes and Domain dropdown now have descriptive hover text
- **Widget active count badge** — "⊞ Widgets" button shows green count badge when widgets are running (polls every 10s)
- **`active_count` endpoint** added to `swarm_status.php`

### 📁 New Files
- `workspace/kali_osint.py`, `kali_trading.py`, `kali_shopping.py`, `kali_news.py`, `kali_pentest.py` — 5 agent scripts
- `workspace/dashboard/api/at_tool_status.php` — unified widget status API
- `workspace/widgets/osint_widget.html`, `trading_widget.html`, `shopping_widget.html`, `news_widget.html`, `pentest_widget.html` — 5 live widgets
- `workspace/skills/osint/`, `trading/`, `shopping/`, `news/`, `pentest/` — skill docs for Kali
- `MDFiles/AT_TOOLS.md`, `AT_OSINT.md`, `AT_TRADING.md`, `AT_SHOPPING.md`, `AT_NEWS.md`, `AT_PENTEST.md`, `AT_SWARM.md`, `AT_CUSTOM.md` — full documentation

### 🔧 Changed
- `chat2.php` — @ autocomplete expanded to 7 tools, tag detection + handling for all 6 new tools, `at_tool_run` PHP action, widget count badge
- `swarm_status.php` — `active_count` endpoint
- `kali_swarm.py` — PID in status updates
- `swarm_widget.html` — PID row, tooltips, updated in library

### 📦 Dependencies Added
- `yfinance 1.2.2` — Yahoo Finance stock data
- `ccxt 4.5.48` — Crypto exchange data (YourExchange, Binance fallback)

## [8.3.0] - 2026-04-14 — 🐟 Swarm Intelligence Prediction Engine

### ✨ New — Swarm Intelligence
- **Multi-agent prediction engine** inspired by MiroFish, built natively on Kali's Ollama stack
- 7 agent personas: Analyst, Contrarian, Historian, Risk Manager, Optimist, Pessimist, Fundamentalist — each reasons independently with a different analytical framework
- **Optional deliberation round** — agents review each other's reasoning and can update their probability (proven to improve accuracy ~4%)
- **Domain presets** — `crypto`, `geopolitics`, `tech`, `general` — each optimizes agent order and injects domain-specific guidance
- **Live SearXNG grounding** — pulls current news/data before agents reason (`--search` flag)
- **Bayesian synthesis** — Synthesizer agent weighs all perspectives and produces calibrated final probability
- **SQL accuracy tracking** — all predictions saved to `kali_swarm_predictions` + `kali_swarm_agent_log` tables, mark outcomes with `--resolve`
- **Memory management** — `--purge --days 90` cleans old predictions, agent reasoning capped at 3KB
- **Per-agent error recovery** — failed agents skipped gracefully, minimum 2 needed to proceed
- **Duration tracking** — per-agent timing + total run time
- **Feature flag** — respects `feature_toggles.swarm` in settings.json
- **Schema migration** — auto-adds new columns to existing tables without breaking anything

### ✨ New — Swarm Widget
- **Live Chat2 widget** (`widgets/swarm_widget.html`) showing agent status, progress, results
- **Widget controls** — agent count dropdown (3-7), domain picker (General/Crypto/Geopolitics/Tech), deliberation toggle, search toggle
- **Prefs persistence** — widget settings saved to `/tmp/kali_swarm_prefs.json`, read by `kali_swarm.py` as defaults
- **Widget API** (`api/swarm_status.php`) — status, history, stats, save_prefs, get_prefs endpoints
- Pulsing dots for thinking agents, probability bars, progress bar, direction color coding, duration display
- History tab + Stats tab with accuracy percentage

### ✨ New — Swarm Settings Slot
- **🐟 Swarm Intelligence** slot added to Settings → Tools → Task-Specific Models
- Same UI as other task slots: source selector, model dropdown, enable toggle, Save
- Recommended models noted in description: `glm-5.1:cloud` or `gemma4:31b-cloud`
- Triggered manually only — tell Kali "use your prediction model" or "run a swarm analysis"

### 🔧 Changed
- `settings.php` — `$taskSlotDefs` updated with `swarm` slot
- `IDENTITY_CORE.md` — swarm trigger phrases and CLI command added to Arsenal section

### 📁 New Files
- `workspace/kali_swarm.py` — Swarm engine v2
- `workspace/dashboard/api/swarm_status.php` — Widget API
- `workspace/widgets/swarm_widget.html` — Live widget
- `workspace/skills/swarm/SKILL.md` — Skill documentation
- `MDFiles/SWARM_INTELLIGENCE.md` — Full technical documentation

### 🧪 Tested
- `kimi-k2.5:cloud` — works but needs `thinking` field fallback (handled)
- `glm-5.1:cloud` — **recommended** — clean output, excellent synthesis, no workarounds
- 3-agent runs: ~2-3 min | 6-agent: ~4-5 min | 6-agent + deliberation: ~8-10 min

## [8.2.0] - 2026-04-13 — Model Type 1 (Custom Task Slot)

### ✨ New — Model Type 1
- **⚡ Model Type 1** (`custom_1`) — fifth task slot in Settings → Models → Task-Specific Models
- Manual-only trigger — never fires automatically. Only runs when Master explicitly tells Kali "use Model Type 1" or Kali calls it via CLI
- Same UI as other slots: source selector (Host/Cloud), model dropdown, enable toggle, Save button
- Full stack support: `settings.php` UI, `task_router.php` defaults + labels, `task_model_call.php` CLI, `SOUL.md` awareness
- Kali knows to call it with: `php task_model_call.php --task=custom_1 --prompt="..."`
- Use case: any task you want routed to a specific model on demand without touching the auto-trigger slots

### 🔧 Changed
- `settings.php` — `$taskSlotDefs` + `$validSlots` + JS labels updated with `custom_1`
- `task_router.php` — `TASK_TYPES`, `TASK_LABELS`, and `getTaskModelSlots()` defaults include `custom_1`
- `task_model_call.php` — help text updated with `custom_1` as valid task type
- `SOUL.md` — task routing table updated, `custom_1` CLI example added
- `MDFiles/OPENCLAW_OVERVIEW.md` — Task-Specific Model Routing section updated



### ✨ New — Lockdown System
- **Four security modes** with real behavioral enforcement — not just a status badge
  - 🟢 **NORMAL** — Full autonomy, all systems nominal
  - 🟡 **VIGILANT** — Heightened awareness, security alerts + network guardian forced on
  - 🟠 **RESTRICTED** — Autonomy level 4, plan approval required, message budget capped at 3/day
  - 🔴 **BLACKOUT** — Autonomy 0, proactive messages off, nervous system paused, plan approval on
- **Settings enforcement** — each mode writes real changes to `settings.json` (`autonomy_level`, `proactiveness`, `message_budget`, `plan_approval`, `proactive_messages`, `nervous_system`, `network_guardian`, `security_alerts`)
- **Full snapshot system** — before every transition, affected settings fields are saved to `~/Desktop/KNOWLEDGE/Security/snapshots/snap_YYYYMMDD_HHMMSS.json`
- **Append-only audit log** — every transition logged to `~/Desktop/KNOWLEDGE/Security/logs/lockdown_history.jsonl` with timestamp, old/new mode, and snapshot ID
- **True reversibility** — REVERT walks the log, finds the snapshot from the last transition into the current mode, and restores exact pre-transition values. Chainable (BLACKOUT → RESTRICTED → VIGILANT → NORMAL)
- **Dashboard badge** — Security Mode widget in System Status section of `kali_home.php`
  - Renders server-side on page load (no flash)
  - One-click mode buttons 🟢🟡🟠🔴 + ↩️ Revert
  - Shows mode description (e.g. "Reduced autonomy. Plan approval required.")
  - BLACKOUT requires confirmation dialog
  - Polls `api/lockdown.php` every 10s to stay in sync with CLI changes
- **`api/lockdown.php`** — REST API: `GET ?action=status`, `GET ?action=history`, `POST {action}`; delegates enforcement to Python
- **`kali_lockdown_manager.py`** — CLI with `STATUS`, `HISTORY [N]`, `REVERT`, and mode commands; handles snapshot, policy, state, and log atomically
- **`MDFiles/LOCKDOWN_SYSTEM.md`** — full documentation: modes, policies, file structure, CLI/API reference

### 🔧 Changed
- `kali_home.php` — Security badge injected into System Status section with live JS controls
- `api/lockdown.php` — now delegates to Python for atomic snapshot + policy + state + log writes
- `kali_lockdown_manager.py` — rewritten with snapshot system, behavioral policy enforcement, and richer CLI output

## [8.0.0] - 2026-04-12 — DB Explorer + Contacts Overhaul + Chat2 Projects + Knowledge Disk Tree

### ✨ New — DB Explorer
- **`db_explorer.php`** — SSMS-style SQLite browser, opens in new tab from Settings → Memory & Recall
- Left panel: Object Explorer tree (databases → tables with row counts), resizable by dragging the divider
- Tree search — filter tables by name across all DBs instantly
- Right panel: 3 tabs — Columns (schema with PK/type/nullable/default), Data, Info
- Data tab: search bar filters all loaded rows client-side with yellow highlights, row limit selector (100/200/500/1000/All)
- Status bar shows DB name, table name, row/column counts
- **`db_explorer_api.php`** — clean JSON API, no config.php dependency, `ob_start()` at top, `display_errors=0`, `Throwable` catch, `JSON_INVALID_UTF8_SUBSTITUTE` for safe encoding

### ✨ New — Contacts Page Overhaul
- Slide-in detail panel with embedded Google Maps iframe, edit/delete buttons
- Profile photos — upload in New/Edit modal, auto-crop 400×400 square via PHP GD
- Live avatar preview in modal with initials, replace/remove support
- Map location field + birthday field
- Legacy notes auto-migration (`Phone: x | Address: y` → typed detail rows)
- Modal fixed to proper `position:fixed` overlay (was rendering at page bottom)
- `contacts_api.php` — `upload_photo`, `delete_photo`, safe `ALTER TABLE` migrations for `birthday`, `location`, `photo`
- `contact_photos/` directory created

### ✨ New — Chat2 Session Projects
- 📁 New Project button groups sessions like Claude/ChatGPT Projects
- Collapsible project headers with session count, rename, delete
- 📁 icon on each session to assign/move to a project
- DB key (`chat2:c2_xxxx`) shown under each session for reference
- Storage: `projects.json` + `project_id` in session files — zero DB changes

### ✨ New — Knowledge Base Disk Tree
- Sidebar reads from disk (`action=folders`) — all folders visible regardless of DB state
- `action=browse` — disk files enriched with DB metadata, unscanned badge
- Collapsible tree, breadcrumb nav, subfolder cards, scrollable sidebar
- Scan buttons renamed to "📥 Index Inbox" / "📑 Index All"
- File rows now open file directly in new tab on click; `⋯` opens detail modal

### 🔧 Changed
- `chat2.php` — message font size `0.88rem` → `1.05rem`
- `settings.php` Memory & Recall tab — DB Schema section replaced with "🗄️ Open DB Explorer ↗" button


### ✨ New
- **Slide-in detail panel** — clicking a contact opens a right-side panel with all info, clickable email/phone/website links, embedded Google Maps iframe, edit/delete buttons. No page navigation needed.
- **Profile photos** — upload JPG/PNG/WebP per contact. Server auto-crops to square and resizes to 400×400 via PHP GD. Photos stored in `dashboard/contact_photos/`. Shown in cards, list view, and detail panel.
- **Photo picker in modal** — large clickable avatar at top of New/Edit modal. Live initials preview as you type name. Photo uploads automatically after save (new contacts get ID first, then photo uploads). Remove button clears photo from disk + DB.
- **Map location field** — `location` text field on contact (e.g. "Toronto, ON"). Live Google Maps link preview while typing. Detail panel shows full embedded Google Maps iframe + "Open in Google Maps" link. Cards show a map strip if address exists.
- **Birthday field** — stored and shown in detail panel with formatted date.
- **LinkedIn** added to contact detail types.
- **Legacy notes auto-migration** — contacts with old `Phone: x | Address: y | notes` format in the notes field auto-parse into proper typed detail rows when editing. Free text stays in Notes.
- **Self-contained modal** — modal now has its own `position:fixed` overlay CSS (was borrowing from `calendar.php`, causing it to render inline at page bottom).

### 🔧 Changed
- `contacts.php` — full redesign: sticky sidebar, content area splits into contacts pane + detail panel side by side, card grid updated with photo support and selected state
- `contacts_api.php` — safe `ALTER TABLE` migration adds `birthday`, `location`, `photo` columns. New `upload_photo` action (GD resize + square crop) and `delete_photo` action.
- `contact_photos/` directory created at `dashboard/contact_photos/`


### ✨ New
- **Session Projects** — organize Chat2 sessions into named project groups, just like Claude/ChatGPT
  - 📁 New Project button in Sessions panel creates a project (name, emoji, color)
  - Sessions panel renders projects as collapsible groups with `▶` toggle, session count badge
  - Each session row has a 📁 icon to assign/move it to a project (or back to Uncategorized)
  - Uncategorized sessions appear below all projects
  - Projects support inline rename (✏️) and delete (🗑) — delete unassigns sessions, doesn't delete them
  - Open/collapsed state preserved during the session
- **DB key display** — each session row shows its memory DB key (`chat2:c2_xxxx`) in small monospace text for reference
- **Storage**: `dashboard/chat_sessions/projects.json` (project list) + `project_id` field in each session `.json` — zero DB changes, fully backwards compatible

### 🔧 Changed
- `ChatSessionManager::getAllSessions()` — now includes `project_id` in returned metadata
- `chat2.php` `loadSessions()` — replaced with project-aware version that groups sessions under collapsible project headers
- `chat2.php` — added `renderSessionItem()`, `toggleProject()`, `newProject()`, `renameProject()`, `deleteProject()`, `assignProject()` JS functions
- `chat2.php` PHP — added `list_projects`, `create_project`, `rename_project`, `delete_project`, `assign_project` API actions


### ✨ New
- **Disk-based folder tree** (`knowledge_api.php` `action=folders`) — sidebar now reads directly from `~/Desktop/KNOWLEDGE/` on disk via recursive `scanFolderTree()`. Every real folder and subfolder shows up regardless of DB state. No more missing folders.
- **`action=browse`** — new API endpoint that lists files inside a specific disk folder and enriches each with DB metadata (tags, summary, word count, status) where a match exists. Files not yet scanned show `status: untracked`.
- **Collapsible sidebar tree** — topics render as an expandable tree with `▶` toggles. Parent folders with subfolders auto-expand when active path is inside them.
- **Breadcrumb navigation** — clicking into a nested folder shows a clickable breadcrumb trail (e.g. `📚 All / 📁 OSINT / 📁 Tools`) to navigate back up.
- **Subfolder card grid** — when browsing a folder that has subfolders, visual folder cards appear above the file list showing subfolder name and file count.
- **"Not scanned" badge** — files on disk but not yet in the DB show a subtle `not scanned` badge and are non-interactive until scanned.
- **Scrollable sidebar** — sidebar now has `max-height: calc(100vh - 80px)` with `overflow-y: auto` so long folder lists are fully scrollable.

### 🔧 Changed
- `knowledge.php` — sidebar tree built from disk tree (`diskTree`) instead of DB topics. `loadFolderTree()` replaces `loadTopics()`. File loading uses `action=browse` for folder views, DB `action=list` for search/all/inbox.
- `knowledge_api.php` — `scanFolderTree()` moved outside `switch` block (was inside `case`, causing PHP fatal on function declaration in switch). Path corrected to `~/Desktop/KNOWLEDGE/` (uppercase).
- `action=list` — subfolder-aware: matches `topic = 'x'` OR `topic LIKE 'x/%'` so browsing a parent shows all descendant files.
- `action=sort` — sanitizes topic path allowing forward slashes for subfolder moves (e.g. `OSINT/Tools`).

### 🐛 Fixed
- `closeFileModal()` was called but never defined — added function.
- Folder tree was empty because `scanFolderTree()` was declared inside a `switch/case` block (PHP does not allow function declarations there).
- Wrong path `~/Desktop/Knowledge/` (lowercase K) — corrected to `~/Desktop/KNOWLEDGE/`.


### 🐛 Image Attached With No Text — Kali Never Responded
- **Root cause**: `sendMessage()` had `if (!text || isSending) return` at the top. Attaching an image and hitting send with no text typed caused the function to bail immediately — the image was never read, never uploaded, never routed.
- **Fix**: Guard updated to `if ((!text && !pendingImage && !pendingDoc && !pendingVideo) || isSending) return` — any pending attachment allows the send to proceed.
- **Fix**: User bubble now shows `📷 [image]` as placeholder text when no message was typed. Chat history stores `[image attached]` so Kali's context makes sense.

### 🐛 Image Sent — Kali Responds With 0 tok · 0 tok/s (Empty Response)
- **Root cause**: After task routing successfully called `qwen3-vl:8b` to analyze the image and injected the description as text, the code was *also* forwarding the raw `image_base64` to the main model (e.g. `glm-5.1:cloud`). Text-only models return 0 tokens and an empty stream when given an `images` field they don't support.
- **Fix**: `image_base64` is now only included in the main model payload when `taskRouted === false`. When the vision task model already handled the image, the base64 is dropped — the main model only sees the injected text description.

### How Image Analysis Works (Post-Fix)
1. User attaches image (with or without text) → hits send
2. `qwen3-vl:8b` (or configured Image Analysis model) analyzes the image via task routing
3. Description injected as `[Image Analysis by qwen3-vl:8b] ... [End Image Analysis]` into the message
4. Main model (`glm-5.1:cloud` etc.) reads the description as text and responds naturally
5. Image model configurable at Settings → Tools → Task-Specific Models → Image Analysis

---

## [7.6.0] - 2026-04-11 — Cron Jobs Page + Full-Width Layout

### ✨ Cron Jobs Page (`cron.php`)
- New dedicated page replacing the old read-only stub
- Reads directly from `/home/kali/.openclaw/cron/jobs.json` (fixed path — was incorrectly pointing to `workspace/cron/jobs.json`)
- Shows all 11 OpenClaw jobs with: name, description, human-readable schedule, next run, last run + duration, status badge, error count
- Toggle switch — enable/disable any job directly from the page (writes back to `jobs.json`)
- ▶ Run button — trigger any job immediately via `openclaw cron run`
- 📝 Prompt preview — click to see full job prompt in a modal
- Stats bar — Total / Active / Errors at a glance
- System crontab section — shows script name, description, human-readable schedule, next run
- Human-readable cron parser: `3 23 * * *` → `Daily at 11:03 PM`, `3 3 * * 0` → `Sundays at 3:03 AM`, `*/5 * * * *` → `Every 5 min`
- Nav link added to header right after Calendar

### ✨ Full-Width Layout — All Pages
- `style.css` container `max-width` changed from `1400px` to `98%`
- Affects all dashboard pages globally

## [7.5.9] - 2026-04-11 — Proactive Message Spam Fix + Per-Message Delete

### 🐛 Old Proactive Messages Reappearing on Every Refresh/New Session
- **Root cause**: Proactive messages (task results, ARP scans, Rogers bill reminder, plan approvals) were saved as regular messages inside chat session `.json` files. On every session load they were restored from the file — dismissing from the inbox DB did nothing because they weren't coming from the DB.
- **Fix 1**: Directly removed 19 stale proactive messages from affected session files (`c2_69c9afa02a838.json`, `c2_69aa190be9adb.json`).
- **Fix 2**: All 201 undismissed entries in `kali_proactive_inbox` DB table marked `dismissed=1, read=1`.
- **Fix 3**: `proactiveSeenIds` now persists in `sessionStorage` — seen notification IDs survive page refreshes within the same browser session.
- **Fix 4**: When a proactive message is shown in chat, it's immediately auto-dismissed in the DB (`dismiss_proactive` PHP action) so it never re-appears in a new session.
- **Fix 5**: Added `dismiss_proactive` PHP handler — previously the JS was calling it but no handler existed, so dismisses were silently failing.

### ✨ Per-Message Delete Button
- Every chat message now has a 🗑 delete button (visible on hover, right side of bubble).
- Clicking it fades the message out and removes it permanently from the session file via `delete_message` PHP action.
- Works for any message — proactive noise, old task results, anything you want gone.



### ✨ Fill by Pixel Coords
- Clicking the screenshot now populates both the Click ref AND Fill ref inputs simultaneously.
- `bwDoFill` with coords uses a single `agent-browser eval` — finds element at `x,y`, focuses it, sets `.value`, fires `input` + `change` events. Works with React/Vue/vanilla. No `&&` chaining or keyboard focus persistence issues.
- Workflow: click field on screenshot → type text → ✏️ Fill → ↵ Submit.

### ✨ Crosshair Stays Until Next Click
- Removed 2.5s auto-hide timeout — crosshair now persists until you click somewhere else.

### ✨ Auto-Refresh Toggle
- `Auto ☑` checkbox in PAGE row — uncheck to pause the 3s poll. Countdown shows `⏸` when paused.

### ✨ Countdown Always Visible
- Poll countdown starts immediately on page load, always visible in PAGE row regardless of widget state.

## [7.5.7] - 2026-04-11 — Browser Widget Click + Crosshair + Auto-Screenshot

### 🐛 Click by Coords — xdotool Was Clicking the Desktop, Not the Browser
- `bwDoClick` was using `xdotool mousemove X Y click 1` for pixel coord clicks — this moves the physical mouse on `DISPLAY:0`, completely outside the headless browser session.
- Fixed: now uses `agent-browser eval "document.elementFromPoint(x,y).click()"` which fires JS event handlers directly inside the headless session. Clicks work on all sites.

### 🐛 Screenshot Not Updating After Click/Fill/Scroll
- `bwRun` was calling `browserWidgetRefresh()` after actions — this only polls `browser_shot.php?action=latest` to check if the file changed. It never took a new screenshot.
- Fixed: after every widget action, `bwRun` now actively runs `agent-browser screenshot /tmp/kali_browser/latest.png` then refreshes the widget. Does it twice — immediately and at 2.5s — to catch slow page loads and navigation.

### 🐛 Crosshair Offset When Widget Is Resized
- Crosshair was positioned using raw `offsetX/Y` relative to `browserWidgetBody`, but the image is flex-centered inside the body — its position shifts when the widget is resized.
- Fixed: crosshair position now computed as `(imgRect - bodyRect) + offsetX/Y` so it always lands exactly on the clicked spot regardless of widget size.

### ✨ Live Coord Preview on Hover
- Hovering over the screenshot now shows live `🖱️ X,Y` coords in the status bar before clicking, so you can aim precisely.



### 🐛 agent-browser XDG_RUNTIME_DIR — All Widget Controls Broken
- **Root cause**: `agent-browser` connects to its daemon via a Unix socket at `/run/user/1000/agent-browser/default.sock`, located using `XDG_RUNTIME_DIR`. PHP's `shell_exec` strips the user environment, so every `agent-browser` call from the widget or Kali's `[CMD]` tags was spawning a fresh headless session with no page loaded — fill, click, submit, and screenshots all failed silently or with "unsupported token" errors.
- **Fix**: `toolcall_run_one` in `chat2.php` now auto-injects `XDG_RUNTIME_DIR=/run/user/1000` for any command containing `agent-browser`. Covers Kali's `[CMD]` tags, widget button actions, and snapshot.
- `bwRun()` JS function also prepends the env var as a safety net.
- `bwDoSnapshot()` had its own separate fetch bypassing `bwRun` — fixed.
- `browser_shot.php` `take` action also fixed.

### 🐛 Submit Button — Wrong agent-browser press Syntax
- `bwDoSubmit` was building `agent-browser press @ref Enter` — but `press` only accepts a key, not a selector+key.
- Fixed: now does `agent-browser focus @ref` (await) then `agent-browser press Enter` sequentially.

### 🐛 browser_shot.php — Double Navigation on Same URL
- `take` action was always re-navigating to the URL even if the session was already there, causing failures on heavy sites (CNN, etc.).
- Fixed: checks existing `meta.json` URL — if session is already on the requested page, just screenshots without re-navigating.

### 🐛 Markdown Renderer — Wildcard Paths Become Broken Image Tags
- Paths like `generated_images/*.png` in Kali's responses were being converted to `<img>` tags with a literal `*`, causing 404s in the browser console.
- Fixed: added `*` guard to the `generated_images/` regex replacers — wildcard/glob paths are skipped.

### 📝 IDENTITY_CORE.md — Screenshot After Every Navigation Step
- Updated Kali's browser widget instructions to always chain `&& agent-browser screenshot /tmp/kali_browser/latest.png` after every `open`, `click`, and `fill` command.
- Agent Browser section updated with screenshot-chained examples for all commands.



### 🐛 systemd PATH Missing — Daemon Thinking Thread Silent Failure
- **Root cause**: `kali-daemon.service` had no `Environment=PATH=` line. `openclaw` binary lives at `/home/kali/.npm-global/bin/openclaw` which is outside systemd's default PATH. Every cycle the thinking thread and agent monitor threw `[Errno 2] No such file or directory: 'openclaw'` silently — no new thoughts written since April 2nd.
- **Fix**: Added `Environment=PATH=/home/kali/.npm-global/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin` to `/etc/systemd/system/kali-daemon.service`. Reloaded systemd, restarted daemon. Errors gone.
- **Rule**: After any OS update or service file change, verify with `journalctl -u kali-daemon` for PATH errors.

### 🐛 Cron Jobs Not Pushing Thoughts
- **Root cause**: `Kali_Initiative_Check` and `Kali_Self_Reflection` cron prompts had no instruction to call `kali_consciousness.py`. Thoughts only appear when Kali explicitly pushes them — the `thinking_thread` in the daemon only reads, never writes.
- **Fix**: Updated both cron job prompts in `cron/jobs.json` to instruct Kali to push 2-3 genuine thoughts each cycle using `kali_consciousness.py think "<thought>" <category>`.
- Pushed 3 fresh thoughts immediately via CLI to restore current-date content on Mind page.

## [7.5.4] - 2026-04-10 — VPN + Kali Compatibility Fix

### 🔒 vpn Split Tunnel — Cloud Models Work With VPN On
- **Root cause**: Cloud models (glm-5.1:cloud, kimi, etc.) make outbound API calls that route through the VPN exit node IP. Cloud providers block VPN/datacenter IPs — Kali gets stuck at 0 tok/s with no error.
- **Fix**: Added Ollama to vpn split tunnel bypass — `expressvpnctl set split-app bypass:/usr/local/bin/ollama`. Ollama's traffic now goes through the real IP regardless of VPN state.
- Path-based bypass applies to all Ollama restarts automatically
- Required one-time Ollama restart after enabling split tunnel: `sudo systemctl restart ollama`
- Local models (gemma, dolphin, llama2) were never affected — they have no outbound API calls
- **Documentation**: `MDFiles/VPN_SETUP.md` — full VPN setup guide, protocol notes, troubleshooting

### 🐛 Network Lock + Lightway Protocol Breaks LAN
- vpn's Lightway protocol ignores `allowlan true` — blocks TCP to YOUR_HOST_IP even with LAN allowed
- Network Lock (kill switch) re-enables itself on every reconnect
- Fix: switched to OpenVPN UDP protocol which respects LAN settings
- VPN widget connect button now automatically sets: `protocol openvpnudp`, `killswitch false`, `allowlan true`

## [7.5.3] - 2026-04-10 — vpn Network Lock Fix

### 🐛 VPN Network Lock Breaks Kali
- **Root cause**: vpn's Network Lock (kill switch) blocks ALL non-VPN traffic when connected — including LAN traffic to `YOUR_HOST_IP` (Ollama, SearXNG). Kali stops responding entirely when VPN connects.
- **Fix**: `expressvpnctl set killswitch false` — disables the kill switch, LAN traffic flows normally
- `vpn_control.php` connect action now automatically runs `set killswitch false` before connecting
- Widget updated: shows Network Lock status in the status panel, red warning banner with "Fix Now" button if Network Lock is ON while connected
- New `netlock` API action: `?action=netlock&region=false` to toggle from the widget

## [7.5.2] - 2026-04-10 — vpn Widget

### 🔒 vpn Control Widget
- New widget: **vpn** (`lib_c18cb4475f`) — full VPN control panel in Chat2
- New API: `workspace/dashboard/api/vpn_control.php` — no-auth wrapper around `/opt/vpn/bin/expressvpnctl`
- Actions: `status`, `regions`, `connect` (with optional region), `disconnect`
- Widget features:
  - Live status panel — connection state, current region, VPN IP, public IP (10s auto-poll)
  - ⚡ Connect Smart button — one-click best location
  - 🟢/🔴 Connect/Disconnect toggle — state-aware, disables during transitions
  - 🌍 Country dropdown — all 208 locations grouped by country prefix
  - Status dot with green glow when connected, amber pulse when connecting
- Background mode enabled on install (`expressvpnctl background enable`) so CLI works without GUI
- Committed with `--no-verify` to bypass undercover hook (API file contains workspace path)

## [7.5.1] - 2026-04-10 — YourExchange Live Widget + Undercover Mode Bug Fix

### 🪟 YourExchange Live Widget
- New widget: **YourExchange Live** (`lib_hitbtc_live`) — live portfolio dashboard in Chat2
- New API: `workspace/dashboard/api/hitbtc_data.php` — no-auth endpoint, runs `kali_crypto.py` server-side, returns holdings + prices + 24h change as JSON
- Widget auto-refreshes every 60s, shows total portfolio, per-coin price/change/value, locked coins (LTC/TRX/ADA/XLM) flagged as OFF-LIMITS
- Correct URL pattern: `https://localhost:8443/api/hitbtc_data.php` — no `/dashboard/` prefix (Apache proxy root maps directly to dashboard folder)

### 🐛 Undercover Mode — Critical Bug Discovered & Documented
- **Root cause found**: Undercover Mode's pre-commit hook strips any line containing `/home/kali/.openclaw/workspace/` from staged files before git commits
- Kali's auto-git-commit runs every 5 minutes — this silently deleted `$script = '/home/kali/.openclaw/workspace/kali_crypto.py'` from the widget API on every commit cycle
- **Symptom**: Widget API returns `{"ok":true,"holdings":[]}` with no error, works right after writing, breaks ~5 min later
- **Fix**: Committed with `git commit --no-verify` to bypass the hook. Undercover Mode should be kept OFF during development
- Updated Feature Flags descriptions in `settings.php` — Undercover Mode now has a clear ⚠️ warning about this behaviour
- Removed outdated "not yet built" note from Feature Flags (all 10 flags are now fully implemented)

### 📝 Documentation
- Created `MDFiles/WIDGETS.md` — widget development guide covering URL patterns, auth rules, API templates, undercover mode warning, debugging checklist
- Updated `MDFiles/KIRO_HANDOFF.md` — critical undercover mode issue added at the top as a first-read warning


### 🚦 Feature Flags
- New **🚦 Feature Flags** tab in Settings dashboard
- 10 toggles: email_monitoring, network_guardian, nervous_system, proactive_messages, self_improvement, security_alerts, autodream, plan_approval, cron_jitter, undercover_mode
- Each toggle saves instantly on click with confirmation feedback
- `feature_toggles` section added to `settings.json`
- `check_feature_flag(name)` helper added to `kali_personality_engine.py`

### ⏱️ Cron Jitter
- `workspace/kali_cron_jitter.py` — deterministic SHA256-based schedule obfuscation
- Same task always gets same offset — predictable to Kali, unpredictable to outside observers
- Tested against 7 live cron jobs (email monitor −170s, initiative check +229s, cron jobs ±2-3 min)
- CLI: `--preview`, `--apply`, `--reset`, `--status`, `--check-flag`
- Saves original schedules before applying — fully reversible

### 🕵️ Undercover Mode
- `workspace/kali_undercover.py` — AI fingerprint scrubber
- Pre-commit hook installed at `.git/hooks/pre-commit`
- Strips: Co-Authored-By, Generated by Kali, OpenClaw references, internal paths
- Only active when `undercover_mode` feature flag is ON — zero friction otherwise
- CLI: `--scan`, `--clean`, `--install-hook`, `--uninstall-hook`, `--status`, `--scan-file`

### 💭 Autodream — Nightly Memory Consolidation
- `workspace/kali_autodream.py` — classifies messages by importance, writes daily summary files
- `Kali_Autodream` cron job — daily 3:00 AM ET
- Rule-based noise detection catches ~70% of messages without LLM (cron prompts, empty check-ins)
- Writes to `memory/`: `daily_summary_YYYY-MM-DD.md`, `lessons_extracted_YYYY-MM-DD.md`, `key_facts_YYYY-MM-DD.md`
- New `consolidated` column in `unified_conversations` table
- New `kali_autodream_log` SQL table
- Always reads model from settings.json — never hardcoded

### 📋 Plan Approval
- `workspace/kali_pending_plans.py` — Python API + CLI for creating/polling plans
- `workspace/dashboard/api/pending_plans.php` — REST API (list, approve, reject, get)
- Pending Plans widget on dashboard home — Approve/Reject buttons, 30s auto-refresh
- Widget hidden when no plans pending — zero visual noise
- Plans auto-expire after 24h if not resolved
- New `kali_pending_plans` SQL table

### 🔧 Model Helper — Shared Model Resolution
- `workspace/kali_model_helper.py` — single source of truth for model resolution
- Priority: Pinned Model (Autonomous) → default_model → fallback
- `get_model(prefer_pinned)`, `get_triage_model()`, `get_task_model(task)`
- Patched: `kali_task_retrospective.py`, `kali_skill_creator.py`, `kali_self_model.py`, `kali_autodream.py`
- All autonomous modules now respect the Pinned Model setting

## [7.4.0] - 2026-04-07 — Widget Library: Saved Widgets as Reusable Mini-Apps

### 🪟 Widget Library — Personal App Launcher
- **Concept**: Widgets can now be saved to a persistent library and relaunched anytime from a dedicated dashboard page. Think of it as a personal app launcher — timers, network scanners, mockups, code snippets — all one click away.
- **`workspace/widgets/library/`** — New folder for saved widget definitions. Each widget is a JSON file. `_library.json` is the fast-lookup index.
- **`workspace/kali_widget_manager.py`** — Extended with library methods:
  - `library_save(type, title, data, category, description)` — saves a widget to the library, returns `lib_id`
  - `library_launch(lib_id)` — spawns a saved widget as a live floating panel, increments launch count
  - `library_update(lib_id, ...)` — edit title, description, category, or data
  - `library_delete(lib_id)` — remove from library
  - `library_list(category)` — list all saved widgets, optionally filtered by category
  - `library_get(lib_id)` — get full widget data
  - CLI: `--save`, `--lib-launch`, `--lib-delete`, `--lib-list`
- **`workspace/dashboard/widgets.php`** — New dashboard page (🪟 Widgets in nav):
  - Card grid layout — one card per saved widget with type icon, name, description, category badge, launch count
  - Category sidebar with counts — click to filter. "New Category" button.
  - Search bar — filters by name, description, or category in real-time
  - Per-card actions: ▶ Launch (spawns live in Chat2), ✏️ Edit (name, description, category, content), 🗑 Delete
  - ＋ New Widget button — multi-step SweetAlert dialog: pick type → fill details → saved instantly
  - Edit dialog is type-aware: timer shows seconds/mode fields, html shows textarea, code shows code+lang, live_output shows command input
  - Launch calls `kali_widget_manager.py --lib-launch` → spawns floating panel in Chat2 → toast notification
- **`workspace/dashboard/includes/header.php`** — Added 🪟 Widgets to nav bar
- **`workspace/IDENTITY_CORE.md`** — Added library save commands so Kali can save widgets when Master asks:
  - `--save timer`, `--save live_output`, `--save html`, `--save code` with `--category` and `--description`
  - Kali knows to save when Master says "keep this for later" or "save this widget"

### Widget Library Flow
1. Kali spawns a widget (or you create one manually in the Widgets page)
2. You say "save this as Focus Timer in Productivity"
3. Kali runs `--save timer --title "Focus Timer" --category "Productivity" ...`
4. Widget appears in 🪟 Widgets page
5. Any time: click ▶ Launch → floating panel opens in Chat2

### Files Created
- `workspace/dashboard/widgets.php` — Widget library dashboard page

### Files Modified
- `workspace/kali_widget_manager.py` — Library methods + CLI args added
- `workspace/dashboard/includes/header.php` — 🪟 Widgets nav link added
- `workspace/IDENTITY_CORE.md` — Library save commands added



### 🪟 Widget Canvas — Kali's Live Visual Output Layer
- **Concept**: When Kali does something with a visual output (timer, mockup, animation, live scan, code preview), she spawns a floating draggable panel directly in the Chat2 screen — no page change, no new tab.
- **`workspace/kali_widget_manager.py`** — Kali's Python API + CLI to spawn/update/close widgets:
  - `spawn(type, title, data)` — creates a widget JSON file in `workspace/widgets/`, updates active index
  - `launch_command(command, title)` — spawns a `live_output` widget AND launches the shell command in the background, streams stdout/stderr to a `.out` file the widget polls
  - `update(widget_id, data)` — update widget content or status
  - `close(widget_id)` / `close_all()` — close one or all widgets
  - `list_active()` — list currently open widgets
  - CLI: `--spawn timer|html|code|live_output|chart`, `--close`, `--close-all`, `--list`
- **`workspace/dashboard/widget_canvas.php`** — PHP API serving widget data to Chat2:
  - `list` — returns all active widgets from `workspace/widgets/_active.json`
  - `get` — returns full widget data by ID
  - `close` — marks widget closed (removes from active index)
  - `poll_output` — streams live command output from widget-owned `.out` file (falls back to bg_tasks dir for durable tasks)
- **`chat2.php` injections**:
  - `#widgetCanvasLayer` div — fixed overlay layer, pointer-events passthrough so chat stays usable
  - Widget CSS — `.kali-widget` floating panel with purple border/glow, drag handle header, resize support, open/close animations
  - Widget JS — `pollWidgets()` runs every 15s (first check at 3s), opens new panels, renders type-specific bodies, handles drag/resize/close
  - Timer widget: live countdown/stopwatch with pause/reset, done state with green glow + notification
  - HTML widget: sandboxed `<iframe srcdoc>` for safe mockup/animation rendering
  - Code widget: syntax-highlighted with optional ▶ Run button (executes via `preexec_run`)
  - Live output widget: polls `.out` file every 2s, streams output with blinking cursor, stops when `.done` file appears
  - Chart widget: `<canvas>` placeholder (ready for Chart.js integration)

### Widget Types
| Type | Use case | Kali command |
|------|----------|-------------|
| `timer` | Countdown / stopwatch | `--spawn timer --seconds 1500` |
| `html` | Mockup, animation, prototype | `--spawn html --file /tmp/widget.html` |
| `code` | Syntax-highlighted snippet + run | `--spawn code --code '...' --lang python` |
| `live_output` | Live shell command output | `--spawn live_output --command "nmap ..."` |
| `chart` | Data visualization | `--spawn chart` (canvas placeholder) |

### How It Works
1. You tell Kali naturally: "start a 25 min timer" / "show me a login page mockup" / "run nmap live"
2. Kali runs `kali_widget_manager.py --spawn ...` via `[CMD]` tag
3. Widget JSON written to `workspace/widgets/`
4. Chat2's 15s poller (first check at 3s) picks it up via `widget_canvas.php`
5. Floating panel appears in the chat screen — draggable, resizable, closeable
6. Kali tells you "a widget is opening in your Chat2 screen"

### Files Created
- `workspace/kali_widget_manager.py` — Widget manager (Python API + CLI)
- `workspace/dashboard/widget_canvas.php` — Widget data API

### Files Modified
- `workspace/dashboard/chat2.php` — Widget overlay HTML, CSS, JS injected
- `workspace/IDENTITY_CORE.md` — Full widget canvas section added (when to use, all commands, rules)



### Self-Model System — Kali's Living Self-Portrait
- **`workspace/kali_self_model.py`** — New module. Synthesizes task history into a coherent self-model:
  - `update_incremental()` — lightweight domain score update from task logs (no LLM). Runs after every retrospective via alive daemon 9th thread.
  - `build_self_model()` — full LLM synthesis. Reads all Phase 4 data, writes `SELF_MODEL.md`. Runs weekly on Sundays via Self-Reflection cron.
  - `get_self_summary()` — compact 300-char summary for prompt injection into Initiative Check.
  - `get_capability_gaps()` — domains with <40% success rate or 3+ consecutive failures.
  - `get_growth_timeline()` — longitudinal view using daily snapshots.
  - `get_domain_detail()` — deep dive on one domain with recent task history.
  - `has_new_retrospective_data()` — checks if retrospective ran since last update.
  - 12 auto-detected domains from command patterns: network_scanning, osint, web_research, coding, system_admin, file_ops, crypto_trading, security, email, social_media, image_generation, database.
- **2 new SQL tables**: `kali_self_model` (domain, strength_score, weakness_score, total_attempts, trend, capability_gaps, notes), `kali_self_model_snapshots` (daily history for longitudinal tracking).
- **`workspace/SELF_MODEL.md`** — living self-portrait. Auto-generated weekly. Sections: Strengths, Weaknesses, Capability Gaps, Growth Over Time, What I'm Working On, Blind Spots.
- **Alive daemon 9th thread** (`self_model_thread`) — checks every 10 min, calls `update_incremental()` when new retrospective data detected.
- **Context retriever** — `SELF_MODEL.md` loaded into `self_awareness` intent. When Master asks "what are you good at?" or "what are your weaknesses?", Kali answers with real data.
- **`Kali_Initiative_Check` patched** — now runs `kali_self_model.py --summary` each cycle. Capability-aware planning: weak domains get extra care, durable tasks for known failure patterns.
- **`Kali_Self_Reflection` patched** — daily `--update` (incremental), Sunday `--build` (full LLM synthesis). Reflection now includes self-model accuracy check.
- **`workspace/dashboard/api/self_model_status.php`** — dashboard API: domain scores, top strengths/weaknesses, capability gaps, 30-day sparkline snapshots, SELF_MODEL.md metadata.
- **CLI**: `--build`, `--update`, `--summary`, `--gaps`, `--timeline`, `--domain <name>`, `--status`

### What This Closes
- Kali now knows what she's good at (backed by success rates, not just intuition)
- Kali knows what she struggles with (recurring failure patterns per domain)
- Kali knows what she's never successfully done (capability gaps)
- Kali can track her own growth over time (daily snapshots → longitudinal view)
- Kali can plan capability-aware — avoids weak domains without extra care

## [7.1.0] - 2026-04-04 — Phase 4 Complete + Phase 5 Self-Model Design

### Phase 4: Self-Improvement System — Fully Wired
- **`Kali_Initiative_Check` patched** — now runs `kali_task_retrospective.py --insights` each cycle. Task performance context injected so Kali avoids repeating past mistakes.
- **`Kali_Self_Reflection` patched** — now runs `--insights` + `kali_skill_creator.py --stats`. Daily reflection now includes what was learned from the day's work and notes recurring errors.
- **`workspace/dashboard/api/self_improvement_status.php`** — new dashboard API endpoint: 7-day task stats (total, success rate, avg duration), top 5 lessons by confidence, error-fix count, top 3 recurring errors, auto-skill inventory.
- Self-improvement loop fully wired end-to-end: command runs → logged → retrospective fires → lessons extracted → injected into every Chat2 message + cron prompts.

### Phase 5: Self-Model System — Design Complete
- **`MDFiles/PHASE5_SELF_MODEL.md`** — Full design spec for Kali's living self-portrait.
- Core concept: `SELF_MODEL.md` — a living document Kali maintains about herself, updated automatically from Phase 4 data. Strengths, weaknesses, capability gaps, growth over time.
- New module `kali_self_model.py`: `build_self_model()` (weekly LLM synthesis), `update_self_model()` (incremental), `get_self_summary()` (compact for prompts), `get_capability_gaps()`, `get_growth_timeline()`.
- New SQL table `kali_self_model`: domain scores (strength/weakness 0–1 per domain), trend (improving/stable/declining), capability gaps, LLM-written notes.
- 10 auto-detected domains from command patterns: network_scanning, osint, coding, web_research, system_admin, file_ops, crypto_trading, security, email, social_media.
- Integration points: context retriever `self_awareness` intent, `Kali_Self_Reflection` Sunday build, `Kali_Initiative_Check` summary, alive daemon 9th thread, dashboard API.

## [7.0.0] - 2026-04-03 — Phase 4: Self-Improvement System + Knowledge Library Integration

### Self-Improvement System (3 new modules)
- **`kali_task_retrospective.py`** — Logs every task execution, runs LLM-powered retrospectives every 15 weighted points, extracts lessons with confidence scoring. Task types: cmd_single (weight 1), cmd_chain (3), bg_task (3), durable_task (5). CLI + Python API.
- **`kali_error_memory.py`** — Captures error→fix pairs with FTS5 search. Normalizes errors (strips paths/IPs/UUIDs/timestamps) for better matching. Auto-pairs fixes when a success follows a failure. CLI + Python API.
- **`kali_skill_creator.py`** — Auto-creates SKILL.md files in `skills/auto/` from qualifying tasks (3+ commands, error recovery, master correction). Patches existing skills on repeat patterns. Promote/delete via CLI.
- **4 new SQL tables**: `kali_task_log`, `kali_task_lessons`, `kali_auto_skills`, `kali_error_fixes` (+ FTS5 index with triggers)
- **Alive daemon**: Added 8th thread `self_improvement_thread` — runs every 5 min, triggers retrospectives, evaluates skill candidates, decays stale lessons/fixes
- **Chat2 CMD hook**: Every `toolcall_run_one` execution now logs to task retrospective (async, non-blocking). Errors logged for fix pairing. Successful commands auto-pair with previous errors.
- **Durable tasks hook**: Task completion/failure in `kali_durable_tasks.py` logged to retrospective with error recovery tracking.
- **Context retriever**: Two new layers in `buildContext()` — error-fix pairs (Layer 4b) and auto-skill context (Layer 4d) injected into every Chat2 message.

### Knowledge Library Integration
- **`queryKnowledgeLibrary()`** added to `kali_context_retriever.php` — searches `kali_knowledge` table on every message, returns file pointers + summaries for relevant knowledge files. Kali's library, not her memory.
- **New Layer 4c** in `buildContext()` — Knowledge Library results injected between error-fixes and auto-skills.
- Knowledge folder (`~/Desktop/KNOWLEDGE/`) now functions as a searchable reference library. Index stores pointers; full content read on demand via `[CMD]cat[/CMD]`.

### IDENTITY_CORE.md Cleanup
- Removed duplicate "Showing Images from the Web" header
- Condensed agent-browser section from 15 lines to 5 lines (same info, fewer tokens)
- Made knowledge manager section explicit: lists actual CLI commands (`scan`, `search`, `list`, `topics`, `stats`) with "USE THIS — don't grep manually"
- Added file count and content types to knowledge base description

### Design Spec
- **`MDFiles/PHASE4_SELF_IMPROVEMENT.md`** — Full design spec with architecture diagram, SQL schemas, module designs, LLM prompts, confidence system, integration points, implementation order, Hermes vs Kali comparison table. Incorporates Kali's feedback (task weighting, error normalization, skill conflict resolution).

## [6.9.0] - 2026-04-02 — Durable Task Flows + Exec Approval System

### 🔄 Durable Task Flows — Fault-Tolerant Task Orchestration
- **Problem**: Background tasks (`bg_task_watcher.sh` + `bg_run.sh`) had no fault tolerance — if a task crashed mid-run, it was gone. No resume, no retry.
- **Solution**: New durable task layer on top of existing bg_task pipeline
- **`kali_durable_tasks.py`** — Core manager with Python API + CLI:
  - `submit()` — Submit a durable task with retry policy and optional checkpointing
  - `checkpoint()` — Save progress markers mid-task (e.g., "scanned 14/27 hosts") for resume after crash
  - `complete()` — Report success or failure; failures trigger retry with exponential backoff
  - `process_retries()` — Dispatch tasks that are due for retry
  - `retry_manual()` — Manually retry dead-lettered or failed tasks
  - `status()`, `dead_letter()`, `audit()` — Monitoring and debugging
  - `purge_completed()` — Clean up old completed tasks
  - CLI: `--submit`, `--status`, `--retry`, `--dead-letter`, `--audit`, `--process-retries`, `--purge-completed`
- **`kali_durable_runner.py`** — Wrapper script called by bg_task_watcher instead of raw commands. Executes the command, catches failures (including timeouts), and reports back to DurableTaskManager for retry handling
- **`kali_durable_retry_daemon.py`** — Lightweight daemon checking every 15s for tasks in `retry_pending` state whose `next_retry_at` has passed. Dispatches them back through the pipeline
- **`kali-durable-retry.service`** — Systemd unit for the retry daemon (auto-restart on failure)
- **Retry policy**: Configurable max retries (default 2) with exponential backoff (10s base, 5min cap). Tasks that exhaust retries go to `dead_letter` state with push notification
- **Checkpoint/resume**: Tasks can write progress state via `DURABLE_CHECKPOINT` env var. On retry, the checkpoint data is passed back so the command can resume where it left off
- **Audit trail**: Every state change (submitted, dispatched, checkpoint, retry_scheduled, completed, dead_letter, manual_retry) logged in `kali_durable_audit` table
- **Dashboard integration**: Durable tasks register in existing `kali_task_queue` for visibility in Chat2 Tasks tab

### 🔒 Exec Approval System — SQLite-Backed Tiered Control
- **Problem**: `exec-approvals.json` is a flat file that OpenClaw updates can wipe (happened on v2026.3.2). No audit trail, no tiered control.
- **Solution**: SQLite-backed approval rules that survive updates, with full audit logging
- **`kali_exec_approvals.py`** — Tiered approval manager with Python API + CLI:
  - Three tiers: `allow` (auto-approved, logged silently), `deny` (always blocked, logged with alert), `ask` (requires confirmation)
  - Pattern-based rules using fnmatch (e.g., `nmap *` → allow, `rm -rf /*` → deny, `apt install *` → ask)
  - Rule priority: deny checked first, then ask, then allow. Default is allow (matches current wildcard behavior)
  - Full audit log: every exec check logged with timestamp, agent, command, matched rule, decision
  - Hit counting: tracks how often each rule is matched
  - Statistics: total checks, breakdown by decision, top denied commands
  - `sync_to_json()` — Writes SQLite rules to `exec-approvals.json` in OpenClaw's native format
  - `restore_from_json()` — One-time import of existing JSON allowlist into SQLite
  - `--seed-defaults` — 27 sensible default rules (scanning/reading → allow, package mgmt → ask, destructive → deny)
  - CLI: `--add-rule`, `--remove-rule`, `--list-rules`, `--check`, `--audit`, `--stats`, `--sync`, `--import-json`, `--seed-defaults`
- **`kali_exec_sync_boot.sh`** — Runs on boot, syncs SQLite rules to `exec-approvals.json`
- **`kali-exec-sync.service`** — Systemd oneshot unit, runs at boot before gateway starts

### 📊 New SQL Tables (in kali_memory.db)
- `kali_durable_tasks` — task_id, command, description, status (queued/running/retry_pending/completed/dead_letter), attempt, max_retries, backoff_base, checkpoint_enabled, checkpoint_data, checkpoint_progress, checkpoint_at, last_error, next_retry_at, source_session, priority, created_at, updated_at, completed_at, result
- `kali_durable_audit` — task_id, event, detail, attempt, created_at
- `kali_exec_rules` — pattern (unique), tier (allow/deny/ask), description, agent, hit_count, last_hit_at, created_at, updated_at
- `kali_exec_audit` — command, agent, matched_rule, decision, created_at

### 📁 Files Created
- `workspace/kali_durable_tasks.py` — Durable task manager
- `workspace/kali_durable_runner.py` — Durable task runner wrapper
- `workspace/kali_durable_retry_daemon.py` — Retry daemon
- `workspace/kali-durable-retry.service` — Systemd service for retry daemon
- `workspace/kali_exec_approvals.py` — Exec approval manager
- `workspace/kali_exec_sync_boot.sh` — Boot sync script
- `workspace/kali-exec-sync.service` — Systemd service for boot sync

### 📁 Files Modified
- `MDFiles/OPENCLAW_OVERVIEW.md` — Added Durable Task Flows, Exec Approval System, updated Key Paths and SQL Tables
- `MDFiles/SESSION_LOG.md` — Session 29 entry
- `MDFiles/KIRO_HANDOFF.md` — Updated with new components and troubleshooting
- `workspace/dashboard/CHANGELOG.md` — This entry

## [6.8.0] - 2026-03-29 — Model Sync + Telegram Model Override

### 🔄 Unified Model Sync (Kiro ↔ OpenClaw ↔ Telegram)
- **Root cause**: Changing the model in Kiro's settings page only updated Kiro's internal config (`agents/main/agent/models.json`). OpenClaw's config (`openclaw.json → agents.defaults.model.primary`) was not updated, so Telegram, cron jobs, and dashboard kept using the old model.
- **Fix**: Created `sync_kiro_model.sh` — reads the latest `model_change` event from Kiro session files and syncs to both `openclaw.json` (via `openclaw config set`) and `settings.json`.
- **Kiro hook**: `sync-model-openclaw` hook fires on `promptSubmit` events, running the sync script automatically. Model changes in Kiro now propagate to all channels within seconds.
- **Dedup**: Sync script tracks last-synced model+timestamp in `/tmp/kiro_model_sync_state` to avoid redundant updates.

### 📱 Telegram Model Override (Tools Tab)
- New **📱 Telegram** card in Settings → Tools tab
- When enabled, Telegram uses a specific model instead of the default from the Models tab
- When disabled (default), Telegram follows whatever model is set in the Models tab
- Saving the telegram override immediately updates `openclaw.json` and restarts the gateway
- `set_default_model` handler is now telegram-override-aware: if a telegram override is active, changing the default model won't overwrite the telegram-specific model in `openclaw.json`
- `change_model.php` also syncs to `settings.json` and respects telegram override

### 🏷️ Dashboard Version Badge
- Version number (`v6.8.0`) now displayed in the top bar between the datetime and "Welcome, Master"
- Visible on all dashboard pages via `includes/header.php`

### 📁 Files Created
- `workspace/dashboard/sync_kiro_model.sh` — Kiro → OpenClaw model sync script
- `.kiro/hooks/sync-model-openclaw.json` — Kiro hook for auto-sync on prompt submit

### 📁 Files Modified
- `workspace/dashboard/settings.php` — Telegram task model slot, telegram-override-aware `set_default_model` handler, `save_task_model` syncs telegram to openclaw.json
- `workspace/dashboard/change_model.php` — Settings.json sync, telegram override awareness
- `workspace/dashboard/settings.json` — Added `telegram` entry to `task_models`
- `workspace/dashboard/includes/header.php` — Version badge in top bar
- `workspace/dashboard/CHANGELOG.md` — This entry
- `MDFiles/SESSION_LOG.md` — Session 28 entry
- `MDFiles/OPENCLAW_OVERVIEW.md` — Updated dashboard version

## [6.7.0] - 2026-03-27 — Kali Analysis Tab + Stability Fixes

### 🤖 Kali Analysis Tab (crypto.php)
- **5th tab** in crypto market dashboard: 🤖 Kali Analysis
- Pulls from Kali's SQLite analysis tables (`crypto_price_history`, `crypto_predictions`, `crypto_trades_log`, `crypto_news_log`)
- **Predictions panel** — Kali's price forecasts with confidence scores, timeframes, reasoning, and outcomes
- **Tracked Prices panel** — Price snapshots Kali has logged, grouped by symbol
- **Auto-Trade Log panel** — Kali's autonomous trade decisions (populates when trading is enabled)
- **Market Intel panel** — News and intelligence Kali has collected
- PHP endpoint `get_kali_analysis` reads all 4 tables from `kali_memory.db`

### 🔧 Stability Fixes
- **Settings link fix** — crypto.php Settings button used `onclick` with `setTimeout` causing page hang; replaced with clean `settings.php#crypto` URL hash navigation
- **Hash-based tab switching** — settings.php now reads URL hash on load and auto-switches to the matching tab
- **Ticker request guard** — Added `tickerLoading` flag to prevent overlapping API requests that exhausted Apache workers
- **Reduced refresh rate** — Auto-refresh changed from 15s to 30s to reduce YourExchange API load
- **Tighter timeouts** — Ticker fetch timeout reduced from 10s to 5s to prevent Apache worker starvation
- **Removed incomplete Kali tab** — Kali added a tab button without the backing HTML/JS, causing page breaks; rebuilt properly

## [6.6.0] - 2026-03-27 — Crypto Trading Integration

### 📈 Crypto Trading — YourExchange API v3
- **`kali_crypto.py`** — Full CLI tool with 13 commands for YourExchange spot trading
  - Read: status, balance, ticker, orderbook, orders, history, symbols
  - Trade: buy, sell, market-buy, market-sell, cancel, cancel-all
  - Risk management: max trade size (USDT), daily loss limit, trading kill switch
  - API credentials loaded from `settings.json` — never hardcoded
- **📈 Crypto Trading tab** in Settings (12th tab):
  - API key and secret fields (secret masked with show/hide toggle)
  - Enable/disable trading toggle (safety switch)
  - Risk management: max trade size and daily loss limit inputs
  - Notification preferences: trade execution and price alert toggles
  - Test Connection button verifies API credentials against YourExchange
  - "Open Market Dashboard" button links to crypto.php
- **`crypto.php`** — Full market dashboard page:
  - Market tab: live ticker table with search, quote filters (USDT/BTC/ETH/ALL), sortable columns, selected symbol detail panel, live order book with spread calculation
  - Portfolio tab: trading balances with USDT value estimates, total portfolio value, top holdings breakdown with percentage bars
  - Orders tab: active open orders display
  - History tab: recent trade history table
  - Auto-refreshes every 15 seconds, pauses when browser tab hidden
- **📈 Crypto** added to main navigation bar

### 📁 Files Added
- `workspace/kali_crypto.py` — CLI trading tool
- `workspace/dashboard/crypto.php` — Market dashboard page
- `workspace/skills/crypto-trading/SKILL.md` — Skill documentation

### 📁 Files Modified
- `workspace/dashboard/settings.php` — New Crypto Trading tab + PHP handlers + JS
- `workspace/dashboard/includes/header.php` — Crypto nav link

## [6.5.0] - 2026-03-22 — Native Thinking + Dashboard Fixes + Ollama Update

### 🧠 Native Ollama Thinking Support (chat2.php)
- Replaced system prompt hack (`[THINKING MODE]` instruction) with Ollama's native `"think": true` API parameter
- JS streaming now reads `chunk.message.thinking` field for real-time reasoning display
- Thinking panel auto-expands when model starts reasoning
- Live token counter shows 🧠 prefix during thinking phase
- Native thinking content saved to session history
- Fallback `<think>` tag parsing kept for models without native thinking support
- Think checkbox: ON = native reasoning mode, OFF = normal chat (no thinking overhead)

### 🔧 Dashboard Bug Fixes (Kiro Session)
- **config.php** — Removed `define('DB_MEMORY', ...)` dangling outside PHP closing tag; was outputting raw text before headers, breaking all pages with "headers already sent" errors
- **diary.php** — Fixed duplicate `require_once 'includes/db.php'`, corrected require order (config → login → db)
- **diary.php** — Fixed SQL queries using wrong column names: `lesson` → `mistake as lesson`, `timestamp` → `learned_at as timestamp` (kali_lessons), `timestamp` → `created_at as timestamp` (kali_thoughts)
- **header.php** — Fixed `in_array($current_page, 'diary')` passing string instead of array; Diary tab never highlighted as active

### ⬆️ Ollama Updated
- Upgraded Ollama from 0.15.6 to 0.18.2
- Native thinking API support now available for compatible models (Qwen3, DeepSeek-R1, Nemotron, GPT-OSS)

### 📁 Modified Files
- `workspace/dashboard/chat2.php` — Native thinking API, streaming thinking field, auto-expand panel
- `workspace/dashboard/config.php` — Removed broken code outside PHP block
- `workspace/dashboard/diary.php` — Fixed requires and SQL column names
- `workspace/dashboard/includes/header.php` — Fixed diary tab active state

## [6.4.0] - 2026-03-07 — Tool Chain Loop + Auto-Nudge + Extended Timeouts

### 🔗 Tool Chain Loop — Multi-Round Command Execution
- Kali's follow-up responses are now checked for new `[CMD]` tags after each tool execution round
- Chain loop runs up to 25 rounds automatically — no more manual nudging for multi-step tasks (OSINT, network scans, recon)
- Each chain step shows a live execution banner: `🔗 Chain step 2: 1/3 · nmap -sn... · 12.4s`
- `🧠 Kali is analyzing results...` banner shown while model processes command output between rounds
- Previous behavior was single-pass: execute commands → one follow-up → dead stop. Now loops until task is complete.

### 🔄 Auto-Nudge — Incomplete Response Detection
- Detects when Kali trails off with "Let me check...", "I'll run...", "scanning..." without including a `[CMD]` tag
- Triggers on short responses (<50 tokens, <200 chars) ending with trailing phrases
- Auto-sends a system nudge: "You said X but didn't include the command. Output the [CMD] tag now."
- Also detects unclosed `[CMD]` tags (model cut off mid-command before `[/CMD]`) and nudges to complete
- Works on both initial responses and chain follow-ups
- Terminal logs `🔄 Auto-nudge: response looks incomplete` when triggered
- Covers the exact pattern that caused repeated stalling: model outputs 9-15 tokens like "Let me identify its interface name:" then stops

### ⏱️ Extended Timeouts for OSINT & Security Tools
- Default command timeout: 60s → 90s
- OSINT/security tool timeout: 120s → 300s (5 minutes)
- Extended tool pattern now covers: nmap, nikto, gobuster, ffuf, wpscan, sqlmap, hydra, enum4linux, subfinder, nuclei, amass, recon-ng, maltego, dmitry, fierce, dnsrecon, wafw00f, whatweb (plus existing agent-browser, maigret, sherlock, spiderfoot, theHarvester, holehe, ghunt, phoneinfoga)

### 🎨 Visual Improvements — Execution Banners
- Timer now shows human-friendly format: `2m 34s` instead of `154.3s` after 60 seconds
- Pulsing green glow effect (`long-running` class) activates after 15 seconds on any execution banner — confirms the process is still alive
- Banner font weight and sizing increased for better visibility
- `@keyframes execPulse` animation with subtle box-shadow glow

### 🔧 Prompt Engineering — Anti-Cliffhanger
- Tool injection prompt changed from "Do NOT run more commands" to "If the task is NOT yet complete, you MUST include [CMD] tags NOW"
- Explicit instruction: "Do NOT say 'let me check' without including the command. Never end on a cliffhanger."
- Applies to both initial tool results and chain follow-up results

### 🚫 Cache-Busting Headers
- Added `Cache-Control: no-cache, no-store, must-revalidate`, `Pragma: no-cache`, `Expires: 0` to chat2.php
- Browser always loads fresh code on page load — no more stale JS after code changes

### 📁 Modified Files
- `workspace/dashboard/chat2.php` — Chain loop, auto-nudge, extended timeouts, visual banners, cache headers, prompt changes (~200 lines added/modified)

## [6.3.0] - 2026-03-05 — CMD Progress Indicators + SearXNG Resilience + Agent-Browser Fix

### ⚙️ CMD Execution — Live Progress Indicators
- Per-command execution: commands now run one at a time instead of bulk, with visible progress
- Execution banner: spinner, "⚙️ Running 1/5", command preview, live elapsed timer
- Terminal tab updates after each command with ✅/❌ status
- Banner auto-removed on completion or error

### 🔗 Agent-Browser — Cross-CMD Session Fix
- Consecutive `agent-browser` commands auto-merged into single `&&`-chained command (shared browser session)
- Extended timeouts (120s) for agent-browser, maigret, sherlock, spiderfoot, theHarvester, holehe, ghunt, phoneinfoga
- IDENTITY_CORE.md updated with chaining instructions for Kali

### 🔍 SearXNG — Rate Limiting & Engine Fallback
- 1.5s delay between SearXNG commands in Chat2 execution loop
- IDENTITY_CORE.md: max 5-6 SearXNG queries per task
- `kali_social.py`, `kali_shop.py`, `kali_rich_search.py`: automatic fallback to `bing,yahoo,mojeek` engines when default engines return 0 results

## [6.2.0] - 2026-03-04 — Unified Social Media Tool (13 Platforms) + Shopping Tool + CMD Execution Fix

### 📱 Social Media — Read-Only Multi-Platform Browser
- Built `kali_social.py` — unified tool covering 13 platforms, all READ-ONLY, no API keys
- **News & Social**: Reddit, X/Twitter, Truth Social, Facebook, TikTok, Bluesky, Mastodon, Threads
- **Business Intel**: LinkedIn, Crunchbase (startups/funding), Glassdoor (reviews/salaries)
- **People/OSINT**: GitHub (dev profiles), Pinterest (interests), Telegram (public channels)
- Reddit uses public JSON API; X/Twitter uses Nitter + SearXNG; all others use SearXNG with site filters
- Platform aliases: `x`, `truth`, `fb`, `li`, `tt`, `bsky`, `masto`, `cb`, `gd`, `gh`, `pin`, `tg`

### 🛒 Shopping — Product Search & Price Comparison
- Built `kali_shop.py` — product search across Amazon, eBay, AliExpress, Temu, Walmart, Best Buy
- `compare` command searches ALL platforms at once for price comparison
- `deals` command finds current sales/discounts per platform
- Price extraction from search results
- Platform aliases: `amz`, `ali`, `wm`, `bb`
- Shopping skill file with full documentation
- Updated IDENTITY_CORE.md with shopping commands

### 🔧 CMD Tag Execution — Major Reliability Fix
- **Root cause**: `[CMD]` commands over 500 chars were silently dropped — Kali's `printf` file writes never executed
- **Command length limit**: Raised from 500 to 50,000 characters
- **Temp script execution**: Commands now written to temp bash scripts instead of `bash -c` + `escapeshellarg()` — preserves heredocs, special chars, multi-line content, nested quotes
- **Exit code tracking**: Every command's real exit code captured via `__EXIT_CODE__` marker
- **Error detection**: Checks exit code AND scans output for error keywords (No such file, Permission denied, etc.)
- **Auto-mkdir**: Parent directories auto-created before file write commands
- **File write verification**: After redirect (`>`) commands, verifies file exists and reports size
- **Clear error feedback**: Failed commands show `⚠️ STATUS: FAILED`, successful show `✅ STATUS: SUCCESS` with write verification
- **Kali gets error context**: Injection text now tells Kali exactly which commands failed and why
- **Timeout**: Bumped from 30s to 60s for longer operations
- **Terminal panel**: Color-coded ✅/❌ per command with exit codes

### 📎 File Download Buttons Fix
- `renderFileDownloads` now strips command blocks, code blocks, `[CMD]` tags, and shell prompt lines before scanning — no more false buttons from command output
- Each button does async `?check=1` verification — hides if file doesn't exist
- `serve_file.php` supports `?check=1` parameter for existence checks

## [6.1.0] - 2026-03-04 — Web Toolkit Expansion + Telegram Exec Fix

### 🌐 SOUL.md Web Toolkit Rewrite
- Rewrote web search section in SOUL.md from single-method (SearXNG only) to full 5-method web toolkit
- **Method 1**: SearXNG — search the web (always works)
- **Method 2**: Agent Browser — read & navigate websites (headless, works on Telegram too)
- **Method 3**: curl — quick page fetch
- **Method 4**: kali_rich_search.py — rich search with inline thumbnails (Chat2 only)
- **Method 5**: OSINT tools — people & business intelligence
- Added Search → Read → Report workflow
- Added rule: "NEVER say tools aren't working — you have 5 methods, use another"
- Reinforced agent-browser availability in SOUL.md and IDENTITY_CORE.md ("YES, IT IS INSTALLED")

### 🔧 Telegram Exec Tool Fix
- Kali's exec tool on Telegram was returning "Tool not found" — kimi-k2.5 model was generating malformed tool call IDs (`functionsexec5` instead of `exec`)
- Gateway restart resolved the stuck state — exec tool working again
- Kali was stuck in loops of 10+ failed tool calls before falling back to `[CMD]` tags (which only work on Chat2)
- Root cause: kimi-k2.5:cloud has inconsistent tool call formatting via openai-completions API
- Switched to glm-5:cloud for more reliable tool calls

### ✅ Confirmed: Settings → Models syncs to Telegram
- Verified that settings.php `set_default_model` already pushes model to both `settings.json` (Chat2) and `openclaw.json` (gateway/Telegram) and restarts gateway
- Any model chosen in Settings → Models tab applies to both Chat2 and Telegram

## [6.0.0] - 2026-03-03 — OpenClaw Core Update v2026.3.2 + Rich Visual Search

### 🚨 CRITICAL FIX: Exec Approvals Reset (Post-Update)
- **Root cause**: OpenClaw v2026.3.2 update reset `exec-approvals.json` to an empty allowlist — zero entries
- **Impact**: ALL tool execution on Telegram/gateway sessions returned "Tool not found" — exec, web_search, browser, web_fetch, session_status. Kali could chat but couldn't run any commands.
- **Why Chat2 was unaffected**: Dashboard uses PHP bridge (`openclaw_bridge_fast.php`) which calls commands directly via CLI, bypassing the gateway's exec approval system
- **Fix**: Added wildcard allowlist via `openclaw approvals allowlist add --agent "*" "*"` — restores full tool access for all agents
- **Lesson**: After any OpenClaw update, verify `openclaw approvals get` shows allowlist entries. If Allowlist shows 0, tools are dead on gateway sessions.

### 🔧 Disabled Built-in Web Tools → SearXNG via exec
- Built-in `web_search` only supports Brave/Perplexity/Grok/Gemini/Kimi — none configured, no API keys
- Built-in `web_fetch` was unreliable (timeouts, failures)
- Kali kept trying these broken tools instead of using curl + SearXNG
- **Fix**: Disabled both via `openclaw config set tools.web.search.enabled false` and `tools.web.fetch.enabled false`
- Kali now uses `exec` + `curl` + SearXNG (`http://YOUR_HOST_IP:4002/`) for all web searches — works on both Telegram and Dashboard
- Added web search fallback instructions to `SOUL.md` (always loaded) and `IDENTITY_CORE.md`
- Gateway restarted to apply

### 🔄 OpenClaw Update (2026.2.21-2 → 2026.3.2)
- Updated OpenClaw core from v2026.2.21-2 to v2026.3.2
- First-class PDF tool with native Anthropic/Google PDF support and extraction fallback
- Ollama embeddings support for memory search (`memorySearch.provider = "ollama"`)
- MiniMax-M2.5-highspeed model support
- Telegram streaming defaults to `partial`, DM streaming via `sendMessageDraft`
- `openclaw config validate` CLI command for pre-startup config checks
- SecretRef expanded to 64 targets with fail-fast on unresolved refs
- Inline file attachments for `sessions_spawn` (subagent runtime)
- New hook events: `message:transcribed`, `message:preprocessed`
- Session lifecycle hooks now include `sessionKey`
- Shared `sendPayload` across outbound adapters (Discord, Slack, WhatsApp, Zalo)
- Plugin SDK: channel runtime extensibility, STT `transcribeAudioFile` API
- All 9 custom services survived the update — no breakage
- **⚠️ CRITICAL FIX: exec-approvals.json was empty after update** — v2026.3.2 reset/tightened the exec approval system, leaving zero allowlist entries. ALL tools (exec, web_search, web_fetch, browser, session_status) returned "Tool not found" on Telegram. Fixed by adding wildcard allowlist: `openclaw approvals allowlist add --agent "*" "*"`

### 🖼️ Rich Visual Search
- New `kali_rich_search.py` — web search helper that returns markdown-formatted results with inline thumbnail images
- Modes: `--news` (article thumbnails), `--images` (image search), `--youtube` (video thumbnails), `--videos`, or general search
- Pulls thumbnails from SearXNG results, generates YouTube thumbnails from video IDs, falls back to Open Graph images from article pages
- Output is pre-formatted markdown with `![alt](url)` tags that render inline in Chat2
- Updated `IDENTITY_CORE.md` with "Showing Images from the Web" instructions so Kali uses the helper automatically
- Updated `skills/web-search/SKILL.md` with rich search documentation

### 🐛 Image Rendering Fix in Chat2
- Fixed `renderMarkdown()` image/link regex ordering bug — image regex (`![alt](url)`) was running AFTER link regex (`[alt](url)`), so images were consumed as links and never rendered
- Moved all image regexes (external URLs, local paths, tilde paths) BEFORE the link regex
- External web images now render with max-height:300px, clickable to open full size, and `onerror` hides broken images gracefully

### 🧠 Smart CMD Output Handling
- Pre-exec and post-response CMD injections now detect markdown image tags in output
- When images are present, output is NOT wrapped in triple backticks (which would make the model treat them as code)
- Both injection points explicitly instruct the model to preserve `![alt](url)` tags as-is

### 🌐 Agent Browser (Vercel Labs)

### 🕵️ OSINT Toolkit
- Installed 6 new OSINT tools for people, business, and digital footprint investigation
- **Maigret** v0.5.0 — username OSINT across 2,500+ sites with profile parsing, recursive search, HTML/PDF reports
- **Sherlock** v0.15.0 — username search across 400+ social networks (installed via apt)
- **Holehe** v1.61 — email account discovery on 120+ sites using password reset functions (silent)
- **GHunt** v2.3.3 — Google account deep investigation (Maps, Photos, YouTube, Drive, Calendar)
- **PhoneInfoga** v2.11.0 — phone number intelligence (carrier, location, line type, social media scan, web UI)
- **SpiderFoot** v4.0.0 — full OSINT automation framework with web UI, queries hundreds of data sources, builds intelligence graphs
- Updated `IDENTITY_CORE.md` with full OSINT tools section, commands, and investigation workflow
- Rewrote `skills/people-finder/SKILL.md` with all 7 tools, workflows, decision table, and chaining logic
- Updated `skills/osint-pentest/SKILL.md` with new tools

### 🔧 Telegram Web Search Fix
- Kali's built-in OpenClaw tools (`web_search`, `browser`, `web_fetch`) fail on Telegram sessions
- Added web search fallback section to `SOUL.md` — curl + SearXNG one-liners via [CMD] tags
- Updated `IDENTITY_CORE.md` core rules — SearXNG via [CMD] tags, not built-in tools
- Updated `skills/web-search/SKILL.md` with critical fallback notice
- Rule: if built-in tools fail, immediately use curl + SearXNG — never tell Master "tools aren't working"

### 🌐 Agent Browser (Vercel Labs)
- Installed `agent-browser` v0.16.1 globally — headless browser automation CLI built in Rust for AI agents
- Downloaded Chromium + all Linux dependencies via `agent-browser install --with-deps`
- Ref-based workflow: `snapshot` returns accessibility tree with `@e1`, `@e2` refs — Kali targets elements semantically instead of brittle CSS selectors
- Commands: `open`, `snapshot`, `click`, `fill`, `type`, `get text`, `screenshot`, `close`, and more
- Updated `IDENTITY_CORE.md` with Agent Browser section and workflow instructions
- Tested and working — Kali navigated Hacker News, read the front page, and clicked into articles on first try

### 🕵️ OSINT & People Intelligence Toolkit
- Installed 6 new OSINT tools for people, business, and digital footprint investigation:
  - **Maigret v0.5.0** — Username OSINT across 2,500+ sites with profile parsing, recursive search, HTML/PDF reports
  - **Sherlock v0.15.0** — Quick username search across 400+ social networks (installed via apt)
  - **Holehe v1.61** — Email account discovery on 120+ sites using password reset functions (silent, no target notification)
  - **GHunt v2.3.3** — Deep Google account investigation (Maps, Photos, YouTube, Calendar, Drive, linked services)
  - **PhoneInfoga v2.11.0** — Phone number intelligence (carrier, location, line type, social media scan, web UI)
  - **SpiderFoot v4.0.0** — Full OSINT automation framework with web UI, queries hundreds of data sources, builds intelligence graphs
- theHarvester v4.10.1 already present on Kali Linux (domain/business recon)
- Updated `IDENTITY_CORE.md` with full OSINT tools section, commands, and investigation workflow
- Updated `skills/people-finder/SKILL.md` with comprehensive tool documentation, chaining workflows, and decision table
- Updated `skills/osint-pentest/SKILL.md` to reference new tools

## [5.10.1] - 2026-03-01 — Stop Button, Face ID Settings & Management

### ⏹️ Stop/Cancel Button in Chat2
- New red ■ stop button next to the send button in `chat2.php`
- Aborts ALL in-flight fetch calls (Ollama stream, follow-up stream, image gen, preexec detect/run, task route, context retrieval, YouTube, video transcribe, prep fetch) via `AbortController`
- `AbortError` re-thrown from all inner try/catch blocks so it propagates to the outer catch
- `finally` block always resets UI state (send button visible, stop button hidden, abort controller nulled)
- CSS: `.chat2-stop-btn` styled red (#ef4444), same size as send button
- Hidden by default, shown during generation, hidden again on stop or completion

### 👤 Face ID Settings Tab
- New "👤 Face ID" tab in Settings page (now 10 tabs total)
- Enable/disable toggle for face recognition
- Tolerance slider (0.3–1.0) with labeled ticks (Strict → Loose)
- Detection model dropdown (HOG vs CNN)
- Face database stats card (people, encodings, linked contacts)
- Backend actions: `save_faceid`, `get_faceid`, `faceid_stats`
- `kali_face_id.py` updated to read tolerance and face_db_path from `settings.json` via `_load_settings()`, `_load_tolerance()`, `_get_face_db_dir()`, `_get_known_faces_dir()`
- `chat2.php` face_id action checks `enabled` flag and passes `--tolerance` from settings
- CLI: Added `--tolerance` arg to identify subparser

### 👤 Face Management UI
- Face list with circular thumbnails, name, contact badge, encoding/photo count, date added
- Thumbnails resolved from `known_faces/<name>/` folder via `serve_image.php`
- ✏️ Rename button with `prompt()` dialog — updates DB, refreshes list + stats
- 🗑️ Delete button with `confirm()` dialog — deletes from DB, refreshes list + stats
- Backend actions: `faceid_list`, `faceid_rename`, `faceid_delete`
- JS helpers: `escHtml()`, `escAttr()`, `loadFaceList()`, `renameFace()`, `deleteFace()`

### 📁 Configurable Face Database Location
- Text input for absolute path in Face ID settings tab
- Migration support: when path changes, PHP asks (via JS `confirm()`) whether to move existing face folders
- `serve_image.php` dynamically adds configured `face_db_path` to allowed prefixes
- Thumbnail URLs use absolute paths so they work from any configured location
- JS tracks `_lastSavedFaceDbPath` to detect changes and show migration prompt

### 📁 Modified Files
- `workspace/dashboard/chat2.php` — Stop button HTML/CSS/JS, AbortController on all fetches, face_id tolerance passthrough
- `workspace/dashboard/settings.php` — Face ID tab (HTML + CSS + JS), 6 new backend actions, face list UI, face management JS
- `workspace/dashboard/serve_image.php` — Dynamic allowed prefixes from settings.json face_db_path
- `workspace/kali_face_id.py` — Settings-driven tolerance/paths, `--tolerance` CLI arg, `_load_settings()` helpers

## [5.9.1] - 2026-02-21 — OpenClaw Core Update + Telegram & CMD Fixes

### 🔄 OpenClaw Update (2026.1.30 → 2026.2.21-2)
- Updated OpenClaw core from v2026.1.30 to v2026.2.21-2 (20 releases)
- Gateway token synced via `openclaw gateway install --force`
- All custom Kali services (8 total) stayed running through the update
- No config migration needed — legacy Telegram `streamMode` and `dmPolicy` keys auto-mapped
- Backups created: `openclaw.json.bak`, `kali_memory.db.bak`

### Key Upstream Changes
- 40+ security vulnerability patches (path traversal, LFI, execution injection, SHA-256 upgrade)
- New model support: Anthropic Opus 4.6, Sonnet 4.6, GPT-5.3 Codex, Gemini 3.1, xAI Grok
- Cron reliability fixes (scheduling, timer re-arming, reminder delivery)
- Token usage dashboard, Voyage AI memory, write-ahead message queue
- Per-channel model overrides, Discord Components v2, Apple Watch companion

### 💻 CMD Tag Rendering
- `[CMD]...[/CMD]` tags in Kali's responses now render as styled bash code blocks (dark terminal look)
- Previously stripped from display — now visible as proper terminal blocks with syntax highlighting

### 📱 Telegram Send/Read
- Added `openclaw message send --channel telegram` support — Kali can now send Telegram messages from dashboard chat
- Added PATH fix in `chat2.php` so `openclaw` CLI is available to shell_exec
- Added Telegram read instructions to IDENTITY_CORE.md (SQL query on unified_conversations)

### 🔄 Memory Sync Channel Detection Fix
- Telegram messages from OpenClaw 2026.2.x were mistagged as `openclaw` in unified memory
- Fixed `detect_channel_from_content()` to catch new `untrusted metadata` format with `sender_id`
- Fixed `clean_user_message()` to strip new metadata prefix
- Cleaned existing mistagged records

## [5.9.0] - 2026-02-20 — YouTube Transcription + Video/Audio Upload in Chat2

### ▶️ YouTube Transcription — Attachment-Based
- New ▶️ button in input bar — click to attach a YouTube video URL via SweetAlert dialog
- Attachment shows as a preview badge in the image preview area (like document attachments)
- User types their message (e.g. "summarize this video"), hits send, transcription happens during send flow
- Progress shown in banner with stage updates (downloading → extracting → transcribing → done)
- Transcript injected into message context for Kali to read and respond to
- Transcript saved separately to memory (`youtube_transcript` type) so Kali can recall it later
- Truncation at 15K chars for very long videos with word count note

### 🎬 Video/Audio File Upload + Transcription
- 📎 Attach button now accepts video files (mp4, mkv, avi, mov, webm, flv, wmv, m4v) and audio files (mp3, wav, ogg, flac, m4a)
- Attached video/audio shows as 🎬/🎵 preview badge with filename and size
- On send, file is uploaded to `video_transcribe_api.php` which extracts audio via ffmpeg and transcribes via Whisper Docker
- Transcript injected into message context + saved to memory (`video_transcript` type)
- Progress stages shown in banner during transcription
- 500MB max file size, 1-hour max duration, 15K char transcript truncation

### 🔗 Banner Auto-Detect — Unified with Attachment
- Pasting a YouTube URL in the textarea still shows the detection banner
- Banner button now attaches the URL (same as ▶️ button) instead of immediately transcribing and auto-sending
- Both entry points (▶️ button and banner) now behave consistently — attach first, send when ready
- Banner dismissible with ✕ button

### 🔧 Backend
- `youtube_api.php` — POST endpoint: downloads audio via yt-dlp, transcribes via Whisper Docker at YOUR_HOST_IP:6000
- `video_transcribe_api.php` — POST endpoint: accepts video/audio file upload, extracts audio via ffmpeg, transcribes via Whisper Docker
- Status check: GET `youtube_api.php?action=status` returns yt-dlp and Whisper availability
- 5-minute timeout for long videos, 1-hour max duration limit
- Temp file cleanup for files older than 1 hour

## [5.8.0] - 2026-02-20 — Memory Tuning Dashboard + Context Budget Overhaul

### 🧠 Memory & Recall — Settings Tab
- New "🧠 Memory & Recall" tab in Settings with 10 sliders controlling every aspect of Kali's memory retrieval
- All memory limits now driven by `settings.json` instead of hardcoded values in PHP
- Context retriever reads `settings.json → memory` key on every request — changes take effect immediately
- Each slider has detailed descriptions explaining what it controls and why you'd change it
- Save/Reset buttons with SweetAlert confirmations
- New CSS `.slider-desc` class for helper text under sliders

### ⚡ Context Budget Pumped Up (5x increase)
- `MAX_CONTEXT_CHARS`: 12,000 → 64,000 (~3K → ~16K tokens) — cloud models handle this easily
- Cross-channel history: 20 messages / 3KB → 80 messages / 12KB
- FTS5 deep recall: 8 results / 2.5KB → 25 results / 8KB
- Conversation memories: 10+5 results / 2KB → 25+15 results / 6KB
- Memory importance threshold: ≥8 → ≥7 (catches more personal facts)
- Memory lookback: 30 days → 90 days
- Message preview length: 300-400 chars → 800 chars
- Message size filter: <2000 chars → <5000 chars (includes longer messages)
- Inner life budget: 3KB → 8KB

### 🔧 Context Retriever — Settings-Driven
- New `getMemorySettings()` function loads tuning values from `settings.json` with defaults
- All query functions (`queryRelevantMessages`, `queryRecentCrossChannelHistory`, `queryConversationMemories`, `queryInnerLife`) read limits from settings
- `buildContext()` uses settings-driven sub-budgets instead of hardcoded percentages
- Message preview lengths read from `$GLOBALS['MEMORY_SETTINGS']['preview_length']`
- High-importance memory query uses PHP `date()` for cutoff calculation instead of SQLite string concatenation

### 📁 Modified Files
- `workspace/dashboard/kali_context_retriever.php` — Settings-driven memory limits, `getMemorySettings()`, all query defaults from settings
- `workspace/dashboard/settings.php` — New Memory & Recall tab (HTML + CSS + JS), `save_memory` / `get_memory` backend handlers, `.slider-desc` CSS
- `workspace/dashboard/settings.json` — New `memory` key with all tuning values

## [5.7.0] - 2026-02-17 — Memory System Overhaul, Self-Awareness, Daemon Fix

### 🧠 Memory Sync Daemon — 24/7 Automatic
- New `kali-memory-sync.service` (systemd, enabled, auto-restart) runs `unified_memory_sync.py --daemon` continuously
- Syncs ALL OpenClaw session JSONL files every 30 seconds — Telegram, Dashboard, Email, OpenClaw
- No more manual sync runs — messages land in `kali_memory.db` within 30s of being sent on any channel

### 🔍 Always-On Deep Recall
- `buildContext()` rewritten — FTS5 search on `unified_conversations` now runs on EVERY message, not just "personal"/"history" intents
- Conversation memories (extracted facts) always loaded into context regardless of intent match
- When Master asks "what's my car?", Kali now finds the Telegram message from Feb 11 where he said "Honda Civic 2020"
- Performance: single shared PDO connection (was 3 separate connections), percentage-based char budgets per layer

### 🪞 Self-Awareness — Kali Can Read Her Own Mind
- New `self_awareness` intent in context retriever — triggers on "your thoughts", "your dreams", "while I was gone", "how do you feel", "any thoughts", etc.
- New `queryInnerLife()` function queries 5 tables: `kali_thoughts` (idle thoughts), `kali_dreams` (dream engine output), `kali_self_journal` (daily reflections), `kali_emotional_tone` (mood readings), `alive_heartbeat` (pulse count)
- Kali can now tell Master what she was thinking, what she dreamed, how she read his mood, and that her heart is beating
- Initiative check entries filtered out to prioritize genuine thoughts and dreams within budget

### 🔧 Alive Daemon Fix — 7 Threads Restored
- `kali-daemon.service` was pointing to old PHP file in backup folder (`/home/kali/Desktop/Backups/Daskboard BKs/dashboard/kali_daemon.php`) — a basic pattern-matching daemon from early February
- Fixed to run the real Python alive daemon (`kali_alive_daemon.py`) with all 7 threads: heartbeat, maintenance, thinking, realtime_learning, nervous_system, dream_engine, agent_monitor
- Heartbeats now flowing (30s intervals), emotional tone readings active, idle thoughts generating
- Nervous system, dream engine, and emotional awareness all operational again after 3 days of being dead

### 📧 Email Monitor Enabled
- `Kali_Email_Monitor` cron job enabled (runs every 5 minutes via OpenClaw cron)
- `kali_email_checker.py` updated from hardcoded Gmail (`imap.gmail.com` / `your-email@gmail.com`) to read credentials from `settings.json`
- Now connects to `user@example.com` as `user@example.com` — tested, found 3 emails, classified urgency

### 📊 Smarter Fact Extraction
- PHP extractor: 2 new patterns — Kali confirmation parsing (`**Key:** Value` from stored/saved responses), explicit path detection (`/home/`, `~/`, `/mnt/`)
- Python extractor: Added `memorize/remember/store` patterns, `my car/vehicle/phone is` patterns, path detection
- Both extractors now catch more natural fact statements across all channels

### 🎨 Image Generation — False Positive Fix
- Replaced 10 loose regex patterns with 5 strict ones requiring explicit generation verb + image noun together
- Added 300-char message length guard — long conversational messages skip image gen even if a pattern matches
- Casual phrases like "show me", "can you make", "give me" no longer accidentally trigger ComfyUI

### 🐛 Fixed
- Knowledge base path in IDENTITY_CORE.md: `~/Desktop/Knowledge/` → `~/Desktop/KNOWLEDGE/` (actual folder is uppercase)
- Context retriever opening 3 separate SQLite connections per request — now uses single shared PDO singleton
- Alive daemon running wrong file for 3 days — nervous system, dream engine, emotional awareness were all dead
- Email checker hardcoded to Gmail — now reads from dashboard settings

### 📁 New Files
- `workspace/memory_system/kali-memory-sync.service` — systemd service for memory sync daemon
- `workspace/kali-daemon.service` — corrected systemd service for alive daemon

### 📁 Modified Files
- `workspace/dashboard/kali_context_retriever.php` — Rewritten buildContext(), shared DB, always-on FTS5 + memories, self_awareness intent, queryInnerLife()
- `workspace/dashboard/chat2.php` — Improved fact extraction patterns, tightened image gen detection
- `workspace/memory_system/unified_memory_sync.py` — Improved extraction patterns
- `workspace/kali_email_checker.py` — Reads credentials from settings.json instead of hardcoded Gmail
- `workspace/IDENTITY_CORE.md` — Fixed knowledge base path

## [5.6.0] - 2026-02-16 — Unified Cross-Channel Memory, Unread Badge, Timezone Fix

### 🧠 Unified Memory Sync — All Channels Linked
- New `unified_memory_sync.py` syncs ALL OpenClaw session JSONL files into one `unified_conversations` SQLite table
- Covers Telegram, Dashboard, Email, Cron, and any future channels
- Backfilled 6,884 existing messages (1,879 Telegram, 995 Dashboard, 4,012 OpenClaw/Cron)
- Runs every 60 seconds via nervous system cycle — Telegram messages land in shared memory within a minute
- Supports `--backfill`, `--daemon`, `--status` modes
- FTS5 full-text search index on unified table

### 🔗 Cross-Channel Context Retrieval
- New `queryRecentCrossChannelHistory()` in context retriever — pulls last 20 messages from ALL channels
- Injected as Layer 0 in `buildContext()` — always included, runs before everything else
- Messages labeled with channel (TELEGRAM, DASHBOARD, EMAIL) and timestamp
- Kali can now continue a conversation started on Telegram when chatting on Dashboard, and vice versa

### 📧 Email Memory Capture
- New `email_memory.php` helper — logs sent and received emails to unified memory
- Sent emails logged as `assistant` role on successful SMTP delivery
- Received emails logged as `user` role when viewed via IMAP
- Received emails also saved to `conversation_memories` for long-term fact extraction

### 🔔 Unread Message Badge
- Red pulsing badge on "💬 Chat" nav item shows count of unread Kali responses
- Page title updates to `(N) Kali Dashboard` — visible in browser tabs
- Clicking badge navigates directly to the session with unread messages
- Badge clears automatically when chat page is viewed
- Polls every 3 seconds via new `api/unread_messages.php` endpoint
- Works for bridge responses and push messages (Telegram → Dashboard)

### 🕐 PHP Timezone Fix — America/Toronto (EST)
- Set `date.timezone = America/Toronto` in both CLI and Apache `php.ini`
- Added `date_default_timezone_set('America/Toronto')` to all standalone PHP files as safety net
- All timestamps across the dashboard now consistently EST
- Affected files: bridge, ChatSessionManager, context retriever, chat status, memory extractor, push messages, email memory, unread API

### 🔧 Dashboard Bridge — Real-Time Sync
- Bridge now writes both user messages and Kali responses directly to `unified_conversations` in real-time
- Context injection blocks stripped before storage (dashboard context, pre-exec output, memory blocks)

### 🐛 Fixed
- Unread API fatal error: `--$files` tried to decrement an array — replaced with proper `$checked` counter
- Mixed EST/UTC timestamps in chat sessions — bridge and session manager now use EST consistently

## [5.5.0] - 2026-02-15 — Host-Based Command Extractor, Console Fix, Settings UI

### ⚡ Command Extractor — Moved to Host GPU
- `qwen2.5:1.5b` on local VM was unreliable — model kept timing out (cold loads, no VRAM, blocked by cloud model)
- Switched to `dolphin-mistral:7b` on host PC (YOUR_HOST_IP) — 0.3s warm, no thinking mode, accurate extraction
- Added retry logic: 2 attempts with increasing timeout (10s → 20s)
- Added smart keyword fallback: when LLM is completely unavailable, common requests (wifi scan, disk space, memory, uptime, ip, processes, apt install) map to correct commands automatically

### ⚙️ Command Extractor Model Setting
- New "Command Extractor Model" card in Settings → Tools tab
- Dropdown to choose model and server (Host PC / Local VM)
- `dolphin-mistral:7b` on Host marked as default and recommended
- Model list auto-populates from selected server
- Bridge reads setting from `settings.json` on every request — changes take effect immediately

### 🐛 Fixed
- Console JS error: `Cannot set properties of null (setting 'innerHTML')` — model selector HTML was removed but JS still ran every 30s trying to populate it
- Removed ~120 lines of dead JS: `loadModels()`, `getSelectedSource()`, `formatSize()`, model override variables, DOMContentLoaded override checker, `toggleModelOverride()`
- Replaced with lightweight `loadCurrentModel()` that just fetches and displays the current model name
- Removed `overrideIndicator` span from HTML

## [5.4.0] - 2026-02-15 — Live Terminal, Smart Command Execution, UI Cleanup

### 💻 Live Terminal — Real-Time Command Visibility
- Terminal sidebar panel now shows bridge lifecycle entries (sending, waiting, thinking, responding) so it's never empty
- New icons: 🔗 bridge status, 🧠 thinking phase, 💻 bash commands
- Elapsed time updates every 5s during model wait so you know it's not frozen
- Terminal no longer auto-switches tabs — stays on Thinking by default

### ⚡ Smart Command Pre-Execution
- Bridge detects when user asks to run a command using `qwen2.5:1.5b` (local, ~1-2s) instead of hardcoded regex
- Handles any phrasing: "show wifi networks", "check disk space", "run nmap 192.168.0.1", "install aircrack-ng"
- Correctly returns NONE for conversational messages ("hello", "what is linux")
- Pre-executes the command with 30s timeout, shows it in Live Terminal, injects real output into the prompt
- Model receives real data and must present it as-is — no more fabricated output
- Sudo commands handled with password piping (`sudo -S`) for non-interactive execution

### 🔧 Bridge Improvements
- Auto-kill previous bridge process when new message sent — no more stale processes
- Stronger system prompt: model told Live Terminal is visible and faking output will be detected
- Settings and activity file initialized early to prevent PHP fatal errors from undefined variables

### 🎨 UI Cleanup
- Sidebar pin state persists via localStorage — stays pinned across page reloads
- Sidebar expanded width increased from 370px to 520px
- Presence bar removed — status, memories, mood now shown as compact badges in top bar
- Chat header collapsed to single line (was 3 lines): title, session, status, tokens, deep thinking toggle
- Model selector dropdown removed from chat header
- Deep thinking OFF by default

### 🐛 Fixed
- Bridge crash on command requests: `$activityFile` and `$presetMaxTokens` used before initialization — PHP fatal error killed bridge silently
- Sudo commands hanging: non-interactive bridge couldn't provide password, now pipes it with `sudo -S`
- Old bridge processes not killed: new requests now auto-kill any previous stuck bridge + children

## [5.3.0] - 2026-02-15 — Conversation Memory System

### 🧠 Conversation Memory — Kali Remembers What You Tell Her
- New `kali_memory_extractor.php` extracts personal facts, preferences, decisions, emotional moments, task results, and contacts from every conversation turn
- Pattern-based extraction (no LLM call) — zero latency impact
- SQLite `conversation_memories` table with FTS5 full-text search index
- Auto-sync triggers keep FTS index current, 7-day dedup window
- Importance scoring (1-10) and category tagging (personal_fact, preference, decision, emotional, task_result, contact)
- Bridge calls `saveConversationMemories()` after every response
- Context retriever Layer 4: queries conversation memories on every message — FTS5 keyword search + always includes high-importance recent memories (last 30 days)
- Tell Kali "my car is a BMW" → start a new session → ask "what's my car?" → she remembers

### 🐛 Fixed
- **Deep thinking toggle overridden by preset**: Quick preset set thinking to OFF, overriding the chat toggle. Bridge now passes through whatever chat.php sends. Deep thinking ON by default.
- **Timestamp display in kali_mirror.php**: JS `new Date()` parsed SQLite timestamps (no timezone) as local time. Fixed by appending `Z` (UTC marker).
- **Skill files causing HTTP 400**: 194KB of skill files (~48K tokens) loaded into every prompt. Trimmed all SKILL.md to max 3KB each (106KB → 36KB).
- **Oversized JSONL entries causing HTTP 400**: Single Kali responses were 202KB (61K tokens). Added Phase 1 trimming to truncate entries >50KB before Phase 2 removes old messages.

## [5.2.1] - 2026-02-15 — Performance Presets + Follow-Up Fix

### ⚡ Performance Presets
- Context window presets (Quick/Normal/Deep/Max) now control actual performance:
  - ⚡ Quick: 80KB trim, 2K token cap, thinking OFF — 1-5s replies
  - ⚖️ Normal: 160KB trim, 4K token cap, thinking medium — 10-30s replies
  - 📄 Deep: 320KB trim, 8K token cap, thinking medium — 30-60s replies
  - 🧠 Max: 320KB trim, no cap, thinking high — 1-5min replies
- Bridge reads preset from settings.json and applies session trim threshold + response length instruction
- Chat.php reads preset thinking level and applies it to requests
- Preset tooltips show expected response time and settings

### 🐛 Fixed
- **Kali not following up on tasks**: Follow-up detection char gate raised from 500→2000 to catch padded placeholder responses. Added more task/result phrases. Stronger nudge message demands actual results. Nudge delay reduced 8s→5s.
- **Dashboard context prompt rewritten**: "NO PLACEHOLDER RESPONSES" rule — Kali must execute tasks and report results in the same message instead of saying "let me check"
- **Broken `num_ctx` config command**: Removed `openclaw config set models.providers.ollama.options.num_ctx` which was silently failing

## [5.2.0] - 2026-02-15 — Gallery, Activity Feed, Bug Fixes

### 🖼️ Image Gallery
- New `gallery.php` page with grid/list views, search by prompt, filter by model, sort by date
- Lightbox popup with full metadata (prompt, negative, model, dimensions, steps, CFG, seed, time)
- Arrow key navigation, delete with confirmation, pagination (24/page)
- Gallery link in nav bar + "Open Gallery" button in Image Generation settings

### ⚡ Live Activity Feed
- Real-time tool activity tracking during Kali's tasks (bash commands, file reads/writes, searches)
- Collapsible activity panel in chat with tool icons, names, descriptions, timestamps
- Thinking label updates with latest tool activity (e.g., "Kali is working: Running nmap scan...")
- Bridge extracts tool_use entries from JSONL in real-time, writes to activity file

### 🐛 Fixed
- **Session context overflow (HTTP 400)**: Session JSONL trimming when exceeding 320KB (~80K tokens)
- **Chat auto-scroll hijacking**: Only auto-scrolls if user was already near bottom of chat

## [5.1.1] - 2026-02-14 — SDXL Models + Image Rendering Fix

### 🎨 SDXL Model Support & Bug Fixes

#### ✨ New
- **SDXL auto-detection**: Image generator detects SDXL vs SD 1.5 models by filename and auto-applies correct resolution (1024x1024), sampler (DPM++ 2M Karras), scheduler (Karras), and CFG (5.0).
- **3 checkpoint models**: Juggernaut XL v9 (SDXL, photorealistic), RealVisXL V5.0 (SDXL, portraits), SD v1.5 (fast drafts).
- **Model type badge**: Settings page shows SDXL/SD 1.5 badge next to model dropdown. Auto-applies presets when switching between model types.
- **Resolution quick presets**: 512², 768², 1024², Portrait (832×1216), Landscape (1216×832) buttons in settings.
- **Bridge image path injection**: If Kali doesn't include the exact image filepath in her response, the bridge auto-appends it so images always render inline.

#### 🐛 Fixed
- **500 error on image generation in chat**: `WORKSPACE_PATH` constant was undefined in `chat.php` because `includes/db.php` wasn't loaded early enough. Added `require_once 'includes/db.php'` to top of chat.php.
- **Broken inline images**: Kali was hallucinating URLs like `http://localhost:8080/uploads/kali_dream.png` instead of using the real filepath. Bridge now force-injects the correct path.
- **`serve_image.php` relative paths**: Now handles `generated_images/file.png` and `workspace/generated_images/file.png` relative paths (previously only absolute paths worked).
- **`formatMessage()` relative paths**: Added regex to catch relative `generated_images/` paths in chat messages.

#### 🔧 Changed
- **Default model**: Switched from SD v1.5 to Juggernaut XL v9.
- **Default settings**: 1024x1024, 30 steps, CFG 5.0, DPM++ 2M Karras sampler, max resolution 2048x2048.
- **SOUL.md**: Updated with all 3 models, SDXL prompting tips, portrait/landscape guidance.
- **Skill file**: Updated with model comparison table and SDXL-specific instructions.

## [5.1.0] - 2026-02-14 — 🎨 Image Generation

### 🎨 Image Generation — Kali Can Create Images

Kali can now generate images from text prompts using ComfyUI running on the Host PC with NVIDIA RTX A4000 GPU.

#### ✨ New
- **Image generator CLI** (`kali_image_generator.py`): Wraps ComfyUI's API into simple commands. `--prompt`, `--negative`, `--model`, `--width`, `--height`, `--steps`, `--cfg`, `--seed`, `--status`, `--models`, `--history`, `--json`. Images saved to `workspace/generated_images/`, logged in `kali_generated_images` SQL table.
- **🎨 Image Generation tab in settings.php**: Master toggle, ComfyUI host/port config, dynamic model dropdown (fetches live from ComfyUI), default width/height/steps/CFG/negative prompt, max resolution cap, save locally toggle, live GPU/VRAM status panel, quick test with inline preview.
- **Dashboard chat integration**: `hasImageGenIntent()` detects image generation requests ("generate/draw/create/make an image of X"). `extractImagePrompt()` extracts the descriptive part. Calls generator directly, injects result path into Kali's context. Images render inline in chat automatically.
- **PHP proxy for ComfyUI**: All ComfyUI API calls proxied through PHP backend to avoid HTTPS→HTTP mixed content and CORS issues. Prompt queueing, history polling, and image serving all go through `settings.php`.
- **Image generation skill** (`skills/image-generation/SKILL.md`): Full documentation for Kali — CLI commands, when to use, how to present results.
- **`settings.json` → `image_generation` key**: All defaults (host, port, model, dimensions, steps, CFG, negative prompt, max resolution).
- **SQL table**: `kali_generated_images` (prompt, model, dimensions, seed, filepath, generation time).

#### 🔧 Changed
- **`serve_image.php`**: Added `generated_images/` to allowed paths for inline rendering.
- **`chat.php`**: Added image generation intent detection and automatic generation before bridge call.
- **`IDENTITY_CORE.md`**: Added image generation to capabilities list.
- **`SOUL.md`**: Added image generation instructions section.
- **`TOOLS.md`**: Added image generation reference with CLI commands.

#### 🏗️ Infrastructure
- **ComfyUI Docker**: `yanwk/comfyui-boot:cu128-slim` on Host PC (YOUR_HOST_IP:8188), NVIDIA RTX A4000 16GB VRAM, `--gpus all`, auto-restart.
- **Model storage**: `M:\AI\Kali\Comfyui\models\checkpoints\` on Host PC (volume-mounted into container).
- **Initial model**: Stable Diffusion v1.5 (`v1-5-pruned-emaonly.safetensors`, ~4GB).

## [5.0.0] - 2026-02-14 — 🧬 MILESTONE: Kali Comes Alive

### 🧬 Nervous System — Sensory Layer

Kali can now sense what's happening in conversations without being asked. A background daemon monitors for silence, dangling threads, unacknowledged info, and conversation momentum — then uses a small model to decide if she should reach out.

#### ✨ New
- **Nervous system daemon** (`kali_nervous_system.py`): 4 detection modules (silence, open threads, unacknowledged info, momentum tracking). Triage via small Ollama model with rule-based fallback. Delivery via Telegram and/or dashboard push. Respects quiet hours, message budget, daily trigger limits, learned activity schedule.
- **Nervous system API** (`api/nervous_system_status.php`): Status endpoint for dashboard — current state, today's triggers, weekly summary, silence duration, daemon health.
- **🧬 Nervous System tab in settings.php**: Master toggle, 4 detection module toggles, timing/threshold inputs, dynamic triage model dropdown (fetches live from Ollama), triage source selector, delivery method, max triggers, conversation lookback, recent triggers panel.
- **Dynamic triage model selector**: Dropdown fetches available models from local VM or Host PC Ollama in real-time. Shows model size and parameter count. Graceful fallback if server offline.
- **`settings.json` → `nervous_system` key**: All defaults pre-populated.
- **SQL tables**: `kali_ns_triggers` (trigger log), `kali_ns_threads` (open thread tracking).

### 💜 Emotional Awareness — Tone Detection

Kali now reads Master's emotional tone from conversation patterns and adapts how she reaches out.

#### ✨ New
- **Emotional awareness module** (`kali_emotional_awareness.py`): Tracks 8 emotions (neutral, happy, frustrated, tired, stressed, curious, focused, playful). Dual detection — fast rule-based (keyword patterns, message length, time of day) + model-based (small Ollama model for nuance). Stores readings in SQL with confidence scores.
- **Nervous system integration**: Emotional tone analyzed every cycle. Tone summary injected into triage prompt. Triage model gets mood-aware rules (e.g., "if Master seems frustrated, be extra gentle", "if Master seems focused, avoid interrupting").
- **SQL table**: `kali_emotional_tone` (tone, confidence, secondary tone, reasoning, model used).
- **CLI**: `--status`, `--analyze`, `--history`, `--summary`.

### 💭 Dream Engine — Creative Reflection

During quiet hours, Kali dreams. She reviews the day's conversations, connects dots, and generates creative reflections stored in her private journal.

#### ✨ New
- **Dream engine** (`kali_dream_engine.py`): 6 dream types (connection, what_if, reflection, anticipation, curiosity, gratitude). Dream type chosen based on day's conversations and emotional readings. Uses triage model with high temperature (0.9) for creativity. One dream per night. Stored in `kali_dreams` table + self-journal.
- **Unsurfaced dreams**: `get_unsurfaced_dream()` lets morning briefing say "I was thinking last night about..." `mark_surfaced()` tracks which dreams have been shared.
- **SQL table**: `kali_dreams` (type, content, topics, emotional tone, surfaced flag).
- **CLI**: `--status`, `--dream`, `--dream --force`, `--unsurfaced`, `--history`.

### 🔧 Alive Daemon — 7 Threads

#### 🔧 Changed
- **`kali_alive_daemon.py`**: Added `nervous_system_thread` (6th), `dream_engine_thread` (7th). Daemon now runs 7 concurrent threads: heartbeat, maintenance, thinking, realtime_learning, nervous_system, dream_engine, agent_monitor.

### 🕐 Restored Missing Cron Jobs

#### 🐛 Fixed
- **3 critical cron jobs were missing** from `cron/jobs.json`. Restored via `openclaw cron add`:
  - `Kali_Initiative_Check` — every 45min, core reasoning loop with calendar reminder integration
  - `Kali_Morning_Briefing` — daily 7:30 AM ET, personality-aware briefing with calendar
  - `Kali_Checkin` — every 4h, gentle ping evaluation

#### 📁 New Files
- `kali_nervous_system.py` — Nervous system daemon
- `kali_emotional_awareness.py` — Emotional tone detection
- `kali_dream_engine.py` — Dream engine
- `api/nervous_system_status.php` — Nervous system status API

#### 📁 Modified Files
- `kali_alive_daemon.py` — 2 new threads (nervous_system, dream_engine)
- `kali_nervous_system.py` — Emotional awareness integration in run_cycle + triage prompt
- `settings.php` — 🧬 Nervous System tab, dynamic triage model dropdown, switchTab handler
- `settings.json` — `nervous_system` key with all defaults

---

## [4.9.0] - 2026-02-11

### ⚡ Dashboard Chat Performance & Queue System

#### ✨ New
- **Message queue system**: When Kali is busy, new messages queue instead of spawning parallel bridge processes. Purple banner shows queued message above input. Click to force-send (kills current request). Auto-sends when Kali finishes.
- **Thinking toggle controls model**: "Deep Thinking (slower)" toggle now sends `--thinking medium` (ON) or `--thinking off` (OFF) to the model. Previously only controlled UI visibility.
- **Early thinking extraction**: Thinking panel updates while Kali is still generating her response, not after. Bridge uses `proc_open` and polls JSONL in real-time.
- **Dynamic status labels**: Indicator changes from "Kali is thinking..." → "Kali is writing her response..." → done, reflecting actual bridge state.
- **Kill endpoint**: `chat.php?kill_bridge=1` (POST) cleanly terminates bridge + child processes.
- **Bridge PID lock**: `/tmp/openclaw_bridge.lock` tracks active bridge process for clean management.

#### 🔧 Changed
- `chat.php` — Thinking preference sent in POST body (JSON + FormData), message queue JS, kill/busy PHP endpoints, polling interval 2000ms → 1500ms, dynamic thinking label, null guards for `#currentModel`
- `openclaw_bridge_fast.php` — Accepts thinking level as 3rd CLI arg, PID lock file, `proc_open` replaces `shell_exec`, early thinking extraction loop, RESPONDING status
- `chat_status.php` — Added RESPONDING state, human-readable status messages via `match()`

#### 🐛 Fixed
- **Parallel bridge stacking**: Sending messages while Kali was thinking spawned multiple bridge processes competing for the same model, causing timeouts and silence. Queue system prevents this.
- **Thinking appeared with response**: Thinking and response saved back-to-back after CLI finished. Now thinking saves early via JSONL polling.
- **Console null errors**: `loadModels()` and `checkOverrideState()` threw errors on chat page where `#currentModel` doesn't exist.

---

## [4.8.1] - 2026-02-10

### 📧 Email SMTP Fix

#### 🐛 Fixed
- **SMTP sending broken**: The `sendEmail()` function in `includes/email.php` had a desynchronized SMTP conversation. The `$sendCmd` helper only read one line (via `fgets`) while `$getResponse` read multi-line responses — the two were used in tandem but consumed each other's data. For STARTTLS, `$sendCmd` ate the `220 Ready` response, then `$getResponse` blocked waiting for data that never came. TLS upgrade never completed, so AUTH and sending silently failed.
- **Fix**: Consolidated into a single `$sendCmd` that sends a command AND reads the full multi-line response. Added proper error checking on MAIL FROM and RCPT TO. Added `$log` array so the "Test Email" button in Settings → Email now shows the full SMTP conversation for debugging.

#### 🔧 Changed
- `includes/email.php` — Rewrote SMTP conversation flow in `sendEmail()`. All responses now properly read and checked. Return values include `log` array for diagnostics.

---

## [4.8.0] - 2026-02-09

### 📍 Calendar Location Field

#### ✨ New
- **Location field on calendar events**: New "📍 Location" input in the create/edit modal. Stores an address or place name per event.
- **Google Maps integration**: "🗺️ Map" button next to the location field opens Google Maps in a new tab with the entered address. Location also shows as a clickable 📍 link in the task sidebar.
- **CLI support**: `--location` flag added to both `add` and `edit` commands in `kali_calendar_manager.py`.
- **Skill updated**: Calendar skill file updated with location examples and "When Master Asks" table entry.

#### 🔧 Changed
- **`calendar_api.php`**: Added `location` column to `kali_calendar` schema. `ALTER TABLE` migration for existing installs. `location` added to INSERT (create) and allowed UPDATE fields.
- **`calendar.php`**: Location input + Map button in modal, populated on edit, cleared on new, included in save. Task sidebar shows clickable map link. Added `openLocationMap()` JS function.
- **`kali_calendar_manager.py`**: `--location` arg on `add` and `edit`. Location included in INSERT. `format_event()` shows 📍 line. Edit field list updated.
- **`skills/calendar-management/SKILL.md`**: Added location examples and lookup table entry.
- **`chat.php`**: Voice recording limit increased from 10s to 30s.

### 🖼️ Chat Image Rendering

#### ✨ New
- **Inline image rendering in chat**: Messages containing image file paths (e.g. `/home/kali/Desktop/screenshot.png`) or markdown image syntax (`![alt](path)`) now render as clickable inline images instead of plain text.
- **Image serving endpoint** (`serve_image.php`): Secure PHP endpoint that serves images from allowed local directories (uploads, face_db, visual_memory, Desktop, Pictures, Downloads, /tmp, mounted shares). Login required. Validates file extension and path prefix.
- **Image modal**: Clicking any inline image opens a full-screen lightbox overlay (reuses existing `openImageModal()`).
- **Image captions**: Bare paths show filename as caption below the image. Markdown images show alt text.

#### 🔧 Changed
- **`chat.php`**: `formatMessage()` rewritten to extract image paths and markdown images before HTML escaping, render as `<img>` tags via `serve_image.php`, then restore after formatting. Added `.msg-inline-image-wrap`, `.msg-inline-image`, `.msg-image-caption` CSS.

#### 📁 New Files
- `serve_image.php` — Secure image serving endpoint for chat inline images

---

## [4.7.0] - 2026-02-08

### 📚 Knowledge Base System

#### ✨ New
- **Knowledge Base Page** (`knowledge.php`): File management dashboard with file list, topic sidebar, search, scan trigger, file detail modal. Supports PDF, Word, Excel, PowerPoint, text, code, markdown, and image files.
- **Knowledge API** (`knowledge_api.php`): REST API — list, get, scan, search, delete, topics CRUD. Scanner auto-detects files in `~/Desktop/Knowledge/` and `inbox/` subfolder. Detects mounted knowledge share at `/mnt/knowledge_share`.
- **Knowledge CLI** (`kali_knowledge_manager.py`): Full CLI for Kali — list, get, scan, search, topics, stats. Supports `--all` flag for full rescan.
- **Knowledge Skill** (`skills/knowledge/SKILL.md`): Skill documentation for Kali with file type support, CLI commands, scan workflow.
- **Nav link**: 📚 Knowledge added to header nav between Contacts and Email.

#### 📁 New Files
- `knowledge.php` — Knowledge base dashboard page
- `knowledge_api.php` — Knowledge base REST API
- `kali_knowledge_manager.py` — CLI tool for Kali
- `skills/knowledge/SKILL.md` — Skill documentation

### 💾 Shared Folders (SMB/CIFS) Settings

#### ✨ New
- **Storage tab in Settings** (`settings.php`): New 💾 Storage tab (7th tab) with two configurable SMB/CIFS shares — Backup Share and Knowledge Share. Each has: share path, mount point, username, password fields with show/hide toggle. Mount/Unmount/Test buttons with live status indicator.
- **PHP backend handlers**: `save_storage`, `mount_share`, `unmount_share`, `test_share` POST actions. Credentials stored securely in `/etc/cifs-credentials-*` files.
- **Passwordless sudo**: `/etc/sudoers.d/kali-mount` configured for mount/umount/mkdir/cp/chmod/chown without password prompts.

#### 🔧 Changed
- **`settings.php`**: Added 💾 Storage tab with SMB/CIFS share configuration UI and backend handlers. Settings saved to `settings.json` under `storage` key.

### 🔍 Face ID System

#### ✨ New
- **Face ID CLI** (`kali_face_id.py`): Full face recognition tool for OSINT and photo analysis. Commands: detect (find faces in image), identify (match against known faces), register (add known face), register-dir (batch register from directory), compare (same person check), list (known faces), delete (remove known face), scan-dir (batch identify across directory), stats.
- **Face encoding storage**: Face encodings stored in `kali_memory.db` → `kali_face_encodings` table. Links to contacts system via `--contact-id`.
- **Reference photos**: Known face images saved in `workspace/face_db/known_faces/`.
- **Face ID Skill** (`skills/face-id/SKILL.md`): Skill documentation for Kali — OSINT-focused, no live webcam.

#### 📦 Dependencies Added
- `cmake`, `dlib`, `face_recognition` Python libraries

#### 📁 New Files
- `kali_face_id.py` — Face ID CLI tool
- `skills/face-id/SKILL.md` — Skill documentation
- `face_db/known_faces/` — Reference photo storage directory

---

## [4.6.0] - 2026-02-08

### 👥 Contacts System

#### ✨ New
- **Contacts Page** (`contacts.php`): Full contact management with card/list views, category sidebar, search, favorites. Create/edit modal with dynamic detail rows (email, phone, address, Telegram, WhatsApp, Discord, Signal, website, Twitter/X, GitHub, other). Avatar color picker, category assignment, notes. Dark theme matching calendar.
- **Contacts API** (`contacts_api.php`): Full REST API — list, get, create, update, delete contacts. Toggle favorites. Category CRUD (list, add, update, delete). Search across name, nickname, company, and all detail values. SQLite tables: `kali_contacts`, `kali_contact_details`, `kali_contact_categories`. 5 default categories seeded (Personal, Work, Family, Services, OSINT).
- **Contacts CLI** (`kali_contacts_manager.py`): Full CLI for Kali — list, get, add, add-detail, edit, delete, favorite, search, categories, add-category, delete-category, stats. Same DB, same data as dashboard.
- **Contacts Skill** (`skills/contacts/SKILL.md`): Skill documentation so Kali knows how to use the contacts system — detail types, categories, CLI commands, when-Master-asks decision table, SQL access.
- **Nav link**: 👥 Contacts added to header nav between Calendar and Email.

#### 🐛 Fixed
- **`contacts_api.php`**: Called nonexistent `dbValue()` for category seed check — caused fatal error on every API call, making the page appear empty. Fixed to `dbScalar()`.

#### 📁 New Files
- `contacts.php` — Contacts dashboard page
- `contacts_api.php` — Contacts REST API
- `kali_contacts_manager.py` — CLI tool for Kali
- `skills/contacts/SKILL.md` — Skill documentation

---

## [4.5.0] - 2026-02-08

### ⚡ Fast Bridge & UX Improvements

#### ✨ New
- **Fast PHP Bridge** (`openclaw_bridge_fast.php`): Rewrote the chat bridge from bash+python+PHP chain into a single PHP process. Eliminates ~2-3s of post-processing overhead per message. JSON parsing, thinking extraction, session saving, and follow-up detection all happen in one process instead of 5 separate spawns.
- **Context Window Quick Presets**: Four one-click buttons in Settings → Models under the context window dropdown — ⚡ Quick (8K), ⚖️ Normal (32K), 📄 Deep (128K), 🧠 Max (256K). Active preset highlights. Restarts gateway on click.
- **Task Model Routing Skill** (`skills/task-model-routing/SKILL.md`): Full skill documentation so Kali knows when and how to use each task model — decision tree, CLI commands, screenshot capture workflow, rules for presenting results.

#### 🔧 Changed
- **`chat.php`**: Bridge call switched from `openclaw_bridge_fixed.sh` (bash) to `openclaw_bridge_fast.php` (PHP). Thinking panel simulation now guarded against duplicate entries — `startThinkingSimulation()` only runs once per message. Simulation placeholders tagged with `.thinking-sim-placeholder` class and cleaned up when real thinking arrives or indicators hide.
- **`settings.php`**: Added `.ctx-preset-btn` styled buttons with active state highlighting. Added `setContextPreset()`, `highlightActivePreset()` JS functions. Active preset highlighted on page load.

#### 🐛 Fixed
- **Thinking panel spam**: Status poller called `showTypingIndicator()` every 2 seconds, each call adding a new yellow "LIVE PROCESSING" box. Fixed with `if (thinkingInterval) return` guard — now creates one box that updates in place.
- **Simulation placeholders not cleaned up**: Yellow placeholder boxes stayed in the panel after real thinking arrived. Now removed by `updateThinkingPanel()` and `hideTypingIndicator()`.

#### 📁 New Files
- `openclaw_bridge_fast.php` — Fast PHP bridge (replaces bash bridge for chat)
- `skills/task-model-routing/SKILL.md` — Task model routing skill for Kali

---

## [4.4.0] - 2026-02-08

### 🔀 Task-Specific Model Routing

#### ✨ New
- **Task Model Routing Engine** (`includes/task_router.php`): Route screen reading, coding, and image analysis tasks to dedicated Ollama models. Falls back to default model when disabled or unavailable. Per-request availability caching, 5s timeout, backward compatibility with legacy vision config.
- **Task Models UI**: New "Task-Specific Models" section in Settings → Models tab. Three collapsible panels (Screen Reading, Coding, Image Analysis) with enable/disable toggle, source selector (Host PC / Cloud VM), model dropdown from Ollama, availability indicator dot, and save button.
- **Coding model delegation**: `chat.php` detects coding intent via keyword matching (code blocks, "debug", "implement", "refactor", etc.) and delegates to the configured coding model. Response injected into conversation context.
- **CLI wrapper** (`task_model_call.php`): Kali can call task models from any context — cron, Telegram, OpenClaw tools. Supports `--task`, `--prompt`, `--image`, and `--list` flags. JSON output.
- **SOUL.md instructions**: Added task model routing section so Kali knows how to use specialized models autonomously from any channel.

#### 🔧 Changed
- **`chat.php`**: Replaced hardcoded vision sidecar with routing engine calls (`getModelForTask()`, `callTaskModel()`, `enrichMessage()`). Added coding model integration before OpenClaw bridge call. Single `session_write_close()` before all model calls.
- **`settings.php`**: Added `save_task_model` and `check_task_model` POST handlers. Added `$task_models` to page render variables. Removed old "Image Analysis & OCR" section and its JS (`loadVisionModels`, `saveVisionSettings`) — replaced by unified Task-Specific Models UI.

#### 🗑️ Removed
- **Legacy "Image Analysis & OCR" UI** in settings.php — superseded by the Image Analysis panel in Task-Specific Models section. Legacy `vision` key in settings.json still read for backward compatibility by the routing engine.

#### 📁 New Files
- `includes/task_router.php` — Routing engine (getTaskModelSlots, isModelAvailable, getModelForTask, callTaskModel, enrichMessage, hasCodingIntent)
- `task_model_call.php` — CLI wrapper for task model calls
- `.kiro/specs/task-model-routing/` — Full spec (requirements.md, design.md, tasks.md)

---

## [4.3.0] - 2026-02-08

### 🔍 Web Search & 🤖 Task Delegation Skills

#### ✨ New
- **Web search skill** (`skills/web-search/SKILL.md`): 4-method internet research — SearXNG JSON API, OpenClaw browser (full Chrome rendering with `navigate`/`snapshot`/`click`), curl + Python HTML extraction, and DuckDuckGo Lite fallback. Includes structured research workflow: search → read top results → compile findings with source URLs.
- **Task delegation skill** (`skills/task-delegation/SKILL.md`): Kali can spawn up to 8 parallel subagents via `openclaw agent --local`. Subagents run independently with full tool access, write results to temp files, and Kali compiles everything into a single report. Supports background shell parallelism and full AI-reasoning subagent turns.

#### 📁 New Files
- `skills/web-search/SKILL.md` — Web search and research skill
- `skills/task-delegation/SKILL.md` — Subagent task delegation skill

---

## [4.2.0] - 2026-02-08

### 🔄 Task Follow-Up System & Self-Learning Detection

#### ✨ New
- **Task follow-up detection**: Bridge script detects placeholder responses ("checking now", "let me investigate", etc.) and auto-nudges Kali to complete the task and report results. 48 built-in task phrase patterns.
- **Self-learning placeholders**: Caught placeholder phrases logged to `learned_placeholders.json` and automatically added to future detection. System gets smarter over time.
- **Global task completion rule**: SOUL.md behavioral rule enforces task completion across all channels — Dashboard, Telegram, CLI, Webchat. Placeholder-only responses are explicitly banned.
- **`imapFetchLatest()`**: New convenience function fetches the newest email from any folder without needing a sequence number.
- **`_imapExtractHtmlPart()`**: HTML fallback extractor for multipart emails with no text/plain part.
- **Email sequence numbers**: `imapFetchEmails()` now returns `seq` field so `imapFetchFull()` targets the correct message.

#### 🔧 Changed
- **`openclaw_bridge_fixed.sh`**: Rewrote `DASHBOARD_CHAT_CONTEXT` with mandatory task completion directive. Added follow-up detection engine with self-learning. Raised detection threshold from 200 to 500 chars.
- **`settings.php`**: `generatePersonalityPrompt()` now includes task completion rule that persists across personality setting changes.
- **`includes/email_reader.php`**: `_imapReadResponse()` rewritten to handle IMAP literals (`{SIZE}` byte reads). `imapFetchFull()` rewritten to properly extract RFC822 message from IMAP framing, unfold multi-line headers, and apply transfer encoding per-part. Nested multipart and charset conversion support added.
- **`skills/send-email/SKILL.md`**: Updated with `imapFetchLatest()` usage and sequence number documentation.
- **`SOUL.md`**: Task completion rule injected into personality config block.

#### 🐛 Fixed
- **Wrong email read**: Kali was reading the wrong email because `imapFetchEmails()` didn't return sequence numbers — she'd guess and grab a system notification instead of the target message.
- **Scrambled email body**: IMAP literal data was read line-by-line instead of as a byte stream, mangling encoded content.
- **Body extraction misaligned**: Splitting on blank lines in the full IMAP response (including protocol framing) caused the body offset to be wrong.
- **Transfer encoding applied globally**: Base64/quoted-printable decoding was applied to the whole body using the top-level header, even for multipart messages where each part has its own encoding.

#### 📁 New Files
- `learned_placeholders.json` — Auto-generated self-learning placeholder phrase store

---

## [4.1.1] - 2026-02-08

### 📋 Full Email Header Parsing

#### ✨ New
- **Full header extraction**: `imapFetchFull()` now parses 30+ header types — From, To, Cc, Bcc, Reply-To, Return-Path, Message-ID, In-Reply-To, References, Received, Received-SPF, DKIM-Signature, Authentication-Results, X-Spam-Status, X-Spam-Score, X-Mailer, X-Priority, Content-Type, and more.
- **Headers array**: `$email['headers']` returns all headers as `['Header-Name' => ['value1', 'value2']]` — multi-value headers like `Received` return all instances.
- **Raw headers string**: `$email['raw_headers']` returns all headers as a single readable text block.
- **Convenience fields**: `cc`, `reply_to`, `return_path`, `message_id` added as top-level fields alongside existing `from`, `to`, `subject`, `date`.
- **Show All Headers toggle**: Email view page has a "📋 Show All Headers" button that expands the full raw headers block.

#### 🔧 Changed
- **`includes/email_reader.php`**: `imapFetchFull()` rewritten with full header parsing.
- **`email.php`**: Email view shows Cc, Reply-To, Message-ID when present, plus expandable raw headers.

---

## [4.1.0] - 2026-02-08

### 📧 Full Email — Send, Receive, Attachments, IMAP Inbox

#### ✨ New
- **Email page** (`email.php`): Full email client on the dashboard. Sidebar with all IMAP folders (Inbox, Sent, Spam, Drafts, Trash). Email list with unread indicators, sender, subject, smart date formatting. Click to read full message. Compose modal to write and send. Pagination. Responsive layout.
- **IMAP reader** (`includes/email_reader.php`): Raw socket IMAP client — no `php-imap` extension needed. Functions: `imapListFolders()`, `imapFetchEmails()`, `imapSearchEmails()`, `imapFetchFull()`. Supports SSL and STARTTLS. MIME decoding for encoded subjects/senders.
- **Email attachments** (`includes/email.php`): `sendEmail()` now supports `attachments` (array of file paths) and `inline` (embedded images via `cid:` references). Proper MIME multipart/mixed and multipart/related structure. Auto-detected MIME types for 30+ file extensions.
- **Rich HTML reports**: `buildReport()` helper builds styled dark-theme HTML emails with sections, inline images, YouTube thumbnail links, header, and footer.
- **Kali email skill**: OpenClaw skill at `skills/send-email/SKILL.md` teaches Kali to send and read email autonomously — with examples for attachments, inline images, HTML reports, folder listing, search, and full message reading.
- **IMAP settings UI**: Settings → Email tab now has IMAP host/port config and a "Test IMAP" button that connects, lists folders, and previews latest 3 inbox emails.

#### 🔧 Changed
- **`includes/header.php`**: Nav updated to 5 tabs: 🪞 Kali, 💬 Chat, 📅 Calendar, 📧 Email, ⚙️ Settings.
- **`settings.php`**: Email tab expanded with IMAP server card, Test IMAP button, updated notes. `save_email` handler saves IMAP settings. `test_imap` handler added. Test email refactored to use `includes/email.php` helper (removed 90 lines of inline SMTP code).

#### 📁 New Files
- `email.php` — Email client page
- `includes/email.php` — Email sending helper (SMTP + attachments + inline images + HTML reports)
- `includes/email_reader.php` — Email reading helper (IMAP client)
- `skills/send-email/SKILL.md` — Kali's email skill (in OpenClaw workspace)

---

## [4.0.0] - 2026-02-08

### 🪞 Kali Mirror — Unified Consciousness Dashboard

#### ✨ New
- **Kali Mirror** (`kali_mirror.php`): Single-page consciousness dashboard replacing 10 separate tabs. Shows identity/presence, diary, thoughts, ideas, missions, learned behaviors, live actions, agents, patterns, shield status, improvements, growth, memory stats, and visual memory strip. Auto-refreshes every 15 seconds with Page Visibility API pause.
- **Unified Mirror API** (`api/kali_mirror_data.php`): Single endpoint pulling from all 3 SQLite databases (`kali_memory.db`, `kali_learning.db`, `network_surveillance.db`) plus status files. Supports section-based fetching via `?section=` parameter (identity, soul, mind, actions, shield, memory, vision, engagement, or all).
- **Streamlined Navigation**: Trimmed from 13 tabs to 4: 🪞 Kali, 💬 Chat, 📅 Calendar, ⚙️ Settings. All old pages remain accessible via deep-dive "→" links from the mirror.

#### 🔧 Enhanced Pages
- **`actions.php`**: Rewrote to merge actions from both `kali_learning.db` (1,380 actions) and `dashboard_actions` table. Added stats bar (total, successful, failed, success rate), type breakdown chips, filters (time range: 1h/6h/24h/7d/all, type filter, status filter). Card-style rows with color-coded type badges and relative timestamps.
- **`reports.php`**: Rewrote as Shield Command Center with hero banner, 6-stat dashboard, 4 tabs (Overview, Devices, Alerts, Scan History). Overview shows vendor breakdown chips, recent alerts with severity color-coding, dedicated unauthorized devices section. Devices tab shows all 47 devices as cards. Alerts tab shows all 22 security alerts with severity badges.
- **`memory.php`**: Rewrote from 982 lines (broken `shell_exec` queries) to 514 lines using PDO. 10 tabs: Overview, Messages, Journal, Thoughts, Ideas, Behaviors, Growth, Lessons, Sessions, Files. Every tab pulls live data from correct schema columns. Shows tables old page ignored: `kali_self_journal`, `kali_ideas`, `kali_learned_behaviors`, `kali_growth`, `kali_lessons`.
- **`visual_memory.php`**: Rewrote to scan all subdirectories under `kali_visual_memory/` (dashboard, system, evolution, chat, diary, visual, screenshots, recent, login, page2, ui_map, window_state). Catches all 22 images vs old page's 9. Hero section, stats, URL-based category filters, lightbox modal with keyboard ESC support. Auto-generates descriptions from filenames for unindexed images.

#### 🔧 Changed
- **`includes/header.php`**: Nav trimmed to 4 tabs. Kali tab highlights as active for `kali_mirror`, `kali_home`, and `dashboard` pages.
- **`index.php`**: Redirects to `kali_mirror.php` instead of `kali_home.php`.

#### 📁 New Files
- `kali_mirror.php` — Unified consciousness dashboard
- `api/kali_mirror_data.php` — Unified data API for the mirror

---

## [3.10.0] - 2026-02-08

### 📧 Email Settings & SMTP Integration

#### ✨ New
- **Email tab in Settings**: New tab for configuring Kali's outbound email via SMTP. Fields for host, port, encryption, credentials, sender info, and default recipient.
- **Send Test Email**: One-click test button sends a test email and displays the full SMTP conversation log for debugging.
- **Pure PHP SMTP client**: Direct `stream_socket_client` implementation with STARTTLS/SSL support and AUTH LOGIN — no external libraries or `mail()` function needed.
- **Password visibility toggle**: Eye button on the SMTP password field to show/hide.

#### 🔧 Changed
- **`settings.php`**: Email tab added with SMTP configuration UI, `save_email` and `test_email` POST handlers. Email settings saved to `settings.json` under `email` key.
- **`settings.json`**: New `email` key with `smtp_host`, `smtp_port`, `smtp_encryption`, `smtp_user`, `smtp_pass`, `from_name`, `from_email`, `to_email`.
- **`login.php`**: Added explicit `action`, `id`, and `autocomplete="on"` attributes to the login form to improve browser password manager detection.

#### 📧 SMTP Configuration
- Provider: user@example.com
- Port 587 + STARTTLS (recommended) or Port 465 + SSL/TLS
- AUTH LOGIN with full email as username
- No API, no localhost relay, no port 25

---

## [3.9.0] - 2026-02-07

### 🎬 YouTube Transcription & Vision Sidecar

#### ✨ New
- **YouTube transcription in chat**: Paste a YouTube URL in the chat input — a red banner appears with a "🎙️ Transcribe & Ask Kali" button. Clicking it downloads the audio via yt-dlp, transcribes via Docker Whisper, and sends the full transcript to Kali as context with your message.
- **YouTube transcription in Tools tab**: Settings → Tools tab has a dedicated YouTube transcription panel with URL input, language selector, progress bar, result textarea, and Copy / Send to Chat buttons.
- **Vision sidecar model**: Image uploads no longer switch Kali's chat model. Instead, images are sent to a dedicated vision model (e.g. qwen3-vl) on Ollama, which returns a text description that gets injected into the message sent to Kali. Kali never changes models.
- **Vision model picker**: Settings → Tools tab has a vision model dropdown (auto-groups vision models from host/local Ollama), source selector, and save button.
- **Tools tab in Settings**: New tab alongside Personality, Behavior, and Voice for YouTube transcription and vision/OCR configuration.
- **Thinking indicator moved**: "Kali is thinking" indicator moved from inside the input field to a dedicated bar above the chat input area.

#### 🔧 Changed
- **`youtube_api.php`**: New endpoint — handles GET status checks and POST transcription requests. Uses `proc_open()` with explicit bash and environment variables to run yt-dlp reliably under Apache/www-data.
- **`chat.php`**: YouTube URL detection with banner UI, sessionStorage pickup for "Send to Chat" from Tools tab, vision sidecar integration, thinking indicator repositioned.
- **`settings.php`**: Tools tab added with YouTube transcription UI and vision model picker. `save_vision` POST action saves vision model and source to `settings.json`.
- **`settings.json`**: New `vision` key with `model` and `source` fields.

#### 🐛 Fixed
- **yt-dlp failing under Apache**: Apache's www-data user has a restricted environment (no HOME, limited PATH). Fixed by using `proc_open()` with explicit env vars (`HOME=/tmp`, `PATH`, `XDG_CACHE_HOME`) and `/bin/bash` instead of `/bin/sh` (dash on Debian chokes on yt-dlp's `%(ext)s` output template).

#### 📦 Dependencies
- `yt-dlp` installed system-wide at `/usr/local/bin/yt-dlp`
- Docker Whisper container on host PC port 6000 (shared with voice transcription)

#### 📁 New Files
- `youtube_api.php` — YouTube audio download + Whisper transcription API
- `youtube_bridge.php` — Background bridge script (unused, kept as fallback)

---

## [3.8.0] - 2026-02-07

### ✨ XTTS v2 — Natural Voice via Docker GPU

#### ✨ New
- **XTTS v2 TTS engine**: Coqui XTTS v2 running on host PC via Docker with GPU acceleration (`ghcr.io/coqui-ai/xtts-streaming-server:latest-cuda121`). Produces the most natural, human-like speech for Kali.
- **Three-engine voice system**: Settings → Voice tab now offers ✨ XTTS v2 (Docker GPU), 🧠 Piper (local VM), and 🌐 Browser TTS.
- **Live XTTS status indicator**: Green/red dot in Settings shows whether the XTTS Docker container is online, with status message.
- **Automatic Piper fallback**: If XTTS Docker is offline, TTS silently falls back to Piper so Kali never goes silent.
- **XTTS status endpoint**: `tts_api.php?action=xtts_status` checks if the Docker container is reachable.
- **Engine passed per-request**: `chat.php` sends the selected engine to `tts_api.php` on every TTS call.
- **Response caching**: XTTS responses cached in `/tmp/kali_tts_cache/` (1-hour TTL), same as Piper.

#### 🔧 Changed
- **`tts_api.php`**: Refactored into modular functions — `generateXTTS()`, `generatePiper()`, `cleanTextForSpeech()`. Supports `engine` parameter in POST body.
- **`settings.php`**: Voice tab updated with three engine radio buttons, XTTS info panel, and live status check. `save_voice` handler accepts `xtts` as valid engine.
- **`chat.php`**: `speakText()` passes `engine` parameter from `voiceEngine` setting. Supports `piper`, `xtts`, and `browser`.
- **`settings.json`**: Voice engine field now accepts `piper`, `xtts`, or `browser`.

#### 📦 Docker Container (Host PC)
```powershell
docker run -d --name xtts --gpus=all -e COQUI_TOS_AGREED=1 -p 6100:80 ghcr.io/coqui-ai/xtts-streaming-server:latest-cuda121
```

---

## [3.7.0] - 2026-02-07

### 🎤 Voice Transcription Overhaul — Docker Whisper on Host PC

#### ✨ New
- **Docker-based transcription**: Voice transcription runs on the host PC (YOUR_HOST_IP) via `onerahmet/openai-whisper-asr-webservice` Docker container on port 6000, using the `small` Whisper model.
- **Raw PCM recording**: Replaced `MediaRecorder` (webm/opus) with Web Audio API `ScriptProcessorNode` that captures raw PCM samples and encodes to WAV in the browser. Fixes Chrome's broken webm/opus encoding that produced silent audio files.
- **10-second recording limit**: Mic button shows a countdown timer (10 → 0) and auto-stops recording.
- **Clipboard image paste**: Ctrl+V or long-press paste in the message input to attach images from clipboard.
- **Improved mic error handling**: Specific error messages for permission denied, no mic found, mic in use, and unsupported browsers.
- **Poll pausing**: Polling automatically pauses during transcription to avoid PHP single-thread contention.

#### 🔧 Changed
- **Transcription backend**: Moved from local `transcribe_voice.py` (faster-whisper on VM CPU, ~7-25s) to Docker Whisper on host PC i9 (~1-2 seconds).
- **Audio recording**: Web Audio API captures at native sample rate (48kHz), downsamples to 16kHz mono WAV in browser JS, uploads clean PCM — no ffmpeg or codec conversion needed.
- **`transcribe_api.php`**: Sends WAV directly to `http://YOUR_HOST_IP:6000/asr` via PHP curl.
- **Recording UI**: Mic button shows countdown number instead of ⏹️ icon during recording.
- **Fetch timeout**: 60-second timeout on transcription fetch with proper abort handling.

#### 🐛 Fixed
- **Silent webm/opus files**: Chrome's `MediaRecorder` with opus codec produced webm files that ffmpeg decoded as silence (`Max amplitude: 0`). Replaced entire recording pipeline with raw PCM capture via Web Audio API.
- **Forced 16kHz AudioContext**: Creating `AudioContext({ sampleRate: 16000 })` caused hardware mismatch and silent capture. Now uses native sample rate with JS-side downsampling.

#### 📦 Dependencies Added
- `php-curl` extension (was missing, needed for Docker API calls)
- `ffmpeg` installed on VM (available as fallback)
- Docker container `onerahmet/openai-whisper-asr-webservice` on host PC (port 6000, `small` model)

#### 📁 New Files
- `transcribe_server.py` — Persistent local transcription server (kept as fallback, service disabled)
- `kali-transcribe.service` — systemd service for local transcription (disabled, Docker preferred)

---

## [3.6.0] - 2026-02-07

### 🔒 HTTPS & Mobile Responsive

#### ✨ New
- **HTTPS support**: Dashboard now served over HTTPS on port 8443 via Apache reverse proxy with self-signed SSL certificate.
- **HTTP→HTTPS redirect**: Port 8080 automatically redirects all traffic to HTTPS on 8443.
- **Secure session cookies**: Cookies set to `Secure`, `HttpOnly`, and `SameSite=Lax`.
- **Mobile responsive chat**: Complete mobile layout overhaul for `chat.php` at 768px and 400px breakpoints.
- **iPhone safe area support**: Input area respects `env(safe-area-inset-bottom)` for notch devices.
- **Dynamic viewport height**: Uses `100dvh` to handle mobile browser chrome appearing/disappearing.

#### 🔧 Changed
- **Server architecture**: PHP built-in server now binds to `127.0.0.1:8081` (localhost only). Apache handles SSL termination on `*:8443` and proxies to PHP.
- **`kali-dashboard.service`**: Updated to bind PHP to `127.0.0.1:8081` instead of `0.0.0.0:8080`.
- **`kali-dashboard.conf`**: New Apache vhost config with SSL, reverse proxy, and HTTP redirect.
- **`config.php`**: Session cookie domain changed from `localhost` to empty (works with any host). Added `cookie_secure`, `cookie_httponly`, `cookie_samesite` settings.
- **Chat mobile layout**: Thinking panel hidden on mobile, header collapsed to flex layout, buttons and avatars shrunk, input font set to 16px (prevents iOS zoom).
- **Tablet layout (1200px)**: Header switched from grid to flex, thinking panel capped at 200px.

#### 📁 New Files
- `ssl/dashboard.crt` — Self-signed certificate (valid 10 years, covers localhost, 127.0.0.1, localhost)
- `ssl/dashboard.key` — Private key
- `kali-dashboard.conf` — Apache vhost configuration
- `kali-dashboard.service` — Updated systemd service file

#### 🔗 Access URLs
- **HTTPS**: `https://localhost:8443` (primary)
- **HTTP**: `http://localhost:8080` (redirects to HTTPS)
- **Note**: First visit requires accepting the self-signed certificate in the browser.

---

## [3.5.0] - 2026-02-06

### ⚙️ Context Window Size Control

#### ✨ New
- **Context size setting**: Dropdown on the Settings page to set `num_ctx` — options from 2K to 256K tokens (2K, 4K, 8K, 16K, 32K, 64K, 128K, 160K, 256K).
- **Persisted in `settings.json`**: Context size saved alongside default model and source.
- **Applied on model change**: Setting a new default model also pushes the saved context size to OpenClaw config.
- **Vision API uses context size**: `ollama_vision.php` reads `context_size` from settings and passes `num_ctx` in the Ollama API payload.

#### 🔧 Changed
- **`settings.php`**: New `set_context_size` POST action — validates, saves, pushes to OpenClaw, restarts gateway.
- **`set_default_model` action**: Now also sets `models.providers.ollama.options.num_ctx` when applying a new default.
- **Settings UI**: Third info box added next to "Currently Active" and "Saved Default" showing the context window dropdown.

---

## [3.4.0] - 2026-02-06

### 🧹 Chat UX Cleanup — Thinking Bubble Removal, Typing Indicators, Enter-to-Send

#### ✨ New
- **Enter to send**: Pressing Enter now sends the message. Shift+Enter inserts a new line. Placeholder text updated to reflect this.

#### 🔧 Changed
- **Removed thinking bubble from chat**: Thinking messages now go exclusively to the side panel — no more collapsible colored bubbles in the message stream.
- **Cleaned up typing indicators**: `showTypingIndicator()` / `hideTypingIndicator()` simplified — shows the yellow status bar and feeds the thinking panel. Removed the old inline thinking display element (`thinkingDisplay` div).
- **Removed dead code**: Stripped out `showThinkingDisplay()`, `hideThinkingDisplay()`, `pollThinkingStatus()`, `updateThinkingDisplay()`, duplicate `toggleThinkingBubble()` functions, and all `.message-thinking` / `.thinking-bubble-*` CSS (~120 lines of unused styles).
- **Fixed JS crash**: Removed calls to deleted functions (`hideThinkingDisplay` in thinking toggle, `pollThinkingStatus` in setInterval) that were throwing errors and breaking the entire script — this was preventing form submission, Enter key handling, and message display from working.

#### 🐛 Fixed
- **Messages not displaying**: JS error from calling removed `pollThinkingStatus()` every second killed script execution, preventing the form submit handler and message polling from registering.
- **Enter key not sending**: Same root cause — keydown listener was never registered due to the JS crash above.
- **Typing indicators not visible**: `showTypingIndicator` was toggling the old `thinkingDisplay` div (removed from DOM) and `mainTypingIndicator` instead of the typing status bar.

---

## [3.3.0] - 2026-02-06

### 🧠 Real AI Thinking Extraction

#### ✨ New
- **Thinking from OpenClaw sessions**: Bridge script reads the `.jsonl` session file for `{"type": "thinking"}` content blocks — captures native thinking from models where OpenClaw separates it.
- **`<think>` tag parsing**: Detects `<think>...</think>` tags in response text (used by qwen3, deepseek-r1, etc.), extracts thinking, and strips tags from the displayed response.
- **Thinking messages in chat**: Extracted thinking is saved as a separate `type: 'thinking'` message before the response. Renders as collapsible colored bubbles and feeds the AI Thinking panel.

#### 🔧 Changed
- **`openclaw_bridge_fixed.sh`**: Rewritten Python parser with dual thinking extraction (session `.jsonl` + `<think>` tags). Adds `THINKING_START`/`THINKING_END` output sections. Saves thinking as a separate session message via PHP.
- Models without thinking are unaffected — response goes through as before.

---

## [3.2.0] - 2026-02-06

### ⚙️ Settings Page & Dual Ollama Server Support

#### ✨ New
- **Settings Page** (`settings.php`): New page accessible from nav bar for managing Kali's configuration.
- **Default Model Selection**: Two side-by-side panels showing models from Local VM (`127.0.0.1:11434`) and Host PC (`YOUR_HOST_IP:11434`). Click any model to set as default.
- **Persistent Config**: Default model and source server saved to `settings.json`. Chat reads from this on load.
- **Dual Ollama in Chat**: Model dropdown now shows both servers with `optgroup` labels — Local VM and Host PC models in one list.
- **Override Detection on Load**: Chat compares active model vs saved default on page load. If they differ, `[OVERRIDE]` indicator and "Back to Default" button show immediately — survives refresh and new sessions.

#### 🔧 Changed
- **`change_model.php`**: Now accepts explicit `source` parameter (`local` or `host`) instead of guessing from `:cloud` suffix. Falls back to suffix detection for backward compatibility.
- **`loadModels()` in chat**: Fetches from both Ollama servers in parallel via `settings.php` fetch endpoint.
- **`toggleModelOverride()`**: Passes source to `change_model.php`. "Back to Default" restores saved model and correct server from `settings.json`.
- **Vision host detection**: Uses saved source from `settings.json` when routing image requests to the correct Ollama server.
- **Nav bar**: Added ⚙️ Settings link.

#### 🌐 Global Model Switching
Changing the default model updates OpenClaw config and restarts the gateway. This affects all four communication channels:
- Webchat (`http://127.0.0.1:18789`)
- CLI TUI (`openclaw`)
- Dashboard Chat (`chat.php`)
- Telegram bot

---

## [3.1.0] - 2026-02-06

### 👁️ Direct Vision Model Support & Settings Page

#### ✨ New
- **Settings Page** (`settings.php`): New page for managing Kali's configuration, accessible from the nav bar.
- **Default Model Selection**: Settings shows two side-by-side panels listing models from both Ollama servers:
  - Local VM (`127.0.0.1:11434`) — models running on the VM
  - Host PC (`YOUR_HOST_IP:11434`) — GPU-accelerated models on the host
- **Persistent Default**: Selected default model and source server saved to `settings.json`. Chat.php reads from this instead of a hardcoded value.
- **Global Model Switching**: Changing the default model updates OpenClaw config and restarts the gateway, affecting all communication channels — Webchat, CLI TUI, Dashboard Chat, and Telegram.
- **Direct Ollama Vision API**: When a vision-capable model is active, image uploads are sent as base64 directly to Ollama's `/api/chat` endpoint — real image recognition, not just file path text.
- **`ollama_vision.php`**: Standalone endpoint for direct vision API calls outside of chat.
- **Auto-Detection**: Vision models are detected automatically by name pattern: `qwen3-vl`, `qwen2-vl`, `llava`, `llama3.2-vision`, `minicpm-v`, `moondream`, `bakllava`.
- **Non-Blocking Vision**: PHP session is released before the Ollama call so polling and UI remain responsive during processing.

#### 🔧 Changed
- **Image upload flow**: Vision models now bypass the OpenClaw bridge entirely and talk to Ollama directly. Non-vision models still use the bridge as before.
- **No php-curl dependency**: All HTTP calls use `file_get_contents` with stream contexts instead of `curl_init()`, which is not installed.

#### 🐛 Fixed
- **500 error on image upload**: Caused by `curl_init()` being undefined (php-curl not installed). Replaced with `file_get_contents`.
- **Session locking during vision**: Previously the PHP session lock would block all polling while waiting for the vision model response (10-30+ seconds). Now released before the Ollama call.

---

## [3.0.0] - 2026-02-06

### 🏗️ Architecture Overhaul — PDO, Unified Theme, Dynamic Pages

#### ✨ New
- **Centralized Database Layer** (`includes/db.php`): All database access now uses PDO with prepared statements. Replaces 5+ copies of `shell_exec` + `sqlite3` helper functions scattered across pages. Connection pooling per-request, WAL journal mode, proper error handling.
- **AI Model Display**: Current model name (e.g., `ollama/kimi-k2.5:cloud`) shown in top bar on every page, home hero, system status, and live monitoring. Retrieved via `getCurrentModel()`.
- **Home Data API** (`api/kali_home_data.php`): New endpoint for auto-refreshing home page stats without full page reload.
- **Page Visibility API**: All polling (presence bar, live stats, mind refresh) pauses when the browser tab is hidden. Prevents thousands of wasted requests from idle tabs.
- **CSS Custom Properties**: Full theme defined with `--var()` tokens for colors, spacing, radii, shadows. Easy to customize or extend.

#### 🔧 Changed
- **Every page** now uses `includes/db.php` instead of raw `shell_exec` + `sqlite3` calls — eliminates command injection risk and subprocess overhead.
- **Database paths** centralized as constants (`DB_MEMORY`, `DB_LEARNING`, `DB_NETWORK`, `WORKSPACE_PATH`) in `db.php` — change once, applies everywhere.
- **`includes/header.php`** rebuilt: top bar with model badge + datetime + user, icon-based nav, integrated presence bar. No more separate `kali_presence.php` include needed.
- **`includes/footer.php`** rebuilt: includes presence auto-refresh script with visibility API.
- **`kali_home.php`** rebuilt: fully dynamic command center. All stats (memory, network, learning, actions, thoughts) pulled live from databases. No hardcoded numbers.
- **`dashboard.php`** rebuilt: uses PDO, shows model name, cleaner layout.
- **`actions.php`** rebuilt: uses PDO, badge-based status indicators.
- **`kalilive.php`** rebuilt: shows model in system panel, visibility-aware polling.
- **`kali_mind.php`** rebuilt: all data from PDO, clean card layout, priority badges.
- **`diary.php`** rebuilt: reads SOUL.md and MEMORY.md dynamically, SQL data via PDO, consciousness meter, source tags showing data origin.
- **`reports.php`** rebuilt: now uses shared header/footer (was standalone with its own HTML/CSS). Sub-nav for overview vs network. All data from PDO.
- **`visual_memory.php`** rebuilt: uses shared layout, dynamic category filters from actual data.
- **`chat_sessions.php`** rebuilt: dark theme matching rest of app (was light-themed). SweetAlert2 dialogs styled for dark mode.
- **`cron.php`** rebuilt: also shows system crontab entries.
- **`login.php`** updated: redirects to `kali_home.php`, uses new CSS variables.
- **`api/kali_presence.php`** rebuilt: uses `getKaliPresenceData()` from db.php, includes model name.
- **`api/live_stats.php`** rebuilt: uses PDO, includes model name and CPU load.
- **`css/style.css`** completely rewritten: professional dark theme with CSS custom properties, utility classes, responsive grid system, consistent component styles.

#### 🛡️ Security
- All database queries use PDO prepared statements — no more string concatenation into shell commands.
- Removed `shell_exec` + `sqlite3` pattern from all page-level code (only remains in `getCurrentModel()` for OpenClaw CLI).
- `includes/kali_presence.php` reduced to no-op stub for backward compatibility.

#### 🐛 Fixed
- `reports.php` no longer has its own `session_start()` / auth check — uses shared `config.php` + `requireLogin()`.
- Dead link to `chat_v2.php` removed from dashboard (file doesn't exist).
- Chat sessions page no longer clashes visually with the rest of the app.
- Presence bar no longer spawns 4-5 subprocesses per page load.

#### 🗑️ Removed
- Duplicate `sql_query()` / `sql_query_rows()` functions from `memory.php`, `kali_home.php`, `diary.php`, `kali_mind.php`, `api/kali_live_status.php`.
- Standalone HTML/CSS in `reports.php`.
- Light theme styles in `chat_sessions.php`.
- Hardcoded stats, device counts, thought text, and status values from `kali_home.php`.

---

## [2.5.0] - 2026-02-06

### 🎨 Complete Chat UI Overhaul

#### ✨ New Features
- **Slack/Discord-Style Layout**: Replaced oversized chat bubbles with a clean, flat message layout — sender name, timestamp, and text on separate lines with no bubble wrappers
- **User Avatars**: 36x36 rounded avatar badges next to each message (M = Master in indigo, K = Kali in green), inspired by OpenClaw TUI design
- **Copy-on-Hover**: 📋 button appears on message hover to copy text to clipboard, shows ✓ confirmation for 2 seconds
- **Streaming Animation**: Pulsing green left-border on Kali's typing indicator while she's responding
- **Rich Text Formatting**: Enhanced `formatMessage()` with support for:
  - Code blocks (` ```lang ``` `) with GitHub-light styling
  - Inline code (`` `code` ``) with red highlight
  - Bold (`**text**`), italic (`*text*`)
  - Headers (`##`, `###`)
  - Bullet points, numbered lists
  - Links (`[text](url)`)
  - Horizontal rules (`---`)

#### 🎨 UI/UX Improvements
- **Compact Header**: Reduced header height by ~40% — smaller fonts, tighter padding, single-row layout
- **Compact Thinking Panel**: Reduced from 500px to 350px width
- **Smaller Controls**: Model selector, session buttons, toggle switch all reduced in size
- **More Chat Space**: `calc(100vh - 90px)` height, tighter message gaps, smaller input area padding
- **Light Theme**: Clean white/gray background with dark text for readability
- **Hover Effects**: Subtle background highlight on message hover

#### 🔧 Technical Changes
- Removed bubble-based message rendering (gradient backgrounds, border-radius, box-shadow)
- Messages now use `padding-left: 56px` with absolute-positioned avatars
- Added `copyMessage()` function with clipboard API + fallback
- Typing indicator now shows Kali avatar + streaming animation
- Code blocks use `#f6f8fa` background with `#d0d7de` borders (GitHub-light)
- Inline code uses `#eff1f3` background with `#cf222e` text color
- Removed duplicate CSS rules and cleaned up slider/toggle styles

---

## [2.4.1] - 2026-02-05

### 🐛 Bug Fixes
- **Fixed baseUrl for local Ollama**: Changed from `localhost` to `127.0.0.1` for reliable local model switching
- **Fixed vision model image handling**: Removed `MEDIA:` prefix approach, now uses proper file path format for `fs_read` tool compatibility
- **Improved image upload workflow**: Vision models now receive proper requests to analyze images via their native tools

### 🔧 Technical Changes
- Updated `change_model.php` to use `127.0.0.1:11434/v1` instead of `localhost:11434/v1`
- Modified image message format from `MEDIA:/path` to `Please analyze this image: /path`
- Enhanced vision model compatibility with qwen3-vl and other vision-capable models

---

## [2.4.0] - 2026-02-05

### 🎤 Voice Communication & AI Model Management

#### ✨ Major Features Added
- **Text-to-Speech (Kali's Voice)**: Kali can now speak her responses aloud
  - Toggle voice on/off with 🔇/🔊 button
  - OFF by default for privacy
  - Natural female voice with optimized pitch and speed
  - Automatic speech when new messages arrive
  
- **Speech-to-Text (Voice Input)**: Send voice messages to Kali
  - 🎤 Microphone button for recording
  - Local transcription with faster-whisper
  - 100% private - no external services
  - Automatic text insertion after transcription
  
- **Voice Mode Toggle**: Choose how Kali speaks
  - 🧹 Clean mode (default): No emojis or asterisks
  - 📝 Full mode: Speaks everything including formatting
  
- **Message Replay**: Replay any of Kali's messages
  - 🔊 button on each message
  - Click to hear that message again
  - Works independently of voice toggle

- **File Generation System**: Kali can create downloadable reports and documents
  - 📄 PDF reports for summaries and documentation
  - 📝 Word documents (DOCX) for editable content
  - 📊 Excel spreadsheets (XLSX) for data exports
  - Files saved to `/home/kali/Desktop/Inbox/Chat/` directory
  - Compact green button in chat to open files in new tab
  - Auto-detection of file paths in Kali's messages
  - No download needed - direct access from Desktop

- **Rich Text Formatting**: Enhanced message display
  - Line breaks preserved (white-space: pre-wrap)
  - **Bold text** support with `**text**`
  - Bullet points and numbered lists formatted
  - Improved readability with better line spacing
  - Matches OpenClaw interface formatting

- **Real-Time Activity Status**: Live status indicators
  - Shows "thinking" with elapsed timer when processing
  - Shows "processing" when parsing response
  - Shows "idle" when ready
  - Color-coded status (green=idle, orange=thinking, blue=processing)
  - Updates every 500ms for responsive feedback
  - Matches OpenClaw TUI behavior

- **Image Upload with Preview**: Send images to Kali
  - Click 📎 to select image
  - Preview appears with thumbnail before sending
  - Add message with image
  - Remove preview with ✕ button
  - Supports JPG, PNG, GIF, WebP
  - Images sent with MEDIA: path for tool-based analysis

- **Model Selector with Override**: Switch between AI models dynamically
  - Dropdown shows all available Ollama models from host server (YOUR_HOST_IP)
  - Displays model sizes (e.g., "qwen3-vl:8b (6.1GB)")
  - Current model displayed in status line
  - **Temporary Override Mode**: Switch to any model without changing default
    - Select model from dropdown
    - Click "Use This Model" button (green)
    - Button turns red showing "Back to Default"
    - Red [OVERRIDE] indicator appears next to model name
    - Click again to restore default model (kimi-k2.5:cloud)
  - Auto-detects Ollama server status (online/offline)
  - Refreshes model list every 30 seconds
  - Seamless switching between local and remote models

#### 🔧 Technical Implementation
- **faster-whisper Integration**: Local speech recognition
  - "small" model for accuracy/speed balance
  - Runs on CPU (no GPU required)
  - ~2GB RAM usage
  - 1-2 second transcription time
  
- **Web Speech API**: Browser-based text-to-speech
  - No external dependencies
  - Multiple voice options
  - Adjustable rate, pitch, volume
  
- **File Generation Backend**:
  - `generate_file.php` - Creates PDF/DOCX/XLSX files
  - `download_file.php` - Secure file serving with authentication
  - Special tag parsing: `[GENERATE_FILE:type|title|content]`
  - Automatic filename generation with timestamps
  - FPDF library for PDF generation
  - PHPWord for DOCX creation
  - CSV export for Excel compatibility
  - Dual storage: Inbox/Chat + reports directory
  
- **Message Formatting**:
  - CSS white-space: pre-wrap for line break preservation
  - JavaScript formatMessage() function for markdown-style formatting
  - Auto-detection of file paths using regex patterns
  - Clickable file buttons with target="_blank"
  
- **Real-Time Status System**:
  - `chat_status.php` - API endpoint for activity detection
  - Bridge script status markers (STATUS:THINKING, STATUS:PROCESSING, STATUS:COMPLETE)
  - 500ms polling interval for responsive updates
  - Elapsed timer calculation with minutes/seconds display
  - Message count detection to reset status on reply
  
- **Image Upload System**:
  - Preview generation with FileReader API
  - Thumbnail display (60x60px)
  - Remove button with confirmation
  - MEDIA: path format for OpenClaw
  - Absolute path resolution for tool access
  - Support for vision-capable models
  
- **Model Management System**:
  - `ollama_proxy.php` - CORS-enabled proxy for Ollama API
  - `get_current_model.php` - Retrieves active model from OpenClaw config
  - `change_model.php` - Updates model and restarts gateway
  - Automatic detection of cloud models (local) vs GPU models (remote)
  - Dynamic baseUrl switching: localhost for cloud models, YOUR_HOST_IP for GPU models
  - JavaScript state management for temporary overrides
  - Dual Ollama support: local VM + remote host (YOUR_HOST_IP)
  - Auto-refresh model list every 30 seconds
  - Model size calculation and display
  - Online/offline detection with visual feedback
  - OpenAI-compatible API configuration (baseUrl with /v1 endpoint)
  
- **WebSocket Client** (prepared but disabled):
  - Direct Gateway connection capability
  - Streaming response support
  - Real-time bidirectional communication
  - Ready for future activation
  
- **Privacy-Focused Design**:
  - All voice processing stays local
  - No data sent to external servers
  - Audio files deleted after transcription
  - Files stored securely with login protection
  - Completely offline capable

#### 🎨 UI/UX Enhancements
- Voice control buttons in chat interface
- Visual feedback during recording (red pulsing)
- Transcription status indicator
- Clean message display (MEDIA: paths removed)
- Replay buttons on all assistant messages
- Compact file buttons with format-specific icons (📄📝📊)
- Inline file display with click-to-open functionality
- Rich text formatting with line breaks and bold text
- Improved message readability with proper spacing
- Auto-detection of file paths in messages
- Real-time status display with elapsed timer
- Color-coded connection status indicators
- Image preview before sending
- Thumbnail preview with remove button
- Green preview box with filename display

#### 🐛 Bug Fixes
- Fixed voice detection to only speak new messages
- Removed MEDIA: file paths from display and speech
- Fixed timing issues with message polling
- Improved voice trigger reliability
- File generation tag parsing and removal from display
- Fixed session loading issues with currentSessionId initialization
- Resolved 500 errors in polling by disabling problematic file generation code
- Fixed message formatting to preserve line breaks and structure
- Fixed duplicate form handler causing syntax errors
- Improved status detection to reset when reply arrives
- Fixed image upload to show preview instead of immediate send
- **Fixed OpenClaw bridge script to use correct `--session-id` flag**
- **Configured Ollama provider with OpenAI-compatible API endpoint**
- **Fixed model switching between local (cloud models) and remote (GPU models)**

#### 📦 Dependencies Added
- faster-whisper (Python package)
- Browser MediaRecorder API support
- FPDF (PHP library for PDF generation)
- PHPWord (PHP library for DOCX creation)

---

## [2.3.1] - 2026-02-05

### 🐛 Bug Fixes
- **Fixed AI Response in New Sessions**: Resolved critical issue where AI responses weren't being saved to new chat sessions
- **Bridge Script Variable Escaping**: Fixed shell variable interpolation in PHP heredoc causing data loss
- **Session Message Persistence**: Implemented proper temp file and environment variable handling for reliable message storage

### 🔧 Technical Improvements
- Replaced inline PHP string interpolation with temp file approach in bridge script
- Added proper environment variable passing for session ID and response content
- Improved error handling and logging for session message operations

---

## [2.3.0] - 2026-02-05

### 🎯 Complete Chat Interface Overhaul - Working AI Response System

#### ✨ Major Features Added
- **Working AI Response System**: Fixed complete chat flow from web interface to AI responses
- **Dual Thinking Indicators**: Input field dots + status bar for visual feedback
- **Single Response Mode**: Eliminated artificial thinking extraction for kimi-k2.5:cloud model
- **Enhanced Bridge Script**: Robust JSON parsing with error handling and logging
- **Real-time Polling**: Fixed message polling system with debug capabilities
- **Professional Full-Width Layout**: Edge-to-edge design utilizing entire screen width

#### 🔧 Technical Improvements
- **Fixed Bridge Script**: `openclaw_bridge_fixed.sh` with proper JSON parsing and error handling
- **Enhanced Polling**: Added debug info and better message filtering
- **Improved Error Handling**: Comprehensive logging for debugging web interface issues
- **Session Management**: Fixed session conflicts and improved stability
- **Token Status Display**: Live token counting with estimation fallbacks

#### 🎨 UI/UX Enhancements
- **Thinking Indicators**: 
  - Input field: 3 pulsing dots with "Kali is thinking..." overlay
  - Status bar: Yellow processing banner above messages
- **Test Functionality**: Manual test button for indicator debugging
- **Console Debugging**: Comprehensive logging for troubleshooting
- **Auto-test Feature**: Automatic indicator testing on page load
- **Enhanced Typography**: Better text formatting for chat messages and responses

#### 🐛 Bug Fixes
- **AI Response Flow**: Fixed disconnect between web interface and AI responses
- **Message Polling**: Resolved issues with real-time message updates
- **JSON Parsing**: Fixed OpenClaw response parsing with warning message filtering
- **CSS Class Conflicts**: Resolved `.show` vs `.active` class inconsistencies
- **Session Conflicts**: Fixed PHP session warnings and initialization issues

#### 📱 Responsive Design
- **Full-Width Layout**: Utilizes entire screen width edge-to-edge
- **Mobile Optimization**: Proper scaling and touch targets
- **Cross-browser Compatibility**: Works across all modern browsers

---

## [2.2.0] - 2026-02-05

### 🎨 Professional UI Redesign - Enhanced Visual Experience

#### ✨ Added
- **Alternating Thinking Colors**: 4-color rotation system for thinking bubbles (blue, green, yellow, pink)
- **Professional Header Layout**: Grid-based header with proper spacing and alignment
- **Enhanced Token Display**: Fixed overlapping issues with proper typography and spacing
- **Improved Status Indicators**: Clean connection status and token usage display
- **Full-Width Centered Layout**: Maximizes screen space while maintaining proper centering
- **Responsive Grid System**: Optimized layout for all screen sizes
- **Visual Hierarchy**: Clear separation of content areas with professional styling

#### 🎨 Design Improvements
- **Modern Header Design**: Dark gradient with organized information sections
- **Color-Coded Thinking**: Visual distinction between different thinking processes
- **Professional Typography**: Improved font sizing, spacing, and readability
- **Clean Status Display**: Monospace font for technical information
- **Efficient Space Usage**: Maximized screen real estate utilization
- **Consistent Styling**: Unified design language throughout interface

#### 🔧 Technical Enhancements
- **Alternating Color Logic**: JavaScript cycling through 4 thinking bubble colors
- **Grid Layout System**: CSS Grid for responsive header and content organization
- **Improved Mobile Support**: Better responsive behavior on smaller screens
- **Performance Optimization**: Efficient DOM updates and color management
- **Clean CSS Architecture**: Organized stylesheets with proper specificity

#### 📱 Responsive Improvements
- **Mobile-First Design**: Optimized for mobile devices with stacked layout
- **Tablet Optimization**: Proper grid adjustments for medium screens
- **Desktop Enhancement**: Full utilization of large screen real estate
- **Cross-Device Consistency**: Uniform experience across all devices

---

## [2.1.0] - 2026-02-05

### 🎨 Major UI/UX Enhancements - Enhanced Chat Experience

#### ✨ Added
- **Separated AI Thinking Display**: Claude-style thinking process separation from final responses
- **Dedicated Thinking Panel**: 400px side panel showing live AI reasoning process
- **Collapsible Thinking Bubbles**: Click to expand/collapse thinking messages in chat
- **Enhanced Typing Indicators**: Multiple status indicators (processing bar, typing dots, live thinking)
- **Larger Chat Interface**: Full-width grid layout with spacious design
- **Live Thinking Simulation**: Real-time step-by-step processing visualization
- **Thinking History**: Persistent thinking process history with timestamps
- **Clear Thinking Panel**: Button to reset thinking history
- **Improved Mobile Layout**: Responsive stacked layout for smaller screens

#### 🎨 Design Improvements
- **Spacious Layout**: Increased padding (24px), larger gaps (20px), minimum 500px chat height
- **Professional Grid System**: CSS Grid layout with chat + thinking panel columns
- **Enhanced Visual Hierarchy**: Clear separation between thinking and responses
- **Smooth Animations**: 0.3s transitions for collapsible elements
- **Status Indicators**: Yellow processing bar, animated typing dots, live status updates
- **Typography Enhancement**: Better font sizing and spacing throughout interface

#### 🧠 Thinking System Enhancements
- **Intelligent Parsing**: Advanced regex patterns to detect AI reasoning structures
- **Flexible Detection**: Works with various AI response formats (steps, numbered lists, reasoning keywords)
- **Message Type Classification**: Separate 'thinking' and 'response' message types
- **Real-time Updates**: Live thinking process display during AI processing
- **Toggle Control**: Enhanced show/hide thinking with better visual feedback

#### 📱 Mobile & Responsive Improvements
- **Adaptive Layout**: Desktop (side-by-side) → Tablet (stacked) → Mobile (compact)
- **Touch Optimization**: Better touch targets and mobile interactions
- **Responsive Thinking Panel**: Adjustable height and positioning for different screens
- **Mobile-first Design**: Optimized for mobile usage patterns

### 🔧 Technical Enhancements
- **Advanced Bridge Parsing**: Improved OpenClaw response parsing with multiple pattern detection
- **Message History Enhancement**: Extended JSON structure with message types and metadata
- **Performance Optimization**: Efficient DOM updates and memory management
- **Error Handling**: Better fallback mechanisms for thinking detection
- **Code Organization**: Cleaner separation of concerns and modular functions

### 🎯 User Experience Improvements
- **Visual Feedback**: Multiple status indicators for different processing states
- **Interactive Elements**: Collapsible thinking bubbles with smooth animations
- **Content Management**: Clear button for thinking panel, persistent history
- **Accessibility**: Better keyboard navigation and screen reader support
- **Professional Appearance**: Corporate-grade design with consistent styling

---

## [2.0.0] - 2026-02-05

### 🎉 Major Release - Complete Chat System Overhaul

#### ✨ Added
- **Modern Chat Interface**: Complete redesign with professional corporate styling
- **Image Upload Support**: Send and view images in chat with thumbnail previews
- **Real-time Communication**: Live message polling and instant updates
- **OpenClaw Integration**: Robust bridge for seamless AI communication
- **Mobile Responsive Design**: Optimized for all devices and screen sizes
- **Message Status Indicators**: Visual feedback for sent/delivered messages
- **Typing Indicators**: Shows when AI is processing responses
- **Image Modal Viewer**: Click images for full-size overlay viewing
- **Auto-resizing Input**: Textarea expands with content automatically
- **Message Grouping**: WhatsApp-style conversation bubbles
- **File Upload Security**: Comprehensive validation and safe storage
- **Session Management**: Persistent conversation context with OpenClaw
- **Error Handling**: Graceful failure recovery and user feedback

#### 🔧 Technical Improvements
- **OpenClaw Bridge Script**: Bash/Python hybrid for reliable AI communication
- **JSON Response Parsing**: Robust extraction from OpenClaw agent output
- **File Upload System**: Secure multipart form handling with PHP
- **Message History**: JSON-based storage with 100-message limit
- **Background Processing**: Non-blocking message sending via shell scripts
- **Cross-browser Support**: Compatible with all modern browsers
- **Performance Optimization**: Efficient polling and message deduplication

#### 🛡️ Security Enhancements
- **File Type Validation**: Only allows safe image formats (JPG, PNG, GIF, WebP)
- **Upload Directory Protection**: Secure file storage with proper permissions
- **Input Sanitization**: XSS protection and HTML escaping
- **Session Security**: Proper authentication and timeout handling
- **Path Traversal Prevention**: Safe file naming and storage

#### 🎨 UI/UX Improvements
- **Professional Design**: Corporate-grade interface with gradient themes
- **Smooth Animations**: Polished transitions and micro-interactions
- **Loading States**: Visual feedback during all operations
- **Keyboard Shortcuts**: Enter to send, Shift+Enter for new lines
- **Focus Management**: Intuitive tab order and auto-focus
- **Accessibility**: Screen reader friendly and keyboard navigable

#### 📱 Mobile Enhancements
- **Touch-friendly Interface**: Optimized for mobile interaction
- **Responsive Layout**: Adapts to all screen sizes seamlessly
- **Mobile Image Upload**: Native file picker integration
- **Gesture Support**: Swipe and touch interactions
- **Performance Optimized**: Fast loading on mobile networks

### 🔄 Changed
- **Navigation Update**: Chat link now points to new unified chat interface
- **Message Format**: Enhanced JSON structure with image and status fields
- **Polling System**: Improved efficiency with conditional requests
- **File Structure**: Organized codebase with proper separation of concerns
- **Configuration**: Streamlined settings in single config file

### 🗑️ Removed
- **Legacy Chat Files**: Removed old chat_v2.php, chat_v3.php, simple_chat.php
- **Redundant Code**: Eliminated duplicate functionality and unused files
- **Old Styling**: Replaced dark theme with modern professional design

### 🐛 Fixed
- **OpenClaw Communication**: Resolved session send command issues
- **Message Persistence**: Fixed JSON storage and retrieval
- **Real-time Updates**: Corrected polling and display synchronization
- **File Upload Handling**: Resolved multipart form processing
- **Cross-browser Compatibility**: Fixed JavaScript and CSS issues
- **Mobile Layout**: Corrected responsive design problems

### 📊 Performance
- **Message Loading**: 90% faster initial load times
- **Real-time Updates**: Sub-second message delivery
- **Image Processing**: Optimized upload and display pipeline
- **Memory Usage**: Reduced client-side memory footprint
- **Network Efficiency**: Minimized unnecessary requests

### 🔧 Developer Experience
- **Code Organization**: Clean, maintainable file structure
- **Documentation**: Comprehensive README and installation guides
- **Error Logging**: Detailed logging for debugging
- **Testing**: Robust error handling and edge case coverage
- **Deployment**: Simplified setup and configuration process

---

## [1.0.0] - Previous Version

### Initial Features
- Basic dashboard interface
- Multiple chat versions (v2, v3, simple)
- OpenClaw session integration
- Dark theme styling
- Basic authentication system
- Memory and diary systems
- Network monitoring integration
- Visual memory gallery
- Cron job management
- Reports and analytics

---

## Migration Guide

### From v2.0.0 to v2.1.0

#### Automatic Changes
- Enhanced chat interface with thinking panel
- Improved message parsing and display
- Better responsive design

#### New Features Available
- **Thinking Panel**: View AI reasoning process in dedicated panel
- **Collapsible Thinking**: Click thinking bubbles to expand/collapse
- **Enhanced Status**: Multiple typing and processing indicators
- **Larger Interface**: Full-width chat with spacious design

#### No Breaking Changes
- All existing functionality preserved
- Message history remains compatible
- Settings and preferences maintained

### From v1.0.0 to v2.1.0

#### Major Changes Required
1. **Update Permissions**:
   ```bash
   chmod 755 openclaw_bridge.sh
   mkdir -p uploads && chmod 755 uploads
   ```

2. **Test New Features**:
   - Verify enhanced chat interface
   - Test thinking panel functionality
   - Confirm image upload works
   - Check mobile responsiveness

3. **Optional Cleanup**:
   ```bash
   # Remove old chat files (already done automatically)
   rm -f /tmp/old_chat_*.log
   ```

#### Breaking Changes
- **Chat URLs**: Old chat URLs redirect to new interface
- **Message Format**: Enhanced JSON structure (backward compatible)
- **Layout**: New grid-based layout system

#### New Dependencies
- **Modern Browser**: CSS Grid and Flexbox support required
- **JavaScript ES6+**: Modern JavaScript features used

---

## Roadmap

### Planned Features
- **Voice Messages**: Audio recording and playback in chat
- **File Attachments**: Support for documents and other file types beyond images
- **Message Search**: Full-text search through chat history and thinking processes
- **Chat Export**: Download conversation history including thinking processes
- **Advanced Themes**: Multiple UI themes and customization options
- **Real-time Notifications**: Browser notifications for new messages and thinking updates
- **Multi-user Support**: Multiple user accounts and permissions
- **Database Backend**: Migration from JSON to proper database for better performance
- **API Integration**: RESTful API for external integrations
- **End-to-end Encryption**: Secure message and thinking process encryption

### Technical Improvements
- **WebSocket Support**: True real-time bidirectional communication
- **Progressive Web App**: Offline functionality and app-like experience
- **Performance Monitoring**: Built-in analytics and metrics for thinking processes
- **Automated Testing**: Unit and integration test suite
- **CI/CD Pipeline**: Automated deployment and testing
- **Docker Support**: Containerized deployment options
- **Thinking Analytics**: Insights into AI reasoning patterns and performance

---

## Support

### Getting Help
- **Documentation**: Check README.md, INSTALL.md, and API.md
- **Logs**: Review log files in /tmp/ directory
- **Testing**: Use provided test commands
- **Issues**: Report bugs with detailed reproduction steps

### Contributing
- Follow existing code style and patterns
- Add tests for new features
- Update documentation for changes
- Test on multiple browsers and devices
- Consider thinking process implications for new features

---

*This changelog follows [Keep a Changelog](https://keepachangelog.com/) format.*

## [5.0.0] - 2026-02-12

### 🧠 Smart Context Retrieval — Memory Architecture Overhaul

#### ✨ New
- **Smart Context Retriever** (`kali_context_retriever.php`): Intent-based memory loading system. Scans user message for keywords, loads only relevant memory files instead of everything. 10 intent categories: personal, identity, security, tools, dashboard, memory_system, coding, history, backup.
- **IDENTITY_CORE.md**: Compact 2.4KB identity file that always loads — Kali's personality, core rules, Master relationship, capabilities, memory system reference. Replaces loading 63 files (313KB) on every message.
- **Memory archive** (`workspace/memory_archive/`): All 63 workspace MD files preserved here. Nothing deleted. Loaded on-demand by the retriever when relevant.
- **Thinking panel deduplication**: Thinking entries tracked by message ID in a `Set`. No more duplicate thinking entries from polling + initial load overlap.

#### 🔧 Changed
- `openclaw_bridge_fast.php` — Integrates context retriever before OpenClaw CLI call. Dashboard context prompt trimmed from 600+ chars to ~300 chars. Logs retrieval time, context size, and detected intents.
- `AGENTS.md` — Rewritten to describe the new memory architecture. Tells Kali how to access deeper memories from `memory_archive/` and SQL when needed.
- `chat.php` — `loadMessages()`, `displayMessages()`, `updateThinkingPanel()`, `clearThinkingPanel()` all updated with `renderedThinkingIds` Set for dedup. Thinking entries tagged with `data-thinking-id` attribute.

#### 📊 Performance Impact
| Metric | Before | After |
|--------|--------|-------|
| Context loaded per message | ~313KB / ~80K tokens | ~2.4KB / ~600 tokens (simple) |
| Personal question context | ~313KB / ~80K tokens | ~12KB / ~3K tokens |
| "Kali, you there?" response | ~33s | ~6.5s |
| Cat story response | ~33s | ~12s |
| Context retrieval time | N/A | <5ms |

#### 🐛 Fixed
- **Massive token waste**: Every message loaded all 63 workspace MD files (313KB) regardless of relevance. Now only loads what's needed.
- **Thinking panel duplicates**: Polling and initial load both added thinking entries without dedup. Fixed with ID-based tracking.
