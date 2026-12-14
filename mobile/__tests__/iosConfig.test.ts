import config from '../app.config';

const eas = require('../eas.json');

describe('iPhone private install (EAS Ad Hoc, ios-internal)', () => {
  const p = eas.build['ios-internal'];

  it('is a standalone internal release build for physical iPhones against production', () => {
    expect(p.distribution).toBe('internal');
    expect(p.developmentClient).toBe(false);
    expect(p.ios.simulator).toBe(false);
    expect(p.ios.buildConfiguration).toBe('Release');
    expect(p.env.EXPO_PUBLIC_API_URL).toBe('https://getmotiongrove.com');
    expect(JSON.stringify(p)).not.toMatch(/staging|localhost|127\.0\.0\.1|10\.0\.2\.2|example|invalid/i);
  });

  it('has a store-distribution profile for TestFlight against production, and a matching submit profile', () => {
    const t = eas.build['ios-testflight'];
    expect(t.distribution).toBe('store');
    expect(t.developmentClient).toBe(false);
    expect(t.ios.simulator).toBe(false);
    expect(t.autoIncrement).toBe(true);
    expect(t.env.EXPO_PUBLIC_API_URL).toBe('https://getmotiongrove.com');
    expect(JSON.stringify(t)).not.toMatch(/staging|localhost|127\.0\.0\.1|10\.0\.2\.2|example|invalid/i);
    expect(eas.submit['ios-testflight'].ios.ascAppId).toBe('6847063753');
    expect(eas.cli.appVersionSource).toBe('remote'); // build numbers are counted by EAS, so each upload is unique
  });

  it('keeps the existing profiles untouched', () => {
    expect(Object.keys(eas.build)).toEqual(expect.arrayContaining(['development', 'development-simulator', 'preview', 'production']));
    expect(eas.build.production.env.EXPO_PUBLIC_API_URL).toBe('https://getmotiongrove.com');
    expect(eas.build.preview.env.EXPO_PUBLIC_API_URL).toBe('https://getmotiongrove.com'); // the Android preview APK never falls back to an empty/dev URL
  });

  it('declares the iOS identity, the permissions it asks for and the audio background mode for calls', () => {
    const ios = (config as any).ios;
    expect(ios.bundleIdentifier).toBe('com.motiongrove.mobile');
    expect(ios.infoPlist.UIBackgroundModes).toEqual(['audio', 'voip']); // voip = PushKit closed-app ringing
    expect(ios.infoPlist.NSMicrophoneUsageDescription).toMatch(/microphone/i);
    const plugins = JSON.stringify((config as any).plugins);
    expect(plugins).toMatch(/expo-image-picker/);
    expect(plugins).toMatch(/photosPermission/);
    expect(plugins).toMatch(/cameraPermission/);
    expect(plugins).toMatch(/expo-notifications/);
    expect(plugins).toMatch(/react-native-webrtc/);
    expect((config as any).owner).toBe('getmotiongrove');
  });
});

describe('native incoming calls build contract', () => {
  const cfg = require('../app.config').default;
  const names = (cfg.plugins as any[]).map((p) => (Array.isArray(p) ? p[0] : p));

  it('registers the PushKit/CallKit and Telecom plugins, our plugin BEFORE callkeep\'s (mods run in reverse)', () => {
    expect(names).toContain('@config-plugins/react-native-callkeep');
    expect(names).toContain('./plugins/withNativeCalls');
    expect(names.indexOf('./plugins/withNativeCalls')).toBeLessThan(names.indexOf('@config-plugins/react-native-callkeep'));
  });

  it('asks Android for the telephony and lock-screen permissions closed-app ringing needs', () => {
    const perms = require('../plugins/withNativeCalls');
    expect(typeof perms).toBe('function');
    for (const p of ['android.permission.USE_FULL_SCREEN_INTENT', 'android.permission.RECORD_AUDIO', 'android.permission.POST_NOTIFICATIONS']) expect(cfg.android.permissions).toContain(p);
  });

  it('the iOS PushKit shim reports to CallKit before completing, uses the call id as the CallKit id, and ends a push that is not a call', () => {
    const { SHIM_M, SWIFT_EXTENSION } = require('../plugins/withNativeCalls');
    expect(SWIFT_EXTENSION).toContain('PKPushRegistryDelegate');
    expect(SWIFT_EXTENSION).toContain('MGPushKitBridge.incomingPush(payload, completion: completion)');
    const report = SHIM_M.indexOf('[RNCallKeep reportNewIncomingCall:');
    expect(report).toBeGreaterThan(-1);
    expect(report).toBeLessThan(SHIM_M.indexOf('completion();'));
    expect(SHIM_M).toContain('fromPushKit:YES');
    expect(SHIM_M).toContain('initWithUUIDString:callId'); // the CallKit id IS the call id: same as wake.ts
    expect(SHIM_M).toMatch(/if \(!isCall\) \{\s*\[RNCallKeep endCallWithUUID:/); // a non-call push never rings as a phantom
  });
});
