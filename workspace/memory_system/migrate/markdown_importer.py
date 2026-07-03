"""
Markdown to SQL Migration Tool
==============================

Imports existing markdown memory files into the SQL database.

Usage:
    python -m memory_system.migrate.markdown_importer
"""

import os
import re
import json
from datetime import datetime
from pathlib import Path
from typing import List, Dict, Optional
import sys

# Add workspace to path
sys.path.insert(0, '/home/kali/.openclaw/workspace')
from memory_system.db import get_db

class MarkdownImporter:
    """Imports markdown memory files into SQL database."""
    
    def __init__(self):
        self.db = get_db()
        self.memory_dir = Path('/home/kali/.openclaw/workspace/memory')
        self.imported_count = 0
        self.errors = []
        
    def parse_daily_memory_file(self, filepath: Path) -> List[Dict]:
        """
        Parse a daily memory markdown file into structured data.
        
        Expected format:
        # Chat Message - 2026-02-01 14:30:45
        **From: Master**
        **Message**: Hello Kali
        **Session**: webchat
        """
        messages = []
        content = filepath.read_text(encoding='utf-8')
        
        # Pattern for chat messages
        chat_pattern = r'# Chat Message - (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\n\*\*From: ([^\*]+)\*\*\n\*\*Message\*\*: ([^\n]+)(?:\n\*\*Session\*\*: ([^\n]+))?'
        
        for match in re.finditer(chat_pattern, content):
            timestamp_str, sender, message, session = match.groups()
            
            try:
                timestamp = datetime.strptime(timestamp_str, '%Y-%m-%d %H:%M:%S')
            except:
                timestamp = datetime.now()
            
            # Determine role from sender
            role = 'assistant' if 'kali' in sender.lower() else 'user'
            session_key = session or f"imported-{filepath.stem}"
            
            messages.append({
                'timestamp': timestamp.isoformat(),
                'role': role,
                'content': message.strip(),
                'session_key': session_key,
                'sender': sender.strip()
            })
        
        return messages
    
    def parse_generic_markdown(self, filepath: Path) -> List[Dict]:
        """
        Parse generic markdown files that don't follow chat format.
        Extracts sections as separate messages.
        """
        messages = []
        content = filepath.read_text(encoding='utf-8')
        
        # Create a single session for this file
        session_key = f"markdown-{filepath.stem}"
        
        # Split by headers
        sections = re.split(r'\n##?\s+', content)
        
        for i, section in enumerate(sections):
            if not section.strip():
                continue
                
            # First section might be the title
            if i == 0 and not section.startswith('**'):
                # This is likely the file title/header
                messages.append({
                    'timestamp': datetime.now().isoformat(),
                    'role': 'system',
                    'content': f"# {filepath.name}\n\n{section[:1000]}",
                    'session_key': session_key,
                    'sender': 'system'
                })
            else:
                # Regular section
                messages.append({
                    'timestamp': datetime.now().isoformat(),
                    'role': 'system',
                    'content': section[:2000],  # Limit size
                    'session_key': session_key,
                    'sender': 'system'
                })
        
        return messages
    
    def import_file(self, filepath: Path) -> int:
        """Import a single markdown file. Returns number of messages imported."""
        try:
            # Try chat format first
            messages = self.parse_daily_memory_file(filepath)
            
            # If no chat messages found, try generic markdown
            if not messages:
                messages = self.parse_generic_markdown(filepath)
            
            # Store messages
            count = 0
            for msg in messages:
                self.db.store_message(
                    session_key=msg['session_key'],
                    role=msg['role'],
                    content=msg['content'],
                    metadata={'imported_from': str(filepath), 'original_sender': msg.get('sender')}
                )
                count += 1
            
            return count
            
        except Exception as e:
            self.errors.append(f"{filepath}: {str(e)}")
            return 0
    
    def import_all(self) -> Dict:
        """Import all markdown files from memory directory."""
        if not self.memory_dir.exists():
            return {'error': 'Memory directory not found'}
        
        # Find all markdown files
        md_files = list(self.memory_dir.glob('*.md'))
        
        print(f"📁 Found {len(md_files)} markdown files to import")
        
        total_messages = 0
        imported_files = 0
        
        for filepath in md_files:
            print(f"🔄 Importing {filepath.name}...", end=' ')
            count = self.import_file(filepath)
            total_messages += count
            if count > 0:
                imported_files += 1
                print(f"✅ {count} messages")
            else:
                print("⚠️ No messages extracted")
        
        result = {
            'files_processed': len(md_files),
            'files_imported': imported_files,
            'total_messages': total_messages,
            'errors': self.errors
        }
        
        print(f"\n🎉 Migration Complete!")
        print(f"   Files processed: {result['files_processed']}")
        print(f"   Files with data: {result['files_imported']}")
        print(f"   Total messages: {result['total_messages']}")
        
        if self.errors:
            print(f"   Errors: {len(self.errors)}")
        
        return result
    
    def import_specific_topics(self):
        """Extract and import topics from existing knowledge files."""
        knowledge_files = {
            'KALI_TOOLS_COMPLETE_REFERENCE.md': 'Kali Tools',
            'KALI_QUICK_REFERENCE.md': 'Quick Reference',
        }
        
        for filename, category in knowledge_files.items():
            filepath = Path('/home/kali/.openclaw/workspace') / filename
            if filepath.exists():
                print(f"🏷️ Extracting topics from {filename}...")
                
                # Create topic entries for major sections
                content = filepath.read_text(encoding='utf-8')
                
                # Extract tool names and categories
                tool_pattern = r'^##?\s+(.+)$'
                for match in re.finditer(tool_pattern, content, re.MULTILINE):
                    topic_name = match.group(1).strip()
                    if len(topic_name) < 50:  # Reasonable topic name
                        try:
                            self.db.create_topic(
                                name=topic_name,
                                category=category,
                                description=f"Imported from {filename}"
                            )
                        except:
                            pass  # Topic might already exist

def run_migration():
    """Run the full migration process."""
    print("=" * 60)
    print("🧠 KALI MEMORY MIGRATION TOOL")
    print("   Markdown → SQL Database")
    print("=" * 60)
    print()
    
    importer = MarkdownImporter()
    
    # Import chat messages
    result = importer.import_all()
    
    # Import topics
    importer.import_specific_topics()
    
    # Show final stats
    print("\n📊 Database Statistics:")
    stats = importer.db.get_stats()
    print(f"   Sessions: {stats['total_sessions']}")
    print(f"   Messages: {stats['total_messages']}")
    print(f"   Topics: {stats['total_topics']}")
    print(f"   Decisions: {stats['total_decisions']}")
    
    print("\n✅ Migration complete! SQL database is ready.")
    
    return result

if __name__ == '__main__':
    run_migration()
