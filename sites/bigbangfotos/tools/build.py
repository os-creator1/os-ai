#!/usr/bin/env python3
"""Build the Big Bang Fotos static site.

Usage: python3 -I tools/build.py            (run from sites/bigbangfotos)

Reads content/*.json (page copy), content/_seo.json (title, description, H1, subtitle per page),
content/_alt.json + content/_media.json (photos and videos), content/_reviews.json (real Google
reviews, word for word) and content/_local.json (recommended venues and vendors per city), and
writes site/**/index.html, sitemap.xml, robots.txt and 404.html.

Pages keep the URLs of bigbangfotos.com where a page exists there (for example /360-photo-booth/).
"""
import html as H
import json
import os
import random
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://bigbangfotos.com"

# Facts from the Google Business Profile (place ID ChIJL1LL2Qv99IgRe17MRVaPn48, read 9 Dec 2026) and the owner.
PLACE_ID = "ChIJL1LL2Qv99IgRe17MRVaPn48"
BIZ = {
    "name": "Big Bang Fotos",
    "phone": "(404) 918-1205", "tel": "+14049181205", "email": "contactus@bigbangfotos.com",
    "street": "650 Ponce De Leon Ave NE Ste. 300 2647", "city": "Atlanta", "region": "GA", "zip": "30308",
    "gbp": "https://maps.google.com/?cid=10349148069421670011",
    "gbp_reviews": "https://www.google.com/maps/place/?q=place_id:" + PLACE_ID,
    "review": "https://search.google.com/local/writereview?placeid=" + PLACE_ID,
    "map_embed": "https://maps.google.com/maps?q=Big+Bang+Fotos+Atlanta&output=embed",
    "lat": 33.7736735, "lng": -84.366811,
    "hours": "Open daily, 7am to 2am",
    "instagram": "https://www.instagram.com/bigbangfotosatl",
    "rating": "4.9", "reviews": "86",
    "category": "Party equipment rental service",
}
# Leads: the quote form posts into the business's MotionGrove account (sites/site-leads.json, app/Library/SiteLeads).
SITE_KEY = os.path.basename(ROOT)
_leads = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENDPOINT = (_leads["endpoint"] + SITE_KEY) if SITE_KEY in _leads.get("sites", {}) else ""
EMAIL = BIZ["email"]

ALIAS = {  # short names used in content/*.json -> original media id
    "logo": "3dd59f_8d5279711a4b4ef79e41dd3647282a83", "georgia": "240d6d_1537cdf9d5f1405eb2ad434170171754",
    "waymo": "240d6d_9ef2c9a373d1460e9592d4d17805db56", "coaster": "240d6d_f4c7319416bf4bd49327f096240295e3",
    "coaster2": "3dd59f_b0ce0d00dfff474b9f26360aec3b6cce", "santa": "3dd59f_1027afb36c96438397f9bb332de860a2",
    "cards": "3dd59f_10320ec15c3446d38cf21cc2d52c4a28", "mancards": "3dd59f_978c4823203141e2a7527209aa453546",
    "changemakers": "3dd59f_174d176e436f4cfd9ca9f57f64024bf8", "treat": "3dd59f_1b9896905d6d4f96803cf819dd233d00",
    "treat2": "3dd59f_d3fcee420825428fac4be929387f8e90", "bday2": "3dd59f_1c394b64d40e4dd49e11d35a18e2a58f",
    "bday": "3dd59f_1c394b64d40e4dd49e11d35a18e2a58f", "360formal": "3dd59f_1c4ed4c144eb4d84871ae9209040ef08",
    "princess": "3dd59f_23a36e99ebe04fd69f8035d886b7014a", "bdayfalcon": "3dd59f_2e2fc689cc33495698d00c489cb2b4fa",
    "purple": "3dd59f_35160739debe41ef8464e2869ac9cc47", "besties": "3dd59f_45ae330339e64a23a23b33dc1d261c11",
    "family-gold": "3dd59f_5181dd0c80e24d9ebe793dbed2a82c91", "mother": "3dd59f_6231220a8c044f3da2a5d63416216498",
    "illus": "3dd59f_69af8c79d61148e2b1b87cc5a8a896b0", "ai-illus": "ai_booth_watercolor_cowgirls",
    "bwwed": "3dd59f_6eb7f85052f4461ca68811d3519de337", "reunion": "3dd59f_7ce5c3365675478c811d9a13c2377e42",
    "loveletter": "3dd59f_86142c3440874882ae115dac47b2dc5c", "ringlight": "3dd59f_8d683e88b7264c46bd13d2a7f295de33",
    "barmitzvah": "3dd59f_902b8ec9f3ff45f28280e13336077cd9", "backtoback": "3dd59f_9dd3fadab2da4bdd8e9da26553a246cd",
    "women": "3dd59f_a175d669dceb431793ecde2c8ae56f76", "fifth": "3dd59f_a359d6743e624e7a9a93a9fb730f6f17",
    "bwwed2": "3dd59f_a44b279700ca47448ebde1f464b7c1e4", "pha": "3dd59f_b1d5de5064c14fcd8d5b12591cf6ddc7",
    "bwcouple": "3dd59f_ba37c65e41f240a4a2b0fd9af27f2888", "weddingstrip": "3dd59f_c51715bc9fc94371b28bcea57bb477e8",
    "phone": "3dd59f_ccaf9b4a096c45e1a2894a183ef5956c", "sneaker": "3dd59f_d565e5d3b99843b1884f6df401746a60",
    "peace": "3dd59f_d61e9784b76f4bf6a6159f6b6b49534a", "bwstrip": "3dd59f_f699485c11164688b1d1ce5c65cd2b27",
    "bwfather": "3dd59f_f95d0d32ea87441eb10e60b915338360", "keychain": "3dd59f_fee1303eeef44b97b157ee9e96ba0bcd",
    "360wed": "3dd59f_216167993a36467d8073693f1f4fd9d8", "360-wedding": "home_video_360_rooftop", "360rooftop": "home_video_360_rooftop",
    "360couple": "3dd59f_57907876a9c146cab882884cbee93736", "roamer": "home_video_roamer", "360sparkle": "3dd59f_5e04b7f8af33499c94885c95f31b7589",
    "summer": "3dd59f_88862c392713480ab415608a1a95f7c3", "digital-video": "3dd59f_88862c392713480ab415608a1a95f7c3",
    "glam-bw": "3dd59f_6eb7f85052f4461ca68811d3519de337",
}
GALLERY_ALL = ["georgia", "coaster", "treat", "bwwed", "princess", "weddingstrip", "changemakers", "bday2", "ringlight", "sneaker",
               "santa", "bwwed2", "mother", "women", "reunion", "pha", "loveletter", "bdayfalcon", "barmitzvah", "backtoback",
               "waymo", "bwfather", "family-gold", "cards", "keychain", "treat2", "coaster2", "bwcouple", "bwstrip", "besties",
               "fifth", "peace", "360formal", "illus", "ai-illus", "mancards", "purple", "phone"]
