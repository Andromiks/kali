# Requirements Document

## Introduction

The Kali Dashboard is preparing to be published as an open-source project on GitHub. Today many service endpoints, AI provider routes, and credential handling decisions are hardcoded for a single developer's environment (e.g. SearXNG at `YOUR_HOST_IP:4002`, host Ollama at `YOUR_HOST_IP:11434`, agent-browser at `/home/kali/.npm-global/bin/agent-browser`, embedding host at the same LAN IP, ComfyUI on the host PC, Whisper ASR on the host PC, IMAP/SMTP credentials embedded directly in `settings.json`). A new user cloning the repository cannot run the dashboard without editing source code, and any user committing their `settings.json` would leak secrets.

This feature delivers a publishable onboarding experience with four pillars: (1) Settings expansion that moves every hardcoded service endpoint, AI provider, search engine, and messaging channel out of source code into a configurable, validated, persisted form; (2) API key and endpoint validation at save time so users get an immediate ✅/❌ result instead of discovering misconfiguration hours later; (3) a first-run setup wizard at `/setup` that walks a brand-new user from "git clone done" through admin account creation, AI provider configuration, messaging channel selection, and optional service wiring, with the ability to skip any step; (4) a System Health page that pings every configured service on demand and renders color-coded status so users can diagnose problems without reading PHP source.

The feature also formalizes a Secrets_Store separate from `settings.json` that is `.gitignore`'d, so that a user can safely commit their `settings.json` to share their dashboard layout without ever leaking credentials. The Vow safety contract is preserved: no requirement in this document modifies `SOUL.md`, `PERSONALITY_CONFIG.md`, vow blocks in `IDENTITY_CORE.md`, `VOW_ENFORCEMENT.md`, or `kali_personality_engine.py`.

## Glossary

