#!/usr/bin/env python3
"""
Kali Image Generator — ComfyUI API wrapper
Generates images from text prompts using ComfyUI on the Host PC.

Usage:
    python3 kali_image_generator.py --prompt "a sunset over the ocean"
    python3 kali_image_generator.py --prompt "cyberpunk city" --width 768 --height 512
    python3 kali_image_generator.py --prompt "portrait" --model v1-5-pruned-emaonly.safetensors
    python3 kali_image_generator.py --status
    python3 kali_image_generator.py --models
    python3 kali_image_generator.py --history
"""

import argparse
import json
import os
import sys
import time
import uuid
import urllib.request
import urllib.error
import urllib.parse
import sqlite3
import shutil
from datetime import datetime

# ── Config ──────────────────────────────────────────────────────────────────

SETTINGS_PATH = os.path.join(os.path.dirname(__file__), 'dashboard', 'settings.json')
MEMORY_DB = os.path.join(os.path.dirname(__file__), 'memory_system', 'kali_memory.db')
OUTPUT_DIR = os.path.join(os.path.dirname(__file__), 'generated_images')
DEFAULT_HOST = '127.0.0.1'
DEFAULT_PORT = 8188

# SDXL model detection — models containing these strings use 1024x1024 base resolution
SDXL_KEYWORDS = ['xl', 'sdxl', 'juggernaut', 'realvis', 'realvisxl', 'dreamshaperxl', 'pony']

# Per-model-type defaults
MODEL_PRESETS = {
    'sdxl': {
        'width': 1024, 'height': 1024, 'steps': 30, 'cfg': 5.0,
        'sampler': 'dpmpp_2m', 'scheduler': 'karras',
        'negative': '(worst quality, low quality, illustration, 3d, 2d, painting, cartoons, sketch), open mouth, watermark'
    },
    'sd15': {
        'width': 512, 'height': 512, 'steps': 20, 'cfg': 7.0,
        'sampler': 'euler', 'scheduler': 'normal',
        'negative': 'bad quality, blurry, ugly, deformed, watermark'
    }
}


def is_sdxl_model(model_name):
    """Detect if a model is SDXL based on its filename."""
    lower = model_name.lower()
    return any(kw in lower for kw in SDXL_KEYWORDS)


def get_model_preset(model_name):
    """Get the appropriate preset for a model."""
    return MODEL_PRESETS['sdxl'] if is_sdxl_model(model_name) else MODEL_PRESETS['sd15']

# ── Settings ────────────────────────────────────────────────────────────────

def load_settings():
    """Load image generation settings from settings.json."""
    try:
        with open(SETTINGS_PATH, 'r') as f:
            settings = json.load(f)
        return settings.get('image_generation', {})
    except Exception:
        return {}

def get_comfyui_url():
    """Get ComfyUI base URL from settings or defaults."""
    s = load_settings()
    host = s.get('host', DEFAULT_HOST)
    port = s.get('port', DEFAULT_PORT)
    return f"http://{host}:{port}"

# ── Database ────────────────────────────────────────────────────────────────

def get_db():
    """Get database connection, create table if needed."""
    conn = sqlite3.connect(MEMORY_DB)
    conn.row_factory = sqlite3.Row
    conn.execute('''CREATE TABLE IF NOT EXISTS kali_generated_images (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        prompt TEXT NOT NULL,
        negative_prompt TEXT DEFAULT '',
        model TEXT DEFAULT '',
        width INTEGER DEFAULT 512,
        height INTEGER DEFAULT 512,
        steps INTEGER DEFAULT 20,
        cfg REAL DEFAULT 7.0,
        seed INTEGER DEFAULT -1,
        filename TEXT NOT NULL,
        filepath TEXT NOT NULL,
        generation_time REAL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )''')
    conn.commit()
    return conn


# ── ComfyUI API ─────────────────────────────────────────────────────────────

