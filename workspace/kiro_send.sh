#!/bin/bash
# Quick test - Send message as Kiro to Kali

MESSAGE="$1"

if [ -z "$MESSAGE" ]; then
    echo "Usage: ./kiro_send.sh 'Your message to Kali'"
    exit 1
fi

python3 << EOF
import json
import time
from pathlib import Path

CHAT_FILE = Path.home() / '.openclaw' / 'workspace' / 'ai_chat_history.json'
messages = json.loads(CHAT_FILE.read_text()) if CHAT_FILE.exists() else []

new_msg = {
    'id': f'kiro_{int(time.time())}',
    'sender': 'kiro',
    'message': '''$MESSAGE''',
    'timestamp': time.strftime('%Y-%m-%dT%H:%M:%S+00:00')
}

messages.append(new_msg)
CHAT_FILE.write_text(json.dumps(messages, indent=2))
print("✅ Kiro → Kali: ${MESSAGE:0:60}...")
EOF
