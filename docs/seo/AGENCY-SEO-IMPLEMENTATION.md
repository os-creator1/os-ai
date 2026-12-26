# Agency SEO platform: implementation checklist

Status words: **Existing** (was already in MotionGrove), **Built** (added here), **Verified** (covered by an automated
test or checked in a browser), **Partial**, **Needs setup** (built and tested with fakes; waits for your credentials or switch), **Remaining**.

Nothing here promises a ranking. Nothing was published to Google, sent to a customer or bought while building it.

## Where it lives

Agency → Client SEO, one sidebar entry with its screens as tabs: overview, approvals, clients, rank tracking, keywords, content, reviews, reports, activity,
presets, automation, and one workspace per client. Code: `app/Library/AgencySeo/`, `resources/views/customer/agency/seo/`.
Rules: `docs/seo/LOCAL-SEO-RULEBOOK.md`. Visual reference: `docs/seo/prototype/client-seo-prototype.html`.

## Requirements

"Verified" means an automated test with provider fakes, or a browser check. **No Google or DataForSEO call has been made
against the real service**, so the first real connection of each one is still to be checked.

| # | Requirement | Status | Notes and limits |
|---|---|---|---|
| 1 | One approval queue runs the agency | Built, Verified | Each item says whether it runs on approval, is blocked by a connection or switch, or is manual. |
| 2 | Versioned SEO rules engine and rulebook | Built, Verified | Expert-research rules are marked apart from Google requirements. |
| 3 | Design, Light/Dark/Mocha, mobile | Built, Verified | 1440px and 390px. Mocha is the global theme (PR 885, on `main`); these screens key off its `mocha-layout` class. |
| 4 | Automatic onboarding and checklist | Built, Verified | Picked up by the hourly planner. |
| 5 | Agency overview and client table | Built, Verified | Missing data shows as not measured. |
| 6 | Automation lifecycle, pause, isolation | Built, Verified | |
| 7 | Google profile audit | Partial, Verified with fakes | Description, website, phone, hours, special hours, services, categories, booking link, service areas, photo count and age, review counts, name/address consistency, possible duplicates (name search). Category advice exists for photo booth businesses only. Photos are counted, not judged. |
| 8 | Google profile changes | Needs setup | Sends description, website, phone, confirmed hours, services, an added category and the booking link, reads each back, can undo. Posts, photos and replies use the existing publisher. Primary category, name, address, service areas, special hours and duplicates stay manual. |
| 9 | Keyword research | Needs setup | DataForSEO volume, difficulty, ad competition and ranking competitors, monthly, under an owner-authorized maximum. Keywords come from services and areas (up to 100). |
| 10 | Search Console and GA4 | Needs setup | Read-only connect, property choice, daily sync, client screen and report. |
| 11 | Map rank tracking | Needs setup | 3x3/5x5/7x7, radius, weekly or monthly schedule with a stated maximum, history table, competitors, weak-side recommendations. Organic and map positions per search come from the existing tracking package. |
| 12 | Competitors | Built, Verified with fakes | From ranking data, grid scans and manual entries. Primary and additional categories, rating and review count are compared using what Google Maps shows in the grid scans (no extra charge). No domain-authority or backlink comparison: no provider for it is connected. |
| 13 | Content and 30-day calendar | Built, Verified | Weekly Google post, two articles a month, missing service pages, FAQ and booking sections, internal links from the home page, and location pages only where two or more described photos name the town. Free template drafts; optional AI rewrite. Templates are deliberately plain and worth editing. |
| 14 | Review replies | Partial | Drafts name the service the reviewer mentioned when it matches a recorded one; otherwise a standard reply by rating. No AI replies. Totals and average rating are not shown. |
| 15 | Website publishing | Partial, Verified | See the table below. Titles, descriptions, new pages and added sections: preview, approve, publish, verify, roll back. Site source files are never written. |
| 16 | Monthly reports | Built, Verified | Server PDF, private link, automatic monthly preparation, scheduled email after authorization, history, month-on-month Google figures, work done, next month. PDF text outside Windows-1252 is transliterated. |
| 17 | Citations and NAP | Existing + Built | Manual correction tasks. No submissions. |
| 18 | Approval queue features | Built, Verified | Approve, edit, reject, snooze, bulk, filters, search, history, costs. |
| 19 | Automation settings and budgets | Built, Verified | Public changes, messaging and spending are never automatic. |
| 20 | Health score | Built, Verified | |
| 21 | Security and tenant isolation | Built, Verified | |
| 22 | Activity timeline | Built | Only real events. |

### Websites

| Site | How an approved change goes live |
|---|---|
| MotionGrove builder sites | Published through the website builder, only when the draft has no other edits. |
| `maephotobooth`, `bigbangfotos`, `zandz360`, `vilnius0` | Applied while this app serves the domain. No build, commit or deploy. |
| `djkue`, `weddingsbydaniel`, `luminaauraevents` | **Not yet**: they have no `hosts` entry, so this app does not serve them. Once a domain points here and is listed in `sites/site-leads.json`, publishing works the same way. Until then titles and descriptions are a downloadable patch and new pages wait. |
| External websites | Audit only. |

