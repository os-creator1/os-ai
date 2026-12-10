#!/usr/bin/env python3
"""Optimise the original Big Bang Fotos photos and videos for the static site.

Usage: python3 -I tools/media.py <downloaded-dir>      (run from sites/bigbangfotos)

<downloaded-dir> holds the originals named <wix id>.<ext> (the id is the key in content/_alt.json,
for example 3dd59f_1c4ed4c144eb4d84871ae9209040ef08.jpg).

  photos -> site/media/<description>.webp, longest side <= 1600 px
  videos -> site/media/<description>-video.mp4 (H.264, <= 720 px wide) + a .webp poster

File names are made from the alt text written in content/_alt.json (looking at each picture),
never from camera numbers. Writes content/_media.json (id -> local file, size, kind).
"""
import json
import os
import re
import subprocess
import sys

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
STOP = {"a", "an", "the", "of", "at", "on", "in", "with", "and", "to", "for", "by", "from"}


def slug(alt):
    words = [w for w in re.sub(r"[^a-z0-9 ]+", " ", alt.lower().replace("'", "")).split() if w not in STOP]
    out = []
    for w in words:
        if len("-".join(out + [w])) > 60:
            break
        out.append(w)
    return "-".join(out) or "photo"


def ff(*a):
    subprocess.run(["ffmpeg", "-v", "error", "-y", *a], check=True)


def main(src_dir):
    alts = json.load(open(os.path.join(ROOT, "content", "_alt.json"), encoding="utf-8"))
    out = os.path.join(ROOT, "site", "media")
    os.makedirs(out, exist_ok=True)
    files = {os.path.splitext(f)[0]: f for f in os.listdir(src_dir)}
    media, taken = {}, set()
    for key, alt in alts.items():
        f = files.get(key)
        if not f:
            print("missing original", key, file=sys.stderr)
            continue
        ext = os.path.splitext(f)[1].lower()
        base, n = slug(alt), 1
        name = base
        while name in taken:
            n += 1
            name = "%s-%d" % (base, n)
        taken.add(name)
        src = os.path.join(src_dir, f)
        if ext == ".mp4":
            dst, poster = os.path.join(out, name + "-video.mp4"), os.path.join(out, name + "-video-poster.webp")
            ff("-i", src, "-vf", "scale='min(720,iw)':-2,format=yuv420p", "-c:v", "libx264", "-preset", "slow", "-crf", "30",
               "-c:a", "aac", "-b:a", "96k", "-movflags", "+faststart", dst)
            ff("-ss", "0.5", "-i", dst, "-frames:v", "1", "-vf", "scale='min(720,iw)':-2", poster + ".png")
            with Image.open(poster + ".png") as im:
                size = im.size
                im.convert("RGB").save(poster, "WEBP", quality=72, method=6)
            os.remove(poster + ".png")
            media[key] = {"kind": "video", "src": "media/%s-video.mp4" % name, "poster": "media/%s-video-poster.webp" % name,
                          "w": size[0], "h": size[1]}
        else:
            dst = os.path.join(out, name + ".webp")
            im = Image.open(src)
            im = im.convert("RGBA" if im.mode in ("RGBA", "LA", "P") else "RGB")
            im.thumbnail((1600, 1600))
            im.save(dst, "WEBP", quality=78, method=6)
            media[key] = {"kind": "image", "src": "media/%s.webp" % name, "w": im.size[0], "h": im.size[1]}
    with open(os.path.join(ROOT, "content", "_media.json"), "w", encoding="utf-8") as fh:
        json.dump(media, fh, indent=1, sort_keys=True)
        fh.write("\n")
    print("media:", len(media), "of", len(alts))


if __name__ == "__main__":
    main(sys.argv[1])
