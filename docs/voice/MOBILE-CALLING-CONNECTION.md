# Mobile calling: "Calling is not connected yet"

The phone must sign in to calling before it can place or answer a call: `POST calls/session` (server mints a short-lived Telnyx login token)
-> the Telnyx WebRTC SDK logs in -> `POST calls/presence` every 30 s. The same `CallManager` runs on Android and iOS, so a failure at the
**server** or **Telnyx** end shows identically on both.

## What the server needs (all must be true, otherwise `calls/session` answers 503)

| Check | Setting |
| --- | --- |
| Customer calls on | `VOICE_CUSTOMER_CALLS_ENABLED=true` |
| Browser (WebRTC) calls on | `VOICE_BROWSER_CALLS_ENABLED=true` |
| Credential connection | `TELNYX_WEBRTC_CONNECTION_ID` (a Telnyx Credential Connection with WebRTC on and **no** outbound voice profile) |
| Telnyx account | `TELNYX_API_KEY` set and `TELNYX_MODE=live` |
| The person may call | owner of an active workspace, or the `place_voice_calls` permission (otherwise the session is a 404) |

All of the first four default to off/empty. After editing `.env` on Forge run `php artisan config:clear` (or redeploy) so the change is read.

## Read-only checks to run on Forge (no secrets are printed)

From the site directory (Forge: Site -> SSH, `cd` to the release/current directory):

```bash
php artisan tinker --execute='echo "customer_calls.enabled=".var_export(config("messaging.voice.customer_calls.enabled"),true).PHP_EOL."browser.enabled=".var_export(config("messaging.voice.browser.enabled"),true).PHP_EOL."webrtc_connection_set=".var_export(trim((string)config("messaging.voice.browser.credential_connection_id"))!=="",true).PHP_EOL."telnyx_key_set=".var_export(trim((string)config("services.telnyx.api_key"))!=="",true).PHP_EOL."telnyx_mode=".config("services.telnyx.mode").PHP_EOL;'
```

Expected: `true`, `true`, `true`, `true`, `live`. Anything else is the cause.

```bash
grep -h "Mobile calling session\|telephony credential" storage/logs/laravel-*.log | tail -20
```

Shows the reason (`browser_calling_unavailable`, `credential_unavailable`, `token_unavailable`) and Telnyx's HTTP status. Lines starting
"Mobile calling session ..." exist only after this change is deployed; "Telnyx telephony credential creation rejected" exists already
(`http_status` 401/403 = bad API key or connection id). Log lines hold a Business id and a reason code only.

```bash
php artisan tinker --execute='echo App\Models\BusinessVoiceBrowserCredential::count().PHP_EOL;'
```

0 rows after a phone tried to connect means the server never got as far as creating a Telnyx credential.

## On the phone (test builds)

Settings -> Incoming calls -> "Call diagnostics (test build)" shows the actual line state: voice-session request (HTTP status and the server's
reason code), provider connection state and sanitized error, last heartbeat, reconnect attempts, and native push registration. It shows no tokens,
session ids, phone numbers or customer data. "Calling connection" in the same section is separate from the permission status above it.

## Behaviour

- Tapping Call while not connected shows "Connecting..." and connects right then; the call is placed once if the line comes up within 15 s,
  never after Cancel, sign-out or a Business switch.
- The line reconnects by itself with bounded exponential backoff (1, 2, 4, 8, 15, 30 s, +-20%) after failures, a dropped provider socket, an
  expired session (heartbeat 409), app resume and network return. Retries pause while the app is in the background.
- Two phones of one person share one Telnyx credential (the session id is per credential). If Telnyx displaces one when the other signs in,
  a drop shortly after connecting keeps growing the backoff so the phones cannot ping-pong.
- iOS TestFlight build 2 predates this fix (it still has the old "never reconnects" line code); an iOS build is needed to ship it.
