#!/usr/bin/env python3
"""Build the DJ Kue Events static site from content/*.json.

Usage: python3 -I tools/build.py            (run from sites/djkue)

content/<slug>.json (written by tools/make_content.py) + _seo.json + _reviews.json + _local.json + _alt.json
+ _media.json  ->  site/**/index.html, sitemap.xml, robots.txt, 404.html.
Look: the Claude Design mockup (red, black and white; Barlow Condensed italic; slanted shapes).
Structure: the same page set and home-page modules as sites/maephotobooth.
"""
import html as H
import json
import os
import random
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://dj-kue.com"

# Name, phone and email as on dj-kue.com. The Google Business Profile could not be opened without a login while building
# (see SEO-AUDIT.md "needs the owner"), so the profile name, address, hours, rating and place ID are still to be confirmed.
BIZ = {
    "name": "DJ Kue Events", "short": "DJ Kue", "phone": "352-573-9572", "tel": "+13525739572", "email": "events@dj-kue.com",
    "city": "Tampa", "region": "FL", "state": "Florida",
    "hours": "Call or message us for availability",
    "gbp": "https://www.google.com/maps/search/?api=1&query=DJ+Kue+Events+Tampa+FL",
    "map_embed": "https://maps.google.com/maps?q=DJ+Kue+Events,+Tampa,+FL&output=embed",
    "instagram": "https://www.instagram.com/DjKueEvents", "tiktok": "https://www.tiktok.com/@Djkue12",
    "pinterest": "https://www.pinterest.com/Djkueprosound", "songs": "https://www.djintelligence.com/charts/",
}


def load(n):
    data = json.load(open(os.path.join(CONTENT, n + ".json"), encoding="utf-8"))
    # Approved SEO title/description changes (Agency SEO). Kept apart from _seo.json so regenerating content keeps them.
    overrides = os.path.join(CONTENT, "_seo_overrides.json")
    if n == "_seo" and os.path.exists(overrides):
        for slug, fields in json.load(open(overrides, encoding="utf-8")).items():
            if slug in data:
                data[slug].update(fields)
    return data


MEDIA, ALT, SEO, REVIEWS, LOCAL = load("_media"), load("_alt"), load("_seo"), load("_reviews"), load("_local")
PAGES = {f[:-5]: load(f[:-5]) for f in sorted(os.listdir(CONTENT)) if f.endswith(".json") and not f.startswith("_")}
SITE_KEY = os.path.basename(ROOT)
_leads = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENDPOINT = (_leads["endpoint"] + SITE_KEY) if SITE_KEY in _leads.get("sites", {}) else ""

SERVICES = [("dj-services", "DJ Services", "A variety of music every guest will enjoy."),
            ("mc-services", "MC Services", "Announcements and timing that keep the night moving."),
            ("photo-booth-rental", "Photo Booth Rental", "Instant prints and fun props."),
            ("uplighting", "Uplighting", "Color for the walls to match your theme."),
            ("lighting-decor", "Lighting Décor", "Lighting that shapes the room."),
            ("sparklers", "Cold Spark Sparklers", "Cold sparks for entrances and exits."),
            ("live-musicians", "Live Musicians", "Live music added to the set."),
            ("la-hora-loca", "La Hora Loca", "The Crazy Hour with costumes and props.")]
EVENTS = [("events_wedding-dj", "Wedding DJ in Tampa, FL"), ("events_quinceanera-dj", "Quinceañera DJ in Tampa, FL"),
          ("events_birthday-party-dj", "Birthday Party DJ in Tampa, FL"), ("events_graduation-party-dj", "Graduation Party DJ in Tampa, FL"),
          ("events_sweet-16-dj", "Sweet 16 DJ in Tampa, FL"), ("events_corporate-dj", "Corporate Event DJ in Tampa, FL")]
CITIES = [("tampa-fl", "Tampa"), ("st-petersburg-fl", "St. Petersburg"), ("clearwater-fl", "Clearwater"),
          ("brandon-fl", "Brandon"), ("spring-hill-fl", "Spring Hill")]
LOCATIONS = [("locations_" + s, "DJ, MC & photo booth in %s, FL" % n) for s, n in CITIES]
CITY_NAME = {"locations_" + s: n for s, n in CITIES}
SERVICE_SLUGS = {s for s, _, _ in SERVICES}
NAMES = dict([(s, t) for s, t, _ in SERVICES] + EVENTS + LOCATIONS +
             [("services", "Services"), ("events", "Events"), ("locations", "Locations"), ("about", "About DJ Kue Events"),
              ("additional-services", "DJ packages and additional services"), ("testimonial", "Client testimonials"),
              ("dj-kue-events", "Past events"), ("gallery", "Photo gallery"), ("contact", "Contact DJ Kue Events"), ("home", "Home")])
SECTION = {"events": ("events", "Events"), "locations": ("locations", "Locations")}

EMOJI = re.compile("[\U0001F000-\U0001FFFF☀-➿⬀-⯿️]+")


def esc(s):
    return H.escape(s or "", quote=True)


NAME_RE = re.compile(r"(?<![-/\w.])d[ij][ ]?kue\b(?![-/.]\w)(\s+events)?", re.I)


