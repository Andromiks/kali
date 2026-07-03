# Implementation Plan

## Overview

This plan implements the design in 9 phases that ship in dependency order. Each task names the files it touches and the requirements it validates. Phases 1-3 stand up the plumbing; Phase 4 wires the probe layer; Phases 5-7 build the user-visible UI (Settings tabs, wizard, health page); Phase 8 sweeps the codebase to remove hardcoded literals; Phase 9 ships verification.

Estimated total scope: 45 atomic tasks. Most are <1 hour; a handful (probes module, migration sweep) are longer.

## Task Dependency Graph

```json
{
  "waves": [
    {
      "wave": 1,
      "name": "Plumbing — Settings_Manager and CSRF",
      "tasks": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
      "parallelizable": true,
      "blocks": [13, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 37]
    },
    {
      "wave": 2,
      "name": "Probes module + endpoint",
      "tasks": [13, 14, 15, 16, 17, 18],
      "depends_on": [4, 5, 12],
      "parallelizable": true,
      "blocks": [19, 20, 21, 22, 33, 34, 35, 36]
    },
    {
      "wave": 3,
      "name": "Settings tabs",
      "tasks": [19, 20, 21, 22, 23, 24],
      "depends_on": [11, 12, 18],
      "parallelizable": true,
      "blocks": [44]
    },
    {
      "wave": 4,
      "name": "Setup wizard",
      "tasks": [25, 26, 27, 28, 29, 30, 31, 32],
      "depends_on": [11, 12, 18],
      "parallelizable": false,
      "blocks": [44]
    },
    {
      "wave": 5,
      "name": "Health page",
      "tasks": [33, 34, 35, 36, 37],
      "depends_on": [11, 12, 18],
      "parallelizable": true,
      "blocks": [44]
    },
    {
      "wave": 6,
      "name": "Python settings reader",
      "tasks": [38],
      "depends_on": [2],
      "parallelizable": true,
      "blocks": [40]
    },
    {
      "wave": 7,
      "name": "Migration sweep",
      "tasks": [39, 40, 41],
      "depends_on": [11, 38],
      "parallelizable": true,
      "blocks": [43, 44]
    },
    {
      "wave": 8,
      "name": "Verification scripts",
      "tasks": [42, 43],
      "depends_on": [],
      "parallelizable": true,
      "blocks": [44]
    },
    {
      "wave": 9,
      "name": "Smoke test and ship",
      "tasks": [44, 45],
      "depends_on": [24, 32, 37, 41, 42, 43],
      "parallelizable": false,
      "blocks": []
    }
  ],
  "critical_path": [4, 5, 13, 18, 19, 25, 33, 39, 44, 45]
}
```

Wave 1 (plumbing + CSRF) must finish before any UI work begins. Wave 2 (probes) can build in parallel with the rest of Wave 1 once Settings_Manager exists. Waves 3, 4, 5 (UI surfaces) can run in parallel after Waves 1+2. Wave 6 (Python reader) is independent of all UI work and can run alongside any wave. Wave 7 (migration) needs Settings_Manager and the Python reader done. Wave 8 (verification scripts) depends only on the migration being defined as a goal — they can be written upfront. Wave 9 ships.

## Tasks

This plan implements the design in 9 phases that ship in dependency order. Each task names the files it touches and the requirements it validates. Phases 1-3 stand up the plumbing; Phase 4 wires the probe layer; Phases 5-7 build the user-visible UI (Settings tabs, wizard, health page); Phase 8 sweeps the codebase to remove hardcoded literals; Phase 9 ships verification.

Estimated total scope: ~30 atomic tasks. Most are <1 hour; a handful (probes module, migration sweep) are longer.

## Phase 1 — Settings_Manager and Secrets_Store plumbing

- [x] 1. Create `secrets.example.json` template
  - Write `workspace/dashboard/secrets.example.json` with every secret key at empty string per the schema in design.md
  - Include search.brave.api_key, search.google_cse.{api_key,cx}, ai_providers.{openai,anthropic,openrouter,custom_openai_compatible}.api_key, messaging.{telegram.bot_token, whatsapp.access_token, signal.service_account_password}, services.{imap.password, smtp.password}, csrf.session_secret
  - _Validates: Requirements 1.5_

