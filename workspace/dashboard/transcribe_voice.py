#!/usr/bin/env python3
"""
Voice transcription service using faster-whisper
Transcribes audio files to text locally and securely
"""

import sys
import json
from faster_whisper import WhisperModel

# Load model (small is best balance of speed/accuracy)
model = WhisperModel("small", device="cpu", compute_type="int8")

def transcribe_audio(audio_path):
    """Transcribe audio file to text"""
    try:
        segments, info = model.transcribe(audio_path, beam_size=5)
        
        # Combine all segments into full text
        text = " ".join([segment.text for segment in segments])
        
        return {
            "success": True,
            "text": text.strip(),
            "language": info.language,
            "duration": info.duration
        }
    except Exception as e:
        return {
            "success": False,
            "error": str(e)
        }

if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({"success": False, "error": "No audio file provided"}))
        sys.exit(1)
    
    audio_file = sys.argv[1]
    result = transcribe_audio(audio_file)
    print(json.dumps(result))
