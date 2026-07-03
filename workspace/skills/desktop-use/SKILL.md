---
name: desktop-use
description: Desktop automation via xdotool, screenshots, browser control.
---
# Desktop Use

## Tools
- xdotool: window management, keyboard/mouse automation
- scrot/import: screenshots
- xclip: clipboard
- wmctrl: window control
- Chrome CDP via browser profile

## Common Commands
- Screenshot: scrot /tmp/screen.png
- Click: xdotool mousemove X Y click 1
- Type: xdotool type "text"
- Key: xdotool key Return
- Window focus: xdotool search --name "title" windowactivate
- List windows: wmctrl -l
