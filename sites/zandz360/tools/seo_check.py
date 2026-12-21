#!/usr/bin/env python3
"""Local-SEO audit of the built site (rules: Darren Shaw / Whitespark local SEO, plus this task's contract).

Usage: python3 -I tools/seo_check.py            (run from sites/zandz360, after tools/build.py)

Prints every issue tagged FIX (fixable in the site) or OWNER (needs the business) and exits 1 on any FIX.
"""
import json
import os
import re
import sys
from html.parser import HTMLParser

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SITE = os.path.join(ROOT, "site")
CONTENT = os.path.join(ROOT, "content")
ORIGIN = "https://zandz360.com"

# Leads must reach the business's MotionGrove account: the registry entry and the endpoint every quote form posts to.
LEADS = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_KEY = os.path.basename(ROOT)
LEAD_ENTRY = LEADS.get("sites", {}).get(LEAD_KEY)
LEAD_ENDPOINT = LEADS.get("endpoint", "") + LEAD_KEY

NAME = "Z and Z 360 Photobooth Rentals"     # exact name on the Google Business Profile
SHORT = "ZandZ360"
LEGAL = "Z and Z 360 LLC"
PHONE = "346-327-6119"
EMAIL = "zandz360photobooths@gmail.com"
GBP = "maps.google.com/?cid=6214961738388307474"
CITIES = ["Houston", "Katy", "Sugar Land", "The Woodlands", "Pearland"]
KEYWORD = re.compile(r"photo\s?booth|360|selfie|guest\s?book|backdrop", re.I)
GENERIC_H1 = re.compile(r"^(home|gallery|contact( us)?|about( us)?|services|events|locations|reviews|testimonials)$", re.I)
GENERIC_ANCHOR = re.compile(r"^(learn more|read more|explore( more)?|see more|view more|more info|click here|view details|details|more|here)$", re.I)
NAME_VARIANT = re.compile(r"(?<![/@.\w-])(?:Z\s*(?:and|&)\s*Z\s*360\s+Photo\s?booth\s+Rentals?|Z\s*(?:and|&)\s*Z\s*360\s+LLC|Z\s*(?:and|&)\s*Z\s?360|ZandZ\s+360)(?!\.com|\w)", re.I)
ALLOWED_NAMES = {NAME, SHORT, LEGAL}
TYPOS = re.compile(r"(?i)\b(avalibilty|gallary|qoute|recieve|seperate|definately|occured|wich|teh|photobooths? rental)\b|lorem ipsum|todo|hero copy|placeholder|\[booking|\bxxx\b")
CAMERA_NAME = re.compile(r"(?i)(^|[-_ ])(img|dsc|pxl|mvimg|dscn|photo)[-_ ]?\d{3,}|\d{6,}")
SKIP_WORDS = {"contact-us", "gallery", "404"}

issues = []


def fix(page, msg):
    issues.append(("FIX", page, msg))


def owner(page, msg):
    issues.append(("OWNER", page, msg))


