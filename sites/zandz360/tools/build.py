#!/usr/bin/env python3
"""Build the Z and Z 360 Photobooth Rentals static site (Bold Black & Gold design).

Usage: python3 -I tools/build.py            (run from sites/zandz360)

Reads content/*.json and writes site/**/index.html, site/404.html, sitemap.xml and robots.txt.
Content files: one per page (content/<slug>.json, "_" in a slug = "/" in the URL) plus
_seo.json (title, description, H1, subtitle), _alt.json (alt text), _media.json (files),
_reviews.json (real reviews, word for word) and _local.json (venues and vendors per city).
Page layout follows the reference site sites/maephotobooth; the look follows the design export.
"""
import html as H
import json
import os
import random
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://zandz360.com"

# Facts from the Google Business Profile place (name as listed, pin from the Maps link: place ID
# ChIJae8tUZIwC4sREn5H1cX6P1Y, CID 6214961738388307474), the owner's flyers and the previous
# website. The business serves customers at their events and shows no street address.
PLACE_ID = "ChIJae8tUZIwC4sREn5H1cX6P1Y"
BIZ = {
    "name": "Z and Z 360 Photobooth Rentals",
    "short": "ZandZ360",
    "legal": "Z and Z 360 LLC",
    "phone": "346-327-6119",
    "tel": "+13463276119",
    "email": "zandz360photobooths@gmail.com",
    "city": "Houston",
    "region": "TX",
    "hours": "Customer service Mon–Fri, 8:00 AM–7:00 PM",
    "gbp": "https://maps.google.com/?cid=6214961738388307474",
    "gbp_reviews": "https://www.google.com/maps/place/?q=place_id:" + PLACE_ID,
    "review": "https://search.google.com/local/writereview?placeid=" + PLACE_ID,
    "map_embed": "https://maps.google.com/maps?q=Z+and+Z+360+Photobooth+Rentals,+Houston,+TX&ll=29.8266774,-95.46119&output=embed",
    "lat": 29.8266774,
    "lng": -95.46119,
    "instagram": "https://www.instagram.com/360_photobooth_rental_htx/",
    "facebook": "https://www.facebook.com/profile.php?id=100086198484885",
    "tiktok": "https://www.tiktok.com/@zandz360photoboothrental",
    "booking": "https://z-and-z-360-photobooth-rentals.checkcherry.com/reservation",
}
BOOK_TEXT = ("Tell us your event date, venue and guest count. We will recommend the right booth, add the backdrop, props and "
             "overlay you want, and send you a quote.")

SERVICES = [("360-photo-booth-rental", "360 Photo Booth Rental"), ("selfie-booth-rental", "Selfie Booth Rental"),
            ("audio-guest-book-rental", "Audio Guest Book Rental"), ("add-ons", "Backdrops, Props & Red Carpet"),
            ("services", "Compare All Services")]
EVENTS = [("events_wedding-photo-booth-rental", "Wedding Photo Booth Rental"),
          ("events_quinceanera-photo-booth-rental", "Quinceañera Photo Booth Rental"),
          ("events_birthday-photo-booth-rental", "Birthday Photo Booth Rental"),
          ("events_graduation-photo-booth-rental", "Graduation Photo Booth Rental"),
          ("events_baby-shower-photo-booth-rental", "Baby Shower Photo Booth Rental"),
          ("events_corporate-photo-booth-rental", "Corporate Photo Booth Rental"),
          ("events", "All Events")]
CITIES = ["Houston", "Katy", "Sugar Land", "The Woodlands", "Pearland"]


def city_slug(c):
    return "locations_%s-tx" % c.lower().replace(" ", "-")


LOCATIONS = [(city_slug(c), "Photo Booth Rental in %s, TX" % c) for c in CITIES]
COMPANY = [("about-us", "About ZandZ360"), ("testimonials", "Reviews"), ("gallery", "Gallery"), ("contact-us", "Contact")]
SECTION = {"events": ("events", "Events"), "locations": ("locations", "Locations")}
ANCHOR = {s: t for s, t in SERVICES + EVENTS + COMPANY}
ANCHOR.update(dict(LOCATIONS))
ANCHOR.update({"home": "Home", "locations": "All service areas", "events": "Photo booths for every event"})

EMOJI = re.compile("[\U0001F000-\U0001FFFF☀-➿⬀-⯿️]+")


def esc(s):
    return H.escape(s or "", quote=True)


def load(name):
    return json.load(open(os.path.join(CONTENT, name + ".json"), encoding="utf-8"))


MEDIA, ALT, SEO, LOCAL, REVIEWS = load("_media"), load("_alt"), load("_seo"), load("_local"), load("_reviews")

# Quote requests: a MotionGrove form deployment embedded in the page (leads land in that business's account),
# or, while that address is empty, the text-message form below.
FORM_URL = load("_leads").get("motiongrove_form_url", "").strip()
FORM_RE = re.compile(r"^(https://[a-z0-9.-]+)/forms/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\?embed=1$")
FORM_M = FORM_RE.match(FORM_URL) if FORM_URL else None
if FORM_URL and not FORM_M:
    raise SystemExit("content/_leads.json: motiongrove_form_url must look like https://<host>/forms/<uuid>?embed=1")
PAGES = {f[:-5]: load(f[:-5]) for f in sorted(os.listdir(CONTENT)) if f.endswith(".json") and not f.startswith("_")}

