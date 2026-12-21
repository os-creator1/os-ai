#!/usr/bin/env python3
"""Re-run the local SEO audit (SEO-AUDIT.md) against the built site.

Usage: python3 -I tools/seo_check.py [site-dir]    (run from sites/weddingsbydaniel)

Prints one line per issue, tagged FIX (can be fixed in the site) or OWNER
(needs information only the business has), and exits 1 if any FIX issue is
left. The rules are the ones in SEO-AUDIT.md: Whitespark's Local Search
Ranking Factors 2026 and its service-area / location landing page guides.
"""
import difflib
import glob
import json
import os
import re
import sys
from urllib.parse import urldefrag

from bs4 import BeautifulSoup

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SITE = sys.argv[1] if len(sys.argv) > 1 else os.path.join(ROOT, "site")
# Leads must reach the business's MotionGrove account: the registry entry and the endpoint every quote form posts to.
LEADS = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENTRY = LEADS.get("sites", {}).get(os.path.basename(ROOT))
LEAD_ENDPOINT = LEADS.get("endpoint", "") + os.path.basename(ROOT)
NAME = "Weddings and Events by Daniel"
SHORT = "Weddings by Daniel"
# No Google Business Profile exists under this name yet (the Maps listings with Daniel's phone are named
# "Your Elite Dj and Events"), so profile links, hours and street address are reported once as OWNER items.
GBP = None
BIZ_TEL = "+19099292017"
CITIES = ["Victorville", "Hesperia", "Apple Valley", "San Bernardino", "Riverside", "San Diego"]
GENERIC_ANCHORS = re.compile(r"(?i)^(explore more|learn more|read more|see more|view more|more info|click here|"
                             r"view details|get local pricing|explore|details|more|here)$")
GENERIC_H1 = {"about", "about us", "gallery", "contact", "contact us", "services", "testimonials", "events", "locations"}
SERVICE = re.compile(r"^/(wedding-planning-coordination|ceremony|wedding-dj-mc|photo-booth-360-booth|uplighting-monogram-gobo|"
                     r"cold-sparks-dancing-on-a-cloud)$|^/events/[^/]+$")
KEYWORD = re.compile(r"(?i)wedding|\bdj\b|planner|officiant|booth|lighting|sparks|quincea|event|party|prom")

issues = []


def issue(kind, page, msg):
    issues.append((kind, page, msg))


def visible(el):
    return re.sub(r"\s+", " ", el.get_text(" ", strip=True)) if el else ""


pages = {}
for f in sorted(glob.glob(os.path.join(SITE, "**", "index.html"), recursive=True)):
    rel = os.path.relpath(os.path.dirname(f), SITE)
    path = "/" if rel == "." else "/" + rel
    pages[path] = (f, BeautifulSoup(open(f, encoding="utf-8").read(), "lxml"))

if not os.path.exists(os.path.join(SITE, "404.html")):
    issue("FIX", "/404.html", "no 404 page")

