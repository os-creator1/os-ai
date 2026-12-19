import config from '../app.config';

const fs = require('fs');
const path = require('path');
const plugin = require('../plugins/withAndroidSelfManagedCalls');
const dir = path.join(process.cwd(), 'plugins', 'android-calls', 'kotlin');
const src = (f: string) => fs.readFileSync(path.join(dir, f), 'utf8');
const PKG = 'com.motiongrove.mobile';

const baseManifest = () => ({
  manifest: {
    $: { 'xmlns:android': 'http://schemas.android.com/apk/res/android' } as Record<string, string>,
    'uses-permission': [{ $: { 'android:name': 'android.permission.INTERNET' } }] as any[],
    application: [{ $: {}, 'meta-data': [] as any[], service: [{ $: { 'android:name': 'io.wazo.callkeep.VoiceConnectionService' } }] as any[] }] as any[],
  },
});

describe('Android self-managed calling build wiring', () => {
  it('is part of the app config, and defaults to self-managed unless the fallback flag is set', () => {
    expect((config.plugins as unknown[]).some((p) => p === './plugins/withAndroidSelfManagedCalls')).toBe(true);
    expect(plugin.MODE).toBe('self');
    const prev = process.env.EXPO_PUBLIC_ANDROID_CALLS_MODE;
    process.env.EXPO_PUBLIC_ANDROID_CALLS_MODE = 'managed';
    jest.isolateModules(() => { expect(require('../plugins/withAndroidSelfManagedCalls').MODE).toBe('managed'); });
    if (prev === undefined) delete process.env.EXPO_PUBLIC_ANDROID_CALLS_MODE; else process.env.EXPO_PUBLIC_ANDROID_CALLS_MODE = prev;
  });

  it('manifest: our components, the mode flag, replaced FCM service, and only the permissions calling genuinely needs', () => {
    const m = plugin.applyManifest(baseManifest()).manifest;
    const app = m.application[0];
    const names = (l: any[]) => l.map((x) => x.$['android:name']);
    expect(names(app.service)).toEqual(expect.arrayContaining([`${PKG}.calls.MgMessagingService`, `${PKG}.calls.MgConnectionService`, `${PKG}.calls.MgCallService`]));
    expect(names(app.activity)).toContain(`${PKG}.calls.CallActivity`);
    expect(names(app.receiver)).toContain(`${PKG}.calls.CallActionReceiver`);
    expect(app['meta-data'].find((x: any) => x.$['android:name'] === 'com.motiongrove.calls.mode').$['android:value']).toBe('self');
    expect(plugin.applyManifest(baseManifest(), 'managed').manifest.application[0]['meta-data'][0].$['android:value']).toBe('managed');

    // Expo's own FCM service is replaced (ours extends it and calls super), not duplicated.
    const expoSvc = app.service.find((x: any) => x.$['android:name'] === 'expo.modules.notifications.service.ExpoFirebaseMessagingService');
    expect(expoSvc.$['tools:node']).toBe('remove');
    expect(m.$['xmlns:tools']).toBeTruthy();

    const conn = app.service.find((x: any) => x.$['android:name'] === `${PKG}.calls.MgConnectionService`);
    expect(conn.$['android:permission']).toBe('android.permission.BIND_TELECOM_CONNECTION_SERVICE');
    expect(conn['intent-filter'][0].action[0].$['android:name']).toBe('android.telecom.ConnectionService');
    expect(app.service.find((x: any) => x.$['android:name'] === `${PKG}.calls.MgCallService`).$['android:foregroundServiceType']).toBe('phoneCall|microphone');
    const act = app.activity[0].$;
    expect(act['android:showWhenLocked']).toBe('true');
    expect(act['android:exported']).toBe('false');

    const perms = names(m['uses-permission']);
    expect(perms).toEqual(expect.arrayContaining(['android.permission.MANAGE_OWN_CALLS', 'android.permission.FOREGROUND_SERVICE_PHONE_CALL', 'android.permission.USE_FULL_SCREEN_INTENT', 'android.permission.POST_NOTIFICATIONS', 'android.permission.RECORD_AUDIO']));
    // The managed implementation's phone-state permissions are not needed (and not requested) by the self-managed one.
    expect(perms).not.toContain('android.permission.READ_PHONE_STATE');
    expect(perms).not.toContain('android.permission.CALL_PHONE');
    expect(perms).not.toContain('android.permission.READ_PHONE_NUMBERS');
  });

  it('is idempotent and fails loudly when a template anchor disappears', () => {
    const once = plugin.applyManifest(baseManifest());
    const n = once.manifest.application[0].service.length;
    expect(plugin.applyManifest(once).manifest.application[0].service.length).toBe(n);
    const app = 'class X { PackageList(this).packages.apply {\n          // add(MyReactNativePackage())\n } }';
    const patched = plugin.applyMainApplication(app);
    expect(patched).toContain(`add(${PKG}.calls.MgCallsPackage())`);
    expect(plugin.applyMainApplication(patched)).toBe(patched);
    expect(() => plugin.applyMainApplication('class Y {}')).toThrow(/anchor/);
    expect(plugin.applyGradle('dependencies {\n}')).toContain('firebase-messaging');
    expect(() => plugin.applyGradle('android {}')).toThrow(/dependencies/);
  });
});

