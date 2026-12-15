# Native incoming calls (ringing with the app closed)

Status: **implemented and covered by automated tests; NOT yet proven on a physical phone.** Nothing here may be called "working" until the
acceptance checklist at the bottom passes on real iPhone and Android hardware. Mocked tests prove routing, authorization, ordering and
de-duplication. They do not prove that an OS wakes the app, that CallKit/Telecom rings, or that audio flows.

## What already existed (reused, unchanged)

| Piece | Where |
| --- | --- |
| Inbound routing, one-winner claim, decline, hang-up, missed-call outcome, billing/records | `InboundCallRouter`, `BusinessVoiceCall(+Leg)`, `VoiceCallStatusRecorder` |
| Per-(Business, user) Telnyx WebRTC credential, short-lived login token only on the phone | `BrowserCredentialProvisioner`, `POST …/calls/session` |
| In-app softphone (foreground) | `mobile/src/calling/CallManager.tsx`, `telnyxClient.ts` |
| Visible "Incoming call" Expo push (tap opens the app) | `SendMobileCallPush`, `MobilePushSender::sendIncomingCall` |
| Business/permission/number authorization | `CallingAuthority`, `BusinessRouteAccess`, `MobileBusinessAccess` |

**The gap:** the server only rang users with a fresh heartbeat from an open app (`presence_at` within 75 s). A closed app has no heartbeat, so
no leg was dialled and nothing could ring. The Expo push was a normal notification asking the person to open the app.

## What this adds

**Server**
- `PUT/DELETE /api/mobile/v1/devices/current/calls`: the phone registers its OS wake-up address (iOS PushKit VoIP token, Android FCM token) on its own session only, together with the Business it is signed into Telnyx for (`business_uid`). Stored hidden (`mobile_devices.voip_*`). A token belongs to one install (another session that held it loses it). Provider must match the platform. Deleted with the device row on sign-out, and ignored for revoked sessions (password reset / sign out everywhere), disabled accounts and expired tokens.
- `InboundCallRouter::eligibleUsers` now rings a user with a **registered native address even without a heartbeat**. Every other check is unchanged and still evaluated at ring time: Business active and entitled, `CallingAuthority::mayCall`, `BusinessRouteAccess`, an unexpired credential **for that Business**, not already on a call, fan-out limit. Platform-managed inbound only (BYO credentials are never rung from inbound routing, as before).
- `SendMobileCallPush` skips phones whose native address is registered for **this call's Business** (Telnyx rings them natively; a second notification would double-ring). Phones without one keep the existing fallback push.
- No change to billing, call records, the webhook, claim/decline, or web/outbound calling.

**Phone**
- Telnyx's own push is the transport (the "supported Telnyx equivalent"): the phone passes its wake address to Telnyx at login (`pushNotificationDeviceToken`). When the server dials the user's SIP credential and the phone is offline, **Telnyx** sends the VoIP/FCM push and holds the invite until the phone reconnects.
- iOS: PushKit delegate on the AppDelegate (added by `plugins/withNativeCalls.js`) reports to **CallKit before returning**, as iOS requires. Background mode `voip`.
- Android: FCM data message → `expo-notifications` background task (runs headless when the process is dead) → **Telecom ConnectionService** via `react-native-callkeep`.
- `mobile/src/calling/native/controller.ts` is the single orchestrator: shows the OS call screen immediately, then **asks the server what is ringing this person**, relabels the screen with the matched contact name and receiving business, claims on the server **before** answering audio, dismisses the screen when the caller hangs up / another phone answers / the call expires, and declines or hangs up on the server from the OS UI.
- The in-app softphone stays out of a call the native layer owns (it neither answers nor rejects its copy of the invite).
- Sign-out / session wipe: tears down native calls, tells Telnyx to stop waking this phone, clears the stored Business and address.

### Limits of this version (be aware)
1. **One Business at a time.** The phone holds one Telnyx credential: the Business currently selected in the app. Calls to another Business ring natively only after that Business is selected once (switching re-registers). For a non-selected Business the server does not dial the phone's native address and the visible fallback push is still sent.
   If Telnyx push credentials are not configured (owner step 3) a registered phone will not ring closed: configure them before relying on this.
