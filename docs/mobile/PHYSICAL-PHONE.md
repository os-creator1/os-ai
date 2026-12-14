# Running MotionGrove Mobile on a physical phone

The app talks to a Laravel deployment you choose (**staging or a local dev server — never production data**) at
`EXPO_PUBLIC_API_URL`. It needs `https` (a local `http://<LAN-ip>:8000` is accepted only by a *development* bundle).

## Backend prerequisites (once)
1. Deploy/serve this branch on a **non-production** host and run the migration `2026_11_21_100001_create_mobile_devices_table`.
2. A test user that: is enabled, belongs to a Workspace with an Active Business, holds the `chat_box`
   and `view_contact` permissions, and whose plan entitles `conversations` and `crm`. Use seeded/fake data only.
   Two-factor is supported: a 2FA user is asked for the 6-digit code after the password. The code goes out by **mail**
   (and SMS if a notification SMS gateway is set), so the server needs a working mailer you can read — for a local server
   e.g. `MAIL_MAILER=log` and read `storage/logs/laravel.log`, or a Mailpit-style catcher. A backup code from the user's
   `two_factor_backup_code` also works (once).
3. Reachable from the phone (same Wi-Fi for a LAN server, or a public staging URL). Android cleartext http is **off**; use https.

## Android (any OS, USB cable or file transfer)
Tooling: Node 22, JDK **17**, Android SDK (platform 37, build-tools 37.0.0, NDK 27.1.12297006, CMake 3.22.1).
```bash
cd mobile && npm install
npx expo prebuild --platform android --no-install
cd android && ANDROID_HOME=$HOME/android-sdk JAVA_HOME=<jdk17> ./gradlew assembleDebug -PreactNativeArchitectures=arm64-v8a
```
APK: `mobile/android/app/build/outputs/apk/debug/app-debug.apk`. On the phone enable *Developer options → USB debugging*, then
`adb install app-debug.apk`. Start Metro on the computer: `EXPO_PUBLIC_API_URL=https://… npx expo start --dev-client`
and open the app (same network, or `adb reverse tcp:8081 tcp:8081`).
Cloud alternative: `npx eas-cli build --profile development --platform android` (needs access to the `getmotiongrove` Expo
account, which owns the EAS project in `app.config.ts`). Push additionally needs the `GOOGLE_SERVICES_JSON` EAS file variable
(see ARCHITECTURE.md, "Enabling real-time and push"). An EAS build is signed with a different key than a local debug APK, so
**uninstall the local build first**: Android refuses to install over it, and the old app keeps running without push.

## iPhone (needs a Mac and Apple Developer membership)
* **Mac with Xcode 16+**, CocoaPods, Node 22; an **Apple Developer Program** account ($99/yr) — required to sign for a device.
* iPhone with **Developer Mode** on (Settings → Privacy & Security), connected by cable and trusted.
* Register the device and build: `npx eas-cli device:create` then `npx eas-cli build --profile development --platform ios`
  (installs via QR/ad-hoc), **or** locally `npx expo prebuild --platform ios && npx expo run:ios --device`.
* Bundle id `com.motiongrove.mobile` (change in `mobile/app.config.ts` to one you own). Push needs the *Push Notifications*
  capability and an APNs key uploaded to Expo (not to this repo). `eas.json` profile `development-simulator` builds for the Simulator.
* A local Xcode build needs a Mac; the cloud route is the section below.

## iPhone, private install without the App Store (EAS Ad Hoc, `ios-internal`)
A standalone **release** IPA (JS bundle inside; no Metro, no Expo Go, no TestFlight) that points at `https://getmotiongrove.com`.
Built in Expo's cloud, so **no Mac is needed**; it needs a paid Apple Developer Program account and the `getmotiongrove` Expo account.
Only iPhones whose UDID is in the provisioning profile at build time can install it (Apple limit: 100 devices per year).

1. `cd mobile && npx eas-cli@latest login`
2. Register each iPhone (opens a link/QR; open it **in Safari on the iPhone** and install the profile): `npx eas-cli@latest device:create`
3. Build (first run asks you to sign in to Apple once so Expo can create the distribution certificate, ad hoc profile and Push
   capability; sign in on Apple's own prompt, never share the password or code with anyone):
   `npx eas-cli@latest build --platform ios --profile ios-internal`
4. Open the install link from the finished build on the iPhone; turn on **Developer Mode** (Settings → Privacy & Security) and reboot when asked.

Adding a phone later: `device:create`, then rebuild (or `eas build --non-interactive --refresh-ad-hoc-provisioning-profile` with a team
App Store Connect API key) so the profile lists it.

Installation blockers: Apple Developer membership, Expo login, a registered UDID, Developer Mode on the phone.
Optional, configurable afterwards (the app installs and works without them): **push notifications** (an APNs key; EAS offers to
create it during the first build) and **calls while the app is closed** (PushKit/CallKit + a VoIP push certificate; not built yet).
Calls inside the open app, and an active call after locking the screen (`UIBackgroundModes: audio`), work without them.

## iPhone via TestFlight (`ios-testflight`)
Same app, delivered through Apple's TestFlight instead of per-device Ad Hoc signing: testers need no UDID registration, only the
TestFlight app. Internal testing (your own App Store Connect team, up to 100 people) needs no Apple review; external testers need
Beta App Review. Prerequisites: an **active** Apple Developer Program membership (activation can take a day or two after purchase) and
an app record for `com.motiongrove.mobile` in App Store Connect (`eas submit` offers to create it on first use).

1. Build for the store: `npx eas-cli@latest build --platform ios --profile ios-testflight` (the first run asks for Apple sign-in to
   create the distribution certificate, App Store profile and push key).
2. Upload: `npx eas-cli@latest submit --platform ios --profile ios-testflight` (pick the build). Add `"ascAppId"` to
   `submit.ios-testflight.ios` in `mobile/eas.json` once the App Store Connect app exists, so later submits never prompt for it.
   For unattended submits, set up an App Store Connect **team** API key (`eas credentials` → App Store Connect API key).
3. App Store Connect → TestFlight: wait for processing (about 10–15 minutes), add yourself/testers to an Internal group, install.

Already in place for review/upload: export-compliance flag (`ITSAppUsesNonExemptEncryption: false`), usage strings for microphone,
camera and photos, an opaque 1024×1024 icon (the generated iOS icon has no alpha channel), bundle id, `distribution: store`,
remotely counted build numbers. Still needed in App Store Connect (not code): the app record, and for external testers a privacy
policy URL and test notes with a demo login (`docs/mobile/APP-REVIEW-ACCOUNT.md`).

## Verify on the phone
Sign in (for a 2FA user: enter the emailed code; try a wrong code, *Send a new code*, *Use a backup code* and
*Back to sign in*) → pick the Business → conversations list shows only that Business → open a thread → contact profile → Calls shows
"coming in the next milestone". Sign out and confirm the token is rejected (`401`) on the server.

Ringing with the app closed (PushKit/CallKit, Android Telecom): see `docs/mobile/NATIVE-INCOMING-CALLS.md` (owner credential steps and the physical-device checklist).
