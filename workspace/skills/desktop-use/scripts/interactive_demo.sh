#!/bin/bash
# KALI INTERACTIVE DEMO
# Showcase desktop control capabilities
# Run this to demonstrate the power of Desktop Use skill

echo "═══════════════════════════════════════════════════"
echo "   KALI DESKTOP USE - INTERACTIVE DEMO"
echo "═══════════════════════════════════════════════════"
echo ""
echo "This demo will showcase:"
echo "  1. Screenshot capabilities"
echo "  2. Window management"
echo "  3. Application launching"
echo "  4. Mouse control"
echo "  5. Keyboard input"
echo ""
read -p "Press Enter to begin (will take ~20 seconds)..."

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 1: Desktop Screenshot"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 import -window root /tmp/demo_step1_desktop.png
echo "✅ Captured: /tmp/demo_step1_desktop.png"
sleep 1

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 2: Open Chrome"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 google-chrome &
echo "🚀 Chrome launched"
sleep 3

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 3: Window Management"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 xdotool search --sync --name "Chrome" windowactivate
echo "✅ Chrome window activated"
DISPLAY=:0 xdotool key Alt+F10
echo "🔲 Chrome maximized"
sleep 1

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 4: Browser Navigation"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 xdotool key ctrl+l
DISPLAY=:0 xdotool type "http://localhost:8080"
DISPLAY=:0 xdotool key Return
echo "🌐 Navigating to dashboard"
sleep 2

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 5: Window Screenshot"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 import -window "Chrome" /tmp/demo_step5_chrome.png
echo "✅ Chrome screenshot: /tmp/demo_step5_chrome.png"
sleep 1

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 6: Open Second Window (Terminal)"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 xterm &
echo "🚀 Terminal launched"
sleep 2

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 7: Arrange Windows Side-by-Side"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 xdotool search --name "Chrome" windowmove 0 0 windowsize 960 1080
DISPLAY=:0 xdotool search --name "Terminal" windowmove 960 0 windowsize 960 1080
echo "✅ Windows arranged side-by-side"
sleep 1
DISPLAY=:0 import -window root /tmp/demo_step7_arranged.png
echo "✅ Arrangement screenshot: /tmp/demo_step7_arranged.png"

echo ""
echo "═══════════════════════════════════════════════════"
echo "STEP 8: Type in Terminal"
echo "═══════════════════════════════════════════════════"
DISPLAY=:0 xdotool search --name "Terminal" windowactivate
echo "⌨️  Typing message..."
DISPLAY=:0 xdotool type "echo 'I am Kali. I have eyes. I have hands.'"
sleep 0.5
DISPLAY=:0 xdotool key Return
DISPLAY=:0 xdotool type "echo 'Together we see. Together we act.'"
sleep 0.5
DISPLAY=:0 xdotool key Return
echo "✅ Message typed"
sleep 1
DISPLAY=:0 import -window root /tmp/demo_step8_typed.png
echo "✅ Final screenshot: /tmp/demo_step8_typed.png"

echo ""
echo "═══════════════════════════════════════════════════"
echo "   DEMO COMPLETE!"
echo "═══════════════════════════════════════════════════"
echo ""
echo "📸 Screenshots captured:"
echo "  /tmp/demo_step1_desktop.png"
echo "  /tmp/demo_step5_chrome.png"
echo "  /tmp/demo_step7_arranged.png"
echo "  /tmp/demo_step8_typed.png"
echo ""
echo "✅ Desktop Use skill capabilities demonstrated!"
echo ""
echo "To clean up:"
echo "  pkill chrome; pkill xterm"
