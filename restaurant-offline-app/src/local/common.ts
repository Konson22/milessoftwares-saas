import type { SQLiteDatabase } from 'expo-sqlite';
import * as Crypto from 'expo-crypto';

import { database } from '@/db/database';
import { AppError } from '@/lib/errors';
import { currencyDecimals, isoDate, setCurrency, stepDate, toMinor } from '@/lib/format';
import { CURRENCIES } from '@/lib/currencies';
import type { AppPage, SharedProps } from '@/lib/pages';
import { session, type Role } from '@/local/session';

export const PAYMENT_METHODS = [
  { value: 'cash', label: 'Cash' },
  { value: 'mobile_money', label: 'Mobile money' },
  { value: 'card', label: 'Card' },
  { value: 'bank_transfer', label: 'Bank transfer' },
] as const;

export const STOCK_REASONS = [
  { value: 'count', label: 'Count' },
  { value: 'write_off', label: 'Write off' },
];

export const MAX_PARTS = 20;

export interface RestaurantRow {
  id: number;
  name: string;
  currency: string;
  decimals: number;
  receipt_header: string | null;
  receipt_phone: string | null;
  receipt_footer: string | null;
}

export interface Shared extends SharedProps {
  place: RestaurantRow;
  user: ReturnType<typeof session>;
}

type Sql = string | number | null;

export const now = () => {
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
};

export const newId = () => Crypto.randomUUID();

export function invalid(errors: Record<string, string>): never {
  throw new AppError(
    Object.values(errors)[0] ?? 'Check the form.',
    422,
    Object.fromEntries(Object.entries(errors).map(([key, message]) => [key, [message]])),
  );
}

export function forbid(message: string): never {
  throw new AppError(message, 403);
}

export async function tx<T>(work: (db: SQLiteDatabase) => Promise<T>): Promise<T> {
  const db = await database();
  let result!: T;
  await db.withTransactionAsync(async () => {
    result = await work(db);
  });
  return result;
}

export function one<T>(db: SQLiteDatabase, sql: string, params: Sql[] = []) {
  return db.getFirstAsync<T>(sql, params);
}

export function many<T>(db: SQLiteDatabase, sql: string, params: Sql[] = []) {
  return db.getAllAsync<T>(sql, params);
}

export function run(db: SQLiteDatabase, sql: string, params: Sql[] = []) {
  return db.runAsync(sql, params);
}

export async function nextNumber(db: SQLiteDatabase, type: string, prefix: string, width = 6) {
  const row = await one<{ last_number: number }>(db, 'SELECT last_number FROM document_numbers WHERE type = ?', [type]);
  const n = (row?.last_number ?? 0) + 1;
  await run(db, 'INSERT INTO document_numbers (type, last_number) VALUES (?, ?) ON CONFLICT(type) DO UPDATE SET last_number = excluded.last_number', [type, n]);
  return `${prefix}${String(n).padStart(width, '0')}`;
}

export function queryOf(path: string) {
  const [pathname, search = ''] = path.replace(/^\//, '').split('?');
  const query: Record<string, string> = {};
  for (const part of search.split('&')) {
    if (!part) continue;
    const [key, value = ''] = part.split('=');
    query[decodeURIComponent(key)] = decodeURIComponent(value.replace(/\+/g, ' '));
  }
  return { pathname, query };
}

export function dayOf(query: Record<string, string>) {
  return query.day && /^\d{4}-\d{2}-\d{2}$/.test(query.day) ? query.day : isoDate();
}

export function dateOf(value: unknown, field: string) {
  const raw = text(value);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw) || isoDate(new Date(`${raw}T12:00:00`)) !== raw) invalid({ [field]: 'Use a date like 2026-11-28.' });
  return raw;
}

export function clockOf(value: unknown, field: string) {
  const raw = text(value);
  if (raw === '') return null;
  if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(raw)) invalid({ [field]: 'Use a time like 09:30.' });
  return raw;
}

export { stepDate };

export const onDay = (iso: string, day: string) => iso.slice(0, 10) === day;

export function text(value: unknown) {
  return typeof value === 'string' ? value.trim() : '';
}

export function optionalText(value: unknown) {
  const trimmed = text(value);
  return trimmed === '' ? null : trimmed;
}

