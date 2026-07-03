#!/bin/bash
# EMERGENCY ROLLBACK — restores OpenClaw to the operational state
# Run this if the cutover goes wrong at any step.
set -e

echo "==================================="
echo "  KALI INDEPENDENCE ROLLBACK"
echo "==================================="
echo ""
echo "Stopping native services..."
systemctl --user stop kali-telegram 2>/dev/null || true
systemctl --user stop kali-cron-runner 2>/dev/null || true
systemctl --user disable kali-telegram 2>/dev/null || true
systemctl --user disable kali-cron-runner 2>/dev/null || true
echo "  ✓ Native services stopped"

echo ""
echo "Restarting OpenClaw gateway..."
systemctl --user enable openclaw-gateway
systemctl --user restart openclaw-gateway
sleep 2
STATUS=$(systemctl --user is-active openclaw-gateway)
echo "  OpenClaw gateway status: $STATUS"

echo ""
echo "State:"
echo "  openclaw-gateway:  $(systemctl --user is-active openclaw-gateway)"
echo "  kali-telegram:     $(systemctl --user is-active kali-telegram)"
echo "  kali-cron-runner:  $(systemctl --user is-active kali-cron-runner)"
echo ""
echo "Rollback complete. Kali is back on OpenClaw."
