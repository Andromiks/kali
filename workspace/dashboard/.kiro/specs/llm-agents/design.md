# Design Document: LLM Agents

## Overview

LLM Agents generalizes Kali's existing hardcoded 3-task-type router into a configurable, extensible agent layer. It sits between the lightweight task router (narrow, fast, model-specific) and the heavy OpenClaw sub-agent system (full agent sessions with memory/personality/tools).

The core idea: Kali dispatches well-defined, narrow tasks to small/fast Ollama models and gets structured results back — no agent session overhead, no memory context, no personality injection. Just a prompt template, an input, and a structured response.

### Key Architectural Decisions

1. **PHP-first with Python wrapper**: The core engine is PHP (matching the existing dashboard/task_router stack). A thin Python module wraps the CLI for OpenClaw tool integration.
2. **SQLite for queue and logs**: Reuses the existing SQLite pattern (like `kali_memory.db`, `kali_learning.db`) for the task queue and execution log.
3. **Template-driven prompts**: Small models (7B) need very precise instructions. Templates enforce structure and reduce hallucination.
4. **Generalize, don't replace**: The existing `task_router.php` stays intact. LLM Agents is a new layer that coexists alongside it.
5. **Sequential per-server execution**: Small models on Ollama can't handle concurrent requests well. Tasks queue per-server and execute one at a time.

## Architecture

```mermaid
graph TB
    subgraph Callers
        CLI["CLI<br/>llm_agent_call.php"]
        PY["Python Caller<br/>kali_llm_agents.py"]
        CHAT["chat.php<br/>(future integration)"]
        CRON["Cron Jobs"]
        TG["Telegram Handlers"]
    end

    subgraph "LLM Agents Engine (PHP)"
        DISP["Task Dispatcher<br/>llm_agents.php"]
        REG["Agent Registry<br/>settings.json → llm_agents key"]
        TPL["Template Engine<br/>llm_agent_templates/*.json"]
        QUEUE["Task Queue<br/>llm_agents.db → task_queue table"]
        LOG["Task Log<br/>llm_agents.db → task_log table"]
        FB["Fallback Handler"]
        CB["Callback Handler"]
    end

    subgraph "Ollama Servers"
        LOCAL["Local VM<br/>127.0.0.1:11434<br/>dolphin-phi, dolphin-mistral, llama2-uncensored"]
        HOST["Host PC<br/>YOUR_HOST_IP:11434<br/>qwen3-coder-next, qwen3-vl, minicpm-v4.5"]
    end

    subgraph "Existing (Unchanged)"
        TR["task_router.php<br/>screen_reading, coding, image_analysis"]
        TRCLI["task_model_call.php"]
    end

    CLI --> DISP
    PY --> CLI
    CHAT -.-> DISP
    CRON --> CLI
    TG --> CLI

    DISP --> REG
    DISP --> TPL
    DISP --> QUEUE
    DISP --> LOG
    DISP --> FB
    DISP --> LOCAL
    DISP --> HOST
    QUEUE --> CB

    TRCLI --> TR
    TR --> LOCAL
    TR --> HOST
```

### Execution Flow

**Synchronous mode:**
1. Caller invokes CLI or PHP function with agent type + input
2. Dispatcher loads agent config from registry, loads template
3. Template engine merges input into placeholders
4. Dispatcher checks model availability (cached per-request)
5. Dispatcher sends request to Ollama `/api/chat` endpoint
6. Waits for response (up to configured timeout, max 180s)
7. Returns structured Task_Result to caller
8. Logs execution to task_log

**Asynchronous mode:**
1. Caller invokes CLI with `--mode=async` and optional `--callback-file=<path>`
2. Dispatcher inserts task into task_queue (SQLite) with status=pending
3. Returns task ID immediately
4. Background queue processor (cron or daemon) picks up pending tasks
5. Executes task against Ollama (same as sync flow)
6. Updates task_queue status to completed/failed
7. Callback handler delivers result (writes JSON to callback file, or pushes via `kali_push.sh`)
8. Logs execution to task_log

## Components and Interfaces

### 1. Agent Registry (`settings.json` → `llm_agents` key)

Stores agent type configurations alongside existing settings. Separate from `task_models` to maintain backward compatibility.

