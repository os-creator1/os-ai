"""Strict comparison of one reference capture and one generated capture.

Both screenshots are placed on the union canvas (the larger width and the larger height). A pixel is differing when ANY colour channel differs
at all (no tolerance, no masking). Every pixel of the unmatched tail (or margin) of the shorter/narrower page counts as differing.
usage: python3 compare.py <capdir> <name> <width> -> one JSON line
"""
import json, sys
import numpy as np
from PIL import Image
Image.MAX_IMAGE_PIXELS = None
cap, name, w = sys.argv[1], sys.argv[2], sys.argv[3]
r = np.array(Image.open(f'{cap}/ref-{name}-{w}.png').convert('RGB')); g = np.array(Image.open(f'{cap}/gen-{name}-{w}.png').convert('RGB'))
W, H = max(r.shape[1], g.shape[1]), max(r.shape[0], g.shape[0])
def pad(a):
    out = np.zeros((H, W, 4), dtype=np.uint8); out[:a.shape[0], :a.shape[1], :3] = a; out[:a.shape[0], :a.shape[1], 3] = 255; return out
R, G = pad(r), pad(g)
diff = (R != G).any(axis=2)          # includes the alpha channel, so every unmatched pixel differs
mr = json.load(open(f'{cap}/ref-{name}.meta.json'))[w]; mg = json.load(open(f'{cap}/gen-{name}.meta.json'))[w]
print(json.dumps({'page': name, 'width': int(w), 'ref_size': [r.shape[1], r.shape[0]], 'gen_size': [g.shape[1], g.shape[0]],
                  'differing': int(diff.sum()), 'total': int(W * H), 'percent': round(float(diff.mean()) * 100, 3),
                  'unmatched_tail_px': int(abs(r.shape[0] - g.shape[0]) * max(r.shape[1], g.shape[1])),
                  'ref_overflow_px': max(0, mr['scrollWidth'] - int(w)), 'gen_overflow_px': max(0, mg['scrollWidth'] - int(w))}))
