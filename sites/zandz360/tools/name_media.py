#!/usr/bin/env python3
"""Rename media files after their alt text (content/_alt.json) and keep content/_media.json in step.

    python3 -I tools/name_media.py

Run after changing an alt text. File names never come from camera numbers.
"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from media import ROOT, slug  # noqa: E402


def main():
    mp = os.path.join(ROOT, "content", "_media.json")
    media = json.load(open(mp))
    alts = json.load(open(os.path.join(ROOT, "content", "_alt.json"), encoding="utf-8"))
    changed = 0
    for k, m in media.items():
        base = "media/" + slug(alts[k])
        for field, ext in (("src", ".mp4" if m["kind"] == "video" else ".webp"), ("poster", "-poster.webp")):
            if field in m and m[field] != base + ext:
                os.rename(os.path.join(ROOT, "site", m[field]), os.path.join(ROOT, "site", base + ext))
                m[field] = base + ext
                changed += 1
    json.dump(media, open(mp, "w"), indent=1)
    print("renamed %d files" % changed)


if __name__ == "__main__":
    main()
