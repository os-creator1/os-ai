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
import random
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONTENT = os.path.join(ROOT, "content")
OUT = os.path.join(ROOT, "site")
ORIGIN = "https://maephotobooth.com"

# Name, address, phone, hours and coordinates as they appear on the Google
# Business Profile (place ID ChIJSZfOYx3pDogRy4V4MKdCUXM, checked 9 Dec 2026).
# The site uses exactly this name so the page NAP matches the profile.
PLACE_ID = "ChIJSZfOYx3pDogRy4V4MKdCUXM"
BIZ = {
    "name": "Mae Photo Booths LLC",
    "short": "Mae Photo Booths",
    "phone": "(630) 233-4716",
    "tel": "+16302334716",
    "email": "maephotobooths@gmail.com",
    "street": "2106 Kathleen Cir",
    "city": "Montgomery",
    "region": "IL",
    "zip": "60538",
    "map": "https://maps.app.goo.gl/Rz6cUJ8XBsJKDkMe8",
    "gbp": "https://maps.google.com/?cid=8309496073315452363",
    "gbp_reviews": "https://www.google.com/maps/place/?q=place_id:" + PLACE_ID,
    "map_embed": "https://maps.google.com/maps?q=Mae+Photo+Booths+LLC,+2106+Kathleen+Cir,+Montgomery,+IL+60538&output=embed",
    "lat": 41.7218258,
    "lng": -88.3890267,
    "hours": "Open 24 hours, 7 days a week",
    "category": "Photo booth",
    "facebook": "https://www.facebook.com/p/MAE-Photo-Booths-LLC-61556574276255/",
    "review": "https://search.google.com/local/writereview?placeid=" + PLACE_ID,
    "rating": "5.0",
    "reviews": "115",
}