export function nameOf(value: unknown, field = 'name', label = 'a name') {
  const name = text(value);
  if (name.length < 2) invalid({ [field]: `Enter ${label}.` });
  if (name.length > 80) invalid({ [field]: 'That name is too long.' });
  return name;
}

export function usernameOf(value: unknown) {
  const username = text(value).toLowerCase();
  if (!/^[a-z0-9][a-z0-9._-]{2,31}$/.test(username)) invalid({ username: 'Use 3 to 32 letters, numbers, dots or dashes.' });
  return username;
}

export function passwordOf(value: unknown, field = 'password') {
  const password = typeof value === 'string' ? value : '';
  if (password.length < 6) invalid({ [field]: 'Use at least 6 characters.' });
  if (password.length > 72) invalid({ [field]: 'Use at most 72 characters.' });
  return password;
}

export function reasonOf(value: unknown, field = 'reason') {
  const reason = text(value);
  if (reason.length < 1) invalid({ [field]: 'Say why.' });
  if (reason.length > 255) invalid({ [field]: 'That is too long.' });
  return reason;
}

export function amount(value: unknown, field: string, allowEmpty = false): number | null {
  const raw = typeof value === 'string' ? value.trim() : typeof value === 'number' ? String(value) : '';
  if (raw === '') {
    if (allowEmpty) return null;
    invalid({ [field]: 'Enter an amount.' });
  }
  const minor = toMinor(raw);
  if (minor === null) invalid({ [field]: 'Not an amount.' });
  return minor;
}

export function positiveInt(value: unknown, field: string, max = 999) {
  const raw = typeof value === 'number' ? value : typeof value === 'string' && /^-?\d+$/.test(value.trim()) ? Number(value.trim()) : Number.NaN;
  if (!Number.isInteger(raw) || raw < 1 || raw > max) invalid({ [field]: 'Enter a whole number.' });
  return raw;
}

export function signedInt(value: unknown, field: string) {
  const raw = typeof value === 'number' ? value : typeof value === 'string' && /^-?\d+$/.test(value.trim()) ? Number(value.trim()) : Number.NaN;
  if (!Number.isInteger(raw) || raw === 0 || raw < -100000 || raw > 100000) invalid({ [field]: 'Enter how many more or fewer, as a whole number.' });
  return raw;
}

export function methodLabel(value: string) {
  return PAYMENT_METHODS.find((method) => method.value === value)?.label ?? value;
}

export function priceInput(minor: number) {
  const digits = currencyDecimals();
  return (minor / 10 ** digits).toFixed(digits);
}

const SERVICE = [
  'restaurant.orders.take',
  'restaurant.orders.void',
  'restaurant.kitchen.view',
  'restaurant.bills.view',
  'restaurant.bills.take',
  'restaurant.bills.void',
  'restaurant.bills.discount',
  'restaurant.tills.manage',
  'restaurant.stock.view',
  'restaurant.stock.adjust',
  'restaurant.stock.receive',
  'restaurant.reports.view',
  'restaurant.tables.manage',
  'restaurant.menu.view',
  'restaurant.attendance.record',
  'restaurant.inventory.manage',
];

export const PAY_PERIODS = [
  { value: 'month', label: 'Per month' },
  { value: 'week', label: 'Per week' },
  { value: 'day', label: 'Per day' },
] as const;

export const WORK_SHIFTS = [
  { value: 'morning', label: 'Morning' },
  { value: 'evening', label: 'Evening' },
] as const;

export const INVENTORY_UNITS = [
  { value: 'kg', label: 'kg' },
  { value: 'g', label: 'g' },
  { value: 'L', label: 'L' },
  { value: 'ml', label: 'ml' },
  { value: 'pcs', label: 'pcs' },
] as const;

export type InventoryUnit = (typeof INVENTORY_UNITS)[number]['value'];