# one spelling of the business name: the profile name, or the short form ZandZ360
VARIANTS = re.compile(r"(?<![/@.\w-])(?:Z\s*(?:and|&)\s*Z\s*360\s+Photo\s?booth\s+Rentals?|Z\s*(?:and|&)\s*Z\s*360\s+LLC|Z\s*(?:and|&)\s*Z\s?360|ZandZ\s+360)(?!\.com|\w)", re.I)


def norm_name(text):
    """Normalize name variants in page text. Review quotes (blockquotes) stay as the reviewer wrote them."""
    def fix(m):
        t = m.group(0)
        if t == BIZ["name"] or t == BIZ["short"] or t == BIZ["legal"]:
            return t
        return BIZ["name"] if re.search(r"photo\s?booth", t, re.I) else BIZ["short"]
    parts = re.split(r"(<blockquote.*?</blockquote>)", text, flags=re.S)
    return "".join(p if p.startswith("<blockquote") else VARIANTS.sub(fix, p) for p in parts)


def path_of(slug):
    return "" if slug == "home" else slug.replace("_", "/") + "/"


class Ctx:
    def __init__(self, slug):
        self.slug, self.faqs, self.videos = slug, [], 0
        self.depth = 0 if slug in ("home", "404") else slug.count("_") + 1
        self.pre = "../" * self.depth

    def url(self, slug, anchor=""):
        if slug == self.slug and not anchor:
            return "./"
        return (self.pre + path_of(slug) if slug != self.slug else "") + anchor or "./"

    def asset(self, p):
        return self.pre + p


def link_markers(s, ctx):
    """[[slug|anchor text]] -> a link to that page."""
    return re.sub(r"\[\[([^|\]]+)\|([^\]]+)\]\]", lambda m: '<a href="%s">%s</a>' % (ctx.url(m.group(1)), m.group(2)), s)


def target(t, ctx):
    if t.startswith("http") or t.startswith("#") or t.startswith("tel:"):
        return t
    return ctx.url(t)


# --------------------------------------------------------------------- media
def media_html(mid, ctx, eager=False, zoom=False, cls="", ratio=None):
    m = MEDIA[mid]
    alt = ALT[mid]
    if m["kind"] == "image":
        load = 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"'
        img = '<img src="%s" width="%d" height="%d" alt="%s" %s>' % (ctx.asset(m["src"]), m["w"], m["h"], esc(alt), load)
        if zoom:
            img = '<button type="button" data-zoom aria-label="Enlarge photo: %s">%s</button>' % (esc(alt), img)
        if m["h"] > m["w"] * 1.2:
            cls += " portrait"
        return '<figure class="frame %s" style="--ar:%d/%d">%s</figure>' % (cls, m["w"], m["h"], img)
    ctx.videos += 1
    pattr = "poster" if ctx.videos <= 4 else "data-poster"
    return ('<figure class="frame %s"><video playsinline preload="none" %s="%s" width="%d" height="%d" aria-label="%s">'
            '<source src="%s" type="video/mp4"></video><button type="button" class="frame-play" aria-label="Play video: %s"><span></span></button></figure>'
            % (cls, pattr, ctx.asset(m["poster"]), m["w"], m["h"], esc(alt), ctx.asset(m["src"]), esc(alt)))


# horizontal focus (percent) for wide hero photos, so the booth stays in frame when the panel is cropped
FOCUS = {"audio-guest-book-phone": "50%", "selfie-group-ballroom": "28%", "wedding-couple-360": "50%", "guests-holding-photo-strips": "50%"}


