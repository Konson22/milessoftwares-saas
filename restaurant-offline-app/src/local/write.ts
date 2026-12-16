import type { SQLiteDatabase } from 'expo-sqlite';

import { hashPassword } from '@/db/password';
import { AppError } from '@/lib/errors';
import type { ActionResult } from '@/lib/pages';
import { isoDate, quantityText, stepDate } from '@/lib/format';
import {
  MAX_PARTS,
  PAYMENT_METHODS,
  amount,
  clockOf,
  context,
  dateOf,
  invalid,
  many,
  moveStock,
  nameOf,
  newId,
  nextNumber,
  now,
  one,
  openTill,
  optionalText,
  passwordOf,
  positiveInt,
  quantityMilli,
  queryOf,
  reasonOf,
  requireAdmin,
  run,
  signedInt,
  text,
  tx,
  unitOf,
  usernameOf,
} from '@/local/common';
import { expectedCash } from '@/local/read';
import type { Role } from '@/local/session';

type Body = Record<string, unknown>;

const bodyOf = (data: unknown): Body => (data && typeof data === 'object' ? (data as Body) : {});

interface OpenLine {
  id: string;
  menu_item_id: string;
  quantity: number;
  name: string;
  kind: 'dish' | 'drink';
  price_minor: number;
  kitchen_ticket_id: string | null;
  voided_at: string | null;
  bill_id: string | null;
}

async function lines(db: SQLiteDatabase, orderId: string) {
  return many<OpenLine>(
    db,
    `SELECT l.id, l.menu_item_id, l.quantity, l.kitchen_ticket_id, l.voided_at, l.bill_id, m.name, m.kind, m.price_minor
     FROM order_lines l JOIN menu_items m ON m.id = l.menu_item_id WHERE l.order_id = ?`,
    [orderId],
  );
}

function unbilled(rows: OpenLine[]) {
  return rows.filter((line) => !line.voided_at && !line.bill_id && line.kitchen_ticket_id);
}

async function requireOpenOrder(db: SQLiteDatabase, id: string) {
  const order = await one<{ id: string; status: string; service: string; customer_name: string | null; dining_table_id: string | null }>(
    db,
    'SELECT id, status, service, customer_name, dining_table_id FROM orders WHERE id = ?',
    [id],
  );
  if (!order) throw new AppError('That order is not on this device.', 404);
  if (order.status !== 'open') invalid({ payment_method: 'This order is already closed.' });
  return order;
}

async function openOrder(db: SQLiteDatabase, userId: string, body: Body): Promise<ActionResult> {
  const service = text(body.service);
  if (service !== 'dine_in' && service !== 'takeaway') invalid({ service: 'Choose a table or a takeaway.' });
  if (service === 'dine_in') {
    const tableId = text(body.dining_table_id);
    if (!tableId) invalid({ dining_table_id: 'Choose a table.' });
    const table = await one<{ id: string; active: number }>(db, 'SELECT id, active FROM dining_tables WHERE id = ?', [tableId]);
    if (!table || table.active !== 1) invalid({ dining_table_id: 'That table is not in use.' });
    const existing = await one<{ id: string }>(db, "SELECT id FROM orders WHERE dining_table_id = ? AND status = 'open'", [tableId]);
    if (existing) return { message: 'That table already has an order.', redirect: `orders/${existing.id}` };
    const guests = body.guests === null || body.guests === undefined || text(body.guests) === '' ? null : positiveInt(body.guests, 'guests', 100);
    const id = newId();
    const number = await nextNumber(db, 'order', 'O-');
    await run(db, `INSERT INTO orders (id, number, service, dining_table_id, guests, customer_name, status, opened_by, opened_at) VALUES (?, ?, 'dine_in', ?, ?, NULL, 'open', ?, ?)`, [
      id,
      number,
      tableId,
      guests,
      userId,
      now(),
    ]);
    return { message: `Order ${number} opened.`, redirect: `orders/${id}` };
  }
  const id = newId();
  const number = await nextNumber(db, 'order', 'O-');
  const customer = optionalText(body.customer_name);
  if (customer && customer.length > 255) invalid({ customer_name: 'That name is too long.' });
  await run(db, `INSERT INTO orders (id, number, service, dining_table_id, guests, customer_name, status, opened_by, opened_at) VALUES (?, ?, 'takeaway', NULL, NULL, ?, 'open', ?, ?)`, [
    id,
    number,
    customer,
    userId,
    now(),
  ]);
  return { message: `Takeaway ${number} opened.`, redirect: `orders/${id}` };
}

async function addLines(db: SQLiteDatabase, userId: string, orderId: string, body: Body): Promise<ActionResult> {
  await requireOpenOrder(db, orderId);
  const rows = body.lines;
  if (!Array.isArray(rows) || rows.length === 0) invalid({ lines: 'Add at least one item.' });
  const stamp = now();
  for (const row of rows) {
    if (!row || typeof row !== 'object') invalid({ lines: 'Check the lines.' });
    const line = row as Body;
    const itemId = text(line.item_id);
    const item = await one<{ id: string; active: number }>(db, 'SELECT id, active FROM menu_items WHERE id = ?', [itemId]);
    if (!item || item.active !== 1) invalid({ lines: 'Something on this order is no longer on the menu.' });
    const quantity = positiveInt(line.quantity, 'lines', 99);
    const note = optionalText(line.note);
    if (note && note.length > 160) invalid({ lines: 'A note is too long.' });
    await run(db, `INSERT INTO order_lines (id, order_id, menu_item_id, quantity, note, kitchen_ticket_id, added_by, added_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?)`, [
      newId(),
      orderId,
      itemId,
      quantity,
      note,
      userId,
      stamp,
    ]);
  }
  return { message: null, redirect: null };
}

async function removeLine(db: SQLiteDatabase, orderId: string, lineId: string): Promise<ActionResult> {
  await requireOpenOrder(db, orderId);
  const line = await one<{ id: string; kitchen_ticket_id: string | null; voided_at: string | null }>(db, 'SELECT id, kitchen_ticket_id, voided_at FROM order_lines WHERE id = ? AND order_id = ?', [
    lineId,
    orderId,
  ]);
  if (!line || line.voided_at) invalid({ lines: 'That line is not on the order.' });
  if (line.kitchen_ticket_id) invalid({ lines: 'The kitchen already has it. Void it instead.' });
  await run(db, 'DELETE FROM order_lines WHERE id = ?', [lineId]);
  return { message: 'Taken off.', redirect: null };
}

