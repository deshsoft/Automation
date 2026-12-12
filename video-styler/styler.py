"""Nagorik Seba video styler.

Drop a video in the inbox folder; this script adds Bengali subtitles (made from the
audio with Whisper on the NVIDIA GPU), word-by-word highlight, typing / whoosh sound
effects and low background music that ducks under the speech, then writes the
finished video to the output folder.

    python styler.py video.mp4                  # style one video
    python styler.py video.mp4 --srt subs.srt   # use your own subtitles instead of Whisper
    python styler.py --watch                    # keep watching the inbox folder
"""

from __future__ import annotations

import argparse
import json
import random
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
ASSETS = HERE / "assets"
INBOX = HERE / "inbox"
OUTPUT = HERE / "output"


def find_drive_folders() -> tuple[Path, Path] | None:
    """Finds "My Drive/Video Automation/Inbox" and "Output" on any Google Drive letter."""
    import string

    for letter in string.ascii_uppercase[3:]:
        base = Path(f"{letter}:/My Drive/Video Automation")
        try:
            if (base / "Inbox").is_dir():
                (base / "Output").mkdir(exist_ok=True)
                return base / "Inbox", base / "Output"
        except OSError:
            continue
    return None


_drive = find_drive_folders() if sys.platform == "win32" else None
if _drive:
    INBOX, OUTPUT = _drive
VIDEO_EXTENSIONS = {".mp4", ".mov", ".mkv", ".m4v", ".avi", ".webm"}

# ---------------------------------------------------------------------------
# Style 1: Nagorik Seba. Change values here (or in style.json) to tune the look.
# ---------------------------------------------------------------------------
STYLE = {
    "font_file": "NotoSansBengali-Bold.ttf",
    "font_name": "Noto Sans Bengali",
    "font_size_ratio": 0.066,  # of video width
    "text_colour": "FFFFFF",  # words not yet spoken
    "highlight_colour": "FFD400",  # the word being spoken
    "glass_colour": "0E3B5C",  # glossy box base (deep blue-teal)
    "glass_opacity": 0.62,
    "gloss_opacity": 0.22,  # white shine on the top half
    "border_opacity": 0.55,
    "bottom_margin_ratio": 0.20,  # keeps subtitles above a footer
    "max_words": 5,
    "max_seconds": 3.2,
    "music_volume": 0.14,
    "sfx_volume": 0.35,  # pop / typing / click / whoosh
    # GeForce 940MX (4 GB, no fast float16) is too weak for the big model, so the
    # large-v3-turbo model runs on the CPU in int8: best Bengali quality that fits.
    "whisper_model": "large-v3",  # turbo was faster but much worse at Bengali
    # Paste an ElevenLabs API key here (or in style.json) to use ElevenLabs Scribe instead of
    # Whisper: far better Bengali, including regional speech.
    "elevenlabs_api_key": "",
    # Google Gemini (AI Studio key, free tier): used when set and no ElevenLabs key.
    "gemini_api_key": "",
    "gemini_model": "models/gemini-3.5-transcribe",
    # Rewrite each subtitle as clean standard Bengali (no "আ/উ", repeats or dialect spelling),
    # keeping the speaker's meaning. Needs the Gemini key.
    "clean_subtitles": True,
    "gemini_text_model": "models/gemini-flash-latest",
    # Finished videos are sent here and wait for approval (set the token in style.json;
    # the same value goes in STYLER_TOKEN in the Automation server's .env).
    "automation_url": "https://automation.deshsoft.com",
    "automation_token": "",
    # FTP drop (preferred when set): the video, its SRT and NAME.post.json go into the server's
    # storage/app/incoming folder, and Automation turns them into a post (styled:import).
    "ftp_host": "",  # e.g. ftp.deshsoft.com
    "ftp_user": "",
    "ftp_password": "",
    "ftp_tls": True,  # FTPS; set false only if the server has no TLS on FTP
    "whisper_device": "cpu",  # "cuda" only on a newer NVIDIA card (RTX, 6 GB+)
}

style_file = HERE / "style.json"
if style_file.exists():
    STYLE.update(json.loads(style_file.read_text(encoding="utf-8")))


def run(cmd: list[str], cwd: Path | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding="utf-8", errors="replace")


def probe(video: Path) -> dict:
    out = run(["ffprobe", "-v", "error", "-show_entries",
               "stream=codec_type,width,height:stream_tags=rotate:stream_side_data=rotation:format=duration",
               "-of", "json", str(video)])
    if out.returncode != 0:
        raise RuntimeError(f"ffprobe failed: {out.stderr.strip()}")
    data = json.loads(out.stdout)
    vstream = next(s for s in data["streams"] if s["codec_type"] == "video")
    width, height = int(vstream["width"]), int(vstream["height"])
    rotation = vstream.get("tags", {}).get("rotate")
    for side in vstream.get("side_data_list", []):
        rotation = side.get("rotation", rotation)
    if rotation is not None and abs(int(float(rotation))) % 180 == 90:  # phone video filmed upright
        width, height = height, width
    return {
        "width": width,
        "height": height,
        "duration": float(data["format"]["duration"]),
        "has_audio": any(s["codec_type"] == "audio" for s in data["streams"]),
    }


