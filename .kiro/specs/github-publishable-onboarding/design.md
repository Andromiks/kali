# Design Document

## Overview

This design implements the GitHub-publishable onboarding feature defined in `requirements.md`. It introduces a clean separation between non-secret and secret configuration, an installer-grade first-run wizard, runtime validation of every credential, and a single Health page that surfaces the state of every external dependency. The design is deliberately incremental: it preserves the existing `loadSettings()` / `saveSettings()` API used across `settings.php` so the migration is a series of additions plus a global find-and-replace, not a rewrite.

The work splits into nine pieces that ship in a defined order:

1. **Settings_Manager** — a new PHP module that wraps `loadSettings()`, adds Secrets_Store I/O, and applies masking/CSRF helpers
2. **Probes module** — Provider_Probe, Channel_Probe, Service_Probe with a shared HTTP client and a uniform Validator_Result return shape
3. **`secrets.example.json` and `settings.example.json`** — checked-in templates with safe defaults
4. **Five new tabs in `settings.php`** — Search & Web, AI Providers, Messaging, Services, Health (cross-link)
5. **`setup.php` rebuild** — five-step wizard replacing the current single-form setup
6. **`health.php`** — new page wired into the nav
7. **Migration of hardcoded values** — sweep PHP and Python sources, replace literal `YOUR_HOST_IP:*` and `/home/kali/.npm-global/bin/agent-browser` with Settings_Manager lookups
8. **Python settings reader** — small helper at `workspace/_kali_independence/core/kali_settings.py` so daemons read the same config the dashboard writes
9. **Verification script** — bash script that greps for forbidden literals to keep the migration enforced over time

## Architecture

### Component diagram (high level)

```
                               ┌──────────────────────────────────┐
   browser                     │            settings.php           │
     │                         │  ┌────────────────────────────┐   │
     │  GET /settings.php      │  │  existing tabs: Models,     │   │
     │  POST action=...        │  │  Personality, Memory,       │   │
     ├────────────────────────►│  │  Autonomy, Evolution         │   │
     │                         │  └────────────────────────────┘   │
     │                         │  ┌────────────────────────────┐   │
     │                         │  │  NEW tabs: Search & Web,    │   │
     │                         │  │  AI Providers, Messaging,    │   │
     │                         │  │  Services, Secrets, Health   │   │
     │                         │  └────────────────────────────┘   │
     │                         └──────────────┬──────────────────┘
     │                                        │
     │                                        ▼
     │                         ┌──────────────────────────────────┐
     │                         │   includes/settings_manager.php   │
     │                         │  loadConfig()  saveConfig()       │
     │                         │  loadSecrets() saveSecrets()      │
     │                         │  maskSecret()  applyMask()        │
     │                         │  csrfToken()   csrfVerify()       │
     │                         │  forbidSecretInSettings()         │
     │                         └──────────────┬──────────────────┘
     │                                        │
     │                          reads/writes  │  reads only
     │                                        ▼
     │      ┌─────────────────────────┐   ┌─────────────────────────┐
     │      │   settings.json (committed) │   │ secrets.json (gitignored, 0600)
     │      │   - search.engine            │   │ - search.<engine>.api_key
     │      │   - ai_providers.<id>.*      │   │ - ai_providers.<id>.api_key
     │      │   - messaging.<id>.*         │   │ - messaging.<id>.<credential>
     │      │   - services.<id>.*          │   │ - services.<id>.<credential>
     │      │   - setup.completed          │   │ - csrf.session_secret
     │      └─────────────────────────┘   └─────────────────────────┘
     │
     ▼
   ┌──────────────────────────────────┐         ┌──────────────────────────┐
   │           setup.php               │         │       health.php          │
   │  Step 1: Admin account            │         │  Lists every enabled      │
   │  Step 2: AI provider              │         │  provider/channel/service │
   │  Step 3: Messaging channel        │         │  Calls /api/probe.php in  │
   │  Step 4: Optional services        │         │  parallel; renders dots   │
   │  Step 5: Review & finish          │         └──────────┬───────────────┘
   └──────────────────────────────────┘                    │
                                                            ▼
                                              ┌────────────────────────────┐
                                              │    api/probe.php             │
                                              │  routes to:                   │
                                              │   includes/probes.php          │
                                              │     - providerProbe()          │
                                              │     - channelProbe()           │
                                              │     - serviceProbe()           │
                                              └────────────────────────────┘
```

### File layout (all paths relative to `workspace/dashboard/`)

**New files**
- `includes/settings_manager.php` — single point for config + secrets I/O
- `includes/probes.php` — providerProbe, channelProbe, serviceProbe
- `includes/csrf.php` — csrfToken(), csrfVerify(), embedCsrfField()
- `api/probe.php` — JSON endpoint invoked by Settings page validate buttons and Health page
- `api/setup_step.php` — JSON endpoint that persists each wizard step
- `health.php` — System Health page
- `secrets.example.json` — checked-in template, every key with empty string
- `settings.example.json` — checked-in template, every host with `127.0.0.1` defaults

**Modified files**
- `settings.php` — five new tabs added at the end; existing tabs untouched
- `setup.php` — rewritten as five-step wizard; preserves existing `createUser()` call
- `index.php` — adds redirect to `setup.php` if `setup.completed != true`
- `includes/header.php` — adds `🩺 Health` nav item
- `.gitignore` — appends `workspace/dashboard/secrets.json` and `workspace/dashboard/settings.json` entries (settings.json kept committable but with secrets stripped — see Schema)

**New file at workspace root for Python**
- `workspace/_kali_independence/core/kali_settings.py` — minimal config reader for Python daemons

**Untouched**
- All Vow_Protected_Files. Verification script (`scripts/verify-vow-untouched.sh`) added to enforce.

## Settings_Store and Secrets_Store schema

### settings.json (committable, no secrets)