async function send(db: SQLiteDatabase, userId: string, orderId: string): Promise<ActionResult> {
  await requireOpenOrder(db, orderId);
  const waiting = await many<{ id: string }>(db, 'SELECT id FROM order_lines WHERE order_id = ? AND kitchen_ticket_id IS NULL AND voided_at IS NULL', [orderId]);
  if (waiting.length === 0) invalid({ lines: 'Nothing new to send.' });
  const ticketId = newId();
  const number = await nextNumber(db, 'kitchen', 'KT-');
  const stamp = now();
  await run(db, `INSERT INTO kitchen_tickets (id, order_id, number, status, sent_by, sent_at) VALUES (?, ?, ?, 'preparing', ?, ?)`, [ticketId, orderId, number, userId, stamp]);
  await run(db, `UPDATE order_lines SET kitchen_ticket_id = ? WHERE order_id = ? AND kitchen_ticket_id IS NULL AND voided_at IS NULL`, [ticketId, orderId]);
  return { message: `Ticket ${number} sent to the kitchen.`, redirect: null };
}

async function move(db: SQLiteDatabase, orderId: string, body: Body): Promise<ActionResult> {
  const order = await requireOpenOrder(db, orderId);
  const tableId = text(body.dining_table_id);
  if (!tableId) invalid({ dining_table_id: 'Choose a table.' });
  if (order.dining_table_id === tableId) return { message: null, redirect: null };
  const table = await one<{ active: number }>(db, 'SELECT active FROM dining_tables WHERE id = ?', [tableId]);
  if (!table || table.active !== 1) invalid({ dining_table_id: 'That table is not in use.' });
  const taken = await one(db, "SELECT id FROM orders WHERE dining_table_id = ? AND status = 'open'", [tableId]);
  if (taken) invalid({ dining_table_id: 'That table already has an order.' });
  await run(db, "UPDATE orders SET dining_table_id = ?, service = 'dine_in' WHERE id = ?", [tableId, orderId]);
  return { message: 'Moved.', redirect: null };
}

async function voidLine(db: SQLiteDatabase, userId: string, orderId: string, lineId: string, body: Body): Promise<ActionResult> {
  await requireOpenOrder(db, orderId);
  const reason = reasonOf(body.reason);
  const line = await one<{ kitchen_ticket_id: string | null; voided_at: string | null; bill_id: string | null }>(
    db,
    'SELECT kitchen_ticket_id, voided_at, bill_id FROM order_lines WHERE id = ? AND order_id = ?',
    [lineId, orderId],
  );
  if (!line || line.voided_at) invalid({ reason: 'That line is already voided.' });
  if (!line.kitchen_ticket_id) invalid({ reason: 'Take it off instead: the kitchen does not have it yet.' });
  if (line.bill_id) invalid({ reason: 'That line is already on a bill.' });
  await run(db, 'UPDATE order_lines SET voided_by = ?, voided_at = ?, void_reason = ? WHERE id = ?', [userId, now(), reason, lineId]);
  return { message: 'Voided.', redirect: null };
}

async function cancel(db: SQLiteDatabase, userId: string, orderId: string, body: Body): Promise<ActionResult> {
  await requireOpenOrder(db, orderId);
  const reason = reasonOf(body.reason);
  const rows = await lines(db, orderId);
  if (rows.some((line) => line.bill_id)) invalid({ reason: 'This order has a bill. Void the bill instead.' });
  await run(db, 'DELETE FROM order_lines WHERE order_id = ? AND kitchen_ticket_id IS NULL AND voided_at IS NULL', [orderId]);
  await run(db, 'UPDATE order_lines SET voided_by = ?, voided_at = ?, void_reason = ? WHERE order_id = ? AND voided_at IS NULL', [userId, now(), reason, orderId]);
  await run(db, "UPDATE orders SET status = 'cancelled', closed_by = ?, closed_at = ?, cancel_reason = ? WHERE id = ?", [userId, now(), reason, orderId]);
  return { message: 'Order cancelled.', redirect: 'orders' };
}

function discountOf(subtotal: number, body: Body) {
  const raw = text(body.discount);
  if (!raw) return { minor: 0, reason: null as string | null };
  const reason = reasonOf(body.discount_reason, 'discount_reason');
  if (text(body.discount_type) === 'percent') {
    if (!/^\d{1,3}$/.test(raw)) invalid({ discount: 'A whole percentage, from 1 to 100.' });
    const percent = Number(raw);
    if (percent < 1 || percent > 100) invalid({ discount: 'A whole percentage, from 1 to 100.' });
    return { minor: Math.round((subtotal * percent) / 100), reason };
  }
  const minor = amount(raw, 'discount');
  if (minor === null || minor < 1) invalid({ discount: 'Enter an amount.' });
  if (minor > subtotal) invalid({ discount: 'The discount is more than this part.' });
  return { minor, reason };
}

async function takeDrinks(db: SQLiteDatabase, rows: OpenLine[], billId: string, userId: string) {
  let cost = 0;
  for (const line of rows) {
    if (line.kind !== 'drink') continue;
    const level = await one<{ quantity: number; average_cost_minor: number }>(db, 'SELECT quantity, average_cost_minor FROM stock_levels WHERE menu_item_id = ?', [line.menu_item_id]);
    const onHand = level?.quantity ?? 0;
    if (onHand < line.quantity) invalid({ payment_method: `${line.name} has ${onHand} on hand, not ${line.quantity}.` });
  }
  for (const line of rows) {
    if (line.kind !== 'drink') continue;
    const level = await one<{ average_cost_minor: number }>(db, 'SELECT average_cost_minor FROM stock_levels WHERE menu_item_id = ?', [line.menu_item_id]);
    const unit = level?.average_cost_minor ?? 0;
    await moveStock(db, line.menu_item_id, -line.quantity, unit, 'sale', null, null, userId, billId, null);
    cost += unit * line.quantity;
  }
  return cost;
}

