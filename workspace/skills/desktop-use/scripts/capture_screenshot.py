#!/usr/bin/env python3
"""
KALI DESKTOP CAPTURE - Advanced Screenshot Tool
Master's Desktop Vision System
"""

import subprocess
import sys
import os
from datetime import datetime
import json

def capture_fullscreen(output_dir="/tmp"):
    """Capture entire desktop"""
    timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
    filename = f"desktop_{timestamp}.png"
    filepath = os.path.join(output_dir, filename)
    
    cmd = ["import", "-window", "root", filepath]
    env = os.environ.copy()
    env["DISPLAY"] = ":0"
    
    try:
        subprocess.run(cmd, env=env, check=True)
        print(f"✅ Screenshot saved: {filepath}")
        
        # Get image info
        info_cmd = ["identify", "-verbose", filepath]
        result = subprocess.run(info_cmd, env=env, capture_output=True, text=True)
        
        # Extract dimensions
        for line in result.stdout.split("\n"):
            if "Print size" in line or "Resolution" in line:
                print(f"   {line.strip()}")
        
        return filepath
    except subprocess.CalledProcessError as e:
        print(f"❌ Error capturing screenshot: {e}")
        return None

def capture_window(window_name, output_dir="/tmp"):
    """Capture specific window by name"""
    timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
    filename = f"window_{window_name.replace(' ', '_')}_{timestamp}.png"
    filepath = os.path.join(output_dir, filename)
    
    cmd = ["import", "-window", window_name, filepath]
    env = os.environ.copy()
    env["DISPLAY"] = ":0"
    
    try:
        subprocess.run(cmd, env=env, check=True)
        print(f"✅ Window screenshot: {filepath}")
        return filepath
    except subprocess.CalledProcessError as e:
        print(f"❌ Error: {e}")
        return None

def capture_region(x, y, width, height, output_dir="/tmp"):
    """Capture screen region"""
    timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")
    filename = f"region_{timestamp}.png"
    filepath = os.path.join(output_dir, filename)
    
    cmd = ["import", "-crop", f"{width}x{height}+{x}+{y}", filepath]
    env = os.environ.copy()
    env["DISPLAY"] = ":0"
    
    try:
        subprocess.run(cmd, env=env, check=True)
        print(f"✅ Region screenshot: {filepath}")
        print(f"   Coordinates: {x},{y} - {width}x{height}")
        return filepath
    except subprocess.CalledProcessError as e:
        print(f"❌ Error: {e}")
        return None

def list_windows():
    """List all visible windows"""
    try:
        # Use xdotool to list windows
        cmd = ["xdotool", "search", "--name", ""]
        env = os.environ.copy()
        env["DISPLAY"] = ":0"
        
        result = subprocess.run(cmd, env=env, capture_output=True, text=True)
        window_ids = result.stdout.strip().split("\n")
        
        windows = []
        for wid in window_ids:
            if wid:
                # Get window name
                name_cmd = ["xdotool", "getwindowname", wid]
                name_result = subprocess.run(name_cmd, env=env, capture_output=True, text=True)
                name = name_result.stdout.strip()
                if name:
                    windows.append({"id": wid, "name": name})
        
        return windows
    except Exception as e:
        print(f"❌ Error listing windows: {e}")
        return []

if __name__ == "__main__":
    if len(sys.argv) < 2:
        print("KALI DESKTOP CAPTURE")
        print("====================")
        print("Usage:")
        print(f"  {sys.argv[0]} full                    - Capture full desktop")
        print(f"  {sys.argv[0]} window 'Window Name'    - Capture specific window")
        print(f"  {sys.argv[0]} region x y w h          - Capture region")
        print(f"  {sys.argv[0]} list                    - List all windows")
        sys.exit(0)
    
    command = sys.argv[1]
    
    if command == "full":
        capture_fullscreen()
    elif command == "window" and len(sys.argv) >= 3:
        window_name = sys.argv[2]
        capture_window(window_name)
    elif command == "region" and len(sys.argv) >= 6:
        x, y, w, h = int(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4]), int(sys.argv[5])
        capture_region(x, y, w, h)
    elif command == "list":
        windows = list_windows()
        print("\nVisible Windows:")
        for w in windows[:20]:  # Limit to 20
            print(f"  {w['id']}: {w['name']}")
    else:
        print("❌ Unknown command or missing arguments")
