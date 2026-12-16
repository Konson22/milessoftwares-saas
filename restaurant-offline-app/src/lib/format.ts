// The restaurant's currency, set at sign-in. Amounts travel in minor units.
let currency = 'SSP';
let decimals = 2;

export function setCurrency(code: string | undefined, digits: number | undefined) {
  if (code) currency = code;
  if (digits !== undefined) decimals = digits;
}

export const currencyCode = () => currency;
export const currencyDecimals = () => decimals;

/** 125000 → "SSP 1,250.00" */
export function money(minor: number | null | undefined, withCode = true): string {
  const value = ((minor ?? 0) / 10 ** decimals).toLocaleString('en-US', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  });
  return withCode ? `${currency} ${value}` : value;
}

/** What someone typed ("12.5") → minor units (1250); null when it is not an amount. */
export function toMinor(text: string): number | null {
  const clean = text.replace(/[,\s]/g, '');
  if (!/^\d{1,12}(\.\d*)?$/.test(clean)) return null;
  return Math.round(Number(clean) * 10 ** decimals);
}

/** An amount as the restaurant takes it: digits and a point, no thousands commas. */
export const amountInput = (text: string) => text.replace(/[,\s]/g, '');

export function time(iso: string): string {
  return new Date(iso).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
}

export function dateTime(iso: string): string {
  return new Date(iso).toLocaleString('en-US', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function isoDate(d = new Date()): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export function shiftDate(iso: string, days: number): string {
  const d = new Date(`${iso}T12:00:00`);
  d.setDate(d.getDate() + days);
  return isoDate(d);
}

/** The same day next week, or one month later. */
export function stepDate(iso: string, every: 'week' | 'month'): string {
  const d = new Date(`${iso}T12:00:00`);
  if (every === 'week') d.setDate(d.getDate() + 7);
  else d.setMonth(d.getMonth() + 1);
  return isoDate(d);
}

/** Move a date by whole months, keeping the day when that month has it. */
export function shiftMonth(iso: string, months: number): string {
  const d = new Date(`${iso}T12:00:00`);
  d.setMonth(d.getMonth() + months);
  return isoDate(d);
}

/** Monday to Sunday of the week that contains this day. */
export function weekBounds(iso: string) {
  const d = new Date(`${iso}T12:00:00`);
  const start = new Date(d);
  start.setDate(d.getDate() - ((d.getDay() + 6) % 7));
  return { from: isoDate(start), to: shiftDate(isoDate(start), 6) };
}

/** The first and last day of this date's month. */
export function monthBounds(iso: string) {
  const d = new Date(`${iso}T12:00:00`);
  const start = new Date(d.getFullYear(), d.getMonth(), 1, 12);
  const end = new Date(d.getFullYear(), d.getMonth() + 1, 0, 12);
  return { from: isoDate(start), to: isoDate(end) };
}

export function monthTitle(iso: string) {
  return new Date(`${iso}T12:00:00`).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
}

export function weekdayName(iso: string) {
  return new Date(`${iso}T12:00:00`).toLocaleDateString('en-US', { weekday: 'long' });
}

export function prettyDate(iso: string): string {
  if (iso === isoDate()) return 'Today';
  return new Date(`${iso}T12:00:00`).toLocaleDateString('en-US', { weekday: 'short', day: 'numeric', month: 'short' });
}

/** Whole minutes since a time. */
export const minutesSince = (iso: string) => Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));

/** How long ago: "12 min", "1 h 5 min". */
export function since(iso: string): string {
  const minutes = minutesSince(iso);
  return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

export function initials(name: string) {
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('');
}

export const plural = (n: number, one: string, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;

/** A quantity stored in thousandths (10 kg is 10000) as "10" or "10.5". */
export function quantityText(milli: number) {
  const negative = milli < 0;
  const abs = Math.abs(Math.trunc(milli));
  const whole = Math.floor(abs / 1000);
  const frac = String(abs % 1000)
    .padStart(3, '0')
    .replace(/0+$/, '');
  return `${negative ? '-' : ''}${whole}${frac ? `.${frac}` : ''}`;
}

/**
 * Cash a customer is likely to hand over for a bill: the next round amounts
 * above it (in the currency's notes), so the cashier taps rather than types.
 */
export function cashSuggestions(dueMinor: number, count = 3): number[] {
  if (dueMinor <= 0) return [];
  const unit = 10 ** decimals;
  const steps = [1, 5, 10, 20, 50, 100, 500, 1000, 5000, 10000, 50000];
  const out: number[] = [];
  for (const step of steps) {
    const minor = Math.ceil(dueMinor / (step * unit)) * step * unit;
    // A round amount above the bill, and not so far above it that nobody would hand it over.
    if (minor > dueMinor && minor <= dueMinor * 5 + unit && !out.includes(minor)) out.push(minor);
  }
  return out.sort((a, b) => a - b).slice(0, count);
}
