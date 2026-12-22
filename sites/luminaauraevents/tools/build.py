#!/usr/bin/env python3
"""Build the Lumina Aura Events static site.

Usage: python3 -I tools/build.py            (run from sites/luminaauraevents)

Reads content/*.json and writes site/**/index.html, sitemap.xml, robots.txt and 404.html.
Same mechanics as sites/maephotobooth: content JSON -> generator -> static site/ -> tools/seo_check.py.
Design: the Claude Design export "Lumina Aura Events, home page" (see site/assets/css/site.css).

Text conventions in content/*.json: [[page-slug|anchor text]] becomes a link to that page.
"""
import html as H
import json
import os
import random
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://luminaauraevents.com"

# Name, phone and rating exactly as on the Google Business Profile (place ID below, read from the profile's
# public map listing on 21 Dec 2026). The profile shows no street address (a service-area business), so the
# site shows Denver, CO only. Hours are not on the profile: see SEO-AUDIT.md (owner question).
PLACE_ID = "ChIJZ6k9aYrLlkAREzmGn4NylmU"
BIZ = {
    "name": "Lumina Aura Events",
    "phone": "(720) 917-8741",
    "tel": "+17209178741",
    "email": "luminauraevents@gmail.com",
    "city": "Denver",
    "region": "CO",
    "gbp": "https://maps.google.com/?cid=7320164153979975955",
    "gbp_reviews": "https://www.google.com/maps/place/?q=place_id:" + PLACE_ID,
    "review": "https://search.google.com/local/writereview?placeid=" + PLACE_ID,
    "map_embed": "https://maps.google.com/maps?q=Lumina+Aura+Events+Denver&output=embed",
    "geo": (39.37, -104.96),     # profile pin, rounded to about 1 km
    "category": "Party equipment rental service",
    "rating": "5.0",
    "reviews": "5",
    "hours": "Events by booking: call or send the quote form to check your date",
}
CITIES = [("denver-co", "Denver"), ("aurora-co", "Aurora"), ("castle-rock-co", "Castle Rock"), ("parker-co", "Parker")]
SERVICES = [("360-video-booth-rental", "360 Video Booth Rental"), ("backdrop-collection", "Ivy Backdrops & Inflatable Booth"),
            ("services", "All Services")]
EVENTS = [("events_wedding-360-video-booth-rental", "Wedding 360 Video Booth"),
          ("events_corporate-360-video-booth-rental", "Corporate Event 360 Video Booth"),
          ("events_party-360-video-booth-rental", "Party 360 Video Booth"), ("events", "All Events")]
COMPANY = [("about", "About Us"), ("gallery", "Gallery"), ("faq", "FAQs"), ("contact", "Contact Us")]
NAV = [("360-video-booth-rental", "360 Booth"), ("backdrop-collection", "Backdrops"), ("events", "Events"),
       ("locations", "Locations"), ("faq", "FAQs")]
SERVICE_PAGES = {"360-video-booth-rental", "backdrop-collection", "services"}
SERVICE_OPTIONS = ["Wedding", "Corporate event", "Party or birthday", "Other"]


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


MEDIA = load("_media")
SEO = load("_seo")
LOCAL = load("_local")
PAGES = {f[:-5]: load(f[:-5]) for f in sorted(os.listdir(CONTENT)) if f.endswith(".json") and not f.startswith("_")}

# Leads: the quote form posts into the business's MotionGrove account (sites/site-leads.json, app/Library/SiteLeads).
SITE_KEY = os.path.basename(ROOT)
_leads = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENDPOINT = (_leads["endpoint"] + SITE_KEY) if SITE_KEY in _leads.get("sites", {}) else ""


def path_of(slug):
    return "" if slug == "home" else slug.replace("_", "/") + "/"


class Ctx:
    def __init__(self, slug):
        self.slug = slug
        self.pre = "../" * (0 if slug == "home" else slug.count("_") + 1)


def url(c, slug):
    return c.pre + path_of(slug) if (c.pre + path_of(slug)) else "./"


def link_text(c, text):
    """[[slug|anchor]] -> <a>"""
    def fix(m):
        slug, label = m.group(1), m.group(2)
        assert slug in PAGES, "unknown page in link: " + slug
        return '<a href="%s">%s</a>' % (url(c, slug), label)
    return re.sub(r"\[\[([^|\]]+)\|([^\]]+)\]\]", fix, text)