# ---------------------------------------------------------------------------
# Speech to text
# ---------------------------------------------------------------------------
def extract_audio(video: Path, fmt: str = "f32le") -> bytes:
    """16 kHz mono audio via ffmpeg (faster-whisper's own PyAV decoder breaks with newer PyAV)."""
    pcm = subprocess.run(["ffmpeg", "-v", "error", "-i", str(video), "-vn", "-ac", "1", "-ar", "16000",
                          "-f", fmt, "-"], capture_output=True)
    if pcm.returncode != 0:
        raise RuntimeError(f"audio extract failed: {pcm.stderr.decode(errors='replace')[-500:]}")
    return pcm.stdout


BENGALI = re.compile(r"[\u0980-\u09FF]")


def clean_words(words: list[dict]) -> list[dict]:
    """Drops non-Bengali junk (Whisper sometimes outputs Tibetan etc. on music/noise) and
    caps very long word durations so subtitles stay in step with the speech."""
    cleaned = []
    for w in words:
        text = w["word"].replace("\ufffd", "").strip()
        if not text or not BENGALI.search(text):
            continue
        start, end = w["start"], w["end"]
        if end - start > 1.2:
            start = end - 1.2
        cleaned.append({"start": start, "end": end, "word": text})
    return cleaned


def transcribe_elevenlabs(video: Path) -> list[dict]:
    import urllib.request
    import uuid

    wav = extract_audio(video, "wav")
    boundary = uuid.uuid4().hex
    parts = []
    for name, value in (("model_id", "scribe_v1"), ("language_code", "ben"), ("timestamps_granularity", "word")):
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="audio.wav"\r\n'
                 f"Content-Type: audio/wav\r\n\r\n".encode() + wav + b"\r\n")
    parts.append(f"--{boundary}--\r\n".encode())
    request = urllib.request.Request(
        "https://api.elevenlabs.io/v1/speech-to-text", data=b"".join(parts), method="POST",
        headers={"xi-api-key": STYLE["elevenlabs_api_key"], "Content-Type": f"multipart/form-data; boundary={boundary}"})
    with urllib.request.urlopen(request, timeout=600) as response:
        data = json.loads(response.read())
    return [{"start": w["start"], "end": w["end"], "word": w["text"].strip()}
            for w in data.get("words", []) if w.get("type") == "word" and w["text"].strip()]


GEMINI = "https://generativelanguage.googleapis.com"


def gemini_request(url: str, body: bytes, headers: dict, method: str = "POST") -> tuple[dict, dict]:
    import urllib.error
    import urllib.request

    request = urllib.request.Request(url, data=body, method=method,
                                     headers={"x-goog-api-key": STYLE["gemini_api_key"], **headers})
    try:
        with urllib.request.urlopen(request, timeout=900) as response:
            raw = response.read()
            return (json.loads(raw) if raw else {}), dict(response.headers)
    except urllib.error.HTTPError as error:
        raise RuntimeError(f"Gemini HTTP {error.code}: {error.read().decode(errors='replace')[:800]}") from None


def transcribe_gemini(video: Path) -> list[dict]:
    """Gemini 3.5 Transcribe: upload the audio with the Files API, then ask for word timestamps."""
    audio = extract_audio(video, "flac")
    _, headers = gemini_request(f"{GEMINI}/upload/v1beta/files", json.dumps({"file": {"display_name": video.stem}}).encode(), {
        "X-Goog-Upload-Protocol": "resumable", "X-Goog-Upload-Command": "start",
        "X-Goog-Upload-Header-Content-Length": str(len(audio)), "X-Goog-Upload-Header-Content-Type": "audio/flac",
        "Content-Type": "application/json"})
    upload_url = next(v for k, v in headers.items() if k.lower() == "x-goog-upload-url")
    uploaded, _ = gemini_request(upload_url, audio, {
        "X-Goog-Upload-Offset": "0", "X-Goog-Upload-Command": "upload, finalize", "Content-Type": "audio/flac"})
    file = uploaded["file"]
    for _ in range(60):  # wait until the file is ready
        if file.get("state", "ACTIVE") == "ACTIVE":
            break
        time.sleep(2)
        file, _ = gemini_request(f"{GEMINI}/v1beta/{file['name']}", None, {}, "GET")

    # The docs show these fields separately; try the likely combinations until one is accepted.
    attempts = [
        {"language_codes": ["bn-BD"], "mode": {"type": "verbatim", "timestamp_granularities": ["word"]}},
        {"language_codes": ["bn-IN"], "mode": {"type": "verbatim", "timestamp_granularities": ["word"]}},
        {"language_codes": [], "mode": {"type": "verbatim", "timestamp_granularities": ["word"]}},
        {"language_codes": ["bn-BD"], "mode": {"type": "verbatim"}, "timestamp_granularities": ["word"]},
    ]
    errors = []
    for config in attempts:
        body = {"model": STYLE["gemini_model"],
                "input": [{"type": "audio", "uri": file["uri"], "mime_type": "audio/flac"}],
                "generation_config": {"transcription_config": config}}
        try:
            result, _ = gemini_request(f"{GEMINI}/v1beta/interactions", json.dumps(body).encode(),
                                       {"Content-Type": "application/json"})
        except RuntimeError as error:
            errors.append(str(error))
            continue
        for _ in range(180):  # long audio may finish asynchronously
            if result.get("status", "completed") == "completed":
                break
            time.sleep(5)
            result, _ = gemini_request(f"{GEMINI}/v1beta/{result['id']}", None, {}, "GET")

        words = []

        def collect(node) -> None:
            if isinstance(node, dict):
                if node.get("type") == "word_info" and "start_offset" in node:
                    words.append({"start": float(str(node["start_offset"]).rstrip("s")),
                                  "end": float(str(node["end_offset"]).rstrip("s")),
                                  "word": str(node.get("text", "")).strip()})
                for value in node.values():
                    collect(value)
            elif isinstance(node, list):
                for value in node:
                    collect(value)

        collect(result)
        if words:
            return sorted(words, key=lambda w: w["start"])
        errors.append("no word timestamps in response: " + json.dumps(result, ensure_ascii=False)[:800])
    raise RuntimeError("Gemini transcription failed: " + " | ".join(errors))


