#!/usr/bin/env python3
"""Turn saved maephotobooth.com pages into structured content JSON.

Usage: python3 -I tools/extract.py <saved-pages-dir> <content-dir>

Each saved page (as downloaded from maephotobooth.com, named after its path with
"/" replaced by "_", e.g. events_wedding-photo-booth-rental.html) becomes
<content-dir>/<name>.json holding the page's title, meta description and its
Elementor layout reduced to a small tree:

  band   = one top-level Elementor container (a full-width section)
  box    = a nested container, with its children in order
  widget = heading | html | img | btn | list | video | faq | form | gallery |
           tabs | reviews

Text keeps only safe inline markup (p, strong, em, a, lists, br, h3-h4);
classes, styles and scripts are dropped. Links to maephotobooth.com stay as
absolute URLs; the builder rewrites them to the new site's paths.
"""
import json
import os
import re
import sys

from bs4 import BeautifulSoup, NavigableString, Tag

SIZE_SUFFIX = re.compile(r"-\d+x\d+(\.[a-zA-Z0-9]+)$")
ALLOWED = {"p", "strong", "b", "em", "i", "a", "ul", "ol", "li", "br", "h2", "h3", "h4", "h5", "blockquote"}


def clean_src(url):
    if not url or url.startswith("data:"):
        return None
    return SIZE_SUFFIX.sub(r"\1", url.strip())


def img_src(img):
    for attr in ("data-lazy-src", "data-src", "src"):
        s = clean_src(img.get(attr))
        if s:
            return s
    srcset = img.get("data-lazy-srcset") or img.get("srcset") or ""
    if srcset:
        return clean_src(srcset.split(",")[0].split()[0])
    return None


def text(el):
    return re.sub(r"\s+", " ", el.get_text(" ", strip=True)).strip()


