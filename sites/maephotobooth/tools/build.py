#!/usr/bin/env python3
"""Build the MAE Photo Booths static site in the Midnight glam design.

Usage: python3 -I tools/build.py            (run from sites/maephotobooth)

Reads content/*.json (from tools/extract.py) and content/_media.json (from
tools/media.py) and writes site/**/index.html. Every page keeps the URL it has
on maephotobooth.com, so the site can replace the old one without redirects.

Module order follows kalebhillphotobooth.com: announcement bar, header, hero,
introduction, the booths, an availability call-out, what every package
includes, why us, event types, gallery, reviews, areas served, FAQs, a final
booking call-out and a full footer. Visual language follows the Midnight glam
mockup (see site/assets/css/site.css).
"""
import html as H
import json
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://maephotobooth.com"

BIZ = {
    "name": "MAE Photo Booths LLC",
    "short": "MAE Photo Booths",
    "phone": "(630) 233-4716",
    "tel": "+16302334716",
    "email": "maephotobooths@gmail.com",
    "street": "2106 Kathleen Cir",
    "city": "Montgomery",
    "region": "IL",
    "zip": "60538",
    "map": "https://maps.app.goo.gl/Rz6cUJ8XBsJKDkMe8",
    "facebook": "https://www.facebook.com/p/MAE-Photo-Booths-LLC-61556574276255/",
    "review": "https://admin.trustindex.io/api/googleWriteReview?place-id=ChIJSZfOYx3pDogRy4V4MKdCUXM",
    "rating": "5.0",
    "reviews": "115",
}

BOOTHS = [
    ("mirror-photo-booth-rental", "Mirror Photo Booth Rental"),
    ("360-photo-booth-rental", "360 Photo Booth Rental"),
    ("sky-360-photo-booth-rental", "Sky 360 Photo Booth Rental"),
    ("digital-photo-booth-rental", "Digital Photo Booth Rental"),
    ("unlimited-photo-booth-rental", "Unlimited Photo Booth Rental"),
    ("photo-booth-attendant-service", "Photo Booth Attendant Service"),
    ("services_photo-booths", "All Photo Booths"),
]
EVENTS = [
    ("events_wedding-photo-booth-rental", "Wedding Photo Booth Rental"),
    ("events_corporate-photo-booth-rental", "Corporate Photo Booth Rental"),
    ("events_photo-booth-for-graduation-parties", "Photo Booth for Graduation Parties"),
    ("events_party-photo-booth-rental", "Party Photo Booth Rental"),
    ("events", "All Events"),
]
BACKDROPS = [
    ("services_backdrops", "Backdrops"),
    ("services_backdrop-rental-for-events", "Backdrop Rental for Events"),
    ("services", "All Services"),
]
CITIES = ["Montgomery", "Aurora", "Naperville", "Oswego", "Chicago", "Joliet", "Plainfield", "Downers Grove"]
LOCATIONS = [("locations_%s-il" % c.lower().replace(" ", "-"), c + ", IL") for c in CITIES]
COMPANY = [("about-us", "About Us"), ("testimonials", "Testimonials"), ("gallery", "Gallery"),
           ("blog", "Blog"), ("contact-us", "Contact Us")]

SECTION = {"events": ("events", "Events"), "locations": ("locations", "Locations"),
           "services": ("services", "Services"), "blogs": ("blog", "Blog")}
BOOTH_SLUGS = {s for s, _ in BOOTHS[:6]}

LOGO = ('<svg viewBox="0 0 100 100" fill="none" stroke="#E9CFA4" stroke-width="2.4" aria-hidden="true">'
        '<path d="M50 4 96 50 50 96 4 50Z"/><path d="M50 16 84 50 50 84 16 50Z"/><path d="M50 28 72 50 50 72 28 50Z"/></svg>')

EMOJI = re.compile("[\U0001F000-\U0001FFFF☀-➿⬀-⯿️]+")
WARN = set()


def esc(s):
    return H.escape(s or "", quote=True)


def load(name):
    return json.load(open(os.path.join(CONTENT, name + ".json"), encoding="utf-8"))


MEDIA = load("_media")
REVIEWS = load("_reviews")
PAGES = {f[:-5]: load(f[:-5]) for f in sorted(os.listdir(CONTENT)) if f.endswith(".json") and not f.startswith("_")}


def path_of(slug):
    return "" if slug == "home" else slug.replace("_", "/") + "/"


# --------------------------------------------------------------------- context
class Ctx:
    def __init__(self, slug):
        self.slug = slug
        self.depth = 0 if slug == "home" else slug.count("_") + 1
        self.pre = "../" * self.depth
        self.heading = ""
        self.faqs = []

    def url(self, slug, anchor=""):
        return (self.pre + path_of(slug) if slug != self.slug else "") + anchor or "./"

    def asset(self, p):
        return self.pre + p


def page_for_path(p):
    p = p.strip("/")
    slug = "home" if not p else p.replace("/", "_")
    return slug if slug in PAGES else None


def rewrite(href, ctx):
    """Point maephotobooth.com links at the new site's pages."""
    if not href:
        return "#"
    href = href.strip()
    if href.startswith("tel:") or "google.com/search?q=tel" in href:
        return "tel:" + BIZ["tel"]
    m = re.match(r"https?://(?:www\.)?maephotobooth\.com(/[^?#]*)?([?#].*)?$", href)
    if m:
        p = m.group(1) or "/"
        if p.startswith("/wp-content/uploads/"):
            media = MEDIA.get(ORIGIN + re.sub(r"-\d+x\d+(\.\w+)$", r"\1", p))
            return ctx.asset(media["src"]) if media else href
        slug = page_for_path(p)
        if slug:
            anchor = m.group(2) if m.group(2) and m.group(2).startswith("#") else ""
            if slug == "contact-us" and not anchor:
                anchor = ""
            return ctx.url(slug, anchor)
        WARN.add("unmapped link " + href)
        return href
    return href


