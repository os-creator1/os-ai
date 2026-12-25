# Google Business Profile Autopilot

**Version 1.0. Sources checked 24 December 2026.** Re-check the linked pages before changing behaviour that depends on them.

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
| Tell the business about changes to its account (within 48 hours) | An in-app notification when each item or profile edit is sent, and when a change made on Google is noticed |
| No automatic reverting of Google's changes | Changes are listed; restoring is a new request that a person approves |
| Stored Google content is temporary (30 days at most) and secure | Snapshots and change values are encrypted and purged daily (`agency-seo:run purge`), as are audit data and old values on profile tasks |
| No guaranteed placement claims | None made; recommendations are worded as suggestions |
| Real business name, few specific categories, truthful hours; no links or promotions in the description | Names and the primary category are never written. Descriptions with links, phone numbers or email addresses are refused |
| Posts with contact details in the text may be removed | Post and offer text is checked; the call to action is a button |

The owner's obligations under Google's third-party policy that are **not** software: the written disclosure to
clients, stating fees, and releasing a profile within 7 business days when asked.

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
| Performance figures | Performance API `fetchMultiDailyMetricsTimeSeries` | Read when a report is opened; never stored |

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

Ranks for posting frequency, replies and photos were not verified from the source and are not claimed.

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

* **Calendar:** 30 days rolling, chosen weekday, 1–3 posts a week, approved templates (`{business}`, `{service}`,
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

## Monthly report

The agency report (screen, shared link, PDF and email) and the business screen show a Google Business Profile
section: views, website clicks, calls, direction requests, new reviews for the month and the month before, the
rating and count today, reviews waiting for a reply, competitors from the last stored scan and recommendations.
Work completed and ranking movement are the report's existing sections.

Google figures are read when the report is opened, cached encrypted for one hour and **never written into the
report record**. A month total is shown only when Google reported every day; otherwise "Not available". Google's
policy limits manipulating or aggregating its content: the totals here are sums of its daily values, shown to the
business they belong to. Confirm this reading with Google if in doubt. A PDF already downloaded or emailed leaves
MotionGrove's control.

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
missing details are asked for. The action tools work on one business at a time.

**Agency-wide runs belong to the engine.** #890 has its own agency operations (`agency_prepare_google_posts`,
`agency_change_google_hours`, `agency_draft_google_services`, `agency_unanswered_reviews`, `agency_competitor_gaps`)
that call `App\Library\GbpAutopilot\Actions\Catalog` (`config('grove.gbp_catalog')`). The catalogue's three methods
and result shapes are a contract: change them only with that adapter. Holiday hours, description improvement and
30-day scheduling have no agency-wide operation yet; they work one business at a time.

To switch on: `GBP_AI_ACTIONS_ENABLED=true`, the engine's `GROVE_API_ENABLED=true`, and roll the `gbp` module out
(`php artisan grove:rollout`, or `GROVE_ENABLED_MODULES`).

`tests/Feature/AgencySeo/GbpAssistantIntegrationTest.php` skips without the engine. It was run, with #890's own
tests including its real-catalogue test, in a temporary merge with #890 at `2ebd53093`; re-run after #890 changes.

## 9. Configuration, deployment, cost

| Variable | Default | Purpose |
|---|---|---|
| `GBP_PUBLISHING_ENABLED` | false | existing: posts, photos, replies may be sent |
| `AGENCY_SEO_GBP_WRITES_ENABLED` | false | existing: profile edits may be sent |
| `GBP_AUTOPILOT_ENABLED` | false | standing authorizations take effect |
| `GBP_AI_ACTIONS_ENABLED` | false | the assistant tools and action catalog answer |
| `GBP_HISTORY_DAYS` | 30 | Google content retention, capped at 30 |

The existing `GOOGLE_BUSINESS_PROFILE_*` OAuth settings are required for any real use.

Deploy: `php artisan migrate --force` (`2027_04_05_100000_create_gbp_autopilot_tables`), `config:cache`,
`route:cache`, `view:clear`, restart the queue workers. The scheduler gains `agency-seo:run purge` (daily 02:50).
Enable the switches one at a time, on one client first.

**Cost:** Google does not charge for the Business Profile APIs (quota-limited). Templates cost nothing. AI rewriting
and map scans are the existing paid, separately authorized features with their own caps.

## 10. Merge order and shared files

1. PR #888 (live domains, AI model parameters): touches `ContentPublisher`, `AgencySeoController`, the Agency SEO
   implementation document. Merge first and resolve here.
2. PR #890 (Grove AI): shares `routes/customer.php`; merged cleanly in the test worktree. The tools in section 8
   register themselves once it is present; either order is safe.
3. This work.

Shared files edited here: `routes/customer.php`, `app/Console/Kernel.php`, the Agency SEO layout, planner, task
runner, approvals, rulebook, and the GBP publishing classes.
