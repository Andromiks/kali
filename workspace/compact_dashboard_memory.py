#!/usr/bin/env python3
"""
7-Day Dashboard Memory Compaction
Runs automatically to clean expired data
"""

import sqlite3
import os
import json
from datetime import datetime

DB_PATH = os.path.expanduser('~/.openclaw/workspace/memory_system/kali_memory.db')

def compact_memory():
    """Remove expired data and vacuum database"""
    stats = {
        'actions_deleted': 0,
        'chat_deleted': 0,
        'timestamp': datetime.now().isoformat()
    }
    
    try:
        with sqlite3.connect(DB_PATH) as conn:
            # Delete expired actions
            cursor = conn.execute('''
                DELETE FROM dashboard_actions 
                WHERE expires_at < datetime('now')
            ''')
            stats['actions_deleted'] = cursor.rowcount
            
            # Delete expired chat
            cursor = conn.execute('''
                DELETE FROM dashboard_chat 
                WHERE expires_at < datetime('now')
            ''')
            stats['chat_deleted'] = cursor.rowcount
            
            # Vacuum to reclaim space
            conn.execute('VACUUM')
            conn.commit()
        
        # Log compaction
        log_file = os.path.expanduser('~/.openclaw/workspace/memory_system/compaction.log')
        with open(log_file, 'a') as f:
            f.write(f"[{stats['timestamp']}] Compaction: {stats['actions_deleted']} actions, {stats['chat_deleted']} chat messages deleted\n")
        
        print(f"✅ Compaction complete: {stats['actions_deleted']} actions, {stats['chat_deleted']} chat deleted")
        return stats
        
    except Exception as e:
        print(f"❌ Compaction error: {e}")
        return {'error': str(e)}

def get_retention_stats():
    """Get current memory stats"""
    with sqlite3.connect(DB_PATH) as conn:
        total_actions = conn.execute('SELECT COUNT(*) FROM dashboard_actions').fetchone()[0]
        total_chat = conn.execute('SELECT COUNT(*) FROM dashboard_chat').fetchone()[0]
        expired_actions = conn.execute(
            "SELECT COUNT(*) FROM dashboard_actions WHERE expires_at < datetime('now')"
        ).fetchone()[0]
        expired_chat = conn.execute(
            "SELECT COUNT(*) FROM dashboard_chat WHERE expires_at < datetime('now')"
        ).fetchone()[0]
        
        return {
            'total_actions': total_actions,
            'total_chat': total_chat,
            'expired_actions': expired_actions,
            'expired_chat': expired_chat,
            'database_size_mb': round(os.path.getsize(DB_PATH) / 1024 / 1024, 2)
        }

if __name__ == "__main__":
    import sys
    
    if len(sys.argv) > 1 and sys.argv[1] == '--stats':
        stats = get_retention_stats()
        print(json.dumps(stats, indent=2))
    else:
        stats = compact_memory()
        print(json.dumps(stats, indent=2))
