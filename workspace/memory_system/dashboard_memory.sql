-- Dashboard-Specific Memory Schema
-- 7-day rolling retention with automatic compaction
-- Tracks all Kali actions and cron jobs

-- Dashboard actions table - 7 day retention
CREATE TABLE IF NOT EXISTS dashboard_actions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id TEXT,
    action_type TEXT NOT NULL,  -- 'tool_call', 'message', 'cron_run', 'file_op', 'exec', 'browser', etc
    action_name TEXT,           -- specific tool or command
    input TEXT,                 -- what was requested
    output TEXT,                -- result summary
    status TEXT DEFAULT 'success', -- success, error, pending
    execution_time_ms INTEGER,
    metadata TEXT,              -- JSON with full details
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME DEFAULT (datetime('now', '+7 days'))
);

-- Cron job tracking
CREATE TABLE IF NOT EXISTS cron_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    job_id TEXT,
    job_name TEXT,
    schedule TEXT,
    action_type TEXT,           -- what the cron does
    last_run_at DATETIME,
    next_run_at DATETIME,
    status TEXT DEFAULT 'active',
    run_count INTEGER DEFAULT 0,
    last_result TEXT,           -- success/failure
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Dashboard chat memory (short term)
CREATE TABLE IF NOT EXISTS dashboard_chat (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    message_id TEXT UNIQUE,
    sender TEXT NOT NULL,       -- 'Master' or 'Kali'
    content TEXT NOT NULL,
    channel TEXT DEFAULT 'dashboard',
    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME DEFAULT (datetime('now', '+7 days'))
);

-- Kali evolution metrics
CREATE TABLE IF NOT EXISTS evolution_metrics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    metric_type TEXT,           -- 'memory_size', 'action_count', 'error_rate', 'response_time'
    value REAL,
    recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Indexes for performance
CREATE INDEX IF NOT EXISTS idx_actions_time ON dashboard_actions(created_at);
CREATE INDEX IF NOT EXISTS idx_actions_type ON dashboard_actions(action_type);
CREATE INDEX IF NOT EXISTS idx_actions_session ON dashboard_actions(session_id);
CREATE INDEX IF NOT EXISTS idx_cron_status ON cron_history(status);
CREATE INDEX IF NOT EXISTS idx_chat_time ON dashboard_chat(timestamp);
CREATE INDEX IF NOT EXISTS idx_chat_expires ON dashboard_chat(expires_at);

-- Auto-cleanup trigger for expired data
CREATE TRIGGER IF NOT EXISTS cleanup_expired_actions
AFTER INSERT ON dashboard_actions
BEGIN
    DELETE FROM dashboard_actions WHERE expires_at < datetime('now');
    DELETE FROM dashboard_chat WHERE expires_at < datetime('now');
END;

-- Initial schema version
INSERT OR IGNORE INTO schema_version (version, description) 
VALUES (2, 'Dashboard memory with 7-day retention and action tracking');