- **Dashboard**: The PHP web application served by Apache and `php -S 127.0.0.1:8081` from `workspace/dashboard/`, which a Kali Dashboard user interacts with through a browser.
- **Settings_Store**: The non-secret configuration persisted at `workspace/dashboard/settings.json` and read/written via the existing `loadSettings()` and `saveSettings()` functions in `settings.php`.
- **Secrets_Store**: A new file at `workspace/dashboard/secrets.json` that holds API keys, passwords, and bot tokens, is `chmod 0600`, is listed in `.gitignore`, and is read/written through dedicated helper functions.
- **Settings_Manager**: The PHP layer responsible for loading, validating, persisting, and merging the Settings_Store and the Secrets_Store into a single in-memory configuration view used by other Dashboard modules.
- **Settings_Page**: The page rendered by `workspace/dashboard/settings.php`, including its existing tabs (Models, Personality, Memory & Recall, Autonomy, Evolution) and the new tabs added by this feature (Search & Web, AI Providers, Messaging, Services).
- **Setup_Wizard**: A new multi-step UI served from `workspace/dashboard/setup.php` (extending the current admin-account creation form) that guides first-run users through admin account, AI provider, messaging channel, and optional service configuration.
- **Health_Page**: A new page served from `workspace/dashboard/health.php` that lists every configured service, executes a probe against each, and renders color-coded status results.
- **Provider_Probe**: A function that issues a single network call to an AI provider's identity or model-listing endpoint (Ollama `/api/tags`, OpenAI `/v1/models`, Anthropic `/v1/messages` HEAD-equivalent, OpenRouter `/api/v1/models`, etc.) using the user-supplied base URL and API key, and returns success or a structured error.
- **Channel_Probe**: A function that issues a single network call to a messaging channel's identity endpoint (Telegram `getMe`, Signal CLI `--version`, WhatsApp Business API `me`, etc.) using the user-supplied credentials, and returns success or a structured error.
- **Service_Probe**: A function that issues a TCP connect or HTTP `GET /` against a configured service endpoint (SearXNG, embeddings host, ComfyUI, Whisper ASR, IMAP, SMTP, agent-browser binary path) and returns success, timeout, or a structured error.
- **Search_Engine_Config**: The Settings_Store sub-object describing the user's preferred web search backend, including `engine_type` (one of `searxng`, `brave`, `duckduckgo`, `google_cse`), `base_url`, and engine-specific options.
- **AI_Provider_Config**: A Settings_Store sub-object per AI provider (Ollama_Local, Ollama_Host, OpenAI, Anthropic, OpenRouter, Custom_OpenAI_Compatible) describing `base_url`, `enabled`, and the Secrets_Store key under which the API key (if any) is stored.
- **Messaging_Channel_Config**: A Settings_Store sub-object per messaging channel (Telegram, WhatsApp, Signal) describing `enabled`, channel-specific routing fields (chat ID, phone number, etc.), and the Secrets_Store key under which the bot token or credential is stored.
- **Service_Endpoint_Config**: A Settings_Store sub-object per external service (SearXNG, embeddings, agent-browser binary, ComfyUI, Whisper ASR, Piper TTS, IMAP, SMTP) describing the host, port, scheme, optional path, and any service-specific tuning fields.
- **Validator_Result**: A JSON object returned by Provider_Probe, Channel_Probe, or Service_Probe with shape `{"ok": boolean, "code": string, "latency_ms": integer, "detail": string, "version": string|null}` where `code` is a machine-readable category (e.g. `success`, `unreachable`, `auth_failed`, `bad_response`, `timeout`, `not_found`, `permission_denied`, `unknown_error`) and `version` is the discovered server, service, or binary version (or `null` when not available).
- **Vow_Protected_Files**: The set of files that this feature MUST NOT modify, equal to `workspace/SOUL.md`, `workspace/PERSONALITY_CONFIG.md`, every line bracketed by vow markers in `workspace/IDENTITY_CORE.md`, `workspace/VOW_ENFORCEMENT.md`, and `workspace/kali_personality_engine.py`.
- **Masked_Secret_Display**: The rendered form of any stored secret in any UI, equal to the first 4 characters of the secret followed by 6 bullet characters (e.g. `sk-a••••••`), or 10 bullet characters if the secret is shorter than 5 characters.
- **CSRF_Token**: A per-session random string stored in `$_SESSION['csrf_token']` that the Dashboard requires on every state-changing POST endpoint introduced by this feature.
- **Required_Field**: A field within an AI_Provider_Config, Messaging_Channel_Config, or Service_Endpoint_Config that MUST have a non-empty value when the parent config has `enabled` equal to `true`. The required field set per provider, channel, and service is defined in Requirements 3, 4, and 5 respectively.
- **Local_Target**: Any URL whose host resolves to a loopback address (`127.0.0.0/8`, `::1`), an RFC1918 private address (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`), an RFC4193 unique-local IPv6 address (`fc00::/7`), or a link-local address.
- **Allow_Local_Targets**: A Settings_Store boolean at `security.allow_local_targets` that, when `true`, permits Provider_Probe, Channel_Probe, and Service_Probe to issue requests against a Local_Target. Defaults to `true` for the laptop and self-hosted single-user use case; intended to default to `false` if the Dashboard is ever shipped as a multi-tenant or hosted edition.

## Requirements

### Requirement 1: Settings_Store and Secrets_Store Separation

**User Story:** As a Kali Dashboard user publishing my dashboard layout to GitHub, I want all credentials stored separately from non-secret settings, so that I can commit my `settings.json` without leaking API keys or passwords.

#### Acceptance Criteria

1. THE Settings_Manager SHALL persist non-secret configuration in `workspace/dashboard/settings.json` and persist secrets in `workspace/dashboard/secrets.json`.
2. WHEN the Settings_Manager writes the Secrets_Store, THE Settings_Manager SHALL set the file permissions on `workspace/dashboard/secrets.json` to `0600`.
3. WHEN the Settings_Manager loads the in-memory configuration view, THE Settings_Manager SHALL merge the Settings_Store and the Secrets_Store such that consumers receive a single configuration object with secrets attached at the keys named in each AI_Provider_Config, Messaging_Channel_Config, or Service_Endpoint_Config.
4. THE Dashboard repository SHALL include `workspace/dashboard/secrets.json` in `.gitignore`.
5. THE Dashboard repository SHALL include a checked-in template file `workspace/dashboard/secrets.example.json` containing every secret key the Dashboard recognizes, each with an empty string value.
6. IF `workspace/dashboard/secrets.json` does not exist when the Settings_Manager starts, THEN THE Settings_Manager SHALL create the file by copying `secrets.example.json` and applying `chmod 0600`.
7. WHEN the Settings_Manager loads the Settings_Store, THE Settings_Manager SHALL reject any value at a known secret key (defined by the AI_Provider_Config, Messaging_Channel_Config, and Service_Endpoint_Config schemas) by removing the value from the in-memory configuration and writing a warning to the Dashboard error log.
8. IF the rejection step in criterion 7 fails to remove the value from the in-memory configuration, THEN THE Settings_Manager SHALL still write the warning to the Dashboard error log so the security issue remains visible.
9. WHEN the Settings_Manager loads a config and a known schema key is missing, THE Settings_Manager SHALL fill the key with its default value from `settings.example.json` in memory only, without writing back to disk, so existing installs continue to work after upgrade.
10. WHEN the Settings_Manager writes either `settings.json` or `secrets.json`, THE Settings_Manager SHALL write the file atomically by writing to a sibling temp file in the same directory, fsyncing, and renaming over the destination, so a crashed write cannot corrupt config.

### Requirement 2: Search Engine Configurability

**User Story:** As a Kali Dashboard user, I want to configure which search engine the Dashboard uses for web search, so that I am not bound to a specific SearXNG instance hardcoded at `YOUR_HOST_IP:4002`.

#### Acceptance Criteria

1. THE Settings_Page SHALL render a Search & Web tab containing inputs for `engine_type`, `base_url`, and engine-specific fields per the selected `engine_type`.
2. THE Settings_Manager SHALL accept the following values for `engine_type`: `searxng`, `brave`, `duckduckgo`, `google_cse`.
3. WHEN the user submits the Search & Web tab with a valid Search_Engine_Config, THE Settings_Manager SHALL persist the value to the Settings_Store under the key `search.engine`.
4. THE Dashboard SHALL read the Search_Engine_Config from the Settings_Store every time it constructs a search URL, and SHALL NOT contain any hardcoded reference to `YOUR_HOST_IP:4002`, `searxng`, or any other search backend host outside of an example default.
5. WHERE the currently stored or currently selected `engine_type` is `brave`, `google_cse`, or any backend that requires an API key, THE Settings_Page SHALL render an API key input bound to a Secrets_Store key named `search.<engine_type>.api_key`.
6. THE Settings_Page SHALL provide a "Test connection" button on the Search & Web tab that calls a Service_Probe against the configured search engine and renders the Validator_Result.
7. WHEN the user submits a valid Search_Engine_Config, THE Settings_Manager SHALL persist the configuration without conditional rejection.

### Requirement 3: AI Provider Configurability

**User Story:** As a Kali Dashboard user, I want to configure each AI provider (Ollama local, Ollama host, OpenAI, Anthropic, OpenRouter, custom OpenAI-compatible) from the Settings page, so that I can use the Dashboard with any provider I have credentials for without editing PHP source.

#### Acceptance Criteria

1. THE Settings_Page SHALL render an AI Providers tab listing one row per provider in the set {Ollama_Local, Ollama_Host, OpenAI, Anthropic, OpenRouter, Custom_OpenAI_Compatible}.
2. EACH provider row SHALL contain an `enabled` toggle, a `base_url` input, and an `api_key` input (where the provider requires an API key).
3. THE Settings_Manager SHALL persist `enabled` and `base_url` for each provider to the Settings_Store under the key `ai_providers.<provider_id>`, and SHALL persist `api_key` to the Secrets_Store under the key `ai_providers.<provider_id>.api_key`.
4. THE Settings_Page SHALL render every existing API key input value using Masked_Secret_Display.
5. WHEN the user types a new value into an api_key input, THE Settings_Page SHALL replace the masked display with the typed value until form submission.
6. THE Dashboard SHALL read AI_Provider_Config values from the Settings_Manager every time it constructs a model API call, and SHALL NOT contain any hardcoded reference to `YOUR_HOST_IP:11434`, `127.0.0.1:11434`, or any other AI provider host outside of an example default.
7. THE Settings_Page SHALL provide a "Validate" button per provider row that triggers Provider_Probe and renders the Validator_Result inline next to the row.
8. WHERE the provider is `Custom_OpenAI_Compatible`, THE Settings_Page SHALL accept any user-provided `base_url` and treat the provider as OpenAI-protocol-compatible.
9. THE Required_Field set per AI provider SHALL be: `base_url` for every provider except `Ollama_Local` (which defaults to `http://127.0.0.1:11434`); `api_key` for {OpenAI, Anthropic, OpenRouter, Custom_OpenAI_Compatible}; no required fields beyond defaults for {Ollama_Local, Ollama_Host}.
10. WHEN the user submits an AI_Provider_Config with `enabled` equal to `true` and any Required_Field empty, THE Settings_Manager SHALL persist the configuration with `enabled` forced to `false` and SHALL return an inline warning to the Settings_Page identifying the missing fields, rather than silently saving an unusable provider.

### Requirement 4: Messaging Channel Configurability

**User Story:** As a Kali Dashboard user, I want to configure which messaging channels the Dashboard uses (Telegram, WhatsApp, Signal), so that I can pick the channel I prefer and add credentials through the UI rather than editing source.

#### Acceptance Criteria

1. THE Settings_Page SHALL render a Messaging tab listing one row per channel in the set {Telegram, WhatsApp, Signal}.
2. EACH channel row SHALL contain an `enabled` toggle, a routing input (Telegram chat ID, WhatsApp phone number, Signal phone number), and a credential input (bot token for Telegram, API token for WhatsApp Business API, account credential reference for Signal CLI).
3. THE Settings_Manager SHALL persist `enabled` and routing fields for each channel to the Settings_Store under the key `messaging.<channel_id>`, and SHALL persist credential fields to the Secrets_Store under the key `messaging.<channel_id>.<credential_name>`.
4. THE Settings_Page SHALL render every existing credential input value using Masked_Secret_Display.
5. THE Dashboard SHALL read Messaging_Channel_Config values from the Settings_Manager every time it dispatches a proactive or alert message, and SHALL NOT contain any hardcoded bot token, API token, or chat ID outside of an example default.
6. THE Settings_Page SHALL provide a "Validate" button per channel row that triggers Channel_Probe and renders the Validator_Result inline next to the row.
7. WHEN the user disables a channel, THE Settings_Manager SHALL preserve the channel's stored routing fields and credentials so re-enabling does not require re-entry.
8. THE Required_Field set per messaging channel SHALL be: Telegram → `bot_token`, `chat_id`; WhatsApp → `access_token`, `phone_number_id`, `phone_number`; Signal → `phone_number`, `cli_path`. Telegram's `chat_id` and WhatsApp's `phone_number_id` are non-secret routing fields persisted in Settings_Store; the others follow the secret-vs-routing split defined in criterion 3.
9. WHEN the user submits a Messaging_Channel_Config with `enabled` equal to `true` and any Required_Field empty, THE Settings_Manager SHALL persist the configuration with `enabled` forced to `false` and SHALL return an inline warning to the Settings_Page identifying the missing fields.

### Requirement 5: External Service Endpoint Configurability

**User Story:** As a Kali Dashboard user, I want every external service endpoint (SearXNG, agent-browser binary path, embeddings host, ComfyUI, Whisper ASR, Piper TTS, IMAP, SMTP) configured through the Settings page, so that the Dashboard runs in any environment without edits to PHP source.

#### Acceptance Criteria

1. THE Settings_Page SHALL render a Services tab listing one row per service in the set {SearXNG_Endpoint, Agent_Browser_Path, Embeddings_Host, ComfyUI, Whisper_ASR, Piper_TTS, IMAP, SMTP}.
2. EACH service row SHALL contain the fields appropriate to that service (host and port for network services, absolute filesystem path for Agent_Browser_Path, encryption mode and credentials for IMAP and SMTP).
3. THE Settings_Manager SHALL persist non-secret fields for each service to the Settings_Store under the key `services.<service_id>` and SHALL persist passwords or credentials to the Secrets_Store under the key `services.<service_id>.<credential_name>`.
4. THE Dashboard SHALL read Service_Endpoint_Config values from the Settings_Manager every time it contacts that service, and SHALL NOT contain any hardcoded reference to `YOUR_HOST_IP:4002`, `YOUR_HOST_IP:11434`, `YOUR_HOST_IP:8188`, `YOUR_HOST_IP:6000`, or `/home/kali/.npm-global/bin/agent-browser` outside of an example default in `settings.example.json`.
5. THE Settings_Page SHALL provide a "Test" button per service row that triggers Service_Probe and renders the Validator_Result inline next to the row.
6. WHERE the service is Agent_Browser_Path, THE Service_Probe SHALL verify that the configured path exists, is executable by the Dashboard process, and returns a recognizable version string when invoked with `--version`, returning the appropriate Validator_Result code for each failure mode.
7. THE Dashboard repository SHALL include a checked-in `workspace/dashboard/settings.example.json` containing every Service_Endpoint_Config field with safe default values (`127.0.0.1` for hosts, standard ports, empty strings for credentials).
8. THE Required_Field set per service SHALL be: SearXNG_Endpoint → `base_url`; Agent_Browser_Path → `binary_path`; Embeddings_Host → `base_url`, `model`; ComfyUI → `base_url`; Whisper_ASR → `base_url`; Piper_TTS → `base_url`; IMAP → `host`, `port`, `username`, `password`; SMTP → `host`, `port`, `username`, `password`.
9. WHEN the user submits a Service_Endpoint_Config that is referenced as enabled by another configuration (an enabled provider, an enabled channel, or a feature flag) and any Required_Field is empty, THE Settings_Manager SHALL persist the submitted values and SHALL return an inline warning identifying the missing fields, but SHALL NOT block the save.

### Requirement 6: Validation at Save Time

**User Story:** As a Kali Dashboard user entering credentials, I want the Dashboard to immediately tell me whether my API key, bot token, or service endpoint actually works, so that I do not discover misconfiguration hours later when a feature silently fails.

#### Acceptance Criteria

1. WHEN the user submits an AI_Provider_Config, THE Settings_Manager SHALL invoke Provider_Probe against that provider before persisting the configuration; the probe internally handles the no-credential case for providers that do not require an API key (e.g. `Ollama_Local`).
2. WHEN the user submits a Messaging_Channel_Config with all Required_Fields populated, THE Settings_Manager SHALL invoke Channel_Probe against that channel before persisting the configuration.
3. WHEN the user submits a Service_Endpoint_Config with all Required_Fields populated, THE Settings_Manager SHALL invoke Service_Probe against that service before persisting the configuration.
4. IF Provider_Probe, Channel_Probe, or Service_Probe returns a Validator_Result with `ok` equal to false, THEN THE Settings_Manager SHALL still persist the submitted configuration but SHALL return the Validator_Result to the Settings_Page for inline display.
5. THE Settings_Page SHALL render every Validator_Result with green styling for `ok: true`, yellow styling for `code: timeout`, and red styling for any other failure code, alongside the human-readable `detail` text and the measured `latency_ms`.
6. THE Provider_Probe, Channel_Probe, and Service_Probe SHALL each enforce a network timeout of 10 seconds and SHALL return a Validator_Result with `code` equal to `timeout` if the timeout elapses.
7. WHEN any probe is invoked, THE Settings_Manager SHALL NOT log the api_key, credential, or password value to any file, terminal, or response body.
8. WHERE the configured target is a Local_Target AND the Settings_Store key `security.allow_local_targets` is `false`, THE Provider_Probe, Channel_Probe, and Service_Probe SHALL refuse to issue the request and SHALL return a Validator_Result with `code` equal to `permission_denied` and a `detail` explaining the local-target restriction.

### Requirement 7: First-Run Setup Wizard

**User Story:** As a new Kali Dashboard user who just cloned the repository, I want a guided setup flow that walks me from a blank install to a working dashboard, so that I can get started without reading source code.

#### Acceptance Criteria

1. WHEN a user navigates to any Dashboard page and the Settings_Manager reports that the auth database has zero users, THE Dashboard SHALL redirect the request to `/setup.php`.
2. THE Setup_Wizard SHALL present the user with five sequential steps in this order: (1) Admin Account, (2) AI Provider, (3) Messaging Channel, (4) Optional Services, (5) Review & Finish.
3. THE Setup_Wizard SHALL render a progress indicator showing the current step number out of five.
4. WHEN the user submits the Admin Account step with a valid username and password, THE Setup_Wizard SHALL invoke the existing `createUser()` function and SHALL advance to the AI Provider step.
5. THE AI Provider step SHALL render a single AI_Provider_Config form for the provider the user selects, SHALL render a "Validate" button that triggers Provider_Probe and renders the Validator_Result inline without advancing, SHALL also invoke Provider_Probe on step submission and render the Validator_Result inline, and SHALL allow the user to advance regardless of probe outcome.
6. THE Messaging Channel step SHALL render a single Messaging_Channel_Config form for the channel the user selects, SHALL invoke Channel_Probe on submission, and SHALL allow the user to advance regardless of probe outcome but SHALL render the Validator_Result inline.
7. THE Optional Services step SHALL list every Service_Endpoint_Config with checkboxes preselected to "skip", and SHALL configure only those services the user explicitly chose to set up.
8. THE Setup_Wizard SHALL render a "Skip this step" button on every step except step 1 (Admin Account), and WHEN the user clicks it, THE Setup_Wizard SHALL advance to the next step without persisting any value from the current step.
9. WHEN the user completes the Review & Finish step, THE Setup_Wizard SHALL mark the Settings_Store key `setup.completed` to `true` with a UTC timestamp, and SHALL redirect the user to `/login.php`.
10. WHERE the Settings_Store key `setup.completed` is `true`, THE Setup_Wizard SHALL refuse to render any step beyond step 1 and SHALL redirect to `/login.php` if the user attempts to revisit `/setup.php`.
11. WHEN a user revisits `/setup.php` AND `setup.completed` is not `true` AND the auth database has at least one user, THE Setup_Wizard SHALL resume at the step indicated by `setup.last_step` (defaulting to step 2 if unset) rather than restarting at step 1.
12. WHEN a wizard step is submitted, THE Setup_Wizard SHALL allow the user to advance to the next step immediately upon persistence, with the corresponding probe running in parallel and its Validator_Result rendered on the destination step or via a non-blocking inline notification, so wizard navigation is never blocked by probe timeouts.

### Requirement 8: System Health Page

**User Story:** As a Kali Dashboard user troubleshooting a misbehaving feature, I want a single page that pings every configured service and shows me which ones are reachable, so that I can diagnose problems without reading PHP source.

#### Acceptance Criteria

1. THE Dashboard SHALL render the Health_Page at `workspace/dashboard/health.php`, accessible from the main navigation under the entry "🩺 Health".
2. THE Health_Page SHALL list one row for each enabled AI_Provider_Config, each enabled Messaging_Channel_Config, and each Service_Endpoint_Config that has a non-empty host or path.
3. WHEN the Health_Page renders, THE Health_Page SHALL invoke the corresponding probe (Provider_Probe, Channel_Probe, or Service_Probe) for every listed row in parallel and, after each probe completes, render its Validator_Result with a colored status dot: green for `ok: true`, yellow for `code` equal to `timeout`, red for any other failure code.
4. AFTER a probe for a given row completes, THE Health_Page SHALL render the measured `latency_ms` for that row and SHALL render the human-readable `detail` text for that row when its Validator_Result has `ok: false`.
5. THE Health_Page SHALL render a "Re-run all" button, and WHEN the user clicks the button, THE Health_Page SHALL re-invoke every probe in parallel and re-render every row's status dot, latency, and detail.
6. WHEN the Validator_Result `detail` field contains the literal value of any secret currently stored in Secrets_Store (matched by exact substring against each known secret value), THE Health_Page SHALL replace that substring with Masked_Secret_Display before rendering.
7. WHERE Agent_Browser_Path is configured, THE Health_Page SHALL include the version string returned by `agent-browser --version`. WHERE an Ollama provider is configured and reachable, THE Health_Page SHALL include the Ollama server version. WHERE SearXNG_Endpoint is configured and reachable, THE Health_Page SHALL include the SearXNG instance version.

### Requirement 9: Secret Handling and Masking

**User Story:** As a Kali Dashboard user concerned about credential exposure, I want every secret value masked in every UI and never written to logs or unmasked HTTP responses, so that a screen share, screenshot, or log file does not leak my keys.

#### Acceptance Criteria

1. THE Settings_Page, Setup_Wizard, and Health_Page SHALL render every stored secret value using Masked_Secret_Display.
2. WHEN any Dashboard endpoint returns the Settings_Manager configuration view in an HTTP response, THE Dashboard SHALL replace every secret value with Masked_Secret_Display before serializing the response body.
3. THE Settings_Manager SHALL NOT write any secret value to any file under `workspace/dashboard/`, to `error_log`, or to STDOUT.
4. WHEN the user submits a form whose api_key, credential, or password field equals the Masked_Secret_Display rendering of the previously stored value, THE Settings_Manager SHALL preserve the previously stored value rather than overwriting it with the masked string.
5. WHEN the user submits a form whose api_key, credential, or password field is empty AND the previously stored value was non-empty, THE Settings_Manager SHALL preserve the previously stored value rather than overwriting it with empty.
6. WHEN the user explicitly submits a form whose api_key, credential, or password field is the literal string `__CLEAR__`, THE Settings_Manager SHALL clear the stored value.
7. WHEN any UI displays a masked secret in a read-only context (no submission form), THE Settings_Manager SHALL NOT alter the stored value.

### Requirement 10: CSRF Protection on State-Changing Endpoints

**User Story:** As a Kali Dashboard user, I want every settings change protected from cross-site request forgery, so that a malicious page cannot rewrite my configuration by tricking my browser.

#### Acceptance Criteria

1. WHEN the Dashboard creates a new session, THE Dashboard SHALL generate a CSRF_Token of at least 32 random hex characters and store it in `$_SESSION['csrf_token']`.
2. THE Settings_Page, Setup_Wizard, and Health_Page SHALL include the CSRF_Token in every state-changing form (HTML form submissions and JSON `fetch` POST bodies).
3. WHEN the Dashboard receives a POST request to any endpoint introduced by this feature, THE Dashboard SHALL compare the submitted CSRF_Token to `$_SESSION['csrf_token']` using `hash_equals` and SHALL reject the request with HTTP 403 if they do not match.
4. THE existing endpoints `settings.php`, `setup.php`, and any other endpoint already in production are exempt from this requirement only until they are migrated, and the migration is in scope for this feature for endpoints that this feature directly modifies.

### Requirement 11: Migration of Existing Hardcoded Values

**User Story:** As a maintainer of the Kali Dashboard, I want every existing hardcoded service endpoint replaced with a Settings_Manager lookup, so that the codebase becomes publishable without per-fork patches.

#### Acceptance Criteria

1. WHEN a Dashboard module needs the SearXNG endpoint, THE module SHALL call the Settings_Manager and SHALL NOT contain the literal string `YOUR_HOST_IP:4002` or `YOUR_HOST_IP/4002`.
2. WHEN a Dashboard module needs the host Ollama endpoint, THE module SHALL call the Settings_Manager and SHALL NOT contain the literal string `YOUR_HOST_IP:11434` outside of `settings.example.json`.
3. WHEN a Dashboard module needs the embeddings host, THE module SHALL call the Settings_Manager and SHALL NOT contain a hardcoded embeddings host outside of `settings.example.json`.
4. WHEN a Dashboard module needs the ComfyUI endpoint, THE module SHALL call the Settings_Manager and SHALL NOT contain the literal string `YOUR_HOST_IP:8188` outside of `settings.example.json`.
5. WHEN a Dashboard module needs the Whisper ASR endpoint, THE module SHALL call the Settings_Manager and SHALL NOT contain the literal string `YOUR_HOST_IP:6000` outside of `settings.example.json`.
6. WHEN a Dashboard module needs the agent-browser binary, THE module SHALL call the Settings_Manager and SHALL NOT contain the literal string `/home/kali/.npm-global/bin/agent-browser` outside of `settings.example.json`.
7. WHEN a Dashboard module needs IMAP or SMTP credentials, THE module SHALL call the Settings_Manager and SHALL NOT contain any IMAP or SMTP host, username, or password as a string literal in source code.

### Requirement 12: Vow Safety Contract

**User Story:** As the maintainer of Kali's identity, I want this feature to never modify any Vow_Protected_File, so that personality, vow, and enforcement guarantees are preserved across this refactor.

#### Acceptance Criteria

1. THE Setup_Wizard SHALL NOT write to any Vow_Protected_File.
2. THE Settings_Manager SHALL NOT write to any Vow_Protected_File.
3. THE Health_Page SHALL NOT write to any Vow_Protected_File.
4. THE Provider_Probe, Channel_Probe, and Service_Probe SHALL NOT write to any Vow_Protected_File.
5. WHEN this feature is implemented, THE Dashboard repository SHOULD include an automated check (test or script) that asserts no file in this feature's diff modifies any Vow_Protected_File, and the absence of this check SHALL NOT block deployment.

### Requirement 13: SSRF and Local-Target Guard

**User Story:** As a Kali Dashboard user, I want probes to refuse arbitrary internal hosts when I haven't explicitly opted in, so that a malicious or careless input cannot make the Dashboard issue requests against my LAN.

#### Acceptance Criteria

1. THE Settings_Store SHALL include a key `security.allow_local_targets` of type boolean, defaulting to `true` for the laptop and self-hosted single-user use case.
2. THE Settings_Page SHALL render a "Security" sub-section under an existing tab (or a small dedicated card) containing a labeled toggle for `security.allow_local_targets` with explanatory text describing the Local_Target classes and the consequence of the toggle.
3. WHEN the user submits the security sub-section with a new value for `security.allow_local_targets`, THE Settings_Manager SHALL persist the value to the Settings_Store.
4. WHERE `security.allow_local_targets` is `false` AND a probe target is classified as a Local_Target, THE Provider_Probe, Channel_Probe, and Service_Probe SHALL refuse the request and SHALL return a Validator_Result with `code` equal to `permission_denied`.
5. WHERE `security.allow_local_targets` is `true`, THE Provider_Probe, Channel_Probe, and Service_Probe SHALL allow Local_Target requests subject to the existing network and timeout rules.
6. WHEN a probe is refused due to the local-target guard, THE Settings_Manager SHALL NOT log the target URL with credentials attached; only the bare host and port MAY be logged for diagnostics.