def img(c, key, cls="", eager=False, sizes="(min-width: 900px) 480px, 92vw", controls=False):
    """A photo (<img>) or, for videos in content/_media.json, a muted looping <video> with a poster.

    Videos play only while on screen (assets/js/site.js), so nothing but the poster loads at first."""
    m = MEDIA[key]
    pos = ' style="object-position:%s"' % m["pos"] if m.get("pos") else ""
    if m.get("kind") == "video":
        return ('<video%s%s width="%d" height="%d" poster="%s%s" aria-label="%s" muted loop playsinline preload="metadata"%s>'
                '<source src="%s%s" type="video/mp4"></video>' % (
                    ' class="%s"' % cls if cls else "", pos, m["w"], m["h"], c.pre, m["poster"], esc(m["alt"]),
                    " controls" if controls else " data-autoplay", c.pre, m["file"]))
    return '<img src="%s%s" width="%d" height="%d" alt="%s"%s%s%s%s>' % (
        c.pre, m["file"], m["w"], m["h"], esc(m["alt"]), ' class="%s"' % cls if cls else "", pos,
        "" if eager else ' loading="lazy" decoding="async"', ' sizes="%s"' % sizes)


def frame(key):
    """Picture frame for a band: landscape photos keep their whole picture (no arch crop); portrait photos and
    videos get the arch, with the frame's proportions following the media (never narrower than 2:3)."""
    m = MEDIA[key]
    r = m["w"] / m["h"]
    if r >= 1.05 or m.get("rect"):
        return "land", ""
    return "", ' style="--ar:%.3f"' % max(r, 0.68)


def media_figure(c, key, extra=""):
    shape, style = frame(key)
    return '<figure class="pic %s %s"%s>%s<figcaption>%s</figcaption></figure>' % (shape, extra, style, img(c, key), esc(MEDIA[key]["alt"]))


def p_html(c, paras):
    return "".join("<p>%s</p>" % link_text(c, p) for p in paras)


def ticks(c, items):
    return '<ul class="ticks">%s</ul>' % "".join("<li>%s</li>" % link_text(c, i) for i in items) if items else ""


# ----------------------------------------------------------------------- shared parts
LOGO_SVG = ('<svg aria-hidden="true" width="40" height="48" viewBox="0 0 44 52"><g fill="none" stroke-width="2.5">'
            '<path d="M3 50V22a19 19 0 0 1 38 0v28" stroke="#a24a4f"/><path d="M11 50V22a11 11 0 0 1 22 0v28" stroke="#c9a24a"/></g></svg>')


def header(c):
    links = "".join('<a href="%s"%s>%s</a>' % (url(c, s), ' aria-current="page"' if c.slug == s or c.slug.startswith(s + "_") else "", t) for s, t in NAV)
    return ('<a class="skip" href="#main">Skip to content</a>'
            '<div class="bar">Now booking 2027. Limited spots available for popular dates!</div>'
            '<header class="top"><a class="logo" href="%s" aria-label="%s, home">%s<span><b>Lumina Aura</b><small>Events</small></span></a>'
            '<button class="menu-btn" type="button" aria-expanded="false" aria-controls="nav">Menu</button>'
            '<nav class="nav" id="nav" aria-label="Main">%s</nav>'
            '<a class="btn gold sm" href="#quote">Check availability</a></header>'
            % (url(c, "home"), BIZ["name"], LOGO_SVG, links))


def footer(c):
    def col(title, items):
        return "<div><h2>%s</h2><ul>%s</ul></div>" % (title, "".join('<li><a href="%s">%s</a></li>' % (url(c, s), t) for s, t in items))
    cities = [("locations_" + s, n + ", CO") for s, n in CITIES]
    return ('<footer><div class="wrap"><div class="grid">'
            '<div><div class="brand">%(name)s</div><address>%(city)s, %(region)s (service area)<br>'
            '<a href="tel:%(tel)s">%(phone)s</a><br><a href="mailto:%(email)s">%(email)s</a><br>Hours: %(hours)s</address>'
            '<ul style="margin-top:14px"><li><a href="%(gbp)s" rel="noopener">Find us on Google</a></li>'
            '<li><a href="%(gbp_reviews)s" rel="noopener">Google reviews</a></li>'
            '<li><a href="%(review)s" rel="noopener">Write a Google review</a></li></ul></div>%(c1)s%(c2)s%(c3)s%(c4)s'
            '</div><p class="legal">© %(name)s. All rights reserved. Hashtag #LUMINAAURAEVENTS</p></div></footer>'
            % dict(BIZ, c1=col("Services", SERVICES), c2=col("Events", EVENTS), c3=col("Locations", [("locations", "All locations")] + cities), c4=col("Company", COMPANY)))


