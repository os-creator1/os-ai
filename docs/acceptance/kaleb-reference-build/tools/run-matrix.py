"""Run the 18-page x 4-width matrix from ONE frozen dump.

usage: python3 run-matrix.py <dump> <outdir>
Refuses to run when the dump's MANIFEST.json does not match the repository (commit, stylesheets, fonts) or the dump's own files (pages, media):
results can never mix two dumps or two stylesheets. Writes <outdir>/cells.json (every cell: raw differing pixels, total, percent, sizes,
unmatched tail, overflow) and the captures.
"""
import hashlib, json, os, subprocess, sys
here = os.path.dirname(os.path.abspath(__file__)); repo = os.path.abspath(os.path.join(here, '../../../..'))
dump, out = os.path.abspath(sys.argv[1]), os.path.abspath(sys.argv[2])
m = json.load(open(f'{dump}/MANIFEST.json')); h = lambda p: hashlib.sha256(open(p, 'rb').read()).hexdigest()
sh = lambda *a: subprocess.check_output(a, cwd=repo).decode().strip()
problems = []
if sh('git', 'rev-parse', 'HEAD') != m['commit']: problems.append('HEAD differs from the commit the dump was frozen at')
if sh('git', 'status', '--porcelain', '--', 'app', 'public', 'resources', 'database', 'tests'): problems.append('uncommitted changes in rendering paths')
for f, digest in m['css_sha256'].items():
    if h(f'{repo}/public/css/{f}') != digest: problems.append(f'{f} changed since the dump was frozen')
tree = lambda d: hashlib.sha256(''.join(f'{n}:{h(os.path.join(r, n))}\n' for r, _, fs in sorted(os.walk(d)) for n in sorted(fs)).encode()).hexdigest()
if m.get('media_tree_sha256') and tree(f'{dump}/images') != m['media_tree_sha256']: problems.append('the dump images changed since it was frozen')
fonts = f'{repo}/public/fonts'
if m.get('fonts_tree_sha256') and os.path.isdir(fonts) and tree(fonts) != m['fonts_tree_sha256']: problems.append('the fonts changed since the dump was frozen')
for page, digest in m['pages'].items():
    if h(f'{dump}/{page}.html') != digest: problems.append(f'{page}.html changed')
if problems: sys.exit('REFUSED: ' + '; '.join(problems))
PAGES = [('home', 'home', '/'), ('petal', 'serving-petal-ms', '/petalphotoboothrental'), ('oceansprings', 'serving-ocean-springs-ms', '/oceanspringsphotoboothrental'),
         ('hattiesburg', 'serving-hattiesburg-ms', '/Hattiesburgphotoboothrental'), ('laurel', 'serving-laurel-ms', '/laurelphotoboothrental'),
         ('biloxi', 'serving-biloxi-ms', '/biloxiphotoboothrental'), ('gulfport', 'serving-gulfport-ms', '/gulfportphotoboothrental'),
         ('jackson', 'serving-jackson-ms', '/jacksonphotoboothrental'), ('wedding', 'wedding-photo-booth-photo-booth-rental', '/Weddingphotoboothrental'),
         ('corporate', 'corporate-photo-booth-photo-booth-rental', '/corporatephotoboothrental'), ('party', 'party-photo-booth-photo-booth-rental', '/partyphotoboothrental'),
         ('magicmirror', 'service-magiv-mirror-photo-booth', '/magicmirrorPhotoboothrental'), ('availability', 'photo-booth-contact', '/checkavailability'),
         ('gallery', 'gallery', '/gallery'), ('backdrops', 'backdrops', '/backdrops'), ('privacy', 'privacy-policy', '/privacypolicy'),
         ('terms', 'terms-and-conditions', '/termsandconditions'), ('tos', 'terms-of-service', '/termsofservice')]
os.makedirs(out, exist_ok=True); cells = []
for name, slug, path in PAGES:
    for kind, target in (('ref', path), ('gen', slug)):
        subprocess.check_call(['node', f'{here}/capture.js', kind, name, target, '1440,768,390,320', out] + ([dump] if kind == 'gen' else []), cwd=here)
    for w in (1440, 768, 390, 320):
        cells.append(json.loads(subprocess.check_output(['python3', f'{here}/compare.py', out, name, str(w)]).decode()))
        print(cells[-1], flush=True)
json.dump({'commit': m['commit'], 'manifest': m, 'cells': cells}, open(f'{out}/cells.json', 'w'), indent=1)