titles, descs, h1s = {}, {}, {}
city_text = {}
for path, (f, s) in pages.items():
    main = s.find("main")
    text = visible(main)
    title = s.title.get_text() if s.title else ""
    desc = (s.find("meta", attrs={"name": "description"}) or {}).get("content", "")
    titles.setdefault(title, []).append(path)
    descs.setdefault(desc, []).append(path)
    # --- title and description
    if not 30 <= len(title) <= 70:
        issue("FIX", path, "title is %d characters: %r" % (len(title), title))
    if not 120 <= len(desc) <= 160:
        issue("FIX", path, "description is %d characters" % len(desc))
    if re.match(r"(?i)(hero copy|contact us|interactive photo)", desc) or desc.startswith(("'", '"')):
        issue("FIX", path, "description is a page fragment: %r" % desc[:60])
    # --- headings
    h1 = [visible(h) for h in s.find_all("h1")]
    if len(h1) != 1:
        issue("FIX", path, "%d H1 elements" % len(h1))
    elif h1[0].lower() in GENERIC_H1 or len(h1[0]) < 12:
        issue("FIX", path, "H1 has no keyword: %r" % h1[0])
    else:
        h1s.setdefault(h1[0].lower(), []).append(path)
    if (SERVICE.match(path) or path.startswith("/locations/")) and h1 and not KEYWORD.search(h1[0]):
        issue("FIX", path, "service/city H1 lacks the service keyword: %r" % h1[0])
    if path.startswith("/locations/") and h1:
        city = next(c for c in CITIES if c.lower().replace(" ", "-") in path)
        if city not in h1[0]:
            issue("FIX", path, "city H1 lacks the city name")
        city_text[city] = text
    if re.search(r"(?i)interactive photo experiences!", s.get_text()):
        issue("FIX", path, "'Interactive Photo Experiences!!!' filler text")
    if re.search(r"(?i)hero copy:", text):
        issue("FIX", path, "'Hero copy:' drafting label in the page")
    # --- business name: one spelling, as on the Google profile (quotes from customers excluded)
    for bq in s.find_all("blockquote"):
        bq.decompose()
    for wm in s.select(".wordmark"):  # the logo's own lettering, "Weddings & Events by Daniel"
        wm.decompose()
    for m in re.finditer(r"(?i)\bweddings\s+(?:(?:and|&)\s+events\s+)?by\s+daniel\b", s.get_text(" ")):
        if m.group(0) not in (NAME, SHORT):
            issue("FIX", path, "business name variant %r" % m.group(0))
            break
    # --- images
    for img in main.find_all("img"):
        alt = img.get("alt", "").strip()
        src = img.get("src", "")
        if not alt or re.search(r"(?i)\b(img|image|dsc|group|mask)[-_ ]?\d|11zon|scaled|^weddings by daniel\b.*—", alt):
            issue("FIX", path, "generic or missing alt text on %s: %r" % (src, alt))
        if re.search(r"/(\d{4}-\d{2}-)?(\d{8}_\d+|img_\d+|image-\d|group-\d|mask-group|[0-9a-f]{20,})", src.lower()):
            issue("FIX", path, "camera-number file name %s" % src)
        if not (img.get("width") and img.get("height")):
            issue("FIX", path, "image without width/height %s" % src)
    for v in main.find_all("video"):
        if not v.get("aria-label") or v.get("aria-label") in ("Event video", ""):
            issue("FIX", path, "video without a description")
    for g in main.select(".gallery"):
        shown = [x for x in g.find_all("figure", recursive=False) if not x.has_attr("hidden")]
        if len(shown) > 24:
            issue("FIX", path, "gallery shows %d photos on arrival (max 24)" % len(shown))
    # --- links
    for a in main.find_all("a"):
        href = a.get("href", "")
        if not re.match(r"(https?:|tel:|mailto:|#)", href) and GENERIC_ANCHORS.match(visible(a).strip("→ ").strip()):
            issue("FIX", path, "generic anchor text %r -> %s" % (visible(a), href))
    for el in s.find_all(["a", "link", "img", "source", "script", "video", "iframe"]):
        for attr in ("href", "src", "poster"):
            u = el.get(attr)
            if not u or re.match(r"(https?:|tel:|mailto:|#|data:)", u):
                continue
            u = urldefrag(u)[0]
            target = os.path.normpath(os.path.join(os.path.dirname(f), u))
            if u.endswith("/") or os.path.isdir(target):
                target = os.path.join(target, "index.html")
            if not os.path.exists(target):
                issue("FIX", path, "broken link %s" % u)
    # --- structured data
    ld = [json.loads(x.string) for x in s.find_all("script", type="application/ld+json")]
    types = [x.get("@type") for x in ld]
    lb = next((x for x in ld if x.get("@type") == "LocalBusiness"), None)
    if not lb:
        issue("FIX", path, "no LocalBusiness markup")
    else:
        if lb.get("name") != NAME:
            issue("FIX", path, "LocalBusiness name %r differs from the Google profile" % lb.get("name"))
        for k in ("image", "logo", "address", "telephone", "areaServed"):
            if k not in lb:
                issue("FIX", path, "LocalBusiness lacks %s" % k)
        if lb.get("telephone", "").replace("-", "").replace("+1", "+1") != "+1" + BIZ_TEL[2:] and \
                re.sub(r"\D", "", lb.get("telephone", "")) != re.sub(r"\D", "", BIZ_TEL):
            issue("FIX", path, "LocalBusiness telephone differs from the business phone")
        if "aggregateRating" in lb:
            issue("FIX", path, "self-serving aggregateRating on LocalBusiness")
    if path != "/" and "BreadcrumbList" not in types:
        issue("FIX", path, "no BreadcrumbList markup")
    if SERVICE.match(path) and "Service" not in types:
        issue("FIX", path, "no Service markup")
    # --- local signals
    html = str(s)
    if BIZ_TEL not in html or not re.search(r"\(909\) 929-2017", visible(s.find("footer"))):
        issue("FIX", path, "business phone missing from the footer")
    if (SERVICE.match(path) or path.startswith("/locations/")) and not main.select(".reviews"):
        issue("FIX", path, "no reviews on a service/city page")
    if path.startswith("/locations/"):
        if not main.find("iframe"):
            issue("FIX", path, "no map on a city page")
        others = {a.get("href") for a in main.find_all("a") if re.search(r"locations/[a-z-]+-ca/", a.get("href", ""))}
        if len(others) < 2:
            issue("FIX", path, "no links to nearby city pages")
        if not main.find("img"):
            issue("FIX", path, "city page has no photos")
        if "Venues &amp; vendors we recommend" not in str(main) and "Venues & vendors we recommend" not in text:
            issue("FIX", path, "no local venue and vendor recommendations")
    for form in s.select("form[data-quote]"):
        if form.get("data-lead-endpoint") != LEAD_ENDPOINT:
            issue("FIX", path, "quote form does not post leads to MotionGrove (%s)" % LEAD_ENDPOINT)
        names = {el.get("name") for el in form.select("[name]")}
        if not {"name", "phone", "email", "website"} <= names:
            issue("FIX", path, "quote form lacks the standard lead fields (name, phone, email, website honeypot)")
        # every answer must have a CRM destination: only the registry's standard names (see sites/NEW-SITE-PROMPT.md 7a)
        unknown = names - set(LEADS.get("standard_fields", [])) - {"website"}
        if unknown:
            issue("FIX", path, "quote form posts non-standard field names %s: they reach no CRM field (use standard_fields in sites/site-leads.json)" % ", ".join(sorted(unknown)))
    if path == "/contact":
        if not main.find("iframe"):
            issue("FIX", path, "no map on the contact page")
        if not all(x in text for x in (NAME, "(909) 929-2017", "danny@your-elitedj.com", "Victorville")):
            issue("FIX", path, "contact page lacks the full name, phone, email and base city")
    words = len(text.split())
    if words < 300 and path not in ("/contact", "/gallery"):
        issue("FIX", path, "thin page: %d words" % words)