def rewrite_html(s, ctx):
    return re.sub(r'href="([^"]*)"', lambda m: 'href="%s"' % esc(rewrite(H.unescape(m.group(1)), ctx)), s)


def nice_alt(alt, ctx, fallback=""):
    a = (alt or "").strip()
    if not a or re.fullmatch(r"[\w\s().,-]*\d[\w\s().,-]*", a) and not re.search(r"[a-zA-Z]{4,}\s+[a-zA-Z]{4,}", a) \
            or re.search(r"(?i)mask[- ]group|^group|^image|^img|^collage|11zon|scaled", a):
        a = fallback or ("%s — %s" % (BIZ["short"], ctx.heading) if ctx.heading else BIZ["short"] + " event photo")
    return a


def media_html(url, ctx, alt="", cls="frame--natural", eager=False, zoom=False, fallback=""):
    m = MEDIA.get(url)
    if not m:
        WARN.add("missing media " + str(url))
        return ""
    alt = nice_alt(alt, ctx, fallback)
    load_attr = 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"'
    if m["kind"] == "image":
        img = '<img src="%s" width="%d" height="%d" alt="%s" %s>' % (ctx.asset(m["src"]), m["w"], m["h"], esc(alt), load_attr)
        if zoom:
            img = '<button type="button" data-zoom aria-label="Enlarge photo">%s</button>' % img
        return '<figure class="frame %s">%s</figure>' % (cls, img)
    poster = ctx.asset(m["poster"])
    if m["kind"] == "loop":
        return ('<figure class="frame %s"><video data-loop muted loop playsinline preload="none" '
                'poster="%s" width="%d" height="%d" aria-label="%s"><source src="%s" type="video/mp4"></video></figure>'
                % (cls, poster, m["w"], m["h"], esc(alt), ctx.asset(m["src"])))
    return ('<figure class="frame %s"><video playsinline preload="none" poster="%s" width="%d" height="%d" '
            'aria-label="%s"><source src="%s" type="video/mp4"></video><button type="button" class="frame-play" '
            'aria-label="Play video"><span></span></button></figure>'
            % (cls, poster, m["w"], m["h"], esc(alt or "Event video"), ctx.asset(m["src"])))


def btn_text(t):
    t = EMOJI.sub("", t).strip()
    return t.replace("Qoute", "Quote").replace(" US ", " Us ").replace("US directly", "Us Directly")


def buttons(btns, ctx, first_solid=True):
    out = []
    for i, b in enumerate(btns):
        cls = "btn btn--solid" if (i == 0 and first_solid) else "btn"
        out.append('<a class="%s" href="%s">%s</a>' % (cls, esc(rewrite(b.get("href"), ctx)), esc(btn_text(b["text"]))))
    return '<div class="btns">%s</div>' % "".join(out)


# --------------------------------------------------------------------- generic tree rendering
TEXT = {"heading", "html", "list", "btn"}
MEDIA_T = {"img", "video", "gallery"}


def live(nodes):
    return [n for n in nodes if not n.get("_used") and (n["t"] != "box" or leaves([n]))]


def leaves(nodes):
    out = []
    for n in nodes:
        if n.get("_used"):
            continue
        if n["t"] == "box":
            out.extend(leaves(n["children"]))
        else:
            out.append(n)
    return out


def strip_forms(nodes):
    """Drop contact forms and the heading that labels them: every page ends with one booking form."""
    for i, n in enumerate(nodes):
        if n["t"] == "form":
            n["_used"] = True
            for j in range(i - 1, -1, -1):
                prev = nodes[j]
                if prev["t"] == "heading" and len(prev["text"]) < 40:
                    prev["_used"] = True
                else:
                    break
        elif n["t"] == "box":
            strip_forms(n["children"])
        elif n["t"] == "tabs":
            for t in n["tabs"]:
                strip_forms(t["children"])


def heading_html(n, ctx, in_row=False):
    t = n["text"]
    tag = n["tag"]
    if tag == "p":
        if len(t) <= 44 and not t.endswith("."):
            return '<p class="eyebrow">%s</p>' % esc(t)
        return '<p class="lead">%s</p>' % esc(t)
    if len(t) > 140:
        return '<p class="lead">%s</p>' % esc(t)
    ctx.heading = t
    if tag in ("h1", "h2"):
        return '<h2 class="%s">%s</h2>' % ("h3" if in_row else "h2", esc(t))
    if tag == "h3":
        return '<h3 class="%s">%s</h3>' % ("h4" if in_row else "h3", esc(t))
    return '<h4 class="h4">%s</h4>' % esc(t)


def gallery_html(images, ctx, strip=False):
    items = []
    for im in images:
        h = media_html(im["src"], ctx, im.get("alt"), "frame--natural" if not strip else "frame--3x4", zoom=True)
        if h:
            items.append(h)
    if not items:
        return ""
    return '<div class="%s">%s</div>' % ("strip" if strip else "gallery", "".join(items))


def reviews_html(ctx, limit=None):
    cards = []
    for r in REVIEWS[:limit]:
        cards.append('<figure class="card" style="margin:0"><div class="stars" aria-label="%d out of 5 stars">%s</div>'
                     '<blockquote class="quote %s">%s</blockquote><figcaption class="who">%s · Google</figcaption></figure>'
                     % (r["stars"], "★" * r["stars"], "quote--sm" if len(r["text"]) > 160 else "", esc(r["text"]), esc(r["name"])))
    return '<div class="reviews">%s</div>' % "".join(cards)


def faq_html(items, ctx):
    out = []
    for it in items:
        ctx.faqs.append(it)
        out.append('<details><summary>%s</summary><div class="prose">%s</div></details>'
                   % (esc(it["q"]), rewrite_html(it["a"], ctx)))
    return '<div class="faq">%s</div>' % "".join(out)


