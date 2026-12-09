# Local SEO — "After every event"

Status: implemented (Phase 2 of the local-SEO program). Related: `LOCAL-SEO-GENERATOR.md`, Contract 18 §8.6 (Reviews),
`implementation-contracts/18-SEO-EXPANSION.md`.

## What it does

Every finished event becomes a **follow-up** (`business_event_followups`). The owner confirms the venue and its city and adds a few
photos. That one action feeds the local signals MotionGrove can honestly feed:

| Owner action | What MotionGrove does with it |
|---|---|
| Photos | Stored as gallery assets of the Business's website, image description "Event at &lt;venue&gt;, &lt;city&gt;" |
| Venue + city that is a saved service area | Added to that area's confirmed local details (`_service_area_details`) — what `LocalAreaUsefulness` needs to give the area a real page on the next rebuild |
| Venue | Added to the Backlinks venues with the event as relationship evidence |

Nothing is published or rebuilt automatically: pages change only when the owner rebuilds and publishes (the generator's
upgrade-safety rule in `LOCAL-SEO-GENERATOR.md` §4).

## What counts as a finished event

Objective facts only — never how the event went:

* an appointment with status **Completed**, resolved within the last 14 days;
* a **won** deal whose Contact's event date (a date custom field whose key or label says "event date") is in the past, within 14 days,
  in the Business's own timezone.

Venue and city come from the Contact's own custom fields (`Venue`, `Venue city` / `Event city`), else an appointment's custom meeting
location. Detection is idempotent: `UNIQUE (business_id, source_type, source_id)`.

## Automatic review requests — a deliberate change to Contract 18 §8.6

Contract 18 §8.6 said "SEO sends nothing" and left review-asking to a customer-authored Automation. **The product owner decided to
change that** (session of 2026-12-09): MotionGrove may send the review request itself. The change is scoped and lives outside
`app/Library/Seo` (in `app/Library/LocalSeo`), so the Contract 18 Reviews module and its boundary tests are unchanged.

* **Off by default** (`business_local_seo_settings.auto_review_requests = false`). Deploying this sends nothing to any customer until
  the owner or their agency turns it on (SEO → After events).
* **Same door as Calendar booking texts:** `BusinessSmsSendingPath` for the Location-aware sender, then
  `CampaignRepository::checkQuickSendValidation()` / `quickSend()`. Wallet metering, managed/BYO routing and opt-out handling are the
  core's. A deterministic `managed_operation_key` (`local-seo:review:<follow-up id>`) and a conditional claim
  (`scheduled → sending`) make each request go out at most once; an interrupted send is never retried.
* **Google review policy, enforced by construction:** everyone with a finished event is asked the same way, with one fixed wording
  (thanks + one plain ask + the link). No sentiment, rating or "happy customer" filter exists in the path, no incentive and no quota.
* **Objective skips, each recorded with its reason:** automation off, no Contact, Contact opted out (re-checked at send time), no
  mobile number, no Location, no https review link, or the Contact was already asked at this Location within the review cooldown
  (`seo.reviews.request_cooldown_days`, default 90 — the same window manual requests use).
* **Timing:** from the end of the event day in the Business's timezone plus `review_delay_hours` (default 12, range 2–168), moved to the
  next allowed moment outside quiet hours (`BusinessSendWindow`).
* **Recorded:** a sent request writes the Reviews ledger row (`seo_review_requests`, channel `sms`, status `requested`), so it shows
  on the Reviews page and counts toward the cooldown of every later request.

## Owner nudge (mobile push)

A new follow-up can push "An event just finished. Add the venue and a few photos." to the owner's phone (generic text, no client
data). It is **off** until the app version that opens an event follow-up ships: set `MOBILE_PUSH_EVENT_FOLLOWUPS=true` then. An
older app ignores an unknown push kind, so the tap would open the app and do nothing.

## Schedule and pages

* `ProcessLocalSeoEvents` runs hourly at :23 — detect, nudge, schedule, send due requests. Each Business is isolated in its own
  try/catch.
* SEO → **After events** (`customer.workspaces.businesses.seo.events.*`): the list, the automatic-review switch, "Check for finished
  events". Same tenancy chain as every SEO page; SeoModule entitlement (Growth, Agency); `view_seo` reads, `manage_seo` writes.

## Not done here (follow-ups)

* The mobile screen that opens a follow-up and uploads photos from the phone.
* An event city that is not a saved service area is stored on the follow-up only; adding it as a new area is the owner's choice in
  setup.
* Email review requests (SMS only for now).
