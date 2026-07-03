# Requirements Document

## Introduction

A dedicated coding page (`coding.php`) for the Kali dashboard — a Kiro/VS Code-style coding environment with a file tree, Monaco code editor, Kali coding chat, model selector, and integrated terminal. This page provides a focused workspace for writing and working with code, separate from Chat2's general-purpose conversation interface. Projects can live on the VM filesystem or on the user's local device via Chrome's File System Access API. Coding conversations and history are stored in dedicated SQL tables, isolated from Kali's main memory, while still sharing Kali's identity and personality.

## Glossary

- **Coding_Page**: The new dashboard page (`coding.php`) serving as the coding environment
- **File_Tree**: The left panel component displaying a project's directory structure as a collapsible tree
- **Code_Editor**: The center panel component powered by Monaco Editor (CDN) providing tabbed file editing with syntax highlighting
- **Coding_Chat**: The right panel component providing a Kali chat interface focused on coding assistance, with awareness of the currently open file
- **Terminal_Panel**: The bottom panel component powered by xterm.js (CDN) providing an integrated terminal for running commands
- **Project**: A directory of files the user works on, stored either on the VM or on the user's local device
- **VM_Project**: A project stored on the Kali VM filesystem (e.g., `/home/kali/projects/`)
- **Local_Project**: A project stored on the user's device, accessed via Chrome's File System Access API (`showDirectoryPicker()`)
- **File_System_Access_API**: Chrome/Edge browser API that grants read/write access to a local directory with user permission
- **Project_Selector**: A dropdown in the top bar for switching between previously opened projects
- **Model_Selector**: A dropdown in the top bar for choosing which Ollama model to use for coding assistance
- **Coding_Memory**: Dedicated SQL tables and MD files for coding-specific history, lessons, and patterns — isolated from Kali's main memory
- **Task_Router**: The existing `includes/task_router.php` module that routes tasks to specialist models
- **Monaco_Editor**: The VS Code editor component, available via CDN (`monaco-editor`)
- **xterm_js**: A terminal emulator component for the browser, available via CDN

## Requirements

### Requirement 1: Page Layout and Navigation

**User Story:** As a user, I want a dedicated coding page in the dashboard with a multi-panel layout, so that I have a focused environment for writing and working with code.

#### Acceptance Criteria

1. THE Coding_Page SHALL render a four-panel layout: File_Tree (left), Code_Editor (center), Coding_Chat (right), and Terminal_Panel (bottom)
2. THE Coding_Page SHALL include a top bar containing the Model_Selector, the Project_Selector, and the project name
3. THE Coding_Page SHALL be accessible from the dashboard navigation via `includes/header.php` with a code-related icon and label
4. THE Coding_Page SHALL use the existing dashboard authentication (`config.php` / `requireLogin()`)
5. THE Coding_Page SHALL follow the existing dashboard dark theme using CSS variables from `css/style.css`
6. WHEN the user resizes a panel divider, THE Coding_Page SHALL adjust adjacent panel sizes proportionally and persist the layout to localStorage
7. WHEN the user collapses a panel, THE Coding_Page SHALL hide that panel and redistribute space to the remaining panels

### Requirement 2: Project Management

**User Story:** As a user, I want to create, open, and switch between coding projects, so that I can organize my work across multiple codebases.

#### Acceptance Criteria

1. WHEN the user clicks "New Project" in the Project_Selector, THE Coding_Page SHALL prompt for a project name and location type (VM or Local)
2. WHEN the user creates a VM_Project, THE Coding_Page SHALL create a directory under `/home/kali/projects/` on the VM filesystem via a PHP API call
3. WHEN the user creates a Local_Project on a supported browser, THE Coding_Page SHALL invoke `showDirectoryPicker()` to let the user select a local directory
4. THE Coding_Page SHALL store project metadata in a `coding_projects` SQL table with columns for name, location type (vm/local), path, and last-opened timestamp
5. WHEN the user selects a project from the Project_Selector dropdown, THE Coding_Page SHALL load that project's file tree and restore previously open editor tabs
6. THE Project_Selector SHALL display projects sorted by last-opened timestamp, most recent first
7. WHEN the user opens a project, THE Coding_Page SHALL update the last-opened timestamp in the `coding_projects` table

