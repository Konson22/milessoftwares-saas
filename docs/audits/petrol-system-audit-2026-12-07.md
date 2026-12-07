# Miles Petrol: audit against the manual-station operating model

Date: 2026-12-07. Scope: `petrol-app` (catalog 1.9.1, working tree on `products/mel-collect`, including uncommitted changes to `MeteredCash`, `Reconciliation`, `CashController`, `Station` and two tests), `petrol-mobile-app`, `platform/catalog.json`. This audit follows the brief "Petrol Station Management System — Comprehensive System Audit and Improvement Roadmap". It builds on the audit of 2026-12-04 (`docs/audits/petrol-system-audit-2026-12-04.md`, findings F1–F24). New findings are numbered **G1–G24**.

No application code, schema or data was changed by the audit itself (the remediation below came after). Temporary probe tests were written, run once and deleted (`git status tests/` shows only the changes that were already there).

## Remediation status (added 2026-12-07, same day)

Management decisions were taken as recommended in "Decisions needed from management". The fixes below are in the working tree, uncommitted and not deployed. Catalog 1.10.0. New migrations: `2026_12_09_100000_price_change_readings`, `110000_expense_authority` (back-fills existing expense rows), `120000_custody_integrity`, `130000_cash_carries`, `140000_cashier_sessions`. Tests: 193 passed on SQLite, 10/10 concurrency tests on PostgreSQL `petrol_test` (a new race covers the daily spending limit). On PostgreSQL the full feature suite has 2 failures in `BillsOnlyTest`, in typed-customer billing code. That code was not changed here and passes on SQLite. Not investigated.

| Finding | Status | Where |
| --- | --- | --- |
| G9 | Fixed: cash-sold litres at bills-only stations post as metered sales (stock, revenue, Finance), reposted on correction, not cancellable by hand. `petrol:metered-backfill --since= [--apply]` for shifts approved before. | `MeteredSales`, `Sales::postMetered`, `MeteredSalesTest` |
| G1 | Fixed: price change at a bills-only station takes (or estimates, with a critical exception) a reading per nozzle; litres priced per period. Price rows are locked (also G21). | `StationSetup::setPrice`, `MeteredCash` |
| G2 | Fixed: petty box closed (funding and petty expenses refused); old rows kept. | `Cashbook`, `OfflineInbox`, cash page |
| G3, G10, G11 | Fixed: spending policy per currency (organisation default, branch override), cashier / manager / owner levels, daily cumulative limit under lock, split warning, `petrol.expenses.approve`, self-approval refused, approve-less, ask/resubmit, cancel, history. | `ExpenseAuthority`, `Cashbook`, `ExpenseController`, `ExpenseAuthorityTest` |
| G4 | Fixed: approval moves no cash; payment is a separate step, once, refused when the drawer does not hold the amount in that currency. Dollar drawer expenses allowed. | `Cashbook::payExpense` |
| G5 | Fixed: closing count carried to the next opening per currency; difference raises `carry_difference`; reopen cancels. Carried cash shown as cashier custody. Safe→drawer float transfer not added. | `CashCarries` |
| G6, G15 | Fixed: cashier sessions; takeover requires a count per currency, difference posted to the outgoing session and raised as `cashier_handover_difference`; movements tagged by session; per-session table on the cash desk. Phone takeover updated (needs a new build). | `CashierSessions`, `CashDeskController`, mobile `cash.tsx` |
| G7 | Fixed: refused submitted deposit stays in transit until the custodian counts it back; shortfall raises `deposit_not_returned`. | `Custody::confirmReturn` |
| G8 | Fixed: submit blocked while drawer outflows are pending; a closed shift's drawer is never posted into. | `Shifts::submit`, `Custody::postDrawer` |
| G12 | Fixed: the cashier on duty records and counts a hand-in for an attendant; printable slip; optional acknowledgement from My cash. | `Custody::receiveForAttendant` |
| G13 | Fixed for expenses, hand-ins, drawer→safe, safe→safe, payouts (second person, once, holder must still have the cash, open shift only) and bank confirmations (undo to in transit). Not as a separate reversal row: the original is marked reversed and the opposite movement posted. | `Custody::reverse`, `reopenDeposit`, `Cashbook::reverseExpense` |
| G14 | Fixed at attendant level: foreign cash can settle the books-currency debt at the station rate snapshot taken when counted; no typed rate. The shift drawer still reconciles each currency separately (correct physically); no company default rate was added. | `Custody`, `AttendantCash`, `CashTransfer::countsToward` |
| G17 | Fixed: cashier daily report per business date, on screen, PDF (dompdf) and CSV. No `.xlsx`: no spreadsheet library is installed. | `CashierReport` |
| G19 | Fixed: attendant overages no longer clamped away; counted as overage. | `Executive::custody` |
| G20 | Partly: expense receipts (photo/PDF). Deposit slips and meter photos still a reference text. | `ExpenseController::store` |
| G22 | Moot: a refused expense never left the drawer now. | |
| G16 | Unchanged (pre-existing uncommitted work kept). | |
| G18, G23, G24, F11 | Not done. F11: deposit figures already use the confirmed amount; no change found needed. | |

## Evidence labels

| Label | Meaning |
| --- | --- |
| **Verified (probe)** | Reproduced by running the real code in a temporary test (in-memory SQLite). |
| **Verified (code)** | Read in the source, file and line given. Not run. |
| **Verified (tests)** | Covered by an existing automated test that passes. |
| **Unable to verify** | Not testable here (device, production data, backups). |