def safe_html(el):
    """Serialise el's children keeping only ALLOWED tags and href."""
    out = []

    def walk(node):
        if isinstance(node, NavigableString):
            out.append(str(node).replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;"))
            return
        if not isinstance(node, Tag) or node.name in ("script", "style", "svg", "img", "noscript"):
            return
        name = "strong" if node.name == "b" else "em" if node.name == "i" else node.name
        keep = name in ALLOWED
        if keep:
            attrs = ""
            if name == "a" and node.get("href"):
                attrs = ' href="%s"' % node["href"].replace('"', "&quot;")
            out.append("<%s%s>" % (name, attrs) if name != "br" else "<br>")
        for c in node.children:
            walk(c)
        if keep and name != "br":
            out.append("</%s>" % name)

    for c in el.children:
        walk(c)
    html = "".join(out)
    html = re.sub(r"\s+", " ", html)
    html = re.sub(r"<p>\s*(&nbsp;|\xa0)?\s*</p>", "", html)
    return html.strip()


def widget(el):
    kind = (el.get("data-widget_type") or "").split(".")[0]
    if kind == "heading":
        h = el.find(re.compile(r"^(h[1-6]|p|div|span)$"), class_=re.compile("elementor-heading-title")) or el
        tag = h.name if h.name and re.match(r"h[1-6]$", h.name) else "p"
        t = text(h)
        return {"t": "heading", "tag": tag, "text": t} if t else None
    if kind in ("text-editor", "theme-post-excerpt"):
        box = el.select_one(".elementor-widget-container") or el
        html = safe_html(box)
        if not re.search(r"<p>|<ul>|<ol>|<h\d>", html):
            html = "<p>%s</p>" % html if html else ""
        return {"t": "html", "html": html} if text(box) else None
    if kind in ("image", "theme-post-featured-image"):
        img = el.find("img")
        if not img:
            return None
        src = img_src(img)
        a = el.find("a")
        return {"t": "img", "src": src, "alt": img.get("alt", ""), "href": a.get("href") if a else None} if src else None
    if kind == "button":
        a = el.find("a")
        t = text(el)
        return {"t": "btn", "text": t, "href": a.get("href") if a else None} if t else None
    if kind == "icon-list":
        items = []
        for li in el.select("li"):
            a = li.find("a")
            items.append({"text": text(li), "href": a.get("href") if a else None})
        items = [i for i in items if i["text"]]
        return {"t": "list", "items": items} if items else None
    if kind == "video":
        v = el.find("video")
        settings = el.get("data-settings") or "{}"
        src = v.get("src") if v else None
        if not src:
            m = re.search(r'"url":"([^"]+\.mp4)"', settings.replace("\\/", "/"))
            src = m.group(1) if m else None
        if not src:
            return None
        return {"t": "video", "src": src, "autoplay": bool(v is not None and v.has_attr("autoplay"))}
    if kind == "nested-accordion":
        items = []
        for d in el.select("details"):
            q = d.find("summary")
            body = d.select_one(".e-con, [role=region]") or d
            for s in d.find_all("summary"):
                s.extract()
            items.append({"q": text(q) if q else "", "a": safe_html(body)})
        return {"t": "faq", "items": [i for i in items if i["q"]]}
    if kind == "form":
        return {"t": "form"}
    if kind in ("gallery", "image-carousel"):
        imgs = []
        for a in el.select("a.e-gallery-item"):
            s = clean_src(a.get("href"))
            if s:
                imgs.append({"src": s, "alt": ""})
        if not imgs:
            for img in el.find_all("img"):
                s = img_src(img)
                if s:
                    imgs.append({"src": s, "alt": img.get("alt", "")})
        seen, uniq = set(), []
        for i in imgs:
            if i["src"] not in seen:
                seen.add(i["src"])
                uniq.append(i)
        return {"t": "gallery", "images": uniq} if uniq else None
    if kind == "shortcode" and el.select(".ti-review-item"):
        return {"t": "reviews"}
    if kind == "theme-post-title":
        return {"t": "heading", "tag": "h3", "text": text(el)}
    if kind == "nested-tabs":
        titles = [text(x) for x in el.select(".e-n-tab-title")]
        panes = el.select(".e-n-tabs-content > .e-con")
        tabs = []
        for i, pane in enumerate(panes):
            tabs.append({"title": titles[i] if i < len(titles) else "", "children": children(pane)})
        return {"t": "tabs", "tabs": tabs}
    return None


def is_container(el):
    cls = el.get("class", [])
    return "e-con" in cls or "e-con-inner" in cls or "elementor-section" in cls or "elementor-column" in cls \
        or "elementor-container" in cls or "elementor-widget-wrap" in cls


def children(el):
    out = []
    for c in el.find_all(recursive=False):
        cls = c.get("class", [])
        if "elementor-widget" in cls:
            w = widget(c)
            if w:
                out.append(w)
        elif is_container(c):
            kids = children(c)
            if not kids:
                continue
            # unwrap boxes that only hold one thing
            if len(kids) == 1 and kids[0]["t"] == "box":
                out.append(kids[0])
            elif "e-con-inner" in cls or "elementor-container" in cls or "elementor-widget-wrap" in cls:
                out.extend(kids) if len(kids) == 1 else out.append({"t": "box", "children": kids})
            else:
                out.append({"t": "box", "children": kids})
        else:
            out.extend(children(c))
    return out


def reviews(soup):
    out = []
    for it in soup.select(".ti-review-item"):
        name = it.select_one(".ti-name")
        date = it.select_one(".ti-date")
        body = it.select_one(".ti-review-content, .ti-review-text-container") or it
        for x in body.select(".ti-read-more, .ti-tooltip, .ti-profile-details, .ti-name, .ti-date"):
            x.decompose()
        out.append({
            "name": text(name) if name else "",
            "date": text(date) if date else "",
            "stars": len(it.select(".ti-star")) or 5,
            "text": body.get_text("\n", strip=True),
        })
    return out


def main(src, out):
    os.makedirs(out, exist_ok=True)
    all_reviews = {}
    for fn in sorted(os.listdir(src)):
        if not fn.endswith(".html"):
            continue
        soup = BeautifulSoup(open(os.path.join(src, fn), encoding="utf-8", errors="ignore"), "lxml")
        for r in reviews(soup):
            all_reviews[(r["name"], r["text"])] = r
        title = soup.title.get_text(strip=True) if soup.title else ""
        meta = soup.find("meta", attrs={"name": "description"})
        page = {"slug": fn[:-5], "title": title, "description": meta["content"] if meta else "", "bands": []}
        for t in soup(["script", "style", "noscript"]):
            t.decompose()
        root = soup.select_one("[data-elementor-type=wp-page]")
        if root is not None:
            for band in root.find_all(recursive=False):
                kids = children(band) if is_container(band) else []
                if kids:
                    page["bands"].append({"t": "band", "children": kids})
        else:  # a blog post: plain WordPress content
            main_el = soup.select_one("main.site-main") or soup.select_one("main")
            h1 = main_el.find("h1") if main_el else None
            body = main_el.select_one(".page-content") if main_el else None
            feat = main_el.find("img") if main_el else None
            page["post"] = {
                "title": text(h1) if h1 else title,
                "image": img_src(feat) if feat else None,
                "html": safe_html(body) if body else "",
            }
        json.dump(page, open(os.path.join(out, fn[:-5] + ".json"), "w"), indent=1, ensure_ascii=False)
    revs = sorted(all_reviews.values(), key=lambda r: r["date"], reverse=True)
    json.dump(revs, open(os.path.join(out, "_reviews.json"), "w"), indent=1, ensure_ascii=False)
    print("pages:", len([f for f in os.listdir(out) if not f.startswith("_")]), "reviews:", len(revs))


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2])
