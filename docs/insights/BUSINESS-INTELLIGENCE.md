# Business Intelligence and proactive recommendations

An extension of the Growth Center on the RFC-002 Opportunity Engine. No new
engine, action path or AI call: every figure is a database query and every
sentence is fixed copy.

## Switching it on

| Variable | Default | Needed |
|---|---|---|
| `BUSINESS_INSIGHTS_ENABLED` | `false` | yes |
| `OPPORTUNITY_ENGINE_ENABLED` | `false` | yes, findings are stored by that engine |
| `BUSINESS_INSIGHTS_UPTIME_ENABLED` | `false` | only for website downtime checks |

The Business also needs the `ai_coo_basic` plan feature and the person the
`business_advisor` permission. Off means: no new rules, routes (404), links or
scheduled work.

Findings are (re)computed by the existing `growth:evaluate` schedule. Reports
are built by `insights:generate` (hourly at :20), which queues one job per
Business once its local time passes 06:00 and marks it in the cache once
handled (built, or skipped as not entitled). Both need the scheduler, a queue
worker and a shared cache. Nothing is emailed, texted or pushed.

## Deploying

1. `composer install` (no new dependencies).
2. `php artisan migrate`: creates `business_insight_reports`,
   `business_insight_preferences`, `business_website_checks` and
   `business_package_costs`, and adds an index on
   `crm_opportunities(business_id, created_at)`.
3. Set the two variables, `php artisan config:cache`, restart queue workers.

Rollback: set `BUSINESS_INSIGHTS_ENABLED=false`. Findings already stored by the
new rules stop being listed because their rule keys are no longer registered.

## JSON contract (AI Home, owner app)

Session-authenticated, under
`/workspaces/{workspaceUid}/businesses/{businessUid}/insights`:

| Request | Returns |
|---|---|
| `GET /feed?limit=1..50` | `{insights: [...], total}`, ranked, default 5 |
| `GET /items/{id}` | one insight plus `affected_records` |
| `GET /items/{id}/actions` | the action plan for an open insight (below) |
| `POST /packages/{uid}/costs` | `labor`, `travel`, `consumables`, `service`, `other` as decimals; blank clears |
| `GET /briefing` | `{greeting, date, timezone, lines, today, urgent, revenue_attention, changes, actions}` (at most 5 actions) |
| `GET /reports/{daily\|weekly\|monthly}` | `{period, date_range, baseline, generated_at, version, revised, sections}` |
| `GET /range?from=&to=` | up to 366 days, against the days before and, when recorded, a year earlier |
| `GET /revenue` | revenue needing attention, plus `blocks` (chart, table) |
| `GET /events` | event business figures, plus `blocks`; `applies: false` when there is no event data |
| `GET /coverage` | each area with `ready` and what is missing |
| `POST /items/{id}/dismiss` | `reason` optional |
| `POST /items/{id}/snooze` | `days`: 1, 3, 7 or 30 |
| `POST /items/{id}/resolve` | marked as already handled |
| `POST /preferences` | `muted_categories[]`, `priority_categories[]` (per person) |

`GET /workspaces/{agencyWorkspaceUid}/agency-insights?concern=&q=&page=` (with
`Accept: application/json`) returns client health: `{clients, total, matching,
page, pages, summary}`, 25 per page, no client cap. Each client has a `status`,
`concerns` (one sentence of evidence each), 30-day lead and booking counts and
top rule titles. It describes recorded data and predicts nothing.

An insight: `id, type, category, category_label, title, headline, explanation,
evidence {summary, figures}, date_range {from, to, label}, baseline,
impact {level, amount, assumption, expected}, confidence, urgency, severity,
location, affected_count, action {label, url, registry_key}, detail_url,
controls, more_locations, rank`. `action.proposal` is `{tool, args, label}`
when the AI engine can prepare it for the whole finding, otherwise null (with
`action.disabled_reason` where a tool exists). `action.plan_url` points at the
record-by-record plan, or is null.

