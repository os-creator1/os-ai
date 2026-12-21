#!/usr/bin/env python3
"""Convert the owner's original photos into site/media (WebP, max 1600 px) and write content/_media.json.

Usage: python3 -I tools/media.py <folder with the originals>     (run from sites/luminaauraevents)

MAP below: original file -> descriptive file name and alt text (written by looking at each image).
Originals are not kept in the repo; ask the owner for them if a photo has to be re-cut.
"""
import json
import os
import sys

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
MAP = {
    "5.webp": ("ivy-backdrop-wide-boxwood-wall-on-wooden-feet", "Wide artificial boxwood ivy backdrop wall standing on wooden feet in front of gray siding"),
    "6.webp": ("ivy-backdrop-panel-with-lets-get-spooky-neon-ghost-sign", "Tall ivy backdrop panel with a yellow and white Let's Get Spooky neon ghost sign hanging near the top"),
    "7.webp": ("tall-ivy-backdrop-panel-on-wooden-feet", "Tall artificial boxwood ivy backdrop panel standing on two wooden feet in front of gray siding"),
    "8.webp": ("black-and-white-inflatable-photo-booth-enclosure-on-lawn", "Round black and white inflatable photo booth enclosure with an open doorway on a lawn"),
    "9.webp": ("inflatable-photo-booth-enclosure-glowing-pink-at-night", "Inflatable booth enclosure glowing pink inside at night beneath string lights on a patio"),
    "10.webp": ("inflatable-booth-enclosure-size-diagram-10ft-by-9ft", "Black inflatable booth enclosure with size marks: 10 feet wide, 9 feet tall and a 3.3 foot doorway"),
    "11.png": ("guest-in-red-dress-with-dreambig-prop-sign-gold-sequin-backdrop", "Smiling guest in a red dress holding an acrylic plaque and a pink #DreamBig prop sign in front of a gold sequin backdrop"),
    "12.webp": ("couple-in-heart-and-guitar-sunglasses-sparkle-backdrop-black-and-white", "Black and white photo of a couple posing in heart-shaped and guitar-shaped sunglasses in front of a sparkling sequin backdrop"),
    "bal30.jpg": ("30th-birthday-black-red-and-gold-balloon-columns-with-gold-crowns", "Two people holding hands in front of a fireplace between black, red and gold balloon columns topped with gold crown balloons and a gold number 30 balloon"),
    "plat1.jpg": ("360-video-booth-platform-with-ring-light-between-purple-and-lime-balloon-columns", "Black round 360 video booth platform with a lit ring light on a stand, on a black round rug between purple and lime green balloon columns in a mirrored studio"),
    "plat2.jpg": ("360-video-booth-platform-and-ring-light-in-mirrored-studio-with-vendor-tables", "Wide view of a 360 video booth platform and ring light on a black round rug in front of purple and lime balloon columns, a mirrored wall and vendor tables"),
    "13.png": ("360-video-booth-platform-with-custom-red-vinyl-and-led-edge", "Black round 360 video booth platform with custom red Charlie's Denver vinyl and an orange LED strip around the edge"),
}


def main(src):
    path = os.path.join(ROOT, "content", "_media.json")
    media = json.load(open(path)) if os.path.exists(path) else {}
    for orig, (name, alt) in MAP.items():
        im = Image.open(os.path.join(src, orig)).convert("RGB")
        im.thumbnail((1600, 1600))
        out = os.path.join(ROOT, "site", "media", name + ".webp")
        im.save(out, "WEBP", quality=80, method=6)
        media[name] = {"file": "media/%s.webp" % name, "w": im.width, "h": im.height, "alt": alt, "original": orig}
        print(name, im.size, os.path.getsize(out) // 1024, "KB")
    json.dump(media, open(path, "w"), indent=1, ensure_ascii=False)


if __name__ == "__main__":
    main(sys.argv[1])
