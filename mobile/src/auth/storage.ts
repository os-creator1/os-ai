import * as SecureStore from 'expo-secure-store';

/** Keychain (iOS) / Keystore-backed storage (Android). The Sanctum token never touches plain AsyncStorage. */
const K = { token: 'mg.token', expires: 'mg.expires', scope: 'mg.scope', install: 'mg.install' };

export type Stored = { token: string; expiresAt: string } | null;

export async function loadSession(): Promise<Stored> {
  const [token, expiresAt] = await Promise.all([SecureStore.getItemAsync(K.token), SecureStore.getItemAsync(K.expires)]);
  // The SERVER is the authority on expiry: it slides the session of phones registered for closed-app calls (voice:renew-call-sessions),
  // so the sign-in-time expiry cached here goes stale. A truly expired token simply gets a 401, which signs out.
  if (!token || !expiresAt) return null;
  return { token, expiresAt };
}
export async function saveSession(token: string, expiresAt: string) {
  await SecureStore.setItemAsync(K.token, token);
  await SecureStore.setItemAsync(K.expires, expiresAt);
}
export async function clearSession() {
  await Promise.all([K.token, K.expires, K.scope, 'mg.native'].map((k) => SecureStore.deleteItemAsync(k)));
}
export async function loadScope(): Promise<{ workspaceUid: string; businessUid: string } | null> {
  const raw = await SecureStore.getItemAsync(K.scope);
  try { return raw ? JSON.parse(raw) : null; } catch { return null; }
}
export async function saveScope(scope: { workspaceUid: string; businessUid: string }) {
  await SecureStore.setItemAsync(K.scope, JSON.stringify(scope));
}
/** A random per-install id (not a hardware id): lets the server keep one live token per phone. */
export async function installationId(): Promise<string> {
  let id = await SecureStore.getItemAsync(K.install);
  if (!id) {
    id = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}-${Math.random().toString(36).slice(2, 12)}`;
    await SecureStore.setItemAsync(K.install, id);
  }
  return id;
}

/** What the native call layer needs to verify a call with the server when the app is not running. The token is read separately from the keychain. */
export type NativeContext = { workspaceUid: string; businessUid: string; businessName: string | null };
const NATIVE_KEY = 'mg.native';
export async function loadNativeContext(): Promise<NativeContext | null> {
  const raw = await SecureStore.getItemAsync(NATIVE_KEY);
  try { return raw ? JSON.parse(raw) : null; } catch { return null; }
}
export async function saveNativeContext(c: NativeContext) { await SecureStore.setItemAsync(NATIVE_KEY, JSON.stringify(c)); }
export async function clearNativeContext() { await SecureStore.deleteItemAsync(NATIVE_KEY); }