## Test results (2026-12-07)

| Run | Result |
| --- | --- |
| Full suite, SQLite in memory | **162 passed, 9 skipped, 3,758 assertions, 113 s** |
| Concurrency suite, PostgreSQL `petrol_test` (9 races: hand-in confirm, safe overdraw, dip posting, delivery approval, reversal, expense approval, duplicate offline submission) | **9 passed, 174 assertions, 92 s** |
| 5 temporary probes | All 5 suspected defects reproduced (G1, G2, G3, G4, G9) |

---

## A. Executive summary

**Current condition.** Miles Petrol already does most of what the brief asks, and much of it well: integer money and litres, per-row exchange-rate snapshots, idempotent posting, an append-only audit log enforced by a PostgreSQL trigger, a cash custody chain (attendant → cashier drawer → safe → bank in transit → confirmed), unlimited mid-shift cash hand-ins with dispute handling, meter continuity, tolerances and an exceptions register, two-person rules on closing, dips, deliveries, reversals, deposits and staff pay, and a company operations dashboard. Tenant and branch isolation hold (tests plus a spot check of the newer controllers).

**Major weaknesses.** The "bills only" model (live on production since release 20261206202759, and the **default for every station**) was added on top of a sale-led design. Its cash side works, but its stock and revenue side was never connected:

1. **Cash-sold litres never leave book stock and never become revenue** (G9, probe). 100 L through the meter, no bills: book stock still 5,000 L after approval; sales, cost of sales, profit, the dashboard and Finance see nothing. Every dip will then show the whole day's cash sales as a tank loss.
2. **A price change during a shift prices every unbilled litre at the closing price** (G1, probe). 50 L at 10.00 then 50 L at 20.00: expected 2,000.00 instead of 1,500.00, so the attendant shows a false 500.00 shortage. A price cut hides a real shortage the same way.
3. **Expense control can be bypassed three ways** (G2–G4, probes): the petty box takes drawer cash and pays expenses with no second person; any other cashier can approve a cashier's expense; approving a drawer expense can drive the drawer negative (−400.00 in the probe). There are no spending limits or approval levels at all.
4. **There is no cashier session.** The drawer belongs to the station shift, not to a person. "I am the cashier now" moves the desk to someone else without a count (G6), and the cash counted at closing leaves the custody figures when the shift closes, while the next shift's float is typed freely (G5). Cash can disappear between shifts without any record saying so.

**Operational readiness.** Ready for supervised pilots at a station set to **Every sale**. Not ready at bills-only stations (the default) until G9 and G1 are fixed: stock, revenue, profit and dip variances are wrong there today.

**Commercial readiness.** Not yet. The brief's core requirements of cashier sessions (§11), expense limits and levels (§13–14), the cashier daily report with export (§16) and notifications (§23) are missing or partial.

**Size of the work.** P0 corrections about 12 developer-days; P1 essentials about 30 days; P2 about 20 days. No new frameworks, no sockets, no hardware.

---

## B. Feature gap analysis

Status: Full · Partial · Missing · Incorrect · Duplicated · Unnecessary · Unable to verify.

