"""
Kali Memory Database Module
===========================

Provides SQLite-based memory storage with full-text search capabilities.

Usage:
    from memory_system.db import MemoryDB
    
    db = MemoryDB()
    db.store_message(session_key, role, content, metadata)
    results = db.search("security tools")
"""

from .connection import MemoryDB, get_db
from .models import Session, Message, Topic, Decision, Tag

__all__ = ['MemoryDB', 'get_db', 'Session', 'Message', 'Topic', 'Decision', 'Tag']