GALLERY_VIDEOS = ["360rooftop", "360wed", "360couple", "summer", "roamer", "360sparkle"]
GALLERY_FIRST = 24

BOOTHS = [("print-photo-booth-1", "Print photo booth rental in Atlanta", "Print booth"),
          ("digital-photo-booth", "Digital photo booth rental in Atlanta", "Digital booth"),
          ("360-photo-booth", "360 photo booth rental in Atlanta", "360 booth"),
          ("glam-photo-booth", "Glam black and white photo booth in Atlanta", "Glam B&W booth"),
          ("roamer-photo-booth", "Roamer photo booth in Atlanta", "Roamer booth"),
          ("scribble-photo-booth", "Scribble photo booth in Atlanta", "Scribble booth"),
          ("ai-photo-booth", "AI photo booth rental in Atlanta", "AI booth")]
EVENTS = [("wedding-photo-booth", "Wedding photo booth rental in Atlanta", "Weddings"),
          ("corporate-photo-booth", "Corporate photo booth rental in Atlanta", "Corporate events"),
          ("private-events", "Private event photo booth rental in Atlanta", "Private events"),
          ("photo-booth-add-ons", "Photo booth add-ons in Atlanta", "Add-ons")]
CITIES = [("atlanta", "Atlanta"), ("smyrna", "Smyrna"), ("marietta", "Marietta"), ("sandy-springs", "Sandy Springs"),
          ("roswell", "Roswell"), ("alpharetta", "Alpharetta"), ("cumming", "Cumming")]
CITY_NAME = dict(CITIES)
PHOTO = ("event-photographer", "Event photographer in Atlanta, GA", "Photography")
ANCHOR = {s: t for s, t, _ in BOOTHS + EVENTS}
ANCHOR.update({PHOTO[0]: PHOTO[1], "photo-booth-rental": "Photo booth rental in Atlanta", "gallery": "Photo booth gallery from Atlanta events",
               "locations": "Photo booth rental locations near Atlanta", "contact": "Contact Big Bang Fotos in Atlanta",
               "get-a-quote": "Get a photo booth quote in Atlanta", "about": "About Big Bang Fotos", "faq": "Photo booth rental FAQ"})
for k, n in CITIES:
    ANCHOR["locations_%s-ga" % k] = "Photo booth rental in %s, GA" % n


def esc(s):
    return H.escape(s or "", quote=True)


def load(name):
    data = json.load(open(os.path.join(CONTENT, name + ".json"), encoding="utf-8"))
    # Approved SEO title/description changes (Agency SEO). Kept apart from _seo.json so regenerating content keeps them.
    overrides = os.path.join(CONTENT, "_seo_overrides.json")
    if name == "_seo" and os.path.exists(overrides):
        for slug, fields in json.load(open(overrides, encoding="utf-8")).items():
            if slug in data:
                data[slug].update(fields)
    return data


MEDIA, ALT, SEO, LOCAL = load("_media"), load("_alt"), load("_seo"), load("_local")
REVIEWS = load("_reviews")
PAGES = {f[:-5]: load(f[:-5]) for f in sorted(os.listdir(CONTENT)) if f.endswith(".json") and not f.startswith("_")}
PAGES["home"] = load("home") if os.path.exists(os.path.join(CONTENT, "home.json")) else {"type": "home"}


def path_of(slug):
    return "" if slug == "home" else slug.replace("_", "/") + "/"


def mid(a):
    return ALIAS.get(a, a)


class Ctx:
    def __init__(self, slug):
        self.slug = slug
        self.depth = 0 if slug == "home" else slug.count("_") + 1
        self.pre = "../" * self.depth
        self.videos = 0
        self.faqs = []

    def url(self, slug, anchor=""):
        return (self.pre + path_of(slug) if slug != self.slug else "") + anchor or "./"

    def asset(self, p):
        return self.pre + p


def media(alias, ctx, cls="frame--natural", eager=False, zoom=False, play=True, still=False):
    key = mid(alias)
    m = MEDIA[key]
    alt = ALT[key]
    if still and m["kind"] == "video":  # inside a link: a still of the video, so a click goes to the page instead of playing
        return '<figure class="frame %s"><img src="%s" width="%d" height="%d" alt="%s" loading="lazy" decoding="async"></figure>' % (cls, ctx.asset(m["poster"]), m["w"], m["h"], esc(alt))
    if m["kind"] == "image":
        attrs = 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"'
        img = '<img src="%s" width="%d" height="%d" alt="%s" %s>' % (ctx.asset(m["src"]), m["w"], m["h"], esc(alt), attrs)
        if zoom:
            img = '<button type="button" data-zoom aria-label="Enlarge photo">%s</button>' % img
        return '<figure class="frame %s">%s</figure>' % (cls, img)
    ctx.videos += 1
    pattr = "poster" if ctx.videos <= 4 else "data-poster"
    return ('<figure class="frame %s"><video playsinline preload="none" %s="%s" width="%d" height="%d" aria-label="%s">'
            '<source src="%s" type="video/mp4"></video><button type="button" class="frame-play" aria-label="Play video"><span></span></button></figure>'
            % (cls, pattr, ctx.asset(m["poster"]), m["w"], m["h"], esc(alt), ctx.asset(m["src"])))


def paras(items):
    return '<div class="prose">%s</div>' % "".join("<p>%s</p>" % esc(p) for p in items) if items else ""


def link_cards(items, ctx):
    lis = []
    for slug, text, desc in items:
        lis.append('<li><a href="%s"><strong>%s</strong>%s</a></li>' % (ctx.url(slug), esc(text), "<span>%s</span>" % esc(desc) if desc else ""))
    return '<ul class="linklist">%s</ul>' % "".join(lis)


