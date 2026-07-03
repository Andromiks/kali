---
name: calendar-management
description: Manage calendar events in SQLite database.
---
# Calendar Management

## Database: /home/kali/.openclaw/workspace/memory_system/kali_memory.db
Table: kali_calendar (id, title, description, start_time, end_time, location, reminder, created_at)

## Operations
- List: SELECT * FROM kali_calendar WHERE start_time >= date('now') ORDER BY start_time
- Add: INSERT INTO kali_calendar (title, start_time, end_time, description) VALUES (...)
- Delete: DELETE FROM kali_calendar WHERE id = ?
- Search: SELECT * FROM kali_calendar WHERE title LIKE '%query%'

## Rules
- Use ISO format for dates (YYYY-MM-DD HH:MM)
- Always confirm with Master before deleting
