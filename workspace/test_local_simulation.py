#!/usr/bin/env python3
"""
Local Simulation of Organized Backup
Creates the structure locally to demonstrate organization
"""

import os
import sys
import shutil
import gzip
import hashlib
import json
from datetime import datetime
from pathlib import Path

WORKSPACE = Path('/home/kali/.openclaw/workspace')
SIMULATION_DIR = WORKSPACE / 'backup_simulation'

def calculate_hash(filepath):
    """Calculate SHA256 hash"""
    sha256 = hashlib.sha256()
    with open(filepath, 'rb') as f:
        for chunk in iter(lambda: f.read(8192), b''):
            sha256.update(chunk)
    return sha256.hexdigest()

def main():
    """Run local backup simulation"""
    print("=" * 70)
    print("🗄️  LOCAL BACKUP SIMULATION")
    print("=" * 70)
    
    now = datetime.now()
    date_str = now.strftime('%Y-%m-%d')
    time_str = now.strftime('%H%M%S')
    
    # Clean previous simulation
    if SIMULATION_DIR.exists():
        shutil.rmtree(SIMULATION_DIR)
        print("🧹 Cleaned previous simulation")
    
    # Create simulation structure
    SIMULATION_DIR.mkdir(parents=True)
    (SIMULATION_DIR / 'by-date' / date_str).mkdir(parents=True)
    (SIMULATION_DIR / 'by-type' / 'database' / date_str).mkdir(parents=True)
    (SIMULATION_DIR / 'by-type' / 'sessions' / date_str).mkdir(parents=True)
    (SIMULATION_DIR / 'latest').mkdir(parents=True)
    
    print(f"📁 Created simulation at: {SIMULATION_DIR}")
    print(f"📅 Date folder: {date_str}")
    print("-" * 70)
    
    # Import database
    sys.path.insert(0, str(WORKSPACE))
    from memory_system.db import get_db
    db = get_db()
    stats = db.get_stats()
    
    # Step 1: Backup database
    print("\n1️⃣  Backing up database...")
    db_path = WORKSPACE / 'memory_system' / 'kali_memory.db'
    source_hash = calculate_hash(db_path)
    source_size = db_path.stat().st_size
    
    # Create in multiple locations
    backup_locations = [
        SIMULATION_DIR / 'by-date' / date_str / f'database_{time_str}.db.gz',
        SIMULATION_DIR / 'by-type' / 'database' / date_str / f'kali_memory_{time_str}.db.gz',
        SIMULATION_DIR / 'latest' / 'kali_memory_latest.db.gz',
    ]
    
    for backup_path in backup_locations:
        with open(db_path, 'rb') as f_in:
            with gzip.open(backup_path, 'wb') as f_out:
                shutil.copyfileobj(f_in, f_out)
        
        # Verify hash
        with gzip.open(backup_path, 'rb') as f:
            sha256 = hashlib.sha256()
            while True:
                chunk = f.read(8192)
                if not chunk:
                    break
                sha256.update(chunk)
            backup_hash = sha256.hexdigest()
        
        assert backup_hash == source_hash, "Hash mismatch!"
        
        # Create verify file
        verify = {
            'timestamp': now.isoformat(),
            'source_hash': source_hash,
            'backup_hash': backup_hash,
            'source_size': source_size,
            'backup_size': backup_path.stat().st_size,
            'verified': True,
            'integrity': 'PASSED'
        }
        with open(str(backup_path) + '.verify', 'w') as f:
            json.dump(verify, f, indent=2)
    
    print(f"   ✅ Database: {len(backup_locations)} copies")
    print(f"   ✅ Size: {source_size:,} bytes → {backup_locations[0].stat().st_size:,} bytes (compressed)")
    print(f"   ✅ Hash: {source_hash[:16]}... (verified)")
    
    # Step 2: Export sessions
    print("\n2️⃣  Exporting sessions...")
    sessions = db.list_sessions(limit=100)
    sessions_dir = SIMULATION_DIR / 'by-type' / 'sessions' / date_str
    
    for session in sessions:
        messages = db.get_messages(session_key=session['session_key'])
        session_data = {
            'session': session,
            'messages': messages,
            'exported_at': now.isoformat(),
            'message_count': len(messages)
        }
        
        session_file = sessions_dir / f"session_{session['session_key']}_{time_str}.json"
        with open(session_file, 'w') as f:
            json.dump(session_data, f, indent=2, default=str)
    
    print(f"   ✅ {len(sessions)} sessions exported as JSON")
    
    # Step 3: Copy markdown files
    print("\n3️⃣  Copying markdown files...")
    exports_dir = SIMULATION_DIR / 'by-date' / date_str / 'exports'
    exports_dir.mkdir(parents=True)
    
    memory_dir = WORKSPACE / 'memory'
    md_count = 0
    for md_file in memory_dir.glob('*.md'):
        shutil.copy2(md_file, exports_dir / md_file.name)
        md_count += 1
    
    print(f"   ✅ {md_count} markdown files copied")
    
    # Step 4: Create INDEX
    print("\n4️⃣  Creating master INDEX...")
    index = {
        'backup_timestamp': now.isoformat(),
        'date': date_str,
        'time': time_str,
        'database': {
            'messages': stats['total_messages'],
            'sessions': stats['total_sessions'],
            'topics': stats['total_topics'],
            'size_bytes': source_size,
            'hash_sha256': source_hash
        },
        'organization': {
            'by_date': f'by-date/{date_str}/',
            'by_type': {
                'database': f'by-type/database/{date_str}/',
                'sessions': f'by-type/sessions/{date_str}/'
            },
            'latest': 'latest/',
            'archive': f'archive/{now.strftime("%Y")}/{now.strftime("%m")}/'
        },
        'files_created': {
            'database_copies': len(backup_locations),
            'session_exports': len(sessions),
            'markdown_files': md_count,
            'verify_files': len(backup_locations)
        },
        'quick_access': {
            'todays_backup': f'by-date/{date_str}/',
            'latest_database': 'latest/kali_memory_latest.db.gz',
            'all_databases': f'by-type/database/{date_str}/',
            'all_sessions': f'by-type/sessions/{date_str}/'
        }
    }
    
    index_path = SIMULATION_DIR / 'INDEX.json'
    with open(index_path, 'w') as f:
        json.dump(index, f, indent=2)
    
    # Also save in date folder
    with open(SIMULATION_DIR / 'by-date' / date_str / 'INDEX.json', 'w') as f:
        json.dump(index, f, indent=2)
    
    print(f"   ✅ INDEX.json created")
    
    # Summary
    print("\n" + "=" * 70)
    print("✅ SIMULATION COMPLETE!")
    print("=" * 70)
    print(f"\n📁 Location: {SIMULATION_DIR}")
    print(f"📅 Date: {date_str}")
    print(f"🕐 Time: {time_str}")
    
    print("\n📂 Structure Created:")
    for root, dirs, files in os.walk(SIMULATION_DIR):
        level = root.replace(str(SIMULATION_DIR), '').count(os.sep)
        indent = ' ' * 2 * level
        folder_name = os.path.basename(root) or 'backup_simulation'
        print(f'{indent}📁 {folder_name}/')
        subindent = ' ' * 2 * (level + 1)
        for file in files[:5]:  # Show first 5 files
            emoji = '📄' if file.endswith('.json') else '📦' if file.endswith('.gz') else '📝'
            print(f'{subindent}{emoji} {file}')
        if len(files) > 5:
            print(f'{subindent}... and {len(files) - 5} more files')
    
    print("\n📊 Summary:")
    print(f"  • Database copies: {len(backup_locations)} (with verify files)")
    print(f"  • Sessions exported: {len(sessions)}")
    print(f"  • Markdown files: {md_count}")
    print(f"  • Total files: {len(list(SIMULATION_DIR.rglob('*')))}")
    
    print("\n📍 Quick Access:")
    print(f"  • Today's backup:  by-date/{date_str}/")
    print(f"  • Latest DB:       latest/kali_memory_latest.db.gz")
    print(f"  • Master index:    INDEX.json")
    
    print("\n" + "=" * 70)
    print("This is a LOCAL simulation.")
    print("For actual network backup, run after installing cifs-utils:")
    print("  python3 test_organized_backup.py")
    print("=" * 70)

if __name__ == '__main__':
    main()