async function pay(db: SQLiteDatabase, userId: string, orderId: string, body: Body): Promise<ActionResult> {
  const order = await requireOpenOrder(db, orderId);
  const method = text(body.payment_method);
  if (!PAYMENT_METHODS.some((item) => item.value === method)) invalid({ payment_method: 'Choose how they paid.' });
  const rows = await lines(db, orderId);
  if (rows.some((line) => !line.voided_at && !line.kitchen_ticket_id)) invalid({ payment_method: 'Send the new lines to the kitchen, or take them off, before the bill.' });
  const open = unbilled(rows);
  if (open.length === 0) invalid({ payment_method: 'Nothing to bill: cancel the order instead.' });
  const till = await openTill(db, userId);
  if (!till) invalid({ payment_method: 'Open your shift before taking a bill.' });

  const kept = await many<{ parts: number | null; subtotal_minor: number; status: string }>(db, 'SELECT parts, subtotal_minor, status FROM bills WHERE order_id = ? AND status = ?', [
    orderId,
    'paid',
  ]);
  const shares = kept.filter((bill) => bill.parts !== null);
  const running = shares[0]?.parts ?? null;
  const subtotal = open.reduce((sum, line) => sum + line.quantity * line.price_minor, 0);
  const due = Math.max(subtotal - shares.reduce((sum, bill) => sum + bill.subtotal_minor, 0), 0);

  const lineIds = Array.isArray(body.line_ids) ? body.line_ids.map((id) => text(id)).filter(Boolean) : null;
  const partsRaw = body.parts;
  let chosen = open;
  let share: { part: number; parts: number; amount: number; label: string } | null = null;
  let closes = true;

  if (lineIds && lineIds.length > 0) {
    if (running !== null) invalid({ line_ids: `This bill is being paid in ${running} equal shares: take the next share.` });
    const unique = [...new Set(lineIds)];
    chosen = open.filter((line) => unique.includes(line.id));
    if (chosen.length !== unique.length) invalid({ line_ids: 'Choose what this part pays for, from what is still to pay.' });
    closes = chosen.length === open.length;
  } else if ((partsRaw !== undefined && partsRaw !== null) || running !== null) {
    const rest = partsRaw === undefined || partsRaw === null;
    const parts = rest ? running : positiveInt(partsRaw, 'parts', MAX_PARTS);
    if (parts === null || parts < 2) invalid({ parts: `Split in 2 to ${MAX_PARTS} shares.` });
    if (running !== null && running !== parts) invalid({ parts: `This bill is being split in ${running}: take the next of those shares.` });
    const part = shares.length + 1;
    closes = rest || part >= parts;
    const amountMinor = closes ? due : Math.floor(due / (parts - part + 1));
    const label = part >= parts || !closes ? `Share ${part} of ${parts}` : `Shares ${part} to ${parts} of ${parts}`;
    share = { part, parts, amount: amountMinor, label };
    chosen = closes ? open : [];
  }

  const partSubtotal = share ? share.amount : chosen.reduce((sum, line) => sum + line.quantity * line.price_minor, 0);
  const discount = discountOf(partSubtotal, body);
  const total = partSubtotal - discount.minor;
  let tendered: number | null = null;
  let change = 0;
  if (method === 'cash' && body.amount_tendered !== null && text(body.amount_tendered) !== '') {
    tendered = amount(body.amount_tendered, 'amount_tendered');
    if (tendered !== null && tendered < total) invalid({ amount_tendered: 'That is less than the bill.' });
    change = tendered === null ? 0 : tendered - total;
  }
  const reference = method === 'cash' ? null : optionalText(body.payment_reference);
  if (reference && reference.length > 64) invalid({ payment_reference: 'That reference is too long.' });

  const billId = newId();
  const number = await nextNumber(db, 'bill', 'B-');
  const stamp = now();
  await run(
    db,
    `INSERT INTO bills (id, order_id, till_shift_id, number, subtotal_minor, discount_minor, discount_reason, discounted_by, part, parts, total_minor, cost_minor, payment_method, tendered_minor, change_minor, payment_reference, customer_name, status, paid_by, paid_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, 'paid', ?, ?)`,
    [
      billId,
      orderId,
      till.id,
      number,
      partSubtotal,
      discount.minor,
      discount.minor > 0 ? discount.reason : null,
      discount.minor > 0 ? userId : null,
      share?.part ?? null,
      share?.parts ?? null,
      total,
      method,
      tendered,
      change,
      reference,
      order.customer_name,
      userId,
      stamp,
    ],
  );

  const cost = await takeDrinks(db, chosen, billId, userId);
  if (share) {
    await run(db, `INSERT INTO bill_lines (id, bill_id, menu_item_id, name, quantity, unit_price_minor, total_minor, cost_minor) VALUES (?, ?, NULL, ?, 1, ?, ?, ?)`, [
      newId(),
      billId,
      share.label,
      partSubtotal,
      partSubtotal,
      cost,
    ]);
  } else {
    const grouped = new Map<string, { name: string; quantity: number; price: number; total: number }>();
    for (const line of chosen) {
      const current = grouped.get(line.menu_item_id);
      if (current) {
        current.quantity += line.quantity;
        current.total += line.quantity * line.price_minor;
      } else grouped.set(line.menu_item_id, { name: line.name, quantity: line.quantity, price: line.price_minor, total: line.quantity * line.price_minor });
    }
    for (const [itemId, line] of grouped) {
      await run(db, `INSERT INTO bill_lines (id, bill_id, menu_item_id, name, quantity, unit_price_minor, total_minor, cost_minor) VALUES (?, ?, ?, ?, ?, ?, ?, 0)`, [
        newId(),
        billId,
        itemId,
        line.name,
        line.quantity,
        line.price,
        line.total,
      ]);
    }
  }
  await run(db, 'UPDATE bills SET cost_minor = ? WHERE id = ?', [cost, billId]);
  if (chosen.length > 0) {
    await run(db, `UPDATE order_lines SET bill_id = ? WHERE id IN (${chosen.map(() => '?').join(',')})`, [billId, ...chosen.map((line) => line.id)]);
  }
  if (closes) await run(db, "UPDATE orders SET status = 'paid', closed_by = ?, closed_at = ? WHERE id = ?", [userId, stamp, orderId]);
  const shareNote = share ? ` (share ${share.part} of ${share.parts})` : '';
  return { message: `Bill ${number} taken${shareNote}.`, redirect: null };
}

async function voidBill(db: SQLiteDatabase, userId: string, billId: string, body: Body): Promise<ActionResult> {
  const reason = reasonOf(body.reason);
  const bill = await one<{ id: string; status: string; payment_method: string; total_minor: number; order_id: string; number: string }>(
    db,
    'SELECT id, status, payment_method, total_minor, order_id, number FROM bills WHERE id = ?',
    [billId],
  );
  if (!bill) throw new AppError('That bill is not on this device.', 404);
  if (bill.status !== 'paid') invalid({ reason: `Bill ${bill.number} is already voided.` });
  let refundTill: string | null = null;
  if (bill.payment_method === 'cash' && bill.total_minor > 0) {
    const till = await openTill(db, userId);
    if (!till) invalid({ reason: 'Open your shift: the cash is given back from it.' });
    refundTill = till.id;
  }
  const sold = await many<{ menu_item_id: string; quantity: number; unit_cost_minor: number }>(
    db,
    "SELECT menu_item_id, quantity, unit_cost_minor FROM stock_movements WHERE bill_id = ? AND type = 'sale'",
    [billId],
  );
  for (const movement of sold) {
    await moveStock(db, movement.menu_item_id, -movement.quantity, movement.unit_cost_minor, 'bill_void', null, null, userId, billId, null);
  }
  await run(db, "UPDATE bills SET status = 'voided', voided_by = ?, voided_at = ?, void_reason = ?, refund_till_shift_id = ? WHERE id = ?", [
    userId,
    now(),
    reason,
    refundTill,
    billId,
  ]);
  const order = await one<{ status: string }>(db, 'SELECT status FROM orders WHERE id = ?', [bill.order_id]);
  if (order?.status === 'open') await run(db, 'UPDATE order_lines SET bill_id = NULL WHERE bill_id = ?', [billId]);
  return { message: `Bill ${bill.number} voided.`, redirect: null };
}