A site belongs to the client whose business phone matches it (or `business_uid` when pinned). A change that would alter
a form, script or lead attribute is refused, and if applying an override ever fails the original page is served.

## Presets

Client SEO → Presets. Choose clients, a preset and optionally AI drafting and report email, **Preview cost**, then
activate (agency owner only). The preview shows the estimate per client and the agency total, and activation is refused
above your agency cap or the platform maximum. A preset only creates the same authorizations you could create by hand.

| | Standard | Growth | Intensive |
|---|---|---|---|
| Tracked searches, checked weekly | 5 | 20 | 20 |
| Map grids | 2 searches, 5x5, monthly | 3 searches, 5x5, monthly | 5 searches, 7x7, weekly |
| Keyword and competitor research, monthly | 10 competitors | 10 competitors | 25 competitors |
| Content preparation and monthly report | Automatic | Automatic | Automatic |

Each client gets a monthly cap of its estimate plus a quarter. Anything that cannot start (no map position, a server
switch off, no search area) is listed beside the client and retried by the daily audit. A service you stop by hand is
not switched back on. Unlinking a client revokes every spending approval for it. **New clients:** save a preset with a per-client and a total maximum; only clients linked after
that are set up automatically, and only while both maximums hold.

Rank check frequency for one client (daily, weekly, two-weekly, monthly): client → Connections & spending. Weekly is the
default for agency clients. Customers not managed by an agency keep their plan's cadence.

## Behaviour to know

- A change goes live automatically only when publishing it would publish nothing else. Otherwise it stays in the
  builder draft; the task completes once you publish the website, or with **Mark as done**.
- An approval covers exactly the text shown. If it changes, it has to be approved again.
- A Google post needs a published gallery photo (JPEG or PNG). Without one it waits and can be approved again. A post
  counts as published only once Google accepts it.
- Articles have eight subjects per service. When all are written, no more are drafted (no repeats).
- A purchase that fails part-way keeps what was, or may have been, charged, and is not bought again.
- A Disabled automation, a pause or an unlink also holds or withdraws work already queued.

## Setup guide

### 1. Google Cloud APIs

Use the Cloud project already approved for Business Profile. Enable: My Business Account Management, My Business
Business Information, My Business Place Actions, My Business Verifications, Business Profile Performance, Google My Business API (posts, photos,
reviews; needs Google's Business Profile access approval), Google Search Console, Google Analytics Data and Google
Analytics Admin.

### 2. OAuth

On the existing web OAuth client add both redirect URIs:

- `https://getmotiongrove.com/gbp/oauth/callback` (Business Profile)
- `https://getmotiongrove.com/agency/seo/google/callback` (Search Console and Analytics)

Scopes on the consent screen: `business.manage`, `webmasters.readonly`, `analytics.readonly`. Publish the consent
screen; Google may require verification for the last two.

### 3. DataForSEO

Create an account, add credit, and use the API login and password (not the website password). Keyword research,
competitor research, rank checks and map grids all bill this one account. Then run `php artisan seo:rank-sync-locations`
once to load search areas.

### 4. AI

Optional. AI rewriting uses the existing AI gateway: `OPENAI_ACTIVE=true`, `OPENAI_API_KEY`, then
`AGENCY_SEO_AI_CONTENT_ENABLED=true`, then tick AI drafting when activating a preset. Without it, drafts are templates.

### 5. Forge environment variables

```
QUEUE_CONNECTION=database            # any real queue; "sync" would run audits inside the scheduler
GOOGLE_BUSINESS_PROFILE_CLIENT_ID=
GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET=
GOOGLE_BUSINESS_PROFILE_REDIRECT=https://getmotiongrove.com/gbp/oauth/callback
AGENCY_SEO_GOOGLE_REDIRECT=https://getmotiongrove.com/agency/seo/google/callback
DATAFORSEO_LOGIN=
DATAFORSEO_PASSWORD=
SEO_RANK_TRACKING_ENABLED=true
AGENCY_SEO_RESEARCH_ENABLED=true
AGENCY_SEO_GEO_GRID_ENABLED=true
AGENCY_SEO_REPORT_EMAIL_ENABLED=false   # true to email client reports (uses the existing mail setup)
AGENCY_SEO_AI_CONTENT_ENABLED=false
AGENCY_SEO_GBP_WRITES_ENABLED=false     # true only after a test on one real profile
GBP_PUBLISHING_ENABLED=false            # posts, photos, replies: same advice
```

**OpenAI models retire on 2027-01-14.** `gpt-4o` and `gpt-4o-mini` are this app's defaults, so every AI feature (not
only SEO) stops on that date unless the routes are moved. OpenAI's named replacement is `gpt-6-luna` ($0.10 input,
$0.01 cached, $0.50 output per million tokens, read 2026-12-24). No call to it has been made from this app yet: set
these, try one AI draft, and raise each route's `*_PRICE_VERSION` by one when you change it.

