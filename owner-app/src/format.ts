export type Metric = { available: boolean; value: any; previous: any; unit: 'count' | 'money' | 'percent' | 'microusd'; note: string | null };

const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
export const UNAVAILABLE = 'Not available';

function group(n: number, decimals: number): string {
  const [whole, frac] = Math.abs(n).toFixed(decimals).split('.');
  return (n < 0 ? '-' : '') + whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (frac ? `.${frac}` : '');
}

/** yyyy-mm-dd of an instant as the phone's own calendar shows it. */
export function localDate(iso: string): string {
  const d = new Date(iso);
  const two = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())}`;
}

export function money(minor: number, currency: string): string {
  const zero = ZERO_DECIMAL.includes(currency);
  const amount = group(zero ? minor : minor / 100, zero ? 0 : 2);
  return currency === 'USD' ? `$${amount}` : `${amount} ${currency}`;
}

export const micro = (value: number, currency = 'USD') => (currency === 'USD' ? `$${group(value / 1_000_000, 2)}` : `${group(value / 1_000_000, 2)} ${currency}`);

/** A money map with no entries is a real zero; a null is unknown and is never shown as zero. */
export function formatValue(value: any, unit: Metric['unit']): string {
  if (value === null || value === undefined) return UNAVAILABLE;
  if (unit === 'money') {
    const entries = Object.entries(value as Record<string, number>);
    return entries.length === 0 ? '$0.00' : entries.map(([c, v]) => money(v, c)).join(' · ');
  }
  if (unit === 'percent') return `${value}%`;
  if (unit === 'microusd') return micro(value);
  return group(value, 0);
}

/** Change against the previous period, only when both are known single figures. */
export function delta(metric: Metric): string | null {
  let now = metric.value;
  let before = metric.previous;
  if (metric.unit === 'money' && now && before) {
    const keys = new Set([...Object.keys(now), ...Object.keys(before)]);
    if (keys.size !== 1) return null;
    const [c] = [...keys];
    now = now[c] ?? 0;
    before = before[c] ?? 0;
  }
  if (typeof now !== 'number' || typeof before !== 'number') return null;
  if (metric.unit === 'percent') {
    const points = Math.round((now - before) * 10) / 10;
    return `${points >= 0 ? '+' : ''}${points} pts vs previous`;
  }
  if (before === 0) return now === 0 ? 'Same as previous' : 'None previously';
  const pct = Math.round(((now - before) / Math.abs(before)) * 100);
  return `${pct >= 0 ? '+' : ''}${pct}% vs previous`;
}

export function when(iso: string | null | undefined, withTime = true): string {
  if (!iso) return 'Never';
  const d = new Date(iso);
  const day = d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
  return withTime ? `${day}, ${d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` : day;
}

export const words = (s: string | null | undefined) => (s ? s.replace(/[_.]/g, ' ').replace(/^\w/, (c) => c.toUpperCase()) : '—');

export const timezone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
