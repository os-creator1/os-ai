#!/usr/bin/env python3
"""Build the Weddings and Events by Daniel static site.

Usage: python3 -I tools/build.py            (run from sites/weddingsbydaniel)

Reads content/*.json and writes site/**/index.html. The page layout, modules and renderer are the ones
of sites/maephotobooth (the "Midnight glam" layout), recoloured in Daniel's black and gold
(site/assets/css/site.css). Content comes only from Daniel's own sites, weddingsandeventsbydaniel.com
and your-elitedj.com (the DJ company Weddings by Daniel is part of), and from the client testimonials
on them. Pages that existed on the old Wix site keep their URLs (/about, /ceremony, /testimonials, /contact).

Home-page module order: announcement bar, header, hero, introduction, the services, an availability
call-out, what every booking includes, why us, event types, gallery, reviews, areas served, FAQs, a
booking form and a full footer.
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
ORIGIN = "https://weddingsandeventsbydaniel.com"

# Daniel has no Google Business Profile under this name (checked 10 Dec 2026): the Maps listings with his phone
# number are named "Your Elite Dj and Events". The site therefore shows no street address, hours or Google links
# until he confirms them (see SEO-AUDIT.md). Name, phone and email are the ones on weddingsandeventsbydaniel.com;
# the Victorville base is the city of his WeddingWire and Yelp listings.
BIZ = {
    "name": "Weddings and Events by Daniel",
    "short": "Weddings by Daniel",
    "phone": "(909) 929-2017",
    "tel": "+19099292017",
    "email": "danny@your-elitedj.com",
    "city": "Victorville",
    "region": "CA",
    "map_embed": "https://maps.google.com/maps?q=Victorville,+CA&output=embed",
    "weddingwire": "https://www.weddingwire.com/reviews/your-elite-dj-llc-victorville/65fc1853ddf861e6.html",
    "rating": "5.0",
    "partner": "https://your-elitedj.com/",
}

SERVICES = [
    ("wedding-planning-coordination", "Wedding Planning & Coordination"),
    ("ceremony", "Wedding Officiant"),
    ("wedding-dj-mc", "Wedding DJ & MC"),
    ("photo-booth-360-booth", "Photo Booth & 360 Booth"),
    ("uplighting-monogram-gobo", "Uplighting, Monogram & Gobo"),
    ("cold-sparks-dancing-on-a-cloud", "Cold Sparks & Dancing on a Cloud"),
    ("wedding-services", "All Wedding Services & Packages"),
]
EVENTS = [
    ("events_weddings", "Weddings"),
    ("events_quinceaneras", "Quinceañeras"),
    ("events_corporate-events", "Corporate Events"),
    ("events_school-events", "School Dances & Proms"),
    ("events_birthdays-private-parties", "Birthdays & Private Parties"),
    ("events", "All Events"),
]
CITIES = ["Victorville", "Hesperia", "Apple Valley", "San Bernardino", "Riverside", "San Diego"]
LOCATIONS = [("locations_%s-ca" % c.lower().replace(" ", "-"), c + ", CA") for c in CITIES]
COMPANY = [("about", "About Daniel"), ("testimonials", "Testimonials"), ("gallery", "Gallery"), ("contact", "Contact")]

SECTION = {"events": ("events", "Events"), "locations": ("locations", "Locations")}
SERVICE_SLUGS = {s for s, _ in SERVICES[:6]}

# Daniel's logo is a promotional graphic (the phone number and service icons are part of it), so the header uses
# its lettering instead: "Weddings & Events" in script, "by Daniel" in capitals, in the logo's gold.
LOGO = '<span class="wordmark"><b>Weddings <small>&amp;</small> Events</b><i>by Daniel</i></span>'
LOGO_FULL = '<img src="%s" width="300" height="200" loading="lazy" decoding="async" alt="%s logo: DJ, photo booth, 360 booth, cold sparks, lighting, live sound and wedding officiant">'

EMOJI = re.compile("[\U0001F000-\U0001FFFF☀-➿⬀-⯿️]+")
WARN = set()


def esc(s):
    return H.escape(s or "", quote=True)


NAME_RE = re.compile(r"\bweddings\s+(?:(and|&(?:amp;)?)\s+events\s+)?by\s+daniel\b", re.I)


def norm_name(text):
    """One spelling of the business name everywhere: "Weddings and Events by Daniel", short "Weddings by Daniel".

    The old site mixed "Weddings By Daniel", "Weddings and Events By Daniel" and others. Customer quotes
    (blockquotes) are left as written."""
    def fix(m):
        return BIZ["name"] if m.group(1) else BIZ["short"]
    parts = re.split(r"(<blockquote.*?</blockquote>)", text, flags=re.S)
    return "".join(p if p.startswith("<blockquote") else NAME_RE.sub(fix, p) for p in parts)


def load(name):
    data = json.load(open(os.path.join(CONTENT, name + ".json"), encoding="utf-8"))
    # Approved SEO title/description changes (Agency SEO). Kept apart from _seo.json so regenerating content keeps them.
    overrides = os.path.join(CONTENT, "_seo_overrides.json")
    if name == "_seo" and os.path.exists(overrides):
        for slug, fields in json.load(open(overrides, encoding="utf-8")).items():
            if slug in data:
                data[slug].update(fields)
    return data


MEDIA = load("_media")      # original URL -> local file (tools/media.py, tools/name_media.py)
REVIEWS = load("_reviews")  # the client testimonials on weddingsandeventsbydaniel.com, word for word
SEO = load("_seo")          # per-page title, description and subtitle
ALT = load("_alt")          # alt text for every photo and video, written from the images
LOCAL = load("_local")      # venues and vendors recommended on each city page

# Leads: the quote form posts into the business's MotionGrove account (sites/site-leads.json, app/Library/SiteLeads).
SITE_KEY = os.path.basename(ROOT)
_leads = json.load(open(os.path.join(ROOT, "..", "site-leads.json"), encoding="utf-8"))
LEAD_ENDPOINT = (_leads["endpoint"] + SITE_KEY) if SITE_KEY in _leads.get("sites", {}) else ""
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
    """Point links written as site paths ("/ceremony/") or full weddingsandeventsbydaniel.com URLs at the pages."""
    if not href:
        return "#"
    href = href.strip()
    if href.startswith("tel:"):
        return "tel:" + BIZ["tel"]
    m = re.match(r"(?:https?://(?:www\.)?weddingsandeventsbydaniel\.com)?(/[^?#]*)([?#].*)?$", href)
    if m:
        slug = page_for_path(m.group(1))
        if slug:
            anchor = m.group(2) if m.group(2) and m.group(2).startswith("#") else ""
            return ctx.url(slug, anchor)
        WARN.add("unmapped link " + href)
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
ANCHOR = dict([(s, t) for s, t in SERVICES[:6] + EVENTS[:5] + COMPANY] +
              [(s, "Wedding planner & DJ in " + t) for s, t in LOCATIONS] +
              [("wedding-services", "Wedding services & packages"), ("events", "Every event we cover"),
               ("locations", "All service areas"), ("home", "Home")])


def target_slug(href):
    m = re.match(r"(?:https?://(?:www\.)?weddingsandeventsbydaniel\.com)?(/[^?#]*)", href or "")
    return page_for_path(m.group(1)) if m else None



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




# The three testimonials on weddingsandeventsbydaniel.com are the only reviews the site quotes (word for word,
# typos included). A page with a topic leads with the testimonial that mentions it.
REVIEW_TOPICS = {
    "ceremony": r"translated our ceremony",
    "wedding-planning-coordination": r"organizing",
    "photo-booth-360-booth": r"Photobooth",
    "uplighting-monogram-gobo": r"uplighting",
    "cold-sparks-dancing-on-a-cloud": r"sparkler",
    "events_weddings": r"rehearsal",
    "events_birthdays-private-parties": r"mic",
}


def pick_reviews(slug, n=2):
    """Two of the testimonials, chosen at random but seeded by the page so rebuilds don't reshuffle them."""
    rng = random.Random(slug)
    topic = REVIEW_TOPICS.get(slug)
    lead = [] if not topic else [r for r in REVIEWS if re.search(topic, r["text"])][:1]
    return lead + rng.sample([r for r in REVIEWS if r not in lead], n - len(lead))


