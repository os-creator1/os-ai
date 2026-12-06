#!/usr/bin/env python3
"""Download the Modern Moments photos named in captured-pages.json (theocdn.com only; the theo.site badge is skipped) into a NEW folder
and write photos/SHA256SUMS next to them (`<sha256>  <filename>`), the pack `website:seed-kaleb --inputs=ModernMoments --assets=` reads.

    python3 fetch_photos.py /home/forge/modern-moments-photos

Standard library only. Refuses a folder that already has files. Written, not run (the author's network could not reach the CDN).
"""
import hashlib, json, os, sys, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))


def main(out):
    if os.path.isdir(out) and os.listdir(out):
        sys.exit('refusing to write into a folder that is not empty: ' + out)
    os.makedirs(out, exist_ok=True)
    photos = json.load(open(os.path.join(HERE, 'captured-pages.json'), encoding='utf-8'))['photos']
    sums = []
    for url, name in photos.items():
        if '://theocdn.com/' not in url:
            continue  # the "Powered by theo.site" badge lives on another host and is deliberately not used
        req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0 (modern-moments-photo-pack)'})
        with urllib.request.urlopen(req, timeout=60) as r:
            data = r.read()
        if not data:
            sys.exit('empty download: ' + url)
        open(os.path.join(out, name), 'wb').write(data)
        sums.append(f'{hashlib.sha256(data).hexdigest()}  {name}')
    open(os.path.join(out, 'SHA256SUMS'), 'w').write('\n'.join(sums) + '\n')
    print(f'{len(sums)} photos and SHA256SUMS written to {out}')


if __name__ == '__main__':
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    main(sys.argv[1])