# --- home page = the Google profile's landing page
f, s = pages["/"]
if "Victorville" not in (s.title.get_text() if s.title else ""):
    issue("FIX", "/", "home title lacks the city")
if "Victorville" not in visible(s.find("h1")) or "wedding" not in visible(s.find("h1")).lower():
    issue("FIX", "/", "home H1 lacks keyword + city")

# --- what only Daniel can supply (one line each, not per page)
issue("OWNER", "Google", "no Google Business Profile named %r: the Maps listings with 909-929-2017 are 'Your Elite Dj and Events'. "
      "Create or rename a profile, then add its link, write-review link, sameAs, hasMap and map embed" % NAME)
issue("OWNER", "NAP", "no street address or opening hours published: the site shows 'Based in Victorville, CA' and no geo or "
      "openingHoursSpecification until Daniel confirms them")
issue("OWNER", "reviews", "only the 3 testimonials on weddingsandeventsbydaniel.com are quoted; WeddingWire reviews can be added word for word once supplied")

for t, ps in titles.items():
    if len(ps) > 1:
        issue("FIX", ",".join(ps), "duplicate title %r" % t)
for d, ps in descs.items():
    if len(ps) > 1:
        issue("FIX", ",".join(ps), "duplicate description")
for h, ps in h1s.items():
    if len(ps) > 1:
        issue("FIX", ",".join(ps), "duplicate H1 %r" % h)

# --- city pages: how much is the same text with the city swapped (Whitespark's #1 mistake)
def norm(t):
    for c in CITIES:
        t = t.replace(c, "CITY")
    return t.split()

sims = []
for a in city_text:
    for b in city_text:
        if a < b:
            r = difflib.SequenceMatcher(None, norm(city_text[a]), norm(city_text[b]), autojunk=False).ratio()
            sims.append((r, a, b))
sims.sort(reverse=True)
if sims:
    med = sorted(r for r, _, _ in sims)[len(sims) // 2]
    if med > 0.4:
        issue("OWNER", "/locations/*", "city pages are a median %d%% the same text (max %d%%, %s vs %s): "
              "each page has its own copy, venues, vendors, map and nearby areas, but the service cards are shared "
              "and only 3 testimonials exist, so city pages repeat them. City-tagged reviews and photos from Daniel "
              "would lower this" % (med * 100, sims[0][0] * 100, sims[0][1], sims[0][2]))

if not LEAD_ENTRY:
    issue("FIX", "sites/site-leads.json", "no registry entry for %s: leads cannot reach MotionGrove" % os.path.basename(ROOT))
else:
    if re.sub(r"\D", "", LEAD_ENTRY.get("phone") or "") != re.sub(r"\D", "", BIZ_TEL) and not LEAD_ENTRY.get("business_uid"):
        issue("FIX", "sites/site-leads.json", "registry phone %r differs from the site's phone" % LEAD_ENTRY.get("phone"))
    if "https://motiongrovebooth.com" not in (LEAD_ENTRY.get("origins") or []):
        issue("FIX", "sites/site-leads.json", "registry origins lack https://motiongrovebooth.com (the preview)")
    if not LEAD_ENTRY.get("business_uid"):
        issue("FIX", "sites/site-leads.json", "business_uid is not pinned: leads are found only by phone. Run `php artisan site-leads:check --site=%s` on production and set business_uid to the uid it confirms; the site is not complete until that check reports OK" % os.path.basename(ROOT))
fix = [i for i in issues if i[0] == "FIX"]
for kind, page, msg in sorted(issues):
    print("%-5s %-60s %s" % (kind, page[:60], msg))
print("\n%d pages · %d FIX · %d OWNER" % (len(pages), len(fix), len(issues) - len(fix)))
sys.exit(1 if fix else 0)
