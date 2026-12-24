import * as LocalAuthentication from 'expo-local-authentication';

export type UnlockResult = 'ok' | 'failed' | 'no_screen_lock';

/** The app opens only behind the phone's biometric (or its screen lock as the fallback). No screen lock, no access. */
export async function unlock(): Promise<UnlockResult> {
  const level = await LocalAuthentication.getEnrolledLevelAsync();
  if (level === LocalAuthentication.SecurityLevel.NONE) return 'no_screen_lock';
  const result = await LocalAuthentication.authenticateAsync({ promptMessage: 'Unlock MotionGrove Owner', disableDeviceFallback: false });
  return result.success ? 'ok' : 'failed';
}