def transcribe(video: Path) -> list[dict]:
    """Returns words: [{start, end, word}] from ElevenLabs or Gemini (if a key is set), else local Whisper."""
    if STYLE.get("elevenlabs_api_key"):
        return clean_words(transcribe_elevenlabs(video))
    if STYLE.get("gemini_api_key"):
        return clean_words(transcribe_gemini(video))

    import numpy as np
    from faster_whisper import WhisperModel

    model = None
    if STYLE["whisper_device"] == "cuda":
        try:
            model = WhisperModel(STYLE["whisper_model"], device="cuda", compute_type="float16")
        except Exception as error:
            print(f"  GPU not usable ({error}); using CPU")
    if model is None:
        model = WhisperModel(STYLE["whisper_model"], device="cpu", compute_type="int8")

    audio = np.frombuffer(extract_audio(video), dtype=np.float32)
    segments, _ = model.transcribe(
        audio, language="bn", word_timestamps=True, beam_size=5,
        vad_filter=True, vad_parameters={"min_silence_duration_ms": 500},
        condition_on_previous_text=False,  # stops one mistake repeating through the video
        hallucination_silence_threshold=2.0,
        initial_prompt="আসসালামু আলাইকুম। আজকে আমরা বাংলাদেশের মানুষের কথা বলব।",
    )
    words = []
    for segment in segments:
        for w in segment.words or []:
            words.append({"start": w.start, "end": w.end, "word": w.word.strip()})
    return clean_words(words)


def read_srt(path: Path) -> list[dict]:
    """Turns an SRT file into words, spreading each line's time across its words."""
    words = []
    blocks = re.split(r"\n\s*\n", path.read_text(encoding="utf-8-sig").strip())
    stamp = r"(\d+):(\d+):(\d+)[,.](\d+)"
    for block in blocks:
        match = re.search(stamp + r"\s*-->\s*" + stamp, block)
        if not match:
            continue
        g = [int(x) for x in match.groups()]
        start = g[0] * 3600 + g[1] * 60 + g[2] + g[3] / 1000
        end = g[4] * 3600 + g[5] * 60 + g[6] + g[7] / 1000
        text = " ".join(block[match.end():].split())
        parts = text.split()
        if not parts:
            continue
        total = sum(len(p) for p in parts)
        t = start
        for p in parts:
            d = (end - start) * len(p) / total
            words.append({"start": t, "end": t + d, "word": p})
            t += d
        words[-1]["line_end"] = True
    return words


def group_captions(words: list[dict]) -> list[list[dict]]:
    captions, current = [], []
    for w in words:
        if current:
            too_long = len(current) >= STYLE["max_words"] or w["end"] - current[0]["start"] > STYLE["max_seconds"]
            pause = w["start"] - current[-1]["end"] > 0.7
            sentence_end = current[-1]["word"].endswith(("।", "?", "!", "."))
            if too_long or pause or sentence_end or current[-1].get("line_end"):
                captions.append(current)
                current = []
        current.append(w)
    if current:
        captions.append(current)
    return captions


CLEAN_PROMPT = """তুমি একজন বাংলা ভিডিও সাবটাইটেল সম্পাদক। নিচে একটা ভিডিওর সাবটাইটেল লাইনগুলো JSON তালিকায় আছে,
কথা শুনে স্বয়ংক্রিয়ভাবে লেখা, তাই ভুল বানান, আঞ্চলিক উচ্চারণ, "আ", "উ", "মানে" ধরনের থেমে থাকা শব্দ আর পুনরাবৃত্তি আছে।
প্রতিটা লাইন শুদ্ধ, সহজ, প্রমিত বাংলায় নতুন করে লেখো:
- বক্তার মূল কথা আর অর্থ ঠিক রাখো, নিজের কোনো কথা যোগ করবে না।
- থেমে থাকা শব্দ, অপ্রয়োজনীয় পুনরাবৃত্তি বাদ দাও, ভুল শোনা শব্দ প্রসঙ্গ দেখে ঠিক করো।
- সংখ্যা ও টাকার পরিমাণ পরিষ্কার করে লেখো (যেমন "এক হাজার টাকায়")।
- আশেপাশের মানুষের সাথে ব্যক্তিগত কথা (যেমন "খাবো না বাবা", "শোনো") মূল বক্তব্যের অংশ নয়, সেগুলোর জায়গায় "" দাও।
  তবে সেই প্রসঙ্গ বক্তব্যের শুরুর ভূমিকা হলে ছোট করে রাখো (যেমন "খেতে খেতে একটা কথা মনে পড়লো, তাই আপনাদের সাথে শেয়ার করি")।
- বক্তা যে সংখ্যা/অঙ্ক বলেছেন হুবহু সেটাই রাখো; একটা অঙ্ক বলে থেমে আরেকটায় গেলে শেষে যেটা বলেছেন সেটা নাও।
- তালিকার মতো ধাপে ধাপে বলা কথা (এক হাজার, এক লাখ, এক কোটি...) প্রতিটা আলাদা লাইনে রাখো, জোড়া লাগাবে না।
- লাইনে কাজের কোনো কথা না থাকলে "" দাও।
- প্রতিটা লাইন ছোট রাখো, সর্বোচ্চ ৮টা শব্দ।
- ঠিক একই সংখ্যক লাইন, একই ক্রমে, শুধু JSON স্ট্রিং তালিকা হিসেবে ফেরত দাও।

লাইনগুলো:
"""


