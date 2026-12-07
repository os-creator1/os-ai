import Constants from 'expo-constants';

/** The Laravel origin, e.g. https://app.example.com — set per build via EXPO_PUBLIC_API_URL. */
export function apiBaseUrl(): string {
  const raw = String(process.env.EXPO_PUBLIC_API_URL ?? Constants.expoConfig?.extra?.apiUrl ?? '').replace(/\/+$/, '');
  return raw;
}

/** Production builds must use TLS; plain http is allowed only in a development bundle (local Laravel). */
export function assertSecureOrigin(url: string, dev: boolean = __DEV__): void {
  if (url === '') throw new Error('EXPO_PUBLIC_API_URL is not set');
  if (!/^https:\/\//i.test(url) && !(dev && /^http:\/\//i.test(url))) {
    throw new Error('The API origin must be https');
  }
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