def quote_section(c):
    opts = "".join("<option>%s</option>" % o for o in SERVICE_OPTIONS)
    return ('<section class="quote" id="quote"><div class="wrap"><div class="q-txt"><h2>Check availability and get a quote</h2>'
            '<p>Tell us your date and the type of event. We will get in touch as soon as possible with a custom quote that covers all of your needs.</p>'
            '<div class="contact-lines"><a href="tel:%(tel)s">%(phone)s</a><br><a href="mailto:%(email)s">%(email)s</a></div></div>'
            '<form class="form" data-quote="%(email)s" data-lead-endpoint="%(ep)s" method="post">'
            '<label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
            '<div class="row"><label>Name<input name="name" required autocomplete="name"></label>'
            '<label>Phone<input name="phone" type="tel" required autocomplete="tel"></label></div>'
            '<div class="row"><label>Email<input name="email" type="email" autocomplete="email"></label>'
            '<label>Event date<input name="event_date" type="date"></label></div>'
            '<label>Event type<select name="service">%(opts)s</select></label>'
            '<button class="btn gold" type="submit">Check availability</button><p class="form-msg" role="status"></p></form></div></section>'
            % dict(BIZ, ep=LEAD_ENDPOINT, opts=opts))


def rating_block(c):
    return ('<div class="rating-wrap"><div class="wrap"><div class="rating"><div class="stars"><span class="gl" aria-hidden="true">★★★★★</span><br>%(rating)s'
            '<small>on Google from %(reviews)s reviews</small></div>'
            '<div class="btns"><a class="btn line sm" href="%(gbp_reviews)s" rel="noopener">Read the Google reviews</a>'
            '<a class="btn sm" href="%(review)s" rel="noopener">Write a Google review</a></div></div></div></div>' % BIZ)


def faq_html(c, faqs, h="Frequently asked questions"):
    items = "".join("<details><summary>%s</summary><p>%s</p></details>" % (esc(q), link_text(c, a)) for q, a in faqs)
    return '<section id="faq"><div class="wrap"><div class="head"><p class="eyebrow">Good to know</p><h2>%s</h2></div><div class="faq">%s</div></div></section>' % (h, items)


def band(c, b):
    tone = b.get("tone", "plain")
    cls = {"blush": "on-blush", "dark": "on-dark", "rose": "on-rose"}.get(tone, "plain")
    txt = ('<div class="txt">%s<h2>%s</h2>%s%s%s%s</div>' % (
        '<p class="eyebrow">%s</p>' % b["eyebrow"] if b.get("eyebrow") else "", b["h"], p_html(c, b.get("p", [])), ticks(c, b.get("ul")),
        '<div class="chips">%s</div>' % "".join("<span>%s</span>" % x for x in b["chips"]) if b.get("chips") else "",
        ('<div class="btns"><a class="btn%s" href="%s">%s</a></div>' % (" gold" if tone == "dark" else "", b["cta"][0] if b["cta"][0].startswith("#") else url(c, b["cta"][0]), b["cta"][1])) if b.get("cta") else ""))
    if b.get("img"):
        pic = media_figure(c, b["img"], "dk" if tone == "dark" else "")
        inner = '<div class="split%s">%s%s</div>' % (" rev" if b.get("rev") else "", pic, txt)
    else:
        inner = '<div style="max-width:900px">%s</div>' % txt
    extra = ""
    if b.get("boxes"):
        extra = '<div class="boxes">%s</div>' % "".join("<div class=\"box\"><h3>%s</h3><p>%s</p></div>" % (x[0], link_text(c, x[1])) for x in b["boxes"])
    return '<section class="%s"><div class="wrap">%s%s</div></section>' % (cls, inner, extra)