BOOTHS = [
    ("mirror-photo-booth-rental", "Mirror Photo Booth Rental"),
    ("360-photo-booth-rental", "360 Photo Booth Rental"),
    ("sky-360-photo-booth-rental", "Sky 360 Photo Booth Rental"),
    ("digital-photo-booth-rental", "DSLR Digital Photo Booth Rental"),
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

# The brand mark from the owner's logo files: three equal diamonds stacked 10% apart, in the logo's red
# (lifted from #871627 to #B22438 so it reads on the dark plum background).
MARK_PATHS = '<path d="M50 7 86 43 50 79 14 43Z"/><path d="M50 14 86 50 50 86 14 50Z"/><path d="M50 21 86 57 50 93 14 57Z"/>'
LOGO = '<svg viewBox="0 0 100 100" fill="none" stroke="#B22438" stroke-width="3.6" aria-hidden="true">' + MARK_PATHS + '</svg>'
# The full logo (mark + wordmark), cut from the owner's files onto a transparent background:
# logo-dark.webp (light wordmark) for this dark site, logo-light.png (dark wordmark) for white backgrounds such as Google.
LOGO_FULL = '<img src="%s" width="260" height="231" alt="%s logo">'
CHAMBERS = ["Oswego Area Chamber of Commerce", "Batavia Chamber of Commerce",
            "Plano, IL Chamber of Commerce", "Sandwich, IL Chamber of Commerce"]

EMOJI = re.compile("[\U0001F000-\U0001FFFF☀-➿⬀-⯿️]+")
WARN = set()


def esc(s):
    return H.escape(s or "", quote=True)


NAME_RE = re.compile(r"\bmae\s+photo\s*booths?(\s+LLC)?(['’]s)?\b", re.I)


def norm_name(text):
    """One spelling of the business name everywhere, as on the Google profile.

    The old site used five variants. Customer quotes (blockquotes) are left as written."""
    def fix(m):
        out = BIZ["name"] if m.group(1) else BIZ["short"]
        return out + ("’" if m.group(2) else "")
    parts = re.split(r"(<blockquote.*?</blockquote>)", text, flags=re.S)
    return "".join(p if p.startswith("<blockquote") else NAME_RE.sub(fix, p) for p in parts)


def load(name):
    return json.load(open(os.path.join(CONTENT, name + ".json"), encoding="utf-8"))


MEDIA = load("_media")
REVIEWS = load("_reviews")
SEO = load("_seo")      # per-page title, description, h1 and subtitle
ALT = load("_alt")
LOCAL = load("_local")

# Leads: the quote form posts into the business's MotionGrove account (sites/site-leads.json, app/Library/SiteLeads).
SITE_KEY = os.path.basename(ROOT)
_leads = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENDPOINT = (_leads["endpoint"] + SITE_KEY) if SITE_KEY in _leads.get("sites", {}) else ""  # venues and vendors recommended on each city page      # alt text for every photo and video, written from the images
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
    s = re.sub(r"(?i)hero copy:\s*", "", s)  # a drafting label left in the old page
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
    alt = ALT.get(url) or nice_alt(alt, ctx, fallback)
    load_attr = 'fetchpriority="high"' if eager else 'loading="lazy" decoding="async"'
    if m["kind"] == "image":
        img = '<img src="%s" width="%d" height="%d" alt="%s" %s>' % (ctx.asset(m["src"]), m["w"], m["h"], esc(alt), load_attr)
        if zoom:
            img = '<button type="button" data-zoom aria-label="Enlarge photo">%s</button>' % img
        return '<figure class="frame %s">%s</figure>' % (cls, img)
    poster = ctx.asset(m["poster"])
    # Browsers fetch every poster, even in hidden tabs, so after the first few videos on a page
    # the poster is set by site.js when the video comes near the screen.
    ctx.videos = getattr(ctx, "videos", 0) + 1
    pattr = "poster" if ctx.videos <= 4 else "data-poster"
    if m["kind"] == "loop":
        return (('<figure class="frame %s"><video data-loop muted loop playsinline preload="none" '
                 + pattr + '="%s" width="%d" height="%d" aria-label="%s"><source src="%s" type="video/mp4"></video></figure>')
                % (cls, poster, m["w"], m["h"], esc(alt), ctx.asset(m["src"])))
    return (('<figure class="frame %s"><video playsinline preload="none" ' + pattr + '="%s" width="%d" height="%d" '
             'aria-label="%s"><source src="%s" type="video/mp4"></video><button type="button" class="frame-play" '
             'aria-label="Play video"><span></span></button></figure>')
            % (cls, poster, m["w"], m["h"], esc(alt or "Event video"), ctx.asset(m["src"])))


GENERIC_ANCHOR = re.compile(r"(?i)^(explore more|learn more|read more|see more|view more|more info|click here|"
                            r"view details|get local pricing|explore|details|more)$")
ANCHOR = dict([(s, t) for s, t in BOOTHS[:6] + EVENTS[:4] + BACKDROPS[:2] + COMPANY] +
              [(s, "Photo booth rental in " + t) for s, t in LOCATIONS] +
              [("services_photo-booths", "Compare our photo booths"), ("events", "Photo booths for every event"),
               ("services", "All photo booth services"), ("locations", "All service areas"), ("home", "Home")])


def target_slug(href):
    m = re.match(r"https?://(?:www\.)?maephotobooth\.com(/[^?#]*)?", href or "")
    return page_for_path(m.group(1) or "/") if m else None


def btn_text(t):
    t = EMOJI.sub("", t).strip()
    return t.replace("Qoute", "Quote").replace(" US ", " Us ").replace("US directly", "Us Directly")


def buttons(btns, ctx, first_solid=True):
    out = []
    for i, b in enumerate(btns):
        cls = "btn btn--solid" if (i == 0 and first_solid) else "btn"
        text = btn_text(b["text"])
        slug = target_slug(b.get("href"))
        if slug and GENERIC_ANCHOR.match(text) and slug in ANCHOR:
            text = ANCHOR[slug]  # say where the link goes: keyword anchor text
        out.append('<a class="%s" href="%s">%s</a>' % (cls, esc(rewrite(b.get("href"), ctx)), esc(text)))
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
    if re.match(r"(?i)interactive photo experiences", t):
        return ""  # the old site's filler subtitle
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


GALLERY_FIRST = 24


def gallery_html(images, ctx, strip=False):
    items = []
    for im in images:
        h = media_html(im["src"], ctx, im.get("alt"), "frame--natural" if not strip else "frame--3x4", zoom=True)
        if h:
            items.append(h)
    if not items:
        return ""
    more = ""
    if len(items) > GALLERY_FIRST and not strip:
        # show the first photos; the rest load only when asked for (lighter page on phones)
        items = items[:GALLERY_FIRST] + [re.sub(r"^<figure ", "<figure hidden data-more ", h) for h in items[GALLERY_FIRST:]]
        more = ('<div class="btns" style="justify-content:center;margin-top:28px"><button type="button" class="btn" data-show-more>'
                'Show %d more</button></div>' % (len(items) - GALLERY_FIRST))
    grid = '<div class="%s">%s</div>' % ("strip" if strip else "gallery", "".join(items))
    return '<div>%s%s</div>' % (grid, more) if more else grid


REVIEW_TOPICS = {
    "events_party-photo-booth-rental": r"sweet 16|birthday|party",
    "events_wedding-photo-booth-rental": r"reception|wedding",
    "mirror-photo-booth-rental": r"reception|props",
}


def pick_reviews(slug, n=3):
    """A random mix of the real Google reviews, seeded by the page so rebuilds don't reshuffle it.
    On a page with a topic, the most detailed review that matches it leads (e.g. the Sweet 16 one on Party)."""
    rng = random.Random(slug)
    topic = REVIEW_TOPICS.get(slug)
    lead = [] if not topic else sorted((r for r in REVIEWS if re.search(topic, r["text"], re.I)), key=lambda r: -len(r["text"]))[:1]
    return lead + rng.sample([r for r in REVIEWS if r not in lead], n - len(lead))


def reviews_html(ctx, limit=None, reviews=None):
    cards = []
    for r in (reviews or REVIEWS[:limit]):
        cards.append('<figure class="card" style="margin:0"><div class="stars" aria-label="%d out of 5 stars">%s</div>'
                     '<blockquote class="quote %s">%s</blockquote><figcaption class="who">%s · Google</figcaption></figure>'
                     % (r["stars"], "★" * r["stars"], "quote--sm" if len(r["text"]) > 160 else "", esc(r["text"]), esc(r["name"])))
    return '<div class="reviews">%s</div>' % "".join(cards)


def review_links():
    return ('<div class="btns"><a class="btn" href="%s" rel="noopener">Read all reviews on Google</a>'
            '<a class="btn" href="%s" rel="noopener">Write a Google review</a></div>' % (esc(BIZ["gbp_reviews"]), esc(BIZ["review"])))


def reviews_band(ctx, tone):
    """2–3 Google reviews on booth, event and city pages, where people decide."""
    return ('<section class="band%s"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">Google reviews · %s ★ from %s</p>'
            '<h2 class="h2">What hosts say about %s</h2></div>%s</div>%s</div></section>'
            % (" band--alt" if tone else "", BIZ["rating"], BIZ["reviews"], esc(BIZ["short"]), review_links(),
               reviews_html(ctx, reviews=pick_reviews(ctx.slug))))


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
        return reviews_html(ctx) + review_links()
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
        heads = " ".join(x.get("text", "") for b in boxes for x in leaves([b]) if x["t"] == "heading")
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
        note = ""
        if re.search(r"photo ?booth", heads, re.I) and not getattr(ctx, "drop_off_shown", False):
            ctx.drop_off_shown = True  # once per page, under the first row of booth cards
            note = DROP_OFF_NOTE
        return '<div class="cards">%s</div>%s' % ("".join(cards), note)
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
    return ('<div class="announce"><a href="%s" rel="noopener">Rated %s ★ from %s Google reviews</a> · Call or text <a href="tel:%s">%s</a></div>'
            '<header class="site-header"><nav class="nav" aria-label="Primary">%s</nav>'
            '<a class="logo" href="%s" aria-label="%s home">%s</a>'
            '<nav class="nav nav--right" aria-label="Secondary">%s</nav>'
            '<button type="button" class="menu-toggle" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></header>'
            '<nav class="mobile-nav" id="mobile-nav" aria-label="Mobile"><button type="button" class="menu-toggle close" data-menu aria-expanded="false">Close</button>%s'
            '<a class="btn btn--solid" style="margin-top:34px;font-family:var(--text);font-size:13px" href="#book" data-menu>Get a quote</a></nav>'
            % (esc(BIZ["gbp_reviews"]), BIZ["rating"], BIZ["reviews"], BIZ["tel"], BIZ["phone"], left, ctx.url("home"), esc(BIZ["short"]), LOGO, right, mobile))


def book_html(ctx, heading="Reserve your date",
              text="Tell us your event date, venue, and guest count. We'll recommend the right booth, pair it with the right backdrop if you need one, and send you an itemized quote within 24 hours."):
    return ('<section class="book" id="book"><div class="center wrap">%s<h2 class="h2 h2--cta">%s</h2>'
            '<p class="lead">%s</p><div class="btns" style="justify-content:center">'
            '<a class="btn btn--solid" href="tel:%s">%s</a><a class="btn" href="mailto:%s">%s</a></div>'
            '<form class="form" data-quote="%s" data-lead-endpoint="%s" method="post">'
            '<label>Name<input name="name" autocomplete="name" required></label>'
            '<label>Phone<input name="phone" type="tel" autocomplete="tel" required></label>'
            '<label>Email<input name="email" type="email" autocomplete="email" required></label>'
            '<label>Event date<input name="event_date" type="date"></label>'
            '<label>Venue or city<input name="venue"></label>'
            '<label>Guest count<input name="guests" inputmode="numeric"></label>'
            '<label class="full">Booth<select name="service"><option value="">Not sure yet — recommend one</option>'
            '<option>Mirror</option><option>360</option><option>Sky 360</option><option>DSLR Digital</option><option>Drop-off booth</option><option>Backdrop only</option></select></label>'
            '<label class="full">Message<textarea name="message"></textarea></label>'
            '<label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
            '<div class="btns full"><button class="btn btn--solid" type="submit">Request my quote</button></div>'
            '<p class="form-msg full" role="status" aria-live="polite"></p>'
            '<p class="form-note">If you\'d rather talk first: call or text us directly at %s. We answer quickly because we\'re local.</p>'
            '</form></div></section>'
            % (LOGO, esc(heading), esc(text), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["email"], esc(LEAD_ENDPOINT), BIZ["phone"]))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))

    addr = "%s, %s, %s %s" % (BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"])
    return ('<footer class="site-footer"><div class="foot-grid"><div class="foot-brand">'
            '<a class="logo logo--full" href="%s" aria-label="%s home">%s</a>'
            '<p>Let’s make your event unforgettable with %s — rated %s from %s Google reviews for photo booth and backdrop rental across Illinois.</p>'
            '<ul><li><a href="tel:%s">%s</a></li><li><a href="mailto:%s">%s</a></li>'
            '<li><a href="%s" rel="noopener">%s</a></li><li>Hours: %s</li>'
            '<li><a href="%s" rel="noopener">Find us on Google</a> · <a href="%s" rel="noopener">Google reviews</a> · '
            '<a href="%s" rel="noopener">Facebook</a></li>'
            '<li>Proud member of the Oswego Area, Batavia, Plano and Sandwich, IL chambers of commerce</li></ul></div>'
            '%s%s%s%s</div><div class="foot-bottom"><span>%s · %s · %s</span><span>© 2026 %s. All rights reserved.</span></div></footer>'
            % (ctx.url("home"), esc(BIZ["short"]), LOGO_FULL % (ctx.asset("assets/logo-dark.webp"), esc(BIZ["name"])), esc(BIZ["name"]), BIZ["rating"], BIZ["reviews"],
               BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], esc(BIZ["gbp"]), addr, BIZ["hours"],
               esc(BIZ["gbp"]), esc(BIZ["gbp_reviews"]), esc(BIZ["facebook"]),
               col("Booths", BOOTHS[:6]), col("Events", EVENTS[:4] + BACKDROPS[:2]), col("Locations", LOCATIONS),
               col("Company", COMPANY), esc(BIZ["name"]), addr, BIZ["phone"], esc(BIZ["name"])))


