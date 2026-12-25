# Guided setup (conversational onboarding)

A second way to set up a Business, at `/setup`, behind `GUIDED_SETUP_ENABLED`. The classic `/onboarding`
wizard is unchanged and stays available. With the flag on, setup is offered on the classic screen, Home, AI Home
(when the AI Workspace is present) and Settings, and can optionally start by itself for brand-new accounts.

## How it works

| Step | Where |
|---|---|
| Read website, files, Google profile, plain words | `app/Library/GuidedSetup/Discovery` |
| Sourced suggestion cards, confidence, evidence | `SuggestionStore`, `guided_setup_suggestions` |
| Questions and answers (rule based, no model) | `GuidedSetup/Conversation` |
| Industry playbooks | `GuidedSetup/Playbooks` (add a `PlaybookProvider` and list it in `config/guided_setup.php`) |
| Account configuration through existing services | `GuidedSetup/Configure` |
| Guided connections with return detection | `GuidedSetup/Connections` |
| Logo and colours | `GuidedSetup/Branding` |
| Saved payment terms | `GuidedSetup/Finance` |
| Owner App reporting (see `OWNER-REPORTING-CONTRACT.md`) | `GuidedSetup/Analytics/PlatformOnboardingReport` |
| Checklist and explicit switch-on | `GuidedSetup/Activation` |
| Agency drafts, templates, CSV/Excel import, readiness, hand-over | `GuidedSetup/Agency`, `/workspaces/{uid}/agency/setup` |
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
| `GUIDED_SETUP_AUTO_FOR_NEW` | `false` | Brand-new accounts start in guided setup; "Use classic setup" opts out. |
| `GUIDED_SETUP_OCR_ENABLED` | `true` | Read photos and scanned PDFs locally. Needs `tesseract` and `pdftoppm`. |
| `GUIDED_SETUP_TESSERACT_PATH`, `GUIDED_SETUP_PDFTOPPM_PATH` | from `PATH` | Where those programs are. |
| `GUIDED_SETUP_AI_EXTRACTION_ENABLED` | `false` | Allows the extra AI pass. Each business must still tick the box. |
| `GUIDED_SETUP_QUEUE` | `default` | Queue for the reading job. A worker must listen on it. |

Self-serve Analytics and Search Console reuse `AGENCY_SEO_GOOGLE_CLIENT_ID`, `_SECRET` and `_REDIRECT`, with the
redirect URI already registered for agencies.

## Deploy

1. On the server: `apt-get install tesseract-ocr tesseract-ocr-eng poppler-utils`.
2. `php artisan migrate` runs `2027_04_05_100000_create_guided_setup_tables` (new tables only).
3. Set the variables, then rebuild the config cache.
4. Restart queue workers (`php artisan queue:restart`). The reading job may run 300 seconds: the queue
   connection's `retry_after` should be longer than that.
5. The scheduler must be running (it reads chosen Google properties daily at 03:40).

To turn it off again, set `GUIDED_SETUP_ENABLED=false`. Records already built in the account stay.

## What a new account gets

"Automatic" means prepared with no typing when the information is on the website or in a shared file.

| Area | State | What is left for a person |
|---|---|---|
| Business profile, contact details, service areas, hours | Automatic from what is read | Confirm the cards |
| Country, timezone, currency, business type | Asked (or from an agency template) | A few answers |
| Logo and colours | Found and previewed | One press to apply |
| Packages and prices, FAQs | Automatic from website, files, scans | Confirm; scanned prices are confirmed one by one |
| Pipeline, contact groups, tags, custom fields | Automatic from the industry playbook | Nothing |
| Inquiry form (fields connected to contact fields) | Built, switched off | Switch on |
| Appointment types and booking | Built, switched off | Switch on; availability on the existing screen |
| Follow-up workflows | Drafts | Review and switch on |
| Email and text templates | Automatic | Edit if wanted |
| Contract | Draft with bracketed blanks | Complete and approve |
| Deposit, balance, terms, cancellation, tax note | Asked, never invented | Confirm once; press to apply to a document |
| Website | Draft when asked for | Review and publish |
| Search phrases | Suggested | Nothing |
| Gmail/Microsoft, calendar, Google profile, Stripe | Guided, returns to setup | Sign in |
| Analytics, Search Console | Guided sign-in for independent businesses | Sign in, choose the property |
| Phone and text number, domain | Guided to the existing screen | Choose, pay, carrier registration, DNS |
| Subscription, customer messages, publishing | Never automatic | Explicit approval |

Without a website or files, only the playbook setup and the answered questions are filled in.

## Retention

All setup tables cascade from the session or the business, so permanent account deletion removes them
(`GuidedSetupRetentionTest`). Uploaded logos and unreadable scans are stored in `guided_setup_files` until then; a
scan that was read is deleted at once.

## Integration with other work

- **Grove AI (PR #890).** `Integration/Assistant` provides a read tool (`onboarding_status`) and an
  `InsightProvider`. They are tagged only when those interfaces exist. Either merge order works. Checked by
  merging it with #888, #890, #891, #893 and #895 on 2026-12-24; `GuidedSetupAssistantContractTest` is skipped without it.
- **AI Workspace (#891).** #891 ships its own `GuidedSetupPanel`, which reads this module's checklist for AI Home.
  This branch registers nothing there, so there is one implementation.
- **Business Intelligence (#893).** Merging with this branch conflicts in `config/app.php` only: keep both
  provider lines.
- **Owner App (#895).** `OWNER-REPORTING-CONTRACT.md`. No screen or route is added here.
- **Recommendations.** The recommendation records come from `Integration/SetupInsights` through the same
  `InsightProvider` interface.
- **Shared files touched:** `AiUsageCategory`, `config/ai.php`, `config/app.php`, `routes/customer.php` (one
  `require`), `ViewAsRouteClassification`, `AccountRecordGraph`, `AgencySeoConnectionsController` (Google callback),
  `BusinessOnboardingController`, `CustomerMenuBuilder`, the onboarding, dashboard and document views, `.env.example`.

## Cost

With AI extraction off, guided setup makes no model call. With it on, calls go through the existing AI
gateway, count against the account's AI allowance under `onboarding_discovery`, and are billed by the provider.

## Limits

- No tax calculation exists in MotionGrove; the tax note is wording only.
- FAQs are stored as message snippets.
- OCR is English, up to 5 PDF pages; handwriting and busy photos read poorly.
- Calendar is connected per person, not per business.
- Agencies prepare a draft; only the client builds it into their own account.
- A percentage deposit is worked out when the terms are applied; apply again after changing the lines.
- Live Google, Stripe, email, phone and AI providers have not been exercised; tests use fakes.
