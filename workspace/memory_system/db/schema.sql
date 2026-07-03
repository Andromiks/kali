-- ============================================================================
-- KALI MEMORY DATABASE SCHEMA
-- Version: 1.0.0
-- Description: Production-ready schema for AI assistant memory system
-- Features: FTS5 search, relationships, versioning, future-proof design
-- ============================================================================

-- Enable foreign keys
PRAGMA foreign_keys = ON;

-- ============================================================================
-- CORE TABLES
-- ============================================================================

-- Sessions table - Stores conversation sessions
CREATE TABLE IF NOT EXISTS sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_key TEXT UNIQUE NOT NULL,
    label TEXT,
    agent_id TEXT,
    channel TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    message_count INTEGER DEFAULT 0,
    metadata TEXT  -- JSON blob for flexible metadata
);

-- Messages table - Stores individual messages
CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    message_id TEXT,  -- Original message ID from channel
    parent_id INTEGER,  -- For threaded conversations
    role TEXT NOT NULL CHECK(role IN ('user', 'assistant', 'system', 'tool')),
    content TEXT NOT NULL,
    timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
    model TEXT,  -- AI model used for response
    thinking TEXT,  -- Reasoning/thought process
    tools_used TEXT,  -- JSON array of tools called
    execution_time_ms INTEGER,
    tokens_used INTEGER,
    has_attachments BOOLEAN DEFAULT 0,
    metadata TEXT,  -- JSON blob for flexible metadata
    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
    FOREIGN KEY (parent_id) REFERENCES messages(id) ON DELETE CASCADE
);

-- Topics table - Extracted key topics/concepts from conversations
CREATE TABLE IF NOT EXISTS topics (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    category TEXT,
    first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
    occurrence_count INTEGER DEFAULT 1,
    importance_score REAL DEFAULT 0.0  -- 0.0 to 1.0
);

-- Message-Topic junction table
CREATE TABLE IF NOT EXISTS message_topics (
    message_id INTEGER NOT NULL,
    topic_id INTEGER NOT NULL,
    relevance_score REAL DEFAULT 1.0,
    PRIMARY KEY (message_id, topic_id),
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    FOREIGN KEY (topic_id) REFERENCES topics(id) ON DELETE CASCADE
);

-- Decisions table - Important decisions made in conversations
CREATE TABLE IF NOT EXISTS decisions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NOT NULL,
    message_id INTEGER,
    title TEXT NOT NULL,
    description TEXT,
    decision_type TEXT CHECK(decision_type IN ('technical', 'preference', 'policy', 'strategy', 'other')),
    made_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    status TEXT DEFAULT 'active' CHECK(status IN ('active', 'superseded', 'reversed')),
    superseded_by INTEGER,
    context_summary TEXT,
    FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE SET NULL,
    FOREIGN KEY (superseded_by) REFERENCES decisions(id)
);

-- Tags table - Flexible tagging system
CREATE TABLE IF NOT EXISTS tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    color TEXT DEFAULT '#666666',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Message-Tag junction table
CREATE TABLE IF NOT EXISTS message_tags (
    message_id INTEGER NOT NULL,
    tag_id INTEGER NOT NULL,
    added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, tag_id),
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
);

-- Patterns table - Detected behavioral patterns (for ML features)
CREATE TABLE IF NOT EXISTS patterns (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    pattern_type TEXT NOT NULL,
    description TEXT,
    first_detected DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_detected DATETIME DEFAULT CURRENT_TIMESTAMP,
    occurrence_count INTEGER DEFAULT 1,
    confidence REAL DEFAULT 0.0,
    sample_messages TEXT  -- JSON array of message IDs
);

-- Schema version tracking
CREATE TABLE IF NOT EXISTS schema_version (
    version INTEGER PRIMARY KEY,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    description TEXT
);

-- ============================================================================
-- FTS5 VIRTUAL TABLES (Full-Text Search)
-- ============================================================================

-- FTS5 table for message content
CREATE VIRTUAL TABLE IF NOT EXISTS messages_fts USING fts5(
    content,
    role,
    session_id UNINDEXED,  -- Not searchable, just for joins
    tokenize='porter'  -- Stemming support
);

