export type TargetKind = 'message' | 'appointment' | 'opportunity' | 'contact' | 'activity' | 'call' | 'call_invite';
/**
 * What a push tap is allowed to carry: a record kind and opaque uids. Anything else is ignored. `conversationUid` is kept for
 * message taps (its original meaning); `uid` is the record's uid for every kind.
 */
export type NotificationTarget = { businessUid: string; kind: TargetKind; uid: string; conversationUid: string; locationUid?: string };

const UID = /^[A-Za-z0-9-]{8,64}$/;

export function parseNotificationTarget(data: unknown): NotificationTarget | null {
  if (!data || typeof data !== 'object') return null;
  const d = data as Record<string, unknown>;
  const kinds: TargetKind[] = ['message', 'appointment', 'opportunity', 'contact', 'activity', 'call', 'call_invite'];
  if (d.v !== 1 || typeof d.t !== 'string' || !kinds.includes(d.t as TargetKind)) return null;
  if (typeof d.b !== 'string' || typeof d.c !== 'string' || !UID.test(d.b) || !UID.test(d.c)) return null;
  if (d.l !== undefined && (typeof d.l !== 'string' || !UID.test(d.l))) return null;
  return { businessUid: d.b, kind: d.t as TargetKind, uid: d.c, conversationUid: d.c, ...(typeof d.l === 'string' ? { locationUid: d.l } : {}) };
}

/** The conversation currently on screen, so a foreground push for it is not shown on top of it. */
let active: string | null = null;
export const setActiveConversation = (uid: string | null) => { active = uid; };
export const isActiveConversation = (uid: string | null) => uid !== null && active === uid;