def cards_html(c, cards, n=True):
    out = []
    for i, d in enumerate(cards, 1):
        out.append('<div class="card">%s%s<h3>%s</h3><p>%s</p><a class="link" href="%s">%s</a></div>' % (
            img(c, d["img"], sizes="(min-width: 900px) 30vw, 90vw"), '<div class="n">%d</div>' % i if n else "", d["t"], link_text(c, d["d"]),
            url(c, d["href"]), d["anchor"]))
    return '<div class="cards">%s</div>' % "".join(out)


def hero(c, p, seo, badge=True):
    m = p["hero"]
    return ('<section class="hero"><div class="wrap"><div class="hero-copy"><h1 class="eyebrow">%s</h1><p class="slogan">%s</p><p class="lede">%s</p>'
            '<div class="btns"><a class="btn" href="#quote">Check availability</a><a class="btn line" href="tel:%s">Call %s</a></div>'
            '<div class="tag">#LUMINAAURAEVENTS</div></div>'
            '<div class="arch-wrap%s"%s>%s%s</div></div></section>' % (
                esc(seo["h1"]), p["slogan"], link_text(c, p["sub"]), BIZ["tel"], BIZ["phone"],
                " land" if frame(m)[0] else "", frame(m)[1],
                img(c, m, "arch", eager=True, sizes="(min-width: 900px) 460px, 92vw"),
                '<div class="badge" aria-hidden="true">360°<span>VIDEO BOOTH</span></div>' if badge else ""))


def crumbs(c, trail):
    items = [("Home", url(c, "home"))] + [(t, url(c, s) if s else None) for s, t in trail]
    return '<nav class="crumbs" aria-label="Breadcrumb">%s</nav>' % " › ".join('<a href="%s">%s</a>' % (u, t) if u else t for t, u in items)


def trail_for(slug, h1):
    sections = {"events": "Events", "locations": "Locations"}
    sec = slug.split("_")[0]
    return ([(sec, sections[sec])] if "_" in slug else []) + [(None, h1)]


# ----------------------------------------------------------------------- structured data
def jsonld(c, slug, seo, p):
    biz = {
        "@context": "https://schema.org", "@type": "LocalBusiness", "@id": ORIGIN + "/#business", "name": BIZ["name"], "url": ORIGIN + "/",
        "telephone": BIZ["tel"], "email": BIZ["email"], "description": SEO["home"]["desc"],
        "image": ORIGIN + "/" + MEDIA["couple-in-heart-and-guitar-sunglasses-sparkle-backdrop-black-and-white"]["file"],
        "logo": ORIGIN + "/assets/logo.png",
        "address": {"@type": "PostalAddress", "addressLocality": BIZ["city"], "addressRegion": BIZ["region"], "addressCountry": "US"},
        "geo": {"@type": "GeoCoordinates", "latitude": BIZ["geo"][0], "longitude": BIZ["geo"][1]},
        "areaServed": [{"@type": "City", "name": n + ", CO"} for _, n in CITIES],
        "hasMap": BIZ["gbp"], "sameAs": [BIZ["gbp"]],
    }
    out = [biz]
    if slug not in ("home", "404"):
        trail = [("Home", ORIGIN + "/")]
        if "_" in slug:
            sec = slug.split("_")[0]
            trail.append(({"events": "Events", "locations": "Locations"}[sec], ORIGIN + "/" + sec + "/"))
        trail.append((seo["h1"], ORIGIN + "/" + path_of(slug)))
        out.append({"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [
            {"@type": "ListItem", "position": i, "name": n, "item": u} for i, (n, u) in enumerate(trail, 1)]})
    if slug in SERVICE_PAGES or slug.startswith("events_"):
        out.append({"@context": "https://schema.org", "@type": "Service", "name": seo["h1"], "description": seo["desc"],
                    "provider": {"@id": ORIGIN + "/#business"}, "areaServed": {"@type": "City", "name": "Denver, CO"},
                    "url": ORIGIN + "/" + path_of(slug)})
    faqs = p.get("faqs")
    if faqs:
        out.append({"@context": "https://schema.org", "@type": "FAQPage", "mainEntity": [
            {"@type": "Question", "name": q, "acceptedAnswer": {"@type": "Answer", "text": re.sub(r"\[\[[^|]+\|([^\]]+)\]\]", r"\1", a)}} for q, a in faqs]})
    return "".join('<script type="application/ld+json">%s</script>' % json.dumps(o, ensure_ascii=False) for o in out)


