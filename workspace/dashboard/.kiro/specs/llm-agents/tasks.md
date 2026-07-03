# Implementation Plan: LLM Agents

## Overview

Incremental implementation of the LLM Agents system. Starts with the core PHP engine (registry, templates, dispatcher), then adds the queue/async layer, CLI, Python caller, dashboard UI, and logging. Each step builds on the previous and ends with wiring into the existing system.

## Tasks

- [ ] 1. Create database schema and core infrastructure
  - [ ] 1.1 Create `llm_agents.db` SQLite database with `task_queue` and `task_log` tables
    - Create `workspace/dashboard/includes/llm_agents_db.php` with `getLLMAgentsDb()` function that initializes the SQLite database with WAL mode
    - Define `task_queue` table: id, agent_type, input_text, template_vars, status, target_server, callback_type, callback_target, result, created_at, started_at, completed_at, error
    - Define `task_log` table: id, task_id, agent_type, model, input_summary, mode, status, tokens, duration, source_channel, error, created_at
    - Add indexes on status, target_server, created_at, agent_type
    - _Requirements: 5.2, 8.2, 12.1_

  - [ ] 1.2 Create Agent Registry functions in `includes/llm_agents.php`
    - Implement `getLLMAgentSettings()` to read `llm_agents` key from settings.json with safe defaults
    - Implement `getAgentConfig(string $agentType): ?array` to get a single agent's config
    - Implement `getAllAgentConfigs(): array` to get all agents
    - Implement `isAgentEnabled(string $agentType): bool`
    - Implement `saveAgentConfig(string $name, array $config): bool` with validation (model non-empty, source in local/host)
    - Use `flock()` for atomic settings.json writes
    - Handle missing/malformed settings.json gracefully (return empty config)
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 11.3_

  - [ ]* 1.3 Write property tests for Agent Registry
    - **Property 1: Agent configuration round-trip**
    - **Property 2: Agent registration validation**
    - **Property 3: Disabled agent rejection**
    - **Property 21: Backward compatibility — settings isolation**
    - **Validates: Requirements 1.1, 1.2, 1.3, 11.1, 11.3**

- [ ] 2. Implement Template Engine
  - [ ] 2.1 Create template engine in `includes/llm_agent_templates.php`
    - Implement `loadTemplate(string $templateName): ?array` to load from `llm_agent_templates/{name}.json`
    - Implement `listTemplates(): array` to list all available templates with their placeholders
    - Implement `renderTemplate(array $template, array $vars): array` that merges placeholders and returns `['system_prompt' => ..., 'user_prompt' => ...]`
    - Validate all required placeholders have values; return error listing missing ones
    - Return error for non-existent template files
    - _Requirements: 3.1, 3.2, 3.3, 3.5_

  - [ ] 2.2 Create built-in template JSON files in `llm_agent_templates/`
    - Create `summarize.json`: system prompt for concise summarization, placeholders: input (required), max_points (optional, default "5")
    - Create `classify.json`: system prompt for classification, placeholders: input (required), categories (required)
    - Create `extract.json`: system prompt for data extraction, placeholders: input (required), fields (required)
    - Create `translate.json`: system prompt for translation, placeholders: input (required), target_language (required)
    - Create `parse_json.json`: system prompt for JSON extraction, placeholders: input (required), schema (optional)
    - Create `analyze.json`: system prompt for quick analysis, placeholders: input (required), focus (optional, default "key findings")
    - _Requirements: 3.4_

  - [ ]* 2.3 Write property tests for Template Engine
    - **Property 5: Template placeholder rendering**
    - **Property 6: Template placeholder validation**
    - **Property 7: Missing template rejection**
    - **Validates: Requirements 2.3, 3.2, 3.3, 3.5**