def reviews_html(ctx, limit=None, reviews=None):
    cards = []
    for r in (reviews or REVIEWS[:limit]):
        cards.append('<figure class="card" style="margin:0"><blockquote class="quote %s">%s</blockquote>'
                     '<figcaption class="who">%s · %s</figcaption></figure>'
                     % ("quote--sm" if len(r["text"]) > 160 else "", esc(r["text"]), esc(r["name"]), esc(r["source"])))
    return '<div class="reviews">%s</div>' % "".join(cards)


def review_links(ctx=None):
    t = '<a class="btn" href="%s">All client testimonials</a>' % ctx.url("testimonials") if ctx and ctx.slug != "testimonials" else ""
    return ('<div class="btns">%s<a class="btn" href="%s" rel="noopener">Read our reviews on WeddingWire</a></div>'
            % (t, esc(BIZ["weddingwire"])))


def reviews_band(ctx, tone):
    """Two testimonials on service, event and city pages, where people decide."""
    return ('<section class="band%s"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">Client testimonials · %s ★ on WeddingWire</p>'
            '<h2 class="h2">What couples say about %s</h2></div>%s</div>%s</div></section>'
            % (" band--alt" if tone else "", BIZ["rating"], esc(BIZ["short"]), review_links(ctx),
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
        return reviews_html(ctx) + review_links(ctx)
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

    left = dd("Services", SERVICES) + dd("Events", EVENTS) + '<a href="%s">About</a>' % ctx.url("about")
    right = dd("Locations", LOCATIONS + [("locations", "All Locations")]) + \
        '<a href="%s">Gallery</a><a class="btn btn--sm" href="%s">Get a quote</a>' % (ctx.url("gallery"), "#book")
    groups = [("Services", SERVICES), ("Events", EVENTS), ("Locations", LOCATIONS + [("locations", "All Locations")]),
              ("Company", [("home", "Home")] + COMPANY)]
    mobile = "".join('<h2>%s</h2>%s' % (g, "".join('<a href="%s">%s</a>' % (ctx.url(s), esc(t)) for s, t in items))
                     for g, items in groups)
    return ('<div class="announce"><a href="%s" rel="noopener">Rated %s ★ on WeddingWire</a> · Call or text <a href="tel:%s">%s</a></div>'
            '<header class="site-header"><nav class="nav" aria-label="Primary">%s</nav>'
            '<a class="logo" href="%s" aria-label="%s home">%s</a>'
            '<nav class="nav nav--right" aria-label="Secondary">%s</nav>'
            '<button type="button" class="menu-toggle" data-menu aria-expanded="false" aria-controls="mobile-nav">Menu</button></header>'
            '<nav class="mobile-nav" id="mobile-nav" aria-label="Mobile"><button type="button" class="menu-toggle close" data-menu aria-expanded="false">Close</button>%s'
            '<a class="btn btn--solid" style="margin-top:34px;font-family:var(--text);font-size:13px" href="#book" data-menu>Get a quote</a></nav>'
            % (esc(BIZ["weddingwire"]), BIZ["rating"], BIZ["tel"], BIZ["phone"], left, ctx.url("home"), esc(BIZ["name"]), LOGO, right, mobile))


def book_html(ctx, heading="Check your date",
              text="Tell us your event date, venue and guest count, and which services you have in mind. Daniel will put the right team together and send you a quote."):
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
            '<label class="full">Service<select name="service"><option value="">Not sure yet, recommend a package</option>'
            '<option>Full Service wedding package</option><option>Wedding planning &amp; coordination</option>'
            '<option>Wedding officiant</option><option>DJ &amp; MC</option><option>Photo booth / 360 booth</option>'
            '<option>Uplighting &amp; monogram</option><option>Cold sparks / dancing on a cloud</option></select></label>'
            '<label class="full">Message<textarea name="message"></textarea></label>'
            '<label class="hp" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label>'
            '<div class="btns full"><button class="btn btn--solid" type="submit">Request my quote</button></div>'
            '<p class="form-msg full" role="status" aria-live="polite"></p>'
            '<p class="form-note">Rather talk first? Call or text Daniel at %s.</p>'
            '</form></div></section>'
            % (LOGO, esc(heading), esc(text), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["email"], esc(LEAD_ENDPOINT), BIZ["phone"]))


def footer_html(ctx):
    def col(title, items):
        return '<div><h2>%s</h2><ul>%s</ul></div>' % (title, "".join('<li><a href="%s">%s</a></li>' % (ctx.url(s), esc(t)) for s, t in items))

    return ('<footer class="site-footer"><div class="foot-grid"><div class="foot-brand">'
            '<a class="logo logo--full" href="%s" aria-label="%s home">%s</a>'
            '<p>Wedding planning, officiant, DJ and MC, photo booths and lighting from the High Desert, across Southern California and Las Vegas. In events since 1996.</p>'
            '<ul><li><a href="tel:%s">%s</a> (call or text)</li><li><a href="mailto:%s">%s</a></li>'
            '<li>Based in %s, %s · serving Southern California and Las Vegas</li>'
            '<li><a href="%s" rel="noopener">Reviews on WeddingWire</a> · <a href="%s" rel="noopener">Your Elite DJ</a></li>'
            '<li>A sub-company of Your Elite DJ and Elite Group LLC</li></ul></div>'
            '%s%s%s%s</div><div class="foot-bottom"><span>%s · %s, %s · %s</span><span>© 2026 %s. All rights reserved.</span></div></footer>'
            % (ctx.url("home"), esc(BIZ["name"]), LOGO_FULL % (ctx.asset("assets/logo.webp"), esc(BIZ["name"])),
               BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["city"], BIZ["region"],
               esc(BIZ["weddingwire"]), esc(BIZ["partner"]),
               col("Services", SERVICES[:6]), col("Events", EVENTS[:5]), col("Locations", LOCATIONS),
               col("Company", COMPANY), esc(BIZ["name"]), BIZ["city"], BIZ["region"], BIZ["phone"], esc(BIZ["name"])))


HERO = "https://your-elitedj.com/wp-content/uploads/2020/12/Best-dj-near-me-wedding-quinceanera-dj-and-photo-booth-for-birthdays-party-san-bernardino-victorville-apple-valley-riverside-san-diego-LA-OC-green-screen-uplights-with-dj-near-me.jpg#cropped"
AREA = [{"@type": "City", "name": c + ", CA"} for c in CITIES] + \
       [{"@type": "Place", "name": n} for n in ("Los Angeles County, CA", "Orange County, CA", "Las Vegas, NV")]
LB_ID = ORIGIN + "/#localbusiness"
LOCAL_BUSINESS = {
    "@context": "https://schema.org", "@type": "LocalBusiness", "@id": LB_ID,
    "name": BIZ["name"], "alternateName": BIZ["short"], "url": ORIGIN + "/", "telephone": "+1-909-929-2017", "email": BIZ["email"],
    "logo": ORIGIN + "/assets/logo.png",
    "image": ORIGIN + "/" + MEDIA[HERO]["src"],
    "description": "Wedding planning and coordination, wedding officiant, DJ and MC, photo booths and lighting for weddings, "
                   "quinceañeras and company events, based in Victorville, CA.",
    "address": {"@type": "PostalAddress", "addressLocality": BIZ["city"], "addressRegion": BIZ["region"], "addressCountry": "US"},
    "areaServed": AREA,
    "parentOrganization": {"@type": "Organization", "name": "Your Elite DJ", "url": BIZ["partner"]},
    "sameAs": [BIZ["weddingwire"]],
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
            '<meta property="og:url" content="%s">%s<meta name="theme-color" content="#0C0B09">'
            '<link rel="icon" href="%s" type="image/svg+xml">'
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>'
            '<link rel="stylesheet" href="%s">%s</head><body>'
            '<a class="skip" href="#main">Skip to content</a>%s<main id="main">%s</main>%s%s'
            '<script src="%s" defer></script></body></html>\n'
            % (esc(title), esc(description), canonical, esc(BIZ["name"]), esc(title), esc(description), canonical, og,
               ctx.asset("assets/favicon.svg"), ctx.asset("assets/fonts/italiana-latin.woff2"), ctx.asset("assets/fonts/dancing-script-latin.woff2"), ctx.asset("assets/css/site.css"),
               "".join('<script type="application/ld+json">%s</script>' % json.dumps(x, ensure_ascii=False).replace("</", "<\\/") for x in ld),
               nav_html(ctx), body, book_html(ctx), footer_html(ctx), ctx.asset("assets/js/site.js")))
    return norm_name(html)


def service_ld(ctx, name):
    """Service markup for a service or event page, tied to the LocalBusiness."""
    return {"@context": "https://schema.org", "@type": "Service", "name": name, "serviceType": name,
            "url": ORIGIN + "/" + path_of(ctx.slug), "provider": {"@id": LB_ID},
            "areaServed": AREA}




def write(slug, html):
    d = os.path.join(OUT, path_of(slug))
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "index.html"), "w", encoding="utf-8") as f:
        f.write(html)