-- FTS5 table for topics
CREATE VIRTUAL TABLE IF NOT EXISTS topics_fts USING fts5(
    name,
    description,
    topic_id UNINDEXED,
    tokenize='porter'
);

-- FTS5 table for decisions
CREATE VIRTUAL TABLE IF NOT EXISTS decisions_fts USING fts5(
    title,
    description,
    decision_id UNINDEXED,
    tokenize='porter'
);

-- ============================================================================
-- INDEXES FOR PERFORMANCE
-- ============================================================================

-- Session indexes
CREATE INDEX IF NOT EXISTS idx_sessions_created ON sessions(created_at);
CREATE INDEX IF NOT EXISTS idx_sessions_channel ON sessions(channel);
CREATE INDEX IF NOT EXISTS idx_sessions_key ON sessions(session_key);

-- Message indexes
CREATE INDEX IF NOT EXISTS idx_messages_session ON messages(session_id);
CREATE INDEX IF NOT EXISTS idx_messages_timestamp ON messages(timestamp);
CREATE INDEX IF NOT EXISTS idx_messages_role ON messages(role);
CREATE INDEX IF NOT EXISTS idx_messages_parent ON messages(parent_id);

-- Topic indexes
CREATE INDEX IF NOT EXISTS idx_topics_name ON topics(name);
CREATE INDEX IF NOT EXISTS idx_topics_category ON topics(category);

-- Decision indexes
CREATE INDEX IF NOT EXISTS idx_decisions_session ON decisions(session_id);
CREATE INDEX IF NOT EXISTS idx_decisions_status ON decisions(status);
CREATE INDEX IF NOT EXISTS idx_decisions_type ON decisions(decision_type);

-- Pattern indexes
CREATE INDEX IF NOT EXISTS idx_patterns_type ON patterns(pattern_type);

-- ============================================================================
-- TRIGGERS FOR AUTOMATIC UPDATES
-- ============================================================================

-- Update session message count on insert
CREATE TRIGGER IF NOT EXISTS update_session_count_insert
AFTER INSERT ON messages
BEGIN
    UPDATE sessions SET 
        message_count = message_count + 1,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = NEW.session_id;
END;

-- Update session message count on delete
CREATE TRIGGER IF NOT EXISTS update_session_count_delete
AFTER DELETE ON messages
BEGIN
    UPDATE sessions SET 
        message_count = message_count - 1,
        updated_at = CURRENT_TIMESTAMP
    WHERE id = OLD.session_id;
END;

-- Sync messages to FTS5 on insert
CREATE TRIGGER IF NOT EXISTS messages_fts_insert
AFTER INSERT ON messages
BEGIN
    INSERT INTO messages_fts(content, role, session_id, rowid)
    VALUES(NEW.content, NEW.role, NEW.session_id, NEW.id);
END;

-- Sync messages to FTS5 on update
CREATE TRIGGER IF NOT EXISTS messages_fts_update
AFTER UPDATE ON messages
BEGIN
    UPDATE messages_fts SET 
        content = NEW.content,
        role = NEW.role
    WHERE rowid = NEW.id;
END;

-- Remove from FTS5 on delete
CREATE TRIGGER IF NOT EXISTS messages_fts_delete
AFTER DELETE ON messages
BEGIN
    DELETE FROM messages_fts WHERE rowid = OLD.id;
END;

-- ============================================================================
-- INITIAL DATA
-- ============================================================================

-- Insert schema version
INSERT OR IGNORE INTO schema_version (version, description) 
VALUES (1, 'Initial schema with sessions, messages, topics, decisions, and FTS5');

-- Insert default tags
INSERT OR IGNORE INTO tags (name, color) VALUES
    ('important', '#ff4444'),
    ('decision', '#44ff44'),
    ('question', '#4444ff'),
    ('code', '#ffaa00'),
    ('idea', '#aa00ff'),
    ('bug', '#ff0000'),
    ('feature', '#00ff00'),
    ('learning', '#00aaff');
