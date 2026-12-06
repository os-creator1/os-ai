#!/usr/bin/env python3
"""Capture modernmomentsstudios.com for the Modern Moments seed: every page's HTML and plain text, and every photo on theocdn.com,
into a NEW folder, with a SHA256SUMS file in the same format as the Kaleb pack (`<sha256>  <filename>`).

    python3 capture_site.py /path/to/new-empty-folder

Needs network access to modernmomentsstudios.com and theocdn.com. The one theosite.nyc3.cdn.digitaloceanspaces.com image (the
"Powered by theo.site" badge) is skipped on purpose. Standard library only. Written, not run.
"""
import hashlib, html, os, re, sys, urllib.parse, urllib.request

BASE = 'https://modernmomentsstudios.com'
PAGES = ['', 'brand-activations', 'experiences', 'experiences/branded-photo', 'experiences/ai-brand-activations',
         'experiences/robotic-portraits', 'experiences/glam-portraits', 'experiences/360-video', 'experiences/self-service',
         'weddings', 'portfolio', 'about', 'investment', 'faq', 'contact', 'privacy', 'terms']
KEEP_HOST = 'theocdn.com'
IMG = re.compile(r'https?://[^\s"\'<>()\\]+?\.(?:webp|jpe?g|png|gif|avif)(?:\?[^\s"\'<>()\\]*)?', re.I)


def get(url, binary=False):
    req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0 (modern-moments-capture)'})
    with urllib.request.urlopen(req, timeout=60) as r:
        data = r.read()
    return data if binary else data.decode('utf-8', 'replace')


def text_of(page_html):
    page_html = re.sub(r'(?is)<(script|style|noscript)\b.*?</\1>', ' ', page_html)
    page_html = re.sub(r'(?i)</(p|div|h[1-6]|li|section|tr|br)\s*>|<br\s*/?>', '\n', page_html)
    out = html.unescape(re.sub(r'<[^>]+>', ' ', page_html))
    return '\n'.join(line for line in (re.sub(r'[ \t]+', ' ', l).strip() for l in out.splitlines()) if line)


def main(out):
    if os.path.exists(out) and os.listdir(out):
        sys.exit('refusing to write into a folder that is not empty: ' + out)
    os.makedirs(out + '/pages', exist_ok=True)
    os.makedirs(out + '/photos', exist_ok=True)
    manifest, images = [], {}
    for slug in PAGES:
        url = BASE + '/' + slug
        page = get(url)
        name = (slug or 'home').replace('/', '__')
        open(f'{out}/pages/{name}.html', 'w', encoding='utf-8').write(page)
        open(f'{out}/pages/{name}.txt', 'w', encoding='utf-8').write(text_of(page))
        found = []
        for u in IMG.findall(page.replace('\\/', '/')):
            host = urllib.parse.urlparse(u).hostname or ''
            if host.endswith(KEEP_HOST):
                images.setdefault(u, len(images) + 1)
                found.append(u)
        manifest.append((slug or '(home)', sorted(set(found), key=found.index)))
    sums, files = [], {}
    for u in images:
        fname = os.path.basename(urllib.parse.urlparse(u).path)
        if fname in files and files[fname] != u:
            fname = hashlib.sha1(u.encode()).hexdigest()[:8] + '-' + fname
        files[fname] = u
        data = get(u, binary=True)
        open(f'{out}/photos/{fname}', 'wb').write(data)
        sums.append(f'{hashlib.sha256(data).hexdigest()}  {fname}')
    # The seed command reads SHA256SUMS next to the photos it is given (--assets=<folder>/photos).
    open(f'{out}/photos/SHA256SUMS', 'w').write('\n'.join(sums) + '\n')
    with open(f'{out}/manifest.txt', 'w', encoding='utf-8') as m:
        for slug, urls in manifest:
            m.write(f'{slug}\n')
            for u in urls:
                m.write('    ' + os.path.basename(urllib.parse.urlparse(u).path) + '\n')
    print(f'{len(PAGES)} pages, {len(files)} photos from {KEEP_HOST}; SHA256SUMS written to {out}/photos')


if __name__ == '__main__':
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    main(sys.argv[1])