| Module | Required feature (brief §) | Existing status | Identified gap | Risk | Recommendation | Priority |
| --- | --- | --- | --- | --- | --- | --- |
| Organisation | Org → branches, main branch, consolidated admin view (§4) | Full | – | – | Keep | – |
| Organisation | Server-side tenant and branch isolation (§4) | Full | Verified (tests, plus a spot check of FuelOrder, Billing, Staff, StaffDesk, CashDesk, Expense and Cash controllers) | – | Keep | – |
| Roles | Admin, branch manager, cashier, attendant (§5) | Full | Catalog 1.9.1 has exactly these four. No safe custodian or bank depositor role; custodian is a field on the safe | Low | Keep. Use configurable limits, not more roles | – |
| Roles | Expense approval authority by role, currency and branch (§13) | Missing | `expenses.manage` both records and approves; cashier holds it | High | G3, G10 | P0/P1 |
| Fuel set-up | Products, tanks, pumps, nozzles, nozzle↔tank (§6) | Full | – | – | Keep | – |
| Shifts | Station shift with attendant assignments per nozzle (§7) | Full | The model is one station shift plus assignments, not one shift per attendant. It fits the brief: an assignment is the attendant's accountable period | – | Keep; name it "attendant shift" in the UI if useful | – |
| Shifts | Overlapping nozzle assignments refused (§7) | Full | Verified (tests) | – | – | – |
| Meters | Opening = last closing, gap raises `meter_gap` (§7) | Full | F2 fixed | – | – | – |
| Meters | Intermediate reading at handover/break (§7) | Full (optional) | Reading optional; blank = estimate + `reading_estimated` warning | Medium | Keep the warning; require a reading at price changes (G1) | P0 |
| Meters | Replacement, reset, rollover, correction with history (§7) | Full | – | – | – | – |
| Meters | Meter photograph (§7) | Missing | No file storage for evidence anywhere | Low | P2 with expense receipts (G20) | P2 |
| Meters | Abnormal reading detection (§7) | Partial | Gaps and closing < opening caught; no "too many litres for the hours" check | Low | P2: litres per hour against pump capacity | P2 |
| Cash hand-ins | Unlimited hand-ins per shift, shift stays open (§8) | Full | Verified (tests, `CashDeskTest`) | – | – | – |
| Cash hand-ins | Statuses pending, confirmed, disputed (=partial), rejected (§8) | Full | – | – | – | – |
| Cash hand-ins | Reversal of a confirmed hand-in through correction (§8) | Missing | Confirmed/disputed are final; no reversal row | Medium | G13 | P1 |
| Cash hand-ins | Cashier records a hand-in for an attendant without a phone (§8) | Partial | `CashController::remit` accepts `attendant_id`, but `Custody::submitRemittance` refuses anyone but the attendant's own sign-in (`Custody.php:39`) | High at phone-less stations | G12 | P1 |
| Cash hand-ins | Several cashiers receive from one attendant (§8) | Full | Each hand-in names its receiver | – | – | – |
| Cash hand-ins | Totals: count, submitted, confirmed, pending, disputed, outstanding (§8) | Full | `AttendantCash` | – | – | – |
| Pricing | Branch- and grade-specific prices with history (§9) | Full | – | – | – | – |
| Pricing | Intermediate reading when the price changes mid-shift (§9) | **Incorrect** | G1 (probe) | Critical | Fix | P0 |
| Currency | SSP and USD kept apart (§9) | Full | Verified (tests) | – | – | – |
| Currency | USD cash for SSP-priced fuel, converted at a documented rate (§9) | Missing | A USD hand-in shows as USD overage plus SSP shortage; no conversion | High | G14 | P1 |
| Currency | Company-wide rate (§9) | Missing | Rates are per station only | Medium | P1 with G14 | P1 |
| Reconciliation | Litres, expected revenue, expected cash, difference (§10) | Partial | Correct for one price; wrong across a price change (G1); revenue never recorded at bills-only stations (G9) | Critical | G1, G9 | P0 |
| Reconciliation | Pending hand-ins block closing; cash still held is not a shortage until closing (§10) | Full | `Shifts.php:272`; `MeteredCash::stillOpen` | – | – | – |
| Reconciliation | Cashier expenses do not reduce an attendant's expected cash (§10) | Full | Expenses hit the drawer only | – | – | – |
| Cashier sessions | Per-cashier session with opening/closing count per currency (§11) | **Missing** | Drawer is per station shift; desk takeover is a pointer change (G6) | Critical | G6, G15 | P0/P1 |
| Cashier sessions | Carry-forward between sessions without new revenue (§11) | **Incorrect** | G5 | Critical | G5 | P0 |
| Cashier sessions | Sessions past midnight, several a day (§11) | Partial | Shifts can span midnight (business date at opening); only one open shift per station | Medium | Comes with G15 | P1 |
| Expenses | Categories, configurable (§12) | Full | – | – | – | – |
| Expenses | Reference number, requested/approved/paid amounts, payee, receipt, history (§12) | Partial | One `amount_minor`; no reference number; no attachment; approval and payment are one step for the drawer | High | G10 | P1 |
| Expenses | Pay only up to the approved amount, never twice, never below zero (§12) | **Incorrect** | Drawer can go negative (G4) | High | G4 | P0 |
| Expenses | Drawer expenses in USD (§12) | Missing | Refused: "a foreign-currency expense is paid from the bank" (`Cashbook.php:124`) | Medium | G10 | P1 |
| Expenses | Levels: cashier limit, manager limit, admin above (§13) | Missing | No limits anywhere | High | G10, G11 | P1 |
| Expenses | Daily cumulative limits, split detection, concurrency-safe (§13) | Missing | – | High | G11 | P1 |
| Expenses | Amount change after approval invalidates approval (§13) | Full (by absence) | Amounts cannot be edited at all | – | Keep immutable; corrections by reversal | – |
| Expenses | Petty box | **Duplicated / bypass** | G2 (probe) | Critical | Remove or put under the same rules | P0 |
| Cashier reconciliation | Expected = opening + in − expenses − transfers; per currency (§15) | Partial | Done for the shift drawer, not per cashier; difference stored per currency at approval | High | G15 | P1 |
| Cashier report | Daily/session report, by attendant, expenses, cash movement, PDF, Excel (§16) | Partial | "Hand-in records" per day (print only); no expense or cash-movement sections; no PDF/Excel | Medium | G17 | P1 |
| Cashier performance | Accountability metrics (§17) | Missing | – | Low | P2 | P2 |
| Custody | Attendant → cashier → safe → bank, no double counting (§18) | Partial | Chain sound; gaps G5, G7, G8 | High | Fix | P0 |
| Custody | Bank shortfall recorded, not returned to safe (§18) | Full | `bank_shortfall` critical exception (`Custody.php:270`) | – | – | – |
| Custody | Rejected deposit returns to safe only when acknowledged (§18) | **Incorrect** | G7 | High | Fix | P0 |
| Inventory | Deliveries, dips, adjustments, losses (§19) | Full | Phase 1 fixes F3–F5 | – | – | – |
| Inventory | One authoritative movement strategy per mode; no double deduction (§19) | **Incorrect** at bills-only | G9 (probe) | Critical | Fix | P0 |
| Inventory | Provisional figures while shifts are open (§19) | Missing | Not labelled | Low | P2 | P2 |
| Dashboards | Branch manager dashboard (§20) | Partial | Home + operations dashboard; no expense approvals, cashier balances per person, or provisional-stock labels | Medium | P1/P2 on the existing page | P1 |
| Dashboards | Admin consolidated dashboard + branch comparison (§21) | Partial | `Executive.php` covers most; custody totals miss closed-shift cash (G5); revenue misses bills-only cash sales (G9) | High | Fix inputs, then extend | P0/P1 |
| Reports | Reporting centre with filters, drill-down, export (§22) | Partial | One station period report + company dashboard; no export (dompdf is installed and used for billing only) | Medium | G17 | P1 |
| Notifications | Actionable notifications (§23) | Missing | No mail, push or in-app notifications (F24 still open) | Medium | G18 | P2 |
| Security | Audit trail, locking, idempotency (§24) | Full | Verified (tests, PostgreSQL races) | – | – | – |
| Security | Corrections by reversal referencing the original (§24) | Partial | Sales: yes. Hand-ins, expenses, safe moves, deposits: no | Medium | G13 | P1 |
| Offline | Sale outbox, idempotent, server-validated; money steps online only (§25) | Full | Verified (tests) | – | Keep; do not extend to cash steps | – |
| Future | Pump controller readiness (§27) | Partial | Readings have no `source` (manual/device) | Low | P3: add `source` when a device is chosen | P3 |