def info_cards(items):
    return '<div class="cards">%s</div>' % "".join('<div class="card"><h3>%s</h3><p>%s</p></div>' % (esc(h), esc(p)) for h, p in items)


def faq_html(items, ctx):
    out = []
    for q, a in items:
        ctx.faqs.append((q, a))
        out.append('<details><summary>%s</summary><div class="prose"><p>%s</p></div></details>' % (esc(q), esc(a)))
    return '<div class="faq">%s</div>' % "".join(out)


def band(inner, tone=""):
    return '<section class="band%s"><div class="wrap stack">%s</div></section>' % (" band--" + tone if tone else "", inner)


def bands_html(bands, ctx, start_tone=0):
    out = []
    for i, b in enumerate(bands):
        inner = '<h2 class="h2">%s</h2>' % esc(b["h"]) + paras(b.get("p"))
        if b.get("cards"):
            inner += info_cards(b["cards"])
        if b.get("links"):
            inner += link_cards(b["links"], ctx)
        out.append(band(inner, "cream" if (i + start_tone) % 2 else ""))
    return "".join(out)


# --------------------------------------------------------------------------- reviews
def pick_reviews(slug, n=3):
    if not REVIEWS:
        return []
    return random.Random(slug).sample(REVIEWS, min(n, len(REVIEWS)))


def review_links():
    return ('<div class="btns"><a class="btn" href="%s" rel="noopener">Read all reviews on Google</a>'
            '<a class="btn btn--red" href="%s" rel="noopener">Write a Google review</a></div>' % (esc(BIZ["gbp_reviews"]), esc(BIZ["review"])))


def reviews_band(ctx, n=3, tone="cream"):
    rating = ('<div class="rating"><div class="rating-num">%s</div><div><div class="stars" aria-label="%s out of 5 stars">★★★★★</div>'
              '<p><strong>%s reviews on Google</strong> for Big Bang Fotos in Atlanta.</p></div></div>' % (BIZ["rating"], BIZ["rating"], BIZ["reviews"]))
    cards = ""
    picked = pick_reviews(ctx.slug, n)
    if picked:
        cards = '<div class="reviews">%s</div>' % "".join(
            '<figure class="card" style="margin:0"><div class="stars" aria-label="%d out of 5 stars">%s</div><blockquote class="quote">%s</blockquote>'
            '<figcaption class="who">%s · Google</figcaption></figure>' % (r["stars"], "★" * r["stars"], esc(r["text"]), esc(r["name"])) for r in picked)
    return band('<p class="eyebrow">Google reviews</p><h2 class="h2">What Atlanta hosts say about Big Bang Fotos</h2>%s%s%s'
                % (rating, cards, review_links()), tone)


# --------------------------------------------------------------------------- chrome
STAR = '<svg viewBox="0 0 100 100" aria-hidden="true"><path d="M50 2 58 38 94 30 66 54 90 82 56 66 50 98 44 66 10 82 34 54 6 30 42 38Z"/></svg>'


def header_html(ctx):
    booth_items = "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t, _ in BOOTHS)
    event_items = "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t, _ in EVENTS)
    city_items = '<li><a href="%s">All service areas</a></li>' % ctx.url("locations")
    mobile = ('<a href="%s">Home</a><a href="%s">Photo booth rental</a><div class="sub">%s</div><a href="%s">Events</a><div class="sub">%s</div>'
              '<a href="%s">Event photographer</a><a href="%s">Locations</a><a href="%s">Gallery</a><a href="%s">About</a><a href="%s">FAQ</a><a href="%s">Contact</a><a href="%s">Get a quote</a>'
              % (ctx.url("home"), ctx.url("photo-booth-rental"), "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(n)) for s, _, n in BOOTHS),
                 ctx.url("private-events"), "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(n)) for s, _, n in EVENTS),
                 ctx.url(PHOTO[0]), ctx.url("locations"), ctx.url("gallery"), ctx.url("about"), ctx.url("faq"), ctx.url("contact"), ctx.url("get-a-quote")))
    return ('<a class="skip" href="#main">Skip to content</a>'
            '<div class="topbar">Atlanta, GA · Weddings · Corporate · Brand activations · <a href="tel:%s">%s</a></div>'
            '<header class="site-header"><div class="wrap head"><a class="logo" href="%s" aria-label="Big Bang Fotos home">'
            '%s<span>Big Bang Fotos</span></a>'
            '<nav class="nav" aria-label="Main"><div class="dd"><button type="button" aria-expanded="false">Photo booths ▾</button><ul>'
            '<li><a href="%s">All photo booth rentals</a></li>%s</ul></div>'
            '<div class="dd"><button type="button" aria-expanded="false">Events ▾</button><ul>%s</ul></div>'
            '<a href="%s">Photography</a><a href="%s">Locations</a><a href="%s">Gallery</a><a href="%s">About</a><a href="%s">FAQ</a><a href="%s">Contact</a>'
            '<a class="cta" href="%s">Get a quote</a></nav>'
            '<button type="button" class="menu-btn" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></div></header>'
            '<div class="mobile-nav" id="mobile-nav"><button type="button" class="menu-btn" data-menu aria-expanded="false">Close</button>%s</div>'
            % (BIZ["tel"], BIZ["phone"], ctx.url("home"), STAR, ctx.url("photo-booth-rental"), booth_items, event_items,
               ctx.url(PHOTO[0]), ctx.url("locations"), ctx.url("gallery"), ctx.url("about"), ctx.url("faq"), ctx.url("contact"), ctx.url("get-a-quote"), mobile))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))
    addr = "%s, %s, %s %s" % (BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"])
    return ('<footer class="site-footer"><div class="wrap"><div class="foot-grid"><div class="foot-brand">'
            '<a class="logo" href="%s">%s<span>Big Bang Fotos</span></a><address><span>%s</span><a href="tel:%s">%s</a><a href="mailto:%s">%s</a>'
            '<span>Hours: %s</span></address>'
            '<ul style="margin-top:14px"><li><a href="%s" rel="noopener">Find us on Google</a></li><li><a href="%s" rel="noopener">Google reviews</a></li>'
            '<li><a href="%s" rel="noopener">Write a Google review</a></li><li><a href="%s" rel="noopener">Instagram @bigbangfotosatl</a></li></ul></div>'
            '%s%s%s</div><div class="foot-bottom">© 2026 Big Bang Fotos · %s · Photo booth rental in Atlanta, Smyrna and the north metro.</div></div></footer>'
            % (ctx.url("home"), STAR, esc(addr), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["hours"],
               esc(BIZ["gbp"]), esc(BIZ["gbp_reviews"]), esc(BIZ["review"]), esc(BIZ["instagram"]),
               col("Photo booths", [(s, t) for s, t, _ in BOOTHS]),
               col("Events & more", [(s, n) for s, _, n in EVENTS] + [PHOTO[0:1] + ("Event photographer",), ("gallery", "Gallery"), ("about", "About us"), ("faq", "FAQ"), ("contact", "Contact"), ("get-a-quote", "Get a quote")]),
               col("Service areas", [("locations_%s-ga" % k, n + ", GA") for k, n in CITIES]), esc(addr)))


def form_html(ctx):
    return ('<section class="band band--ink band--gold" id="quote"><div class="wrap split"><div class="stack"><p class="eyebrow">Check prices &amp; availability</p>'
            '<h2 class="h2">Reserve your date</h2>'
            '<p>Tell us the date, the place and the kind of event. Rentals start at $175 per hour, and we reply with a quote for your date.</p>'
            '<ul class="checks"><li>Select your experience</li><li>Complete the booking form</li><li>Sign the contract</li><li>Pay the retainer</li></ul>'
            '<p>Prefer to talk? Call <a href="tel:%s"><strong>%s</strong></a> or email <a href="mailto:%s">%s</a>.</p></div>'
            '<form class="form" data-quote="%s" data-lead-endpoint="%s" method="post" aria-label="Photo booth quote request">'
            '<label>Name<input name="name" required autocomplete="name"></label><label>Phone<input type="tel" name="phone" required autocomplete="tel"></label>'
            '<label>Email<input type="email" name="email" autocomplete="email"></label><label>Event date<input type="date" name="event_date"></label>'
            '<label>Event type<select name="event_type"><option value="">Choose one</option><option>Wedding</option><option>Corporate event</option><option>Birthday</option><option>School event</option><option>Other</option></select></label>'
            '<label>Guest count<input name="guests" inputmode="numeric"></label>'
            '<label class="full">Venue or city<input name="venue"></label>'
            '<label class="full">Booth<select name="service"><option value="">Not sure yet, recommend one</option>%s</select></label>'
            '<label class="full">Anything else we should know?<textarea name="message" rows="3"></textarea></label>'
            '<label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
            '<button class="btn btn--red full" type="submit">Check my date</button><p class="form-msg full" role="status" aria-live="polite"></p></form></div></section>'
            % (BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], EMAIL, esc(LEAD_ENDPOINT),
               "".join("<option>%s</option>" % esc(short) for _, _, short in BOOTHS)))


