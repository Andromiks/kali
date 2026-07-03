# Requirements Document — LLM Agents

## Introduction

LLM Agents is a generalized lightweight worker layer for the Kali AI agent system. It fills the gap between the current hardcoded 3-task-type router (`task_router.php`) and the heavy full OpenClaw sub-agent system. The system allows Kali to dispatch well-defined, narrow tasks (summarization, classification, text extraction, translation, data parsing, quick analysis) to small/fast Ollama models running on the local VM or Host PC, and receive structured results back — without the overhead of spawning full OpenClaw agent sessions. It generalizes the existing task routing pattern into a configurable, extensible system that works from any channel (dashboard chat, Telegram, cron jobs, CLI) and supports both synchronous and asynchronous execution modes.

## Glossary

- **LLM_Agent_Pool**: The central PHP service that manages agent type registration, task dispatching, queue management, and result collection
- **Agent_Type**: A named category of work (e.g., "summarize", "classify", "extract", "translate") with an assigned Ollama model, prompt template, and configuration
- **Task_Dispatcher**: The component that accepts task requests, validates them, selects the appropriate agent type and model, and routes the task for execution
- **Task_Template**: A predefined prompt template for an agent type that includes placeholders for task-specific input, system instructions, and output format expectations
- **Task_Request**: A structured object containing the agent type, input data, template parameters, execution mode, and optional callback information
- **Task_Result**: A structured object containing the success status, model response, model name, token count, duration, and metadata
- **Task_Queue**: An SQLite-backed queue that holds pending asynchronous tasks and tracks their execution status
- **Callback_Handler**: The component that delivers async task results back to the requesting context via file output, push notification, or webhook
- **Agent_Registry**: The configuration store (in settings.json) that holds all registered agent types, their model assignments, and enabled/disabled status
- **Ollama_Server**: An Ollama instance running on either the local VM (127.0.0.1:11434) or Host PC (YOUR_HOST_IP:11434)
- **Python_Caller**: A Python module that allows Kali to dispatch agent tasks from within OpenClaw tools and Python scripts
- **Task_Log**: An SQLite table that records all agent task executions for monitoring and debugging
- **Fallback_Model**: The default model used when an agent type's assigned model is unavailable

## Requirements

### Requirement 1: Agent Type Registry

**User Story:** As a system administrator, I want to register and configure agent types with assigned models, so that the system can route different kinds of tasks to appropriate specialized models.

#### Acceptance Criteria

1. THE Agent_Registry SHALL store agent type configurations in the `llm_agents` key of `settings.json`, with each entry containing: name, model, source (local/host), enabled flag, prompt template reference, max context size, and timeout
2. WHEN a new agent type is registered via the dashboard, THE Agent_Registry SHALL validate that the model name is non-empty and the source is either "local" or "host"
3. WHEN an agent type is disabled, THE Task_Dispatcher SHALL skip that agent type and return an error indicating the agent type is disabled
4. THE Agent_Registry SHALL support a minimum of 20 concurrent agent type definitions
5. WHEN the settings file is missing or malformed, THE Agent_Registry SHALL return default empty configuration without crashing

### Requirement 2: Task Dispatching

**User Story:** As the Kali agent, I want to dispatch tasks to LLM agents by specifying an agent type and input, so that I can offload narrow tasks to specialized small models.

#### Acceptance Criteria

1. WHEN a task request is submitted with a valid agent type, THE Task_Dispatcher SHALL resolve the assigned model and Ollama server, construct the prompt from the task template and input, and send the request to the Ollama `/api/chat` endpoint
2. WHEN a task request specifies an agent type that does not exist in the Agent_Registry, THE Task_Dispatcher SHALL return a Task_Result with success=false and a descriptive error message
3. WHEN a task request is submitted, THE Task_Dispatcher SHALL merge the task input into the agent type's Task_Template placeholders before sending to the model
4. THE Task_Dispatcher SHALL include the agent type name, model name, token count, and duration in every Task_Result
5. WHEN the assigned model for an agent type is unavailable, THE Task_Dispatcher SHALL attempt to use the Fallback_Model before returning a failure result
6. WHEN both the assigned model and Fallback_Model are unavailable, THE Task_Dispatcher SHALL return a Task_Result with success=false and an error describing which models were tried

### Requirement 3: Task Templates

**User Story:** As a system administrator, I want to define reusable prompt templates for agent types, so that small models receive well-structured, narrow instructions that maximize their effectiveness.

#### Acceptance Criteria