async function kitchenAct(db: SQLiteDatabase, ticketId: string, action: 'ready' | 'served' | 'clear'): Promise<ActionResult> {
  const ticket = await one<{ id: string; status: string; order_id: string }>(db, 'SELECT id, status, order_id FROM kitchen_tickets WHERE id = ?', [ticketId]);
  if (!ticket || (ticket.status !== 'preparing' && ticket.status !== 'ready')) invalid({ ticket: 'That ticket is no longer on the kitchen screen.' });
  if (action === 'clear') {
    const live = await one<{ n: number }>(db, 'SELECT COUNT(*) AS n FROM order_lines WHERE kitchen_ticket_id = ? AND voided_at IS NULL', [ticketId]);
    if ((live?.n ?? 0) > 0) invalid({ ticket: 'This ticket still has something to make.' });
    await run(db, "UPDATE kitchen_tickets SET status = 'cleared' WHERE id = ?", [ticketId]);
    return { message: 'Cleared.', redirect: null };
  }
  if (action === 'ready') {
    if (ticket.status !== 'preparing') return { message: null, redirect: null };
    await run(db, "UPDATE kitchen_tickets SET status = 'ready', ready_at = ? WHERE id = ?", [now(), ticketId]);
    return { message: 'Ready.', redirect: null };
  }
  if (ticket.status !== 'ready') invalid({ ticket: 'Mark it ready before it is served.' });
  await run(db, "UPDATE kitchen_tickets SET status = 'served', served_at = ? WHERE id = ?", [now(), ticketId]);
  return { message: 'Served.', redirect: null };
}

async function openShift(db: SQLiteDatabase, userId: string, body: Body): Promise<ActionResult> {
  if (await openTill(db, userId)) invalid({ opening_float: 'You already have a shift open.' });
  const float = body.opening_float === null || text(body.opening_float) === '' ? 0 : amount(body.opening_float, 'opening_float');
  const id = newId();
  const number = await nextNumber(db, 'till', 'T-');
  await run(db, `INSERT INTO till_shifts (id, number, status, opening_float_minor, opened_by, opened_at) VALUES (?, ?, 'open', ?, ?, ?)`, [id, number, float ?? 0, userId, now()]);
  return { message: `Shift ${number} started.`, redirect: null };
}

async function closeShift(db: SQLiteDatabase, userId: string, role: Role, tillId: string, body: Body): Promise<ActionResult> {
  const till = await one<{ id: string; status: string; opened_by: string; opening_float_minor: number; number: string }>(
    db,
    'SELECT id, status, opened_by, opening_float_minor, number FROM till_shifts WHERE id = ?',
    [tillId],
  );
  if (!till) throw new AppError('That shift is not on this device.', 404);
  if (till.status !== 'open') invalid({ counted_cash: 'This shift is already closed.' });
  if (till.opened_by !== userId && role !== 'global_admin') invalid({ counted_cash: 'Only the person who opened this shift can close it.' });
  const counted = amount(body.counted_cash, 'counted_cash');
  if (counted === null) invalid({ counted_cash: 'Count the cash in the drawer.' });
  const expected = (await expectedCash(db, tillId, till.opening_float_minor)).expected;
  const note = optionalText(body.closing_note);
  if (counted !== expected && !note) invalid({ closing_note: 'The count differs from what is expected: say why.' });
  if (note && note.length > 255) invalid({ closing_note: 'That note is too long.' });
  await run(db, "UPDATE till_shifts SET status = 'closed', closed_by = ?, closed_at = ?, expected_cash_minor = ?, counted_cash_minor = ?, closing_note = ? WHERE id = ?", [
    userId,
    now(),
    expected,
    counted,
    note,
    tillId,
  ]);
  return { message: `Shift ${till.number} closed.`, redirect: 'tills' };
}

async function saveMenu(db: SQLiteDatabase, role: Role, id: string | null, body: Body): Promise<ActionResult> {
  requireAdmin(role);
  const kind = text(body.kind);
  if (kind !== 'dish' && kind !== 'drink') invalid({ kind: 'Choose a dish or a drink.' });
  const name = nameOf(body.name, 'name', 'the name');
  const section = optionalText(body.section);
  if (section && section.length > 64) invalid({ section: 'That section name is too long.' });
  const unit = optionalText(body.unit) ?? (kind === 'drink' ? 'bottle' : 'plate');
  if (unit.length > 32) invalid({ unit: 'That unit is too long.' });
  const price = amount(body.price, 'price');
  if (price === null) invalid({ price: 'Enter a price.' });
  const barcode = kind === 'drink' ? optionalText(body.barcode) : null;
  if (barcode && barcode.length > 64) invalid({ barcode: 'That barcode is too long.' });
  if (barcode) {
    const taken = await one<{ id: string }>(db, 'SELECT id FROM menu_items WHERE barcode = ? AND id != ?', [barcode, id ?? '']);
    if (taken) invalid({ barcode: 'Another item already has that barcode.' });
  }
  const reorderRaw = kind === 'drink' ? text(body.reorder_level) : '';
  const reorderLevel = reorderRaw === '' || reorderRaw === '0' ? 0 : positiveInt(reorderRaw, 'reorder_level', 100000);
  const active = body.active === false ? 0 : 1;
  if (id) {
    const current = await one<{ kind: string }>(db, 'SELECT kind FROM menu_items WHERE id = ?', [id]);
    if (!current) throw new AppError('That item is not on the menu.', 404);
    const stocked = await one(db, 'SELECT menu_item_id FROM stock_levels WHERE menu_item_id = ?', [id]);
    if (stocked && kind === 'dish') invalid({ kind: 'It has been stocked, so it stays a drink.' });
    await run(db, 'UPDATE menu_items SET kind = ?, name = ?, section = ?, unit = ?, price_minor = ?, barcode = ?, reorder_level = ?, active = ?, updated_at = ? WHERE id = ?', [
      kind,
      name,
      section,
      unit,
      price,
      barcode,
      reorderLevel,
      active,
      now(),
      id,
    ]);
    return { message: 'Saved.', redirect: null };
  }
  await run(db, `INSERT INTO menu_items (id, kind, name, section, unit, price_minor, barcode, reorder_level, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`, [
    newId(),
    kind,
    name,
    section,
    unit,
    price,
    barcode,
    reorderLevel,
    active,
    now(),
    now(),
  ]);
  return { message: `${name} added.`, redirect: 'menu' };
}

