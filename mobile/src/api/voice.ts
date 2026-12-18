export type VoiceSession = { login_token: string; expires_in: number; session_id: string };
export type LiveCall = {
  id: string; direction: 'inbound' | 'outbound'; status: string; ui_state: 'connecting' | 'ringing' | 'connected' | 'ended' | 'failed';
  channel: string | null; outcome: string | null; failure_code: string | null; hangup_cause?: string | null; answered_at: string | null; ended_at: string | null; duration_seconds: number | null;
  contact: { uid: string; name: string | null; phone: string } | null; caller: string | null;
};
export type PlaceTarget = { contact_uid: string } | { conversation_uid: string } | { number: string };

/** "Call me, then call the lead": a request for THIS person to take a call to a new lead. Nothing is dialled until they accept. */
export type CallInvite = {
  id: string; status: string; ui_state: 'ringing' | 'connecting' | 'calling_lead' | 'connected' | 'ended';
  expires_at: string; outcome: string | null; outcome_text: string | null;
  business: { uid: string; name: string };
  lead: { contact_uid: string | null; name: string | null; first_name: string | null };
  inquiry: { source: string; received_at: string | null };
  from_number: string | null; call_id: string | null; manual_callback: boolean;
};
export type AcceptedInvite = { invite: CallInvite; call: LiveCall };

/** What the person needs in front of them on a call: the contact's deal stage, event details and notes. */
export type CallNote = { uid: string; body: string; author: string | null; created_at: string | null };
export type CallContext = {
  contact_uid: string; deal_uid: string | null; stage: string | null; event_type: string | null; guests: string | null; event_date: string | null;
  notes_count: number; notes: CallNote[];
};