LB_ID = ORIGIN + "/#localbusiness"
LOCAL_BUSINESS = {
    "@context": "https://schema.org", "@type": "LocalBusiness", "@id": LB_ID,
    "name": BIZ["name"], "url": ORIGIN + "/", "telephone": "+1-630-233-4716", "email": BIZ["email"],
    "logo": ORIGIN + "/assets/logo-light.png",
    "image": ORIGIN + "/" + MEDIA["https://maephotobooth.com/wp-content/uploads/2026/02/image-6-1.webp"]["src"],
    "description": "Mirror, 360, Sky 360 and DSLR digital photo booth and backdrop rental from Montgomery, IL, serving Chicagoland.",
    "address": {"@type": "PostalAddress", "streetAddress": BIZ["street"], "addressLocality": BIZ["city"],
                "addressRegion": BIZ["region"], "postalCode": BIZ["zip"], "addressCountry": "US"},
    "geo": {"@type": "GeoCoordinates", "latitude": BIZ["lat"], "longitude": BIZ["lng"]},
    "openingHoursSpecification": [{"@type": "OpeningHoursSpecification",
                                   "dayOfWeek": ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"],
                                   "opens": "00:00", "closes": "23:59"}],
    "hasMap": BIZ["gbp"],
    "areaServed": [{"@type": "City", "name": c + ", IL"} for c in CITIES],
    "sameAs": [BIZ["gbp"], BIZ["facebook"]],
    "memberOf": [{"@type": "Organization", "name": c} for c in CHAMBERS],
}


