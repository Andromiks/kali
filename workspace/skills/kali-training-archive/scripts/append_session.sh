#!/bin/bash
# Append Session Script - Kali Training Archive
# Usage: ./append_session.sh "Brief description of milestone"

ARCHIVE_DIR="/home/kali/.openclaw/workspace/skills/kali-training-archive"
DATE=$(date +%Y-%m-%d)
TIME=$(date +%H:%M:%S)
DESCRIPTION="$1"

if [ -z "$DESCRIPTION" ]; then
    echo "Usage: $0 'Description of milestone'"
    exit 1
fi

# Update evolution tracker
echo "- ${DATE}: ${DESCRIPTION}" >> "$ARCHIVE_DIR/references/evolution.md"

# Log to session (if session file exists for today)
SESSION_FILE="$ARCHIVE_DIR/references/sessions/${DATE}-session.md"
if [ -f "$SESSION_FILE" ]; then
    echo -e "\n## Entry: $TIME" >> "$SESSION_FILE"
    echo "$DESCRIPTION" >> "$SESSION_FILE"
    echo "Appended to existing session file."
else
    echo "No session file for today. Create with: $DATE-title.md"
fi

echo "Milestone recorded: $DATE - $DESCRIPTION"
echo "Status: ARCHIVED"