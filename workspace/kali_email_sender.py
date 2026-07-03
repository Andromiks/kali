#!/usr/bin/env python3
"""
Kali Email Sender
Sends emails via SMTP using credentials from .email_credentials.json or dashboard settings.
"""

import smtplib
import json
import os
import sys
from email.mime.text import MIMEText
from email.mime.multipart import MIMEMultipart
from email.mime.base import MIMEBase
from email import encoders
from datetime import datetime

SETTINGS_FILE = "/home/kali/.openclaw/workspace/dashboard/settings.json"
EMAIL_CREDENTIALS_FILE = "/home/kali/.openclaw/workspace/.email_credentials.json"
LOG_FILE = "/home/kali/.openclaw/workspace/logs/email_sender.log"


def log(message):
    timestamp = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    entry = f"[{timestamp}] {message}"
    print(entry)
    os.makedirs(os.path.dirname(LOG_FILE), exist_ok=True)
    with open(LOG_FILE, 'a') as f:
        f.write(entry + '\n')


def load_smtp_settings():
    """Load SMTP settings — dashboard settings.json first, then credentials file"""
    if os.path.exists(SETTINGS_FILE):
        try:
            with open(SETTINGS_FILE, 'r') as f:
                s = json.load(f).get('email', {})
                if s.get('smtp_pass'):
                    return {
                        'smtp_host': s.get('smtp_host', 'user@example.com'),
                        'smtp_port': int(s.get('smtp_port', 587)),
                        'smtp_encryption': s.get('smtp_encryption', 'starttls'),
                        'username': s.get('smtp_user', ''),
                        'password': s.get('smtp_pass', ''),
                        'from_name': s.get('from_name', 'Kali'),
                        'from_email': s.get('from_email', ''),
                        'to_email': s.get('to_email', ''),
                    }
        except Exception:
            pass

    if os.path.exists(EMAIL_CREDENTIALS_FILE):
        try:
            with open(EMAIL_CREDENTIALS_FILE, 'r') as f:
                return json.load(f)
        except Exception as e:
            log(f"Error loading credentials: {e}")
    return None


def send_email(to_addr, subject, body, html=False, attachments=None):
    """Send an email via SMTP, optionally with file attachments"""
    creds = load_smtp_settings()
    if not creds:
        log("ERROR: No SMTP credentials found")
        return False

    smtp_host = creds.get('smtp_host', 'user@example.com')
    smtp_port = int(creds.get('smtp_port', 587))
    encryption = creds.get('smtp_encryption', 'starttls')
    username = creds.get('username', creds.get('smtp_user', ''))
    password = creds.get('password', creds.get('smtp_pass', ''))
    from_name = creds.get('from_name', 'Kali')
    from_email = creds.get('from_email', username)

    msg = MIMEMultipart('mixed')
    msg['From'] = f"{from_name} <{from_email}>"
    msg['To'] = to_addr
    msg['Subject'] = subject

    if html:
        msg.attach(MIMEText(body, 'html', 'utf-8'))
    else:
        msg.attach(MIMEText(body, 'plain', 'utf-8'))

    # Attach files
    for filepath in (attachments or []):
        if not os.path.exists(filepath):
            log(f"Attachment not found: {filepath}")
            continue
        filename = os.path.basename(filepath)
        try:
            with open(filepath, 'rb') as f:
                part = MIMEBase('application', 'octet-stream')
                part.set_payload(f.read())
            encoders.encode_base64(part)
            part.add_header('Content-Disposition', f'attachment; filename="{filename}"')
            msg.attach(part)
            log(f"Attached: {filename} ({os.path.getsize(filepath)} bytes)")
        except Exception as e:
            log(f"Failed to attach {filepath}: {e}")

    try:
        if encryption == 'ssl':
            server = smtplib.SMTP_SSL(smtp_host, smtp_port, timeout=15)
        else:
            server = smtplib.SMTP(smtp_host, smtp_port, timeout=15)
            server.ehlo()
            if encryption == 'starttls':
                server.starttls()
                server.ehlo()

        server.login(username, password)
        server.sendmail(from_email, to_addr, msg.as_string())
        server.quit()

        log(f"Email sent to {to_addr} — Subject: {subject}")
        print(f"✅ Email sent successfully to {to_addr}")
        return True

    except Exception as e:
        log(f"SMTP error: {e}")
        print(f"❌ Failed to send email: {e}")
        return False


if __name__ == "__main__":
    if len(sys.argv) < 2 or sys.argv[1] == '--help':
        print("Kali Email Sender")
        print("  --to <addr>       Recipient (default: Master's email from credentials)")
        print("  --subject <text>  Email subject")
        print("  --body <text>     Email body")
        print("  --html            Send body as HTML")
        print("  --attach <file>   Attach a file (can be used multiple times)")
        print()
        print("Examples:")
        print('  python3 kali_email_sender.py --subject "Hello" --body "How are you Master"')
        print('  python3 kali_email_sender.py --subject "Screenshot" --body "Here it is" --attach /tmp/screenshot.png')
        print('  python3 kali_email_sender.py --subject "Report" --body "See attached" --attach report.pdf --attach data.csv')
        sys.exit(0)

    # Parse args
    to_addr = None
    subject = "Message from Kali"
    body = ""
    html = False
    attachments = []

    i = 1
    while i < len(sys.argv):
        if sys.argv[i] == '--to' and i + 1 < len(sys.argv):
            to_addr = sys.argv[i + 1]
            i += 2
        elif sys.argv[i] == '--subject' and i + 1 < len(sys.argv):
            subject = sys.argv[i + 1]
            i += 2
        elif sys.argv[i] == '--body' and i + 1 < len(sys.argv):
            body = sys.argv[i + 1]
            i += 2
        elif sys.argv[i] == '--html':
            html = True
            i += 1
        elif sys.argv[i] in ('--attach', '--media', '--file') and i + 1 < len(sys.argv):
            attachments.append(sys.argv[i + 1])
            i += 2
        else:
            i += 1

    # Default recipient from credentials
    if not to_addr:
        creds = load_smtp_settings()
        to_addr = creds.get('to_email', '') if creds else ''
        if not to_addr:
            print("ERROR: No recipient specified. Use --to <email> or set to_email in credentials.")
            sys.exit(1)

    if not body:
        print("ERROR: No body specified. Use --body <text>")
        sys.exit(1)

    success = send_email(to_addr, subject, body, html, attachments)
    sys.exit(0 if success else 1)
