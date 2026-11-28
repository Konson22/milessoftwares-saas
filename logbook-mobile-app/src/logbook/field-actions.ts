import type { TransportError } from './sync';
import { backoff, classify } from './sync';
import type { LogbookStore } from './types';

/*
 * Field work on assets and rentals (ADR-0034 phase 4, ADR-0035 R3), kept
 * on the phone and sent when connected. Each action's id is the key the
 * server stores, so a resend after a lost reply finds the same record
 * (issues, maintenance requests, rental handovers and returns); receiving
 * a transfer and checking a count item are the same when repeated.
 * A refusal (409 conflict, 403, 422) keeps the action, marked, for the
 * person to read and dismiss; offline and server errors retry with backoff.
 * My assets and the open counts are cached to read offline.
 */

/** ADR-0036 phase 5 adds bookings: a request, a release, the receiver's confirm or decline, a check-in. */
export type FieldKind = 'issue' | 'maintenance' | 'receive' | 'check' | 'found' | 'handover' | 'return' | 'book' | 'release' | 'confirm' | 'decline' | 'checkin';

/** Kinds whose action id is sent as the server's key. */
export const KEYED: FieldKind[] = ['issue', 'maintenance', 'handover', 'return', 'book', 'release', 'checkin'];

export type FieldAction = {
  id: string;
  kind: FieldKind;
  /** The asset, transfer, count or rental the action is about. */
  target: string;
  /** The count item or rental item, when there is one; for bookings, the asset. */
  item?: string | null;
  body: Record<string, unknown>;
  /** What the person sees in the queue: "Issue on GEN-01". */
  label: string;
  at: string;
  attempts: number;
  nextAttemptAt: string | null;
  refused: { code: string | null; message: string } | null;
};

export type AssetRow = {
  id: string;
  code: string;
  name: string;
  label: string;
  type: string;
  condition: string | null;
  operationalStatus: string;
  stage: string;
  location: string | null;
  roles: ('custodian' | 'assigned' | 'incoming')[];
  openIssues: number;
};

export type CountRow = { id: string; reference: string; title: string; location: string | null; items: number; checked: number };

export interface FieldTransport {
  mine(): Promise<{ assets: AssetRow[]; verifications: CountRow[] }>;
  send(action: FieldAction): Promise<unknown>;
}

const OUTBOX = 'field.outbox';
const MINE = 'field.mine';

async function read<T>(store: LogbookStore, scope: string, key: string, fallback: T): Promise<T> {
  const raw = await store.meta(scope, key);
  if (!raw) return fallback;
  try {
    return JSON.parse(raw) as T;
  } catch {
    return fallback;
  }
}

export const outbox = (store: LogbookStore, scope: string) => read<FieldAction[]>(store, scope, OUTBOX, []);
export const cachedMine = (store: LogbookStore, scope: string) => read<{ assets: AssetRow[]; verifications: CountRow[] }>(store, scope, MINE, { assets: [], verifications: [] });
const save = (store: LogbookStore, scope: string, actions: FieldAction[]) => store.setMeta(scope, OUTBOX, JSON.stringify(actions));

/** The same thing done twice before it was sent (a double tap) is kept once. */
const sameWork = (a: FieldAction, b: Pick<FieldAction, 'kind' | 'target' | 'item'>) =>
  a.refused === null && a.kind === b.kind && a.target === b.target && (a.item ?? null) === (b.item ?? null) && ['receive', 'handover', 'return', 'release', 'confirm', 'decline', 'checkin'].includes(b.kind);

export async function queue(store: LogbookStore, scope: string, action: Pick<FieldAction, 'id' | 'kind' | 'target' | 'item' | 'body' | 'label'>, now: Date): Promise<FieldAction[]> {
  const actions = await outbox(store, scope);
  if (actions.some((a) => a.id === action.id || sameWork(a, action))) return actions;
  // A count item checked again before sending: the last answer is the one sent.
  const kept = action.kind === 'check' ? actions.filter((a) => !(a.kind === 'check' && a.item === action.item && a.refused === null)) : actions;
  const next = [...kept, { ...action, item: action.item ?? null, at: now.toISOString(), attempts: 0, nextAttemptAt: null, refused: null }];
  await save(store, scope, next);
  return next;
}

