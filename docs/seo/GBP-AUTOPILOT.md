# Google Business Profile Autopilot

**Version 1.1. Sources checked 25 December 2026.** Re-check the linked pages before changing behaviour that depends on them.

This extends the Google publishing queue (`docs/product/GBP-PUBLISHING.md`) and Agency SEO automation
(`AGENCY-SEO-IMPLEMENTATION.md`). There is one approval queue, one publisher, one Google connection and one spending
control. **It has never been run against real Google**: every provider call in development and tests was answered by a fake.

Nothing here promises a ranking, a position or a number of customers.

---

## 1. Official Google requirements

[Business Profile API policies](https://developers.google.com/my-business/content/policies),
[third-party policies](https://support.google.com/business/answer/7353941),
[representation guidelines](https://support.google.com/business/answer/3038177),
[post content](https://support.google.com/business/answer/7213077).

| Requirement | How it is met |
|---|---|
| No automated replies, listing edits or other actions without prior specific and express consent | Manual and Assisted need a per-item approval. Autopilot needs a recorded, per-client, per-operation authorization with the agreement noted |
| A quick, easy way to stop | Pause (client or agency), "Stop this" per operation, mode change, and **Stop automatic publishing** on the business's own queue page |
| Tell the business about changes to its account (within 48 hours) | An email to the business's own address, hourly (`agency-seo:run notices`), plus the existing in-app notification. Autopilot does not run without it (section 1a) |
| No automatic reverting of Google's changes | Changes are listed; restoring is a new request that a person approves |
| Stored Google content is temporary (30 days at most) and secure | Snapshots and change values are encrypted and purged daily (`agency-seo:run purge`), as are audit data and old values on profile tasks |
| No guaranteed placement claims | None made; recommendations are worded as suggestions |
| Real business name, few specific categories, truthful hours; no links or promotions in the description | Names and the primary category are never written. Descriptions with links, phone numbers or email addresses are refused |
| Posts with contact details in the text may be removed | Post and offer text is checked; the call to action is a button |

The owner's obligations under Google's third-party policy that are **not** software: the written disclosure to
clients, stating fees, and releasing a profile within 7 business days when asked.

## 1a. Google policy decisions

Read 25 December 2026. Where Google's text does not settle a point, the narrower behaviour is the default.

| Question | What Google says (source) | Decision |
|---|---|---|
| Storing content | "You cannot pre-fetch, cache, index, or store any content" except limited amounts, temporarily, at most 30 days, securely, and "It cannot be manipulated or aggregated in any way" ([API policies, Content storage](https://developers.google.com/my-business/content/policies)) | Snapshots and audits are purged at 30 days, copies taken from them (changes, task values) at 23 so none outlives 30; review text at its window; review ratings at 30 days. Google values are never written to the activity timeline. All of it goes at once when the business disconnects or Google reports access revoked |
| Adding up live figures for a report | The restriction above is written about stored content. The API Terms also limit derivative works unless the content owner or law permits ([terms 5.e](https://developers.google.com/terms)). The third-party policy expects performance reports and mentions aggregated data ([Insights](https://support.google.com/business/answer/7353941)). No page says plainly that monthly sums are allowed | **Off.** The report shows Google's daily values exactly as supplied, plus its own rating and review count. `GBP_REPORT_TOTALS_ENABLED=true` adds sums, month-over-month columns and new-review counts |
| Temporary caching | Limited, temporary, secure, to improve performance | The raw response, encrypted, one hour. Nothing derived is cached or stored |
| Emailing a report | "Share your Business Profile management cost and performance reports ... such as by email or via your website" (Insights) | Google figures are attached only when the agency confirms the recipients are the client's own addresses |
| Public share links | Non-public content may not be exposed to others without opt-in consent (terms 5.c); "publicly display" is restricted (5.e) | **Off** for the unauthenticated report link and its PDF (`GBP_REPORT_SHARED_LINK_ENABLED`) |
| Signed-in screens and PDF downloads | The business's own data, to the people managing it | On |
| One client's data shown to another | "You must not compare or share one customer's Business Profile-specific data with your other customers" | Every screen and report is scoped to one client, or to the agency managing them. Competitor figures come from map scans, not the Google APIs |
| Consent for automated actions | No review replies, listing edits "or other actions without the user's prior specific and express consent"; "Verbal consent isn't sufficient" for replying on a customer's behalf | Per-item approval, or a per-client, per-operation authorization that records the written agreement, lapses after `GBP_AUTHORIZATION_DAYS` (180) and is void if the connected profile or agency link changes |
| Telling the client | "provide notice to the end-client of the change within 48 hours", separate from Google's own notices | The email above. It names the kind of change and holds no Google content. Unsent changes show as overdue on the profile screen |
| Programmatic access by others | Agencies and end-clients may not use your project, or your APIs, in a way that avoids applying for their own; "End users ... need to manually sign in" | No public or partner API exposes any Google operation. Keep it that way. Whether an agency authorizing Autopilot inside MotionGrove counts as their "automatic use" is **not answered by either page**: confirm with Google before enabling Autopilot for agencies other than your own |
| Ending a client relationship | The client must be able to disassociate within 7 business days | The business can disconnect or stop automation itself at any time |
| Logs, backups, queues | Not addressed by any page | The Google-specific code logs the exception class only; the shared task runner also logs the error message. Jobs carry ids and what the agency typed, not Google content. **Set database backup retention to 30 days or less** so encrypted snapshots do not outlive the limit |
| Attribution | Display attribution as Google provides it and do not alter it | Report sections are headed and sourced "Google Business Profile" |

## 2. Supported API operations

| Operation | API | Status |
|---|---|---|
| Read profile, hours, special hours, services, categories, address, service area | Business Information v1 `locations.get` | Built |
| Edit description, website, phone, regular hours, special hours, services and their descriptions | `locations.patch` | Built; sent only after approval, read back |
| Add a category, change the primary category | `locations.patch`, category found with `categories.list` | Built. Primary category also needs a separate confirmation; never automatic |
| Replace the service area places (up to 20) on a profile that already has a service area | `locations.patch` `serviceArea` | Built. Each place needs its Google Place ID; business type and region are not changed |
| Yes/no attributes | `locations.updateAttributes` | Built. Other attribute types are guided |
| Booking link: create, or replace the link shown when it was requested | Place Actions v1 | Built |
| Duplicate search | `googleLocations.search` | Report-only |
| Posts: standard, offer, event | v4.9 `localPosts.create` | Built. Scheduled by MotionGrove (not Google's `scheduledTime`) so pause works |
| Photo upload, media list | v4.9 `media.startUpload` / `media.create` / `media.list` | Built |
| Reviews: read, rating and count, reply, moderation state | v4.9 `reviews.list`, `updateReply` | Built |
| Performance figures | Performance API `fetchMultiDailyMetricsTimeSeries` | Read when a report is opened; never stored (section 1a) |

**Not supported, and not simulated:** Questions and answers (API discontinued 3 November 2025); product posts and
ALERT posts; merging or reporting duplicate listings (no API); changing ownership or managers; business name and
address edits (deliberately manual: re-verification and suspension risk); open or closed status; accepting Google's
suggested edits; competitor review recency; post or photo view statistics. The business screen lists these under
"Done on Google, not by MotionGrove" with what was last read and a link.

API access itself must be granted by Google to the Cloud project, and each profile must be verified ("voice of
merchant"). Neither can be checked from this code base without the real project.

## 3. Industry research

Whitespark, *Local Search Ranking Factors 2026* (Darren Shaw, published November 2025): a **survey of 47 practitioners'
opinions**, not Google documentation and not measurement. Highest-ranked local pack factors it reports: primary
category (#1), proximity (#2), keywords in the business title (#3, adding them breaks Google's guidelines, so
MotionGrove never does), address in the city searched (#4), open at the time of search (#5), high ratings (#6),
additional categories (#8), quantity of reviews with text (#9), review recency (#11). Services appear lower
(predefined #22, custom titles #30).

In the same survey, posting signals rank near the bottom (about 148th to 168th of 187), photo quality 45th and owner
replies 122nd. No test shows that post frequency lifts rankings, so there is no posting quota: posts, photos,
descriptions and replies are treated as conversion work. Google's own guidance names only relevance, distance and
popularity ([answer 7091](https://support.google.com/business/answer/7091)). The versioned rulebook with each rule's
evidence and whether it is about ranking or conversion is `docs/seo/LOCAL-SEO-RULEBOOK.md`.

## 4. Experimental recommendations

These are MotionGrove's own judgement, with no published evidence that they change ranking: a weekly post, rotating
services and photos, service descriptions, adding a photo type that is missing, seasonal opening lines, and the
category suggestion when two or more nearby competitors list a category. Each is labelled a suggestion.

## 5. Operations that stay manual

Creating, claiming or verifying a profile; owners and managers; business name and address; marking open or closed;
creating a service area where none exists; non yes/no attributes; duplicates; Q&A; disputing reviews; accepting or
rejecting Google's suggested edits.

---

## 6. Modes and authorizations

| Mode | What happens |
|---|---|
| Manual | Recommendations only. Google writes are held and cannot be approved |
| Assisted (default) | Changes are prepared and wait for approval |
| Autopilot | As Assisted, plus the authorized routine operations are approved automatically |

The agency default can be Manual or Assisted, so new clients are enrolled automatically; **Autopilot is never a
default** and is authorized client by client (or for an explicitly ticked list) by the agency owner.

### Businesses without an agency

The same engine serves an independent business (**Automation settings** on its Google publishing queue). The
managing workspace is its own, it is opt-in, and it needs the Google Business Profile module on its plan and
`manage_google_business_profile`. Only the account owner can authorize Autopilot. No paid research, AI spend or
website change is run for it. It stops as soon as an agency takes the business on.

Autopilot is the existing approval queue approving eligible items on the recorded authorization:

| Operation | Eligible | Limit |
|---|---|---|
| Posts | Template-written, unedited, passes the text check, due within 7 days, and a photo with recorded rights exists | 1–7 a week |
| Photos | Media rights recorded as approved | 1–30 a month |
| Review replies | 4★ or 5★ (as authorized), no complaint or sensitive wording, not a duplicate text, and the review is re-read as still unanswered before sending | 5 a day |

Profile details and offer or event posts are never automatic. Revoking, leaving Autopilot, unlinking the client, or
the granting person losing access pulls back anything not yet sent. `GBP_AUTOPILOT_ENABLED` is the server switch.

## 7. Posts, reviews, photos, profile

* **Calendar:** 30 days rolling, refilled by the daily run; weekly, fortnightly or four-weekly; a chosen weekday or up to
  three chosen days, in the business's timezone; 1–3 posts a week, approved templates (`{business}`, `{service}`,
  `{city}`) or built-in wording, no close repeat within 8 weeks, tracked `utm_` links. Offer and event posts are
  typed by a person.
* **Reviews:** tone and sign-off per client; complaints and sensitive wording are marked high priority; replies that
  repeat a reviewer's contact details are refused; a review answered on Google is never overwritten; a reply Google
  rejects is shown as not published. Review text is kept only for the approval window.
* **Review requests:** unchanged existing automation (completed appointments and won deals, consented contacts, one
  per 90 days, no gating, no incentives).
* **Photos:** only the business's own published website photos. Rights can be approved or excluded per photo; the
  same picture is never uploaded twice.
* **Profile:** completeness checklist, competitor comparison from stored map scans, change history (before and
  after, 30 days) and restore of description, website, phone, hours and special hours through approval.
* **Photo rotation:** the approved photo used longest ago is chosen; a photo is not reused within 90 days while
  another is available.
* **When automation cannot run:** the business screen says why and what to do (switches, plan, connection,
  authorization, photo rights, missing facts, failed or stuck items). The managing owner is notified once when
  something new starts blocking Autopilot, and when a low or sensitive review needs a person.

## Monitoring and the profiles screen

The agency's Google profiles screen counts clients running on Autopilot, needing attention, waiting for approval, with
unanswered reviews, with scheduled posts, declining (a drop of 10 points in top-three share between two map scans) and
not automatic, each as a filter, with recent publications, the next post and the reason per client. A client's page
lists everything needing attention (blockers, corrections already prepared for approval, changes made on Google,
reviews, completeness, an outdated description, unset attributes, holidays without special hours, overdue notices) and
an activity timeline. Nothing Google changed is ever reverted by itself.

A send that never reported back is marked "outcome unknown" after an hour and is not replayed.

## Several clients at once

**Prepare for several clients** filters by business type, town and connection, previews each client (with the reason
anyone is left out), lets you untick, then queues one job per client: a 30-day calendar, holiday hours, or a description written from that
business's own facts (two clients whose facts give the same text are refused). Results show per client; prepared items
can be approved or withdrawn together, and failed clients retried. It only fills the existing approval queue.

## Monthly report

The agency report and the business screen show a Google Business Profile section: Google's daily views, clicks, calls
and direction requests, rating and review count today, replies waiting, competitors from the last stored scan and
recommendations. Work completed and ranking movement are the report's existing sections. Totals, comparisons, the
public link and email follow section 1a. A PDF already downloaded or emailed leaves MotionGrove's control.

## 8. Assistant tools (PR #890)

`App\Library\GbpAutopilot\Grove\GbpToolProvider` (module `gbp`) is tagged `assistant.tool_providers` by
`GbpAssistantServiceProvider` **only when that interface exists**, so this branch works without #890.

| Tool | Kind | Example |
|---|---|---|
| `gbp_unanswered_reviews` | read, counts only | "Show me which clients have unanswered reviews." |
| `gbp_needs_attention` | read | "Which clients need SEO attention this week?" |
| `gbp_competitor_gaps` | read, stored scans | "What are competitors doing better?" |
| `gbp_prepare_posts` | action, queues drafts | "Prepare a Google post for all eligible agency clients." |
| `gbp_schedule_month` | action, queues drafts | "Schedule posts for the next month." |
| `gbp_holiday_hours`, `gbp_change_hours` | action, approval task | "Prepare holiday opening hours." |
| `gbp_improve_description`, `gbp_draft_service_descriptions` | action, approval task | "Improve this business's Google description." |

No tool writes to Google: confirming in chat adds to the approval queue, and the exact content is approved there.
Risk is `medium`. A business is named, never given by id, and matched only against the businesses the actor manages;
missing details are asked for. These chat tools work on one business at a time.

**Agency-wide runs belong to the engine.** #890's agency operations call
`App\Library\GbpAutopilot\Actions\Catalog` (`config('grove.gbp_catalog')`); its methods and result shapes are a
contract. This branch adds three more operations to the engine's own orchestrator, registered only when it is present:
`agency_google_month`, `agency_google_holiday_hours`, `agency_google_description`.

To switch on: `GBP_AI_ACTIONS_ENABLED=true`, the engine's `GROVE_API_ENABLED=true`, and roll the `gbp` module out
(`php artisan grove:rollout`, or `GROVE_ENABLED_MODULES`).

`GbpAssistantIntegrationTest` and `GbpAgencyBulkOperationTest` skip without the engine. They were run in a temporary
merge of this branch with #888 `9ab905691`, #890 `14844882f`, #891 `380daa3f4` and #893 `b48df15b2`; re-run when
any of those move.

## 9. Activation

Use the Google Cloud project Google already approved for the Business Profile APIs.

**1. APIs to enable** (Cloud console, APIs and services): Google My Business API (v4.9), My Business Account Management,
My Business Business Information, My Business Place Actions, Business Profile Performance, and, per Google's setup
page, My Business Verifications, My Business Notifications and My Business Lodging. Quota 300 QPM means approved; 0
means not ([prerequisites](https://developers.google.com/my-business/content/prereqs)).

**2. OAuth.** Scope `https://www.googleapis.com/auth/business.manage`. Web client with authorized redirect URI
`https://getmotiongrove.com/gbp/oauth/callback` (confirm with `php artisan route:list --name=gbp.oauth.callback`; it
must match exactly). Consent screen published for that scope.

**3. Forge environment**

| Variable | Default | Purpose |
|---|---|---|
| `GOOGLE_BUSINESS_PROFILE_CLIENT_ID`, `_CLIENT_SECRET`, `_REDIRECT` | none | the OAuth client |
| `GOOGLE_BUSINESS_PROFILE_MIRROR_RETENTION_DAYS` | unset (nothing kept) | existing mirror retention, at most 30 |
| `GBP_PUBLISHING_ENABLED` | false | posts, photos and replies may be sent |
| `AGENCY_SEO_GBP_WRITES_ENABLED` | false | profile edits may be sent |
| `GBP_CHANGE_NOTICES_ENABLED` | false | change emails to businesses; needs working mail |
| `GBP_AUTOPILOT_ENABLED` | false | standing authorizations take effect |
| `GBP_AI_ACTIONS_ENABLED` | false | assistant tools and action catalogue |
| `GBP_AUTHORIZATION_DAYS` | 180 | how long an authorization lasts |
| `GBP_HISTORY_DAYS` | 30 | Google content retention, capped at 30 |
| `GBP_REPORT_TOTALS_ENABLED`, `GBP_REPORT_SHARED_LINK_ENABLED` | false | section 1a |

**4. Deploy:** `php artisan migrate --force` (`2027_04_05_100000`, `2027_04_06_100000`), `config:cache`, `route:cache`,
`view:clear`, restart queue workers.

**5. Scheduler and workers.** Forge's scheduler must run `php artisan schedule:run` every minute, and a queue worker
must be running and must include the `automation` queue (one job per client for several-client preparation and
refreshes; `config/horizon.php` does not list it, so a Horizon worker would not process it). Used here: `ProcessGbpPublishing` (10 minutes), `agency-seo:run plan` (hourly), `sweep` (5 minutes),
`notices` (hourly at :41), `purge` (02:50), `deliver` (09:15).

**6. One client first**
1. Set only the OAuth variables. The client's owner signs in, you choose their location; confirm it is verified.
2. Open the client's Google page: check the read profile and "Needs attention".
3. Enter the business's notice email. Get written agreement naming posts, photos and/or review replies.
4. Turn on `GBP_CHANGE_NOTICES_ENABLED`, then `GBP_PUBLISHING_ENABLED` and `AGENCY_SEO_GBP_WRITES_ENABLED`. Stay in
   Assisted. Approve one post. Check it on Google and that the email arrives, then one small profile edit.
5. Only then `GBP_AUTOPILOT_ENABLED`, that one client in Autopilot, one operation. Watch a week.

**Emergency shutdown**, fastest first: pause the client or the whole agency (holds anything not yet sent); "Stop this"
on an authorization; set `GBP_AUTOPILOT_ENABLED=false`, or `GBP_PUBLISHING_ENABLED=false` and
`AGENCY_SEO_GBP_WRITES_ENABLED=false`, then `php artisan config:cache` and restart workers; last resort, disconnect the
profile (also deletes stored Google content) or revoke the OAuth client in Cloud console.

**Cost:** Google charges nothing for these APIs. Templates cost nothing. Change emails use your existing mail service.
AI rewriting and map scans are the existing paid, separately authorized features with their own caps.

## 10. Merge order and shared files

1. PR #888 (live domains). The earlier conflict in `ContentPublisher` is resolved on this side; with it present, post
   links use the live domain.
2. PR #890, #891 and #893 merge cleanly with this branch in any order.
3. This work.

Shared files edited here: `routes/customer.php`, `app/Console/Kernel.php`, the Agency SEO layout, planner, task
runner, approvals, rulebook, content calendar, report PDF and delivery, and the GBP publishing classes.