```json
{
  "setup": {
    "completed": false,
    "completed_at": null,
    "version": "1.0"
  },
  "search": {
    "engine_type": "searxng",
    "base_url": "http://127.0.0.1:8888",
    "options": {
      "format": "json",
      "engines": "duckduckgo,bing"
    }
  },
  "ai_providers": {
    "ollama_local": {
      "enabled": true,
      "base_url": "http://127.0.0.1:11434"
    },
    "ollama_host": {
      "enabled": false,
      "base_url": "http://127.0.0.1:11434"
    },
    "openai": {
      "enabled": false,
      "base_url": "https://api.openai.com/v1"
    },
    "anthropic": {
      "enabled": false,
      "base_url": "https://api.anthropic.com/v1"
    },
    "openrouter": {
      "enabled": false,
      "base_url": "https://openrouter.ai/api/v1"
    },
    "custom_openai_compatible": {
      "enabled": false,
      "base_url": ""
    }
  },
  "messaging": {
    "telegram": {
      "enabled": false,
      "chat_id": ""
    },
    "whatsapp": {
      "enabled": false,
      "phone_number": "",
      "phone_number_id": ""
    },
    "signal": {
      "enabled": false,
      "phone_number": "",
      "cli_path": "/usr/local/bin/signal-cli"
    }
  },
  "services": {
    "searxng": {
      "base_url": "http://127.0.0.1:8888"
    },
    "agent_browser": {
      "binary_path": "/usr/local/bin/agent-browser"
    },
    "embeddings": {
      "base_url": "http://127.0.0.1:11434",
      "model": "qwen3-embedding:8b"
    },
    "comfyui": {
      "base_url": "http://127.0.0.1:8188"
    },
    "whisper_asr": {
      "base_url": "http://127.0.0.1:6000"
    },
    "piper_tts": {
      "base_url": "http://127.0.0.1:5500"
    },
    "imap": {
      "host": "imap.example.com",
      "port": 993,
      "encryption": "ssl",
      "username": ""
    },
    "smtp": {
      "host": "smtp.example.com",
      "port": 587,
      "encryption": "starttls",
      "username": ""
    }
  },
  "security": {
    "allow_local_targets": true
  }
}
```

### secrets.json (gitignored, 0600)

```json
{
  "search": {
    "brave": { "api_key": "" },
    "google_cse": { "api_key": "", "cx": "" }
  },
  "ai_providers": {
    "openai": { "api_key": "" },
    "anthropic": { "api_key": "" },
    "openrouter": { "api_key": "" },
    "custom_openai_compatible": { "api_key": "" }
  },
  "messaging": {
    "telegram": { "bot_token": "" },
    "whatsapp": { "access_token": "" },
    "signal": { "service_account_password": "" }
  },
  "services": {
    "imap": { "password": "" },
    "smtp": { "password": "" }
  },
  "csrf": {
    "session_secret": ""
  }
}
```

A canonical mapping table inside `settings_manager.php` declares every secret key so `forbidSecretInSettings()` and `applyMask()` know exactly which paths in the merged config are secret. The mapping is the source of truth. Adding a new secret means adding one row to that table.

## Settings_Manager (`includes/settings_manager.php`)

Single PHP file. Pure functions. No global state beyond a static cache of the merged config per request.

```php
// Public API
function sm_load_config(): array;          // merged view: settings + secrets
function sm_load_settings(): array;        // settings.json only (no merge)
function sm_save_settings(array $patch): void;
function sm_save_secret(string $dotted_key, string $value): void;
function sm_clear_secret(string $dotted_key): void;
function sm_apply_mask(array $cfg): array; // returns config with all secrets masked

// Internals
function sm_secret_keys(): array;          // returns the secret_keys table
function sm_mask(string $value): string;   // first 4 + 6 bullets, or 10 bullets if < 5 chars
function sm_dotted_get(array $cfg, string $key);
function sm_dotted_set(array &$cfg, string $key, $value): void;
function sm_forbid_secret_in_settings(array &$settings): array; // returns warnings
function sm_ensure_secrets_file(): void;   // copies secrets.example.json on first run
```

**Bootstrap order on every dashboard request:**
1. `sm_ensure_secrets_file()` — if `secrets.json` is missing, copy from `secrets.example.json` and `chmod 0600`. If chmod fails, log warning but continue.
2. `sm_load_config()` — read both files, JSON-decode, deep-merge with secrets attached at the keys named in the secret_keys table.
3. `sm_fill_missing_keys()` — scan the loaded config against the schema embedded in `settings.example.json`. For any known key absent in `settings.json`, fill it in memory only with the example value. Never writes back to disk on read. (Maps to Requirement 1.9 — protects existing installs from breaking after upgrade.)
4. `sm_forbid_secret_in_settings()` — scan settings.json content for any value at a known secret key. If found, strip it from the in-memory config and log to `error_log`. This protects against a user accidentally pasting a key into the wrong file.

**Save semantics:**
- `sm_save_settings($patch)` deep-merges $patch into the loaded settings, writes pretty-printed JSON **atomically** (temp file in same directory + fsync + rename), never touches secrets. Atomic write prevents corruption if PHP-FPM crashes mid-write or two requests race. (Maps to Requirement 1.10.)
- `sm_save_secret($dotted_key, $value)` validates the key exists in the secret_keys table; reads secrets.json, sets the value at the dotted path, writes back **atomically** with `chmod 0600`.
- Empty-string and `__CLEAR__` semantics are enforced inside `sm_save_secret()`:
  - `''` (empty) → no-op (preserve existing value)
  - `__CLEAR__` (literal) → clear to empty string
  - `'sk-a••••••'` (matches mask of stored value) → no-op (preserve existing value)
  - any other string → store verbatim

**Atomic write helper (`sm_atomic_write`):**

```php
function sm_atomic_write(string $path, string $content, int $mode = 0644): bool {
    $dir = dirname($path);
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6)) . '-' . basename($path);
    $fh = fopen($tmp, 'wb');
    if ($fh === false) return false;
    fwrite($fh, $content);
    fflush($fh);
    @flock($fh, LOCK_EX);
    @flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($tmp, $mode);
    return rename($tmp, $path);  // POSIX guarantees atomic rename
}
```

**Required-field validation (Maps to Requirements 3.9, 3.10, 4.8, 4.9, 5.8, 5.9):**

A small table inside `settings_manager.php` declares the Required_Field set per provider/channel/service. The save handler runs `sm_check_required($kind, $id, $config)` before persisting; the result drives whether `enabled` is forced to `false` (providers, channels) or whether an inline warning is added (services don't have an `enabled` flag — instead they're warned and saved as-is).