# --------------------------------------------------------------------------- structured data
def jsonld(ctx, extra):
    lb = {"@context": "https://schema.org", "@type": "LocalBusiness", "@id": ORIGIN + "/#business", "name": BIZ["name"],
          "url": ORIGIN + "/", "telephone": BIZ["tel"], "email": BIZ["email"], "priceRange": "From $175 per hour",
          "image": ORIGIN + "/" + MEDIA[mid("logo")]["src"], "logo": ORIGIN + "/" + MEDIA[mid("logo")]["src"],
          "description": "Photo booth rental in Atlanta, GA: print, digital, 360, AI, glam, roamer and scribble photo booths.",
          "address": {"@type": "PostalAddress", "streetAddress": BIZ["street"], "addressLocality": BIZ["city"],
                      "addressRegion": BIZ["region"], "postalCode": BIZ["zip"], "addressCountry": "US"},
          "geo": {"@type": "GeoCoordinates", "latitude": BIZ["lat"], "longitude": BIZ["lng"]},
          "openingHoursSpecification": [{"@type": "OpeningHoursSpecification", "dayOfWeek": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"],
                                         "opens": "07:00", "closes": "02:00"}],
          "hasMap": BIZ["gbp"], "sameAs": [BIZ["gbp"], BIZ["instagram"]],
          "areaServed": [{"@type": "City", "name": n + ", GA"} for _, n in CITIES]}
    blocks = [lb] + extra
    if ctx.slug != "home":
        trail = [("Home", ORIGIN + "/")]
        parts = ctx.slug.split("_")
        if len(parts) > 1:
            trail.append(("Locations", ORIGIN + "/locations/"))
        trail.append((SEO[ctx.slug]["h1"], ORIGIN + "/" + path_of(ctx.slug)))
        blocks.append({"@context": "https://schema.org", "@type": "BreadcrumbList",
                       "itemListElement": [{"@type": "ListItem", "position": i + 1, "name": n, "item": u} for i, (n, u) in enumerate(trail)]})
    if ctx.faqs:
        blocks.append({"@context": "https://schema.org", "@type": "FAQPage",
                       "mainEntity": [{"@type": "Question", "name": q, "acceptedAnswer": {"@type": "Answer", "text": a}} for q, a in ctx.faqs]})
    return "".join('<script type="application/ld+json">%s</script>' % json.dumps(b, ensure_ascii=False) for b in blocks)


def photo_ld(slug):
    s = SEO[slug]
    return [{"@context": "https://schema.org", "@type": "Service", "name": s["h1"], "serviceType": "Event photography",
             "description": s["description"], "url": ORIGIN + "/" + path_of(slug),
             "provider": {"@type": "LocalBusiness", "@id": ORIGIN + "/#business", "name": BIZ["name"]},
             "areaServed": {"@type": "State", "name": "Georgia"}}]


def service_ld(slug):
    s = SEO[slug]
    return [{"@context": "https://schema.org", "@type": "Service", "name": s["h1"], "serviceType": "Photo booth rental",
             "description": s["description"], "url": ORIGIN + "/" + path_of(slug),
             "provider": {"@type": "LocalBusiness", "@id": ORIGIN + "/#business", "name": BIZ["name"]},
             "areaServed": {"@type": "State", "name": "Georgia"}, "offers": {"@type": "Offer", "priceSpecification": {"@type": "UnitPriceSpecification", "price": "175", "priceCurrency": "USD", "unitText": "HOUR", "description": "Starting price per hour"}}}]


