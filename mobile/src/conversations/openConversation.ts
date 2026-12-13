import type { Api } from '../api/client';
import type { Scope } from '../api/types';

const digits = (v: string | null | undefined) => (v ?? '').replace(/\D/g, '');

type Nav = { navigate: (route: 'ConversationDetail' | 'NewConversation', params: any) => void };

/**
 * The text conversation with this exact contact. Finds the existing SMS thread by phone number (exact digits, never a lookalike);
 * with none yet, opens the new-message screen for that number so the first text starts the thread.
 */
export async function openConversationWith(api: Api, scope: Scope, nav: Nav, who: { name: string | null; phone: string }): Promise<void> {
  const want = digits(who.phone);
  try {
    // Open and closed threads are listed separately; the customer's history is in whichever one holds it.
    const lists = await Promise.all((['all', 'closed'] as const).map((filter) => api.conversations(scope, { search: want, filter })));
    const hit = lists.flatMap((r) => r.data).find((c) => (c.channel ?? 'sms') === 'sms' && digits(c.phone) === want);
    if (hit) { nav.navigate('ConversationDetail', { uid: hit.uid, title: hit.display_name ?? hit.phone ?? who.name ?? who.phone }); return; }
  } catch { /* fall through: opening a new message is still correct */ }
  nav.navigate('NewConversation', { phone: who.phone });
}