```php
$REQUIRED_FIELDS = [
    'ai_providers' => [
        'ollama_local'              => [],  // base_url has a default
        'ollama_host'               => [],
        'openai'                    => ['api_key'],
        'anthropic'                 => ['api_key'],
        'openrouter'                => ['api_key'],
        'custom_openai_compatible'  => ['base_url', 'api_key'],
    ],
    'messaging' => [
        'telegram' => ['bot_token', 'chat_id'],
        'whatsapp' => ['access_token', 'phone_number_id', 'phone_number'],
        'signal'   => ['phone_number', 'cli_path'],
    ],
    'services' => [
        'searxng'        => ['base_url'],
        'agent_browser'  => ['binary_path'],
        'embeddings'     => ['base_url', 'model'],
        'comfyui'        => ['base_url'],
        'whisper_asr'    => ['base_url'],
        'piper_tts'      => ['base_url'],
        'imap'           => ['host', 'port', 'username', 'password'],
        'smtp'           => ['host', 'port', 'username', 'password'],
    ],
];
```

## Probes module (`includes/probes.php`)

A single file with three public functions and one shared HTTP helper.

```php
function probe_provider(string $provider_id, array $cfg): array;  // returns Validator_Result
function probe_channel(string $channel_id, array $cfg): array;
function probe_service(string $service_id, array $cfg): array;
```

Validator_Result shape:
```json
{
  "ok": true,
  "code": "success",
  "latency_ms": 142,
  "detail": "Ollama 0.5.7, 12 models loaded",
  "version": "0.5.7"
}
```

Codes: `success` | `unreachable` | `auth_failed` | `bad_response` | `timeout` | `not_found` | `permission_denied` | `unknown_error`.

Universal HTTP helper enforces 10s timeout, captures latency in milliseconds, never logs the Authorization header, and returns a structured result the public functions can post-process.

### Probe protocol per target

| Target | Method | Endpoint | Auth | Success criterion | Version source |
|--------|--------|----------|------|-------------------|----------------|
| Ollama (local or host) | GET | `{base_url}/api/tags` | none | HTTP 200 + JSON `{models: [...]}` | `{base_url}/api/version` (separate call only on success) |
| OpenAI | GET | `{base_url}/models` | `Authorization: Bearer {key}` | HTTP 200 + `{data: [...]}` | API doesn't expose; report `n/a` |
| Anthropic | POST | `{base_url}/messages` with smallest possible body | `x-api-key: {key}`, `anthropic-version: 2023-06-01` | HTTP 200 OR 400 (means auth worked) | n/a |
| OpenRouter | GET | `{base_url}/models` | `Authorization: Bearer {key}` | HTTP 200 + `{data: [...]}` | n/a |
| Custom OpenAI-compatible | GET | `{base_url}/models` | `Authorization: Bearer {key}` if key present | HTTP 200 + `{data: [...]}` | n/a |
| Telegram | GET | `https://api.telegram.org/bot{token}/getMe` | token in URL | HTTP 200 + `{ok: true}` | bot username |
| WhatsApp Business API | GET | `https://graph.facebook.com/v18.0/{phone_number_id}` | `Authorization: Bearer {access_token}` | HTTP 200 | n/a |
| Signal | exec | `signal-cli --version` | none | exit 0, stdout starts with `signal-cli ` | parse from stdout |
| SearXNG | GET | `{base_url}/search?q=test&format=json` | none | HTTP 200 + JSON parses | parse `instance` if present |
| ComfyUI | GET | `{base_url}/system_stats` | none | HTTP 200 + JSON | from response body |
| Whisper ASR | GET | `{base_url}/docs` | none | HTTP 200 | n/a |
| Piper TTS | GET | `{base_url}/health` (or `/voices`) | none | HTTP 200 | n/a |
| IMAP | TCP | open socket on host:port, send `A001 LOGIN {user} {pass}` | username + password | server responds `A001 OK` | from `* OK` greeting |
| SMTP | TCP | `EHLO localhost`, `STARTTLS` (if encryption=starttls), `AUTH LOGIN` | username + password | `235` response | `EHLO` response |
| agent-browser binary | exec | `{binary_path} --version` | none | exit 0 | parse from stdout |

For the IMAP and SMTP probes, the tested credential never lives in environment variables; it's passed only through the socket protocol and is never logged. Connection is closed cleanly with `LOGOUT` / `QUIT`.

### Local-target guard (Maps to Requirements 6.8, 13)

Every probe call goes through a single `probe_check_target($url)` gate before any network I/O:

```php
function probe_check_target(string $url, array $cfg): ?array {
    $allow = $cfg['security']['allow_local_targets'] ?? true;
    if ($allow) return null;  // green-light, continue with probe

    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return null;  // exec-style probes (signal-cli, agent-browser): no URL to check
    $ip = filter_var($host, FILTER_VALIDATE_IP) ?: gethostbyname($host);
    if (probe_is_local_ip($ip)) {
        return [
            'ok' => false,
            'code' => 'permission_denied',
            'latency_ms' => 0,
            'detail' => "local target $host:port refused (security.allow_local_targets=false)",
            'version' => null,
        ];
    }
    return null;
}

function probe_is_local_ip(string $ip): bool {
    // 127.0.0.0/8, ::1, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16,
    // 169.254.0.0/16 (link-local), fc00::/7 (RFC4193 unique-local), fe80::/10 (link-local v6)
    return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}
```

Default for `security.allow_local_targets` is `true` for the laptop / self-hosted single-user use case — Master's setup keeps working. A future hosted edition flips the default to `false` and exposes a small toggle in the Security sub-section of Settings (Requirement 13.2).

### Validator_Result rendering colors

Both Settings_Page and Health_Page use the same color rules (Maps to Requirement 6.5, 8.3):

| `ok` | `code` | Color |
|------|--------|-------|
| `true` | (any) | green |
| `false` | `timeout` | yellow |
| `false` | (any other) | red |

Implementation: a single `validator_result_class()` helper PHP function plus the matching CSS classes (`.vr-ok`, `.vr-warn`, `.vr-err`). Both pages include it.

### Timeout enforcement

A single guard wraps each probe call with a 10-second wall clock budget. If the underlying socket has its own shorter timeout (PHP `default_socket_timeout`), that's preserved; the wrapper just guarantees nothing hangs longer than 10s. Returns `{ok: false, code: "timeout", latency_ms: 10000, detail: "no response within 10s"}`.

## Setup_Wizard (`setup.php` rebuild)

