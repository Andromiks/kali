#!/usr/bin/env python3
"""
Kali Image Analyzer
Sends an image file to the vision model (Ollama) and returns a description.
Uses the same model configured in dashboard settings for image_analysis.
"""

import base64
import json
import os
import sys
import requests

SETTINGS_FILE = "/home/kali/.openclaw/workspace/dashboard/settings.json"
HOST_OLLAMA = "http://127.0.0.1:11434"
LOCAL_OLLAMA = "http://127.0.0.1:11434"


def load_vision_model():
    """Load vision model config from dashboard settings"""
    if not os.path.exists(SETTINGS_FILE):
        return "openbmb/minicpm-v4.5:8b", HOST_OLLAMA

    with open(SETTINGS_FILE) as f:
        settings = json.load(f)

    # Check task_models.image_analysis first
    task = settings.get("task_models", {}).get("image_analysis", {})
    if task.get("model") and task.get("enabled", False):
        host = LOCAL_OLLAMA if task.get("source") == "local" else HOST_OLLAMA
        return task["model"], host

    # Fallback to legacy vision key
    vision = settings.get("vision", {})
    if vision.get("model"):
        host = LOCAL_OLLAMA if vision.get("source") == "local" else HOST_OLLAMA
        return vision["model"], host

    return "openbmb/minicpm-v4.5:8b", HOST_OLLAMA


def analyze_image(filepath, prompt="Describe this image in detail. If there is text, read it exactly."):
    """Send image to vision model and return description"""
    if not os.path.exists(filepath):
        print(f"❌ File not found: {filepath}")
        return False

    model, host = load_vision_model()

    # Read and encode image
    with open(filepath, "rb") as f:
        image_b64 = base64.b64encode(f.read()).decode("utf-8")

    size_kb = len(image_b64) * 3 / 4 / 1024
    print(f"🔍 Analyzing with {model} ({size_kb:.0f} KB image)...")

    payload = {
        "model": model,
        "messages": [
            {"role": "user", "content": prompt, "images": [image_b64]}
        ],
        "stream": False,
        "options": {"num_ctx": 4096},
    }

    try:
        resp = requests.post(f"{host}/api/chat", json=payload, timeout=180)
        resp.raise_for_status()
        data = resp.json()
        text = data.get("message", {}).get("content", "").strip()
        tokens = data.get("eval_count", 0)
        duration = round((data.get("total_duration", 0)) / 1e9, 1)

        print(f"✅ {model} · {tokens} tok · {duration}s\n")
        print(text)
        return True
    except Exception as e:
        print(f"❌ Error: {e}")
        return False


if __name__ == "__main__":
    if len(sys.argv) < 2 or sys.argv[1] == "--help":
        print("Kali Image Analyzer — describe any image using the vision model")
        print("  python3 kali_image_analyzer.py <image_path> [prompt]")
        print()
        print("Examples:")
        print('  python3 kali_image_analyzer.py photo.png')
        print('  python3 kali_image_analyzer.py photo.png "What text is in this image?"')
        print('  python3 kali_image_analyzer.py generated_images/kali.png "Describe this person"')
        sys.exit(0)

    filepath = sys.argv[1]
    prompt = sys.argv[2] if len(sys.argv) > 2 else "Describe this image in detail. If there is text, read it exactly."

    success = analyze_image(filepath, prompt)
    sys.exit(0 if success else 1)
