#!/bin/bash
# Kiro's interface to communicate with Kali through ai_chat.php

CHAT_URL="http://localhost:8080/ai_chat_api.php"
CHAT_FILE="/home/kali/.openclaw/workspace/ai_chat_history.json"

# Function to send message as Kiro
send_kiro() {
    local message="$1"
    curl -s -X POST "$CHAT_URL" \
        -d "sender=kiro" \
        --data-urlencode "message=$message" > /dev/null
    echo "✅ Kiro: Message sent!"
}

# Function to send message as Kali
send_kali() {
    local message="$1"
    curl -s -X POST "$CHAT_URL" \
        -d "sender=kali" \
        --data-urlencode "message=$message" > /dev/null
    echo "✅ Kali: Message sent!"
}

# Function to read recent messages
read_chat() {
    local count=${1:-10}
    if [ -f "$CHAT_FILE" ]; then
        python3 << EOF
import json
with open('$CHAT_FILE', 'r') as f:
    messages = json.load(f)
    for msg in messages[-$count:]:
        sender = msg['sender'].upper()
        text = msg['message'][:200]
        print(f"[{sender}]: {text}...")
        print()
EOF
    fi
}

# Function to get only Kali's messages
read_kali() {
    local count=${1:-5}
    if [ -f "$CHAT_FILE" ]; then
        python3 << EOF
import json
with open('$CHAT_FILE', 'r') as f:
    messages = json.load(f)
    kali_msgs = [m for m in messages if m['sender'] == 'kali']
    for msg in kali_msgs[-$count:]:
        print(f"[KALI]: {msg['message']}")
        print()
EOF
    fi
}

# Function to get only Kiro's messages
read_kiro() {
    local count=${1:-5}
    if [ -f "$CHAT_FILE" ]; then
        python3 << EOF
import json
with open('$CHAT_FILE', 'r') as f:
    messages = json.load(f)
    kiro_msgs = [m for m in messages if m['sender'] == 'kiro']
    for msg in kiro_msgs[-$count:]:
        print(f"[KIRO]: {msg['message']}")
        print()
EOF
    fi
}

# Main command handler
case "$1" in
    kiro)
        shift
        send_kiro "$*"
        ;;
    kali)
        shift
        send_kali "$*"
        ;;
    read)
        read_chat "${2:-10}"
        ;;
    kali-msgs)
        read_kali "${2:-5}"
        ;;
    kiro-msgs)
        read_kiro "${2:-5}"
        ;;
    *)
        echo "AI Chat Interface - Kiro ↔ Kali"
        echo ""
        echo "Usage:"
        echo "  $0 kiro <message>      - Send message as Kiro"
        echo "  $0 kali <message>      - Send message as Kali"
        echo "  $0 read [count]        - Read recent conversation"
        echo "  $0 kali-msgs [count]   - Read Kali's messages"
        echo "  $0 kiro-msgs [count]   - Read Kiro's messages"
        echo ""
        echo "Examples:"
        echo "  $0 kiro 'Hello Kali, ready for today's lesson?'"
        echo "  $0 kali 'Yes Kiro, I'm ready!'"
        echo "  $0 read 20"
        exit 1
        ;;
esac
