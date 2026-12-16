import type { SQLiteDatabase } from 'expo-sqlite';

import { database } from '@/db/database';
import { AppError } from '@/lib/errors';
import { monthBounds, weekBounds } from '@/lib/format';
import type { AppPage } from '@/lib/pages';
import {
  PAYMENT_METHODS,
  STOCK_REASONS,
  context,
  dayOf,
  many,
  methodLabel,
  onDay,
  one,
  page,
  priceInput,
  queryOf,
  requireAdmin,
  type Shared,
} from '@/local/common';

interface OrderCardRow {
  id: string;
  number: string;
  guests: number | null;
  customer_name: string | null;
  opened_at: string;
  opened_by: string;
  total_minor: number;
  has_ready: number;
  dining_table_id: string | null;
}

async function openOrders(db: SQLiteDatabase) {
  return many<OrderCardRow>(
    db,
    `SELECT o.id, o.number, o.guests, o.customer_name, o.opened_at, o.dining_table_id, u.name AS opened_by,
            COALESCE(SUM(CASE WHEN l.voided_at IS NULL THEN l.quantity * m.price_minor ELSE 0 END), 0) AS total_minor,
            EXISTS (SELECT 1 FROM kitchen_tickets t WHERE t.order_id = o.id AND t.status = 'ready') AS has_ready
     FROM orders o
     JOIN users u ON u.id = o.opened_by
     LEFT JOIN order_lines l ON l.order_id = o.id
     LEFT JOIN menu_items m ON m.id = l.menu_item_id
     WHERE o.status = 'open'
     GROUP BY o.id
     ORDER BY o.opened_at`,
  );
}

function card(row: OrderCardRow) {
  return {
    id: row.id,
    number: row.number,
    guests: row.guests,
    customerName: row.customer_name,
    openedAt: row.opened_at,
    openedBy: row.opened_by,
    totalMinor: row.total_minor,
    hasReady: row.has_ready === 1,
  };
}

async function home(db: SQLiteDatabase, ctx: Shared, url: string) {
  const day = dayOf({});
  const open = await one<{ n: number }>(db, "SELECT COUNT(*) AS n FROM orders WHERE status = 'open'");
  const takings = await one<{ n: number; total: number }>(
    db,
    "SELECT COUNT(*) AS n, COALESCE(SUM(total_minor), 0) AS total FROM bills WHERE status = 'paid' AND substr(paid_at, 1, 10) = ?",
    [day],
  );
  const low = await one<{ n: number }>(
    db,
    `SELECT COUNT(*) AS n FROM menu_items m
     LEFT JOIN stock_levels s ON s.menu_item_id = m.id
     WHERE m.kind = 'drink' AND m.active = 1 AND COALESCE(s.quantity, 0) <= m.reorder_level`,
  );
  const lowStore = await one<{ n: number }>(db, 'SELECT COUNT(*) AS n FROM inventory_items WHERE active = 1 AND on_hand_milli <= low_milli');
  const spent =
    ctx.user.role === 'global_admin'
      ? await one<{ total: number }>(db, "SELECT COALESCE(SUM(amount_minor), 0) AS total FROM expenses WHERE recurring = 0 AND spent_on = ?", [day])
      : null;
  return page(
    'home',
    url,
    {
      openOrders: open?.n ?? 0,
      takings: { count: takings?.n ?? 0, totalMinor: takings?.total ?? 0 },
      lowStock: low?.n ?? 0,
      lowInventory: lowStore?.n ?? 0,
      expensesToday: spent ? { totalMinor: spent.total } : null,
    },
    ctx,
  );
}

async function floor(db: SQLiteDatabase, ctx: Shared, url: string) {
  const orders = await openOrders(db);
  const byTable = new Map(orders.filter((order) => order.dining_table_id).map((order) => [order.dining_table_id, order]));
  const tables = await many<{ id: string; name: string; area: string | null; seats: number }>(
    db,
    'SELECT id, name, area, seats FROM dining_tables WHERE active = 1 ORDER BY area, name',
  );
  return page(
    'floor',
    url,
    {
      tables: tables.map((table) => ({ ...table, order: byTable.get(table.id) ? card(byTable.get(table.id)!) : null })),
      takeaways: orders.filter((order) => !order.dining_table_id).map(card),
    },
    ctx,
  );
}

async function ordersIndex(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  const orders = await many<{
    id: string;
    number: string;
    service: 'dine_in' | 'takeaway';
    customer_name: string | null;
    status: 'open' | 'paid' | 'cancelled';
    opened_at: string;
    opened_by: string;
    table_name: string | null;
  }>(
    db,
    `SELECT o.id, o.number, o.service, o.customer_name, o.status, o.opened_at, u.name AS opened_by, t.name AS table_name
     FROM orders o JOIN users u ON u.id = o.opened_by LEFT JOIN dining_tables t ON t.id = o.dining_table_id
     WHERE substr(o.opened_at, 1, 10) = ? ORDER BY o.opened_at DESC`,
    [day],
  );
  const bills = orders.length
    ? await many<{ id: string; order_id: string; number: string; total_minor: number; status: string; paid_at: string }>(
        db,
        `SELECT id, order_id, number, total_minor, status, paid_at FROM bills WHERE order_id IN (${orders.map(() => '?').join(',')}) ORDER BY paid_at`,
        orders.map((order) => order.id),
      )
    : [];
  const last = new Map<string, (typeof bills)[number]>();
  for (const bill of bills) last.set(bill.order_id, bill);
  return page(
    'orders/index',
    url,
    {
      day,
      orders: orders.map((order) => {
        const bill = last.get(order.id);
        return {
          id: order.id,
          number: order.number,
          service: order.service,
          table: order.table_name,
          customerName: order.customer_name,
          status: order.status,
          openedAt: order.opened_at,
          openedBy: order.opened_by,
          bill: bill ? { id: bill.id, number: bill.number, totalMinor: bill.total_minor, status: bill.status } : null,
        };
      }),
    },
    ctx,
  );
}

interface LineRow {
  id: string;
  menu_item_id: string;
  quantity: number;
  note: string | null;
  kitchen_ticket_id: string | null;
  voided_at: string | null;
  void_reason: string | null;
  bill_id: string | null;
  name: string;
  kind: 'dish' | 'drink';
  price_minor: number;
  section: string | null;
  ticket_number: string | null;
  ticket_status: string | null;
  voided_by_name: string | null;
  bill_number: string | null;
}

