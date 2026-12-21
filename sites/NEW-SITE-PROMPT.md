# Reusable prompt: build a local-SEO website for a new business

The same process as the Mae Photo Booths site (`sites/maephotobooth/`), packaged for a new business.

**How to use it**

1. Start a new Claude Code session on the `os-creator1/os-ai` repository, so the new chat can reuse the Mae tools.
2. Attach the Claude Design export for the new business: the HTML zip and the PDF.
3. Copy everything between the two `====` lines below. Fill in section 1, paste it, and send.

Blank fields are fine. Claude takes them from the current website or the Google profile, and lists anything it couldn't find instead of making it up.

====================================================================================================

Build a complete, local-SEO-audited static website for the business below. Use the attached Claude Design export for the look. Use the page layout of the finished reference site in this repo, `sites/maephotobooth/`. Use only this business's own information.

## 1. The business (filled in by me)

- **Folder name** (short, lowercase, e.g. `brightsmilebooths`):
- **MotionGrove business ID** (the business's uid, as `php artisan site-leads:check --site=<folder name>` confirms it on production; blank = not known yet, and the site cannot be reported complete until it is):
- **Business name, exactly as on the Google Business Profile:**
- **Google Business Profile link** (share link or Maps URL):
- **Current website URL:**
- **The business's own domain** (e.g. `brightsmilebooths.com`; it is connected only when I ask, see section 12):
- **Permission:** I own this business's text, photos and reviews, or have the owner's permission to reuse them: **yes**
- **Address / phone / email:**
- **Hours** (incl. holidays):
- **Logo, brand colours, fonts** (blank = take from the design):
- **Social links:**
- **Every service they sell** (for each: what's included, length, packages/add-ons):
- **Prices** (or "don't publish"):
- **The services that make the most money** (built first and best):
- **Event/customer types served, and which they want more of:**
- **Home city, target cities in priority order, travel radius and fees:**
- **Venues they have actually worked at, per city** (optional):
- **Photos and videos** (attached folder/zip of originals, or "use the current website"):
- **Photos of the team and equipment, short videos** (optional):

## 2. Task contract (the scope of this one task)

- **Branch:** the development branch this session is assigned. If none is assigned, create `claude/<folder name>-site` from the latest `main`. Work only there.
- **Where it goes live: always the MotionGrove preview link, nowhere else.** The site is published as a hidden, no-login folder `public/preview<8 random digits>/` in this repo. The MotionGrove server (Forge, web root `public/`) serves it at `https://motiongrovebooth.com/preview<digits>/index.html` once `main` is deployed. This is how the Mae site went live (`public/preview62741288/`).
  - Do **not** ask where to host it.
  - Do **not** set up GitHub Pages, Netlify, Cloudflare or the client's own domain or host.
  - Do **not** ask for any login.
  - Connecting the business's own domain is a separate step, done only when I ask (section 12). In this task, give the registry entry no `hosts`.
- **Files:** only `sites/<folder name>/`, `public/preview<8 random digits>/`, and this site's own entry in `sites/site-leads.json`. No application code, routes, config, migrations, tests or dependencies: the MotionGrove lead endpoint, the CRM field mapping and the backend integration test already exist and cover every registered site automatically (`app/Library/SiteLeads`, `POST /site-leads/{key}`, `tests/Feature/SiteLeads/SiteLeadRegisteredSitesTest.php`). If the site needs a question the standard list in section 7a does not have, stop and ask me: that is a backend change, not part of this task.
- **Database:** none. No production data, credentials or deployment.
- **Verification** (commands run from `sites/<folder name>/`):
  - `python3 -I tools/build.py` builds every page.
  - `python3 -I tools/seo_check.py` reports **0 FIX** and a positive page count. The one allowed exception is `business_uid is not pinned` when section 1 gives no business ID: the PR may then merge as a preview, but the site is **not complete** and the report must lead with the "NOT CONNECTED YET" line (section 7a, step 6).
  - A Playwright pass over the pages finds no 4xx responses and no script errors.
  - The quote form browser test in section 7a, step 3.
  - The GitHub check **"Static site lead intake (PHP + MySQL)"** passes with a positive test count. It runs `tests/Feature/SiteLeads/SiteLeadRegisteredSitesTest.php`, which posts this site's own built form to the real lead endpoint on a disposable test database and proves the backend side (section 7a, step 4).
- **PR:** open a PR to `main`. Merge it once GitHub reports it mergeable and the checks above pass on the exact final HEAD. Merge with the expected head SHA and confirm `merged: true`.
- I authorize this one task only, under route 3 of `CLAUDE.md`. It creates no standing authority.

## 3. Start from the reference implementation

Read `sites/maephotobooth/` before writing anything: `README.md`, `SEO-AUDIT.md`, `tools/build.py`, `tools/seo_check.py`, `tools/preview.py`, `tools/name_media.py` and the `content/` files. Also read the lead-capture contract the form must follow: `standard_fields` and its note in `sites/site-leads.json`, and `app/Library/SiteLeads/SiteLeadFieldCatalog.php` (which answer goes to which CRM field). Copy the structure and tools into `sites/<folder name>/`, then adapt them:

- Replace every Mae-specific value:
  - the `BIZ` block, cities, `NEARBY`, the service list and `REVIEW_TOPICS`;
  - the `NAME`, `SHORT`, `GBP` and `CITIES` constants in `seo_check.py`;
  - the home-page copy.
- Keep the mechanics: content JSON, then a generator, then a static `site/`, then the checker.
- Keep the quote-form mechanics exactly: the standard field names, the honeypot, the `site.js` handler and the checker's lead checks (section 7a). Mae's form is the reference for the markup, but it has no Message box because Mae asked for it removed; the standard photo-booth form in section 7a includes one (see `sites/zandz360` or `sites/bigbangfotos` for a complete example).
- Never carry over any of Mae's text, photos, reviews, venues or vendors.

## 4. Design: the Claude Design export

- Unzip the export into a fresh scratch folder and read its HTML and CSS. Take from it:
  - the colour tokens, type scale and fonts (self-host the fonts as WOFF2, with their licences);
  - spacing, buttons, cards, nav, footer and band styles;
  - the hero treatment and decorative details.
- Build `site/assets/css/site.css` from it. The site must look like the design, not like Mae's site.
- Keep the design's own section copy only where it is true for this business. Replace placeholder text with the business's real content.
- Responsive down to 360 px; nothing may overflow horizontally.

## 5. Content: only the business's own information

- **Current website:**
  - Save every page.
  - Extract each page's content into `content/<slug>.json`.
  - Download every photo and video.
  - Keep the existing URLs, so rankings carry over.
- **Google Business Profile, without a login:** open `https://maps.google.com/maps?q=<business name + city>&output=embed`. Take from it:
  - the exact name, address, phone, category, rating and review count, coordinates and place ID;
  - the CID link and the write-review link (`https://search.google.com/local/writereview?placeid=<place ID>`).
  The profile wins over the website when they disagree.
- **Reviews:**
  - Use only real reviews, word for word, with the reviewer's name, from the current site's review widget or what I supply.
  - Never write, paraphrase or invent a review.
  - Google hides the review list from signed-out visitors. If only a few reviews can be collected, say so in the report.
- **Never invent** prices, past jobs, awards, team members, statistics or guarantees. Anything missing goes in the report as an owner question.
- **One business name:** the exact profile name as the formal name, plus one short form. Normalise every other variant in the page text, but leave review quotes as written.

## 6. Layout: the same page set and modules as the reference site

**Pages** (keep the current site's URLs where they exist):

- **Home**
- **One page per service or product type**, e.g. each booth type
- **One page per event or customer type**
- **Services overview, and a comparison page if several services overlap**
- **Backdrops / add-ons**, if sold
- **Locations hub, plus one page per target city**
- **Gallery** (24 items shown, a "Show more" button for the rest)
- **Testimonials**
- **About**
- **Contact**
- **Blog index and posts**, if the current site has them
- **404**

**Home-page modules, in this order:**

1. Hero. The H1 is styled as the small eyebrow line: "<service> in <city>, <state> & <region>". The big display slogan is a `<p>`. Buttons: quote and call.
2. Introduction (the business in a paragraph, with the main keyword and city).
3. The collection: one row per main service, with a photo or video, a short description and a link.
4. Availability call-out (book ahead, check your date).
5. Included with every booking.
6. Why choose us (their real reasons).
7. Every occasion, plus an event-type link list.
8. Gallery strip linking to the gallery.
9. Reviews (rating and count, 3–6 real reviews, links to "all reviews" and "write a review" on Google).
10. Locations (home city, region, links to every city page).
11. FAQ (their real questions and answers).
12. The booking/quote section, and a footer with full name, address, phone, hours, Google profile link, social links and every city.

**Service and event pages:** hero with a keyword H1, then the page's own content bands, 2–3 reviews, an FAQ if there is one, and the booking section.

**City pages:** hero ("<service> in <city>, <state>"), then the page's own content. Before the closing call-out, add:

- booth/service cards with photos, if the page has none;
- **"Venues & vendors we recommend in <city>"**:
  - 3–6 real local venues and 2–4 vendors (florists, bakeries and similar), each with a one-line description, in `content/_local.json`;
  - research them on the web and check that each one exists and is open;
  - add the line "Independent businesses we suggest… we are not affiliated with them";
  - never claim the business worked there unless I listed it in section 1;
- 2–3 reviews;
- a map: for the home city, the profile listing (`…&output=embed`); for any other city, the route from the business address (`https://maps.google.com/maps?saddr=<address>&daddr=<city>&output=embed`);
- "<city> and nearby areas" with keyword links to 3–4 neighbouring city pages.

## 7. Local SEO rules (Darren Shaw / Whitespark) to build in

- **Titles:** 30–70 characters, unique, keyword + city + business name. Home: "<Service> in <City> & <Region> | <Business name>".
- **Meta descriptions:** 120–160 characters, unique, written for the page (not a page fragment).
- **H1s:**
  - exactly one per page, unique;
  - containing the service keyword;
  - city pages also name the city;
  - no generic H1s like "Gallery" or "Contact Us".
- **Titles, descriptions, H1s and subtitles:** keep them in `content/_seo.json`.
- **NAP** identical to the profile on every page (footer), with hours. The contact page has the full NAP, hours, the profile map, the service area and links to every city.
- **Google profile links:** "Find us on Google", "Google reviews" and "Write a Google review" go straight to Google.
- **Structured data (JSON-LD):**
  - `LocalBusiness` with the profile name, address, phone, `geo`, `openingHoursSpecification`, `image`, `logo`, `hasMap`, and `sameAs` (profile and socials). **No `aggregateRating`.**
  - `Service` on service and event pages.
  - `BreadcrumbList` on every inner page.
  - `FAQPage` where there are FAQs.
- **Anchors** say where they go ("Mirror photo booth rental", "Photo booth rental in Aurora, IL"). Never "Learn more", "Read more" or "Explore".
- **Images:**
  - convert to WebP, max 1600 px, with width and height set;
  - videos as H.264 MP4 with a poster; the first 4 videos on a page get `poster`, the rest a `data-poster` set by script when they come into view;
  - write alt text by looking at each image (`content/_alt.json`), never from file names;
  - rename every file after what it shows (`tools/name_media.py`);
  - no camera-number file names.
- **Pages:**
  - 300+ words per page, except the contact and gallery pages;
  - no filler, drafting labels or typos;
  - a canonical tag on every page;
  - `sitemap.xml`, `robots.txt` and a designed `404.html`.
- **Reviews** on every service, event and city page: a random 2–3 from the real reviews, seeded by the page slug so rebuilds stay stable. Topic pages lead with one matching review.
- **Speed:** home on mobile under about 20 requests and 1 MB; lazy-load below the fold.

## 7a. Leads go straight into the business's MotionGrove account (do all of it yourself)

The quote form files every lead into this business in MotionGrove, as a Contact, an Opportunity and a form submission, with **every answer saved where the business can use it**. Nobody clicks anything or configures any field in MotionGrove. The endpoint and the CRM mapping already exist in this repo; you only register the site and wire the form with the standard field names, exactly like `sites/maephotobooth`:

1. **Register the site.** Add one entry to `sites/site-leads.json`, keyed by the folder name:
   - `business_name`: the exact Google profile name;
   - `phone`: the Google profile phone in E.164 form, e.g. `+14045551234`;
   - `business_uid`: the MotionGrove business ID from section 1. **Never guess or copy one from another entry.** If section 1 has none, set `null`: the site then works only if the business's MotionGrove record carries exactly this phone, and it is **not complete** (see step 6);
   - `origins`: `https://motiongrovebooth.com`, `https://www.motiongrovebooth.com`, and the business's own domain with and without `www`.
   Touch no other entry and no other key (never `standard_fields`), and keep the JSON valid. A new site never needs `field_aliases`: that is only for pages published before they used the standard names.
   A site with **no lead form** (only served from its domain, section 12) gets `"leads": false` instead of a business: it is then never reported as a broken connection. `tests/Feature/SiteLeads/SiteLeadRegistryFilesTest.php` fails if an entry is neither usable for leads nor `"leads": false`, or if any page posts to another site's endpoint.
2. **Wire the form.** In `build.py`, read the endpoint from the registry the way Mae's `LEAD_ENDPOINT` does. Every quote form gets `data-lead-endpoint="https://getmotiongrove.com/site-leads/<folder name>"` and `data-quote="<business email>"`.
   - **Use only names from `standard_fields` in `sites/site-leads.json`.** Each one is a question of the business's "Website quote request" form and lands in its own CRM field:

     | name | label on the page | input | saved to (created automatically) |
     |---|---|---|---|
     | `name` | Name | text, **required** | the contact's name |
     | `phone` | Phone | `type="tel"`, **required** | the contact's phone |
     | `email` | Email | `type="email"` | the contact's email |
     | `event_date` | Event date | `type="date"` | contact field "Event date" (`{{contact.event_date}}`) |
     | `event_type` | Event type | `<select>` of the business's real event types | "Event type" (`{{contact.event_type}}`) |
     | `guests` | Guest count | `inputmode="numeric"` | "Guest count" (`{{contact.guest_count}}`) |
     | `venue` | Venue or city | text | "Venue" (`{{contact.venue}}`) |
     | `service` | Booth / Service / Package | `<select>` of the business's real services | "Service requested" (`{{contact.service_requested}}`) |
     | `message` | Message / Anything else we should know? | `<textarea>` | "Inquiry message" (`{{contact.inquiry_message}}`) |
     | `city` | Event city | text, only if separate from the venue | "Event city" (`{{contact.event_city}}`) |
     | `booth_location` | Where at the venue? | text, only if the business needs it | "Booth location" (`{{contact.booth_location}}`) |
     | `start_time` | Start time | text, only if the business needs it | "Start time" (`{{contact.start_time}}`) |

     The script adds `source_page`. `other_answers` is reserved for the server.
   - **Which fields to show.** A photo booth business gets the standard inquiry form: name, phone, email, event date, event type, venue or city, guest count, booth/service and message. Only name and phone are required; every event detail stays optional, so the form stays quick. Add `city`, `booth_location` or `start_time` only when the business asks for them. For any other kind of business show only the questions that fit it (e.g. a photographer: no booth or guest questions), and never add photo-booth questions to it. Never turn the form into a long questionnaire.
   - **Never** post the event type under `service`, a booth's placement under `venue`, or any answer under a name that is not in the table: it would reach no CRM field. If the business needs a question the table does not have, stop and ask me.
   - Each `<select>` starts with an empty "Choose one" / "Not sure yet" option, then the business's real choices.
   - Add a hidden honeypot `<label class="hp" aria-hidden="true">` holding `<input name="website" tabindex="-1" autocomplete="off">`, plus `<p class="form-msg" role="status">`.
   Copy the quote-form handler from `sites/maephotobooth/site/assets/js/site.js`, and the `.hp` and `.form-msg` CSS. The handler:
   - posts every named field of the form with `fetch` (FormData) and adds `source_page`;
   - on 200, shows a thank-you;
   - on 422, shows the first field error;
   - on anything else (or offline), falls back to the visitor's email app, so a lead is never lost.
3. **Test the page in the browser** (proves the frontend only). In Playwright, intercept the endpoint with `page.route`, fill **every** field the form shows, and submit it three times. On `200 {"ok":true}`, the thank-you shows and the form clears. On `422 {"ok":false,"errors":{"phone":["…"]}}`, the phone error shows. On `503`, it falls back to a `mailto:` link to the business email. Check that the posted body contains every field the form shows (read the names from the form itself, as `sites/djkue/tools/browser_check.js` does), `website` and `source_page`, and nothing else.
4. **Prove the backend with the isolated integration test** (the browser test mocks the endpoint and proves nothing about persistence). `tests/Feature/SiteLeads/SiteLeadRegisteredSitesTest.php` runs for every entry in `sites/site-leads.json`, including the new one, on a disposable test database and a test business — never a real business, contact, email or SMS. It fills in the site's own built `site/index.html` form and posts it to the real `POST /site-leads/<folder name>`, then proves:
   - every visible field was submitted and is kept on the form submission, under its standard name (nothing fell through to "Other answers");
   - every answer with a CRM destination is on the contact's matching custom field, created automatically, **before** automations run;
   - a Contact and an Opportunity were created;
   - the "Notify your team" alert lists each submitted detail exactly once, with no raw merge tokens.
   The other tests in `tests/Feature/SiteLeads/` cover existing contacts and repeat inquiries for different events, partial inquiries, value conversion, cross-business isolation and the repair command. You add no test code: the GitHub check "Static site lead intake (PHP + MySQL)" runs them all and must pass on the final HEAD with a positive test count. Run them locally only against `ultimatesms_testing` or an approved disposable test database (`AGENTS.md`), never anything else.
5. **After the merge and deploy**, the first real lead creates the form "Website quote request (<folder name>)" in that business's MotionGrove account, with every question already saving to its contact field (the fields in the table are created on the spot, or the business's existing ones with the same name are reused). Staff alerts and the business's own automations can use those fields as merge fields (`{{contact.event_date}}`, …). An alert started by a website inquiry shows that inquiry's own answers, so a repeat customer's alert is about the right event. Forms created before this existed are repaired automatically on their next lead; `php artisan site-leads:repair --site=<folder name>` (a read-only dry run by default) shows a site's form, its mappings and any past leads whose details can be restored.

6. **Confirm the connection on production (the operator runs it; you never touch production).** The tests use a disposable test business, so they cannot prove which real business the site reaches. After the deploy, the operator runs the read-only check in Forge → Commands:
   ```
   php artisan site-leads:check --site=<folder name>
   ```
   It walks the same chain a lead walks (registry entry → business by `business_uid`, else phone → active location → active account → Forms access) and writes nothing. It must report `OK: leads reach this business.` with the right business name and uid. If it reports `BROKEN`, it says why and lists the businesses that might be the right one (same phone in any status, similar name; `--search="<part of a name>"` finds others): the operator confirms one, and its uid goes into `business_uid` in a follow-up PR. If it reports `OK, but not pinned`, pin the uid it prints the same way.

The business is matched by its `business_uid`, or else by the phone number. If no business, or more than one, matches, the server refuses and the page falls back to email (nothing is stored: the lead is lost unless the visitor sends that email). The same happens if the business has no Forms access on its plan. A site is **complete only when `business_uid` is pinned and the production check reports OK**. Until then, say in the report, as the first open item: "NOT CONNECTED YET: run `php artisan site-leads:check --site=<folder name>` on production and send me the uid it confirms." Never report such a site as live or done.

## 8. Self-check, audit and fix loop

1. Adapt `tools/seo_check.py` to this business. It prints every issue tagged **FIX** (fixable in the site) or **OWNER** (needs the business), and exits 1 on any FIX. It must cover every rule in sections 6 and 7:
   - titles, descriptions and H1s;
   - name variants, alt text and file names;
   - gallery size, generic anchors and broken links;
   - all JSON-LD;
   - profile link, hours, map, nearby links, venue/vendor recommendations and reviews;
   - thin pages, duplicates, and city-page text similarity (word-level, with city names replaced);
   - leads, exactly as Mae's checker does: every quote form posts to the registered endpoint and has the required fields (name, phone, email, the `website` honeypot); **every field name it posts is in `standard_fields`** of `sites/site-leads.json`, so every answer has a CRM destination; the registry entry exists, its phone matches the site's phone, its origins include `https://motiongrovebooth.com`, and **its `business_uid` is pinned** (an unpinned entry is a FIX until the production check confirms the uid).
2. Run the build, then the checker, and fix everything tagged FIX. Repeat until **0 FIX**. Only things that need the owner may remain, as OWNER.
3. Lead capture is verified only when all of these hold (section 7a, steps 3 and 4):
   - every visible inquiry field is submitted (browser test) under a standard name (checker);
   - every supported answer has a valid CRM destination and is on the contact before automations run, and the original submission keeps all answers (integration test);
   - a Contact and an Opportunity are created; an existing contact and a repeat inquiry for another event are handled safely (the `tests/Feature/SiteLeads/` suite);
   - the staff alert contains the inquiry's details once each, without duplicates or raw merge tokens (integration test).
   The GitHub check "Static site lead intake (PHP + MySQL)" is the proof for the backend items. A green browser test alone is not.
4. Write `SEO-AUDIT.md`:
   - a status table (finding, what was done);
   - the business's profile facts;
   - what still needs the owner;
   - the original findings with each rule and its source.
5. Write `README.md`: the folder layout, how to rebuild, how to update reviews and recommendations, how leads reach MotionGrove (section 7a: the form's fields and the contact field each one fills), and what to do before going live (reviews, profile changes).

## 9. Visual check

Serve `site/` locally and use the pre-installed Playwright to screenshot the following, at 1440 px and 390 px:

- home;
- one service page;
- one city page, including its recommendations and map sections;
- gallery and contact.

Look at every screenshot. Fix layout bugs, uneven columns, overflow, missing media and contrast problems, then rebuild and re-check.

## 10. Client preview link (always; this is how the site goes live)

1. Pick 8 random digits. From `sites/<folder name>/`, run `python3 -I tools/preview.py ../../public/preview<digits>`. The preview copy is noindex, with folder links pointing at `index.html`, and without 404, robots or sitemap files.
2. Serve `public/` locally and click through the preview path with Playwright: no 4xx, no script errors.
3. Delete any stray screenshots before committing. Nothing else may land in `public/`.
4. Commit the folder in the same PR. After the merge, the link is `https://motiongrovebooth.com/preview<digits>/index.html`, live once `main` is deployed on Forge.
5. Check it once with `curl`. If it returns 404, say "merged; live after the next Forge deploy of `main`". That is the only hosting step, and it is mine.

## 11. Finish

- Commit with the attribution lines the session asks for, push, open the PR, and merge as in section 2.
- End with one short report:
  - the PR link, final HEAD and merge SHA;
  - pages built and the checker result;
  - what you couldn't get (e.g. only N reviews collectable);
  - where leads go: the business name and pinned `business_uid`, and the production `site-leads:check` result; or, if either is missing, the "NOT CONNECTED YET" line from section 7a step 6 with the exact command;
  - the form's fields and the contact field each fills (the table in section 7a, for the fields this site shows);
  - lead capture results: the browser test (every visible field posted), the checker's lead checks, and the "Static site lead intake (PHP + MySQL)" check with its test count (backend persistence, contact and opportunity creation, staff alert without duplicates);
  - the owner questions;
  - the preview link `https://motiongrovebooth.com/preview<digits>/index.html`;
  - a **Sources** list of the websites used for the venue and vendor research.

## 12. Connect the business's own domain (only when I ask)

Do this only when I say something like "connect <domain>". The same MotionGrove server then serves the site at the root of that domain, from `sites/<folder name>/site`. No new server, host or Forge site is needed. This is how `zandz360.com` went live: the `hosts` list in `sites/site-leads.json` is read by `app/Library/SiteLeads/StaticSiteHosts.php` and served by `app/Http/Middleware/ServeStaticSiteHost.php`. Read both before starting.

This is a new task under route 3 of `CLAUDE.md`: branch, PR and merge as in section 2. **Files:** only this site's entry in `sites/site-leads.json`, `tests/Feature/SiteLeads/StaticSiteHostTest.php`, and `sites/<folder name>/` plus its `public/preview<digits>/` if the canonical domain changes. No application code.

1. **Check the domain first.** Use the bare domain (the apex, no `www.`):
   - **DNS:** with Python's `socket.gethostbyname`, the apex and `www.<apex>` must resolve to the same IP as `motiongrovebooth.com`.
   - **HTTPS:** `curl -sS -o /dev/null -w "%{http_code}" https://<apex>/`.
     - The MotionGrove "400 Bad Request" page means DNS and HTTPS are ready, and only the registration is missing. Carry on.
     - A 200 showing this site's own canonical means it's already connected. Just report that.
     - A certificate error means HTTPS isn't set up for the domain.
     - Anything else means it isn't pointed at the server.
   - If DNS or HTTPS isn't ready, stop. Change nothing, and tell me exactly what to do:
     - an `A` record for `@` and for `www`, both pointing to that IP, at the domain's registrar;
     - in Forge, on the MotionGrove site: add `<apex>` and `www.<apex>` as domain aliases, then add a Let's Encrypt certificate that covers them.
   - If this sandbox can't reach the domain at all, say so and continue. The CI test below is then the proof.
2. **Register it.** In this site's entry only, add `"hosts": ["<apex>"]`, the apex only: `www` redirects to it automatically. Make sure `origins` includes `https://<apex>` and `https://www.<apex>`. Keep the file's existing format, and touch no other entry.
3. **Make the apex the canonical address.** `ORIGIN` in `tools/build.py` must be exactly `https://<apex>`, with no `www`, because `www` redirects to the apex. If it changed: rebuild, run the checker until it reports 0 FIX, and regenerate the existing `public/preview<digits>/` with the same digits.
4. **No clashes with `public/`.** None of the top-level names in `sites/<folder name>/site/` may also exist in `public/`, such as `css`, `js`, `images`, `fonts`, `vendor` or `preview…`. nginx would serve MotionGrove's file instead. Rename any clash in the site, then rebuild.
5. **Update the test.** In `StaticSiteHostTest::test_the_real_zandz360_registration_serves_the_real_site`, remove this domain from the "not confirmed yet" `assertNull` lines. Add a test for this site in the same shape, checking:
   - the home page's canonical;
   - the CSS;
   - one inner page;
   - `robots.txt`;
   - that a missing page returns 404;
   - that `www` returns 301 to the apex.
6. **Verify, PR, merge.** The "Static site lead intake (PHP + MySQL)" GitHub check runs these tests. It must pass on the final HEAD with a positive test count. Merge as in section 2.
7. **After I deploy `main` on Forge**, check it live:
   - `https://<apex>/` returns 200 with the site's own canonical;
   - `https://www.<apex>/` returns 301 to the apex;
   - one inner page returns 200.
   - If the live check isn't possible yet, say "merged; live after the next Forge deploy of `main`".
8. **Report:** the PR link, final HEAD and merge SHA, the test count, and the live check result. Also include the line "Leads from <apex> go to the MotionGrove business with phone <phone>".

====================================================================================================
