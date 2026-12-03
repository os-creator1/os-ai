"""Build matrix.md, matrix.json and the evidence images from run-matrix.py output.
usage: python3 report.py <matrix-outdir> <dump>   (run from the repository; the previous matrix.json supplies the earlier columns)"""
import json, os, sys
import numpy as np
from PIL import Image
Image.MAX_IMAGE_PIXELS = None
here = os.path.dirname(os.path.abspath(__file__)); root = os.path.dirname(here)
out, dump = os.path.abspath(sys.argv[1]), os.path.abspath(sys.argv[2])
new = json.load(open(f'{out}/cells.json')); old = json.load(open(f'{root}/matrix.json'))
prev = {(c['page'], c['width']): c for c in old['cells']}
man = json.load(open(f'{dump}/MANIFEST.json'))
os.makedirs(f'{root}/evidence', exist_ok=True)
rows = {}
for c in new['cells']:
    k = (c['page'], c['width']); p = prev.get(k, {})
    c['evidence'] = f"evidence/{c['page']}-{c['width']}.jpg"
    c['baseline_956f245_percent'] = p.get('baseline_956f245_percent'); c['previous_571aa18_percent'] = p.get('previous_571aa18_percent')
    c['previous_0f531d8_percent'] = p.get('previous_0f531d8_percent'); c['previous_ec5c697_percent'] = p.get('previous_ec5c697_percent'); c['previous_fa0cedb_percent'] = p.get('percent')
    r = np.array(Image.open(f"{out}/ref-{c['page']}-{c['width']}.png").convert('RGB')); g = np.array(Image.open(f"{out}/gen-{c['page']}-{c['width']}.png").convert('RGB'))
    H, W = max(r.shape[0], g.shape[0]), max(r.shape[1], g.shape[1])
    R = np.zeros((H, W, 3), np.uint8); G = R.copy(); R[:r.shape[0], :r.shape[1]] = r; G[:g.shape[0], :g.shape[1]] = g
    D = np.zeros_like(R); D[(R != G).any(axis=2)] = (255, 0, 0)
    strip = np.concatenate([R, G, D], axis=1); im = Image.fromarray(strip); s = 1000 / im.width
    im.resize((1000, max(1, int(im.height * s))), Image.BILINEAR).save(f"{root}/{c['evidence']}", quality=30, optimize=True)
    rows.setdefault(c['page'], {})[c['width']] = c
new['commit'] = man['commit']; new['manifest'] = man
json.dump(new, open(f'{root}/matrix.json', 'w'), indent=1)
W = [1440, 768, 390, 320]; order = list(dict.fromkeys(c['page'] for c in new['cells']))
L = [f"# Kaleb reference build: 18 pages x 4 widths (strict, one frozen dump)\n", f"Rendering commit `{man['commit']}`. Manifest: stylesheets `{json.dumps(man['css_sha256'])}`; media tree `{man['media_tree_sha256']}`; fonts tree `{man['fonts_tree_sha256']}`.\n",
     "Each cell: differing pixels / total pixels on the union canvas (any colour channel, no tolerance, no masking; the unmatched tail or margin of the shorter or narrower page counts as differing), the share, then `<- previous strict matrix (fa0cedb) / ec5c697 / 0f531d8 / 571aa18`. Evidence image = reference | generated | differing pixels in red. **No cell is zero.**\n",
     "| page | " + " | ".join(map(str, W)) + " |", "|---|" + "---|" * 4]
for p in order:
    cells = []
    for w in W:
        c = rows[p][w]; f = lambda v: '-' if v is None else v
        cells.append(f"[{c['percent']}%]({c['evidence']}) {c['differing']:,}/{c['total']:,} (<- {f(c['previous_fa0cedb_percent'])} / {f(c['previous_ec5c697_percent'])} / {f(c['previous_0f531d8_percent'])} / {f(c['previous_571aa18_percent'])}); h {c['ref_size'][1]}/{c['gen_size'][1]}")
    L.append(f"| {p} | " + " | ".join(cells) + " |")
open(f'{root}/matrix.md', 'w').write("\n".join(L) + "\n")