### Requirement 3: VM File Tree

**User Story:** As a user, I want to browse, create, rename, and delete files and folders in VM projects, so that I can manage my project structure from the coding page.

#### Acceptance Criteria

1. WHEN a VM_Project is open, THE File_Tree SHALL display the project's directory structure as a collapsible tree fetched via a PHP API endpoint
2. WHEN the user clicks a file in the File_Tree, THE Code_Editor SHALL open that file in a new tab or focus the existing tab if already open
3. WHEN the user right-clicks a file or folder in the File_Tree, THE File_Tree SHALL display a context menu with options: New File, New Folder, Rename, Delete
4. WHEN the user creates a new file or folder, THE File_Tree SHALL send a PHP API request to create the item on the VM filesystem and refresh the tree
5. WHEN the user renames a file or folder, THE File_Tree SHALL send a PHP API request to rename the item on the VM filesystem and update any open editor tabs referencing the old path
6. WHEN the user deletes a file or folder, THE File_Tree SHALL display a confirmation dialog before sending a PHP API request to delete the item from the VM filesystem
7. IF a file operation fails on the VM, THEN THE File_Tree SHALL display an error message with the failure reason

### Requirement 4: Local File Tree (File System Access API)

**User Story:** As a user on Chrome/Edge desktop, I want to open a local folder and browse/edit files directly from my device, so that I can work on local projects without uploading them to the VM.

#### Acceptance Criteria

1. WHEN a Local_Project is open on a supported browser, THE File_Tree SHALL display the local directory structure by recursively reading the directory handle obtained from `showDirectoryPicker()`
2. WHEN the user clicks a local file in the File_Tree, THE Code_Editor SHALL read the file content using the File System Access API `FileHandle.getFile()` and open it in a tab
3. WHEN the user saves a local file, THE Code_Editor SHALL write the content back using `FileHandle.createWritable()`
4. WHEN the user creates, renames, or deletes a local file or folder, THE File_Tree SHALL perform the operation using the File System Access API and refresh the tree
5. IF the browser does not support the File System Access API, THEN THE Coding_Page SHALL hide the "Local" option in project creation and display a notice that local projects require Chrome or Edge desktop
6. IF the user's permission to the local directory is revoked or expired, THEN THE Coding_Page SHALL prompt the user to re-grant permission via `requestPermission()`

### Requirement 5: Code Editor (Monaco)

**User Story:** As a user, I want a full-featured code editor with tabs, syntax highlighting, and standard editing features, so that I can write and edit code comfortably.

#### Acceptance Criteria

1. THE Code_Editor SHALL use Monaco Editor loaded from CDN with syntax highlighting for all major languages (JavaScript, TypeScript, Python, PHP, HTML, CSS, SQL, Bash, JSON, YAML, Markdown, and others supported by Monaco)
2. THE Code_Editor SHALL support multiple open files as tabs, with the active tab visually distinguished
3. WHEN the user modifies a file, THE Code_Editor SHALL mark the tab with an unsaved indicator (dot or icon)
4. WHEN the user presses Ctrl+S (or Cmd+S on Mac), THE Code_Editor SHALL save the file to its source (VM via PHP API or local via File System Access API)
5. WHEN the user closes a tab with unsaved changes, THE Code_Editor SHALL prompt the user to save or discard changes before closing
6. THE Code_Editor SHALL auto-detect the file language from the file extension and apply the corresponding syntax highlighting
7. THE Code_Editor SHALL use a dark theme consistent with the dashboard's color scheme

### Requirement 6: Coding Chat