def clean_captions(captions: list[list[dict]]) -> list[list[dict]]:
    """Uses Gemini to turn word-for-word speech into clean subtitle lines, keeping each line's timing."""
    texts = [" ".join(w["word"] for w in c) for c in captions]
    body = {"contents": [{"parts": [{"text": CLEAN_PROMPT + json.dumps(texts, ensure_ascii=False)}]}],
            "generationConfig": {"responseMimeType": "application/json", "temperature": 0.2}}
    result, _ = gemini_request(f"{GEMINI}/v1beta/{STYLE['gemini_text_model']}:generateContent",
                               json.dumps(body).encode(), {"Content-Type": "application/json"})
    cleaned = json.loads(result["candidates"][0]["content"]["parts"][0]["text"])
    if not isinstance(cleaned, list) or len(cleaned) != len(captions):
        raise RuntimeError(f"cleaner returned {len(cleaned) if isinstance(cleaned, list) else 'no'} lines for {len(captions)}")
    out = []
    for caption, text in zip(captions, cleaned):
        new_words = str(text).split()
        if not new_words:
            continue
        start, end = caption[0]["start"], caption[-1]["end"]
        total = sum(len(w) for w in new_words)
        t = start
        words = []
        for w in new_words:  # spread the line's time over the new words for the highlight
            d = (end - start) * len(w) / total
            words.append({"start": t, "end": t + d, "word": w})
            t += d
        out.append(words)
    return out


# ---------------------------------------------------------------------------
# Subtitles (ASS: box behind text, words light up as they are spoken)
# ---------------------------------------------------------------------------
def ass_time(t: float) -> str:
    t = max(0.0, t)
    cs = int(round(t * 100))
    return f"{cs // 360000}:{cs // 6000 % 60:02d}:{cs // 100 % 60:02d}.{cs % 100:02d}"


def ass_colour(hex_rgb: str, opacity: float = 1.0) -> str:
    r, g, b = hex_rgb[0:2], hex_rgb[2:4], hex_rgb[4:6]
    alpha = round((1 - opacity) * 255)
    return f"&H{alpha:02X}{b}{g}{r}".upper()


_shaper = None


def text_width(text: str, size: int) -> float:
    """Width in pixels of Bengali text as libass will draw it (HarfBuzz shaping)."""
    global _shaper
    import uharfbuzz as hb

    if _shaper is None:
        blob = hb.Blob.from_file_path(str(ASSETS / "fonts" / STYLE["font_file"]))
        face = hb.Face(blob)
        font = hb.Font(face)
        ext = font.get_font_extents("ltr")
        _shaper = (font, ext.ascender - ext.descender)
    font, line_height = _shaper
    buf = hb.Buffer()
    buf.add_str(text)
    buf.guess_segment_properties()
    hb.shape(font, buf)
    units = sum(p.x_advance for p in buf.glyph_positions)
    return units * size / line_height


def rounded_rect(w: float, h: float, r: float, top_only: bool = False) -> str:
    """ASS drawing path of a rounded rectangle at (0,0); top_only draws the upper half shine."""
    k = r * 0.45
    if top_only:
        hh = h * 0.5
        return (f"m {r} 0 l {w - r} 0 b {w - k} 0 {w} {k} {w} {r} l {w} {hh} l 0 {hh} l 0 {r} "
                f"b 0 {k} {k} 0 {r} 0")
    return (f"m {r} 0 l {w - r} 0 b {w - k} 0 {w} {k} {w} {r} l {w} {h - r} b {w} {h - k} {w - k} {h} {w - r} {h} "
            f"l {r} {h} b {k} {h} 0 {h - k} 0 {h - r} l 0 {r} b 0 {k} {k} 0 {r} 0")


