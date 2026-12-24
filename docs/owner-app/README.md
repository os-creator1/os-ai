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
| Step-up | Sensitive actions need the password again (valid 5 minutes). |
| Changes | Server-built preview, fingerprint (stale previews are refused), idempotency key, audit row with before/after. |
| On the phone | Refresh token only, in Android Keystore storage. Biometric or screen-lock gate on open and after 30 s away. No backup, no cleartext traffic, no secrets in the APK. |

There is no database or shell access, and no generic "run" endpoint: only the actions listed below exist.

## Turning it on (after merge and a Forge deploy that you run)

1. Run `php artisan migrate` (adds `owner_*` tables only).
2. Set `OWNER_APP_ENABLED=true` in the server environment and rebuild the config cache.
3. Confirm the Laravel scheduler is running in Forge. It ends temporary access on time.
4. `php artisan owner-app:access grant you@your-domain` (the account must already be an administrator).
5. On the phone's sign-in screen, first run `php artisan owner-app:access code you@your-domain` and type the code.

Console: `owner-app:access revoke|devices|revoke-device {email} [--device=UID]`.

| Variable | Default | Purpose |
|---|---|---|
| `OWNER_APP_ENABLED` | `false` | Master switch |
| `OWNER_APP_ACCESS_MINUTES` | `15` | Access token life |
| `OWNER_APP_IDLE_DAYS` | `14` | Idle limit |
| `OWNER_APP_DEVICE_MAX_DAYS` | `90` | Re-registration interval |
| `OWNER_APP_STEP_UP_MINUTES` | `5` | Password confirmation window |
| `OWNER_APP_SSL_PROBE_ENABLED` | `false` | Daily TLS certificate read of active customer domains (outbound connections) |
| `OWNER_APP_AI_ENABLED` | `false` | Assistant screen; needs an interpreter (see below) |

Scheduled: `owner-app:sweep` (every minute), `owner-app:ingest-revenue` (every 10 minutes),
`owner-app:probe-certificates` (daily, does nothing unless enabled).

Rollback: set `OWNER_APP_ENABLED=false`. Do this only after ending or accepting any active temporary grants, and keep
the scheduler running so they still expire.

## Signing (one time)

On your own computer (keep the file and passwords somewhere safe; losing them means reinstalling the app):

```sh
keytool -genkeypair -v -keystore motiongrove-owner.keystore -alias owner -keyalg RSA -keysize 4096 -validity 10000
base64 -w0 motiongrove-owner.keystore   # macOS: base64 -i motiongrove-owner.keystore
```

In GitHub: Settings → Secrets and variables → Actions → add `OWNER_APK_KEYSTORE_B64`,
`OWNER_APK_KEYSTORE_PASSWORD`, `OWNER_APK_KEY_ALIAS` (`owner`) and `OWNER_APK_KEY_PASSWORD`.
This key is separate from any Play or customer-app key.

## Build, install, update

* Build: Actions → **MotionGrove Owner APK** → Run workflow (available once the workflow is on `main`). Download the
  `motiongrove-owner-apk` artifact. No EAS, no Play, no EAS credits.
* Pull requests produce `UNSIGNED-TEST-…` (debug-signed) only to prove the app compiles. Do not use it day to day:
  the debug key is public.
* Install: unzip, check `SHA256SUMS.txt`, open the APK on the phone and allow installs from that source once
  (or `adb install -r`).
* Update: run the workflow again and install over the top. The same key and a higher version code keep the app's data.
  After a server-side device expiry or revocation, register again with a new code.

## What the app does

Actions (each previewed, confirmed and audited): trial grant/extend/shorten/date, complimentary access (optionally
temporary), temporary plan access, module and feature overrides (optionally temporary), plan change, account
suspend/restore/unlock, business activate/deactivate, user suspend/reactivate/password reset/verification/sign-out,
agency assign/remove, end temporary access, announcement publish/schedule/cancel, and retry of a failed platform
billing event or website domain check.

Billing safety: none of these create, change or cancel a Stripe object. Trial, plan and complimentary changes are
refused while Stripe is billing the account; temporary plan access adds feature overrides only.

### Figure definitions

* **MRR**: active and past-due, non-complimentary subscriptions at the agreed price, converted to one month
  (28-day price × 365.25/28 ÷ 12). ARR = MRR × 12. Currencies are never combined.
* **Revenue**: subscription invoices paid, gross (before refunds and fees), read from stored Stripe webhooks. History
  starts at the first webhook whose payload had not yet been purged.
* **Margin**: partial: USD revenue minus recorded AI and messaging provider cost.
* A figure that cannot be computed reads "Not available", never zero.

## Limitations

* **Assistant**: not operational. The Grove AI engine does not interpret owner requests yet.
* **Push** notifications for announcements are not supported by the platform; banner, in-app notification and email are.
* **Calling and Email** have no module of their own on the platform, so there is no separate switch for them.
* **Call cost** is not recorded by the platform and shows as not available.
* **Provider problems** are configuration gaps and recorded failures; no provider status page is queried.
* **View As** opens the web admin account page. It needs the normal web sign-in; the app transfers no session.
* **Flaky networks**: if a token refresh response is lost, the next refresh looks like reuse and revokes the device.
  Register again. This is the price of reuse detection.

## Running cost

No new paid service and no AI or provider calls. Server load is small. GitHub Actions minutes are used per APK build
(roughly 20–40 minutes; counted against your plan's included minutes for a private repository).

## Integration and merge order

* **Grove AI (PR #890, Session 1)** owns the action registry and confirmation system. This app's assistant seam is
  `App\Library\OwnerApp\Ai\OwnerIntentInterpreter`, which only proposes an action name and arguments. When Session 1
  ships owner interpretation and its `OwnerActionRegistry`, bind an interpreter and register these actions there, then
  test against the real contract. The two can merge in either order; the assistant stays off until that work.
* **Shared files touched**: `app/Providers/RouteServiceProvider.php` (route group and rate limiters),
  `app/Console/Kernel.php` (three schedules), `app/Exceptions/Handler.php` (owner error envelope),
  `app/Library/PlatformOwner/AccountDeletion/ProtectedAccountRecords.php` (two new tables).
* **Migration**: `2027_04_02_120000_create_owner_app_tables.php`, additive.

## Development

```sh
php artisan test tests/Feature/OwnerApp          # disposable MySQL only
cd owner-app && npm ci && npx tsc --noEmit && npx jest
EXPO_PUBLIC_OWNER_API_URL=http://localhost:8000 npx expo start --web   # screen preview; nothing is stored on web
```
