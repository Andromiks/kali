"""
Kali Memory System
==================

Advanced SQL-based memory system with full-text search, analytics, and backup.

Features:
- SQLite database with FTS5 full-text search
- Automatic backups
- Dashboard integration
- Export to PostgreSQL (future)

Usage:
    from memory_system import get_db, get_backup_manager
    
    # Store memory
    db = get_db()
    db.store_message('session-001', 'user', 'Hello Kali!')
    
    # Search
    results = db.search('security tools')
    
    # Backup
    backup = get_backup_manager()
    backup.create_sqlite_backup()
"""

from memory_system.db import MemoryDB, get_db

try:
    from memory_system.backup import BackupManager, get_backup_manager
except ImportError:
    get_backup_manager = None

__version__ = '1.0.0'
__all__ = ['MemoryDB', 'get_db', 'get_backup_manager']
