#!/usr/bin/env python3
"""Optimise downloaded photos and videos for the static site.

Usage: python3 -I tools/media.py <manifest.json>      (run from sites/weddingsbydaniel)

<manifest.json> maps each original URL (weddingsandeventsbydaniel.com on Wix, or the
Your Elite DJ gallery, Daniel's parent company) to the downloaded file:
  {"https://static.wixstatic.com/media/0c9cdf_….jpg": "/path/to/download.jpg", …}

  photos (jpg/png/webp) -> site/media/<name>.webp, longest side <= 1600 px, quality 78
  videos (mp4)          -> site/media/<name>.mp4 (H.264, <= 720 px wide) + a .webp poster

Merges the results into content/_media.json (original URL -> local file, size).
Run tools/name_media.py afterwards to name every file after its alt text.
"""
import json
import os
import re
import subprocess
import sys

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "site", "media")
MEDIA_JSON = os.path.join(ROOT, "content", "_media.json")


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-v", "error", "-y", *args], check=True)


def photo(src, dst):
    im = Image.open(src)
    im = im.convert("RGBA" if im.mode in ("RGBA", "LA", "P") else "RGB")
    im.thumbnail((1600, 1600))
    im.save(dst, "WEBP", quality=78, method=6)
    return im.size


def video(src, dst, poster, at="0.3"):
    ffmpeg("-i", src, "-vf", "scale='min(720,iw)':-2,format=yuv420p", "-c:v", "libx264", "-preset", "slow",
           "-crf", "30", "-c:a", "aac", "-b:a", "96k", "-movflags", "+faststart", dst)
    ffmpeg("-ss", at, "-i", dst, "-frames:v", "1", poster + ".png")
    with Image.open(poster + ".png") as im:
        size = im.size
        im.convert("RGB").save(poster, "WEBP", quality=72, method=6)
    os.remove(poster + ".png")
    return size


def local_name(url):
    base = re.sub(r"\.[a-zA-Z0-9]+$", "", url.rstrip("/").rsplit("/", 1)[-1])
    return re.sub(r"[^a-zA-Z0-9]+", "-", base).strip("-").lower()


def main(manifest):
    os.makedirs(OUT, exist_ok=True)
    media = json.load(open(MEDIA_JSON, encoding="utf-8")) if os.path.exists(MEDIA_JSON) else {}
    jobs = json.load(open(manifest, encoding="utf-8"))
    for url, src in sorted(jobs.items()):
        if url in media:
            continue
        name = local_name(url)
        if src.lower().endswith(".mp4"):
            dst, poster = os.path.join(OUT, name + ".mp4"), os.path.join(OUT, name + "-poster.webp")
            w, h = video(src, dst, poster)
            media[url] = {"kind": "video", "src": "media/%s.mp4" % name, "poster": "media/%s-poster.webp" % name, "w": w, "h": h}
        else:
            w, h = photo(src, os.path.join(OUT, name + ".webp"))
            media[url] = {"kind": "image", "src": "media/%s.webp" % name, "w": w, "h": h}
    with open(MEDIA_JSON, "w", encoding="utf-8") as f:
        json.dump(media, f, indent=1, sort_keys=True)
        f.write("\n")
    print("media:", len(media))


if __name__ == "__main__":
    main(sys.argv[1])
