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
| Business Intelligence (#893) | `BUSINESS_INSIGHTS_ENABLED` | Evidence-backed cards with Done, Dismiss and Snooze, record-by-record preparation, and the daily lines; the agency table's lead trend |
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

Run on 25 December 2026 on a local merge of this branch (`072fa1fb9`) with main `80365eb8b` and:

| PR | Branch | Head |
|---|---|---|
| #888 | agency-seo-activation-17981211321609 (already in main) | `9ab905691` |
| #890 | bold-bell-xgglqi | `9411e6aac` |
| #892 | confident-hawking-a2g5fk | `8a1d0f208` |
| #893 | business-intelligence-insights | `227aac24a` |
| #894 | conversational-onboarding | `5b6784a35` |
| #895 | blissful-brown-h8x1vn | `f77633836` |
| #896 | blissful-brown-h8x1vn-seo-account-deletion | `0a17fc5ce` |

The browser demonstrations ran with #892 at `d09a8273a` and #893 at `f594e79cc`. Both then moved
(event-date availability and the age of stored Google values); they were merged again and the
AgencySeo, Insights, AiWorkspace and Grove suites rerun: 373 tests, 3,513 assertions, all passing.

A real Laravel server, MySQL database and browser with disposable data. The model was a rule-based
stand-in and Google was the fake provider from the test suite. No live provider, message or spend.

### Demonstrated

- Spreadsheet import (10 rows): automatic column mapping, group, preview of 6 new, 1 already a contact,
  1 repeated, 2 without a valid phone, then confirmation and 6 contacts imported.
- Insight "Prepare a follow-up": 3 of 6 records can be prepared, 3 left out with the reason; bulk
  preparation gives one preview per record, each naming its recipient.
- One reply edited three times (one live confirmation each time); double click sends one confirmation;
  replays answer "replayed"; no message sent.
- Two-step plan with reload before and between steps, undo, and cancel.
- Business switching with no data from the first business on the second.
- Guided setup: resume from Home, answer a question, leave and return.
- Agency: view as a client and return with nothing carried over; Google posts for 4 eligible clients
  with a paused one left out; a mixed result (done, not done, failed); retry of only the two that did not
  go through, with no duplicate posts. Posts stop in the approval queue.
- Recipients changed after a preview (the previewed set is what runs), a second business confirming the
  first one's preview (404), a client paused after the preview (skipped), the same confirmation sent
  three times (one post each).
- Light, Dark and Mocha; 390, 768, 1280 and 1920px on Home, insights, approval, import, command bar and
  the agency console.

### Tests

- Grove, Assistant, AgencySeo, Insights, GuidedSetup, AiWorkspace and Security suites on the merge:
  1,099 tests, 9,647 assertions, 3 skipped. Seven failures (`ChatBoxSecurityTest` six,
  `CustomerContextSecurityTest` one) also occur on untouched main; one more is caused by the local
  stand-in model file and is not part of any branch.
- `tests/js/ai-workspace.spec.js`: 15 scenarios in real Chromium, run by the AI workspace CI workflow.
  It covers the 12 review findings; each of the 12 fails against the scripts from before the fix.

### Found in other modules

1. #890 `import_contacts`: an existing contact with no Location is not recognised as a duplicate.
2. #890/#892: the agency Google post preview marks a client eligible without checking for a recorded
   service and town; it is then reported "Not done".
3. #890: a plan step with nothing to change (the tag is already on everyone) never completes, so the
   plan stays open.
4. #890: asking the same thing twice makes two independent plans; each needs its own confirmation.
5. Application-wide: account permissions are read at sign-in, so removing one does not affect a session
   that is already open, including its pending previews. After signing in again the confirmation is
   refused and nothing changes.

### Merge conflicts for whoever merges

- `config/app.php`: keep both provider lines (#893 `BusinessInsightsServiceProvider`, #894
  `GuidedSetupServiceProvider`).
- `app/Library/AgencySeo/Gbp/ProfileAudit.php` (#892 against #895): keep #895's `whileServing` guard and
  put #892's `ProfileHistory::record` call inside it, so nothing is written for a business no longer served.

## Still needed from other modules

None of these appeared in #890's latest head (its newest commits are documentation and account-deletion
declarations). Each would belong to the Grove engine (Session 1):

| Needed | Contract |
|---|---|
| Record context | `POST /messages` accepts `context: {type, id}`; the server authorizes it and builds the facts. |
| Editable proposals | A proposal returns `tool`, `args` and which arguments may be edited. |
| Selected clients | Agency `POST /actions` accepts `args.clients: [uid]` as one proposal over exactly that set. |
| Per-client retry | `POST /actions/{uid}/retry` returns a preview for the failed and not-done clients. |
| Agency onboarding | A read operation listing clients with incomplete setup. |
| Cards | `opportunities`, `progress`, `profile_compare`, `auth`, `attachment`, customer summary, invoice and campaign previews. |
| Streaming | Server-sent events on `POST /messages`. |
| Conversations | Search and rename (provided here meanwhile). |

Business Intelligence (Session 5, #893): no proposal for Google review replies.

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