export async function dismiss(store: LogbookStore, scope: string, id: string): Promise<FieldAction[]> {
  const next = (await outbox(store, scope)).filter((a) => a.id !== id);
  await save(store, scope, next);
  return next;
}

/** Sends what is due, oldest first (see the file comment). */
export async function flush(
  store: LogbookStore,
  transport: FieldTransport,
  scope: string,
  now: () => Date = () => new Date(),
  random?: () => number,
): Promise<{ sent: number; refused: number; signIn: boolean }> {
  let actions = await outbox(store, scope);
  const result = { sent: 0, refused: 0, signIn: false };
  for (const action of [...actions]) {
    if (action.refused !== null || (action.nextAttemptAt !== null && new Date(action.nextAttemptAt) > now())) continue;
    let update: FieldAction | null;
    try {
      await transport.send(action);
      update = null;
      result.sent++;
    } catch (error) {
      const kind = classify(error);
      if (kind === 'signIn') {
        result.signIn = true;
        break;
      }
      const attempts = action.attempts + 1;
      if (kind === 'action') {
        const e = error as TransportError;
        const first = Object.values(e.errors ?? {})[0]?.[0];
        update = { ...action, attempts, refused: { code: e.code ?? null, message: first ?? e.message } };
        result.refused++;
      } else {
        update = { ...action, attempts, nextAttemptAt: new Date(now().getTime() + backoff(attempts, random)).toISOString() };
      }
    }
    actions = actions.flatMap((a) => (a.id !== action.id ? [a] : update ? [update] : []));
    await save(store, scope, actions);
  }
  return result;
}

export async function refresh(store: LogbookStore, transport: FieldTransport, scope: string): Promise<{ assets: AssetRow[]; verifications: CountRow[] }> {
  const mine = await transport.mine();
  await store.setMeta(scope, MINE, JSON.stringify(mine));
  return mine;
}

/**
 * Waiting actions for one asset, transfer, count or rental: the screens
 * show them as "saved, not sent". Booking actions name their asset as the
 * item, so they show on the asset too.
 */
export const pendingFor = (actions: FieldAction[], target: string) => actions.filter((a) => a.target === target || (BOOKING.includes(a.kind) && a.item === target));

export const BOOKING: FieldKind[] = ['book', 'release', 'confirm', 'decline', 'checkin'];

/** A booking period typed on the phone: day YYYY-MM-DD and times HH:MM, as the server reads them (workspace time). */
export function bookingPeriod(day: string, from: string, to: string, endDay?: string): { from: string; to: string } | string {
  const d = /^\d{4}-\d{2}-\d{2}$/;
  const t = /^([01]\d|2[0-3]):[0-5]\d$/;
  const last = endDay?.trim() || day.trim();
  if (!d.test(day.trim()) || !d.test(last)) return 'Give the day as YYYY-MM-DD.';
  if (!t.test(from.trim()) || !t.test(to.trim())) return 'Give the times as HH:MM.';
  const a = `${day.trim()} ${from.trim()}`;
  const b = `${last} ${to.trim()}`;
  if (b <= a) return 'The return comes after the start.';
  return { from: a, to: b };
}

const BOOKINGS = 'field.bookings';
export const cachedBookings = <T>(store: LogbookStore, scope: string) => read<T | null>(store, scope, BOOKINGS, null);
export const saveBookings = (store: LogbookStore, scope: string, value: unknown) => store.setMeta(scope, BOOKINGS, JSON.stringify(value));

/**
 * A scanned label is the asset's scan address (…/a/{token}) or a plain
 * code; either is sent as typed. Nothing in it is read on the phone.
 */
export function scannedCode(data: string): string | null {
  const value = data.trim();
  if (value === '' || value.length > 255) return null;
  return value;
}
