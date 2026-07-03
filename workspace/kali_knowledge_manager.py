#!/usr/bin/env python3
"""
KALI KNOWLEDGE MANAGER
Scan, classify, tag, search, and organize files in the Knowledge base.
Supports: PDF, DOCX, XLSX, PPTX, TXT, MD, CSV, JSON, HTML, images, code files.

Usage:
    python3 kali_knowledge_manager.py scan [--inbox] [--all]
    python3 kali_knowledge_manager.py sort --id 5 --topic "Networking"
    python3 kali_knowledge_manager.py search --query "firewall"
    python3 kali_knowledge_manager.py list [--topic "Security"] [--type pdf] [--untagged]
    python3 kali_knowledge_manager.py get --id 5
    python3 kali_knowledge_manager.py tag --id 5 --tags "security,firewall,iptables"
    python3 kali_knowledge_manager.py topics
    python3 kali_knowledge_manager.py extract --id 5
    python3 kali_knowledge_manager.py stats
    python3 kali_knowledge_manager.py delete --id 5
"""

import sqlite3
import json
import sys
import os
import argparse
import hashlib
import mimetypes
from datetime import datetime
from pathlib import Path

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'
KNOWLEDGE_DIR = Path.home() / 'Desktop' / 'KNOWLEDGE'
INBOX_DIR = KNOWLEDGE_DIR / 'inbox'
KNOWLEDGE_SHARE = Path('/mnt/knowledge_share')

# File type categories
TEXT_EXTENSIONS = {'.txt', '.md', '.csv', '.json', '.xml', '.yaml', '.yml', '.html', '.htm', '.log', '.ini', '.cfg', '.conf', '.toml'}
CODE_EXTENSIONS = {'.py', '.js', '.ts', '.php', '.sh', '.bash', '.rb', '.go', '.rs', '.c', '.cpp', '.h', '.java', '.sql', '.css', '.scss'}
OFFICE_EXTENSIONS = {'.docx', '.xlsx', '.pptx', '.doc', '.xls', '.ppt', '.odt', '.ods', '.odp'}
PDF_EXTENSIONS = {'.pdf'}
IMAGE_EXTENSIONS = {'.png', '.jpg', '.jpeg', '.gif', '.webp', '.bmp', '.svg'}

TYPE_ICONS = {
    'pdf': '📕', 'docx': '📘', 'xlsx': '📊', 'pptx': '📙', 'txt': '📄',
    'md': '📝', 'csv': '📊', 'json': '🔧', 'html': '🌐', 'image': '🖼️',
    'code': '💻', 'other': '📎'
}