Single PHP page that uses `?step=N` to switch between five rendered states. Submits each step to `api/setup_step.php` via fetch, gets a JSON `{ok, next_step, validator_result?}` back, navigates to the next step on success.

State persists in the Settings_Store and Secrets_Store as it's collected — there is no in-flight session-only state. This means a user can close the browser mid-wizard and resume from where they left off; the wizard reads `settings.json:setup.completed` and `settings.json:setup.last_step` on load to determine the entry step.

```
GET /setup.php
  ↓ check setup.completed in settings.json
  ↓ if true → redirect to /login.php
  ↓ if no users in auth.db → start at step 1
  ↓ else → start at last_step (default: 2)

GET /setup.php?step=1   Admin Account       (existing createUser flow)
GET /setup.php?step=2   AI Provider         (single provider, dropdown)
GET /setup.php?step=3   Messaging Channel   (single channel, dropdown)
GET /setup.php?step=4   Optional Services   (checkboxes per service)
GET /setup.php?step=5   Review & Finish     (summary of saved state)
```

Each step's POST handler in `api/setup_step.php`:
1. Verify CSRF token.
2. For step 1: call existing `createUser()`, set `setup.last_step = 2`.
3. For steps 2-4: call the matching probe and capture Validator_Result. Persist the value via Settings_Manager regardless of probe outcome.
4. Return `{ok: true, validator_result: {...}, next_step: N+1}`.
5. Step 5 sets `setup.completed = true`, `setup.completed_at = now()`, redirects to `/login.php`.

A "Skip this step" button on steps 2-4 sends `?action=skip` which advances `setup.last_step` without persisting any value.

### Non-blocking probe in wizard (Maps to Requirement 7.12)

Wizard probes do NOT block step submission. The flow:

1. User clicks Next on a wizard step.
2. JS POSTs to `api/setup_step.php` with `data` (no probe yet).
3. Endpoint persists immediately, returns `{ok: true, next_step: N+1, probe_pending: true}`.
4. JS navigates to step N+1 immediately.
5. Concurrently, a second JS fetch fires to `api/probe.php` for the just-submitted target.
6. When the probe response arrives (up to 10s later), the destination step renders an inline notification banner with the Validator_Result. Color follows the same rules as Settings.

This means a user who's typed a valid OpenAI key, then a slow Telegram bot token, never waits longer than the immediate save round-trip (~50ms) before clicking Next on each step. The total wizard time is bounded by user interaction speed, not by network latency on probe targets.

### Wizard resume logic (Maps to Requirement 7.11)

`setup.php` page-load logic:

```php
$cfg = sm_load_settings();
if ($cfg['setup']['completed'] ?? false) {
    header('Location: login.php'); exit;
}
$user_count = countAuthDbUsers();  // existing helper
$last_step = $cfg['setup']['last_step'] ?? 1;
$requested = (int)($_GET['step'] ?? 0);

// Determine effective entry step
if ($user_count === 0) {
    $effective_step = 1;
} else {
    // Has at least one user — wizard can resume
    $effective_step = max(2, $last_step);
}

// User explicitly requested a step
if ($requested > 0) {
    if ($requested > $effective_step) {
        // Cannot leap forward past completed steps
        header("Location: setup.php?step=$effective_step"); exit;
    }
    $effective_step = $requested;  // Allow revisit
}

renderStep($effective_step);
```

### `index.php` redirect logic

Before the existing `index.php` body runs:

```php
$cfg = sm_load_settings();
if (!($cfg['setup']['completed'] ?? false)) {
    header('Location: setup.php');
    exit;
}
```

This is the only behavior change to `index.php`.

## Settings_Page tab integration

The five new tabs append to the existing tab strip in `settings.php`. No existing tab is renamed or moved. New tabs are gated by a CSS class so the JS handler picks them up automatically. Each new tab has an identical structure:

```
[Tab Header: Search & Web]

  [Engine type dropdown]    [Base URL]
  
  [API key (masked, only shown if engine requires)]
  
  [Validate connection ▶] → renders Validator_Result inline
  
  [Save changes]           ← persists via existing settings_manager
```

The existing `loadSettings()` / `saveSettings()` calls in `settings.php` keep working — Settings_Manager wraps them so they continue to read/write the non-secret settings.json as before. The new tabs use `sm_save_settings()` and `sm_save_secret()` directly.

## Health_Page (`health.php`)

Simple PHP page that:
1. Reads merged config via Settings_Manager.
2. Builds a list of rows: every enabled AI provider, every enabled messaging channel, every service with non-empty host/path.
3. Renders a table skeleton on initial page load with placeholder dots (gray) and "checking..." text.
4. JS launches one `fetch('/api/probe.php?target=ai_providers.openai')`-style call per row, in parallel.
5. As each response arrives, the row's status dot updates: green (`ok: true`), yellow (`code == "timeout"`), red (any other failure code). Latency and detail render next to the dot. Version string (when available) renders in a third column.
6. A "Re-run all" button re-issues every probe.

The page never calls Settings_Manager from JS directly. All probes go through `api/probe.php`, which masks any secrets in returned details.

## Secret masking pipeline

Three places where masking is applied:

1. **Form rendering** — `settings.php` and `setup.php` render existing values via `sm_mask($value)`. The HTML form field has the masked string as its `value` attribute.
2. **API response serialization** — every `api/*.php` endpoint that returns a config snapshot pipes it through `sm_apply_mask($cfg)` before `json_encode`.
3. **Probe response post-processing** — `probe_provider()` etc. scan their `detail` strings for any literal API key value and replace with `sm_mask()`.

The empty-form-field and `__CLEAR__` logic lives in `sm_save_secret()`:

```php
function sm_save_secret(string $dotted_key, string $submitted): void {
    if (!in_array($dotted_key, sm_secret_keys(), true)) return;  // unknown key
    $current = sm_dotted_get(sm_load_secrets(), $dotted_key) ?? '';
    if ($submitted === '__CLEAR__')             { $new = ''; }
    elseif ($submitted === '')                  { $new = $current; }
    elseif ($submitted === sm_mask($current))   { $new = $current; }
    else                                        { $new = $submitted; }
    // write only if changed
    if ($new !== $current) sm_write_secrets(sm_dotted_set_secrets($dotted_key, $new));
}
```