def norm_name(text):
    """One spelling of the name everywhere (customer quotes are left as written)."""
    def fix(m):
        return BIZ["name"] if m.group(1) else BIZ["short"]
    parts = re.split(r"(<blockquote.*?</blockquote>)", text, flags=re.S)
    return "".join(p if p.startswith("<blockquote") else NAME_RE.sub(fix, p) for p in parts)


def path_of(slug):
    return "" if slug == "home" else slug.replace("_", "/") + "/"


class Ctx:
    def __init__(self, slug):
        self.slug = slug
        self.depth = 0 if slug in ("home", "404") else slug.count("_") + 1
        self.pre = "../" * self.depth
        self.faqs = []

    def url(self, slug, anchor=""):
        if slug == self.slug and not anchor:
            return "./"
        return (self.pre + path_of(slug) if slug != self.slug else "") + anchor or "./"

    def asset(self, p):
        return self.pre + p


def img(key, ctx, cls="", eager=False, zoom=False, sizes=""):
    m = MEDIA[key]
    alt = ALT[key]
    attrs = 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"'
    t = '<img src="%s" width="%d" height="%d" alt="%s" %s>' % (ctx.asset(m["src"]), m["w"], m["h"], esc(alt), attrs)
    if zoom:
        t = '<button type="button" data-zoom aria-label="Enlarge photo">%s</button>' % t
    return '<figure class="frame %s">%s</figure>' % (cls, t)


# ------------------------------------------------------------------ reviews
def pick_reviews(slug, topic="", n=3):
    """A seeded mix of the testimonials; a topic page leads with a matching one."""
    rng = random.Random(slug)
    lead = [r for r in REVIEWS if topic and r["topic"] == topic][:1]
    rest = [r for r in REVIEWS if r not in lead]
    return lead + rng.sample(rest, n - len(lead))


def review_cards(rs):
    return '<div class="reviews">%s</div>' % "".join(
        '<figure class="card quote-card"><blockquote class="quote">%s</blockquote><figcaption class="who">%s · client testimonial</figcaption></figure>'
        % (esc(r["text"]), esc(r["name"])) for r in rs)


def reviews_band(ctx, tone, topic=""):
    return ('<section class="band%s"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">What clients wrote</p>'
            '<h2 class="h2">Kind words from DJ Kue clients</h2></div><div class="btns"><a class="btn btn--sm" href="%s">All client testimonials</a>'
            '<a class="btn btn--sm" href="%s" rel="noopener">Find us on Google</a></div></div>%s</div></section>'
            % (" band--alt" if tone else "", ctx.url("testimonial"), esc(BIZ["gbp"]), review_cards(pick_reviews(ctx.slug, topic))))


def faq_band(ctx, items, tone):
    out = []
    for it in items:
        ctx.faqs.append(it)
        out.append("<details><summary>%s</summary><div class=\"prose\"><p>%s</p></div></details>" % (esc(it["q"]), esc(it["a"])))
    return ('<section class="band%s"><div class="wrap split"><div class="split-head"><p class="eyebrow">Questions</p><h2 class="h2">Frequently asked questions</h2></div>'
            '<div class="split-body faq">%s</div></div></section>' % (" band--alt" if tone else "", "".join(out)))


