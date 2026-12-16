import { calculate, evaluate, fieldState, type LogicField } from './form-logic';
import type { FieldDef, StoredVersion, Values } from './types';

/*
 * The server's field rules (logbook-app App\Logbook\Fields::value and
 * ::clean), on the phone, so an entry written offline is checked before it
 * is queued, with the same messages. The server checks again on submission
 * and is the one that decides.
 */

export const TEXT_MAX = 1000;
export const TEXTAREA_MAX = 10000;
export const MAX_FILES = 10;

/** ADR-0037 A14: the newest definition this build can fill. */
export const SUPPORTED_ENGINE = 2;

const KNOWN = [
  'text', 'textarea', 'integer', 'decimal', 'date', 'time', 'datetime', 'select_one', 'select_multiple', 'yes_no', 'file', 'user', 'resource',
  'section', 'checklist', 'rating', 'signature', 'location', 'calculated', 'table', 'reference',
];

/** Whether this build can fill a version: never sends an entry it cannot check. */
export function canFill(version: Pick<StoredVersion, 'fields' | 'engine'>): boolean {
  const known = (fields: FieldDef[]): boolean => fields.every((f) => KNOWN.includes(f.type) && known(f.columns ?? []));
  return (version.engine ?? 1) <= SUPPORTED_ENGINE && known(version.fields);
}

export const filled = (value: unknown) => !(value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0));

type Result = { ok: true; value: unknown } | { ok: false; error: string };

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * Whether a field shows, given the answers so far: the server's rules,
 * sections and show_if (form-logic.ts). A hidden field is not asked and
 * its value is cleared.
 */
export function visible(field: FieldDef, values: Values, fields: FieldDef[] = []): boolean {
  // Without the form, judge the field alone on the answers given.
  if (fields.length === 0) return fieldState(field as LogicField, values, {}).visible;
  return evaluate(fields as LogicField[], values).visible[field.name] !== false;
}

const ok = (value: unknown): Result => ({ ok: true, value });
const no = (error: string): Result => ({ ok: false, error });

function validDate(value: string): boolean {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
  if (!m) return false;
  const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
  const date = new Date(Date.UTC(y, mo - 1, d));
  return date.getUTCFullYear() === y && date.getUTCMonth() === mo - 1 && date.getUTCDate() === d;
}

/** An integer as a number; a decimal as a normalized string (exact, as the server keeps it). */
export function number(type: 'integer' | 'decimal', raw: unknown): number | string | null {
  if (typeof raw === 'number') {
    if (!Number.isFinite(raw)) return null;
    if (type === 'integer') return Number.isInteger(raw) ? raw : null;
    raw = String(raw);
  }
  if (typeof raw !== 'string') return null;
  const text = raw.trim().replace(',', '.');
  if (type === 'integer') return /^-?\d{1,15}$/.test(text) ? Number(text) : null;
  const m = /^(-?)(\d{1,15})(?:\.(\d{1,6}))?$/.exec(text);
  if (!m) return null;
  const fraction = (m[3] ?? '').replace(/0+$/, '');
  const whole = m[2].replace(/^0+/, '') || '0';
  const sign = whole === '0' && fraction === '' ? '' : m[1];
  return `${sign}${whole}${fraction ? `.${fraction}` : ''}`;
}

