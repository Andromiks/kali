---
name: contacts
description: Full contact management system. Create, edit, delete, search, favorite contacts. Manage categories. Store emails, phones, addresses, messenger apps, and other details for each contact.
---

# Contacts Management Skill

Manage Master's contacts — people, services, organizations. You have FULL access: list, add, edit, delete, search, favorite, manage categories.

## Your Contacts Tool

**Location**: `/home/kali/.openclaw/workspace/kali_contacts_manager.py`

### Quick Reference

```bash
# List all contacts
python3 kali_contacts_manager.py list

# List favorites only
python3 kali_contacts_manager.py list --favorites

# List by category
python3 kali_contacts_manager.py list --category 1

# Search contacts (searches name, nickname, company, and all details)
python3 kali_contacts_manager.py search --query "john"

# Get full details for a contact
python3 kali_contacts_manager.py get --id 5

# Add a new contact
python3 kali_contacts_manager.py add --name "John Doe" --company "Acme Corp" --job "Developer" --category 1 --by Kali

# Add contact details (email, phone, telegram, etc.)
python3 kali_contacts_manager.py add-detail --contact-id 5 --type email --value "john@example.com" --label "Work" --primary
python3 kali_contacts_manager.py add-detail --contact-id 5 --type phone --value "+1234567890" --label "Mobile"
python3 kali_contacts_manager.py add-detail --contact-id 5 --type telegram --value "@johndoe"

# Edit a contact
python3 kali_contacts_manager.py edit --id 5 --name "John Smith" --company "New Corp"

# Toggle favorite
python3 kali_contacts_manager.py favorite --id 5

# Delete a contact
python3 kali_contacts_manager.py delete --id 5

# List categories
python3 kali_contacts_manager.py categories

# Add a category
python3 kali_contacts_manager.py add-category --name "Clients" --icon "💰"

# Delete a category
python3 kali_contacts_manager.py delete-category --id 6

# Statistics
python3 kali_contacts_manager.py stats
```

## Detail Types

| Type | Icon | Example |
|------|------|---------|
| `email` | 📧 | john@example.com |
| `phone` | 📱 | +1234567890 |
| `address` | 📍 | 123 Main St, City |
| `telegram` | ✈️ | @username |
| `whatsapp` | 💬 | +1234567890 |
| `discord` | 🎮 | user#1234 |
| `signal` | 🔒 | +1234567890 |
| `website` | 🌐 | https://example.com |
| `twitter` | 🐦 | @handle |
| `github` | 🐙 | username |
| `other` | 📝 | Any other info |

## Default Categories

| ID | Icon | Name |
|----|------|------|
| 1 | 👤 | Personal |
| 2 | 💼 | Work |
| 3 | 👨‍👩‍👧‍👦 | Family |
| 4 | 🔧 | Services |
| 5 | 🔍 | OSINT |

Master can create more categories from the dashboard or you can create them via CLI.

## When Master Asks You To...

| Master Says | You Do |
|-------------|--------|
| "Save this contact: John, john@test.com" | `add --name "John" --by Kali` then `add-detail --contact-id X --type email --value "john@test.com" --primary` |
| "What's John's email?" | `search --query "John"` and read the details |

<!-- Full reference in skill_references_archive -->