def page(c, slug, seo, body, p, noindex=False):
    canon = ORIGIN + "/" + path_of(slug)
    return ('<!DOCTYPE html>\n<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">%s'
            '<meta property="og:type" content="website"><meta property="og:title" content="%s"><meta property="og:description" content="%s">'
            '<meta property="og:url" content="%s"><meta property="og:image" content="%s">'
            '<link rel="icon" href="%sassets/favicon.svg" type="image/svg+xml">'
            '<link rel="preload" href="%sassets/fonts/cormorant-garamond-latin.woff2" as="font" type="font/woff2" crossorigin>'
            '<link rel="preload" href="%sassets/fonts/manrope-latin.woff2" as="font" type="font/woff2" crossorigin>'
            '<link rel="stylesheet" href="%sassets/css/site.css">%s</head><body>%s<main id="main">%s</main>%s<script src="%sassets/js/site.js" defer></script></body></html>\n'
            % (esc(seo["title"]), esc(seo["desc"]), canon, "" if not noindex else '<meta name="robots" content="noindex">', esc(seo["title"]), esc(seo["desc"]), canon,
               ORIGIN + "/" + MEDIA["couple-in-heart-and-guitar-sunglasses-sparkle-backdrop-black-and-white"]["file"], c.pre, c.pre, c.pre, c.pre,
               jsonld(c, slug, seo, p), header(c), body, footer(c), c.pre))


# ----------------------------------------------------------------------- page bodies
def city_extras(c, slug, p):
    city = p["city"]
    loc = LOCAL[slug.split("_")[1]]
    ven = "".join("<li><b>%s</b>%s</li>" % (esc(v[0]), esc(v[1])) for v in loc["venues"])
    ven2 = "".join("<li><b>%s</b>%s</li>" % (esc(v[0]), esc(v[1])) for v in loc["vendors"])
    if city == "Denver":
        mapurl = BIZ["map_embed"]
        mapcap = "Our Google Business Profile listing."
    else:
        mapurl = "https://maps.google.com/maps?saddr=Denver,+CO&daddr=%s,+CO&output=embed" % city.replace(" ", "+")
        mapcap = "The route from Denver to %s." % city
    near = "".join('<a href="%s">%s</a>' % (url(c, "locations_" + s), a) for s, a in
                   [(s, "360 video booth rental in %s, CO" % dict(CITIES)[s]) for s in p["near"]])
    return (
        '<section class="on-blush reco"><div class="wrap"><div class="head"><p class="eyebrow">Local suggestions</p><h2>Venues &amp; vendors we recommend in %s</h2></div>'
        '<div class="cols2"><div><h3>Venues</h3><ul>%s</ul></div><div><h3>Vendors</h3><ul>%s</ul></div></div>'
        '<p class="note">%s</p></div></section>' % (city, ven, ven2, esc(loc["note"]))
        + '<section><div class="wrap"><div class="head"><p class="eyebrow">Find us</p><h2>%s and nearby areas</h2><p>%s</p></div>'
          '<div class="map"><iframe title="Map for %s" src="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div>'
          '<div class="areas">%s</div></div></section>' % (city, mapcap, city, esc(mapurl), near))


