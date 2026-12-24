# Business Intelligence and proactive recommendations

An extension of the Growth Center on the RFC-002 Opportunity Engine. No new
engine, action path or AI call: every figure is a database query and every
sentence is fixed copy.

## Switching it on

| Variable | Default | Needed |
|---|---|---|
| `BUSINESS_INSIGHTS_ENABLED` | `false` | yes |
| `OPPORTUNITY_ENGINE_ENABLED` | `false` | yes, findings are stored by that engine |

The Business also needs the `ai_coo_basic` plan feature and the person the
`business_advisor` permission. Off means: no new rules, routes (404), links or
scheduled work.

Findings are (re)computed by the existing `growth:evaluate` schedule. Reports
are built by `insights:generate` (hourly at :20), which queues one job per
Business once its local time passes 06:00. Both need the scheduler and a queue
worker. Nothing is emailed, texted or pushed.

## Deploying

1. `composer install` (no new dependencies).
2. `php artisan migrate`: creates `business_insight_reports` and
   `business_insight_preferences`, and adds an index on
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
| `GET /briefing` | `{greeting, date, timezone, lines: [{text, source, values}], actions}` |
| `GET /reports/{daily\|weekly\|monthly}` | `{period, date_range, baseline, generated_at, sections}` |
| `POST /items/{id}/dismiss` | `reason` optional |
| `POST /items/{id}/snooze` | `days`: 1, 3, 7 or 30 |
| `POST /items/{id}/resolve` | marked as already handled |
| `POST /preferences` | `muted_categories[]`, `priority_categories[]` (per person) |

`GET /workspaces/{agencyWorkspaceUid}/agency-insights` (with
`Accept: application/json`) returns the agency's linked clients ordered by
attention: names, counts and rule titles only.

An insight: `id, type, category, category_label, title, headline, explanation,
evidence {summary, figures}, date_range {from, to, label}, baseline,
impact {level, amount, assumption, expected}, confidence, urgency, severity,
location, affected_count, action {label, url, registry_key}, detail_url,
controls, more_locations, rank`.

People limited to some Locations get only their Locations' findings, no
reports and no business-wide briefing lines.

`App\Library\Insights\PlatformInsights::summary($actorUserId)` gives the
platform owner aggregate counts per problem type. It has no route; the owner
app exposes it through its own API.

## Ranking

Engine priority score (impact, urgency, goals, confidence, freshness, effort),
plus 5 for findings that expire soon and 10 for categories the person put
first. Muted categories are left out; one row per kind of problem.

## AI engine integration (Session 1, os-creator1/os-ai#890)

`App\Library\Insights\Assistant\BusinessInsightProvider` implements the
engine's `InsightProvider`. `BusinessInsightsServiceProvider` does nothing
until the engine's classes exist; then, while the flag is on, it replaces the
default Growth provider (which would repeat the same findings).

- The contract document shows `insights($context, int $limit)`; the code has
  `insights($context)`. The adapter accepts both.
- Insights carry no `actionTool`: none of the findings maps to an engine action
  whose arguments can be derived safely. They link to the screen instead.
- `action.registry_key` (`insight_*`) is an identifier for consumers, not an
  executable action.
- `InsightAssistantAdapterTest` is skipped until the engine is merged. It was
  run against a local merge with that branch at `dc65d94`.

Merge order: the two can merge in either order. After both are on `main`, run
`tests/Feature/Insights/InsightAssistantAdapterTest.php`.

Shared files touched: `config/app.php`, `routes/customer.php` (one require),
`app/Console/Kernel.php`, `app/Library/Growth/*`,
`app/Enums/Workspace/WorkspaceMemberModule.php`, the Growth header and Agency
clients views, `.env.example`.

## Not covered

- Unanswered Google reviews and competitor changes beyond what existing Growth,
  SEO and reputation rules already read.
- Pages with declining engagement and abandoned (started, not sent) forms per
  page; only site-wide traffic and form conversion are compared.
- External calendar sync failures and website uptime probing.
- Attribution beyond the recorded lead source.
- No statistical significance is claimed anywhere; small samples show
  "Not enough data".

## Cost

No AI or provider calls, so no usage cost. Database: two small tables and one
report job per active Business per day. The agency overview checks entitlement
per client and is capped at 100 clients.