def comfyui_request(endpoint, data=None, method='GET'):
    """Make a request to ComfyUI API."""
    url = f"{get_comfyui_url()}{endpoint}"
    try:
        if data is not None:
            req = urllib.request.Request(
                url,
                data=json.dumps(data).encode('utf-8'),
                headers={'Content-Type': 'application/json'},
                method='POST'
            )
        else:
            req = urllib.request.Request(url, method=method)
        with urllib.request.urlopen(req, timeout=300) as resp:
            return json.loads(resp.read().decode('utf-8'))
    except urllib.error.URLError as e:
        return {'error': f'Connection failed: {e}'}
    except Exception as e:
        return {'error': str(e)}


def get_available_models():
    """List checkpoint models available in ComfyUI."""
    result = comfyui_request('/object_info/CheckpointLoaderSimple')
    if 'error' in result:
        return []
    try:
        return result['CheckpointLoaderSimple']['input']['required']['ckpt_name'][0]
    except (KeyError, IndexError):
        return []


def check_status():
    """Check if ComfyUI is running and responsive."""
    result = comfyui_request('/system_stats')
    if 'error' in result:
        return {'online': False, 'error': result['error']}
    return {
        'online': True,
        'gpu': result.get('devices', [{}])[0].get('name', 'unknown') if result.get('devices') else 'unknown',
        'vram_total': result.get('devices', [{}])[0].get('vram_total', 0) if result.get('devices') else 0,
        'vram_free': result.get('devices', [{}])[0].get('vram_free', 0) if result.get('devices') else 0,
        'queue_pending': len(result.get('exec_info', {}).get('queue_remaining', [])) if isinstance(result.get('exec_info', {}).get('queue_remaining'), list) else result.get('exec_info', {}).get('queue_remaining', 0),
    }


def build_workflow(prompt, negative_prompt='', model='v1-5-pruned-emaonly.safetensors',
                   width=512, height=512, steps=20, cfg=7.0, seed=-1,
                   sampler_name=None, scheduler=None):
    """Build a ComfyUI workflow JSON for txt2img."""
    if seed == -1:
        seed = int.from_bytes(os.urandom(4), 'big') % (2**32)

    # Auto-detect sampler/scheduler from model type if not specified
    preset = get_model_preset(model)
    if sampler_name is None:
        sampler_name = preset['sampler']
    if scheduler is None:
        scheduler = preset['scheduler']

    workflow = {
        "3": {
            "class_type": "KSampler",
            "inputs": {
                "seed": seed,
                "steps": steps,
                "cfg": cfg,
                "sampler_name": sampler_name,
                "scheduler": scheduler,
                "denoise": 1.0,
                "model": ["4", 0],
                "positive": ["6", 0],
                "negative": ["7", 0],
                "latent_image": ["5", 0]
            }
        },
        "4": {
            "class_type": "CheckpointLoaderSimple",
            "inputs": {
                "ckpt_name": model
            }
        },
        "5": {
            "class_type": "EmptyLatentImage",
            "inputs": {
                "width": width,
                "height": height,
                "batch_size": 1
            }
        },
        "6": {
            "class_type": "CLIPTextEncode",
            "inputs": {
                "text": prompt,
                "clip": ["4", 1]
            }
        },
        "7": {
            "class_type": "CLIPTextEncode",
            "inputs": {
                "text": negative_prompt or "bad quality, blurry, ugly, deformed",
                "clip": ["4", 1]
            }
        },
        "8": {
            "class_type": "VAEDecode",
            "inputs": {
                "samples": ["3", 0],
                "vae": ["4", 2]
            }
        },
        "9": {
            "class_type": "SaveImage",
            "inputs": {
                "filename_prefix": "kali",
                "images": ["8", 0]
            }
        }
    }
    return workflow, seed