def bg_image(mid, ctx, eager=True):
    m = MEDIA[mid]
    fx = FOCUS.get(mid)
    cls = ' class="whole" style="--fx:%s"' % fx if fx else ""
    return ('<img src="%s" width="%d" height="%d" alt="%s" %s%s>'
            % (ctx.asset(m["src"]), m["w"], m["h"], esc(ALT[mid]), 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"', cls))


# --------------------------------------------------------------------- reviews
def review_cards(items):
    cards = []
    for r in items:
        src = "Google review" if r["source"] == "Google" else "Review on zandz360.com"
        cards.append('<figure class="card" style="margin:0"><blockquote class="quote">%s</blockquote>'
                     '<figcaption class="who">%s · %s · %s</figcaption></figure>' % (esc(r["text"]), esc(r["name"]), esc(r["role"]), src))
    return '<div class="reviews">%s</div>' % "".join(cards)


def review_links():
    return ('<div class="btns"><a class="btn" href="%s" rel="noopener">Google reviews</a>'
            '<a class="btn btn--solid" href="%s" rel="noopener">Write a Google review</a></div>' % (esc(BIZ["gbp_reviews"]), esc(BIZ["review"])))


def pick_reviews(slug, topics=(), n=3):
    """2–3 real reviews, seeded by the page slug so rebuilds are stable. A review matching the page's topic leads."""
    rng = random.Random(slug)
    lead = [r for r in REVIEWS if set(r["topics"]) & set(topics)][:1]
    rest = [r for r in REVIEWS if r not in lead]
    return lead + rng.sample(rest, min(len(rest), n - len(lead)))


def reviews_band(ctx, topics=(), n=3, tone=""):
    if not REVIEWS:
        return ""
    return ('<section class="band"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">Real reviews</p>'
            '<h2 class="h2">What hosts and guests say</h2></div>%s</div>%s</div></section>'
            % (review_links(), review_cards(pick_reviews(ctx.slug, topics, n))))


def faq_band(faqs, ctx):
    if not faqs:
        return ""
    out = []
    for it in faqs:
        ctx.faqs.append(it)
        out.append('<details><summary>%s</summary><div class="prose"><p>%s</p></div></details>' % (esc(it["q"]), esc(it["a"])))
    return ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">FAQ</p>'
            '<h2 class="h2">Questions we hear</h2></div><div class="split-body"><div class="faq">%s</div></div></div></section>' % "".join(out))


# --------------------------------------------------------------------- band renderers
def head(b, h="h2"):
    return ('%s<%s class="%s">%s</%s>' % ('<p class="eyebrow">%s</p>' % esc(b["eyebrow"]) if b.get("eyebrow") else "", h, h, esc(b["h2"]), h))


def btns(items, ctx):
    return '<div class="btns">%s</div>' % "".join('<a class="btn%s" href="%s">%s</a>' % (" btn--solid" if i == 0 else "", esc(target(t, ctx)), esc(txt))
                                                   for i, (txt, t) in enumerate(items))


def band(b, ctx):
    t = b["t"]
    ident = ' id="%s"' % b["id"] if b.get("id") else ""
    if t == "split":
        return ('<section class="band"%s><div class="wrap split"><div class="split-head">%s</div><div class="split-body"><div class="prose">%s</div></div></div></section>'
                % (ident, head(b), link_markers(b["html"], ctx)))
    if t in ("media", "video"):
        mid = b.get("img") or b["id"]
        body = link_markers(b["html"], ctx)
        return ('<section class="band"%s><div class="wrap"><div class="row%s"><div class="row-media">%s</div><div class="row-text">%s<div class="prose">%s</div>%s</div></div></div></section>'
                % (ident, " row--flip" if b.get("flip") else "", media_html(mid, ctx), head(b), body, btns(b["btns"], ctx) if b.get("btns") else ""))
    if t == "wide":
        return '<section class="band"%s><div class="wrap">%s</div></section>' % (ident, media_html(b["img"], ctx, cls="wide", zoom=True))
    if t == "checks":
        items = "".join("<li><span><strong>%s</strong> %s</span></li>" % (esc(a), esc(c)) for a, c in b["items"])
        intro = '<div class="prose">%s</div>' % link_markers(b["intro"], ctx) if b.get("intro") else ""
        return ('<section class="band"%s><div class="wrap split"><div class="split-head">%s%s</div><div class="split-body"><ul class="checks">%s</ul></div></div></section>'
                % (ident, head(b), intro, items))
    if t == "videos":
        vids = "".join(media_html(i, ctx, cls="frame--video") for i in b["ids"])
        return ('<section class="band"%s><div class="wrap stack"><div>%s<div class="prose" style="margin-top:14px">%s</div></div><div class="videos">%s</div></div></section>'
                % (ident, head(b), link_markers(b["html"], ctx), vids))
    if t == "table":
        rows = "".join("<tr>%s</tr>" % "".join("<td>%s</td>" % esc(c.replace("&amp;", "&")) for c in r) for r in b["rows"])
        th = "".join("<th scope=\"col\">%s</th>" % esc(h) for h in b["head"])
        after = '<div class="prose">%s</div>' % link_markers(b["html"], ctx) if b.get("html") else ""
        return ('<section class="band"%s><div class="wrap stack"><div>%s</div><div class="table-wrap"><table><thead><tr>%s</tr></thead><tbody>%s</tbody></table></div>%s</div></section>'
                % (ident, head(b), th, rows, after))
    if t == "cards":
        cards = "".join('<a class="svc" href="%s"><div class="svc-img">%s</div><div class="svc-body"><div class="svc-head"><h3 class="h3">%s</h3><span class="num">%02d</span></div><p>%s</p>'
                        '<span class="textlink">%s <span aria-hidden="true">→</span></span></div></a>'
                        % (ctx.url(s), bg_image(img, ctx, False), esc(title), i + 1, esc(desc), esc(ANCHOR.get(s, title) if s != "add-ons" else "Backdrop, prop and red carpet add-ons"))
                        for i, (s, title, desc, img) in enumerate(b["items"]))
        return '<section class="band"%s><div class="wrap stack"><div>%s</div><div class="cards">%s</div></div></section>' % (ident, head(b), cards)
    if t == "eventlinks":
        chips = "".join('<a class="chip" href="%s">%s</a>' % (ctx.url(s), esc(x)) for s, x in EVENTS[:6])
        return '<section class="band band--gold"%s><div class="wrap stack"><div>%s</div><div class="chips">%s</div></div></section>' % (ident, head(b), chips)
    if t == "citylinks":
        links = "".join('<a href="%s"><span>%s</span><span aria-hidden="true">→</span></a>' % (ctx.url(s), esc(x)) for s, x in LOCATIONS)
        return '<section class="band"%s><div class="wrap split"><div class="split-head">%s</div><div class="split-body"><div class="linklist">%s</div></div></div></section>' % (ident, head(b), links)
    if t == "allreviews":
        return '<section class="band"><div class="wrap stack">%s%s</div></section>' % (review_cards(REVIEWS), review_links())
    if t == "vendors":
        items = "".join('<li><strong><a href="%s" rel="noopener">%s</a></strong> · %s</li>' % (esc(u), esc(n), esc(k)) for n, k, u in b["items"])
        return ('<section class="band"%s><div class="wrap split"><div class="split-head">%s<div class="prose">%s</div></div><div class="split-body"><ul class="venues">%s</ul></div></div></section>'
                % (ident, head(b), link_markers(b["html"], ctx), items))
    raise ValueError(t)


# --------------------------------------------------------------------- chrome
def nav_html(ctx):
    def dd(label, items):
        return ('<div class="dd"><button type="button" aria-expanded="false">%s</button><div class="dd-menu">%s</div></div>'
                % (label, "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items)))
    main = (dd("Services", SERVICES) + dd("Events", EVENTS) + dd("Locations", LOCATIONS + [("locations", "All service areas")]) +
            '<a href="%s">Gallery</a><a href="%s">Reviews</a><a href="%s">Contact</a>' % (ctx.url("gallery"), ctx.url("testimonials"), ctx.url("contact-us")))
    groups = [("Services", SERVICES), ("Events", EVENTS), ("Locations", LOCATIONS + [("locations", "All service areas")]), ("Company", [("home", "Home")] + COMPANY)]
    mobile = "".join("<h2>%s</h2>%s" % (g, "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items)) for g, items in groups)
    logo = '<img src="%s" width="%d" height="%d" alt="%s logo">' % (ctx.asset(MEDIA["logo"]["src"]), 64, 62, esc(BIZ["short"]))
    return ('<div class="announce">Book ● Snap ● Share ● Celebrate</div>'
            '<header class="site-header"><a class="logo" href="%s" aria-label="%s home">%s</a><nav class="nav" aria-label="Primary">%s</nav>'
            '<a class="btn btn--solid btn--sm" href="#book">Book your date →</a>'
            '<button type="button" class="menu-toggle" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></header>'
            '<nav class="mobile-nav" id="mobile-nav" aria-label="Mobile"><button type="button" class="menu-toggle close" data-menu aria-expanded="false">Close</button>%s'
            '<a class="btn btn--solid" style="margin-top:30px" href="#book" data-menu>Book your date</a></nav>'
            % (ctx.url("home"), esc(BIZ["short"]), logo, main, mobile))


def quote_form(ctx):
    if FORM_M:
        host, uid = FORM_M.groups()
        return ('<iframe class="mg-form" src="%s" data-deployment-uid="%s" title="Request a quote from %s" width="100%%" height="720" '
                'style="border:0;width:100%%;display:block;background:#fff" loading="lazy"></iframe>'
                '<script src="%s/js/website-form-frame.js" async></script>'
                '<p class="form-note">Prefer to talk? Call %s, or email %s. <a href="%s" rel="noopener">Check the online calendar</a>.</p>'
                % (esc(FORM_URL), uid, esc(BIZ["short"]), host, BIZ["phone"], BIZ["email"], esc(BIZ["booking"])))
    return None


def book_html(ctx):
    emb = quote_form(ctx)
    if emb:
        return ('<section class="book" id="book"><div class="book-grid"><div class="book-copy"><h2 class="h2">Lock in your date</h2><p class="lead">%s</p>%s</div>'
                '<div class="book-side"><img src="%s" width="200" height="194" alt="%s logo" loading="lazy">'
                '<a class="btn btn--solid btn--tel" href="tel:%s">%s</a><a class="btn" href="%s">ZandZ360.com</a></div></div></section>'
                % (esc(BOOK_TEXT), emb, ctx.asset(MEDIA["logo"]["src"]), esc(BIZ["short"]), BIZ["tel"], BIZ["phone"], ctx.url("home")))
    return ('<section class="book" id="book"><div class="book-grid"><div class="book-copy"><h2 class="h2">Lock in your date</h2><p class="lead">%s</p>'
            '<form class="form" data-quote="%s" method="post">'
            '<label>Name<input name="Name" autocomplete="name" required></label>'
            '<label>Phone<input name="Phone" type="tel" autocomplete="tel" required></label>'
            '<label>Event date<input name="Event date" type="date"></label>'
            '<label>Venue or city<input name="Venue"></label>'
            '<label>Guest count<input name="Guests" inputmode="numeric"></label>'
            '<label>Booth<select name="Booth"><option value="">Not sure yet</option><option>360 photo booth</option><option>Selfie booth (hourly)</option>'
            '<option>Selfie booth (all-day drop-off)</option><option>Audio guest book</option><option>Red carpet or backdrop</option></select></label>'
            '<label class="full">Message<textarea name="Message"></textarea></label>'
            '<div class="btns full"><button class="btn btn--solid" type="submit">Request my quote</button>'
            '<a class="btn" href="%s" rel="noopener">Check the online calendar</a></div>'
            '<p class="form-note">Prefer to talk? Call %s, or email %s.</p></form></div>'
            '<div class="book-side"><img src="%s" width="200" height="194" alt="%s logo" loading="lazy">'
            '<a class="btn btn--solid btn--tel" href="tel:%s">%s</a><a class="btn" href="%s">ZandZ360.com</a></div></div></section>'
            % (esc(BOOK_TEXT), BIZ["tel"], esc(BIZ["booking"]), BIZ["phone"], BIZ["email"], ctx.asset(MEDIA["logo"]["src"]), esc(BIZ["short"]),
               BIZ["tel"], BIZ["phone"], ctx.url("home")))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))
    return ('<footer class="site-footer"><div class="foot-grid"><div class="foot-brand"><a class="logo" href="%s" aria-label="%s home"><img src="%s" width="64" height="62" alt="%s logo" loading="lazy"></a>'
            '<p>%s: 360 photo booth, selfie booth and audio guest book rentals across Houston and surrounding areas.</p>'
            '<ul><li><a href="tel:%s">%s</a></li><li><a href="mailto:%s">%s</a></li><li>%s, %s</li><li>%s</li>'
            '<li><a href="%s" rel="noopener">Find us on Google</a> · <a href="%s" rel="noopener">Google reviews</a> · <a href="%s" rel="noopener">Write a Google review</a></li>'
            '<li><a href="%s" rel="noopener">Instagram</a> · <a href="%s" rel="noopener">Facebook</a> · <a href="%s" rel="noopener">TikTok</a></li></ul></div>'
            '%s%s%s%s</div><div class="foot-bottom"><span>%s · %s, %s · %s</span><span>© 2026 %s. All rights reserved.</span></div></footer>'
            % (ctx.url("home"), esc(BIZ["short"]), ctx.asset(MEDIA["logo"]["src"]), esc(BIZ["short"]), esc(BIZ["name"]), BIZ["tel"], BIZ["phone"],
               BIZ["email"], BIZ["email"], BIZ["city"], "Texas", BIZ["hours"], esc(BIZ["gbp"]), esc(BIZ["gbp_reviews"]), esc(BIZ["review"]),
               esc(BIZ["instagram"]), esc(BIZ["facebook"]), esc(BIZ["tiktok"]),
               col("Services", SERVICES), col("Events", EVENTS[:6]), col("Locations", LOCATIONS), col("Company", COMPANY),
               esc(BIZ["name"]), BIZ["city"], BIZ["region"], BIZ["phone"], esc(BIZ["legal"])))


LB_ID = ORIGIN + "/#localbusiness"
LOCAL_BUSINESS = {
    "@context": "https://schema.org", "@type": "LocalBusiness", "@id": LB_ID, "name": BIZ["name"], "alternateName": BIZ["short"],
    "url": ORIGIN + "/", "telephone": "+1-346-327-6119", "email": BIZ["email"],
    "logo": ORIGIN + "/" + MEDIA["logo"]["src"], "image": ORIGIN + "/" + MEDIA["dance-360"]["src"],
    "description": "360 photo booth, selfie booth and audio guest book rentals for weddings, quinceañeras, birthdays, graduations, baby showers and corporate events in Houston, TX and surrounding areas.",
    "address": {"@type": "PostalAddress", "addressLocality": "Houston", "addressRegion": "TX", "addressCountry": "US"},
    "geo": {"@type": "GeoCoordinates", "latitude": BIZ["lat"], "longitude": BIZ["lng"]},
    "openingHoursSpecification": [{"@type": "OpeningHoursSpecification", "dayOfWeek": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"],
                                   "opens": "08:00", "closes": "19:00"}],
    "hasMap": BIZ["gbp"], "areaServed": [{"@type": "City", "name": c + ", TX"} for c in CITIES],
    "sameAs": [BIZ["gbp"], BIZ["instagram"], BIZ["facebook"], BIZ["tiktok"]],
}


def crumb_trail(ctx):
    if ctx.slug in ("home", "404"):
        return [("Home", "home")]
    trail = [("Home", "home")]
    top = ctx.slug.split("_")[0]
    if "_" in ctx.slug and top in SECTION:
        s, label = SECTION[top]
        trail.append((label, s))
    elif ctx.slug in dict(SERVICES[:4]):
        trail.append(("Services", "services"))
    trail.append((SEO.get(ctx.slug, {}).get("h1", ctx.slug), ctx.slug))
    return trail


def crumbs(ctx):
    parts = ['<a href="%s">%s</a>' % (ctx.url(s), esc(n)) for n, s in crumb_trail(ctx)[:-1]]
    return '<nav class="crumbs" aria-label="Breadcrumb">%s</nav>' % "<span aria-hidden=\"true\">/</span>".join(parts)


def document(ctx, body, og_image, extra_ld=()):
    seo = SEO.get(ctx.slug, {"title": BIZ["name"] + " | Page not found", "description": "This page could not be found. Browse ZandZ360's photo booth rentals in Houston, TX, or call 346-327-6119 and we will help you find what you need."})
    canonical = ORIGIN + "/" + path_of(ctx.slug)
    title, desc = norm_name(seo["title"]), norm_name(seo["description"])
    ld = [LOCAL_BUSINESS] + list(extra_ld)
    trail = crumb_trail(ctx)
    if len(trail) > 1:
        ld.append({"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [
            {"@type": "ListItem", "position": i + 1, "name": n, "item": ORIGIN + "/" + path_of(s)} for i, (n, s) in enumerate(trail)]})
    if ctx.faqs:
        ld.append({"@context": "https://schema.org", "@type": "FAQPage", "mainEntity": [
            {"@type": "Question", "name": f["q"], "acceptedAnswer": {"@type": "Answer", "text": f["a"]}} for f in ctx.faqs]})
    noindex = '<meta name="robots" content="noindex">' if ctx.slug == "404" else ""
    html = ('<!doctype html>\n<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">%s'
            '<meta property="og:type" content="website"><meta property="og:site_name" content="%s"><meta property="og:title" content="%s">'
            '<meta property="og:description" content="%s"><meta property="og:url" content="%s"><meta property="og:image" content="%s/%s">'
            '<meta name="theme-color" content="#000000"><link rel="icon" href="%s" type="image/webp">'
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin><link rel="stylesheet" href="%s">%s</head><body>'
            '<a class="skip" href="#main">Skip to content</a>%s<main id="main">%s</main>%s%s<script src="%s" defer></script></body></html>\n'
            % (esc(title), esc(desc), canonical, noindex, esc(BIZ["name"]), esc(title), esc(desc), canonical, ORIGIN, og_image,
               ctx.asset(MEDIA["logo"]["src"]), ctx.asset("assets/fonts/anton-latin.woff2"), ctx.asset("assets/css/site.css"),
               "".join('<script type="application/ld+json">%s</script>' % json.dumps(x, ensure_ascii=False).replace("</", "<\\/") for x in ld),
               nav_html(ctx), body, book_html(ctx), footer_html(ctx), ctx.asset("assets/js/site.js")))
    return html


def service_ld(ctx, name):
    return {"@context": "https://schema.org", "@type": "Service", "name": name, "serviceType": name, "url": ORIGIN + "/" + path_of(ctx.slug),
            "provider": {"@id": LB_ID}, "areaServed": [{"@type": "City", "name": c + ", TX"} for c in CITIES]}


def write(slug, html):
    d = os.path.join(OUT, path_of(slug))
    os.makedirs(d, exist_ok=True)
    open(os.path.join(d, "index.html"), "w", encoding="utf-8").write(norm_name(html))


def page_hero(ctx, h1, sub, img, buttons=None):
    seo = SEO[ctx.slug]
    btn = btns(buttons or [("Request a quote", "#book"), ("Call " + BIZ["phone"], "tel:" + BIZ["tel"])], ctx)
    return ('<section class="page-hero"><div class="hero-copy">%s<h1 class="h1">%s</h1>%s%s</div>'
            '<div class="hero-side"><div class="hero-photo" style="--ar:%d/%d">%s</div></div></section>'
            % (crumbs(ctx), esc(h1), '<p class="lead">%s</p>' % esc(sub) if sub else "", btn, MEDIA[img]["w"], MEDIA[img]["h"], bg_image(img, ctx)))


# --------------------------------------------------------------------- city modules
def city_cards_band(ctx):
    items = [("360-photo-booth-rental", "360 Photo Booth", "$300 for 2 hours, with an attendant.", "wedding-couple-360"),
             ("selfie-booth-rental", "Selfie Booth", "$200 for 2 hours, or $300 all day.", "selfie-group-holiday"),
             ("audio-guest-book-rental", "Audio Guest Book", "Guests leave messages after the tone.", "audio-guest-book")]
    city = ctx.city
    cards = "".join('<a class="svc" href="%s"><div class="svc-img">%s</div><div class="svc-body"><div class="svc-head"><h3 class="h3">%s</h3><span class="num">%02d</span></div><p>%s</p>'
                    '<span class="textlink">%s in %s <span aria-hidden="true">→</span></span></div></a>'
                    % (ctx.url(s), bg_image(i, ctx, False), t, n + 1, d, esc(ANCHOR[s]), city) for n, (s, t, d, i) in enumerate(items))
    return ('<section class="band"><div class="wrap stack"><div><p class="eyebrow">Our booths</p><h2 class="h2">Photo booths we bring to %s</h2></div><div class="cards">%s</div></div></section>'
            % (city, cards))


def local_band(ctx):
    data = LOCAL[ctx.city]
    venues = "".join('<li><strong>%s</strong><br><span class="muted">%s</span></li>' % (esc(n), esc(d)) for n, d in data["venues"])
    vendors = "".join('<li><strong>%s</strong> · %s<br><span class="muted">%s</span></li>' % (esc(n), esc(k), esc(d)) for n, k, d in data["vendors"])
    return ('<section class="band"><div class="wrap stack"><div><p class="eyebrow">Local recommendations</p><h2 class="h2">Venues &amp; vendors we recommend in %s</h2></div>'
            '<div class="split"><div class="split-body"><h3 class="h3">%s venues</h3><ul class="venues">%s</ul></div>'
            '<div class="split-body"><h3 class="h3">%s-area vendors</h3><ul class="venues">%s</ul>'
            '<p class="muted" style="font-size:14px">Independent businesses we suggest to hosts planning in %s; we are not affiliated with them. '
            'Check availability with each one directly, and ask your venue about photo booth space, power and WiFi.</p></div></div></div></section>'
            % (ctx.city, ctx.city, venues, ctx.city, vendors, ctx.city))


def city_map_band(ctx, near):
    city = ctx.city
    if city == BIZ["city"]:
        src, cap = BIZ["map_embed"], "%s on Google Maps, Houston, TX" % BIZ["name"]
    else:
        src, cap = "https://maps.google.com/maps?q=%s,+TX&output=embed" % city.replace(" ", "+"), "Map of %s, TX, one of the cities ZandZ360 serves" % city
    links = "".join('<a href="%s"><span>Photo booth rental in %s, TX</span><span aria-hidden="true">→</span></a>'
                    % (ctx.url(s), PAGES[s]["city"]) for s in ["locations_" + n for n in near])
    return ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Getting to you</p><h2 class="h2">%s and nearby areas</h2>'
            '<p class="prose">%s is based in Houston and serves %s. <a href="%s" rel="noopener">See us on Google</a>.</p>'
            '<div class="linklist">%s<a href="%s"><span>All service areas</span><span aria-hidden="true">→</span></a></div></div>'
            '<div class="split-body"><figure class="map"><iframe src="%s" title="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe><figcaption>%s</figcaption></figure></div></div></section>'
            % (city, esc(BIZ["name"]), "Houston, TX" if city == "Houston" else city + ", TX", esc(BIZ["gbp"]), links, ctx.url("locations"), esc(src), esc(cap), esc(cap)))


# --------------------------------------------------------------------- pages
def build_generic(slug):
    page, ctx = PAGES[slug], Ctx(slug)
    seo, kind = SEO[slug], page["kind"]
    if kind == "city":
        ctx.city = page["city"]
    parts = [page_hero(ctx, seo["h1"], seo.get("sub", ""), page["hero_img"])]
    if kind == "gallery":
        parts.append(gallery_band(ctx))
    elif kind == "contact":
        parts.append(contact_band(ctx))
    for b in page["bands"]:
        parts.append(band(b, ctx))
    if kind == "city":
        parts += [city_cards_band(ctx), local_band(ctx)]
    if kind in ("service", "event", "city", "reviews", "home"):
        if kind != "reviews":
            parts.append(reviews_band(ctx, page.get("topics", ()), 3 if kind != "city" else 2))
    if kind == "city":
        parts.append(city_map_band(ctx, [s.replace("locations_", "") for s in ["locations_" + n for n in page["near"]]]))
    parts.append(faq_band(page.get("faqs"), ctx))
    ld = [service_ld(ctx, page["name"])] if kind in ("service", "event") else []
    write(slug, document(ctx, "".join(parts), MEDIA[page["hero_img"]]["src"], ld))


def gallery_band(ctx):
    ids = [k for k, m in MEDIA.items() if k != "logo"]
    items = []
    for k in ids:
        items.append(media_html(k, ctx, zoom=MEDIA[k]["kind"] == "image"))
    shown = 24
    more = ""
    if len(items) > shown:
        items = items[:shown] + [re.sub(r"^<figure ", "<figure hidden data-more ", h) for h in items[shown:]]
        more = '<div class="btns" style="justify-content:center;margin-top:28px"><button type="button" class="btn" data-show-more>Show %d more</button></div>' % (len(items) - shown)
    return '<section class="band"><div class="wrap"><div class="gallery">%s</div>%s</div></section>' % ("".join(items), more)


def contact_band(ctx):
    near = "".join('<a href="%s"><span>Photo booth rental in %s, TX</span><span aria-hidden="true">→</span></a>' % (ctx.url(s), c) for s, c in zip([x for x, _ in LOCATIONS], CITIES))
    return ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Contact %s</p><h2 class="h2">%s</h2>'
            '<ul class="venues"><li><strong>Phone</strong><br><a href="tel:%s">%s</a></li><li><strong>Email</strong><br><a href="mailto:%s">%s</a></li>'
            '<li><strong>Hours</strong><br>%s</li><li><strong>Service area</strong><br>Houston, Texas and surrounding areas. We come to your event.</li>'
            '<li><strong>Online</strong><br><a href="%s" rel="noopener">Check our booking calendar</a> · <a href="%s" rel="noopener">Find us on Google</a> · '
            '<a href="%s" rel="noopener">Google reviews</a> · <a href="%s" rel="noopener">Write a Google review</a></li>'
            '<li><strong>Social</strong><br><a href="%s" rel="noopener">Instagram</a> · <a href="%s" rel="noopener">Facebook</a> · <a href="%s" rel="noopener">TikTok</a></li></ul></div>'
            '<div class="split-body"><figure class="map"><iframe src="%s" title="%s on Google Maps" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
            '<figcaption>%s on Google Maps</figcaption></figure><div class="linklist">%s<a href="%s"><span>All service areas</span><span aria-hidden="true">→</span></a></div></div></div></section>'
            % (esc(BIZ["short"]), esc(BIZ["name"]), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["hours"], esc(BIZ["booking"]), esc(BIZ["gbp"]),
               esc(BIZ["gbp_reviews"]), esc(BIZ["review"]), esc(BIZ["instagram"]), esc(BIZ["facebook"]), esc(BIZ["tiktok"]),
               esc(BIZ["map_embed"]), esc(BIZ["name"]), esc(BIZ["name"]), near, ctx.url("locations")))