```json
{
    "task_models": { /* existing, unchanged */ },
    "llm_agents": {
        "agents": {
            "summarize": {
                "model": "dolphin-mistral:7b",
                "source": "local",
                "enabled": true,
                "template": "summarize",
                "max_context": 4096,
                "timeout": 60
            },
            "classify": {
                "model": "dolphin-phi:latest",
                "source": "local",
                "enabled": true,
                "template": "classify",
                "max_context": 2048,
                "timeout": 30
            },
            "extract": {
                "model": "dolphin-mistral:7b",
                "source": "local",
                "enabled": true,
                "template": "extract",
                "max_context": 4096,
                "timeout": 60
            },
            "translate": {
                "model": "dolphin-mistral:7b",
                "source": "local",
                "enabled": true,
                "template": "translate",
                "max_context": 4096,
                "timeout": 60
            },
            "parse_json": {
                "model": "dolphin-phi:latest",
                "source": "local",
                "enabled": false,
                "template": "parse_json",
                "max_context": 2048,
                "timeout": 30
            },
            "analyze": {
                "model": "dolphin-mistral:7b",
                "source": "local",
                "enabled": true,
                "template": "analyze",
                "max_context": 4096,
                "timeout": 90
            }
        },
        "fallback_model": "dolphin-mistral:7b",
        "fallback_source": "local",
        "max_queue_depth": 50,
        "log_retention_days": 30
    }
}
```

**PHP Interface:**

```php
function getAgentConfig(string $agentType): ?array;
function getAllAgentConfigs(): array;
function isAgentEnabled(string $agentType): bool;
function getLLMAgentSettings(): array;
```

### 2. Template Engine (`llm_agent_templates/*.json`)

Each template is a JSON file defining the system prompt, user prompt template, and expected output format.

**Template file structure** (`llm_agent_templates/summarize.json`):

```json
{
    "name": "summarize",
    "description": "Summarize text into key points",
    "system_prompt": "You are a precise summarization assistant. Output ONLY the summary, no preamble or explanation.",
    "user_template": "Summarize the following text in {{max_points}} bullet points:\n\n{{input}}",
    "placeholders": {
        "input": {"required": true, "description": "The text to summarize"},
        "max_points": {"required": false, "default": "5", "description": "Maximum number of bullet points"}
    },
    "output_format": "bullet_points"
}
```

**PHP Interface:**

```php
function loadTemplate(string $templateName): ?array;
function listTemplates(): array;
function renderTemplate(array $template, array $vars): array;
// Returns: ['system_prompt' => '...', 'user_prompt' => '...']
```

**Built-in templates:**

| Template | Purpose | Key Placeholders |
|----------|---------|-----------------|
| `summarize` | Condense text to bullet points | `input`, `max_points` |
| `classify` | Categorize text into predefined categories | `input`, `categories` |
| `extract` | Pull structured data from unstructured text | `input`, `fields` |
| `translate` | Translate text between languages | `input`, `target_language` |
| `parse_json` | Extract JSON from messy text | `input`, `schema` |
| `analyze` | Quick analysis with specific focus | `input`, `focus` |

### 3. Task Dispatcher (`includes/llm_agents.php`)

The core dispatch engine. Handles both sync and async modes.

```php
/**
 * Dispatch a task to an LLM agent.
 *
 * @param string $agentType   Agent type name (e.g., "summarize")
 * @param string $input       Primary input text
 * @param array  $options     Optional: 'mode' (sync|async), 'template_vars' (array),
 *                            'callback_file' (string), 'source_channel' (string)
 * @return array Task_Result for sync, or ['task_id' => '...'] for async
 */
function dispatchAgentTask(string $agentType, string $input, array $options = []): array;

/**
 * Check model availability with per-request caching.
 */
function isAgentModelAvailable(string $model, string $source): bool;

/**
 * Wrap agent output in labeled markers for context enrichment.
 */
function enrichAgentResult(string $originalMessage, string $agentType, string $modelName, string $response): string;
```

**Task_Result structure:**

```php
[
    'success'      => true,
    'response'     => 'The summarized text...',
    'model'        => 'dolphin-mistral:7b',
    'agent_type'   => 'summarize',
    'tokens'       => 245,
    'duration'     => 3.2,
    'task_id'      => 'la_6a8b9c0d',
    'fallback_used' => false,
    'metadata'     => [
        'template'  => 'summarize',
        'source'    => 'local',
        'timestamp' => '2026-02-10T14:30:00+00:00'
    ]
]
```

