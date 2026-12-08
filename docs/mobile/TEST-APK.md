# Test APK + disposable local backend (spare Android phone)

A **standalone, debug-signed** APK (the JavaScript is inside; no Metro). Debug-signed means its signature differs from the Play build:
it **cannot be installed over a production install** of `com.motiongrove.mobile`. Use a spare phone, or uninstall the store app first
(that signs you out and removes its local data). The Play package name and release signing are untouched.

Build: GitHub Actions workflow **MotionGrove Mobile test APK** → run → artifact `motiongrove-test-apk` (APK, `SHA256SUMS.txt`, `CONNECT.txt`).
The workflow **refuses to build** without a real backend URL, refuses production (`getmotiongrove.com`) and placeholders (`*.invalid`,
`example.*`, `*.test`, …), and then checks that the URL is really inside the built bundle.

## Which backend does the APK talk to?
Resolved at build time, first match wins: the manual run's `api_url` input → repository variable `MOBILE_DEBUG_API_URL`
(set this to an **authorized staging** origin if you have one) → `mobile/debug-backend-url.txt` (`http://localhost:8000`).

No authorized staging backend is recorded in this repository (`mobile/eas.json`'s staging URL is an `.invalid` placeholder), so the default
is the **phone's own loopback over USB**: `http://localhost:8000` + `adb reverse`. That one `http://` origin is accepted only because the build
was made with `EXPO_PUBLIC_ALLOW_LOCAL_HTTP=1` *and* the URL is exactly `localhost`/`127.0.0.1`.

## 1. Disposable backend on your computer (PHP 8.2+, MySQL 8.0)
```bash
# a throw-away database whose name TestDatabaseSafety accepts (it refuses anything production-looking):
mysql -uroot -e "CREATE DATABASE ultimatesms_testing_phone; CREATE USER 'phone_test'@'127.0.0.1' IDENTIFIED BY 'choose-a-local-password'; GRANT ALL ON ultimatesms_testing_phone.* TO 'phone_test'@'127.0.0.1';"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=ultimatesms_testing_phone DB_USERNAME=phone_test DB_PASSWORD=choose-a-local-password
export APP_ENV=testing APP_KEY=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
LOCAL_FIXTURE=1 LOCAL_FIXTURE_OUT=/tmp/fixture.json php artisan test tests/Local/SeedLocalCallFixtureTest.php --filter test_seed_local_call_fixture
```
This builds a fictional business ("Snap Booth Co"), a staff member who may place calls, one fictional voice number and a deployed lead
form; **all addresses/numbers are fictional**. It wipes that database first. `/tmp/fixture.json` holds the logins:
staff `…@example.test` / `Local-Fixture-Staff-1` (use this one on the phone), owner password `Local-Fixture-Owner-1` (web builder).

Serve it on port 8000 with `APP_ENV=local NOCAPTCHA_IN_LOGIN= QUEUE_CONNECTION=sync php artisan serve --port=8000`. Telnyx and the push service are real
integrations in the code: with no credentials configured nothing is sent. To exercise the flow without a provider, use a router that
fakes `Http` (the repository's tests do exactly this) — **no real call or message is made by the fixture**.

## 2. Install and connect (phone: USB debugging on)
```bash
adb install -r motiongrove-test-<sha>.apk
adb reverse tcp:8000 tcp:8000     # repeat whenever the cable is re-attached
```
Open MotionGrove → sign in with the staff login → pick *Snap Booth Co*.

## 3. Where the three credentials belong (never paste them in chat or commit them)
| Needed for | What | Where it goes |
|---|---|---|
| **Push token on the phone** | Firebase **Android client config** `google-services.json` (Firebase console → Project settings → your Android app `com.motiongrove.mobile`) | GitHub repository **secret** `GOOGLE_SERVICES_JSON_B64` (`base64 -w0 google-services.json`) for this workflow; for EAS builds the file-type variable `GOOGLE_SERVICES_JSON`. Gitignored; never committed. |
| **Server can wake a locked phone** | **FCM v1 service-account key** (Firebase → Project settings → Service accounts → Generate new private key) | Uploaded to **Expo**: expo.dev → project `@getmotiongrove/motiongrove-mobile` → Credentials → Android → *FCM V1 service account key*. Never to this repo or the app. On the server: `MOBILE_PUSH_ENABLED=true` (+ `EXPO_ACCESS_TOKEN` if Expo enhanced push security is on) and a queue worker. |
| **Real calls** | **Telnyx** Call Control **Voice Connection** id + Credential (WebRTC) Connection id + API key + webhook public key | Server `.env` only: `TELNYX_API_KEY`, `TELNYX_MODE=live`, `TELNYX_VOICE_CONNECTION_ID`, `TELNYX_WEBRTC_CONNECTION_ID`, `TELNYX_WEBHOOK_PUBLIC_KEY`, `VOICE_CUSTOMER_CALLS_ENABLED=true`, `VOICE_BROWSER_CALLS_ENABLED=true`, and a public **https** `TELNYX_VOICE_WEBHOOK_URL`. In Telnyx: the Voice Connection's webhook URL points at that route and the business number is assigned to the Voice Connection. |

## 4. Physical-phone checklist
1. Sign in; the app registers the phone (Settings shows calling ready).
2. Lock the screen → submit the fixture form → the phone rings (needs push, see §3) and shows the invite.
3. Tap **Answer & call {first name}** → hear ringback while the lead rings → lead answers → two-way audio.
4. Repeat: Decline; let it time out; hang up while the lead rings. The lead must not be called after any of these.
5. Voicemail: **not built** (see `DESIGN-BOARD-MAP.md`).

## Sign in with Google and Forgot password

- **Forgot password?** is always on the sign-in screen. It opens the website's reset page (`<backend>/password/reset`) in the phone's browser; nothing to configure.
- **Sign in with Google** only appears in a build that was given a Google OAuth client id. Provisioning (done by the owner, no secrets in chat):
  1. Google Cloud Console, an OAuth consent screen, then an **Android** OAuth client for package `com.motiongrove.mobile` and the SHA-1 of the key that signs the APK (the debug key for this test APK, the Play signing key for the store build). A **Web** client id is optional.
  2. Repository variables `GOOGLE_ANDROID_CLIENT_ID` (and optionally `GOOGLE_WEB_CLIENT_ID`), then re-run the "MotionGrove Mobile test APK" workflow.
  3. On the server, set `GOOGLE_MOBILE_CLIENT_IDS` (comma separated, the same ids). Until it is set, `POST /api/mobile/v1/auth/google` answers 404.
- The server verifies the ID token with Google, accepts only tokens issued to those client ids, and applies the web's account rules: an existing verified account (or one already linked to that Google identity) signs in, a new address never creates an account from the app, and a two-factor account still has to enter its code.