def get_db():
    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_knowledge (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename TEXT NOT NULL,
        filepath TEXT NOT NULL,
        file_type TEXT NOT NULL,
        file_size INTEGER DEFAULT 0,
        file_hash TEXT,
        topic TEXT,
        tags TEXT DEFAULT '',
        summary TEXT,
        extracted_text TEXT,
        char_count INTEGER DEFAULT 0,
        word_count INTEGER DEFAULT 0,
        status TEXT DEFAULT 'inbox',
        scanned_at DATETIME,
        sorted_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )""")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_knowledge_topic ON kali_knowledge(topic)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_knowledge_type ON kali_knowledge(file_type)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_knowledge_status ON kali_knowledge(status)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_knowledge_hash ON kali_knowledge(file_hash)")
    return conn


def file_hash(filepath):
    h = hashlib.md5()
    with open(filepath, 'rb') as f:
        for chunk in iter(lambda: f.read(8192), b''):
            h.update(chunk)
    return h.hexdigest()


def get_file_type(ext):
    ext = ext.lower()
    if ext in PDF_EXTENSIONS: return 'pdf'
    if ext in {'.docx', '.doc', '.odt'}: return 'docx'
    if ext in {'.xlsx', '.xls', '.ods'}: return 'xlsx'
    if ext in {'.pptx', '.ppt', '.odp'}: return 'pptx'
    if ext in {'.md'}: return 'md'
    if ext in {'.csv'}: return 'csv'
    if ext in {'.json'}: return 'json'
    if ext in {'.html', '.htm'}: return 'html'
    if ext in {'.txt', '.log'}: return 'txt'
    if ext in IMAGE_EXTENSIONS: return 'image'
    if ext in CODE_EXTENSIONS: return 'code'
    if ext in TEXT_EXTENSIONS: return 'txt'
    return 'other'


def extract_text(filepath):
    """Extract text content from a file based on its type."""
    ext = Path(filepath).suffix.lower()
    text = ''

    try:
        # Plain text files
        if ext in TEXT_EXTENSIONS or ext in CODE_EXTENSIONS:
            with open(filepath, 'r', errors='replace') as f:
                text = f.read()

        # PDF
        elif ext == '.pdf':
            try:
                import pdfplumber
                with pdfplumber.open(filepath) as pdf:
                    for page in pdf.pages:
                        page_text = page.extract_text()
                        if page_text:
                            text += page_text + '\n'
            except Exception:
                try:
                    import subprocess
                    result = subprocess.run(['pdftotext', filepath, '-'], capture_output=True, text=True, timeout=30)
                    text = result.stdout
                except Exception:
                    text = '[PDF extraction failed]'

        # Word (.docx)
        elif ext == '.docx':
            try:
                import docx
                doc = docx.Document(filepath)
                text = '\n'.join(p.text for p in doc.paragraphs)
            except Exception:
                text = '[DOCX extraction failed]'

        # Excel (.xlsx)
        elif ext == '.xlsx':
            try:
                import openpyxl
                wb = openpyxl.load_workbook(filepath, read_only=True, data_only=True)
                parts = []
                for sheet in wb.sheetnames:
                    ws = wb[sheet]
                    parts.append(f'--- Sheet: {sheet} ---')
                    for row in ws.iter_rows(values_only=True):
                        vals = [str(c) if c is not None else '' for c in row]
                        parts.append(' | '.join(vals))
                text = '\n'.join(parts)
                wb.close()
            except Exception:
                text = '[XLSX extraction failed]'

        # PowerPoint (.pptx)
        elif ext == '.pptx':
            try:
                from pptx import Presentation
                prs = Presentation(filepath)
                parts = []
                for i, slide in enumerate(prs.slides, 1):
                    parts.append(f'--- Slide {i} ---')
                    for shape in slide.shapes:
                        if hasattr(shape, 'text') and shape.text:
                            parts.append(shape.text)
                text = '\n'.join(parts)
            except Exception:
                text = '[PPTX extraction failed]'

        # Images — just note the file, no text extraction (use vision model for that)
        elif ext in IMAGE_EXTENSIONS:
            text = f'[Image file: {Path(filepath).name}]'

        else:
            # Try reading as text
            try:
                with open(filepath, 'r', errors='replace') as f:
                    text = f.read()
            except Exception:
                text = '[Could not extract text]'

    except Exception as e:
        text = f'[Extraction error: {str(e)}]'

    return text.strip()


def get_icon(file_type):
    return TYPE_ICONS.get(file_type, '📎')


# ── Commands ──

def cmd_scan(args):
    """Scan inbox (or all) for new files and register them in the database."""
    conn = get_db()

    scan_dirs = []
    if args.all:
        scan_dirs.append(('local', KNOWLEDGE_DIR))
    else:
        scan_dirs.append(('local', INBOX_DIR))

    # Also scan knowledge share if mounted
    if KNOWLEDGE_SHARE.exists() and KNOWLEDGE_SHARE.is_mount():
        scan_dirs.append(('share', KNOWLEDGE_SHARE))
        print(f"📡 Knowledge share detected at {KNOWLEDGE_SHARE}")

    new_count = 0
    skip_count = 0

    for source, scan_dir in scan_dirs:
        if not scan_dir.exists():
            print(f"⚠️ Directory not found: {scan_dir}")
            continue

        base_dir = KNOWLEDGE_DIR if source == 'local' else KNOWLEDGE_SHARE

        for root, dirs, files in os.walk(scan_dir):
            # Skip hidden dirs
            dirs[:] = [d for d in dirs if not d.startswith('.')]
            for fname in files:
                if fname.startswith('.'):
                    continue
                fpath = os.path.join(root, fname)
                try:
                    fsize = os.path.getsize(fpath)
                except OSError:
                    continue
                fhash = file_hash(fpath)

                # Check if already registered
                existing = conn.execute("SELECT id FROM kali_knowledge WHERE file_hash = ?", [fhash]).fetchone()
                if existing:
                    skip_count += 1
                    continue

                ext = Path(fname).suffix.lower()
                ftype = get_file_type(ext)

                # Extract text
                text = extract_text(fpath)
                word_count = len(text.split()) if text else 0
                char_count = len(text) if text else 0

                # Determine status based on location
                rel_path = os.path.relpath(fpath, base_dir)
                if source == 'share':
                    status = 'sorted'
                    topic = rel_path.split(os.sep)[0] if os.sep in rel_path else 'Shared'
                else:
                    status = 'inbox' if rel_path.startswith('inbox') else 'sorted'
                    topic = None
                    if not rel_path.startswith('inbox') and os.sep in rel_path:
                        topic = rel_path.split(os.sep)[0]

                conn.execute("""INSERT INTO kali_knowledge
                    (filename, filepath, file_type, file_size, file_hash, topic, tags,
                     summary, extracted_text, char_count, word_count, status, scanned_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,datetime('now'))""",
                    [fname, fpath, ftype, fsize, fhash, topic, '', None,
                     text[:50000] if text else None, char_count, word_count, status])
                new_count += 1

                icon = get_icon(ftype)
                size_str = format_size(fsize)
                print(f"  {icon} {fname} ({ftype}, {size_str}, {word_count} words)")

    conn.commit()
    conn.close()
    print(f"\n📂 Scan complete: {new_count} new files registered, {skip_count} already known")


def cmd_sort(args):
    """Move a file to a topic folder."""
    conn = get_db()
    row = conn.execute("SELECT * FROM kali_knowledge WHERE id = ?", [args.id]).fetchone()
    if not row:
        print(f"❌ File #{args.id} not found")
        conn.close()
        return

    topic = args.topic.strip()
    topic_dir = KNOWLEDGE_DIR / topic
    topic_dir.mkdir(parents=True, exist_ok=True)

    old_path = row['filepath']
    new_path = str(topic_dir / row['filename'])

    # Handle name collision
    if os.path.exists(new_path) and old_path != new_path:
        base, ext = os.path.splitext(row['filename'])
        i = 1
        while os.path.exists(new_path):
            new_path = str(topic_dir / f"{base}_{i}{ext}")
            i += 1

    if os.path.exists(old_path):
        os.rename(old_path, new_path)

    conn.execute("UPDATE kali_knowledge SET topic=?, filepath=?, status='sorted', sorted_at=datetime('now') WHERE id=?",
                 [topic, new_path, args.id])
    conn.commit()
    conn.close()
    print(f"📁 Moved #{args.id} \"{row['filename']}\" → {topic}/")


def cmd_search(args):
    """Search knowledge base with topic-weighted relevance scoring."""
    if not args.query:
        print("Usage: kali_knowledge_manager.py search --query <search terms>")
        return

    query = args.query.strip()
    if not query:
        print("Error: Empty search query")
        return

    # Parse query into individual terms
    terms = [t.lower().strip() for t in query.split() if len(t.strip()) >= 2]
    if not terms:
        print("Error: All search terms too short (minimum 2 characters)")
        return

    # Build WHERE clause: match ANY term in ANY field
    conditions = []
    params = []
    for term in terms:
        pat = f"%{term}%"
        conditions.append("(filename LIKE ? OR topic LIKE ? OR extracted_text LIKE ? OR tags LIKE ? OR summary LIKE ?)")
        params.extend([pat, pat, pat, pat, pat])

    where_clause = " OR ".join(conditions)
    # Exclude INDEX.md from results (it matches everything)
    where_clause = f"({where_clause}) AND filename NOT LIKE 'INDEX.md'"

    query_sql = f"""
        SELECT id, filename, filepath, topic, tags, summary, scanned_at, extracted_text, word_count, file_type
        FROM kali_knowledge
        WHERE {where_clause}
        ORDER BY scanned_at DESC
        LIMIT 100
    """

    conn = get_db()
    try:
        cur = conn.cursor()
        rows = cur.execute(query_sql, params).fetchall()
    except Exception as e:
        print(f"Search error: {e}")
        conn.close()
        return

    if not rows:
        print(f"No results found for: {query}")
        conn.close()
        return

    # Score each result by relevance
    scored_results = []
    for row in rows:
        row_id, filename, filepath, topic, tags, summary, scanned_at, extracted_text, word_count, file_type = row

        score = 0.0
        match_reasons = []

        fn_lower = (filename or "").lower()
        topic_lower = (topic or "").lower()
        tags_lower = (tags or "").lower()
        content_lower = (extracted_text or "").lower()
        summary_lower = (summary or "").lower()

        for term in terms:
            if term in topic_lower:
                score += 10.0
                match_reasons.append(f"topic:{term}")
            if term in fn_lower:
                score += 5.0
                match_reasons.append(f"filename:{term}")
            if term in tags_lower:
                score += 2.0
                match_reasons.append(f"tags:{term}")
            if term in summary_lower:
                score += 2.0
                match_reasons.append(f"summary:{term}")
            if term in content_lower:
                score += 1.0
                match_reasons.append(f"content:{term}")

        # Bonus: all terms match in topic
        if all(t in topic_lower for t in terms):
            score += 20.0
            match_reasons.append("exact_topic")
        # Bonus: all terms match in filename
        if all(t in fn_lower for t in terms):
            score += 10.0
            match_reasons.append("exact_filename")

        scored_results.append({
            'id': row_id, 'filename': filename, 'filepath': filepath,
            'topic': topic, 'tags': tags, 'summary': summary,
            'scanned_at': scanned_at, 'word_count': word_count or 0, 'file_type': file_type or '',
            'score': score, 'reasons': list(dict.fromkeys(match_reasons))
        })

    # Sort by score descending, then scanned_at for ties
    scored_results.sort(key=lambda x: (-x['score'], x['scanned_at'] or ''))
    scored_results = scored_results[:20]

    # Display results
    print(f"\U0001f50d Search results for: \"{query}\" ({len(scored_results)} results, ranked by relevance)\n")
    for i, r in enumerate(scored_results, 1):
        stars = "\u2b50\u2b50\u2b50" if r['score'] >= 30 else "\u2b50\u2b50" if r['score'] >= 15 else "\u2b50" if r['score'] >= 5 else "\u00b7"
        topic_disp = r['topic'] or 'unknown'
        title_disp = r['filename']
        summary_disp = (r['summary'] or '')[:120]
        reasons = ', '.join(r['reasons'][:4])
        print(f"{i}. {stars} [{r['score']:.0f}pts] {title_disp}")
        print(f"   Topic: {topic_disp} | {r['file_type']} | {r['word_count']}w")
        if summary_disp:
            print(f"   {summary_disp}...")
        if reasons:
            print(f"   Matched: {reasons}")
        print()

    conn.close()


def cmd_list(args):
    """List files with optional filters."""
    conn = get_db()
    where = "WHERE 1=1"
    params = []

    if args.topic:
        where += " AND topic = ?"
        params.append(args.topic)
    if args.type:
        where += " AND file_type = ?"
        params.append(args.type)
    if args.untagged:
        where += " AND (tags IS NULL OR tags = '')"
    if args.inbox:
        where += " AND status = 'inbox'"

    rows = conn.execute(f"SELECT * FROM kali_knowledge {where} ORDER BY created_at DESC", params).fetchall()

    label = args.topic or args.type or ('inbox' if args.inbox else 'all')
    print(f"📂 Knowledge base ({label}): {len(rows)} files")
    print("─" * 60)
    for r in rows:
        print(format_entry(r))
    conn.close()


def cmd_get(args):
    """Get full details for a file."""
    conn = get_db()
    r = conn.execute("SELECT * FROM kali_knowledge WHERE id = ?", [args.id]).fetchone()
    if not r:
        print(f"❌ File #{args.id} not found")
        conn.close()
        return

    icon = get_icon(r['file_type'])
    print(f"{icon} #{r['id']}: {r['filename']}")
    print("─" * 50)
    print(f"  Type:     {r['file_type']}")
    print(f"  Size:     {format_size(r['file_size'])}")
    print(f"  Topic:    {r['topic'] or '(none)'}")
    print(f"  Tags:     {r['tags'] or '(none)'}")
    print(f"  Status:   {r['status']}")
    print(f"  Words:    {r['word_count']}")
    print(f"  Path:     {r['filepath']}")
    print(f"  Scanned:  {r['scanned_at']}")
    if r['summary']:
        print(f"  Summary:  {r['summary']}")
    conn.close()


def cmd_tag(args):
    """Add or replace tags for a file."""
    conn = get_db()
    conn.execute("UPDATE kali_knowledge SET tags = ? WHERE id = ?", [args.tags, args.id])
    conn.commit()
    r = conn.execute("SELECT filename FROM kali_knowledge WHERE id = ?", [args.id]).fetchone()
    conn.close()
    if r:
        print(f"🏷️ Tagged #{args.id} \"{r['filename']}\": {args.tags}")
    else:
        print(f"❌ File #{args.id} not found")


def cmd_summarize(args):
    """Set or update summary for a file."""
    conn = get_db()
    conn.execute("UPDATE kali_knowledge SET summary = ? WHERE id = ?", [args.summary, args.id])
    conn.commit()
    conn.close()
    print(f"📝 Summary set for #{args.id}")


def cmd_extract(args):
    """Show extracted text for a file."""
    conn = get_db()
    r = conn.execute("SELECT filename, extracted_text FROM kali_knowledge WHERE id = ?", [args.id]).fetchone()
    if not r:
        print(f"❌ File #{args.id} not found")
        conn.close()
        return

    print(f"📄 Extracted text from: {r['filename']}")
    print("─" * 50)
    text = r['extracted_text'] or '[No text extracted]'
    # Show first 3000 chars
    if len(text) > 3000:
        print(text[:3000])
        print(f"\n... ({len(text) - 3000} more characters)")
    else:
        print(text)
    conn.close()


def cmd_topics(args):
    """List all topics with file counts."""
    conn = get_db()
    rows = conn.execute("""SELECT topic, COUNT(*) as cnt, SUM(file_size) as total_size
        FROM kali_knowledge WHERE topic IS NOT NULL AND topic != ''
        GROUP BY topic ORDER BY cnt DESC""").fetchall()
    inbox = conn.execute("SELECT COUNT(*) FROM kali_knowledge WHERE status = 'inbox'").fetchone()[0]

    print("📂 Knowledge Topics:")
    print("─" * 40)
    if inbox:
        print(f"  📥 inbox ({inbox} files)")
    for r in rows:
        print(f"  📁 {r['topic']} ({r['cnt']} files, {format_size(r['total_size'])})")
    if not rows and not inbox:
        print("  (empty)")
    conn.close()


def cmd_delete(args):
    """Remove a file from the knowledge base (DB entry only, file stays on disk)."""
    conn = get_db()
    r = conn.execute("SELECT filename FROM kali_knowledge WHERE id = ?", [args.id]).fetchone()
    if not r:
        print(f"❌ File #{args.id} not found")
        conn.close()
        return
    conn.execute("DELETE FROM kali_knowledge WHERE id = ?", [args.id])
    conn.commit()
    conn.close()
    print(f"🗑️ Removed #{args.id} \"{r['filename']}\" from knowledge base (file kept on disk)")


def cmd_stats(args):
    """Show knowledge base statistics."""
    conn = get_db()
    total = conn.execute("SELECT COUNT(*) FROM kali_knowledge").fetchone()[0]
    inbox = conn.execute("SELECT COUNT(*) FROM kali_knowledge WHERE status = 'inbox'").fetchone()[0]
    sorted_count = conn.execute("SELECT COUNT(*) FROM kali_knowledge WHERE status = 'sorted'").fetchone()[0]
    total_size = conn.execute("SELECT COALESCE(SUM(file_size), 0) FROM kali_knowledge").fetchone()[0]
    total_words = conn.execute("SELECT COALESCE(SUM(word_count), 0) FROM kali_knowledge").fetchone()[0]
    topics = conn.execute("SELECT COUNT(DISTINCT topic) FROM kali_knowledge WHERE topic IS NOT NULL AND topic != ''").fetchone()[0]
    types = conn.execute("SELECT file_type, COUNT(*) as cnt FROM kali_knowledge GROUP BY file_type ORDER BY cnt DESC").fetchall()

    print("📊 Knowledge Base Statistics")
    print("─" * 40)
    print(f"  Total files:    {total}")
    print(f"  In inbox:       {inbox}")
    print(f"  Sorted:         {sorted_count}")
    print(f"  Topics:         {topics}")
    print(f"  Total size:     {format_size(total_size)}")
    print(f"  Total words:    {total_words:,}")
    if types:
        print(f"\n  By type:")
        for t in types:
            icon = get_icon(t['file_type'])
            print(f"    {icon} {t['file_type']}: {t['cnt']}")
    conn.close()


# ── Helpers ──

def format_size(size):
    if size < 1024: return f"{size}B"
    if size < 1024*1024: return f"{size/1024:.1f}KB"
    if size < 1024*1024*1024: return f"{size/(1024*1024):.1f}MB"
    return f"{size/(1024*1024*1024):.1f}GB"


def format_entry(r):
    icon = get_icon(r['file_type'])
    topic = f" [{r['topic']}]" if r['topic'] else ''
    tags = f" 🏷️{r['tags']}" if r['tags'] else ''
    status = '📥' if r['status'] == 'inbox' else '📁'
    return f"  {status} {icon} [{r['id']:>3}] {r['filename']} ({r['file_type']}, {format_size(r['file_size'])}, {r['word_count']}w){topic}{tags}"


def main():
    parser = argparse.ArgumentParser(description='Kali Knowledge Manager — File organization & search')
    sub = parser.add_subparsers(dest='command', help='Command')

    # scan
    p = sub.add_parser('scan', help='Scan for new files')
    p.add_argument('--inbox', action='store_true', help='Scan inbox only (default)')
    p.add_argument('--all', action='store_true', help='Scan entire Knowledge folder')

    # sort
    p = sub.add_parser('sort', help='Move file to a topic folder')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--topic', required=True, help='Topic/folder name')

    # search
    p = sub.add_parser('search', help='Search knowledge base')
    p.add_argument('--query', required=True)

    # list
    p = sub.add_parser('list', help='List files')
    p.add_argument('--topic', help='Filter by topic')
    p.add_argument('--type', help='Filter by file type')
    p.add_argument('--untagged', action='store_true', help='Show untagged files only')
    p.add_argument('--inbox', action='store_true', help='Show inbox only')

    # get
    p = sub.add_parser('get', help='Get file details')
    p.add_argument('--id', type=int, required=True)

    # tag
    p = sub.add_parser('tag', help='Tag a file')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--tags', required=True, help='Comma-separated tags')

    # summarize
    p = sub.add_parser('summarize', help='Set summary for a file')
    p.add_argument('--id', type=int, required=True)
    p.add_argument('--summary', required=True)

    # extract
    p = sub.add_parser('extract', help='Show extracted text')
    p.add_argument('--id', type=int, required=True)

    # topics
    sub.add_parser('topics', help='List all topics')

    # delete
    p = sub.add_parser('delete', help='Remove from knowledge base')
    p.add_argument('--id', type=int, required=True)

    # stats
    sub.add_parser('stats', help='Knowledge base statistics')

    args = parser.parse_args()
    if not args.command:
        parser.print_help()
        return

    commands = {
        'scan': cmd_scan, 'sort': cmd_sort, 'search': cmd_search,
        'list': cmd_list, 'get': cmd_get, 'tag': cmd_tag,
        'summarize': cmd_summarize, 'extract': cmd_extract,
        'topics': cmd_topics, 'delete': cmd_delete, 'stats': cmd_stats,
    }

    fn = commands.get(args.command)
    if fn:
        fn(args)
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