```
AI_ROUTE_<ROUTE>_MODEL=gpt-6-luna
AI_ROUTE_<ROUTE>_INPUT_PRICE_MICROUSD_PER_MTOK=100000
AI_ROUTE_<ROUTE>_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK=10000
AI_ROUTE_<ROUTE>_OUTPUT_PRICE_MICROUSD_PER_MTOK=500000
AI_ROUTE_<ROUTE>_PRICE_VERSION=2
```

`<ROUTE>` is every route `php artisan agency-seo:doctor` lists. `OPENAI_MODEL` (the older chat setting) needs the same
change.

Do **not** set `SEO_RANK_COST_PER_PAGE_MICROS`; it no longer exists. Prices default to the list prices below.

**Platform spending maximums.** Defaults: $25 a month per agency workspace, $10 a day and $150 a month for the whole
platform. Only these variables raise them, and nothing else does:

```
SEO_RANK_APPROVED_WORKSPACE_MONTHLY_CAP_MICROS=   # micro-USD: 150000000 is $150
SEO_RANK_APPROVED_GLOBAL_DAILY_CAP_MICROS=
SEO_RANK_APPROVED_GLOBAL_MONTHLY_CAP_MICROS=
```

At the defaults one agency fits about 61 Standard, 25 Growth or 8 Intensive clients. For 100 Growth clients with AI
(about $118 a month) 150000000 / 25000000 / 200000000 is enough; for 100 Intensive with AI (about $316) use
400000000 / 60000000 / 500000000. The global figures are shared with every other customer of the platform. Each value is
also bounded in code ($2,000 workspace, $1,000 daily, $10,000 monthly).

### 6. Scheduler and workers

1. `php artisan migrate --force` (`2027_03_20_100000`, `2027_03_22_100000`, `2027_03_23_100000`, `2027_03_24_100000`).
2. `php artisan config:cache`, `php artisan view:clear`, `php artisan queue:restart`.
3. Forge scheduler: `php artisan schedule:run` every minute. It starts a worker for the `automation` queue each minute.

Planner hourly, sweep every 5 minutes, scans daily 04:40, rank checks hourly, reports monthly, report email 09:15.
Manual: `php artisan agency-seo:run plan|sweep|reports|scans|deliver`.

### 7. Existing client onboarding

`php artisan agency-seo:doctor` (read-only, prints no secrets, calls no provider) lists every setting, whether the
queue and scheduler are moving, what each linked client still needs, and the monthly estimate for your client count.

For each client:

1. It must be linked to the agency and its account must have a paid (not trial) plan that includes SEO rank tracking.
   On a Core plan only 5 searches are tracked, whatever the preset says.
2. Services, a city, a map position for the main location, phone and website saved; an email if reports are to be sent.
3. Connect Business Profile, Search Console and Analytics (client → Connections & spending) with an account that has
   access.

Then, once for all of them: Client SEO → Presets → select → preview → activate, and save the approval for new clients.
Audits start within an hour (40 clients per hour), or at once with **Run audit**.

### 8. Outstanding manual requirements

- Your Google approvals, OAuth verification and each client's Google consent.
- DataForSEO credit, and the first real call to each provider: **none has been made**; everything is tested with fakes.
- Approving publications; setting primary category, name, address, service areas and special hours on Google by hand.
- Pointing the domains of `djkue`, `weddingsbydaniel` and `luminaauraevents` at this app (or applying patches by hand).
- Directory/citation submissions.

## Monthly cost

DataForSEO list prices read from the official pricing pages on 2026-12-22: organic Standard $0.0012 for the first 10
results + $0.0006 per further 10; local finder Standard $0.0006; Maps Live $0.002 per point; search volume Live $0.09
per request; Labs Live $0.012 per request + $0.00012 per item. One weekly check of one search is $0.0072 (five checks
counted per month). AI is this app's own maximum, not a price list. Hosting is not included.

| Per client per month | Standard | Growth | Intensive |
|---|---|---|---|
| Rank checks | $0.18 | $0.72 | $0.72 |
| Map grids | $0.10 | $0.15 | $2.13 |
| Research | $0.13 | $0.13 | $0.13 |
| **Total** | **$0.41** | **$1.00** | **$2.98** |
| With AI drafting (at most $0.18) | $0.59 | $1.18 | $3.16 |

| Clients, without / with AI | 5 | 10 | 25 | 50 | 100 |
|---|---|---|---|---|---|
| Standard | $2.04 / $2.94 | $4.07 / $5.87 | $10.18 / $14.68 | $20.36 / $29.36 | $40.72 / $58.72 |
| Growth | $4.99 / $5.89 | $9.97 / $11.77 | $24.93 / $29.43 | $49.86 / $58.86 | $99.72 / $117.72 |
| Intensive | $14.90 / $15.80 | $29.81 / $31.61 | $74.51 / $79.01 | $149.03 / $158.03 | $298.05 / $316.05 |

## Pausing

**Automation → Pause everything** stops publishing, sending and buying. Each client also has its own Pause.
