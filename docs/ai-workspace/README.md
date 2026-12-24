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

## Agency AI Home

In an Agency account frame (not the agency's own business): the clients of this Agency's active
relationships, what is flagged on each, pending SEO and Google approvals, website and setup state, and
this month's SEO spend (only for someone allowed to spend it). The question buttons filter that table
in the browser. Opening a client is Agency "view as". Bulk work links to the agency screens.

## Integration status

Run on 24 December 2026 against a local merge of #888, #890 (`4b3d714d`), #892, #893, #894 and #895
with this branch: a real server, database and browser, with a rule-based stand-in for the model and no
outside network. Exercised: AI Home with insight cards and briefing, snooze, pipeline table and chart,
package and newsletter previews, confirm, draft editing, two file uploads and an import preview,
conversation rename and search, guided setup panel, agency AI Home, client switching, a phone width.
Not exercised: a real model, real providers, undo, plan progress.

That merge had two conflicts for whoever merges: a provider line in `config/app.php` (#893 and #894,
keep both) and `app/Library/AgencySeo/Content/ContentPublisher.php` (#888 and #892).

## Still needed from other modules

Grove (#890):

1. No conversation search or rename (provided here meanwhile).
2. `POST /messages` ignores the `context: {type, uid}` sent from a record page.
3. No producer for `opportunities`, `progress`, `profile_compare`, `auth` or `oauth` blocks, and none for
   customer summaries, quote or campaign previews or recipient lists beyond the proposal's own lines.
4. No streaming.
5. No agency-wide tools beyond the client list, so there is no cross-client chat or bulk action.

Google Business Profile (#892): its AI actions are off and not registered with Grove, so no profile
comparison card is produced.

## Shared files and merge order

Small edits to shared files: `routes/auth.php`, `routes/customer.php` (two routes), `UserController`,
`ViewAsRouteClassification`, both layout masters and `panels/navbar.blade.php`.

This can merge on its own with the flag off. Merge #890 before expecting any Grove feature.

## Limits

- No streaming: neither backend offers it.
- With the current assistant there is no undo, file import or typed result blocks.
- No design handoff had been supplied; the existing design system is the visual reference.

## Running costs

None added. Asking a question costs what Ask MotionGrove already costs, under its existing limits.
