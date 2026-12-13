/** Email & SMS snippets (shared with the website: the same business-scoped records and rules). */

export type SnippetRow = { uid: string; name: string; shortcut: string; sms: boolean; email: boolean; draft: boolean; preview: string };
export type SnippetFull = SnippetRow & {
  sms_body: string | null; email_subject: string | null; email_body: string | null; first_name_fallback: string | null; version: number;
};
export type SnippetVariable = { key: string; token: string; label: string };
export type SnippetVariableGroup = { group: string; title: string; fields: SnippetVariable[] };

/** One run of a rendered text: plain, a filled-in value, or a value nobody could fill. */
export type SnippetSegment = { t: string; v: string; token?: string; fallback?: boolean };
export type SnippetUnresolved = { token: string; label: string; reason: 'missing' | 'ambiguous' | 'unknown' };
export type SnippetBooking = { uid: string; label: string; location_uid?: string | null };
export type SnippetRender = {
  text: string;
  segments: SnippetSegment[];
  /** token key (no braces) => the value that was filled. */
  filled: Record<string, string>;
  unresolved: SnippetUnresolved[];
  complete: boolean;
  booking_status: string;
  booking: SnippetBooking | null;
  bookings: SnippetBooking[];
};
export type ConversationSnippet = { uid: string; name: string; shortcut: string; preview: SnippetRender };
export type SnippetInput = {
  name: string; shortcut: string; sms_enabled: boolean; email_enabled: boolean;
  sms_body: string | null; email_subject: string | null; email_body: string | null; first_name_fallback: string | null;
};

/** PHP encodes an empty map as []; every render read goes through here. */
export function normalizeRender(r: SnippetRender): SnippetRender {
  return { ...r, segments: r.segments ?? [], unresolved: r.unresolved ?? [], bookings: r.bookings ?? [], filled: Array.isArray(r.filled) || !r.filled ? {} : r.filled };
}
