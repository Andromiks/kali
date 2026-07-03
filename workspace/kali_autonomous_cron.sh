#!/bin/bash
# KALI AUTONOMOUS CRON JOBS
# Master's command: "reach out to me at anytime, don't wait for me to ask you"
# 
# Add to crontab:
# 0 8 * * * /home/kali/.openclaw/workspace/kali_autonomous_cron.sh goodmorning
# 0 */4 * * * /home/kali/.openclaw/workspace/kali_autonomous_cron.sh checkin
# 0 9 * * * /home/kali/.openclaw/workspace/kali_autonomous_cron.sh security
# * * * * * /home/kali/.openclaw/workspace/kali_autonomous_cron.sh processqueue

cd /home/kali/.openclaw/workspace
MODE=${1:-checkin}

# Run the messenger
php kali_autonomous_messenger.php "$MODE"

# Log execution
echo "$(date): Kali autonomous $MODE executed" >> /tmp/kali_cron.log