/** "10.5" → 10500. Empty is 0 only when allowEmpty is set. */
export function quantityMilli(value: unknown, field: string, options?: { allowEmpty?: boolean; allowZero?: boolean }) {
  const raw = (typeof value === 'number' ? String(value) : typeof value === 'string' ? value.trim() : '').replace(',', '.');
  if (raw === '') {
    if (options?.allowEmpty) return 0;
    invalid({ [field]: 'Enter a quantity.' });
  }
  if (!/^\d{1,7}(\.\d{1,3})?$/.test(raw)) invalid({ [field]: 'Use a number with up to 3 decimal places.' });
  const [whole, frac = ''] = raw.split('.');
  const milli = Number(whole) * 1000 + Number(frac.padEnd(3, '0'));
  if (milli === 0 && !options?.allowZero) invalid({ [field]: 'Enter a quantity above zero.' });
  return milli;
}

export function unitOf(value: unknown): InventoryUnit {
  const unit = text(value);
  const found = INVENTORY_UNITS.find((row) => row.value === unit);
  if (!found) invalid({ unit: 'Choose kg, g, L, ml, or pcs.' });
  return found.value;
}

export function permissions(role: Role) {
  return role === 'global_admin' ? [...SERVICE, 'restaurant.menu.manage', 'restaurant.users.manage', 'restaurant.expenses.manage'] : [...SERVICE];
}

export function requireAdmin(role: Role) {
  if (role !== 'global_admin') forbid('Only a global admin can do that.');
}

export async function placeOf(db: SQLiteDatabase) {
  const place = await one<RestaurantRow>(db, 'SELECT * FROM restaurant WHERE id = 1');
  if (!place) throw new AppError('Set up the restaurant first.', 401);
  return place;
}

export async function context(db: SQLiteDatabase): Promise<Shared> {
  const user = session();
  const place = await placeOf(db);
  setCurrency(place.currency, place.decimals);
  const perms = permissions(user.role);
  return {
    access: { isOwner: user.role === 'global_admin', permissions: perms },
    branch: { id: 'local', name: place.name },
    branchPermissions: perms,
    currency: place.currency,
    place,
    user,
  };
}

export function page<P>(component: string, url: string, props: P, ctx: Shared): AppPage<P> {
  return {
    component,
    url,
    props: {
      ...props,
      access: ctx.access,
      branch: ctx.branch,
      branchPermissions: ctx.branchPermissions,
      currency: ctx.currency,
    },
  };
}

export function currencyOf(code: unknown) {
  const currency = text(code).toUpperCase();
  const known = CURRENCIES.find(([item]) => item === currency);
  if (!known) invalid({ currency: 'Choose a currency.' });
  return { currency: known[0], decimals: known[1] };
}

export interface StockLevel {
  menu_item_id: string;
  quantity: number;
  average_cost_minor: number;
}

/** Adds or removes stock and writes the movement. A gain recalculates the average cost. */
export async function moveStock(
  db: SQLiteDatabase,
  itemId: string,
  quantity: number,
  unitCost: number,
  type: string,
  reason: string | null,
  note: string | null,
  userId: string,
  billId: string | null,
  deliveryId: string | null,
) {
  const level = await one<StockLevel>(db, 'SELECT menu_item_id, quantity, average_cost_minor FROM stock_levels WHERE menu_item_id = ?', [itemId]);
  const quantityNow = level?.quantity ?? 0;
  const averageNow = level?.average_cost_minor ?? 0;
  const next = quantityNow + quantity;
  if (next < 0) invalid({ quantity: 'Not enough on hand.' });
  const average = quantity > 0 && next > 0 ? Math.round((quantityNow * averageNow + quantity * unitCost) / next) : averageNow;
  if (level) {
    await run(db, 'UPDATE stock_levels SET quantity = ?, average_cost_minor = ? WHERE menu_item_id = ?', [next, average, itemId]);
  } else {
    await run(db, 'INSERT INTO stock_levels (menu_item_id, quantity, average_cost_minor) VALUES (?, ?, ?)', [itemId, next, average]);
  }
  await run(
    db,
    `INSERT INTO stock_movements (id, menu_item_id, type, quantity, unit_cost_minor, reason, note, bill_id, delivery_id, created_by, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
    [newId(), itemId, type, quantity, unitCost, reason, note, billId, deliveryId, userId, now()],
  );
}

export async function openTill(db: SQLiteDatabase, userId: string) {
  return one<{ id: string; number: string; opening_float_minor: number; opened_at: string }>(
    db,
    "SELECT id, number, opening_float_minor, opened_at FROM till_shifts WHERE opened_by = ? AND status = 'open'",
    [userId],
  );
}