---

## C. Technical findings

Ranked by severity. Line numbers refer to the current working tree.

### G9 — Bills-only stations: cash-sold litres never leave stock and never become revenue · Critical · Verified (probe)

- **Files:** `app/Petrol/MeteredCash.php` (computes the money only), `app/Petrol/Sales.php:186` (the only fuel `TankLedger::issue`), `app/Petrol/Reports.php:54-64`, `app/Petrol/Executive.php:255, 485, 539` (all revenue from `fuel_sales`).
- **Tables:** `fuel_sales`, `stock_movements`, `tanks`.
- **Probe:** bills-only, 100 L metered, 0 bills, 1,000.00 counted, shift approved → `tanks.quantity_milli` still 5,000,000; no sales row; no Finance revenue event.
- **Root cause:** the bills-only mode (2026-12-06) derives the attendant's cash from the meter but posts nothing for the litres themselves.
- **Impact:** at every station on the default setting, book stock only grows; every dip shows the day's cash sales as a loss (critical `tank_variance` exceptions that train people to ignore exceptions); sales, cost of sales, profit, stock value, branch comparison and Finance are understated by the cash share, which is most of the volume.
- **Correction:** at each closing reading of an assignment interval (handover or shift submit), post one **metered sale** per interval and price period: a `fuel_sales` row with `source = metered`, the attendant, nozzle, litres, price, rate snapshot and an idempotency key `assignment:{id}:metered:{period}`, going through `TankLedger::issue` like any sale. Recompute on correction before approval (reverse and repost, never edit). Cash payment rows are not created: the money is the hand-ins. Then the stock ledger stays the single source of truth for both modes, and reports need no special case. **Decision needed:** post at submit (stock is current sooner; reposting on correction) or at approval (simpler; stock lags until approval). Recommended: at submit.
- **Tests:** stock falls by unbilled litres; revenue and cost appear once; correction reposts once; a dip after a bills-only day shows no false loss; every-sale stations unchanged.

### G1 — Price change during an open shift misprices unbilled litres · Critical · Verified (probe)

- **Files:** `app/Petrol/MeteredCash.php:139` (`FuelPrice::at(..., $closedAt)`), `app/Petrol/StationSetup.php:122-151` (`setPrice` takes no readings and no lock).
- **Probe:** 50 L at 10.00, price set to 20.00, 50 L more, close → expected 2,000.00 instead of 1,500.00; attendant difference −500.00.
- **Correction:** when a price changes while a shift is open, ask for the current reading of each active nozzle of that grade (the manager is at the pump). Store it as an intermediate `meter_readings` row (`kind = price_change`). `MeteredCash` then splits each interval at those readings and prices each part at its own price. If no reading is given, keep the change but raise `reading_estimated` and split by recorded time only as a labelled estimate. Lock the open price row in `setPrice`.
- **Decision needed:** may a price change be saved without readings? Recommended: yes, with a critical exception, so a price change is never blocked at a busy station.

### G2 — Petty box bypasses expense approval · Critical · Verified (probe)

- **Files:** `app/Petrol/Cashbook.php:132-162, 273-292`; route `cash/petty` (`cash.manage`), `expenses` with `paid_from = petty` (`expenses.manage`).
- **Probe:** a manager moves 60.00 from the drawer to petty (drawer expected falls from 100.00 to 40.00), then records a 60.00 petty expense: status `recorded`, no second person, no Finance event.
- **Also:** `petty()` has no currency and no lock (two petty expenses can overdraw it).
- **Correction (recommended):** remove the petty box. Cashier expenses come from the cashier's own session cash under the limits in G10, which is what the brief describes. Keep the old rows readable. Alternative: keep the box but put petty expenses through the same approval and limit rules.

### G3 — Any holder of `expenses.manage` approves, including another cashier · Critical · Verified (probe)

- **Files:** `routes/web.php:249-250`, `app/Petrol/Cashbook.php:178-226`, catalog 1.9.1 (cashier has `expenses.manage`).
- **Probe:** cashier A records a 500.00 drawer expense, cashier B approves it.
- **Correction:** a separate `petrol.expenses.approve` permission (manager, admin) plus the amount limits of G10. Approval checks the approver's own limit and scope.

### G4 — Approving a drawer expense can make the drawer negative · High · Verified (probe)