def leaf_html(n, ctx, in_row=False):
    t = n["t"]
    n["_used"] = True
    if t == "heading":
        return heading_html(n, ctx, in_row)
    if t == "html":
        return '<div class="prose">%s</div>' % rewrite_html(n["html"], ctx)
    if t == "list":
        lis = []
        for it in n["items"]:
            txt = esc(EMOJI.sub("", it["text"]).strip())
            lis.append('<li><a href="%s">%s</a></li>' % (esc(rewrite(it["href"], ctx)), txt) if it.get("href") else "<li>%s</li>" % txt)
        return '<ul class="diamonds">%s</ul>' % "".join(lis)
    if t == "img":
        return media_html(n["src"], ctx, n.get("alt"))
    if t == "video":
        return media_html(n["src"], ctx, "", "frame--natural")
    if t == "gallery":
        return gallery_html(n["images"], ctx)
    if t == "faq":
        return faq_html(n["items"], ctx)
    if t == "reviews":
        return reviews_html(ctx) + '<div class="btns"><a class="btn" href="%s" rel="noopener">Write a review</a></div>' % esc(BIZ["review"])
    if t == "tabs":
        ctx.tabs = getattr(ctx, "tabs", 0) + 1
        tid = "tabs%d" % ctx.tabs
        bar, panes = [], []
        for i, tab in enumerate(n["tabs"]):
            bar.append('<button type="button" role="tab" id="%s-t%d" aria-controls="%s-p%d" aria-selected="%s">%s</button>'
                       % (tid, i, tid, i, "true" if i == 0 else "false", esc(tab["title"])))
            panes.append('<div class="tabpane stack" role="tabpanel" id="%s-p%d" aria-labelledby="%s-t%d"%s>%s</div>'
                         % (tid, i, tid, i, "" if i == 0 else " hidden", render_children(tab["children"], ctx)))
        return '<div><div class="tabbar" role="tablist">%s</div>%s</div>' % ("".join(bar), "".join(panes))
    return ""


def flow_html(nodes, ctx, in_row=False):
    """Render a run of widgets in order, grouping buttons and videos."""
    out, i = [], 0
    nodes = [n for n in nodes if not n.get("_used")]
    while i < len(nodes):
        n = nodes[i]
        if n["t"] == "btn":
            run = []
            while i < len(nodes) and nodes[i]["t"] == "btn":
                nodes[i]["_used"] = True
                run.append(nodes[i])
                i += 1
            out.append(buttons(run, ctx))
            continue
        if n["t"] == "video":
            run = []
            while i < len(nodes) and nodes[i]["t"] == "video":
                run.append(media_html(nodes[i]["src"], ctx, "", "frame--natural"))
                nodes[i]["_used"] = True
                i += 1
            out.append('<div class="videos">%s</div>' % "".join(run))
            continue
        out.append(leaf_html(n, ctx, in_row))
        i += 1
    return "".join(o for o in out if o)


def segment_html(nodes, ctx):
    """A band-level run of widgets: split each h1/h2 section into heading-left / body-right."""
    segs, cur = [], []
    for n in nodes:
        if n["t"] == "heading" and n["tag"] in ("h1", "h2") and any(x["t"] != "heading" or x["tag"] == "p" for x in cur):
            segs.append(cur)
            cur = []
        cur.append(n)
    if cur:
        segs.append(cur)
    out = []
    for seg in segs:
        head = []
        while seg and seg[0]["t"] == "heading" and (seg[0]["tag"] == "p" and len(seg[0]["text"]) <= 44 or not head or head[-1]["tag"] == "p"):
            head.append(seg.pop(0))
            if head[-1]["tag"] != "p":
                break
        body_types = {x["t"] for x in seg}
        wide = body_types & {"gallery", "video", "faq", "reviews", "tabs"} or not seg
        textual = sum(len(x.get("html", "")) for x in seg)
        if head and not wide and seg and (textual > 300 or "list" in body_types):
            out.append('<div class="split"><div class="split-head">%s</div><div class="split-body">%s</div></div>'
                       % (flow_html(head, ctx), flow_html(seg, ctx)))
        else:
            centered = head and wide and not (body_types & {"faq"})
            out.append('<div class="stack%s">%s%s</div>' % (" center" if centered and False else "", flow_html(head, ctx), flow_html(seg, ctx)))
    return "".join(out)


def is_media_only(n):
    ls = leaves([n])
    return bool(ls) and all(x["t"] in MEDIA_T for x in ls)


def has_text(n):
    return any(x["t"] in ("heading", "html", "list") for x in leaves([n]))


def is_card(n):
    ls = leaves([n])
    return any(x["t"] == "img" for x in ls) and any(x["t"] == "heading" for x in ls) and \
        sum(1 for x in ls if x["t"] in MEDIA_T) == 1


def row_html(text_node, media_node, flip, ctx):
    media = flow_html(leaves([media_node]), ctx)
    text = flow_html(leaves([text_node]), ctx, in_row=True)
    return '<div class="row%s"><div class="row-media">%s</div><div class="row-text">%s</div></div>' % (
        " row--flip" if flip else "", media, text)