def page_title(ctx, fallback):
    return SEO.get(ctx.slug, {}).get("title") or fallback


def page_desc(ctx, fallback):
    return SEO.get(ctx.slug, {}).get("description") or fallback


def document(ctx, title, description, body, og_image=None, extra_ld=()):
    canonical = ORIGIN + "/" + path_of(ctx.slug)
    title, description = norm_name(page_title(ctx, title)), norm_name(page_desc(ctx, description))
    ld = [LOCAL_BUSINESS] + list(extra_ld)
    trail = crumb_trail(ctx)
    if len(trail) > 1:
        ld.append({"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [
            {"@type": "ListItem", "position": i + 1, "name": name, "item": ORIGIN + "/" + path_of(slug)}
            for i, (name, slug) in enumerate(trail)]})
    if ctx.faqs:
        ld.append({"@context": "https://schema.org", "@type": "FAQPage", "mainEntity": [
            {"@type": "Question", "name": f["q"], "acceptedAnswer": {"@type": "Answer", "text": re.sub(r"<[^>]+>", "", f["a"]).strip()}}
            for f in ctx.faqs]})
    og = ('<meta property="og:image" content="%s%s">' % (ORIGIN + "/", og_image)) if og_image else ""
    html = ('<!doctype html>\n<html lang="en"><head><meta charset="utf-8">'
            '<meta name="viewport" content="width=device-width, initial-scale=1">'
            '<title>%s</title><meta name="description" content="%s"><link rel="canonical" href="%s">'
            '<meta property="og:type" content="website"><meta property="og:site_name" content="%s"><meta property="og:title" content="%s"><meta property="og:description" content="%s">'
            '<meta property="og:url" content="%s">%s<meta name="theme-color" content="#1C0710">'
            '<link rel="icon" href="%s" type="image/svg+xml">'
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'
            '<link rel="stylesheet" href="%s">%s</head><body>'
            '<a class="skip" href="#main">Skip to content</a>%s<main id="main">%s</main>%s%s'
            '<script src="%s" defer></script></body></html>\n'
            % (esc(title), esc(description), canonical, esc(BIZ["name"]), esc(title), esc(description), canonical, og,
               ctx.asset("assets/favicon.svg"), ctx.asset("assets/fonts/italiana-latin.woff2"), ctx.asset("assets/css/site.css"),
               "".join('<script type="application/ld+json">%s</script>' % json.dumps(x, ensure_ascii=False).replace("</", "<\\/") for x in ld),
               nav_html(ctx), body, book_html(ctx), footer_html(ctx), ctx.asset("assets/js/site.js")))
    return norm_name(html)