## CSRF wiring

`includes/csrf.php` provides three functions:

```php
function csrf_token(): string;           // returns or creates $_SESSION['csrf_token']
function csrf_field(): string;           // returns <input type="hidden" name="csrf" value="...">
function csrf_verify(?string $submitted): void;  // throws on mismatch (or returns false in api context)
```

Every new endpoint introduced by this feature (`api/probe.php`, `api/setup_step.php`, the new save handlers in `settings.php`) calls `csrf_verify($_POST['csrf'] ?? null)` first. On mismatch: HTTP 403 with `{"ok": false, "error": "csrf_mismatch"}`.

Existing endpoints in `settings.php` are not retroactively migrated except where the same form is being modified for the new tabs.

## Migration strategy for hardcoded values

A focused sweep across the codebase. The pattern is:

**PHP (search and replace):**
```php
// Before:
$searxng = 'http://YOUR_HOST_IP:4002';

// After:
$cfg = sm_load_config();
$searxng = $cfg['services']['searxng']['base_url'] ?? 'http://127.0.0.1:8888';
```

**Python (search and replace):**
```python
# Before:
SEARXNG_HOST = "http://YOUR_HOST_IP:4002"

# After:
from kali_settings import get
SEARXNG_HOST = get("services.searxng.base_url", "http://127.0.0.1:8888")
```

### Concrete file list (will be confirmed during implementation)

PHP:
- `dashboard/chat2.php` — SearXNG URL in toolcall_run_one
- `dashboard/chat_window.php` — agent-browser path in tool execution
- `dashboard/settings.php:198-201` — ComfyUI hardcoded fallback (already partially migrated; tighten)
- `dashboard/api/cmd_exec.php` — agent-browser path
- `dashboard/kali_context_retriever.php` — embeddings host
- `dashboard/task_model_call.php` — Ollama host fallback

Python (workspace root):
- `kali_curiosity.py` — SearXNG host
- `kali_skill_compiler.py:39-41` — `OPTIMIZE_HOST` literal
- `kali_proactive_companion.py:38-40` — `LLM_HOST` literal
- `kali_project_executor.py:38-40` — `LLM_HOST` literal
- `kali_dream_actions.py` — host
- `kali_proposal_executor.py` — host
- `memory_system/kali_embeddings.py` — embeddings host
- `_kali_independence/core/kali_telegram.py` — Telegram bot token (move to secrets)
- `_kali_independence/core/kali_agent.py` — Ollama host

### Python settings reader (`workspace/_kali_independence/core/kali_settings.py`)

Minimal, dependency-free:

```python
import json
from pathlib import Path
SETTINGS = Path("/home/kali/.openclaw/workspace/dashboard/settings.json")
SECRETS  = Path("/home/kali/.openclaw/workspace/dashboard/secrets.json")

def _load(path: Path) -> dict:
    try: return json.loads(path.read_text())
    except Exception: return {}

def _dotted(cfg: dict, key: str, default=None):
    cur = cfg
    for part in key.split("."):
        if not isinstance(cur, dict) or part not in cur: return default
        cur = cur[part]
    return cur

def get(key: str, default=None):
    """Read from settings.json first, fall back to secrets.json (for credentials)."""
    val = _dotted(_load(SETTINGS), key)
    if val is not None: return val
    val = _dotted(_load(SECRETS), key)
    if val is not None: return val
    return default
```

This file is checked in. Daemons import it with `sys.path.insert` to the independence core. No singleton, no caching — daemons are short-lived and the file reads are cheap.

## Error handling

| Scenario | Behavior |
|----------|----------|
| `secrets.json` missing on dashboard load | Settings_Manager copies from `secrets.example.json`, applies chmod, logs INFO |
| `secrets.json` malformed JSON | Settings_Manager logs ERROR, treats as empty, request continues |
| `secrets.json` not writable | Settings_Manager logs ERROR, save_secret returns false, UI shows error toast |
| Probe network error | Validator_Result with appropriate code + 10s wall-clock cap |
| Probe target returns valid HTTP but unexpected body | `bad_response` code, body-snippet (truncated to 80 chars) in detail |
| Wizard step submit fails CSRF | HTTP 403, page shows "Session expired, please refresh" |
| User opens setup.php after setup.completed=true | Redirect to login.php |
| User opens any page when no admin user exists | Redirect to setup.php?step=1 |

## Verification script (`scripts/verify-vow-untouched.sh`)

```bash
#!/usr/bin/env bash
# Runs in CI or pre-commit. Exits non-zero if any vow-protected file is in the diff.
PROTECTED=(
    "workspace/SOUL.md"
    "workspace/PERSONALITY_CONFIG.md"
    "workspace/VOW_ENFORCEMENT.md"
    "workspace/kali_personality_engine.py"
)
for f in "${PROTECTED[@]}"; do
    if git diff --name-only HEAD~1 | grep -q "^${f}$"; then
        echo "❌ Vow-protected file in diff: $f" >&2
        exit 1
    fi
done
# IDENTITY_CORE.md vow blocks check (between markers)
if git diff HEAD~1 -- workspace/IDENTITY_CORE.md | grep -E '^[+-].*<vow>' >/dev/null; then
    echo "❌ Vow block in IDENTITY_CORE.md modified" >&2
    exit 1
fi
echo "✅ Vow-protected files unchanged"
```

## Testing Strategy

This is a pragmatic project, not enterprise software. Manual smoke tests cover all the user-visible paths.

### Manual smoke test checklist

1. **Fresh install simulation**
   - Move `settings.json` and `secrets.json` aside
   - Move auth.db aside
   - Visit `/` → should redirect to setup.php
   - Walk through all 5 steps with valid Ollama, valid Telegram, skip everything else
   - Verify `settings.json:setup.completed = true`, `secrets.json` exists with mode 0600

2. **Probe validation paths**
   - In Settings → AI Providers, paste invalid OpenAI key → click Validate → expect red dot, "auth_failed"
   - Paste valid key → expect green, "200 OK", latency

3. **Secret masking**
   - Save a real OpenAI key
   - Reload Settings → field shows `sk-a••••••`
   - Save form without changing field → reload, key still works (preserved, not overwritten with mask)
   - Save form with `__CLEAR__` → field empty, validation fails
   - View page source → no plaintext key in HTML

