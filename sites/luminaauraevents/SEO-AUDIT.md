# Lumina Aura Events: local SEO audit

Run `python3 -I tools/seo_check.py` from this folder. Result at build time: **17 pages, 0 FIX, 5 OWNER**.

## Status

| Finding | What was done |
|---|---|
| One title (30-70 characters), meta description (120-160) and keyword H1 per page | In `content/_seo.json`; the checker enforces length, uniqueness and keywords. The H1 is styled as the small eyebrow line and the display slogan is a `<p>` |
| Business name one way, as on the Google profile | "Lumina Aura Events" everywhere (the logo shows the short form "Lumina Aura / Events") |
| NAP and hours on every page | Footer: Denver, CO (service area), (720) 917-8741, email, hours line, "Find us on Google", Google reviews, Write a Google review. Contact page adds the profile map and every city |
| Google profile links | CID link, reviews link and write-a-review link (`placeid=ChIJZ6k9aYrLlkAREzmGn4NylmU`) in the footer, contact page and rating bands |
| Structured data | `LocalBusiness` (name, address, rounded geo, areaServed, logo, image, hasMap, sameAs; no `aggregateRating`), `Service` on service and event pages, `BreadcrumbList` on every inner page, `FAQPage` where FAQs exist |
| City pages | One page for Denver, Aurora, Castle Rock and Parker: unique copy, service cards with photos, "Venues & vendors we recommend in <city>" with a non-affiliation line, a map (profile listing for Denver, the route from Denver for the others), "<city> and nearby areas" links, 2 FAQs each. Text is a median under 40% identical across cities (word level, city names masked) |
| Images and video | Photos: WebP, max 1600 px, width and height set, descriptive file names, alt text written by looking at each image, and videos described from what they show (`content/_media.json`) |
| Anchors | Descriptive ("360 video booth rental in Denver, CO"); the checker rejects "Learn more" and similar |
| Pages | 300+ words except contact and gallery; canonical on every page; `sitemap.xml`, `robots.txt`, designed `404.html` |
| Leads | Quote forms post to the registered MotionGrove endpoint with the standard fields and a honeypot; tested in the browser for 200, 422 and 503 (see README) |
| Speed | Three font files, one stylesheet, one script, lazy-loaded images; photos 19-490 KB. The 11 videos (0.1 to 2 MB, H.264 MP4 without sound) each have a WebP poster, load nothing but the poster until scrolled into view and pause when scrolled away; with reduced motion they get controls instead |

## Business profile (Google Business Profile, read 21 Dec 2026 from the public map listing)

- Name: Lumina Aura Events. Category: Party equipment rental service. Rating 5.0 from 5 reviews.
- Phone (720) 917-8741. Website luminaauraevents.com. Place ID ChIJZ6k9aYrLlkAREzmGn4NylmU, CID 7320164153979975955.
- No street address and no hours are shown (service-area business). Map pin near 39.369, -104.958; the site's markup uses it rounded to 39.37, -104.96.

## What still needs the owner

1. **Reviews.** Google hides the list from signed-out visitors, so no review text could be collected. Send the 5 reviews word for word, with names, and they go on the home, service, event and city pages.
2. **Phone.** The profile says (720) 917-8741; the design mockup says +1 720-502-8306. The site uses the profile's (it is also the number MotionGrove matches). Confirm.
3. **Email.** luminauraevents@gmail.com comes from the design mockup. Confirm it; the quote form's fallback opens an email to it.
4. **Hours and address.** The profile lists none. The site says "Events by booking". Add real hours (then add `openingHoursSpecification`) or a street address if wanted.
5. **Cities.** The design only says Denver. Aurora, Castle Rock and Parker are suggested from the Denver metro; confirm which cities you serve, your travel radius and any travel fees, and add any others.
6. **Announcement bar.** The old site said "Now booking out for 2026"; the site says 2027.
7. **Packages and prices.** None were supplied, so none are published. Send packages, run times and prices if you want them shown.
8. **Photos and video.** 12 photos and 11 videos were supplied (the hero photo of guests in police and cowboy hats was only available inside a screenshot). The first three videos sit where the old site had them: the club-floor clip in the 360 video booth section, the mustard-jacket clip on the Wedding card and page, Santa and Mrs. Claus on the Corporate card and page. The later ones are spread over the party, corporate, services and city pages so the same clip is not repeated everywhere, and all media is in the gallery. The old site's Party card showed a blurry dancing video; the home Party card uses the closest clip (a guest dancing on a green-lit platform), so swap it if that was a different one. The clips and photos name no people or venues, so descriptions say only what is visible; the event-overlay clip shows a sponsor-branded event (Vino in the Village) and the balloon photo is a decor setup: confirm you want both shown and whether the balloon work is yours to advertise. Photos of the team and of events in each city would help the city pages.
9. **Social links, years in business, awards.** Not supplied, so not published.
10. **Domain.** luminaauraevents.com sits behind a Cloudflare challenge that blocked automated access. Connecting it is a separate task.

## Venue and vendor research (sources)

Only businesses named in public listings were used; none is claimed as a past client. Check each again before launch and yearly.

- Denver venues: Rocky Mountain Bride, "13 Dreamy Denver Wedding Venues" (rockymountainbride.com); Zola Denver venues (zola.com/wedding-vendors/find/venues/city/denver-co); Zola all-inclusive Denver venues.
- Aurora venues: Zola and WeddingWire Aurora listings; Eventective Aurora listings; Hyatt Regency Denver at Anschutz Medical Campus (hyatt.com).
- Castle Rock venues: Zola and WeddingWire Castle Rock listings.
- Parker venues: Zola, The Knot (Villa Parker) and Eventective Parker listings.
- Vendors: WeddingWire Denver wedding cakes; Zola Denver wedding cakes and desserts (Olivia Rose, LLC); The Knot.

## Rules used (source)

Whitespark / Darren Shaw, Local Search Ranking Factors and the service-area and location landing page guides: unique titles, descriptions and keyword H1s; NAP consistency with the profile; profile links and embedded map; LocalBusiness/Service/FAQ/Breadcrumb markup without self-serving `aggregateRating`; unique city pages (not the same text with a city swapped); descriptive anchors and image names; real reviews only.
