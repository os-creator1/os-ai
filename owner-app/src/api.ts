import Constants from 'expo-constants';
import { storage } from './storage';

const REFRESH_KEY = 'mgowner.refresh';
const INSTALL_KEY = 'mgowner.installation';

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string) {
    super(message);
  }
}

/** Only an https origin is accepted, so a misbuilt APK cannot send credentials in clear text. */
export function resolveOrigin(raw: string): string {
  const url = raw.trim().replace(/\/+$/, '');
  if (!/^https:\/\/[^/]+$/i.test(url) && !/^http:\/\/(localhost|127\.0\.0\.1)(:\d+)?$/i.test(url)) return '';
  return url;
}

export const apiOrigin = resolveOrigin(String(Constants.expoConfig?.extra?.apiUrl ?? ''));

export type Session = { access_token: string; refresh_token: string; user?: { name: string; email: string } };

type Options = { method?: string; body?: unknown };

/**
 * The access token lives in memory only. The rotating refresh token is the one thing stored (Keystore). A rejected
 * refresh means the server ended this device's session: the token is wiped and the app returns to sign-in.
 */
export class OwnerApi {
  private access: string | null = null;
  private refreshing: Promise<boolean> | null = null;
  onSignedOut: () => void = () => {};

  constructor(private origin: string = apiOrigin, private fetcher: typeof fetch = (...a) => fetch(...a)) {}

  async hasSession(): Promise<boolean> {
    return (await storage.get(REFRESH_KEY)) !== null;
  }

  async installationId(random: () => string): Promise<string> {
    let id = await storage.get(INSTALL_KEY);
    if (!id) {
      id = random();
      await storage.set(INSTALL_KEY, id);
    }
    return id;
  }

  async enroll(body: unknown): Promise<Session> {
    const session = await this.send<Session>('auth/enroll', { method: 'POST', body }, null);
    await this.adopt(session);
    return session;
  }

  /** True when a live session exists afterwards. A network failure keeps the stored token and throws. */
  refresh(): Promise<boolean> {
    this.refreshing ??= this.doRefresh().finally(() => { this.refreshing = null; });
    return this.refreshing;
  }

  private async doRefresh(): Promise<boolean> {
    const token = await storage.get(REFRESH_KEY);
    if (!token) return false;
    try {
      await this.adopt(await this.send<Session>('auth/refresh', { method: 'POST', body: { refresh_token: token } }, null));
      return true;
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) {
        await this.forget();
        this.onSignedOut();
        return false;
      }
      throw e;
    }
  }

  private async adopt(session: Session) {
    await storage.set(REFRESH_KEY, session.refresh_token);
    this.access = session.access_token;
  }

  /** Drops the local session. The installation id is kept so the same phone stays one device on the server. */
  async forget() {
    this.access = null;
    await storage.remove(REFRESH_KEY);
  }

  async logout() {
    try {
      await this.request('auth/logout', { method: 'POST' });
    } finally {
      await this.forget();
      this.onSignedOut();
    }
  }

  async request<T = any>(path: string, options: Options = {}): Promise<T> {
    if (!this.access && !(await this.refresh())) throw new ApiError(401, 'unauthenticated', 'Sign in again.');
    try {
      return await this.send<T>(path, options, this.access);
    } catch (e) {
      // Retrying is safe: the server rejected the request before doing anything.
      if (e instanceof ApiError && e.status === 401 && (await this.refresh())) return this.send<T>(path, options, this.access);
      throw e;
    }
  }

  private async send<T>(path: string, { method = 'GET', body }: Options, token: string | null): Promise<T> {
    if (!this.origin) throw new ApiError(0, 'not_configured', 'This build has no server address.');
    let response: Response;
    try {
      response = await this.fetcher(`${this.origin}/api/owner/v1/${path}`, {
        method,
        headers: {
          Accept: 'application/json',
          ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
      });
    } catch {
      throw new ApiError(0, 'offline', 'No connection to MotionGrove. Check your internet and try again.');
    }
    const json: any = await response.json().catch(() => null);
    if (!response.ok) {
      const message = json?.error?.message ?? (json?.errors ? String(Object.values(json.errors).flat()[0]) : json?.message);
      throw new ApiError(
        response.status,
        json?.error?.code ?? (response.status === 422 ? 'validation_failed' : 'http_error'),
        response.status === 404 && !json?.error ? 'The Owner API is not switched on for this server.' : message || `Request failed (${response.status}).`,
      );
    }
    return json.data as T;
  }
}

export const api = new OwnerApi();

export function query(params: Record<string, string | number | undefined | null>): string {
  const parts = Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== '')
    .map(([k, v]) => `${k}=${encodeURIComponent(String(v))}`);
  return parts.length ? `?${parts.join('&')}` : '';
}
