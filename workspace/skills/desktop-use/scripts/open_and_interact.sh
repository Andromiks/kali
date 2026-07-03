#!/bin/bash
# KALI OPEN & INTERACT
# Launch apps and interact with them
# Usage: open_and_interact.sh <app> <delay> <action>

APP="$1"
DELAY="${2:-3}"
ACTION="$3"

if [ -z "$APP" ]; then
    echo "KALI OPEN & INTERACT"
    echo "===================="
    echo "Usage: $0 <application> [delay_seconds] [action]"
    echo ""
    echo "Examples:"
    echo "  $0 google-chrome     # Just open Chrome"
    echo "  $0 firefox 5         # Open Firefox, wait 5 seconds"
    echo "  $0 xterm 2 'type'    # Open terminal and type"
    echo ""
    echo "Actions: focus, maximize, type, screenshot"
    exit 1
fi

echo "🚀 Opening: $APP"
echo "⏱️  Delay: ${DELAY}s"

# Open the application
DISPLAY=:0 $APP &
PID=$!

sleep $DELAY

# Find the window
WINDOW_ID=$(DISPLAY=:0 xdotool search --sync --name "" | tail -1)

echo "✅ Window ID: $WINDOW_ID"

# Perform action if specified
case "$ACTION" in
    "focus")
        echo "🎯 Focusing window..."
        DISPLAY=:0 xdotool windowactivate $WINDOW_ID
        ;;
    "maximize")
        echo "🔲 Maximizing window..."
        DISPLAY=:0 xdotool windowactivate $WINDOW_ID
        DISPLAY=:0 xdotool key Alt+F10
        ;;
    "type")
        echo "⌨️  Typing greeting..."
        DISPLAY=:0 xdotool windowactivate $WINDOW_ID
        sleep 0.5
        DISPLAY=:0 xdotool type "echo 'Hello from Kali!'"
        DISPLAY=:0 xdotool key Return
        ;;
    "screenshot")
        echo "📸 Taking screenshot..."
        sleep 1
        DISPLAY=:0 import -window root /tmp/open_interact_result.png
        echo "   Saved: /tmp/open_interact_result.png"
        ;;
    "")
        echo "✅ No action specified - app is running"
        ;;
    *)
        echo "❓ Unknown action: $ACTION"
        ;;
esac

echo ""
echo "✅ Complete - PID: $PID"
