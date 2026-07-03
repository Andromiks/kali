#!/bin/bash
# Kali Push Message - Send a proactive message to the dashboard chat
# Usage: kali_push.sh "Your message here" [session_id]
#
# If no session_id is provided, sends to the most recent active session.

MESSAGE="$1"
SESSION="${2:-}"

if [ -z "$MESSAGE" ]; then
    echo "Usage: kali_push.sh \"message\" [session_id]"
    exit 1
fi

php /home/kali/.openclaw/workspace/dashboard/kali_push_message.php \
    --message "$MESSAGE" \
    ${SESSION:+--session "$SESSION"}
