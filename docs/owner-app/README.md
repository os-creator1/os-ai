# MotionGrove Owner (private platform-owner app)

A separate Android app (`owner-app/`, package `com.motiongrove.owner`) and a separate API (`/api/owner/v1`) for the
platform owner. It is side-loaded, never published. The customer app in `mobile/` is unchanged.

## Security model

| Control | How |
|---|---|
| Off by default | `OWNER_APP_ENABLED=false` answers 404 on every route. |
| Who may use it | `users.is_admin` **and** an active grant created from the server console. Checked on every request. |
| Tokens | Own opaque tokens (`mgoa_`, `mgor_`), hashed at rest. Sanctum tokens and web sessions are refused; owner tokens are useless elsewhere. |
| Device registration | Email + password + a single-use console code (10 minutes). |
| Session | Access token 15 min. Refresh token rotates; reuse of an old one revokes the device. Idle limit 14 days, hard limit 90 days. |
| Revocation | From the app, from the console, or automatically on password change, admin removal or account disable. |
| Step-up | Sensitive actions need the password again (valid 5 minutes). Five wrong passwords revoke the device. |
| Changes | Server-built preview, fingerprint (stale previews are refused), idempotency key, audit row with before/after. |
| On the phone | Refresh token only, in Android Keystore storage. Biometric or screen-lock gate on open and after 30 s away. No backup, no cleartext traffic, no secrets in the APK. |

There is no database or shell access, and no generic "run" endpoint: only the actions listed below exist.

## Install it: the whole path, once

Do these in order. Steps 1 and 2 are on the server, 3 on your Windows computer, 4 and 5 on GitHub and the phone.

### 1. Deploy (after you approve the merge)

In Forge, deploy `main`, then:

```sh
php artisan migrate --force
```

Migrations are additive: `2027_04_02_120000_create_owner_app_tables`, `2027_04_03_100000_create_owner_notification_tables`,
`2027_04_06_130000_create_workspace_service_blocks_table`, `2027_04_06_140000_create_voice_call_costs_table`. Confirm the Laravel **scheduler** and a **queue worker** are running
(the scheduler ends temporary access; the queue sends announcements).

### 2. Turn it on

Add to the server environment, then `php artisan config:cache`:

```
OWNER_APP_ENABLED=true
```

Then grant yourself access (your account must already be an administrator):

```sh
php artisan owner-app:access grant you@your-domain
```

### 3. Create the signing key (Windows PowerShell, one time)

```powershell
winget install --id EclipseAdoptium.Temurin.17.JDK    # skip if Java is installed; then open a new PowerShell
mkdir $HOME\motiongrove-signing; cd $HOME\motiongrove-signing
& "$((Get-Command keytool).Source)" -genkeypair -keystore motiongrove-owner.keystore -storetype PKCS12 `
  -alias owner -keyalg RSA -keysize 4096 -validity 10000 -dname "CN=MotionGrove Owner"
