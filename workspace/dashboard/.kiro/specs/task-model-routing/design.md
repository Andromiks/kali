# Design Document: Task Model Routing

## Overview

Task Model Routing adds a routing layer between incoming requests and Ollama model calls. Instead of every task going to the Default Model via OpenClaw, the system checks a per-task-type configuration to decide which model (and which Ollama server) should handle the request. The three task types are: screen reading (screenshot analysis), coding, and image analysis.

The design extends the existing vision sidecar pattern in `chat.php` into a generalized routing engine. The routing engine is a standalone PHP include (`includes/task_router.php`) that any entry point can use. The Settings page gets a new "Task Models" section in the Models tab with three collapsible panels — one per task slot.

### Key Design Decisions

1. **Routing engine as a PHP include, not a service** — Keeps it simple. No new daemons, no new APIs. Any PHP file can `require_once 'includes/task_router.php'` and call `getModelForTask()`.

2. **Availability check is synchronous with short timeout** — The `/api/tags` call to Ollama is fast (sub-100ms typically). A 5-second timeout with fallback to default model keeps things responsive.

3. **Coding model uses a "command delegation" pattern** — The main model (via OpenClaw) receives a system prompt instructing it to delegate coding tasks to the coding model. The routing engine provides a helper function that sends a prompt to the coding model and returns the response. The main model's bridge script is NOT modified — instead, a PHP helper is called from `chat.php` when coding intent is detected.

4. **Image analysis slot replaces the legacy vision config** — When `task_models.image_analysis` exists, it takes precedence over the old `vision` key. When absent, the old `vision` key is still read for backward compatibility.

5. **Availability is cached per-request** — The model list from `/api/tags` is fetched once per PHP request and reused. No persistent cache needed since these are short-lived requests.

## Architecture

```mermaid
graph TD
    subgraph "Entry Points"
        CHAT[chat.php]
        API[ai_chat_api.php]
        CRON[cron.php]
    end

    subgraph "Routing Layer"
        TR[task_router.php]
        TR -->|reads| SJ[settings.json]
        TR -->|checks availability| OL_LOCAL[Ollama Local<br/>127.0.0.1:11434]
        TR -->|checks availability| OL_HOST[Ollama Host<br/>YOUR_HOST_IP:11434]
    end

    subgraph "Task Execution"
        SCREEN[Screen Reading<br/>Vision Model]
        CODE[Coding<br/>Coding Model]
        IMAGE[Image Analysis<br/>Vision Model]
        DEFAULT[Default Model<br/>via OpenClaw]
    end

    CHAT --> TR
    API --> TR
    CRON --> TR

    TR -->|screen_reading| SCREEN
    TR -->|coding| CODE
    TR -->|image_analysis| IMAGE
    TR -->|fallback| DEFAULT
```

```mermaid
sequenceDiagram
    participant User
    participant Chat as chat.php
    participant Router as task_router.php
    participant Ollama as Ollama Server
    participant OC as OpenClaw Bridge

    User->>Chat: Send message with image
    Chat->>Router: getModelForTask('image_analysis')
    Router->>Router: Read settings.json
    Router->>Ollama: GET /api/tags (check availability)
    Ollama-->>Router: Model list
    Router-->>Chat: {model, host, isTaskModel: true}
    Chat->>Ollama: POST /api/chat (image + prompt)
    Ollama-->>Chat: Vision description
    Chat->>OC: Enriched message with vision description
    OC-->>Chat: Main model response
    Chat-->>User: Response
```

## Components and Interfaces

### 1. `includes/task_router.php` — Routing Engine

The core component. Stateless, reads from `settings.json` on each call.

