import type {
  CallingCapability, ContactHit, EmailSendResult, EmailThread, EmailThreadSummary, LocationOption, ContactProfile, SenderNumber, StartedConversation, InboxFilter, Person, SmsTemplate, ThreadNote, ConversationDetail, ConversationSummary, LoginResult, Me, RealtimeConfig, Scope, SendResult, TwoFactorChallenge, TwoFactorMethod,
} from './types';

/**
 * Placing a call and accepting a call request both set the call up with the provider BEFORE answering (the server's own provider request can take
 * up to 20 s), so they get a longer bound than reads. A timeout is still not treated as failure by the caller: it reconciles first.
 */
const CALL_SETUP_TIMEOUT_MS = 35_000;

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    /** Server says a deliberate Retry is meaningful (a failed message that was recorded). */
    public retryable: boolean = false,
    public sendUid: string | null = null,
    /** Fresh availability the server attaches when a booking lost its slot (409 slot_unavailable). */
    public slots: SlotDay | null = null,
    /** Field-by-field validation messages (a snippet's shortcut, its text…). */
    public fields: Record<string, string[]> | null = null,
  ) {
    super(message);
  }
}

import type { AcceptedInvite, CallContext, CallInvite, LiveCall, PlaceTarget, VoiceSession } from './voice';
import type { CallNumber, CallRow } from './calls';
import type { Board, Deal, DealStatus, Pipeline } from './opportunities';
import type { Appointment, Availability, AvailabilityChange, BookingType, CalendarLocation, DayAvailability, SlotDay, TimeOffKind, Window } from './calendar';
import type { ConversationSnippet, SnippetFull, SnippetInput, SnippetRender, SnippetRow, SnippetVariableGroup } from './snippets';
import { normalizeRender } from './snippets';
import type { ActivityCategory, ActivityItem, Preferences } from './activity';

export type DeviceInfo = { installation_id: string; platform: 'ios' | 'android'; name?: string; app_version?: string };

type Deps = {
  baseUrl: string;
  getToken: () => string | null;
  /** Called on any 401 from an authenticated call: the token is gone, so the session is over. */
  onUnauthorized: () => void;
  fetchImpl?: typeof fetch;
};

/** Thin typed client for /api/mobile/v1. Every call is bounded by a timeout; errors are ApiError. */
/** What to say when the server's reply isn't in our error format (a crash, a proxy page, a missing route). Never just "Request failed". */
export function fallbackMessage(status: number, serverMessage?: unknown): string {
  const text = typeof serverMessage === 'string' && serverMessage.trim() !== '' ? serverMessage.trim() : null;
  if (status >= 500) return `The server hit an error (HTTP ${status}). Try again; if it keeps happening, tell support.`;
  if (status === 404) return 'The server does not have this feature yet (HTTP 404). It may need updating.';
  if (status === 429) return 'Too many tries. Wait a minute and try again.';
  if (status === 413) return 'That file is too large to send (HTTP 413).';
  return text ? `${text} (HTTP ${status})` : `Request failed (HTTP ${status}).`;
}