# ------------------------------------------------------------------ chrome
def nav_html(ctx):
    def dd(label, items):
        links = "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items)
        return '<div class="dd"><button type="button" aria-expanded="false">%s</button><div class="dd-menu">%s</div></div>' % (label, links)
    svc = [(s, t) for s, t, _ in SERVICES] + [("additional-services", "DJ Packages"), ("services", "All Services")]
    primary = ('<a href="%s">Home</a><a href="%s">About</a>%s%s%s<a href="%s">Reviews</a>'
               % (ctx.url("home"), ctx.url("about"), dd("Services", svc), dd("Events", EVENTS + [("events", "All Events")]),
                  dd("Locations", [(s, "DJ in %s, FL" % CITY_NAME[s]) for s, _ in LOCATIONS] + [("locations", "All Locations")]), ctx.url("testimonial")))
    groups = [("Services", svc), ("Events", EVENTS + [("events", "All Events")]),
              ("Locations", [(s, "DJ in %s, FL" % CITY_NAME[s]) for s, _ in LOCATIONS] + [("locations", "All Locations")]),
              ("Company", [("home", "Home"), ("about", "About"), ("testimonial", "Reviews"), ("gallery", "Gallery"), ("contact", "Contact")])]
    mobile = "".join("<h2>%s</h2>%s" % (g, "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items)) for g, items in groups)
    return ('<header class="site-header"><a class="logo" href="%s" aria-label="%s home"><img src="%s" width="170" height="66" alt="%s logo"></a>'
            '<nav class="nav" aria-label="Primary">%s<a class="btn btn--dark btn--sm" href="#book">Book now</a></nav>'
            '<button type="button" class="menu-toggle" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></header>'
            '<nav class="mobile-nav" id="mobile-nav" aria-label="Mobile"><button type="button" class="menu-toggle close" data-menu aria-expanded="false">Close</button>%s'
            '<a class="btn btn--solid" href="#book" data-menu>Book now</a></nav>'
            % (ctx.url("home"), esc(BIZ["name"]), ctx.asset("assets/logo.png"), esc(BIZ["name"]), primary, mobile))


def book_html(ctx):
    opts = "".join("<option>%s</option>" % o for o in ["DJ and MC", "Photo booth", "Uplighting or lighting décor", "Sparklers", "Live musicians", "La Hora Loca"])
    return ('<section class="book" id="book"><div class="wrap book-grid"><div><h2 class="display display--sm">Lock in your date</h2>'
            '<p class="lead">Call or message us for availability. Se habla español.</p></div>'
            '<div><p class="phone"><a href="tel:%s">%s</a></p><p class="mail"><a href="mailto:%s">%s</a></p>'
            '<form class="form" data-quote="%s" data-lead-endpoint="%s" method="post">'
            '<label>Name<input name="name" autocomplete="name" required></label>'
            '<label>Phone<input name="phone" type="tel" autocomplete="tel" required></label>'
            '<label>Email<input name="email" type="email" autocomplete="email"></label>'
            '<label>Event date<input name="event_date" type="date"></label>'
            '<label>Event type<select name="event_type"><option value="">Choose one</option><option>Wedding</option><option>Quinceañera</option>'
            '<option>Birthday</option><option>Corporate event</option><option>School dance or prom</option><option>Other</option></select></label>'
            '<label>Guest count<input name="guests" inputmode="numeric"></label>'
            '<label class="full">Venue or city<input name="venue"></label>'
            '<label class="full">What do you need<select name="service"><option value="">Not sure yet, recommend something</option>%s</select></label>'
            '<label class="full">Tell us about your event<textarea name="message" rows="3"></textarea></label>'
            '<label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
            '<div class="btns full"><button class="btn btn--dark" type="submit">Request a quote</button></div>'
            '<p class="form-msg full" role="status" aria-live="polite"></p></form></div></div></section>'
            % (BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["email"], esc(LEAD_ENDPOINT), opts))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))
    return ('<footer class="site-footer"><div class="foot-grid"><div class="foot-brand"><a href="%s" aria-label="%s home"><img src="%s" width="200" height="77" alt="%s logo" loading="lazy"></a>'
            '<p>%s: DJ, MC, photo booth and lighting for weddings and events in %s, %s, since 1993.</p>'
            '<ul><li><a href="tel:%s">%s</a></li><li><a href="mailto:%s">%s</a></li><li>%s, %s</li><li>Hours: %s</li>'
            '<li><a href="%s" rel="noopener">Find us on Google</a> · <a href="%s" rel="noopener">Google reviews</a></li>'
            '<li><a href="%s" rel="noopener">Instagram</a> · <a href="%s" rel="noopener">TikTok</a> · <a href="%s" rel="noopener">Pinterest</a></li></ul></div>'
            '%s%s%s</div><div class="foot-bottom"><span>%s · %s, %s · %s</span><span>© 2026 %s. Se habla español.</span></div></footer>'
            % (ctx.url("home"), esc(BIZ["name"]), ctx.asset("assets/logo.png"), esc(BIZ["name"]), esc(BIZ["name"]), BIZ["city"], BIZ["state"],
               BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["city"], BIZ["state"], BIZ["hours"], esc(BIZ["gbp"]), esc(BIZ["gbp"]),
               BIZ["instagram"], BIZ["tiktok"], BIZ["pinterest"],
               col("Services", [(s, t) for s, t, _ in SERVICES] + [("additional-services", "DJ packages")]), col("Events", EVENTS),
               col("Locations", [(s, "DJ in %s, FL" % CITY_NAME[s]) for s, _ in LOCATIONS] + [("about", "About us"), ("testimonial", "Client testimonials"), ("gallery", "Gallery"), ("contact", "Contact us")]),
               esc(BIZ["name"]), BIZ["city"], BIZ["region"], BIZ["phone"], esc(BIZ["name"])))


LB_ID = ORIGIN + "/#localbusiness"
FIRST_IMG = MEDIA["9A9468D2-D2BA-459A-974E-E01D34F9FFE9.jpeg"]["src"]
LOCAL_BUSINESS = {
    "@context": "https://schema.org", "@type": "LocalBusiness", "@id": LB_ID, "name": BIZ["name"], "url": ORIGIN + "/",
    "telephone": "+1-352-573-9572", "email": BIZ["email"], "logo": ORIGIN + "/assets/logo.png", "image": ORIGIN + "/" + FIRST_IMG,
    "description": "DJ, MC, photo booth, uplighting and lighting décor for weddings and events in Tampa, Florida, since 1993.",
    "address": {"@type": "PostalAddress", "addressLocality": BIZ["city"], "addressRegion": BIZ["region"], "addressCountry": "US"},
    "hasMap": BIZ["gbp"], "areaServed": [{"@type": "City", "name": n + ", FL"} for _, n in CITIES],
    "sameAs": [BIZ["instagram"], BIZ["tiktok"], BIZ["pinterest"], BIZ["gbp"]], "knowsLanguage": ["en", "es"],
}


def crumb_trail(ctx):
    if ctx.slug in ("home", "404"):
        return [("Home", "home")]
    trail = [("Home", "home")]
    top = ctx.slug.split("_")[0]
    if ctx.slug in SERVICE_SLUGS:
        trail.append(("Services", "services"))
    elif "_" in ctx.slug and top in SECTION:
        trail.append((SECTION[top][1], SECTION[top][0]))
    trail.append((NAMES.get(ctx.slug, ctx.slug), ctx.slug))
    return trail