### 4. Task Queue (`llm_agents.db` → `task_queue` table)

SQLite-backed queue for async tasks. Processes tasks sequentially per Ollama server.

**Schema:**

```sql
CREATE TABLE IF NOT EXISTS task_queue (
    id TEXT PRIMARY KEY,
    agent_type TEXT NOT NULL,
    input_text TEXT NOT NULL,
    template_vars TEXT,          -- JSON
    status TEXT NOT NULL DEFAULT 'pending',  -- pending, running, completed, failed
    target_server TEXT NOT NULL, -- 'local' or 'host'
    callback_type TEXT,          -- 'file' or 'push'
    callback_target TEXT,        -- file path or push session ID
    result TEXT,                 -- JSON Task_Result when completed
    created_at TEXT NOT NULL,
    started_at TEXT,
    completed_at TEXT,
    error TEXT
);

CREATE INDEX idx_queue_status ON task_queue(status);
CREATE INDEX idx_queue_server ON task_queue(target_server, status);
```

**Queue processor** (`llm_agent_queue_processor.php`):
- Runs as a cron job (every 30 seconds) or invoked after async task insertion
- Picks oldest pending task per server
- Executes against Ollama
- Updates status and delivers callback
- Marks stale running tasks (timeout + 30s) as failed

### 5. Task Log (`llm_agents.db` → `task_log` table)

**Schema:**

```sql
CREATE TABLE IF NOT EXISTS task_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id TEXT NOT NULL,
    agent_type TEXT NOT NULL,
    model TEXT NOT NULL,
    input_summary TEXT,          -- First 200 chars of input
    mode TEXT NOT NULL,          -- 'sync' or 'async'
    status TEXT NOT NULL,        -- 'success', 'failure', 'timeout'
    tokens INTEGER DEFAULT 0,
    duration REAL DEFAULT 0.0,
    source_channel TEXT,         -- 'cli', 'dashboard', 'telegram', 'cron', 'python'
    error TEXT,
    created_at TEXT NOT NULL
);

CREATE INDEX idx_log_created ON task_log(created_at);
CREATE INDEX idx_log_agent ON task_log(agent_type);
CREATE INDEX idx_log_status ON task_log(status);
```

**Auto-purge:** Records older than `log_retention_days` (default 30) are deleted on each queue processor run.

### 6. CLI Interface (`llm_agent_call.php`)

```
Usage:
  php llm_agent_call.php --type=summarize --input="Long text here..."
  php llm_agent_call.php --type=classify --input="Some text" --template-vars='{"categories":"spam,ham,promo"}'
  php llm_agent_call.php --type=translate --input="Hello world" --template-vars='{"target_language":"Italian"}'
  php llm_agent_call.php --type=summarize --input="..." --mode=async --callback-file=/tmp/result.json
  php llm_agent_call.php --list
  php llm_agent_call.php --templates
  php llm_agent_call.php --queue-status

  # Backward compatibility with existing task_model_call.php:
  php llm_agent_call.php --task=coding --prompt="Write a sort function"
```

**Output (sync):** JSON Task_Result to stdout, exit code 0/1.
**Output (async):** `{"task_id": "la_6a8b9c0d"}` to stdout, exit code 0.

### 7. Python Caller (`kali_llm_agents.py`)

Thin wrapper that shells out to the PHP CLI.

```python
import subprocess
import json
from typing import Optional

AGENT_CLI = "/home/kali/.openclaw/workspace/dashboard/llm_agent_call.php"

def dispatch_task(
    agent_type: str,
    input_text: str,
    mode: str = "sync",
    template_vars: Optional[dict] = None,
    callback_file: Optional[str] = None
) -> dict:
    """Dispatch a task to an LLM agent."""
    cmd = ["php", AGENT_CLI, f"--type={agent_type}", f"--input={input_text}", f"--mode={mode}"]
    if template_vars:
        cmd.append(f"--template-vars={json.dumps(template_vars)}")
    if callback_file:
        cmd.append(f"--callback-file={callback_file}")
    
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=200)
        return json.loads(result.stdout)
    except (subprocess.TimeoutExpired, json.JSONDecodeError, FileNotFoundError) as e:
        return {"success": False, "error": str(e)}

def list_agents() -> dict:
    """List all registered LLM agent types and their status."""
    cmd = ["php", AGENT_CLI, "--list"]
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=10)
        return json.loads(result.stdout)
    except Exception as e:
        return {"success": False, "error": str(e)}
```

