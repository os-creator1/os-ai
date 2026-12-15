import type { LegState, VoiceClient, VoiceLeg } from './voiceClient';

/**
 * Telnyx's React Native WebRTC SDK behind the VoiceClient seam. Required lazily so Jest and the web preview never load the native
 * WebRTC module. Only a short-lived login token is ever passed to it: no SIP password, API key or provider credential is on the phone.
 */
function mapState(s: string): LegState {
  switch (s) {
    case 'active': case 'held': return 'active';
    case 'connecting': return 'connecting';
    case 'ended': case 'dropped': return 'ended';
    default: return 'ringing'; // new, ringing
  }
}

function wrap(call: any): VoiceLeg {
  const listeners = new Set<(s: LegState) => void>();
  const onState = (_c: unknown, state: string) => listeners.forEach((l) => l(mapState(state)));
  call.on('telnyx.call.state', onState);
  return {
    get id() { return String(call.callId); },
    get direction() { return call.direction === 'outbound' ? 'outbound' as const : 'inbound' as const; },
    get state() { return mapState(call.state); },
    answer: () => Promise.resolve(call.answer()),
    hangup: () => { try { call.hangup(); } catch { /* already gone */ } },
    setMuted: (m) => { try { m ? call.mute() : call.unmute(); } catch { /* ignore */ } },
    sendDtmf: (d) => Promise.resolve(call.dtmf(d)),
    onState: (cb) => { listeners.add(cb); return () => { listeners.delete(cb); }; },
  };
}

export function createTelnyxClient(): VoiceClient {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const { TelnyxRTC } = require('@telnyx/react-native-voice-sdk');
  let rtc: any = null;
  const incoming = new Set<(leg: VoiceLeg) => void>();
  const errors = new Set<(m: string) => void>();
  let pendingPush: unknown = null;
  let closeDelay = 0;

  return {
    processPush(payload: unknown) { pendingPush = payload; },
    disablePush() { try { rtc?.disablePushNotification?.(); closeDelay = 600; } catch { /* ignore */ } },
    async connect(loginToken: string, opts?: { pushToken?: string | null }) {
      rtc?.disconnect?.();
      // The wake-up address is passed to Telnyx at login: that is what lets Telnyx push this phone when a call is dialled to it.
      rtc = new TelnyxRTC({ login_token: loginToken, ...(opts?.pushToken ? { pushNotificationDeviceToken: opts.pushToken, pushWhenActive: true } : {}) });
      if (pendingPush) { rtc.processVoIPNotification?.(pendingPush); pendingPush = null; }
      rtc.on('telnyx.call.incoming', (call: any) => { const leg = wrap(call); incoming.forEach((cb) => cb(leg)); });
      rtc.on('telnyx.client.error', (e: unknown) => errors.forEach((cb) => cb(e instanceof Error ? e.message : 'Calling connection error')));
      await new Promise<void>((resolve, reject) => {
        const t = setTimeout(() => reject(new Error('Calling did not connect in time.')), 15000);
        rtc.on('telnyx.client.ready', () => { clearTimeout(t); resolve(); });
        rtc.on('telnyx.client.error', (e: unknown) => { clearTimeout(t); reject(e instanceof Error ? e : new Error('Calling sign-in was refused.')); });
        // connect() rejects when the provider refuses the login (e.g. an expired or invalid token): surface that reason now instead of
        // letting it become an unhandled rejection and a silent 15-second "did not connect in time".
        Promise.resolve(rtc.connect()).catch((e: unknown) => { clearTimeout(t); reject(e instanceof Error ? e : new Error('Calling sign-in was refused.')); });
      });
    },
    isConnected() { try { return rtc ? rtc.connected !== false : false; } catch { return false; } },
    disconnect() {
      const r = rtc; rtc = null;
      // Give a just-sent "stop waking this phone" frame time to leave before the socket closes.
      const close = () => { try { r?.disconnect(); } catch { /* ignore */ } };
      if (closeDelay > 0) { const t = setTimeout(close, closeDelay); (t as { unref?: () => void }).unref?.(); closeDelay = 0; } else close();
    },
    onIncomingLeg(cb) { incoming.add(cb); return () => { incoming.delete(cb); }; },
    onError(cb) { errors.add(cb); return () => { errors.delete(cb); }; },
  };
}