async function saveTable(db: SQLiteDatabase, id: string | null, body: Body): Promise<ActionResult> {
  const name = text(body.name);
  if (!name) invalid({ name: 'Enter a name.' });
  if (name.length > 32) invalid({ name: 'Use at most 32 characters.' });
  const area = optionalText(body.area);
  if (area && area.length > 32) invalid({ area: 'Use at most 32 characters.' });
  const seats = positiveInt(body.seats, 'seats', 99);
  const active = body.active === false ? 0 : 1;
  const taken = await one<{ id: string }>(db, 'SELECT id FROM dining_tables WHERE name = ? AND id != ?', [name, id ?? '']);
  if (taken) invalid({ name: 'A table already has that name.' });
  if (id) {
    const current = await one<{ id: string }>(db, 'SELECT id FROM dining_tables WHERE id = ?', [id]);
    if (!current) throw new AppError('That table is not on this device.', 404);
    if (active === 0) {
      const serving = await one(db, "SELECT id FROM orders WHERE dining_table_id = ? AND status = 'open'", [id]);
      if (serving) invalid({ active: 'This table is being served. Close the order first.' });
    }
    await run(db, 'UPDATE dining_tables SET name = ?, area = ?, seats = ?, active = ? WHERE id = ?', [name, area, seats, active, id]);
    return { message: 'Saved.', redirect: null };
  }
  await run(db, 'INSERT INTO dining_tables (id, name, area, seats, active) VALUES (?, ?, ?, ?, ?)', [newId(), name, area, seats, active]);
  return { message: `Table ${name} added.`, redirect: null };
}

async function openingStock(db: SQLiteDatabase, userId: string, itemId: string, body: Body): Promise<ActionResult> {
  const item = await one<{ name: string; kind: string }>(db, 'SELECT name, kind FROM menu_items WHERE id = ?', [itemId]);
  if (!item || item.kind !== 'drink') throw new AppError('That drink is not on the menu.', 404);
  const quantity = positiveInt(body.quantity, 'quantity', 100000);
  const cost = amount(body.unit_cost, 'unit_cost');
  if (cost === null) invalid({ unit_cost: 'Enter the cost of one.' });
  const note = optionalText(body.note);
  await moveStock(db, itemId, quantity, cost, 'opening', null, note, userId, null, null);
  return { message: `${item.name} added.`, redirect: null };
}

async function adjustStock(db: SQLiteDatabase, userId: string, itemId: string, body: Body): Promise<ActionResult> {
  const item = await one<{ kind: string }>(db, 'SELECT kind FROM menu_items WHERE id = ?', [itemId]);
  if (!item || item.kind !== 'drink') throw new AppError('That drink is not on the menu.', 404);
  const change = signedInt(body.change, 'change');
  const reason = text(body.reason);
  if (reason !== 'count' && reason !== 'write_off') invalid({ reason: 'Choose why.' });
  const level = await one<{ quantity: number; average_cost_minor: number }>(db, 'SELECT quantity, average_cost_minor FROM stock_levels WHERE menu_item_id = ?', [itemId]);
  if ((level?.quantity ?? 0) + change < 0) invalid({ change: 'That would take it below zero.' });
  const note = optionalText(body.note);
  await moveStock(db, itemId, change, level?.average_cost_minor ?? 0, reason === 'write_off' ? 'write_off' : 'count', reason, note, userId, null, null);
  return { message: 'Stock updated.', redirect: null };
}

async function receiveDelivery(db: SQLiteDatabase, userId: string, body: Body): Promise<ActionResult> {
  const supplier = text(body.supplier_name);
  if (!supplier) invalid({ supplier_name: 'Enter the supplier.' });
  if (supplier.length > 255) invalid({ supplier_name: 'That name is too long.' });
  const reference = optionalText(body.supplier_reference);
  if (reference && reference.length > 128) invalid({ supplier_reference: 'That reference is too long.' });
  const note = optionalText(body.note);
  const rows = body.lines;
  if (!Array.isArray(rows) || rows.length === 0) invalid({ lines: 'Add each drink that came in.' });
  const parsed: { itemId: string; quantity: number; cost: number }[] = [];
  for (const row of rows) {
    if (!row || typeof row !== 'object') invalid({ lines: 'Check the drinks.' });
    const line = row as Body;
    const item = await one<{ id: string; kind: string }>(db, 'SELECT id, kind FROM menu_items WHERE id = ?', [text(line.item_id)]);
    if (!item || item.kind !== 'drink') invalid({ lines: 'One of these is not a drink on the menu.' });
    const quantity = positiveInt(line.quantity, 'lines', 100000);
    const cost = amount(line.unit_cost, 'lines');
    if (cost === null) invalid({ lines: 'Enter the cost of each drink.' });
    parsed.push({ itemId: item.id, quantity, cost });
  }
  const id = newId();
  const number = await nextNumber(db, 'delivery', 'D-');
  const total = parsed.reduce((sum, line) => sum + line.quantity * line.cost, 0);
  await run(db, `INSERT INTO stock_deliveries (id, number, supplier_name, supplier_reference, received_on, received_by, note, total_minor) VALUES (?, ?, ?, ?, ?, ?, ?, ?)`, [
    id,
    number,
    supplier,
    reference,
    isoDate(),
    userId,
    note,
    total,
  ]);
  for (const line of parsed) {
    await run(db, `INSERT INTO stock_delivery_lines (id, delivery_id, menu_item_id, quantity, unit_cost_minor, total_minor) VALUES (?, ?, ?, ?, ?, ?)`, [
      newId(),
      id,
      line.itemId,
      line.quantity,
      line.cost,
      line.quantity * line.cost,
    ]);
    await moveStock(db, line.itemId, line.quantity, line.cost, 'delivery', null, note, userId, null, id);
  }
  return { message: `Delivery ${number} received.`, redirect: `stock/deliveries/${id}` };
}

function moneyAmount(value: unknown, field: string) {
  const minor = amount(value, field);
  if (minor === null || minor <= 0) invalid({ [field]: 'Enter an amount.' });
  return minor;
}

function profileOf(body: Body) {
  const phone = optionalText(body.phone);
  if (phone && phone.length > 32) invalid({ phone: 'That phone number is too long.' });
  const job = optionalText(body.job_title);
  if (job && (job.length < 2 || job.length > 80)) invalid({ job_title: 'Enter the job, up to 80 characters.' });
  const salary = body.salary === '' || body.salary === null || body.salary === undefined ? 0 : amount(body.salary, 'salary');
  if (salary === null || salary < 0) invalid({ salary: 'Enter the salary, or leave it blank.' });
  const period = text(body.pay_period) || 'month';
  if (period !== 'month' && period !== 'week' && period !== 'day') invalid({ pay_period: 'Choose how often the salary is paid.' });
  const hired = text(body.hired_on) === '' ? null : dateOf(body.hired_on, 'hired_on');
  return { phone, job, salary, period, hired };
}

