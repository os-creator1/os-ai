"""Freeze a generated dump: record the rendering commit, the stylesheet, font and media hashes in <dump>/MANIFEST.json.
usage: python3 freeze.py <dump>   (run once, right after the dump is generated; refuses a dirty tree)"""
import hashlib, json, os, subprocess, sys
repo = os.path.abspath(os.path.join(os.path.dirname(__file__), '../../../..')); dump = os.path.abspath(sys.argv[1])
sh = lambda *a: subprocess.check_output(a, cwd=repo).decode().strip()
if sh('git', 'status', '--porcelain', '--', 'app', 'public', 'resources', 'database', 'tests'):
    sys.exit('refusing to freeze: the working tree has uncommitted changes in rendering paths')
h = lambda p: hashlib.sha256(open(p, 'rb').read()).hexdigest()
tree = lambda d: hashlib.sha256(''.join(f'{n}:{h(os.path.join(r, n))}\n' for r, _, fs in sorted(os.walk(d)) for n in sorted(fs)).encode()).hexdigest()
css = {f: h(f'{repo}/public/css/{f}') for f in ('website-design.css', 'website-public.css', 'website-reference-fonts.css')}
fonts_dir = f'{repo}/public/fonts' if os.path.isdir(f'{repo}/public/fonts') else None
m = {'commit': sh('git', 'rev-parse', 'HEAD'), 'css_sha256': css, 'fonts_tree_sha256': tree(fonts_dir) if fonts_dir else None,
     'media_tree_sha256': tree(f'{dump}/images') if os.path.isdir(f'{dump}/images') else None,
     'pages': {f[:-5]: h(f'{dump}/{f}') for f in sorted(os.listdir(dump)) if f.endswith('.html') and '.local.' not in f}}
json.dump(m, open(f'{dump}/MANIFEST.json', 'w'), indent=1); print('frozen', m['commit'], len(m['pages']), 'pages')
