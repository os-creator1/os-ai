# Deploying the integrated release to getmotiongrove.com

Covers the release in PR #897 (SEO activation, Grove AI, AI Workspace, GBP Autopilot, Business Intelligence,
guided onboarding, Owner app, account deletion fixes).

The server basics are in [`../product/FORGE-PRODUCTION.md`](../product/FORGE-PRODUCTION.md): site, database, scheduler,
queue worker, Nginx, SSL and the deploy script. This page adds only what this release needs.

**Nothing here has been run against the server.** No Google, DataForSEO or live AI call was made while building it.

All server commands run as `forge`. Each block starts with its own `cd`.

## 1. Before the deploy

1. **Back up the database** (Forge -> server -> Database -> Backups -> run now) and note the live commit SHA.
2. **Server packages** (guided onboarding reads photos and scanned PDFs with them):

```bash
cd /home/forge && sudo apt-get update && sudo apt-get install -y php8.3-bcmath tesseract-ocr tesseract-ocr-eng poppler-utils
```

`bcmath` is required by the application and is **not** listed in `composer.json`, so Composer will not warn you.

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 -m | grep -E 'bcmath|gd|intl|pcntl|pdo_mysql|xmlreader|zip'
```

All seven names must print.

3. **Upload size:** Forge -> server -> PHP: max upload size at least 8 MB (the existing Nginx `client_max_body_size 10m` stays).
4. **AI models.** `gpt-4o` and `gpt-4o-mini`, this app's defaults, **shut down on 2027-01-14**. Every AI feature stops
   on that date unless each route is moved. See section 8 before switching AI on.

## 2. Deploy (stage 1: everything new switched off)

Do not add any of the new variables yet. Every new switch defaults to off.

1. Merge #897 into `main` only when you decide to. Nothing deploys by itself.
2. Forge -> site `getmotiongrove.com` -> **Deploy Now**. The deployment script is unchanged
   (`deploy/forge/production/deploy.sh`). It installs Composer packages, rebuilds the config, route, view and event
   caches, and runs `migrate --force` **itself**: do not run migrations by hand.
3. Run the readiness check with `open`, because registration is open on production:

```bash
cd /home/forge/getmotiongrove.com/current && bash deploy/forge/production/post-deploy-check.sh https://getmotiongrove.com open
```

4. Run the doctor:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan motiongrove:doctor --problems
```

`FAIL` needs fixing now. `WARNING` needs a look. `DISABLED` is expected for everything you have not switched on.
`UNKNOWN` means it could not be checked (for example, a schedule that has not run yet: wait two minutes and repeat).
It is read-only, calls no provider and prints no secrets. `--json` gives the same report for a script.

**What changes at this stage even with every switch off:** the new database tables; the free daily Agency SEO audits for
eligible agencies (they already run on `main`; this release does not buy anything); and one new Owner app sweep in the
schedule. To stop the audits: Client SEO -> Automation -> **Pause everything**.

### Scheduler and queue

No new Forge entry is needed. Confirm the two from the production runbook exist:

* Scheduler, every minute: `php8.3 /home/forge/getmotiongrove.com/current/artisan schedule:run`
* Queue worker: `database`, queues `automation,default,batch`, tries `1`, timeout `900`, directory `current`.

`retry_after` is 9000 on the database connection, above the longest job timeout: change nothing. `QUEUE_CONNECTION`
must stay `database` (the deploy guard refuses anything else). `CACHE_DRIVER=file` is enough on one server.

### After any environment change

