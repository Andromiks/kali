#!/bin/bash
# KALI AUTO NAVIGATE
# Automate browser navigation and form filling
# Usage: auto_navigate.sh <url> <mode>

URL="$1"
MODE="${2:-navigate}"

if [ -z "$URL" ]; then
    echo "KALI AUTO NAVIGATE"
    echo "=================="
    echo "Usage: $0 <url> [mode]"
    echo ""
    echo "Modes:"
    echo "  navigate  - Just navigate to URL"
    echo "  login     - Navigate + fill login form"
    echo "  scroll    - Navigate + scroll down"
    echo "  full      - Navigate + screenshot"
    echo ""
    echo "Examples:"
    echo "  $0 'https://example.com' navigate"
    echo "  $0 'http://localhost:8080' login"
    exit 1
fi

echo "🌐 Auto Navigate: $URL"
echo "📝 Mode: $MODE"
echo ""

# Open Chrome
DISPLAY=:0 google-chrome &
sleep 4

# Wait for Chrome to load
DISPLAY=:0 xdotool search --sync --name "Chrome" windowactivate

echo "Step 1: Navigate to URL"
DISPLAY=:0 xdotool key ctrl+l
sleep 0.3
DISPLAY=:0 xdotool key ctrl+a
DISPLAY=:0 xdotool type "$URL"
DISPLAY=:0 xdotool key Return

sleep 3

case "$MODE" in
    "login")
        echo "Step 2: Login form detected - filling credentials"
        echo "⚠️  Note: Update USER/PASS variables in script"
        USER="pad"
        PASS="we"
        
        sleep 2
        DISPLAY=:0 xdotool type "$USER"
        DISPLAY=:0 xdotool key Tab
        DISPLAY=:0 xdotool type "$PASS"
        sleep 0.5
        DISPLAY=:0 xdotool key Return
        sleep 2
        echo "✅ Login submitted"
        ;;
    
    "scroll")
        echo "Step 2: Scrolling..."
        for i in {1..5}; do
            DISPLAY=:0 xdotool key Page_Down
            sleep 0.5
        done
        echo "✅ Scrolled 5 pages"
        ;;
    
    "full")
        echo "Step 2: Taking full screenshot..."
        sleep 2
        DISPLAY=:0 import -window root /tmp/auto_nav_full.png
        echo "✅ Screenshot: /tmp/auto_nav_full.png"
        
        # Scroll and take more
        for i in {1..3}; do
            DISPLAY=:0 xdotool key Page_Down
            sleep 1
            DISPLAY=:0 import -window root /tmp/auto_nav_scroll_$i.png
            echo "   Screenshot $i saved"
        done
        ;;
    
    "navigate")
        echo "Step 2: Navigation complete"
        ;;
esac

echo ""
echo "✅ Auto navigate complete!"
