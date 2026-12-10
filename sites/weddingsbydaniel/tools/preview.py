"""Copy the built site into a folder for a private, no-login client preview.

    python3 -I tools/preview.py ../../public/preview12345678

The copy differs from site/ in three ways:
- every page carries <meta name="robots" content="noindex, nofollow">, so search engines never index the
  preview as a duplicate of the live site;
- folder links ("locations/aurora-il/") point at the file ("locations/aurora-il/index.html"), so pages open
  even where the web server's index list has only index.php;
- 404.html, robots.txt and sitemap.xml are left out (they only make sense at a domain's root).
Media files are copied byte for byte.
"""
import os
import re
import shutil
import sys

SITE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "site")
SKIP = {"404.html", "robots.txt", "sitemap.xml"}
NOINDEX = '<meta name="robots" content="noindex, nofollow">'


def link(m):
    attr, url = m.group(1), m.group(2)
    if re.match(r"(https?:|mailto:|tel:|#|data:|/)", url):
        return m.group(0)
    path, _, frag = url.partition("#")
    if path in ("", "./"):
        path = "index.html"
    elif path.endswith("/"):
        path += "index.html"
    else:
        return m.group(0)
    return '%s="%s%s"' % (attr, path, "#" + frag if frag else "")


def main(dest):
    dest = os.path.abspath(dest)
    if os.path.exists(dest):
        shutil.rmtree(dest)
    shutil.copytree(SITE, dest, ignore=lambda d, names: [n for n in names if os.path.samefile(d, SITE) and n in SKIP])
    pages = 0
    for d, _, files in os.walk(dest):
        for f in files:
            if not f.endswith(".html"):
                continue
            p = os.path.join(d, f)
            s = open(p, encoding="utf-8").read()
            s = re.sub(r'(href)="([^"]*)"', link, s)
            s = re.sub(r'<meta name="robots"[^>]*>\s*', "", s)
            s = s.replace("</title>", "</title>\n" + NOINDEX, 1)
            open(p, "w", encoding="utf-8").write(s)
            pages += 1
    print("preview: %d pages in %s" % (pages, dest))


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("usage: preview.py <destination folder>")
    main(sys.argv[1])
