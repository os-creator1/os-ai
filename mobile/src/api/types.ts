export type Business = {
  workspace_uid: string;
  workspace_name: string;
  business_uid: string;
  name: string;
  /** calendar / opportunities / calls are absent on older servers: treat missing as unavailable. */
  features: { conversations: boolean; contacts: boolean; calendar?: boolean; opportunities?: boolean; calls?: boolean };
};
export type Me = { user: { uid: string; name: string; email: string }; businesses: Business[] };
export type LoginResult = { token: string; token_type: 'Bearer'; expires_at: string; user: Me['user'] };
/** A correct password for a two-factor account: no token yet, only a short-lived, single-use challenge. */
export type TwoFactorChallenge = { two_factor_required: true; challenge: string; expires_at: string; methods: TwoFactorMethod[] };
export type TwoFactorMethod = 'code' | 'backup_code';
export type Direction = 'inbound' | 'outbound';
export type ConversationSummary = {
  uid: string;
  display_name: string | null;
  phone: string | null;
  unread: boolean;
  pinned: boolean;
  /** Older servers omit these three; treat missing as sms / open. */
  channel?: 'sms' | 'email';
  closed?: boolean;
  last_message: { direction: Direction; preview: string; at: string | null } | null;
  updated_at: string | null;
};
export type SendStatus = 'sending' | 'sent' | 'delivered' | 'failed' | 'delivery_failed' | 'ambiguous';
export type Message = {
  id: number;
  direction: Direction;
  type: string;
  body: string | null;
  media_url: string | null;
  send_uid: string | null;
  /** Delivery state of a tracked outgoing message; null for inbound or untracked messages. */
  status: SendStatus | null;
  failure_reason: string | null;
  status_message: string | null;
  retryable: boolean;
  created_at: string;
};
export type SendResult = { message: Partial<Message> & { send_uid: string; status: SendStatus } };
export type Person = { uid: string; name: string };
/** A private team note, or an assignment / open-close event. Never a message: it is not sent to anyone. */
export type ThreadNote = { id: number; uid: string; kind: 'note' | 'assignment' | 'status'; body: string; author: string | null; created_at: string };
export type ConversationDetail = {
  conversation: ConversationSummary; contact_uid: string | null; messages: Message[]; has_more: boolean;
  notes?: ThreadNote[]; assigned_to?: Person | null; closed?: boolean;
};
export type SmsTemplate = { uid: string; name: string; body: string };
export type InboxFilter = 'all' | 'unread' | 'read' | 'assigned' | 'closed';
export type ContactProfile = {
  uid: string;
  display_name: string | null;
  phone: string;
  email: string | null;
  subscribed: boolean;
  fields: { tag: string; label: string; value: string | null }[];
  custom?: { key: string; label: string; type: string; value: string | null }[];
  created_at: string | null;
};
export type CallingCapability = { available: boolean; reason: string | null; phase: string };
export type Scope = { workspaceUid: string; businessUid: string };

export type RealtimeConfig = {
  enabled: boolean;
  provider: 'pusher';
  key: string | null;
  cluster: string | null;
  host: string | null;
  port: number | null;
  tls: boolean;
};
/** Content-free change notice. The app re-reads through the API; it never trusts these fields for anything but "what to refetch". */
export type ChangeType = 'received' | 'outbound' | 'status' | 'read';
export type ConversationChange = { type: ChangeType; business_uid: string; conversation_uid: string };

export type ContactHit = { uid: string; name: string | null; phone: string };
export type SenderNumber = { number: string; label: string; primary: boolean; kind?: 'managed' | 'byo' };
export type StartedConversation = { conversation_uid: string; send_uid: string; status: SendStatus };

export type EmailThreadSummary = { key: string; subject: string; counterpart: string; preview: string; direction: Direction; count: number; unread: boolean; at: string };
export type EmailMessage = { uid: string; direction: Direction; from_name: string | null; from_email: string | null; to_email: string | null; body: string; status: string | null; at: string };
export type EmailThread = { key: string; subject: string; messages: EmailMessage[]; contact_uid: string | null };
export type LocationOption = { uid: string; name: string };

export type EmailSendResult = { uid: string; status: 'accepted' | 'sending'; message: string };
