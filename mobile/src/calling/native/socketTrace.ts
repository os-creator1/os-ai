import { ambientStep } from '../callTrace';

/**
 * Diagnostics only: records what the calling WebSocket does, so a stalled connection (a swiped-away app that never becomes "ready") shows
 * WHERE it stops: never opened / opened but no login reply / login refused. It logs the host, timings, close codes and the JSON-RPC
 * method names only, never a URL query, a message body, a token, a password or a number.
 */
const MAX_LINES_PER_SOCKET = 40;
let installed = false;

const hostOf = (url: unknown): string => { try { return new URL(String(url)).host; } catch { return 'socket'; } };

/** "login", "telnyx_rtc.invite", ... from a raw frame; '' if it is not a JSON-RPC message. Never returns params. */
export function frameInfo(raw: unknown): { method: string; id: string; verdict: string; shape?: string } {
  try {
    const m = JSON.parse(String(raw));
    const err = m?.error ?? m?.result?.error;
    const verdict = err ? `error ${String(err?.code ?? err?.message ?? '?').slice(0, 40)}` : m?.result !== undefined ? 'ok' : '';
    const method = typeof m?.method === 'string' ? m.method.slice(0, 40) : '';
    // The NAMES of the login parameters / reply fields (never their values): shows which flags a wake-up login sends.
    const keys = (o: unknown) => (o && typeof o === 'object' ? Object.keys(o as object).slice(0, 14).map((k) => k.slice(0, 24)).join(',') : '');
    const shape = method === 'login' ? `params:${keys(m.params)} vars:${keys(m.params?.userVariables)}` : m?.result && typeof m.result === 'object' ? `result:${keys(m.result)}` : undefined;
    return { method, id: m?.id !== undefined ? String(m.id).slice(0, 8) : '', verdict, ...(shape ? { shape } : {}) };
  } catch { return { method: '', id: '', verdict: '' }; }
}

export function installSocketTrace(g: any = globalThis, note: (s: string) => void = (s) => ambientStep(s), now: () => number = Date.now): boolean {
  const Orig = g?.WebSocket;
  if (installed || typeof Orig !== 'function') return false;
  installed = true;
  let seq = 0;
  class TracedSocket extends Orig {
    constructor(...args: unknown[]) {
      super(...(args as [string]));
      const n = ++seq;
      const host = hostOf(args[0]);
      const t0 = now();
      let lines = 0;
      const log = (s: string) => { if (lines++ < MAX_LINES_PER_SOCKET) note(`ws#${n} ${host} +${now() - t0}ms ${s}`); };
      log('opening');
      const on = (this as any).addEventListener?.bind(this);
      on?.('open', () => log('open'));
      on?.('error', () => log('error'));
      on?.('close', (e: any) => log(`closed code=${String(e?.code ?? '?')}${e?.reason ? ` reason=${String(e.reason).slice(0, 60)}` : ''}`));
      on?.('message', (e: any) => {
        const f = frameInfo(e?.data);
        if (f.method === 'telnyx_rtc.ping' || f.method === 'telnyx_rtc.pong') return;
        log(`<- ${f.method || (f.id ? `reply ${f.id}` : 'frame')}${f.verdict ? ` ${f.verdict}` : ''}${f.shape ? ` ${f.shape}` : ''}`);
      });
      const send = (this as any).send?.bind(this);
      if (send) (this as any).send = (data: unknown) => { const f = frameInfo(data); if (f.method !== 'telnyx_rtc.ping' && f.method !== 'telnyx_rtc.pong') log(`-> ${f.method || 'frame'}${f.shape ? ` ${f.shape}` : ''}`); return send(data); };
    }
  }
  try { g.WebSocket = TracedSocket; return true; } catch { installed = false; return false; }
}

/** For tests. */
export const resetSocketTraceForTests = () => { installed = false; };
