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
- A person viewing a client cannot use guided setup, except an agency applying its own draft (see Agencies).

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

## Deploy on Forge

Nothing here runs until `GUIDED_SETUP_ENABLED=true`, so the code can be deployed first and switched on later.

### Minimum to launch

1. Deploy, then `php artisan migrate --force`.
2. Make sure the admin currency list has at least the currencies your customers use.
3. Confirm the existing `schedule:run` job runs every minute and `QUEUE_CONNECTION` is not `sync`.
4. Set `GUIDED_SETUP_ENABLED=true`, then `php artisan config:cache` and `php artisan queue:restart`.
5. Run `php artisan guided-setup:ready`. It changes nothing and prints no secrets; fix every `FAIL`.

Everything else is optional and limits only its own part when missing: the OCR packages, Google sign-ins,
AI extraction, and Grove. Raise the web upload limit to 5 MB if owners will upload price lists.

**1. Server packages** (SSH as `forge`, once per server that runs PHP or queue workers):

```bash
sudo apt-get update && sudo apt-get install -y tesseract-ocr tesseract-ocr-eng poppler-utils
```

PHP needs `zip`, `xml` (XMLReader), `gd`, `intl` and, for the command line, `pcntl` (check with `php -m`).
The command line can differ from the web PHP, so check both.
Uploads are up to 4 MB: set the site's max upload size to at least 5 MB in Forge (PHP's default is 2 MB).

**2. Queue.** The repository's own worker is the scheduler:
`queue:work --queue=automation,default,batch --timeout=120 --tries=1 --max-time=180 --stop-when-empty`, every
minute (`app/Console/Kernel.php`). Before enabling, check what production really runs: `QUEUE_CONNECTION` in the
environment and any queue worker or daemon configured in Forge.

- The reading job sets its own `$timeout = 300`, which overrides `--timeout=120`. It hands long reads back to the
  queue after about 100 seconds.
- If `retry_after` is not above 300, picture and scan reading switches itself off so a long read is never started
  twice; typed text and websites still work.
- `retry_after` must exceed 300 for OCR. With `QUEUE_CONNECTION=database` it is already 9000: **change nothing**.
  The `redis` connection is configured at 90; if production uses it, do not enable guided setup until that is
  raised for the workers (it affects every job on that connection, so check the other jobs first).
- Leave `GUIDED_SETUP_QUEUE=default`. A different name needs a worker that listens on it.
- With `QUEUE_CONNECTION=sync` files are read during the web request. Do not use it in production.
- The job runs in the scheduler's worker, so later scheduled commands in that same tick wait for it. The next
  minute's tick is unaffected.

**3. Scheduler.** Forge's scheduled job `php artisan schedule:run` every minute must exist. It also runs the daily
03:40 read of chosen Google properties.

**4. Environment** (then `php artisan config:cache`):

```
GUIDED_SETUP_ENABLED=true
GUIDED_SETUP_AUTO_FOR_NEW=false        # true once you want new signups to start here
GUIDED_SETUP_OCR_ENABLED=true
GUIDED_SETUP_AI_EXTRACTION_ENABLED=false
GUIDED_SETUP_QUEUE=default
```

`GUIDED_SETUP_TESSERACT_PATH` and `GUIDED_SETUP_PDFTOPPM_PATH` only if the programs are not on `PATH`.
`BUSINESS_ONBOARDING_ENABLED` stays `true`: guided setup completes the classic wizard's steps.
The platform's currency list (admin, Currencies) must contain the currencies owners will choose.

**5. Migration.** `php artisan migrate --force` runs `2027_04_05_100000_create_guided_setup_tables` (new tables
only). Then `php artisan queue:restart`.

**6. OAuth.** Gmail/Microsoft, calendar, Google Business Profile and Stripe use the existing connection screens
and their existing settings. Self-serve Analytics and Search Console reuse `AGENCY_SEO_GOOGLE_CLIENT_ID`,
`AGENCY_SEO_GOOGLE_CLIENT_SECRET` and `AGENCY_SEO_GOOGLE_REDIRECT`: the redirect must be
`https://<app domain>/agency/seo/google/callback` as registered in Google Cloud, with the Analytics Data,
Analytics Admin and Search Console APIs enabled and the consent screen approved for those scopes.

**7. With the other modules** (only after their pull requests are merged): `AI_WORKSPACE_ENABLED`,
`BUSINESS_INSIGHTS_ENABLED`, `OWNER_APP_ENABLED` are theirs. For Grove to answer setup questions and list setup
recommendations: `GROVE_API_ENABLED=true` and `onboarding` enabled as a Grove module (rollout screen, or
`GROVE_ENABLED_MODULES=onboarding`).

**8. Check** with `php artisan guided-setup:ready`, then on a test account: open `/setup`, read a website, upload a photo of a price list, build.

To turn it off again, set `GUIDED_SETUP_ENABLED=false`. Records already built in the account stay.

## File limits

| Input | Limit |
|---|---|
| Upload | 4 MB; txt, md, csv, docx, pdf, images |
| Client list | 50 rows, 30 columns |
| Excel | first sheet only, streamed: 200 zip entries, 8 MB unpacked, 4 MB per part, 1000 rows, 30 columns, 20,000 shared strings |
| Word | main part capped when unpacked |
| Scanned PDF | 5 pages, 45 s per program run, 120 s per file |
| Logo | 9 megapixels |

Anything over a limit, malformed, or unreadable is refused with a message.

## Agencies

After a client is linked and their account is active, the agency can apply the draft itself ("Set up their
account"), one or several at a time. It runs inside the audited View As session, fills only what the client does
not have, and can be retried. Activating the account, payment and cancellation terms, provider sign-ins,
switching anything on, publishing and plans stay with the client, and each row lists what is still waiting on them.
Once the client works on the setup themselves, the agency can no longer apply it, and while viewing the client's
account it can read the setup but change nothing in it.

## The client's own changes

Setup records what it wrote and every change made anywhere else (`guided_setup_field_states`), for business
details, the primary location and website branding.

| Field | A retry |
|---|---|
| Never filled | fills it |
| Filled by setup, untouched | leaves it |
| Edited or cleared on any screen | leaves it |
| Changed after the agency opened its page | leaves it (signed preview sent with every apply) |

Only the client's own later decision on that item in setup can change it again. Services, packages, tags, fields,
forms, pipeline and website draft that were created or found once are not recreated after removal.

Limits: history starts when the migration runs, so a field cleared before then looks never filled; a record removed
before setup ever saw it can be created; a change made with a direct database query is caught only by the preview
or by setup having written the field itself.

## What a new account gets

"Automatic" means prepared with no typing when the information is on the website or in a shared file.

| Area | State | What is left for a person |
|---|---|---|
| Business profile, contact details, service areas, hours | Automatic from what is read | Confirm the cards |
| Country, timezone, currency, business type | Type from signup or the website when clear; location asked once, pre-filled | Confirm |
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
  merging it with #888, #890, #891, #893, #895 and #896 on 2026-12-25; `GuidedSetupAssistantContractTest` is skipped without it.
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
- A client must be linked, and their account active, before an agency can apply a draft.
- Search phrases are not added by an agency apply; the client's team adds them with one press.
- A percentage deposit is worked out when the terms are applied; apply again after changing the lines.
- Live Google, Stripe, email, phone and AI providers have not been exercised; tests use fakes.
