/** Pure text helpers for snippets: tokens, the /shortcut being typed, cursor-aware splicing, SMS length. */

/** Any "{{ … }}" with no braces inside: the same rule the server's delivery guard applies. */
export const TOKEN_SOURCE = '\\{\\{[^{}]*\\}\\}';

export function tokensIn(text: string): string[] {
  const found = text.match(new RegExp(TOKEN_SOURCE, 'g')) ?? [];
  return [...new Set(found)];
}

/** "{{ deposit_amount }}" -> "deposit_amount". */
export function keyOf(token: string): string {
  return token.replace(/^\{\{\s*/, '').replace(/\s*\}\}$/, '');
}

export type Slash = { start: number; end: number; query: string };

/** The "/dep" being typed right before the cursor (start of the text or after whitespace), or null. */
export function slashAt(text: string, cursor: number): Slash | null {
  const before = text.slice(0, cursor);
  const m = /(^|\s)\/([A-Za-z0-9_-]{0,32})$/.exec(before);
  if (!m) return null;
  return { start: before.length - m[2].length - 1, end: cursor, query: m[2].toLowerCase() };
}

export type Sel = { start: number; end: number };

/** Put `insert` where the cursor (or selection) is, keeping everything around it. */
export function insertAt(text: string, sel: Sel, insert: string): { text: string; cursor: number } {
  const a = Math.max(0, Math.min(sel.start, text.length));
  const b = Math.max(a, Math.min(sel.end, text.length));
  return { text: text.slice(0, a) + insert + text.slice(b), cursor: a + insert.length };
}

/** Replace the typed "/shortcut" with the snippet. If the text changed under it, insert at the cursor instead and delete nothing. */
export function replaceSlash(text: string, slash: Slash, typed: string, cursor: Sel, insert: string): { text: string; cursor: number } {
  if (text.slice(slash.start, slash.end) === typed) {
    return { text: text.slice(0, slash.start) + insert + text.slice(slash.end), cursor: slash.start + insert.length };
  }
  return insertAt(text, cursor, insert);
}

export function fillToken(text: string, token: string, value: string): string {
  return text.split(token).join(value);
}

/** What the operator typed for an amount: "150" -> "$150", "$150.50" stays. Other values are used as typed. */
export function formatValue(key: string, raw: string): string {
  const v = raw.trim();
  if ((key === 'deposit_amount' || key === 'balance_due') && /^\d+(\.\d{1,2})?$/.test(v)) return `$${v}`;
  return v;
}

const GSM = new Set(Array.from('@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà^{}\\[~]|€'));

/** Characters -> SMS parts (GSM-7: 160/153, otherwise UCS-2: 70/67), as the website's counter does. */
export function smsParts(text: string): { length: number; limit: number; parts: number } {
  const gsm = Array.from(text).every((c) => GSM.has(c));
  const single = gsm ? 160 : 70;
  const multi = gsm ? 153 : 67;
  const len = text.length;
  return { length: len, limit: single, parts: len === 0 ? 0 : len <= single ? 1 : Math.ceil(len / multi) };
}

export type Span = { text: string; kind: 'plain' | 'token' | 'fill' };

/** Cut `text` into plain / token / filled-value runs. Filled values are only marked where they still appear. */
export function spansOf(text: string, fills: string[] = []): Span[] {
  const ranges: Array<{ a: number; b: number; kind: 'token' | 'fill' }> = [];
  for (const m of text.matchAll(new RegExp(TOKEN_SOURCE, 'g'))) ranges.push({ a: m.index!, b: m.index! + m[0].length, kind: 'token' });
  for (const f of [...new Set(fills)].filter((x) => x.length > 0)) {
    let i = text.indexOf(f);
    while (i !== -1) { ranges.push({ a: i, b: i + f.length, kind: 'fill' }); i = text.indexOf(f, i + f.length); }
  }
  ranges.sort((x, y) => x.a - y.a || y.b - x.b);
  const out: Span[] = [];
  let pos = 0;
  for (const r of ranges) {
    if (r.a < pos) continue; // inside a longer run already taken
    if (r.a > pos) out.push({ text: text.slice(pos, r.a), kind: 'plain' });
    out.push({ text: text.slice(r.a, r.b), kind: r.kind });
    pos = r.b;
  }
  if (pos < text.length) out.push({ text: text.slice(pos), kind: 'plain' });
  return out;
}