Saving the environment in Forge does not rebuild the cached configuration:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan config:cache && php8.3 artisan queue:restart
```

## 3. Environment variables

Add each block only at its stage. Never paste a secret into a ticket or chat.

| Stage | Variables | Initial safe value |
|---|---|---|
| 1 | (none) | every switch below is off by default |
| 2 | `AI_WORKSPACE_ENABLED`, `GROVE_API_ENABLED`, `BUSINESS_INSIGHTS_ENABLED`, `OPPORTUNITY_ENGINE_ENABLED` | `true` |
| 2 | `GROVE_KILL_SWITCH`, `GROVE_OWNER_ACTIONS_ENABLED`, `GROVE_BUSINESS_MONTHLY_CAP_MICROUSD` | `false`, `false`, `0` |
| 2 | `OPENAI_ACTIVE`, `OPENAI_API_KEY`, `AI_PLATFORM_MONTHLY_CAP_MICROUSD` | `true`, a production-only key, `20000000` ($20) |
| 3 | `OWNER_APP_ENABLED` | `true` |
| 3, optional | `OWNER_APP_AI_ENABLED`, `OWNER_APP_PUSH_ENABLED`, `OWNER_APP_SSL_PROBE_ENABLED`, `OWNER_APP_UPTIME_PROBE_ENABLED` | `false` |
| 4 | `GUIDED_SETUP_ENABLED`, `GUIDED_SETUP_AUTO_FOR_NEW`, `GUIDED_SETUP_AI_EXTRACTION_ENABLED` | `true`, `false`, `false` |
| 5-6 | see section 6 | |

## 4. Staged release

Every stage is reversed by its own switch; no stage needs a code rollback.

| Stage | Do | Check | Pause / reverse |
|---|---|---|---|
| 1 | Deploy, everything off | post-deploy check `open`; doctor has no FAIL; sign in, send nothing, open Classic screens | Forge rollback (section 7) |
| 2 | AI, AI Workspace, BI for your own accounts | section 4.1 | section 7 |
| 3 | Owner app for you | section 5 | `OWNER_APP_ENABLED=false` |
| 4 | Guided onboarding for chosen businesses | `php8.3 artisan guided-setup:ready`; send them `/setup` | `GUIDED_SETUP_ENABLED=false` |
| 5 | Agency SEO, one authorized client | section 6 | Pause the client |
| 6 | Verify Google and DataForSEO | section 6 | switches in section 6 |
| 7 | More clients and accounts, a few at a time | doctor and provider dashboards weekly | as above |

### 4.1 Grove AI, AI Workspace and Business Intelligence

Set the stage 2 variables, then:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan config:cache && php8.3 artisan queue:restart
```

Enable Grove's tools for **your** account only (`<uid>` is in your workspace's address bar; repeat per account):

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan grove:rollout enable all --workspace=<uid>
```

Know what is and is not limited to your accounts:

* Grove **modules** are per account (the command above).
* `AI_WORKSPACE_ENABLED` is server-wide: everyone sees the Classic/AI switch. Classic stays the default until a person
  chooses AI.
* `BUSINESS_INSIGHTS_ENABLED` is server-wide for accounts whose plan includes the advisor. It sends nothing.
* `GROVE_API_ENABLED` is server-wide; without a module rollout an account keeps only the earlier assistant tools.

If other people must not see the switch yet, leave stage 2 off.

## 5. Private Android Owner app

Full steps with the Windows commands: [`../owner-app/README.md`](../owner-app/README.md). Summary:

1. Set `OWNER_APP_ENABLED=true`, rebuild the cache, and grant yourself (you must already be an administrator):

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan owner-app:access grant you@your-domain
```

2. Once, on your computer, create the signing key with `keytool` and add the repository secrets
   `OWNER_APK_KEYSTORE_B64`, `OWNER_APK_KEYSTORE_PASSWORD`, `OWNER_APK_KEY_ALIAS`. Back up the keystore.
3. GitHub -> Actions -> **MotionGrove Owner APK** -> Run workflow on `main`. Download the artifact and install it.
   It uses GitHub Actions minutes, not EAS credits.
4. Register the phone with a single-use code (10 minutes):

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan owner-app:access code you@your-domain
```

Lost phone:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan owner-app:access revoke you@your-domain
```

Temporary access ends only while the scheduler runs.

## 6. Agency Auto SEO: one activation checklist

Run `motiongrove:doctor` for the server, then this for each client's missing facts:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan agency-seo:doctor
```

### A. Once, for the server

- [ ] Scheduler and queue worker running (doctor: Scheduler and queue = PASS).
- [ ] **DataForSEO**: create an account, add credit, note the API login and password.
- [ ] **Google Cloud** (the project already approved for Business Profile): enable My Business Account Management,
      Business Information, Verifications, Google My Business API, Search Console, Analytics Data and Analytics Admin
      (Performance and Place Actions are optional).
- [ ] **OAuth** web client: redirect URIs `https://getmotiongrove.com/gbp/oauth/callback` and
      `https://getmotiongrove.com/agency/seo/google/callback`; scopes `business.manage`, `webmasters.readonly`,
      `analytics.readonly`; consent screen published.