```php
/**
 * Get the appropriate model configuration for a task type.
 *
 * @param string $taskType One of: 'screen_reading', 'coding', 'image_analysis'
 * @return array{
 *   model: string,        // Model name (e.g., 'openbmb/minicpm-v4.5')
 *   host: string,         // Full Ollama URL (e.g., 'http://YOUR_HOST_IP:11434')
 *   isTaskModel: bool,    // true if using task-specific model, false if fallback
 *   source: string        // 'local' or 'host'
 * }
 */
function getModelForTask(string $taskType): array

/**
 * Check if a model is available on an Ollama server.
 *
 * @param string $model Model name to check
 * @param string $host Ollama server URL
 * @return bool
 */
function isModelAvailable(string $model, string $host): bool

/**
 * Send a prompt to a task-specific model and return the response.
 * Used for coding model delegation and screen reading.
 *
 * @param string $taskType The task type to route to
 * @param string $prompt The prompt to send
 * @param array $options Optional: images (base64), num_ctx, stream
 * @return array{success: bool, response: string, model: string, tokens: int, duration: float}
 */
function callTaskModel(string $taskType, string $prompt, array $options = []): array

/**
 * Get all task slot configurations (for Settings page rendering).
 *
 * @return array<string, array{model: string, source: string, enabled: bool}>
 */
function getTaskModelSlots(): array
```

### 2. `settings.php` — New POST Handlers

Two new actions added to the existing POST handler block:

- `save_task_model` — Saves a single task slot configuration to `settings.json`
- `check_task_model` — Checks if a specific model is available on a specific Ollama server (for the UI availability indicator)

### 3. `settings.php` — Task Models UI Section

A new section within the existing Models tab (`tab-models`), placed below the server grid. Three collapsible panels, one per task type. Each panel contains:

- Enable/disable toggle (reuses existing `.toggle` CSS class)
- Source selector dropdown (Local VM / Host PC)
- Model name selector dropdown (populated via AJAX from the selected source)
- Availability indicator dot (green/red/gray)
- Save button per panel

### 4. `chat.php` — Modified Vision Sidecar

The existing vision sidecar block (lines ~128–210) is replaced with a call to `getModelForTask('image_analysis')` and `callTaskModel('image_analysis', ...)`. The fallback logic is handled inside the routing engine.

### 5. `chat.php` — Coding Model Integration

A new block before the OpenClaw bridge call that detects coding intent in the user's message. When detected and the coding slot is enabled:

1. Calls `callTaskModel('coding', $message)` to get the coding model's response
2. Injects the coding response into the message context (similar to vision sidecar pattern): `[Coding Analysis by {model}]\n{response}\n[End Coding Analysis]`
3. Sends the enriched message to OpenClaw as normal

Coding intent detection uses keyword matching on the message: presence of code blocks (triple backticks), or explicit keywords like "write code", "debug", "fix this code", "implement", "refactor", etc. This is a simple heuristic — not ML-based classification.

## Data Models

### settings.json — New `task_models` Key

```json
{
    "task_models": {
        "screen_reading": {
            "model": "openbmb/minicpm-v4.5",
            "source": "host",
            "enabled": true
        },
        "coding": {
            "model": "qwen3-coder-next",
            "source": "host",
            "enabled": false
        },
        "image_analysis": {
            "model": "qwen3-vl:8b",
            "source": "host",
            "enabled": true
        }
    }
}
```

### `getModelForTask()` Return Value

```php
[
    'model' => 'qwen3-vl:8b',           // Model name for Ollama
    'host' => 'http://YOUR_HOST_IP:11434', // Ollama server URL
    'isTaskModel' => true,                // Whether this is a task-specific model
    'source' => 'host'                    // 'local' or 'host'
]
```

### `callTaskModel()` Return Value

```php
[
    'success' => true,
    'response' => 'The screenshot shows a terminal window with...',
    'model' => 'openbmb/minicpm-v4.5',
    'tokens' => 342,
    'duration' => 4.2
]
```

### Backward Compatibility

When `task_models.image_analysis` is absent, the routing engine reads the legacy `vision` key:

```php
// Inside getModelForTask('image_analysis'):
if (!isset($settings['task_models']['image_analysis'])) {
    // Fall back to legacy vision config
    $vision = $settings['vision'] ?? [];
    if (!empty($vision['model'])) {
        return [
            'model' => $vision['model'],
            'host' => ($vision['source'] === 'local') ? LOCAL_OLLAMA : HOST_OLLAMA,
            'isTaskModel' => true,
            'source' => $vision['source'] ?? 'host'
        ];
    }
}
```


## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Task slot configuration round-trip

