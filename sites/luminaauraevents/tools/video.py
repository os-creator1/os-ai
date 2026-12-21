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
    "99d8dceb-20251007_201008-ac90.mp4": ("360-video-booth-platform-with-guest-spinning-on-club-dance-floor", 4,
        "A 360 video booth platform with a lit ring light on a wooden dance floor in a club with checkered and zebra-striped walls, then guests dancing on it"),
    "d3097c4e-20251007_200412-70ce.mp4": ("guest-in-mustard-jacket-posing-on-360-video-booth-in-blue-lit-hall", 2,
        "Guest in a mustard jacket posing for the camera on a 360 video booth platform in a large hall lit blue, with a ring light beside him"),
    "d562a918-20251203_074531-be2a.mp4": ("santa-and-mrs-claus-in-holiday-glasses-laughing-for-the-camera", 1,
        "Santa and Mrs. Claus in festive glasses laughing and waving at the camera in a decorated hotel lobby"),
    "c0cf8baf-20260102_231616-1f6c.mp4": ("guests-posing-on-360-video-booth-with-blue-led-ring-at-night-event", 1,
        "Group of guests in party dresses posing on a 360 video booth platform ringed with blue LED lights while another guest in a red dress films, at a rustic venue"),
    "f917df25-20260317_230142-0b1d.mp4": ("guest-in-top-hat-and-feathers-on-360-video-booth-with-green-lights", 1,
        "Guest in a top hat and feathered black coat posing on a green-lit 360 video booth platform on a patio under string lights, with a red barn-style wall behind"),
    "0a30a008-20260317_230142-4949.mp4": ("guest-in-sparkling-jumpsuit-with-fried-egg-graphic-dancing-on-360-video-booth", 1,
        "Guest with voluminous curly hair in a sparkling dark jumpsuit with a fried-egg graphic dancing on a green-lit 360 video booth platform beside a ring light"),
    "744b862e-20260807_184527-00e0.mp4": ("guests-around-360-video-booth-with-blue-and-red-led-ring-and-marquee-lights", 0.5,
        "Guests mingling around a 360 video booth platform whose LED ring turns from blue to red, in front of marquee letter lights, gold fairy lights and a round dark backdrop"),
    "f640e641-20260822_200710-8934.mp4": ("guests-laughing-in-vino-in-the-village-custom-overlay-360-video", 1,
        "Guests laughing and posing in a vertical video framed by a custom navy and gold overlay reading Vino in the Village, celebrating 10 years, with sponsor logos, under white event tents"),
    "9f30928b-20251007_201008-776f.mp4": ("two-guests-in-pink-and-black-dresses-posing-on-360-video-booth-at-club-bar", 2,
        "Two guests in a pink dress and a black dress posing on a pink and green lit 360 video booth platform in front of a zebra-patterned bar"),
    "c26c7733-20251108_203746-05f7.mp4": ("guests-in-costumes-dancing-on-360-video-booth-at-halloween-bar-party", 1,
        "Guests in dark hooded costumes dancing on a 360 video booth platform with an orange LED ring at a busy bar party decorated for Halloween"),
    "5b9a5565-20251108_203746-b94e.mp4": ("two-guests-in-costume-coats-posing-on-360-video-booth-beside-pumpkins", 3,
        "Two guests in pink-and-white and yellow patterned costume coats posing together on a 360 video booth platform with an orange LED ring, beside pumpkins and a ring light"),
}


# Clips whose original has black side bars or a glitchy opening: (start second, crop filter) applied before scaling.
CUT = {"99d8dceb-20251007_201008-ac90.mp4": ("3.4", "crop=540:960:90:0,")}


def main(src):
    path = os.path.join(ROOT, "content", "_media.json")
    media = json.load(open(path)) if os.path.exists(path) else {}
    for orig, (name, at, alt) in MAP.items():
        if not os.path.exists(os.path.join(src, orig)):
            continue  # only re-encode the originals that are in the folder
        out = os.path.join(ROOT, "site", "media", name + ".mp4")
        ss, crop = CUT.get(orig, (None, ""))
        subprocess.run(["ffmpeg", "-v", "error", "-y"] + (["-ss", ss] if ss else []) + ["-i", os.path.join(src, orig), "-an", "-vf", crop + "scale='min(480,iw)':-2",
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
