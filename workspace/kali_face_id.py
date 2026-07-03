#!/usr/bin/env python3
"""
KALI FACE ID — Face Recognition for OSINT & Photo Analysis
Detect, identify, and manage face encodings from images.
Links to the contacts system for known person identification.

Usage:
    python3 kali_face_id.py detect --image photo.jpg
    python3 kali_face_id.py identify --image photo.jpg
    python3 kali_face_id.py register --name "John Doe" --image john.jpg [--contact-id 5]
    python3 kali_face_id.py register-dir --name "John Doe" --dir /path/to/johns/photos [--contact-id 5]
    python3 kali_face_id.py compare --image1 face1.jpg --image2 face2.jpg
    python3 kali_face_id.py list
    python3 kali_face_id.py delete --name "John Doe"
    python3 kali_face_id.py scan-dir --dir /path/to/photos [--recursive]
    python3 kali_face_id.py stats
"""

import sqlite3
import json
import sys
import os
import argparse
import numpy as np
from datetime import datetime
from pathlib import Path

try:
    import face_recognition
except ImportError:
    print("❌ face_recognition not installed. Run: pip3 install --break-system-packages face_recognition")
    sys.exit(1)

DB_PATH = Path.home() / '.openclaw' / 'workspace' / 'memory_system' / 'kali_memory.db'
FACE_DB_DIR = Path.home() / '.openclaw' / 'workspace' / 'face_db'
KNOWN_FACES_DIR = FACE_DB_DIR / 'known_faces'

IMAGE_EXTENSIONS = {'.jpg', '.jpeg', '.png', '.gif', '.bmp', '.webp'}
TOLERANCE = 0.7  # Lower = stricter matching (0.6 default, 0.7 forgiving — good while building training set)

# Try to load settings from dashboard settings.json
def _load_settings():
    settings_path = Path.home() / '.openclaw' / 'workspace' / 'dashboard' / 'settings.json'
    try:
        if settings_path.exists():
            import json as _json
            return _json.loads(settings_path.read_text()).get('face_id', {})
    except Exception:
        pass
    return {}

def _load_tolerance():
    return float(_load_settings().get('tolerance', TOLERANCE))

def _get_face_db_dir():
    custom = _load_settings().get('face_db_path', '')
    if custom and Path(custom).is_absolute():
        return Path(custom)
    return FACE_DB_DIR

def _get_known_faces_dir():
    return _get_face_db_dir() / 'known_faces'


def get_db():
    conn = sqlite3.connect(str(DB_PATH))
    conn.row_factory = sqlite3.Row
    conn.execute("""CREATE TABLE IF NOT EXISTS kali_face_encodings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        contact_id INTEGER,
        encoding BLOB NOT NULL,
        source_image TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )""")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_face_name ON kali_face_encodings(name)")
    conn.execute("CREATE INDEX IF NOT EXISTS idx_face_contact ON kali_face_encodings(contact_id)")
    return conn


def load_known_encodings(conn):
    """Load all known face encodings from the database."""
    rows = conn.execute("SELECT id, name, contact_id, encoding FROM kali_face_encodings").fetchall()
    known = []
    for r in rows:
        enc = np.frombuffer(r['encoding'], dtype=np.float64)
        known.append({
            'id': r['id'],
            'name': r['name'],
            'contact_id': r['contact_id'],
            'encoding': enc
        })
    return known


def load_image(image_path):
    """Load an image file for face recognition."""
    if not os.path.exists(image_path):
        print(f"❌ Image not found: {image_path}")
        return None
    try:
        img = face_recognition.load_image_file(image_path)
        return img
    except Exception as e:
        print(f"❌ Failed to load image: {e}")
        return None


def get_contact_info(conn, contact_id):
    """Get contact name from contacts table."""
    if not contact_id:
        return None
    row = conn.execute("SELECT name, company FROM kali_contacts WHERE id = ?", [contact_id]).fetchone()
    return dict(row) if row else None


# ── Commands ──

