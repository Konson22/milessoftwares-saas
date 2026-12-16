import * as SQLite from 'expo-sqlite';

const SCHEMA = `
CREATE TABLE IF NOT EXISTS restaurant (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  name TEXT NOT NULL,
  currency TEXT NOT NULL,
  decimals INTEGER NOT NULL,
  receipt_header TEXT,
  receipt_phone TEXT,
  receipt_footer TEXT
);

CREATE TABLE IF NOT EXISTS users (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  username TEXT NOT NULL COLLATE NOCASE UNIQUE,
  password_salt TEXT NOT NULL,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('global_admin', 'cashier')),
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS menu_items (
  id TEXT PRIMARY KEY,
  kind TEXT NOT NULL CHECK (kind IN ('dish', 'drink')),
  name TEXT NOT NULL,
  section TEXT,
  unit TEXT NOT NULL,
  price_minor INTEGER NOT NULL,
  barcode TEXT,
  reorder_level INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS menu_items_barcode ON menu_items (barcode) WHERE barcode IS NOT NULL;

CREATE TABLE IF NOT EXISTS dining_tables (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL COLLATE NOCASE UNIQUE,
  area TEXT,
  seats INTEGER NOT NULL,
  active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS orders (
  id TEXT PRIMARY KEY,
  number TEXT NOT NULL UNIQUE,
  service TEXT NOT NULL,
  dining_table_id TEXT REFERENCES dining_tables (id),
  guests INTEGER,
  customer_name TEXT,
  status TEXT NOT NULL,
  opened_by TEXT NOT NULL REFERENCES users (id),
  opened_at TEXT NOT NULL,
  closed_by TEXT REFERENCES users (id),
  closed_at TEXT,
  cancel_reason TEXT
);
CREATE INDEX IF NOT EXISTS orders_status ON orders (status, opened_at);
CREATE UNIQUE INDEX IF NOT EXISTS orders_one_open_per_table ON orders (dining_table_id) WHERE status = 'open' AND dining_table_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS kitchen_tickets (
  id TEXT PRIMARY KEY,
  order_id TEXT NOT NULL REFERENCES orders (id),
  number TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL,
  sent_by TEXT NOT NULL REFERENCES users (id),
  sent_at TEXT NOT NULL,
  ready_at TEXT,
  served_at TEXT
);
CREATE INDEX IF NOT EXISTS kitchen_tickets_status ON kitchen_tickets (status, sent_at);

CREATE TABLE IF NOT EXISTS order_lines (
  id TEXT PRIMARY KEY,
  order_id TEXT NOT NULL REFERENCES orders (id),
  menu_item_id TEXT NOT NULL REFERENCES menu_items (id),
  quantity INTEGER NOT NULL,
  note TEXT,
  kitchen_ticket_id TEXT REFERENCES kitchen_tickets (id),
  added_by TEXT NOT NULL REFERENCES users (id),
  added_at TEXT NOT NULL,
  voided_by TEXT REFERENCES users (id),
  voided_at TEXT,
  void_reason TEXT,
  bill_id TEXT
);
CREATE INDEX IF NOT EXISTS order_lines_order ON order_lines (order_id);

CREATE TABLE IF NOT EXISTS till_shifts (
  id TEXT PRIMARY KEY,
  number TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL,
  opening_float_minor INTEGER NOT NULL,
  opened_by TEXT NOT NULL REFERENCES users (id),
  opened_at TEXT NOT NULL,
  closed_by TEXT REFERENCES users (id),
  closed_at TEXT,
  expected_cash_minor INTEGER,
  counted_cash_minor INTEGER,
  closing_note TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS till_one_open_per_user ON till_shifts (opened_by) WHERE status = 'open';

CREATE TABLE IF NOT EXISTS bills (
  id TEXT PRIMARY KEY,
  order_id TEXT NOT NULL REFERENCES orders (id),
  till_shift_id TEXT NOT NULL REFERENCES till_shifts (id),
  number TEXT NOT NULL UNIQUE,
  subtotal_minor INTEGER NOT NULL,
  discount_minor INTEGER NOT NULL DEFAULT 0,
  discount_reason TEXT,
  discounted_by TEXT REFERENCES users (id),
  part INTEGER,
  parts INTEGER,
  total_minor INTEGER NOT NULL,
  cost_minor INTEGER NOT NULL DEFAULT 0,
  payment_method TEXT NOT NULL,
  tendered_minor INTEGER,
  change_minor INTEGER NOT NULL DEFAULT 0,
  payment_reference TEXT,
  customer_name TEXT,
  status TEXT NOT NULL,
  paid_by TEXT NOT NULL REFERENCES users (id),
  paid_at TEXT NOT NULL,
  voided_by TEXT REFERENCES users (id),
  voided_at TEXT,
  void_reason TEXT,
  refund_till_shift_id TEXT REFERENCES till_shifts (id)
);
CREATE INDEX IF NOT EXISTS bills_paid_at ON bills (paid_at);

CREATE TABLE IF NOT EXISTS bill_lines (
  id TEXT PRIMARY KEY,
  bill_id TEXT NOT NULL REFERENCES bills (id),
  menu_item_id TEXT REFERENCES menu_items (id),
  name TEXT NOT NULL,
  quantity INTEGER NOT NULL,
  unit_price_minor INTEGER NOT NULL,
  total_minor INTEGER NOT NULL,
  cost_minor INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS stock_levels (
  menu_item_id TEXT PRIMARY KEY REFERENCES menu_items (id),
  quantity INTEGER NOT NULL DEFAULT 0,
  average_cost_minor INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS stock_movements (
  id TEXT PRIMARY KEY,
  menu_item_id TEXT NOT NULL REFERENCES menu_items (id),
  type TEXT NOT NULL,
  quantity INTEGER NOT NULL,
  unit_cost_minor INTEGER NOT NULL,
  reason TEXT,
  note TEXT,
  bill_id TEXT REFERENCES bills (id),
  delivery_id TEXT,
  created_by TEXT NOT NULL REFERENCES users (id),
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS stock_movements_item ON stock_movements (menu_item_id, created_at);

CREATE TABLE IF NOT EXISTS stock_deliveries (
  id TEXT PRIMARY KEY,
  number TEXT NOT NULL UNIQUE,
  supplier_name TEXT NOT NULL,
  supplier_reference TEXT,
  received_on TEXT NOT NULL,
  received_by TEXT NOT NULL REFERENCES users (id),
  note TEXT,
  total_minor INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS stock_delivery_lines (
  id TEXT PRIMARY KEY,
  delivery_id TEXT NOT NULL REFERENCES stock_deliveries (id),
  menu_item_id TEXT NOT NULL REFERENCES menu_items (id),
  quantity INTEGER NOT NULL,
  unit_cost_minor INTEGER NOT NULL,
  total_minor INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS document_numbers (
  type TEXT PRIMARY KEY,
  last_number INTEGER NOT NULL
);
`;