- [ ] Add to the environment, then rebuild the cache:

```
GOOGLE_BUSINESS_PROFILE_CLIENT_ID=
GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET=
GOOGLE_BUSINESS_PROFILE_REDIRECT=https://getmotiongrove.com/gbp/oauth/callback
AGENCY_SEO_GOOGLE_REDIRECT=https://getmotiongrove.com/agency/seo/google/callback
DATAFORSEO_LOGIN=
DATAFORSEO_PASSWORD=
SEO_RANK_TRACKING_ENABLED=true
AGENCY_SEO_RESEARCH_ENABLED=true
AGENCY_SEO_GEO_GRID_ENABLED=true
AGENCY_SEO_REPORT_EMAIL_ENABLED=false
AGENCY_SEO_AI_CONTENT_ENABLED=false
GBP_PUBLISHING_ENABLED=false
AGENCY_SEO_GBP_WRITES_ENABLED=false
GBP_AUTOPILOT_ENABLED=false
GBP_CHANGE_NOTICES_ENABLED=false
GBP_AUTOPILOT_WORKSPACES=
```

- [ ] Load the search areas once (free call to DataForSEO):

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan seo:rank-sync-locations
```

- [ ] Set spending maximums. Defaults: $25 a month per agency, $10 a day and $150 a month for the whole platform. Only
      `SEO_RANK_APPROVED_WORKSPACE_MONTHLY_CAP_MICROS`, `SEO_RANK_APPROVED_GLOBAL_DAILY_CAP_MICROS` and
      `SEO_RANK_APPROVED_GLOBAL_MONTHLY_CAP_MICROS` raise them (150000000 = $150).

### B. For each existing client (start with one)

- [ ] Linked to your agency; the client account has a **paid, not trial** plan that includes rank tracking. On Core only
      5 searches are tracked.
- [ ] Services, city, **map position** for the main location, phone, website; an email if reports will be sent.
- [ ] Client -> Connections & spending: connect Business Profile (the client signs in), Search Console, Analytics. The
      location must show as verified.
- [ ] Choose the search area on the Keywords page if the city matches more than one.
- [ ] Client's written agreement naming what may be posted, uploaded or replied to.

### C. Switch it on

- [ ] Client SEO -> Presets: select the client, choose Standard, **Preview cost**, activate (agency owner only). Audits
      start within an hour; **Run audit** starts one at once.
- [ ] After a day: research, ranks and the map grid have results; anything that could not start is listed beside the
      client. Compare the DataForSEO charge with the estimate.
- [ ] Then the remaining clients: Presets -> select -> preview -> activate. It is processed in one web request, so do
      batches of about 20. It is safe to repeat.
- [ ] New clients: save the preset for new clients with a per-client and a total maximum, and leave **Onboard new
      clients automatically** on. Only clients linked afterwards are enrolled.

### D. Google writes (only after the reads look right)

- [ ] `GBP_CHANGE_NOTICES_ENABLED=true`, `GBP_PUBLISHING_ENABLED=true`, `AGENCY_SEO_GBP_WRITES_ENABLED=true`; stay in
      Assisted. Approve one post; check it on Google and that the notice email arrived; then one small profile edit.
- [ ] Autopilot, last: your own agency's workspace uid in `GBP_AUTOPILOT_WORKSPACES`, `GBP_AUTOPILOT_ENABLED=true`,
      authorize one operation for one client, watch a week.
- [ ] Backups: keep Google-derived tables out of backups older than 30 days
      ([`../seo/GBP-AUTOPILOT.md`](../seo/GBP-AUTOPILOT.md) section 1c).

### Activation matrix

| Capability | State after deploy |
|---|---|
| Client discovery, eligibility, onboarding checklist | Works immediately |
| Website and technical audits, recommendations, health score | Works immediately (free) |
| Service and location drafts, internal links, 30-day calendar (templates) | Works immediately; publishing needs approval |
| Approval queue, bulk approve, pause, emergency stop, monthly PDF report | Works immediately |
| Publishing to MotionGrove builder sites and the four hosted client sites | Works with approval |
| Presets, spending limits, new-client enrolment | Works immediately; spend needs the items below |
| Keyword research, rank tracking, map grid, competitor monitoring | Needs environment variables and paid DataForSEO credit |
| AI drafting | Needs AI switched on; paid; templates otherwise |
| Report email | Needs `AGENCY_SEO_REPORT_EMAIL_ENABLED` and working mail |
| Search Console and Analytics | Needs environment variables and each client's Google sign-in |
| Business Profile audit, monitoring, reviews | Needs environment variables and each client's Google sign-in |
| Posts, photos, replies, profile edits after approval | Needs the client's sign-in and agreement and the write switches |
| Autopilot (scheduled posts, photo rotation, positive-review replies) | Your own agency only, after written authorization |
| Autopilot for other agencies or independent businesses | Awaiting Google policy clarification; keep off |
| Monthly totals and Google figures on public report links | Awaiting Google policy clarification; keep off |
| Publishing to `djkue`, `weddingsbydaniel`, `luminaauraevents` | Incomplete: those domains are not served by this app (audit and patch only) |
| AI review replies, backlink/authority comparison, category advice outside photo booths | Not built |
| Primary category, name, address, service areas, special hours on Google | Manual, by design |

## 7. Emergency shutdown and rollback

Fastest first. On screen: **Pause** a client or the whole agency; **Stop this** on an Autopilot authorization.

Stop every assistant action:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan grove:rollout kill
```

