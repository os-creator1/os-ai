#!/usr/bin/env python3
"""Turn the photos downloaded from dj-kue.com into site/media (WebP, max 1600 px) and content/_media.json.

Usage: python3 -I tools/media.py <folder with the downloaded originals>      (run from sites/djkue)

Each file is named after what it shows (the alt text in content/_alt.json), never after its camera
number. Keys in _media.json/_alt.json are the original file names on dj-kue.com's image host.
"""
import json
import os
import re
import sys
import unicodedata

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site", "media")
STOP = {"a", "an", "the", "of", "at", "on", "in", "with", "and", "to", "for", "by", "from"}


def slug(alt):
    alt = unicodedata.normalize("NFKD", alt).encode("ascii", "ignore").decode()
    words = [w for w in re.sub(r"[^a-z0-9 ]+", " ", alt.lower().replace("'", "")).split() if w not in STOP]
    out = []
    for w in words:
        if len("-".join(out + [w])) > 60:
            break
        out.append(w)
    return "-".join(out) or "photo"


def main(src):
    alts = json.load(open(os.path.join(CONTENT, "_alt.json"), encoding="utf-8"))
    os.makedirs(OUT, exist_ok=True)
    media = {}
    for key, alt in sorted(alts.items()):
        path = os.path.join(src, key)
        if not os.path.exists(path):
            print("missing original", key)
            continue
        im = Image.open(path)
        im = im.convert("RGBA" if im.mode in ("RGBA", "LA", "P") else "RGB")
        im.thumbnail((1600, 1600))
        name = "media/%s.webp" % slug(alt)
        im.save(os.path.join(ROOT, "site", name), "WEBP", quality=80, method=6)
        media[key] = {"src": name, "w": im.width, "h": im.height, "kind": "image"}
    with open(os.path.join(CONTENT, "_media.json"), "w", encoding="utf-8") as f:
        json.dump(media, f, indent=1, sort_keys=True)
        f.write("\n")
    print("%d images" % len(media))


if __name__ == "__main__":
    main(sys.argv[1])
