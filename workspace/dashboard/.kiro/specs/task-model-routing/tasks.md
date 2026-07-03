# Implementation Plan: Task Model Routing

## Overview

Implement a routing engine that delegates screen reading, coding, and image analysis tasks to dedicated Ollama models. Add Settings UI for configuration, wire into chat.php, and replace the legacy vision sidecar with the new routing system.

## Tasks

- [x] 1. Create the routing engine (`includes/task_router.php`)
  - [x] 1.1 Create `includes/task_router.php` with constants for `LOCAL_OLLAMA` and `HOST_OLLAMA` URLs, and implement `getTaskModelSlots()` to read `task_models` from `settings.json` with fallback to empty/disabled defaults
    - _Requirements: 1.1, 1.4_
  - [x] 1.2 Implement `isModelAvailable($model, $host)` that queries Ollama `/api/tags` with a 5-second timeout and returns true/false
    - _Requirements: 3.1, 3.3_
  - [x] 1.3 Implement `getModelForTask($taskType)` that reads the slot config, checks availability, and returns `[model, host, isTaskModel, source]` — falling back to Default_Model when disabled or unavailable
    - Include backward compatibility: when `task_models.image_analysis` is absent, read legacy `vision` key
    - _Requirements: 3.2, 4.1, 4.3, 5.1, 5.3, 6.1, 6.3, 7.1, 7.2_
  - [x] 1.4 Implement `callTaskModel($taskType, $prompt, $options)` that calls `getModelForTask()`, sends the prompt to the resolved Ollama model via `/api/chat`, and returns `[success, response, model, tokens, duration]`
    - Support `images` option for vision models
    - _Requirements: 4.2, 5.2_
  - [x] 1.5 Implement `enrichMessage($originalMessage, $taskType, $modelName, $taskResponse)` helper that wraps task model output in labeled markers and appends the original message
    - _Requirements: 4.2, 5.2_

- [x] 2. Checkpoint — Verify routing engine
  - Ensure all tests pass, ask the user if questions arise.

- [x] 3. Add Settings page POST handlers and UI
  - [x] 3.1 Add `save_task_model` POST handler in `settings.php` that validates and saves a single task slot (model, source, enabled) to `settings.json` under `task_models`
    - Validate model name with regex, source must be 'local' or 'host', enabled is boolean
    - _Requirements: 1.2, 2.5_
  - [x] 3.2 Add `check_task_model` POST handler in `settings.php` that checks if a given model is available on a given Ollama server and returns the result as JSON
    - _Requirements: 3.1, 3.4_
  - [x] 3.3 Add the "Task Models" UI section in the Models tab of `settings.php` with three collapsible panels (Screen Reading, Coding, Image Analysis), each containing an enable/disable toggle, source selector, model name selector, availability indicator, and save button
    - Reuse existing CSS classes (`.toggle`, `.p-select`, `.server-status`)
    - Populate model dropdowns via AJAX using the existing `fetch_models` action
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5_
  - [x] 3.4 Add JavaScript to handle task model panel interactions: source change triggers model list refresh, toggle change dims/enables controls, save button calls `save_task_model`, load calls `check_task_model` for availability dots
    - _Requirements: 2.3, 2.4, 2.5, 3.4_

- [x] 4. Checkpoint — Verify settings UI
  - Ensure all tests pass, ask the user if questions arise.

- [x] 5. Wire routing engine into chat.php
  - [x] 5.1 Replace the existing vision sidecar block in `chat.php` (lines ~128-210) with a call to `getModelForTask('image_analysis')` and `callTaskModel('image_analysis', ...)`, using `enrichMessage()` to inject the vision description
    - Maintain the same error logging pattern
    - _Requirements: 6.1, 6.3, 7.3_
  - [x] 5.2 Add coding model integration in `chat.php` before the OpenClaw bridge call: detect coding intent via keyword/code-block matching, call `callTaskModel('coding', $message)` when the coding slot is enabled, and use `enrichMessage()` to inject the coding response
    - Coding intent keywords: triple backticks, "write code", "debug", "fix this code", "implement", "refactor", "function", "class", "bug"
    - _Requirements: 5.1, 5.2, 5.3, 5.4_

- [x] 6. Checkpoint — Verify end-to-end routing
  - Ensure all tests pass, ask the user if questions arise.

- [ ]* 7. Write property-based tests
  - [ ]* 7.1 Create `tests/helpers/PropertyTestHelper.php` with a `forAll($generator, $property, $iterations)` helper function
  - [ ]* 7.2 Write property test: Task slot configuration round-trip
    - **Property 1: Task slot configuration round-trip**
    - **Validates: Requirements 1.1, 1.2**
  - [ ]* 7.3 Write property test: Routing returns task model when enabled and available
    - **Property 2: Routing returns task model when enabled and available**
    - **Validates: Requirements 4.1, 5.1, 7.1, 7.2**
  - [ ]* 7.4 Write property test: Routing falls back to default when disabled or unavailable
    - **Property 3: Routing falls back to default when disabled or unavailable**
    - **Validates: Requirements 3.2, 4.3, 4.4, 5.3, 5.4, 6.2, 6.4**
  - [ ]* 7.5 Write property test: Message enrichment preserves task model output
    - **Property 4: Message enrichment preserves task model output**
    - **Validates: Requirements 4.2, 5.2**
  - [ ]* 7.6 Write property test: Image analysis backward compatibility precedence
    - **Property 5: Image analysis backward compatibility precedence**
    - **Validates: Requirements 6.1, 6.3**

- [ ]* 8. Write unit tests
  - [ ]* 8.1 Write unit tests for `task_router.php` edge cases: empty model name, missing settings.json, unknown task type, malformed Ollama response
    - _Requirements: 1.4, 3.2, 3.3_
  - [ ]* 8.2 Write unit tests for coding intent detection: messages with code blocks, debug keywords, no coding signals
    - _Requirements: 5.1, 5.3_
  - [ ]* 8.3 Write unit tests for `save_task_model` POST handler: valid save, invalid model name, invalid source
    - _Requirements: 1.2, 2.5_

- [x] 9. Final checkpoint — Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- The routing engine is a standalone PHP include — no new services or daemons
- Backward compatibility with the legacy `vision` key in settings.json is maintained
- Coding intent detection is keyword-based (simple heuristic, not ML)
- Property tests use a lightweight `forAll` helper since PHP lacks a mature PBT library