def build_ass(captions: list[list[dict]], width: int, height: int) -> str:
    base_size = round(width * STYLE["font_size_ratio"])
    cx = width // 2
    cy = height - round(height * STYLE["bottom_margin_ratio"])
    header = f"""[Script Info]
ScriptType: v4.00+
PlayResX: {width}
PlayResY: {height}
WrapStyle: 2
ScaledBorderAndShadow: yes

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Sub,{STYLE['font_name']},{base_size},{ass_colour(STYLE['highlight_colour'])},{ass_colour(STYLE['text_colour'])},&H00000000,&H80000000,0,0,0,0,100,100,0,0,1,0,2,5,0,0,0,1
Style: Box,Arial,20,&H00FFFFFF,&H00FFFFFF,&H00FFFFFF,&H00000000,0,0,0,0,100,100,0,0,1,0,0,7,0,0,0,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
"""
    glass = ass_colour(STYLE["glass_colour"], STYLE["glass_opacity"])
    gloss = ass_colour("FFFFFF", STYLE["gloss_opacity"])
    edge = ass_colour("FFFFFF", STYLE["border_opacity"])
    lines = []
    for i, caption in enumerate(captions):
        start = caption[0]["start"]
        end = caption[-1]["end"] + 0.3
        if i + 1 < len(captions):
            end = min(end, captions[i + 1][0]["start"] - 0.02)
        caption_text = " ".join(w["word"] for w in caption)
        size = base_size
        tw = text_width(caption_text, size)
        if tw > width * 0.84:  # too wide: shrink this line
            size = int(size * width * 0.84 / tw)
            tw = text_width(caption_text, size)
        pad_x, box_h = size * 0.7, size * 1.6
        box_w = tw + 2 * pad_x
        bx, by = cx - box_w / 2, cy - box_h / 2
        r = box_h * 0.32

        t0, t1 = ass_time(start), ass_time(end)
        pop = (f"\\org({cx},{cy})\\fad(120,140)\\fscx70\\fscy70"
               f"\\t(0,170,\\fscx106\\fscy106)\\t(170,260,\\fscx100\\fscy100)")
        shape = rounded_rect(box_w, box_h, r)
        lines += [
            # soft drop shadow
            f"Dialogue: 0,{t0},{t1},Box,,0,0,0,,{{\\an7\\pos({bx:.0f},{by + size * 0.18:.0f}){pop}"
            f"\\1c&H000000&\\1a&H90&\\blur{size * 0.25:.0f}\\p1}}{shape}",
            # glass body
            f"Dialogue: 1,{t0},{t1},Box,,0,0,0,,{{\\an7\\pos({bx:.0f},{by:.0f}){pop}"
            f"\\1c{glass[:2]}{glass[4:]}&\\1a&H{glass[2:4]}&\\blur1\\p1}}{shape}",
            # glossy shine on the top half
            f"Dialogue: 2,{t0},{t1},Box,,0,0,0,,{{\\an7\\pos({bx + 2:.0f},{by + 2:.0f}){pop}"
            f"\\1c&HFFFFFF&\\1a&H{gloss[2:4]}&\\blur3\\p1}}{rounded_rect(box_w - 4, box_h - 4, r - 2, top_only=True)}",
            # thin bright rim
            f"Dialogue: 3,{t0},{t1},Box,,0,0,0,,{{\\an7\\pos({bx:.0f},{by:.0f}){pop}"
            f"\\1a&HFF&\\bord{max(2, size // 28)}\\3c&HFFFFFF&\\3a&H{edge[2:4]}&\\blur0.6\\p1}}{shape}",
        ]

        karaoke, cursor = [], start
        for w in caption:
            gap = max(0, round((w["start"] - cursor) * 100))
            if gap:
                karaoke.append(f"{{\\k{gap}}}")
            dur = max(1, round((w["end"] - w["start"]) * 100))
            karaoke.append(f"{{\\kf{dur}}}{w['word']} ")
            cursor = w["end"]
        lines.append(f"Dialogue: 4,{t0},{t1},Sub,,0,0,0,,{{\\an5\\pos({cx},{cy}){pop}\\fs{size}}}"
                     f"{''.join(karaoke).rstrip()}")
    return header + "\n".join(lines) + "\n"


def write_srt(captions: list[list[dict]], path: Path) -> None:
    def stamp(t: float) -> str:
        ms = int(round(t * 1000))
        return f"{ms // 3600000:02d}:{ms // 60000 % 60:02d}:{ms // 1000 % 60:02d},{ms % 1000:03d}"

    parts = []
    for i, c in enumerate(captions, 1):
        parts.append(f"{i}\n{stamp(c[0]['start'])} --> {stamp(c[-1]['end'])}\n{' '.join(w['word'] for w in c)}\n")
    path.write_text("\n".join(parts), encoding="utf-8")


# ---------------------------------------------------------------------------
# Sound
# ---------------------------------------------------------------------------
def find_asset(folder: str, *keywords: str) -> Path | None:
    files = sorted((ASSETS / folder).glob("*.*"))
    for f in files:
        if any(k in f.name.lower() for k in keywords):
            return f
    return None


def pick_music() -> Path | None:
    tracks = [f for f in (ASSETS / "music").glob("*.*") if f.suffix.lower() in {".mp3", ".wav", ".m4a", ".ogg"}]
    return random.choice(tracks) if tracks else None