async function linesOf(db: SQLiteDatabase, orderId: string) {
  return many<LineRow>(
    db,
    `SELECT l.id, l.menu_item_id, l.quantity, l.note, l.kitchen_ticket_id, l.voided_at, l.void_reason, l.bill_id,
            m.name, m.kind, m.price_minor, m.section, t.number AS ticket_number, t.status AS ticket_status,
            v.name AS voided_by_name, b.number AS bill_number
     FROM order_lines l
     JOIN menu_items m ON m.id = l.menu_item_id
     LEFT JOIN kitchen_tickets t ON t.id = l.kitchen_ticket_id
     LEFT JOIN users v ON v.id = l.voided_by
     LEFT JOIN bills b ON b.id = l.bill_id
     WHERE l.order_id = ? ORDER BY l.added_at`,
    [orderId],
  );
}

function lineStatus(line: LineRow): 'new' | 'preparing' | 'ready' | 'served' | 'voided' {
  if (line.voided_at) return 'voided';
  if (line.ticket_status === 'preparing' || line.ticket_status === 'ready' || line.ticket_status === 'served') return line.ticket_status;
  return 'new';
}

interface KeptBill {
  id: string;
  number: string;
  subtotal_minor: number;
  discount_minor: number;
  part: number | null;
  parts: number | null;
  total_minor: number;
  payment_method: string;
  status: string;
  paid_at: string;
}

function billPreview(lines: LineRow[], bills: KeptBill[]) {
  const open = lines.filter((line) => !line.voided_at && !line.bill_id && line.kitchen_ticket_id);
  const grouped = new Map<string, { item_id: string; name: string; quantity: number; unit_price_minor: number; total_minor: number }>();
  for (const line of open) {
    const current = grouped.get(line.menu_item_id);
    const total = line.quantity * line.price_minor;
    if (current) {
      current.quantity += line.quantity;
      current.total_minor += total;
    } else {
      grouped.set(line.menu_item_id, { item_id: line.menu_item_id, name: line.name, quantity: line.quantity, unit_price_minor: line.price_minor, total_minor: total });
    }
  }
  const subtotal = [...grouped.values()].reduce((sum, line) => sum + line.total_minor, 0);
  const shares = bills.filter((bill) => bill.status === 'paid' && bill.parts !== null);
  const paidSubtotal = shares.reduce((sum, bill) => sum + bill.subtotal_minor, 0);
  const due = Math.max(subtotal - paidSubtotal, 0);
  const parts = shares[0]?.parts ?? null;
  return {
    lines: [...grouped.values()],
    lines_open: open.map((line) => ({ id: line.id, name: line.name, quantity: line.quantity, note: line.note, total_minor: line.quantity * line.price_minor })),
    total_minor: due,
    subtotal_minor: subtotal,
    paid_minor: bills.filter((bill) => bill.status === 'paid').reduce((sum, bill) => sum + bill.total_minor, 0),
    shares:
      parts === null
        ? null
        : { parts, paid: shares.length, paid_minor: paidSubtotal, next_minor: shares.length + 1 >= parts ? due : Math.floor(due / (parts - shares.length)) },
  };
}

async function orderShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  const order = await one<{
    id: string;
    number: string;
    service: 'dine_in' | 'takeaway';
    guests: number | null;
    customer_name: string | null;
    status: 'open' | 'paid' | 'cancelled';
    opened_at: string;
    opened_by: string;
    cancel_reason: string | null;
    table_id: string | null;
    table_name: string | null;
  }>(
    db,
    `SELECT o.id, o.number, o.service, o.guests, o.customer_name, o.status, o.opened_at, o.cancel_reason,
            u.name AS opened_by, t.id AS table_id, t.name AS table_name
     FROM orders o JOIN users u ON u.id = o.opened_by LEFT JOIN dining_tables t ON t.id = o.dining_table_id
     WHERE o.id = ?`,
    [id],
  );
  if (!order) throw new AppError('That order is not on this device.', 404);
  const lines = await linesOf(db, id);
  const bills = await many<KeptBill>(
    db,
    'SELECT id, number, subtotal_minor, discount_minor, part, parts, total_minor, payment_method, status, paid_at FROM bills WHERE order_id = ? ORDER BY paid_at',
    [id],
  );
  const last = bills.at(-1) ?? null;
  const till = await one<{ id: string }>(db, "SELECT id FROM till_shifts WHERE opened_by = ? AND status = 'open'", [ctx.user.id]);
  const menu =
    order.status === 'open'
      ? await many<{ id: string; name: string; kind: 'dish' | 'drink'; section: string | null; price_minor: number }>(
          db,
          'SELECT id, name, kind, section, price_minor FROM menu_items WHERE active = 1 ORDER BY section, name',
        )
      : [];
  const freeTables =
    order.status === 'open' && order.service === 'dine_in'
      ? await many<{ id: string; name: string }>(
          db,
          `SELECT id, name FROM dining_tables WHERE active = 1 AND id NOT IN (SELECT dining_table_id FROM orders WHERE status = 'open' AND dining_table_id IS NOT NULL) ORDER BY name`,
        )
      : [];
  return page(
    'orders/show',
    url,
    {
      order: {
        id: order.id,
        number: order.number,
        service: order.service,
        table: order.table_id ? { id: order.table_id, name: order.table_name ?? '' } : null,
        guests: order.guests,
        customerName: order.customer_name,
        status: order.status,
        openedAt: order.opened_at,
        openedBy: order.opened_by,
        cancelReason: order.cancel_reason,
        bill: last ? { id: last.id, number: last.number, totalMinor: last.total_minor, status: last.status } : null,
        bills: bills.map((bill) => ({
          id: bill.id,
          number: bill.number,
          totalMinor: bill.total_minor,
          discountMinor: bill.discount_minor,
          part: bill.part,
          parts: bill.parts,
          paymentMethod: methodLabel(bill.payment_method),
          status: bill.status,
        })),
        lines: lines.map((line) => ({
          id: line.id,
          name: line.name,
          kind: line.kind,
          quantity: line.quantity,
          note: line.note,
          status: lineStatus(line),
          ticket: line.ticket_number,
          voidReason: line.void_reason,
          voidedBy: line.voided_by_name,
          paidOn: line.bill_number,
        })),
      },
      bill: billPreview(lines, bills),
      menu: menu.map((item) => ({ id: item.id, name: item.name, kind: item.kind, section: item.section, priceMinor: item.price_minor })),
      freeTables,
      paymentMethods: PAYMENT_METHODS,
      tillOpen: till !== null,
      can: { void: true, pay: true, discount: true },
    },
    ctx,
  );
}