async function saveStaff(db: SQLiteDatabase, actorId: string, role: Role, id: string | null, body: Body): Promise<ActionResult> {
  requireAdmin(role);
  const name = nameOf(body.name);
  const username = usernameOf(body.username);
  const nextRole = text(body.role);
  if (nextRole !== 'global_admin' && nextRole !== 'cashier') invalid({ role: 'Choose global admin or cashier.' });
  const active = body.active === false ? 0 : 1;
  const profile = profileOf(body);
  const taken = await one<{ id: string }>(db, 'SELECT id FROM users WHERE username = ? AND id != ?', [username, id ?? '']);
  if (taken) invalid({ username: 'That username is already in use.' });
  if (id) {
    const current = await one<{ role: string; active: number }>(db, 'SELECT role, active FROM users WHERE id = ?', [id]);
    if (!current) throw new AppError('That person is not on this device.', 404);
    if (id === actorId && active === 0) invalid({ active: 'You cannot turn off the account you are signed in with.' });
    const losingAdmin = current.role === 'global_admin' && current.active === 1 && (nextRole !== 'global_admin' || active === 0);
    if (losingAdmin) {
      const others = await one<{ n: number }>(db, "SELECT COUNT(*) AS n FROM users WHERE role = 'global_admin' AND active = 1 AND id != ?", [id]);
      if ((others?.n ?? 0) === 0) invalid({ role: 'Keep at least one global admin.' });
    }
    const password = typeof body.password === 'string' && body.password.length > 0 ? passwordOf(body.password) : null;
    const columns = [name, username, nextRole, active, profile.phone, profile.job, profile.salary, profile.period, profile.hired];
    if (password) {
      const hashed = await hashPassword(password);
      await run(
        db,
        `UPDATE users SET name = ?, username = ?, role = ?, active = ?, phone = ?, job_title = ?, salary_minor = ?, pay_period = ?, hired_on = ?, password_salt = ?, password_hash = ? WHERE id = ?`,
        [...columns, hashed.salt, hashed.hash, id],
      );
    } else {
      await run(db, 'UPDATE users SET name = ?, username = ?, role = ?, active = ?, phone = ?, job_title = ?, salary_minor = ?, pay_period = ?, hired_on = ? WHERE id = ?', [...columns, id]);
    }
    return { message: 'Saved.', redirect: null };
  }
  const password = passwordOf(body.password);
  const hashed = await hashPassword(password);
  const personId = newId();
  await run(
    db,
    `INSERT INTO users (id, name, username, password_salt, password_hash, role, active, phone, job_title, salary_minor, pay_period, hired_on, created_at)
     VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)`,
    [personId, name, username, hashed.salt, hashed.hash, nextRole, profile.phone, profile.job, profile.salary, profile.period, profile.hired, now()],
  );
  return { message: `${name} can sign in.`, redirect: `staff/${personId}` };
}

async function advanceOutstanding(db: SQLiteDatabase, userId: string) {
  const row = await one<{ n: number }>(
    db,
    `SELECT COALESCE(SUM(CASE WHEN kind = 'advance' THEN amount_minor ELSE -advance_recovered_minor END), 0) AS n FROM staff_payments WHERE user_id = ?`,
    [userId],
  );
  return row?.n ?? 0;
}