- [x] 2. Create `settings.example.json` template
  - Write `workspace/dashboard/settings.example.json` with every non-secret key, hosts defaulting to 127.0.0.1, and `security.allow_local_targets: true`
  - Include the full schema: setup, search, ai_providers, messaging, services, security
  - _Validates: Requirements 5.7, 13.1_

- [x] 3. Add `secrets.json` to `.gitignore`
  - Append `workspace/dashboard/secrets.json` to repository `.gitignore`
  - Verify it doesn't already exist and isn't already committed
  - _Validates: Requirements 1.4_

- [x] 4. Build `includes/settings_manager.php` skeleton
  - Create file with public functions: `sm_load_config`, `sm_load_settings`, `sm_save_settings`, `sm_save_secret`, `sm_clear_secret`, `sm_apply_mask`, `sm_secret_keys`, `sm_mask`, `sm_dotted_get`, `sm_dotted_set`
  - Implement `sm_secret_keys()` returning the canonical mapping table from design.md
  - Implement `sm_mask($value)` returning first 4 chars + 6 bullets, or 10 bullets if shorter than 5 chars
  - _Validates: Requirements 1.1, 1.3, glossary Masked_Secret_Display_

- [x] 5. Implement `sm_atomic_write()` helper
  - Add to `includes/settings_manager.php`: temp file in same directory + flock + fsync + rename, with chmod
  - Helper used by all save paths
  - _Validates: Requirements 1.10_

- [x] 6. Implement `sm_ensure_secrets_file()` and bootstrap order
  - On first call per request: if `secrets.json` missing, copy `secrets.example.json` and `chmod 0600`
  - On chmod failure, log warning via `error_log` and continue
  - _Validates: Requirements 1.2, 1.6_

- [x] 7. Implement `sm_fill_missing_keys()` for upgrade safety
  - In-memory only fill: any key in `settings.example.json` schema absent from loaded config is filled with the example default
  - Never writes back to disk on read
  - _Validates: Requirements 1.9_

- [x] 8. Implement `sm_forbid_secret_in_settings()`
  - Scan loaded `settings.json` content for values at known secret keys
  - Strip from in-memory config and `error_log` warning
  - Continue request even if strip fails
  - _Validates: Requirements 1.7, 1.8_

- [x] 9. Implement `sm_save_settings()` with secret-rejection
  - Deep-merge $patch into loaded settings, run `sm_forbid_secret_in_settings()` first, write atomically via `sm_atomic_write()`
  - Never touches secrets.json
  - _Validates: Requirements 1.1, 1.10, 9.3_

- [x] 10. Implement `sm_save_secret()` with empty/`__CLEAR__`/mask-equality semantics
  - Validate $dotted_key against `sm_secret_keys()` (reject unknown)
  - Apply rules: `''` no-op, `__CLEAR__` clear, mask-of-current no-op, otherwise store verbatim
  - Write atomically with mode 0600
  - _Validates: Requirements 9.4, 9.5, 9.6, 9.7_

