/** +1 (833) 640-6767 for US/Canada E.164 numbers; any other number is shown as given (never altered). */
export function formatPhone(raw: string | null | undefined): string {
  const v = (raw ?? '').trim();
  const m = /^\+?1(\d{3})(\d{3})(\d{4})$/.exec(v.replace(/[\s().-]/g, ''));
  return m ? `+1 (${m[1]}) ${m[2]}-${m[3]}` : v;
}

/** What a person typed → E.164 for the server. A bare 10-digit or 1+10-digit number is North American; anything else needs its country code. */
export function toE164(input: string): string {
  const typed = input.replace(/[\s().-]/g, '');
  if (typed.startsWith('+')) return typed;
  if (typed.length === 10) return `+1${typed}`;
  return `+${typed}`;
}
