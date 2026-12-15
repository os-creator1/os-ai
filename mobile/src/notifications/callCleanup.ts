/**
 * Removes the visible "Incoming call" notification(s) of a call that is over (answered, declined, missed, failed, answered elsewhere,
 * sign-out). Only notifications the server sent FOR CALLS are touched (data.t === 'call' | 'call_invite'): a message, appointment or any
 * other notification is never cleared. With a known call uid only that call's notifications go; with none known, every presented call alert
 * does (a call alert means nothing once its call is over).
 */
export type PresentedLike = { request: { identifier: string; content: { data?: Record<string, unknown> | null } } };

export function selectCallNotifications(presented: PresentedLike[], callUid: string | null): string[] {
  return presented
    .filter((n) => {
      const d = n.request.content.data ?? {};
      if (d.t !== 'call' && d.t !== 'call_invite') return false;
      return callUid === null || d.c === callUid;
    })
    .map((n) => n.request.identifier);
}

export async function dismissCallNotifications(callUid: string | null): Promise<number> {
  try {
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    const N = require('expo-notifications');
    const presented = (await N.getPresentedNotificationsAsync()) as PresentedLike[];
    const ids = selectCallNotifications(presented ?? [], callUid);
    await Promise.all(ids.map((id) => N.dismissNotificationAsync(id)));
    return ids.length;
  } catch {
    return 0; // notifications unavailable (web, tests): nothing to clean
  }
}