**User Story:** As a user, I want a coding-focused chat with Kali in the right panel that sees my open file as context, so that I can get coding assistance relevant to what I'm working on.

#### Acceptance Criteria

1. THE Coding_Chat SHALL provide a chat interface where the user can send messages and receive streamed responses from the selected coding model via Ollama
2. WHEN the user sends a message, THE Coding_Chat SHALL include the content of the currently active editor tab as context in the prompt sent to the model
3. THE Coding_Chat SHALL include the file name and language of the active editor tab in the context sent to the model
4. THE Coding_Chat SHALL inject Kali's identity from `IDENTITY_CORE.md` and `PERSONALITY_CONFIG.md` as the system prompt
5. THE Coding_Chat SHALL stream responses token-by-token from Ollama via the Apache reverse proxy, rendering markdown and syntax-highlighted code blocks
6. WHEN the user sends a message with no file open in the editor, THE Coding_Chat SHALL send the message without file context
7. THE Coding_Chat SHALL maintain a per-project conversation history that persists across page reloads, stored in the Coding_Memory tables
8. IF the selected model is unavailable, THEN THE Coding_Chat SHALL display an error message indicating the model cannot be reached

### Requirement 7: Model Selection

**User Story:** As a user, I want to choose which model to use for coding assistance from a dropdown, so that I can pick the best model for my current task.

#### Acceptance Criteria

1. THE Model_Selector SHALL display a dropdown of available coding models sourced from the Tools tab configuration in `settings.json`
2. THE Model_Selector SHALL show models from both Ollama servers (local VM at 127.0.0.1 and Host PC at YOUR_HOST_IP)
3. WHEN the user selects a model, THE Coding_Chat SHALL use that model for all subsequent messages until changed
4. THE Model_Selector SHALL persist the user's last selected model in localStorage and restore it on page load
5. THE Model_Selector SHALL operate independently from Chat2's model selection — changing the coding model does not affect Chat2

### Requirement 8: Integrated Terminal

**User Story:** As a user, I want an integrated terminal at the bottom of the coding page, so that I can run build commands, tests, and git operations without leaving the page.

#### Acceptance Criteria

