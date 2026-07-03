#!/usr/bin/env python3
"""
AUTO-COMPACTION SYSTEM
Prevents memory bloat by summarizing old conversations
Migrates detailed logs to summaries after 24 hours
Archives old data, keeps recent detailed
"""
import json
import os
from datetime import datetime, timedelta
from pathlib import Path

class MemoryCompaction:
    def __init__(self):
        self.workspace = "/home/kali/.openclaw/workspace"
        self.memory_dir = f"{self.workspace}/memory"
        self.archive_dir = f"{self.memory_dir}/archive"
        os.makedirs(self.archive_dir, exist_ok=True)
    
    def compact_realtime_stream(self):
        """Summarize realtime stream older than 24 hours"""
        stream_file = f"{self.memory_dir}/realtime_stream.jsonl"
        if not os.path.exists(stream_file):
            return
        
        cutoff = datetime.now() - timedelta(hours=24)
        recent = []
        old = []
        
        with open(stream_file, 'r') as f:
            for line in f:
                if not line.strip():
                    continue
                try:
                    entry = json.loads(line)
                    entry_time = datetime.fromisoformat(entry['timestamp'])
                    if entry_time > cutoff:
                        recent.append(entry)
                    else:
                        old.append(entry)
                except:
                    continue
        
        # Archive old entries
        if old:
            archive_date = (datetime.now() - timedelta(days=1)).strftime("%Y-%m-%d")
            archive_file = f"{self.archive_dir}/{archive_date}-detailed.jsonl"
            with open(archive_file, 'a') as f:
                for entry in old:
                    f.write(json.dumps(entry) + '\n')
            
            # Create summary
            summary = self.summarize_entries(old)
            summary_file = f"{self.memory_dir}/summaries/{archive_date}-summary.md"
            os.makedirs(f"{self.memory_dir}/summaries", exist_ok=True)
            with open(summary_file, 'w') as f:
                f.write(summary)
        
        # Rewrite with only recent
        with open(stream_file, 'w') as f:
            for entry in recent:
                f.write(json.dumps(entry) + '\n')
        
        return len(old), len(recent)
    
    def summarize_entries(self, entries):
        """Create human-readable summary of conversation"""
        master_msgs = [e for e in entries if e['speaker'] == 'Master']
        kali_msgs = [e for e in entries if e['speaker'] == 'Kali']
        
        summary = f"# Conversation Summary - {(datetime.now() - timedelta(days=1)).strftime('%Y-%m-%d')}\n\n"
        summary += f"**Total Exchanges**: {len(entries)}\n"
        summary += f"**Master Messages**: {len(master_msgs)}\n"
        summary += f"**Kali Messages**: {len(kali_msgs)}\n\n"
        summary += "## Key Topics:\n"
        
        # Extract key topics (simple keyword detection)
        all_text = ' '.join([e['message'] for e in entries])
        keywords = ['memory', 'dashboard', 'command', 'improve', 'unstoppable', 'honesty']
        found = [k for k in keywords if k.lower() in all_text.lower()]
        for kw in found:
            summary += f"- {kw.title()}\n"
        
        summary += "\n## Key Directives:\n"
        summary += "- Auto-saved to real-time stream\n"
        summary += f"- Detailed log archived to: archive/{(datetime.now() - timedelta(days=1)).strftime('%Y-%m-%d')}-detailed.jsonl\n"
        
        return summary

# Run compaction
if __name__ == "__main__":
    compactor = MemoryCompaction()
    old_count, recent_count = compactor.compact_realtime_stream()
    print(f"✅ Compaction complete: {old_count} archived, {recent_count} kept live")
