/**
 * The seam between the app and the native WebRTC client. The real implementation (telnyxClient.ts) wraps Telnyx's React Native SDK;
 * tests inject a fake with the same shape. Everything the app decides (when to answer, when to dial, what to show) lives in
 * CallManager and is driven by these few events, so it can be proved without audio hardware.
 */
export type LegState = 'ringing' | 'connecting' | 'active' | 'ended';

export interface VoiceLeg {
  /** Provider id of this audio leg (diagnostics only). */
  readonly id: string;
  readonly direction: 'inbound' | 'outbound';
  readonly state: LegState;
  answer(): Promise<void>;
  hangup(): void;
  setMuted(muted: boolean): void;
  sendDtmf(digits: string): Promise<void>;
  onState(cb: (state: LegState) => void): () => void;
}

export interface VoiceClient {
  /** Signs in with the server-issued short-lived login token. Rejects if the provider refuses it. */
  connect(loginToken: string): Promise<void>;
  disconnect(): void;
  /** A leg is ringing on this phone (the server rang it: an inbound call, or the staff-first leg of a call this person placed). */
  onIncomingLeg(cb: (leg: VoiceLeg) => void): () => void;
  onError(cb: (message: string) => void): () => void;
}

export type VoiceClientFactory = () => VoiceClient;