def render(slug):
    c = Ctx(slug)
    p = PAGES[slug]
    seo = SEO[slug]
    if slug == "home":
        return page(c, slug, seo, home_body(c, p, seo), p)
    kind = p.get("kind", "plain")
    parts = [crumbs(c, trail_for(slug, seo["h1"]))]
    if kind == "gallery":
        parts.append('<section class="hero"><div class="wrap"><div class="hero-copy"><h1 class="eyebrow">%s</h1><p class="slogan md">%s</p><p class="lede">%s</p></div></div></section>' % (esc(seo["h1"]), p["slogan"], link_text(c, p["sub"])))
        figs = "".join(('<figure>%s</figure>' % img(c, k, controls=True)) if MEDIA[k].get("kind") == "video" else
                       '<figure><button type="button" data-zoom aria-label="Enlarge photo">%s</button></figure>' % img(c, k, sizes="(min-width: 900px) 300px, 45vw") for k in p["images"])
        parts.append('<section><div class="wrap"><div class="gallery">%s</div></div></section>' % figs)
    elif kind == "contact":
        parts.append(hero(c, p, seo, badge=False))
        parts.append('<section class="on-blush"><div class="wrap"><div class="cols2"><div class="txt"><p class="eyebrow">Business details</p><h2>%s</h2>'
                     '<address style="font-style:normal;margin-top:18px;font-size:19px;line-height:1.9">%s<br>%s, %s (service area; events across the Denver metro)<br>'
                     'Phone: <a href="tel:%s">%s</a><br>Email: <a href="mailto:%s">%s</a><br>Hours: %s</address>'
                     '<p><a href="%s" rel="noopener">Find %s on Google</a> · <a href="%s" rel="noopener">Google reviews</a> · <a href="%s" rel="noopener">Write a Google review</a></p></div>'
                     '<div class="map"><iframe title="%s on Google Maps" src="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div></div>'
                     '<div class="areas">%s</div></div></section>' % (
                         "Call, email or send the form", BIZ["name"], BIZ["city"], BIZ["region"], BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["hours"],
                         BIZ["gbp"], BIZ["name"], BIZ["gbp_reviews"], BIZ["review"], BIZ["name"], esc(BIZ["map_embed"]),
                         "".join('<a href="%s">360 video booth rental in %s, CO</a>' % (url(c, "locations_" + s), n) for s, n in CITIES)))
        for b in p.get("bands", []):
            parts.append(band(c, b))
    else:
        parts.append(hero(c, p, seo, badge=kind in ("service",)))
        for i, b in enumerate(p.get("bands", [])):
            parts.append(band(c, b))
            if i == p.get("cards_after") and p.get("cards"):
                parts.append('<section class="on-blush"><div class="wrap"><div class="head"><h2>%s</h2></div>%s</div></section>' % (p["cards_h"], cards_html(c, p["cards"])))
        if p.get("cards") and p.get("cards_after") is None:
            parts.append('<section class="on-blush"><div class="wrap"><div class="head"><h2>%s</h2></div>%s</div></section>' % (p["cards_h"], cards_html(c, p["cards"])))
        if kind in ("service", "event", "city"):
            parts.append(rating_block(c))
        if kind == "city":
            parts.append(city_extras(c, slug, p))
        if p.get("faqs"):
            parts.append(faq_html(c, p["faqs"]))
    parts.append(quote_section(c))
    return page(c, slug, seo, "".join(parts), p)


