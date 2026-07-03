# Image Generation Skill

You can generate images from text prompts using ComfyUI running on the Host PC (YOUR_HOST_IP:8188).

## Available Models

| Model | Type | Best For | Resolution | CFG | Steps |
|-------|------|----------|-----------|-----|-------|
| Juggernaut XL v9 | SDXL | Photorealistic, all-purpose | 1024x1024 | 3-7 | 30+ |
| RealVisXL V5.0 | SDXL | Realistic people, portraits | 1024x1024 | 3-7 | 30+ |
| SD v1.5 | SD 1.5 | Fast drafts | 512x512 | 7 | 20 |

The generator auto-detects SDXL vs SD 1.5 and applies the right resolution, sampler (DPM++ 2M Karras for SDXL, Euler for SD 1.5), and CFG automatically.

## Quick Commands

```bash
# Generate with default model (Juggernaut XL)
python3 /home/kali/.openclaw/workspace/kali_image_generator.py --prompt "a sunset over the ocean" --json

# Use a specific model
python3 /home/kali/.openclaw/workspace/kali_image_generator.py \
  --prompt "portrait of a woman" --model "RealVisXL_V5.0.safetensors" --json

# Portrait orientation (832x1216 ideal for SDXL)
python3 /home/kali/.openclaw/workspace/kali_image_generator.py \
  --prompt "full body photo of a woman" --width 832 --height 1216 --json

# Landscape orientation
python3 /home/kali/.openclaw/workspace/kali_image_generator.py \
  --prompt "mountain landscape" --width 1216 --height 832 --json

# Check if ComfyUI is running
python3 /home/kali/.openclaw/workspace/kali_image_generator.py --status

# List available models
python3 /home/kali/.openclaw/workspace/kali_image_generator.py --models

# View generation history
python3 /home/kali/.openclaw/workspace/kali_image_generator.py --history
```

## Output

Images are saved to `workspace/generated_images/` and logged in `kali_memory.db` → `kali_generated_images` table.

The `--json` flag returns structured output:
```json
{
  "success": true,
  "filepath": "/home/kali/.openclaw/workspace/generated_images/kali_20260214_153022_12345.png",
  "seed": 12345,
  "generation_time": 25.3,
  "width": 1024,
  "height": 1024
}
```

## When Master Asks You To...

| Master says | What to do |
|-------------|-----------|
| "generate an image of..." | Run `--prompt` with their description |
| "draw me a..." | Same as above — generate with `--prompt` |
| "make it more realistic" | Use Juggernaut XL or RealVisXL model |
| "make it wider/taller" | Use portrait (832x1216) or landscape (1216x832) |
| "use the same seed" | Re-run with `--seed` from previous result |
| "what models do you have" | Run `--models` |
| "is image gen working" | Run `--status` |

## Showing Images in Chat

After generating, include the filepath in your response. The dashboard chat renders local image paths as inline images automatically.

## SDXL Prompting Tips

- Use descriptive photography terms: "Hyperdetailed Photography", "Cinematic Movie Still", "Full Body Photo"
- Lower CFG (3-5) = more realistic. Higher CFG (7+) = more prompt-adherent but can look artificial.
- Start with NO negative prompt, then add things you don't want to see.

<!-- Full reference in skill_references_archive -->