async function kitchen(db: SQLiteDatabase, ctx: Shared, url: string) {
  const tickets = await many<{
    id: string;
    number: string;
    status: 'preparing' | 'ready';
    sent_at: string;
    ready_at: string | null;
    sent_by: string;
    order_id: string;
    order_number: string;
    service: 'dine_in' | 'takeaway';
    customer_name: string | null;
    table_name: string | null;
  }>(
    db,
    `SELECT t.id, t.number, t.status, t.sent_at, t.ready_at, u.name AS sent_by, o.id AS order_id, o.number AS order_number,
            o.service, o.customer_name, d.name AS table_name
     FROM kitchen_tickets t
     JOIN users u ON u.id = t.sent_by
     JOIN orders o ON o.id = t.order_id
     LEFT JOIN dining_tables d ON d.id = o.dining_table_id
     WHERE t.status IN ('preparing', 'ready')
     ORDER BY t.sent_at`,
  );
  const lines = tickets.length
    ? await many<{ id: string; kitchen_ticket_id: string; name: string; quantity: number; note: string | null; voided_at: string | null }>(
        db,
        `SELECT l.id, l.kitchen_ticket_id, m.name, l.quantity, l.note, l.voided_at
         FROM order_lines l JOIN menu_items m ON m.id = l.menu_item_id
         WHERE l.kitchen_ticket_id IN (${tickets.map(() => '?').join(',')})`,
        tickets.map((ticket) => ticket.id),
      )
    : [];
  return page(
    'kitchen',
    url,
    {
      tickets: tickets.map((ticket) => {
        const own = lines.filter((line) => line.kitchen_ticket_id === ticket.id);
        return {
          id: ticket.id,
          number: ticket.number,
          status: ticket.status,
          sentAt: ticket.sent_at,
          readyAt: ticket.ready_at,
          sentBy: ticket.sent_by,
          order: { id: ticket.order_id, number: ticket.order_number, service: ticket.service, table: ticket.table_name, customerName: ticket.customer_name },
          lines: own.map((line) => ({ id: line.id, name: line.name, quantity: line.quantity, note: line.note, voided: line.voided_at !== null })),
          cancelled: own.length > 0 && own.every((line) => line.voided_at !== null),
        };
      }),
    },
    ctx,
  );
}

async function billsIndex(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  const bills = await many<{
    id: string;
    number: string;
    paid_at: string;
    paid_by: string;
    table_name: string | null;
    customer_name: string | null;
    total_minor: number;
    payment_method: string;
    status: 'paid' | 'voided';
  }>(
    db,
    `SELECT b.id, b.number, b.paid_at, u.name AS paid_by, t.name AS table_name, b.customer_name, b.total_minor, b.payment_method, b.status
     FROM bills b
     JOIN users u ON u.id = b.paid_by
     JOIN orders o ON o.id = b.order_id
     LEFT JOIN dining_tables t ON t.id = o.dining_table_id
     WHERE substr(b.paid_at, 1, 10) = ?
     ORDER BY b.paid_at DESC`,
    [day],
  );
  const kept = bills.filter((bill) => bill.status === 'paid');
  return page(
    'bills/index',
    url,
    {
      day,
      bills: bills.map((bill) => ({
        id: bill.id,
        number: bill.number,
        paidAt: bill.paid_at,
        paidBy: bill.paid_by,
        table: bill.table_name,
        customerName: bill.customer_name,
        totalMinor: bill.total_minor,
        paymentMethod: methodLabel(bill.payment_method),
        status: bill.status,
      })),
      takings: { count: kept.length, totalMinor: kept.reduce((sum, bill) => sum + bill.total_minor, 0) },
    },
    ctx,
  );
}

async function billShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  const bill = await one<{
    id: string;
    number: string;
    status: 'paid' | 'voided';
    paid_at: string;
    paid_by: string;
    order_id: string;
    order_number: string;
    table_name: string | null;
    customer_name: string | null;
    subtotal_minor: number;
    discount_minor: number;
    discount_reason: string | null;
    part: number | null;
    parts: number | null;
    total_minor: number;
    payment_method: string;
    payment_reference: string | null;
    tendered_minor: number | null;
    change_minor: number | null;
    voided_at: string | null;
    voided_by: string | null;
    void_reason: string | null;
  }>(
    db,
    `SELECT b.id, b.number, b.status, b.paid_at, payer.name AS paid_by, o.id AS order_id, o.number AS order_number, t.name AS table_name,
            b.customer_name, b.subtotal_minor, b.discount_minor, b.discount_reason, b.part, b.parts, b.total_minor, b.payment_method,
            b.payment_reference, b.tendered_minor, b.change_minor, b.voided_at, voider.name AS voided_by, b.void_reason
     FROM bills b
     JOIN users payer ON payer.id = b.paid_by
     JOIN orders o ON o.id = b.order_id
     LEFT JOIN dining_tables t ON t.id = o.dining_table_id
     LEFT JOIN users voider ON voider.id = b.voided_by
     WHERE b.id = ?`,
    [id],
  );
  if (!bill) throw new AppError('That bill is not on this device.', 404);
  const lines = await many<{ id: string; name: string; quantity: number; unit_price_minor: number; total_minor: number }>(
    db,
    'SELECT id, name, quantity, unit_price_minor, total_minor FROM bill_lines WHERE bill_id = ?',
    [id],
  );
  return page(
    'bills/show',
    url,
    {
      bill: {
        id: bill.id,
        number: bill.number,
        status: bill.status,
        paidAt: bill.paid_at,
        paidBy: bill.paid_by,
        order: { id: bill.order_id, number: bill.order_number, table: bill.table_name },
        customerName: bill.customer_name,
        subtotalMinor: bill.subtotal_minor,
        discountMinor: bill.discount_minor,
        discountReason: bill.discount_reason,
        part: bill.part,
        parts: bill.parts,
        totalMinor: bill.total_minor,
        paymentMethod: methodLabel(bill.payment_method),
        paymentReference: bill.payment_reference,
        tenderedMinor: bill.tendered_minor,
        changeMinor: bill.change_minor,
        voidedAt: bill.voided_at,
        voidedBy: bill.voided_by,
        voidReason: bill.void_reason,
        lines: lines.map((line) => ({ id: line.id, name: line.name, quantity: line.quantity, unitPriceMinor: line.unit_price_minor, totalMinor: line.total_minor })),
      },
      receipt: { header: ctx.place.receipt_header, footer: ctx.place.receipt_footer, phone: ctx.place.receipt_phone },
      canVoid: bill.status === 'paid',
    },
    ctx,
  );
}