def home_body(c, p, seo):
    h = [hero(c, p, seo)]
    h.append('<div class="ribbon" aria-label="Events we cover">%s</div>' % '<span class="d">✦</span>'.join("<span>%s</span>" % x for x in p["ribbon"]))
    # introduction
    h.append('<section class="on-blush"><div class="wrap"><div class="split">%s<div class="txt"><p class="eyebrow">%s</p><h2>%s</h2>%s'
             '<div class="chips">%s</div><div class="facts">%s</div></div></div></div></section>' % (
                 media_figure(c, p["intro_img"]), p["intro_eyebrow"], p["intro_h"], p_html(c, p["intro_p"]), "".join("<span>%s</span>" % x for x in p["chips"]),
                 "".join("<div><b>%s</b><span>%s</span></div>" % (a, b) for a, b in p["facts"])))
    # collection: one row per main service
    rows = []
    for i, r in enumerate(p["collection"]):
        rows.append('<div class="split%s" style="margin-top:%s">%s<div class="txt"><p class="eyebrow">%s</p><h3>%s</h3>%s<div class="btns"><a class="link" href="%s">%s</a></div></div></div>' % (
            " rev" if i % 2 else "", "clamp(36px,6vw,72px)" if i else "0", media_figure(c, r["img"]), r["eyebrow"], r["t"], p_html(c, [r["d"]]), url(c, r["href"]), r["anchor"]))
    h.append('<section id="booth"><div class="wrap"><div class="head"><p class="eyebrow">The collection</p><h2>%s</h2></div>%s</div></section>' % (p["collection_h"], "".join(rows)))
    # availability call-out
    h.append('<section class="on-dark"><div class="wrap"><div class="split"><div class="txt"><p class="eyebrow">Book ahead</p><h2>%s</h2>%s<div class="btns"><a class="btn gold" href="#quote">Check availability</a></div></div>'
             '%s</div></div></section>' % (p["avail_h"], p_html(c, p["avail_p"]), media_figure(c, p["avail_img"], "dk")))
    # included
    h.append('<section><div class="wrap"><div class="head"><p class="eyebrow">Included</p><h2>%s</h2><p>%s</p></div><div class="boxes" style="margin-top:0">%s</div></div></section>' % (
        p["included_h"], link_text(c, p["included_p"]), "".join('<div class="box"><h3>%s</h3><p>%s</p></div>' % (t, d) for t, d in p["included"])))
    h[-1] = h[-1].replace('class="boxes"', 'class="plain boxes"').replace("<section>", '<section class="plain">', 1)
    # why choose us
    h.append('<section class="on-blush"><div class="wrap"><div class="head"><h2>%s</h2></div><div class="diff">%s</div></div></section>' % (
        p["why_h"], "".join('<div><div class="num">%d</div><h3>%s</h3><p>%s</p></div>' % (i, t, d) for i, (t, d) in enumerate(p["why"], 1))))
    # occasions
    h.append('<section id="events"><div class="wrap"><div class="head"><p class="eyebrow">Book now</p><h2>%s</h2><p>%s</p></div>%s<div class="areas" style="justify-content:center">%s</div></div></section>' % (
        p["occasions_h"], link_text(c, p["occasions_p"]), cards_html(c, p["cards"]),
        "".join('<a href="%s">%s</a>' % (url(c, s), t) for s, t in p["occasion_links"])))
    # gallery strip
    h.append('<section class="on-blush"><div class="wrap"><div class="head"><p class="eyebrow">Gallery</p><h2>%s</h2></div><div class="gallery strip">%s</div><div class="btns" style="justify-content:center"><a class="btn line" href="%s">See the Lumina Aura Events photo gallery</a></div></div></section>' % (
        p["gallery_h"], "".join('<figure>%s</figure>' % img(c, k, sizes="(min-width: 900px) 300px, 45vw") for k in p["gallery"]), url(c, "gallery")))
    h.append(rating_block(c))
    # locations
    h.append('<section><div class="wrap"><div class="head"><p class="eyebrow">Where we work</p><h2>%s</h2><p>%s</p></div><div class="areas" style="justify-content:center">%s</div></div></section>' % (
        p["locations_h"], link_text(c, p["locations_p"]), "".join('<a href="%s">360 video booth rental in %s, CO</a>' % (url(c, "locations_" + s), n) for s, n in CITIES)))
    h.append(faq_html(c, p["faqs"]))
    h.append(quote_section(c))
    return "".join(h)


def write(rel, text):
    path = os.path.join(OUT, rel)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    open(path, "w", encoding="utf-8").write(text)


def main():
    for slug in PAGES:
        assert slug in SEO, "no SEO entry for " + slug
        write(os.path.join(path_of(slug), "index.html"), render(slug))
    # 404 (root-relative links so it works from any depth)
    c = Ctx("404")
    c.pre = "/"
    body = ('<section class="nf"><div class="wrap"><p class="eyebrow">Page not found</p><h1 class="slogan md" style="font-size:clamp(40px,7vw,84px)">That page is not here, <i>yet.</i></h1>'
            '<p class="lede" style="margin-inline:auto">Try the <a href="/">Lumina Aura Events home page</a>, the <a href="/360-video-booth-rental/">360 video booth rental in Denver</a> or '
            '<a href="/contact/">contact us</a> to check your date.</p></div></section>')
    html = page(c, "404", {"title": "Page not found | Lumina Aura Events", "desc": "This page could not be found. Visit the Lumina Aura Events home page for 360 video booth rental in Denver, CO, or contact us to check your date."}, body, {})
    html = re.sub(r'<link rel="canonical"[^>]*>', '<meta name="robots" content="noindex">', html)
    write("404.html", html)
    urls = [ORIGIN + "/" + path_of(s) for s in PAGES]
    write("sitemap.xml", '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s\n</urlset>\n' % "\n".join("<url><loc>%s</loc></url>" % u for u in sorted(urls)))
    write("robots.txt", "User-agent: *\nAllow: /\n\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    print("built %d pages + 404" % len(PAGES))


if __name__ == "__main__":
    main()