LOGO_RE = re.compile(r"(?i)logo|badge|award")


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
    if ctx.slug in SERVICE_SLUGS:
        trail.append(("Wedding services", "wedding-services"))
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
SERVICE_PAGES = {s: t for s, t in SERVICES[:6] + EVENTS[:5]}
HUBS = {"wedding-services", "events", "locations", "about"}  # overview pages also show two testimonials
NEARBY = {
    "Victorville": ["Hesperia", "Apple Valley", "San Bernardino"],
    "Hesperia": ["Victorville", "Apple Valley", "San Bernardino"],
    "Apple Valley": ["Victorville", "Hesperia", "San Bernardino"],
    "San Bernardino": ["Riverside", "Hesperia", "Victorville"],
    "Riverside": ["San Bernardino", "San Diego", "Hesperia"],
    "San Diego": ["Riverside", "San Bernardino", "Victorville"],
}
HOME = PAGES.pop("home")
COLLECTION = HOME["collection"]  # [name, page, photo, description, best for]


def city_of(slug):
    return next(c for c in CITIES if "locations_%s-ca" % c.lower().replace(" ", "-") == slug)


def city_slug(city):
    return "locations_%s-ca" % city.lower().replace(" ", "-")


def city_services_band(ctx, slug):
    def band(tone):
        city = city_of(slug)
        cards = "".join('<div class="card">%s<h3 class="h4">%s</h3><p class="bestfor" style="margin:0">Best for · %s</p>'
                        '<div class="btns"><a class="textlink" href="%s">%s in %s <span aria-hidden="true">→</span></a></div></div>'
                        % (media_html(img, ctx, "", "frame--4x3"), esc(name), esc(best), ctx.url(page), esc(ANCHOR[page]), city)
                        for name, page, img, _, best in COLLECTION)
        return ('<section class="band%s"><div class="wrap stack"><div><p class="eyebrow">Our services</p>'
                '<h2 class="h2">What we bring to %s</h2></div><div class="cards">%s</div></div></section>'
                % (" band--alt" if tone else "", city, cards))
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
            '<p class="muted" style="font-size:14px">Independent businesses we suggest to couples and families planning in %s; '
            'we are not affiliated with them. Check availability with each one directly, and ask your venue about load-in times, '
            'power and its rules on fog and cold sparks.</p>'
            '</div></div></div></section>'
            % (" band--alt" if tone else "", city, city, venues, city, vendors, city))


