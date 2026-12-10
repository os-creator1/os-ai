#!/usr/bin/env python3
"""Give media files descriptive names from their alt text.

Usage: python3 -I tools/name_media.py        (run from sites/maephotobooth)

Reads content/_alt.json (original URL -> alt text) and content/_media.json,
renames each file in site/media to a slug of its alt text (for example
media/bride-tossing-her-bouquet-line-single-guests.webp) with git mv, and
updates content/_media.json. Safe to run again: files already named are kept.
"""
import json
import os
import re
import subprocess
import unicodedata

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
SITE = os.path.join(ROOT, "site")
STOP = {"a", "an", "the", "of", "at", "on", "in", "with", "and", "to", "for", "by", "from", "video"}


def slug(alt):
    alt = unicodedata.normalize("NFKD", alt).encode("ascii", "ignore").decode()  # quinceañera -> quinceanera
    words = [w for w in re.sub(r"[^a-z0-9 ]+", " ", alt.lower().replace("'", "")).split() if w not in STOP]
    out = []
    for w in words:
        if len("-".join(out + [w])) > 60:
            break
        out.append(w)
    return "-".join(out) or "photo"


def move(old, new):
    if old == new:
        return
    subprocess.run(["git", "mv", "-k", os.path.join(SITE, old), os.path.join(SITE, new)], check=True, cwd=ROOT)
    if os.path.exists(os.path.join(SITE, old)):  # not tracked yet
        os.rename(os.path.join(SITE, old), os.path.join(SITE, new))


def main():
    alts = json.load(open(os.path.join(CONTENT, "_alt.json"), encoding="utf-8"))
    media = json.load(open(os.path.join(CONTENT, "_media.json"), encoding="utf-8"))
    taken = {m["src"] for m in media.values()}
    for url, alt in alts.items():
        m = media.get(url)
        if not m:
            continue
        base = slug(alt)
        if m.get("kind") != "image":
            base += "-video"
        ext = os.path.splitext(m["src"])[1]
        cur = os.path.splitext(os.path.basename(m["src"]))[0]
        if re.fullmatch(re.escape(base) + r"(-\d+)?", cur):
            continue
        name, n = base, 1
        while "media/%s%s" % (name, ext) in taken:
            n += 1
            name = "%s-%d" % (base, n)
        new = "media/%s%s" % (name, ext)
        move(m["src"], new)
        taken.discard(m["src"])
        taken.add(new)
        m["src"] = new
        if m.get("poster"):
            poster = "media/%s-poster.webp" % name
            move(m["poster"], poster)
            m["poster"] = poster
    with open(os.path.join(CONTENT, "_media.json"), "w", encoding="utf-8") as f:
        json.dump(media, f, indent=1, sort_keys=True)
        f.write("\n")


if __name__ == "__main__":
    main()