/** Staff pay, attendance, and expenses, added for devices already on version 1. */
const MIGRATION_V2 = `
ALTER TABLE users ADD COLUMN phone TEXT;
ALTER TABLE users ADD COLUMN job_title TEXT;
ALTER TABLE users ADD COLUMN salary_minor INTEGER NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN pay_period TEXT NOT NULL DEFAULT 'month';
ALTER TABLE users ADD COLUMN hired_on TEXT;

CREATE TABLE IF NOT EXISTS expense_categories (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL COLLATE NOCASE UNIQUE,
  active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS expenses (
  id TEXT PRIMARY KEY,
  category_id TEXT NOT NULL REFERENCES expense_categories (id),
  amount_minor INTEGER NOT NULL,
  spent_on TEXT NOT NULL,
  note TEXT,
  recurring INTEGER NOT NULL DEFAULT 0,
  every TEXT,
  next_on TEXT,
  active INTEGER NOT NULL DEFAULT 1,
  series_id TEXT REFERENCES expenses (id),
  recorded_by TEXT NOT NULL REFERENCES users (id),
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS expenses_spent_on ON expenses (spent_on);
CREATE INDEX IF NOT EXISTS expenses_next_on ON expenses (next_on);

CREATE TABLE IF NOT EXISTS staff_payments (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users (id),
  kind TEXT NOT NULL CHECK (kind IN ('salary', 'advance')),
  amount_minor INTEGER NOT NULL,
  advance_recovered_minor INTEGER NOT NULL DEFAULT 0,
  paid_on TEXT NOT NULL,
  method TEXT NOT NULL,
  note TEXT,
  paid_by TEXT NOT NULL REFERENCES users (id),
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS staff_payments_user ON staff_payments (user_id, paid_on);

CREATE TABLE IF NOT EXISTS attendance (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL REFERENCES users (id),
  work_date TEXT NOT NULL,
  shift TEXT NOT NULL CHECK (shift IN ('morning', 'evening')),
  status TEXT NOT NULL CHECK (status IN ('present', 'late', 'absent')),
  clock_in TEXT,
  clock_out TEXT,
  note TEXT,
  recorded_by TEXT NOT NULL REFERENCES users (id),
  updated_at TEXT NOT NULL,
  UNIQUE (user_id, work_date, shift)
);

INSERT INTO expense_categories (id, name, active)
SELECT 'cat-rent', 'Rent', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Rent' COLLATE NOCASE);
INSERT INTO expense_categories (id, name, active)
SELECT 'cat-utilities', 'Utilities', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Utilities' COLLATE NOCASE);
INSERT INTO expense_categories (id, name, active)
SELECT 'cat-supplies', 'Supplies', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Supplies' COLLATE NOCASE);
INSERT INTO expense_categories (id, name, active)
SELECT 'cat-transport', 'Transport', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Transport' COLLATE NOCASE);
INSERT INTO expense_categories (id, name, active)
SELECT 'cat-maintenance', 'Maintenance', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Maintenance' COLLATE NOCASE);
INSERT INTO expense_categories (id, name, active)
SELECT 'cat-other', 'Other', 1 WHERE NOT EXISTS (SELECT 1 FROM expense_categories WHERE name = 'Other' COLLATE NOCASE);
`;

