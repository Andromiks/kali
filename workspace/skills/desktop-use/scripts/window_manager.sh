#!/bin/bash
# KALI WINDOW MANAGER
# Advanced window manipulation toolkit
# Usage: window_manager.sh <command> [args]

COMMAND="$1"

show_help() {
    echo "KALI WINDOW MANAGER"
    echo "==================="
    echo "Commands:"
    echo "  list                    - List all windows"
    echo "  find <name>             - Find window by name"
    echo "  focus <name>            - Focus window"
    echo "  move <name> <x> <y>     - Move window to position"
    echo "  resize <name> <w> <h>   - Resize window"
    echo "  maximize <name>         - Maximize window"
    echo "  minimize <name>         - Minimize window"
    echo "  close <name>            - Close window"
    echo "  arrange                 - Arrange common apps"
    echo "  screenshot <name>       - Screenshot specific window"
    echo ""
    echo "Examples:"
    echo "  $0 list"
    echo "  $0 focus Chrome"
    echo "  $0 move Chrome 100 100"
    echo "  $0 resize Chrome 1200 800"
}

if [ -z "$COMMAND" ]; then
    show_help
    exit 0
fi

case "$COMMAND" in
    "list")
        echo "📋 Listing all windows..."
        DISPLAY=:0 xdotool search --name "" | while read wid; do
            if [ -n "$wid" ]; then
                name=$(DISPLAY=:0 xdotool getwindowname $wid 2>/dev/null)
                if [ -n "$name" ]; then
                    echo "  $wid: $name"
                fi
            fi
        done
        ;;
    
    "find")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 find <window_name>"
            exit 1
        fi
        echo "🔍 Finding: $NAME"
        WID=$(DISPLAY=:0 xdotool search --name "$NAME" | head -1)
        if [ -n "$WID" ]; then
            echo "✅ Found: $WID"
            DISPLAY=:0 xdotool getwindowgeometry $WID
        else
            echo "❌ Not found"
        fi
        ;;
    
    "focus")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 focus <window_name>"
            exit 1
        fi
        echo "🎯 Focusing: $NAME"
        DISPLAY=:0 xdotool search --name "$NAME" windowactivate
        ;;
    
    "move")
        NAME="$2"
        X="$3"
        Y="$4"
        if [ -z "$NAME" ] || [ -z "$X" ] || [ -z "$Y" ]; then
            echo "❌ Usage: $0 move <name> <x> <y>"
            exit 1
        fi
        echo "📍 Moving $NAME to $X,$Y"
        WID=$(DISPLAY=:0 xdotool search --name "$NAME" | head -1)
        DISPLAY=:0 xdotool windowmove $WID $X $Y
        ;;
    
    "resize")
        NAME="$2"
        W="$3"
        H="$4"
        if [ -z "$NAME" ] || [ -z "$W" ] || [ -z "$H" ]; then
            echo "❌ Usage: $0 resize <name> <width> <height>"
            exit 1
        fi
        echo "📐 Resizing $NAME to ${W}x${H}"
        WID=$(DISPLAY=:0 xdotool search --name "$NAME" | head -1)
        DISPLAY=:0 xdotool windowsize $WID $W $H
        ;;
    
    "maximize")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 maximize <name>"
            exit 1
        fi
        echo "🔲 Maximizing: $NAME"
        DISPLAY=:0 xdotool search --name "$NAME" windowactivate
        DISPLAY=:0 xdotool key Alt+F10
        ;;
    
    "minimize")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 minimize <name>"
            exit 1
        fi
        echo "🔽 Minimizing: $NAME"
        WID=$(DISPLAY=:0 xdotool search --name "$NAME" | head -1)
        DISPLAY=:0 xdotool windowminimize $WID
        ;;
    
    "close")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 close <name>"
            exit 1
        fi
        echo "❌ Closing: $NAME"
        DISPLAY=:0 xdotool search --name "$NAME" windowkill
        ;;
    
    "arrange")
        echo "🎨 Arranging workspace..."
        # Common arrangement: Browser left, Terminal top-right, Editor bottom-right
        
        # Chrome on left half
        DISPLAY=:0 xdotool search --name "Chrome" windowmove 0 0 windowsize 960 1080 2>/dev/null && echo "  ✅ Chrome arranged"
        
        # Terminal top-right
        DISPLAY=:0 xdotool search --name "Terminal" windowmove 960 0 windowsize 960 540 2>/dev/null && echo "  ✅ Terminal arranged"
        
        # VS Code bottom-right  
        DISPLAY=:0 xdotool search --name "Code" windowmove 960 540 windowsize 960 540 2>/dev/null && echo "  ✅ VS Code arranged"
        
        echo "✅ Workspace arranged!"
        ;;
    
    "screenshot")
        NAME="$2"
        if [ -z "$NAME" ]; then
            echo "❌ Usage: $0 screenshot <name>"
            exit 1
        fi
        TIMESTAMP=$(date +%Y%m%d_%H%M%S)
        FILE="/tmp/window_${NAME}_${TIMESTAMP}.png"
        echo "📸 Capturing: $NAME"
        DISPLAY=:0 import -window "$NAME" "$FILE" && echo "✅ Saved: $FILE"
        ;;
    
    *)
        echo "❓ Unknown command: $COMMAND"
        show_help
        exit 1
        ;;
esac
