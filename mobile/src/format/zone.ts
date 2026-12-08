/**
 * Calendar maths in the BUSINESS time zone (never the phone's). Dates are 'YYYY-MM-DD' strings; instants are ISO-8601. Uses Intl,
 * which Hermes provides on Android, so no date library is needed. All functions are pure and take the zone explicitly.
 */
export type Ymd = string;

const parts = (d: Date, tz: string, opts: Intl.DateTimeFormatOptions) =>
  Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', ...opts }).formatToParts(d).map((p) => [p.type, p.value]));

/** The calendar date of an instant in `tz`. */
export function ymdInZone(iso: string | Date, tz: string): Ymd {
  const p = parts(typeof iso === 'string' ? new Date(iso) : iso, tz, { year: 'numeric', month: '2-digit', day: '2-digit' });
  return `${p.year}-${p.month}-${p.day}`;
}

export const todayInZone = (tz: string, now: Date = new Date()): Ymd => ymdInZone(now, tz);

/** "2:00 PM" for an instant in `tz`. */
export function timeInZone(iso: string, tz: string): string {
  return new Intl.DateTimeFormat('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit' }).format(new Date(iso));
}

/** Minutes since local midnight of the instant in `tz` (for placing blocks on the day view). */
export function minutesIntoDay(iso: string, tz: string): number {
  const p = parts(new Date(iso), tz, { hour: '2-digit', minute: '2-digit' });
  return Number(p.hour) * 60 + Number(p.minute);
}

const utc = (ymd: Ymd) => new Date(`${ymd}T00:00:00Z`);
const fmt = (d: Date): Ymd => d.toISOString().slice(0, 10);

export function addDays(ymd: Ymd, n: number): Ymd {
  const d = utc(ymd);
  d.setUTCDate(d.getUTCDate() + n);
  return fmt(d);
}

/** Monday-first week containing `ymd`. */
export function weekDays(ymd: Ymd): Ymd[] {
  const dow = (utc(ymd).getUTCDay() + 6) % 7; // Mon = 0
  const start = addDays(ymd, -dow);
  return Array.from({ length: 7 }, (_, i) => addDays(start, i));
}

export const weekdayShort = (ymd: Ymd) => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][utc(ymd).getUTCDay()];
export const dayOfMonth = (ymd: Ymd) => String(utc(ymd).getUTCDate());
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
export const monthName = (ymd: Ymd) => MONTHS[utc(ymd).getUTCMonth()];
/** "THURSDAY, NOV 26" */
export function longDay(ymd: Ymd): string {
  const d = utc(ymd);
  return `${['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][d.getUTCDay()]}, ${MONTHS[d.getUTCMonth()].slice(0, 3)} ${d.getUTCDate()}`;
}
/** "Thu, Nov 26" */
export function shortDay(ymd: Ymd): string {
  const d = utc(ymd);
  return `${weekdayShort(ymd)}, ${MONTHS[d.getUTCMonth()].slice(0, 3)} ${d.getUTCDate()}`;
}

/** The phone's own time zone (what the user lives in), as an IANA name. */
export const deviceZone = (fallback = 'UTC'): string => Intl.DateTimeFormat().resolvedOptions().timeZone || fallback;