- **Files:** `app/Petrol/Cashbook.php:192-198` (no balance check before the `EXPENSE` movement).
- **Probe:** drawer 100.00, expense 500.00 approved → drawer −400.00.
- **Correction:** separate approval from payment (G10). Payment locks the cashier session and refuses more than it holds in that currency (same pattern as `Custody::guardSource`).

### G5 — Drawer cash leaves the books when a shift closes; the next float has no source · Critical · Verified (code)

- **Files:** `app/Petrol/Executive.php:1071-1088` (cashier-held = drawers of **open** shifts only), `app/Petrol/Shifts.php:72, 81` (float typed freely, posted as a new `FLOAT` movement).
- **Impact:** 800,000 SSP counted at closing and not moved to the safe is in nobody's custody balance after approval. The next shift can open with 0 or any figure. Cash can vanish between shifts with no exception; a float can also be inflated to hide a shortage.
- **Correction:** closing a cashier session ends with the counted cash either transferred to the safe (existing `TO_SAFE`, confirmed by the custodian) or carried forward to the next session as an explicit, confirmed carry-forward transfer. The next session's opening balance is that carried amount, not a typed float; a float from the safe is a safe → cashier transfer. A closed session with cash neither moved nor carried raises `cash_not_handed_over`.

### G6 — Cashier takeover moves the desk without a count · Critical · Verified (code)

- **Files:** `app/Http/Controllers/CashDeskController.php:113-129`.
- **Impact:** anyone with `cash.confirm` becomes cashier on duty; the drawer is shared by the shift, so a shortage cannot be attributed to the cashier who held it. The previous cashier is not asked.
- **Correction:** G15 (cashier sessions). Until then, at minimum: takeover requires a count per currency, recorded as a cashier → cashier transfer confirmed by the incoming cashier (`CashTransfer::CASHIER` already exists as a kind and is unused).

### G7 — A rejected deposit in transit returns to the safe automatically · High · Verified (code)

- **Files:** `app/Petrol/Custody.php:290-312` (`rejectDeposit` from `submitted`), `409-422` (`safeBalance` ignores rejected).
- **Impact:** cash that left the safe for the bank reappears in the safe the moment someone presses Reject, whether or not it came back. The brief requires physical return and acknowledgement.
- **Correction:** a rejected submitted deposit stays *in transit* until the safe custodian confirms what came back (`returned_minor`, `returned_by`, `returned_at`). Any difference raises a critical `deposit_not_returned` exception.

### G8 — Safe transfers and payouts still pending at closing post into an approved shift · Medium · Verified (code)