- [ ] 3. Implement Task Dispatcher (synchronous mode)
  - [ ] 3.1 Create core dispatch function in `includes/llm_agents.php`
    - Implement `dispatchAgentTask(string $agentType, string $input, array $options = []): array`
    - Load agent config from registry, validate agent exists and is enabled
    - Load and render template with input and template_vars
    - Check model availability via `isAgentModelAvailable()` with per-request caching (reuse `_getOllamaModels()` pattern from task_router.php)
    - If primary model unavailable, try fallback model; set `fallback_used=true` in result
    - If both unavailable, return failure with error listing both models
    - Send request to Ollama `/api/chat` endpoint via cURL (timeout capped at 180s)
    - Build and return Task_Result with all required fields
    - Log execution to task_log table
    - _Requirements: 2.1, 2.2, 2.4, 2.5, 2.6, 4.1, 4.2, 4.3, 4.4, 10.1, 10.2, 10.3, 10.4_

  - [ ] 3.2 Implement `enrichAgentResult()` function
    - Follow pattern: `[LLM Agent: {type} by {model}]\n{response}\n[End LLM Agent: {type}]\n\n{original}`
    - Consistent with existing `enrichMessage()` structure
    - _Requirements: 13.1, 13.2, 13.3_

  - [ ]* 3.3 Write property tests for Task Dispatcher
    - **Property 4: Unknown agent type rejection**
    - **Property 8: Task result structure completeness**
    - **Property 9: Fallback model activation**
    - **Property 20: Agent result enrichment format**
    - **Property 22: Model availability caching**
    - **Validates: Requirements 2.2, 2.4, 2.5, 10.3, 13.1, 13.3**

- [ ] 4. Checkpoint — Core engine tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 5. Implement async queue and callback system
  - [ ] 5.1 Add async dispatch path to `dispatchAgentTask()`
    - When `mode=async`, insert task into `task_queue` table with status=pending and return task ID immediately
    - Enforce max queue depth (default 50); reject with error when full
    - Store callback_type and callback_target from options
    - _Requirements: 5.1, 5.2, 12.1_

  - [ ] 5.2 Create queue processor in `llm_agent_queue_processor.php`
    - Query pending tasks grouped by target_server, pick oldest per server
    - Execute task against Ollama (reuse sync dispatch logic)
    - Update task_queue status to completed/failed with result
    - Mark stale running tasks (timeout + 30s) as failed
    - Implement auto-purge of task_log records older than retention period
    - _Requirements: 5.5, 5.6, 12.2, 12.3, 8.4_

  - [ ] 5.3 Create callback handler functions
    - Implement `deliverFileCallback(string $filePath, array $taskResult): bool` — writes JSON to file
    - Implement `deliverPushCallback(string $sessionId, array $taskResult): bool` — calls `kali_push.sh`
    - Called by queue processor after task completion/failure
    - _Requirements: 5.3, 5.4_

  - [ ]* 5.4 Write property tests for queue system
    - **Property 10: Async dispatch returns task ID and queues correctly**
    - **Property 11: Queue FIFO ordering per server**
    - **Property 12: Queue server independence**
    - **Property 17: Queue depth enforcement**
    - **Property 18: Stale task timeout detection**
    - **Property 19: Queue status accuracy**
    - **Validates: Requirements 5.1, 5.2, 5.5, 5.6, 12.1, 12.3, 12.4**

- [ ] 6. Implement CLI interface
  - [ ] 6.1 Create `llm_agent_call.php` CLI
    - Parse arguments: --type, --input, --mode (default sync), --callback-file, --template-vars (JSON string)
    - Support --list (show all agents with status), --templates (show all templates), --queue-status
    - Sync mode: output Task_Result JSON to stdout, exit 0/1
    - Async mode: output `{"task_id": "..."}` to stdout, exit 0
    - Backward compatibility: support --task and --prompt arguments, route through existing task_router.php
    - --help flag with usage examples
    - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.5, 6.6, 11.2_

  - [ ]* 6.2 Write property tests for CLI
    - **Property 13: CLI argument parsing round-trip**
    - **Validates: Requirements 6.1, 6.2**