def page_html(ctx, body, extra=None, noindex=False):
    s = SEO[ctx.slug]
    canon = ORIGIN + "/" + path_of(ctx.slug)
    og_img = ORIGIN + "/" + MEDIA[mid("logo")]["src"]
    head = ('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">'
            '<meta property="og:type" content="website"><meta property="og:site_name" content="Big Bang Fotos"><meta property="og:title" content="%s">'
            '<meta property="og:description" content="%s"><meta property="og:url" content="%s"><meta property="og:image" content="%s">'
            '<meta name="twitter:card" content="summary"><meta name="theme-color" content="#f6efe2">'
            '<link rel="icon" href="%sassets/favicon.svg" type="image/svg+xml">'
            '<link rel="preload" href="%sassets/fonts/playfair-500.woff2" as="font" type="font/woff2" crossorigin>'
            '<link rel="preload" href="%sassets/fonts/lato-400.woff2" as="font" type="font/woff2" crossorigin>'
            '<link rel="stylesheet" href="%sassets/css/site.css">%s</head>'
            % (esc(s["title"]), esc(s["description"]), canon, esc(s["title"]), esc(s["description"]), canon, og_img,
               ctx.pre, ctx.pre, ctx.pre, ctx.pre, jsonld(ctx, extra or [])))
    return head + "<body>" + header_html(ctx) + '<main id="main">' + body + "</main>" + footer_html(ctx) + '<script src="%sassets/js/site.js" defer></script></body></html>' % ctx.pre


def write(slug, html):
    d = os.path.join(OUT, path_of(slug))
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "index.html"), "w", encoding="utf-8") as f:
        f.write(html)


def crumbs(ctx):
    parts = ['<a href="%s">Home</a>' % ctx.url("home")]
    if "_" in ctx.slug:
        parts.append('<a href="%s">Locations</a>' % ctx.url("locations"))
    parts.append(esc(SEO[ctx.slug]["h1"]))
    return '<nav class="crumbs" aria-label="Breadcrumb">%s</nav>' % " › ".join(parts)


def hero_html(ctx, p, buttons=True):
    s = SEO[ctx.slug]
    btn = ('<div class="btns"><a class="btn btn--solid" href="#quote">Check your date</a><a class="btn" href="tel:%s">Call %s</a></div>' % (BIZ["tel"], BIZ["phone"])) if buttons else ""
    med = '<div class="hero-media">%s</div>' % media(p["hero"], ctx, "frame--natural", eager=True) if p.get("hero") else ""
    return ('<section class="hero"><div class="wrap hero-in">%s<p class="eyebrow">%s</p><h1 class="page-h1">%s</h1><p class="lede">%s</p>%s%s</div></section>'
            % (crumbs(ctx), esc(s["sub"]), esc(s["h1"]), esc(p.get("lead", "")), btn, med))


def gallery_strip(aliases, ctx, title="From real events"):
    items = "".join(media(a, ctx, "frame--3x4", zoom=True) for a in aliases if MEDIA[mid(a)]["kind"] == "image")
    if not items:
        return ""
    return band('<h2 class="h2">%s</h2><div class="strip">%s</div><div class="btns"><a class="btn" href="%s">%s</a></div>'
                % (title, items, ctx.url("gallery"), esc(ANCHOR["gallery"])), "")


def mini_faq(ctx, p):
    if not p.get("faq"):
        return ""
    return band('<h2 class="h2">Questions about this booth</h2>' + faq_html(p["faq"], ctx), "cream")


# --------------------------------------------------------------------------- pages
HOME_FAQ = [
    ("How do I book a photo booth with Big Bang Fotos?", "Booking takes four steps: select your experience, complete the booking form, sign the contract and pay the retainer. Use the quote form on this page or call (404) 918-1205 and we will check your date."),
    ("How much does a photo booth rental cost?", "Photo booth rentals start at $175 per hour. The final price depends on the booth, the hours and the add-ons you choose, so send us your date and location for a quote."),
    ("Which photo booths do you offer?", "We offer print, digital, 360, AI, glam black and white, roamer and scribble experiences, plus event photography, a keychain station and a trading card experience."),
    ("Do you offer unlimited prints?", "Yes. The print photo booth gives guests unlimited prints throughout the booked service period, according to your package terms."),
    ("How far do you travel?", "We are based in Atlanta and travel up to 75 miles for events. If your venue is farther away, ask us and we will tell you what is possible."),
    ("Is an attendant included?", "Yes. A professional attendant runs your booth and helps guests. Extra attendants are available as an add-on."),
]