def crumbs(ctx):
    parts = ['<a href="%s">%s</a>' % (ctx.url(s), esc(n)) for n, s in crumb_trail(ctx)[:-1]]
    return '<nav class="crumbs" aria-label="Breadcrumb">%s</nav>' % '<span aria-hidden="true">/</span>'.join(parts)


def document(ctx, body, ld_extra=(), og=None):
    seo = SEO.get(ctx.slug) or SEO["home"]
    title, desc = norm_name(seo["title"]), norm_name(seo["description"])
    canonical = ORIGIN + "/" + path_of(ctx.slug)
    ld = [LOCAL_BUSINESS] + list(ld_extra)
    trail = crumb_trail(ctx)
    if len(trail) > 1:
        ld.append({"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [
            {"@type": "ListItem", "position": i + 1, "name": n, "item": ORIGIN + "/" + path_of(s)} for i, (n, s) in enumerate(trail)]})
    if ctx.faqs:
        ld.append({"@context": "https://schema.org", "@type": "FAQPage", "mainEntity": [
            {"@type": "Question", "name": f["q"], "acceptedAnswer": {"@type": "Answer", "text": f["a"]}} for f in ctx.faqs]})
    og = ORIGIN + "/" + (MEDIA[og]["src"] if og else FIRST_IMG)
    doc = ('<!doctype html>\n<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
           '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">'
           '<meta property="og:type" content="website"><meta property="og:site_name" content="%s"><meta property="og:title" content="%s">'
           '<meta property="og:description" content="%s"><meta property="og:url" content="%s"><meta property="og:image" content="%s">'
           '<meta name="theme-color" content="#D10F18"><link rel="icon" href="%s" type="image/svg+xml">'
           '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin><link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'
           '<link rel="stylesheet" href="%s">%s</head><body><a class="skip" href="#main">Skip to content</a>%s<main id="main">%s</main>%s%s'
           '<script src="%s" defer></script></body></html>\n'
           % (esc(title), esc(desc), canonical, esc(BIZ["name"]), esc(title), esc(desc), canonical, og, ctx.asset("assets/favicon.svg"),
              ctx.asset("assets/fonts/barlow-condensed-latin-900-italic.woff2"), ctx.asset("assets/fonts/barlow-latin-400-normal.woff2"), ctx.asset("assets/css/site.css"),
              "".join('<script type="application/ld+json">%s</script>' % json.dumps(x, ensure_ascii=False).replace("</", "<\\/") for x in ld),
              nav_html(ctx), body, book_html(ctx), footer_html(ctx), ctx.asset("assets/js/site.js")))
    return norm_name(doc)


def write(slug, html):
    d = os.path.join(OUT, path_of(slug)) if slug != "404" else OUT
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "404.html" if slug == "404" else "index.html"), "w", encoding="utf-8") as f:
        f.write(html)


# ------------------------------------------------------------------ blocks
def hero(ctx, h1, display, image, btns=True, lead=""):
    b = ('<div class="btns"><a class="btn btn--white" href="#book">Book your event today</a><a class="btn btn--line" href="%s">Our services</a></div>' % ctx.url("services")) if btns else ""
    return ('<section class="hero"><div class="hero-stripes" aria-hidden="true"></div><div class="wrap hero-grid"><div class="hero-copy">%s<h1 class="eyebrow-h1">%s</h1>'
            '<p class="display">%s</p>%s%s</div><div class="hero-photo">%s</div></div></section>'
            % (crumbs(ctx) if ctx.slug != "home" else "", esc(h1), esc(display), '<p class="lead lead--hero">%s</p>' % esc(lead) if lead else "", b,
               img(image, ctx, "frame--slant", eager=True)))


def prose(paras):
    return "".join("<p>%s</p>" % esc(p) for p in paras)


def bullets(items):
    return '<ul class="ticks">%s</ul>' % "".join("<li>%s</li>" % esc(i) for i in items)


def band_html(b, ctx, tone):
    text = "<h2 class=\"h2\">%s</h2>%s%s" % (esc(b["h"]), '<div class="prose">%s</div>' % prose(b["p"]) if b["p"] else "", bullets(b["list"]) if b["list"] else "")
    cls = "band band--dark" if b.get("dark") else ("band band--alt" if tone else "band")
    if b.get("img"):
        return ('<section class="%s"><div class="wrap row%s"><div class="row-media">%s</div><div class="row-text">%s</div></div></section>'
                % (cls, " row--flip" if b.get("flip") else "", img(b["img"], ctx, "frame--slant"), text))
    return '<section class="%s"><div class="wrap stack">%s</div></section>' % (cls, text)


