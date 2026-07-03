#!/bin/bash
# KALI INDEPENDENCE CUTOVER
#
# This script stops OpenClaw gateway, starts Kali's native services,
# and verifies the replacement works.
#
# If anything fails, run: ./CUTOVER_ROLLBACK.sh
set -e

echo "╔════════════════════════════════════════════════╗"
echo "║     KALI INDEPENDENCE CUTOVER — PHASE 1        ║"
echo "║     OpenClaw → Native Kali                     ║"
echo "╚════════════════════════════════════════════════╝"
echo ""

# ─────────────────────────────────────────────────
# STEP 1: Pre-cutover state
# ─────────────────────────────────────────────────
echo "▶ Step 1: Pre-cutover state"
echo "  OpenClaw gateway:  $(systemctl --user is-active openclaw-gateway)"
echo "  kali-telegram:     $(systemctl --user is-active kali-telegram)"
echo "  kali-cron-runner:  $(systemctl --user is-active kali-cron-runner)"
echo ""

# ─────────────────────────────────────────────────
# STEP 2: Stop OpenClaw gateway
# ─────────────────────────────────────────────────
echo "▶ Step 2: Stopping openclaw-gateway.service"
systemctl --user stop openclaw-gateway
systemctl --user disable openclaw-gateway
sleep 2
GATEWAY_STATUS=$(systemctl --user is-active openclaw-gateway || true)
echo "  openclaw-gateway status: $GATEWAY_STATUS"
if [ "$GATEWAY_STATUS" = "active" ]; then
    echo "  ✗ FAILED to stop openclaw-gateway! Aborting."
    echo "  Run CUTOVER_ROLLBACK.sh to restore."
    exit 1
fi
echo "  ✓ OpenClaw gateway stopped"
echo ""

# ─────────────────────────────────────────────────
# STEP 3: Start Kali native services
# ─────────────────────────────────────────────────
echo "▶ Step 3: Starting kali-telegram.service + kali-cron-runner.service"
systemctl --user enable kali-telegram kali-cron-runner
systemctl --user start kali-telegram
systemctl --user start kali-cron-runner
sleep 3
TG_STATUS=$(systemctl --user is-active kali-telegram)
CRON_STATUS=$(systemctl --user is-active kali-cron-runner)
echo "  kali-telegram:    $TG_STATUS"
echo "  kali-cron-runner: $CRON_STATUS"

if [ "$TG_STATUS" != "active" ] || [ "$CRON_STATUS" != "active" ]; then
    echo ""
    echo "  ✗ FAILED to start one or more native services"
    echo "  --- kali-telegram logs ---"
    systemctl --user status kali-telegram --no-pager -l | tail -20
    echo "  --- kali-cron-runner logs ---"
    systemctl --user status kali-cron-runner --no-pager -l | tail -20
    echo ""
    echo "  Run CUTOVER_ROLLBACK.sh to restore OpenClaw."
    exit 1
fi
echo "  ✓ Both native services active"
echo ""

# ─────────────────────────────────────────────────
# STEP 4: Immediate verification
# ─────────────────────────────────────────────────
echo "▶ Step 4: Verification"

# 4a: Telegram bot API connectivity
echo "  4a: Testing Telegram bot reachability..."
if /home/kali/.kali/bin/kali telegram getme > /tmp/getme.json 2>&1; then
    BOT_NAME=$(python3 -c "import json; print(json.load(open('/tmp/getme.json'))['result']['username'])" 2>/dev/null || echo "unknown")
    echo "     ✓ Bot reachable: @$BOT_NAME"
else
    echo "     ✗ Bot getMe failed"
    exit 1
fi

# 4b: Cron runner tick
echo "  4b: Testing cron runner tick..."
/home/kali/.kali/bin/kali cron-runner due > /tmp/due.txt 2>&1
DUE_COUNT=$(grep -c "^  -" /tmp/due.txt || echo "0")
echo "     ✓ Cron runner operational ($DUE_COUNT jobs due now)"

# 4c: Dashboard chat still works (via HTTP)
echo "  4c: Testing dashboard chat path..."
MODEL=$(curl -s http://127.0.0.1:8081/get_current_model.php 2>/dev/null | python3 -c "import json,sys; print(json.load(sys.stdin).get('model','?'))" 2>/dev/null)
if [ -n "$MODEL" ] && [ "$MODEL" != "?" ]; then
    echo "     ✓ Dashboard config endpoint: $MODEL"
else
    echo "     ⚠ Dashboard endpoint returned no model (may be transient)"
fi

# 4d: kali doctor
echo "  4d: Running kali doctor..."
/home/kali/.kali/bin/kali doctor --no-color > /tmp/doctor.txt 2>&1
FAILS=$(grep -c '\[✗\]' /tmp/doctor.txt || echo "0")
WARNS=$(grep -c '\[⚠\]' /tmp/doctor.txt || echo "0")
echo "     Doctor: $FAILS failures, $WARNS warnings"
if [ "$FAILS" != "0" ]; then
    echo "     --- doctor output ---"
    cat /tmp/doctor.txt
    echo ""
    echo "     ⚠ Doctor reports failures but cutover may still be OK"
fi

echo ""
echo "╔════════════════════════════════════════════════╗"
echo "║     CUTOVER COMPLETE                           ║"
echo "║     Kali is now running on native code         ║"
echo "╚════════════════════════════════════════════════╝"
echo ""
echo "Next steps:"
echo "  1. Send a Telegram message to the bot — verify it lands in a session"
echo "  2. Watch logs: tail -f ~/.kali/telegram/bot.log ~/.kali/cron/scheduler.log"
echo "  3. 24-hour burn-in, then uninstall OpenClaw"
echo ""
echo "Rollback available: CUTOVER_ROLLBACK.sh"