### 8. Callback Handler

Delivers async task results back to the requesting context.

**File callback:** Writes the Task_Result JSON to the specified file path.

```php
function deliverFileCallback(string $filePath, array $taskResult): bool;
```

**Push callback:** Sends a formatted message via `kali_push.sh` to a dashboard session.

```php
function deliverPushCallback(string $sessionId, array $taskResult): bool;
```

### 9. Dashboard UI Integration

Added as a new section within the existing Settings page Models tab. Uses the same AJAX pattern as existing task model settings.

**API endpoints** (added to `settings.php`):

| Action | Description |
|--------|-------------|
| `save_agent` | Add/edit an agent type configuration |
| `delete_agent` | Remove an agent type |
| `toggle_agent` | Enable/disable an agent type |
| `check_agent_model` | Check if an agent's model is available |
| `get_agent_log` | Fetch recent task log entries |
| `get_queue_status` | Get current queue depth and stats |

### 10. Backward Compatibility Layer

The existing `task_model_call.php` CLI continues to work unchanged. The new `llm_agent_call.php` also accepts `--task=` arguments for the 3 legacy task types, routing them through the existing `task_router.php` functions.

```php
// In llm_agent_call.php:
if (isset($options['task'])) {
    // Legacy mode — route through existing task_router.php
    require_once __DIR__ . '/includes/task_router.php';
    $result = callTaskModel($options['task'], $options['prompt'] ?? '', $callOptions);
    echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    exit($result['success'] ? 0 : 1);
}
```

## Data Models

### Agent Configuration

```
AgentConfig {
    name: string           // Unique agent type name (e.g., "summarize")
    model: string          // Ollama model name (e.g., "dolphin-mistral:7b")
    source: "local"|"host" // Which Ollama server
    enabled: boolean       // Whether this agent is active
    template: string       // Template name (maps to llm_agent_templates/{name}.json)
    max_context: integer   // Max context window for this agent (default 4096)
    timeout: integer       // Max seconds to wait for response (default 60)
}
```

### Task Request

```
TaskRequest {
    agent_type: string               // Which agent to use
    input: string                    // Primary input text
    mode: "sync"|"async"             // Execution mode
    template_vars: map<string,string> // Additional template placeholder values
    callback_file: string?           // File path for async result delivery
    callback_push_session: string?   // Dashboard session ID for push delivery
    source_channel: string           // Where the request originated
}
```

### Task Result

```
TaskResult {
    success: boolean
    response: string          // Model's response text
    model: string             // Model that was used
    agent_type: string        // Agent type that handled it
    tokens: integer           // Token count from Ollama
    duration: float           // Seconds elapsed
    task_id: string           // Unique task identifier
    fallback_used: boolean    // Whether fallback model was used
    error: string?            // Error message if success=false
    metadata: {
        template: string
        source: string
        timestamp: string
    }
}
```

### Task Template

```
TaskTemplate {
    name: string
    description: string
    system_prompt: string
    user_template: string                    // Contains {{placeholder}} markers
    placeholders: map<string, {
        required: boolean
        default: string?
        description: string
    }>
    output_format: string                    // Hint for expected output shape
}
```

### Queue Entry

```
QueueEntry {
    id: string               // Unique task ID (e.g., "la_6a8b9c0d")
    agent_type: string
    input_text: string
    template_vars: string    // JSON-encoded
    status: "pending"|"running"|"completed"|"failed"
    target_server: "local"|"host"
    callback_type: "file"|"push"|null
    callback_target: string?
    result: string?          // JSON-encoded TaskResult
    created_at: string       // ISO 8601
    started_at: string?
    completed_at: string?
    error: string?
}
```


## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Agent configuration round-trip

*For any* valid agent configuration (with non-empty name, valid model, source in {local, host}, boolean enabled, valid template name, positive max_context, and positive timeout), saving it to settings.json and loading it back SHALL produce an equivalent configuration with all fields preserved.

**Validates: Requirements 1.1**

### Property 2: Agent registration validation

*For any* agent type registration attempt, the registry SHALL accept the configuration if and only if the model name is non-empty and the source is either "local" or "host". All other combinations SHALL be rejected with a validation error.