async function tillsIndex(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  const rows = await many<{
    id: string;
    number: string;
    status: 'open' | 'closed';
    opened_by: string;
    opened_by_id: string;
    opened_at: string;
    opening_float_minor: number;
    closed_by: string | null;
    closed_at: string | null;
    expected_cash_minor: number | null;
    counted_cash_minor: number | null;
    closing_note: string | null;
  }>(
    db,
    `SELECT t.id, t.number, t.status, opener.name AS opened_by, t.opened_by AS opened_by_id, t.opened_at, t.opening_float_minor,
            closer.name AS closed_by, t.closed_at, t.expected_cash_minor, t.counted_cash_minor, t.closing_note
     FROM till_shifts t
     JOIN users opener ON opener.id = t.opened_by
     LEFT JOIN users closer ON closer.id = t.closed_by
     WHERE substr(t.opened_at, 1, 10) = ? OR t.status = 'open'
     ORDER BY t.opened_at DESC`,
    [day],
  );
  const mine = rows.find((row) => row.status === 'open' && row.opened_by_id === ctx.user.id) ?? null;
  const tills = rows.filter((row) => onDay(row.opened_at, day));
  const shape = (row: (typeof rows)[number]) => ({
    id: row.id,
    number: row.number,
    status: row.status,
    openedBy: row.opened_by,
    openedAt: row.opened_at,
    openingFloatMinor: row.opening_float_minor,
    closedBy: row.closed_by,
    closedAt: row.closed_at,
    expectedCashMinor: row.expected_cash_minor,
    countedCashMinor: row.counted_cash_minor,
    differenceMinor: row.counted_cash_minor === null || row.expected_cash_minor === null ? null : row.counted_cash_minor - row.expected_cash_minor,
    closingNote: row.closing_note,
  });
  return page('tills/index', url, { day, managing: true, mine: mine ? shape(mine) : null, tills: tills.map(shape) }, ctx);
}

export async function expectedCash(db: SQLiteDatabase, tillId: string, float: number) {
  const rows = await many<{ payment_method: string; status: string; total_minor: number; till_shift_id: string; refund_till_shift_id: string | null }>(
    db,
    'SELECT payment_method, status, total_minor, till_shift_id, refund_till_shift_id FROM bills WHERE till_shift_id = ? OR refund_till_shift_id = ?',
    [tillId, tillId],
  );
  // Voided bills still count as taken: the cash came in, and the refund (maybe from another shift) is subtracted on its own.
  const taken = rows.filter((row) => row.till_shift_id === tillId && row.payment_method === 'cash').reduce((sum, row) => sum + row.total_minor, 0);
  const refunds = rows.filter((row) => row.refund_till_shift_id === tillId && row.payment_method === 'cash').reduce((sum, row) => sum + row.total_minor, 0);
  return { expected: float + taken - refunds, rows };
}

async function tillShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  const till = await one<{
    id: string;
    number: string;
    status: 'open' | 'closed';
    opened_by: string;
    opened_at: string;
    opening_float_minor: number;
    closed_by: string | null;
    closed_at: string | null;
    expected_cash_minor: number | null;
    counted_cash_minor: number | null;
    closing_note: string | null;
  }>(
    db,
    `SELECT t.id, t.number, t.status, opener.name AS opened_by, t.opened_at, t.opening_float_minor, closer.name AS closed_by,
            t.closed_at, t.expected_cash_minor, t.counted_cash_minor, t.closing_note
     FROM till_shifts t JOIN users opener ON opener.id = t.opened_by LEFT JOIN users closer ON closer.id = t.closed_by
     WHERE t.id = ?`,
    [id],
  );
  if (!till) throw new AppError('That shift is not on this device.', 404);
  const cash = await expectedCash(db, id, till.opening_float_minor);
  const takenMinor: Record<string, number> = {};
  let billsCount = 0;
  let refundsCount = 0;
  let cashRefunds = 0;
  for (const row of cash.rows) {
    if (row.till_shift_id === id) {
      billsCount += 1;
      takenMinor[row.payment_method] = (takenMinor[row.payment_method] ?? 0) + row.total_minor;
    }
    if (row.refund_till_shift_id === id && row.payment_method === 'cash') {
      refundsCount += 1;
      cashRefunds += row.total_minor;
    }
  }
  return page(
    'tills/show',
    url,
    {
      till: {
        ...{
          id: till.id,
          number: till.number,
          status: till.status,
          openedBy: till.opened_by,
          openedAt: till.opened_at,
          openingFloatMinor: till.opening_float_minor,
          closedBy: till.closed_by,
          closedAt: till.closed_at,
          expectedCashMinor: till.expected_cash_minor,
          countedCashMinor: till.counted_cash_minor,
          differenceMinor: till.counted_cash_minor === null || till.expected_cash_minor === null ? null : till.counted_cash_minor - till.expected_cash_minor,
          closingNote: till.closing_note,
        },
      },
      summary: { billsCount, takenMinor, cashRefundsMinor: cashRefunds, refundsCount, expectedCashMinor: cash.expected },
      methods: PAYMENT_METHODS,
    },
    ctx,
  );
}

function spanOf(range: 'day' | 'week' | 'month' | 'all', day: string) {
  if (range === 'week') return weekBounds(day);
  if (range === 'month') return monthBounds(day);
  if (range === 'all') return { from: '0001-01-01', to: '9999-12-31' };
  return { from: day, to: day };
}

function tally<T>(rows: T[], key: (row: T) => string, amount: (row: T) => number) {
  const map = new Map<string, { name: string; count: number; totalMinor: number }>();
  for (const row of rows) {
    const name = key(row);
    const current = map.get(name) ?? { name, count: 0, totalMinor: 0 };
    current.count += 1;
    current.totalMinor += amount(row);
    map.set(name, current);
  }
  return [...map.values()].sort((a, b) => b.totalMinor - a.totalMinor);
}