def city_map_band(ctx, slug, tone):
    """Map and nearby areas: the drive from our Victorville base, or Victorville itself for the home city."""
    city = city_of(slug)
    if city == BIZ["city"]:
        src, cap = BIZ["map_embed"], "Victorville, CA, home base of %s" % BIZ["name"]
    else:
        src = "https://maps.google.com/maps?saddr=Victorville,+CA&daddr=%s,+CA&output=embed" % city.replace(" ", "+")
        cap = "Route from our Victorville base to %s, CA" % city
    near = "".join('<a href="%s"><span>Wedding planner &amp; DJ in %s, CA</span><span class="arrow" aria-hidden="true">→</span></a>'
                   % (ctx.url(city_slug(c)), c) for c in NEARBY[city])
    return ('<section class="band%s"><div class="wrap split"><div class="split-head"><p class="eyebrow">Getting to you</p>'
            '<h2 class="h2">%s and nearby areas</h2><p class="prose" style="margin-top:14px">%s is based in Victorville in the High Desert. '
            'Call or text <a href="tel:%s">%s</a> with your venue and date.</p><div class="linklist" style="margin-top:24px">%s'
            '<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div>'
            '<div class="split-body"><figure class="map"><iframe src="%s" title="%s" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
            '<figcaption>%s</figcaption></figure></div></div></section>'
            % (" band--alt" if tone else "", city, esc(BIZ["name"]), BIZ["tel"], BIZ["phone"], near, ctx.url("locations"),
               esc(src), esc(cap), esc(cap)))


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
        extra.append(city_services_band(ctx, slug))
    if is_city:
        extra.append(lambda t: local_band(ctx, slug, t))
    if (slug in SERVICE_PAGES or is_city or slug in HUBS) and not any('class="reviews"' in p for p in parts):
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




