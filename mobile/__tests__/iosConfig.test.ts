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
  });

  it('declares the iOS identity, the permissions it asks for and the audio background mode for calls', () => {
    const ios = (config as any).ios;
    expect(ios.bundleIdentifier).toBe('com.motiongrove.mobile');
    expect(ios.infoPlist.UIBackgroundModes).toEqual(['audio']);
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