def build_home():
    ctx = Ctx("home")
    hero = ('<section class="hero"><div class="wrap hero-in"><h1 class="eyebrow">Photo Booth Rental in Atlanta, GA &amp; North Metro</h1>'
            '<p class="display">You\u2019re the star.<br><em>We\u2019re the sidekick.</em></p>'
            '<p class="lede">The premier photo booth experience: unlimited printing, black and white glam filters, premium backdrops and custom branding, for events that deserve the spotlight.</p>'
            '<div class="btns"><a class="btn btn--solid" href="#quote">Check availability</a><a class="btn" href="#booths">Explore booths</a></div></div></section>')
    trio = '<section class="wrap trio">%s%s</section>' % (media("backtoback", ctx, "", eager=True), media("peace", ctx, "", eager=True))
    strip = '<section class="strip-band"><span>Unlimited printing</span><i>✦</i><span>Black &amp; white glam</span><i>✦</i><span>Premium backdrops</span><i>✦</i><span>Custom branding</span></section>'
    intro = band('<p class="eyebrow">Big moments. Beautifully captured.</p><h2 class="h2">Atlanta\'s photo booth for events guests talk about</h2>'
                 + paras(["Big Bang Fotos provides stylish, interactive and customizable photo booth rental in Atlanta, GA and the north metro, from Smyrna and Marietta to Sandy Springs, Roswell, Alpharetta and Cumming. Our booths combine studio-quality photos, custom photo designs and premium backdrops to bring your vision, and your brand, to life.",
                          "Choose a print booth for keepsakes, a digital booth for instant sharing, a 360 booth for slow-motion video, or a glam, AI or roaming experience. A professional attendant runs every booth, and rentals start at $175 per hour."]), "")
    picks = [("print-photo-booth-1", "family-gold", "Print booth", "Custom photo designs and unlimited prints guests take home."),
             ("digital-photo-booth", "ringlight", "Digital booth", "Photo moments with instant digital sharing."),
             ("roamer-photo-booth", "roamer", "Roamer booth", "Candid photos brought directly to your guests."),
             ("glam-photo-booth", "bwwed", "Glam black and white", "Black and white glam photos with the look of a red carpet."),
             ("360-photo-booth", "360rooftop", "360 booth", "Slow-motion videos that spin around your guests."),
             ("ai-photo-booth", "ai-illus", "AI booth", "Imaginative photo transformations.")]
    tiles = '<div class="tiles">%s</div>' % "".join(
        '<a class="tile" href="%s" title="%s">%s<h3>%s</h3><p>%s</p></a>' % (ctx.url(sl), esc(ANCHOR[sl]), media(m, ctx, "frame--3x4 frame--fit" if m == "bwwed" else "frame--3x4", still=True), esc(n), esc(d)) for sl, m, n, d in picks)
    collection = '<section class="band" id="booths"><div class="wrap stack"><p class="eyebrow">The experience your guests will love</p><h2 class="h2">Choose your photo booth</h2>%s</div></section>' % tiles
    extras = band(info_cards([("Event photography", "Capture the people, energy and standout moments that make your event yours."), ("Keychain station", "Turn event photos into a keepsake guests can carry everywhere."), ("Trading card experience", "Put your guests in the spotlight with personalized trading cards worth keeping.")])
                  + '<div class="btns"><a class="btn" href="%s">%s</a></div>' % (ctx.url("photo-booth-add-ons"), esc(ANCHOR["photo-booth-add-ons"])), "cream")
    avail = ('<section class="band band--ink"><div class="wrap callout"><div class="stack"><p class="eyebrow">Book early</p><h2 class="h2">Dates fill up fast</h2></div><a class="btn btn--red" href="#quote">Check your date</a></div></section>')
    included = band('<p class="eyebrow">Included with every booking</p><h2 class="h2">Everything for a great photo moment</h2>' + info_cards([
        ("Professional attendant", "Your booth is run by a person who helps guests and keeps the line moving."),
        ("Custom photo designs", "Overlays, strips and layouts with your names, dates, logo and colors."),
        ("Premium backdrops", "Backdrops chosen to match your event, from gold sequins to clean white."),
        ("Instant sharing", "Guests get their photos and videos digitally, right away."),
        ("Studio-quality photos", "Premium lighting so every guest looks their best.")]), "")
    why = band('<p class="eyebrow">Why choose Big Bang Fotos</p><h2 class="h2">You\'re the star. We\'re the sidekick.</h2><ul class="checks">'
               '<li>We design the experience around your event, not the other way around.</li>'
               '<li>Every booth has a professional attendant, so you can enjoy your event.</li>'
               '<li>Seven experiences in one place: print, digital, 360, AI, glam, roamer and scribble.</li>'
               '<li>Clear booking: select, complete the form, sign the contract and pay the retainer.</li></ul>', "ink")
    occ = '<section class="band band--cream" id="weddings"><div class="wrap split"><div class="stack"><p class="eyebrow">Every occasion</p><h2 class="h2">Custom designs and keepsakes for every guest</h2>%s<ul class="checks cols2">%s</ul><a class="btn btn--solid" href="%s">%s</a></div>%s</div></section>' % (
        paras(["Weddings, corporate events, brand activations, birthdays, school events and reunions all get a booth designed for them. Build your perfect add-on list:"]),
        "".join("<li>%s</li>" % esc(x) for x in ["Additional event hours", "Unlimited prints", "Custom booth wrap", "Extra attendants", "Roaming photo booth", "Green screen", "Animated overlays", "Branded props", "Same-day gallery", "Social sharing hub"]),
        ctx.url("wedding-photo-booth"), esc(ANCHOR["wedding-photo-booth"]), media("weddingstrip", ctx, "frame--natural"))
    occ += band('<p class="eyebrow">Corporate</p><h2 class="h2">Turn your event into an experience</h2>' + info_cards([("Trade show &amp; conference".replace("&amp;", "&"), "Draw a crowd with branded photos and instant sharing."), ("Corporate party &amp; holiday".replace("&amp;", "&"), "Give coworkers a fun, shareable moment."), ("Brand activation", "Put your logo on every photo and video guests share.")])
                + link_cards([(s_, ANCHOR[s_], "") for s_ in ("corporate-photo-booth", "private-events", "photo-booth-rental")], ctx), "ink")
    steps = band('<p class="eyebrow">How booking works</p><h2 class="h2">Four steps to your date</h2><div class="steps">%s</div>' % "".join(
        '<div class="step"><b>0%d</b><div>%s</div></div>' % (i + 1, t) for i, t in enumerate(["Select your experience", "Complete the booking form", "Sign the contract", "Pay the retainer"])), "")
    trusted = band('<p class="eyebrow">Trusted by</p><div class="names">%s</div>' % "".join("<span>%s</span>" % n for n in ["Six Flags Over Georgia", "MARTA", "Waymo", "Georgia Tech", "Nagarro", "Footlocker Atlanta", "Grady Hospital", "Home Chef"]), "cream")
    gal = gallery_strip(["georgia", "bwwed", "treat", "sneaker", "princess", "changemakers"], ctx, "See it in action")
    fresh = band('<p class="eyebrow">Fresh from recent events</p><h2 class="h2">Real guests, real photo booth moments</h2>'
                 + '<div class="gallery">%s</div>' % "".join(media(v, ctx) for v in (
                     "home_video_swoop", "home_shehni_50th_photo_strip", "home_video_reunion", "home_ai_watercolor_five_women", "home_video_dfcs", "home_video_nike_green_wall", "home_video_one_word")), "ink")
    rev = reviews_band(ctx, 3, "cream")
    loc = band('<p class="eyebrow">Service area</p><h2 class="h2">Atlanta, and wherever the party is</h2>' + paras(["We are based in Atlanta, at 650 Ponce De Leon Ave NE, and travel up to 75 miles for your event. Find your city below."]) +
               '<div class="chips">%s</div>' % "".join('<a href="%s">Photo booth rental in %s, GA</a>' % (ctx.url("locations_%s-ga" % k), n) for k, n in CITIES), "")
    faq = band('<p class="eyebrow">Frequently asked questions</p><h2 class="h2">Photo booth rental questions</h2>' + faq_html(HOME_FAQ, ctx), "cream")
    write("home", page_html(ctx, hero + trio + strip + intro + collection + extras + avail + included + why + occ + steps + trusted + gal + fresh + rev + loc + faq + form_html(ctx)))