**Validates: Requirements 1.2**

### Property 3: Disabled agent rejection

*For any* agent type with enabled=false, dispatching a task to that agent type SHALL return a Task_Result with success=false and an error message containing the agent type name and the word "disabled".

**Validates: Requirements 1.3**

### Property 4: Unknown agent type rejection

*For any* string that does not match a registered agent type name, dispatching a task with that agent type SHALL return a Task_Result with success=false and a descriptive error message.

**Validates: Requirements 2.2**

### Property 5: Template placeholder rendering

*For any* task template with N declared placeholders and a task request providing values for all N placeholders, rendering the template SHALL produce a user prompt containing none of the `{{placeholder}}` markers and containing all of the provided values.

**Validates: Requirements 2.3**

### Property 6: Template placeholder validation

*For any* task template with required placeholders and a task request missing one or more required placeholder values, the template system SHALL return an error that lists exactly the set of missing placeholder names.

**Validates: Requirements 3.2, 3.3**

### Property 7: Missing template rejection

*For any* agent type that references a template name not present in the `llm_agent_templates/` directory, loading the template SHALL return an error identifying the missing template name.

**Validates: Requirements 3.5**

### Property 8: Task result structure completeness

*For any* dispatched task (whether successful or failed), the returned Task_Result SHALL contain the fields: agent_type, model (non-empty string for success, may be empty for config errors), tokens (integer >= 0), and duration (float >= 0).

**Validates: Requirements 2.4**

### Property 9: Fallback model activation

*For any* agent type whose assigned model is marked unavailable and whose fallback model is marked available, dispatching a task SHALL use the fallback model and set `fallback_used=true` in the Task_Result.

**Validates: Requirements 2.5**

### Property 10: Async dispatch returns task ID and queues correctly

*For any* async task dispatch with a valid agent type, the dispatcher SHALL return a task ID, and the task_queue table SHALL contain an entry with that ID, the correct agent_type, status="pending", and all callback configuration fields matching the request.

**Validates: Requirements 5.1, 5.2**

### Property 11: Queue FIFO ordering per server

*For any* sequence of N async tasks targeting the same Ollama server, the queue processor SHALL pick them up in insertion order (FIFO). The started_at timestamp of task K+1 SHALL be >= the completed_at timestamp of task K.

**Validates: Requirements 5.5**

### Property 12: Queue server independence

*For any* two async tasks targeting different Ollama servers (local vs host), the queue processor SHALL be able to process them independently — neither task blocks the other.

**Validates: Requirements 5.6**

### Property 13: CLI argument parsing round-trip

*For any* valid combination of CLI arguments (--type, --input, --mode, --template-vars as valid JSON), the CLI SHALL parse them into a TaskRequest with matching field values, and the sync output SHALL be valid JSON parseable as a Task_Result.

**Validates: Requirements 6.1, 6.2**

### Property 14: Task log completeness

*For any* dispatched task (sync or async), the task_log table SHALL contain a record with non-null values for: task_id, agent_type, model, mode, status, and created_at. The input_summary SHALL be at most 200 characters.

**Validates: Requirements 8.1**

### Property 15: Task log filtering

*For any* set of log entries and a filter query specifying agent_type, status, or time range, the returned results SHALL contain only entries matching all specified filter criteria, and SHALL return at most 100 records.

**Validates: Requirements 8.3**

### Property 16: Task log retention

*For any* task log record with created_at older than the configured retention period (default 30 days), the purge operation SHALL remove that record. Records within the retention period SHALL be preserved.

**Validates: Requirements 8.4**

### Property 17: Queue depth enforcement

*For any* task queue at maximum configured depth (default 50 pending tasks), attempting to insert a new async task SHALL be rejected with an error. The queue depth SHALL not exceed the configured maximum.

**Validates: Requirements 12.1**

### Property 18: Stale task timeout detection

*For any* task in "running" status whose started_at timestamp is older than (configured timeout + 30 seconds) ago, the queue processor SHALL mark it as "failed" with a timeout error.

**Validates: Requirements 12.3**

### Property 19: Queue status accuracy

*For any* state of the task_queue table, the status endpoint SHALL return queue_depth equal to the count of pending tasks, running_count equal to the count of running tasks, and completed_last_hour equal to the count of tasks completed within the last 60 minutes.

**Validates: Requirements 12.4**