1. THE Terminal_Panel SHALL render a terminal emulator using xterm.js loaded from CDN
2. WHEN a VM_Project is open, THE Terminal_Panel SHALL provide a real shell session on the VM by connecting to a PHP-backed WebSocket or polling endpoint that executes commands and streams output
3. WHEN the user types a command and presses Enter, THE Terminal_Panel SHALL send the command to the VM for execution and display the output in real time
4. WHEN a Local_Project is open, THE Terminal_Panel SHALL still provide a VM shell session (the user's local machine is not accessible from the browser for command execution)
5. THE Terminal_Panel SHALL set the working directory to the project's root path for VM_Projects
6. THE Terminal_Panel SHALL use a dark theme and monospace font consistent with the dashboard's color scheme
7. IF a command execution exceeds 300 seconds, THEN THE Terminal_Panel SHALL display a timeout warning and offer to cancel the command

### Requirement 9: Coding Memory (Isolated Storage)

**User Story:** As a user, I want coding conversations and history stored separately from Kali's main chat memory, so that coding context does not pollute general conversations.

#### Acceptance Criteria

1. THE Coding_Page SHALL store all coding chat messages in a dedicated `coding_messages` SQL table in `kali_memory.db`, separate from the main `messages` table
2. THE Coding_Page SHALL store coding conversation sessions in a dedicated `coding_sessions` SQL table with columns for project association, title, and timestamps
3. THE Coding_Page SHALL NOT write coding messages to the `unified_conversations` table or any main memory tables used by Chat2
4. THE Coding_Chat SHALL maintain Kali's identity and personality by loading `IDENTITY_CORE.md` and `PERSONALITY_CONFIG.md` as the system prompt
5. WHEN the user opens a project, THE Coding_Chat SHALL load the most recent coding session for that project

### Requirement 10: File Context in Chat

**User Story:** As a user, I want Kali to see the file I'm working on so her coding suggestions are relevant to my actual code.

#### Acceptance Criteria

1. WHEN the user sends a chat message with a file open in the Code_Editor, THE Coding_Chat SHALL prepend the file content (up to 30,000 characters) to the user's message as context
2. THE Coding_Chat SHALL include a header in the context indicating the file path and detected language
3. WHEN the active file exceeds 30,000 characters, THE Coding_Chat SHALL truncate the content and include a note indicating truncation
4. WHEN the user switches the active editor tab, THE Coding_Chat SHALL update the file context for the next message to reflect the newly active file
5. WHEN the user selects a specific range of code in the editor, THE Coding_Chat SHALL include only the selected range as context instead of the full file, with line numbers indicated

### Requirement 11: Browser Compatibility and Graceful Degradation

**User Story:** As a user accessing the dashboard from different devices, I want the coding page to work on all my devices with appropriate feature availability.

#### Acceptance Criteria

1. THE Coding_Page SHALL function on Chrome and Edge desktop browsers with full feature support including Local_Project access
2. WHEN accessed from a browser that does not support the File System Access API (Firefox, Safari, mobile browsers), THE Coding_Page SHALL disable Local_Project features and display a notice explaining the limitation
3. WHEN accessed from a mobile device, THE Coding_Page SHALL render a simplified layout with the Code_Editor as the primary panel and other panels accessible via tabs or toggles
4. THE Coding_Page SHALL detect browser capability for the File System Access API using feature detection (`'showDirectoryPicker' in window`) rather than user-agent sniffing

### Requirement 12: Apply Code from Chat

**User Story:** As a user, I want to apply code suggestions from Kali's chat responses directly into my editor, so that I can quickly incorporate her suggestions.

#### Acceptance Criteria

1. WHEN Kali's response contains a code block, THE Coding_Chat SHALL render an "Apply" button on that code block
2. WHEN the user clicks "Apply" on a code block, THE Code_Editor SHALL replace the content of the active file with the code block content if no selection exists, or replace the selected range if a selection exists
3. WHEN the user clicks "Apply" and no file is open in the editor, THE Coding_Chat SHALL prompt the user to create a new file with the code block content
4. WHEN the user clicks "Apply", THE Code_Editor SHALL mark the tab as having unsaved changes

### Requirement 13: Coding Page PHP API

**User Story:** As a developer, I want a clean PHP API backend for the coding page, so that all file operations, chat, and project management are handled server-side for VM projects.

#### Acceptance Criteria

1. THE Coding_Page SHALL expose a PHP API endpoint (`coding_api.php`) handling all server-side operations via POST requests with a JSON body containing an `action` field
2. THE Coding_Page API SHALL support file operations: `read_file`, `write_file`, `create_file`, `create_folder`, `rename`, `delete`, and `list_directory`
3. THE Coding_Page API SHALL support project operations: `create_project`, `list_projects`, `open_project`, and `delete_project`
4. THE Coding_Page API SHALL support terminal operations: `exec_command` with streaming output support
5. THE Coding_Page API SHALL support chat operations: `send_message`, `list_sessions`, `load_session`, and `create_session`
6. THE Coding_Page API SHALL validate all file paths to prevent directory traversal attacks (paths must resolve within the project root)
7. THE Coding_Page API SHALL require authentication via `requireLogin()` on every request
8. IF a file path resolves outside the project root, THEN THE Coding_Page API SHALL reject the request with a 403 error

### Requirement 14: Editor Tab State Persistence

**User Story:** As a user, I want my open tabs and cursor positions to be restored when I return to a project, so that I can pick up where I left off.

#### Acceptance Criteria

1. WHEN the user navigates away from the Coding_Page or closes the browser, THE Coding_Page SHALL save the list of open tabs, active tab, and cursor positions to localStorage keyed by project ID
2. WHEN the user opens a project, THE Coding_Page SHALL restore previously open tabs, the active tab, and cursor positions from localStorage
3. IF a previously open file no longer exists when restoring tabs, THEN THE Coding_Page SHALL skip that tab and remove it from the saved state

### Requirement 15: Coding Settings

**User Story:** As a user, I want to configure editor, chat, terminal, and general settings from a popup, so that I can customize the coding environment to my preferences.

#### Acceptance Criteria

1. THE Coding_Page SHALL provide a ⚙️ button in the topbar that opens a settings popup
2. THE settings popup SHALL allow configuring: editor font size, tab size, word wrap, minimap, line numbers, and whitespace rendering
3. THE settings popup SHALL allow configuring: chat max context characters and chat history depth (number of messages sent to the model)
4. THE settings popup SHALL allow configuring: terminal timeout and terminal font size
5. THE settings popup SHALL allow configuring: file tree auto-expand depth and confirm-on-delete toggle
6. WHEN the user saves settings, THE Coding_Page SHALL persist them to localStorage and apply editor settings to Monaco immediately
7. THE settings popup SHALL include a "Reset to Defaults" button that restores all settings to their default values
8. WHEN the Coding_Page loads, THE Coding_Page SHALL restore saved settings from localStorage and apply them

### Requirement 16: Unsaved Changes Protection

**User Story:** As a user, I want to be warned before losing unsaved work when navigating away or switching projects, so that I don't accidentally lose my changes.

#### Acceptance Criteria

1. WHEN the user clicks a dashboard navigation link with unsaved editor tabs, THE Coding_Page SHALL display a SweetAlert dialog with options: Save & Leave, Leave Without Saving, Stay
2. WHEN the user selects "Save & Leave", THE Coding_Page SHALL save all unsaved tabs and then navigate to the target page
3. WHEN the user selects "Leave Without Saving", THE Coding_Page SHALL discard changes and navigate to the target page
4. WHEN the user selects "Stay", THE Coding_Page SHALL cancel navigation and remain on the coding page
5. WHEN the user switches projects via the dropdown with unsaved editor tabs, THE Coding_Page SHALL display a similar SweetAlert dialog with Save & Switch, Switch Without Saving, Stay options
6. WHEN the user selects "Stay" on project switch, THE Coding_Page SHALL revert the dropdown to the previous project
7. THE Coding_Page SHALL retain the native browser `beforeunload` prompt as a fallback for browser refresh and tab close

### Requirement 17: Open Existing Project

**User Story:** As a user, I want to open an existing folder as a project without creating a new empty directory, so that I can work on code that already exists.

#### Acceptance Criteria

1. THE Coding_Page SHALL provide a "📂 Open" button in the topbar that opens a dialog for selecting an existing folder
2. FOR VM projects, THE dialog SHALL list existing directories under `/home/kali/projects/` and indicate which are already registered as projects
3. FOR VM projects, THE dialog SHALL allow entering a custom path for folders outside the default projects directory
4. FOR Local projects on supported browsers, THE dialog SHALL invoke `showDirectoryPicker()` to let the user select a local folder
5. IF the selected folder is already registered as a project, THE Coding_Page SHALL re-open it instead of creating a duplicate
6. IF the selected VM folder is not registered, THE Coding_Page API SHALL register it as a new project without creating a new directory
7. THE Coding_Page API SHALL validate that VM paths are under `/home/kali/` before registering

### Requirement 18: Save Button

**User Story:** As a user, I want a visible save button in the toolbar as an alternative to the keyboard shortcut, so that I can save files with a mouse click.

#### Acceptance Criteria

1. THE Coding_Page SHALL provide a 💾 button in the topbar that saves the currently active file
2. THE save button SHALL perform the same action as Ctrl+S / Cmd+S
3. THE save button SHALL work for both VM files (via PHP API) and local files (via File System Access API)