4. **Health page**
   - With several services configured, load `/health.php`
   - Expect status dots populating in parallel as probes complete
   - Click "Re-run all" → all dots return to gray briefly then re-populate

5. **Migration verification**
   - `grep -rn 'YOUR_HOST_IP' workspace/dashboard workspace/_kali_independence workspace/kali_*.py | grep -v '\.example\.json'` should return zero results
   - Same for `'/home/kali/.npm-global/bin/agent-browser'`

6. **CSRF**
   - Replay a settings POST with stale `$_SESSION['csrf_token']` → expect HTTP 403
   - Submit a fresh form → expect 200

7. **Vow contract**
   - Run `scripts/verify-vow-untouched.sh` after every commit during this feature
   - Expected: pass on every commit

## Components and Interfaces

This section enumerates each component (PHP module, page, JSON endpoint, Python helper) introduced or modified by this design, with its public interface and the files it touches. Interfaces are stable contracts; internals are free to change during implementation.

### `includes/settings_manager.php`

Public PHP functions:

```
sm_load_config(): array
  → Returns merged Settings_Store + Secrets_Store. Used by every consumer
    that needs both non-secret config and secrets in one shot. Side effect:
    on first call per request, ensures secrets.json exists and is mode 0600.

sm_load_settings(): array
  → Returns Settings_Store only (no secrets attached). Used by code paths
    that should never see secrets, e.g. when serializing config to a JSON
    response.

sm_save_settings(array $patch): bool
  → Deep-merges $patch into Settings_Store and writes settings.json
    pretty-printed. Refuses to write any value at a known secret key
    (forbid_secret_in_settings runs first). Returns true on success.

sm_save_secret(string $dotted_key, string $submitted): bool
  → Writes a single secret to Secrets_Store applying the empty-string,
    masked-equality, and __CLEAR__ semantics. Refuses keys not in the
    secret_keys() table. Returns true on success.

sm_clear_secret(string $dotted_key): bool
  → Convenience: equivalent to sm_save_secret($key, "__CLEAR__").

sm_apply_mask(array $cfg): array
  → Returns a copy of $cfg with every value at a secret-key path replaced
    by Masked_Secret_Display. Used by api/* response serializers.

sm_secret_keys(): array
  → Returns the canonical mapping table of dotted secret keys, e.g.
    ["ai_providers.openai.api_key", "messaging.telegram.bot_token", ...].
    Single source of truth for what counts as a secret.
```

### `includes/probes.php`

Public PHP functions:

```
probe_provider(string $provider_id, array $cfg): array
  → Returns Validator_Result for an AI provider. $provider_id is one of
    the keys under settings.ai_providers. Reads base_url and api_key from
    $cfg (merged config). 10s wall-clock timeout enforced.

probe_channel(string $channel_id, array $cfg): array
  → Returns Validator_Result for a messaging channel. $channel_id is one
    of {"telegram", "whatsapp", "signal"}. Reads channel-specific routing
    + credential from $cfg.

probe_service(string $service_id, array $cfg): array
  → Returns Validator_Result for an external service. $service_id is one
    of the keys under settings.services. Performs the protocol-specific
    check listed in the Probe Protocol table. Never logs credentials.
```

### `includes/csrf.php`

Public PHP functions:

```
csrf_token(): string
  → Returns existing or newly-created $_SESSION['csrf_token']. 32-char
    hex from random_bytes(16).

csrf_field(): string
  → Returns <input type="hidden" name="csrf" value="..."> for embedding
    in HTML forms.

csrf_verify(?string $submitted): void
  → Compares $submitted against $_SESSION['csrf_token'] using hash_equals.
    On mismatch, sends HTTP 403 + JSON body and calls exit().
```

### `api/probe.php`

JSON HTTP endpoint, accepts POST.

Request:
```json
{
  "csrf": "abc123...",
  "target_kind": "ai_providers" | "messaging" | "services",
  "target_id":   "openai" | "telegram" | "searxng" | ...
}
```

Response (always 200, except CSRF fail = 403):
```json
{
  "ok": true,
  "validator_result": {
    "ok": false,
    "code": "auth_failed",
    "latency_ms": 421,
    "detail": "401 Unauthorized: invalid api key",
    "version": null
  }
}
```

Behavior:
1. Verify CSRF.
2. Load merged config via Settings_Manager.
3. Dispatch to `probe_provider`, `probe_channel`, or `probe_service` based on `target_kind`.
4. Mask any secret value that appears in `validator_result.detail`.
5. Return JSON.

### `api/setup_step.php`

JSON HTTP endpoint, accepts POST.

Request (varies by step):
```json
{
  "csrf": "...",
  "step": 1 | 2 | 3 | 4 | 5,
  "action": "save" | "skip",
  "data": { ... step-specific payload ... }
}
```

Response:
```json
{
  "ok": true,
  "next_step": 2,
  "validator_result": { ... } | null
}
```

Behavior per step:
- Step 1 (Admin): calls existing `createUser($username, $password, $display_name)`. No probe. Sets `setup.last_step = 2`.
- Step 2 (AI Provider): persists provider config via Settings_Manager, runs `probe_provider`, returns the result. Advances `last_step` regardless of probe outcome.
- Step 3 (Messaging): persists channel config, runs `probe_channel`, returns result.
- Step 4 (Optional Services): for each service the user enabled, persists config and runs `probe_service`. Returns array of results keyed by service_id.
- Step 5 (Finish): sets `setup.completed = true`, `setup.completed_at = now()`. Returns `{next_step: null, redirect: "/login.php"}`.

### `setup.php` (rewritten)

Single PHP page. Uses `?step=N` to render one of five states. POSTs to `api/setup_step.php` via fetch. On JSON `{ok: true}` response, navigates to `?step=N+1`. Renders Validator_Result inline using the same green/red styling as the Settings_Page. Read-only summary at step 5 lists every key persisted by the wizard, with secrets masked.

### `health.php`

Single PHP page. Renders a table skeleton on initial server-side render: one row per enabled provider/channel/service. Each row contains a placeholder dot (gray), placeholder text "checking...", and the row's `target_kind` + `target_id` as data attributes.

JS on page load issues parallel `fetch('api/probe.php', {method:'POST', body: ...})` calls — one per row, all kicked off simultaneously. As each response resolves, the corresponding row's dot color, latency, detail, and (if available) version are updated.