def render_box(box, ctx):
    kids = live(box["children"])
    if not kids:
        return ""
    boxes = [k for k in kids if k["t"] == "box"]
    # several cards side by side: booth cards, package tiles
    if len(boxes) >= 3 and len(boxes) == len(kids) and all(is_card(b) for b in boxes):
        cards = []
        for b in boxes:
            ls = leaves([b])
            med = [x for x in ls if x["t"] in MEDIA_T]
            rest = [x for x in ls if x["t"] not in MEDIA_T]
            for x in med:
                x["_used"] = True
            ctx.heading = next((x["text"] for x in rest if x["t"] == "heading"), ctx.heading)
            m = media_html(med[0]["src"], ctx, med[0].get("alt"), "frame--4x3") if med[0]["t"] == "img" else ""
            cards.append('<div class="card">%s%s</div>' % (m, flow_html(rest, ctx, in_row=True)))
        return '<div class="cards">%s</div>' % "".join(cards)
    # a picture beside its text
    if len(kids) == 2 and len(boxes) >= 1:
        a, b = kids
        if is_media_only(a) and has_text(b) and len([x for x in leaves([a]) if x["t"] != "gallery" or len(x["images"]) <= 3]) <= 2:
            return row_html(b, a, False, ctx)
        if is_media_only(b) and has_text(a) and len([x for x in leaves([b]) if x["t"] != "gallery" or len(x["images"]) <= 3]) <= 2:
            return row_html(a, b, True, ctx)
    # a run of pictures or videos with no text: badges, thumbnails, clips
    ls = leaves(kids)
    if len(ls) >= 2 and all(x["t"] == "img" and is_logo(x["src"]) for x in ls):
        for x in ls:
            x["_used"] = True
        return '<div class="logos">%s</div>' % "".join(media_html(x["src"], ctx, x.get("alt"), "") for x in ls)
    if len(ls) >= 2 and all(x["t"] == "video" for x in ls):
        for x in ls:
            x["_used"] = True
        return '<div class="videos">%s</div>' % "".join(media_html(x["src"], ctx, "", "frame--natural") for x in ls)
    if len(ls) >= 3 and all(x["t"] in ("img", "video") for x in ls):
        imgs = [{"src": x["src"], "alt": x.get("alt", "")} for x in ls]
        for x in ls:
            x["_used"] = True
        return gallery_html(imgs, ctx)
    return render_children(kids, ctx)


def render_children(children, ctx):
    out, run = [], []

    def flush():
        if run:
            out.append(segment_html(list(run), ctx))
            run.clear()

    for n in children:
        if n.get("_used"):
            continue
        if n["t"] == "box":
            flush()
            out.append(render_box(n, ctx))
        else:
            run.append(n)
    flush()
    html = "".join(o for o in out if o)
    # consecutive rows share one ruled list
    html = re.sub(r'((?:<div class="row(?: row--flip)?">.*?</div></div>)+)', lambda m: m.group(1), html)
    return html


def band_html(band, ctx, tone):
    inner = render_children(band["children"], ctx)
    if not inner.strip():
        return ""
    inner = inner.replace('<div class="row', '<div class="row', -1)
    return '<section class="band%s"><div class="wrap stack">%s</div></section>' % (" band--alt" if tone else "", inner)


# --------------------------------------------------------------------- page chrome
def nav_html(ctx):
    def dd(label, items):
        links = "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items)
        return '<div class="dd"><button type="button" aria-expanded="false">%s</button><div class="dd-menu">%s</div></div>' % (label, links)

    left = dd("Booths", BOOTHS) + dd("Events", EVENTS) + dd("Backdrops", BACKDROPS)
    right = dd("Locations", LOCATIONS + [("locations", "All Locations")]) + \
        '<a href="%s">Gallery</a><a class="btn btn--sm" href="%s">Get a quote</a>' % (ctx.url("gallery"), "#book")
    groups = [("Booths", BOOTHS), ("Events", EVENTS), ("Backdrops", BACKDROPS),
              ("Locations", LOCATIONS + [("locations", "All Locations")]), ("Company", [("home", "Home")] + COMPANY)]
    mobile = "".join('<h2>%s</h2>%s' % (g, "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items))
                     for g, items in groups)
    return ('<div class="announce">Rated %s ★ from %s Google reviews · Call or text <a href="tel:%s">%s</a></div>'
            '<header class="site-header"><nav class="nav" aria-label="Primary">%s</nav>'
            '<a class="logo" href="%s" aria-label="%s home">%s</a>'
            '<nav class="nav nav--right" aria-label="Secondary">%s</nav>'
            '<button type="button" class="menu-toggle" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></header>'
            '<nav class="mobile-nav" id="mobile-nav" aria-label="Mobile"><button type="button" class="menu-toggle close" data-menu aria-expanded="false">Close</button>%s'
            '<a class="btn btn--solid" style="margin-top:34px;font-family:var(--text);font-size:13px" href="#book" data-menu>Get a quote</a></nav>'
            % (BIZ["rating"], BIZ["reviews"], BIZ["tel"], BIZ["phone"], left, ctx.url("home"), esc(BIZ["short"]), LOGO, right, mobile))


def book_html(ctx, heading="Reserve your date",
              text="Tell us your event date, venue, and guest count. We'll recommend the right booth, pair it with the right backdrop if you need one, and send you an itemized quote within 24 hours."):
    return ('<section class="book" id="book"><div class="center wrap">%s<h2 class="h2 h2--cta">%s</h2>'
            '<p class="lead">%s</p><div class="btns" style="justify-content:center">'
            '<a class="btn btn--solid" href="tel:%s">%s</a><a class="btn" href="mailto:%s">%s</a></div>'
            '<form class="form" data-quote="%s" method="post">'
            '<label>Name<input name="Name" autocomplete="name" required></label>'
            '<label>Phone<input name="Phone" type="tel" autocomplete="tel" required></label>'
            '<label>Email<input name="Email" type="email" autocomplete="email" required></label>'
            '<label>Event date<input name="Event date" type="date"></label>'
            '<label>Venue or city<input name="Venue"></label>'
            '<label>Guest count<input name="Guests" inputmode="numeric"></label>'
            '<label class="full">Booth<select name="Booth"><option value="">Not sure yet — recommend one</option>'
            '<option>Mirror</option><option>360</option><option>Sky 360</option><option>Digital</option><option>Backdrop only</option></select></label>'
            '<label class="full">Message<textarea name="Message"></textarea></label>'
            '<div class="btns full"><button class="btn btn--solid" type="submit">Request my quote</button></div>'
            '<p class="form-note">If you\'d rather talk first: call or text us directly at %s. We answer quickly because we\'re local.</p>'
            '</form></div></section>'
            % (LOGO, esc(heading), esc(text), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["email"], BIZ["phone"]))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))

    return ('<footer class="site-footer"><div class="foot-grid"><div class="foot-brand">'
            '<a class="logo" href="%s" aria-label="%s home">%s<span>%s</span></a>'
            '<p>Let’s make your event unforgettable with MAE Photo Booths LLC — rated 5.0 from 115 Google reviews for photo booth and backdrop rental across Illinois.</p>'
            '<ul><li><a href="tel:%s">%s</a></li><li><a href="mailto:%s">%s</a></li>'
            '<li><a href="%s" rel="noopener">%s, %s, %s %s</a></li><li><a href="%s" rel="noopener">Facebook</a></li></ul></div>'
            '%s%s%s%s</div><div class="foot-bottom"><span>%s · %s, %s, %s %s</span><span>© 2026 %s. All rights reserved.</span></div></footer>'
            % (ctx.url("home"), esc(BIZ["short"]), LOGO, esc(BIZ["short"]), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"],
               BIZ["map"], BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"], BIZ["facebook"],
               col("Booths", BOOTHS[:6]), col("Events", EVENTS[:4] + BACKDROPS[:2]), col("Locations", LOCATIONS),
               col("Company", COMPANY), BIZ["name"], BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"], BIZ["name"]))


LOCAL_BUSINESS = {
    "@context": "https://schema.org", "@type": "LocalBusiness", "@id": ORIGIN + "/#localbusiness",
    "name": BIZ["name"], "url": ORIGIN + "/", "telephone": "+1-630-233-4716", "email": BIZ["email"],
    "address": {"@type": "PostalAddress", "streetAddress": BIZ["street"], "addressLocality": BIZ["city"],
                "addressRegion": BIZ["region"], "postalCode": BIZ["zip"], "addressCountry": "US"},
    "areaServed": [c + ", IL" for c in CITIES],
    "aggregateRating": {"@type": "AggregateRating", "ratingValue": BIZ["rating"], "reviewCount": BIZ["reviews"]},
    "sameAs": [BIZ["facebook"]],
}


def document(ctx, title, description, body, og_image=None):
    canonical = ORIGIN + "/" + path_of(ctx.slug)
    ld = [LOCAL_BUSINESS]
    if ctx.faqs:
        ld.append({"@context": "https://schema.org", "@type": "FAQPage", "mainEntity": [
            {"@type": "Question", "name": f["q"], "acceptedAnswer": {"@type": "Answer", "text": re.sub(r"<[^>]+>", "", f["a"])}}
            for f in ctx.faqs]})
    og = ('<meta property="og:image" content="%s%s">' % (ORIGIN + "/", og_image)) if og_image else ""
    return ('<!doctype html>\n<html lang="en"><head><meta charset="utf-8">'
            '<meta name="viewport" content="width=device-width, initial-scale=1">'
            '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">'
            '<meta property="og:type" content="website"><meta property="og:title" content="%s"><meta property="og:description" content="%s">'
            '<meta property="og:url" content="%s">%s<meta name="theme-color" content="#1C0710">'
            '<link rel="icon" href="%s" type="image/svg+xml">'
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'
            '<link rel="stylesheet" href="%s">%s</head><body>'
            '<a class="skip" href="#main">Skip to content</a>%s<main id="main">%s</main>%s%s'
            '<script src="%s" defer></script></body></html>\n'
            % (esc(title), esc(description), canonical, esc(title), esc(description), canonical, og,
               ctx.asset("assets/favicon.svg"), ctx.asset("assets/fonts/italiana-latin.woff2"), ctx.asset("assets/css/site.css"),
               "".join('<script type="application/ld+json">%s</script>' % json.dumps(x, ensure_ascii=False).replace("</", "<\\/") for x in ld),
               nav_html(ctx), body, book_html(ctx), footer_html(ctx), ctx.asset("assets/js/site.js")))


def write(slug, html):
    d = os.path.join(OUT, path_of(slug))
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "index.html"), "w", encoding="utf-8") as f:
        f.write(html)


