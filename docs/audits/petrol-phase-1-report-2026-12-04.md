# Miles Petrol Phase 1: Operational Integrity and Revenue Loss Prevention

Implementation report, 2026-12-04. Companion to `petrol-system-audit-2026-12-04.md`. The per-finding status is in that report's **Remediation status (Phase 1)** table.

Status: built locally on branch `products/mel-collect`, **uncommitted and not deployed**. Production was not touched. The phone changes need an EAS build.

## 1. Summary

The audit's four probe-confirmed gaps (F1–F4) are closed, and each is held by a regression test written before its fix.
- **F1:** 300 L metered with nothing sold now raises a critical exception, and the shift stays *unreconciled*.
- **F2:** a 500 L gap between shifts is flagged as a critical meter gap.
- **F3:** a dip shortage survives sales made before it is posted.
- **F4:** fuel enters stock only through the two-person delivery workflow.

Twelve more findings are resolved, three are partly resolved, and four remain open (see §16).

## 2. Constraints kept

- **No rebuild, no duplicated modules.** Existing tables were extended: `shift_exceptions`, `fuel_receipts`, `fuel_sales`, `shifts`, `stations`. New tables were added only where nothing existed: `sale_reversals`, `offline_rejections`, `devices`.
- **Cash custody architecture unchanged.** It received only the lock (F10), dispute and shortfall exceptions (F11, F12) and the reject restriction (F23).
- **Scope exclusions held:** no general ledger, no inter-branch fuel transfers, no WebSockets, no new chart library, no new dashboard (the existing overview was extended), no fleet management, no Fuel Network, no payment processing.
- **Currencies:** SSP and USD are never added together. Cash figures are kept per currency, on shifts, on the overview and in tolerances.
- **History preserved.** No historical rows were rewritten. Old discrepancies were not re-raised or back-filled. The audit log is append-only: model guard plus a PostgreSQL trigger.
- **Staffing:** limited staff is handled through tolerances, not by allowing self-approval.
- **Offline:** offline was not extended to custody approvals, safe transfers or bank deposits.
- **No accusations:** exceptions describe differences. The UI states that an exception is not a finding about a person.

## 3. Baseline

Before any change, the F1–F4 probes reproduced the audit. The regression tests in `tests/Feature/OperationalIntegrityTest.php` failed on the old code and pass now.

## 4. Fuel reconciliation (F1)

- On submit and again on approval, every nozzle's metered litres are compared with sold + tested + cancelled-with-fuel-returned.
- Beyond the station tolerance (default 2 L or 0.5 %), a critical `fuel_variance` exception is raised once and updated rather than duplicated. It records expected, actual and difference, plus the nozzle, attendant and evidence.
- Sales exceeding the meter are flagged too.
- Approval is **operational closure**. `reconciliation_status` becomes *reconciled* only when every exception on the shift is resolved, or its difference is accepted by someone independent.
- Expected *cash* still comes from recorded sales. Unaccounted litres are valued on the overview instead.

## 5. Meter continuity (F2)

- A shift opens from the nozzle's last closing reading or the latest approved meter replacement.
- A different opening raises a critical `meter_gap`, and an opening below the last closing is flagged as well.
- Corrections keep `original_milli`, who corrected it and when.
- The person who corrected a reading cannot approve that shift (F15).

## 6. Dip adjustments (F3)

- Posting moves stock by the stored `variance_milli`, the difference against the book at the dip.
- Posting is idempotent and requires a reason.
- A dip older than one already posted is refused as stale.
- Posting is refused if it would push the book below zero.
- A dip outside tolerance raises `tank_variance`, which posting does not close.

## 7. Receiving (F4, F5)

One workflow covers the web, purchase orders and the phone: **start** (dip before; book snapshot under the tank lock; capacity checked), then **complete** (dip after), then **approve** or **reject**.
- **Accepted quantity** defaults to what the dips show, adjusted for sales during unloading.
- **An override** beyond tolerance needs a reason and raises a critical exception.
- **A delivery with no dip after** needs a reason and is flagged *not measured*.
- **A shortfall** against the supplier's declared quantity raises `delivery_shortage`.
- **Approval** must come from someone other than the person who received or completed the delivery. A note is required when it is flagged, and capacity is checked again.
- `Purchasing::receive` is removed. On the phone, `fuel.receive` only starts a delivery.

## 8. Sale cancellations (F6)

A cancellation is a typed request: *not dispensed*, *recorded twice*, *fuel put back*, *refund*, or *recorded wrongly*.
- **Who decides:** someone other than the requester and the seller.
- **Refund and recorded wrongly** keep stock down, because the meter moved. Finance receives a `stock.adjusted` write-off for the cost, alongside the invoice void.
- **Other rules:**
  - one live request per sale;
  - none on approved shifts;
  - pending requests block shift approval;
  - more than the tolerance per shift raises `reversal_pattern`.

## 9. Drawer expenses (F7)