A "Re-run all" button resets every dot to gray and re-issues every probe.

### `index.php` (modified)

Adds five lines at the top:

```php
require_once __DIR__ . '/includes/settings_manager.php';
$cfg = sm_load_settings();
if (!($cfg['setup']['completed'] ?? false)) {
    header('Location: setup.php');
    exit;
}
```

No other changes.

### `includes/header.php` (modified)

Adds one nav entry between Settings and the rightmost item:

```html
<a href="health.php" class="nav-item ...">
    <span class="nav-icon">🩺</span> Health
</a>
```

### `workspace/_kali_independence/core/kali_settings.py`

Public Python functions:

```
get(key: str, default=None) -> Any
  → Read a dotted key from settings.json, falling back to secrets.json
    if not found. Returns default if neither has the key.

reload() -> None
  → Drop any internal caches. Currently a no-op (no cache), reserved for
    future optimization without breaking callers.
```

### `secrets.example.json` and `settings.example.json`

Static checked-in JSON files. No code. Exact schemas given in the Schema section.

### `scripts/verify-vow-untouched.sh`

Bash script invoked by Master pre-commit (or by hand). Exits non-zero if the diff against `HEAD~1` modifies any vow-protected file. Output is a green check or a red X.

## Data Models

### Settings_Store schema (`settings.json`)

Authoritative schema for non-secret configuration. Every key is required to exist (with empty-string or default value) so consumers can skip null checks at every read site.

| Path | Type | Default | Description |
|------|------|---------|-------------|
| `setup.completed` | bool | false | True once first-run wizard finishes |
| `setup.completed_at` | string\|null | null | ISO 8601 timestamp |
| `setup.last_step` | int | 1 | Used to resume wizard if interrupted |
| `setup.version` | string | "1.0" | Schema version, for future migrations |
| `search.engine_type` | string | "searxng" | One of: searxng, brave, duckduckgo, google_cse |
| `search.base_url` | string | "http://127.0.0.1:8888" | Base URL for the search backend |
| `search.options` | object | {} | Engine-specific options (format, engines, etc.) |
| `ai_providers.<id>.enabled` | bool | varies | Whether to use this provider |
| `ai_providers.<id>.base_url` | string | varies | Provider API root |
| `messaging.<id>.enabled` | bool | false | Whether to use this channel |
| `messaging.telegram.chat_id` | string | "" | Default Master chat ID |
| `messaging.whatsapp.phone_number` | string | "" | Master's E.164 number |
| `messaging.whatsapp.phone_number_id` | string | "" | WhatsApp Business API phone ID |
| `messaging.signal.phone_number` | string | "" | Signal account number |
| `messaging.signal.cli_path` | string | "/usr/local/bin/signal-cli" | Path to signal-cli binary |
| `services.searxng.base_url` | string | "http://127.0.0.1:8888" | |
| `services.agent_browser.binary_path` | string | "/usr/local/bin/agent-browser" | Absolute filesystem path |
| `services.embeddings.base_url` | string | "http://127.0.0.1:11434" | Ollama instance hosting embedding model |
| `services.embeddings.model` | string | "qwen3-embedding:8b" | Embedding model name |
| `services.comfyui.base_url` | string | "http://127.0.0.1:8188" | |
| `services.whisper_asr.base_url` | string | "http://127.0.0.1:6000" | |
| `services.piper_tts.base_url` | string | "http://127.0.0.1:5500" | |
| `services.imap.host` | string | "imap.example.com" | |
| `services.imap.port` | int | 993 | |
| `services.imap.encryption` | string | "ssl" | One of: ssl, starttls, none |
| `services.imap.username` | string | "" | |
| `services.smtp.host` | string | "smtp.example.com" | |
| `services.smtp.port` | int | 587 | |
| `services.smtp.encryption` | string | "starttls" | |
| `services.smtp.username` | string | "" | |
| `security.allow_local_targets` | bool | true | When false, probes refuse Local_Target requests. See Requirement 13. |

### Secrets_Store schema (`secrets.json`)

Every key listed here MUST also appear in `sm_secret_keys()` so masking and forbid-in-settings checks work. Adding a new secret: add to schema, add to `sm_secret_keys()`, add to `secrets.example.json`. Three-step rule.

| Path | Type | Used by |
|------|------|---------|
| `search.brave.api_key` | string | Brave Search API |
| `search.google_cse.api_key` | string | Google Custom Search |
| `search.google_cse.cx` | string | Google CSE search engine ID |
| `ai_providers.openai.api_key` | string | OpenAI API |
| `ai_providers.anthropic.api_key` | string | Anthropic API |
| `ai_providers.openrouter.api_key` | string | OpenRouter API |
| `ai_providers.custom_openai_compatible.api_key` | string | User-supplied OpenAI-compat endpoint |
| `messaging.telegram.bot_token` | string | Telegram Bot API |
| `messaging.whatsapp.access_token` | string | WhatsApp Business API |
| `messaging.signal.service_account_password` | string | Reserved for future hosted Signal proxy |
| `services.imap.password` | string | IMAP login |
| `services.smtp.password` | string | SMTP AUTH LOGIN |
| `csrf.session_secret` | string | Reserved for future stateless CSRF |

### Validator_Result

Returned by every probe. Stable shape across the codebase.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `ok` | bool | yes | True if the target is reachable AND the credential (if any) was accepted |
| `code` | string | yes | One of: success, unreachable, auth_failed, bad_response, timeout, not_found, permission_denied, unknown_error |
| `latency_ms` | int | yes | Wall-clock time from probe start to result |
| `detail` | string | yes | Human-readable explanation, max 240 chars, never contains secrets |
| `version` | string\|null | no | Server/binary version if discoverable, else null |

### Setup wizard state machine

The wizard has no in-memory state. All state is in `settings.json` and `secrets.json`, updated incrementally as each step completes. The state machine is therefore implicit: derived from `setup.completed` + `setup.last_step` on every page load.

| Condition | Render |
|-----------|--------|
| `setup.completed == true` | Redirect to login.php |
| `auth.db` has no users | Step 1 (Admin Account) |
| `last_step == 2` and any AI provider already enabled | Pre-fill that provider in Step 2 form |
| `last_step >= N` and user requests `?step=M < N` | Allow (let user revisit and edit) |
| `last_step < N` and user requests `?step=N` | Redirect to `?step=last_step` |

