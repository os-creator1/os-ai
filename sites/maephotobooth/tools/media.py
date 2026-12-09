#!/usr/bin/env python3
"""Optimise the downloaded maephotobooth.com media for the static site.

Usage: python3 -I tools/media.py <downloaded-media-dir> <url-list.txt> <site-dir> <content-dir>

<downloaded-media-dir> holds each original file named after its uploads path
with "/" replaced by "_" (2025_08_photo.jpg for /wp-content/uploads/2025/08/photo.jpg).

  photos  (jpg/png/webp) -> media/<name>.webp, longest side <= 1600 px
  GIFs                   -> media/<name>.mp4 (muted loop) + a .webp poster
  videos  (mp4)          -> media/<name>.mp4 re-encoded (H.264, <= 720 px wide) + a .webp poster

Writes <content-dir>/_media.json mapping each original URL to its local files.
"""
import json
import os
import re
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor

from PIL import Image

PREFIX = "https://maephotobooth.com/wp-content/uploads/"


def local_name(url):
    base = url[len(PREFIX):]
    base = re.sub(r"\.[a-zA-Z0-9]+$", "", base).replace("/", "-")
    return re.sub(r"[^a-zA-Z0-9_-]+", "-", base).lower()


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-v", "error", "-y", *args], check=True)


def photo(src, dst):
    im = Image.open(src)
    im = im.convert("RGBA" if im.mode in ("RGBA", "LA", "P") else "RGB")
    im.thumbnail((1600, 1600))
    im.save(dst, "WEBP", quality=78, method=6)
    return im.size


def video(src, dst, poster, loop):
    scale = "scale='min(720,iw)':-2"
    args = ["-i", src, "-vf", scale + ",format=yuv420p", "-c:v", "libx264", "-preset", "slow",
            "-crf", "30" if not loop else "32", "-movflags", "+faststart"]
    args += ["-an"] if loop else ["-c:a", "aac", "-b:a", "96k"]
    ffmpeg(*args, dst)
    ffmpeg("-ss", "0.3", "-i", dst, "-frames:v", "1", "-vf", "scale='min(720,iw)':-2", poster + ".png")
    with Image.open(poster + ".png") as im:
        size = im.size
        im.convert("RGB").save(poster, "WEBP", quality=72, method=6)
    os.remove(poster + ".png")
    return size


def handle(job):
    url, src_dir, out_dir = job
    fn = url[len(PREFIX):].replace("/", "_")
    src = os.path.join(src_dir, fn)
    name = local_name(url)
    ext = fn.rsplit(".", 1)[-1].lower()
    try:
        if ext in ("jpg", "jpeg", "png", "webp", "avif"):
            dst = os.path.join(out_dir, name + ".webp")
            if not os.path.exists(dst):
                w, h = photo(src, dst)
            else:
                w, h = Image.open(dst).size
            return url, {"kind": "image", "src": "media/" + name + ".webp", "w": w, "h": h}
        if ext in ("gif", "mp4"):
            dst = os.path.join(out_dir, name + ".mp4")
            poster = os.path.join(out_dir, name + "-poster.webp")
            if not (os.path.exists(dst) and os.path.exists(poster)):
                w, h = video(src, dst, poster, loop=(ext == "gif"))
            else:
                w, h = Image.open(poster).size
            return url, {"kind": "loop" if ext == "gif" else "video", "src": "media/" + name + ".mp4",
                         "poster": "media/" + name + "-poster.webp", "w": w, "h": h}
    except Exception as e:  # report and keep going
        print("FAILED", url, e, file=sys.stderr)
    return url, None


def main(src_dir, url_list, site_dir, content_dir):
    out_dir = os.path.join(site_dir, "media")
    os.makedirs(out_dir, exist_ok=True)
    urls = sorted({u.strip() for u in open(url_list) if u.strip().startswith(PREFIX)})
    with ThreadPoolExecutor(max_workers=os.cpu_count() or 4) as ex:
        results = dict(r for r in ex.map(handle, [(u, src_dir, out_dir) for u in urls]) if r[1])
    json.dump(results, open(os.path.join(content_dir, "_media.json"), "w"), indent=1, sort_keys=True)
    print("media:", len(results), "of", len(urls))


if __name__ == "__main__":
    main(*sys.argv[1:5])
