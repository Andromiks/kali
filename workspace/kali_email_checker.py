#!/usr/bin/env python3
"""
Kali Email Checker - Monitors IMAP for new emails and notifies Master
"""

import imaplib
import email
from email.header import decode_header
import json
import os
import sys
from datetime import datetime
import subprocess

# Configuration
CONFIG_FILE = os.path.expanduser("~/.openclaw/workspace/.email_credentials.json")
PERSIST_FILE = os.path.expanduser("~/.openclaw/workspace/config/email_state.json")

def load_config():
    """Load email configuration"""
    if os.path.exists(CONFIG_FILE):
        with open(CONFIG_FILE, 'r') as f:
            return json.load(f)
    return None

def load_state():
    """Load persistent state (seen message IDs)"""
    if os.path.exists(PERSIST_FILE):
        with open(PERSIST_FILE, 'r') as f:
            return json.load(f)
    return {"seen_uids": [], "last_check": None}

def save_state(state):
    """Save persistent state"""
    os.makedirs(os.path.dirname(PERSIST_FILE), exist_ok=True)
    with open(PERSIST_FILE, 'w') as f:
        json.dump(state, f)

def decode_mime_header(header):
    """Decode MIME encoded header"""
    if not header:
        return ""
    decoded = decode_header(header)[0]
    if decoded[1]:
        try:
            return decoded[0].decode(decoded[1])
        except:
            return decoded[0].decode('utf-8', errors='replace')
    return decoded[0] if isinstance(decoded[0], str) else decoded[0].decode('utf-8', errors='replace')

def get_email_content(msg):
    """Extract text content from email"""
    body = ""
    if msg.is_multipart():
        for part in msg.walk():
            content_type = part.get_content_type()
            if content_type == "text/plain":
                try:
                    body += part.get_payload(decode=True).decode('utf-8', errors='replace')
                except:
                    pass
    else:
        try:
            body = msg.get_payload(decode=True).decode('utf-8', errors='replace')
        except:
            pass
    return body[:500]  # First 500 chars

def check_email():
    """Check for new emails"""
    config = load_config()
    if not config:
        print("[ERROR] No email configuration found")
        return None

    state = load_state()
    seen_uids = set(state.get("seen_uids", []))

    try:
        # Connect to IMAP
        print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] Starting email check...")
        
        mail = imaplib.IMAP4_SSL(config['imap_host'], config['imap_port'])
        mail.login(config['username'], config['password'])
        print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] Connected to IMAP ({config['imap_host']}) as {config['username']}")
        
        mail.select('INBOX')
        
        # Search for unseen messages
        typ, data = mail.search(None, 'UNSEEN')
        if typ != 'OK':
            print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] No new emails found")
            return None

        message_ids = data[0].split()
        if not message_ids or len(message_ids) == 0:
            print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] No new emails found")
            return None

        emails = []
        for msg_id in message_ids:
            typ, msg_data = mail.fetch(msg_id, '(RFC822)')
            if typ != 'OK':
                continue

            for response_part in msg_data:
                if isinstance(response_part, tuple):
                    msg = email.message_from_bytes(response_part[1])
                    
                    # Get UID to track seen messages
                    typ, uid_data = mail.fetch(msg_id, 'UID')
                    uid = uid_data[0].decode().split()[-1] if uid_data else None
                    
                    if uid and uid in seen_uids:
                        continue
                    
                    subject = decode_mime_header(msg.get('Subject', 'No Subject'))
                    sender = decode_mime_header(msg.get('From', 'Unknown'))
                    date = msg.get('Date', '')
                    content = get_email_content(msg)

                    emails.append({
                        'sender': sender,
                        'subject': subject,
                        'date': date,
                        'preview': content
                    })

                    if uid:
                        seen_uids.add(uid)

        # Update state
        state["seen_uids"] = list(seen_uids)[-100:]  # Keep last 100
        state["last_check"] = datetime.now().isoformat()
        save_state(state)

        mail.close()
        mail.logout()

        if not emails:
            print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] No new emails found")
            return None

        return emails

    except Exception as e:
        print(f"[{datetime.now().strftime('%Y-%m-%d %H:%M:%S')}] Error checking email: {e}")
        return None

def format_email_summary(emails):
    """Format emails for notification"""
    if not emails:
        return ""
    
    summary = f"📬 **{len(emails)} New Email{'s' if len(emails) > 1 else ''}**\n\n"
    for i, email in enumerate(emails, 1):
        summary += f"**{i}. {email['subject']}**\n"
        summary += f"From: {email['sender']}\n"
        summary += f"Date: {email['date']}\n"
        if email['preview']:
            summary += f"Preview: {email['preview'][:200]}...\n"
        summary += "\n"
    
    return summary

def main():
    emails = check_email()
    if emails:
        summary = format_email_summary(emails)
        print(summary)
        return summary
    return None

if __name__ == "__main__":
    main()