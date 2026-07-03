# Implementation Plan: Kali Coding Page

## Overview

Build a dedicated IDE-like coding page (`coding.php`) for the Kali dashboard with four panels (file tree, Monaco editor, coding chat, terminal), a PHP API backend (`coding_api.php`), and isolated coding memory tables. The implementation follows the existing dashboard patterns (single PHP file with inline CSS/JS, POST JSON API, CDN libraries, SQLite in `kali_memory.db`). Each task produces a working increment — the page is functional after the first few tasks, then enhanced progressively.

## Tasks

- [x] 1. Create the PHP API backend and database tables
  - [x] 1.1 Create `workspace/dashboard/coding_api.php` with authentication, table creation, and project CRUD
  - [x] 1.2 Add file operation actions to `coding_api.php`
  - [x] 1.3 Add terminal execution action to `coding_api.php`
  - [x] 1.4 Add chat persistence actions to `coding_api.php`
  - [x] 1.5 Add `list_vm_folders` and `open_existing_folder` actions (Session 2)

- [x] 2. Create the main page skeleton with layout and navigation
  - [x] 2.1 Create `workspace/dashboard/coding.php` with four-panel layout
  - [x] 2.2 Add the coding page nav link to `workspace/dashboard/includes/header.php`

- [x] 3. Checkpoint — Page loads, API responds ✅

- [x] 4. Implement project management (frontend)
  - [x] 4.1 Implement the Project Selector component
  - [x] 4.2 Implement browser capability detection for File System Access API
  - [x] 4.3 Implement "Open Existing Project" (📂 Open button) — VM folder browser + local folder picker (Session 2)

- [x] 5. Implement the File Tree
  - [x] 5.1 Implement the File Tree component for VM projects
  - [x] 5.2 Add context menu for file operations (New File, New Folder, Rename, Delete)
  - [x] 5.3 Implement the Local File Tree using File System Access API

- [x] 6. Implement the Monaco Code Editor
  - [x] 6.1 Integrate Monaco Editor with tab management
  - [x] 6.2 Implement file save and close handlers
  - [x] 6.3 Implement editor tab state persistence
  - [x] 6.4 Fix Monaco duplicate module error — suppress during CDN load (Session 2)

- [x] 7. Checkpoint — File tree, editor, project management work ✅

- [x] 8. Implement the Coding Chat panel
  - [x] 8.1 Implement the chat UI and streaming
  - [x] 8.2 Implement file context injection for chat messages
  - [x] 8.3 Implement chat session persistence

- [x] 9. Implement the Model Selector
  - [x] 9.1 Implement the Model Selector component

- [x] 9.5 Implement Coding Settings (Session 2)
  - [x] 9.5.1 Add ⚙️ button in topbar
  - [x] 9.5.2 Build SweetAlert settings popup with 4 sections (Editor, Chat, Terminal, General)
  - [x] 9.5.3 Persist settings to localStorage, apply to Monaco in real-time
  - [x] 9.5.4 Wire settings to context limit, chat history depth, auto-expand depth, confirm on delete

- [x] 9.6 Implement Unsaved Changes Protection (Session 2)
  - [x] 9.6.1 SweetAlert intercept on dashboard nav links
  - [x] 9.6.2 SweetAlert intercept on project selector dropdown
  - [x] 9.6.3 Save button (💾) in topbar

- [ ] 10. Implement the Integrated Terminal
  - [ ] 10.1 Implement the terminal panel with xterm.js in `coding.php`
    - Load xterm.js from CDN (already in HTML)
    - Render terminal emulator in the bottom panel with dark theme and monospace font
    - Command input: on Enter, send command to `coding_api.php?action=exec_command`
    - Display output with ANSI color support
    - Set working directory to project root for VM projects
    - For Local projects: still provide VM shell session
    - Implement command history (up/down arrows, stored in memory)
    - Show timeout warning with cancel option (use configurable timeout from settings)
    - _Requirements: 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.7_

- [ ] 11. Checkpoint — Verify chat streaming, model selection, and terminal work

- [x] 12. Implement Apply Code from Chat (Session 2)
  - [x] 12.1 Add Apply and Copy buttons to code blocks in chat responses
    - Code blocks get header bar with language label, 📋 Copy, ✅ Apply buttons
    - Raw code stored in JavaScript `Map` — immune to HTML escaping
    - Apply: replaces file content, selected range, or creates new file
    - Copy: copies raw code to clipboard
    - Visual feedback on both buttons
    - _Requirements: 12.1, 12.2, 12.3, 12.4_

  - [x] 12.2 Implement inline diff view with Monaco diff editor
    - Toggled via Settings → "Inline Diff on Apply" (on by default)
    - Side-by-side diff: original vs Kali's version with green/red highlights
    - Accept Changes / Reject buttons
    - Falls back to direct replace when toggle is off

  - [x] 12.3 Fix highlight.js security warnings
    - Configured `ignoreUnescapedHTML: true`
    - Skip already-highlighted blocks
    - Removed `id` attributes from `<code>` elements

  - [x] 12.4 Add auto-scroll during chat streaming
    - Chat scrolls to bottom on every token received

- [ ] 13. Implement mobile responsive layout
  - [ ] 13.1 Add responsive layout for mobile devices
    - _Requirements: 11.3_

- [ ] 14. Checkpoint — Full feature verification

- [ ] 15. Create/update documentation
  - [x] 15.1 Update `MDFiles/KALI_CODING_BLUEPRINT.md` (Session 2)

- [ ] 16. Final checkpoint — Ensure all features work end-to-end

## Session History

### Session 1 — May 2, 2026
- Tasks 1–9 completed: API backend, page layout, file tree (VM + Local), Monaco editor, coding chat with streaming, model selector, project management
- ~2800 lines of code across coding.php and coding_api.php

### Session 2 — May 3, 2026
- Tasks 4.3, 6.4, 9.5, 9.6, 12, 15.1 completed
- Added: Apply Code (Copy + Apply buttons), Inline Diff View, Auto-scroll, Settings popup, Unsaved changes protection, Open Existing Project, Save button, Monaco error fix, highlight.js fixes, local project reconnection
- API expanded to 18 actions (added `list_vm_folders`, `open_existing_folder`)
- ~3300 lines in coding.php, ~900 lines in coding_api.php
- **Tested and working**: Chat with file context, Apply button, Inline diff, Copy button, Auto-scroll

## Notes

- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- The page follows the same single-file pattern as `chat2.php` (inline CSS + JS)
- All libraries loaded from CDN — no npm, no bundlers
- Database tables created in `coding_api.php` on first request
- File paths always validated with `realpath()` to prevent directory traversal
- Coding memory is fully isolated from Kali's main memory tables
- Settings stored in localStorage under `coding_settings` key
