import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { Api } from '../api/client';
import type { ConversationSnippet, SnippetBooking, SnippetRender } from '../api/snippets';
import type { Scope } from '../api/types';
import { fillToken, formatValue, insertAt, keyOf, replaceSlash, slashAt, tokensIn, type Slash } from './tokens';
import { useCursor } from './useCursor';

type Meta = { label: string; reason: 'missing' | 'ambiguous' | 'unknown' };

export type MissingInfo = { token: string; key: string; label: string; reason: Meta['reason']; amount: boolean };

/**
 * Snippets inside one conversation's SMS draft: the /shortcut being typed, inserting a snippet at the cursor, and what is still missing.
 *
 * Safety rules this hook keeps:
 *  - inserting never sends; the caller disables Send while ANY "{{variable}}" is left in the draft;
 *  - every async result is checked against a ticket and an `alive` flag, so a reply that arrives after the operator left this
 *    conversation (another contact) or picked a different booking is thrown away and never touches the draft;
 *  - typed text is only ever spliced, never replaced wholesale, so manual edits survive an insert, a fill and a booking choice.
 */
export function useSnippetDraft({ api, scope, uid, text, setText }: { api: Api; scope: Scope | null; uid: string; text: string; setText: (t: string) => void }) {
  const cursor = useCursor();
  const textRef = useRef(text);
  textRef.current = text;
  const alive = useRef(true);
  const renderTicket = useRef(0);
  const suggestTicket = useRef(0);
  const [bookingUid, setBookingUid] = useState<string | undefined>(undefined);
  const bookingRef = useRef<string | undefined>(undefined);
  const [fills, setFills] = useState<string[]>([]);
  const [meta, setMeta] = useState<Record<string, Meta>>({});
  const [bookings, setBookings] = useState<SnippetBooking[]>([]);
  const [booking, setBooking] = useState<SnippetBooking | null>(null);
  const used = useRef<string[]>([]); // every snippet that contributed text to this draft, in order
  const [suggestions, setSuggestions] = useState<ConversationSnippet[] | null>(null);
  const [slash, setSlash] = useState<Slash | null>(null);
  const [insertError, setInsertError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => { alive.current = true; return () => { alive.current = false; renderTicket.current++; suggestTicket.current++; }; }, []);

  // The "/dep" right before the cursor drives the suggestion list.
  const sel = cursor.sel;
  useEffect(() => {
    const s = sel.start === sel.end ? slashAt(text, sel.start) : null;
    setSlash(s);
    const mine = ++suggestTicket.current;
    if (!s || !scope) { setSuggestions(null); return; }
    const timer = setTimeout(() => {
      api.conversationSnippets(scope, uid, { q: s.query, booking: bookingRef.current })
        .then((r) => { if (alive.current && mine === suggestTicket.current) setSuggestions(r.snippets.slice(0, 5)); })
        .catch(() => { if (alive.current && mine === suggestTicket.current) setSuggestions(null); });
    }, 120);
    return () => clearTimeout(timer);
  }, [api, scope, uid, text, sel.start, sel.end]);

  const remember = useCallback((r: SnippetRender, snippetUid: string) => {
    if (!used.current.includes(snippetUid)) used.current.push(snippetUid);
    setFills((f) => [...new Set([...f, ...Object.values(r.filled)])]);
    setMeta((m) => ({ ...m, ...Object.fromEntries(r.unresolved.map((u) => [keyOf(u.token.startsWith('{{') ? u.token : `{{${u.token}}}`), { label: u.label, reason: u.reason }])) }));
    setBookings(r.bookings);
    setBooking(r.booking);
  }, []);

  /** Render `snippetUid` for this conversation's contact and put it in the draft: replacing the typed /shortcut, or at the cursor. */
  const insert = useCallback(async (snippetUid: string, via: 'slash' | 'sheet') => {
    if (!scope) return;
    const mine = ++renderTicket.current;
    const typed = slash ? textRef.current.slice(slash.start, slash.end) : '';
    const target = via === 'slash' ? slash : null;
    setBusy(true); setInsertError(null);
    try {
      const res = await api.renderSnippet(scope, uid, snippetUid, bookingRef.current);
      if (!alive.current || mine !== renderTicket.current) return; // another contact / booking since: discard
      const now = textRef.current;
      const r = target ? replaceSlash(now, target, typed, cursor.selRef.current, res.render.text) : insertAt(now, cursor.at(now), res.render.text);
      setText(r.text);
      cursor.place(r.cursor);
      remember(res.render, snippetUid);
      setSuggestions(null);
    } catch (e) {
      if (alive.current && mine === renderTicket.current) setInsertError(e instanceof Error ? e.message : 'Could not insert that snippet.');
    } finally {
      if (alive.current && mine === renderTicket.current) setBusy(false);
    }
  }, [api, scope, uid, slash, cursor, remember, setText]);

  const unresolved = useMemo(() => tokensIn(text), [text]);
  const first = unresolved[0];
  const missing = useMemo<MissingInfo | null>(() => {
    if (!first) return null;
    const key = keyOf(first);
    const m = meta[key];
    return { token: first, key, label: m?.label ?? key.replace(/[._]+/g, ' '), reason: m?.reason ?? 'missing', amount: key === 'deposit_amount' || key === 'balance_due' };
  }, [first, meta]);

  /** The operator types the value for a missing variable: every copy of it in the draft is filled, everything else is untouched. */
  const fillMissing = useCallback((raw: string) => {
    if (!missing) return;
    const value = formatValue(missing.key, raw);
    if (!value) return;
    setText(fillToken(textRef.current, missing.token, value));
    setFills((f) => [...new Set([...f, value])]);
  }, [missing, setText]);

  /** Which booking the event/payment values are about: re-render the last snippet for it and fill only the variables still in the draft. */
  const chooseBooking = useCallback(async (b: SnippetBooking) => {
    if (!scope) return;
    const mine = ++renderTicket.current; // anything in flight for the previous booking is now stale
    suggestTicket.current++;
    bookingRef.current = b.uid;
    setBookingUid(b.uid);
    const uids = [...used.current];
    if (uids.length === 0) return;
    setBusy(true); setInsertError(null);
    try {
      // Every snippet in the draft is rendered for the chosen booking, not only the last one inserted.
      const results = await Promise.all(uids.map((u) => api.renderSnippet(scope, uid, u, b.uid)));
      if (!alive.current || mine !== renderTicket.current) return;
      let next = textRef.current;
      for (const res of results) {
        for (const [key, value] of Object.entries(res.render.filled)) {
          if (next.includes(`{{${key}}}`)) next = fillToken(next, `{{${key}}}`, value);
        }
      }
      if (next !== textRef.current) setText(next);
      results.forEach((res, i) => remember(res.render, uids[i]!));
    } catch (e) {
      if (alive.current && mine === renderTicket.current) setInsertError(e instanceof Error ? e.message : 'Could not use that booking.');
    } finally {
      if (alive.current && mine === renderTicket.current) setBusy(false);
    }
  }, [api, scope, uid, remember, setText]);

  const reset = useCallback(() => { renderTicket.current++; suggestTicket.current++; setBusy(false); bookingRef.current = undefined; setBookingUid(undefined); setFills([]); setMeta({}); setBookings([]); setBooking(null); used.current = []; setSuggestions(null); setInsertError(null); }, []);

  return { cursor, slash, suggestions, insert, fills, missing, unresolved, fillMissing, bookings, booking, bookingUid, chooseBooking, insertError, busy, reset };
}