```

`keytool` asks for a password twice. Use a long one from your password manager. It is never written on the command line.

Put the file on your clipboard as text:

```powershell
[Convert]::ToBase64String([IO.File]::ReadAllBytes("$PWD\motiongrove-owner.keystore")) | Set-Clipboard
```

In GitHub: **os-ai → Settings → Secrets and variables → Actions → New repository secret**, three times:

| Name | Value |
|---|---|
| `OWNER_APK_KEYSTORE_B64` | paste from the clipboard |
| `OWNER_APK_KEYSTORE_PASSWORD` | the password you chose |
| `OWNER_APK_KEY_ALIAS` | `owner` |

`OWNER_APK_KEY_PASSWORD` is not needed: a PKCS12 key uses the store password. Then clear the clipboard
(`Set-Clipboard " "`). **Back up `motiongrove-owner.keystore` and its password** (password manager or an encrypted
drive). Without them, a future update cannot install over the old app. Never commit the file or send it to anyone.

### 4. Build and install

1. GitHub → **Actions → MotionGrove Owner APK → Run workflow** (branch `main`). It takes roughly 20–40 minutes.
2. Open the finished run and download the `motiongrove-owner-apk` artifact (a zip with the APK and `SHA256SUMS.txt`).
   You can do this in the phone's browser while signed in to GitHub.
3. Optional check on Windows: `Get-FileHash .\motiongrove-owner-*.apk -Algorithm SHA256` matches `SHA256SUMS.txt`.
4. On the phone, unzip, open the APK and allow installs from that app once. (Or with a USB cable and USB debugging:
   `adb install -r .\motiongrove-owner-<n>.apk`.)

### 5. Register the phone

1. Set a screen lock or fingerprint on the phone if it has none. The app will not open without one.
2. On the server: `php artisan owner-app:access code you@your-domain` (single use, 10 minutes).
3. In the app: your email, your password and that code.

### Updating

Run the workflow again and install the new APK over the old one. Same key and a higher version number, so the app and
its registration stay. You will be asked to register again only after a revocation, 14 idle days, 90 days, or a
password change.

Pull requests also produce an `UNSIGNED-TEST-…` APK. It is debug-signed and only proves the app compiles. Do not use it.

### Losing the phone

`php artisan owner-app:access devices you@your-domain`, then `owner-app:access revoke-device you@your-domain --device=UID`,
or `revoke` to withdraw access entirely. Changing your password also signs every owner device out.

## Server settings

| Variable | Default | Purpose |
|---|---|---|
| `OWNER_APP_ENABLED` | `false` | Master switch |
| `OWNER_APP_ACCESS_MINUTES` | `15` | Access token life |
| `OWNER_APP_IDLE_DAYS` | `14` | Idle limit |
| `OWNER_APP_DEVICE_MAX_DAYS` | `90` | Re-registration interval |
| `OWNER_APP_STEP_UP_MINUTES` | `5` | Password confirmation window |
| `OWNER_APP_SSL_PROBE_ENABLED` | `false` | Daily TLS certificate read of active customer domains (outbound connections) |
| `OWNER_APP_AI_ENABLED` | `false` | Lets an AI model read wording the assistant does not know (small metered cost) |
| `AI_PLATFORM_MONTHLY_CAP_MICROUSD` | `20000000` | Cap on that platform AI spend |
| `GROVE_OWNER_ACTIONS_ENABLED` | `false` | With PR #890: assistant proposals use Grove's confirmation service |
| `MOBILE_PUSH_ENABLED` | `false` | Needed for push announcements to customers |

**Voice costs**: in the Telnyx portal, enable call cost webhooks on each voice connection
(`call_cost_in_webhooks`; "Enable Call Cost" under the connection's webhook settings). Costs are recorded from then on;
earlier calls cannot be filled in.

Scheduled: `owner-app:sweep` (every minute), `owner-app:ingest-revenue` (every 10 minutes), `owner-app:notify` and
`owner-app:probe-uptime` (every 5 minutes), `owner-app:probe-certificates` (daily). The probes do nothing unless enabled.

Rollback: set `OWNER_APP_ENABLED=false`. Active temporary grants and service switches stay as they are, so end them
first or keep the scheduler running.

## What the app does

Actions (each previewed, confirmed and audited): trial grant/extend/shorten/date, complimentary access (optionally
temporary), temporary plan access, module and feature overrides (optionally temporary), calling/SMS/email/AI switches
(optionally temporary), plan change, account suspend/restore/unlock, business activate/deactivate, user
suspend/reactivate/password reset/verification/sign-out, agency assign/remove, end temporary access, announcement
test/publish/schedule/cancel, and retry of a failed platform billing event or website domain check.

Also: business insights (attention list, trials to follow up, broken integrations, inactivity, onboarding, adoption,
operational issues), a read-only Stripe plan change preview, and an assistant.

**Service switches** are operator controls, not plan features: on unless switched off, enforced in the calling, SMS,
email and AI execution services. A switched-off service refuses; nothing is queued for later. Email covers messages to
contacts, including appointment, document and agency report email; payment receipts, sign-in and billing email are not
affected.

**Assistant**: reads common requests itself (grant days, enable or disable a module or service, trials expiring,
inactive accounts, revenue, failed automations, draft an announcement). It answers from the platform's records and
otherwise only prepares a preview. It never picks between two matching accounts.

Billing safety: none of these create, change or cancel a Stripe object. Trial, plan and complimentary changes are
refused while Stripe is billing the account; temporary plan access adds feature overrides only.

### Figure definitions

* **MRR**: active and past-due, non-complimentary subscriptions at the agreed price, converted to one month
  (28-day price × 365.25/28 ÷ 12). ARR = MRR × 12. Currencies are never combined.
* **Revenue**: subscription invoices paid, gross (before refunds and fees), read from stored Stripe webhooks. History
  starts at the first webhook whose payload had not yet been purged.
* **Estimated gross contribution**: collected USD subscription revenue minus recorded AI, SMS, voice and SEO data
  cost. It excludes payment fees, number rental (shown separately) and hosting.
* A figure that cannot be computed reads "Not available", never zero.

## Limitations

* **Voice cost** exists only from the time Telnyx call cost webhooks are enabled. An agency's own Telnyx account is its
  own expense and is not counted.
* **Onboarding and platform problem sections** need PRs #894 and #893; until then they say they are not installed.
* **Push** reaches only people signed in to the customer phone app with notifications allowed. Tapping it opens the app.
* **Plan change preview** is read-only by design. The app cannot change a Stripe subscription.
* **Provider problems** are configuration gaps and recorded failures; no provider status page is queried.
* **View As** opens the web admin account page. It needs the normal web sign-in; the app transfers no session.
* **Flaky networks**: if a token refresh response is lost, the next refresh looks like reuse and revokes the device.
  Register again. This is the price of reuse detection.

## Running cost

No new paid service. AI is used only if `OWNER_APP_AI_ENABLED` is on, capped by the platform AI budget. Telnyx does not
charge for cost webhooks as far as its documentation says. Each APK build uses roughly 20–40 GitHub Actions minutes,
counted against your plan's included minutes for a private repository.

## Integration and merge order

1. **PR #896** (account deletion fix for eight SEO tables) first. This branch already contains it.
2. **This PR (#895)**, #890, #893 and #894 can merge in any order; each section or path switches on when its module is
   present. CI tests the owner app merged with the other three.
   **Account deletion:** #890 and #893 each add a table that the deletion guard tests must be told about. Whichever
   branch merges after #896 needs, in the same change: `'grove_rollouts' => ['workspace_id' => 'workspaces']` in
   `ProtectedAccountRecords::ownedByReference()` (#890), and `'business_insight_preferences.user_id'` in
   `AccountRecordGraph::USER_OWNED` (#893). Without them two tests in `PlatformAccountDeletionTest` fail.
3. Expected conflicts: the provider list in `config/app.php` (keep every line) between #893 and #894, and
   `ProtectedAccountRecords.php` / `AccountRecordGraph.php` with #894 (keep both sets of entries).

**Shared files touched**: `RouteServiceProvider`, `Console/Kernel`, `Exceptions/Handler`, `AppServiceProvider`,
account deletion records, the messaging dispatchers, calling authority and placers, `BusinessEmailSender`, `AiGateway`,
the voice webhooks, the platform Stripe gateway (one read-only method), platform announcements and `MobilePushSender`.

## Development

```sh
php artisan test tests/Feature/OwnerApp          # disposable MySQL only
cd owner-app && npm ci && npx tsc --noEmit && npx jest
EXPO_PUBLIC_OWNER_API_URL=http://localhost:8000 npx expo start --web   # screen preview; nothing is stored on web
```

## Access shortcuts

On an account, **Quick actions** offers trial lengths (`OWNER_APP_TRIAL_PRESETS`, default `7,14,28,30`), trial extension,
complimentary Growth or Agency, temporary SEO, enable all eligible modules and restore standard plan permissions. The
others are listed in `config/owner.php` (`presets`). Each opens the ordinary preview and confirmation; Stripe is never
written. "Restore standard plan permissions" removes every extra feature and block, including temporary access, and
leaves the service switches (calling, texting, email, AI) as they are.

## Owner notifications

`owner-app:notify` (every five minutes) records new sign-ups, first payments, trials ending, cancellations, failed
payments, critical platform checks, unusual AI spending, failed Google connections, website downtime and certificate
expiry, from the platform's own records, once each. They are listed under **More → Alerts**, where each kind, quiet
hours and limits are set. A stopped scheduler cannot report itself.

Optional server settings, all off by default:

| Setting | Effect |
|---|---|
| `OWNER_APP_UPTIME_PROBE_ENABLED=true` | Requests each active customer domain (public addresses only) to detect downtime |
| `OWNER_APP_SSL_PROBE_ENABLED=true` | Reads each domain's certificate expiry daily |
| `OWNER_APP_PUSH_ENABLED=true` and `MOBILE_PUSH_ENABLED=true` | Sends alerts to enrolled phones |

Phone alerts also need a build with Firebase and an Expo project (both free; no EAS build or credits):

1. In the Firebase console add an Android app `com.motiongrove.owner` and download `google-services.json`.
2. Create an Expo project (expo.dev) and note its project id. Under its Android credentials, upload the Firebase
   service account key for FCM V1.
3. In GitHub add the secret `OWNER_GOOGLE_SERVICES_JSON_B64` (base64 of the file) and the variable
   `OWNER_EXPO_PROJECT_ID`, then build the APK again.
4. In the app: More → Alerts → Alert settings → Turn on phone alerts.

A lock screen shows only a fixed phrase such as "A payment failed", never a name, amount or address.

## Phone checklist

Use a test account of your own for anything that changes an account.

1. The app opens only after your fingerprint or screen lock, and again after 30 seconds away.
2. A screenshot is refused, and the recent-apps view shows a blank card.
3. Overview, Accounts, Actions, Health and More open; Mocha is the default; Light and Dark switch.
4. Nothing is hidden behind the status bar, camera cut-out or navigation bar, and the keyboard covers no field.
5. A revenue row and a "Needs your attention" row open their records.
6. On your test account, **Grant 7-day trial** shows the new end date, access before and after, and billing effect.
   Confirm it: the password is asked, and Activity shows the change.
7. **Restore standard plan permissions** and **End temporary access** undo what you did.
8. Switch texting off for the test account, try to send from it, then switch it back on. Your own sign-in code still arrives.
9. Draft an announcement and use **test** to your own address only.
10. More → Registered devices → revoke this phone: the app returns to sign-in.
11. Turn on airplane mode: figures show an error, never zeros.