def service_ld(ctx, name):
    """Service markup for a booth or event page, tied to the LocalBusiness."""
    return {"@context": "https://schema.org", "@type": "Service", "name": name, "serviceType": name,
            "url": ORIGIN + "/" + path_of(ctx.slug), "provider": {"@id": LB_ID},
            "areaServed": [{"@type": "City", "name": c + ", IL"} for c in CITIES]}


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


def crumb_trail(ctx):
    if ctx.slug in ("home", "404"):
        return [("Home", "home")]
    trail = [("Home", "home")]
    top = ctx.slug.split("_")[0]
    if ctx.slug in BOOTH_SLUGS:
        trail.append(("Photo booths", "services_photo-booths"))
    elif "_" in ctx.slug and top in SECTION:
        s, label = SECTION[top]
        trail.append((label, s))
    h1 = SEO.get(ctx.slug, {}).get("h1") or ANCHOR.get(ctx.slug) or PAGES.get(ctx.slug, {}).get("title", "").split("|")[0].strip()
    trail.append((h1 or ctx.slug, ctx.slug))
    return trail


def crumbs(ctx):
    trail = crumb_trail(ctx)[:-1]
    parts = ['<a href="%s">%s</a>' % (ctx.url(s), esc(n)) for n, s in trail]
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


# --------------------------------------------------------------------- local modules
SERVICE_PAGES = {s: t for s, t in BOOTHS[:6] + EVENTS[:4]}
SERVICE_PAGES["services_backdrop-rental-for-events"] = "Backdrop Rental for Events"
NEARBY = {
    "Montgomery": ["Aurora", "Oswego", "Plainfield", "Naperville"],
    "Aurora": ["Montgomery", "Naperville", "Oswego", "Plainfield"],
    "Naperville": ["Aurora", "Plainfield", "Downers Grove", "Montgomery"],
    "Oswego": ["Montgomery", "Aurora", "Plainfield"],
    "Plainfield": ["Joliet", "Naperville", "Oswego", "Aurora"],
    "Joliet": ["Plainfield", "Naperville", "Downers Grove"],
    "Chicago": ["Downers Grove", "Naperville", "Joliet"],
    "Downers Grove": ["Naperville", "Chicago", "Aurora"],
}
# The drop-off booth has no page of its own: it is offered next to every list of booths (Mae's own copy calls it the
# "Drop-Off Package": the team brings the booth to the venue and sets it up).
DROP_OFF = ("We deliver and set up the booth, show your point person how it works, and come back at the end to take it down. "
            "A good fit for smaller, informal gatherings.")

DROP_OFF_NOTE = ('<p class="dropoff-note"><strong>Also available: a drop-off booth.</strong> %s <a class="textlink" href="#book">Ask about it '
                 '<span aria-hidden="true">→</span></a></p>' % DROP_OFF)

COLLECTION = [  # booth, page, card photo, heading on the home page whose "Best for" line describes it
    ("Mirror", "mirror-photo-booth-rental", "2025/09/mirror-1.webp", "Mirror Photo booth Service"),
    ("360", "360-photo-booth-rental", "2025/09/360.webp", "360 Photo booth Service"),
    ("Sky 360", "sky-360-photo-booth-rental", "2025/09/360-1.webp", "Sky 360 Photobooth"),
    ("DSLR Digital", "digital-photo-booth-rental", "owner:2026-12/banquet-hall.jpg", "DSLR Digital Photo booth Rental"),
]
UPLOADS = ORIGIN + "/wp-content/uploads/"


def city_of(slug):
    return next(c for c in CITIES if "locations_%s-il" % c.lower().replace(" ", "-") == slug)


def best_for(heading):
    h = html_after(PAGES["home"], heading)
    return next((p.replace("Best for:", "").strip() for p in re.findall(r"<p>(.*?)</p>", h) if p.startswith("Best for")), "")


def city_booths_band(ctx, slug):
    def band(tone):
        city = city_of(slug)
        cards = "".join('<div class="card">%s<h3 class="h4">%s Photo Booth</h3><p class="bestfor" style="margin:0">Best for · %s</p>'
                        '<div class="btns"><a class="textlink" href="%s">%s photo booth rental in %s <span aria-hidden="true">→</span></a></div></div>'
                        % (media_html(img if img.startswith("owner:") else UPLOADS + img, ctx, "", "frame--4x3"), name, esc(best_for(h)), ctx.url(page), name, city)
                        for name, page, img, h in COLLECTION)
        return ('<section class="band%s"><div class="wrap stack"><div><p class="eyebrow">Our booths</p>'
                '<h2 class="h2">Photo booths we bring to %s</h2></div><div class="cards">%s</div>'
                '%s</div></section>'
                % (" band--alt" if tone else "", city, cards, DROP_OFF_NOTE))
    return band