- **Files:** `app/Petrol/Shifts.php:272` (only attendant hand-ins block submit), `app/Petrol/Custody.php:479-495` (`postDrawer` writes to the transfer's shift whatever its status).
- **Impact:** confirming a to-safe transfer after approval changes an approved shift's drawer; the stored difference no longer matches the rows.
- **Correction:** block submit while a drawer outflow is pending (or cancel it), and refuse to post into an approved shift.

### G10 — No expense approval levels or spending limits · High · Verified (code)

- **Files:** `app/Petrol/Cashbook.php:108-260`, `app/Models/Expense.php`, `expenses` table (one amount, `approval_status` pending/recorded/approved/rejected, `payment_status` paid/unpaid).
- **Correction (reuse, do not add a workflow engine):** see G implementation item P1-3. One `expense_policies` table (organisation default, optional branch override, effective dates, currency, cashier per-expense limit, cashier daily limit, manager per-expense limit, categories always needing approval). Add `reference`, `requested_minor`, `approved_minor`, `paid_minor`, `required_level`, `policy_snapshot` (JSON), `cashier_session_id` and an `expense_approvals` history table (action, level, by, amount, note). Payment is a separate step that moves cash.

### G11 — No cumulative limit and no split detection · High · Verified (code)

- **Correction:** when self-authorising and again at payment, inside a transaction that locks the cashier's session row: sum today's self-authorised amounts per currency; over the daily limit → needs manager approval. Flag (warning exception) two or more self-authorised expenses by the same cashier, same category or payee, within 24 hours, whose total exceeds the per-expense limit.

### G12 — A cashier cannot record a hand-in for an attendant without a phone · High · Verified (code)

- **Files:** `app/Petrol/Custody.php:39` (`$attendant->user_id !== $by->id` refused), although `CashController::remit` accepts `attendant_id`.
- **Impact:** at stations where attendants have no phone (common), mid-shift hand-ins cannot be recorded at all.
- **Correction:** allow the cashier to record a hand-in for an attendant on the shift as *received by me*, confirmed in the same step, marked `recorded_by_cashier`; the attendant acknowledges on the phone if they have one, or by a printed slip. **Decision needed:** is the attendant's acknowledgement required, optional, or printed only?

### G13 — No reversal for confirmed hand-ins, expenses, safe transfers or deposits · Medium · Verified (code)

- **Correction:** a `reverses_id` reversal row per kind, never more than the effective confirmed amount, decided by a second person, posting the opposite movements once. Same pattern as `SaleReversals`.

### G14 — Cash in another currency than the price · High · Verified (code)

- **Files:** `MeteredCash` (owed in price currency only), `Custody::attendantHeld`, `Reconciliation::cashByCurrency`.
- **Impact:** a driver paying USD for SSP fuel makes the attendant show an SSP shortage and a USD overage. Netting is correctly avoided, but nothing explains the pair.
- **Correction:** keep each currency's cash separate (correct), and add on each hand-in an optional *settles SSP owed* figure at the station rate in force (snapshot), so the reconciliation shows: SSP owed, SSP cash, USD cash credited at rate X, remaining difference. Company default rate with station override. **Decision needed:** whose rate, and may a cashier type a rate?

### G15 — No per-person cashier session · High · Verified (code)

- **Correction:** a `cashier_sessions` table (branch, cashier, opened/closed, opening balance per currency from carry-forward or safe, closing count per currency, status, verified_by). Drawer movements and hand-ins carry `cashier_session_id`. The station shift remains the fuel and meter period; the cashier session is the cash period, and several can run in a day or across midnight. Reconciliation per session per currency (brief §15 formula). Old rows keep `shift_id` and are reported by shift.

### G16 — Uncommitted change: cashier-collects at bills-only stations · Info · Verified (code)

The working tree adds `MeteredCash::forCashier` and `cashier_metered_minor`: where customers pay the cashier, unbilled litres are expected in the drawer. The logic is consistent with the rest; it inherits G1 and G9. It is not deployed.

### G17 — Reports: no export; no cashier daily report with expenses and cash movement · Medium · Verified (code)

`barryvdh/laravel-dompdf` is installed and used only for billing documents. Extend `Reports` and the existing "Hand-in records" page rather than adding a report system.

### G18 — No notifications (F24) · Medium · Verified (code)

### Other findings carried from 2026-12-04, still open

| # | Status |
| --- | --- |
| F11 | Custody dashboard still shows submitted, not bank-confirmed, deposit amounts |
| F14 | Customer credit balance still one home-currency figure (`Credit.php:35`) |
| F17 | `app/Petrol/ExchangeRates.php`, `app/Models/FuelCost.php` (unused) still present |
| F18 | `Money::currency()` per-call queries; custody balances summed in PHP (`Custody.php:399-422`) |
| F20 | Sales refused below zero book stock (made worse by G9 being fixed: book will fall correctly) |
| F22 | Phone outbox not encrypted |

### Further findings

| # | Finding | Severity | Evidence |
| --- | --- | --- | --- |
| G19 | `Executive::custody` clamps attendant cash at zero (`max(0, …)`), hiding overages | Low | Verified (code) `Executive.php:1081` |
| G20 | No file storage for receipts, deposit slips, meter photos (slip is a reference text) | Medium | Verified (code) |
| G21 | `setPrice` closes the open price without a row lock; two simultaneous changes could leave two open prices | Low | Verified (code) `StationSetup.php:132-136` |
| G22 | Expense approval for a closed shift is refused, but the pending expense still blocks shift approval: correct; however rejected drawer expenses leave the cash "owed" with no follow-up exception | Low | Verified (code) `Cashbook.php:232-260` |
| G23 | Meter readings have no `source` (manual, estimated, device) | Low (P3) | Verified (code) |
| G24 | Backups and recovery for the petrol database not verifiable from the repository | – | Unable to verify |

---

## D. Financial integrity assessment

| Area | Assessment |
| --- | --- |
| Fuel revenue | **Wrong at bills-only stations** (G9): cash-sold fuel is not revenue anywhere. Correct at every-sale stations (sale copies price and rate). |
| Attendant reconciliation | Correct for one price per shift, separate currencies, pending hand-ins block closing, cash held is not a shortage before closing. **Wrong across a price change** (G1). No currency cross-settlement (G14). |
| Cashier reconciliation | Exists only as the shift drawer; not per cashier (G6, G15); carry-forward missing (G5). |
| Expense authorisation | Second person required, but no levels or limits, and a second cashier qualifies (G3); petty bypass (G2). |
| Expense payment | Approval is payment for the drawer; no balance check (G4); no USD drawer expenses. |
| Spending limits | None (G10, G11). |
| Cash custody | Chain and locking sound (PostgreSQL races pass). Gaps: closed-shift cash (G5), rejected deposit (G7), late postings (G8). |
| Bank deposits | Shortfall recorded as critical exception (good); dashboard uses submitted amount (F11). |
| Currency | Never netted (good); rate snapshots on every money row (good); no cross-currency settlement (G14); no company rate. |
| Inventory | Correct ledger and dip logic; **no deduction for bills-only cash litres** (G9). No double deduction exists today because only one path posts. |
| Duplicates | Idempotency keys on every money and stock write; races verified on PostgreSQL. |

---

## E. Recommended operational workflows

1. **Attendant shift opening.** Cashier or manager opens the station shift (if none) and assigns the attendant to nozzles. Opening = last closing, shown, not typed; a different figure raises `meter_gap`.
2. **Manual dispensing.** Attendant fills and takes cash. Bills only for credit customers (typed or picked). No sale entry for cash.
3. **Cash hand-ins.** Any number. From the phone ("Hand in"), or recorded by the cashier for a phone-less attendant (G12). Cashier counts; the counted amount enters **their session**. Short count = disputed, difference stays with the attendant.
4. **Attendant closing.** Closing reading per nozzle (handover or shift close). The system posts the metered sale for unbilled litres (G9), priced per price period (G1). Final hand-in. Remaining bag = shortage or overage per currency.
5. **Attendant reconciliation.** Expected cash = metered value − bills − tests − approved adjustments; accounted = confirmed hand-ins (+ cross-currency credit at the snapshot rate, G14). Differences beyond tolerance raise exceptions; a second person accepts or resolves.
6. **Cashier operations.** Open session (opening balance = carry-forward or safe transfer, never typed). Receive hand-ins, pay expenses within limits, send to safe, carry forward or hand over to the next cashier with a count.
7. **Expense request.** Cashier enters category, purpose, amount, currency, payee, receipt or reason. The policy decides: self-authorised, manager or admin.
8. **Expense approval.** Approver within their own limit approves the full or a lower amount, rejects, or asks for clarification. Above their limit, escalate.
9. **Expense payment.** Cashier pays up to the approved amount from session cash; the balance is checked under lock; once only.
10. **Cashier reconciliation.** Expected = opening + confirmed in − paid expenses − confirmed outgoing transfers, per currency; counted at close; difference recorded and verified by the manager.
11. **Safe transfer.** Cashier sends; custodian counts and confirms; until then the cash is the cashier's.
12. **Bank deposit.** Prepare from the safe; submit (in transit); a second person confirms the bank amount; shortfall = critical exception; a rejected deposit is in transit until the custodian confirms its return (G7).
13. **Branch management.** One queue: shifts to approve, expenses to approve, exceptions, disputed hand-ins, deposits in transit.
14. **Consolidated reporting.** Admin dashboard by branch: metered litres, revenue (now including metered sales), collections, expenses, custody by stage and currency, open issues; drill-down to branch → person → shift/session → row.

---

## F. Prioritised implementation roadmap

### P0 — Critical (about 12 developer-days)

| Item | Findings | Days |
| --- | --- | --- |
| P0-1 Metered sales at bills-only stations: stock, revenue, cost, Finance | G9 | 4 |
| P0-2 Price-change readings and per-period pricing of metered litres | G1, G21 | 2 |
| P0-3 Remove the petty box (or same rules), separate `expenses.approve` permission, drawer balance check at payment | G2, G3, G4 | 2 |
| P0-4 Counted cashier takeover (interim, before sessions) and closing carry-forward or safe hand-over; closed-shift cash in custody totals | G5, G6 | 2.5 |
| P0-5 Rejected deposit stays in transit until return confirmed; block pending drawer outflows at submit | G7, G8 | 1.5 |

### P1 — Essential (about 30 days)

| Item | Findings | Days |
| --- | --- | --- |
| P1-1 Cashier sessions (replace P0-4 interim) and per-session reconciliation per currency | G15 | 7 |
| P1-2 Cashier-recorded hand-ins for phone-less attendants | G12 | 1.5 |
| P1-3 Expense policies, levels, request/approve/pay split, references, history, USD drawer expenses | G10 | 6 |
| P1-4 Cumulative limits under lock, split flagging | G11 | 2 |
| P1-5 Reversals for hand-ins, expenses, safe transfers, deposits | G13 | 3 |
| P1-6 Cross-currency settlement on hand-ins; company default rate | G14 | 3 |
| P1-7 Cashier daily/session report with expenses and cash movement; PDF (dompdf) and Excel export on the existing reports | G17 | 4 |
| P1-8 Dashboard inputs: bank-confirmed amounts, session cash, pending approvals, provisional stock label | F11, G19 | 2.5 |

### P2 — Useful (about 20 days)

Notifications (in-app queue + Expo push for the phone; no sockets) (G18, 5); attachments for receipts, slips and meter photos (G20, 3); cashier and attendant accountability scorecards (§17, 4); one approvals inbox on web and phone (4); abnormal reading checks (1); per-currency customer balances (F14, 2); performance (F18, 1).

### P3 — Future

Reading `source` and device id for pump controllers (G23); hardware integration only after a device is chosen.

### Remove or simplify

- Petty box (G2) — duplicates cashier expenses.
- `ExchangeRates.php`, `FuelCost` model and `fuel_costs` table (F17).
- Hide service bay, store and inter-branch transfers unless switched on per station.
- Fold the Readings page into the shift page.

---

## G. Implementation plan (P0 and P1)

| Item | Reuse | Changes | Migration | API / frontend | Authorisation | Risks | Acceptance | Tests | Complexity |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| P0-1 | `Sales::record` path, `TankLedger::issue`, `MeteredCash` | Post a `source = metered` sale per interval/price period at submit and at handover close; repost on correction | `fuel_sales.source` (default `recorded`), unique `(assignment_id, source, price_period)` | Shift page shows metered sales; reports unchanged | System posting under the submitter | Back-filling past bills-only shifts: **decision** (recommended: a one-off command, dry-run first, per station) | Book stock falls by metered litres; revenue once; no false dip loss | SQLite + PostgreSQL race on double submit | Medium |
| P0-2 | `meter_readings`, `FuelPrice::at` | Price form asks readings of active nozzles; `MeteredCash` splits intervals | `meter_readings.kind` adds `price_change` | Price dialog lists nozzles | `prices.manage` | Busy stations skip readings → estimate + exception | Probe case gives 1,500.00 | Mid-shift change, no reading, two changes | Low–medium |
| P0-3 | `Cashbook`, `Custody::guardSource` | New permission, balance check, petty off | Catalog 1.10.0 | Hide petty | `expenses.approve` manager/admin | Live roles need `catalog-reassign` | Probes now refused | Cashier B cannot approve; negative refused | Low |
| P0-4 | `CashTransfer::CASHIER`, `Custody::confirm` | Takeover = counted transfer; close = to safe or carry forward | `shifts.carried_from_id`, carry-forward transfer kind | Desk takeover dialog with counts | `cash.confirm` both sides | Stations used to typing floats | No cash outside custody after approval | Takeover, carry, dashboard totals | Medium |
| P0-5 | `Custody` | Return confirmation; submit guard | `bank_deposits.returned_minor/by/at` | Deposit page | `cash.deposit_confirm` / custodian | – | Safe unchanged until return confirmed | Reject, partial return | Low |
| P1-1 | Drawer movements, `Cashbook::drawer` | `cashier_sessions`; movements and hand-ins tagged | New table, nullable FKs | Cash desk shows *my session* | Cashier own session; manager verifies | Old data reported by shift | §15 example reproduces 10,000 shortage | Overnight, multiple sessions, carry | High |
| P1-3/4 | `Cashbook::expense`, `Audit`, `ShiftExceptions` | Policy lookup, levels, approve-lower, clarification, pay step | `expense_policies`, `expense_approvals`, columns on `expenses` | Settings → Spending limits; expense page actions | Level by limit; approver ≠ requester | Policy changes mid-request: snapshot at request | Brief §13 example (140k + 20k) escalates | Levels, currency, daily, race on PostgreSQL | Medium–high |
| P1-2 | `Custody::openTransfer` | Cashier-recorded hand-in | `cash_transfers.recorded_by_cashier` | Desk "Receive from attendant" | `cash.confirm` | Collusion: acknowledgement **decision** | Phone-less attendant reconciles | Attribution, duplicates | Low |
| P1-5 | `SaleReversals` pattern | Reversal rows | `reverses_id` on each table | "Correct" action | Second person | Over-reversal | Never above confirmed | Each kind | Medium |
| P1-6 | `Rates::snapshot` | Settlement figure; company rate | `exchange_rates.branch_id` nullable | Hand-in form | `rates.manage` org | Rate disputes | USD pays SSP debt at snapshot | Rate change mid-shift | Medium |
| P1-7 | `Reports`, `AttendantCash::period`, dompdf | Session report, exports | none | Export buttons | `cash.report` | – | Totals match reconciliation | Report vs rows | Medium |

---

## H. Production readiness

| Use | Readiness | Basis |
| --- | --- | --- |
| Single branch, every-sale mode | **Pilot-ready, supervised** | Ledger, custody chain, controls verified; cash-between-shifts gap (G5) needs the manager's eye |
| Single branch, bills-only (default) | **Not ready** | G9: stock and revenue wrong; G1: false shortages on price change |
| Multi-branch | **Not ready** | Consolidated revenue and custody figures inherit G9 and G5 |
| Daily financial operations | **Partial** | Hand-ins solid; cashier accountability missing (G6, G15) |
| Operational expenses | **Not ready** | G2–G4, no limits |
| Cash reconciliation | **Partial** | Attendant side good; cashier side per shift only |
| Fuel inventory | Ready at every-sale stations; **not** at bills-only | G9 |
| Commercial deployment | **Not yet** | P0 + P1 needed |

**Immediate production note.** Stations on production are bills-only by default since 2026-12-06. Until P0-1 ships, either switch live stations to *Every sale* or tell users that stock, revenue and dip variances at bills-only stations are not yet meaningful.

---

## Decisions needed from management

1. **Metered sales (G9):** post at shift submit (recommended) or at approval? Back-fill bills-only shifts already closed on production?
2. **Price change without readings (G1):** allow with a critical exception (recommended), or block?
3. **Petty box (G2):** remove (recommended) or keep under the same rules?
4. **Cashier sessions (G15):** per-person sessions (recommended), or keep the station-shift drawer with counted takeovers only?
5. **Expense limits (G10):** default per-expense and daily limits per currency; is the business administrator the only level 3 approver; may a manager approve a lower amount without asking the cashier?
6. **Partial payment of expenses:** not supported unless a real case exists (recommended).
7. **Phone-less attendants (G12):** is the attendant's acknowledgement of a cashier-recorded hand-in required, optional, or a printed slip?
8. **Cross-currency (G14):** whose rate settles USD paid for SSP fuel (station rate at hand-in, recommended); may a cashier type a rate (recommended: no)?
9. **Bank deposit rejection (G7):** who confirms returned cash (the safe custodian, recommended)?
10. **Business day:** a shift belongs to the business date it opened on (current rule); confirm for cashier sessions too.

## Method and limitations

Inspected: routes, catalog 1.9.1, `app/Petrol` services (Cashbook, Custody, Shifts, MeteredCash, Reconciliation, Executive, Reports, StationSetup, Rates, Credit), the cash, cash-desk and expense controllers, migrations relevant to cash and expenses, `docs/features.md`, the 2026-12-04 audit. Ran both suites as above and five temporary probes:

| Probe | Result |
| --- | --- |
| Price 10.00 → 20.00 mid-shift, 50 L + 50 L unbilled | Expected 2,000.00; difference −500.00 |
| Drawer → petty 60.00, petty expense 60.00, one manager | Drawer 100.00 → 40.00; expense `recorded` |
| Cashier A records a 500.00 drawer expense, cashier B approves | Approved, no error |
| Same expense against a 100.00 drawer | Drawer −400.00 |
| Bills-only, 100 L metered, 0 bills, shift approved | Book stock 5,000 L unchanged; no sale row |

Not verified: production data and how many stations are bills-only there; the mobile app on a device; backups; Finance's side of the events; the frontend was read for structure, not clicked through.