/** Kitchen store: what is on hand, what came in, and what a shift used. */
const MIGRATION_V3 = `
CREATE TABLE IF NOT EXISTS inventory_items (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL COLLATE NOCASE UNIQUE,
  unit TEXT NOT NULL CHECK (unit IN ('kg', 'g', 'L', 'ml', 'pcs')),
  on_hand_milli INTEGER NOT NULL DEFAULT 0,
  low_milli INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS inventory_receipts (
  id TEXT PRIMARY KEY,
  item_id TEXT NOT NULL REFERENCES inventory_items (id),
  quantity_milli INTEGER NOT NULL,
  note TEXT,
  received_on TEXT NOT NULL,
  received_by TEXT NOT NULL REFERENCES users (id),
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS inventory_uses (
  id TEXT PRIMARY KEY,
  item_id TEXT NOT NULL REFERENCES inventory_items (id),
  work_date TEXT NOT NULL,
  shift TEXT NOT NULL CHECK (shift IN ('morning', 'evening')),
  quantity_milli INTEGER NOT NULL,
  note TEXT,
  recorded_by TEXT NOT NULL REFERENCES users (id),
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS inventory_uses_day ON inventory_uses (work_date, shift);
`;

let opening: Promise<SQLite.SQLiteDatabase> | null = null;

/** The one database on this device, created the first time it is asked for. */
export function database() {
  opening ??= open();
  return opening;
}

async function open() {
  const db = await SQLite.openDatabaseAsync('restaurant.db');
  await db.execAsync('PRAGMA journal_mode = WAL');
  await db.execAsync('PRAGMA foreign_keys = ON');
  const version = await db.getFirstAsync<{ user_version: number }>('PRAGMA user_version');
  const current = version?.user_version ?? 0;
  if (current < 1) await db.execAsync(SCHEMA);
  if (current < 2) {
    await db.execAsync(MIGRATION_V2);
    await db.execAsync('PRAGMA user_version = 2');
  }
  if (current < 3) {
    await db.execAsync(MIGRATION_V3);
    await db.execAsync('PRAGMA user_version = 3');
  }
  return db;
}
