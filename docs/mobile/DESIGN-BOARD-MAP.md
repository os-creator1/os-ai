# Mobile design export → app: board map

Source: `Business OS — Search keywords redesign (2).html` (35 boards: 2 wide reference boards + 33 phone boards at 390 × 844).
Branch `claude/zen-pascal-dfbaka`, **base SHA `d459b8153c1720fde53510a04b868c5a7e3b7d3d`**. Package `com.motiongrove.mobile` (unchanged).

States: **F** already functional (verify only) · **V** functional, needs visual/behaviour update · **I** needs implementation
(API + screen). The "Result" column is updated as work lands; anything not green is listed in the PR report.

| # | Board | Start | Module | Result |
|---|---|---|---|---|
| 0 | Mobile design system | F (tokens in `src/theme`) | 1 | Done (tokens; shared Chrome/Sheet/ToggleRow components) |
| 1 | App icon, splash & notification | V (assets exist; icon/splash config) | 1 | Unchanged assets/config; not re-verified on device |
| 2 | Choose a business | F | 1 | Unchanged (existing flow, tests pass) |
| 3 | Conversations | V (bell → Activity, pencil → New message, filter button) | 2 | Done: bell→Activity, pencil→New message, filter sheet, email channel |
| 4 | Conversations — empty & no results | F | 2 | Unchanged |
| 5 | Conversations — error | F | 2 | Unchanged |
| 6 | No network + loading | F | 1 | Unchanged |
| 7 | Conversation thread | V (notes, assignment events, attachments) | 2 | Done: notes, assign, close/reopen, unread, templates, **photo messages** (library/camera, MMS). Documents are honestly unsupported (MMS carries images/short video only) |
| 8 | Contact profile | V (actions row, copy, custom fields) | 2 | Unchanged apart from reaching it from calls/pipeline/calendar |
| 9 | Calls — coming soon | F (kept as the fallback when calling is unavailable) | 6 | Replaced by real Calls tab; voicemail/in-app audio pending |
| 10 | Settings | V (About row, notification preferences row) | 1 | Done: About + notification preferences rows |
| 11 | Session restore error | F | 1 | Unchanged |
| 12 | New conversation | I | 2 | Done (real sender + contact search) |
| 13 | Attachments + photo messages | I | 2 | Photo library + camera attach with preview/remove; send/retry reuse key and file. File row says documents can't be texted. **Implemented + tested (API + Jest); picker/camera untested on a device** |
| 14 | Templates sheet | I | 2 | Done |
| 15 | Thread actions | I | 2 | Done |
| 16 | Internal notes in thread | I | 2 | Done (internal, never sent) |
| 17 | Email message | I | 2 | Done: inbox, thread, **Reply** (thread headers, authorized business mailbox) and **Forward** (to a Contact; original quoted; attachments not carried). Same-token retry never double-sends. **Implemented + tested with a fake provider; real mailbox send unverified** |
| 18 | Inbox filters | I | 2 | Done |
| 19 | Activity centre | I | 3 | Done (server feed, per-person read state) |
| 20 | Notification preferences | I | 3 | Done (server-side gating of pushes) |
| 21 | Notifications explainer | V (permission flow exists as a banner) | 3 | Done (explainer before Android permission) |
| 22 | Settings — About | I | 1 | Done |
| 23 | Calendar — agenda | I | 4 | Done; verified by Jest and PHPUnit only |
| 24 | Calendar — day | I | 4 | Done; verified by Jest and PHPUnit only |
| 25 | Appointment detail | I | 4 | Done (reschedule/cancel) |
| 26 | New appointment | I | 4 | Done (real slots, 409 recovery) |
| 27 | Opportunities — pipeline | I | 5 | Done |
| 28 | Opportunity detail | I | 5 | Done (move, won/lost/reopen, history) |
| 29 | New opportunity | I | 5 | Done |
| 30 | Dialer | I | 6 | Keypad looks up a contact/conversation and places a staff-first call through the Telnyx client. **Implemented + Jest/PHPUnit tested with fakes; awaiting device** |
| 31 | Call history | I | 6 | Done (real call log) |
| 32 | Incoming call | I | 6 | Push → incoming overlay, Answer/Decline, one-winner claim, audio attach. **Implemented + tested with a fake voice client; lock-screen ring, FCM wake and real audio awaiting device + FCM credential** |
| 33 | In call | I | 6 | Mute, keypad, end, state/timer. **Implemented + tested with fakes; two-way audio and speaker routing awaiting device** |
| 34 | Voicemail | I | 6 | **Not built — incomplete, and not buildable from fixtures.** Traced against the voice integration (`app/Library/Voice/**`, `config/messaging.php` voice, Telnyx webhooks): nothing records or stores a caller's message. Inbound routing is browser / forward / browser-then-forward and an unanswered call ends as *missed*; there is no greeting playback or `record_start` command, no `call.recording.saved` webhook handler, no recording/voicemail table or object storage, no tenant retention/consent setting. Needs (1) new recording + storage infrastructure, (2) a Telnyx account/Voice-Connection with recording enabled, (3) a product decision on greeting, consent notice and retention, then tenant-scoped list/stream endpoints. Screen says so; no fake data |

## Where things live

* Mobile client: `mobile/` (Expo SDK 58 / React Native 0.88, React Navigation native stack + bottom tabs, Jest).
* Backend API: `routes/mobile.php` → `app/Http/Controllers/Mobile/*`, authorization in `app/Library/Mobile/MobileBusinessAccess.php`.
* Tests: `mobile/__tests__/*` (Jest, no network) and `tests/Feature/Mobile/*` (PHPUnit, disposable MySQL).
* `mobile/src/gallery` is the earlier dev-only static preview of these boards (fake data, `__DEV__` only). Screens become real
  and the matching preview is removed from the registry when they land.

## Status legend used above

**Implemented** = code merged on the branch · **Tested** = automated tests with in-memory fakes (no live provider, no real device) ·
**Awaiting device** = behaviour that only a physical phone (audio, lock screen, FCM push, camera) or a real provider credential can show.
Nothing marked awaiting-device has been observed working.

## Verification status (honest)

* Backend: PHPUnit on the disposable DB `ultimatesms_testing_lane_mobile` (guard-approved sibling). Mobile suite: see PR for counts.
* App: Jest + React Native Testing Library, TypeScript strict.
* **No Android emulator was run**: this container has no `/dev/kvm`. No screenshots against the export exist. Emulator and physical-phone
  checks are all still to do (layout at 390×844 and a small phone, keyboard overlap, push on a real device, any audio).
* Debug APK: `mobile/android/app/build/outputs/apk/debug/app-debug.apk` (arm64-v8a only), built with `expo prebuild` + Gradle, no
  `google-services.json` (so no push token) and no `EXPO_PUBLIC_API_URL` unless supplied at build time.
