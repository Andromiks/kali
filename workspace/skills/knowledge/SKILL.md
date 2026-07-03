---
name: knowledge
description: Knowledge base file management. Scan, classify, tag, search, and organize files. Supports PDF, Word, Excel, PowerPoint, text, markdown, images, code files. Includes shared folder access from Host PC.
---

# Knowledge Base Skill

Manage Master's knowledge base — scan files, extract text, classify by topic, tag, search, and organize.

## Knowledge Folder

**Location**: `~/Desktop/Knowledge/`
- `inbox/` — Drop files here for processing
- Topic folders are created automatically when sorting (e.g. `Security/`, `Networking/`, `Projects/`)

## Your Knowledge Tool

**Location**: `/home/kali/.openclaw/workspace/kali_knowledge_manager.py`

### Quick Reference

```bash
# Scan inbox for new files
python3 kali_knowledge_manager.py scan

# Scan entire Knowledge folder (including topic folders)
python3 kali_knowledge_manager.py scan --all

# List all files
python3 kali_knowledge_manager.py list

# List inbox only
python3 kali_knowledge_manager.py list --inbox

# List by topic
python3 kali_knowledge_manager.py list --topic "Security"

# List by file type
python3 kali_knowledge_manager.py list --type pdf

# Search across filenames, tags, summaries, and extracted text
python3 kali_knowledge_manager.py search --query "firewall"

# Get full details for a file
python3 kali_knowledge_manager.py get --id 5

# Sort a file into a topic folder (moves the file on disk)
python3 kali_knowledge_manager.py sort --id 5 --topic "Networking"

# Tag a file
python3 kali_knowledge_manager.py tag --id 5 --tags "security,firewall,iptables"

# Set a summary
python3 kali_knowledge_manager.py summarize --id 5 --summary "Guide to iptables firewall rules"

# Show extracted text from a file
python3 kali_knowledge_manager.py extract --id 5

# List all topics
python3 kali_knowledge_manager.py topics

# Statistics
python3 kali_knowledge_manager.py stats

# Remove from knowledge base (file stays on disk)
python3 kali_knowledge_manager.py delete --id 5
```

## Supported File Types

| Type | Extensions | Extraction Method |
|------|-----------|-------------------|
| PDF | .pdf | pdfplumber / pdftotext |
| Word | .docx | python-docx |
| Excel | .xlsx | openpyxl |
| PowerPoint | .pptx | python-pptx |
| Text | .txt, .log, .ini, .cfg, .conf | Direct read |
| Markdown | .md | Direct read |
| CSV | .csv | Direct read |
| JSON | .json | Direct read |
| HTML | .html, .htm | Direct read |
| Code | .py, .js, .php, .sh, .go, .rs, .c, .java, .sql | Direct read |
| Images | .png, .jpg, .gif, .webp | Use vision model for analysis |

## Shared Folders (Host PC)

Master can configure Windows shared folders in Settings → Storage:
- **Backup Share** — mounted at `/mnt/backup_share`
- **Knowledge Share** — mounted at `/mnt/knowledge_share`

Check if mounted: `mount | grep /mnt/`

## When Master Asks You To...

| Master Says | You Do |
|-------------|--------|
| "Scan my knowledge folder" | `scan --all` |
| "What files do I have about X?" | `search --query "X"` |

<!-- Full reference in skill_references_archive -->