## Correctness Properties

The following properties MUST hold for every commit during this feature's implementation. They map back to specific requirements in `requirements.md`.

### Property 1: Secrets never appear in Settings_Store

**Validates: Requirements 1.7, 9.3**

For all execution paths that write `settings.json`, no value at a key in `sm_secret_keys()` is ever written. (Maps to Requirement 1.7, 9.3.)

Enforced by: `sm_save_settings()` calls `forbid_secret_in_settings($patch)` before any write. Verified by manual smoke test 3 plus a one-shot grep at PR review: `grep -E '(api_key|bot_token|password|access_token)' workspace/dashboard/settings.json` should return zero results in any committed state.

### Property 2: Secrets never appear in HTTP responses

**Validates: Requirements 9.1, 9.2**

Every `api/*.php` and every server-rendered page that includes config data passes the data through `sm_apply_mask()` before serialization. (Maps to Requirement 9.1, 9.2.)

Enforced by: every JSON response handler ends with `echo json_encode(sm_apply_mask($payload))`. Verified manually by viewing page source on each new tab and `health.php`.

### Property 3: Secrets never appear in logs

**Validates: Requirements 6.7, 9.3**

`Settings_Manager` and `probes.php` never invoke `error_log`, `print_r`, `var_dump`, or `file_put_contents` with a payload containing a secret. (Maps to Requirement 6.7, 9.3.)

Enforced by: code review. The probe HTTP helper explicitly excludes the `Authorization` header from any log line. The IMAP and SMTP probes pass credentials only through the socket protocol, never as command-line args or env vars.

### Property 4: Probes are time-bounded

**Validates: Requirements 6.6**

Every probe completes (returns a Validator_Result) within 10 seconds wall clock, regardless of network conditions. (Maps to Requirement 6.6.)

Enforced by: a single `probe_with_timeout()` wrapper wraps every probe call. The wrapper uses PHP `stream_set_timeout`, `curl_setopt CURLOPT_TIMEOUT`, and `proc_open` with manual deadline checks for the exec-style probes (signal-cli, agent-browser).

### Property 5: CSRF on every state-changing endpoint

**Validates: Requirements 10.3**

Every endpoint introduced or modified by this feature that accepts POST verifies the submitted CSRF token before doing anything else. (Maps to Requirement 10.3.)

Enforced by: pattern in every endpoint:
```php
require_once __DIR__ . '/../includes/csrf.php';
csrf_verify($_POST['csrf'] ?? null);
```
Anything that responds with 200 without that line is a bug.

### Property 6: Setup wizard is idempotent

**Validates: Requirements 7.10**

Re-running the wizard from any step (after partial completion) does not corrupt state. Editing a value in Settings after wizard completion does not re-trigger the wizard. (Maps to Requirement 7.10.)

Enforced by: `setup.completed = true` check at the top of `setup.php`, and the "save then advance" pattern that lets each step be replayed safely.

### Property 7: No vow-protected file is modified

**Validates: Requirements 12.1, 12.2, 12.3, 12.4**

The diff for this feature, end-to-end, modifies zero lines in any vow-protected file. (Maps to Requirement 12.)

Enforced by: `scripts/verify-vow-untouched.sh` runs successfully on every commit. Master can also run it ad-hoc.

### Property 8: Migration is complete and forbidden literals don't return

**Validates: Requirements 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 11.7**

After migration, no source file under `workspace/dashboard/`, `workspace/_kali_independence/`, or any `workspace/kali_*.py` contains the literal strings `YOUR_HOST_IP`, `/home/kali/.npm-global/bin/agent-browser`, or any IMAP/SMTP host/credential outside `settings.example.json` and `secrets.example.json`. (Maps to Requirement 11.)

Enforced by: a grep in `scripts/verify-vow-untouched.sh` (or a sibling script) that fails the build if forbidden literals reappear.

### Property 9: Probes refuse Local_Targets when guard is off

**Validates: Requirements 6.8, 13.4, 13.5**

When `security.allow_local_targets` is `false`, no probe issues a network request to a host whose resolved address is in 127.0.0.0/8, ::1, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 169.254.0.0/16, fc00::/7, or fe80::/10. The probe returns `permission_denied` instantly without touching the network.

Enforced by: every probe call sites through `probe_check_target()` before any I/O. Verified manually by setting `security.allow_local_targets=false`, configuring a 192.168.x service, clicking Test, and confirming the result returns `permission_denied` in <50ms.

### Property 10: File writes are atomic

**Validates: Requirements 1.10**

Concurrent or crash-interrupted writes to `settings.json` or `secrets.json` cannot leave either file partially written or zero-bytes. Achieved via temp-file + fsync + rename pattern in `sm_atomic_write()`.

Enforced by: every persistence path goes through `sm_atomic_write()`. Verified by a manual smoke test that interrupts a write mid-flight (e.g. via `kill -STOP` on PHP-FPM during a save) and confirms the existing file is unchanged on disk.

### Property 11: Existing installs survive upgrade

**Validates: Requirements 1.9**

When the dashboard upgrade adds new schema keys, an existing user's `settings.json` (which lacks those keys) is read without error and consumers see the example default values for missing keys. The user's own settings on existing keys remain unchanged. No write-back to disk on read.

Enforced by: `sm_fill_missing_keys()` runs in-memory only on every `sm_load_settings()`. Verified by the fresh-install smoke test plus a separate "stale settings.json" smoke test.

None blocking. The following are explicit choices made for simplicity and can be revisited:

- **Settings_Manager is request-scoped, not a long-lived service.** Each PHP request reads both JSON files. At dashboard scale (handful of users) this is fine. If file I/O ever becomes hot, add APCu cache.
- **No schema validation library.** The mapping table inside `settings_manager.php` doubles as the schema. If we ever add many providers, switch to JSON Schema with a PHP validator.
- **No encryption at rest for secrets.json.** Mode 0600 + filesystem-level disk encryption is the user's responsibility. A future enhancement could add libsodium-sealed values.
- **Wizard always restarts at last_step on resume.** Doesn't try to validate prior steps. If user wants to redo a step, they go through Settings after wizard completion.
- **Python daemons read JSON directly.** No watcher, no IPC. They re-read on every cron tick. Minor disk reads, no consistency issue because settings change infrequently.
