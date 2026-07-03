# Requirements Document

## Introduction

Task Model Routing enables Kali to delegate specific task types (screen reading, coding, image analysis) to dedicated AI models instead of routing everything through the single default model. Each task-specific model slot is configurable via the Settings page with model selection, source selection (local VM or host PC), an enable/disable toggle, and availability checking against Ollama before use. When a slot is disabled or its model is unavailable, the system falls back to the default model transparently.

## Glossary

- **Dashboard**: The Kali web dashboard served from `settings.php`, `chat.php`, and related PHP files
- **Settings_Page**: The settings interface (`settings.php`) with tabbed configuration panels
- **Settings_Store**: The `settings.json` file that persists all dashboard configuration
- **Routing_Engine**: The server-side PHP logic that reads task-model configuration and selects the appropriate model for a given task type
- **Task_Slot**: A configurable model assignment for a specific task type (screen reading, coding, or image analysis)
- **Ollama_Server**: An Ollama instance running at either the local VM (127.0.0.1:11434) or the host PC (YOUR_HOST_IP:11434)
- **Default_Model**: The primary model configured via OpenClaw (`agents.defaults.model.primary`)
- **Vision_Sidecar**: The existing pattern in `chat.php` where images are sent to a dedicated vision model and the description is injected into the message before sending to the main model
- **OpenClaw_Bridge**: The shell script (`openclaw_bridge_fixed.sh`) that sends messages to the main model via the OpenClaw CLI

## Requirements

### Requirement 1: Task Slot Configuration Storage

**User Story:** As a user, I want my task-specific model assignments stored persistently, so that my routing preferences survive restarts and page reloads.

#### Acceptance Criteria

1. THE Settings_Store SHALL contain a `task_models` object with keys `screen_reading`, `coding`, and `image_analysis`
2. WHEN a Task_Slot is saved, THE Settings_Store SHALL persist the model name, source, and enabled state for that slot
3. WHEN the Settings_Page loads, THE Settings_Page SHALL populate each Task_Slot UI from the stored `task_models` configuration
4. IF the `task_models` key is missing from the Settings_Store, THEN THE Settings_Page SHALL treat all slots as disabled and display default empty state

### Requirement 2: Task Slot UI Controls

**User Story:** As a user, I want a clear UI for each task-specific model slot, so that I can configure which model handles each task type.

#### Acceptance Criteria

1. THE Settings_Page SHALL display a "Task Models" section within the Models tab containing one panel per Task_Slot (Screen Reading, Coding, Image Analysis)
2. WHEN a Task_Slot panel is rendered, THE Settings_Page SHALL display a model name selector, a source selector (local VM or host PC), and an enable/disable toggle
3. WHEN the user changes the source selector for a Task_Slot, THE Settings_Page SHALL fetch the model list from the selected Ollama_Server and populate the model name selector
4. WHEN the user toggles a Task_Slot to disabled, THE Settings_Page SHALL visually dim the model and source selectors to indicate they are inactive
5. WHEN the user clicks save on a Task_Slot, THE Settings_Page SHALL send the slot configuration to the server and display a success or error indicator

### Requirement 3: Model Availability Checking

**User Story:** As a user, I want the system to verify a task model is actually loaded in Ollama before using it, so that requests do not fail silently.

#### Acceptance Criteria

1. WHEN the Routing_Engine selects a task-specific model, THE Routing_Engine SHALL query the Ollama_Server `/api/tags` endpoint to confirm the model is present
2. IF the configured task model is not found on the Ollama_Server, THEN THE Routing_Engine SHALL fall back to the Default_Model and log a warning
3. IF the Ollama_Server is unreachable within 5 seconds, THEN THE Routing_Engine SHALL fall back to the Default_Model and log a connection error
4. WHEN the Settings_Page loads a Task_Slot, THE Settings_Page SHALL display an availability indicator showing whether the configured model is currently loaded on the selected Ollama_Server

### Requirement 4: Screen Reading Model Routing

**User Story:** As a user, I want screenshot analysis tasks routed to a dedicated vision model, so that screen reading uses a model optimized for visual understanding.

#### Acceptance Criteria

1. WHEN Kali receives a screenshot analysis request and the screen reading Task_Slot is enabled, THE Routing_Engine SHALL send the screenshot to the screen reading model on the configured Ollama_Server
2. WHEN the screen reading model returns a description, THE Routing_Engine SHALL inject the description into the message context before sending to the Default_Model
3. WHEN the screen reading Task_Slot is disabled, THE Routing_Engine SHALL send the screenshot to the Default_Model directly
4. IF the screen reading model is unavailable, THEN THE Routing_Engine SHALL fall back to the Default_Model for screenshot analysis

### Requirement 5: Coding Model Routing

**User Story:** As a user, I want coding tasks delegated to a dedicated coding model, so that code generation and debugging use a model optimized for programming.

#### Acceptance Criteria

1. WHEN Kali identifies a coding task and the coding Task_Slot is enabled, THE Routing_Engine SHALL send the coding request to the coding model on the configured Ollama_Server
2. WHEN the coding model returns a response, THE Routing_Engine SHALL relay the coding model output back through the main conversation
3. WHEN the coding Task_Slot is disabled, THE Routing_Engine SHALL handle coding tasks with the Default_Model as normal
4. IF the coding model is unavailable, THEN THE Routing_Engine SHALL fall back to the Default_Model for the coding task

### Requirement 6: Image Analysis Model Routing

**User Story:** As a user, I want image analysis to follow the same task-routing pattern as other task types, so that the existing vision sidecar is unified under the new routing system.

#### Acceptance Criteria

1. WHEN the image analysis Task_Slot is enabled, THE Routing_Engine SHALL use the image analysis slot configuration instead of the legacy `vision` settings in the Settings_Store
2. WHEN the image analysis Task_Slot is disabled, THE Routing_Engine SHALL send images to the Default_Model directly
3. THE Routing_Engine SHALL maintain backward compatibility by reading legacy `vision` settings when the `task_models.image_analysis` key is absent
4. IF the image analysis model is unavailable, THEN THE Routing_Engine SHALL fall back to the Default_Model for image processing

### Requirement 7: Routing Engine Integration

**User Story:** As a user, I want model routing to work transparently across all entry points (dashboard chat, API, cron jobs), so that task delegation is consistent regardless of how I interact with Kali.

#### Acceptance Criteria

1. THE Routing_Engine SHALL expose a `getModelForTask($taskType)` function that returns the model name, Ollama host URL, and a boolean indicating whether a task-specific model is being used
2. WHEN `getModelForTask` is called, THE Routing_Engine SHALL read the Task_Slot configuration from the Settings_Store, check availability, and return the appropriate model or the Default_Model as fallback
3. THE chat.php Vision_Sidecar SHALL use the Routing_Engine instead of directly reading `vision` settings from the Settings_Store
4. THE Routing_Engine SHALL be implemented as a standalone PHP include file so that any entry point can use it