LOGO_RE = re.compile(r"(?i)logo|badge|award|chamber|knot|wedding_wire|f63817_")


def is_logo(src):
    return bool(LOGO_RE.search(src or ""))


def is_photo(src):
    m = MEDIA.get(src)
    return bool(m) and not is_logo(src) and m["w"] >= 700 and m["kind"] == "image"


def first_image(nodes):
    """The page's first real photograph (not a logo or badge), for the hero backdrop."""
    for n in leaves(nodes):
        if n["t"] == "img" and is_photo(n["src"]):
            return n
        if n["t"] == "gallery":
            for im in n["images"]:
                if is_photo(im["src"]):
                    return {"src": im["src"], "alt": im.get("alt", ""), "_gallery": n}
    return None


def crumbs(ctx):
    parts = ['<a href="%s">Home</a>' % ctx.url("home")]
    top = ctx.slug.split("_")[0]
    if ctx.slug in BOOTH_SLUGS:
        parts.append('<a href="%s">Photo booths</a>' % ctx.url("services_photo-booths"))
    elif "_" in ctx.slug and top in SECTION:
        s, label = SECTION[top]
        parts.append('<a href="%s">%s</a>' % (ctx.url(s), label))
    return '<nav class="crumbs" aria-label="Breadcrumb">%s</nav>' % "<span aria-hidden=\"true\">/</span>".join(parts)


def page_hero(ctx, title, sub="", intro="", btns=None, image=None, eyebrow=""):
    bg = ""
    if image:
        bg = media_html(image["src"], ctx, image.get("alt"), "", eager=True, fallback=title)
        bg = re.sub(r'^<figure class="frame [^"]*">|</figure>$', "", bg)
    return ('<section class="page-hero"><div class="hero-bg">%s</div><div class="hero-inner">%s%s<h1 class="h1 h1--page">%s</h1>%s%s%s</div></section>'
            % (bg, crumbs(ctx), '<p class="eyebrow" style="margin:0">%s</p>' % esc(eyebrow) if eyebrow else "",
               esc(title), '<p class="lead">%s</p>' % esc(sub) if sub else "", '<div class="prose">%s</div>' % intro if intro else "",
               buttons(btns, ctx) if btns else ""))