def local_band(ctx, slug, tone):
    """Venues and vendors we recommend in the city: local knowledge, not a list of past events."""
    city = city_of(slug)
    data = LOCAL[city]
    venues = "".join('<li><span><strong>%s</strong><br><span class="muted">%s</span></span></li>' % (esc(n), esc(d)) for n, d in data["venues"])
    vendors = "".join('<li><span><strong>%s</strong> · %s<br><span class="muted">%s</span></span></li>' % (esc(n), esc(k), esc(d))
                      for n, k, d in data["vendors"])
    return ('<section class="band%s"><div class="wrap stack"><div><p class="eyebrow">Local recommendations</p>'
            '<h2 class="h2">Venues &amp; vendors we recommend in %s</h2></div>'
            '<div class="split"><div class="split-body"><h3 class="h3">%s venues</h3><ul class="diamonds">%s</ul></div>'
            '<div class="split-body"><h3 class="h3">%s-area vendors</h3><ul class="diamonds">%s</ul>'
            '<p class="muted" style="font-size:14px">Independent businesses we suggest to hosts planning in %s; '
            'we are not affiliated with them. Check availability with each one directly, and ask your venue about photo booth space and power.</p>'
            '</div></div></div></section>'
            % (" band--alt" if tone else "", city, city, venues, city, vendors, city))