def build_audio(captions, info, inputs: list[str]) -> tuple[str, str]:
    """Returns (filter_complex, label of the final audio)."""
    filters, mix = [], []
    voice = "[0:a]" if info["has_audio"] else None
    if voice is None:
        filters.append(f"anullsrc=r=48000:cl=stereo,atrim=0:{info['duration']:.2f}[voice]")
    else:
        filters.append("[0:a]aresample=48000,aformat=channel_layouts=stereo,asplit=2[voice][key]")
    mix.append("[voice]")

    sfx_vol = STYLE["sfx_volume"]
    n = len(captions)
    sounds = {
        "typing": find_asset("sfx", "typing", "keyboard"),
        "pop": find_asset("sfx", "pop", "bubble"),
        "click": find_asset("sfx", "click"),
        "whoosh": find_asset("sfx", "whoosh", "cymbal"),
        "bell": find_asset("sfx", "bell", "notification"),
    }

    def add_input(path: Path) -> int:
        inputs.extend(["-i", str(path)])
        return sum(1 for x in inputs if x == "-i") - 1

    def place(name: str, length: float, volume: float, times: list[float]) -> None:
        """Puts copies of one sound at the given times."""
        if not sounds[name] or not times:
            return
        idx = add_input(sounds[name])
        filters.append(f"[{idx}:a]aresample=48000,aformat=channel_layouts=stereo,atrim=0:{length},"
                       f"afade=t=out:st={max(0, length - 0.12):.2f}:d=0.12,volume={volume},asplit={len(times)}"
                       + "".join(f"[{name}{k}]" for k in range(len(times))))
        for k, t in enumerate(times):
            ms = max(0, int(t * 1000))
            filters.append(f"[{name}{k}]adelay={ms}|{ms}[{name}d{k}]")
            mix.append(f"[{name}d{k}]")

    # caption comes in: pop, then keyboard typing while the words arrive
    place("pop", 0.25, sfx_vol, [c[0]["start"] for c in captions])
    if sounds["typing"]:
        short = [c for c in captions if sum(len(w["word"]) for w in c) < 14]
        longer = [c for c in captions if c not in short]
        place("typing", 0.6, sfx_vol * 0.55, [c[0]["start"] + 0.05 for c in short])
        if longer:
            sounds["typing2"] = sounds["typing"]
            place("typing2", 1.2, sfx_vol * 0.55, [c[0]["start"] + 0.05 for c in longer])
    # caption goes out: soft click (only when there is a pause after it)
    exits = [c[-1]["end"] + 0.25 for i, c in enumerate(captions)
             if i + 1 == n or captions[i + 1][0]["start"] - c[-1]["end"] > 0.5]
    place("click", 0.2, sfx_vol * 0.8, exits)
    # a question gets a light bell instead of nothing
    place("bell", 0.8, sfx_vol * 0.7, [c[-1]["end"] for c in captions if c[-1]["word"].endswith("?")])
    # opening whoosh
    place("whoosh", 1.6, sfx_vol, [0.0])

    music = pick_music()
    if music:
        inputs += ["-stream_loop", "-1", "-i", str(music)]
        idx = sum(1 for a in inputs if a == "-i") - 1
        d = info["duration"]
        filters.append(f"[{idx}:a]aresample=48000,aformat=channel_layouts=stereo,atrim=0:{d:.2f},"
                       f"volume={STYLE['music_volume']},afade=t=in:d=1,afade=t=out:st={max(0, d - 2):.2f}:d=2[mus]")
        if voice is not None:
            filters.append("[mus][key]sidechaincompress=threshold=0.03:ratio=6:attack=20:release=400[musd]")
            mix.append("[musd]")
        else:
            mix.append("[mus]")
    elif voice is not None:
        filters.append("[key]anullsink")

    filters.append(f"{''.join(mix)}amix=inputs={len(mix)}:duration=first:normalize=0,alimiter=limit=0.95[aout]")
    return ";".join(filters), "[aout]"


# ---------------------------------------------------------------------------
# Render
# ---------------------------------------------------------------------------
def style_video(video: Path, srt: Path | None = None) -> Path:
    OUTPUT.mkdir(exist_ok=True)
    info = probe(video)
    print(f"▶ {video.name}  ({info['width']}x{info['height']}, {info['duration']:.0f}s)")

    print("  1/3 subtitles…")
    words = read_srt(srt) if srt else transcribe(video)
    captions = group_captions(words)
    if not srt and STYLE.get("clean_subtitles") and STYLE.get("gemini_api_key"):
        try:
            captions = clean_captions(captions)
        except Exception as error:  # keep the word-for-word subtitles rather than fail
            print(f"  subtitle clean-up skipped: {error}")
    out = OUTPUT / f"{video.stem}_styled.mp4"
    write_srt(captions, OUTPUT / f"{video.stem}.srt")

    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / "fonts").mkdir()
        shutil.copy(ASSETS / "fonts" / STYLE["font_file"], work / "fonts")
        (work / "subs.ass").write_text(build_ass(captions, info["width"], info["height"]), encoding="utf-8")

        inputs = ["-i", str(video.resolve())]
        audio_graph, audio_label = build_audio(captions, info, inputs)

        video_chain = "[0:v]ass=subs.ass:fontsdir=fonts:shaping=complex"
        footer = ASSETS / "footer.png"
        if footer.exists():
            inputs += ["-i", str(footer)]
            fidx = sum(1 for a in inputs if a == "-i") - 1
            video_chain += (f"[vs];[{fidx}:v]scale={info['width']}:-1[ft];"
                            f"[vs][ft]overlay=0:H-h:format=auto")
        video_chain += ",format=yuv420p[vout]"
        graph = video_chain + ";" + audio_graph

        print("  2/3 rendering…")
        tmp_out = work / "out.mp4"
        base = ["ffmpeg", "-y", "-hide_banner", "-loglevel", "error", *inputs,
                "-filter_complex", graph, "-map", "[vout]", "-map", audio_label]
        tail = ["-c:a", "aac", "-b:a", "192k", "-movflags", "+faststart", "-shortest", str(tmp_out)]
        result = run(base + ["-c:v", "h264_nvenc", "-preset", "p5", "-cq", "21", "-b:v", "0"] + tail, cwd=work)
        if result.returncode != 0:
            print("  NVIDIA encoder unavailable, using CPU encoder")
            result = run(base + ["-c:v", "libx264", "-preset", "veryfast", "-crf", "20"] + tail, cwd=work)
        if result.returncode != 0:
            raise RuntimeError(result.stderr[-2000:])
        shutil.move(str(tmp_out), out)

    print(f"  3/3 done → {out}")
    return out