# --------------------------------------------------------------------- home
def build_home():
    page = HOME
    ctx = Ctx("home")

    # --- hero
    hero = ('<section class="hero" id="top"><div class="hero-bg">%s</div><div class="hero-inner">'
            '<h1 class="eyebrow" style="margin:0">Wedding planner, officiant &amp; DJ in Victorville, CA &amp; the High Desert</h1>'
            '<p class="h1">Let’s keep <em>your</em> beat.</p>'
            '<p class="lead">Planning, ceremony, DJ, photo booth and lighting from one team, in events since 1996.</p>'
            '<div class="btns"><a class="btn btn--solid" href="#book">Get your quote</a>'
            '<a class="hero-meta" href="%s">%s ★ on WeddingWire · client testimonials</a></div></div></section>'
            % (re.sub(r'^<figure[^>]*>|</figure>$', "", media_html(HERO, ctx, "", "", eager=True)), ctx.url("testimonials"), BIZ["rating"]))

    # --- introduction
    intro_band = ('<section class="band"><div class="wrap"><div class="row" style="border:0;padding:0">'
                  '<div class="row-text"><p class="eyebrow">Introduction · Victorville, California</p>'
                  '<h2 class="h3">Wedding planner, officiant and DJ for weddings, quinceañeras and company events</h2>'
                  '<div class="prose">%s</div><div class="btns"><a class="btn btn--solid" href="#book">Get your free quote</a>'
                  '<a class="btn" href="%s">About Daniel</a></div></div><div class="row-media">%s</div></div></div></section>'
                  % (rewrite_html(page["intro"], ctx), ctx.url("about"),
                     media_html(next(k for k in MEDIA if MEDIA[k]["src"].startswith("media/daniel-officiating-desert")), ctx)))

    # --- the collection: one row per main service
    rows = []
    for i, (name, slug, img, desc, best) in enumerate(COLLECTION):
        rows.append('<div class="row%s"><div class="row-media">%s</div><div class="row-text"><div class="numeral" aria-hidden="true">%s</div>'
                    '<h3 class="h2" style="font-size:60px">%s</h3><div class="prose">%s</div>'
                    '<p class="bestfor" style="margin:0">Best for · %s</p>'
                    '<div class="btns"><a class="textlink" href="%s">%s <span aria-hidden="true">→</span></a></div></div></div>'
                    % (" row--flip" if i % 2 else "", media_html(img, ctx, "", "frame--16x10"), ["I", "II", "III", "IV", "V"][i],
                       esc(name), rewrite_html(desc, ctx), esc(best), ctx.url(slug), esc(ANCHOR[slug])))
    services = ('<section class="band" id="services" style="padding-bottom:40px"><div class="wrap--wide"><p class="eyebrow">The services</p>'
                '<h2 class="h2 h2--xl" style="margin-bottom:30px">Five services. One team.</h2><div class="rows" style="border-bottom:0">%s</div>'
                '<div class="btns" style="margin-top:34px"><a class="btn" href="%s">Wedding services &amp; the Full Service package</a></div></div></section>'
                % ("".join(rows), ctx.url("wedding-services")))

    # --- availability call-out
    callout = ('<section class="band band--alt" style="padding-top:72px;padding-bottom:72px"><div class="wrap cta-strip">'
               '<div><p class="eyebrow">Check your date</p><h2 class="h3">Daniel writes every ceremony after getting to know you a few months before, so book your officiant and DJ early.</h2></div>'
               '<div class="btns"><a class="btn btn--solid" href="#book">Check availability</a><a class="btn" href="tel:%s">Call %s</a></div></div></section>'
               % (BIZ["tel"], BIZ["phone"]))

    # --- included with every booking
    included_band = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">With every booking</p>'
                     '<h2 class="h2">Seamless, from the first call to the last dance</h2></div><div class="split-body"><ul class="diamonds">%s</ul>'
                     '<div class="btns"><a class="btn" href="%s">Read client testimonials</a></div></div></div></section>'
                     % ("".join("<li>%s</li>" % esc(i) for i in page["included"]), ctx.url("testimonials")))

    # --- why choose
    feats = "".join('<div class="feature"><div class="numeral" style="font-size:56px" aria-hidden="true">%s</div><h3 class="h4">%s</h3><p>%s</p></div>'
                    % (n, esc(t), esc(d)) for n, (t, d) in zip(["I", "II", "III", "IV"], page["why"]))
    why_band = ('<section class="band band--alt"><div class="wrap stack"><div><p class="eyebrow">Why Daniel</p>'
                '<h2 class="h2">Why couples choose Weddings by Daniel</h2></div><div class="features">%s</div>'
                '<div class="btns"><a class="btn btn--solid" href="tel:%s">Call now to check your date</a></div></div></section>'
                % (feats, BIZ["tel"]))

    # --- every occasion + event types
    ev_rows = "".join('<a href="%s"><span>%s<small>%s</small></span><span class="arrow" aria-hidden="true">→</span></a>'
                      % (ctx.url(s), esc(t), esc(SEO[s]["sub"])) for s, t in EVENTS[:5])
    chips = ["Weddings", "Quinceañeras", "Company events", "Galas", "Proms", "School dances", "Birthdays", "Vow renewals"]
    trio = [("quinceanera-blush", "Quinceañeras"), ("newlyweds-first-dance-under", "Weddings"), ("school-gym-transformed", "School dances")]
    trio_html = "".join('<figure style="margin:0">%s<figcaption>%s</figcaption></figure>'
                        % (media_html(next(k for k in MEDIA if MEDIA[k]["src"].startswith("media/" + f)), ctx, "", "frame--3x4"), c) for f, c in trio)
    occasions = ('<section class="band" id="events"><div class="wrap--wide center" style="gap:34px"><p class="eyebrow" style="margin:0">Every occasion</p>'
                 '<h2 class="h2" style="font-size:clamp(44px,5.3vw,76px);max-width:900px">Weddings, quinceañeras, galas and everything between</h2>'
                 '<div class="chips">%s</div><div class="trio">%s</div></div>'
                 '<div class="wrap" style="margin-top:88px"><div class="split"><div class="split-head"><p class="eyebrow">Event types</p>'
                 '<h2 class="h2">Planning, DJ and lighting for every event</h2></div><div class="split-body"><div class="linklist">%s</div></div></div></div></section>'
                 % ("".join("<span>%s</span>" % c for c in chips), trio_html, ev_rows))

    # --- gallery strip
    gallery = PAGES["gallery"]["bands"][1]["children"][0]["images"]
    strip = [im for im in gallery if MEDIA[im["src"]]["w"] >= 1000][:16]
    gallery_band = ('<section class="band band--alt"><div class="wrap--wide stack"><div class="cta-strip"><div><p class="eyebrow">Gallery</p>'
                    '<h2 class="h2">Full dance floors</h2></div><a class="btn" href="%s">Wedding &amp; event photo gallery</a></div>%s</div></section>'
                    % (ctx.url("gallery"), gallery_html(strip, ctx, strip=True)))

    # --- reviews
    reviews = ('<section class="band" id="reviews"><div class="wrap stack"><div class="cta-strip"><div><p class="eyebrow">%s ★ on WeddingWire</p>'
               '<h2 class="h2">In our couples’ words</h2></div>%s</div>%s</div></section>'
               % (BIZ["rating"], review_links(ctx), reviews_html(ctx)))

    # --- locations
    locs = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), c)
                   for (s, _), c in zip(LOCATIONS, CITIES))
    locations = ('<section class="band band--alt" id="areas"><div class="wrap split"><div class="split-head"><p class="eyebrow">Locations</p>'
                 '<h2 class="h2">Victorville, the High Desert and beyond</h2><p class="prose" style="margin-top:14px">San Bernardino and Riverside '
                 'counties, Los Angeles, Orange County, San Diego and Las Vegas. If your venue is not listed, call with the address: the team travels.</p>'
                 '</div><div class="split-body"><div class="linklist">%s<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a>'
                 '</div></div></div></section>' % (locs, ctx.url("locations")))

    # --- FAQ
    faq_band = ('<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">FAQs</p><h2 class="h2">Frequently asked questions</h2>'
                '<div class="btns" style="margin-top:30px"><a class="btn" href="%s">Wedding officiant service</a></div></div>'
                '<div class="split-body">%s</div></div></section>'
                % (ctx.url("ceremony"), faq_html([{"q": q, "a": a} for q, a in page["faq"]], ctx)))

    body = hero + intro_band + services + callout + included_band + why_band + occasions + gallery_band + reviews + locations + faq_band
    write("home", document(ctx, "", "", body, MEDIA[HERO]["src"]))