- Every cash expense is recorded as pending.
- The drawer movement and the Finance `cash.moved` event happen once, on approval by a different person, under a shift lock.
- A refused expense leaves the drawer owing the cash.
- Shift approval waits for pending expenses.

## 10. Offline integrity (F13, F22 in part)

- **What the phone sends:**
  - `occurred_at` (when the sale was queued);
  - `X-Device-Id`, `X-Device-Time` and `X-Pending-Count`;
  - `X-App-Version`.
- **On the station:**
  - a sale is priced with the price and rate in force at that time;
  - a sale before the shift that is open now, more than 7 days old, or arriving with no shift open is **refused**. It is recorded in `offline_rejections`, with a critical exception on the shift that was running then;
  - a future clock is clamped to the station time and flagged;
  - a phone still holding items at closing raises `offline_pending`.
- **"Let go"** is recorded at the station before the phone forgets the item. Without a connection, nothing is let go.
- **Device register:** devices are listed with their last clock reading and pending count.
- **Not done:** outbox encryption and remote wipe. The outbox remains in app storage; this is documented.

## 11. Source of truth (F8)

- `stations.inventory_mode` (stored, never read) was removed.
- Book stock is the stock movement ledger. Meters and dips are evidence reconciled against it; they never post stock themselves.
- This is documented in `petrol-app/docs/features.md`.

## 12. Exceptions and tolerances

- **One register:** extended `shift_exceptions`, with:
  - expected, actual and difference values plus a unit;
  - attendant, nozzle and tank;
  - evidence and detection time;
  - a per-organisation `dedupe_key`;
  - a nullable shift, for branch-level exceptions.
- **Statuses:** open, under review, resolved, *approved variance*, closed. A settled exception can be reopened.
- **Accepting a difference** needs someone other than the creator, the shift submitter and the attendant concerned.
- **Register page:** filters by status and type and shows the figures; branch-level rows appear as "Station level".
- **Tolerances page** (Settings → Tolerances): owner or organisation-wide manager only, and audited.

## 13. Overview (§12)

The existing overview gained a `lossControl` block. For shifts closed in the period it shows:
- litres metered against litres accounted for, and the unaccounted value at the price in force, per currency;
- drawer short and over per currency.

From the current state it shows:
- open tank and delivery differences;
- pending cancellations and expenses;
- critical and warning exceptions;
- refused and dismissed phone items;
- phones holding items;
- approved shifts not yet reconciled.

No new dashboard was created.

## 14. Authorization and audit (F9, F10–F12, F16, F19, F23)

- **F9:** attendant edits are limited to the attendant's branch; `user_id` must exist; saves are audited.
- **F19:** fuel grades are owner or organisation-wide only.
- **F23:** only the named cashier (or the safe custodian) can refuse a handover.
- **Audited actions:** expense decisions, reversals, deliveries, exceptions and tolerances.
- **Audit log:** `AuditLog` throws on update or delete, and PostgreSQL rejects both through a trigger.

Two pre-existing bugs were fixed on the way:
- swapped arguments in `ShiftController::correct`;
- a missing reason validation on tank adjust.

## 15. Testing evidence

- **SQLite (default):** 118 passed, 9 skipped (the concurrency suite).
- **PostgreSQL 17, local `petrol_test`:** 127 passed, 2,666 assertions. That is the full suite plus 9 concurrency races, which use real worker processes. Coverage:
  - concurrent sales on one tank;
  - a duplicate phone submission;
  - dip posting, alone and while sales run;
  - handover confirmation, and a safe overdraw;
  - expense approval;
  - cancellation approval;
  - delivery approval;
  - a shift submitted while sales run.
- **The harness detects a missing lock:** removing the safe lock made the overdraw test fail; the lock was then restored.
- **Safety:** both the test case and the worker refuse any database not ending in `_test`. Runbook: `docs/runbooks/petrol-postgres-tests.md`.
- **CI:** the petrol job now runs on a `postgres:17` service. It has not run yet, because nothing is pushed.
- **Web:** `tsc` clean; `vite build` succeeds. The petrol web app has no ESLint config.
- **Phone:** `tsc` and ESLint are clean. It has not been run on a device.

## 16. Deployment notes, limits and next steps

**Before deploying:**
- Run migration `2026_12_04_100000_operational_integrity` on a copy of production. It adds the audit trigger and drops `inventory_mode`; `down()` restores the column.
- Rebuild the phone with EAS. Older app builds keep working, but they send no device headers, so their sales are stamped at sync time as before.
- Tell stations that drawer expenses and sale cancellations now need a second person.

**Partly resolved:**
- **F11:** custody dashboard figures still use the submitted deposit amount.
- **F18:** `Money` lookups are not memoised; custody sums are not moved to SQL.
- **F22:** no outbox encryption or remote wipe.

**Open:**
- **F14:** per-currency customer credit balances.
- **F17:** dead code (`ExchangeRates.php`, `fuel_costs`).
- **F20:** negative book while a tanker unloads; left unchanged by design.
- **F24:** notifications.

**Not re-checked:** the audit-gap sweep for equipment events (F16).