LOG = HERE / "styler.log"


def log(message: str) -> None:
    """Prints and appends to styler.log, plus a copy in the Drive folder so it can be read from anywhere."""
    print(message)
    line = f"{time.strftime('%Y-%m-%d %H:%M:%S')} {message}\n"
    targets = [LOG]
    if _drive:
        targets.append(OUTPUT.parent / "log.txt")
    for target in targets:
        try:
            with target.open("a", encoding="utf-8") as f:
                f.write(line)
        except OSError:
            pass


def upload_to_automation(video: Path, srt: Path, settings: dict | None = None) -> dict | None:
    """Sends the finished video + SRT (+ caption, accounts, schedule time) to Automation; returns the server's answer."""
    if not STYLE.get("automation_token"):
        return {"status": "not sent (no automation_token)"}
    import urllib.request
    import uuid

    boundary = uuid.uuid4().hex
    body = []
    for field, path, mime in (("video", video, "video/mp4"), ("srt", srt, "text/plain")):
        if not path.exists():
            continue
        body.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{path.name}"\r\n'
                    f"Content-Type: {mime}\r\n\r\n".encode() + path.read_bytes() + b"\r\n")
    settings = settings or {}
    fields = [("title", settings.get("title")), ("caption", settings.get("caption")),
              ("scheduled_at", settings.get("scheduled_at"))]
    fields += [("accounts[]", name) for name in settings.get("accounts", [])]
    for name, value in fields:
        if value:
            body.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    body.append(f"--{boundary}--\r\n".encode())
    request = urllib.request.Request(
        STYLE["automation_url"].rstrip("/") + "/api/styled-videos", data=b"".join(body), method="POST",
        headers={"Authorization": f"Bearer {STYLE['automation_token']}", "Accept": "application/json",
                 "Content-Type": f"multipart/form-data; boundary={boundary}"})
    with urllib.request.urlopen(request, timeout=1800) as response:
        return json.loads(response.read())


RETRY_MINUTES = [5, 10, 20, 40, 60]  # wait after each failed upload; stays at 60 after that


def retry_wait(failures: int) -> int:
    """Seconds to wait after the given number of failed uploads (5, 10, 20, 40, then every 60 minutes)."""
    return RETRY_MINUTES[min(failures, len(RETRY_MINUTES)) - 1] * 60


def post_settings(video: Path) -> dict:
    """Optional <name>.post.json beside the video: caption, accounts (page names), scheduled_at ("2026-12-12 20:00")."""
    path = video.with_suffix(".post.json")
    try:
        return json.loads(path.read_text(encoding="utf-8-sig")) if path.exists() else {}
    except (OSError, ValueError) as error:
        log(f"  Could not read {path.name}: {error}")
        return {}


def companions(video: Path) -> list[Path]:
    return [p for p in (video.with_suffix(".srt"), video.with_suffix(".post.json")) if p.exists()]


def move_with_companions(video: Path, folder: Path) -> None:
    for path in [video, *companions(video)]:
        shutil.move(str(path), folder / path.name)


def upload_via_ftp(video: Path, srt: Path, settings: dict) -> dict:
    """Uploads video, SRT and NAME.post.json (last: it tells the server the upload is complete)."""
    import ftplib
    import io

    ftp = ftplib.FTP_TLS(timeout=120) if STYLE.get("ftp_tls", True) else ftplib.FTP(timeout=120)
    ftp.connect(STYLE["ftp_host"], int(STYLE.get("ftp_port", 21)))
    ftp.login(STYLE["ftp_user"], STYLE["ftp_password"])
    if isinstance(ftp, ftplib.FTP_TLS):
        ftp.prot_p()
    try:
        def put(name: str, data) -> None:  # temporary name first, so the server never sees half a file
            ftp.storbinary(f"STOR {name}.part", data, blocksize=1024 * 256)
            try:
                ftp.delete(name)
            except ftplib.error_perm:
                pass
            ftp.rename(f"{name}.part", name)

        with video.open("rb") as f:
            put(video.name, f)
        if srt.exists():
            with srt.open("rb") as f:
                put(f"{video.stem}.srt", f)
        put(f"{video.stem}.post.json", io.BytesIO(json.dumps(settings, ensure_ascii=False).encode("utf-8")))
    finally:
        try:
            ftp.quit()
        except Exception:
            ftp.close()
    when = settings.get("scheduled_at")
    return {"status": "uploaded by FTP, Automation posts it within a minute",
            "scheduled_at": when, "review_url": STYLE.get("automation_url", "")}


