"""
Database Connection Management
=============================

Handles SQLite connections, schema initialization, and database lifecycle.
"""

import sqlite3
import os
import json
import logging
from datetime import datetime
from pathlib import Path
from typing import Optional, List, Dict, Any, Tuple
from contextlib import contextmanager

logger = logging.getLogger(__name__)

# Database path
DB_DIR = Path(__file__).parent.parent
DB_PATH = DB_DIR / "kali_memory.db"
SCHEMA_PATH = Path(__file__).parent / "schema.sql"

class MemoryDB:
    """
    Main database interface for Kali's memory system.
    
    Features:
    - Automatic schema initialization
    - Connection pooling (context managers)
    - Full-text search via FTS5
    - Backup and restore
    - Migration support
    """
    
    def __init__(self, db_path: Optional[str] = None):
        self.db_path = db_path or str(DB_PATH)
        self._ensure_directory()
        self._init_database()
        
    def _ensure_directory(self):
        """Ensure database directory exists."""
        Path(self.db_path).parent.mkdir(parents=True, exist_ok=True)
        
    def _init_database(self):
        """Initialize database with schema if new."""
        if not os.path.exists(self.db_path) or os.path.getsize(self.db_path) == 0:
            logger.info("Initializing new memory database...")
            self._apply_schema()
            logger.info(f"Database initialized at {self.db_path}")
            
    def _apply_schema(self):
        """Apply schema.sql to database."""
        with self._get_connection() as conn:
            with open(SCHEMA_PATH, 'r') as f:
                schema = f.read()
            conn.executescript(schema)
            conn.commit()
            
    @contextmanager
    def _get_connection(self):
        """Get database connection with performance optimizations."""
        conn = sqlite3.connect(self.db_path)
        conn.row_factory = sqlite3.Row  # Enable dict-like access
        # Performance optimizations
        conn.execute("PRAGMA foreign_keys = ON")  # Enforce relationships
        conn.execute("PRAGMA journal_mode = WAL")  # Write-ahead logging for concurrency
        conn.execute("PRAGMA synchronous = NORMAL")  # Balance safety and speed
        conn.execute("PRAGMA cache_size = -2000")  # 2MB cache
        conn.execute("PRAGMA temp_store = MEMORY")  # Keep temp tables in RAM
        conn.execute("PRAGMA mmap_size = 268435456")  # 256MB memory map
        try:
            yield conn
        finally:
            conn.close()
            
    def get_connection(self):
        """Public context manager for raw connections."""
        return self._get_connection()
        
    # =========================================================================
    # SESSION MANAGEMENT
    # =========================================================================
    
    def create_session(self, session_key: str, label: Optional[str] = None,
                       agent_id: Optional[str] = None, 
                       channel: Optional[str] = None,
                       metadata: Optional[Dict] = None) -> int:
        """
        Create a new conversation session.
        
        Returns:
            int: Session ID
        """
        with self._get_connection() as conn:
            cursor = conn.execute(
                """INSERT INTO sessions (session_key, label, agent_id, channel, metadata)
                   VALUES (?, ?, ?, ?, ?)""",
                (session_key, label, agent_id, channel, 
                 json.dumps(metadata) if metadata else None)
            )
            conn.commit()
            return cursor.lastrowid
            
    def get_session(self, session_key: str) -> Optional[Dict]:
        """Get session by key."""
        with self._get_connection() as conn:
            row = conn.execute(
                "SELECT * FROM sessions WHERE session_key = ?",
                (session_key,)
            ).fetchone()
            return dict(row) if row else None
            
    def get_or_create_session(self, session_key: str, **kwargs) -> Tuple[int, bool]:
        """
        Get existing session or create new one.
        
        Returns:
            Tuple of (session_id, was_created)
        """
        existing = self.get_session(session_key)
        if existing:
            return existing['id'], False
        return self.create_session(session_key, **kwargs), True
        
    def list_sessions(self, limit: int = 100, offset: int = 0) -> List[Dict]:
        """List all sessions ordered by most recent."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT * FROM sessions 
                   ORDER BY updated_at DESC 
                   LIMIT ? OFFSET ?""",
                (limit, offset)
            ).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # MESSAGE OPERATIONS
    # =========================================================================
    
    def store_message(self, session_key: str, role: str, content: str,
                      message_id: Optional[str] = None,
                      parent_id: Optional[int] = None,
                      model: Optional[str] = None,
                      thinking: Optional[str] = None,
                      tools_used: Optional[List] = None,
                      execution_time_ms: Optional[int] = None,
                      tokens_used: Optional[int] = None,
                      metadata: Optional[Dict] = None) -> int:
        """
        Store a message in the database.
        
        Returns:
            int: Message ID
        """
        # Get or create session
        session_id, _ = self.get_or_create_session(session_key)
        
        with self._get_connection() as conn:
            cursor = conn.execute(
                """INSERT INTO messages 
                   (session_id, message_id, parent_id, role, content, model,
                    thinking, tools_used, execution_time_ms, tokens_used, metadata)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                (session_id, message_id, parent_id, role, content, model,
                 thinking, json.dumps(tools_used) if tools_used else None,
                 execution_time_ms, tokens_used,
                 json.dumps(metadata) if metadata else None)
            )
            conn.commit()
            return cursor.lastrowid
            
    def get_messages(self, session_key: Optional[str] = None,
                     limit: int = 100, offset: int = 0) -> List[Dict]:
        """Get messages, optionally filtered by session."""
        with self._get_connection() as conn:
            if session_key:
                rows = conn.execute(
                    """SELECT m.*, s.session_key, s.label as session_label
                       FROM messages m
                       JOIN sessions s ON m.session_id = s.id
                       WHERE s.session_key = ?
                       ORDER BY m.timestamp DESC
                       LIMIT ? OFFSET ?""",
                    (session_key, limit, offset)
                ).fetchall()
            else:
                rows = conn.execute(
                    """SELECT m.*, s.session_key, s.label as session_label
                       FROM messages m
                       JOIN sessions s ON m.session_id = s.id
                       ORDER BY m.timestamp DESC
                       LIMIT ? OFFSET ?""",
                    (limit, offset)
                ).fetchall()
            return [dict(row) for row in rows]
            
    def get_conversation(self, session_key: str) -> List[Dict]:
        """Get full conversation thread for a session."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT m.*, s.session_key
                   FROM messages m
                   JOIN sessions s ON m.session_id = s.id
                   WHERE s.session_key = ?
                   ORDER BY m.timestamp ASC""",
                (session_key,)
            ).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # FULL-TEXT SEARCH
    # =========================================================================
    
    def search(self, query: str, limit: int = 50) -> List[Dict]:
        """
        Full-text search across all messages.
        
        Supports FTS5 query syntax:
        - Simple terms: "security tools"
        - Phrases: "\"artificial intelligence\""
        - AND/OR: "security AND tools"
        - Prefix: "sec*"
        - NEAR: "security NEAR/5 tools"
        """
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT m.*, s.session_key, s.label as session_label,
                          rank as relevance_score
                   FROM messages_fts fts
                   JOIN messages m ON fts.rowid = m.id
                   JOIN sessions s ON m.session_id = s.id
                   WHERE messages_fts MATCH ?
                   ORDER BY rank
                   LIMIT ?""",
                (query, limit)
            ).fetchall()
            return [dict(row) for row in rows]
            
    def search_by_role(self, query: str, role: str, limit: int = 50) -> List[Dict]:
        """Search within specific role (user/assistant/system/tool)."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT m.*, s.session_key, s.label as session_label,
                          rank as relevance_score
                   FROM messages_fts fts
                   JOIN messages m ON fts.rowid = m.id
                   JOIN sessions s ON m.session_id = s.id
                   WHERE messages_fts MATCH ? AND m.role = ?
                   ORDER BY rank
                   LIMIT ?""",
                (query, role, limit)
            ).fetchall()
            return [dict(row) for row in rows]
            
    def search_in_session(self, session_key: str, query: str, 
                          limit: int = 50) -> List[Dict]:
        """Search within a specific session."""
        session = self.get_session(session_key)
        if not session:
            return []
            
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT m.*, s.session_key, s.label as session_label,
                          rank as relevance_score
                   FROM messages_fts fts
                   JOIN messages m ON fts.rowid = m.id
                   JOIN sessions s ON m.session_id = s.id
                   WHERE messages_fts MATCH ? AND m.session_id = ?
                   ORDER BY rank
                   LIMIT ?""",
                (query, session['id'], limit)
            ).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # TOPIC MANAGEMENT
    # =========================================================================
    
    def create_topic(self, name: str, description: Optional[str] = None,
                     category: Optional[str] = None) -> int:
        """Create or get existing topic."""
        with self._get_connection() as conn:
            # Try to get existing
            row = conn.execute(
                "SELECT id FROM topics WHERE name = ?",
                (name,)
            ).fetchone()
            
            if row:
                # Update occurrence count
                conn.execute(
                    """UPDATE topics SET 
                       occurrence_count = occurrence_count + 1,
                       last_seen = CURRENT_TIMESTAMP
                       WHERE id = ?""",
                    (row['id'],)
                )
                conn.commit()
                return row['id']
            else:
                # Create new
                cursor = conn.execute(
                    """INSERT INTO topics (name, description, category)
                       VALUES (?, ?, ?)""",
                    (name, description, category)
                )
                conn.commit()
                return cursor.lastrowid
                
    def tag_message_with_topic(self, message_id: int, topic_id: int,
                               relevance: float = 1.0):
        """Associate a topic with a message."""
        with self._get_connection() as conn:
            conn.execute(
                """INSERT OR REPLACE INTO message_topics 
                   (message_id, topic_id, relevance_score)
                   VALUES (?, ?, ?)""",
                (message_id, topic_id, relevance)
            )
            conn.commit()
            
    def get_topics(self, limit: int = 100) -> List[Dict]:
        """Get all topics ordered by occurrence."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT * FROM topics 
                   ORDER BY occurrence_count DESC, last_seen DESC
                   LIMIT ?""",
                (limit,)
            ).fetchall()
            return [dict(row) for row in rows]
            
    def get_message_topics(self, message_id: int) -> List[Dict]:
        """Get topics for a specific message."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT t.*, mt.relevance_score
                   FROM topics t
                   JOIN message_topics mt ON t.id = mt.topic_id
                   WHERE mt.message_id = ?""",
                (message_id,)
            ).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # DECISION TRACKING
    # =========================================================================
    
    def record_decision(self, session_key: str, title: str,
                        description: Optional[str] = None,
                        decision_type: str = 'other',
                        message_id: Optional[int] = None,
                        context_summary: Optional[str] = None) -> int:
        """Record an important decision."""
        session_id, _ = self.get_or_create_session(session_key)
        
        with self._get_connection() as conn:
            cursor = conn.execute(
                """INSERT INTO decisions 
                   (session_id, message_id, title, description, 
                    decision_type, context_summary)
                   VALUES (?, ?, ?, ?, ?, ?)""",
                (session_id, message_id, title, description,
                 decision_type, context_summary)
            )
            conn.commit()
            return cursor.lastrowid
            
    def get_decisions(self, status: Optional[str] = None,
                      decision_type: Optional[str] = None) -> List[Dict]:
        """Get decisions with optional filtering."""
        with self._get_connection() as conn:
            query = """SELECT d.*, s.session_key, s.label as session_label
                       FROM decisions d
                       JOIN sessions s ON d.session_id = s.id"""
            params = []
            
            conditions = []
            if status:
                conditions.append("d.status = ?")
                params.append(status)
            if decision_type:
                conditions.append("d.decision_type = ?")
                params.append(decision_type)
                
            if conditions:
                query += " WHERE " + " AND ".join(conditions)
                
            query += " ORDER BY d.made_at DESC"
            
            rows = conn.execute(query, params).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # TAG OPERATIONS
    # =========================================================================
    
    def create_tag(self, name: str, color: Optional[str] = None) -> int:
        """Create a new tag."""
        with self._get_connection() as conn:
            cursor = conn.execute(
                "INSERT OR IGNORE INTO tags (name, color) VALUES (?, ?)",
                (name, color)
            )
            conn.commit()
            return cursor.lastrowid
            
    def tag_message(self, message_id: int, tag_name: str):
        """Tag a message with a tag name (creates tag if needed)."""
        with self._get_connection() as conn:
            # Get or create tag
            row = conn.execute(
                "SELECT id FROM tags WHERE name = ?",
                (tag_name,)
            ).fetchone()
            
            if row:
                tag_id = row['id']
            else:
                cursor = conn.execute(
                    "INSERT INTO tags (name) VALUES (?)",
                    (tag_name,)
                )
                tag_id = cursor.lastrowid
                
            # Tag the message
            conn.execute(
                """INSERT OR IGNORE INTO message_tags (message_id, tag_id)
                   VALUES (?, ?)""",
                (message_id, tag_id)
            )
            conn.commit()
            
    def get_tags(self) -> List[Dict]:
        """Get all tags."""
        with self._get_connection() as conn:
            rows = conn.execute(
                """SELECT t.*, COUNT(mt.message_id) as message_count
                   FROM tags t
                   LEFT JOIN message_tags mt ON t.id = mt.tag_id
                   GROUP BY t.id
                   ORDER BY message_count DESC"""
            ).fetchall()
            return [dict(row) for row in rows]
            
    # =========================================================================
    # STATISTICS & ANALYTICS
    # =========================================================================
    
    def get_stats(self) -> Dict:
        """Get database statistics."""
        with self._get_connection() as conn:
            stats = {}
            
            # Count tables
            stats['total_sessions'] = conn.execute(
                "SELECT COUNT(*) FROM sessions"
            ).fetchone()[0]
            
            stats['total_messages'] = conn.execute(
                "SELECT COUNT(*) FROM messages"
            ).fetchone()[0]
            
            stats['total_topics'] = conn.execute(
                "SELECT COUNT(*) FROM topics"
            ).fetchone()[0]
            
            stats['total_decisions'] = conn.execute(
                "SELECT COUNT(*) FROM decisions"
            ).fetchone()[0]
            
            stats['total_tags'] = conn.execute(
                "SELECT COUNT(*) FROM tags"
            ).fetchone()[0]
            
            # Date range
            row = conn.execute(
                """SELECT 
                    MIN(created_at) as first_session,
                    MAX(updated_at) as last_activity
                   FROM sessions"""
            ).fetchone()
            stats['first_session'] = row['first_session']
            stats['last_activity'] = row['last_activity']
            
            # Messages by role
            role_counts = conn.execute(
                """SELECT role, COUNT(*) as count
                   FROM messages
                   GROUP BY role"""
            ).fetchall()
            stats['messages_by_role'] = {r['role']: r['count'] for r in role_counts}
            
            return stats
            
    # =========================================================================
    # BACKUP & MAINTENANCE
    # =========================================================================
    
    def backup(self, backup_path: Optional[str] = None) -> str:
        """Create a backup of the database."""
        if backup_path is None:
            timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
            backup_path = str(DB_DIR / f"kali_memory_backup_{timestamp}.db")
            
        with self._get_connection() as conn:
            backup_conn = sqlite3.connect(backup_path)
            conn.backup(backup_conn)
            backup_conn.close()
            
        logger.info(f"Database backed up to {backup_path}")
        return backup_path
        
    def export_to_markdown(self, output_dir: str, session_key: Optional[str] = None):
        """Export conversations back to markdown format."""
        output_path = Path(output_dir)
        output_path.mkdir(parents=True, exist_ok=True)
        
        with self._get_connection() as conn:
            if session_key:
                sessions = [self.get_session(session_key)]
            else:
                sessions = self.list_sessions(limit=10000)
                
            for session in sessions:
                if not session:
                    continue
                    
                messages = self.get_conversation(session['session_key'])
                if not messages:
                    continue
                    
                # Generate filename
                date_str = session['created_at'][:10]  # YYYY-MM-DD
                filename = f"{date_str}_{session['session_key'][:8]}.md"
                filepath = output_path / filename
                
                # Write markdown
                with open(filepath, 'w') as f:
                    f.write(f"# Session: {session['label'] or session['session_key']}\n\n")
                    f.write(f"**Created**: {session['created_at']}\n")
                    f.write(f"**Messages**: {len(messages)}\n\n")
                    f.write("---\n\n")
                    
                    for msg in messages:
                        role = msg['role'].upper()
                        f.write(f"## {role} ({msg['timestamp']})\n\n")
                        f.write(f"{msg['content']}\n\n")
                        
                        if msg['thinking']:
                            f.write(f"**Thinking**: {msg['thinking']}\n\n")
                            
                        f.write("---\n\n")
                        
        logger.info(f"Exported to {output_dir}")
        
    def optimize(self):
        """Run database optimization (VACUUM, ANALYZE)."""
        with self._get_connection() as conn:
            conn.execute("VACUUM")
            conn.execute("ANALYZE")
            conn.commit()
            logger.info("Database optimized")

# Global instance for convenience
_db_instance = None

def get_db() -> MemoryDB:
    """Get or create global database instance."""
    global _db_instance
    if _db_instance is None:
        _db_instance = MemoryDB()
    return _db_instance
