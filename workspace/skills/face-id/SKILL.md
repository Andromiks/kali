---
name: face-id
description: Face detection, identification, and comparison for OSINT and photo analysis. Register known faces, identify people in photos, compare faces, scan directories of images. Links to the contacts system.
---

# Face ID Skill

Detect, identify, and compare faces in images for OSINT and photo analysis. Register known people and match them across photos.

## Your Face ID Tool

**Location**: `/home/kali/.openclaw/workspace/kali_face_id.py`
**Face DB**: `/home/kali/.openclaw/workspace/face_db/known_faces/`

### Quick Reference

```bash
# Detect faces in an image (count + positions)
python3 kali_face_id.py detect --image photo.jpg

# Identify faces against known people
python3 kali_face_id.py identify --image photo.jpg

# Register a known person's face
python3 kali_face_id.py register --name "John Doe" --image john.jpg

# Register and link to a contact
python3 kali_face_id.py register --name "John Doe" --image john.jpg --contact-id 5

# Register multiple photos of someone (better accuracy)
python3 kali_face_id.py register-dir --name "John Doe" --dir /path/to/johns/photos

# Compare two faces (same person?)
python3 kali_face_id.py compare --image1 face1.jpg --image2 face2.jpg

# List all registered faces
python3 kali_face_id.py list

# Scan a directory and identify everyone
python3 kali_face_id.py scan-dir --dir /path/to/photos --recursive

# Delete a person's face data
python3 kali_face_id.py delete --name "John Doe"

# Statistics
python3 kali_face_id.py stats
```

## How It Works

1. **Detection**: Uses HOG (Histogram of Oriented Gradients) to find faces in images
2. **Encoding**: Each face is converted to a 128-dimensional vector (face encoding)
3. **Matching**: Encodings are compared using Euclidean distance — below 0.6 = same person
4. **Storage**: Encodings stored in `kali_memory.db` → `kali_face_encodings` table

## Accuracy Tips

- Register 3-5 photos per person for best results (different angles, lighting)
- Clear, front-facing photos work best for registration
- The system handles group photos — it detects and identifies each face separately
- Confidence above 70% is a strong match, 50-70% is possible, below 50% is unlikely

## Contacts Integration

Link faces to contacts with `--contact-id`:
```bash
# Register Master's face linked to contact #1
python3 kali_face_id.py register --name "Master" --image master.jpg --contact-id 1
```

When identifying, linked contacts show their company/details alongside the match.

## When Master Asks You To...

| Master Says | You Do |
|-------------|--------|
| "Who is in this photo?" | `identify --image photo.jpg` |
| "How many faces in this image?" | `detect --image photo.jpg` |
| "Register my face" | `register --name "Master" --image photo.jpg --contact-id 1` |
| "Is this the same person?" | `compare --image1 a.jpg --image2 b.jpg` |
| "Scan all photos in this folder" | `scan-dir --dir /path --recursive` |
| "Who do we have registered?" | `list` |

## OSINT Use Cases


<!-- Full reference in skill_references_archive -->
