import type { VoiceClientFactory } from '../voiceClient';

/** The native call screen (iOS CallKit, Android Telecom ConnectionService) behind one seam, so the logic can be proved without a phone. */
export type EndReason = 'failed' | 'remote_ended' | 'unanswered' | 'answered_elsewhere' | 'declined_elsewhere';

export interface NativeCallUi {
  displayIncoming(uuid: string, handle: string, displayName: string): void;
  /** `info` carries the parts of displayName separately (contact name, receiving Business) for call screens that lay them out themselves. */
  updateDisplay(uuid: string, handle: string, displayName: string, info?: { name: string; business: string | null }): void;
  /** Dismisses the call screen. Safe to call twice. */
  end(uuid: string, reason: EndReason): void;
  setCallConnected(uuid: string): void;
  onAnswer(cb: (uuid: string) => void): () => void;
  onEnd(cb: (uuid: string) => void): () => void;
  onMute(cb: (uuid: string, muted: boolean) => void): () => void;
  onAudioSession(cb: (active: boolean) => void): () => void;
}

export type NativeCtx = { token: string; workspaceUid: string; businessUid: string; businessName: string | null };

/** The slice of the API the native layer uses. Every call is authorized server-side again: nothing is trusted from the push. */
export interface NativeApi {
  callSession(): Promise<{ login_token: string }>;
  callsIncoming(): Promise<Array<{ id: string; contact: { name: string | null; phone: string } | null; caller: string | null }>>;
  answerCall(uid: string): Promise<unknown>;
  declineCall(uid: string): Promise<unknown>;
  hangupCall(uid: string): Promise<unknown>;
  callDetail(uid: string): Promise<{ ui_state: 'connecting' | 'ringing' | 'connected' | 'ended' | 'failed' }>;
}

export type NativeDeps = {
  ui: NativeCallUi;
  loadContext(): Promise<NativeCtx | null>;
  createApi(ctx: NativeCtx): NativeApi;
  createClient: VoiceClientFactory;
  pushToken(): string | null;
  ensureMic(): Promise<boolean>;
  setTimeout: (fn: () => void, ms: number) => unknown;
  clearTimeout: (h: unknown) => void;
  setInterval: (fn: () => void, ms: number) => unknown;
  clearInterval: (h: unknown) => void;
  /** Test-build diagnostics: one sanitized step per call lifecycle event, stored under THAT call's trace id and the SDK client it concerns. */
  trace?: (callTraceId: string, step: string, clientId?: string) => void;
  /** Removes the visible notification(s) of a finished call (its uid, or null when it was never verified). Resolves to how many were removed. */
  cleanup?: (callUid: string | null) => Promise<number>;
};

/** What a PushKit / FCM wake-up carries that we trust: only an id to key the OS call screen, and the number for the first paint. */
export type WakePayload = { uuid: string; number: string | null; name: string | null; raw: unknown; /** Started by the app itself because an invitation arrived on the open line with no wake-up push: adopt that invitation at once. */ orphan?: boolean };