def service_cards(ctx, items, h3=True):
    thumb = {"dj-services": "20191221_200216.jpg", "mc-services": "C1042017-F8CE-44CB-9414-E572FC147EF3.jpeg",
             "photo-booth-rental": "2018-5-12-82141B-1024x683.jpeg", "uplighting": "Blue-Uplights-for-weddings-e1418841134463.jpeg",
             "lighting-decor": "9C7D2C35-8A25-47D4-935F-AC1EC631AFAA.jpeg", "sparklers": "9A9468D2-D2BA-459A-974E-E01D34F9FFE9.jpeg",
             "live-musicians": "FF76ABBA-60F9-4F75-B4AE-169A9EED6882.jpeg", "la-hora-loca": "A758521B-AF1F-4EBB-A40A-32EB87CA4C59.jpeg"}
    return '<div class="cards">%s</div>' % "".join(
        '<div class="card">%s<h3 class="h3">%s</h3>%s<a class="textlink" href="%s">%s in Tampa, FL <span aria-hidden="true">→</span></a></div>'
        % (img(thumb[s], ctx, "frame--4x3"), esc(t), "<p>%s</p>" % esc(d) if d else "", ctx.url(s), esc(t)) for s, t, d in items)


def city_service_band(ctx, city, tone):
    sel = [(a, b, "") for a, b, _ in SERVICES if a in ("dj-services", "mc-services", "photo-booth-rental", "uplighting")]
    return ('<section class="band%s"><div class="wrap stack"><div><p class="eyebrow">What we bring</p><h2 class="h2">Services we bring to %s</h2></div>%s</div></section>'
            % (" band--alt" if tone else "", esc(city), service_cards(ctx, sel)))


def local_band(ctx, slug, city, tone):
    d = LOCAL[slug]
    venues = "".join('<li><span><strong>%s</strong><br><span class="muted">%s</span></span></li>' % (esc(v["name"]), esc(v["note"])) for v in d["venues"])
    vendors = "".join('<li><span><strong>%s</strong> · %s<br><span class="muted">%s</span></span></li>' % (esc(v["name"]), esc(v["kind"]), esc(v["note"])) for v in d["vendors"])
    return ('<section class="band%s"><div class="wrap stack"><div><p class="eyebrow">Local recommendations</p>'
            '<h2 class="h2">Venues &amp; vendors we recommend in %s</h2></div><div class="split"><div class="split-body"><h3 class="h3">%s venues</h3><ul class="ticks">%s</ul></div>'
            '<div class="split-body"><h3 class="h3">%s-area vendors</h3><ul class="ticks">%s</ul>'
            '<p class="muted small">Independent businesses we suggest in %s; we are not affiliated with them. Check availability with each directly.</p></div></div></div></section>'
            % (" band--alt" if tone else "", esc(city), esc(city), venues, esc(city), vendors, esc(city)))


def map_band(ctx, slug, city, near, tone):
    if city == BIZ["city"]:
        src, cap = BIZ["map_embed"], "DJ Kue Events in Tampa, FL on Google Maps"
    else:
        src = "https://maps.google.com/maps?saddr=Tampa,+FL&daddr=%s&output=embed" % (city.replace(" ", "+") + ",+FL")
        cap = "Route from Tampa, FL to %s, FL" % city
    links = "".join('<a href="%s"><span>DJ, MC &amp; photo booth in %s, FL</span><span class="arrow" aria-hidden="true">→</span></a>'
                    % (ctx.url("locations_" + s), CITY_NAME["locations_" + s]) for s in near)
    return ('<section class="band%s"><div class="wrap split"><div class="split-head"><p class="eyebrow">Getting to you</p><h2 class="h2">%s and nearby areas</h2>'
            '<p class="prose">%s is based in Tampa, Florida. <a href="%s" rel="noopener">Find us on Google</a>.</p><div class="linklist">%s'
            '<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div>'
            '<div class="split-body"><figure class="map"><iframe src="%s" title="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe><figcaption>%s</figcaption></figure></div></div></section>'
            % (" band--alt" if tone else "", esc(city), esc(BIZ["name"]), esc(BIZ["gbp"]), links, ctx.url("locations"), esc(src), esc(cap), esc(cap)))


def related_band(ctx, slugs, tone, heading="More from DJ Kue Events"):
    links = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), esc(NAMES[s] if s not in SERVICE_SLUGS else NAMES[s] + " in Tampa, FL")) for s in slugs)
    return '<section class="band%s"><div class="wrap stack"><h2 class="h2">%s</h2><div class="linklist">%s</div></div></section>' % (" band--alt" if tone else "", heading, links)


def service_ld(ctx, name):
    return {"@context": "https://schema.org", "@type": "Service", "name": name, "serviceType": name, "url": ORIGIN + "/" + path_of(ctx.slug),
            "provider": {"@id": LB_ID}, "areaServed": [{"@type": "City", "name": n + ", FL"} for _, n in CITIES]}


# ------------------------------------------------------------------ pages
STORY_PHOTO = {"Amanda & Christian's wedding": "5E087393-2024-4ED8-A606-303DE3D31123.jpeg", "Mr. & Mrs. Mojica": "31492402-1D75-4816-A4A0-995374176669.jpeg",
               "Darling Wedding": "173F215F-AFBF-487A-89E4-02D91936E9B4.jpeg", "Kevin Archie": "IMG_6260.JPG",
               "Surprise Birthday Party": "D3D81CC0-D885-4488-91B0-3D58E3EB2ABC.jpeg", "Graduation Party": "6CFAC7AE-9254-4C7A-B132-FFCAA1FCD009.jpeg",
               "Juliana’s Sweet 16": "FF76ABBA-60F9-4F75-B4AE-169A9EED6882.jpeg"}


