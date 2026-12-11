# Local SEO audit: Weddings and Events by Daniel

The rules follow Whitespark's Local Search Ranking Factors and its guides to service-area and location landing pages, the same rules as `sites/maephotobooth/SEO-AUDIT.md`. `tools/seo_check.py` re-checks them on every build.

## Status (10 Dec 2026)

`python3 -I tools/seo_check.py`: **25 pages · 0 FIX · 4 OWNER**.

| Finding on the old Wix site | What the rebuild does |
| --- | --- |
| 9 pages, most with almost no text: the home page is a video, "Wedding Services" is one image, and "Instant Quote" is six buttons | 25 pages, each over 300 words except contact and gallery: 6 service pages, 5 event pages, 6 city pages, the hubs, about, testimonials and gallery |
| Titles like "Officiant \| Weddings By Daniel"; no meta descriptions on most pages | A unique 30–70 character title and a 120–160 character description on every page (`content/_seo.json`) |
| No H1 naming the service and the city | Exactly one keyword H1 per page. The home H1 is "Wedding planner, officiant & DJ in Victorville, CA & the High Desert" |
| Several business-name variants ("Weddings By Daniel", "Weddings and Events By Daniel", "Weddings by Daniel") | One formal name, "Weddings and Events by Daniel", and one short form, "Weddings by Daniel"; testimonials stay as written |
| No structured data | LocalBusiness on every page (no `aggregateRating`), Service on service and event pages, BreadcrumbList on inner pages, FAQPage where there are FAQs |
| No city pages; the service area is a single line on the contact page | 6 city pages, each with its own copy, planning tips, a photo, the services, venues and vendors (`content/_local.json`), two testimonials, the route map from Victorville and links to nearby cities |
| Testimonials only on their own page | Two testimonials on every service, event, city and hub page, plus all three on the home and testimonials pages |
| Quote links to an external booking system; no form on the site | A quote form on every page that files the lead into Daniel's MotionGrove account, falling back to email |
| Photos named `cere 2.jpg`, `IMG_6833-X2.jpg`, and so on, with the file name as alt text | Alt text written from each image; files renamed after it (`daniel-officiating-gazebo-ceremony-as-couple-hold-hands.webp`) |
| A 40 MB, 104-second home video | Re-encoded to 6.7 MB, loaded only on click (DJ and MC page) |
| Mobile home page | 10 requests and about 150 KB on first load |

## Profile facts used

- **Name:** "Weddings and Events by Daniel" (the logo lettering), short form "Weddings by Daniel" (the site title).
- **Phone and email:** 909-929-2017 and danny@your-elitedj.com, as on the contact page.
- **Base city:** Victorville, CA. This is the city of the WeddingWire listing ("Weddings by Daniel - Best Weddings & Events Planner", 5.0) and of Your Elite DJ's Yelp listing. The About page calls him a planner for "the High Desert and San Bernardino".
- **Service area:**
  - Daniel's contact page: San Diego, Orange County, LA, San Bernardino, Riverside and Las Vegas;
  - your-elitedj.com adds Victorville, Hesperia, Apple Valley, Adelanto, Yucca Valley and Palm Springs.
- **Facts about Daniel:**
  - in events since 1996, starting as a DJ;
  - took classes in San Diego in 2008 with members of ABC (Association of Bridal Consultants);
  - his company is a sub-company of Your Elite DJ and Elite Group LLC.

## Needs the owner (OWNER)

1. **No Google Business Profile under this name.** On Google Maps, the listings with 909-929-2017 are "Your Elite Dj and Events - Inland Empires", "Your Elite Dj and Events - Santa Barbara" and "Your Elite DJ - Best Wedding and Quince Event Services and Photo Booth". Create a profile, or rename one, as "Weddings and Events by Daniel". Then the site can add:
   - the profile link, the "write a review" link, `sameAs` and `hasMap`;
   - the map embed in place of the plain Victorville map.
2. **Street address and hours.** Neither is published, so the site shows "Based in Victorville, CA" and leaves out `geo` and `openingHoursSpecification`. Confirm a street address, or service-area only, and the hours.
3. **Reviews.** Only the three testimonials on the old site are quoted. WeddingWire shows a 5.0 rating, and the site states that rating and links to the listing, but its review text could not be collected word for word. Supply reviews (WeddingWire or Google) to quote. City-tagged reviews would also make the city pages less alike: they are a median 54% the same text, mostly the shared service cards and the same three testimonials.
4. **Prices.**
   - The old site's graphics show the officiant packages and a "Full Service" package at $3,000. your-elitedj.com lists DJ and photo booth package prices.
   - Both say prices change without notice, so the site lists what each package includes and asks visitors to call for the price. Confirm whether to publish prices.
5. **Photos of the photo booths and the 360 booth.** None of Daniel's own photos show a booth, so the booth page uses reception photos.
6. **Your Elite DJ material.** The event photos and the DJ and photo-booth details come from your-elitedj.com, Daniel's parent company (same phone number). Confirm this is fine to use under the Weddings by Daniel name.
7. **Old URL.** If weddingsandeventsbydaniel.com is moved to this site, redirect `/copy-of-wedding-services` to `/wedding-services/`.