- [ ] 7. Implement Python caller module
  - [ ] 7.1 Create `kali_llm_agents.py`
    - Implement `dispatch_task(agent_type, input_text, mode="sync", template_vars=None, callback_file=None) -> dict`
    - Implement `list_agents() -> dict`
    - Shell out to `php llm_agent_call.php` via subprocess
    - Handle subprocess failures, timeouts, and JSON parse errors gracefully
    - Return `{"success": False, "error": "..."}` on any failure
    - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5_

  - [ ]* 7.2 Write unit tests for Python caller
    - Test dispatch_task with mock subprocess
    - Test list_agents with mock subprocess
    - Test error handling when PHP CLI is not found
    - _Requirements: 7.4, 7.5_

- [ ] 8. Implement task logging and monitoring
  - [ ] 8.1 Add logging functions to `includes/llm_agents_db.php`
    - Implement `logAgentTask(array $taskData): void` — inserts into task_log with input_summary truncated to 200 chars
    - Implement `getAgentLog(array $filters = []): array` — returns up to 100 records, supports filtering by agent_type, status, time range
    - Implement `getQueueStatus(): array` — returns queue_depth, running_count, completed_last_hour
    - Implement `purgeOldLogs(int $retentionDays = 30): int` — deletes old records, returns count deleted
    - Wire `logAgentTask()` into `dispatchAgentTask()` for both sync and async paths
    - _Requirements: 8.1, 8.3, 8.4, 12.4_

  - [ ]* 8.2 Write property tests for logging
    - **Property 14: Task log completeness**
    - **Property 15: Task log filtering**
    - **Property 16: Task log retention**
    - **Validates: Requirements 8.1, 8.3, 8.4**

- [ ] 9. Checkpoint — Full backend tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 10. Implement Dashboard UI
  - [ ] 10.1 Add LLM Agents API endpoints to `settings.php`
    - Add `save_agent` action: validate and save agent config to settings.json
    - Add `delete_agent` action: remove agent from settings.json
    - Add `toggle_agent` action: flip enabled flag
    - Add `check_agent_model` action: check model availability on Ollama server
    - Add `get_agent_log` action: return recent task log entries with filters
    - Add `get_queue_status` action: return current queue stats
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.5_

  - [ ] 10.2 Add LLM Agents UI section to Settings page
    - Add "LLM Agents" section within the Models tab in `settings.php` HTML
    - Display table of registered agents: name, model, source, template, enabled toggle, availability indicator
    - Add "Add Agent" button that opens a form with fields: name, model, source dropdown, template dropdown, max_context, timeout, enabled checkbox
    - Add edit/delete buttons per agent row
    - Add agent activity log panel showing recent executions (status, duration, model)
    - Use same AJAX patterns as existing task model settings (fetch/save via POST to settings.php)
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.5_

  - [ ]* 10.3 Write unit tests for Dashboard API endpoints
    - Test save_agent with valid and invalid inputs
    - Test toggle_agent updates settings.json
    - Test get_agent_log returns filtered results
    - _Requirements: 9.3, 9.4_

- [ ] 11. Integration wiring and backward compatibility verification
  - [ ] 11.1 Verify backward compatibility
    - Ensure existing `task_model_call.php --task=coding --prompt="test"` still works unchanged
    - Ensure `chat.php` calls to `callTaskModel()` and `enrichMessage()` are unaffected
    - Ensure `task_models` key in settings.json is untouched after LLM agent operations
    - Verify `llm_agent_call.php --task=coding --prompt="test"` routes through legacy task_router.php
    - _Requirements: 11.1, 11.2, 11.3, 11.4_

  - [ ] 11.2 Create SKILL.md for LLM Agents
    - Create `workspace/skills/llm-agents/SKILL.md` documenting how Kali should use the LLM agents
    - Include CLI examples, Python examples, available agent types, and when to use LLM agents vs sub-agents vs task models
    - _Requirements: 6.1, 7.1_

  - [ ] 11.3 Set up queue processor cron job
    - Add cron entry to run `llm_agent_queue_processor.php` every 30 seconds
    - Ensure it handles concurrent invocations safely (flock on PID file)
    - _Requirements: 5.5, 12.2_

- [ ] 12. Final checkpoint — All tests pass, system integrated
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties
- Unit tests validate specific examples and edge cases
- The existing `task_router.php` and `task_model_call.php` are never modified — backward compatibility is maintained by design