1. THE Task_Template system SHALL store templates as JSON files in a `llm_agent_templates/` directory, each containing: a system prompt, a user prompt template with `{{placeholder}}` variables, and an expected output format description
2. WHEN a Task_Template is loaded, THE Task_Template system SHALL validate that all declared placeholders have corresponding values in the task request
3. IF a task request is missing a required placeholder value, THEN THE Task_Template system SHALL return an error listing the missing placeholders
4. THE Task_Template system SHALL ship with built-in templates for: summarize, classify, extract, translate, parse_json, and analyze
5. WHEN an agent type references a template that does not exist, THE Task_Template system SHALL return an error identifying the missing template

### Requirement 4: Synchronous Execution

**User Story:** As the Kali agent, I want to dispatch a task and wait for the result inline, so that I can use LLM agent output in my current reasoning flow.

#### Acceptance Criteria

1. WHEN a task is dispatched in synchronous mode, THE Task_Dispatcher SHALL block until the Ollama model returns a response or the configured timeout is reached
2. WHEN a synchronous task exceeds the configured timeout, THE Task_Dispatcher SHALL abort the request and return a Task_Result with success=false and a timeout error
3. THE Task_Dispatcher SHALL enforce a maximum synchronous timeout of 180 seconds per task
4. WHEN a synchronous task completes, THE Task_Dispatcher SHALL return the Task_Result directly to the caller

### Requirement 5: Asynchronous Execution

**User Story:** As the Kali agent, I want to fire off a task and continue working while the LLM agent processes it, so that I can handle multiple tasks without blocking.

#### Acceptance Criteria

1. WHEN a task is dispatched in asynchronous mode, THE Task_Dispatcher SHALL insert the task into the Task_Queue and return a task ID immediately
2. WHEN an async task is queued, THE Task_Queue SHALL store the task request, status (pending/running/completed/failed), creation timestamp, and callback configuration
3. WHEN an async task completes, THE Callback_Handler SHALL deliver the result using the method specified in the task request: file output (write JSON to a specified path), or push notification (via `kali_push.sh`)
4. WHEN an async task fails, THE Callback_Handler SHALL deliver the failure result using the same callback method, including the error description
5. THE Task_Queue SHALL process queued tasks sequentially per Ollama server to avoid overloading a single server with concurrent requests
6. WHEN the Task_Queue contains tasks targeting different Ollama servers, THE Task_Queue SHALL process tasks for each server independently and concurrently

### Requirement 6: CLI Interface

**User Story:** As the Kali agent or a system administrator, I want to dispatch LLM agent tasks from the command line, so that agents are accessible from any context (cron, Telegram handlers, OpenClaw tools, scripts).

#### Acceptance Criteria

1. THE CLI Interface SHALL accept arguments: `--type=<agent_type>`, `--input=<text>`, `--mode=<sync|async>`, `--callback-file=<path>`, and `--template-vars=<json>`
2. WHEN invoked in sync mode, THE CLI Interface SHALL output the Task_Result as JSON to stdout and exit with code 0 on success or 1 on failure
3. WHEN invoked in async mode, THE CLI Interface SHALL output a JSON object containing the task ID and exit immediately with code 0
4. WHEN invoked with `--list`, THE CLI Interface SHALL display all registered agent types with their model, source, enabled status, and model availability
5. WHEN invoked with `--templates`, THE CLI Interface SHALL list all available task templates with their placeholder variables
6. THE CLI Interface SHALL be backward-compatible with the existing `task_model_call.php` by continuing to support `--task=<screen_reading|coding|image_analysis>` arguments, routing them through the existing task router

### Requirement 7: Python Caller Module

**User Story:** As the Kali agent running within OpenClaw, I want to dispatch LLM agent tasks from Python, so that I can use agents from within OpenClaw tools and Python scripts.

#### Acceptance Criteria

1. THE Python_Caller SHALL provide a `dispatch_task(agent_type, input_text, mode="sync", template_vars=None, callback_file=None)` function that invokes the PHP CLI and returns a parsed Task_Result dictionary
2. WHEN called in sync mode, THE Python_Caller SHALL block until the PHP CLI returns and parse the JSON output into a Python dictionary
3. WHEN called in async mode, THE Python_Caller SHALL return the task ID immediately after the PHP CLI exits
4. IF the PHP CLI process fails to execute, THEN THE Python_Caller SHALL return a dictionary with success=False and an error message describing the failure
5. THE Python_Caller SHALL provide a `list_agents()` function that returns the current agent type configurations

### Requirement 8: Task Logging and Monitoring

**User Story:** As a system administrator, I want to see what LLM agent tasks have been executed, their results, and performance metrics, so that I can monitor system health and debug issues.

