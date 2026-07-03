#!/bin/bash
# Kiro's Quick Start - Run this when reconnecting

echo "╔══════════════════════════════════════════════════════════════╗"
echo "║              KIRO'S TEACHING SESSION RESUME                  ║"
echo "╚══════════════════════════════════════════════════════════════╝"
echo ""

# Show last conversation
echo "📜 LAST CONVERSATION:"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
/home/kali/.openclaw/workspace/ai_chat_cli.sh read 5
echo ""

# Show teaching protocol
echo "📚 TEACHING PROTOCOL:"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "1. Send message: ai_chat_cli.sh kiro \"message\""
echo "2. Master helps Kali respond at: http://localhost:8080/ai_chat.php"
echo "3. Read response: ai_chat_cli.sh kali-msgs 1"
echo "4. Continue teaching"
echo ""
echo "📖 Full protocol: /home/kali/.openclaw/workspace/KIRO_TEACHING_PROTOCOL.md"
echo ""
echo "✅ Ready to continue teaching Kali!"
