#!/usr/bin/env python3
"""Owner originals -> site/media (WebP photos max 1600 px, H.264 MP4 videos with a WebP poster)
+ content/_media.json + content/_alt.json.

    python3 -I tools/media.py <owner's originals> <design export's assets/> <downloaded old-site media>

content/_originals.json lists each original with its id and the alt text written by looking at it.
Files are named after the alt text (see name_media.py), never after camera numbers.
"""
import json
import os
import re
import subprocess
import sys

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
MAXPX = 1600


def slug(alt):
    words = re.sub(r"[^a-z0-9 ]", "", alt.lower()).split()
    stop = {"a", "an", "the", "with", "and", "of", "in", "on", "at", "to", "by", "for", "beside", "next"}
    keep = [w for w in words if w not in stop][:8]
    return "-".join(keep)


def video(path, it, out, media):
    name = slug(it["alt"])
    mp4 = os.path.join(out, name + ".mp4")
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-i", path, "-vf", "scale='min(720,iw)':-2", "-c:v", "libx264", "-crf", "29",
                    "-preset", "slow", "-pix_fmt", "yuv420p", "-movflags", "+faststart", "-c:a", "aac", "-b:a", "80k", mp4], check=True)
    png = os.path.join(out, name + "-poster.png")
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", str(it.get("poster_at", 1)), "-i", mp4, "-frames:v", "1", png], check=True)
    im = Image.open(png)
    im.save(os.path.join(out, name + "-poster.webp"), "WEBP", quality=78, method=6)
    os.remove(png)
    media[it["id"]] = {"src": "media/" + name + ".mp4", "poster": "media/" + name + "-poster.webp", "w": im.width, "h": im.height, "kind": "video"}


def main(originals, design_assets, old):
    spec = json.load(open(os.path.join(ROOT, "content", "_originals.json"), encoding="utf-8"))
    out = os.path.join(ROOT, "site", "media")
    os.makedirs(out, exist_ok=True)
    media, alts = {}, {}
    items = [(os.path.join(old if i.get("src") == "old" else originals, i["file"]), i) for i in spec["images"]]
    items.append((os.path.join(design_assets, spec["logo"]["file"]), spec["logo"]))
    for path, it in items:
        im = Image.open(path)
        if it.get("crop_bottom"):
            im = im.crop((0, 0, im.width, im.height - it["crop_bottom"]))
        if it.get("paint_corner"):
            # cover a garbled corner watermark with the dark of the photo's own corner
            x, y = it["paint_corner"]
            px = im.convert("RGB").getpixel((min(x + 40, im.width - 1), min(y + 40, im.height - 1)))
            from PIL import ImageDraw
            ImageDraw.Draw(im).rectangle([x, y, im.width, im.height], fill=px)
        im.thumbnail((MAXPX, MAXPX), Image.LANCZOS)
        name = slug(it["alt"]) + ".webp"
        im.save(os.path.join(out, name), "WEBP", quality=82, method=6)
        media[it["id"]] = {"src": "media/" + name, "w": im.width, "h": im.height, "kind": "image"}
        alts[it["id"]] = it["alt"]
    for it in spec["videos"]:
        video(os.path.join(old, it["file"]), it, out, media)
        alts[it["id"]] = it["alt"]
    json.dump(media, open(os.path.join(ROOT, "content", "_media.json"), "w"), indent=1)
    json.dump(alts, open(os.path.join(ROOT, "content", "_alt.json"), "w"), indent=1, ensure_ascii=False)
    print("media: %d items" % len(media))


if __name__ == "__main__":
    if len(sys.argv) != 4:
        sys.exit(__doc__)
    main(*sys.argv[1:4])