### Property 20: Agent result enrichment format

*For any* original message, agent type name, model name, and response text, `enrichAgentResult()` SHALL produce a string matching the pattern `[LLM Agent: {type} by {model}]\n{response}\n[End LLM Agent: {type}]\n\n{original}`, and this pattern SHALL be structurally consistent with the existing `enrichMessage()` output (both use `[Label by model]\n...\n[End Label]\n\n{original}`).

**Validates: Requirements 13.1, 13.3**

### Property 21: Backward compatibility — settings isolation

*For any* sequence of LLM Agent operations (add, edit, delete, toggle agents), the `task_models` key in settings.json SHALL remain unchanged from its state before the operations.

**Validates: Requirements 11.1, 11.3**

### Property 22: Model availability caching

*For any* sequence of N availability checks for the same model and server within a single PHP request, the system SHALL make exactly 1 HTTP call to the Ollama `/api/tags` endpoint (not N calls).

**Validates: Requirements 10.3**

## Error Handling

### Model Unavailability

1. **Primary model down**: Dispatcher checks `/api/tags` before sending. If model not listed, tries fallback model.
2. **Fallback model down**: Returns `success=false` with error listing both models tried.
3. **Ollama server unreachable**: cURL connect timeout of 5 seconds. Returns failure without hanging.
4. **Server returns non-200**: Logs error, returns `success=false` with HTTP status code in error message.

### Template Errors

1. **Missing template file**: Returns error identifying the template name. Does not fall back to a default template.
2. **Missing required placeholder**: Returns error listing all missing placeholder names.
3. **Malformed template JSON**: Returns error with JSON parse failure details.

### Queue Errors

1. **Queue full**: Returns error with current queue depth and configured maximum.
2. **Stale running tasks**: Queue processor marks as failed after timeout + 30s grace period.
3. **Callback delivery failure**: Logs the failure but does not retry. Task result is still stored in queue.
4. **Database locked**: SQLite WAL mode enabled. Retries with exponential backoff (3 attempts, 100ms/200ms/400ms).

### Settings Errors

1. **Missing settings.json**: Returns empty agent config. Does not create the file.
2. **Malformed JSON**: Logs warning, returns empty config. Does not overwrite the file.
3. **Concurrent writes**: PHP `flock()` used for atomic settings.json updates.

### CLI Errors

1. **Invalid arguments**: Prints usage to stderr, exits with code 1.
2. **PHP execution failure** (Python caller): Returns `{"success": false, "error": "..."}` with subprocess error details.

## Testing Strategy

### Property-Based Testing

Use **PHPUnit** with a property-based testing library (**Eris** — PHP QuickCheck-style library) for PHP components. Use **Hypothesis** for the Python caller module.

Each property test runs a minimum of 100 iterations with randomly generated inputs.

**PHP property tests** (`tests/LLMAgentsPropertyTest.php`):
- Properties 1-9, 14-22: Core PHP engine logic
- Tag format: `Feature: llm-agents, Property N: {property_text}`

**Python property tests** (`tests/test_llm_agents_properties.py`):
- Python caller validation (if applicable)

### Unit Testing

Unit tests complement property tests by covering:
- Specific examples for each built-in template (summarize, classify, extract, translate, parse_json, analyze)
- Edge cases: empty input, very long input (>max_context), special characters in placeholders
- Backward compatibility: existing `task_model_call.php --task=coding` still works
- Dashboard API endpoints: save_agent, toggle_agent, delete_agent
- Queue processor: specific scenarios with known task sequences

### Integration Testing

Integration tests require running Ollama instances and cover:
- End-to-end sync dispatch: CLI → Dispatcher → Ollama → Result
- End-to-end async dispatch: CLI → Queue → Processor → Callback
- Dashboard UI: add agent, dispatch task, view log
- Python caller: dispatch_task() with real Ollama

### Test Organization

```
workspace/dashboard/tests/
├── LLMAgentsPropertyTest.php      # Property-based tests (Eris)
├── LLMAgentsUnitTest.php          # Unit tests (PHPUnit)
├── LLMAgentsIntegrationTest.php   # Integration tests (PHPUnit)
├── TemplateEngineTest.php         # Template-specific tests
├── TaskQueueTest.php              # Queue-specific tests
└── test_llm_agents_properties.py  # Python property tests (Hypothesis)
```