# --------------------------------------------------------------------- generic page
def build_generic(slug):
    page = PAGES[slug]
    ctx = Ctx(slug)
    bands = page["bands"]
    for b in bands:
        strip_forms(b["children"])
    # merge tiny bands (a lone button or line) into the one before
    merged = []
    for b in bands:
        ls = leaves(b["children"])
        if merged and ls and all(x["t"] == "btn" or (x["t"] == "heading" and x["tag"] in ("p", "h3") and len(ls) == 1) for x in ls):
            merged[-1]["children"].extend(b["children"])
        else:
            merged.append(b)
    bands = merged
    # hero from the first band
    first = leaves(bands[0]["children"]) if bands else []
    h = next((x for x in first if x["t"] == "heading" and x["tag"] in ("h1", "h2")), None)
    title, sub, intro, btns, eyebrow = page["title"].split("|")[0].strip(), "", "", [], ""
    if h:
        idx = first.index(h)
        title = h["text"].strip("'\"‘’“” ")
        h["_used"] = True
        for x in first[:idx]:
            if x["t"] == "heading" and x["tag"] == "p":
                eyebrow = x["text"]
                x["_used"] = True
        for x in first[idx + 1:]:
            if x.get("_used"):
                continue
            if x["t"] == "heading" and not sub and len(x["text"]) < 160 and x["tag"] in ("p", "h2", "h3") and not intro:
                sub = x["text"]
                x["_used"] = True
            elif x["t"] == "html" and not intro:
                intro = rewrite_html(x["html"], ctx)
                x["_used"] = True
            elif x["t"] == "btn" and len(btns) < 2:
                btns.append(x)
                x["_used"] = True
            else:
                break
    img = first_image(bands[0]["children"]) if bands else None
    img = img or next((first_image(b["children"]) for b in bands[1:] if first_image(b["children"])), None)
    if img and not img.get("_gallery"):
        pass  # the image stays in the flow too when it was part of a row; use it as the backdrop only
    ctx.heading = title
    parts = [page_hero(ctx, title, sub, intro, btns, img, eyebrow)]
    tone = 0
    for b in bands:
        html = band_html(b, ctx, tone % 2 == 1)
        if html:
            parts.append(html)
            tone += 1
    og = MEDIA.get(img["src"], {}).get("src") if img else None
    write(slug, document(ctx, page["title"], page["description"], "".join(parts), og))


# --------------------------------------------------------------------- blog
def excerpt(html_s, n=220):
    t = re.sub(r"<[^>]+>", " ", html_s)
    t = re.sub(r"\s+", " ", t).strip()
    return t[:n].rsplit(" ", 1)[0] + "…" if len(t) > n else t


def build_post(slug):
    page = PAGES[slug]
    ctx = Ctx(slug)
    post = page["post"]
    img = {"src": post["image"], "alt": post["title"]} if post.get("image") in MEDIA else None
    body = rewrite_html(post["html"], ctx)
    parts = [page_hero(ctx, post["title"], image=img, eyebrow="Blog"),
             '<section class="band"><article class="article"><div class="prose">%s</div>'
             '<div class="btns" style="margin-top:44px"><a class="btn btn--solid" href="#book">Get your quote</a>'
             '<a class="btn" href="%s">More from the blog</a></div></article></section>' % (body, ctx.url("blog"))]
    desc = page["description"] or excerpt(post["html"], 155)
    write(slug, document(ctx, page["title"], desc, "".join(parts), MEDIA[img["src"]]["src"] if img else None))


def build_blog_index():
    slug = "blog"
    page = PAGES[slug]
    ctx = Ctx(slug)
    for b in page["bands"]:
        strip_forms(b["children"])
    cards = []
    for s, p in PAGES.items():
        if not s.startswith("blogs_"):
            continue
        post = p["post"]
        m = media_html(post["image"], ctx, post["title"], "frame--16x10") if post.get("image") in MEDIA else ""
        cards.append('<article class="card">%s<h2 class="h4"><a href="%s">%s</a></h2><p class="muted" style="margin:0">%s</p>'
                     '<div class="btns"><a class="textlink" href="%s">Read more <span aria-hidden="true">→</span></a></div></article>'
                     % (m, ctx.url(s), esc(post["title"]), esc(excerpt(post["html"])), ctx.url(s)))
    faq = next((x for x in leaves([b for b in page["bands"]]) if x["t"] == "faq"), None) if False else None
    faqs = [x for b in page["bands"] for x in leaves(b["children"]) if x["t"] == "faq"]
    parts = [page_hero(ctx, "Blog", "Ideas, planning tips and booth guides from the MAE Photo Booths team.", eyebrow="Interactive Photo Experiences"),
             '<section class="band"><div class="wrap"><div class="posts">%s</div></div></section>' % "".join(cards)]
    if faqs:
        parts.append('<section class="band band--alt"><div class="wrap"><div class="split"><div class="split-head"><p class="eyebrow">FAQ</p>'
                     '<h2 class="h2">Frequently Asked Questions</h2></div><div class="split-body">%s</div></div></div></section>'
                     % faq_html(faqs[0]["items"], ctx))
    write(slug, document(ctx, page["title"], "Photo booth ideas, planning tips and booth guides for weddings, graduations, corporate events and parties across Chicagoland.", "".join(parts)))


# --------------------------------------------------------------------- home
def find(page, pred):
    for b in page["bands"]:
        for x in leaves(b["children"]):
            if pred(x):
                return x
    return None


def html_after(page, heading_sub):
    found = False
    for b in page["bands"]:
        for x in leaves(b["children"]):
            if found and x["t"] == "html":
                return x["html"]
            if x["t"] == "heading" and heading_sub.lower() in x["text"].lower():
                found = True
    return ""


