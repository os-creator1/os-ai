/**
 * Android incoming calls, SELF-MANAGED edition. Copies the native call engine (plugins/android-calls) into the generated Android project
 * and wires it in: a Telecom self-managed ConnectionService (no "enable calling account" step for the person), our own incoming/ongoing
 * call screen, a foreground service, and a native FCM handler so the call rings BEFORE any JavaScript exists.
 *
 * Mode is fixed at build time by EXPO_PUBLIC_ANDROID_CALLS_MODE: unset or "self" = this implementation (the default); "managed" = the
 * earlier react-native-callkeep implementation (the native pieces are still built but stay inert). JavaScript reads the mode back from
 * the native module, so the two halves can never disagree.
 *
 * Every anchor is checked: if Expo changes a template this THROWS instead of silently shipping a build without closed-app ringing.
 */
const fs = require('fs');
const path = require('path');
const { withDangerousMod, withAndroidManifest, withMainApplication, withAppBuildGradle, withPlugins } = require('expo/config-plugins');

const PKG = 'com.motiongrove.mobile';
const SRC = path.join(__dirname, 'android-calls');
const MODE = process.env.EXPO_PUBLIC_ANDROID_CALLS_MODE === 'managed' ? 'managed' : 'self';

const copyDir = (from, to) => {
  fs.mkdirSync(to, { recursive: true });
  for (const f of fs.readdirSync(from)) fs.copyFileSync(path.join(from, f), path.join(to, f));
};

const withNativeSources = (config) =>
  withDangerousMod(config, ['android', (cfg) => {
    const pkg = cfg.android?.package;
    if (pkg !== PKG) throw new Error(`withAndroidSelfManagedCalls: the native sources are written for ${PKG}, not ${pkg}`);
    const root = cfg.modRequest.platformProjectRoot;
    copyDir(path.join(SRC, 'kotlin'), path.join(root, 'app/src/main/java', ...PKG.split('.'), 'calls'));
    copyDir(path.join(SRC, 'res/drawable'), path.join(root, 'app/src/main/res/drawable'));
    return cfg;
  }]);

const NEED_PERMISSIONS = [
  'android.permission.MANAGE_OWN_CALLS',
  'android.permission.FOREGROUND_SERVICE',
  'android.permission.FOREGROUND_SERVICE_PHONE_CALL',
  'android.permission.USE_FULL_SCREEN_INTENT',
  'android.permission.POST_NOTIFICATIONS',
  'android.permission.VIBRATE',
  'android.permission.WAKE_LOCK',
  'android.permission.RECORD_AUDIO',
  'android.permission.MODIFY_AUDIO_SETTINGS',
];

const upsert = (list, name, entry) => {
  const i = list.findIndex((x) => x.$['android:name'] === name);
  if (i >= 0) list[i] = entry; else list.push(entry);
};

/** Pure: edits an Expo-parsed AndroidManifest in place (unit-tested). */
function applyManifest(manifestRoot, mode = MODE) {
  {
    const m = manifestRoot.manifest;
    m.$['xmlns:tools'] ??= 'http://schemas.android.com/tools';
    m['uses-permission'] ??= [];
    for (const p of NEED_PERMISSIONS) if (!m['uses-permission'].some((x) => x.$['android:name'] === p)) m['uses-permission'].push({ $: { 'android:name': p } });

    const app = m.application[0];
    app['meta-data'] ??= [];
    upsert(app['meta-data'], 'com.motiongrove.calls.mode', { $: { 'android:name': 'com.motiongrove.calls.mode', 'android:value': mode } });

    app.service ??= [];
    // Our FCM service REPLACES expo-notifications' (it extends it and calls super, so the normal push path is unchanged).
    upsert(app.service, 'expo.modules.notifications.service.ExpoFirebaseMessagingService', { $: { 'android:name': 'expo.modules.notifications.service.ExpoFirebaseMessagingService', 'tools:node': 'remove' } });
    upsert(app.service, `${PKG}.calls.MgMessagingService`, {
      $: { 'android:name': `${PKG}.calls.MgMessagingService`, 'android:exported': 'false' },
      'intent-filter': [{ $: { 'android:priority': '100' }, action: [{ $: { 'android:name': 'com.google.firebase.MESSAGING_EVENT' } }] }],
    });
    upsert(app.service, `${PKG}.calls.MgConnectionService`, {
      $: { 'android:name': `${PKG}.calls.MgConnectionService`, 'android:exported': 'true', 'android:permission': 'android.permission.BIND_TELECOM_CONNECTION_SERVICE', 'android:foregroundServiceType': 'phoneCall' },
      'intent-filter': [{ action: [{ $: { 'android:name': 'android.telecom.ConnectionService' } }] }],
    });
    upsert(app.service, `${PKG}.calls.MgCallService`, { $: { 'android:name': `${PKG}.calls.MgCallService`, 'android:exported': 'false', 'android:foregroundServiceType': 'phoneCall|microphone' } });

    app.receiver ??= [];
    upsert(app.receiver, `${PKG}.calls.CallActionReceiver`, { $: { 'android:name': `${PKG}.calls.CallActionReceiver`, 'android:exported': 'false' } });

    app.activity ??= [];
    upsert(app.activity, `${PKG}.calls.CallActivity`, {
      $: {
        'android:name': `${PKG}.calls.CallActivity`,
        'android:exported': 'false',
        'android:launchMode': 'singleTask',
        'android:taskAffinity': '',
        'android:excludeFromRecents': 'true',
        'android:showWhenLocked': 'true',
        'android:turnScreenOn': 'true',
        'android:screenOrientation': 'portrait',
        'android:theme': '@android:style/Theme.Material.NoActionBar',
      },
    });
  }
  return manifestRoot;
}
const withManifest = (config) => withAndroidManifest(config, (cfg) => { applyManifest(cfg.modResults); return cfg; });

const PKG_LINE = `add(${PKG}.calls.MgCallsPackage())`;
function applyMainApplication(src) {
  if (src.includes(PKG_LINE)) return src;
  const anchor = '// add(MyReactNativePackage())';
  if (!src.includes(anchor)) throw new Error('withAndroidSelfManagedCalls: MainApplication.kt has no "add(MyReactNativePackage())" anchor; update the plugin for this template');
  return src.replace(anchor, `${anchor}\n          ${PKG_LINE}`);
}
const withPackage = (config) => withMainApplication(config, (cfg) => { cfg.modResults.contents = applyMainApplication(cfg.modResults.contents); return cfg; });

// The FCM service subclass needs Firebase Messaging on the APP's compile classpath (expo-notifications only has it as an implementation detail).
const FIREBASE_DEP = `implementation "com.google.firebase:firebase-messaging:25.0.1"`;
function applyGradle(src) {
  if (src.includes(FIREBASE_DEP)) return src;
  const m = /dependencies\s*\{/.exec(src);
  if (!m) throw new Error('withAndroidSelfManagedCalls: app/build.gradle has no dependencies block');
  return src.slice(0, m.index + m[0].length) + `\n    // MotionGrove native calls: FCM base class for MgMessagingService\n    ${FIREBASE_DEP}` + src.slice(m.index + m[0].length);
}
const withDependencies = (config) => withAppBuildGradle(config, (cfg) => { cfg.modResults.contents = applyGradle(cfg.modResults.contents); return cfg; });

module.exports = (config) => withPlugins(config, [withNativeSources, withManifest, withPackage, withDependencies]);
module.exports.MODE = MODE;
module.exports.applyManifest = applyManifest;
module.exports.applyMainApplication = applyMainApplication;
module.exports.applyGradle = applyGradle;
