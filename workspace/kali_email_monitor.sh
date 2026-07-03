#!/bin/bash
CHAT_ID=$(python3 -c "import json,sys; sys.path.insert(0,'/home/kali/.openclaw/workspace/_kali_independence/core'); from kali_settings import telegram_chat_id; print(telegram_chat_id())" 2>/dev/null || echo "YOUR_CHAT_ID")
# Kali Email Monitor - Checks for new emails every 30 min, notifies Master
# Tracks last seen emails to only alert on NEW ones

TRACKER="/home/kali/.openclaw/workspace/.email_last_seen"
LOG="/home/kali/.openclaw/workspace/email_monitor.log"

# Get current email count
RESULT=$(python3 /home/kali/.openclaw/workspace/kali_email_checker.py 2>&1)

# Get total count of unread
UNSEEN_COUNT=$(python3 -c "
import imaplib, json
with open('/home/kali/.openclaw/workspace/.email_credentials.json') as f:
    creds = json.load(f)
imap = imaplib.IMAP4_SSL('user@example.com')
imap.login('user@example.com', creds['password'])
imap.select('INBOX')
_, data = imap.search(None, 'UNSEEN')
count = len(data[0].split()) if data[0] else 0
print(count)
imap.logout()
" 2>/dev/null)

# Check tracker file
LAST_COUNT=0
if [ -f "$TRACKER" ]; then
    LAST_COUNT=$(cat "$TRACKER")
fi

echo "$(date): Unseen=$UNSEEN_COUNT Last=$LAST_COUNT" >> "$LOG"

# Only notify if there are NEW unseen emails
if [ "$UNSEEN_COUNT" -gt "$LAST_COUNT" ] && [ "$UNSEEN_COUNT" -gt 0 ]; then
    NEW_COUNT=$((UNSEEN_COUNT - LAST_COUNT))
    
    # Send Telegram notification
    /home/kali/.npm-global/bin/openclaw message send --channel telegram --target "$CHAT_ID" -m "📬 You have ${NEW_COUNT} new email(s)! Total unread: ${UNSEEN_COUNT}. Check your inbox or ask me to read them." --silent
    
    # Send email notification
    python3 /home/kali/.openclaw/workspace/kali_email_sender.py --subject "📬 New Email Alert: ${NEW_COUNT} new message(s)" --body "Master, you have ${NEW_COUNT} new email(s) in your inbox.\n\nTotal unread: ${UNSEEN_COUNT}\n\n- Kali" 2>/dev/null
    
    echo "$(date): Notified Master about ${NEW_COUNT} new email(s)" >> "$LOG"
fi

# Update tracker
echo "$UNSEEN_COUNT" > "$TRACKER"