def cmd_detect(args):
    """Detect faces in an image and report count + locations."""
    img = load_image(args.image)
    if img is None:
        return

    locations = face_recognition.face_locations(img, model='hog')
    count = len(locations)

    print(f"🔍 Face Detection: {args.image}")
    print("─" * 50)
    if count == 0:
        print("  No faces detected.")
    else:
        print(f"  Found {count} face{'s' if count != 1 else ''}:")
        for i, (top, right, bottom, left) in enumerate(locations, 1):
            w = right - left
            h = bottom - top
            print(f"  [{i}] Position: ({left},{top}) Size: {w}x{h}px")

    print(json.dumps({"ok": True, "faces": count, "locations": [
        {"top": t, "right": r, "bottom": b, "left": l} for t, r, b, l in locations
    ]}))


def cmd_identify(args):
    """Detect faces and try to match against known people."""
    img = load_image(args.image)
    if img is None:
        return

    tolerance = args.tolerance if hasattr(args, 'tolerance') and args.tolerance is not None else _load_tolerance()

    conn = get_db()
    known = load_known_encodings(conn)

    locations = face_recognition.face_locations(img, model='hog')
    encodings = face_recognition.face_encodings(img, locations)

    print(f"🔍 Face Identification: {args.image}")
    print("─" * 50)

    if not encodings:
        print("  No faces detected.")
        conn.close()
        return

    if not known:
        print(f"  Found {len(encodings)} face(s) but no known faces registered.")
        print("  Use: python3 kali_face_id.py register --name \"Name\" --image photo.jpg")
        conn.close()
        return

    known_encodings = [k['encoding'] for k in known]
    known_names = [k['name'] for k in known]

    results = []
    for i, face_enc in enumerate(encodings, 1):
        distances = face_recognition.face_distance(known_encodings, face_enc)
        best_idx = np.argmin(distances)
        best_distance = distances[best_idx]
        confidence = round((1 - best_distance) * 100, 1)

        if best_distance <= tolerance:
            match = known[best_idx]
            name = match['name']
            contact_info = get_contact_info(conn, match['contact_id'])
            contact_str = f" (Contact #{match['contact_id']}: {contact_info['company']})" if contact_info and contact_info.get('company') else ''

            print(f"  [{i}] ✅ MATCH: {name}{contact_str} — {confidence}% confidence")
            results.append({"face": i, "match": True, "name": name, "confidence": confidence,
                          "contact_id": match['contact_id'], "distance": round(best_distance, 4)})
        else:
            print(f"  [{i}] ❓ UNKNOWN — closest match: {known_names[best_idx]} ({confidence}% — below threshold)")
            results.append({"face": i, "match": False, "closest": known_names[best_idx],
                          "confidence": confidence, "distance": round(best_distance, 4)})

    conn.close()
    print(json.dumps({"ok": True, "faces": len(encodings), "results": results}))


def cmd_register(args):
    """Register a face encoding for a known person."""
    img = load_image(args.image)
    if img is None:
        return

    encodings = face_recognition.face_encodings(img)
    if not encodings:
        print(f"❌ No face detected in {args.image}")
        return

    if len(encodings) > 1:
        print(f"⚠️ Multiple faces detected ({len(encodings)}). Using the first/largest face.")

    encoding = encodings[0]
    conn = get_db()

    # Save encoding to database
    conn.execute("""INSERT INTO kali_face_encodings (name, contact_id, encoding, source_image)
        VALUES (?, ?, ?, ?)""",
        [args.name, args.contact_id or None, encoding.tobytes(), os.path.basename(args.image)])
    conn.commit()

    # Also copy image to known_faces dir for reference
    known_dir = _get_known_faces_dir()
    known_dir.mkdir(parents=True, exist_ok=True)
    person_dir = known_dir / args.name.replace(' ', '_')
    person_dir.mkdir(exist_ok=True)
    import shutil
    dest = person_dir / os.path.basename(args.image)
    if not dest.exists():
        shutil.copy2(args.image, str(dest))

    total = conn.execute("SELECT COUNT(*) FROM kali_face_encodings WHERE name = ?", [args.name]).fetchone()[0]
    conn.close()

    contact_str = f" (linked to contact #{args.contact_id})" if args.contact_id else ''
    print(f"✅ Registered face for \"{args.name}\"{contact_str}")
    print(f"   Now has {total} encoding(s) — more photos = better accuracy")
    print(json.dumps({"ok": True, "name": args.name, "total_encodings": total}))


