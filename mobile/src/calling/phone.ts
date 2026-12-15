/** +1 (833) 640-6767 for US/Canada E.164 numbers; any other number is shown as given (never altered). */
export function formatPhone(raw: string | null | undefined): string {
  const v = (raw ?? '').trim();
  const m = /^\+?1(\d{3})(\d{3})(\d{4})$/.exec(v.replace(/[\s().-]/g, ''));
  return m ? `+1 (${m[1]}) ${m[2]}-${m[3]}` : v;
}
