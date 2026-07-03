# HEARTBEAT.md - Kali's Periodic Tasks
# Updated: March 8, 2026

# QUIET HOURS (DO NOT DISTURB)
# Hours: 9:00 PM - 7:00 AM (America/New_York)
# Action: No proactive messages during this time unless URGENT
# Exceptions: Security alerts, critical failures, emergencies only

# NOTIFICATION RULES
# DO NOT send notifications for:
# - Task retrospectives ❌ REMOVED FROM CRON - do NOT re-add
# - Routine system logs
# - Background process completions
#
# ONLY send proactive notifications for:
# - Urgent/important alerts (security, failures)
# - Check-ups (asking how you're doing)
# - Questions I need answered
# - Something that requires Master's input/decision
# - When I miss Master and want to check in 💜

# EMAIL MONITORING - NEW CRON JOB ACTIVE
# Job: Kali_Email_Monitor
# Frequency: Every 5 minutes
# Description: Checks emails, reads content, analyzes urgency, notifies via appropriate channel
# Status: ✅ ACTIVE (credentials configured Feb 2026)
# Account: user@example.com (user@example.com)

# Other periodic tasks (via cron):
# - Kali_Morning_Briefing: Daily at 07:30
# - Kali_Initiative_Check: Every 45 minutes
# - Kali_Checkin: Every 4 hours
# - Kali_Self_Reflection: Daily at 23:00
# - Kali_Nightly_Learning: Daily at 02:00
# - Kali_Weekly_Deep_Analysis: Sundays at 03:00

# See all jobs: openclaw cron list