def cmd_register_dir(args):
    """Register multiple photos of a person from a directory."""
    if not os.path.isdir(args.dir):
        print(f"❌ Directory not found: {args.dir}")
        return

    count = 0
    for fname in os.listdir(args.dir):
        ext = Path(fname).suffix.lower()
        if ext not in IMAGE_EXTENSIONS:
            continue
        fpath = os.path.join(args.dir, fname)
        img = load_image(fpath)
        if img is None:
            continue

        encodings = face_recognition.face_encodings(img)
        if not encodings:
            print(f"  ⚠️ No face in {fname}, skipping")
            continue

        conn = get_db()
        conn.execute("""INSERT INTO kali_face_encodings (name, contact_id, encoding, source_image)
            VALUES (?, ?, ?, ?)""",
            [args.name, args.contact_id or None, encodings[0].tobytes(), fname])
        conn.commit()
        conn.close()
        count += 1
        print(f"  ✅ {fname}")

    print(f"\n📸 Registered {count} face(s) for \"{args.name}\"")


def cmd_compare(args):
    """Compare two images to see if they're the same person."""
    img1 = load_image(args.image1)
    img2 = load_image(args.image2)
    if img1 is None or img2 is None:
        return

    enc1 = face_recognition.face_encodings(img1)
    enc2 = face_recognition.face_encodings(img2)

    if not enc1:
        print(f"❌ No face detected in {args.image1}")
        return
    if not enc2:
        print(f"❌ No face detected in {args.image2}")
        return

    distance = face_recognition.face_distance([enc1[0]], enc2[0])[0]
    confidence = round((1 - distance) * 100, 1)
    match = distance <= _load_tolerance()

    print(f"🔍 Face Comparison")
    print("─" * 50)
    print(f"  Image 1: {args.image1}")
    print(f"  Image 2: {args.image2}")
    print(f"  Distance: {distance:.4f}")
    print(f"  Confidence: {confidence}%")
    print(f"  Result: {'✅ SAME PERSON' if match else '❌ DIFFERENT PEOPLE'}")
    print(json.dumps({"ok": True, "match": match, "confidence": confidence, "distance": round(distance, 4)}))


def cmd_list(args):
    """List all registered faces."""
    conn = get_db()
    rows = conn.execute("""SELECT name, contact_id, COUNT(*) as enc_count,
        GROUP_CONCAT(DISTINCT source_image) as sources
        FROM kali_face_encodings GROUP BY name ORDER BY name""").fetchall()

    print("👤 Registered Faces:")
    print("─" * 50)
    if not rows:
        print("  No faces registered yet.")
        print("  Use: python3 kali_face_id.py register --name \"Name\" --image photo.jpg")
    else:
        for r in rows:
            contact_str = f" → Contact #{r['contact_id']}" if r['contact_id'] else ''
            sources = r['sources'] or ''
            src_count = len(sources.split(',')) if sources else 0
            print(f"  👤 {r['name']}{contact_str} — {r['enc_count']} encoding(s) from {src_count} photo(s)")
    conn.close()


def cmd_delete(args):
    """Delete all encodings for a person."""
    conn = get_db()
    count = conn.execute("SELECT COUNT(*) FROM kali_face_encodings WHERE name = ?", [args.name]).fetchone()[0]
    if count == 0:
        print(f"❌ No encodings found for \"{args.name}\"")
        conn.close()
        return

    conn.execute("DELETE FROM kali_face_encodings WHERE name = ?", [args.name])
    conn.commit()
    conn.close()
    print(f"🗑️ Deleted {count} encoding(s) for \"{args.name}\"")


