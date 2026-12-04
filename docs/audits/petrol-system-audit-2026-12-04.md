# Miles Petrol: system audit and competitive improvement analysis

Date: 2026-12-04. Scope: `petrol-app` (Laravel 13 + Inertia/React, catalog 1.6.0), `petrol-mobile-app` (Expo), and the shared `packages/platform-client` tenancy layer. Audit only: no application code was changed.

## How to read this report

Every finding carries one of three evidence labels.

| Label | Meaning |
| --- | --- |
| **Verified (probe)** | Reproduced by running the real application code in a test (in-memory SQLite). See [Method](#method-and-limitations). |
| **Verified (code)** | Read in the source, with file and line given. Not run. |
| **Assumption** | A market or operating belief that needs customer interviews before anyone builds on it. |

Recommendations are labelled **Do now**, **Do next**, **Do later** or **Do not implement**.

---

## A. Executive summary

**Maturity.** Miles Petrol is further along than a typical forecourt POS. It already has a station ledger with integer litres (millilitres) and integer money (minor units), idempotent posting on every money and stock write, per-row exchange-rate snapshots, a full cash custody chain (attendant → cashier/drawer → safe → bank in transit → confirmed), two-person controls on shift closing, dips, deliveries, handovers and deposits, pump calibration with test fuel kept out of sales, meter replacement events, a company operations dashboard, and an offline sales outbox on Android. The 85 automated tests pass (1,840 assertions).

**Strengths to keep.** Tenant isolation fails closed (`BelongsToTenant` global scope on every model). Branch isolation is applied consistently: every route-bound record is checked against the current branch (`ensureHere`), with the few exceptions listed in D. History is not rewritten: sales copy price, cost and rate; a new price or rate closes the old one. Cash is never merged across currencies in custody balances.

**Critical weaknesses.** The application records what people say happened very carefully, but it does not yet compare that with what the pumps say happened. Four control gaps were reproduced:

1. A shift with 300 L dispensed on the meter and **no sales recorded** was approved with a cash difference of zero and no exception (F1).
2. A new shift can open with a meter reading **500 L above the last closing**; the gap is never flagged (F2).
3. A verified dip that showed a 100 L shortage, posted after a 100 L sale, **left the shortage off the books** (F3, a calculation bug).
4. Fuel can be received **straight into stock by one person** with no before or after dip, bypassing the controlled delivery workflow (F4).

Together these mean the system cannot yet "account for every litre". Each is a small, contained correction on top of existing tables; none needs a redesign.

**Market readiness.** Ready for supervised pilots at owner-run stations where the owner is present. Not yet ready to be sold as a leakage-control product to absentee owners or multi-branch operators, because the fuel-versus-sales and meter continuity controls above are missing, there are no notifications, and the phone cannot approve anything.

**Differentiation opportunities.** In order of value: (1) meter-driven leakage detection with tolerances and an exception queue; (2) an owner mode in the existing phone app with approvals and push alerts; (3) USD/SSP-aware margin (sale price vs replacement cost at today's rate); (4) corporate fleet accounts built on the existing customer credit ledger; (5) delivery verification with supplier scorecards.

**Most important immediate improvements (Phase 1, about 3 developer-weeks):** F1, F2, F3, F4, F5, F6 and the drawer-expense loophole F7, then tests for each on PostgreSQL.

---

## B. Existing feature inventory

Status key: **Full** fully implemented and verified · **Improve** implemented, needs improvement · **Partial** · **Missing** · **Duplicated** · **Broken** implemented but not working · **Unverified** unable to verify.

| Module | Feature | Status | Implementation evidence | Identified gap | Priority |
| --- | --- | --- | --- | --- | --- |
| Overview | Station home | Full | `HomeController`, `Reports::todaySales/lowTanks/pendingApprovals` | None material | Low |
| Overview | Company operations dashboard | Improve | `Executive.php` (1,177 lines), `OverviewController`, test "shows each station on the operations board" | No meter variance, voids, price changes, meter gaps or bank shortfalls in alerts; alerts are pull-only | High |
| Multi-branch | Branch selection and isolation | Full | `Branches`, `RequireBranch`, `RequireBranchPermission`, `ensureHere`; test "hides another organization and another branch" | Attendant and fuel grade edits cross branches (F9, F19) | Medium |
| Multi-branch | Main branch flag | Full | partial unique index `stations_one_main_branch`; 3 tests | None | – |
| Fuel set-up | Grades, prices, price history | Full | `fuel_prices` effective_from/to; `StationSetup::setPrice`, audit `price.set` | No scheduled price change, no price-change alert, no approval | Medium |
| Fuel set-up | Tanks, pumps, nozzles, nozzle↔tank link | Full | `tanks`, `pumps`, `nozzles`, `nozzle_tank_connections` (unique current tank) | Pump/nozzle edits partly unaudited | Low |
| Meters | Opening/closing readings | Improve | `meter_readings` unique (shift, nozzle, kind); `Shifts::open/submit` | Opening not tied to last closing (F2, probe) | **Critical** |
| Meters | Meter replacement, reset, rollover | Full | `nozzle_events`, `Shifts::meterFloor`, `Reconciliation::metered`; test "lets a replaced meter restart" | – | – |
| Meters | Reading correction | Improve | `Shifts::correct`, audited with reason | Approver can correct then approve; no second person (F15) | Medium |
| Inventory | Book stock + movement ledger | Full | `TankLedger` row lock, `stock_movements` unique idempotency key | Sales hard-blocked at zero book stock (F20) | Medium |
| Inventory | Dips, charts, verification | Full | `Measurements`, `tank_charts` versions, 2-person verify | – | – |
| Inventory | Dip adjustment posting | **Broken** | `Measurements::postAdjustment` | Posts against current book, not the book at the dip (F3, probe) | **Critical** |
| Inventory | Variance mode "sales or meters" | **Broken** | `stations.inventory_mode` column, documented in `docs/features.md` | No code reads it; settings do not save it (F8) | High |
| Inventory | Water detection and hold | Full | `Measurements::flagWater`, `Sales::record` refuses on `water_alert` | Clearing water is one person | Low |
| Sales/POS | Fuel sale, split payment, idempotency | Full | `Sales::record`; tests "sells fuel once", "refuses the same payment method twice" | Sale currency must equal price currency (no USD cash on an SSP price) | High |
| Sales/POS | Void | Improve | `Sales::void` | Self-void, no approval, restores litres the meter says left (F6) | High |
| Sales/POS | Discounts / price override | Missing (by design) | Price always `FuelPrice::current` | Good for control. Corporate negotiated prices missing | Medium |
| Sales/POS | Receipt printing | Full | mobile `lib/receipt.ts`, SUNMI module | Unverified on a device | – |
| Procurement | Purchase orders, partial receipt | Full | `Purchasing::order`, `Deliveries::closeOrder` | – | – |
| Procurement | Controlled delivery (before/after dips, 2-person) | Improve | `Deliveries::start/complete/approve`; tests "holds a delivery until approval" | Free-entry accepted qty, silent when no shift open, no tolerances (F5) | High |
| Procurement | Direct receipt | **Duplicated** | `Purchasing::receive`; routes `purchases/{order}/receive`, `receipts`; offline `fuel.receive` | Bypasses the controlled path (F4, probe) | **Critical** |
| Suppliers | Supplier, payments, outstanding | Improve | `Purchasing::pay/outstanding` | Operational only; no supplier performance view | Medium |
| Shifts | Open, assign, submit, review, approve, reject, reopen | Improve | `Shifts.php`; SoD submitter ≠ approver enforced | Approval ignores fuel variance (F1, probe) | **Critical** |
| Shifts | Assignments, breaks, handovers, shared pumps | Full | `Accountability.php`, 6 tests | – | – |
| Shifts | Exceptions (warning/critical, lifecycle) | Improve | `ShiftExceptions`, approval blocks open critical without note | Raised only for meter events, absences, water, receiving; not for fuel or cash variance | High |
| Cash | Attendant remittance → cashier | Full | `Custody::submitRemittance/confirm`; tests | Disputed has no resolution path (F12) | Medium |
| Cash | Drawer (cash book) | Full | `Cashbook`, `cash_movements` per currency | – | – |
| Cash | Safes, multiple per station, safe-to-safe | Full | `safes`, `Custody::submitBetweenSafes` | Concurrent outflows not locked (F10) | Medium |
| Cash | Bank deposits in transit / confirmed / rejected | Improve | `bank_deposits`, `Custody::*Deposit`; test "keeps a short bank confirmation" | Bank shortfall not recorded or alerted separately (F11) | Medium |
| Cash | Cash counts | Full | `Custody::count`, `cash_counts` | – | – |
| Customers | Customer kinds incl. corporate/NGO/government/fleet | Partial | `customers.kind` | Kind is a label only; no fleet behaviour | Medium |
| Credit | Credit sales, limit, payments, ledger balance | Improve | `Credit.php`, customer row lock; test "refuses credit past the limit" | Balance is one home-currency figure (F14); no statements or invoices | High |
| Expenses | One-off, recurring schedules, catch-up | Improve | `ExpenseCycles`, `expenses:generate` daily 01:00; test | Drawer expense lowers expected cash with no real approval (F7) | High |
| Currency | Company currencies, station enablement, station rates | Full | `Currencies`, `Rates`, `exchange_rates_one_open` index; 8 currency tests | Rates are per station only (no central rate); duplicate service (F17) | Medium |
| Currency | Historical rate on each row | Full | fx_base/fx_quote/fx_rate_minor/reporting_* on sales, receipts, credit, transfers, deposits | – | – |
| Profitability | Cost of sale (moving average), period profit | Improve | `TankLedger` average cost; `Reports::period`, `FinanceController` | No replacement-cost margin; `fuel_costs` table unused | Medium |
| Employees | Attendants, station rostering, username sign-ins | Improve | `Attendant`, `AttendantStation`, `AttendantSignIn` | Cross-branch edit, unaudited, unverified user link (F9) | Medium |
| Employees | Attendance, schedules, payroll | Partial | `shift_schedules` only; payroll is a separate product (`payroll-app`, not deployed) | No clock-in, no attendance, no payroll link | Low (validate) |
| Service bay / store | Work orders, parts, store stock | Full | `ServiceDesk`, `Stores`; tests | Outside the core proposition | Low |
| Transfers | Inter-branch fuel and store transfers | Full | `FuelMoves`, `Stores`; tests | Keep as is; do not extend | – |
| Notifications | Alerts to people | **Missing** | No Notification, Mail or push code in `app/` | Owners must open the dashboard to learn anything | High |
| Reports | Period, by nozzle, by attendant, cash differences | Improve | `Reports::period`, `ReportController` | No exception report, void report, delivery report, customer statement, export | High |
| Audit | Append-only audit log | Improve | `Audit::record`, `audit_logs` | Not enforced (no DB/model guard); several writes unaudited (F16) | Medium |
| Mobile | Sell, sales, shifts, tanks, home | Full | `petrol-mobile-app/src/app/(drawer)/(tabs)` | – | – |
| Mobile | Other pages | Partial | read-only web data at `api/v1/app/<path>` | No approvals on the phone; no push | High |
| Offline | Sale outbox with idempotency | Improve | `OutboxController`, `OfflineInbox`, mobile `offline/outbox.ts`; tests "applies an offline sale once" | Sync-time timestamps; refused sales can be discarded unseen (F13 offline) | High |
| Platform | Roles (5), separation-of-duties warnings, plan limits | Full | `platform/catalog.json` 1.6.0 | SoD is warn-only for self-void | Medium |
| Ops | Backups and disaster recovery | Unverified | Not in the app repo for petrol | Needs an ops runbook check | Medium |

---

## C. Competitive gap analysis

Effort is developer-days for one experienced developer on this codebase, including tests.

### C.A Fraud prevention and revenue leakage

**What exists.** Per-nozzle metered litres vs sold litres vs test litres are already computed (`Reconciliation::detail`, field `variance`) and shown on the shift and readings pages. Cash expected vs counted per attendant and per currency. Two-person rules on closing, dips, deliveries, deposits and handovers. Prices cannot be overridden at the pump.

**What is missing.**

| Control | Today | Gap |
| --- | --- | --- |
| Unrecorded fuel sales | Variance shown, never acted on | Not used at approval; no exception; expected cash ignores it (F1) |
| Meter manipulation | Closing ≥ opening enforced | Opening free-entry; no continuity with previous closing (F2) |
| Suspicious stock adjustments | Two people, but no reason | No reason code, no tolerance, bug in amount (F3) |
| Unexplained losses | Dip variance on dashboard, summed company-wide | No per-tank tolerance (e.g. 0.3–0.5 % of throughput), no trend |
| Voids / cancellations | Reason required | Self-void allowed, no approval, no void-rate monitor (F6) |
| Price changes | Audited | No alert to owner; no "price changed mid-shift" marker |
| Cash shortage/overage | Approved shortage shown | No per-attendant history; no tolerance; foreign-currency difference not stored (F13) |
| Duplicates | Idempotency everywhere; duplicate supplier reference refused | Good |
| Changes to completed transactions | Approved shifts are frozen for voids and corrections | Good |
| Employee fraud indicators | None | No per-attendant scorecard (variance, voids, shortages, disputes) |

**Recommendation (Do now, about 8 days).**
1. A **station tolerance profile** on `stations.operations` (JSON already exists): nozzle variance litres and percent, cash variance per currency, dip variance percent, delivery variance percent, void count per shift.
2. On `submit`, compute variances and **raise exceptions automatically** through the existing `ShiftExceptions::open` (source_type `nozzle`, `cash`, `meter_gap`). Above tolerance = critical; inside tolerance = recorded, not raised.
3. Approval already refuses open critical exceptions without a note. That rule then covers fuel and cash.
4. Make `inventory_mode` real: in `meters` mode, expected revenue = metered litres × price per nozzle, so unrecorded sales show as a cash shortage.

Language in the UI and reports must stay neutral: an exception is *a difference to explain*, not a finding about a person. Confirmed fraud is a human decision recorded at resolution.

- Business value: very high; this is the product's headline.
- Complexity: low–medium (tables exist).
- Dependencies: none.
- Security: tolerances must be a `stations.manage` setting and audited, or a manager can widen them to hide losses.
- Customer validation: tolerance defaults, and whether stations sell from meters (bulk totals at shift end) or record every sale.

### C.B Advanced multi-currency (SSP/USD)

**What exists.** Company currency list, station enablement, station rates with history (`effective_from/to`, one open rate per pair), rate snapshot copied on every money row, per-currency drawer and safe balances, per-currency shift counts, labelled converted totals. Test "keeps each currency separate through sales, handovers, safes, deposits and the dashboard" passes. **Historical transactions are not rewritten by a new rate (verified, tests).**

**Gaps.**
- A sale must be paid in the currency of its price. A driver paying USD cash for an SSP-priced sale cannot be recorded (Verified code: `Sales::payments` uses the sale currency for every row). This is likely the most common real case. *Assumption, validate.*
- Rates are station-only. No company rate that stations inherit.
- Customer balances are one home-currency number (`Credit::balance` sums `reporting_amount_minor`). A USD customer's debt is not held in USD, and payments at a newer rate silently absorb the FX difference (F14).
- No replacement-cost margin: profit uses moving-average cost in home currency. With SSP depreciating, a station can show profit while selling below the cost of the next USD-priced tanker.
- Foreign cash difference is checked but not stored at approval (F13).

**Recommendation.**
- Do now: store the per-currency expected and difference on the shift at approval (`counted_by_currency` already exists; add `expected_by_currency`). 1 day.
- Do next: mixed-currency tender on one sale (payment row currency + rate snapshot per row, change given in the sale currency). 4 days.
- Do next: company default rate with optional station override. 2 days.
- Do next: customer balances per currency (sum `amount_minor` grouped by `currency`; keep the converted figure as a labelled estimate). 2 days.
- Do next: "replacement margin" on the dashboard = current price − last delivery unit cost converted at today's rate. 2 days.
- Business value: high in South Sudan. Security: rate changes must stay audited and permissioned (they are).

### C.C Corporate fuel and fleet management

**What exists to extend.** `customers` (kinds include corporate, NGO, government, fleet), credit limit enforced under a row lock, credit ledger with idempotency, credit sales tied to sales, `vehicles` table (registration, customer) used by the service bay, sale payments with a reference field.

**What is missing.** Vehicle and driver on a sale; authorised vehicle/driver lists; per-vehicle and per-period limits; fuel-type restrictions; branch permissions; odometer capture; prepaid accounts; statements and consolidated invoices; export; a customer portal.

**Recommendation.** Extend, do not duplicate:
- Reuse `vehicles` for fleet vehicles (add `fuel_product_id` restriction, `daily/weekly/monthly_limit_milli`, `active`). Add a small `customer_drivers` table and `customer_branch_access`.
- Add nullable `vehicle_id`, `driver_id`, `odometer` to `fuel_sales`. Enforce limits inside `Sales::record` where the credit limit is already enforced.
- Authorisation: start with a **per-vehicle PIN or printed QR of the vehicle id** checked at the pump. No card hardware.
- Prepaid = a credit customer with a negative opening balance (a deposit entry), not a new ledger.
- Statements and consolidated monthly invoice as a report + PDF, sent to Finance as one invoice event.
- Portal: **Do later**, read-only, after statements prove useful.
- Effort: about 12 days without the portal. Value: high (corporate accounts are recurring revenue and stick). Validation needed on authorisation method and invoice cadence.
- Security: limit checks must happen server-side on sync too (they would, via `Sales::record`); offline sales could exceed a limit until synced, so the phone should refuse fleet sales offline unless a cached allowance exists.

### C.D Owner and management mobile experience

**What exists.** The phone shows home figures and reads every web page as data (operations dashboard, cash, reconciliation, deliveries) but **cannot act** on them: "Changing them ... is done on the web" (`docs/features.md`, mobile app). No push notifications exist anywhere.

**Recommendation.** Extend `petrol-mobile-app`; do not build a second app.
- Do next: an **Approvals** screen (shift approve/reject, delivery approve, deposit confirm, exception resolve, cash handover confirm) calling the same controllers online-only. 6 days.
- Do next: push via Expo notifications for critical exceptions, shift waiting, deposit waiting, low tank. Needs a small device-token table and a queued notifier. 4 days.
- Do next: "Owner" home: today by branch, stock days remaining, cash by custody stage per currency, open exceptions. Mostly existing `Executive` data. 3 days.
- Value: very high for absentee owners. Validation: which approvals owners will really do from the phone.

### C.E Fuel delivery verification

**What exists.** PO → pending receipt with before-dip → completion with after-dip → sales during unloading subtracted from the ledger → second person approves → stock and Finance bill posted once. Optional block on dispensing during unloading.

**Gaps (F4, F5).** A second, direct receiving path skips all of this. Accepted quantity is typed freely rather than derived. Supplier short delivery (declared vs accepted) is stored but never raised. Exceptions are skipped when no shift is open. No tolerance, no temperature correction, no photos/documents, no supplier scorecard.

**Recommendation.**
- Do now: one receiving path. Remove or admin-gate `purchases/{order}/receive`, `receipts`, and offline `fuel.receive`, or make them create a *pending* delivery. 2 days.
- Do now: raise exceptions without needing an open shift (store branch-level exceptions, or attach to the next shift); require a note to approve when variance exceeds tolerance. 2 days.
- Do next: accepted defaults to measured (after − before + dispensed); entering something else needs a reason. Supplier scorecard report (shortage % by supplier, tanker, driver). Photo of delivery note via the phone. 5 days.
- Do later: temperature correction to 15 °C, only if customers ask (Assumption).

### C.F Offline operations

**What exists.** Phone queues `sale.record` only; submission id = idempotency key; server replays results to the same user/branch/kind only; refused entries wait on the phone for retry or discard; tokens in SecureStore. Sensitive cash steps (confirm, safe, deposit) are online-only (good, matches the stated decision).

**Gaps.**
- **Timestamps:** `sold_at = now()` at sync (`Sales.php:169`); device `queued_at` is not sent; `app_submissions.queued_at` exists but is never written. Offline sales land in the wrong hour, and on the wrong shift if the shift changed.
- **Discarded sales:** a refused sale can be "let go" on the phone and the station never knows. Those litres are dispensed but unrecorded; only F1's meter check would catch them.
- **No device registry:** no list of devices, last sync time or count of unsent items; a lost phone cannot be remotely cleared beyond token revocation.
- **Local data:** page cache and outbox are plain AsyncStorage (customer names, cash pages).
- **Price while offline:** server re-prices at sync; if the price changed, the payments no longer match and the sale is refused. Correct for control, confusing for staff.

**Recommendation (Do next, about 6 days).** Send and store device time alongside server time (keep server time authoritative, flag drift > 10 min). Attach a late sale to the shift that was open at device time if that shift is not yet approved; otherwise raise an exception. Report "refused" and "let go" back to the server as a non-posting record. Add `devices` (id, user, branch, last_seen, pending_count). Accept the device's price if a price row was effective at device time. Clear cached pages on sign-out (already clears; confirm on device).

### C.G Fuel stock forecasting

**Data available.** `stock_movements` (every sale, receipt, transfer, count with time), `fuel_receipts` (supplier, ordered vs received dates via `purchase_orders.expected_on`), tank `reorder_milli`, `low_stock_milli`, `safe_fill_milli`.

**Recommendation (Do later, about 4 days).** Per tank: average daily sales over the last 7 and 28 days (median to resist outliers), days of stock = book ÷ average, depletion date, reorder date = depletion − supplier lead time (from PO ordered_at → first receipt). Show "not enough history" below 7 days of sales. Weekday pattern only after 8 weeks of data. No machine learning.

---

## D. Technical findings

Ranked by severity and business impact.

| # | Finding | Severity | Affected files | Business impact | Recommended correction |
| --- | --- | --- | --- | --- | --- |
| F1 | Shift approval ignores metered-vs-sold litres; expected cash comes only from recorded sales. **Probe:** 300 L metered, 0 sold → approved, difference 0, no exception. | Critical | `app/Petrol/Shifts.php:351-425`, `app/Petrol/Reconciliation.php:40-123` | Unrecorded sales are invisible: the core leakage the product is meant to stop | Auto-raise nozzle variance exceptions on submit with tolerances; meters mode for expected revenue (C.A) |
| F2 | Opening meter reading is free entry at shift open with no continuity check. **Probe:** last closing 1,000, new opening 1,500 accepted, 0 exceptions. | Critical | `app/Petrol/Shifts.php:90-108` | Fuel sold between shifts disappears from every report | Opening = last closing unless an approved `nozzle_event`; otherwise refuse or raise a critical `meter_gap` exception |
| F3 | Dip adjustment uses the book at posting time, not at the dip. **Probe:** dip −100 L, sale 100 L, post → book 4,900 L instead of 4,800 L. | Critical | `app/Petrol/Measurements.php` `postAdjustment` (`$variance = measured − tank->quantity_milli`) | Stock losses erased (or invented) whenever fuel is sold between dip and approval, which is normal | Post the stored `variance_milli` (book at dip time); add a regression test |
| F4 | Direct receiving bypasses the controlled delivery workflow. **Probe:** `POST receipts` → status approved, approver = receiver, no before dip, stock +1,000 L. | High | `app/Petrol/Purchasing.php:91-206`, `routes/web.php` (`purchases/{order}/receive`, `receipts`), `app/Petrol/OfflineInbox.php` `receive` | One person can put any quantity into stock and create a supplier bill | Route all receiving through `Deliveries`; remove or admin-gate the direct path |
| F5 | Delivery checks: accepted quantity typed freely; supplier shortfall never raised; exceptions silently skipped when no shift is open; no tolerance; approval needs no note on a variance | High | `app/Petrol/Deliveries.php` `complete`, `flag` | Short deliveries absorbed into stock or written off unseen | Default accepted to measured; tolerance; branch-level exceptions; note required above tolerance |
| F6 | Voids: allowed by the person who sold (SoD warn only), any time before approval (including after closing is submitted), return litres to book stock although the meter moved | High | `app/Petrol/Sales.php:210-282`, `platform/catalog.json` SoD | Classic cash-skimming route: pocket cash, void the sale | Void needs a second person (or manager) after N minutes or after submission; void count in exceptions; keep litres as a variance, not stock |
| F7 | Drawer expenses lower expected cash immediately; "approve" is a status flip by anyone with `expenses.manage`, including the recorder, unaudited | High | `app/Http/Controllers/ExpenseController.php:186-195`, `app/Petrol/Cashbook.php` `expense` | A cash shortage can be "explained" by an expense the same person approves | Drawer expenses above a threshold go through a second person (reuse the payout pattern in `Custody::submitPayout`); audit approval |
| F8 | `inventory_mode` ("variances from sales or meters") is documented and stored but never read or saved | High | `app/Models/Station.php`, `SettingsController.php`, `docs/features.md` | Customers configure a control that does nothing | Implement as part of F1, or remove from the docs |
| F9 | Attendant records editable from any branch; `user_id` link accepts any UUID, not checked as a member; attendant saves not audited | Medium | `app/Http/Controllers/AttendantController.php:64`, `app/Petrol/StationSetup.php:169-193` | A manager can relink who an attendant is, which drives "sell only as yourself" and remittance ownership | Require the attendant to be rostered here (or org scope); validate `user_id` against platform members; audit |
| F10 | Safe outflows (safe-to-safe, payout from a safe) check the balance without locking the safe row; only deposit submit locks it | Medium | `app/Petrol/Custody.php` `confirm`, `guardSource`, `safeBalance` | Two simultaneous outflows on PostgreSQL could overdraw a safe on paper | Lock the source safe in `confirm` before `guardSource` |
| F11 | Bank shortfall (confirmed < submitted) stored only as a field; no separate record, exception or alert; dashboards use the submitted amount | Medium | `app/Petrol/Custody.php` `confirmDeposit`, `Executive.php` custody | Cash lost between safe and bank is not reported | Record a `bank_shortfall` cash movement/exception; show on the dashboard |
| F12 | Disputed cash handover is a final state; no resolution workflow; no exception raised | Medium | `app/Petrol/Custody.php` `confirm` | Shortfalls between attendant and cashier are not followed up | Raise an exception on dispute; resolution note |
| F13 | Offline sales stamped at sync time; device time not sent; `app_submissions.queued_at` never written; refused sales can be discarded on the phone unseen | Medium | `Sales.php:169`, `OfflineInbox.php`, `OutboxController.php`, mobile `src/offline/outbox.ts` | Wrong shift/hour attribution; invisible litres | See C.F |
| F14 | Customer balance is one home-currency figure; FX differences absorbed silently | Medium | `app/Petrol/Credit.php` `balance`, `receive` | USD corporate debts misstated as SSP moves | Per-currency balances; converted total labelled as estimate |
| F15 | Meter correction allowed for the approver and after submission, no second person | Medium | `app/Petrol/Shifts.php:204-236` | Approver can make variance disappear then approve | Correction after submission needs a different person from the approver |
| F16 | Audit log is append-only by convention only; several writes unaudited (attendants, expense approval, some equipment) | Medium | `app/Models/AuditLog.php`, `app/Petrol/Audit.php` | Weak evidence in disputes | Model guard against update/delete; DB grant or trigger on PostgreSQL; audit the gaps |
| F17 | Dead or duplicated code: `ExchangeRates.php` duplicates `Rates.php` (unused, SSP/USD hard-coded); `fuel_costs` table unused; empty `resources/js/pages/records/` | Low | as named | Confusion for maintainers | Delete after confirming no callers |
| F18 | Performance: `Money::currency()` and `Money::decimals()` query the database on every call, inside loops; custody balances load all rows into PHP; missing indexes (`cash_transfers` on shift/source/status and destination; `bank_deposits.safe_id`; `meter_readings(nozzle_id, recorded_at)`; FK columns are not auto-indexed on PostgreSQL) | Medium | `app/Support/Money.php:20-44`, `app/Petrol/Custody.php`, migrations | Slow dashboards as data grows; higher hosting cost | Memoise per request; SQL sums; add indexes |
| F19 | Fuel grades are company-wide but editable by a branch-only manager | Low | `ProductController.php:58` | One branch can rename or deactivate a grade for all | Require organisation scope for grade edits |
| F20 | Sales are refused when book stock would go below zero; a delivery enters book stock only at second-person approval | Low | `TankLedger::issue`, `Deliveries::approve` | A station can be blocked from selling while a tanker is unloading into a near-empty tank | Allow negative book with a critical exception, or post provisional stock at completion |
| F21 | Concurrency is untested: tests run on in-memory SQLite, where `lockForUpdate` does nothing | Low | `phpunit.xml` | Race conditions would only appear in production | Run the suite on PostgreSQL in CI, as other apps do |
| F22 | Phone stores cached pages and the outbox unencrypted; no device registry or remote wipe | Low | `petrol-mobile-app/src/offline/*` | Data exposure on a lost phone | Encrypted storage for the outbox; device list with revoke |
| F23 | Any `cash.reject` holder (not only the named cashier) can reject a remittance; deposit reject has no self-check | Low | `Custody::reject`, `rejectDeposit` | Minor process abuse | Restrict to the named recipient or a manager |
| F24 | No notifications of any kind | Medium (product) | – | Owners learn late | See C.D |

**Verified as correct** (no finding): tenant scope on every model except `User`; route-bound records checked against the branch (swept every controller action with a bound model; exceptions listed in F9/F19, plus `CustomerController::show` which is company-wide by design); idempotency keys unique per organisation; integer money and volume; one open shift per station enforced by a partial unique index; credit limit checked under a customer row lock; a shift cannot be approved by its submitter; delivery, dip and handover approvals refuse the recorder; historical rates and prices are copied, not referenced.

### Remediation status (Phase 1, 2026-12-04)

Built locally on `products/mel-collect`, uncommitted and not deployed. A finding is **Resolved** only where the change is implemented and a test proves it. Tests are in `petrol-app/tests/Feature/OperationalIntegrityTest.php` (OI), `tests/Feature/LossPreventionTest.php` (LP), `tests/Feature/PetrolOperationsTest.php` (PO) and `tests/Concurrency/ConcurrencyTest.php` (CC, PostgreSQL only). Evidence: 118 tests passed on SQLite and 127 on PostgreSQL 17 (`petrol_test`), including 9 concurrency races.

| # | Status | What changed | Test evidence |
| --- | --- | --- | --- |
| F1 | Resolved | Submit and approval raise a critical `fuel_variance` per nozzle beyond tolerance (metered vs sold + tested + cancelled-with-return); approval is operational closure, and the shift stays *unreconciled* until its exceptions are settled. Expected **cash** is still built from recorded sales; unaccounted litres and their value appear on the overview rather than in expected cash. | OI F1; LP "accounts for sales and tolerance…", "raises an exception when recorded sales exceed…", "reconciles a shift once…", overview test |
| F2 | Resolved | Opening defaults to the last closing or approved meter replacement; a gap raises a critical `meter_gap` (deduplicated); an opening below the last closing too. | OI F2; LP "flags an opening below the last closing…" |
| F3 | Resolved | Posting uses the stored `variance_milli`; idempotent; stale dips refused; reason required; out-of-tolerance dips raise `tank_variance`. | OI F3; LP stale dip, delivery-between-dip, tank exception; CC dip races |
| F4 | Resolved | `Purchasing::receive` removed; purchase-order, direct and phone receiving all start a `Deliveries` record. | OI F4; LP "only starts a delivery from the phone"; CC delivery approval race |
| F5 | Resolved | Accepted defaults to measured; override and unmeasured need reasons and raise critical exceptions; supplier shortfall raised; branch-level exceptions when no shift is open; tolerance; approval note when flagged; rejection; capacity rechecked at approval. | LP "needs a reason to accept more…", "refuses a delivery past the tank safe fill…" |
| F6 | Resolved | Cancellation is a typed request decided by someone other than the requester and seller; refund/correction keep stock down and book a Finance write-off; pending requests block approval; pattern exception above tolerance. | LP refund, fuel returned, seller cannot decide, branch/tenant isolation; CC reversal race |
| F7 | Resolved | Every drawer expense is pending until a different person approves; only then the drawer movement and Finance event; approve/reject audited. (No amount threshold: all drawer expenses need approval.) | LP "keeps a drawer expense in the drawer…", "does not let an unapproved expense hide…"; CC expense race |
| F8 | Resolved | `inventory_mode` removed (migration) and from the docs; source of truth documented: the stock ledger is book stock, meters and dips are evidence. | Migration + `docs/features.md`; suite green |
| F9 | Resolved | Attendant update returns 404 unless rostered at this branch; `user_id` must exist; saves audited. | LP "does not let a manager at another station edit an attendant…" |
| F10 | Resolved | `Custody::confirm` locks the source safe or shift before checking the balance. | CC "confirms a cash handover once and never overdraws a safe…"; failed when the lock was removed |
| F11 | Partly resolved | A shortfall raises a critical `bank_shortfall` exception. Custody dashboard figures still show the submitted amount. | PO deposit test (`bank_shortfall` asserted) |
| F12 | Resolved | A dispute raises `cash_dispute`, followed up through the exceptions workflow. | PO dispute test (`cash_dispute` asserted) |
| F13 | Resolved | Phone sends `occurred_at`, device id and clock; sale priced and attributed at that time; late sales refused and recorded (`offline_rejections` + critical exception); let-go recorded at the station; future clocks flagged. | LP five offline tests; CC duplicate submission race |
| F14 | Open | Not in Phase 1. Customer credit balance is still one home-currency figure. | — |
| F15 | Resolved | Correction keeps the original reading and who corrected it; the corrector cannot approve the shift. | LP "keeps the first reading when a meter is corrected…" |
| F16 | Resolved | `AuditLog` refuses update/delete; PostgreSQL trigger makes `audit_logs` append-only; attendant saves, expense decisions, tolerances, reversals, deliveries and exceptions audited. Equipment gaps named in the audit were not re-swept. | LP "never rewrites or deletes an audit row", tolerances test |
| F17 | Open | Dead code not removed in this phase. | — |
| F18 | Partly resolved | Indexes added (`cash_transfers`, `bank_deposits`, `meter_readings(nozzle_id, recorded_at)`). `Money::currency()`/`decimals()` memoisation and SQL custody sums not done. | Migration runs on SQLite and PostgreSQL |
| F19 | Resolved | Grade edits need the owner or organisation-wide `products.manage`. | LP "only lets the owner or an organisation-wide manager change a fuel grade" |
| F20 | Open (unchanged by design) | Sales still refused below zero book; delivery still enters stock at approval. | — |
| F21 | Resolved | `tests/Concurrency` harness (worker processes, `_test` DB guard); CI petrol job on `postgres:17`. | CC 9 races green locally; CI not yet run |
| F22 | Partly resolved | Device register (id, clock, pending count, app version). Outbox still in unencrypted app storage (documented); no remote wipe. | LP "warns at closing when a phone still holds unsent items" |
| F23 | Resolved | Only the named recipient (or the safe custodian) can refuse a handover; deposit reject has a self-check. | LP "only lets the named cashier refuse a cash handover" |
| F24 | Open | No notifications in Phase 1. | — |

---

## Section 5. Cash custody model check

Chain: Customer → Attendant → Cashier → Station Safe → Bank in transit → Confirmed deposit. **The model is sound; keep it.**

| Requirement | Result | Evidence |
| --- | --- | --- |
| Handovers are not sales | Pass | Remittance posts `CashMovement::REMITTANCE` to the drawer, never `fuel_sales`; test "keeps attendant cash until the cashier counts it" |
| Cash stays with the sender until confirmed | Pass | `attendantHeld` subtracts only confirmed/disputed transfers |
| Partial handovers go to dispute | Partial | Status `disputed`, counted amount moves, difference stays with sender; no resolution workflow (F12) |
| No self-approval | Pass | initiator ≠ confirmer; named recipient must confirm; deposit preparer ≠ confirmer |
| Balances per currency | Pass | `currency` on transfers, drawer, safes, deposits; test "keeps each currency separate" |
| Multiple safes, safe transfers | Pass (with F10) | `safes`, `submitBetweenSafes` |
| Deposits in transit until confirmed | Pass | `submitted` counted out of safe; dashboard `depositsInTransitMinor` |
| Rejected deposit returns to safe | Pass | `rejected` is excluded from `safeBalance` |
| Bank-confirmed shortage recorded separately | Partial | Field only (F11) |
| Direct customer payments to cashier | Pass | `collected_by = cashier` posts to drawer; credit payments post `CUSTOMER_PAYMENT` |
| Shift close considers confirmed handovers | Pass | `expectedByAssignment` subtracts confirmed remittances once per attendant |
| Traceable audit | Pass (with F16) | `cash.submitted/confirmed/rejected/deposit_*` |
| Concurrency | Partial | Transfer rows locked; safe not locked for safe outflows (F10) |
| Manipulation route | Found | Drawer expense with self-approval (F7) |

## Section 6. Fuel and shift reconciliation edge cases

| Case | Handled? | Note |
| --- | --- | --- |
| Several attendants on one nozzle | Yes | `shared_pumps`; sales stay with the seller (test) |
| Price change during a shift | Yes | Each sale copies its price; metered-revenue mode (C.A) must use per-sale prices plus the current price for unsold litres |
| Meter reset or replacement | Yes | `nozzle_events`, `meterFloor` |
| Calibration/test fuel | Yes | `fuel_draws`, excluded from sold, returned to tank |
| Fuel returned to tank | Yes | test draw return |
| Credit sales | Yes | Not in expected cash |
| Mixed currency | Partial | Separate counts, but one currency per sale |
| Attendant handover mid-shift | Yes | `attendant_handovers` with readings |
| Pending offline sales | **No** | Shift can close while sales wait on a phone; they are then refused (F13) |
| Unresolved cash handovers | Partial | Pending nozzle handovers block silent approval; pending *cash* remittances do not |
| Delivery during an active shift | Yes | Unloading sales subtracted; optional dispensing block |
| Gap between shifts | **No** | F2 |
| Unexplained variance at close | **No** | F1 |

---

## E. Prioritised roadmap

### Phase 1: Critical corrections (about 15 developer-days)

| Item | Class |
| --- | --- |
| F3 dip adjustment amount fix + regression test | Do now |
| F2 meter continuity (opening = last closing or approved event) | Do now |
| F1 variance exceptions on submit with tolerances; make `inventory_mode` real (F8) | Do now |
| F4 single receiving path | Do now |
| F5 delivery tolerances, exceptions without an open shift | Do now |
| F6 void control (second person after submission, void count) | Do now |
| F7 drawer expense approval by a second person | Do now |
| F10 lock safe on outflow; F12 dispute exception; F11 bank shortfall record | Do now |
| F9, F19 branch scope on attendants and grades; audit gaps (F16) | Do now |
| F21 run the suite on PostgreSQL in CI | Do now |

### Phase 2: Market differentiation (about 25 days)

| Item | Class |
| --- | --- |
| Exception report and per-attendant scorecard (variance, voids, shortages, disputes) | Do next |
| Push notifications + phone Approvals screen + owner home | Do next |
| Mixed-currency tender; per-currency customer balances; company default rate | Do next |
| Replacement-cost margin | Do next |
| Delivery: accepted defaults to measured; supplier scorecard; delivery-note photo | Do next |
| Offline: device time, late-sale attribution, refused/discarded reporting, device list | Do next |
| Performance: memoise currency, SQL sums, indexes (F18) | Do next |

### Phase 3: Corporate fuel management (about 15 days, after validation)

| Item | Class |
| --- | --- |
| Fleet vehicles, drivers, limits, grade restriction, branch access on existing customer/vehicle tables | Do next (after interviews) |
| Vehicle/driver/odometer on sales; PIN or QR authorisation | Do next |
| Statements, consolidated monthly invoice, CSV/XLSX export | Do next |
| Prepaid accounts as negative opening balance | Do later |
| Read-only corporate customer portal | Do later |
| Fuel cards / hardware | Do not implement |

### Phase 4: Operational intelligence (about 8 days)

| Item | Class |
| --- | --- |
| Days-of-stock, depletion and reorder date per tank | Do later |
| Weekday pattern, supplier lead time | Do later |
| Trend alerts on tank loss % | Do later |
| Machine-learning forecasting | Do not implement |

### Phase 5: Future expansion

| Item | Class |
| --- | --- |
| Miles Fuel Network (see below) | Do later, separate approved architecture and business model |
| Payment processing or settlement between stations | Do not implement (now) |
| More inter-branch transfer features, general ledger, WebSockets | Do not implement |
| Temperature-corrected volumes | Do later, only if customers ask |

---

## Section 7. South Sudan market readiness

| Condition | Readiness | Evidence / note |
| --- | --- | --- |
| Unreliable internet | Partial | Sales queue offline; everything else needs a connection (by design). C.F fixes the gaps |
| Power cuts | Partial | Phone + POS terminal work on battery; web needs a connection |
| Currency depreciation, frequent rates | Partial | Rate history and snapshots are strong; replacement margin and mixed tender missing |
| Cash-heavy trade | Strong | Full custody chain |
| Staff with limited experience | Partial | Attendants are phone-only with five tabs (good). Web has about 36 menu items for managers (heavy) |
| Affordable Android, POS terminals | Strong | Expo app, SUNMI printer module (not yet verified on a device) |
| Shared computers | Partial | Session per user; no quick user switch or auto-logout setting seen |
| Receipt printing | Strong (unverified on device) | system print dialog + SUNMI |
| Multiple branches | Strong | company dashboard, staff across stations |
| Backup and recovery | Unverified | not in this repo for petrol |
| Simple onboarding | Strong | create business and first branch from the phone; username sign-ins for attendants |
| Low running cost | Strong | one Laravel app per product, no WebSockets, queue on database |

**Validated by the code:** offline sale queue, SSP/USD separation, attendant phone-only role, username sign-ins without email, receipt printing paths.

**Assumptions needing interviews:** that stations price in SSP but take USD cash for the same sale; that most stations record each sale (vs meter totals at shift end); acceptable loss tolerances; whether owners will approve from a phone; whether corporate customers want PIN/QR or paper vouchers; monthly vs per-fill invoicing; whether attendance/payroll belongs in the petrol product.

**Simplification ideas (no loss of control).** A "Close my shift" wizard (readings → counts → submit) instead of separate pages; merge Readings into the shift page (it duplicates the per-nozzle table in Reconciliation); hide Service bay, Store and Transfers until switched on per station; one "Approvals" inbox instead of approvals spread over Shifts, Deliveries, Handovers, Exceptions, Cash.

---

## Section 8. Miles Fuel Network: feasibility

**Today's architecture.** Each organisation (station company) is a sealed tenant: every row carries `organization_id`, reads fail closed, and customers belong to one station company. Nothing crosses tenants, which is correct.

**What a network would need.**
- A **network customer** (the fleet owner) and its vehicles living on Miles Central, not in any station tenant.
- **Authorisation tokens** issued by Central (signed, short-lived, per vehicle, with limits) that a station verifies without seeing the fleet's other data. The platform already signs module events (`shared-module-kit` `EventToken`, JWKS), so the pattern exists.
- Each station records the fill as its own credit sale against a **local mirror** of the network customer; Central receives a copy of the fill (vehicle, litres, price, station) to apply limits and build the consolidated statement.
- **Settlement** stays outside software at first: each station invoices the fleet owner (or Miles invoices and remits). Disputes on a fill go to the station that recorded it.

**Risks.** Credit exposure (who carries the debt if the fleet does not pay); handling third-party money (possible payment-services licensing); data ownership (a station must not see a fleet's fills at competitors; a fleet sees all its own fills); station pricing independence (the fleet sees each station's price per fill); reputational risk if one station misbehaves.

**Revenue.** Per-vehicle subscription for fleets; a per-litre or per-transaction network fee; a premium "network member" plan for stations; acquisition: fleets pull stations onto Miles Petrol.

**Verdict.** Feasible on the current platform without breaking tenancy, *after* Phase 3 works inside one station company. Do later, with a separate architecture decision record and a commercial and legal review. No payment processing or cross-tenant access until then.

---

## Section 10. User experience by role

| Role | Today | Recommendation |
| --- | --- | --- |
| Business owner | Company dashboard on the web; read-only on the phone | Owner home + approvals + push on the phone (C.D) |
| Administrator | Everything; currencies and categories | Keep |
| Branch manager | Everything at the branch; about 36 menu items | Approvals inbox; close-shift wizard; hide unused modules |
| Fuel attendant | Phone only, five tabs | Keep; add "my cash held" and "my variance" on Home |
| Cashier | Folded into Accountant | Accountant holds selling and stock adjustment (SoD warn). Consider a narrow Cashier role again if customers separate the jobs (validate) |
| Safe custodian | Custodian field on a safe | Keep; phone confirm for deposits |
| Storekeeper | Folded into Accountant | Keep unless asked |
| Accountant / finance | Cash, expenses, deposits, reports | Exception and void reports; exports |
| Corporate customer | None | Statements first; portal later |

Keep the single consolidated operations dashboard with role filtering. Do not add new frontend libraries or separate dashboards.

---

## F. Customer validation checklist

**Owners**
1. How do you find out today that fuel or cash is missing? How long after?
2. What loss per month (litres or %) would you accept as evaporation and measurement error?
3. Would you approve shift closings and bank deposits from your phone? Which ones?
4. Do you set prices in SSP, USD or both? How often do they change?
5. How do you judge whether you are making money when the SSP falls?
6. How many branches; who runs each; are you there daily?
7. What would you pay per station per month for loss alerts? (Do not anchor a price.)

**Managers**
1. At shift end, do you take meter totals and cash, or check each sale?
2. How often do readings, dips and cash not agree? What do you do then?
3. Do attendants ever void or correct sales? Who allows it?
4. How do you receive a tanker today? Do you dip before and after? What happens with a short delivery?
5. Do you pay small expenses from the drawer? Who allows them?

**Attendants and cashiers**
1. Does a customer ever pay USD for an SSP price (or the reverse)? How do you give change?
2. What happens when the network is down? Do you write sales on paper?
3. Do you share a phone or terminal with other attendants?
4. How do you hand cash to the cashier; do you get a receipt?

**Corporate fuel customers (NGOs, government, transport, construction)**
1. How do you control which vehicles and drivers can fuel, and how much?
2. Vouchers, cards, PIN, QR, or a letter? What fails today?
3. Do you need odometer per fill? Monthly or per-fill invoices? In which currency?
4. Would you prepay? Would you use stations outside one company if they were connected?

**Features that need validation before building:** mixed-currency tender, metered-revenue mode default, tolerance defaults, phone approvals, every Phase 3 item, attendance/payroll in petrol, a separate Cashier role, temperature correction, the Fuel Network.

---

## G. Final recommendations

- **Preserve:** tenancy and branch checks, idempotent posting, integer money and litres, rate snapshots, the custody chain, two-person rules, calibration and meter events, the phone sell flow and outbox, single company dashboard.
- **Improve:** shift approval (F1), meter continuity (F2), delivery checks (F5), voids (F6), drawer expenses (F7), bank shortfall and disputes (F11, F12), offline timestamps (F13), multi-currency tender and balances, reports and exports.
- **Consolidate:** one receiving path (F4); one rates service (delete `ExchangeRates.php`); Readings into the shift page; one approvals inbox.
- **Remove:** `ExchangeRates.php`, unused `fuel_costs`, empty `pages/records`; `inventory_mode` from the docs if not implemented.
- **Implement (missing):** variance exceptions and tolerances, notifications, phone approvals, exception/void/delivery reports, fleet accounts, forecasting.
- **Technical debt:** PostgreSQL CI (F21), per-request currency memoisation and indexes (F18), audit-log enforcement (F16), safe locking (F10), 1,177-line `Executive.php` split by section.
- **Paid add-ons (subscription revenue):** Loss Control (variance exceptions, scorecards, alerts), Owner app with approvals, Fleet & Corporate accounts (per vehicle), multi-branch Operations dashboard, later the Fuel Network.
- **Keep optional (per station switch):** service bay, store, inter-branch transfers, shared pumps, dispensing during unloading, metered-revenue mode, fleet module.

---

## Method and limitations

**Inspected:** routes (`web.php`, `api.php`, `console.php`), all 14 migrations, the 31 services in `app/Petrol`, all controllers and middleware, `platform/catalog.json`, `docs/features.md`, tenancy trait in `packages/platform-client`, mobile `src/offline`, storage and navigation.

**Ran:** the full suite (85 passed, 1,840 assertions, 65 s) on in-memory SQLite. Four probe tests were added temporarily under `tests/Feature/`, run once, and deleted; `git status` shows no change in `tests/`. Probe results:

| Probe | Result |
| --- | --- |
| Dip −100 L, then a 100 L sale, then verify and post by a second person | Book 4,900 L; expected 4,800 L |
| Close at 1,000; open next shift at 1,500 | Accepted; 0 exceptions |
| 300 L metered, 0 sales; approve by a second person | Approved; cash difference 0; 0 exceptions |
| `POST receipts` by one manager | Approved instantly; approver = receiver; no before dip; book +1,000 L |

**Not verified:** behaviour on PostgreSQL (row locks, partial indexes); the production deployment and its data; the mobile app on a device (printing, offline, Google sign-in); backups and recovery; Finance's handling of the events Petrol sends; frontend pages were read for structure, not clicked through. Market statements marked *Assumption* come from the brief, not from interviews.
