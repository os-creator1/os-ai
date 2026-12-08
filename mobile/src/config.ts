import Constants from 'expo-constants';

/** The Laravel origin, e.g. https://app.example.com — set per build via EXPO_PUBLIC_API_URL. */
export function apiBaseUrl(): string {
  const raw = String(process.env.EXPO_PUBLIC_API_URL ?? Constants.expoConfig?.extra?.apiUrl ?? '').replace(/\/+$/, '');
  return raw;
}

/**
 * Production builds must use TLS. Plain http is allowed in two cases only: a development bundle (local Laravel), or a build that was
 * explicitly made for a USB test (EXPO_PUBLIC_ALLOW_LOCAL_HTTP=1) AND points at the phone's own loopback (`adb reverse`), never at a
 * name or a LAN address.
 */
export function assertSecureOrigin(url: string, dev: boolean = __DEV__, allowLocalHttp: boolean = process.env.EXPO_PUBLIC_ALLOW_LOCAL_HTTP === '1'): void {
  if (url === '') throw new Error('EXPO_PUBLIC_API_URL is not set');
  if (/^https:\/\//i.test(url)) return;
  const loopback = /^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(url);
  if (dev && /^http:\/\//i.test(url)) return;
  if (allowLocalHttp && loopback) return;
  throw new Error('The API origin must be https');
}

/**
 * Public web pages the About screen links to. All default to the MotionGrove web origin the app already talks to
 * (privacy/terms are public pages; `/account` is where a signed-in person deletes their account on the web), and each can
 * be overridden per build with an EXPO_PUBLIC_* variable. Nothing here is a secret.
 */
export function legalLinks(origin: string = apiBaseUrl()) {
  const pick = (override: string | undefined, path: string) => (override && /^https:\/\//i.test(override) ? override : origin ? `${origin}${path}` : null);
  return {
    privacy: pick(process.env.EXPO_PUBLIC_PRIVACY_URL, '/privacy-policy'),
    terms: pick(process.env.EXPO_PUBLIC_TERMS_URL, '/terms-of-use'),
    help: pick(process.env.EXPO_PUBLIC_SUPPORT_URL, '/'),
    deleteAccount: pick(process.env.EXPO_PUBLIC_DELETE_ACCOUNT_URL, '/account'),
  };
}

/** Google OAuth client ids baked into the build (public identifiers, not secrets). The Google button only appears when one is set. */
export function googleClientIds(
  raw: { android?: string; web?: string } = { android: process.env.EXPO_PUBLIC_GOOGLE_ANDROID_CLIENT_ID, web: process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID },
): { android?: string; web?: string } {
  const clean = (v: string | undefined) => (v && /^[0-9A-Za-z._-]+\.apps\.googleusercontent\.com$/.test(v.trim()) ? v.trim() : undefined);
  return { android: clean(raw.android), web: clean(raw.web) };
}

/** The web page where a password is reset (the same flow as the website). */
export function forgotPasswordUrl(origin: string = apiBaseUrl()): string | null {
  return origin ? `${origin}/password/reset` : null;
}
