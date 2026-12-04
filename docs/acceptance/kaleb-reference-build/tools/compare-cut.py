"""SUPPLEMENTARY strict comparison: the same union-canvas, every-channel comparison as compare.py, after cutting a band of rows out of the REFERENCE capture.

It exists for the one reference block that cannot be a template feature: the reference's Hattiesburg page contains a pasted chat message in a
"custom code" block (text: "Perfect. Since: * same business ... Here is the **Hattiesburg final schema**."), which shifts everything below it by 72px
(390px wide) / 90px (320px wide). Without cutting it, every pixel below the block is compared against shifted content, so layout fixes cannot show
up in the strict figure. This is NOT the agreed acceptance metric; it is reported beside it, never instead of it.
usage: python3 compare-cut.py <capdir> <name> <width> <cut_start_row> <cut_rows>
"""
import json, sys
import numpy as np
from PIL import Image
Image.MAX_IMAGE_PIXELS = None
cap, name, w, y0, n = sys.argv[1], sys.argv[2], sys.argv[3], int(sys.argv[4]), int(sys.argv[5])
r = np.array(Image.open(f'{cap}/ref-{name}-{w}.png').convert('RGB')); g = np.array(Image.open(f'{cap}/gen-{name}-{w}.png').convert('RGB'))
r = np.concatenate([r[:y0], r[y0 + n:]], axis=0)
W, H = max(r.shape[1], g.shape[1]), max(r.shape[0], g.shape[0])
def pad(a):
    out = np.zeros((H, W, 4), dtype=np.uint8); out[:a.shape[0], :a.shape[1], :3] = a; out[:a.shape[0], :a.shape[1], 3] = 255; return out
diff = (pad(r) != pad(g)).any(axis=2)
print(json.dumps({'page': name, 'width': int(w), 'cut': [y0, n], 'ref_size': [r.shape[1], r.shape[0]], 'gen_size': [g.shape[1], g.shape[0]],
                  'differing': int(diff.sum()), 'total': int(W * H), 'percent': round(float(diff.mean()) * 100, 3)}))