def build_page(slug):
    pg = PAGES[slug]
    seo = SEO[slug]
    ctx = Ctx(slug)
    kind = pg["kind"]
    parts = [hero(ctx, seo["h1"], seo["display"], pg["hero"])]
    parts.append('<section class="band"><div class="wrap prose prose--lead">%s</div></section>' % prose(pg["intro"]))
    tone = True
    extra = []
    if kind == "packages":
        cards = "".join('<div class="card pack"><h3 class="h3">%s</h3>%s</div>' % (esc(p["name"]), bullets(p["items"])) for p in pg["packages"])
        parts.append('<section class="band band--alt"><div class="wrap stack"><h2 class="h2">%s</h2><div class="cards cards--3">%s</div></div></section>'
                     % (esc(pg["bands"][0]["h"]), cards))
        pg["bands"] = pg["bands"][1:]
    if kind == "hub" and pg.get("cards") == "services":
        parts.append('<section class="band band--alt"><div class="wrap stack"><h2 class="h2">Our services</h2>%s</div></section>' % service_cards(ctx, SERVICES))
        pg["bands"] = pg["bands"][1:]
    if kind == "hub" and pg.get("cards") == "events":
        thumbs = ["112C3799-DDD4-48A2-B0AA-0FC77C536941.jpeg", "FF76ABBA-60F9-4F75-B4AE-169A9EED6882.jpeg", "D3D81CC0-D885-4488-91B0-3D58E3EB2ABC.jpeg",
                  "6CFAC7AE-9254-4C7A-B132-FFCAA1FCD009.jpeg", "20191116_211149.jpg", "20191221_200216.jpg"]
        cards = "".join('<div class="card">%s<h3 class="h3">%s</h3><a class="textlink" href="%s">%s <span aria-hidden="true">→</span></a></div>'
                        % (img(thumbs[i], ctx, "frame--4x3"), esc(t.replace(" in Tampa, FL", "")), ctx.url(s), esc(t)) for i, (s, t) in enumerate(EVENTS))
        parts.append('<section class="band band--alt"><div class="wrap stack"><h2 class="h2">Choose your event</h2><div class="cards">%s</div></div></section>' % cards)
        pg["bands"] = pg["bands"][1:]
    if kind == "hub" and pg.get("cards") == "cities":
        thumbs = {"tampa-fl": "112C3799-DDD4-48A2-B0AA-0FC77C536941.jpeg", "st-petersburg-fl": "B4465A6F-2DD6-464C-9356-C1374CF83CAC.jpeg",
                  "clearwater-fl": "IMG_6260.JPG", "brandon-fl": "5E087393-2024-4ED8-A606-303DE3D31123.jpeg", "spring-hill-fl": "A758521B-AF1F-4EBB-A40A-32EB87CA4C59.jpeg"}
        cards = "".join('<div class="card">%s<h3 class="h3">%s, FL</h3><a class="textlink" href="%s">DJ, MC &amp; photo booth in %s, FL <span aria-hidden="true">→</span></a></div>'
                        % (img(thumbs[s], ctx, "frame--4x3"), n, ctx.url("locations_" + s), n) for s, n in CITIES)
        parts.append('<section class="band band--alt"><div class="wrap stack"><h2 class="h2">Choose your city</h2><div class="cards">%s</div></div></section>' % cards)
        pg["bands"] = pg["bands"][1:]
    if kind == "reviews":
        parts.append('<section class="band band--alt"><div class="wrap stack"><div class="reviews reviews--all">%s</div></div></section>'
                     % review_cards(REVIEWS)[len('<div class="reviews">'):-len("</div>")])
    if kind == "stories":
        cards = []
        for r in REVIEWS:
            ph = STORY_PHOTO.get(r["name"])
            cards.append('<figure class="card story">%s<blockquote class="quote quote--sm">%s</blockquote><figcaption class="who">%s</figcaption></figure>'
                         % (img(ph, ctx, "frame--4x3") if ph else "", esc(r["text"]), esc(r["name"])))
        parts.append('<section class="band band--alt"><div class="wrap stack"><div class="cards">%s</div></div></section>' % "".join(cards))
    if kind == "gallery":
        keys = [k for k in MEDIA]
        items = [img(k, ctx, "frame--natural", zoom=True) for k in keys]
        more = ""
        if len(items) > 24:
            items = items[:24] + [re.sub(r"^<figure ", "<figure hidden data-more ", h) for h in items[24:]]
            more = '<div class="btns center"><button type="button" class="btn btn--dark" data-show-more>Show %d more</button></div>' % (len(items) - 24)
        parts.append('<section class="band band--alt"><div class="wrap"><div class="gallery">%s</div>%s</div></section>' % ("".join(items), more))
    if kind == "contact":
        parts.append('<section class="band band--alt"><div class="wrap split"><div class="split-head"><h2 class="h2">%s</h2><address class="nap"><strong>%s</strong><br>%s, %s<br>'
                     '<a href="tel:%s">%s</a><br><a href="mailto:%s">%s</a><br>Hours: %s<br><a href="%s" rel="noopener">Find us on Google</a> · '
                     '<a href="%s" rel="noopener">Instagram</a> · <a href="%s" rel="noopener">TikTok</a></address><p class="muted small">Se habla español.</p></div>'
                     '<div class="split-body"><figure class="map"><iframe src="%s" title="DJ Kue Events on Google Maps" loading="lazy"></iframe><figcaption>DJ Kue Events on Google Maps</figcaption></figure></div></div></section>'
                     % ("How to reach us", esc(BIZ["name"]), BIZ["city"], BIZ["state"], BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["hours"], esc(BIZ["gbp"]),
                        BIZ["instagram"], BIZ["tiktok"], esc(BIZ["map_embed"])))
        parts.append(related_band(ctx, [s for s, _ in LOCATIONS] + ["locations"], False, "Where we play"))
    for i, b in enumerate(pg["bands"]):
        if not (b["p"] or b["list"] or b["img"]):
            continue
        parts.append(band_html(b, ctx, i % 2 == 0))
    ld = []
    if kind == "service":
        ld.append(service_ld(ctx, pg["svc"].capitalize() + " in Tampa, FL"))
    if kind == "event":
        ld.append(service_ld(ctx, pg["svc"][0].upper() + pg["svc"][1:] + " in Tampa, FL"))
        parts.append(reviews_band(ctx, True, pg.get("topic", "")))
    if kind == "service":
        parts.append(reviews_band(ctx, True))
    if kind == "city":
        city, key = pg["city"], pg["slug_short"]
        parts.append(city_service_band(ctx, city, True))
        parts.append(local_band(ctx, key, city, False))
        parts.append(reviews_band(ctx, True))
        parts.append(map_band(ctx, slug, city, pg["nearby"], False))
        ld.append(service_ld(ctx, "DJ, MC and photo booth in %s, FL" % city))
    if pg["faq"]:
        parts.append(faq_band(ctx, pg["faq"], kind != "city"))
    if kind == "service":
        parts.append(related_band(ctx, [s for s, _, _ in SERVICES if s != slug][:4] + ["additional-services"], False))
    if kind == "event":
        parts.append(related_band(ctx, [s for s, _ in EVENTS if s != slug][:3] + ["dj-services", "mc-services"], False))
    write(slug, document(ctx, "".join(parts), ld, og=pg["hero"]))


