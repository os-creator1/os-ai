export type VoiceSession = { login_token: string; expires_in: number; session_id: string };
export type LiveCall = {
  id: string; direction: 'inbound' | 'outbound'; status: string; ui_state: 'connecting' | 'ringing' | 'connected' | 'ended' | 'failed';
  channel: string | null; outcome: string | null; failure_code: string | null; answered_at: string | null; ended_at: string | null; duration_seconds: number | null;
  contact: { uid: string; name: string | null; phone: string } | null; caller: string | null;
};
export type PlaceTarget = { contact_uid: string } | { conversation_uid: string };