def build_service(slug):
    p = PAGES[slug]
    ctx = Ctx(slug)
    body = hero_html(ctx, p) + bands_html(p["bands"], ctx)
    if p.get("gallery"):
        body += gallery_strip(p["gallery"], ctx)
        vids = [a for a in p["gallery"] if MEDIA[mid(a)]["kind"] == "video"]
        if vids:
            body += band('<h2 class="h2">Watch it in action</h2><div class="videos">%s</div>' % "".join(media(a, ctx) for a in vids), "cream")
    for i, grp in enumerate(p.get("photos", [])):
        body += band('<h2 class="h2">%s</h2><div class="gallery">%s</div>' % (esc(grp["h"]), "".join(media("evphoto_%02d" % n, ctx, "frame--natural", zoom=True) for n in grp["items"])), "ink" if i % 2 == 0 else "cream")
    if p["type"] in ("booth", "event", "photo"):
        body += reviews_band(ctx, 2, "")
    body += mini_faq(ctx, p)
    body += form_html(ctx)
    write(slug, page_html(ctx, body, photo_ld(slug) if p["type"] == "photo" else service_ld(slug) if p["type"] in ("booth", "event") else []))


def build_quote():
    slug = "get-a-quote"
    p = PAGES[slug]
    ctx = Ctx(slug)
    body = hero_html(ctx, p) + bands_html(p["bands"], ctx) + mini_faq(ctx, p) + form_html(ctx)
    write(slug, page_html(ctx, body))