HOME_FAQ = [
    dict(q="How long has DJ Kue Events been in business?", a="Since 1993. We have been spinning Tampa events for decades."),
    dict(q="How many weddings do you play each year?", a="We average about 200 weddings a year, and each of our DJs averages 8 to 10 years of experience at weddings."),
    dict(q="Do you speak Spanish?", a="Sí. Se habla español, so you can plan your event with us in English or Spanish."),
    dict(q="What is included in a DJ package?", a="Every DJ package is a DJ/MC package with up to 5 hours of music, a white DJ booth lit to the color of your choice and dance floor lighting. Silver adds a free monogram, and the Gold Experience adds lit totems with moving heads and 4 hours of photo booth."),
    dict(q="Can I add a photo booth, uplighting or sparklers?", a="Yes. The photo booth and room uplighting are upgrades to any package, and we also offer cold spark sparklers, live musicians and La Hora Loca."),
    dict(q="How do I check my date?", a="Call 352-573-9572, email events@dj-kue.com or send the quote form below. We will reply with availability and a quote."),
]


def build_home():
    ctx = Ctx("home")
    seo = SEO["home"]
    p = []
    p.append(hero(ctx, seo["h1"], seo["display"], "9A9468D2-D2BA-459A-974E-E01D34F9FFE9.jpeg",
                  lead="Tampa's DJ, MC, photo booth and lighting crew. Weddings and corporate events since 1993."))
    p.append('<section class="band"><div class="wrap"><div class="stats"><div><p class="stat">1993</p><p>Spinning Tampa events since</p></div>'
             '<div><p class="stat">200</p><p>Weddings in a typical year</p></div><div><p class="stat">8–10</p><p>Years of wedding experience per DJ</p></div></div>'
             '<div class="prose prose--lead"><p>DJ Kue Events is a Tampa, Florida DJ company with a full event crew behind it. Having an event? Our number one priority is making sure you and all of your guests have a great time. We offer DJ, MC, photo booth, uplighting and many other services for your event. No event is too small or too big, and we can do it all, even corporate events.</p>'
             '<p>Unlike many other DJs, we have top-of-the-line equipment and a cloud library of millions of songs.</p></div></div></section>')
    rows = "".join('<a class="svc-row" href="%s"><span class="svc-name">%s</span><span class="svc-desc">%s</span></a>' % (ctx.url(s), esc(t), esc(d)) for s, t, d in SERVICES)
    p.append('<section class="band"><div class="wrap stack"><h2 class="h2">What we bring</h2><div class="svc-list">%s</div></div></section>' % rows)
    p.append('<section class="band band--alt"><div class="wrap cta-strip"><div><p class="eyebrow">Check your date</p><h2 class="h2">Book ahead for the date you want</h2>'
             '<p class="prose">Weekend dates and graduation season fill first. Call or message us for availability.</p></div><div class="btns">'
             '<a class="btn btn--dark" href="tel:%s">Call %s</a><a class="btn btn--line-dark" href="#book">Request a quote</a></div></div></section>' % (BIZ["tel"], BIZ["phone"]))
    p.append('<section class="band"><div class="wrap stack"><h2 class="h2">Included with every DJ package</h2>%s'
             '<p class="prose">See the Bronze, Silver and Gold Experience packages on our <a href="%s">DJ packages and additional services page</a>.</p></div></section>'
             % (bullets(["Up to 5 hours of music from a DJ/MC", "A white DJ booth, lit to the color of your choice", "Dance floor lighting",
                         "A sound system sized to your package: 2 speakers, enhanced or mega", "A plan built with you, from the first call"]), ctx.url("additional-services")))
    p.append('<section class="band band--dark"><div class="wrap row"><div class="row-media">%s</div><div class="row-text"><p class="eyebrow eyebrow--red">Why couples pick DJ Kue</p>'
             '<h2 class="h2">Experienced DJs. A plan built with you.</h2><div class="prose"><p>Every DJ has 8 to 10 years of wedding experience. You work with them directly on the music and production, and we mix a variety every guest will enjoy.</p>'
             '<p>Your wedding is customized for you. All music and production are catered to what you want. We are owned and operated by DJ Kue Events and have been in business since 1993.</p></div>'
             '<a class="btn btn--white" href="%s">About DJ Kue Events</a></div></div></section>' % (img("3901B9FF-BF6C-4A0B-8D04-5F1B908BC482.jpeg", ctx, "frame--slant"), ctx.url("about")))
    ev = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), esc(t)) for s, t in EVENTS)
    p.append('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Every occasion</p><h2 class="h2">No event too small or too big</h2>'
             '<p class="prose">Weddings, quinceañeras, birthdays, graduations, sweet sixteens and corporate parties all get the same planning and the same equipment.</p></div>'
             '<div class="split-body"><div class="linklist">%s</div></div></div></section>' % ev)
    strip = ["112C3799-DDD4-48A2-B0AA-0FC77C536941.jpeg", "9A9468D2-D2BA-459A-974E-E01D34F9FFE9.jpeg", "A758521B-AF1F-4EBB-A40A-32EB87CA4C59.jpeg", "9C7D2C35-8A25-47D4-935F-AC1EC631AFAA.jpeg"]
    p.append('<section class="band band--alt"><div class="wrap stack"><div class="cta-strip"><h2 class="h2">From our dance floors</h2><a class="btn btn--dark btn--sm" href="%s">See the photo gallery</a></div>'
             '<div class="strip">%s</div></div></section>' % (ctx.url("gallery"), "".join(img(k, ctx, "frame--3x4") for k in strip)))
    p.append(reviews_band(ctx, False))
    cities = "".join('<a href="%s"><span>DJ, MC &amp; photo booth in %s, FL</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url("locations_" + s), n) for s, n in CITIES)
    p.append('<section class="band band--alt"><div class="wrap split"><div class="split-head"><p class="eyebrow">Where we play</p><h2 class="h2">Tampa and the cities around it</h2>'
             '<p class="prose">We are based in Tampa, Florida. See our city pages for local venues and vendors and for how to book.</p></div><div class="split-body"><div class="linklist">%s'
             '<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div></div></section>' % (cities, ctx.url("locations")))
    p.append(faq_band(ctx, HOME_FAQ, False))
    write("home", document(ctx, "".join(p)))


def build_404():
    ctx = Ctx("404")
    ctx.pre = ""
    body = ('<section class="hero"><div class="hero-stripes" aria-hidden="true"></div><div class="wrap"><h1 class="eyebrow-h1">Page not found</h1><p class="display">This track is not in the crate.</p>'
            '<p class="lead lead--hero">The page you wanted has moved or never existed. Head home, or tell us about your event.</p>'
            '<div class="btns"><a class="btn btn--white" href="/">DJ Kue Events home</a><a class="btn btn--line" href="/services/">Our services</a></div></div></section>')
    html = document(ctx, body).replace('<meta name="description"', '<meta name="robots" content="noindex"><meta name="description"', 1)
    # root-relative links: a 404 page is served from any depth
    html = re.sub(r'(href|src)="(?!https?:|mailto:|tel:|#|/)([^"]*)"', lambda m: '%s="/%s"' % (m.group(1), m.group(2).lstrip("./")) if m.group(2) not in ("./", "") else '%s="/"' % m.group(1), html)
    html = html.replace('<link rel="canonical" href="https://dj-kue.com/">', "")
    open(os.path.join(OUT, "404.html"), "w", encoding="utf-8").write(html)


def main():
    SEO["404"] = {"title": "Page not found | DJ Kue Events Tampa", "description": "This page could not be found. Visit the DJ Kue Events home page or our services to plan your Tampa wedding or party.", "h1": "Page not found", "display": ""}
    build_home()
    for slug in PAGES:
        build_page(slug)
    build_404()
    urls = ["home"] + sorted(PAGES)
    with open(os.path.join(OUT, "sitemap.xml"), "w", encoding="utf-8") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
                % "".join("  <url><loc>%s/%s</loc></url>\n" % (ORIGIN, path_of(s)) for s in urls))
    open(os.path.join(OUT, "robots.txt"), "w").write("User-agent: *\nAllow: /\n\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    open(os.path.join(OUT, "assets", "favicon.svg"), "w").write(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="10" fill="#D10F18"/><path d="M10 50 26 14h10L20 50Zm18 0 16-36h10L38 50Z" fill="#fff"/></svg>')
    print("built %d pages" % (len(urls) + 1))


if __name__ == "__main__":
    main()