# --------------------------------------------------------------------- contact and 404
def build_contact():
    slug = "contact"
    ctx = Ctx(slug)
    areas = "".join('<a href="%s"><span>Wedding planner &amp; DJ in %s</span><span class="arrow" aria-hidden="true">→</span></a>'
                    % (ctx.url(s), esc(t)) for s, t in LOCATIONS)
    details = ('<dl class="nap">'
               '<div><dt>Business</dt><dd>%s</dd></div>'
               '<div><dt>Call or text</dt><dd><a href="tel:%s">%s</a></dd></div>'
               '<div><dt>Email</dt><dd><a href="mailto:%s">%s</a></dd></div>'
               '<div><dt>Based in</dt><dd>%s, %s (High Desert)</dd></div>'
               '<div><dt>Service area</dt><dd>San Diego, Orange County, Los Angeles, San Bernardino, Riverside and Las Vegas</dd></div>'
               '<div><dt>Reviews</dt><dd><a href="%s" rel="noopener">%s ★ on WeddingWire</a> · <a href="%s">Client testimonials</a></dd></div>'
               '</dl>' % (esc(BIZ["name"]), BIZ["tel"], BIZ["phone"], BIZ["email"], BIZ["email"], BIZ["city"], BIZ["region"],
                          esc(BIZ["weddingwire"]), BIZ["rating"], ctx.url("testimonials")))
    body = (page_hero(ctx, "Contact Weddings and Events by Daniel", "Call or text for the fastest answer, or send your date with the form below.",
                      btns=[{"text": "Call or text " + BIZ["phone"], "href": "tel:" + BIZ["tel"]}, {"text": "Request a quote", "href": "#book"}])
            + '<section class="band"><div class="wrap split"><div class="split-head"><p class="eyebrow">Reach Daniel</p>'
              '<h2 class="h2">%s</h2>%s<div class="btns" style="margin-top:28px"><a class="btn" href="%s" rel="noopener">Read our WeddingWire reviews</a></div></div>'
              '<div class="split-body"><figure class="map"><iframe src="%s" title="Victorville, CA on Google Maps" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
              '<figcaption>Victorville, CA: our High Desert base</figcaption></figure></div></div></section>'
            % (esc(BIZ["name"]), details, esc(BIZ["weddingwire"]), esc(BIZ["map_embed"]))
            + '<section class="band band--alt"><div class="wrap split"><div class="split-head"><p class="eyebrow">Service area</p>'
              '<h2 class="h2">From the High Desert across Southern California</h2><p class="prose" style="margin-top:14px">Based in Victorville, Daniel '
              'and his team work across San Bernardino and Riverside counties, Los Angeles, Orange County, San Diego and Las Vegas. If your venue is not listed, call with the address.</p></div>'
              '<div class="split-body"><div class="linklist">%s<a href="%s"><span>All service areas</span><span class="arrow" aria-hidden="true">→</span></a></div></div></div></section>'
            % (areas, ctx.url("locations")))
    write(slug, document(ctx, "", "", body))


