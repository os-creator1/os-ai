#!/usr/bin/env python3
"""Add later owner photos: original -> site/media WebP (max 1600 px) + content/_media.json + content/_alt.json.

    python3 -I tools/add_media.py <folder with the originals>

content/_originals.json "added" lists each file with its id and the alt text written by looking at it.
Files are named after the alt text, like tools/media.py does. Safe to run again.
"""
import json
import os
import sys

from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from media import ROOT, MAXPX, slug  # noqa: E402


def main(folder):
    spec = json.load(open(os.path.join(ROOT, "content", "_originals.json"), encoding="utf-8"))
    mp, ap = os.path.join(ROOT, "content", "_media.json"), os.path.join(ROOT, "content", "_alt.json")
    media, alts = json.load(open(mp)), json.load(open(ap, encoding="utf-8"))
    for it in spec["added"]:
        im = Image.open(os.path.join(folder, it["file"])).convert("RGB")
        im.thumbnail((MAXPX, MAXPX), Image.LANCZOS)
        name = slug(it["alt"]) + ".webp"
        im.save(os.path.join(ROOT, "site", "media", name), "WEBP", quality=82, method=6)
        media[it["id"]] = {"src": "media/" + name, "w": im.width, "h": im.height, "kind": "image"}
        alts[it["id"]] = it["alt"]
    json.dump(media, open(mp, "w"), indent=1)
    json.dump(alts, open(ap, "w"), indent=1, ensure_ascii=False)
    print("added %d photos" % len(spec["added"]))


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    main(sys.argv[1])