def build_home():
    page, ctx = PAGES["home"], Ctx("home")
    seo = SEO["home"]
    hero = ('<section class="hero" id="top"><div class="hero-copy"><h1 class="eyebrow">%s</h1>'
            '<p class="display">Houston’s <em>hottest</em> photobooth.</p>'
            '<div class="hero-row"><p class="lead">Weddings, quinceañeras, birthdays and corporate events. All-day rentals across Houston and surrounding areas.</p>%s</div></div>'
            '<div class="hero-side"><div class="hero-photo tall">%s</div><div class="stats"><div class="stat"><b>360°</b><span>Spin booth</span></div>'
            '<div class="stat"><b>∞</b><span>Photo sessions</span></div><div class="stat"><b>HTX</b><span>&amp; surrounding</span></div></div></div></section>'
            % (esc(seo["h1"]), btns([("Request a quote", "#book"), ("Call " + BIZ["phone"], "tel:" + BIZ["tel"])], ctx), bg_image("motion-blur-360", ctx)))
    intro = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">About ZandZ360</p><h2 class="h2">%s</h2></div>'
             '<div class="split-body"><div class="prose">%s</div><div class="btns"><a class="btn" href="%s">About ZandZ360</a><a class="btn" href="%s">Compare all photo booth services</a></div></div></div></section>'
             % (esc(page["intro_h2"]), page["intro"], ctx.url("about-us"), ctx.url("services")))
    rows = []
    for i, c in enumerate(page["collection"]):
        rows.append('<div class="row%s"><div class="row-media">%s</div><div class="row-text"><span class="num">%s</span><h3 class="h3">%s</h3><div class="prose">%s</div>'
                    '<p class="eyebrow">%s</p><div class="btns"><a class="btn" href="%s">%s</a></div></div></div>'
                    % (" row--flip" if i % 2 else "", media_html(c["media"], ctx), c["n"], esc(c["title"]), c["html"], esc(c["price"]), ctx.url(c["slug"]), esc(c["anchor"])))
    collection = ('<section class="band" id="services"><div class="wrap stack"><div><p class="eyebrow">The collection</p><h2 class="h2">Pick your <em>booth</em></h2></div>%s</div></section>'
                  % "".join(rows))
    avail = ('<section class="band band--gold"><div class="wrap split"><div class="split-head"><p class="eyebrow">Availability</p><h2 class="h2">%s</h2></div>'
             '<div class="split-body"><div class="prose"><p>%s</p></div><div class="btns"><a class="btn btn--white" href="%s" rel="noopener">Check availability</a><a class="btn" style="border-color:#000;color:#000" href="tel:%s">Call %s</a></div></div></div></section>'
             % (esc(page["avail_h2"]), esc(page["avail"]), esc(BIZ["booking"]), BIZ["tel"], BIZ["phone"]))
    included = band({"t": "checks", "eyebrow": "Every booking", "h2": page["included_h2"], "items": page["included"]}, ctx)
    why = ('<section class="band"><div class="wrap stack"><div><p class="eyebrow">Why us</p><h2 class="h2">%s</h2></div><div class="reasons">%s</div></div></section>'
           % (esc(page["why_h2"]), "".join('<div class="reason"><span class="num">%02d</span><h3 class="h3">%s</h3><p>%s</p></div>' % (i + 1, esc(a), esc(b)) for i, (a, b) in enumerate(page["why"]))))
    chips = "".join('<a class="chip" href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in EVENTS[:6])
    occasions = ('<section class="band band--gold"><div class="wrap split"><div class="split-head"><p class="eyebrow">Every occasion</p><h2 class="h2">%s</h2></div>'
                 '<div class="split-body"><div class="chips">%s</div><p class="prose">Proms, galas, holiday parties and festivals too. <a href="%s">See photo booths for every event</a>.</p></div></div></section>'
                 % (esc(page["events_h2"]), chips, ctx.url("events")))
    strip_ids = ["ballroom-360", "red-carpet", "selfie-dropoff", "wedding-couple-360"]
    strip = ('<section class="band"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">Gallery</p><h2 class="h2">See it in action</h2></div>'
             '<a class="btn" href="%s">See the ZandZ360 photo booth gallery</a></div><div class="strip">%s</div></div></section>'
             % (ctx.url("gallery"), "".join(media_html(i, ctx) for i in strip_ids)))
    reviews = reviews_band(ctx, (), 3)
    locs = "".join('<a href="%s"><span>Photo booth rental in %s, TX</span><span aria-hidden="true">→</span></a>' % (ctx.url(s), c) for s, c in zip([x for x, _ in LOCATIONS], CITIES))
    locations = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Locations</p><h2 class="h2">Houston and surrounding areas</h2>'
                 '<p class="prose">%s is based in Houston, Texas. Pick your city to see the venues and vendors we suggest.</p></div><div class="split-body"><div class="linklist">%s'
                 '<a href="%s"><span>All service areas</span><span aria-hidden="true">→</span></a></div></div></div></section>' % (esc(BIZ["name"]), locs, ctx.url("locations")))
    parts = [hero, intro, collection, avail, included, why, occasions, strip, reviews, locations, faq_band(page["faqs"], ctx)]
    write("home", document(ctx, "".join(parts), MEDIA["ballroom-360"]["src"]))