describe('native call engine invariants (read from the sources; compiled and run only on a phone)', () => {
  it('a Telnyx wake-up rings natively before JavaScript, then still reaches expo-notifications (super)', () => {
    const s = src('MgMessagingService.kt');
    expect(s).toMatch(/class MgMessagingService : ExpoFirebaseMessagingService/);
    expect(s.indexOf('handleCall(remoteMessage.data)')).toBeLessThan(s.indexOf('super.onMessageReceived(remoteMessage)'));
    expect(s).toMatch(/UUID\.matcher\(id\)\.matches\(\)/); // only a UUID call_id is a call
    expect(s).toMatch(/CallsConfig\.selfManaged/); // inert in the managed fallback
  });

  it('is a self-managed Telecom account, never the default dialer, and never touches SIM / callkeep', () => {
    const all = fs.readdirSync(dir).map((f: string) => src(f)).join('\n');
    expect(src('TelecomGlue.kt')).toMatch(/CAPABILITY_SELF_MANAGED/);
    expect(src('MgConnection.kt')).toMatch(/PROPERTY_SELF_MANAGED/);
    expect(all).not.toMatch(/ROLE_DIALER|setUserSelectedOutgoingPhoneAccount|SubscriptionManager|ACTION_CHANGE_PHONE_ACCOUNTS|io\.wazo|import .*callkeep/i);
  });

  it('rings with a CallStyle full-screen notification inside a phoneCall foreground service, repeating until the call ends', () => {
    const n = src('CallNotifications.kt');
    expect(n).toMatch(/CallStyle\.forIncomingCall/);
    expect(n).toMatch(/setFullScreenIntent/);
    expect(n).toMatch(/FLAG_INSISTENT/);
    expect(n).toMatch(/CallStyle\.forOngoingCall/);
    expect(src('MgCallService.kt')).toMatch(/FOREGROUND_SERVICE_TYPE_PHONE_CALL/);
    expect(src('CallEngine.kt')).toMatch(/USAGE_NOTIFICATION_RINGTONE/); // the engine plays the device ringtone itself (a muted channel cannot silence a call)
    expect(src('CallEngine.kt')).toMatch(/object Ringer/);
  });

  it('every ending path funnels through one dismiss that clears notification, service, Telecom and audio', () => {
    const e = src('CallEngine.kt');
    const dismiss = e.slice(e.indexOf('private fun dismiss'), e.indexOf('private fun prune'));
    expect(dismiss).toMatch(/setDisconnected/);
    expect(dismiss).toMatch(/Ringer\.stop\(\)/); // the ringtone stops on every ending path
    expect(dismiss).toMatch(/destroy\(\)/);
    expect(dismiss).toMatch(/CallNotifications\.cancel/);
    expect(dismiss).toMatch(/releaseAudio/);
    for (const fn of ['fun decline', 'fun hangup', 'fun end', 'fun clearAll']) expect(e).toContain(fn);
    expect(e).toMatch(/recentlyEnded/); // a redelivered push for a finished call cannot ring again
    expect(e).toMatch(/RING_TIMEOUT_MS/); // never rings forever even if JavaScript never reports
    expect(src('CallActivity.kt')).toMatch(/finishAndRemoveTask/); // the screen closes itself when the call is gone
  });

  it('rings only while signed in with calling on', () => {
    expect(src('CallEngine.kt')).toMatch(/CallsConfig\.enabled\(app\)/);
    expect(src('CallsConfig.kt')).toMatch(/fun clear\(/);
  });

  it('account registration: success is not gated on reading the account back, and every failure is recorded and surfaced', () => {
    const g = src('TelecomGlue.kt');
    expect(g).toMatch(/fun register\(/);
    expect(g).toMatch(/ownSelfManagedPhoneAccounts/); // Android 13+ verification that needs only MANAGE_OWN_CALLS
    const reg = g.slice(g.indexOf('fun register('), g.indexOf('private fun remember'));
    expect(reg).toMatch(/lookup refused/); // a refused getPhoneAccount() is not a registration failure
    expect(reg).not.toMatch(/catch \(_: Throwable\)/); // nothing swallowed silently
    expect(g).not.toMatch(/catch \(_: Throwable\) \{ false \}/);
    const m = src('MgCallsModule.kt');
    expect(m).toMatch(/fun setContext\(business: String\?, promise: Promise\)/);
    for (const k of ['accountError', 'accountDetail', 'accountVerified', 'permManageOwnCalls', 'sdk']) expect(m).toContain(`"${k}"`);
    expect(m + g).not.toMatch(/getDevicePushTokenAsync|fcm|apiKey|businessUid|workspaceUid/i); // diagnostics carry no tokens or ids
  });

  it('the test-APK workflow turns the temporary diagnostics on; app config does not', () => {
    const wf = fs.readFileSync(path.join(process.cwd(), '..', '.github', 'workflows', 'mobile-debug-apk.yml'), 'utf8');
    expect((wf.match(/EXPO_PUBLIC_CALLS_DIAGNOSTICS: '1'/g) ?? []).length).toBe(2);
  });

  it('Play readiness for the automatic USE_FULL_SCREEN_INTENT grant: a real incoming-call app that degrades without it', () => {
    const pluginSrc = fs.readFileSync(path.join(process.cwd(), 'plugins', 'withAndroidSelfManagedCalls.js'), 'utf8');
    expect(pluginSrc).toContain('android.permission.USE_FULL_SCREEN_INTENT');
    expect(pluginSrc).not.toMatch(/USE_FULL_SCREEN_INTENT[^\n]*maxSdk/); // declared for every Android version, with no cap
    const n = src('CallNotifications.kt');
    expect(n).toMatch(/CATEGORY_CALL/); // the ringing notification is a call
    expect(n).toMatch(/setFullScreenIntent\(uiIntent\(ctx\), true\)/);
    expect(n).toMatch(/CallStyle\.forIncomingCall/);
    expect(n).toMatch(/IMPORTANCE_HIGH/); // banner + ringtone + vibration when the full-screen takeover is not allowed
    expect(n).toMatch(/PRIORITY_MAX/);
    const act = src('CallActivity.kt');
    expect(act).toMatch(/setShowWhenLocked\(true\)/);
    expect(act).toMatch(/setTurnScreenOn\(true\)/);
    expect(src('MgCallsModule.kt')).toMatch(/canUseFullScreenIntent\(\)/); // reads the real grant, never assumes it
    const m = plugin.applyManifest(baseManifest()).manifest;
    const svc = m.application[0].service.find((x: any) => x.$['android:name'].endsWith('MgCallService'));
    expect(svc.$['android:foregroundServiceType']).toBe('phoneCall|microphone'); // keeps ringing without the full-screen grant
    expect(src('MgCallService.kt')).toMatch(/FOREGROUND_SERVICE_TYPE_MICROPHONE/); // upgraded when the person answers, with a phoneCall-only fallback
    // targetSdk is the React Native default (36), so Android 14+ full-screen-intent rules and Play's declaration apply.
    const toml = fs.readFileSync(path.join(process.cwd(), 'node_modules', 'react-native', 'gradle', 'libs.versions.toml'), 'utf8');
    expect(Number((toml.match(/targetSdk = "(\d+)"/) ?? [])[1])).toBeGreaterThanOrEqual(34);
  });
});