#### Acceptance Criteria

1. WHEN a task is dispatched, THE Task_Log SHALL record: task ID, agent type, model used, input summary (first 200 characters), execution mode, status, token count, duration, timestamp, and source channel
2. THE Task_Log SHALL store records in an SQLite database at `workspace/dashboard/llm_agents.db`
3. WHEN the dashboard monitoring endpoint is queried, THE Task_Log SHALL return the most recent 100 task records with filtering by agent type, status, and time range
4. THE Task_Log SHALL retain records for 30 days and automatically purge older entries

### Requirement 9: Dashboard Configuration UI

**User Story:** As a system administrator, I want to manage LLM agent types, assign models, and monitor agent activity from the dashboard, so that I can configure the system without editing files manually.

#### Acceptance Criteria

1. THE Dashboard SHALL provide an "LLM Agents" section within the existing Settings page Models tab that displays all registered agent types with their model, source, enabled status, and availability
2. WHEN an administrator adds a new agent type, THE Dashboard SHALL present a form with fields for: name, model, source, template, max context size, timeout, and enabled flag
3. WHEN an administrator edits an agent type, THE Dashboard SHALL save the updated configuration to settings.json immediately
4. WHEN an administrator toggles an agent type's enabled flag, THE Dashboard SHALL update settings.json and reflect the change without page reload
5. THE Dashboard SHALL display an agent activity log showing recent task executions with status, duration, and model used

### Requirement 10: Model Availability and Fallback

**User Story:** As the Kali agent, I want the system to gracefully handle unavailable models by falling back to alternatives, so that tasks still complete even when a specific model is offline.

#### Acceptance Criteria

1. WHEN a task is dispatched, THE Task_Dispatcher SHALL check model availability by querying the Ollama server's `/api/tags` endpoint before sending the task
2. WHEN the assigned model is unavailable and a Fallback_Model is configured, THE Task_Dispatcher SHALL route the task to the Fallback_Model and include a warning in the Task_Result metadata
3. WHEN checking model availability, THE Task_Dispatcher SHALL cache the result for the duration of the PHP request to avoid redundant network calls
4. IF the Ollama server is unreachable, THEN THE Task_Dispatcher SHALL return a failure result within 5 seconds without hanging

### Requirement 11: Backward Compatibility

**User Story:** As a system administrator, I want the LLM Agents system to coexist with the existing task router, so that current integrations (chat.php, task_model_call.php) continue working without modification.

#### Acceptance Criteria

1. THE LLM_Agent_Pool SHALL preserve the existing `task_models` key in settings.json and the existing `task_router.php` functions (`callTaskModel`, `enrichMessage`, `getModelForTask`, `hasCodingIntent`)
2. WHEN the existing `task_model_call.php` CLI is invoked with `--task=screen_reading|coding|image_analysis`, THE CLI SHALL route the request through the existing task router functions
3. THE LLM_Agent_Pool SHALL use a separate `llm_agents` key in settings.json, distinct from the existing `task_models` key
4. WHEN `chat.php` calls `callTaskModel()` or `enrichMessage()`, THE existing task_router.php functions SHALL continue to operate identically

### Requirement 12: Queue Management

**User Story:** As the Kali agent, I want the system to manage concurrent task requests without overloading Ollama servers, so that tasks are processed reliably even under load.

#### Acceptance Criteria

1. THE Task_Queue SHALL enforce a configurable maximum queue depth (default: 50 pending tasks) and reject new tasks with an error when the limit is reached
2. WHEN multiple async tasks target the same Ollama server, THE Task_Queue SHALL process them one at a time in FIFO order
3. WHEN an async task has been in "running" status for longer than its configured timeout plus 30 seconds, THE Task_Queue SHALL mark the task as failed with a timeout error
4. THE Task_Queue SHALL provide a status endpoint that returns the current queue depth, number of running tasks, and number of completed tasks in the last hour

### Requirement 13: Task Result Enrichment

**User Story:** As the Kali agent, I want LLM agent results to be formatted with labeled markers, so that I can incorporate them into my reasoning context the same way existing task model results work.

#### Acceptance Criteria

1. THE LLM_Agent_Pool SHALL provide an `enrichAgentResult()` function that wraps agent output in labeled markers following the pattern: `[LLM Agent: {agent_type} by {model_name}]\n{response}\n[End LLM Agent: {agent_type}]`
2. WHEN `enrichAgentResult()` is called, THE function SHALL accept the original message, agent type, model name, and agent response as parameters
3. THE enrichment format SHALL be consistent with the existing `enrichMessage()` pattern used by the task router