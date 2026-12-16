import { AppState } from 'react-native';
import { ambientStep } from './callTrace';

/**
 * One-tap test of every stage an answered call depends on, run while the app is in the background (the condition a closed-app call is
 * answered in). No call, no Telnyx, no customer: it uses a throwaway local peer connection and the microphone. Each stage writes its own
 * result line, so a single run replaces a round of "one more log line" builds. A stage that never finishes simply has no result line.
 */
const lines: string[] = [];
export const selfTestLines = (): string[] => lines.slice();
const add = (s: string) => { lines.push(s); ambientStep(`self-test: ${s}`); };

const lazy = <T,>(f: () => T): T | null => { try { return f(); } catch { return null; } };

export async function runBackgroundSelfTest(delayMs = 12_000): Promise<void> {
  lines.length = 0;
  add(`armed: press Home now, results appear in ${Math.round(delayMs / 1000)}s`);
  await new Promise<void>((r) => setTimeout(r, delayMs));
  add(`started, app state: ${AppState.currentState}`);

  // 1. timers (what the SDK's ICE wait and every deadline depend on)
  const t0 = Date.now();
  add('timer: waiting 2000ms');
  setTimeout(() => add(`timer: fired after ${Date.now() - t0}ms`), 2000);

  // 2. microphone capture
  const webrtc = lazy(() => require('react-native-webrtc'));
  if (!webrtc) { add('webrtc module missing'); return; }
  let stream: any = null;
  const m0 = Date.now();
  try {
    stream = await webrtc.mediaDevices.getUserMedia({ audio: true, video: false });
    add(`microphone: ok after ${Date.now() - m0}ms (${stream.getAudioTracks?.().length ?? 0} track)`);
  } catch (e) { add(`microphone: FAILED ${e instanceof Error ? e.message.slice(0, 50) : 'error'} after ${Date.now() - m0}ms`); }

  // 3. peer connection + ICE gathering, event driven (no timers involved)
  try {
    const pc = new webrtc.RTCPeerConnection({ iceServers: [{ urls: 'stun:stun.l.google.com:19302' }, { urls: 'stun:stun.telnyx.com:3478' }] });
    const i0 = Date.now();
    const counts: Record<string, number> = {};
    let first = true;
    pc.addEventListener('icecandidate', (ev: any) => {
      const c: string | undefined = ev?.candidate?.candidate;
      if (!c) { add(`ice: end of candidates after ${Date.now() - i0}ms`); return; }
      const type = /typ (\w+)/.exec(c)?.[1] ?? 'unknown';
      counts[type] = (counts[type] ?? 0) + 1;
      if (first) { first = false; add(`ice: first candidate (${type}) after ${Date.now() - i0}ms`); }
    });
    pc.addEventListener('icegatheringstatechange', () => {
      if (pc.iceGatheringState === 'complete') {
        add(`ice: gathering complete after ${Date.now() - i0}ms: ${Object.entries(counts).map(([k, v]) => `${k} ${v}`).join(', ') || 'no candidates'}`);
        try { stream?.getTracks?.().forEach((t: any) => t.stop()); pc.close(); } catch { /* ignore */ }
        add('done');
      }
    });
    if (stream) stream.getTracks().forEach((t: any) => pc.addTrack(t, stream)); else pc.addTransceiver('audio');
    const offer = await pc.createOffer({});
    await pc.setLocalDescription(offer);
    add(`ice: gathering started (${Date.now() - i0}ms), waiting for candidates`);
  } catch (e) { add(`peer connection: FAILED ${e instanceof Error ? e.message.slice(0, 50) : 'error'}`); }
}