async function report(db: SQLiteDatabase, ctx: Shared, url: string, query: Record<string, string>) {
  const range = query.range === 'week' || query.range === 'month' || query.range === 'all' ? query.range : 'day';
  const day = dayOf(query);
  const { from, to } = spanOf(range, day);
  const inside = (iso: string | null) => !!iso && iso.slice(0, 10) >= from && iso.slice(0, 10) <= to;
  const chosen = query.user ? await one<{ id: string }>(db, 'SELECT id FROM users WHERE id = ?', [query.user]) : null;
  const userId = chosen?.id ?? null;
  const staff = await many<{ id: string; name: string }>(db, 'SELECT id, name FROM users ORDER BY active DESC, name');
  const bills = await many<{
    id: string;
    number: string;
    status: string;
    total_minor: number;
    discount_minor: number;
    discount_reason: string | null;
    payment_method: string;
    paid_at: string;
    voided_at: string | null;
    void_reason: string | null;
    paid_by_id: string;
    paid_by: string;
    voided_by_id: string | null;
    voided_by: string | null;
    opened_by: string;
  }>(
    db,
    `SELECT b.id, b.number, b.status, b.total_minor, b.discount_minor, b.discount_reason, b.payment_method, b.paid_at, b.voided_at, b.void_reason,
            payer.id AS paid_by_id, payer.name AS paid_by, voider.id AS voided_by_id, voider.name AS voided_by, opener.name AS opened_by
     FROM bills b
     JOIN users payer ON payer.id = b.paid_by
     LEFT JOIN users voider ON voider.id = b.voided_by
     JOIN orders o ON o.id = b.order_id
     JOIN users opener ON opener.id = o.opened_by
     WHERE substr(b.paid_at, 1, 10) BETWEEN ? AND ? OR (b.voided_at IS NOT NULL AND substr(b.voided_at, 1, 10) BETWEEN ? AND ?)`,
    [from, to, from, to],
  );
  const paid = bills.filter((bill) => bill.status === 'paid' && inside(bill.paid_at) && (userId === null || bill.paid_by_id === userId));
  const refunded = bills.filter((bill) => bill.status === 'voided' && inside(bill.voided_at) && (userId === null || bill.voided_by_id === userId));
  const total = paid.reduce((sum, bill) => sum + bill.total_minor, 0);
  const sellers = await many<{ name: string; quantity: number; total_minor: number }>(
    db,
    `SELECT bl.name, SUM(bl.quantity) AS quantity, SUM(bl.total_minor) AS total_minor
     FROM bill_lines bl JOIN bills b ON b.id = bl.bill_id
     WHERE b.status = 'paid' AND substr(b.paid_at, 1, 10) BETWEEN ? AND ? AND bl.menu_item_id IS NOT NULL AND (? IS NULL OR b.paid_by = ?)
     GROUP BY bl.name ORDER BY quantity DESC, total_minor DESC LIMIT 8`,
    [from, to, userId, userId],
  );
  const voidedLines = await many<{ id: string; order_number: string; order_id: string; name: string; quantity: number; void_reason: string | null; by_name: string | null }>(
    db,
    `SELECT l.id, o.number AS order_number, o.id AS order_id, m.name, l.quantity, l.void_reason, u.name AS by_name
     FROM order_lines l JOIN menu_items m ON m.id = l.menu_item_id JOIN orders o ON o.id = l.order_id LEFT JOIN users u ON u.id = l.voided_by
     WHERE l.voided_at IS NOT NULL AND substr(l.voided_at, 1, 10) BETWEEN ? AND ? AND (? IS NULL OR l.voided_by = ?)
     ORDER BY l.voided_at DESC`,
    [from, to, userId, userId],
  );
  const cancelled = await many<{ id: string; number: string; cancel_reason: string | null }>(
    db,
    `SELECT id, number, cancel_reason FROM orders
     WHERE status = 'cancelled' AND substr(closed_at, 1, 10) BETWEEN ? AND ? AND (? IS NULL OR closed_by = ?)
     ORDER BY closed_at DESC`,
    [from, to, userId, userId],
  );
  const byDay = tally(paid, (bill) => bill.paid_at.slice(0, 10), (bill) => bill.total_minor);
  const byWeekday = tally(paid, (bill) => new Date(`${bill.paid_at.slice(0, 10)}T12:00:00`).toLocaleDateString('en-US', { weekday: 'long' }), (bill) => bill.total_minor);
  const byHour = tally(paid, (bill) => bill.paid_at.slice(11, 13), (bill) => bill.total_minor);
  const expenseRows =
    ctx.user.role === 'global_admin'
      ? await many<{ id: string; name: string; amount_minor: number; note: string | null; spent_on: string }>(
          db,
          `SELECT e.id, c.name, e.amount_minor, e.note, e.spent_on FROM expenses e JOIN expense_categories c ON c.id = e.category_id
           WHERE e.recurring = 0 AND e.spent_on BETWEEN ? AND ? AND (? IS NULL OR e.recorded_by = ?) ORDER BY e.spent_on DESC, c.name`,
          [from, to, userId, userId],
        )
      : null;
  return page(
    'reports/day',
    url,
    {
      range,
      day,
      from,
      to,
      userId,
      users: staff,
      takings: {
        count: paid.length,
        totalMinor: total,
        averageMinor: paid.length ? Math.round(total / paid.length) : 0,
        discountMinor: paid.reduce((sum, bill) => sum + bill.discount_minor, 0),
        refundedMinor: refunded.reduce((sum, bill) => sum + bill.total_minor, 0),
      },
      byMethod: tally(paid, (bill) => methodLabel(bill.payment_method), (bill) => bill.total_minor),
      byCashier: tally(paid, (bill) => bill.paid_by, (bill) => bill.total_minor),
      byWaiter: tally(paid, (bill) => bill.opened_by, (bill) => bill.total_minor),
      bestSellers: sellers.map((item) => ({ name: item.name, quantity: item.quantity, totalMinor: item.total_minor })),
      bestDays: byDay.slice(0, 10).map((row) => ({ day: row.name, count: row.count, totalMinor: row.totalMinor })),
      bestWeekdays: byWeekday.map((row) => ({ name: row.name, count: row.count, totalMinor: row.totalMinor })),
      busiestHours: byHour.slice(0, 6).map((row) => ({ hour: row.name, count: row.count, totalMinor: row.totalMinor })),
      discounts: paid
        .filter((bill) => bill.discount_minor > 0)
        .map((bill) => ({ id: bill.id, number: bill.number, discountMinor: bill.discount_minor, reason: bill.discount_reason, by: bill.paid_by })),
      voidedBills: refunded.map((bill) => ({ id: bill.id, number: bill.number, totalMinor: bill.total_minor, reason: bill.void_reason, by: bill.voided_by })),
      cancelledOrders: cancelled.map((order) => ({ id: order.id, number: order.number, reason: order.cancel_reason })),
      voidedLines: voidedLines.map((line) => ({
        id: line.id,
        order: line.order_number,
        orderId: line.order_id,
        name: line.name,
        quantity: line.quantity,
        reason: line.void_reason,
        by: line.by_name,
      })),
      expenses: expenseRows
        ? {
            count: expenseRows.length,
            totalMinor: expenseRows.reduce((sum, row) => sum + row.amount_minor, 0),
            rows: expenseRows.map((row) => ({ id: row.id, category: row.name, amountMinor: row.amount_minor, note: row.note, spentOn: row.spent_on })),
          }
        : null,
    },
    ctx,
  );
}