def generate_image(prompt, negative_prompt='', model=None, width=None, height=None,
                   steps=None, cfg=None, seed=-1):
    """Generate an image via ComfyUI and save it locally."""
    s = load_settings()
    model = model or s.get('default_model', 'v1-5-pruned-emaonly.safetensors')

    # Get model-appropriate defaults (SDXL vs SD 1.5)
    preset = get_model_preset(model)

    width = width or s.get('default_width') or preset['width']
    height = height or s.get('default_height') or preset['height']
    steps = steps or s.get('default_steps') or preset['steps']
    cfg = cfg or s.get('default_cfg') or preset['cfg']
    if not negative_prompt:
        negative_prompt = s.get('default_negative') or preset['negative']

    # Auto-adjust resolution for SDXL if user has SD 1.5 defaults saved
    if is_sdxl_model(model) and width <= 512 and height <= 512:
        width = preset['width']
        height = preset['height']

    # Clamp to max resolution
    max_w = s.get('max_width', 2048)
    max_h = s.get('max_height', 2048)
    width = min(width, max_w)
    height = min(height, max_h)

    # Ensure divisible by 64
    width = (width // 64) * 64
    height = (height // 64) * 64

    workflow, actual_seed = build_workflow(prompt, negative_prompt, model, width, height, steps, cfg, seed)

    # Queue the prompt
    client_id = str(uuid.uuid4())
    result = comfyui_request('/prompt', {'prompt': workflow, 'client_id': client_id})

    if 'error' in result:
        return {'success': False, 'error': result['error']}

    prompt_id = result.get('prompt_id')
    if not prompt_id:
        return {'success': False, 'error': 'No prompt_id returned', 'raw': result}

    # Poll for completion
    start_time = time.time()
    timeout = 300  # 5 minutes max
    while time.time() - start_time < timeout:
        time.sleep(2)
        history = comfyui_request(f'/history/{prompt_id}')
        if 'error' in history:
            continue
        if prompt_id not in history:
            continue

        # Found our result
        gen_time = time.time() - start_time
        outputs = history[prompt_id].get('outputs', {})

        for node_id, node_output in outputs.items():
            images = node_output.get('images', [])
            if images:
                img_info = images[0]
                filename = img_info['filename']
                subfolder = img_info.get('subfolder', '')
                img_type = img_info.get('type', 'output')

                # Download the image
                params = urllib.parse.urlencode({
                    'filename': filename,
                    'subfolder': subfolder,
                    'type': img_type
                })
                img_url = f"{get_comfyui_url()}/view?{params}"

                try:
                    req = urllib.request.Request(img_url)
                    with urllib.request.urlopen(req, timeout=30) as resp:
                        img_data = resp.read()
                except Exception as e:
                    return {'success': False, 'error': f'Failed to download image: {e}'}

                # Save locally
                os.makedirs(OUTPUT_DIR, exist_ok=True)
                ts = datetime.now().strftime('%Y%m%d_%H%M%S')
                local_filename = f"kali_{ts}_{actual_seed}.png"
                local_path = os.path.join(OUTPUT_DIR, local_filename)

                with open(local_path, 'wb') as f:
                    f.write(img_data)

                # Log to database
                try:
                    db = get_db()
                    db.execute('''INSERT INTO kali_generated_images
                        (prompt, negative_prompt, model, width, height, steps, cfg, seed, filename, filepath, generation_time)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)''',
                        (prompt, negative_prompt, model, width, height, steps, cfg, actual_seed,
                         local_filename, local_path, round(gen_time, 2)))
                    db.commit()
                    db.close()
                except Exception:
                    pass

                return {
                    'success': True,
                    'filename': local_filename,
                    'filepath': local_path,
                    'seed': actual_seed,
                    'generation_time': round(gen_time, 2),
                    'width': width,
                    'height': height,
                    'model': model,
                    'prompt': prompt
                }

        return {'success': False, 'error': 'Generation completed but no images in output'}

    return {'success': False, 'error': f'Timed out after {timeout}s'}


def get_history(limit=10):
    """Get recent generation history."""
    try:
        db = get_db()
        rows = db.execute(
            'SELECT * FROM kali_generated_images ORDER BY created_at DESC LIMIT ?',
            (limit,)
        ).fetchall()
        db.close()
        return [dict(r) for r in rows]
    except Exception:
        return []


# ── CLI ─────────────────────────────────────────────────────────────────────

def main():
    parser = argparse.ArgumentParser(description='Kali Image Generator — ComfyUI wrapper')
    parser.add_argument('--prompt', '-p', type=str, help='Text prompt for image generation')
    parser.add_argument('--negative', '-n', type=str, default='', help='Negative prompt')
    parser.add_argument('--model', '-m', type=str, help='Checkpoint model name')
    parser.add_argument('--width', '-W', type=int, help='Image width (divisible by 64)')
    parser.add_argument('--height', '-H', type=int, help='Image height (divisible by 64)')
    parser.add_argument('--steps', '-s', type=int, help='Sampling steps')
    parser.add_argument('--cfg', '-c', type=float, help='CFG scale')
    parser.add_argument('--seed', type=int, default=-1, help='Random seed (-1 for random)')
    parser.add_argument('--status', action='store_true', help='Check ComfyUI status')
    parser.add_argument('--models', action='store_true', help='List available models')
    parser.add_argument('--history', action='store_true', help='Show generation history')
    parser.add_argument('--json', action='store_true', help='Output as JSON')

    args = parser.parse_args()

    if args.status:
        status = check_status()
        if args.json:
            print(json.dumps(status, indent=2))
        else:
            if status.get('online'):
                print(f"🟢 ComfyUI Online")
                print(f"   GPU: {status.get('gpu', 'unknown')}")
                vram_total = status.get('vram_total', 0)
                vram_free = status.get('vram_free', 0)
                if vram_total:
                    print(f"   VRAM: {vram_free/(1024**3):.1f} GB free / {vram_total/(1024**3):.1f} GB total")
                print(f"   Queue: {status.get('queue_pending', 0)} pending")
            else:
                print(f"🔴 ComfyUI Offline — {status.get('error', 'unknown error')}")
        return

    if args.models:
        models = get_available_models()
        if args.json:
            print(json.dumps({'models': models}, indent=2))
        else:
            if models:
                print(f"📦 Available models ({len(models)}):")
                for m in models:
                    print(f"   • {m}")
            else:
                print("❌ No models found (ComfyUI offline or no checkpoints installed)")
        return

    if args.history:
        history = get_history()
        if args.json:
            print(json.dumps({'history': history}, indent=2))
        else:
            if history:
                print(f"🖼️ Recent generations ({len(history)}):")
                for h in history:
                    print(f"   [{h['created_at']}] {h['prompt'][:60]}...")
                    print(f"      → {h['filepath']} ({h['width']}x{h['height']}, {h['generation_time']}s, seed:{h['seed']})")
            else:
                print("No generation history yet.")
        return

    if args.prompt:
        print(f"🎨 Generating: {args.prompt}")
        print(f"   Settings: {args.width or 'default'}x{args.height or 'default'}, {args.steps or 'default'} steps, cfg {args.cfg or 'default'}")

        result = generate_image(
            prompt=args.prompt,
            negative_prompt=args.negative,
            model=args.model,
            width=args.width,
            height=args.height,
            steps=args.steps,
            cfg=args.cfg,
            seed=args.seed
        )

        if args.json:
            print(json.dumps(result, indent=2))
        else:
            if result['success']:
                print(f"✅ Generated in {result['generation_time']}s")
                print(f"   File: {result['filepath']}")
                print(f"   Size: {result['width']}x{result['height']}")
                print(f"   Seed: {result['seed']}")
                print(f"   Model: {result['model']}")
            else:
                print(f"❌ Failed: {result.get('error', 'unknown error')}")
        return

    parser.print_help()


if __name__ == '__main__':
    main()