def try_upload(source: Path) -> bool:
    """Sends the styled copy of an inbox video to Automation. True once the server has accepted it."""
    styled = OUTPUT / f"{source.stem}_styled.mp4"
    if not styled.exists():
        log(f"  Styled file missing for {source.name}")
        return False
    try:
        srt, settings = OUTPUT / f"{source.stem}.srt", post_settings(source)
        if STYLE.get("ftp_host"):
            result = upload_via_ftp(styled, srt, settings)
        else:
            result = upload_to_automation(styled, srt, settings)
    except Exception as error:
        log(f"  Upload to Automation failed: {error}")
        return False
    if result:
        when = f", scheduled {result.get('scheduled_at')}" if result.get("scheduled_at") else ""
        log(f"  COMPLETE: sent to Automation ({result.get('status')}{when}): {result.get('review_url')}")
    return True


STATE = HERE / "state.json"  # flags per inbox video: {"name.mp4": {"stage": "uploading", "failures": 2, "next_try": 1765...}}


def load_state() -> dict:
    try:
        return json.loads(STATE.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


def save_state(state: dict) -> None:
    STATE.write_text(json.dumps(state, ensure_ascii=False, indent=1), encoding="utf-8")


def watch() -> None:
    """Inbox in, Output out. A video stays in Inbox (flagged in state.json) until the server confirms the
    upload; only then it moves to Inbox/done. With "ready": true in its .post.json it is uploaded as it is,
    without styling (for videos that are already finished)."""
    import traceback

    INBOX.mkdir(exist_ok=True)
    done = INBOX / "done"
    failed = INBOX / "failed"
    for folder in (done, failed):
        folder.mkdir(exist_ok=True)
    old_uploading = INBOX / "uploading"  # earlier versions kept waiting uploads here
    for folder in (failed, old_uploading):
        if folder.exists():
            for f in folder.iterdir():  # each start retries videos that failed before
                if f.is_file():
                    shutil.move(str(f), INBOX / f.name)
    log(f"Watching {INBOX}  -> output {OUTPUT}  (Ctrl+C to stop)")
    sizes: dict[Path, int] = {}
    code_stamp = Path(__file__).stat().st_mtime
    state = load_state()

    def upload_or_wait(f: Path) -> None:
        if try_upload(f):
            state.pop(f.name, None)
            save_state(state)
            move_with_companions(f, done)
            return
        flag = state.setdefault(f.name, {"stage": "uploading", "failures": 0})
        flag["failures"] += 1
        wait = retry_wait(flag["failures"])
        flag["next_try"] = time.time() + wait
        save_state(state)
        log(f"  Next upload try for {f.name} in {wait // 60} min")

    while True:
        if Path(__file__).stat().st_mtime != code_stamp:  # updated code: start.bat restarts us
            log("Program updated, restarting")
            sys.exit(3)
        for f in sorted(INBOX.iterdir()):
            if not f.is_file() or f.suffix.lower() not in VIDEO_EXTENSIONS:
                continue
            flag = state.get(f.name)
            if flag and flag.get("stage") == "uploading":  # already styled, upload not yet confirmed
                if time.time() >= flag.get("next_try", 0):
                    log(f"Retrying upload {f.name}")
                    upload_or_wait(f)
                continue
            size = f.stat().st_size
            if sizes.get(f) != size:  # still being copied
                sizes[f] = size
                continue
            sizes.pop(f, None)
            srt = f.with_suffix(".srt")
            try:
                log(f"Start {f.name} (processing)")
                if post_settings(f).get("ready"):  # finished video: no styling, upload as it is
                    shutil.copy2(f, OUTPUT / f"{f.stem}_styled.mp4")
                    if srt.exists():
                        shutil.copy2(srt, OUTPUT / srt.name)
                    log(f"  {f.name} is marked ready, uploading without styling")
                else:
                    style_video(f, srt if srt.exists() else None)
                    log(f"Styled {f.name}, uploading")
            except Exception as error:
                log(f"  FAILED {f.name}: {error}\n{traceback.format_exc()}")
                move_with_companions(f, failed)
                continue
            state[f.name] = {"stage": "uploading", "failures": 0}
            save_state(state)
            upload_or_wait(f)  # only a confirmed upload counts as complete
        time.sleep(5)


def main() -> None:
    parser = argparse.ArgumentParser(description="Nagorik Seba video styler")
    parser.add_argument("video", nargs="?", type=Path)
    parser.add_argument("--srt", type=Path, help="use this subtitle file instead of Whisper")
    parser.add_argument("--watch", action="store_true", help="keep processing videos dropped in inbox/")
    args = parser.parse_args()
    if args.watch:
        watch()
    elif args.video:
        style_video(args.video, args.srt)
    else:
        parser.print_help()
        sys.exit(1)


if __name__ == "__main__":
    main()