interface MenuRow {
  id: string;
  kind: 'dish' | 'drink';
  name: string;
  section: string | null;
  unit: string;
  price_minor: number;
  barcode: string | null;
  reorder_level: number;
  active: number;
}

function menuItem(row: MenuRow) {
  return {
    id: row.id,
    kind: row.kind,
    name: row.name,
    section: row.section,
    unit: row.unit,
    barcode: row.barcode,
    priceMinor: row.price_minor,
    reorderLevel: row.reorder_level,
    active: row.active === 1,
  };
}

async function menuIndex(db: SQLiteDatabase, ctx: Shared, url: string, query: Record<string, string>) {
  const items = await many<MenuRow>(db, 'SELECT * FROM menu_items ORDER BY section, name');
  const sections = [...new Set(items.map((item) => item.section).filter((section): section is string => !!section))];
  const search = (query.search ?? '').trim().toLowerCase();
  const shown = items.filter((item) => {
    if (query.inactive !== '1' && item.active !== 1) return false;
    if (query.section && (item.section ?? '') !== query.section) return false;
    if (!search) return true;
    return [item.name, item.section ?? '', item.barcode ?? ''].some((value) => value.toLowerCase().includes(search));
  });
  return page(
    'menu/index',
    url,
    {
      items: shown.map(menuItem),
      filters: { search: query.search ?? '', section: query.section ?? '', inactive: query.inactive === '1' },
      sections,
      canManage: ctx.user.role === 'global_admin',
    },
    ctx,
  );
}

async function menuForm(db: SQLiteDatabase, ctx: Shared, url: string, id: string | null) {
  requireAdmin(ctx.user.role);
  const sections = (await many<{ section: string }>(db, 'SELECT DISTINCT section FROM menu_items WHERE section IS NOT NULL ORDER BY section')).map((row) => row.section);
  if (!id) return page('menu/form', url, { item: null, sections }, ctx);
  const item = await one<MenuRow>(db, 'SELECT * FROM menu_items WHERE id = ?', [id]);
  if (!item) throw new AppError('That item is not on the menu.', 404);
  const stocked = await one(db, 'SELECT menu_item_id FROM stock_levels WHERE menu_item_id = ?', [id]);
  return page('menu/form', url, { item: { ...menuItem(item), price: priceInput(item.price_minor), hasStock: stocked !== null }, sections }, ctx);
}

async function tables(db: SQLiteDatabase, ctx: Shared, url: string) {
  const rows = await many<{ id: string; name: string; area: string | null; seats: number; active: number; in_use: number }>(
    db,
    `SELECT t.id, t.name, t.area, t.seats, t.active,
            EXISTS (SELECT 1 FROM orders o WHERE o.dining_table_id = t.id AND o.status = 'open') AS in_use
     FROM dining_tables t ORDER BY t.area, t.name`,
  );
  return page(
    'tables/index',
    url,
    {
      tables: rows.map((row) => ({ id: row.id, name: row.name, area: row.area, seats: row.seats, active: row.active === 1, inUse: row.in_use === 1 })),
      areas: [...new Set(rows.map((row) => row.area).filter((area): area is string => !!area))],
    },
    ctx,
  );
}

async function stockIndex(db: SQLiteDatabase, ctx: Shared, url: string, query: Record<string, string>) {
  const rows = await many<{ id: string; name: string; unit: string; reorder_level: number; quantity: number | null; average_cost_minor: number | null }>(
    db,
    `SELECT m.id, m.name, m.unit, m.reorder_level, s.quantity, s.average_cost_minor
     FROM menu_items m LEFT JOIN stock_levels s ON s.menu_item_id = m.id
     WHERE m.kind = 'drink' AND m.active = 1 ORDER BY m.name`,
  );
  const search = (query.search ?? '').trim().toLowerCase();
  const shaped = rows
    .map((row) => {
      const onHand = row.quantity ?? 0;
      return { id: row.id, name: row.name, unit: row.unit, onHand, averageCostMinor: row.average_cost_minor ?? 0, reorderLevel: row.reorder_level, low: onHand <= row.reorder_level, short: onHand < 0 };
    })
    .filter((row) => (query.filter === 'low' ? row.low : true) && (!search || row.name.toLowerCase().includes(search)))
    .sort((a, b) => Number(b.low) - Number(a.low) || a.name.localeCompare(b.name));
  return page('stock/index', url, { rows: shaped, filters: { search: query.search ?? '', filter: query.filter === 'low' ? 'low' : 'all' }, canReceive: true }, ctx);
}

async function stockShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  const item = await one<{ id: string; name: string; unit: string; reorder_level: number; quantity: number | null; average_cost_minor: number | null }>(
    db,
    `SELECT m.id, m.name, m.unit, m.reorder_level, s.quantity, s.average_cost_minor
     FROM menu_items m LEFT JOIN stock_levels s ON s.menu_item_id = m.id WHERE m.id = ? AND m.kind = 'drink'`,
    [id],
  );
  if (!item) throw new AppError('That drink is not on the menu.', 404);
  const movements = await many<{ id: string; created_at: string; type: string; quantity: number; reason: string | null; note: string | null; by_name: string }>(
    db,
    `SELECT s.id, s.created_at, s.type, s.quantity, s.reason, s.note, u.name AS by_name
     FROM stock_movements s JOIN users u ON u.id = s.created_by WHERE s.menu_item_id = ? ORDER BY s.created_at DESC LIMIT 100`,
    [id],
  );
  return page(
    'stock/show',
    url,
    {
      item: { id: item.id, name: item.name, unit: item.unit, reorderLevel: item.reorder_level, onHand: item.quantity ?? 0, averageCostMinor: item.average_cost_minor ?? 0 },
      movements: movements.map((row) => ({ id: row.id, at: row.created_at, type: row.type, quantity: row.quantity, reason: row.reason, note: row.note, by: row.by_name })),
      reasons: STOCK_REASONS,
      canAdjust: true,
    },
    ctx,
  );
}

async function deliveries(db: SQLiteDatabase, ctx: Shared, url: string) {
  const rows = await many<{ id: string; number: string; supplier_name: string; supplier_reference: string | null; received_on: string; received_by: string; drinks: number; total_minor: number }>(
    db,
    `SELECT d.id, d.number, d.supplier_name, d.supplier_reference, d.received_on, u.name AS received_by, d.total_minor,
            (SELECT COUNT(*) FROM stock_delivery_lines l WHERE l.delivery_id = d.id) AS drinks
     FROM stock_deliveries d JOIN users u ON u.id = d.received_by ORDER BY d.received_on DESC, d.number DESC`,
  );
  return page(
    'stock/deliveries/index',
    url,
    {
      deliveries: rows.map((row) => ({
        id: row.id,
        number: row.number,
        supplierName: row.supplier_name,
        supplierReference: row.supplier_reference,
        receivedOn: row.received_on,
        receivedBy: row.received_by,
        drinks: row.drinks,
        totalMinor: row.total_minor,
      })),
      canReceive: true,
    },
    ctx,
  );
}