class Page(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.title, self.meta, self.canonical = "", {}, ""
        self.h1, self.imgs, self.links, self.videos, self.iframes = [], [], [], [], []
        self.ld, self.scripts, self.styles, self.preloads = [], [], [], []
        self.details = 0
        self._stack, self._buf = [], None
        self.main_text, self.blockquote_depth = [], 0
        self.in_main = False
        self.in_ld = False
        self.ld_buf = ""
        self.hidden = 0
        self.h1_classes = []
        self.display_p = False
        self.review_cards = 0
        self.forms, self._form = [], None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        self._stack.append((tag, "hidden" in a))
        if "hidden" in a:
            self.hidden += 1
        if tag == "main":
            self.in_main = True
        if tag == "title":
            self._buf = "title"
        elif tag == "h1":
            self._buf = "h1"
            self.h1.append("")
            self.h1_classes.append(a.get("class", ""))
        elif tag == "a":
            self.links.append({"href": a.get("href", ""), "text": "", "rel": a.get("rel", ""), "label": a.get("aria-label", "")})
            self._buf = self._buf or "a"
        elif tag == "meta" and a.get("name"):
            self.meta[a["name"]] = a.get("content", "")
        elif tag == "link" and a.get("rel") == "canonical":
            self.canonical = a.get("href", "")
        elif tag == "link" and a.get("rel") == "stylesheet":
            self.styles.append(a.get("href", ""))
        elif tag == "link" and a.get("rel") == "preload":
            self.preloads.append(a.get("href", ""))
        elif tag == "script" and a.get("type") == "application/ld+json":
            self.in_ld, self.ld_buf = True, ""
        elif tag == "script" and a.get("src"):
            self.scripts.append(a["src"])
        elif tag == "img":
            self.imgs.append(dict(a, hidden=self.hidden > 0))
        elif tag == "video":
            self.videos.append(a)
        elif tag == "source" and self.videos:
            self.videos[-1]["src"] = a.get("src", "")
        elif tag == "iframe":
            self.iframes.append(a)
        elif tag == "form":
            self._form = {"attrs": a, "names": set()}
            self.forms.append(self._form)
        elif tag in ("input", "select", "textarea") and a.get("name") and self._form is not None:
            self._form["names"].add(a["name"])
        elif tag == "details":
            self.details += 1
        elif tag == "blockquote":
            self.blockquote_depth += 1
            self.review_cards += 1
        elif tag == "p" and "display" in a.get("class", "").split():
            self.display_p = True

    def handle_endtag(self, tag):
        if tag == "form":
            self._form = None
        while self._stack:
            t, h = self._stack.pop()
            if h:
                self.hidden -= 1
            if t == tag:
                break
        if tag in ("title", "h1"):
            self._buf = None
        if tag == "a" and self._buf == "a":
            self._buf = None
        if tag == "main":
            self.in_main = False
        if tag == "blockquote":
            self.blockquote_depth -= 1
        if tag == "script" and self.in_ld:
            self.in_ld = False
            self.ld.append(self.ld_buf)

    def handle_data(self, d):
        if self.in_ld:
            self.ld_buf += d
            return
        if self._buf == "title":
            self.title += d
        elif self._buf == "h1":
            self.h1[-1] += d
        if self.links and self._buf == "a" and self.links[-1]["text"] is not None:
            self.links[-1]["text"] += d
        if self.in_main:
            self.main_text.append((d, self.blockquote_depth > 0))


def pages():
    out = {}
    for d, _, files in os.walk(SITE):
        for f in files:
            if f.endswith(".html"):
                p = os.path.join(d, f)
                rel = os.path.relpath(p, SITE)
                slug = "home" if rel == "index.html" else ("404" if rel == "404.html" else os.path.dirname(rel).replace(os.sep, "_"))
                pg = Page()
                pg.feed(open(p, encoding="utf-8").read())
                pg.raw = open(p, encoding="utf-8").read()
                pg.slug = slug
                out[slug] = pg
    return out


def resolve(slug, href):
    """Local file a link points at, or None for external links."""
    if re.match(r"(https?:|mailto:|tel:|sms:|data:|javascript:)", href):
        return None
    base = os.path.join(SITE, "" if slug == "home" else slug.replace("_", os.sep))
    path = href.split("#")[0].split("?")[0]
    if href.startswith("#") or not path:
        return os.path.join(SITE, "404.html") if slug == "404" else os.path.join(base, "index.html")
    if path.startswith("/"):
        full = os.path.join(SITE, path.lstrip("/"))
    else:
        full = os.path.normpath(os.path.join(base if slug != "404" else SITE, path))
    if os.path.isdir(full):
        full = os.path.join(full, "index.html")
    return full


def words(pg):
    return re.findall(r"[A-Za-z0-9’'$.-]+", " ".join(t for t, _ in pg.main_text))


def shingles(pg, n=4):
    text = " ".join(t for t, _ in pg.main_text)
    for c in CITIES:
        text = re.sub(c, "CITY", text)
    text = re.sub(r"CITY, TX", "CITY", text)
    w = re.findall(r"[a-z0-9']+", text.lower())
    return {" ".join(w[i:i + n]) for i in range(len(w) - n + 1)}


def main():
    pgs = pages()
    inner = {s: p for s, p in pgs.items() if s != "404"}
    if not inner:
        fix("-", "no pages found: run tools/build.py first")
    seo = json.load(open(os.path.join(CONTENT, "_seo.json"), encoding="utf-8"))
    reviews = json.load(open(os.path.join(CONTENT, "_reviews.json"), encoding="utf-8"))
    local = json.load(open(os.path.join(CONTENT, "_local.json"), encoding="utf-8"))
    media = json.load(open(os.path.join(CONTENT, "_media.json")))
    titles, descs, h1s = {}, {}, {}

    for slug, pg in pgs.items():
        title, desc = pg.title.strip(), pg.meta.get("description", "").strip()
        # titles, descriptions, canonical
        if not 30 <= len(title) <= 70:
            fix(slug, "title is %d characters (want 30-70): %s" % (len(title), title))
        if not 120 <= len(desc) <= 160:
            fix(slug, "meta description is %d characters (want 120-160)" % len(desc))
        if slug != "404":
            if title in titles:
                fix(slug, "title duplicates %s" % titles[title])
            titles[title] = slug
            if desc in descs:
                fix(slug, "description duplicates %s" % descs[desc])
            descs[desc] = slug
            want = ORIGIN + "/" + ("" if slug == "home" else slug.replace("_", "/") + "/")
            if pg.canonical != want:
                fix(slug, "canonical is %r, want %r" % (pg.canonical, want))
            if slug in seo and (seo[slug]["title"] != title or seo[slug]["description"] != desc):
                fix(slug, "title or description differs from content/_seo.json")
            if not (KEYWORD.search(title) and re.search(r"Houston|TX|Texas", title)):
                fix(slug, "title should carry the service keyword and the city")
            if not re.search(re.escape(SHORT) + "|" + re.escape(NAME), title):
                fix(slug, "title should carry the business name")
        # H1
        if len(pg.h1) != 1:
            fix(slug, "%d H1s (want exactly 1)" % len(pg.h1))
        else:
            h = re.sub(r"\s+", " ", pg.h1[0]).strip()
            if h in h1s:
                fix(slug, "H1 duplicates %s" % h1s[h])
            h1s[h] = slug
            if GENERIC_H1.match(h):
                fix(slug, "generic H1: %s" % h)
            if slug != "404" and not KEYWORD.search(h):
                fix(slug, "H1 lacks the service keyword: %s" % h)
            if slug.startswith("locations_") and slug != "locations":
                city = next(c for c in CITIES if slug == "locations_%s-tx" % c.lower().replace(" ", "-"))
                if city not in h:
                    fix(slug, "city page H1 does not name %s" % city)
        # name variants and typos in visible text
        for text, in_quote in pg.main_text:
            if in_quote:
                continue
            for m in NAME_VARIANT.finditer(text):
                if m.group(0) not in ALLOWED_NAMES:
                    fix(slug, "name variant %r (use %r or %r)" % (m.group(0), NAME, SHORT))
            m = TYPOS.search(text)
            if m:
                fix(slug, "typo or drafting label: %r" % m.group(0))
            if re.search(r"\b(\w+) \1\b", text, re.I) and not re.search(r"\b(that that|had had)\b", text, re.I):
                fix(slug, "repeated word in %r" % text[:60])
        # words
        if slug not in SKIP_WORDS and len(words(pg)) < 300:
            fix(slug, "thin page: %d words (want 300+)" % len(words(pg)))
        # images
        for im in pg.imgs:
            if not im.get("alt", "").strip():
                fix(slug, "image without alt text: %s" % im.get("src"))
            if not (im.get("width") and im.get("height")):
                fix(slug, "image without width/height: %s" % im.get("src"))
            if CAMERA_NAME.search(os.path.basename(im.get("src", ""))):
                fix(slug, "camera-number file name: %s" % im.get("src"))
            if re.search(r"(?i)\.(jpe?g|png|gif)$", im.get("src", "")):
                fix(slug, "image is not WebP: %s" % im.get("src"))
        for i, v in enumerate(pg.videos):
            want = "poster" if i < 4 else "data-poster"
            if want not in v:
                fix(slug, "video %d should have %s" % (i + 1, want))
            if not v.get("aria-label"):
                fix(slug, "video without a text label")
        for fr in pg.iframes:
            if fr.get("loading") != "lazy":
                fix(slug, "iframe is not lazy-loaded")
        # leads: every quote form posts into the business's MotionGrove account
        quote_forms = [f for f in pg.forms if "data-quote" in f["attrs"]]
        if slug != "404" and not quote_forms:
            fix(slug, "no quote form on the page")
        for f in quote_forms:
            if f["attrs"].get("data-lead-endpoint") != LEAD_ENDPOINT:
                fix(slug, "quote form does not post leads to MotionGrove (%s)" % LEAD_ENDPOINT)
            missing = {"name", "phone", "email", "event_date", "venue", "guests", "service", "message", "website"} - f["names"]
            if missing:
                fix(slug, "quote form lacks standard lead fields: %s" % ", ".join(sorted(missing)))
            # every answer must have a CRM destination: only the registry's standard names (sites/NEW-SITE-PROMPT.md 7a)
            unknown = f["names"] - set(LEADS.get("standard_fields", [])) - {"website"}
            if unknown:
                fix(slug, "quote form posts non-standard field names %s: they reach no CRM field" % ", ".join(sorted(unknown)))
        # links
        seen_anchor = {}
        for l in pg.links:
            text = re.sub(r"\s+", " ", l["text"] or "").strip()
            href = l["href"]
            if GENERIC_ANCHOR.match(text):
                fix(slug, "generic anchor text %r -> %s" % (text, href))
            if not text and href and not l["label"]:
                fix(slug, "empty anchor text -> %s" % href)
            target = resolve(slug, href) if href else None
            if href and target is not None and not os.path.exists(target):
                fix(slug, "broken link %s" % href)
            if href.startswith("http") and "rel" not in l["rel"] and "noopener" not in l["rel"] and "google" in href:
                pass
        # NAP and profile links in the footer
        if PHONE not in pg.raw or EMAIL not in pg.raw:
            fix(slug, "phone or email missing")
        for label, frag in (("Find us on Google", "maps.google.com/?cid="), ("Google reviews", "maps/place/?q=place_id"), ("Write a Google review", "search.google.com/local/writereview")):
            ok = any(re.sub(r"\s+", " ", l["text"]).strip() == label and frag in l["href"] for l in pg.links)
            if not ok:
                fix(slug, "missing link %r straight to Google" % label)
        if "Customer service Mon" not in pg.raw:
            fix(slug, "hours missing from the footer")
        # JSON-LD
        lds = []
        for raw in pg.ld:
            try:
                lds.append(json.loads(raw))
            except ValueError:
                fix(slug, "JSON-LD does not parse")
        types = [x.get("@type") for x in lds]
        if "aggregateRating" in pg.raw:
            fix(slug, "aggregateRating must not be used")
        lb = next((x for x in lds if x.get("@type") == "LocalBusiness"), None)
        if not lb:
            fix(slug, "no LocalBusiness JSON-LD")
        else:
            for k in ("name", "address", "telephone", "geo", "openingHoursSpecification", "image", "logo", "hasMap", "sameAs"):
                if not lb.get(k):
                    fix(slug, "LocalBusiness lacks %s" % k)
            if lb.get("name") != NAME:
                fix(slug, "LocalBusiness name is not the profile name")
            if not any("google" in s for s in lb.get("sameAs", [])):
                fix(slug, "sameAs lacks the Google profile")
        is_service = slug in ("360-photo-booth-rental", "selfie-booth-rental", "audio-guest-book-rental", "add-ons") or slug.startswith("events_")
        if is_service and "Service" not in types:
            fix(slug, "no Service JSON-LD")
        if slug not in ("home", "404") and "BreadcrumbList" not in types:
            fix(slug, "no BreadcrumbList JSON-LD")
        if pg.details and "FAQPage" not in types:
            fix(slug, "FAQ without FAQPage JSON-LD")
        if "FAQPage" in types and not pg.details:
            fix(slug, "FAQPage JSON-LD without a visible FAQ")
        # reviews on service, event and city pages
        needs_reviews = is_service or slug.startswith("locations_")
        if needs_reviews and slug != "locations" and reviews and not 2 <= pg.review_cards <= 3:
            fix(slug, "%d review cards (want 2-3)" % pg.review_cards)

    # home page
    home = pgs.get("home")
    if home:
        if "eyebrow" not in " ".join(home.h1_classes):
            fix("home", "H1 should be styled as the small eyebrow line")
        if not home.display_p:
            fix("home", "the display slogan should be a <p>")
        local_refs = [x for x in home.styles + home.scripts + [i["src"] for i in home.imgs if i.get("src") and not i["src"].startswith("http")]
                      + [v.get("poster") for v in home.videos if v.get("poster")] + home.preloads if x]
        local_refs = sorted(set(local_refs))
        weight = sum(os.path.getsize(os.path.normpath(os.path.join(SITE, r))) for r in local_refs if os.path.exists(os.path.normpath(os.path.join(SITE, r))))
        weight += len(home.raw.encode())
        if len(local_refs) > 20:
            fix("home", "home page makes %d requests (want about 20 or fewer)" % len(local_refs))
        if weight > 1_000_000:
            fix("home", "home page weighs %d KB (want under 1 MB)" % (weight // 1024))
        a, b, c = home.raw.find("What hosts and guests say"), home.raw.find("Houston and surrounding areas</h2>"), home.raw.find("Questions we hear")
        if not (0 < a < b < c) and reviews:
            fix("home", "module order: reviews, locations, FAQ")

    # gallery: 24 shown, rest behind a button
    g = pgs.get("gallery")
    if g:
        shown = sum(1 for i in g.imgs if not i["hidden"] and "media/" in i.get("src", "") and "logo" not in i["src"]) + len(g.videos) - sum(1 for _ in [])
        total = len(media) - 1
        if total > 24 and "data-show-more" not in g.raw:
            fix("gallery", "more than 24 items but no Show more button")
        if total <= 24 and "data-more" in g.raw:
            fix("gallery", "Show more button with nothing to show")

    # city pages
    sims = {}
    for c in CITIES:
        slug = "locations_%s-tx" % c.lower().replace(" ", "-")
        pg = pgs.get(slug)
        if not pg:
            fix(slug, "city page missing")
            continue
        text = " ".join(t for t, _ in pg.main_text)
        if "Venues & vendors we recommend in %s" % c not in text:
            fix(slug, "missing 'Venues & vendors we recommend in %s'" % c)
        nv, nn = len(local.get(c, {}).get("venues", [])), len(local.get(c, {}).get("vendors", []))
        if not 3 <= nv <= 6:
            fix(slug, "%d venues recommended (want 3-6)" % nv)
        if not 2 <= nn <= 4:
            fix(slug, "%d vendors recommended (want 2-4)" % nn)
        if "we are not affiliated with them" not in text:
            fix(slug, "missing the not-affiliated line")
        if "worked at" in text.lower() or "we have photographed at" in text.lower():
            fix(slug, "claims to have worked at a venue the owner did not list")
        want = "Z+and+Z+360+Photobooth+Rentals" if c == "Houston" else "q=" + c.replace(" ", "+") + ",+TX"
        if not any("output=embed" in f.get("src", "") and want in f.get("src", "") for f in pg.iframes):
            fix(slug, "missing the %s map embed" % ("profile" if c == "Houston" else "city"))
        if "%s and nearby areas" % c not in text:
            fix(slug, "missing '%s and nearby areas'" % c)
        near = [l for l in pg.links if re.match(r"Photo booth rental in [\w ]+, TX$", re.sub(r"\s+", " ", l["text"]).strip()) and "locations/" in l["href"]
                and "/%s-tx/" % c.lower().replace(" ", "-") not in l["href"]]
        # nearby links inside the 'nearby areas' band
        band = pg.raw.split("and nearby areas")[-1].split("</section>")[0]
        nl = re.findall(r'href="[^"]*locations/[a-z-]+-tx/"', band)
        if not 3 <= len(nl) <= 4:
            fix(slug, "%d nearby-city links (want 3-4)" % len(nl))
        if "<h3" not in pg.raw or pg.raw.count('class="svc"') < 3:
            fix(slug, "booth cards with photos missing")
        sims[slug] = shingles(pg)
    keys = list(sims)
    for i, a in enumerate(keys):
        for b in keys[i + 1:]:
            j = len(sims[a] & sims[b]) / max(1, len(sims[a] | sims[b]))
            if j > 0.45:
                fix(a, "city page text %.0f%% similar to %s (4-word shingles, city names replaced)" % (j * 100, b))

    # near-duplicate paragraphs between non-city pages
    seen = {}
    for slug, pg in inner.items():
        for t, q in pg.main_text:
            t = t.strip()
            if len(t) > 160 and not q and not slug.startswith("locations_"):
                if t in seen and seen[t] != slug:
                    fix(slug, "paragraph duplicated on %s: %s..." % (seen[t], t[:50]))
                seen[t] = slug

    # files
    for f in ("sitemap.xml", "robots.txt", "404.html"):
        if not os.path.exists(os.path.join(SITE, f)):
            fix("-", "missing %s" % f)
    sm = open(os.path.join(SITE, "sitemap.xml")).read() if os.path.exists(os.path.join(SITE, "sitemap.xml")) else ""
    for slug in inner:
        if ORIGIN + "/" + ("" if slug == "home" else slug.replace("_", "/") + "/") not in sm:
            fix(slug, "not in sitemap.xml")
    for d, _, files in os.walk(os.path.join(SITE, "media")):
        for f in files:
            if CAMERA_NAME.search(f):
                fix("media", "camera-number file name: %s" % f)
    for k, m in media.items():
        if m["kind"] == "image" and max(m["w"], m["h"]) > 1600:
            fix("media", "%s wider than 1600 px" % k)

    # ---- leads registry (sites/site-leads.json)
    if not LEAD_ENTRY:
        fix("sites/site-leads.json", "no registry entry for %s: leads cannot reach MotionGrove" % LEAD_KEY)
    else:
        if re.sub(r"\D", "", LEAD_ENTRY.get("phone") or "") != "1" + re.sub(r"\D", "", PHONE) and not LEAD_ENTRY.get("business_uid"):
            fix("sites/site-leads.json", "registry phone %r differs from the site's phone %s" % (LEAD_ENTRY.get("phone"), PHONE))
        origins = LEAD_ENTRY.get("origins") or []
        for o in ("https://motiongrovebooth.com", ORIGIN):
            if o not in origins:
                fix("sites/site-leads.json", "registry origins lack %s" % o)
        if not LEAD_ENTRY.get("business_uid"):
            fix("sites/site-leads.json", "business_uid is not pinned: leads are found only by phone. Run `php artisan site-leads:check --site=%s` on production and set business_uid to the uid it confirms; the site is not complete until that check reports OK" % LEAD_KEY)

    # ---- things only the business can answer
    owner("site", "Street address: none is published (the profile is a service-area listing and the old site shows only 'Houston, TX 77045', while the Maps pin is in north Houston). Confirm what the profile shows and whether to publish an address.")
    owner("site", "Hours: the old site lists customer service Mon-Fri 8:00 AM-7:00 PM. Confirm they match the Google profile hours, and add holiday hours if any.")
    owner("site", "Rating and review count: not collectable without a Google login, so the site shows no 'rated X from N' line and no aggregateRating. Send both numbers to add them to the text.")
    if len(reviews) < 6:
        owner("testimonials", "Only %d real reviews could be collected (from the old website; 3 are labelled Google reviews). Send more, word for word with names, to _reviews.json." % len(reviews))
    owner("pricing", "Prices for the audio guest book, red carpet, backdrops and attendant add-on are not published anywhere. The poster says $150/hr for the 360 booth but the booking page says $300 for 2 hours plus $99 for each extra hour; the site uses the booking page.")
    owner("social", "Two Instagram handles exist: @360_photobooth_rental_htx (old site, flyer) and @zandz360 (booking page). The site links the first. Confirm which is live.")
    owner("forms", "Leads go to the MotionGrove business with phone %s (registry entry zandz360, business_uid null). If that business is not found, or has no Forms access on its plan, the form falls back to email to %s. Confirm the first real lead appears in the account." % (PHONE, EMAIL))
    owner("areas", "Target cities (Houston, Katy, Sugar Land, The Woodlands, Pearland) were chosen from 'Houston and surrounding areas'. Confirm them, and give travel fees by city.")
    owner("urls", "The old Site123 site was a single page, so there are no old page URLs to keep. Confirm zandz360.com will serve this site, so the canonical URLs are right.")
    owner("media", "Two uploaded poster files are byte-identical (the Signature 360 poster) and two are near-copies (the group on the platform); all are kept as asked. 12.jpg (a flyer with a QR code that does not scan) and 1.jpg (the logo) are not used.")
    owner("venues", "Venues and vendors come from public listings (Zola, PartySlate, city and hotel pages) and the owner's own preferred-vendor list; none was confirmed open this month. Re-check yearly.")

    fixes = [i for i in issues if i[0] == "FIX"]
    for kind, page, msg in sorted(issues, key=lambda x: (x[0] != "FIX", x[1], x[2])):
        print("%-5s %-45s %s" % (kind, page, msg))
    print("\n%d pages checked, %d FIX, %d OWNER" % (len(inner), len(fixes), len(issues) - len(fixes)))
    sys.exit(1 if fixes else 0)


if __name__ == "__main__":
    main()
