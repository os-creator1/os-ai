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
changes what `user.home` shows inside a Business.

## New routes

- `POST /account/workspace-mode` (`user.account.workspace-mode`) — the signed-in user's own choice.
- `GET /workspace/commands` (`user.workspace.commands`) — what this person may open here. `no-store`.

Both are in `ViewAsRouteClassification::SAFE`: they act only on the signed-in user, and the command
list is built from the context View-as has already narrowed.

## Integration points

### Session 1 — Grove AI (`docs/ai/GROVE-AI-CONTRACT.md`, PR #890)

Checked once against Session 1's implementation at `5f60d48c` (merged with this branch in a scratch
copy, not committed): AI Home picks up `/grove`, and capabilities, conversations, prepare, confirm,
refusals, messages, file upload and recommendations answered in the shapes the client reads. Undo and
plan progress were matched by reading the code, not exercised. The browser UI has not been run
against a live Grove, and no real model was called. Until Grove is installed, the existing Ask
MotionGrove routes are used.

The client switches to `/grove` only when a route named `customer.workspaces.businesses.grove.*`
exists **and** `config('grove.api_enabled')` (`GROVE_API_ENABLED`) is true.

Open with Session 1:

1. `POST /messages` is sent an extra `context: {type, uid}` from a record page. Grove currently ignores
   it. The question itself names the record.
2. `payload.blocks` (see [COMPONENTS.md](COMPONENTS.md)) has no producer. Proposals, facts, links, plans
   and file upload use Grove's real shapes.
3. `GET /recommendations` is not called: AI Home shows Home's own list, which is what Grove's default
   provider returns. Call it once another `InsightProvider` exists.
4. Grove's `throttle:N,1` routes have no prefix, so they share one per-user counter: ordinary requests
   can use up the 5-per-minute upload limit and return `429`.

Grove-only features (undo, registered actions in the command bar, file import, plan progress,
edited drafts) stay hidden on the current assistant.

### Session 4 — onboarding

Implement `App\Library\AiWorkspace\OnboardingPanelProvider` and tag it
`ai_workspace.onboarding_panels`. Without one, AI Home shows the existing setup checklist.

### Session 5 — insights

AI Home shows whatever Home's command band produces, so insights that reach Home reach AI Home.

## Shared files and merge order

Small edits to shared files: `routes/auth.php`, `UserController`, `ViewAsRouteClassification`,
both layout masters and `panels/navbar.blade.php`. `routes/customer.php` is untouched.

This can merge on its own with the flag off. Merge Session 1 before expecting any Grove feature.

## Limits

- AI Home exists inside a Business. The agency account frame and choosers keep Classic.
- No streaming: neither backend offers it.
- With the current assistant there is no undo, file import or typed result blocks.
- No design handoff had been supplied; the existing design system is the visual reference.

## Running costs

None added. Asking a question costs what Ask MotionGrove already costs, under its existing limits.