async function payStaff(db: SQLiteDatabase, actorId: string, role: Role, userId: string, body: Body): Promise<ActionResult> {
  requireAdmin(role);
  const person = await one<{ name: string }>(db, 'SELECT name FROM users WHERE id = ?', [userId]);
  if (!person) throw new AppError('That person is not on this device.', 404);
  const kind = text(body.kind);
  if (kind !== 'salary' && kind !== 'advance') invalid({ kind: 'Choose salary or an advance.' });
  const paid = moneyAmount(body.amount, 'amount');
  const paidOn = dateOf(body.paid_on, 'paid_on');
  const method = text(body.method);
  if (!PAYMENT_METHODS.some((item) => item.value === method)) invalid({ method: 'Choose how it was paid.' });
  const note = optionalText(body.note);
  if (note && note.length > 255) invalid({ note: 'That note is too long.' });
  let recovered = 0;
  if (kind === 'salary' && text(body.advance_recovered) !== '') {
    recovered = amount(body.advance_recovered, 'advance_recovered') ?? 0;
    if (recovered < 0) invalid({ advance_recovered: 'Enter how much of the advance this salary covers.' });
    const outstanding = await advanceOutstanding(db, userId);
    if (recovered > outstanding) invalid({ advance_recovered: 'That is more than the advance still out.' });
    if (recovered > paid) invalid({ advance_recovered: 'The advance covered cannot be more than the salary paid.' });
  }
  await run(
    db,
    `INSERT INTO staff_payments (id, user_id, kind, amount_minor, advance_recovered_minor, paid_on, method, note, paid_by, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
    [newId(), userId, kind, paid, recovered, paidOn, method, note, actorId, now()],
  );
  return { message: kind === 'advance' ? `Advance recorded for ${person.name}.` : `Salary payment recorded for ${person.name}.`, redirect: null };
}

async function saveAttendance(db: SQLiteDatabase, actorId: string, body: Body): Promise<ActionResult> {
  const userId = text(body.user_id);
  const person = await one<{ id: string }>(db, 'SELECT id FROM users WHERE id = ? AND active = 1', [userId]);
  if (!person) invalid({ user_id: 'Choose someone on the staff.' });
  const workDate = dateOf(body.work_date, 'work_date');
  const shift = text(body.shift);
  if (shift !== 'morning' && shift !== 'evening') invalid({ shift: 'Choose morning or evening.' });
  const status = text(body.status);
  if (status !== 'present' && status !== 'late' && status !== 'absent') invalid({ status: 'Choose present, late, or absent.' });
  const clockIn = status === 'absent' ? null : clockOf(body.clock_in, 'clock_in');
  const clockOut = status === 'absent' ? null : clockOf(body.clock_out, 'clock_out');
  if (clockIn && clockOut && clockOut < clockIn) invalid({ clock_out: 'Clock-out is before clock-in.' });
  const note = optionalText(body.note);
  if (note && note.length > 255) invalid({ note: 'That note is too long.' });
  await run(
    db,
    `INSERT INTO attendance (id, user_id, work_date, shift, status, clock_in, clock_out, note, recorded_by, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
     ON CONFLICT (user_id, work_date, shift) DO UPDATE SET
       status = excluded.status, clock_in = excluded.clock_in, clock_out = excluded.clock_out,
       note = excluded.note, recorded_by = excluded.recorded_by, updated_at = excluded.updated_at`,
    [newId(), userId, workDate, shift, status, clockIn, clockOut, note, actorId, now()],
  );
  return { message: 'Attendance saved.', redirect: null };
}

async function saveCategory(db: SQLiteDatabase, role: Role, body: Body): Promise<ActionResult> {
  requireAdmin(role);
  const name = nameOf(body.name, 'name', 'a category');
  const taken = await one<{ id: string }>(db, 'SELECT id FROM expense_categories WHERE name = ?', [name]);
  if (taken) invalid({ name: 'That category is already there.' });
  await run(db, 'INSERT INTO expense_categories (id, name, active) VALUES (?, ?, 1)', [newId(), name]);
  return { message: `${name} added.`, redirect: null };
}

async function saveExpense(db: SQLiteDatabase, actorId: string, role: Role, body: Body): Promise<ActionResult> {
  requireAdmin(role);
  const categoryId = text(body.category_id);
  const category = await one<{ id: string }>(db, 'SELECT id FROM expense_categories WHERE id = ? AND active = 1', [categoryId]);
  if (!category) invalid({ category_id: 'Choose a category.' });
  const spent = moneyAmount(body.amount, 'amount');
  const spentOn = dateOf(body.spent_on, 'spent_on');
  const note = optionalText(body.note);
  if (note && note.length > 255) invalid({ note: 'That note is too long.' });
  const repeats = body.recurring === true || body.recurring === '1' || body.recurring === 1;
  const every = text(body.every);
  if (repeats && every !== 'week' && every !== 'month') invalid({ every: 'Choose every week or every month.' });
  if (repeats) {
    const seriesId = newId();
    await run(
      db,
      `INSERT INTO expenses (id, category_id, amount_minor, spent_on, note, recurring, every, next_on, active, series_id, recorded_by, created_at)
       VALUES (?, ?, ?, ?, ?, 1, ?, ?, 1, NULL, ?, ?)`,
      [seriesId, categoryId, spent, spentOn, note, every, stepDate(spentOn, every as 'week' | 'month'), actorId, now()],
    );
    await run(
      db,
      `INSERT INTO expenses (id, category_id, amount_minor, spent_on, note, recurring, every, next_on, active, series_id, recorded_by, created_at)
       VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, 1, ?, ?, ?)`,
      [newId(), categoryId, spent, spentOn, note, seriesId, actorId, now()],
    );
    return { message: every === 'week' ? 'Recorded, and it repeats every week.' : 'Recorded, and it repeats every month.', redirect: null };
  }
  await run(
    db,
    `INSERT INTO expenses (id, category_id, amount_minor, spent_on, note, recurring, active, recorded_by, created_at)
     VALUES (?, ?, ?, ?, ?, 0, 1, ?, ?)`,
    [newId(), categoryId, spent, spentOn, note, actorId, now()],
  );
  return { message: 'Expense recorded.', redirect: null };
}

async function recordExpense(db: SQLiteDatabase, actorId: string, role: Role, id: string): Promise<ActionResult> {
  requireAdmin(role);
  const series = await one<{ category_id: string; amount_minor: number; note: string | null; every: string | null; next_on: string | null; active: number; recurring: number }>(
    db,
    'SELECT category_id, amount_minor, note, every, next_on, active, recurring FROM expenses WHERE id = ?',
    [id],
  );
  if (!series || series.recurring !== 1) throw new AppError('That repeating expense is not on this device.', 404);
  if (series.active !== 1 || !series.next_on || (series.every !== 'week' && series.every !== 'month')) invalid({ every: 'This one no longer repeats.' });
  if (series.next_on > isoDate()) invalid({ spent_on: 'It is not due yet.' });
  await run(
    db,
    `INSERT INTO expenses (id, category_id, amount_minor, spent_on, note, recurring, active, series_id, recorded_by, created_at)
     VALUES (?, ?, ?, ?, ?, 0, 1, ?, ?, ?)`,
    [newId(), series.category_id, series.amount_minor, series.next_on, series.note, id, actorId, now()],
  );
  await run(db, 'UPDATE expenses SET next_on = ? WHERE id = ?', [stepDate(series.next_on, series.every), id]);
  return { message: 'This period is recorded.', redirect: null };
}

function noteOf(value: unknown) {
  const note = optionalText(value);
  if (note && note.length > 255) invalid({ note: 'That note is too long.' });
  return note;
}

async function saveInventoryItem(db: SQLiteDatabase, userId: string, id: string | null, body: Body): Promise<ActionResult> {
  const name = nameOf(body.name, 'name', 'the item, such as Rice');
  const low = quantityMilli(body.low, 'low', { allowEmpty: true, allowZero: true });
  const quantity = quantityMilli(body.quantity, 'quantity', { allowEmpty: true, allowZero: true });
  const note = noteOf(body.note);
  if (id === null) {
    const unit = unitOf(body.unit);
    const taken = await one<{ id: string }>(db, 'SELECT id FROM inventory_items WHERE name = ? COLLATE NOCASE', [name]);
    if (taken) invalid({ name: 'That item is already in the store.' });
    const itemId = newId();
    const stamp = now();
    await run(db, 'INSERT INTO inventory_items (id, name, unit, on_hand_milli, low_milli, active, created_at) VALUES (?, ?, ?, ?, ?, 1, ?)', [
      itemId,
      name,
      unit,
      quantity,
      low,
      stamp,
    ]);
    if (quantity > 0) {
      await run(db, 'INSERT INTO inventory_receipts (id, item_id, quantity_milli, note, received_on, received_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        newId(),
        itemId,
        quantity,
        note,
        isoDate(),
        userId,
        stamp,
      ]);
    }
    return { message: `${name} is in the store.`, redirect: null };
  }
  const item = await one<{ id: string; unit: string }>(db, 'SELECT id, unit FROM inventory_items WHERE id = ?', [id]);
  if (!item) throw new AppError('That item is not in the store.', 404);
  const taken = await one<{ id: string }>(db, 'SELECT id FROM inventory_items WHERE name = ? COLLATE NOCASE AND id <> ?', [name, id]);
  if (taken) invalid({ name: 'Another item already has that name.' });
  await run(db, 'UPDATE inventory_items SET name = ?, low_milli = ?, on_hand_milli = on_hand_milli + ? WHERE id = ?', [name, low, quantity, id]);
  if (quantity > 0) {
    const stamp = now();
    await run(db, 'INSERT INTO inventory_receipts (id, item_id, quantity_milli, note, received_on, received_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
      newId(),
      id,
      quantity,
      note,
      isoDate(),
      userId,
      stamp,
    ]);
    return { message: `${quantityText(quantity)} ${item.unit} of ${name} added.`, redirect: null };
  }
  return { message: `${name} is updated.`, redirect: null };
}

async function useInventory(db: SQLiteDatabase, userId: string, body: Body): Promise<ActionResult> {
  const item = await one<{ id: string; name: string; unit: string; on_hand_milli: number }>(
    db,
    'SELECT id, name, unit, on_hand_milli FROM inventory_items WHERE id = ? AND active = 1',
    [text(body.item_id)],
  );
  if (!item) invalid({ item_id: 'Choose an item.' });
  const shift = text(body.shift);
  if (shift !== 'morning' && shift !== 'evening') invalid({ shift: 'Choose the morning or the evening.' });
  const workDate = dateOf(body.work_date, 'work_date');
  if (workDate > isoDate()) invalid({ work_date: 'That day has not happened yet.' });
  const quantity = quantityMilli(body.quantity, 'quantity');
  const note = noteOf(body.note);
  if (item.on_hand_milli < quantity) invalid({ quantity: `Only ${quantityText(item.on_hand_milli)} ${item.unit} of ${item.name} is on hand.` });
  await run(db, 'UPDATE inventory_items SET on_hand_milli = on_hand_milli - ? WHERE id = ?', [quantity, item.id]);
  await run(
    db,
    'INSERT INTO inventory_uses (id, item_id, work_date, shift, quantity_milli, note, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    [newId(), item.id, workDate, shift, quantity, note, userId, now()],
  );
  return { message: `${quantityText(quantity)} ${item.unit} of ${item.name} used.`, redirect: null };
}

async function undoInventoryUse(db: SQLiteDatabase, id: string): Promise<ActionResult> {
  const row = await one<{ id: string; item_id: string; quantity_milli: number }>(
    db,
    'SELECT id, item_id, quantity_milli FROM inventory_uses WHERE id = ?',
    [id],
  );
  if (!row) throw new AppError('That use is not on this device.', 404);
  await run(db, 'UPDATE inventory_items SET on_hand_milli = on_hand_milli + ? WHERE id = ?', [row.quantity_milli, row.item_id]);
  await run(db, 'DELETE FROM inventory_uses WHERE id = ?', [id]);
  return { message: 'That use is undone and the quantity is back in the store.', redirect: null };
}

async function stopExpense(db: SQLiteDatabase, role: Role, id: string): Promise<ActionResult> {
  requireAdmin(role);
  const series = await one<{ id: string }>(db, 'SELECT id FROM expenses WHERE id = ? AND recurring = 1', [id]);
  if (!series) throw new AppError('That repeating expense is not on this device.', 404);
  await run(db, 'UPDATE expenses SET active = 0 WHERE id = ?', [id]);
  return { message: 'It will not repeat again.', redirect: null };
}

/** An action from a screen, applied on this device. */
export async function runAction(method: string, path: string, data: unknown): Promise<ActionResult> {
  const { pathname } = queryOf(path);
  const parts = pathname.split('/').filter(Boolean);
  const body = bodyOf(data);
  return tx(async (db) => {
    const ctx = await context(db);
    const userId = ctx.user.id;
    if (method === 'POST' && pathname === 'orders') return openOrder(db, userId, body);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'lines' && parts[1] && !parts[3]) return addLines(db, userId, parts[1], body);
    if (method === 'DELETE' && parts[0] === 'orders' && parts[2] === 'lines' && parts[3]) return removeLine(db, parts[1], parts[3]);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'send') return send(db, userId, parts[1]);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'move') return move(db, parts[1], body);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'lines' && parts[4] === 'void') return voidLine(db, userId, parts[1], parts[3], body);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'cancel') return cancel(db, userId, parts[1], body);
    if (method === 'POST' && parts[0] === 'orders' && parts[2] === 'pay') return pay(db, userId, parts[1], body);
    if (method === 'POST' && parts[0] === 'bills' && parts[2] === 'void') return voidBill(db, userId, parts[1], body);
    if (method === 'POST' && parts[0] === 'kitchen' && parts[2] === 'ready') return kitchenAct(db, parts[1], 'ready');
    if (method === 'POST' && parts[0] === 'kitchen' && parts[2] === 'served') return kitchenAct(db, parts[1], 'served');
    if (method === 'POST' && parts[0] === 'kitchen' && parts[2] === 'clear') return kitchenAct(db, parts[1], 'clear');
    if (method === 'POST' && pathname === 'tills') return openShift(db, userId, body);
    if (method === 'POST' && parts[0] === 'tills' && parts[2] === 'close') return closeShift(db, userId, ctx.user.role, parts[1], body);
    if (method === 'POST' && pathname === 'menu') return saveMenu(db, ctx.user.role, null, body);
    if (method === 'PUT' && parts[0] === 'menu' && parts[1]) return saveMenu(db, ctx.user.role, parts[1], body);
    if (method === 'POST' && pathname === 'tables') return saveTable(db, null, body);
    if (method === 'PUT' && parts[0] === 'tables' && parts[1]) return saveTable(db, parts[1], body);
    if (method === 'POST' && parts[0] === 'stock' && parts[2] === 'opening') return openingStock(db, userId, parts[1], body);
    if (method === 'POST' && parts[0] === 'stock' && parts[2] === 'adjustments') return adjustStock(db, userId, parts[1], body);
    if (method === 'POST' && pathname === 'stock/deliveries') return receiveDelivery(db, userId, body);
    if (method === 'POST' && pathname === 'staff') return saveStaff(db, userId, ctx.user.role, null, body);
    if (method === 'POST' && parts[0] === 'staff' && parts[2] === 'payments' && parts[1]) return payStaff(db, userId, ctx.user.role, parts[1], body);
    if (method === 'PUT' && parts[0] === 'staff' && parts[1] && !parts[2]) return saveStaff(db, userId, ctx.user.role, parts[1], body);
    if (method === 'POST' && pathname === 'attendance') return saveAttendance(db, userId, body);
    if (method === 'POST' && pathname === 'expense-categories') return saveCategory(db, ctx.user.role, body);
    if (method === 'POST' && pathname === 'expenses') return saveExpense(db, userId, ctx.user.role, body);
    if (method === 'POST' && parts[0] === 'expenses' && parts[2] === 'record' && parts[1]) return recordExpense(db, userId, ctx.user.role, parts[1]);
    if (method === 'POST' && parts[0] === 'expenses' && parts[2] === 'stop' && parts[1]) return stopExpense(db, ctx.user.role, parts[1]);
    if (method === 'POST' && pathname === 'inventory') return saveInventoryItem(db, userId, null, body);
    if (method === 'POST' && parts[0] === 'inventory' && parts[1] === 'uses' && parts[3] === 'undo' && parts[2]) return undoInventoryUse(db, parts[2]);
    if (method === 'POST' && pathname === 'inventory/uses') return useInventory(db, userId, body);
    if (method === 'POST' && parts[0] === 'inventory' && parts[1] && !parts[2]) return saveInventoryItem(db, userId, parts[1], body);
    throw new AppError('That cannot be done on this device.', 404);
  });
}