def build_404():
    ctx = Ctx("404")
    ctx.slug = "404"
    body = ('<section class="notfound"><p class="eyebrow">Error 404</p><h1 class="h1">Photo booth <em>not found</em></h1>'
            '<p class="lead">That page has moved or never existed. Browse our photo booth rentals or call %s.</p>'
            '<div class="btns"><a class="btn btn--solid" href="/">Back to the home page</a><a class="btn" href="/services/">Photo booth rental services</a>'
            '<a class="btn" href="/contact-us/">Contact ZandZ360</a></div></section>' % BIZ["phone"])
    ctx.pre = "/"
    html = document(ctx, body, MEDIA["dance-360"]["src"])
    html = html.replace('href="./"', 'href="/"')
    open(os.path.join(OUT, "404.html"), "w", encoding="utf-8").write(html)


def main():
    for slug, p in PAGES.items():
        if slug == "home":
            build_home()
        else:
            build_generic(slug)
    build_404()
    urls = [ORIGIN + "/" + path_of(s) for s in sorted(PAGES, key=lambda x: (x != "home", x))]
    open(os.path.join(OUT, "sitemap.xml"), "w").write(
        '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
        % "".join("<url><loc>%s</loc></url>\n" % u for u in urls))
    open(os.path.join(OUT, "robots.txt"), "w").write("User-agent: *\nAllow: /\n\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    print("built %d pages + 404" % len(PAGES))


if __name__ == "__main__":
    main()