async function deliveryForm(db: SQLiteDatabase, ctx: Shared, url: string) {
  const drinks = await many<{ id: string; name: string; unit: string; quantity: number | null; average_cost_minor: number | null }>(
    db,
    `SELECT m.id, m.name, m.unit, s.quantity, s.average_cost_minor FROM menu_items m
     LEFT JOIN stock_levels s ON s.menu_item_id = m.id WHERE m.kind = 'drink' AND m.active = 1 ORDER BY m.name`,
  );
  const suppliers = await many<{ supplier_name: string }>(db, 'SELECT DISTINCT supplier_name FROM stock_deliveries ORDER BY supplier_name');
  return page(
    'stock/deliveries/create',
    url,
    {
      drinks: drinks.map((drink) => ({ id: drink.id, name: drink.name, unit: drink.unit, onHand: drink.quantity ?? 0, averageCostMinor: drink.average_cost_minor ?? 0 })),
      suppliers: suppliers.map((row) => row.supplier_name),
    },
    ctx,
  );
}

async function deliveryShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  const delivery = await one<{
    id: string;
    number: string;
    supplier_name: string;
    supplier_reference: string | null;
    received_on: string;
    received_by: string;
    note: string | null;
    total_minor: number;
  }>(
    db,
    `SELECT d.id, d.number, d.supplier_name, d.supplier_reference, d.received_on, u.name AS received_by, d.note, d.total_minor
     FROM stock_deliveries d JOIN users u ON u.id = d.received_by WHERE d.id = ?`,
    [id],
  );
  if (!delivery) throw new AppError('That delivery is not on this device.', 404);
  const lines = await many<{ id: string; menu_item_id: string; name: string; unit: string; quantity: number; unit_cost_minor: number; total_minor: number }>(
    db,
    `SELECT l.id, l.menu_item_id, m.name, m.unit, l.quantity, l.unit_cost_minor, l.total_minor
     FROM stock_delivery_lines l JOIN menu_items m ON m.id = l.menu_item_id WHERE l.delivery_id = ?`,
    [id],
  );
  return page(
    'stock/deliveries/show',
    url,
    {
      delivery: {
        id: delivery.id,
        number: delivery.number,
        supplierName: delivery.supplier_name,
        supplierReference: delivery.supplier_reference,
        receivedOn: delivery.received_on,
        receivedBy: delivery.received_by,
        note: delivery.note,
        totalMinor: delivery.total_minor,
        lines: lines.map((line) => ({ id: line.id, itemId: line.menu_item_id, name: line.name, unit: line.unit, quantity: line.quantity, unitCostMinor: line.unit_cost_minor, totalMinor: line.total_minor })),
      },
    },
    ctx,
  );
}

interface StaffRow {
  id: string;
  name: string;
  username: string;
  role: 'global_admin' | 'cashier';
  active: number;
  phone: string | null;
  job_title: string | null;
  salary_minor: number;
  pay_period: 'month' | 'week' | 'day';
  hired_on: string | null;
}

function staffPerson(row: StaffRow) {
  return {
    id: row.id,
    name: row.name,
    username: row.username,
    role: row.role,
    active: row.active === 1,
    phone: row.phone,
    jobTitle: row.job_title,
    salaryMinor: row.salary_minor,
    payPeriod: row.pay_period,
    hiredOn: row.hired_on,
  };
}

async function staff(db: SQLiteDatabase, ctx: Shared, url: string) {
  requireAdmin(ctx.user.role);
  const users = await many<StaffRow>(db, 'SELECT id, name, username, role, active, phone, job_title, salary_minor, pay_period, hired_on FROM users ORDER BY active DESC, name');
  return page('staff/index', url, { users: users.map(staffPerson), canManage: true }, ctx);
}

async function staffShow(db: SQLiteDatabase, ctx: Shared, url: string, id: string) {
  requireAdmin(ctx.user.role);
  const user = await one<StaffRow>(db, 'SELECT id, name, username, role, active, phone, job_title, salary_minor, pay_period, hired_on FROM users WHERE id = ?', [id]);
  if (!user) throw new AppError('That person is not on this device.', 404);
  const outstanding = await one<{ n: number }>(
    db,
    `SELECT COALESCE(SUM(CASE WHEN kind = 'advance' THEN amount_minor ELSE -advance_recovered_minor END), 0) AS n FROM staff_payments WHERE user_id = ?`,
    [id],
  );
  const payments = await many<{
    id: string;
    kind: 'salary' | 'advance';
    amount_minor: number;
    advance_recovered_minor: number;
    paid_on: string;
    method: string;
    note: string | null;
    paid_by: string;
  }>(
    db,
    `SELECT p.id, p.kind, p.amount_minor, p.advance_recovered_minor, p.paid_on, p.method, p.note, u.name AS paid_by
     FROM staff_payments p JOIN users u ON u.id = p.paid_by WHERE p.user_id = ? ORDER BY p.paid_on DESC, p.created_at DESC LIMIT 40`,
    [id],
  );
  return page(
    'staff/show',
    url,
    {
      person: { ...staffPerson(user), advanceOutstandingMinor: outstanding?.n ?? 0 },
      payments: payments.map((payment) => ({
        id: payment.id,
        kind: payment.kind,
        amountMinor: payment.amount_minor,
        advanceRecoveredMinor: payment.advance_recovered_minor,
        paidOn: payment.paid_on,
        method: methodLabel(payment.method),
        note: payment.note,
        paidBy: payment.paid_by,
      })),
      paymentMethods: PAYMENT_METHODS,
    },
    ctx,
  );
}