def build_home():
    page = PAGES["home"]
    ctx = Ctx("home")
    U = "https://maephotobooth.com/wp-content/uploads/"
    intro = html_after(page, "Photo Booth Rental in Illinois")
    why = html_after(page, "Why Illinois Event Planners")
    events_html = html_after(page, "for Every Illinois Event Type")
    included = html_after(page, "What's Included")
    faq = find(page, lambda x: x["t"] == "faq")
    carousel = max((x for b in page["bands"] for x in leaves(b["children"]) if x["t"] == "gallery"), key=lambda g: len(g["images"]))

    def booth_desc(name):
        h = html_after(page, name)
        paras = re.findall(r"<p>(.*?)</p>", h)
        best = next((p for p in paras if p.startswith("Best for")), "")
        body = [p for p in paras if not p.startswith("Best for")]
        return "".join("<p>%s</p>" % p for p in body), best.replace("Best for:", "").strip()

    # --- hero (design copy, Mae data)
    hero = ('<section class="hero" id="top"><div class="hero-bg">%s</div><div class="hero-inner">'
            '<p class="eyebrow" style="margin:0">Photo booth rentals · Chicagoland</p>'
            '<h1 class="h1">Every night <em>deserves</em> a close-up.</h1>'
            '<p class="lead">Mirror, 360, Sky 360 and digital booths, hosted by a trained attendant across Illinois.</p>'
            '<div class="btns"><a class="btn btn--solid" href="#book">Get your quote</a>'
            '<a class="hero-meta" href="%s">%s ★ · %s Google reviews</a></div></div></section>'
            % (re.sub(r'^<figure[^>]*>|</figure>$', "", media_html(U + "2026/02/image-6-1.webp", ctx,
               "Mirror photo booth glowing in a candle-lit reception hall", "", eager=True)),
               ctx.url("testimonials"), BIZ["rating"], BIZ["reviews"]))

    # --- introduction (Kaleb: "We make every event extraordinary")
    intro_band = ('<section class="band"><div class="wrap"><div class="row" style="border:0;padding:0">'
                  '<div class="row-text"><p class="eyebrow">Introduction · Montgomery, Illinois</p>'
                  '<h2 class="h3">Photo booth rental in Illinois — weddings, corporate events &amp; celebrations across Chicagoland</h2>'
                  '<div class="prose">%s</div><div class="btns"><a class="btn btn--solid" href="#book">Get your free quote today</a>'
                  '<a class="btn" href="%s">About us</a></div></div><div class="row-media">%s</div></div></div></section>'
                  % (rewrite_html(intro, ctx), ctx.url("about-us"),
                     media_html(U + "2026/02/Group-3-2-768x542_11zon.webp", ctx, "Collage of MAE Photo Booths prints from Illinois events")))

    # --- the collection (design)
    collection = [
        ("I", "Mirror", "mirror-photo-booth-rental", U + "2025/09/mirror-1.webp", "Mirror Photo booth Service",
         "Elegant mirror photo booth with touch screen and LED lights"),
        ("II", "360", "360-photo-booth-rental", U + "2025/09/360.webp", "360 Photo booth Service",
         "360 photo booth with ring light and birthday backdrop"),
        ("III", "Sky 360", "sky-360-photo-booth-rental", U + "2025/09/360-1.webp", "Sky 360 Photobooth",
         "Sky 360 photo booth with overhead rotating arm and lighting"),
        ("IV", "Digital", "digital-photo-booth-rental", U + "2025/09/mirro.webp", "Digital Photo booth Rental",
         "Modern digital photo booth with ring light and QR code sharing"),
    ]
    rows = []
    for i, (num, name, slug, img, src_heading, alt) in enumerate(collection):
        body, best = booth_desc(src_heading)
        rows.append('<div class="row%s"><div class="row-media">%s</div><div class="row-text"><div class="numeral" aria-hidden="true">%s</div>'
                    '<h3 class="h2" style="font-size:60px">%s</h3><div class="prose">%s</div>%s'
                    '<div class="btns"><a class="textlink" href="%s">Explore the %s booth <span aria-hidden="true">→</span></a></div></div></div>'
                    % (" row--flip" if i % 2 else "", media_html(img, ctx, alt, "frame--16x10"), num, name, rewrite_html(body, ctx),
                       '<p class="bestfor" style="margin:0">Best for · %s</p>' % esc(best) if best else "", ctx.url(slug), name))
    booths = ('<section class="band" id="booths" style="padding-bottom:40px"><div class="wrap--wide"><p class="eyebrow">The collection</p>'
              '<h2 class="h2 h2--xl" style="margin-bottom:30px">Four booths. One standard.</h2><div class="rows" style="border-bottom:0">%s</div></div></section>'
              % "".join(rows))

    # --- availability call-out (Kaleb: "Check availability for your event date")
    callout = ('<section class="band band--alt" style="padding-top:72px;padding-bottom:72px"><div class="wrap cta-strip">'
               '<div><p class="eyebrow">Popular dates fill early</p><h2 class="h3">Saturday evenings May through October and graduation weekends book 6–8 weeks ahead.</h2></div>'
               '<div class="btns"><a class="btn btn--solid" href="#book">Check availability</a><a class="btn" href="tel:%s">Call %s</a></div></div></section>'
               % (BIZ["tel"], BIZ["phone"]))

    # --- included with every rental (design)
    items = re.findall(r"<li>(.*?)</li>", included)
    included_band = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Included with every rental</p>'
                     '<h2 class="h2">Seamless, from setup to last print</h2></div><div class="split-body"><ul class="diamonds">%s</ul>'
                     '<div class="btns"><a class="btn" href="%s">Read customer testimonials</a></div></div></div></section>'
                     % ("".join("<li>%s</li>" % i for i in items), ctx.url("testimonials")))

    # --- why choose (Mae's four reasons)
    pairs = re.findall(r"<p><strong>(.*?)</strong></p><p>(.*?)</p>", why)
    feats = "".join('<div class="feature"><div class="numeral" style="font-size:56px" aria-hidden="true">%s</div><h3 class="h4">%s</h3><p>%s</p></div>'
                    % (n, t, d) for n, (t, d) in zip(["I", "II", "III", "IV"], pairs))
    why_band = ('<section class="band band--alt"><div class="wrap stack"><div><p class="eyebrow">Why MAE</p>'
                '<h2 class="h2">Why Illinois event planners choose MAE Photo Booths</h2></div><div class="features">%s</div>'
                '<div class="btns"><a class="btn btn--solid" href="tel:%s">Call now to reserve your date</a></div></div></section>'
                % (feats, BIZ["tel"]))

    # --- every occasion (design) + event types (Kaleb)
    ev = re.findall(r"<h3>(.*?)</h3><p>(.*?)</p>", events_html)
    ev_links = {"Wedding": "events_wedding-photo-booth-rental", "Corporate": "events_corporate-photo-booth-rental",
                "Graduation": "events_photo-booth-for-graduation-parties", "Party": "events_party-photo-booth-rental",
                "Fundraiser": "events"}
    ev_rows = "".join('<a href="%s"><span>%s<small>%s</small></span><span class="arrow" aria-hidden="true">→</span></a>'
                      % (ctx.url(next(v for k, v in ev_links.items() if t.strip().startswith(k))), t.strip(), d) for t, d in ev)
    chips = ["Weddings", "Corporate", "Graduations", "Birthdays", "Quinceañeras", "Sweet 16s", "Charity galas", "Fundraisers"]
    trio = [(U + "2026/02/image-6-14.png", "Weddings", "Wedding party laughing together at the photo booth"),
            (U + "2026/02/image-11-1.webp", "Graduations", "Graduates in caps and gowns posing with props"),
            (U + "2026/02/image-6-19.webp", "Galas & parties", "Guests dancing under confetti at a gala")]
    trio_html = "".join('<figure style="margin:0">%s<figcaption>%s</figcaption></figure>'
                        % (media_html(s, ctx, a, "frame--3x4"), c) for s, c, a in trio)
    occasions = ('<section class="band" id="events"><div class="wrap--wide center" style="gap:34px"><p class="eyebrow" style="margin:0">Every occasion</p>'
                 '<h2 class="h2" style="font-size:clamp(44px,5.3vw,76px);max-width:900px">Weddings, galas, graduations and everything between</h2>'
                 '<div class="chips">%s</div><div class="trio">%s</div></div>'
                 '<div class="wrap" style="margin-top:88px"><div class="split"><div class="split-head"><p class="eyebrow">Event types</p>'
                 '<h2 class="h2">Photo booth rental for every Illinois event type</h2></div><div class="split-body"><div class="linklist">%s</div></div></div></div></section>'
                 % ("".join("<span>%s</span>" % c for c in chips), trio_html, ev_rows))

    # --- gallery strip
    strip_imgs = [im for im in carousel["images"] if not re.search(r"Mask-group", im["src"])][:16]
    gallery_band = ('<section class="band band--alt"><div class="wrap--wide stack"><div class="cta-strip"><div><p class="eyebrow">Gallery</p>'
                    '<h2 class="h2">Book of happiness</h2></div><a class="btn" href="%s">View our gallery of events</a></div>%s</div></section>'
                    % (ctx.url("gallery"), gallery_html(strip_imgs, ctx, strip=True)))

    # --- reviews (design)
    reviews_band = ('<section class="band" id="reviews"><div class="wrap stack"><div class="cta-strip"><h2 class="h2">Five stars, %s times over</h2>'
                    '<div class="btns"><a class="btn" href="%s">All testimonials</a><a class="btn" href="%s" rel="noopener">Write a review</a></div></div>%s</div></section>'
                    % (BIZ["reviews"], ctx.url("testimonials"), esc(BIZ["review"]), reviews_html(ctx)))

    # --- locations (design)
    locs = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), c)
                   for (s, _), c in zip(LOCATIONS, CITIES))
    locations = ('<section class="band band--alt" id="areas"><div class="wrap split"><div class="split-head"><p class="eyebrow">Locations</p>'
                 '<h2 class="h2">Montgomery, and all of Chicagoland</h2><p class="prose" style="margin-top:14px">DuPage, Kane, Will and Kendall counties. '
                 'If your venue is not listed, contact us with your location — we serve a wide radius and won’t turn down an event without checking logistics first.</p>'
                 '</div><div class="split-body"><div class="linklist">%s</div></div></div></section>' % locs)

    # --- FAQ (Kaleb)
    faq_band = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">FAQs</p><h2 class="h2">Frequently asked questions</h2>'
                '<div class="btns" style="margin-top:30px"><a class="btn" href="%s">See our 360 booth in action</a></div></div>'
                '<div class="split-body">%s</div></div></section>' % (ctx.url("gallery"), faq_html(faq["items"], ctx)))

    body = hero + intro_band + booths + callout + included_band + why_band + occasions + gallery_band + reviews_band + locations + faq_band
    write("home", document(ctx, page["title"], page["description"], body, MEDIA[U + "2026/02/image-6-1.webp"]["src"]))


def main():
    with open(os.path.join(OUT, "assets", "favicon.svg"), "w") as f:
        f.write('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#1C0710"/>'
                '<g fill="none" stroke="#E9CFA4" stroke-width="5"><path d="M50 8 92 50 50 92 8 50Z"/><path d="M50 26 74 50 50 74 26 50Z"/></g></svg>')
    build_home()
    for slug, page in PAGES.items():
        if slug == "home":
            continue
        if slug == "blog":
            build_blog_index()
        elif "post" in page:
            build_post(slug)
        else:
            build_generic(slug)
    with open(os.path.join(OUT, "sitemap.xml"), "w") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
                % "".join("  <url><loc>%s/%s</loc></url>\n" % (ORIGIN, path_of(s)) for s in sorted(PAGES)))
    with open(os.path.join(OUT, "robots.txt"), "w") as f:
        f.write("User-agent: *\nAllow: /\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    for w in sorted(WARN):
        print("warning:", w, file=sys.stderr)
    print("built", len(PAGES), "pages")


if __name__ == "__main__":
    main()
