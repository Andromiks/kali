# Design Document: Kali Coding Page

## Overview

The Kali Coding Page (`coding.php`) is a dedicated IDE-like environment within the existing Kali dashboard. It provides a four-panel workspace (file tree, code editor, coding chat, terminal) for writing and editing code with AI assistance from Kali via Ollama. The page supports both VM-hosted projects and local filesystem projects (via Chrome's File System Access API), with coding conversations stored in isolated SQL tables to avoid polluting Kali's main memory.

The design reuses proven patterns from Chat2 (streaming, identity injection, markdown rendering) and the knowledge base (file operations API), while introducing Monaco Editor and xterm.js via CDN for the editor and terminal respectively.

## Architecture

```mermaid
graph TB
    subgraph Browser
        CP[coding.php - Main Page]
        ME[Monaco Editor - CDN]
        XT[xterm.js - CDN]
        CC[Coding Chat Panel]
        FT[File Tree Panel]
        FS[File System Access API]
    end

    subgraph "Apache Reverse Proxy"
        AP[/ollama-host/ → YOUR_HOST_IP:11434]
        AL[/ollama-local/ → 127.0.0.1:11434]
    end

    subgraph "Kali VM (PHP Backend)"
        API[coding_api.php]
        AUTH[config.php / requireLogin]
        DB[(kali_memory.db)]
        PROJ[/home/kali/projects/]
        SHELL[shell_exec / proc_open]
    end

    subgraph "Ollama Servers"
        OH[Host PC - YOUR_HOST_IP:11434]
        OL[Local VM - 127.0.0.1:11434]
    end

    CP --> ME
    CP --> XT
    CP --> CC
    CP --> FT

    FT -->|VM projects| API
    FT -->|Local projects| FS
    ME -->|Save VM files| API
    ME -->|Save local files| FS

    CC -->|Stream chat| AP
    CC -->|Stream chat| AL
    AP --> OH
    AL --> OL

    API --> AUTH
    API --> DB
    API --> PROJ
    API --> SHELL

    XT -->|exec_command| API
    API -->|shell_exec| SHELL
```

### High-Level Data Flow

1. **Page Load**: `coding.php` renders the four-panel layout, loads Monaco/xterm.js from CDN, restores last project from localStorage
2. **File Operations (VM)**: Browser → `coding_api.php` (POST JSON) → PHP filesystem ops → JSON response
3. **File Operations (Local)**: Browser → File System Access API → direct read/write (no server)
4. **Chat Streaming**: Browser → Apache proxy → Ollama `/api/chat` → NDJSON stream → token-by-token render
5. **Terminal**: Browser → `coding_api.php?action=exec_command` → `proc_open()` → streamed output → xterm.js render
6. **Persistence**: Tab state → localStorage; Messages → `coding_messages` table; Sessions → `coding_sessions` table; Projects → `coding_projects` table

## Components and Interfaces

### Frontend Components

#### 1. Layout Manager (`CodingLayout`)
- Manages the four-panel resizable layout with drag handles
- Persists panel sizes to `localStorage` keyed as `coding_layout_{projectId}`
- Handles panel collapse/expand with space redistribution
- Responsive: on mobile, switches to tabbed single-panel mode

#### 2. File Tree (`CodingFileTree`)
- Renders collapsible directory tree in the left panel
- Two modes: **VM mode** (fetches from `coding_api.php?action=list_directory`) and **Local mode** (reads from `FileSystemDirectoryHandle`)
- Context menu (right-click): New File, New Folder, Rename, Delete
- Click file → opens in editor; click folder → expand/collapse
- Icons based on file extension (folder, JS, PHP, Python, etc.)

#### 3. Code Editor (`CodingEditor`)
- Wraps Monaco Editor (CDN: `monaco-editor@0.52.2`)
- Tab management: open, close, switch, reorder
- Unsaved indicator (dot on tab title)
- Ctrl+S / Cmd+S save handler (routes to VM API or File System Access API)
- Auto-detect language from file extension
- Dark theme: `vs-dark` base with custom token colors matching dashboard palette
- Exposes current file content and selection for chat context

#### 4. Coding Chat (`CodingChat`)
- Right panel chat interface, similar to Chat2 but coding-focused
- Streams from Ollama via `fetch` + `ReadableStream` (NDJSON)
- Injects: system prompt (IDENTITY_CORE.md + PERSONALITY_CONFIG.md) + file context + user message
- Renders markdown with syntax-highlighted code blocks (highlight.js)
- "Apply" button on code blocks → pushes code to editor
- Per-project session management via `coding_sessions` table
- Smart auto-scroll (reuses Chat2 pattern)

#### 5. Terminal (`CodingTerminal`)
- Bottom panel terminal emulator using xterm.js (CDN: `xterm@5.5.0` + `@xterm/addon-fit`)
- Command-by-command execution (not a persistent PTY)
- Sends commands to `coding_api.php?action=exec_command`
- Displays output with ANSI color support
- Working directory set to project root for VM projects
- 300-second timeout with cancel option
- Command history (up/down arrows, stored in memory)

#### 6. Project Selector (`CodingProjectSelector`)
- Top bar dropdown listing all projects sorted by last-opened (most recent first)
- "New Project" option opens SweetAlert dialog (name + VM/Local toggle)
- Switching projects: saves current state → loads new project's file tree + tabs + chat session

#### 7. Model Selector (`CodingModelSelector`)
- Top bar dropdown listing available models from both Ollama servers
- Fetches model lists from `/ollama-host/api/tags` and `/ollama-local/api/tags`
- Persists selection to `localStorage` key `coding_selected_model`
- Independent from Chat2's model selection

### Backend Components

#### 1. `coding_api.php` — Unified API Endpoint
- Single POST endpoint with JSON body `{action: "...", ...params}`
- All actions require `requireLogin()` authentication
- Path validation: all file paths resolved with `realpath()` and checked against project root

#### 2. `coding.php` — Main Page
- Includes `header.php` (nav) and `footer.php` (closing)
- Loads settings from `settings.json`
- Reads identity files for system prompt injection
- Renders the four-panel HTML structure
- Inline CSS + JS (same pattern as chat2.php)

### API Interface Specification

| Action | Parameters | Returns | Description |
|--------|-----------|---------|-------------|
| `list_directory` | `project_id`, `path` | `{files: [{name, type, size, modified}]}` | List directory contents |
| `read_file` | `project_id`, `path` | `{content, language, size}` | Read file content |
| `write_file` | `project_id`, `path`, `content` | `{success, size}` | Write file content |
| `create_file` | `project_id`, `path`, `content?` | `{success}` | Create new file |
| `create_folder` | `project_id`, `path` | `{success}` | Create new folder |
| `rename` | `project_id`, `old_path`, `new_path` | `{success}` | Rename file/folder |
| `delete` | `project_id`, `path` | `{success}` | Delete file/folder |
| `create_project` | `name`, `type` (vm/local) | `{project_id, path}` | Create new project |
| `list_projects` | — | `{projects: [...]}` | List all projects |
| `open_project` | `project_id` | `{project, files}` | Open project + update timestamp |
| `delete_project` | `project_id` | `{success}` | Delete project + files |
| `exec_command` | `project_id`, `command` | `{output, exit_code, duration}` | Execute shell command |
| `send_message` | `session_id`, `message`, `file_context?` | `{message_id}` | Save chat message |
| `list_sessions` | `project_id` | `{sessions: [...]}` | List coding sessions |
| `load_session` | `session_id` | `{messages: [...]}` | Load session messages |
| `create_session` | `project_id`, `title?` | `{session_id}` | Create new session |

## Data Models

### SQL Tables (in `kali_memory.db`)

```sql
-- Project registry
CREATE TABLE IF NOT EXISTS coding_projects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    type TEXT NOT NULL CHECK(type IN ('vm', 'local')),
    path TEXT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_opened_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Coding chat sessions (per-project)
CREATE TABLE IF NOT EXISTS coding_sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    title TEXT DEFAULT 'New Session',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES coding_projects(id) ON DELETE CASCADE
);

-- Coding chat messages (isolated from main memory)
CREATE TABLE IF NOT EXISTS coding_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    role TEXT NOT NULL CHECK(role IN ('user', 'assistant', 'system')),
    content TEXT NOT NULL,
    file_context TEXT,          -- JSON: {path, language, truncated}
    model TEXT,                 -- model used for this response
    tokens INTEGER DEFAULT 0,  -- token count for assistant messages
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (session_id) REFERENCES coding_sessions(id) ON DELETE CASCADE
);

-- Index for fast session loading
CREATE INDEX IF NOT EXISTS idx_coding_messages_session 
    ON coding_messages(session_id, created_at);

-- Index for project session lookup
CREATE INDEX IF NOT EXISTS idx_coding_sessions_project 
    ON coding_sessions(project_id, updated_at DESC);
```

### localStorage Keys

| Key | Value | Purpose |
|-----|-------|---------|
| `coding_layout_{projectId}` | JSON: panel sizes | Persist panel dimensions |
| `coding_tabs_{projectId}` | JSON: `{tabs: [{path, cursor}], activeIndex}` | Persist open tabs |
| `coding_selected_model` | String: model name | Persist model choice |
| `coding_last_project` | Number: project ID | Auto-open last project |
| `coding_collapsed_panels` | JSON: `{left, right, bottom}` | Panel collapse state |

### Chat Context Construction

The context sent to Ollama follows this structure:

```
System: [IDENTITY_CORE.md content] + [PERSONALITY_CONFIG.md content] + 
        "You are in coding assistant mode. Help with the code shown below."

User: --- File Context ---
      File: {path} ({language})
      [Lines {start}-{end} selected]  (if selection)
      [Truncated at 30,000 characters] (if truncated)
      ```{language}
      {file content or selection}
      ```
      --- End File Context ---
      
      {user's message}
```

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Panel Layout Persistence Round-Trip

*For any* valid panel size configuration (an object mapping panel names to pixel widths that sum to the viewport width), saving to localStorage and then restoring should produce an equivalent configuration.

**Validates: Requirements 1.6**

### Property 2: Panel Collapse Space Redistribution Invariant

*For any* set of visible panels with sizes summing to total available space, collapsing one panel should result in the remaining visible panels' sizes summing to the same total available space.

**Validates: Requirements 1.7**

### Property 3: Project List Sort Order Invariant

*For any* list of projects with distinct `last_opened_at` timestamps, the Project_Selector should display them in strictly descending order by that timestamp.

**Validates: Requirements 2.6**

### Property 4: Single Active Tab Invariant

*For any* non-empty set of open editor tabs (1 to N), exactly one tab should have the active/focused state at any given time.

**Validates: Requirements 5.2**

### Property 5: File Extension to Language Detection

*For any* file with a recognized extension (from the set of supported extensions: .js, .ts, .py, .php, .html, .css, .sql, .sh, .json, .yaml, .md, etc.), Monaco should apply the correct corresponding language mode.

**Validates: Requirements 5.6**

### Property 6: Context Construction Correctness

*For any* user message and active file state, the constructed prompt context should satisfy:
- If a file is open and content ≤ 30,000 chars: context contains the full file content, file path, and language
- If a file is open and content > 30,000 chars: context contains exactly 30,000 chars of file content plus a truncation note
- If a selection exists: context contains only the selected range with line numbers instead of the full file
- If no file is open: context contains no file section

**Validates: Requirements 6.2, 6.3, 10.1, 10.2, 10.3, 10.5**

### Property 7: Coding Message Persistence Round-Trip

*For any* valid coding message (with role, content, and optional file_context), saving it to the `coding_messages` table and then loading the session should return a message with identical role, content, and file_context fields.

**Validates: Requirements 6.7**

### Property 8: Model Selection Persistence Round-Trip

*For any* valid model name string, saving it to localStorage under `coding_selected_model` and then restoring on page load should produce the same model name.

**Validates: Requirements 7.4**

### Property 9: Directory Traversal Prevention

*For any* file path string containing traversal sequences (`../`, absolute paths starting with `/`, or paths that resolve outside the project root after normalization), the API should reject the request with a 403 status. Conversely, *for any* path that resolves within the project root, the API should accept the request (assuming the file/directory exists).

**Validates: Requirements 13.6, 13.8**

### Property 10: Tab State Persistence Round-Trip

*For any* valid tab state (a list of file paths with cursor positions and an active tab index), saving to localStorage and restoring should produce the same tab state, minus any tabs whose files no longer exist.

**Validates: Requirements 14.1, 14.2**

### Property 11: Code Block Apply Button Rendering

*For any* assistant chat response containing one or more fenced code blocks (``` delimited), each code block should have an "Apply" button rendered alongside it.

**Validates: Requirements 12.1**

## Error Handling

### Frontend Errors

| Scenario | Handling |
|----------|----------|
| Ollama model unavailable | Display error banner in chat: "Model {name} is not responding. Check if Ollama is running." |
| File System Access API permission revoked | Show SweetAlert prompt to re-grant permission via `requestPermission()` |
| File save fails (VM) | SweetAlert error with PHP error message; tab remains marked unsaved |
| File save fails (Local) | SweetAlert error with browser API error; tab remains marked unsaved |
| Network error during streaming | Stop stream, show error in chat bubble, allow retry |
| Command timeout (300s) | Show timeout warning in terminal, offer cancel button |
| File not found on tab restore | Skip tab silently, remove from saved state |
| Monaco CDN load failure | Show fallback textarea with basic editing |
| xterm.js CDN load failure | Show fallback `<pre>` element with command input |

### Backend Errors

| Scenario | HTTP Code | Response |
|----------|-----------|----------|
| Unauthenticated request | 401 | `{error: "Authentication required"}` |
| Directory traversal attempt | 403 | `{error: "Access denied: path outside project root"}` |
| File not found | 404 | `{error: "File not found: {path}"}` |
| Invalid action | 400 | `{error: "Unknown action: {action}"}` |
| Disk full / write failure | 500 | `{error: "Write failed: {reason}"}` |
| Command execution timeout | 408 | `{error: "Command timed out after 300s", partial_output: "..."}` |
| Invalid project ID | 404 | `{error: "Project not found"}` |
| SQLite error | 500 | `{error: "Database error: {message}"}` |

### Security Error Handling

- All file paths validated with `realpath()` before any filesystem operation
- Shell commands escaped with `escapeshellarg()` for individual arguments
- Commands run with `proc_open()` for output streaming with timeout enforcement
- No raw user input concatenated into shell commands
- Project root boundary enforced: `strpos(realpath($fullPath), realpath($projectRoot)) === 0`

## Testing Strategy

### Unit Tests (Example-Based)

Focus on specific behaviors and edge cases:

- **Context construction**: Verify correct prompt format with file open, no file, selection, truncation
- **Path validation**: Test specific traversal attempts (`../../etc/passwd`, `/etc/shadow`, symlink escapes)
- **Tab management**: Open, close, switch, unsaved indicator, restore missing files
- **Language detection**: Map of extension → language for all supported types
- **Project CRUD**: Create, list, open, delete operations
- **Message persistence**: Save and load messages with all field types

### Property-Based Tests

**Library**: [fast-check](https://github.com/dubzzz/fast-check) (JavaScript property-based testing)

**Configuration**: Minimum 100 iterations per property test.

Each property test references its design document property:

- **Feature: kali-coding-page, Property 1: Panel layout persistence round-trip** — Generate random panel configurations, verify save/restore identity
- **Feature: kali-coding-page, Property 2: Panel collapse space redistribution** — Generate random panel sets, collapse one, verify sum invariant
- **Feature: kali-coding-page, Property 3: Project list sort order** — Generate random project lists with timestamps, verify descending sort
- **Feature: kali-coding-page, Property 4: Single active tab** — Generate random tab operations (open/close/switch), verify exactly one active
- **Feature: kali-coding-page, Property 5: File extension to language detection** — Generate random filenames with known extensions, verify correct language
- **Feature: kali-coding-page, Property 6: Context construction correctness** — Generate random file contents (varying lengths), selections, and messages, verify context format
- **Feature: kali-coding-page, Property 7: Coding message persistence round-trip** — Generate random messages, save/load, verify identity
- **Feature: kali-coding-page, Property 8: Model selection persistence round-trip** — Generate random model name strings, verify localStorage round-trip
- **Feature: kali-coding-page, Property 9: Directory traversal prevention** — Generate random paths with traversal sequences, verify all rejected; generate valid paths, verify all accepted
- **Feature: kali-coding-page, Property 10: Tab state persistence round-trip** — Generate random tab states, verify save/restore identity
- **Feature: kali-coding-page, Property 11: Code block Apply button rendering** — Generate random markdown responses with code blocks, verify Apply buttons present

### Integration Tests

- PHP API endpoint tests (file CRUD, project CRUD, command execution)
- Streaming chat end-to-end (mock Ollama response)
- Database table creation and migration
- Authentication enforcement on all endpoints
- File System Access API mocking for local project tests

### Manual Testing

- Cross-browser: Chrome, Edge (full), Firefox/Safari (degraded — no local projects)
- Mobile responsive layout
- Monaco editor performance with large files (>100KB)
- Terminal ANSI color rendering
- Concurrent file edits (multiple tabs, same file)