def cmd_scan_dir(args):
    """Scan a directory of photos and identify all faces."""
    if not os.path.isdir(args.dir):
        print(f"❌ Directory not found: {args.dir}")
        return

    conn = get_db()
    known = load_known_encodings(conn)

    if not known:
        print("⚠️ No known faces registered. Results will show as UNKNOWN.")

    known_encodings = [k['encoding'] for k in known] if known else []

    total_files = 0
    total_faces = 0
    identified = 0

    for root, dirs, files in os.walk(args.dir if args.recursive else args.dir):
        if not args.recursive:
            dirs.clear()
        for fname in sorted(files):
            ext = Path(fname).suffix.lower()
            if ext not in IMAGE_EXTENSIONS:
                continue

            fpath = os.path.join(root, fname)
            img = load_image(fpath)
            if img is None:
                continue

            total_files += 1
            locations = face_recognition.face_locations(img, model='hog')
            encodings = face_recognition.face_encodings(img, locations)

            if not encodings:
                continue

            total_faces += len(encodings)
            print(f"\n📷 {fname} — {len(encodings)} face(s):")

            for i, face_enc in enumerate(encodings, 1):
                if known_encodings:
                    distances = face_recognition.face_distance(known_encodings, face_enc)
                    best_idx = np.argmin(distances)
                    best_distance = distances[best_idx]
                    confidence = round((1 - best_distance) * 100, 1)

                    if best_distance <= _load_tolerance():
                        name = known[best_idx]['name']
                        print(f"  [{i}] ✅ {name} ({confidence}%)")
                        identified += 1
                    else:
                        print(f"  [{i}] ❓ Unknown (closest: {known[best_idx]['name']} at {confidence}%)")
                else:
                    print(f"  [{i}] ❓ Unknown")

    conn.close()
    print(f"\n📊 Scan complete: {total_files} images, {total_faces} faces, {identified} identified")


def cmd_stats(args):
    """Show face ID statistics."""
    conn = get_db()
    total_encodings = conn.execute("SELECT COUNT(*) FROM kali_face_encodings").fetchone()[0]
    total_people = conn.execute("SELECT COUNT(DISTINCT name) FROM kali_face_encodings").fetchone()[0]
    linked = conn.execute("SELECT COUNT(DISTINCT name) FROM kali_face_encodings WHERE contact_id IS NOT NULL").fetchone()[0]
    top = conn.execute("""SELECT name, COUNT(*) as cnt FROM kali_face_encodings
        GROUP BY name ORDER BY cnt DESC LIMIT 5""").fetchall()

    print("📊 Face ID Statistics")
    print("─" * 40)
    print(f"  Known people:     {total_people}")
    print(f"  Total encodings:  {total_encodings}")
    print(f"  Linked to contacts: {linked}")
    if top:
        print(f"\n  Top registered:")
        for t in top:
            print(f"    👤 {t['name']}: {t['cnt']} encoding(s)")
    conn.close()


def main():
    parser = argparse.ArgumentParser(description='Kali Face ID — Face Recognition for OSINT & Photos')
    sub = parser.add_subparsers(dest='command', help='Command')

    # detect
    p = sub.add_parser('detect', help='Detect faces in an image')
    p.add_argument('--image', required=True, help='Path to image')

    # identify
    p = sub.add_parser('identify', help='Identify faces against known people')
    p.add_argument('--image', required=True, help='Path to image')
    p.add_argument('--tolerance', type=float, help='Match tolerance (0.0-1.0, lower=stricter)')

    # register
    p = sub.add_parser('register', help='Register a face for a known person')
    p.add_argument('--name', required=True, help='Person name')
    p.add_argument('--image', required=True, help='Path to photo')
    p.add_argument('--contact-id', type=int, help='Link to contact ID')

    # register-dir
    p = sub.add_parser('register-dir', help='Register multiple photos from a directory')
    p.add_argument('--name', required=True, help='Person name')
    p.add_argument('--dir', required=True, help='Directory with photos')
    p.add_argument('--contact-id', type=int, help='Link to contact ID')

    # compare
    p = sub.add_parser('compare', help='Compare two faces')
    p.add_argument('--image1', required=True)
    p.add_argument('--image2', required=True)

    # list
    sub.add_parser('list', help='List registered faces')

    # delete
    p = sub.add_parser('delete', help='Delete face encodings for a person')
    p.add_argument('--name', required=True)

    # scan-dir
    p = sub.add_parser('scan-dir', help='Scan directory and identify all faces')
    p.add_argument('--dir', required=True, help='Directory to scan')
    p.add_argument('--recursive', action='store_true', help='Scan subdirectories')

    # stats
    sub.add_parser('stats', help='Face ID statistics')

    args = parser.parse_args()
    if not args.command:
        parser.print_help()
        return

    commands = {
        'detect': cmd_detect, 'identify': cmd_identify, 'register': cmd_register,
        'register-dir': cmd_register_dir, 'compare': cmd_compare, 'list': cmd_list,
        'delete': cmd_delete, 'scan-dir': cmd_scan_dir, 'stats': cmd_stats,
    }

    fn = commands.get(args.command)
    if fn:
        fn(args)
    else:
        parser.print_help()


if __name__ == '__main__':
    main()
