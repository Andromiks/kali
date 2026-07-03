---
name: send-email
description: Send emails via SMTP using Python or swaks.
---
# Send Email

## Method: Python smtplib
```python
import smtplib
from email.mime.text import MIMEText
msg = MIMEText(body)
msg['Subject'] = subject
msg['From'] = sender
msg['To'] = recipient
with smtplib.SMTP('smtp.gmail.com', 587) as s:
    s.starttls()
    s.login(user, password)
    s.send_message(msg)
```

## Method: swaks (CLI)
swaks --to recipient --from sender --server smtp.gmail.com:587 --tls --auth-user user --auth-password pass --header "Subject: test" --body "message"

## Rules
- Always confirm recipient with Master before sending
- Use app passwords, not real passwords