*For any* valid task slot configuration (random model name, random source in {local, host}, random enabled boolean), saving it to the Settings_Store and then reading it back via `getTaskModelSlots()` should produce an equivalent configuration with the same model, source, and enabled values.

**Validates: Requirements 1.1, 1.2**

### Property 2: Routing returns task model when enabled and available

*For any* task type in {screen_reading, coding, image_analysis}, and any task slot configuration where `enabled` is true, and any available-models list that contains the configured model name, calling `getModelForTask($taskType)` should return the configured task-specific model name, the correct Ollama host URL for the configured source, and `isTaskModel` set to true.

**Validates: Requirements 4.1, 5.1, 7.1, 7.2**

### Property 3: Routing falls back to default when disabled or unavailable

*For any* task type in {screen_reading, coding, image_analysis}, if the task slot is disabled OR the configured model is not in the available-models list, calling `getModelForTask($taskType)` should return the Default_Model with `isTaskModel` set to false.

**Validates: Requirements 3.2, 4.3, 4.4, 5.3, 5.4, 6.2, 6.4**

### Property 4: Message enrichment preserves task model output

*For any* non-empty task model response string and any task type label, the enriched message produced by wrapping the response should contain the original response text verbatim, be wrapped in identifiable start/end markers that include the model name, and preserve the original user message after the markers.

**Validates: Requirements 4.2, 5.2**

### Property 5: Image analysis backward compatibility precedence

*For any* settings configuration: if `task_models.image_analysis` is present and enabled, the routing engine should use it regardless of what the legacy `vision` key contains. If `task_models.image_analysis` is absent but the legacy `vision` key has a model configured, the routing engine should use the legacy vision configuration. If both are absent, the routing engine should return the Default_Model.

**Validates: Requirements 6.1, 6.3**

## Error Handling

| Scenario | Behavior |
|---|---|
| Ollama server unreachable (timeout > 5s) | `getModelForTask()` returns Default_Model, logs warning via `error_log()` |
| Configured model not in `/api/tags` response | `getModelForTask()` returns Default_Model, logs warning |
| `task_models` key missing from settings.json | All slots treated as disabled, Default_Model used for everything |
| Invalid task type passed to `getModelForTask()` | Returns Default_Model with `isTaskModel: false` |
| `callTaskModel()` gets HTTP error from Ollama | Returns `['success' => false, 'response' => error message]` |
| `callTaskModel()` gets malformed JSON from Ollama | Returns `['success' => false, 'response' => 'Unexpected response']` |
| Settings save with invalid model name (non-alphanumeric) | Server rejects with validation error, returns JSON error response |
| Settings save with invalid source value | Server clamps to 'host' as default |

## Testing Strategy

### Property-Based Testing

Use **PHPUnit** with a custom property-testing helper that runs each property 100+ times with randomized inputs. PHP does not have a mature PBT library like QuickCheck, so we use a lightweight approach: a `forAll` helper function that generates random inputs and asserts the property holds for each.

Each property test must be tagged with a comment referencing the design property:

```php
// Feature: task-model-routing, Property 1: Task slot configuration round-trip
// Validates: Requirements 1.1, 1.2
```

**Property tests to implement:**
1. Round-trip save/load of task slot configurations (Property 1)
2. Routing returns task model when enabled + available (Property 2)
3. Routing falls back when disabled or unavailable (Property 3)
4. Message enrichment preserves content (Property 4)
5. Image analysis backward compatibility precedence (Property 5)

Minimum 100 iterations per property test.

### Unit Tests

Unit tests complement property tests by covering specific examples and edge cases:

- Saving a task slot with empty model name
- Loading settings when `settings.json` doesn't exist
- Availability check when Ollama returns empty model list
- Availability check when Ollama returns malformed JSON
- `getModelForTask()` with an unknown task type string
- Coding intent detection: messages with code blocks, messages with "debug" keyword, messages with no coding signals
- Legacy vision config migration path (vision key present, task_models absent)

### Test File Structure

```
workspace/dashboard/tests/
├── TaskRouterTest.php          # Property tests + unit tests for includes/task_router.php
├── TaskModelSettingsTest.php   # Unit tests for save/load POST handlers
└── helpers/
    └── PropertyTestHelper.php  # forAll() helper for property-based testing
```
