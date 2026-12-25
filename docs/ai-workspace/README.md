# AI workspace and command bar

A second way of operating MotionGrove, alongside Classic. It is a front end only: no AI backend,
no second recommendation engine, no new execution path.

## Turning it on

| Setting | Default | Meaning |
|---|---|---|
| `AI_WORKSPACE_ENABLED` | `false` | The Classic/AI switch, AI Home, command bar and Ask Grove. |

One migration: `2027_04_06_060600_add_workspace_mode_to_users_table` (nullable `users.workspace_mode`).
No asset build: `public/css/ai-workspace.css` and `public/js/ai-workspace/*.js` are served as they are.
Roll back by setting the flag to `false`; the column can stay.

The assistant keeps its own switches and spending limits. With AI off, the workspace still works:
navigation, creating, switching and search call no model, and a question shows the server's
"switched off" answer.

## Frontend audit (what this builds on)

| Need | Existing piece reused |
|---|---|
| Home data | `DashboardSnapshot` (command band, headlines, recent work, billing) |
| Recommendations | Home's primary move, attention and queue (Growth engine) |
| Appointments | the assistant's actor-scoped `schedule` read |
| Conversations | `AssistantService` and the `home.assistant.*` routes |
| Navigation and modules | `CustomerMenuBuilder` |
| Create permissions | `DashboardLinkGate` |
| Business switching | `ContextSwitcherPresenter` |
| Record search | the Global Search endpoint |
| Themes | the `--color-*` tokens and the top bar's `--mg-topbar-*` tokens |

Classic is unchanged. No route, permission or module depends on the workspace choice; it only
changes what `user.home` shows inside a Business or an Agency account.

## New routes

- `POST /account/workspace-mode` (`user.account.workspace-mode`) — the signed-in user's own choice.
- `GET /workspace/commands` (`user.workspace.commands`) — what this person may open here. `no-store`.
- `GET …/home/conversation-search` and `POST …/home/assistant/conversations/{uid}/rename` — your own
  conversations in this Business, over the assistant's tables. No model call. Move these into the Grove
  conversation API when it offers them.

The first two are in `ViewAsRouteClassification::SAFE`; the last two are Business-scoped.

## What each other module adds (all optional)

Each is used only when its code is present and its own switch is on. Without it, this branch behaves as
if it did not exist.

| Module | Switch | What appears here |
|---|---|---|
| Grove AI (#890) | `GROVE_API_ENABLED`, then rollout (`GROVE_ENABLED_MODULES` or `php artisan grove:rollout`) | Registered actions, result cards, file import, undo, plans |
| Business Intelligence (#893) | `BUSINESS_INSIGHTS_ENABLED` | Evidence-backed cards with Done, Dismiss and Snooze, and the daily lines; the agency table's lead trend |
| Guided setup (#894) | `GUIDED_SETUP_ENABLED` | Setup progress, missing items and connection cards on AI Home |

The browser asks the Business Intelligence routes itself, so their plan, permission and Location rules
apply unchanged. Guided setup is read through its own `ActivationChecklist`; no second checklist is kept.

## Design

The owner-approved "MotionGrove next generation" prototype is the visual reference: tokens per theme
(Light, Dark, Mocha), Figtree, the 256px sidebar, the ask box, metrics, ranked recommendations, the
conversation view, approval cards, the command bar and the phone layout with its tab bar. No prototype
data is used. Sections the prototype does not have (setup, activity, the agency console) use the same
components. Differences: the Classic/AI switch, the appearance picker, History and Delete stay in the
top bar; the sidebar lists only what the person's Classic menu offers.

## Agency AI Home

In an Agency account frame: the clients of this Agency's active relationships, what is flagged on each,
approvals, website and setup state, SEO spend, and a Grove console on
`/workspaces/{ws}/agency/grove` (#890): typed questions, the engine's operations, client selection,
a preview with eligible and left-out clients and cost, confirmation, per-client results, and retry of
the ones that did not go through. The API takes one client or every eligible client, so a partial
selection makes one engine preview per client, each listed and confirmed together.

## Integration status

Run on 25 December 2026 against a local merge of #890 (`14844882f`), #892 (`65bac0fff`),
#893 (`b48df15b2`), #894 (`049da0587`), #895 (`a0bf7c5a9`), #896 (`241ac60f2`) and main (`80365eb8b`,
which already holds #888) with this branch: a real server, database and browser, a rule-based stand-in
for the model and no outside network.

Exercised: AI Home; "Prepare a follow-up" from an insight card; a two-step plan (tag contacts, then a
newsletter draft) with the next step appearing on confirmation; undo of the tagging; a workflow preview;
command bar; reload recovery; Classic mode; Ask Grove on inbox, calendar, pipeline, contacts,
automations and website; agency questions, a Google post preview, confirmation, per-client "not done"
results with reasons; Light, Dark and Mocha at 390, 768, 1280 and 1920px.

Not exercised: a real model or provider; a successful Google post (the seeded clients have no service
and town, so both were honestly refused); guided setup's own screens in this run; spreadsheet import in
this run (exercised on 24 December).

### Merge conflicts for whoever merges

- `config/app.php`: keep both provider lines (#893 `BusinessInsightsServiceProvider`, #894
  `GuidedSetupServiceProvider`).
- `app/Library/AgencySeo/Gbp/ProfileAudit.php` (#892 against #895): keep #895's `whileServing` guard and
  put #892's `ProfileHistory::record` call inside it, so nothing is written for a business no longer served.
- `ContentPublisher.php` now merges cleanly: it keeps the live-domain lookup (`ClientFacts::siteUrl`).

## Still needed from other modules

Grove (#890):

1. No conversation search or rename (provided here meanwhile).
2. `POST /messages` has no record context, so a question from a record page carries the record's name
   in its text.
3. A proposal does not return its `tool` and `args`, so only previews this screen prepared itself (from
   an insight) and draft blocks can be edited before approval.
4. No producer for `opportunities`, `progress`, `profile_compare`, `auth` or `attachment` blocks, and no
   customer summary, invoice, quote or package preview, campaign preview or recipient list blocks.
5. No streaming.
6. Agency API: no multi-client argument, no operation for incomplete onboarding (answered here from the
   table), no retry of failed clients within a proposal, and the free router misses "need my attention"
   (handled here by calling the same read).

Business Intelligence (#893): no proposal for Google review replies.

## Shared files and merge order

Small edits to shared files: `routes/auth.php`, `routes/customer.php` (two routes), `UserController`,
`ViewAsRouteClassification`, both layout masters and `panels/navbar.blade.php`.

This can merge on its own with the flag off. Merge #890 before expecting any Grove feature.

## Switches for the whole experience

`AI_WORKSPACE_ENABLED`, `GROVE_API_ENABLED`, `GROVE_ENABLED_MODULES` (or `grove:rollout`; the agency
console needs `agency`, Google operations need `gbp`), `BUSINESS_INSIGHTS_ENABLED`,
`OPPORTUNITY_ENGINE_ENABLED`, `GUIDED_SETUP_ENABLED`, `GBP_AUTOPILOT_ENABLED`, `GBP_AI_ACTIONS_ENABLED`.

## Limits

- No streaming: no backend offers it. A working state is shown until the answer arrives.
- With the legacy assistant alone there is no undo, file import or typed result blocks.
- Voice input appears only where the browser offers speech recognition; the browser's vendor turns the
  audio into text, and nothing is sent until the person presses send.

## Running costs

None added. Asking a question costs what Ask MotionGrove already costs, under its existing limits.