/** One value checked against its field. */
export function check(field: FieldDef, raw: unknown): Result {
  switch (field.type) {
    case 'text':
    case 'textarea': {
      if (typeof raw !== 'string' && typeof raw !== 'number' && typeof raw !== 'boolean') return no('Enter text.');
      let text = String(raw).replace(/\0/g, '').trim();
      if (field.type === 'text') text = text.replace(/\s+/g, ' ');
      const max = Number(field.max_length ?? (field.type === 'text' ? TEXT_MAX : TEXTAREA_MAX));
      return [...text].length > max ? no(`At most ${max} characters.`) : ok(text);
    }
    case 'integer':
    case 'decimal': {
      const n = number(field.type, raw);
      if (n === null) return no(field.type === 'integer' ? 'Enter a whole number.' : 'Enter a number.');
      if (field.min !== undefined && field.min !== null && field.min !== '' && Number(n) < Number(field.min)) return no(`At least ${field.min}.`);
      if (field.max !== undefined && field.max !== null && field.max !== '' && Number(n) > Number(field.max)) return no(`At most ${field.max}.`);
      return ok(n);
    }
    case 'date':
      return typeof raw === 'string' && validDate(raw) ? ok(raw) : no('Enter a date (YYYY-MM-DD).');
    case 'time':
      return typeof raw === 'string' && /^([01]\d|2[0-3]):[0-5]\d$/.test(raw) ? ok(raw) : no('Enter a time (HH:MM).');
    case 'datetime': {
      const m = typeof raw === 'string' ? /^(\d{4}-\d{2}-\d{2})[T ]([01]\d|2[0-3]):([0-5]\d)(:\d{2})?$/.exec(raw) : null;
      return m && validDate(m[1]) ? ok(`${m[1]}T${m[2]}:${m[3]}`) : no('Enter a date and time.');
    }
    case 'select_one': {
      const allowed = (field.choices ?? []).map((c) => c.value);
      return typeof raw === 'string' && allowed.includes(raw) ? ok(raw) : no('Choose one of the options.');
    }
    case 'select_multiple': {
      const allowed = (field.choices ?? []).map((c) => c.value);
      if (!Array.isArray(raw) || raw.some((v) => typeof v !== 'string' || !allowed.includes(v))) return no('Choose from the options.');
      // Kept in the template's order.
      return ok(allowed.filter((v) => raw.includes(v)));
    }
    case 'yes_no':
      if (raw === true || raw === 'yes') return ok(true);
      if (raw === false || raw === 'no') return ok(false);
      return no('Answer yes or no.');
    case 'user':
      return typeof raw === 'string' && UUID.test(raw) ? ok(raw) : no('Choose a person.');
    case 'resource':
      return typeof raw === 'string' && UUID.test(raw) ? ok(raw) : no('Choose a resource.');
    case 'file':
      return ok(raw);
    case 'checklist': {
      if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return no('Mark the items pass, fail or not applicable.');
      const marks = raw as Record<string, unknown>;
      const out: Record<string, string> = {};
      for (const item of field.items ?? []) {
        const state = marks[item.value];
        if (state === undefined || state === null || state === '') continue;
        if (!['pass', 'fail', 'na'].includes(String(state))) return no(`Mark "${item.label}" pass, fail or not applicable.`);
        out[item.value] = String(state);
      }
      return Object.keys(out).length === 0 ? no('Mark at least one item.') : ok(out);
    }
    case 'rating': {
      const n = Number(raw);
      const scale = field.scale ?? 5;
      return Number.isInteger(n) && n >= 1 && n <= scale ? ok(n) : no(`Choose 1 to ${scale}.`);
    }
    case 'reference': {
      // ADR-0037 A3: a record's code; the server checks it exists.
      const code = typeof raw === 'string' ? raw.trim().toUpperCase() : '';
      return /^[A-Z][A-Z0-9]{1,15}-\d{4}-\d{1,9}$/.test(code) ? ok(code) : no('Enter a reference such as CKO-2026-000012.');
    }
    case 'signature': {
      const name = typeof raw === 'string' ? raw.trim().replace(/\s+/g, ' ') : '';
      return name === '' || [...name].length > 120 ? no('Type your full name to sign.') : ok(name);
    }
    case 'location': {
      const p = raw as { lat?: unknown; lng?: unknown; accuracy?: unknown } | null;
      const lat = Number(p?.lat);
      const lng = Number(p?.lng);
      if (!p || !Number.isFinite(lat) || !Number.isFinite(lng) || lat < -90 || lat > 90 || lng < -180 || lng > 180) return no('Record the location from the device.');
      const point: Record<string, number> = { lat: Math.round(lat * 1e6) / 1e6, lng: Math.round(lng * 1e6) / 1e6 };
      const accuracy = Number(p.accuracy);
      if (p.accuracy !== undefined && Number.isFinite(accuracy) && accuracy >= 0) point.accuracy = Math.round(Math.min(accuracy, 100000) * 10) / 10;
      return ok(point);
    }
  }
  return no('This field needs a newer app.');
}

/**
 * The values of an entry, cleaned, with the errors by field: the server's
 * Fields::clean. Rules and sections decide what is asked; calculated
 * fields are worked out (the server works them out again); table rows are
 * checked column by column, with errors keyed "table.2.column". File
 * fields count the files the entry has (`fileCounts`), never a value.
 */