Stop all Google writes and paid SEO: in the environment set `GBP_AUTOPILOT_ENABLED`, `GBP_PUBLISHING_ENABLED`,
`AGENCY_SEO_GBP_WRITES_ENABLED`, `SEO_RANK_TRACKING_ENABLED`, `AGENCY_SEO_RESEARCH_ENABLED`,
`AGENCY_SEO_GEO_GRID_ENABLED`, `AGENCY_SEO_AI_CONTENT_ENABLED` to `false` (and `OPENAI_ACTIVE=false` for all AI), then:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan config:cache && php8.3 artisan queue:restart
```

A request already being sent at that moment may still land: check the profile.

**Code rollback:** Forge -> Deployments -> Rollback. The migrations only add tables and columns, so the previous release
runs against them; do not reverse them. First end active temporary grants and service switches in the Owner app, and
do not delete accounts while rolled back (the old code does not know the new tables). Restore the backup only if data
is damaged, and then run `php8.3 artisan agency-seo:run purge` before opening the site.

## 8. AI model retirement (before 2027-01-14)

The doctor lists each AI route still on a retiring model. The replacement recorded in this repository is `gpt-6-luna`
($0.10 input, $0.01 cached, $0.50 output per million tokens, read 2026-12-24). **The app has never called it**: check
OpenAI's current page, then for each route the doctor names:

```
AI_ROUTE_<ROUTE>_MODEL=gpt-6-luna
AI_ROUTE_<ROUTE>_INPUT_PRICE_MICROUSD_PER_MTOK=100000
AI_ROUTE_<ROUTE>_CACHED_INPUT_PRICE_MICROUSD_PER_MTOK=10000
AI_ROUTE_<ROUTE>_OUTPUT_PRICE_MICROUSD_PER_MTOK=500000
AI_ROUTE_<ROUTE>_PRICE_VERSION=2
```

Change `OPENAI_MODEL` too. Try one question and one draft, then read Platform Owner -> AI usage.

## 9. Recurring costs

Estimates from list prices and this app's own caps, not quotes. Server, mail, Stripe fees and domains are unchanged.

| Item | Per month |
|---|---|
| DataForSEO, per client: Standard / Growth / Intensive | $0.41 / $1.00 / $2.98 |
| DataForSEO, 25 clients: Standard / Growth / Intensive | $10.18 / $24.93 / $74.51 |
| AI drafting, per client | at most $0.18 |
| All AI on the platform | capped at $20 by default (`AI_PLATFORM_MONTHLY_CAP_MICROUSD`) |
| Google Business Profile, Search Console, Analytics APIs | no charge |
| Owner APK builds | 20-40 GitHub Actions minutes each |
| Firebase and Expo for Owner push (optional) | free tier |