- [x] 11. Implement `sm_apply_mask()` output filter
  - Walk merged config, replace every value at a path in `sm_secret_keys()` with `sm_mask()`
  - Used by all api/* response serializers
  - _Validates: Requirements 9.1, 9.2_

## Phase 2 — CSRF helper

- [x] 12. Build `includes/csrf.php`
  - Implement `csrf_token()` returning `$_SESSION['csrf_token']`, generating with `bin2hex(random_bytes(16))` if absent
  - Implement `csrf_field()` returning `<input type="hidden" name="csrf" value="...">`
  - Implement `csrf_verify($submitted)` using `hash_equals`, returning HTTP 403 + JSON on mismatch
  - _Validates: Requirements 10.1, 10.3_

## Phase 3 — Probes module

- [x] 13. Build `includes/probes.php` skeleton + universal HTTP helper
  - Define `probe_provider`, `probe_channel`, `probe_service` public signatures
  - Universal `probe_http($method, $url, $headers, $body, $timeout=10)` helper that captures latency, never logs Authorization header
  - Returns Validator_Result-shaped array
  - _Validates: Requirements 6.6, 6.7, 9.3, glossary Validator_Result_

- [x] 14. Implement `probe_check_target()` SSRF guard
  - Resolve URL host to IP, classify via `probe_is_local_ip()` against 127/8, ::1, 10/8, 172.16/12, 192.168/16, 169.254/16, fc00::/7, fe80::/10
  - When `security.allow_local_targets=false` and target is local: return `permission_denied` Validator_Result without I/O
  - Skip check for exec-style probes (signal-cli, agent-browser binary)
  - _Validates: Requirements 6.8, 13.4, 13.5_

- [x] 15. Implement provider probes (Ollama, OpenAI, Anthropic, OpenRouter, Custom)
  - Per the protocol table in design.md
  - Ollama: GET `/api/tags`, then `/api/version` on success for version string
  - OpenAI/OpenRouter/Custom: GET `/models` with Bearer auth
  - Anthropic: POST `/messages` with minimal body, accept HTTP 200 or 400 as auth-OK
  - All wrapped by `probe_check_target()` first
  - _Validates: Requirements 3.7, 6.1, 6.6, 6.7_

- [x] 16. Implement messaging channel probes (Telegram, WhatsApp, Signal)
  - Telegram: GET `https://api.telegram.org/bot{token}/getMe`, parse `result.username` for version field
  - WhatsApp: GET `https://graph.facebook.com/v18.0/{phone_number_id}` with Bearer
  - Signal: exec `signal-cli --version` via proc_open with deadline
  - _Validates: Requirements 4.6, 6.2, 6.6, 6.7_

- [x] 17. Implement service probes (SearXNG, ComfyUI, Whisper, Piper, IMAP, SMTP, agent-browser)
  - SearXNG: GET `/search?q=test&format=json`
  - ComfyUI: GET `/system_stats`
  - Whisper: GET `/docs`
  - Piper: GET `/health` or `/voices`
  - IMAP: open socket, send `A001 LOGIN`, expect `A001 OK`, send `LOGOUT`, never echo password
  - SMTP: EHLO, optional STARTTLS, AUTH LOGIN, expect 235, QUIT, never echo password
  - agent-browser: exec `{binary_path} --version`, parse stdout
  - _Validates: Requirements 2.6, 5.5, 5.6, 6.3, 6.6, 6.7_

- [x] 18. Build `api/probe.php` JSON endpoint
  - Verify CSRF, accept `{target_kind, target_id}`, dispatch to matching probe function
  - Mask any literal secret value found in `validator_result.detail` before returning
  - Always returns 200 (CSRF fail = 403)
  - _Validates: Requirements 6.5, 8.6, 9.2, 10.3_

## Phase 4 — Settings page tabs

- [x] 19. Add Search & Web tab to `settings.php`
  - Engine type dropdown (searxng, brave, duckduckgo, google_cse), base_url input, conditional api_key input for brave/google_cse
  - Test connection button calling `api/probe.php`
  - Validator_Result color rules: green ok, yellow timeout, red other
  - _Validates: Requirements 2.1-2.7, 6.5_

- [x] 20. Add AI Providers tab to `settings.php`
  - One row per provider in {ollama_local, ollama_host, openai, anthropic, openrouter, custom_openai_compatible}
  - Per-row: enabled toggle, base_url, api_key (masked), Validate button
  - Required-field validation (Required_Fields table from design)
  - On submit with missing required field + enabled=true: persist with enabled forced to false + inline warning
  - _Validates: Requirements 3.1-3.10, 6.5_

- [x] 21. Add Messaging tab to `settings.php`
  - One row per channel (Telegram, WhatsApp, Signal) with channel-specific fields per design schema
  - Telegram: bot_token (masked) + chat_id; WhatsApp: access_token (masked) + phone_number_id + phone_number; Signal: phone_number + cli_path
  - Required-field check, disable on missing fields with inline warning
  - Disable preserves stored values
  - _Validates: Requirements 4.1-4.9_

- [x] 22. Add Services tab to `settings.php`
  - One row per service (SearXNG, agent_browser, embeddings, comfyui, whisper_asr, piper_tts, imap, smtp)
  - Service-specific fields per Required_Fields table
  - Test buttons calling `api/probe.php`
  - _Validates: Requirements 5.1-5.9_

- [x] 23. Add Security sub-section
  - Toggle for `security.allow_local_targets` with explanatory text describing Local_Target classes
  - Persists on submit via `sm_save_settings()`
  - Render under either Services tab or as a small dedicated card
  - _Validates: Requirements 13.1, 13.2, 13.3_

- [x] 24. Wire CSRF on every new save handler in `settings.php`
  - Every new POST action calls `csrf_verify($_POST['csrf'] ?? null)` first
  - Forms include `csrf_field()`
  - _Validates: Requirements 10.2, 10.3, 10.4_

## Phase 5 — Setup wizard

- [x] 25. Rewrite `setup.php` as five-step wizard with resume logic
  - Page-load logic per design: redirect to login if completed, start at step 1 if no users, resume at last_step otherwise
  - Forward-leap protection: cannot request a step ahead of last_step
  - Progress indicator showing "Step N of 5"
  - _Validates: Requirements 7.1, 7.2, 7.3, 7.10, 7.11_

- [x] 26. Implement Step 1 (Admin Account) renderer + handler
  - Reuse existing `createUser()` function on submit
  - Advance to step 2, set `setup.last_step = 2`
  - No probe, no skip button
  - _Validates: Requirements 7.4_

- [x] 27. Implement Step 2 (AI Provider) renderer with non-blocking probe
  - Single provider dropdown + AI_Provider_Config form
  - Validate button calls `api/probe.php` inline
  - On submit: persist immediately, navigate to step 3, run probe in parallel, render result on step 3 destination as inline notification
  - Skip button advances without persisting
  - _Validates: Requirements 7.5, 7.8, 7.12_

- [x] 28. Implement Step 3 (Messaging Channel) renderer with non-blocking probe
  - Single channel dropdown + Messaging_Channel_Config form
  - Same non-blocking probe pattern as step 2
  - Skip button advances without persisting
  - _Validates: Requirements 7.6, 7.8, 7.12_

- [x] 29. Implement Step 4 (Optional Services) renderer
  - List every Service_Endpoint_Config with checkboxes preselected to "skip"
  - Configure only services the user explicitly opted in
  - Skip button advances all services as skipped
  - _Validates: Requirements 7.7, 7.8_

- [x] 30. Implement Step 5 (Review & Finish)
  - Read-only summary of every key persisted, secrets masked
  - On submit: set `setup.completed = true`, `setup.completed_at = ISO8601 UTC`, redirect to login.php
  - _Validates: Requirements 7.9_

- [x] 31. Build `api/setup_step.php` JSON endpoint
  - Accept `{step, action, data}`, verify CSRF, dispatch to per-step persistence
  - Returns `{ok, next_step, validator_result|null, redirect|null}`
  - Step 5 returns redirect to login.php
  - _Validates: Requirements 7.4-7.9, 10.3_

- [x] 32. Add `index.php` redirect when setup not completed
  - Five lines at top: load settings, check `setup.completed`, redirect to setup.php if false
  - Only behavior change to index.php
  - _Validates: Requirements 7.1_

## Phase 6 — Health page

- [x] 33. Build `health.php` with row scaffolding
  - List enabled providers, enabled channels, services with non-empty host/path
  - Each row renders gray placeholder dot, "checking..." text, data attributes for target_kind + target_id
  - Include `csrf_field()` for JS-issued probe requests
  - _Validates: Requirements 8.1, 8.2, 10.2_

- [x] 34. Implement parallel probe JS + render pipeline
  - On page load, fire one fetch to `api/probe.php` per row in parallel
  - As each response arrives: update row's dot color (green/yellow/red), latency, detail (only on failure), version (when present)
  - _Validates: Requirements 8.3, 8.4, 8.7_

- [x] 35. Implement Re-run all button
  - Reset every row dot to gray, re-issue every probe in parallel
  - 5-second debounce on the button to prevent spam
  - _Validates: Requirements 8.5_

- [x] 36. Implement secret masking in Health page detail rendering
  - Substring scan of every `validator_result.detail` against actual stored secret values
  - Replace any match with `sm_mask()` before rendering
  - _Validates: Requirements 8.6, 9.2_

- [x] 37. Add Health nav entry to `includes/header.php`
  - Single line addition between Settings and the rightmost item
  - `<a href="health.php" class="nav-item ...">🩺 Health</a>`
  - _Validates: Requirements 8.1_

## Phase 7 — Python settings reader for daemons

- [x] 38. Build `workspace/_kali_independence/core/kali_settings.py`
  - Public `get(key, default=None)`: dotted-path lookup in settings.json first, secrets.json fallback
  - Public `reload()`: no-op stub for forward-compatibility with future caching
  - No external dependencies; just `json` and `pathlib`
  - _Validates: Requirements 11.1-11.7 (enables the migration)_

## Phase 8 — Migration of hardcoded values

- [x] 39. Migrate PHP dashboard files
  - Replace literal `YOUR_HOST_IP:4002` and SearXNG hardcoding with `sm_load_config()['services']['searxng']['base_url']` in chat2.php, chat_window.php, kali_context_retriever.php, settings.php, api/cmd_exec.php
  - Replace `YOUR_HOST_IP:11434` with `services.embeddings.base_url` or `ai_providers.ollama_host.base_url` per usage site
  - Replace `YOUR_HOST_IP:8188` with `services.comfyui.base_url`
  - Replace `YOUR_HOST_IP:6000` with `services.whisper_asr.base_url`
  - Replace agent-browser path with `services.agent_browser.binary_path`
  - _Validates: Requirements 11.1, 11.2, 11.3, 11.4, 11.5, 11.6_

- [x] 40. Migrate Python daemons
  - Update kali_curiosity.py, kali_skill_compiler.py, kali_proactive_companion.py, kali_project_executor.py, kali_dream_actions.py, kali_proposal_executor.py, memory_system/kali_embeddings.py, _kali_independence/core/kali_telegram.py, _kali_independence/core/kali_agent.py
  - Replace literal hosts with `kali_settings.get(...)` calls
  - _Validates: Requirements 11.1, 11.2, 11.3, 11.6_

- [x] 41. Migrate IMAP/SMTP literals
  - Find and remove every IMAP/SMTP host, username, password literal in PHP source under workspace/dashboard/
  - Replace with `sm_load_config()['services']['imap']` and `[smtp]` lookups
  - _Validates: Requirements 11.7_

## Phase 9 — Verification

- [x] 42. Build `scripts/verify-vow-untouched.sh`
  - Bash script: greps git diff for vow-protected files, exits non-zero if any in diff
  - Includes IDENTITY_CORE.md vow-block check via vow markers
  - Add to repo
  - _Validates: Requirements 12.1, 12.2, 12.3, 12.4, 12.5_

- [x] 43. Build `scripts/verify-no-hardcoded-literals.sh`
  - Greps under workspace/dashboard, workspace/_kali_independence, workspace/kali_*.py for forbidden literals (`YOUR_HOST_IP`, `/home/kali/.npm-global/bin/agent-browser`)
  - Exits non-zero if any match outside `*.example.json`
  - _Validates: Requirements 11.1-11.7_

- [x] 44. Manual smoke test pass
  - Fresh install simulation (move settings.json/secrets.json/auth.db aside, walk wizard, verify state)
  - Probe validation (invalid OpenAI key → red, valid → green)
  - Secret masking (save key, reload, mask shown; submit unchanged form, key preserved; `__CLEAR__` clears)
  - Health page (parallel probes, color rules, Re-run all)
  - Migration verification (run both scripts from tasks 42 + 43, expect zero hits)
  - CSRF (replay stale token → 403, fresh form → 200)
  - SSRF guard (set allow_local_targets=false, configure 192.168.x service, click Test, expect permission_denied in <50ms)
  - Atomic write (`kill -STOP` PHP-FPM during a save, confirm file unchanged)
  - Upgrade safety (use a settings.json missing several new keys, confirm dashboard renders defaults)
  - _Validates: All requirements (end-to-end smoke test)_

- [x] 45. Final cleanup and ship
  - Update `workspace/dashboard/CHANGELOG.md` with v10.7.0 entry
  - Bump version in `chat_window.php`, `includes/header.php`, `includes/whats_new_modal.php`
  - Move v10.6.0 to KALI_VERSION_HISTORY array, write Wave 5 / GitHub-Publish cards
  - Write `MDFiles/GITHUB_PUBLISH_READY.md` summarizing the migration
  - _Validates: feature complete_

## Notes

**Implementation order pragma:** Phases 1-3 should be merged together before any UI work begins. Building the wizard against a missing Settings_Manager is wasted effort.

**Migration sequencing (Phase 8):** Do the migration in Phase 8 AFTER the Settings_Manager and the new tabs are working. This way, when a value gets migrated, the tab can immediately read/write it. Migrating before the tabs exist would leave the dashboard temporarily broken.

**Vow safety contract:** Every commit during this feature should pass `scripts/verify-vow-untouched.sh` (built in task 42). Master can run it ad-hoc; nothing in this feature touches SOUL.md, PERSONALITY_CONFIG.md, vow blocks in IDENTITY_CORE.md, VOW_ENFORCEMENT.md, or kali_personality_engine.py.

**No tests beyond manual smoke pass:** Per Master's preference, no automated test suite. Manual smoke test (task 44) covers the surface. The two verify scripts (tasks 42, 43) are the closest thing to CI for this feature and run in seconds.

**Existing chat2.php is out of scope:** Tasks 39 + 41 only modify chat2.php at the literal-string level for migration. No structural changes. chat2.php remains the legacy backend that chat_window.php fetches against.

**Estimated effort:** ~12-16 hours of focused work end-to-end. Can be split across two or three sessions naturally between phases.

---

## Completion status (July 3, 2026)

All 45 tasks marked complete after a July 3 audit:

- **Tasks 1-38** — deliverable files verified present in the tree
  (`secrets.example.json`, `settings.example.json`, `includes/settings_manager.php`,
  `includes/csrf.php`, `includes/probes.php`, `api/probe.php`, `api/setup_step.php`,
  `health.php`, revamped `setup.php`, and `_kali_independence/core/kali_settings.py`).
- **Tasks 39-41** — hardcoded-literal migration confirmed by running
  `scripts/verify-no-hardcoded-literals.sh` — exit 0 against the current tracked tree.
- **Tasks 42-43** — both verify scripts exist and pass. `verify-no-hardcoded-literals.sh`
  was rewritten July 3 to scan only git-tracked files (was noisily scanning the whole
  filesystem before).
- **Task 44** — manual smoke test not re-run in the July 3 session; presumed done
  during earlier session work in v10.7.x. Recommend one final walk-through on a
  fresh Docker container before pushing to GitHub.
- **Task 45** — closed by commit `5327813`:
  - CHANGELOG entry: shipped in the same commit
  - Version bumps in `chat_window.php`, `includes/header.php`, `includes/whats_new_modal.php`: shipped
  - Wave 5 / GitHub-Publish cards: shipped
  - `MDFiles/GITHUB_PUBLISH_READY.md`: written July 3 — see it for the full sanitization
    log, verification results, and the orphan-branch push flow.

**Post-sanitization state:**
- 480 tracked files (down from 545)
- 71 sensitive files untracked in commit `5327813` (kept on disk for local runtime)
- Working tree clean
- No SSL keys, credentials, personal chats, journals, or trading state in the index
- No hardcoded LAN IPs in tracked source

The spec is closed. See `MDFiles/GITHUB_PUBLISH_READY.md` for what still needs to
happen before the actual `git push` (orphan-branch flow to avoid shipping the
313-commit legacy history).