export function clean(fields: FieldDef[], input: Values, fileCounts: Record<string, number>, requireAll: boolean): { values: Values; errors: Record<string, string> } {
  const values: Values = {};
  const errors: Record<string, string> = {};
  const byName: Record<string, LogicField> = {};
  for (const f of fields) byName[f.name] = f as LogicField;
  let section = true;
  for (const field of fields) {
    const state = fieldState(field as LogicField, values, byName);
    if (field.type === 'section') {
      section = state.visible;
      continue;
    }
    // Hidden by its rules or section: not required, and cleared.
    if (!section || !state.visible) continue;
    if (field.type === 'calculated') {
      const [value] = calculate(field.calc ?? { op: '' }, values);
      if (value !== null) values[field.name] = value;
      continue;
    }
    const required = state.required;
    if (field.type === 'table') {
      const rows: Values[] = [];
      const list = Array.isArray(input[field.name]) ? (input[field.name] as unknown[]) : [];
      const max = field.max_rows ?? 100;
      if (list.length > max) {
        errors[field.name] = `At most ${max} rows.`;
        continue;
      }
      list.forEach((row, r) => {
        if (row === null || typeof row !== 'object') return;
        const cells = row as Values;
        if (!Object.entries(cells).some(([k, v]) => k !== 'id' && filled(v))) return;
        const cleaned = clean(field.columns ?? [], cells, {}, requireAll);
        for (const [column, message] of Object.entries(cleaned.errors)) errors[`${field.name}.${r}.${column}`] = message;
        rows.push({ id: typeof cells.id === 'string' && cells.id !== '' ? cells.id : rowId(), ...cleaned.values });
      });
      const least = Math.max(field.min_rows ?? 0, required ? 1 : 0);
      if (requireAll && rows.length < least) errors[field.name] = least === 1 ? 'Add at least one row.' : `Add at least ${least} rows.`;
      if (rows.length > 0) values[field.name] = rows;
      continue;
    }
    if (field.type === 'file') {
      const count = fileCounts[field.name] ?? 0;
      if (count === 0 && requireAll && required) errors[field.name] = 'Attach at least one file.';
      else if (count > MAX_FILES) errors[field.name] = `At most ${MAX_FILES} files.`;
      continue;
    }
    const raw = input[field.name];
    if (!filled(raw)) {
      if (requireAll && required) errors[field.name] = 'This field is required.';
      continue;
    }
    const result = check(field, raw);
    if (result.ok && field.type === 'checklist' && requireAll && required && Object.keys(result.value as object).length < (field.items ?? []).length) {
      errors[field.name] = 'Answer every item.';
      continue;
    }
    if (result.ok) values[field.name] = result.value;
    else errors[field.name] = result.error;
  }
  return { values, errors };
}

/** A stable id for a new table row. */
export function rowId(): string {
  const hex = () => Math.floor(Math.random() * 0x10000).toString(16).padStart(4, '0');
  return `${Date.now().toString(16)}-${hex()}${hex()}`;
}

/** A new entry's values: the template's defaults. */
export function defaults(fields: FieldDef[]): Values {
  const out: Values = {};
  for (const field of fields) if (field.default !== undefined && field.default !== null) out[field.name] = field.default;
  return out;
}

/** A value as people read it. */
export function text(field: FieldDef, value: unknown, people: Record<string, string> = {}): string | null {
  if (!filled(value)) return null;
  const labels = Object.fromEntries((field.choices ?? []).map((c) => [c.value, c.label]));
  switch (field.type) {
    case 'select_one':
      return labels[String(value)] ?? String(value);
    case 'select_multiple':
      return (Array.isArray(value) ? value : [value]).map((v) => labels[String(v)] ?? String(v)).join(', ');
    case 'yes_no':
      return value === true ? 'Yes' : 'No';
    case 'user':
      return people[String(value)] ?? 'Unknown person';
    case 'resource':
      return people[String(value)] ?? 'Unknown resource';
    case 'datetime':
      return String(value).replace('T', ' ');
    case 'file':
      return null;
    case 'checklist': {
      const marks = value as Record<string, string>;
      const states = Object.values(marks);
      const count = (s: string) => states.filter((x) => x === s).length;
      const labels = Object.fromEntries((field.items ?? []).map((i) => [i.value, i.label]));
      const failed = Object.entries(marks).filter(([, s]) => s === 'fail').map(([k]) => labels[k] ?? k);
      const parts = [['pass', 'pass'], ['fail', 'fail'], ['na', 'n/a']].filter(([s]) => count(s) > 0).map(([s, w]) => `${count(s)} ${w}`);
      return parts.join(', ') + (failed.length ? `: ${failed.join(', ')}` : '');
    }
    case 'rating':
      return `${String(value as number)} / ${field.scale ?? 5}`;
    case 'signature':
      return `Signed: ${String(value as string)}`;
    case 'location': {
      const p = value as { lat: number; lng: number; accuracy?: number };
      return `${p.lat}, ${p.lng}${p.accuracy !== undefined ? ` (±${p.accuracy} m)` : ''}`;
    }
    case 'table': {
      const n = Array.isArray(value) ? value.length : 0;
      return `${n} ${n === 1 ? 'row' : 'rows'}`;
    }
    case 'section':
      return null;
    default:
      return typeof value === 'object' ? JSON.stringify(value) : String(value as string | number);
  }
}

/** The first answers as text: what an entry is about, in lists. */
export function summary(fields: FieldDef[], values: Values, people: Record<string, string> = {}): string {
  const parts: string[] = [];
  for (const field of fields) {
    if (['file', 'user', 'yes_no', 'section', 'table', 'checklist', 'location', 'signature'].includes(field.type)) continue;
    const t = text(field, values[field.name], people);
    if (t) parts.push(t);
    if (parts.length === 3) break;
  }
  const joined = parts.join(' · ');
  return joined.length > 120 ? `${joined.slice(0, 119)}…` : joined;
}

/** The phone's current date, time or both, as the fields take them. */
export function nowFor(type: 'date' | 'time' | 'datetime', now = new Date()): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  const date = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
  const time = `${pad(now.getHours())}:${pad(now.getMinutes())}`;
  return type === 'date' ? date : type === 'time' ? time : `${date}T${time}`;
}