def build_404():
    ctx = Ctx("404")
    ctx.pre = "/"  # served for any missing URL, so assets and links are root-relative
    ctx.url = lambda slug, anchor="": "/" + path_of(slug) + anchor if slug != "home" else "/" + anchor
    links = "".join('<a href="%s"><span>%s</span><span class="arrow" aria-hidden="true">→</span></a>' % (ctx.url(s), esc(t))
                    for s, t in [("wedding-services", "Wedding services & packages"), ("ceremony", "Wedding officiant"),
                                 ("events", "Every event we cover"), ("locations", "Service areas"),
                                 ("gallery", "Gallery"), ("contact", "Contact Daniel")])
    body = ('<section class="page-hero"><div class="hero-inner"><p class="eyebrow" style="margin:0">Error 404</p>'
            '<h1 class="h1 h1--page">This page missed the beat</h1><p class="lead">The link may be old or mistyped. '
            'These pages will get you back on track, or call us at %s.</p></div></section>'
            '<section class="band"><div class="wrap"><div class="linklist">%s</div></div></section>' % (BIZ["phone"], links))
    html = document(ctx, "Page not found | " + BIZ["name"], "This page could not be found.", body)
    html = html.replace('<link rel="canonical" href="%s/404/">' % ORIGIN, '<meta name="robots" content="noindex">')
    html = re.sub(r'<meta property="og:url"[^>]*>', "", html)
    with open(os.path.join(OUT, "404.html"), "w", encoding="utf-8") as f:
        f.write(html)


def main():
    with open(os.path.join(OUT, "assets", "favicon.svg"), "w") as f:
        f.write('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect width="100" height="100" fill="#0C0B09"/>'
                '<text x="50" y="72" text-anchor="middle" font-family="Georgia,serif" font-style="italic" font-size="68" fill="#E1BC66">D</text></svg>')
    build_home()
    for slug in PAGES:
        if slug == "contact":
            build_contact()
        else:
            build_generic(slug)
    with open(os.path.join(OUT, "sitemap.xml"), "w") as f:
        f.write('<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n%s</urlset>\n'
                % "".join("  <url><loc>%s/%s</loc></url>\n" % (ORIGIN, path_of(s)) for s in ["home"] + sorted(PAGES)))
    with open(os.path.join(OUT, "robots.txt"), "w") as f:
        f.write("User-agent: *\nAllow: /\nSitemap: %s/sitemap.xml\n" % ORIGIN)
    build_404()
    for w in sorted(WARN):
        print("warning:", w, file=sys.stderr)
    print("built", len(PAGES) + 1, "pages")


if __name__ == "__main__":
    main()
