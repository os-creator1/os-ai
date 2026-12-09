# MAE Photo Booths — website (Midnight glam)

A static rebuild of maephotobooth.com in the **Home · Midnight glam** design.

- **Content:** all 36 pages of maephotobooth.com (home, about, contact, gallery, testimonials, blog index and its 6 posts, services, the 6 booth/service pages, 5 event pages, 9 location pages). The pages keep their text, FAQs, Google reviews and photos, and the videos are re-encoded smaller.
- **Design:** the colours, Italiana + Jost type, spacing, buttons and picture frames come from the Midnight glam mockup.
- **Module order:** follows kalebhillphotobooth.com: announcement bar, header, hero, introduction, booths, availability call-out, what's included, why us, event types, gallery, reviews, areas served, FAQs, booking call-out, footer.

Every page keeps the URL it has today (for example `/events/wedding-photo-booth-rental/`), so the site can replace the current one without redirects.

## Layout

```
site/            the finished website: upload this folder to any static host
  index.html     home page; every other page is <path>/index.html
  assets/        css, js, fonts (Italiana and Jost, SIL OFL: see assets/fonts/LICENSES.txt), favicon
  media/         every photo (WebP, max 1600px) and video/GIF (H.264 MP4 + poster)
  sitemap.xml, robots.txt
content/         the extracted page content (JSON), the media map and the Google reviews
tools/
  extract.py     saved maephotobooth.com pages -> content/*.json
  media.py       downloaded originals -> site/media + content/_media.json
  build.py       content -> site/**/index.html
```

## Preview

Pages link to each other with folder URLs (`about-us/`), so preview through a web server, not by double-clicking:

```
cd sites/maephotobooth/site
python3 -m http.server 8000      # then open http://localhost:8000
```

## Rebuild after editing content

Edit `content/<page>.json` (or the home page modules in `tools/build.py`), then:

```
cd sites/maephotobooth
python3 -I tools/build.py
```

## Before going live

- **Quote form:** a static host has no server, so the form opens the visitor's email app with the details filled in and addressed to maephotobooths@gmail.com. To receive submissions directly, give the `<form data-quote>` an `action` URL from a form service (Formspree, Netlify Forms, Basin and so on). The script then lets the form post normally.
- **Reviews:** the 8 Google reviews are a snapshot taken from the current site's review widget. The rating (5.0 from 115 reviews) appears as text in several places. Update both when they change.
- **Canonical URLs** point at https://maephotobooth.com/, assuming the site goes live on that domain.