def city_map_band(ctx, slug, tone):
    """Map and nearby areas: the route from our Montgomery base, or the listing itself for the home city."""
    city = city_of(slug)
    if city == BIZ["city"]:
        src, cap = BIZ["map_embed"], "Mae Photo Booths LLC on Google Maps, %s, %s, %s" % (BIZ["street"], BIZ["city"], BIZ["region"])
    else:
        src = ("https://maps.google.com/maps?saddr=%s&daddr=%s&output=embed"
               % (re.sub(r"\s+", "+", "%s, %s, %s %s" % (BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"])), city.replace(" ", "+") + ",+IL"))
        cap = "Route from our Montgomery base to %s, IL" % city
    near = "".join('<a href="%s"><span>Photo booth rental in %s, IL</span><span class="arrow" aria-hidden="true">→</span></a>'
                   % (ctx.url("locations_%s-il" % c.lower().replace(" ", "-")), c) for c in NEARBY[city])
    return ('<section class="band%s"><div class="wrap split"><div class="split-head"><p class="eyebrow">Getting to you</p>'
            '<h2 class="h2">%s and nearby areas</h2><p class="prose" style="margin-top:14px">%s is based at %s, %s, %s %s. '
            '<a href="%s" rel="noopener">See us on Google</a>.</p><div class="linklist" style="margin-top:24px">%s'
            '<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div>'
            '<div class="split-body"><figure class="map"><iframe src="%s" title="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
            '<figcaption>%s</figcaption></figure></div></div></section>'
            % (" band--alt" if tone else "", city, esc(BIZ["name"]), BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"],
               esc(BIZ["gbp"]), near, ctx.url("locations"), esc(src), esc(cap), esc(cap)))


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
    seo = SEO.get(slug, {})
    title, sub = seo.get("h1", title), seo.get("sub", sub)
    if re.match(r"(?i)interactive photo", eyebrow):
        eyebrow = ""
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
    extra = []
    is_city = slug.startswith("locations_")
    if is_city and not any("class=\"cards\"" in p for p in parts):
        extra.append(city_booths_band(ctx, slug))
    if is_city:
        extra.append(lambda t: local_band(ctx, slug, t))
    if (slug in SERVICE_PAGES or is_city) and not any('class="reviews"' in p for p in parts):
        extra.append(lambda t: reviews_band(ctx, t))
    if is_city:
        extra.append(lambda t: city_map_band(ctx, slug, t))
    # new modules go before a closing call-out band ("Call or text…", "Ready to…"), not after it
    tail = []
    if len(parts) > 2 and re.search(r"(?i)<h[23][^>]*>[^<]*(call or text|ready to|secure your date|booking an?)", parts[-1]) \
            and "<details" not in parts[-1]:
        tail = [parts.pop()]
        tone -= 1
    for e in extra:
        parts.append(e(tone % 2 == 1) if callable(e) else e)
        tone += 1
    for t in tail:
        parts.append(re.sub(r'^<section class="band( band--alt)?"', '<section class="band%s"' % (" band--alt" if tone % 2 else ""), t))
    ld = [service_ld(ctx, SERVICE_PAGES[slug])] if slug in SERVICE_PAGES else []
    og = MEDIA.get(img["src"], {}).get("src") if img else None
    write(slug, document(ctx, page["title"], page["description"], "".join(parts), og, ld))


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
        cards.append('<article class="card">%s<h2 class="h4"><a href="%s">%s</a></h2><p class="muted" style="margin:0">%s</p></article>'
                     % (m, ctx.url(s), esc(post["title"]), esc(excerpt(post["html"]))))
    faq = next((x for x in leaves([b for b in page["bands"]]) if x["t"] == "faq"), None) if False else None
    faqs = [x for b in page["bands"] for x in leaves(b["children"]) if x["t"] == "faq"]
    parts = [page_hero(ctx, SEO["blog"]["h1"], SEO["blog"]["sub"], eyebrow="Blog"),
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
            '<h1 class="eyebrow" style="margin:0">Photo booth rental in Montgomery, IL &amp; Chicagoland</h1>'
            '<p class="h1">Every night <em>deserves</em> a close-up.</p>'
            '<p class="lead">Mirror, 360, Sky 360 and DSLR digital booths hosted by a trained attendant across Illinois, plus a drop-off booth for smaller gatherings.</p>'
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
                  '<a class="btn" href="%s">About Mae Photo Booths</a></div></div><div class="row-media">%s</div></div></div></section>'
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
        ("IV", "DSLR Digital", "digital-photo-booth-rental", "owner:2026-12/banquet-hall.jpg", "DSLR Digital Photo booth Rental",
         "DSLR digital photo booth with a mirrorless camera"),
    ]
    rows = []
    for i, (num, name, slug, img, src_heading, alt) in enumerate(collection):
        body, best = booth_desc(src_heading)
        rows.append('<div class="row%s"><div class="row-media">%s</div><div class="row-text"><div class="numeral" aria-hidden="true">%s</div>'
                    '<h3 class="h2" style="font-size:60px">%s</h3><div class="prose">%s</div>%s'
                    '<div class="btns"><a class="textlink" href="%s">%s photo booth rental <span aria-hidden="true">→</span></a></div></div></div>'
                    % (" row--flip" if i % 2 else "", media_html(img, ctx, alt, "frame--16x10"), num, name, rewrite_html(body, ctx),
                       '<p class="bestfor" style="margin:0">Best for · %s</p>' % esc(best) if best else "", ctx.url(slug), name))
    booths = ('<section class="band" id="booths" style="padding-bottom:40px"><div class="wrap--wide"><p class="eyebrow">The collection</p>'
              '<h2 class="h2 h2--xl" style="margin-bottom:30px">Four booths. One standard.</h2><div class="rows" style="border-bottom:0">%s</div>'
              '<div class="cta-strip dropoff"><div><p class="eyebrow">Also available</p><h3 class="h3">Drop-off booth</h3><p>%s</p></div>'
              '<div class="btns"><a class="btn" href="#book">Ask about the drop-off booth</a><a class="textlink" href="%s">Attended or drop-off? <span aria-hidden="true">→</span></a></div></div></div></section>'
              % ("".join(rows), esc(DROP_OFF), ctx.url("photo-booth-attendant-service")))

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
                    '<div class="btns"><a class="btn" href="%s">Customer testimonials</a><a class="btn" href="%s" rel="noopener">Read all reviews on Google</a></div></div>%s</div></section>'
                    % (BIZ["reviews"], ctx.url("testimonials"), esc(BIZ["gbp_reviews"]), reviews_html(ctx)))

    # --- locations (design)
    locs = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), c)
                   for (s, _), c in zip(LOCATIONS, CITIES))
    locations = ('<section class="band band--alt" id="areas"><div class="wrap split"><div class="split-head"><p class="eyebrow">Locations</p>'
                 '<h2 class="h2">Montgomery, and all of Chicagoland</h2><p class="prose" style="margin-top:14px">DuPage, Kane, Will and Kendall counties. '
                 'If your venue is not listed, contact us with your location — we serve a wide radius and won’t turn down an event without checking logistics first.</p>'
                 '</div><div class="split-body"><div class="linklist">%s</div></div></div></section>' % locs)

    # --- FAQ (Kaleb)
    faq_band = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">FAQs</p><h2 class="h2">Frequently asked questions</h2>'
                '<div class="btns" style="margin-top:30px"><a class="btn" href="%s">See the 360 photo booth in action</a></div></div>'
                '<div class="split-body">%s</div></div></section>' % (ctx.url("360-photo-booth-rental"), faq_html(faq["items"], ctx)))

    body = hero + intro_band + booths + callout + included_band + why_band + occasions + gallery_band + reviews_band + locations + faq_band
    write("home", document(ctx, page["title"], page["description"], body, MEDIA[U + "2026/02/image-6-1.webp"]["src"]))