### Action plan (`GET /items/{id}/actions`)

Returns 404 once the insight is dismissed, snoozed, resolved or not readable.

```
{ insight_id, type, title, headline, evidence: {summary, figures},
  fallback: {label, url}, selectable, notes: [string],
  items: [ { key, title, detail: [{label, value}],          // affected record
             history: [{from, text, at}], eligible, reason,
             actions: [ { tool, label, kind, effect, args,  // args = preview content
                          available, disabled_reason, required_permissions } ] } ] }
```

`kind` is `draft`, `send`, `change` or `preview`. To show a Prepare button,
AI Home posts `{tool, args, client_request_id}` to the engine's
`grove/actions/prepare` and renders its preview and confirmation. It needs no
eligibility logic of its own: draw a button only where `available` is true and
show `reason` / `disabled_reason` otherwise. The person may edit `message`,
`body`, `subject`, `seo_title` or `meta_description` before preparing.

## Permissions

A finding is listed, opened, changed or planned only with the permission of the
module it quotes (CRM and contacts `view_contact`, conversations `chat_box`,
documents `payments_contracts`, website `website`, automations `automations`,
Google `view_google_business_profile`, ads the platform's view permission), on
top of the plan, hidden-module and Location rules. Records inside a plan are
narrowed again to the person's Locations. While viewing as a client no engine
action is offered and package costs are neither shown nor saved. The Growth
Center's own pages keep their existing rules.

## Package costs

Optional, per catalog package, visible only with every Location and Payments &
Contracts. Estimated contribution = price less recorded direct costs; it is not
net profit. With no recorded cost there is no figure; unrecorded categories are
named. Stored in its own table that no customer-facing page reads.

People limited to some Locations get only their Locations' findings, no
reports and no business-wide briefing lines.

## Platform-owner report (owner app, Session 2)

`App\Library\Insights\PlatformInsights::report($actorUserId)` — platform
administrators only, aggregate counts, no names, records or amounts. It has no
route: the owner app exposes it through its own authenticated API.

`{schema: 1, generated_at, businesses: {total_active_status, active_30_days,
active_previous_30_days, inactive_30_days, new_30_days, definition}, onboarding:
{required, by_status, completion_percent, stuck_at_step}, feature_adoption:
{crm, messaging, …}, trials: {last_90_days, previous_90_days, note}, problems:
[{type, title, businesses, findings}], setup_problems: [...]}`

A rate that rests on too little data is `null`. `summary()` returns `problems`
only.

## Ranking

Engine priority score (impact, urgency, goals, confidence, freshness, effort),
plus 5 for findings that expire soon and 10 for categories the person put
first. Muted categories are left out; one row per kind of problem.

## AI engine integration (Session 1, os-creator1/os-ai#890)

- `BusinessInsightProvider` implements `InsightProvider::insights($context)`
  and, while the flag is on, replaces the default Growth provider (which would
  repeat the same findings).
- `InsightTools` registers two tools through `AssistantToolProvider::TAG`:
  `business_briefing` (read, module `business`) and `prepare_payment_reminders`
  (hand-off, module `money`, sends nothing). They need those modules switched on
  in the engine's rollout. `draft_newsletter` (the promotion button) needs
  `marketing`. Switch them on with `php artisan grove:rollout` or
  `GROVE_ENABLED_MODULES=business,money,marketing`.
- A button is shown only when the engine would accept the tool from that person
  (permission, plan and rollout). Otherwise the finding keeps its link.
- Proposals reuse engine tools: `draft_reply`, `draft_newsletter`,
  `prepare_automation`.
- `InsightAssistantAdapterTest` is skipped on this branch. It passes against a
  local merge with the engine (`3352797`); run it after both are on `main`.
- Record-by-record plans reuse `draft_reply`, `send_reply`, `send_email`,
  `move_opportunity`, `merge_contacts`, `update_website_page`,
  `set_automation_state` and `build_automation`. Each is previewed and confirmed
  one at a time through the engine.
- `prepare_review_replies` (added here, module `business`) lists drafted Google
  replies, flags sensitive ones and hands over to the publishing queue.

## AI Home (Session 6, os-creator1/os-ai#891)

AI Home reads `/feed`, `/briefing` and the item controls, replacing its plain
Growth list so nothing shows twice. Verified on a local merge with `aff2d2e`:
the fields it draws are present. Its cards offer a link and "Ask Grove", not
Prepare buttons; drawing them from the action plan above is a change in
Session 6's script.

Merge order: any. Every integration stays dormant until the other code exists.

Shared files touched: `config/app.php`, `routes/customer.php` (one require),
`app/Console/Kernel.php`, `app/Library/Growth/*`,
`app/Enums/Workspace/WorkspaceMemberModule.php`, the Growth header and Agency
clients views, `.env.example`.

## What needs data before it can say anything

The Today screen lists these under "Not checked yet" (`GET /coverage`): reviews
need a connected Google profile; competitor changes need two weeks of map scans;
page and traffic trends need eight weeks of visits; downtime needs a live domain
and the probe switched on; advertising needs a connected account; event figures
need event dates on at least five won deals.

## Not covered

- Email opens and clicks (not tracked), so only delivery problems are reported.
- Net profit by package (only estimated contribution from recorded direct costs).
- Callback tasks: MotionGrove has no task list.
- Disputed payments: no such status is recorded.
- Started-but-not-sent forms per page.
- Currency conversion: amounts are kept per currency, never added together.
- No statistical significance is claimed; small samples show "Not enough data".

## Cost

No AI or provider calls, so no usage cost. Database: three small tables and one
report job per active Business per day. The optional probe sends one `HEAD` per
published website every 15 minutes (batch of 200).

## Which dates count as available

A date is offered for a promotion only when someone recorded as bookable can
work it: weekly hours or that date's own hours, less time off and busy time in
an active Google or Microsoft calendar, on a weekday the business has worked,
with no appointment booked and room left for another event. With no working
hours recorded, no dates are claimed.

## Every check and the action it offers

**Real action** changes or sends something when confirmed; **draft** saves or
pre-fills without sending; **preview** shows and hands over; otherwise the check
is **navigation only**. All need the AI engine installed, `GROVE_API_ENABLED`,
the tool's module switched on and the person's permission; without that the
button opens the screen where the work is done.

### Lead generation and marketing

| Check | Key | Action |
|---|---|---|
| Inquiries are missing contact details | `leads.missing_information:v1` | Navigation only: Complete details |
| Possible duplicate contacts | `leads.duplicate_contacts:v1` | **Real action**: side-by-side merge preview, merged only on confirm |
| Text messages are failing to deliver | `marketing.sms_delivery_failures:v1` | Navigation only: Check numbers |
| Many newsletter emails are not being accepted | `marketing.email_delivery_problems:v1` | Navigation only: Clean your list |
| A text campaign failed | `marketing.campaign_failed:v1` | Navigation only: Review campaign |

### Lead response

| Check | Key | Action |
|---|---|---|
| New leads are waiting for a first reply | `crm.unanswered_new_leads:v1` | **Draft** text follow-up, or **real action** (email on confirm) for leads with no conversation |
| Customer messages are waiting for a reply | `conversations.inbound_awaiting_reply:v1` | **Draft**: a follow-up per chosen person, with their conversation |
| Replies are slower than your target | `responses.slow_first_response:v1` | **Draft**: a follow-up per chosen person, with their conversation |
| Missed calls with no follow-up | `responses.missed_calls:v1` | **Real action**: text or email per caller, sent only on confirm (no task list exists) |

### Sales

| Check | Key | Action |
|---|---|---|
| Open deals have gone quiet | `crm.stale_opportunities:v1` | **Real action**: follow-up and stage move, each on confirm |
| High-value deals have gone quiet | `crm.high_value_stale_opportunities:v1` | **Real action**: follow-up and stage move, each on confirm |
| Open leads with nothing scheduled next | `leads.no_next_action:v1` | **Real action**: follow-up and stage move, each on confirm |
| Event dates are close and the deal is still open | `leads.event_approaching:v1` | **Real action**: follow-up and stage move, each on confirm |
| Fewer deals are being won | `sales.conversion_decline:v1` | Navigation only: Review lost deals |

### Proposals and contracts

| Check | Key | Action |
|---|---|---|
| Sent proposals are still unsigned | `documents.proposal_unsigned:v1` | Navigation only: View proposals |
| Upcoming events have unsigned contracts | `events.unsigned_contract:v1` | Navigation only: Chase signatures |

### Payments

| Check | Key | Action |
|---|---|---|
| Signed work has an unpaid balance | `documents.signed_unpaid:v1` | **Real action**: email per balance on confirm; nothing is charged |
| A payment is past its due date | `payments.overdue_balance:v1` | **Real action**: email per balance on confirm; also a reminder list (preview) |
| A customer payment did not go through | `payments.failed_payment:v1` | **Real action**: email per balance on confirm; nothing is charged |
| Payments are coming due | `payments.upcoming_due:v1` | Navigation only: View payments |
| Upcoming events have taken no payment | `events.without_payment:v1` | **Real action**: email per balance on confirm; nothing is charged |

### Calendar and events

| Check | Key | Action |
|---|---|---|
| Some booking types cannot be booked yet | `booking.type_not_ready:v1` | Navigation only: Fix booking types |
| Very little time is open for booking this week | `booking.low_near_term_availability:v1` | Navigation only: Review availability |
| Upcoming bookings overlap | `schedule.conflicts:v1` | Navigation only: Open calendar |
| Past appointments were never closed out | `schedule.outcome_missing:v1` | Navigation only: Record outcomes |
| Bookings soon with money or a signature outstanding | `schedule.balance_due_before_booking:v1` | Navigation only: Review documents |
| Video meeting links failed to create | `schedule.video_link_failed:v1` | Navigation only: Open calendar |
| Your busiest weekday has open dates | `schedule.open_high_demand_dates:v1` | **Draft**: a promotion newsletter |
| Upcoming appointments were never confirmed to the customer | `schedule.confirmation_not_sent:v1` | Navigation only: Open calendar |
| You have open working days | `schedule.availability_gaps:v1` | **Draft**: a promotion newsletter |
| You have available event dates to fill | `events.open_saturdays:v1` | **Draft**: a promotion newsletter |
| Last year's corporate customers have not rebooked | `events.rebook_last_year:v1` | **Real action**: email per customer on confirm |
| Upcoming events have no venue recorded | `events.missing_venue:v1` | **Real action**: email per customer on confirm |

### Website

| Check | Key | Action |
|---|---|---|
| Your website is not published | `website.not_published:v1` | Navigation only: Finish your website |
| Your website shows out-of-date packages | `website.package_out_of_sync:v1` | Navigation only: Review website |
| Some website pages are hidden from search | `website.pages_hidden_from_search:v1` | **Draft**: missing page titles and descriptions; other fixes are explained |
| Website traffic has dropped | `website.traffic_drop:v1` | **Draft**: missing page titles and descriptions; other fixes are explained |
| Fewer form visitors are sending an inquiry | `website.form_conversion_drop:v1` | Navigation only: Check your forms |
| A website form may be broken | `website.form_silent:v1` | Navigation only: Test the form |
| No visits are being recorded | `website.tracking_missing:v1` | Navigation only: Open website |
| A website domain is not working | `website.domain_problem:v1` | Navigation only: Fix domain |
| Individual pages are losing visitors | `website.page_decline:v1` | **Draft**: missing page titles and descriptions; other fixes are explained |
| Form inquiries are not becoming leads | `website.form_failures:v1` | Navigation only: Investigate |
| Your website is not responding | `website.downtime:v1` | Navigation only: Investigate |

### Forms

| Check | Key | Action |
|---|---|---|
| A live form has not received any submissions | `forms.active_without_submissions:v1` | Navigation only: View forms |

### SEO and competitors

| Check | Key | Action |
|---|---|---|
| Your website has technical SEO issues to fix | `seo.technical_findings:v1` | **Draft**: missing page titles and descriptions; other fixes are explained |
| Some keywords you track are not on your website | `seo.keywords_not_covered:v1` | **Draft**: missing page titles and descriptions; other fixes are explained |
| Questions your customers ask have no article yet | `content.topics_not_covered:v1` | Navigation only: See topics |
| An article needs a review | `content.article_stale:v1` | Navigation only: See what needs review |
| Some keywords are close to the first page | `seo.rank_just_outside_top_10:v1` | Navigation only: View keywords |
| Some keywords dropped in search results | `seo.meaningful_rank_drop:v1` | Navigation only: View keywords |
| Keyword rankings have not been checked lately | `seo.rank_data_stale:v1` | Navigation only: View keywords |
| Your keywords are not tracked for ranking yet | `seo.keywords_not_tracked:v1` | Navigation only: Track keywords |
| A competitor is showing up more often | `competitors.advancing:v1` | Navigation only: Review rankings |

### Google profile and listings

| Check | Key | Action |
|---|---|---|
| A directory listing does not match your details | `citations.needs_attention:v1` | Navigation only: Review listings |
| Important directories have not been checked | `citations.directories_not_checked:v1` | Navigation only: Check directories |
| Google Business Profile needs attention | `profile.problems:v1` | Navigation only: Review profile |

### Reviews

| Check | Key | Action |
|---|---|---|
| No review link is saved for this location | `reviews.no_review_link:v1` | Navigation only: Add review link |
| No review requests recorded recently | `reviews.no_recent_requests:v1` | Navigation only: Ask for reviews |
| Google reviews are waiting for a reply | `reviews.awaiting_reply:v1` | **Preview**: drafted replies with escalations; approval stays in the Google queue |

### Advertising

| Check | Key | Action |
|---|---|---|
| Ads are spending without bringing results | `ads.zero_conversion_spend:v1` | Navigation only: Review ads |
| Leads from ads cost more than your target | `ads.cpl_above_target:v1` | Navigation only: Review ads |
| Ad spend is running ahead of budget | `ads.budget_over_pacing:v1` | Navigation only: Review ad budget |
| Ads are spending on searches that are not bringing results | `ads.search_term_waste:v1` | Navigation only: Review search terms |
| An ad is not delivering properly | `ads.delivery_issue:v1` | Navigation only: Review ads |
| An ad audience may be getting tired of your ad | `ads.high_frequency_weak_results:v1` | Navigation only: Review ads |
| Advertising results are getting more expensive | `ads.cost_rise:v1` | Navigation only: Review ads |

### Automations

| Check | Key | Action |
|---|---|---|
| Automations are failing repeatedly | `automations.repeated_failures:v1` | **Real action**: pause on confirm, with the failure reasons |
| Published workflows are not running | `automations.inactive_workflows:v1` | Navigation only: Check triggers |
| Customers may get the same message twice | `automations.duplicate_sends:v1` | **Real action**: pause on confirm, with the failure reasons |
| New leads have no automatic follow-up | `automations.missing_followup:v1` | **Draft**: an unpublished follow-up workflow |

### Connections

| Check | Key | Action |
|---|---|---|
| Your ad numbers have not updated recently | `ads.sync_stale:v1` | Navigation only: Open ads |
| Connect an ad account to see how your ads perform | `ads.connection_needed:v1` | Navigation only: Open ads |
| A connected service stopped working | `integrations.broken:v1` | Navigation only: Reconnect |
| An external calendar is no longer syncing | `integrations.calendar_sync:v1` | Navigation only: Reconnect calendar |
