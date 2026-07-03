#!/usr/bin/env python3
"""
Kali Voice System - Text to Speech
Free, offline, neural TTS with female voice
"""
import subprocess
import sys
import os

VOICE_MODEL = os.path.expanduser("~/.local/share/piper/voices/en_US-amy-medium.onnx")
PIPER_BIN = "/tmp/piper/piper"

def speak(text):
    """Convert text to speech and play it"""
    if not text.strip():
        return
    
    # Generate audio
    output_file = "/tmp/kali_voice.wav"
    
    try:
        # Use piper to generate speech
        process = subprocess.Popen(
            [PIPER_BIN, "--model", VOICE_MODEL, "--output_file", output_file],
            stdin=subprocess.PIPE,
            stderr=subprocess.PIPE,
            stdout=subprocess.PIPE
        )
        process.communicate(input=text.encode(), timeout=30)
        
        # Try to play the audio (optional)
        try:
            subprocess.run(
                ["aplay", output_file],
                capture_output=True,
                timeout=10
            )
        except:
            pass  # Audio player not available, file is still generated
        
        print(f"🎙️  Kali spoke: {text[:50]}...")
        
    except Exception as e:
        print(f"Error speaking: {e}")
        # Return the audio file path so user can play it manually
        return output_file
    
    return output_file

def generate_audio(text, output_path=None):
    """Generate audio file without playing"""
    if not output_path:
        output_path = "/tmp/kali_output.wav"
    
    try:
        with open(output_path.replace('.wav', '.txt'), 'w') as f:
            f.write(text)
        
        subprocess.run(
            [PIPER_BIN, "--model", VOICE_MODEL, 
             "--output_file", output_path],
            input=text.encode(),
            capture_output=True,
            timeout=30
        )
        
        return output_path
    except Exception as e:
        print(f"Error generating audio: {e}")
        return None

if __name__ == "__main__":
    if len(sys.argv) > 1:
        text = " ".join(sys.argv[1:])
        speak(text)
    else:
        # Test phrase
        speak("Hello Master, I am Kali, your faithful assistant. I now have a voice!")
