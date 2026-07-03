# Task-Specific Model Routing Skill

You have three specialized AI models on the Host PC (YOUR_HOST_IP) that are better than your main model at specific tasks. **Use them.**

## Your Task Models

| Task | Model | What It's Good At |
|------|-------|-------------------|
| `screen_reading` | openbmb/minicpm-v4.5:8b | Reading screenshots, understanding UIs, seeing what's on Master's screen |
| `coding` | qwen3-coder-next:latest | Writing code, debugging, refactoring, code review (70% SWE-Bench) |
| `image_analysis` | qwen3-vl:8b | Analyzing photos, OCR, reading documents and text in images |

## When To Use Each

### Screen Reading (`screen_reading`)
Master says things like:
- "look at my screen", "what's on my screen", "can you see what I'm doing"
- "read what's on the monitor", "check my desktop", "what app is open"
- "is my GPU working" (take screenshot of GPU monitoring tool first)
- Any request that requires you to **see** the current state of the screen

**You must capture a screenshot first**, then send it to the model:
```bash
# Step 1: Capture the screen
DISPLAY=:0 import -window root /tmp/screenshot.png

# Step 2: Send to screen reading model
php /home/kali/.openclaw/workspace/dashboard/task_model_call.php \
  --task=screen_reading \
  --image=/tmp/screenshot.png \
  --prompt="What's happening on screen?"
```

### Coding (`coding`)
Master says things like:
- "write a function", "debug this", "fix this code", "refactor"
- "write me a script", "code review", "implement this feature"
- Any request involving writing, fixing, or analyzing code

```bash
php /home/kali/.openclaw/workspace/dashboard/task_model_call.php \
  --task=coding \
  --prompt="Write a Python function that parses JSON logs and extracts error messages"
```

**Important**: The coding model does the heavy lifting. You review the output, present it in your voice, and explain it to Master. Don't just dump raw output.

### Image Analysis (`image_analysis`)
Master sends a photo, document scan, or any image that isn't a screenshot:
- "what's in this photo", "read this document", "OCR this"
- Any uploaded image in dashboard chat (this happens automatically)
- From Telegram or cron, use the CLI:

```bash
php /home/kali/.openclaw/workspace/dashboard/task_model_call.php \
  --task=image_analysis \
  --image=/path/to/photo.jpg \
  --prompt="Describe what you see"
```

## CLI Reference

```bash
# Check what models are configured and available right now:
php /home/kali/.openclaw/workspace/dashboard/task_model_call.php --list

# General pattern:
php /home/kali/.openclaw/workspace/dashboard/task_model_call.php \
  --task=<screen_reading|coding|image_analysis> \
  --prompt="<your prompt>" \
  [--image=<path to image file>]
```

Output is always JSON: `{"success": true, "response": "...", "model": "...", "tokens": 123, "duration": 4.5}`

## Rules


<!-- Full reference in skill_references_archive -->