async function expenses(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  requireAdmin(ctx.user.role);
  const categories = await many<{ id: string; name: string }>(db, 'SELECT id, name FROM expense_categories WHERE active = 1 ORDER BY name');
  const items = await many<{ id: string; name: string; amount_minor: number; note: string | null; series_id: string | null }>(
    db,
    `SELECT e.id, c.name, e.amount_minor, e.note, e.series_id FROM expenses e JOIN expense_categories c ON c.id = e.category_id
     WHERE e.recurring = 0 AND e.spent_on = ? ORDER BY c.name`,
    [day],
  );
  const month = await one<{ total: number }>(db, 'SELECT COALESCE(SUM(amount_minor), 0) AS total FROM expenses WHERE recurring = 0 AND substr(spent_on, 1, 7) = ?', [day.slice(0, 7)]);
  const repeating = await many<{ id: string; name: string; amount_minor: number; every: 'week' | 'month'; next_on: string; note: string | null }>(
    db,
    `SELECT e.id, c.name, e.amount_minor, e.every, e.next_on, e.note FROM expenses e JOIN expense_categories c ON c.id = e.category_id
     WHERE e.recurring = 1 AND e.active = 1 ORDER BY e.next_on`,
  );
  return page(
    'expenses/index',
    url,
    {
      day,
      dayTotalMinor: items.reduce((sum, item) => sum + item.amount_minor, 0),
      monthTotalMinor: month?.total ?? 0,
      categories,
      items: items.map((item) => ({ id: item.id, category: item.name, amountMinor: item.amount_minor, note: item.note, repeating: item.series_id !== null })),
      repeating: repeating.map((item) => ({
        id: item.id,
        category: item.name,
        amountMinor: item.amount_minor,
        every: item.every,
        nextOn: item.next_on,
        note: item.note,
        due: item.next_on <= dayOf({}),
      })),
    },
    ctx,
  );
}

async function inventory(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  const items = await many<{ id: string; name: string; unit: string; on_hand_milli: number; low_milli: number }>(
    db,
    'SELECT id, name, unit, on_hand_milli, low_milli FROM inventory_items WHERE active = 1 ORDER BY name',
  );
  const uses = await many<{
    id: string;
    item_id: string;
    name: string;
    unit: string;
    quantity_milli: number;
    note: string | null;
    shift: 'morning' | 'evening';
    recorded_by: string;
  }>(
    db,
    `SELECT u.id, u.item_id, i.name, i.unit, u.quantity_milli, u.note, u.shift, p.name AS recorded_by
     FROM inventory_uses u JOIN inventory_items i ON i.id = u.item_id JOIN users p ON p.id = u.recorded_by
     WHERE u.work_date = ? ORDER BY u.created_at`,
    [day],
  );
  return page(
    'inventory/index',
    url,
    {
      day,
      items: items.map((item) => ({ id: item.id, name: item.name, unit: item.unit, onHandMilli: item.on_hand_milli, lowMilli: item.low_milli })),
      uses: uses.map((row) => ({
        id: row.id,
        itemId: row.item_id,
        name: row.name,
        unit: row.unit,
        quantityMilli: row.quantity_milli,
        note: row.note,
        shift: row.shift,
        recordedBy: row.recorded_by,
      })),
    },
    ctx,
  );
}

async function attendance(db: SQLiteDatabase, ctx: Shared, url: string, day: string) {
  const people = await many<{ id: string; name: string; job_title: string | null; role: 'global_admin' | 'cashier' }>(
    db,
    'SELECT id, name, job_title, role FROM users WHERE active = 1 ORDER BY name',
  );
  const marks = await many<{ user_id: string; shift: 'morning' | 'evening'; status: 'present' | 'late' | 'absent'; clock_in: string | null; clock_out: string | null; note: string | null }>(
    db,
    'SELECT user_id, shift, status, clock_in, clock_out, note FROM attendance WHERE work_date = ?',
    [day],
  );
  const byPerson = new Map<string, { morning: (typeof marks)[number] | null; evening: (typeof marks)[number] | null }>();
  for (const mark of marks) {
    const current = byPerson.get(mark.user_id) ?? { morning: null, evening: null };
    current[mark.shift] = mark;
    byPerson.set(mark.user_id, current);
  }
  const markOf = (mark: (typeof marks)[number] | null) =>
    mark ? { status: mark.status, clockIn: mark.clock_in, clockOut: mark.clock_out, note: mark.note } : null;
  return page(
    'attendance/index',
    url,
    {
      day,
      people: people.map((person) => {
        const row = byPerson.get(person.id);
        return { id: person.id, name: person.name, jobTitle: person.job_title, role: person.role, morning: markOf(row?.morning ?? null), evening: markOf(row?.evening ?? null) };
      }),
    },
    ctx,
  );
}

/** The page the screen asks for, answered from the database. */
export async function loadPage(path: string): Promise<AppPage> {
  const opened = await database();
  const { pathname, query } = queryOf(path);
  const ctx = await context(opened);
  const parts = pathname.split('/').filter(Boolean);
  const day = dayOf(query);
  if (pathname === '' || pathname === 'home') return home(opened, ctx, pathname);
  if (pathname === 'floor') return floor(opened, ctx, pathname);
  if (pathname === 'orders') return ordersIndex(opened, ctx, path, day);
  if (parts[0] === 'orders' && parts[1]) return orderShow(opened, ctx, pathname, parts[1]);
  if (pathname === 'kitchen') return kitchen(opened, ctx, pathname);
  if (pathname === 'bills') return billsIndex(opened, ctx, path, day);
  if (parts[0] === 'bills' && parts[1]) return billShow(opened, ctx, pathname, parts[1]);
  if (pathname === 'tills') return tillsIndex(opened, ctx, path, day);
  if (parts[0] === 'tills' && parts[1]) return tillShow(opened, ctx, pathname, parts[1]);
  if (pathname === 'reports') return report(opened, ctx, path, query);
  if (pathname === 'menu') return menuIndex(opened, ctx, path, query);
  if (pathname === 'menu/create') return menuForm(opened, ctx, pathname, null);
  if (parts[0] === 'menu' && parts[2] === 'edit') return menuForm(opened, ctx, pathname, parts[1]);
  if (pathname === 'tables') return tables(opened, ctx, pathname);
  if (pathname === 'stock') return stockIndex(opened, ctx, path, query);
  if (pathname === 'stock/deliveries') return deliveries(opened, ctx, pathname);
  if (pathname === 'stock/deliveries/create') return deliveryForm(opened, ctx, pathname);
  if (parts[0] === 'stock' && parts[1] === 'deliveries' && parts[2]) return deliveryShow(opened, ctx, pathname, parts[2]);
  if (parts[0] === 'stock' && parts[1]) return stockShow(opened, ctx, pathname, parts[1]);
  if (pathname === 'staff') return staff(opened, ctx, pathname);
  if (parts[0] === 'staff' && parts[1]) return staffShow(opened, ctx, pathname, parts[1]);
  if (pathname === 'expenses') return expenses(opened, ctx, path, day);
  if (pathname === 'attendance') return attendance(opened, ctx, path, day);
  if (pathname === 'inventory') return inventory(opened, ctx, path, day);
  throw new AppError('That page is not on this device.', 404);
}
