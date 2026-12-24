# Guided setup (conversational onboarding)

A second way to set up a Business, at `/setup`, behind `GUIDED_SETUP_ENABLED`. The classic `/onboarding`
wizard is unchanged; with the flag on it shows one link to `/setup`.

## How it works

| Step | Where |
|---|---|
| Read website, files, Google profile, plain words | `app/Library/GuidedSetup/Discovery` |
| Sourced suggestion cards, confidence, evidence | `SuggestionStore`, `guided_setup_suggestions` |
| Questions and answers (rule based, no model) | `GuidedSetup/Conversation` |
| Industry playbooks | `GuidedSetup/Playbooks` (add a `PlaybookProvider` and list it in `config/guided_setup.php`) |
| Account configuration through existing services | `GuidedSetup/Configure` |
| Connections (links to existing screens) | `GuidedSetup/Connections` |
| Checklist and explicit switch-on | `GuidedSetup/Activation` |
| Agency drafts, templates, CSV import, hand-over | `GuidedSetup/Agency`, `/workspaces/{uid}/agency/setup` |
| Progress, drop-off, events | `GuidedSetup/Analytics`, `guided_setup_events` |

Rules that hold everywhere:

- Only confirmed or edited cards are used to build. Existing values are not overwritten.
- `guided_setup_artifacts` records what was built, so a second run adds only what is missing.
- Forms and appointment types are created switched off; workflows are drafts; contracts are drafts.
- Website and file text is data. Fetching goes through the existing SSRF-safe `ExternalSite` fetcher.
- Messages that look like passwords, keys or card numbers are refused and not stored.
- Guided setup is denied while viewing a client.

## Environment variables

| Variable | Default | Effect |
|---|---|---|
| `GUIDED_SETUP_ENABLED` | `false` | Turns the feature on. |
| `GUIDED_SETUP_AI_EXTRACTION_ENABLED` | `false` | Extra AI pass over fetched text. Each value must quote the source or is dropped. |
| `GUIDED_SETUP_QUEUE` | `default` | Queue for the reading job. A worker must listen on it. |

## Deploy

1. `php artisan migrate` runs `2027_04_05_100000_create_guided_setup_tables` (new tables only).
2. Set the variables, then rebuild the config cache.
3. Restart queue workers (`php artisan queue:restart`).

To turn it off again, set `GUIDED_SETUP_ENABLED=false`. Records already built in the account stay.

## Integration with other work

- **Grove AI (PR #890).** `Integration/Assistant` provides a read tool (`onboarding_status`) and an
  `InsightProvider`. They are tagged only when those interfaces exist. Either merge order works. Checked by
  applying this change on top of #890 at `af6980b`; `GuidedSetupAssistantContractTest` is skipped without it.
- **Recommendations.** The recommendation records come from `Integration/SetupInsights` through the same
  `InsightProvider` interface.
- **Shared files touched:** `AiUsageCategory`, `config/ai.php`, `config/app.php`, `routes/customer.php` (one
  `require`), `ViewAsRouteClassification`, `AccountRecordGraph`, the onboarding view, `.env.example`.

## Cost

With AI extraction off, guided setup makes no model call. With it on, calls go through the existing AI
gateway, count against the account's AI allowance under `onboarding_discovery`, and are billed by the provider.

## Limits

- Google Analytics and Search Console have no self-serve sign-in yet; the checklist says so.
- Logo and brand colours are shown, not applied to the account.
- There is no invoice-preference store; deposit terms go into the contract draft.
- FAQs are stored as message snippets.
- Scanned images and image-only PDFs are not read.
- Calendar and other connections finish on their existing screens; return to `/setup` afterwards.
