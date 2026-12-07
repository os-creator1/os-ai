import config from '../app.config';

// Guards a real defect found by building the APK: expo-image-picker with `microphonePermission: false` writes
// <uses-permission RECORD_AUDIO tools:node="remove"/>, which silently strips the microphone from the merged manifest and makes every
// voice call fail at "microphone blocked".
describe('app config keeps what voice calling needs', () => {
  const c: any = (config as any);
  it('declares the calling permissions on Android', () => {
    const perms: string[] = c.android.permissions;
    for (const p of ['android.permission.RECORD_AUDIO', 'android.permission.MODIFY_AUDIO_SETTINGS', 'android.permission.USE_FULL_SCREEN_INTENT', 'android.permission.WAKE_LOCK']) {
      expect(perms).toContain(p);
    }
  });
  it('no plugin removes the microphone', () => {
    for (const plugin of c.plugins as any[]) {
      const opts = Array.isArray(plugin) ? plugin[1] : undefined;
      expect(opts?.microphonePermission).not.toBe(false);
    }
  });
});
