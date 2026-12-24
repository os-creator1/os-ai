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
| Edit description, website, phone, regular hours, special hours, services and their descriptions, additional category | `locations.patch` | Built; sent only after approval, read back |
| Booking link | Place Actions v1 | Built (existing) |
| Attributes (read, to suggest) | `attributes.list`, `locations.getAttributes` | Read only |
| Duplicate search | `googleLocations.search` | Built (existing), report-only |
| Posts: standard, offer, event | v4.9 `localPosts.create` | Built. Scheduled by MotionGrove (not Google's `scheduledTime`) so pause works |
| Photo upload, media list | v4.9 `media.startUpload` / `media.create` / `media.list` | Built |
| Reviews: read, reply, reply moderation state | v4.9 `reviews.list`, `updateReply` (`reviewReplyState`, `policyViolation`) | Built |

**Not supported, and not simulated:** Questions and answers (API discontinued 3 November 2025); product posts and
ALERT posts; merging or deleting duplicate listings; changing ownership or managers; writing service areas (needs
Google place IDs MotionGrove does not hold) or attributes; business name, address and primary category edits
(deliberately manual because they can trigger re-verification or suspension); competitor review recency (the data
provider does not report it); post or photo view statistics.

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

Creating, claiming or verifying a profile; owners and managers; business name, address, primary category; marking
open or closed; service areas; attributes; duplicates; Q&A; disputing reviews; accepting or rejecting Google's
suggested edits.

---

## 6. Modes and authorizations

| Mode | What happens |
|---|---|
| Manual | Recommendations only. Google writes are held and cannot be approved |
| Assisted (default) | Changes are prepared and wait for approval |
| Autopilot | As Assisted, plus the authorized routine operations are approved automatically |

The agency default can be Manual or Assisted, so new clients are enrolled automatically; **Autopilot is never a
default** and is authorized client by client (or for an explicitly ticked list) by the agency owner.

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

## 8. AI actions (integration with Grove AI, Session 1)

`App\Library\GbpAutopilot\Actions\Catalog` exposes `gbp_prepare_posts`, `gbp_change_hours`,
`gbp_unanswered_reviews`, `gbp_competitor_gaps`, `gbp_draft_service_descriptions`. They only read or add to the
approval queue. **Off (`GBP_AI_ACTIONS_ENABLED=false`) and not connected to any assistant.**

Session 1's engine (PR #890, `docs/ai/GROVE-AI-CONTRACT.md`) was open and unmerged when this was written, so no
second registry was built. After it merges, a `GbpToolProvider` tagged `assistant.tool_providers` should wrap these:

| Here | Grove contract |
|---|---|
| `name` / `description` | `key` / `description` |
| `parameters()` | `rules()` |
| `prepares() = false` | `ReadTool` |
| `prepares() = true` | `ActionTool`, `risk: high`; `execute()` calls the same service and only queues |
| `client` argument | the Business from `AssistantContext` |

That contract is Business-scoped and offers no cross-client bulk writes, so "every client" forms stay agency-screen
only until Session 1 adds an agency scope. Independent (non-agency) businesses have the existing manual-approval
queue only; they have no mode screen yet.

## 9. Configuration, deployment, cost

| Variable | Default | Purpose |
|---|---|---|
| `GBP_PUBLISHING_ENABLED` | false | existing: posts, photos, replies may be sent |
| `AGENCY_SEO_GBP_WRITES_ENABLED` | false | existing: profile edits may be sent |
| `GBP_AUTOPILOT_ENABLED` | false | standing authorizations take effect |
| `GBP_AI_ACTIONS_ENABLED` | false | the AI action catalog answers |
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
2. PR #890 (Grove AI): shares `routes/customer.php` only. The adapter in section 8 follows it.
3. This work.

Shared files edited here: `routes/customer.php`, `app/Console/Kernel.php`, the Agency SEO layout, planner, task
runner, approvals, rulebook, and the GBP publishing classes.