def build_contact():
    slug = "contact"
    p = PAGES[slug]
    ctx = Ctx(slug)
    addr = "%s, %s, %s %s" % (BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"])
    info = band('<div class="split"><div class="stack"><h2 class="h2">Big Bang Fotos</h2><address style="font-style:normal"><p><strong>Address:</strong> %s</p>'
                '<p><strong>Phone:</strong> <a href="tel:%s">%s</a></p><p><strong>Email:</strong> <a href="mailto:%s">%s</a></p><p><strong>Hours:</strong> %s</p></address>'
                '<div class="btns"><a class="btn" href="%s" rel="noopener">Find us on Google</a><a class="btn" href="%s" rel="noopener">Google reviews</a>'
                '<a class="btn btn--red" href="%s" rel="noopener">Write a Google review</a></div></div>'
                '<div class="map"><iframe title="Big Bang Fotos on Google Maps" src="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div></div>'
                % (esc(addr), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["hours"], esc(BIZ["gbp"]), esc(BIZ["gbp_reviews"]), esc(BIZ["review"]), esc(BIZ["map_embed"])), "")
    area = band('<h2 class="h2">Service area</h2>' + paras(["Big Bang Fotos is based in Atlanta and travels up to 75 miles for photo booth rentals. We serve Atlanta, Smyrna, Marietta, Sandy Springs, Roswell, Alpharetta, Cumming and the cities around them."]) +
                link_cards([("locations_%s-ga" % k, "Photo booth rental in %s, GA" % n, "") for k, n in CITIES], ctx), "cream")
    write(slug, page_html(ctx, hero_html(ctx, p) + info + area + form_html(ctx)))


def build_gallery():
    slug = "gallery"
    p = PAGES[slug]
    ctx = Ctx(slug)
    vids = '<div class="videos">%s</div>' % "".join(media(a, ctx) for a in GALLERY_VIDEOS)
    figs = [media(a, ctx, "frame--natural", zoom=True) for a in GALLERY_ALL]
    shown = "".join(figs[:GALLERY_FIRST]) + "".join(re.sub(r"^<figure ", "<figure hidden data-more ", f) for f in figs[GALLERY_FIRST:])
    more = ('<div class="btns" style="justify-content:center;margin-top:28px"><button type="button" class="btn" data-show-more>Show %d more</button></div>' % (len(figs) - GALLERY_FIRST))
    body = (hero_html(ctx, p, buttons=False) + band('<h2 class="h2">Videos</h2>%s<h2 class="h2">Photo prints and strips</h2><div><div class="gallery">%s</div>%s</div>' % (vids, shown, more), "")
            + band('<h2 class="h2">Want your event here?</h2><div class="btns"><a class="btn btn--red" href="#quote">Check your date</a><a class="btn" href="%s">%s</a></div>' % (ctx.url("photo-booth-rental"), esc(ANCHOR["photo-booth-rental"])), "cream")
            + form_html(ctx))
    write(slug, page_html(ctx, body))


def build_hub():
    slug = "locations"
    p = PAGES[slug]
    ctx = Ctx(slug)
    cards = '<div class="cards">%s</div>' % "".join(
        '<div class="card"><h3>%s, GA</h3><p>%s</p><a class="btn btn--sm" href="%s">%s</a></div>'
        % (esc(n), esc(SEO["locations_%s-ga" % k]["description"]), ctx.url("locations_%s-ga" % k), esc(ANCHOR["locations_%s-ga" % k])) for k, n in CITIES)
    body = (hero_html(ctx, p) + band('<h2 class="h2">Photo booth rental across Atlanta and the north metro</h2>' + paras([
        "Big Bang Fotos is based in Atlanta, at 650 Ponce De Leon Ave NE, and brings print, digital, 360, AI, glam, roamer and scribble photo booths to events up to 75 miles away. Our priority service areas start at Atlanta and Smyrna and run north through Marietta, Sandy Springs, Roswell, Alpharetta and Cumming.",
        "Each city page below lists what we book most there, real event spaces and local vendors we suggest, and a map from our Atlanta address. We also serve Decatur, Stone Mountain, Jonesboro and the areas between, so ask us about your venue even if it is not listed."]) + cards, "")
        + '<section class="band band--cream"><div class="wrap stack"><h2 class="h2">Find us on the map</h2><div class="map"><iframe title="Big Bang Fotos on Google Maps" src="%s" loading="lazy"></iframe></div></div></section>' % esc(BIZ["map_embed"])
        + mini_faq(ctx, p) + form_html(ctx))
    write(slug, page_html(ctx, body))


def build_city(slug):
    p = PAGES[slug]
    ctx = Ctx(slug)
    k, name = p["cslug"], p["city"]
    loc = LOCAL["cities"][k]
    intro = band('<h2 class="h2">Photo booths for %s events</h2>%s%s' % (esc(name), paras(p["intro"]), paras([p["types"]] + ([p["plan"]] if p.get("plan") else []))), "")
    cards = '<div class="cards">%s</div>' % "".join(
        '<div class="card">%s<h3>%s</h3><p>%s</p><a class="btn btn--sm" href="%s">%s</a></div>'
        % (media(m, ctx, "frame--4x3"), esc(n), esc(d), ctx.url(s), esc(ANCHOR[s]))
        for s, m, n, d in [("print-photo-booth-1", "family-gold", "Print booth", "Unlimited prints and custom photo strips."),
                           ("360-photo-booth", "360formal", "360 booth", "Slow-motion videos with music and lighting."),
                           ("glam-photo-booth", "bwwed", "Glam black and white", "Red carpet portraits in black and white."),
                           ("digital-photo-booth", "ringlight", "Digital booth", "Photos, GIFs and Boomerangs shared instantly.")])
    booths = band('<h2 class="h2">Booths we bring to %s</h2>%s' % (esc(name), cards), "cream")
    vv = lambda title, items: '<h3 class="h3">%s</h3><ul class="venues">%s</ul>' % (title, "".join('<li><strong>%s</strong><span>%s</span></li>' % (esc(n), esc(d)) for n, d, _ in items))
    venues = band('<h2 class="h2">Venues &amp; vendors we recommend in %s</h2>%s%s'
                  '<p class="note">Independent businesses we suggest for planning an event in %s. We are not affiliated with them, and we have not necessarily worked at every venue listed. '
                  'Details come from public listings checked on %s; please confirm availability, capacity and prices with each business.</p>'
                  % (esc(name), vv("Venues", loc["venues"]), vv("Vendors", loc["vendors"]), esc(name), esc(LOCAL["checked"])), "")
    rev = reviews_band(ctx, 3, "cream")
    if k == "atlanta":
        src = BIZ["map_embed"]
    else:
        src = "https://maps.google.com/maps?saddr=%s&daddr=%s&output=embed" % ("650+Ponce+De+Leon+Ave+NE,+Atlanta,+GA+30308", name.replace(" ", "+") + ",+GA")
    mp = band('<h2 class="h2">%s</h2><div class="map"><iframe title="%s" src="%s" loading="lazy"></iframe></div>'
              % (esc("Find us on the map" if k == "atlanta" else "From our Atlanta address to %s" % name), esc("Map of Big Bang Fotos" if k == "atlanta" else "Route from Big Bang Fotos to %s, GA" % name), esc(src)), "")
    near = band('<h2 class="h2">%s and nearby areas</h2>%s' % (esc(name), paras(["Planning an event near %s? We also bring our booths to these cities." % name]) +
                link_cards([("locations_%s-ga" % n, ANCHOR["locations_%s-ga" % n], "") for n in p["near"]], ctx)), "cream")
    faq_items = [("Do you travel to %s?" % name, "Yes. We are based in Atlanta and travel up to 75 miles for events, including %s." % name),
                 ("How much is a photo booth rental in %s?" % name, "Rentals start at $175 per hour. Send us your date and venue in %s and we will quote the booth, hours and add-ons together." % name)]
    faq = band('<h2 class="h2">%s photo booth questions</h2>%s' % (esc(name), faq_html(faq_items, ctx)), "")
    write(slug, page_html(ctx, hero_html(ctx, p) + intro + booths + venues + rev + mp + near + faq + form_html(ctx), service_ld(slug)))


def build_404():
    ctx = Ctx("home")
    ctx.slug = "404"
    ctx.pre = "/"
    SEO["404"] = {"title": "Page not found | Big Bang Fotos", "description": "This page could not be found. Visit the Big Bang Fotos home page for Atlanta photo booth rentals.", "h1": "Page not found", "sub": "Error 404"}
    body = ('<section class="hero"><div class="wrap hero-in"><p class="eyebrow">Error 404</p><h1 class="page-h1">Page not found</h1>'
            '<p class="lede">That page moved or never existed. Try the photo booth rentals, the gallery or our quote form.</p>'
            '<div class="btns"><a class="btn btn--solid" href="/">Big Bang Fotos home</a><a class="btn" href="/photo-booth-rental/">Photo booth rental in Atlanta</a><a class="btn" href="/get-a-quote/">Get a quote</a></div>'
            '<div class="hero-media">%s</div></div></section>' % media("ringlight", ctx, "frame--natural", eager=True))
    html = page_html(ctx, body)
    html = re.sub(r'<link rel="canonical"[^>]*>', "", html)
    html = re.sub(r'<meta property="og:url"[^>]*>', "", html)
    html = html.replace('<meta name="viewport"', '<meta name="robots" content="noindex"><meta name="viewport"', 1)
    with open(os.path.join(OUT, "404.html"), "w", encoding="utf-8") as f:
        f.write(html)


def main():
    with open(os.path.join(OUT, "assets", "favicon.svg"), "w") as f:
        f.write('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#000"/>'
                '<path d="M50 2 58 38 94 30 66 54 90 82 56 66 50 98 44 66 10 82 34 54 6 30 42 38Z" fill="#d4af5a"/></svg>')
    build_home()
    for slug, p in PAGES.items():
        if slug == "home":
            continue
        {"gallery": lambda: build_gallery(), "contact": lambda: build_contact(), "quote": lambda: build_quote(),
         "hub": lambda: build_hub(), "city": lambda: build_city(slug)}.get(p["type"], lambda: build_service(slug))()
    with open(os.path.join(OUT, "sitemap.xml"), "w") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
                % "".join("  <url><loc>%s/%s</loc></url>\n" % (ORIGIN, path_of(s)) for s in sorted(PAGES)))
    with open(os.path.join(OUT, "robots.txt"), "w") as f:
        f.write("User-agent: *\nAllow: /\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    build_404()
    print("built", len(PAGES), "pages")


if __name__ == "__main__":
    main()