2. **Renewal window (exact numbers).** Two things expire: the phone's MotionGrove session (30 days from sign-in, `TOKEN_DAYS`) and the per-(Business, user) Telnyx credential (30 days, `credential_ttl_days`). Before this change both lapsed 30 days after the phone was last opened/signed in. Now `php artisan voice:renew-call-sessions` (scheduled daily) extends both **server-side, in place** for every phone with a registered native address: it slides the session by 30 days whenever less than 10 days remain, and PATCHes the same Telnyx credential's `expires_at` (same credential id, so the phone's Telnyx push registration survives; recreating would drop it). It stops `mobile.calls.max_session_days` (default 180, env `MOBILE_CALLS_MAX_SESSION_DAYS`) after the sign-in, never revives a session revoked by password reset / "sign out everywhere", a disabled account or a signed-out phone, and a token refresh keeps the registration. So: **calls keep ringing for up to 180 days without opening the app; then the person must open MotionGrove and sign in once.** That cap is deliberate (a lost phone must not ring forever). If Telnyx rejects the PATCH, the credential is left alone and opening the app re-provisions it.
   Unavoidable platform limits regardless of renewal: Android force-stop; app uninstalled; FCM drops a token after ~270 days of inactivity and a rotated token can only be reported when the app next runs; iOS revokes VoIP tokens for deleted apps; OEM battery managers.
3. The caller name on the very first paint is the Telnyx caller-id; the matched MotionGrove contact name and the Business name replace it as soon as the server answers (usually well under a second, but it needs data connectivity).
4. In-app controls for a natively answered call are the OS's (CallKit / the system in-call screen: mute, speaker, Bluetooth, hang-up). The app does not draw its own screen for them.
5. Android needs the person to allow MotionGrove as a calling account once (the app asks), and microphone/notification permission (asked when calling is switched on, because a lock-screen answer cannot prompt).
6. Missed calls appear in MotionGrove history because the server records the outcome as before; CallKit/Telecom also logs them.

## Cold-start behaviour (what the code guarantees, what only a phone can show)
- **iOS native glue:** PushKit work is in a generated Objective-C shim (`MGPushKitBridge`, written by `plugins/withNativeCalls.js`) with explicit `NS_SWIFT_NAME`s, calling the libraries with their documented Objective-C selectors, so no Swift method name is guessed. A push whose `call_id` is not a valid UUID is reported to CallKit and ended at once (iOS requires a report); JS applies the same rule, so both sides use the same CallKit id. **Still uncompiled here:** the first iOS build is the first compile.
- **iOS, before React Native loads:** `AppDelegate.didFinishLaunching` calls `RNVoipPushNotificationManager.voipRegistration()` *before* `super.application`, so PushKit is registered with no JS. The VoIP push lands in the AppDelegate extension, which calls `RNCallKeep.reportNewIncomingCall(… fromPushKit: true)` and only then `completion()`. CallKit's provider is rebuilt natively from settings saved in `NSUserDefaults` by the previous launch's `setup()` (read in the callkeep source), so no JS is needed to ring. JS then receives the push (`didLoadWithEvents` replay) and attaches Telnyx.
- **Android, JS not running:** FCM data message → expo-notifications background task (`expo-task-manager`, registered in `index.ts` at module scope, before React) starts the JS runtime headless → `installNativeCalls` already defined the handlers → `displayIncoming` now waits for callkeep `setup()` (phone account registration) before showing the call. An Answer pressed before JS existed is queued natively by callkeep and replayed (`getInitialEvents`), and the controller remembers it until the server confirms the call. Covered by `nativeCallScreen.test.ts` and `nativeCalls.test.ts` (mocked). **The OS-level wake itself is only provable on a phone.**

## Operating-system restrictions (tell customers)
- **Android force-stop** ("Force stop" in app settings, or some OEM "swipe away / clean" actions): the OS blocks all broadcasts and FCM to the app until it is opened again. Nothing can ring. This is an Android rule; no app can work around it.
- Android battery optimisers on some OEMs (Xiaomi, Huawei, Oppo, Samsung "sleeping apps") may delay or drop high-priority FCM. Set MotionGrove to **Unrestricted** battery.
- Android Doze defers normal-priority FCM; Telnyx sends high priority, which is allowed to wake the device, but the OS may still throttle apps that were rarely used.
- Android 14+: full-screen incoming-call UI needs the "Full screen intent" permission (Settings → Apps → Special access) on some devices.
- Do Not Disturb / Focus can silence the ring. The call still shows.
- iOS: a VoIP push **must** be reported to CallKit immediately or iOS stops delivering VoIP pushes to the app (done natively, before JS runs). A VoIP push can launch an app the person swiped away (unlike ordinary pushes), but iOS stops delivering to an app that repeatedly fails to report, and to a deleted app. Verify the swiped-away case on a device (checklist 4).
- iOS Low Power Mode and poor network can delay the wake-up and the reconnect; the caller hears ringback meanwhile and the leg times out at the Business's ring time (default 20 s).
- Google Play: `READ_PHONE_STATE / CALL_PHONE / READ_PHONE_NUMBERS / MANAGE_OWN_CALLS` are sensitive: a Play Console declaration will be needed before a Play release. (No Play submission is made here.)

## Owner actions (credentials: nothing is committed)

### 1. Apple (iOS)
1. developer.apple.com → Certificates, IDs & Profiles → Identifiers → `com.motiongrove.mobile`: ensure **Push Notifications** is enabled. (Team `27H74KWLU4`.)
2. Create a **VoIP Services Certificate** for that App ID (Certificates → + → "VoIP Services Certificate"), download it, export it from Keychain Access as a `.p12`. *(A VoIP certificate is not the same as the Expo/APNs key used for ordinary pushes.)*
3. Upload that `.p12` in **Telnyx** (below).
4. EAS creates/updates the provisioning profile itself on the next iOS build (it will add the push capability); the Apple sign-in is yours (see `docs/mobile/PHYSICAL-PHONE.md`).

### 2. Firebase (Android)
1. Firebase console → project → Android app `com.motiongrove.mobile` → download `google-services.json` (already the documented `GOOGLE_SERVICES_JSON` EAS **file** variable for builds).
2. Firebase → Project settings → Service accounts → **Generate new private key** (FCM HTTP v1). This JSON is the server credential Telnyx uses. Keep it out of the repo.

### 3. Telnyx (portal, owner)
The implementation relies on exactly one Telnyx feature: **Voice SDK push for the WebRTC credential connection** (`TELNYX_WEBRTC_CONNECTION_ID`). Nothing in `.env` changes; the platform API key already used for credentials is also used for the new in-place `PATCH /v2/telephony_credentials/{id}` extension (check that key may update credentials). Verified against Telnyx's published OpenAPI (`team-telnyx/openapi`, `PATCH /telephony_credentials/{id}`, schema `TelephonyCredentialUpdateRequest`): it accepts `expires_at` (ISO-8601) alongside `name`, `tag`, `connection_id`. Not exercised against the live API.
1. Mission Control → **Mobile Push Credentials** (Voice SDK push): add one **iOS** credential with the VoIP `.p12` (production; add a debug/sandbox one only if you test debug builds) and one **Android** credential with the FCM service-account JSON.
2. Open the WebRTC **Credential Connection** whose id is `TELNYX_WEBRTC_CONNECTION_ID` and assign those push credentials to it. *(Labels in the portal change; follow Telnyx's current "Voice SDK push notifications" guide: the requirement is that the connection the phone logs into has iOS and Android push credentials.)*
3. No `.env` change is needed. No new platform secret.

### 4. Build
Native code changed, so a **new native build** is required (an OTA/JS update is not enough). Windows PowerShell, from `mobile/`:
```powershell
npx eas-cli@latest build --platform android --profile preview
npx eas-cli@latest build --platform ios --profile ios-testflight
```
iOS needs your Apple sign-in at the prompt; the `voip` mode and PushKit are part of the app binary.

### 5. Deploy
`php artisan migrate` (adds nullable `voip_*` columns to `mobile_devices`) then the usual deploy. Old phones keep working through the existing fallback push.

## Physical-device acceptance checklist (every box must pass on hardware)
Use a test Business and a real second phone to call its MotionGrove number (this places a real call: use a test number you own).

| # | Scenario | Pass when |
| --- | --- | --- |
| 1 | **iPhone locked** | Native full-screen CallKit call shows caller number, matched contact name and the Business; slide to answer connects; two-way audio both directions |
| 2 | **Android locked** | Full-screen incoming call over the lock screen with Answer/Decline; answer connects; two-way audio |
| 3 | **Backgrounded** (both) | Same as above with the app in the app switcher |
| 4 | **Process terminated** (both): swipe away / reboot then wait 1 min | Rings; answer connects. (Android: **not** force-stopped) |
| 5 | **Answer + audio** | Both sides hear each other for 60 s; mute works; speaker works; connect a Bluetooth headset and audio moves to it; hang-up from the phone ends the caller's call |
| 6 | **Decline** from lock screen | Caller is released/forwarded per Business routing; MotionGrove history shows the call as declined |
| 7 | **Caller hangs up while ringing** | The ringing screen disappears at once (< 2 s) on every phone |
| 8 | **Missed call** | Let it ring out: it appears in MotionGrove Calls history as missed (and in the OS recents) |
| 9 | **Multiple devices** (same user on iPhone + Android) | Both ring once; answering on one stops the other within ~2 s; the loser never connects audio |
| 10 | **Duplicate ring** | One call rings each phone exactly once (no second banner, no second CallKit entry) |
| 11 | **Network switching** | Answer, then switch Wi-Fi → cellular: audio recovers or the call ends cleanly with the OS screen dismissed; ring while offline then online within the ring window |
| 12 | **Sign out** | After signing out, call the number: that phone does not ring; sign in as another user/Business: only their calls ring |
| 13 | **Business isolation** | A user without the Calls permission, or removed from the Business, never rings |
| 14 | **Web + outbound unchanged** | The web softphone still rings/places calls; an outbound call from the phone still works |
| 15 | **Force-stop (Android)** | Documented behaviour: does NOT ring until the app is opened |

If any item fails, capture the time and the call uid from the MotionGrove history and the phone's log; do not mark the feature as working.

## Android: self-managed calling (default) and the managed fallback

Android now uses a **Telecom self-managed ConnectionService with MotionGrove's own call screen**. There is no "enable calling account" step in system settings, MotionGrove is never the default dialer, and SIM settings are never touched. The earlier react-native-callkeep implementation ("managed": system call screen, needs the account enabled) remains as a build-time fallback.

**Mode.** `EXPO_PUBLIC_ANDROID_CALLS_MODE` at build time: unset or `self` = self-managed (default); `managed` = fallback. The plugin writes it into the manifest and JavaScript reads it back from the native module, so native and JS can never disagree. In self mode react-native-callkeep is never set up; in managed mode the native engine stays inert. They never handle the same call.

**What runs where** (`mobile/plugins/android-calls`, copied into the generated project by `plugins/withAndroidSelfManagedCalls.js`):
- `MgMessagingService` receives the Telnyx FCM wake-up **natively, before any JavaScript**, and shows the call at once; it then calls `super`, so expo-notifications still starts the JS side, which verifies the call with the server (`controller.ts`, unchanged) and takes over.
- `CallEngine` owns all call state. Every ending path (decline, hang up, caller cancelled, answered elsewhere, timeout, sign-out) goes through one `dismiss` that clears the notification, the foreground service, the Telecom connection and audio. A 45 s ring timeout exists even if JavaScript never reports, and a redelivered push for a finished call cannot ring again.
- `CallNotifications`: CallStyle heads-up notification (Answer / Decline) whose full-screen intent opens `CallActivity` on a locked screen; the ringtone and vibration come from a channel using the device ringtone, so the person's sound / Do Not Disturb settings apply; the ongoing-call CallStyle notification has Hang up and returns to the call.
- `CallActivity`: branded incoming screen (business name, contact name or formatted number, initials avatar, green Answer / red Decline) and ongoing screen (timer, Mute, Speaker, Bluetooth when available, End). It closes itself when the call is gone.
- `MgCallService`: foreground service (type `phoneCall`) for the life of a ring or call, so the process survives a swipe-away and the full-screen intent works.
- Native refuses to ring unless someone is signed in with calling on (`setContext` / `clearContext`).

**What customers encounter (self mode).** Standard Android prompts, **once per install**, after sign-in: notifications (Android 13+) and microphone. No settings redirect, no instruction sheet. If refused, the app stays usable and **Settings -> Incoming calls** shows the real status (On / Limited / Off) with a one-tap fix for the first missing step (the standard prompt, then the matching settings screen only if Android cannot ask again). "Limited" = calls ring as a banner but Android is not allowing a lock-screen takeover (Android 14+ full-screen-intent access).

**Not claimed until a phone proves it.** The code compiles and the JavaScript is tested, but closed-app ringing, lock-screen takeover, audio routing and Samsung behaviour are unproven until the physical-device checklist is run. Known limits: one call at a time (a second is ignored natively and by the server's busy rule); no contact photo (initials only); no native "missed call" notification (missed calls are recorded by the server as before); Android force-stop and aggressive OEM battery managers still stop all push apps.

**Google Play before public release.** Declare the **Full-screen intent** use (calling) in Play Console; declare the foreground service type **phoneCall** and the `MANAGE_OWN_CALLS` use; keep the microphone and notification permissions explained in the listing / data-safety form. Remove the managed-mode phone-state permissions if you will never ship the fallback.


## Calling-account registration and test-build diagnostics

The self-managed account is registered natively (`TelecomGlue.register`) at sign-in and whenever the person taps **Set up incoming calls** in Settings.
Success means `registerPhoneAccount()` returned without throwing, confirmed by `getOwnSelfManagedPhoneAccounts()` on Android 13+ (needs only
`MANAGE_OWN_CALLS`). Reading the account back with `getPhoneAccount()` is only a diagnostic: Android may refuse it to apps without
`READ_PHONE_STATE`, and treating that as "not registered" left Settings permanently Off. Every failure is kept (sanitized) and shown, never swallowed.
Registering again replaces any account with the same handle, so upgrading from the managed build is safe; the old managed account is left untouched
(it is simply unused in self mode and remains available to the `managed` fallback).

Test APKs (workflow sets `EXPO_PUBLIC_CALLS_DIAGNOSTICS=1`) show a temporary **Call diagnostics** row in Settings: mode, Android API, device model,
registration status and error, permission states. It never shows credentials, push tokens, phone numbers or customer data. Remove the env var to hide it.

## Onboarding and full-screen display (final behaviour)

- First sign-in: the app registers the calling account automatically and shows the two standard Android permission dialogs (microphone, and
  notifications on Android 13+), once per install. Nothing opens Android settings during setup; refusing leaves the app usable.
- **On** means a call can ring: notifications, microphone and the calling account are in place. Full-screen display on the lock screen is a
  separate, optional enhancement. Without it, calls ring as a high-priority CallStyle notification (banner with Answer and Decline, the channel's
  ringtone and vibration, foreground service of type `phoneCall`). Settings explains this and shows an optional "Show full-screen on lock screen"
  row that opens Android's setting only if the person taps it.
- No permission is claimed that Android has not granted: full-screen state comes from `NotificationManager.canUseFullScreenIntent()` (Android 14+).

### Google Play: USE_FULL_SCREEN_INTENT

What Google documents (Play Help, "Understanding foreground service and full-screen intent requirements"): for apps targeting Android 14+, Play
turns the permission on automatically only for apps whose core functionality is calling or alarms; other apps have it revoked at install. Apps
that use the permission must complete the Play Console declaration. Technical readiness in this app (covered by `androidCallsConfig.test.ts`):
permission declared with no `maxSdkVersion`; ringing notification is `CATEGORY_CALL` + `CallStyle.forIncomingCall` + full-screen intent;
`CallActivity` shows when locked and turns the screen on; target SDK 36; the real grant is read, never assumed; calls still ring without it.

Steps (labels can differ slightly; confirm in the console): Play Console → select the app → **Policy and programs → App content** →
the **Full-screen intent** (foreground service and full-screen intent) declaration → state that the app uses `USE_FULL_SCREEN_INTENT`, choose the
core-function category that matches **making and receiving calls**, enter the explanation below, save, and submit with the release. Also complete
the **Foreground service types** declaration (`phoneCall`, with a short demo video if asked).

Proposed declaration text (truthful for this build; adjust if the product changes):
> MotionGrove lets a business answer customer phone calls made to its business number inside the app (VoIP). When a customer calls, the app shows an
> incoming-call screen with the caller's name or number and Answer and Decline buttons, using a full-screen intent only when the phone is locked or
> the screen is off, exactly as a phone app does. The full-screen intent is used solely for incoming calls from customers to the signed-in
> business, never for ads, promotions or other notifications. If the permission is not granted, calls still ring as a high-priority notification
> with Answer and Decline. The app is not the default dialer and does not change SIM or calling-account settings.

Do not submit this until the closed-app ringing has been verified on a physical device, so the declaration is accurate.