# --------------------------------------------------------------------- contact and 404
def build_contact():
    slug = "contact-us"
    ctx = Ctx(slug)
    seo = SEO[slug]
    addr = "%s, %s, %s %s" % (BIZ["street"], BIZ["city"], BIZ["region"], BIZ["zip"])
    areas = "".join('<a href="%s"><span>Photo booth rental in %s</span><span class="arrow" aria-hidden="true">→</span></a>'
                    % (ctx.url(s), esc(t)) for s, t in LOCATIONS)
    details = ('<dl class="nap">'
               '<div><dt>Business</dt><dd>%s</dd></div>'
               '<div><dt>Call or text</dt><dd><a href="tel:%s">%s</a></dd></div>'
               '<div><dt>Email</dt><dd><a href="mailto:%s">%s</a></dd></div>'
               '<div><dt>Address</dt><dd><a href="%s" rel="noopener">%s</a></dd></div>'
               '<div><dt>Hours</dt><dd>%s</dd></div>'
               '<div><dt>Reviews</dt><dd><a href="%s" rel="noopener">%s ★ from %s Google reviews</a> · <a href="%s" rel="noopener">Facebook</a></dd></div>'
               '</dl>' % (esc(BIZ["name"]), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], esc(BIZ["gbp"]), addr, BIZ["hours"],
                          esc(BIZ["gbp_reviews"]), BIZ["rating"], BIZ["reviews"], esc(BIZ["facebook"])))
    body = (page_hero(ctx, seo["h1"], "Call or text for the fastest answer, or send your date below and we'll reply with an itemized quote within 24 hours.",
                      btns=[{"text": "Call or text " + BIZ["phone"], "href": "tel:" + BIZ["tel"]}, {"text": "Request a quote", "href": "#book"}])
            + '<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Reach us</p>'
              '<h2 class="h2">%s</h2>%s<div class="btns" style="margin-top:28px"><a class="btn" href="%s" rel="noopener">Find us on Google</a>'
              '<a class="btn" href="%s" rel="noopener">Write a Google review</a></div></div>'
              '<div class="split-body"><figure class="map"><iframe src="%s" title="%s on Google Maps" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
              '<figcaption>%s on Google Maps</figcaption></figure></div></div></section>'
            % (esc(BIZ["name"]), details, esc(BIZ["gbp"]), esc(BIZ["review"]), esc(BIZ["map_embed"]), esc(BIZ["name"]), esc(BIZ["name"]))
            + '<section class="band band--alt"><div class="wrap split"><div class="split-head"><p class="eyebrow">Service area</p>'
              '<h2 class="h2">Montgomery and all of Chicagoland</h2><p class="prose" style="margin-top:14px">We are based in Montgomery and bring our booths '
              'to Kane, Kendall, DuPage, Will and Cook counties. If your venue is not listed, call us with your location; we serve a wide radius.</p></div>'
              '<div class="split-body"><div class="linklist">%s<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div></div></section>'
            % (areas, ctx.url("locations")))
    write(slug, document(ctx, "", "", body))


def build_404():
    ctx = Ctx("404")
    ctx.pre = "/"  # served for any missing URL, so assets and links are root-relative
    ctx.url = lambda slug, anchor="": "/" + path_of(slug) + anchor if slug != "home" else "/" + anchor
    links = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), esc(t))
                    for s, t in [("services_photo-booths", "Compare our photo booths"), ("events", "Photo booths for every event"),
                                 ("services_backdrops", "Backdrop styles"), ("locations", "Service areas"),
                                 ("gallery", "Gallery"), ("contact-us", "Contact us")])
    body = ('<section class="page-hero"><div class="hero-inner"><p class="eyebrow" style="margin:0">Error 404</p>'
            '<h1 class="h1 h1--page">This page has left the party</h1><p class="lead">The link may be old or mistyped. '
            'These pages will get you back on track, or call us at %s.</p></div></section>'
            '<section class="band"><div class="wrap"><div class="linklist">%s</div></div></section>' % (BIZ["phone"], links))
    html = document(ctx, "Page not found" + " | " + BIZ["name"], "This page could not be found.", body)
    html = html.replace('<link rel="canonical" href="%s/404/">' % ORIGIN, '<meta name="robots" content="noindex">')
    html = re.sub(r'<meta property="og:url"[^>]*>', "", html)
    with open(os.path.join(OUT, "404.html"), "w", encoding="utf-8") as f:
        f.write(html)


def main():
    with open(os.path.join(OUT, "assets", "favicon.svg"), "w") as f:
        f.write('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#1C0710"/>'
                '<g fill="none" stroke="#C42A40" stroke-width="5.5">' + MARK_PATHS + '</g></svg>')
    build_home()
    for slug, page in PAGES.items():
        if slug == "home":
            continue
        if slug == "blog":
            build_blog_index()
        elif slug == "contact-us":
            build_contact()
        elif "post" in page:
            build_post(slug)
        else:
            build_generic(slug)
    with open(os.path.join(OUT, "sitemap.xml"), "w") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
                % "".join("  <url><loc>%s/%s</loc></url>\n" % (ORIGIN, path_of(s)) for s in sorted(PAGES)))
    with open(os.path.join(OUT, "robots.txt"), "w") as f:
        f.write("User-agent: *\nAllow: /\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    build_404()
    for w in sorted(WARN):
        print("warning:", w, file=sys.stderr)
    print("built", len(PAGES), "pages")


if __name__ == "__main__":
    main()
