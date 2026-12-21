#!/usr/bin/env python3
"""Encode the owner's videos into site/media (H.264 MP4, no audio, faststart) with a WebP poster, and add them to content/_media.json.

Usage: python3 -I tools/video.py <folder with the original .mp4 files>     (run from sites/luminaauraevents; needs ffmpeg)

MAP: original file -> (file name, poster second, aria-label/alt written by watching the video, where it was placed on the old site).
Originals are not kept in the repo; ask the owner for them if a video has to be re-cut.
"""
import json
import os
import subprocess
import sys
import tempfile

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
MAP = {
    "99d8dceb-20251007_201008-ac90.mp4": ("360-video-booth-platform-with-guest-spinning-on-club-dance-floor", 3,
        "Guest posing on a lit 360 video booth platform on a wooden dance floor in a club with checkered and zebra-striped walls"),
    "d3097c4e-20251007_200412-70ce.mp4": ("guest-in-mustard-jacket-posing-on-360-video-booth-in-blue-lit-hall", 2,
        "Guest in a mustard jacket posing for the camera on a 360 video booth platform in a large hall lit blue, with a ring light beside him"),
    "d562a918-20251203_074531-be2a.mp4": ("santa-and-mrs-claus-in-holiday-glasses-laughing-for-the-camera", 1,
        "Santa and Mrs. Claus in festive glasses laughing and waving at the camera in a decorated hotel lobby"),
}


def main(src):
    path = os.path.join(ROOT, "content", "_media.json")
    media = json.load(open(path)) if os.path.exists(path) else {}
    for orig, (name, at, alt) in MAP.items():
        out = os.path.join(ROOT, "site", "media", name + ".mp4")
        subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", os.path.join(src, orig), "-an", "-vf", "scale='min(480,iw)':-2",
                        "-c:v", "libx264", "-crf", "32", "-preset", "slow", "-pix_fmt", "yuv420p", "-movflags", "+faststart", out], check=True)
        with tempfile.TemporaryDirectory() as d:
            jpg = os.path.join(d, "f.jpg")
            subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", str(at), "-i", out, "-frames:v", "1", jpg], check=True)
            im = Image.open(jpg).convert("RGB")
            im.save(os.path.join(ROOT, "site", "media", name + ".webp"), "WEBP", quality=78, method=6)
        probe = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "stream=width,height", "-of", "csv=p=0", out], capture_output=True, text=True, check=True)
        w, h = [int(x) for x in probe.stdout.split()[0].split(",")]
        media[name] = {"kind": "video", "file": "media/%s.mp4" % name, "poster": "media/%s.webp" % name, "w": w, "h": h, "alt": alt, "original": orig}
        print(name, w, h, os.path.getsize(out) // 1024, "KB")
    json.dump(media, open(path, "w"), indent=1, ensure_ascii=False)


if __name__ == "__main__":
    main(sys.argv[1])