export function createApi({ baseUrl, getToken, onUnauthorized, fetchImpl }: Deps) {
  const f = fetchImpl ?? fetch;

  async function call<T>(method: string, path: string, body?: unknown, auth = true, raw = false, timeoutMs = 20000): Promise<T> {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    const multipart = typeof FormData !== 'undefined' && body instanceof FormData;
    // multipart: let fetch set Content-Type (with its boundary).
    const headers: Record<string, string> = multipart ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' };
    const token = getToken();
    if (auth && token) headers.Authorization = `Bearer ${token}`;
    try {
      const res = await f(`${baseUrl}/api/mobile/v1/${path}`, {
        method, headers, body: body === undefined ? undefined : multipart ? (body as FormData) : JSON.stringify(body), signal: ctrl.signal,
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (res.status === 401 && auth) onUnauthorized();
        throw new ApiError(res.status, json?.error?.code ?? 'error', json?.error?.message ?? fallbackMessage(res.status, json?.message), json?.error?.retryable === true, json?.error?.send_uid ?? null, json?.error?.slots ?? null, json?.error?.fields ?? null);
      }
      return raw || json.data === undefined ? json : json.data;
    } catch (e) {
      if (e instanceof ApiError) throw e;
      throw new ApiError(0, 'network', 'Could not reach the server.');
    } finally {
      clearTimeout(timer);
    }
  }

  const base = (s: Scope) => `workspaces/${encodeURIComponent(s.workspaceUid)}/businesses/${encodeURIComponent(s.businessUid)}`;

  return {
    /** A two-factor account gets a TwoFactorChallenge instead of a token; finish it with verifyTwoFactor. */
    login: (email: string, password: string, device: DeviceInfo) =>
      call<LoginResult | TwoFactorChallenge>('POST', 'auth/login', { email, password, device }, false),
    /** Exchanges a Google ID token for a MotionGrove session (or a two-factor challenge); the server verifies the token itself. */
    loginWithGoogle: (id_token: string, device: DeviceInfo) =>
      call<LoginResult | TwoFactorChallenge>('POST', 'auth/google', { id_token, device }, false),
    verifyTwoFactor: (challenge: string, code: string, method: TwoFactorMethod = 'code') =>
      call<LoginResult>('POST', 'auth/two-factor', { challenge, code, method }, false),
    resendTwoFactor: (challenge: string) =>
      call<{ sent: boolean; expires_at: string }>('POST', 'auth/two-factor/resend', { challenge }, false),
    logout: () => call<{ signed_out: boolean }>('POST', 'auth/logout'),
    refresh: () => call<LoginResult>('POST', 'auth/refresh'),
    me: () => call<Me>('GET', 'businesses'),
    registerPush: (push_provider: 'expo' | 'fcm' | 'apns', push_token: string, app_version?: string) =>
      call<{ push_registered: boolean }>('PUT', 'devices/current', { push_provider, push_token, app_version }),
    /** Registers the phone's OS wake-up address (iOS PushKit VoIP / Android FCM) so a call can ring with the app closed. */
    registerCalls: (provider: 'apns_voip' | 'fcm', token: string, environment: 'debug' | 'production', business_uid: string) =>
      call<{ calls_registered: boolean }>('PUT', 'devices/current/calls', { provider, token, environment, business_uid }),
    unregisterCalls: () => call<{ calls_registered: boolean }>('DELETE', 'devices/current/calls'),
    unregisterPush: () => call<{ push_registered: boolean }>('DELETE', 'devices/current'),
    conversations: async (s: Scope, q: { filter?: InboxFilter; search?: string; page?: number; location?: string } = {}) => {
      const p = new URLSearchParams();
      if (q.filter) p.set('filter', q.filter);
      if (q.search) p.set('search', q.search);
      if (q.page) p.set('page', String(q.page));
      if (q.location) p.set('location', q.location);
      return call<{ data: ConversationSummary[]; meta: { page: number; next_page: number | null; total?: number } }>('GET', `${base(s)}/conversations?${p}`, undefined, true, true);
    },
    conversation: (s: Scope, uid: string, beforeId?: number) => call<ConversationDetail>('GET', `${base(s)}/conversations/${encodeURIComponent(uid)}${beforeId === undefined ? '' : `?before_id=${beforeId}`}`),
    markRead: (s: Scope, uid: string) => call<{ uid: string; unread: boolean }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/read`),
    /** `idempotencyKey` identifies ONE logical message: resending the same key can never produce a second SMS. */
    reply: (s: Scope, uid: string, body: string, idempotencyKey: string, media?: { uri: string; name: string; type: string } | null) => {
      const path = `${base(s)}/conversations/${encodeURIComponent(uid)}/reply`;
      if (!media) return call<SendResult>('POST', path, { body, idempotency_key: idempotencyKey });
      const form = new FormData();
      form.append('body', body);
      form.append('idempotency_key', idempotencyKey);
      // React Native's FormData takes a {uri,name,type} descriptor for a file part.
      form.append('media', media as unknown as Blob);
      return call<SendResult>('POST', path, form, true, false, 60000); // uploads get a longer bound
    },
    /** Reply to / forward one recorded email through the connected business sender. `sendToken` identifies ONE logical send. */
    emailReply: (s: Scope, messageUid: string, subject: string, body: string, sendToken: string) =>
      call<EmailSendResult>('POST', `${base(s)}/email/messages/${encodeURIComponent(messageUid)}/reply`, { subject, body, send_token: sendToken }),
    emailForward: (s: Scope, messageUid: string, contactUid: string, body: string, sendToken: string) =>
      call<EmailSendResult>('POST', `${base(s)}/email/messages/${encodeURIComponent(messageUid)}/forward`, { contact_uid: contactUid, body, send_token: sendToken }),
    retry: (s: Scope, uid: string, sendUid: string) =>
      call<SendResult>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/retry`, { send_uid: sendUid }),
    addNote: (s: Scope, uid: string, body: string) => call<{ note: ThreadNote }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/notes`, { body }),
    assign: (s: Scope, uid: string, userUid: string | null) =>
      call<{ uid: string; assigned_to: Person | null }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/assign`, { user_uid: userUid }),
    markUnread: (s: Scope, uid: string) => call<{ uid: string; unread: boolean }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/unread`),
    setClosed: (s: Scope, uid: string, closed: boolean) =>
      call<{ uid: string; closed: boolean }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/${closed ? 'close' : 'reopen'}`),
    team: (s: Scope) => call<Person[]>('GET', `${base(s)}/team`),
    // Email & SMS snippets: the same records the website uses.
    snippets: (s: Scope, o: { channel?: 'sms' | 'email'; q?: string } = {}) => call<{ snippets: SnippetRow[]; variables: SnippetVariableGroup[] }>('GET', `${base(s)}/snippets?${new URLSearchParams({ ...(o.channel ? { channel: o.channel } : {}), ...(o.q ? { q: o.q } : {}) }).toString()}`),
    snippet: (s: Scope, uid: string) => call<{ snippet: SnippetFull; variables: SnippetVariableGroup[] }>('GET', `${base(s)}/snippets/${encodeURIComponent(uid)}`),
    createSnippet: (s: Scope, body: SnippetInput) => call<{ snippet: SnippetFull }>('POST', `${base(s)}/snippets`, body).then((r) => r.snippet),
    updateSnippet: (s: Scope, uid: string, body: SnippetInput) => call<{ snippet: SnippetFull }>('PUT', `${base(s)}/snippets/${encodeURIComponent(uid)}`, body).then((r) => r.snippet),
    /** Snippets usable as a text in this conversation, each previewed for ITS contact (and the chosen booking). */
    conversationSnippets: (s: Scope, uid: string, o: { q?: string; booking?: string } = {}) =>
      call<{ contact_uid: string | null; snippets: ConversationSnippet[] }>('GET', `${base(s)}/conversations/${encodeURIComponent(uid)}/snippets?${new URLSearchParams({ ...(o.q ? { q: o.q } : {}), ...(o.booking ? { booking: o.booking } : {}) }).toString()}`)
        .then((r) => ({ ...r, snippets: r.snippets.map((x) => ({ ...x, preview: normalizeRender(x.preview) })) })),
    renderSnippet: (s: Scope, uid: string, snippetUid: string, booking?: string) =>
      call<{ snippet: { uid: string; name: string; shortcut: string }; contact_uid: string | null; render: SnippetRender }>('POST', `${base(s)}/conversations/${encodeURIComponent(uid)}/snippets/${encodeURIComponent(snippetUid)}/render`, booking ? { booking } : {})
        .then((r) => ({ ...r, render: normalizeRender(r.render) })),
    templates: (s: Scope, search?: string) => call<SmsTemplate[]>('GET', `${base(s)}/templates${search ? `?search=${encodeURIComponent(search)}` : ''}`),
    /** Saves a number as a contact of THIS business (never the phone's address book). A number already saved comes back as that contact. */
    createContact: (s: Scope, b: { phone: string; first_name?: string; last_name?: string; email?: string }) =>
      call<ContactHit & { duplicate?: boolean }>('POST', `${base(s)}/contacts`, b),
    searchContacts: (s: Scope, search: string) => call<ContactHit[]>('GET', `${base(s)}/contacts?search=${encodeURIComponent(search)}`),
    senders: (s: Scope) => call<SenderNumber[]>('GET', `${base(s)}/senders`),
    /** First text of a new conversation. `idempotencyKey` identifies ONE logical message exactly as for reply(). */
    startConversation: (s: Scope, b: { contact_uid?: string; phone?: string; from?: string; body: string }, idempotencyKey: string) =>
      call<StartedConversation>('POST', `${base(s)}/conversations`, { ...b, idempotency_key: idempotencyKey }),
    locations: (s: Scope) => call<LocationOption[]>('GET', `${base(s)}/locations`),
    emailThreads: (s: Scope, q: { filter?: 'all' | 'unread'; search?: string; page?: number } = {}) => {
      const p = new URLSearchParams();
      if (q.filter) p.set('filter', q.filter);
      if (q.search) p.set('search', q.search);
      if (q.page) p.set('page', String(q.page));
      return call<{ data: EmailThreadSummary[]; meta: { page: number; next_page: number | null; total?: number } }>('GET', `${base(s)}/email/threads?${p}`, undefined, true, true);
    },
    emailThread: (s: Scope, key: string) => call<EmailThread>('GET', `${base(s)}/email/threads/${encodeURIComponent(key)}`),
    emailThreadAction: (s: Scope, key: string, action: 'unread' | 'archive') =>
      call<{ key: string; action: string }>('POST', `${base(s)}/email/threads/${encodeURIComponent(key)}/${action}`),
    activity: (s: Scope, category?: ActivityCategory) =>
      call<{ data: ActivityItem[]; meta: { unread: number } }>('GET', `${base(s)}/activity${category ? `?category=${category}` : ''}`, undefined, true, true),
    markActivityRead: (s: Scope, b: { key: string } | { all: true }) => call<{ ok: boolean }>('POST', `${base(s)}/activity/read`, b),
    notificationPreferences: (s: Scope) => call<{ preferences: Preferences }>('GET', `${base(s)}/notification-preferences`),
    updateNotificationPreferences: (s: Scope, preferences: Partial<Preferences>) =>
      call<{ preferences: Preferences }>('PUT', `${base(s)}/notification-preferences`, { preferences }),
    calendarLocations: (s: Scope) => call<{ timezone: string; locations: CalendarLocation[] }>('GET', `${base(s)}/calendar/locations`),
    appointments: (s: Scope, from: string, to: string) =>
      call<{ data: Appointment[]; meta: { timezone: string } }>('GET', `${base(s)}/calendar/appointments?from=${from}&to=${to}`, undefined, true, true),
    appointment: (s: Scope, locationUid: string, uid: string) => call<Appointment>('GET', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments/${encodeURIComponent(uid)}`),
    bookingTypes: (s: Scope, locationUid: string) => call<BookingType[]>('GET', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/booking-types`),
    /** A contact created just for a meeting. A number that already exists at this location returns that same contact. */
    createBookableContact: (s: Scope, locationUid: string, b: { name: string; phone: string; email?: string }) =>
      call<ContactHit>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/contacts`, b),
    bookableContacts: (s: Scope, locationUid: string, search: string) =>
      call<ContactHit[]>('GET', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/contacts?search=${encodeURIComponent(search)}`),
    slots: (s: Scope, locationUid: string, bookingTypeUid: string, date: string) =>
      call<SlotDay>('GET', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/slots?booking_type_uid=${encodeURIComponent(bookingTypeUid)}&date=${date}`),
    bookAppointment: (s: Scope, locationUid: string, b: { booking_type_uid?: string; contact_uid: string; date: string; time: string; title?: string; notes?: string; address?: string; duration_minutes?: number }) =>
      call<Appointment>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments`, b),
    rescheduleAppointment: (s: Scope, locationUid: string, uid: string, b: { date: string; time: string }) =>
      call<Appointment>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments/${encodeURIComponent(uid)}/reschedule`, b),
    cancelAppointment: (s: Scope, locationUid: string, uid: string, reason?: string) =>
      call<Appointment>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments/${encodeURIComponent(uid)}/cancel`, { reason }),
    completeAppointment: (s: Scope, locationUid: string, uid: string) =>
      call<Appointment>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments/${encodeURIComponent(uid)}/complete`, {}),
    noShowAppointment: (s: Scope, locationUid: string, uid: string) =>
      call<Appointment>('POST', `${base(s)}/calendar/locations/${encodeURIComponent(locationUid)}/appointments/${encodeURIComponent(uid)}/no-show`, {}),
    availability: (s: Scope) => call<Availability>('GET', `${base(s)}/calendar/availability`),
    availabilityDays: (s: Scope, from: string, to: string) => call<{ data: DayAvailability[]; meta: { timezone: string } }>('GET', `${base(s)}/calendar/availability/days?from=${from}&to=${to}`, undefined, true, true).then((r) => r.data),
    setWeek: (s: Scope, week: Record<string, Window[]>) => call<Availability>('PUT', `${base(s)}/calendar/availability/week`, { week }),
    setDayHours: (s: Scope, date: string, windows: Window[], note?: string) =>
      call<{ date: string; windows: Window[]; bookings_outside: number }>('PUT', `${base(s)}/calendar/availability/days/${date}`, { windows, ...(note ? { note } : {}) }),
    resetDayHours: (s: Scope, date: string) => call<{ date: string }>('DELETE', `${base(s)}/calendar/availability/days/${date}`),
    addTimeOff: (s: Scope, b: { kind: TimeOffKind; start_date: string; end_date?: string; start_time?: string; end_time?: string; note?: string; repeat_weeks?: number }) =>
      call<AvailabilityChange & { existing_bookings: number }>('POST', `${base(s)}/calendar/availability/time-off`, b),
    removeTimeOff: (s: Scope, id: string) => call<{ id: number }>('DELETE', `${base(s)}/calendar/availability/time-off/${encodeURIComponent(id)}`),
    pipelines: (s: Scope) => call<Pipeline[]>('GET', `${base(s)}/opportunities/pipelines`),
    board: (s: Scope, pipelineUid: string | undefined, status: DealStatus | 'all', q: string) =>
      call<Board>('GET', `${base(s)}/opportunities?status=${status}${pipelineUid ? `&pipeline=${encodeURIComponent(pipelineUid)}` : ''}${q ? `&q=${encodeURIComponent(q)}` : ''}`),
    deal: (s: Scope, uid: string) => call<Deal>('GET', `${base(s)}/opportunities/${encodeURIComponent(uid)}`),
    createDeal: (s: Scope, b: { title: string; contact_uid: string; pipeline_uid: string; stage_uid?: string; value?: string }) => call<Deal>('POST', `${base(s)}/opportunities`, b),
    updateDeal: (s: Scope, uid: string, b: { title: string; value?: string }) => call<Deal>('POST', `${base(s)}/opportunities/${encodeURIComponent(uid)}`, b),
    moveDeal: (s: Scope, uid: string, stageUid: string, fromStageUid?: string) => call<Deal>('POST', `${base(s)}/opportunities/${encodeURIComponent(uid)}/move`, { stage_uid: stageUid, from_stage_uid: fromStageUid }),
    dealAction: (s: Scope, uid: string, action: 'won' | 'lost' | 'reopen', reason?: string) => call<Deal>('POST', `${base(s)}/opportunities/${encodeURIComponent(uid)}/${action}`, reason ? { reason } : {}),
    callHistory: (s: Scope) => call<CallRow[]>('GET', `${base(s)}/calls`),
    callNumbers: (s: Scope) => call<CallNumber[]>('GET', `${base(s)}/calls/numbers`),
    callSession: (s: Scope) => call<VoiceSession>('POST', `${base(s)}/calls/session`, {}),
    callPresence: (s: Scope, sessionId: string) => call<{ available: boolean }>('POST', `${base(s)}/calls/presence`, { session_id: sessionId }),
    callContext: (s: Scope, contactUid: string) => call<CallContext>('GET', `${base(s)}/calls/context?contact_uid=${encodeURIComponent(contactUid)}`),
    addCallNote: (s: Scope, contactUid: string, body: string, token: string) => call<CallContext>('POST', `${base(s)}/calls/context/notes`, { contact_uid: contactUid, body, token }),
    callInvites: (s: Scope) => call<CallInvite[]>('GET', `${base(s)}/calls/invites`),
    callInvite: (s: Scope, uid: string) => call<CallInvite>('GET', `${base(s)}/calls/invites/${encodeURIComponent(uid)}`),
    acceptInvite: (s: Scope, uid: string) => call<AcceptedInvite>('POST', `${base(s)}/calls/invites/${encodeURIComponent(uid)}/accept`, {}, true, false, CALL_SETUP_TIMEOUT_MS),
    declineInvite: (s: Scope, uid: string) => call<CallInvite>('POST', `${base(s)}/calls/invites/${encodeURIComponent(uid)}/decline`, {}),
    callsIncoming: (s: Scope) => call<LiveCall[]>('GET', `${base(s)}/calls/incoming`),
    callDetail: (s: Scope, uid: string) => call<LiveCall>('GET', `${base(s)}/calls/${encodeURIComponent(uid)}`),
    placeCall: (s: Scope, target: PlaceTarget, idempotencyKey: string, from?: string) =>
      call<LiveCall>('POST', `${base(s)}/calls`, { ...target, idempotency_key: idempotencyKey, ...(from ? { from } : {}) }, true, false, CALL_SETUP_TIMEOUT_MS),
    answerCall: (s: Scope, uid: string) => call<LiveCall>('POST', `${base(s)}/calls/${encodeURIComponent(uid)}/answer`, {}),
    declineCall: (s: Scope, uid: string) => call<LiveCall>('POST', `${base(s)}/calls/${encodeURIComponent(uid)}/decline`, {}),
    hangupCall: (s: Scope, uid: string) => call<LiveCall>('POST', `${base(s)}/calls/${encodeURIComponent(uid)}/hangup`, {}),
    realtimeConfig: () => call<RealtimeConfig>('GET', 'realtime/config'),
    /** Pusher-protocol channel authorization for a mobile token. Resolves to the signed auth payload. */
    broadcastAuth: (socketId: string, channelName: string) =>
      call<{ auth: string; channel_data?: string }>('POST', 'broadcasting/auth', { socket_id: socketId, channel_name: channelName }, true, true),
    contact: (s: Scope, uid: string) => call<ContactProfile>('GET', `${base(s)}/contacts/${encodeURIComponent(uid)}`),
    callingCapability: (s: Scope) => call<CallingCapability>('GET', `${base(s)}/calls/capability`),
  };
}
export type Api = ReturnType<typeof createApi>;
