# Finance: RFQ gap roadmap and traceability

Baseline for the "Miles ERP Finance — Comprehensive System Upgrade" brief and the
E-CASS RFQ gap analysis. Audited 2026-12-13 against the code, not the gap document's claims.

* **Baseline tests** (2026-12-13, before any change): 294 passed, 1 skipped, SQLite in memory.
  PostgreSQL-only guarantees (journal balance and append-only triggers, row locks) are not
  exercised by that suite; concurrency claims need a PostgreSQL run.
* **RFQ references**: the RFQ document itself was not read. Rows use the brief's section numbers
  (§3–§21); the RFQ reference column is to be filled from the gap analysis.
* **Decision (user, 2026-12-13)**: donors, grants, staff advances and purchase orders are brought
  into Finance as Finance records. They already exist in Projects (project-management); when an
  organization uses both, Projects' records map onto Finance's (integration contract to extend,
  `docs/finance/finance-projects-contract.md`). One ledger: a grant is also a dimension value on
  journal lines, so every NGO report reads the same posted lines.
* **Decision (user, 2026-12-13)**: the uncommitted 2026-12-11 work (attachments, budget control,
  approval delegation) is kept and built on.

Status key: **Full** implemented and tested end to end · **Partial** · **Defective** ·
**Missing** · **Shared** needs another app · **Clarify** needs an accounting/business decision ·
**N/A**.

## Traceability matrix

| § | Requirement | Before (2026-12-13) | Now | Phase | Evidence / files | Open |
|---|---|---|---|---|---|---|
| 3 | Balanced, atomic, immutable posting; reversal-only correction | Full | Full | — | `Ledger.php`, pgsql triggers in `2026_10_13_100000_create_finance_tables.php`, `BookkeepingTest` | pgsql run of the suite |
| 3 | Fiscal years, months, lock in order, year-end close, reopen | Full | Full | — | `Periods.php`, `YearEnd.php`, `PeriodsTest` | — |
| 3 | Open / closed / locked period states, controlled reopening with reason | Partial (locked/unlocked + closed year; unlock audited, no reason) | Full | 1 | `PeriodController::unlock/reopen` (reason required, in the audit trail), `AuditTrailTest` | — |
| 3 | Opening balances and controlled adjustment | Full | Full | — | `OpeningBalances.php` | — |
| 3 | Journal review and approval | Full (single level) | Full | 2 | `JournalApprovals.php` | multi-level in §5 |
| 3 | Recurring journals | Full | Full | — | `RecurringJournals.php` | — |
| 3 | Reliable document numbering | Full | Full | — | `DocumentNumbers.php` | — |
| 3 | GL drill-down | Full | Full | — | `Reports::generalLedger` | — |
| 4 | Cost centre, project on lines; required per account; reports by dimension | Full | Full | — | `DimensionValue`, `Ledger::check`, `DimensionsTest` | — |
| 4 | Activity, fund, grant dimensions; hierarchy; effective dates; per-workspace enabling | Missing | Partial | 1 | `2026_12_13_100000_extend_dimensions.php`, `DimensionValue`, `Ledger::check`, `DimensionController::settings`, `DimensionsTest` (9 tests) | on journals, recurring/approval drafts, bills, invoices, reversals, reports; not yet on payment requests and petty cash vouchers (cost centre/project only) |
| 4 | Branch on lines (header only today); department | Partial | Partial | 1 | `journals.branch_id` | department = cost centre unless decided otherwise (Clarify) |
| 4 | Dimension rules by account type / transaction type | Missing | Missing | 1 | — | — |
| 5 | Payment approval: prepare, review, approve, disburse; SoD; amount limit | Full | Full | — | `PaymentRequests.php`, `PaymentPolicy.php`, `RolesAndApprovalsTest` | — |
| 5 | Delegation with expiry | Partial (built 2026-12-11, uncommitted, payments only) | Full for payments and journals | 2 | `Delegations.php` (scopes), `DelegationsTest` (8) | bills once they have approval |
| 5 | Multi-level, per-document-type, per-branch rules; return for correction; escalation | Missing | Partial | 2 | `ApprovalLevels.php`, `BillApprovals.php`, `BudgetApprovals.php`, `ApprovalRulesController::levels`, `ApprovalLevelsTest`, `ReturnForCorrectionTest`, `BillApprovalsTest`, `BudgetApprovalsTest` | done: levels by amount for journals, payments and bills (up to 3 different approvers, comments, history), return for correction, bill approval, budget approval. Open: per-branch rules, escalation (see Phase 2c) |
| 5 | Re-approval when significant fields change | N/A today (approved documents are never edited) | — | 2 | `PaymentRequests` docblock | keep "never edited" |
| 6 | Currencies, rates, foreign bank accounts, FX invoices/bills/payments, realised and unrealised FX, revaluation reversed next day | Full | Full | — | `Currencies.php`, `Revaluations.php`, `MulticurrencyTest` | — |
| 6 | Currency-specific decimals; rate sources; FX report | Partial | Partial | 3 | `Money.php`, `Revaluations::exchangeResult`, `CurrencyController::report`, `MulticurrencyTest` | done: FX report (realised, revaluations, unrealised; XLSX). Decimals 0 or 2 per currency; three-decimal currencies (KWD, BHD, OMR, JOD, TND, LYD, IQD) stay at 2 on purpose (see Phase 3). Rates are typed by the organization: an automatic rate source needs a decision (Clarify) |
| 7 | Projects (as dimension) | Partial | Partial | 4 | `dimension_values` kind project | project details (manager, dates, status, closure) |
| 7 | Donors, agreements, grants, instalments, restricted funds, deferred income, recognition | Missing in Finance (exists in Projects app) | Partial | 4 | `Grants.php`, `2026_12_13_150000_create_grants.php`, `GrantController`, `GrantsTest` | done: donors, grant agreements, receipts, deferred/accrued income, recognition as spent (capped at the agreement), unconditional grants, restricted balance, payment schedule, refunds, closure, money in other currencies, agreements in the donor's currency (average rate received), donor report, grant funds statement (deferred income, restricted funds released). Open: donor-specific report layouts, grant budgets (Phase 5) |
| 8 | Budgets per account/month/cost centre, budget vs actual, copy from actuals | Full | Full | — | `Budgets.php`, `BudgetsTest` | — |
| 8 | Hard-stop budget control with audited override | Partial (built 2026-12-11, uncommitted) | Partial | 5 | `BudgetControl.php`, `BudgetControlTest`, `BudgetVersionsTest` | done: also project/activity/fund/grant budgets, held bills as commitments. Open: concurrency on pgsql, petty cash vouchers not controlled |
| 8 | Versions (original/revised/forecast), transfers, approval, commitments, grant/activity budgets | Missing | Full | 2, 5 | `BudgetApprovals.php`, `Budgets.php`, `BudgetTransfers.php`, `BudgetControl::committed`, `2026_12_14_100000`, `2026_12_14_110000`, `BudgetVersionsTest` | transfers between budgets (cost centres) not built; purchase orders as commitments wait for Phase 8 |
| 9 | CSV import with mapping, duplicate skip, suggested and rule matching, reconcile, report, undo latest | Full | Full | — | `Reconciliation.php`, `ReconciliationTest` | — |
| 9 | XLSX import, 1-to-many / many-to-1 matching, adjustment approval | Missing | Full | 6 | `BankStatementController::sheet`, `Reconciliation::matchGroup`, `approveAdjustment`, `2026_12_14_120000_add_match_groups_and_adjustments.php`, `ReconciliationGroupsTest` | automatic suggestion of groups; approval levels for adjustments |
| 10 | Staff advances, liquidation, refunds, ageing | Partial (Phase 7, 2026-12-14) | Missing | 7 | `Advances.php`, `AdvanceController`, `2026_12_14_130000_create_staff_advances.php`, `AdvancesTest` | done: staff list, advance register, overdue block, liquidation with dimensions and cash returned, write-off, maker-checker, budget control, ageing + XLSX, register vs ledger. Open: link to payroll-app `Employee`, salary deduction, reminders, import of Projects advances |
| 11 | Bills, payments, partial payments, supplier credits, invoices, receipts, voids, returns | Full | Full | — | `Payables.php`, `Receivables.php` | — |
| 11 | Duplicate supplier invoice prevention | Full | Full | — | `Payables::recordBill` | — |
| 11 | AR/AP ageing | Full | Full | — | `Reports::agedReceivables/agedPayables` | — |
| 11 | Customer/supplier/donor statements, payment terms, debit notes, supplier advances, reminders | Partial (Phase 8a, 2026-12-14) | Missing | 8 | `SupplierAccounts.php`, `SupplierController::statement/debitNote/applyCredit/applyPayment`, `InvoiceController::statement`, `2026_12_14_140000_add_supplier_terms_and_applications.php`, `SupplierAccountsTest` | done: supplier statement over a period, customer open-item statement, supplier payment terms, debit notes, supplier advances (payment on account) and credits set against bills later. Donor statement = Phase 4c donor report. Open: customer master data and terms, reminders by email, activity statement for customers |
| 11 | Tax codes, tax returns | Full | Full | — | `Tax.php`, `TaxTest` | — |
| 11 | Withholding tax, effective-dated tax codes | Partial (Phase 8b, 2026-12-14) | Missing | 8 | `Withholding.php`, `WithholdingController`, `Payables::pay`, `2026_12_14_150000_create_withholding_rates.php`, `WithholdingTest` | done: withholding rates set by the organization with dates, supplier's usual rate, deducted on supplier payments (Dr payable gross, Cr bank net, Cr 2220), report + XLSX, owed balance. Open: tax withheld by customers from receipts, certificates as documents, VAT codes with dates, foreign-currency payments. Rates still to be confirmed by the organization (none built in) |
| 12 | Requisition → PO → GRN → bill, 2/3-way match, commitments | procurement-app (orders) + Finance (commitments) | Done 8c (org-wide budgets only) | 8 | `PostEvent` purchase_order events, `PurchaseOrderCommitment`, `BudgetControl` | `PurchaseOrderCommitmentsTest`, procurement `SubscriptionTest` |
| 13 | Asset register, SL / reducing balance, run once per month, disposal gain/loss | Full | Full | — | `FixedAssets.php`, `FixedAssetsTest` | — |
| 13 | Impairment, revaluation, transfer, funding/grant reference, link to Assets app | Full (Assets app link: tag only) | Done 9 | 9 | `FixedAssets::revalue/transfer`, `AssetAdjustment` | `FixedAssetsTest` (3 new) |
| 14 | TB, P&L, BS, cash flow, GL, comparatives, ageing, budget vs actual, ratios, XLSX export, print | Full | Full | — | `Statements.php`, `Reports.php`, `XlsxExport`, `ReportsTest` | — |
| 14 | Changes in equity / net assets / funds, cashbook, journal register, NGO reports, PDF | Missing | Partial (cashbook done 10a) | 4, 10 | `Grants::funds`, `Grants::donorReport`, `grants/funds`, `grants/report` | done: grant funds (deferred, restricted released), donor report. Open: changes in equity, cashbook, journal register, PDF (browser print today) |
| 15 | Permission-driven dashboard | Full | Full | — | `Dashboards.php` | capability-driven tiles (10) |
| 16 | Attachments on journals, bills, invoices, payment requests; private; never removed; SHA-256 checked on download | Partial (built 2026-12-11, uncommitted) | Partial | 1 | `Attachments.php`, `AttachmentController::download`, `2026_12_13_110000_add_checksum_to_attachments.php`, `AttachmentsTest` | malware scan (needs a scanner on the server: Clarify), more record types, retention policy |
| 17 | Payroll postings | Shared (payroll-app → events) | Shared | 11 | `PayrollEventsTest` | — |
| 18 | Offline / desktop | N/A for Finance today: finance-app has no offline client; products sync to Finance by idempotent events | N/A | — | `shared_module_inbox` | — |
| 19 | Tenant isolation, permissions, audit trail | Full | Full | — | `BelongsToTenant`, `PlatformAccessTest`, `AuditTrailTest` | — |
| 21 | Workspace data export | Missing | Partial (10b) | 10 | `DataExport.php`, `DataExportController`, `DataExportTest` | synchronous, no expiring link |

## Phases

Each phase: migrations additive only, tests added, full suite green, Pint, PHPStan, `tsc`, build.

1. **Foundations**: general dimension layer (activity, fund, grant; parent; effective dates;
   enabled per workspace; required per account), reason on period unlock, attachments finished
   (checksum, size/type validation kept). Acceptance: lines without a required dimension refused;
   a value outside its dates refused on manual entries; reports by any dimension add up to the
   unfiltered report; disabled dimensions are neither offered nor accepted.
2. **Approvals**: one approval engine for journals, bills, payment requests, budgets: levels by
   amount/currency/branch, delegation for all, return for correction.
3. **Multi-currency completion**: currency decimals, FX report.
4. **Projects, donors, grants, funds**: grant record on top of its dimension value; donor;
   restricted funds; deferred income and recognition (policy to be confirmed by an accountant).
5. **Budgeting**: versions, transfers, commitments, grant/activity budgets.
6. **Banking**: XLSX import, grouped matching, adjustment approval.
7. **Advances**: request, disburse to advance receivable, liquidate, refund, ageing.
8. **AP/AR**: statements, terms, debit notes, supplier advances, withholding tax, procurement link.
9. **Fixed assets**: impairment, revaluation, transfer, grant reference.
10. **Reports and dashboard**: fund/net-asset statements, NGO reports, XLSX/PDF, data export.
11. **Payroll**: grant/project staff-cost allocation on the payroll events.

## Phase 1 report (2026-12-13)

* **Built**: activity, fund and grant dimensions (switched on per organization, audited), parent
  values rolling up in reports with loops refused, valid-from/until dates enforced on entries made
  by hand, required-per-account for every kind (only while the kind is on), reason required to
  unlock a month or reopen a year, SHA-256 on attachments checked on every download.
* **Reused**: `Ledger`, `DimensionValue`, `Balances`, `Audit`, `LinesEditor`, `DimensionFilter`,
  report filters and exports. No new dependency, no new permission (dimension settings use
  `finance.accounts.manage`).
* **Database**: `2026_12_13_100000_extend_dimensions` (nullable columns and booleans only; history
  untouched, nothing back-filled), `2026_12_13_110000_add_checksum_to_attachments`. Rolled
  forward, back and forward on local PostgreSQL.
* **Fixed on the way**: the budgets page read the dimension options by their old key (caught by
  PHPStan before it shipped).
* **Tests**: 299 passed, 1 skipped (baseline 294 + 5 new); Pint clean; PHPStan only the 3
  pre-existing errors (payroll drop migration, `routes/console.php`); `tsc` and build clean.
* **Not done in Phase 1**: dimensions on payment requests and petty cash vouchers; malware
  scanning; branch on lines (still on the journal).

## Phase 2a report: approval levels (2026-12-13)

* **Built**: from an amount up (books' currency), journals and payment requests need 1 to 3
  *different* approvers. Settings live on the Approval rules page (`finance.approvals.configure`,
  audited as `approval_rules.levels_changed`). The number is fixed on the document when it is
  submitted, so later changes never move a document already waiting. Every approval and rejection
  is kept in `approval_steps` with its comment, and the pages show progress ("1 of 2") and history.
  Nobody approves the same document twice. Nobody who approved a payment can disburse it. Only the
  last approval posts or releases, and budget control still runs at that point.
* **Reused**: `JournalApprovals`, `PaymentRequests` (with its refusal rules and delegations),
  `Audit`, `Money`, the approval rules page and its history.
* **Database**: `2026_12_13_120000_create_approval_levels` (two new tables; `approvals_required`
  smallint default 1 on journal drafts and payment requests, so existing documents keep needing one
  approval). Rolled forward, back and forward on local PostgreSQL.
* **Tests**: 304 passed, 1 skipped (+5 in `ApprovalLevelsTest`); PHPStan only the 3 pre-existing
  errors; Pint, `tsc` and build clean.
* **Still open in Phase 2**: delegation for journals; return for correction; approval of bills and
  budgets; per-branch and per-currency rules; escalation.

## Phase 2b report: delegation for journals, return for correction (2026-12-13)

* **Delegation for journals**: a delegation now covers payments or journals
  (`approval_delegations.scope`, existing ones stay payments). A journal approver delegates from the
  journal approvals page, and the delegate must see journals. A delegate approves, but does not reject.
* **Integrity fix**: with several levels, an approval given under a delegation now counts for the
  person it was given for (`approval_steps.on_behalf_of` holds their user id). Neither of them
  approves the same document again, for journals and payments alike.
* **Return for correction**: a reviewer or approver returns a payment request or journal with a
  note. It closes as `returned` and is never edited, and the decision is kept as a step. Its preparer
  gets "Correct and resubmit", which opens the form filled from it. The new document names it
  (`corrects_id`), can be submitted only once per returned document (checked under a row lock), and
  goes through approval afresh. What was not raised on the form (held journals, tax settlements,
  reversals) is rejected instead. So are requests that came from Projects, because Projects follows
  its own request and would never hear about the correction.
* **Reused**: `Delegations` (one list for both pages, `listFor`), `StoredLines::forEditor` (also now
  used by recurring journals), `LinesEditor` initial lines, the existing reject and close paths.
* **Database**: the same unreleased migration `2026_12_13_120000` (only run locally) gained
  `approval_delegations.scope` and `corrects_id` on both documents, and `on_behalf_of` became a user
  foreign key. Rolled forward, back and forward on local PostgreSQL.
* **Tests**: 312 passed, 1 skipped (+4 delegation, +3 return, +1 Projects). PHPStan shows only the
  3 pre-existing errors. Pint, `tsc` and build are clean.
* **Needs a decision before building — bill approval**: bills post to the ledger when they are
  recorded. Approving them first means a held state that payables, ageing, budget use and supplier
  payments must leave out until approval. Also undecided: budget approval, and per-branch rules
  (branches exist only on the journal header today).

## Phase 2c report: bill and budget approval (2026-12-13)

Decided by the user ("use the standard way"): the usual ERP behaviour, off by default.

* **Bill approval** (`BillApprovals`, catalog 1.14.0 `finance.bills.approve`, Finance Manager):
  when it is on, either for all bills or from an amount up, a bill entered by hand waits as a draft
  (`bill_drafts`, number `BD…`). A waiting bill is not in the books, payables, ageing, budget use or
  supplier payments. The last approval records it as a normal bill, dated as entered. Whoever entered
  it is the journal's creator, and the approver is named as `approved_by`. Budget control runs at
  approval, and the approver gives any override. Approval levels apply (`approval-rules/levels/bill`),
  as do return for correction (once, under a row lock), reject and withdraw. Nobody approves their own
  bill. A supplier reference already waiting is refused as a duplicate. Bills from products are not
  held. Page: Payables → Bill approvals. Rules: Approval rules → Bills / Bill approvers.
* **Budget approval** (`BudgetApprovals`, `finance.budgets.approve`, Finance Manager): when it is
  on, a new budget starts as a draft. Someone who sets budgets submits it, and someone else approves
  it or returns it to draft with a note. Only approved budgets count for budget control and the
  dashboard. Budget against actual still lists the others, marked "not approved". An approved budget
  is locked: to change it, someone revises it back to draft, with a reason that is audited, and it
  is approved again. Existing budgets became `approved`, so nothing changed for current users.
* **SoD**: `bills.manage`+`bills.approve` and `approvals.configure`+`bills.approve` give a warning.
  Finance Manager holds both `budgets.manage` and `budgets.approve`, so there is no warning pair
  for budgets. The rule that nobody approves what they submitted is the check.
* **Database**: `2026_12_13_130000_create_bill_drafts` and `2026_12_13_140000_add_approval_to_budgets`.
  Both are additive, and both were rolled forward, back and forward on local PostgreSQL. A
  self-referencing key needed its own step on PostgreSQL.
* **Also**: `Controller::lineDimensions` now states its exact shape, which PHPStan needs.
  `CurrencyFields` takes a default rate, so a corrected bill keeps its rate.
* **Tests**: 327 passed, 1 skipped (+9 `BillApprovalsTest`, +6 `BudgetApprovalsTest`). PHPStan shows
  only the 3 pre-existing errors. Pint, prettier, `tsc` and the build are clean.
* **Not built: per-branch rules.** Standard ERPs apply approval rules per branch (or subsidiary)
  only when every document carries its branch. In Finance, only journals, and bills and invoices
  from products, have a `branch_id`. Payment requests, bill drafts and budgets have none, and branch
  names live in the products. Building branch rules first needs a branch on those documents and a
  branch list Finance can trust (from Central). Recommendation: do it together with "branch on
  lines" (§4).
* **Not built: escalation.** The usual form is a daily job. It finds documents waiting longer than
  N days, reminds their approvers, and then notifies a named escalation person. It never approves
  on its own. Finance has no reminder mail or notifications for approvals yet, so this needs the
  mail channel and the scheduler on the server. To confirm: the number of days, and who is
  escalated to.
* **Not built for bills: delegation.** Delegations cover payments and journals. A bill delegation
  scope is a small follow-up.

## Phase 3 report: exchange gains and losses report (2026-12-13)

* **Built**: Reports → Exchange gains & losses (plan feature `finance.multicurrency`,
  `finance.reports.view`). For a period it shows:
  * every realised difference posted to the exchange account (payments, receipts, transfers, by
    journal, linked);
  * the net of revaluations and their reversals in the period;
  * their total, which equals the account's movement (checked in the test);
  * what is still unrealised at the last day's rates: banks, open invoices and open bills, from the
    revaluation preview.

  Both tables export to XLSX. Nothing new is stored, and there is no migration.
* **Reused**: `Revaluations` (preview rows), `XlsxExport`, `PeriodFilter`, `ReportActions`.
* **Currency decimals, decided against changing**: currencies have 0 or 2 decimals today. ISO gives
  KWD, BHD, OMR, JOD, TND, LYD and IQD three decimals. Switching them would make every amount already
  stored in those currencies read 10 times too small. These stay at two decimals (an amount typed
  with three decimals is refused, so nothing is rounded silently). This changes only with a data
  migration, if an organization needs one.
* **Not built: automatic rate source.** Rates are typed by the organization, one per day. A feed
  (central bank, commercial provider) needs a choice of source and terms (Clarify).
* **Tests**: 329 passed, 1 skipped (+2 in `MulticurrencyTest`). PHPStan shows only the 3
  pre-existing errors. Pint, prettier, `tsc` and the build are clean.
* **Noticed, not changed**: `BudgetControl::posted` filters dates with `whereBetween` on date
  strings. On SQLite that can drop entries dated the last day of the year when the date is stored
  with a time. On PostgreSQL `date` columns compare correctly. The new report uses `whereDate`.

## Phase 4a report: donors and grants (2026-12-13)

Decided by the user ("use standard procedures"): usual NGO practice (IPSAS 23, IAS 20, ASC 958).

* **Recognition, chosen per grant**:
  * *as spent* (the default, for conditional or restricted grants): money received is deferred
    grant income (2400, a liability). A recognition run up to a day earns the eligible spending to
    date, meaning expenses tagged with the grant (year-end closing left out). It never goes beyond
    the agreed amount. Spending ahead of the donor's payments is earned as grant income receivable
    (1270), and the next payment clears it first.
  * *when received* (unconditional grants): grant income at once.

  A run posts one journal, and running it again for the same day posts nothing. Spending that
  falls back is recognised in reverse.
* **Restricted funds**: under "as spent", spending itself releases the restriction (deferred to
  income). Under "when received", the grant shows its unspent restricted balance (received less
  spent). A formal "net assets released from restriction" statement belongs to Phase 10.
* **Projects data**: Finance starts empty. Nothing is imported from Projects or attached to past
  entries. Projects' old `finance.grant.received` events still post straight to grant income,
  untagged, and that module is switched off.
* **Design**: each grant is also a grant dimension value (Phase 1), so spending is tagged on
  ordinary lines and every grant journal line carries the grant. Its accounts are made on demand
  (4100, 2400, 1270, taking the next free code if one is used). Grant journals can't be reversed by
  hand. Catalog 1.14.0 adds `finance.grants.manage` (Chief Accountant). Viewing needs
  `finance.reports.view`. Creating a grant needs grants switched on (Cost centres & projects).
* **Database**: `2026_12_13_150000_create_grants` (donors, grants, grant_receipts,
  grant_recognitions; new tables only). Rolled forward, back and forward on local PostgreSQL.
* **Tests**: 334 passed, 1 skipped (+5 `GrantsTest`). PHPStan shows only the 3 pre-existing
  errors. Pint, prettier, `tsc` and the build are clean.
* **Shortcuts, each a later step**:
  * Amounts and receipts are in the books' currency only, so a USD grant in SSP books is entered
    in SSP.
  * There is no instalment schedule, refund of unspent money or grant closure yet.
  * The position is read from the grant's own records. A manual journal posted to 2400 or 1270
    would not show there (those accounts should be posted to only from Grants).
  * Eligible spending is every expense tagged with the grant. Donor-specific ineligible costs are
    handled by not tagging them.

## Phase 4b report: grant schedule, refunds, closure, other currencies (2026-12-13)

* **Payment schedule**: instalments (due date, amount, note), together at most the agreed amount.
  Replacing the schedule is audited. Net money received is set against instalments in date
  order, and each shows as received, part received, due or overdue.
* **Refunds**: unspent money paid back from a bank or cash account. The limit is what is deferred
  (as spent; recognise income first) or what was received and not spent (when received). It
  posts Dr deferred grant income (or grant income) and Cr the bank. Refunds are kept as negative
  receipts, so "received" is net.
* **Closure**: only once settled. Under "as spent": nothing deferred, nothing due from the donor,
  and spending all recognised. Under "when received": nothing unspent. Closing makes the grant code
  inactive, so no new entry can carry it. Recognition skips closed grants, and receipts and refunds
  are refused.
* **Other currencies** (plan feature): money can come into, or be refunded from, a bank held in
  another currency, at a typed rate or the rate on the day. The line keeps the amount in that
  currency. Deferred grant income keeps its value at receipt, because it is not monetary
  (IAS 21) and is not revalued. The agreement and schedule stay in the books' currency.
* **Database**: `2026_12_13_160000_add_grant_schedule_and_closure` (`grant_instalments`; closure
  columns on grants; currency columns on receipts; all additive). Rolled forward, back and forward
  on local PostgreSQL.
* **Tests**: 337 passed, 1 skipped (+3: schedule, refund and close, receipt in USD). PHPStan shows
  only the 3 pre-existing errors. Pint, prettier, `tsc` and the build are clean.
* **Shortcut**: a refund from a foreign-currency account reduces deferred income by its value at
  the refund day's rate. Against deferred income carried at the receipt's rate, a small
  difference can remain for a fully refunded foreign grant. It needs a one-line adjustment until
  exchange differences on refunds are posted automatically.

## Phase 4c report: grants in the donor's currency, donor report, grant funds (2026-12-14)

* **Donor's currency** (plan feature `finance.multicurrency`): a grant can be agreed in another
  currency. Its agreement, schedule and refund limit are in that currency. Money comes through an
  account in it, or through a books'-currency account typed in the grant's currency at a rate (an
  account in a third currency is refused). The grant's rate is the average of what it received
  (usual donor reporting); until money arrives, the day's rate. The cap on recognition is the
  agreement at that rate. Without either, recognition stops with a message asking for a rate.
* **Refunds in the donor's currency** release deferred income at the grant's rate and pay at the
  day's. The difference goes to exchange gains and losses (6950). This replaces the 4b shortcut:
  a fully refunded grant leaves nothing behind.
* **Fixed before release**: that exchange line was tagged with the grant. 6950 is an expense, so
  the next recognition run counted the loss as grant spending and earned it, leaving an amount
  "due from the donor" that blocked closing. It is no longer tagged (covered by the test).
* **Donor report** (grant page → Donor report): spending tagged with the grant by expense account,
  for a period and to date, in the books' currency and the grant's (at its rate on the last day),
  money received in the period, agreed and left to spend. XLSX export.
* **Grant funds statement** (Grants → Grant funds statement): per grant, deferred grant income
  (opening, received, refunded, earned, closing) and restricted funds (opening, contributions,
  released from restriction, closing). XLSX per table.
* **Database**: `2026_12_13_170000_add_currency_to_grants` (`grants.currency`,
  `grant_receipts.grant_amount_minor`; nullable, additive). Rolled forward, back and forward on
  local PostgreSQL.
* **Tests**: 339 passed, 1 skipped (+2 in `GrantsTest`: donor currency with report, refund and
  close; funds statement). PHPStan shows only the 3 pre-existing errors. Pint, prettier, `tsc` and
  the build are clean.
* **Not built**: donor-specific report layouts (each donor's own template), a PDF other than the
  browser print. The 4b shortcut stays for a grant in the books' currency refunded from a
  foreign-currency bank: deferred income is released at the refund day's value, so a small residue
  can remain and needs a one-line adjustment.

## Phase 5 report: budgeting (2026-12-14)

The usual ERP rules (user: "use the standard way").

* **Versions**: every budget is an original, a revision or a forecast.
  * *Revision*: on an approved budget, "New revision" copies it. It goes through approval like any
    budget. Until it is approved, the budget it revises keeps controlling spending; once approved
    it takes over, and the old one is kept as history. One revision at a time, and a replaced budget
    is not revised again (revise the latest). Budget against actual shows the original's figures
    next to a revision's.
  * *Forecast*: actuals for months already over, and the budget for the rest. It never controls
    spending.
  * The older "Revise" button (approved → draft, which stops control until it is approved again)
    is kept and renamed "Reopen as draft".
  * `Budget::controlling()` (approved, not a forecast, not replaced) is now used by budget
    control, the dashboard and transfers.
* **Budgets for a project, activity, fund or grant** (besides the organization and cost centres).
  Budget against actual reads the lines tagged with the value or a value under it. With budget
  control on, spending tagged with the value (bills; payment requests for projects) is checked
  against that budget and every budget of a value above it, each on its own, besides the cost-centre
  or organization check.
* **Transfers (virements)**: move budget between expense accounts or months of one approved budget
  in use, with a reason. The total never changes. A transfer is limited to what the source month
  holds and what the source account has not spent in the year, less other transfers out still
  waiting. With budget approval on, someone else holding `finance.budgets.approve` applies or
  rejects it (checked again at approval). Otherwise it applies at once. Everything is audited.
* **Commitments**: bills held for approval now count with expense payment requests waiting to be
  paid. They count in budget control, and the draft being approved is counted once. Budget against
  actual adds *Committed* and *Available* (budget − actual − committed) for expenses, also in XLSX.
  With two held bills that together exceed the budget, the approver is refused on either until one
  is rejected or the budget is raised. That is the usual encumbrance behaviour.
* **Database**: `2026_12_14_100000_add_versions_and_scopes_to_budgets` (`version` default
  original, `dimension_value_id`, `revises_id`; existing budgets unchanged) and
  `2026_12_14_110000_create_budget_transfers`. Both additive, rolled forward, back and forward on
  local PostgreSQL. No new permission.
* **Tests**: 344 passed, 1 skipped (+5 `BudgetVersionsTest`). PHPStan shows only the 3
  pre-existing errors. Pint, prettier, `tsc` and the build are clean.
* **Not built, each a later step**:
  * transfers between two budgets (for example cost centre to cost centre);
  * commitments from purchase orders (Finance has none until Phase 8);
  * tax on held bills (left out of the commitment);
  * petty cash vouchers (still not under budget control);
  * a "grant budget" made from the grant agreement automatically (a grant budget is made by hand,
    scoped to the grant's value).

## Phase 6 report: banking (2026-12-14)

* **Excel statements**: the import accepts .xlsx as well as CSV. The server reads the first sheet
  with OpenSpout (already installed) and returns its cells as text. Dates become 2026-10-31,
  numbers use a full stop, and rows are capped at 5,000 and columns at 50. Nothing is stored. The
  cells then go through the same column mapping as CSV, with the date format and decimal mark set
  for Excel. A date column saved as plain numbers (no date format in the file) is not recognised;
  the mapping then reports those lines.
* **Matching several together**: statement lines and ledger lines of the statement's bank account
  are matched as a group when their totals agree. This covers one deposit for several receipts,
  a payment the bank split, or several of each. A single pair is still matched on its own. Each
  ledger line is cleared once, alone or in a group (`bank_cleared_lines.journal_line_id` unique,
  checked under row locks). Unmatching any line of a group takes the whole group apart. The
  reconciliation report counts grouped ledger lines as cleared by their statement, and those dated
  after the statement as "matched to later entries", so the difference stays exact. Page: "Match
  several together" lists uncleared book entries within 30 days of the statement, with live totals.
* **Adjustment approval** (Approval rules → Bank reconciliation, off by default, audited): a
  statement line entered in the books, by hand or by a bank rule in "Match automatically", is
  first *proposed* (account, memo, who). It stays unmatched, so the statement cannot be reconciled.
  A journal approver (`finance.journals.approve`), not the proposer, approves it (posted and
  matched as before, payment approval limits still apply) or rejects it with a note. Matching the
  line another way withdraws the proposal. Audit: `bank.adjustment_proposed`, `_approved`,
  `_rejected`, `_withdrawn`. No new permission, catalog unchanged.
* **Database**: `2026_12_14_120000_add_match_groups_and_adjustments` (two new tables; nullable
  columns on statement lines; `workspaces.bank_adjustment_approval` default false). Existing
  one-to-one matches are untouched. Rolled forward, back and forward on local PostgreSQL.
* **Tests**: 347 passed, 1 skipped (+3 `ReconciliationGroupsTest`). PHPStan shows only the 3
  pre-existing errors. Pint, prettier, `tsc` and the build are clean.
* **Not built**: groups suggested automatically (finding combinations that add up); approval
  levels by amount for adjustments (one approver); groups across statements.

## Phase 7 report: staff advances (2026-12-14)

* **Who**: a staff list kept in Finance (name, staff number unique per organization, email,
  phone, payroll reference for linking to Payroll later, active). Managed by those who prepare
  payments, audited (`staff_member.created`, `_updated`).
* **Request and payment**: the existing "Employee advance" payment request now names a member of
  staff and an "account for by" date (no free-text payee for advances). Someone inactive, or with
  an advance past its date and not settled, gets no new one. Review, approval and disbursement are
  unchanged (Dr 1250 Employee advances, Cr bank). Disbursing opens a register entry `ADV-00001` at
  what it cost the books (`staff_advance.opened`).
* **Settling** (`advance_settlements`): an accounting lists the expenses with their dimensions
  plus any cash returned (into a bank or cash account in the books' currency). A write-off needs a
  reason and goes to 6850 Staff advances written off. Both are submitted by a preparer and decided
  by a payment approver (`finance.payments.approve`), never the person who submitted it.
  Approving runs budget control on the expenses (override reason as for bills) and posts Dr
  expenses / bank / 6850, Cr 1250 (source type `advance_settlement`). Nothing settles more than is
  outstanding, counting settlements still waiting; spending beyond the advance goes through an
  expense request. The advance and settlement rows are locked while a decision is made. Audit:
  `advance_settlement.{expenses|write_off}_{submitted|approved|rejected}`,
  `staff_advance.settled_changed`.
* **Ageing**: open advances by days past their date (not due, 1-30, 31-60, 61-90, over 90), XLSX
  export, and the register total compared with the 1250 ledger balance. Advances posted by Projects
  events, paid before the register existed, or entered by journal show as the difference.
* **Database**: `2026_12_14_130000_create_staff_advances` (three new tables, nullable
  `payment_requests.staff_member_id`). Additive. Rolled forward, back and forward on local
  PostgreSQL.
* **Tests**: 350 passed, 1 skipped (+3 `AdvancesTest`; the old advance test now names a member of
  staff). PHPStan shows only the 3 pre-existing errors. Pint, prettier, `tsc` and the build are
  clean. Not checked in a browser.
* **Not built**: link to payroll-app employees and deduction from salary; reminder emails for
  overdue advances; advances kept in a foreign currency (registered in the books' currency); cash
  returned into a foreign-currency account; moving Projects' advances into the register.
* **Correction (2026-12-14, during 8a)**: PHPStan had in fact reported 5 Phase 7 errors (missing
  `staff`/`liquidate_by` in the payment request `$extra` shape, `currency` missing from the
  `accountOptions` return shape). They are fixed; only the 3 pre-existing errors remain.

## Phase 8a report: supplier and customer accounts (2026-12-14)

Phase 8 is split: 8a accounts and statements, 8b withholding tax, 8c purchase orders.

* **Payment terms**: suppliers have payment terms in days (edit supplier). A bill entered without a
  due date is due that many days after its date. Bills from products keep the due date they bring.
* **Debit notes**: on a supplier, "Debit note" records what is claimed back (returns,
  overcharges): lines on the accounts it was booked to (with dimensions), a reason, and optionally
  the bill it comes off. It posts Dr accounts payable, Cr those accounts (`DN-00001`, source type
  `debit_note`). What the bill does not take stays on account. It is kept as a supplier credit
  (`source_app finance`) next to credits from products. Audit `debit_note.recorded`.
* **Supplier advances and amounts on account**: a supplier payment request with nothing set
  against bills already paid a supplier ahead (Dr payable). Now what is left of such a payment, or
  of a credit or debit note, can be set against one of the supplier's open bills later ("Set
  against" on the supplier page). Nothing is posted, as it is already in accounts payable. Rows are
  locked; the amount is limited to both what is on account and what the bill owes. Payments add a
  `bill_payments` row; credits add `supplier_credit_applications`. Audit
  `supplier_payment.applied`, `supplier_credit.applied`. Bills in another currency are refused
  (pay them with a payment in their currency).
* **Supplier statement** (`suppliers/{id}/statement`, period filter, XLSX, print): opening balance,
  bills, payments (in another currency, what they cleared) and credits with a running balance. A
  negative balance is money paid ahead.
* **Customer statement** (`customer-statement`, from Invoices): an open-item statement for one
  customer name: unpaid invoices today, paid or credited so far, days overdue, total; XLSX and
  print. Returns from products are not dated in Finance, so an activity statement over a period
  is not offered for customers.
* **Database**: `2026_12_14_140000_add_supplier_terms_and_applications` (nullable
  `suppliers.payment_terms_days`, new `supplier_credit_applications`). Additive. Rolled forward,
  back and forward on local PostgreSQL.
* **Tests**: 353 passed, 1 skipped (+3 `SupplierAccountsTest`). PHPStan shows only the 3
  pre-existing errors. Pint, prettier, `tsc` and the build are clean. Not checked in a browser.
* **Not built**: customer master data (customers are names on invoices) and customer payment
  terms; payment reminders by email; tax on debit notes (input tax claimed on the bill is not
  reversed by a debit note); debit notes do not go through bill approval.

## Phase 8b report: withholding tax (2026-12-14)

* **Rates** (Tax → Withholding tax; `finance.tax.manage`, audited `withholding_rate.created`,
  `_updated`): code, name, rate and the dates it applies, kept apart from VAT tax codes so VAT
  returns are unchanged. No rates are built in: each organization enters what its tax authority
  sets. A rate's percentage never changes once added (a new rate is a new code); its dates, name
  and active flag can.
* **Suppliers** may have a usual rate, offered on their payment requests.
* **Supplier payments**: a supplier payment request may withhold at a rate valid on the payment
  date (checked when raised and again when paid). The amount is before tax and is what is set
  against bills. On disbursement: Dr accounts payable the whole amount, Cr the bank what the
  supplier gets, Cr 2220 Withholding tax payable (made on first use) the tax. The payment records
  the rate and what was withheld. Approval limits compare the whole amount.
* **Paying the authority**: an ordinary expense payment request against 2220 (approved and
  disbursed as usual).
* **Report**: payments with tax withheld in a period (supplier, rate, gross, withheld, paid to the
  supplier), the total, and what is owed at the end of the period (2220 balance); XLSX and print.
  This is the basis for withholding certificates.
* **Database**: `2026_12_14_150000_create_withholding_rates` (new table; nullable
  `suppliers.withholding_rate_id`; `supplier_payments.withholding_rate_id`, `withheld_minor`
  default 0). Additive. Rolled forward, back and forward on local PostgreSQL.
* **Tests**: 355 passed, 1 skipped (+2 `WithholdingTest`). PHPStan (full output checked) shows only
  the 3 pre-existing errors. Pint, prettier, `tsc` and the build are clean. Not checked in a browser.
* **Not built**: tax customers withhold from what they pay us (withholding receivable); certificates
  as printable documents per supplier; withholding on payments in another currency; dates on VAT
  tax codes (they still change by adding a new code).

## Phase 8c report: purchase orders (2026-12-14)

* **Decision** (standard practice, not asked): procurement-app already runs requisition → PO →
  goods received → supplier invoice with the three-way match, so Finance does not get a second
  set of orders. Finance holds issued orders as **commitments** until they are billed.
* **Events** from Procurement (only when the workspace sends bills to Finance):
  `finance.purchase_order.committed.v1` on issue (supplier, date, base-currency total, expense
  account) and `finance.purchase_order.released.v1` on amend (before the new revision),
  cancel or close. Revisions are ordered: an older revision arriving late is ignored, and a
  release that arrives before its commitment keeps the order released. Supplier invoices carry
  `purchase_order_id`; the bill is linked to the order and what is billed reduces the commitment.
* **Budgets**: what open orders still have to bill counts as committed against organization-wide
  budgets (budget vs actual and the hard-stop on bills and payment requests). No journals.
* **Page**: Payables → Purchase orders (read only, `finance.payables.view`): open or
  closed/cancelled, total, billed, still to bill, linked bills.
* **Database**: `2026_12_14_160000_create_purchase_order_commitments` (new table; nullable
  `bills.purchase_order_commitment_id`). Additive. Rolled forward, back and forward on local
  PostgreSQL.
* **Tests**: Finance 359 passed, 1 skipped (+4 `PurchaseOrderCommitmentsTest`); procurement-app
  71 passed, 1 skipped (Finance subscription test extended, new amend/cancel test). PHPStan (full
  output) shows only the 3 pre-existing Finance errors and none in procurement-app. Pint, `tsc`
  and the build are clean. Not checked in a browser or across the two running apps.
* **Not built**: commitments against cost-centre, project or grant budgets (orders carry none);
  orders without an expense account are not counted; Finance cannot raise or edit orders.

## Phase 9 report: fixed assets (2026-12-14)

* **Impairment** (IAS 36): the asset is written down to what it can recover, at a date in the
  latest depreciated month (run that month first). Dr 6970 Impairment of assets (made on first
  use), Cr accumulated depreciation. Writing it back up is allowed up to earlier impairments; a
  higher value is a revaluation.
* **Revaluation** (IAS 16): the asset is carried at a new fair value, changing the cost in the
  asset account. Increases first reverse earlier losses on the asset in profit or loss, the rest
  is 3200 Revaluation surplus (equity, made on first use); decreases use that asset's surplus
  first, the rest is a loss (also for impairment of a revalued asset). Not the elimination method:
  accumulated depreciation is left as it is and the cost moves by the difference.
* **Depreciation after**: later months depreciate the new value over the life left (straight line
  or declining balance, never below the residual value). An adjusted month's run cannot be undone.
* **Disposal** now takes the revalued cost and the impairment out, and moves what is left of the
  asset's surplus to retained earnings (IAS 16.41).
* **Transfer**: tag, location, custodian, cost centre, project and grant (the asset's funding),
  with history. No journal; depreciation runs from then on charge the asset's cost centre,
  project and grant (one expense line per category and assignment). Grant-tagged depreciation
  counts as grant spending, so on-spending grants are recognised as the asset is used up
  (IAS 20). Impairment losses carry the cost centre and project but not the grant.
* **Audit**: `fixed_asset.impairment`, `fixed_asset.revaluation`, `fixed_asset.transferred`.
  Asset page: forms for both, and a history table.
* **Database**: `2026_12_14_170000_create_asset_adjustments` (new table; nullable tag, location,
  custodian, cost_centre_id, project_id, grant_id on `fixed_assets`). Additive. Rolled forward,
  back and forward on local PostgreSQL.
* **Tests**: 362 passed, 1 skipped (+3 in `FixedAssetsTest`: impairment and reversal with
  re-based depreciation; revaluation up, down, up and disposal with the surplus realised;
  transfer tagging depreciation and permissions). The register still reconciles to the ledger.
  PHPStan (full output) only the 3 pre-existing errors; Pint, prettier, `tsc` and the build clean.
  Not checked in a browser.
* **Not built**: assignment on the register form (register, then assign); a live link to the
  Assets app (the tag holds its asset number); transfers between categories or organizations;
  the elimination method; register report by location or grant (Phase 10 reports).

## Phase 10a report: cashbook (2026-12-19)

Triggered by the 2026-12-19 "comprehensive audit" brief. Audit result: almost every requirement in it
is already in the matrix above; the real remaining gaps are the Phase 10 items and Phase 11 below.

* **Built**: Reports → Cashbook (`reports/cashbook`, `finance.reports.view`). It is the general ledger
  read for bank and cash accounts only (`Reports::generalLedger(..., bankOnly)`), so it cannot
  disagree with the ledger and there is no second ledger. Opening balance, receipts, payments,
  running balance, closing balance per account, period filter, account filter, XLSX, print.
* **Reused**: `general-ledger.tsx` (labels switch on a `cashbook` prop), `XlsxExport`, `PeriodFilter`.
* **Database**: none. **Tests**: 363 passed, 1 skipped (+1 in `ReportsTest`). PHPStan only the 3
  pre-existing errors; Pint, prettier, `tsc` clean. Not checked in a browser.
* **Not built**: branch/project/currency filters on the cashbook (the general ledger has none
  either), native PDF.
* **Still open from the brief, in priority order**: cash-basis statements (needs a policy decision
  from an accountant on partial payments, advances and credit notes), statement of changes in net
  assets, native PDF engine, workspace data export, cash-flow forecast, overdue-advance reminders,
  project closure checks, donor budget templates, payroll cost allocation (Phase 11).

## Phase 10b report: workspace data export (2026-12-19)

* **Built**: Export all data (`finance.data.export`, catalog 1.15.0, held by owners only until a role
  is given it). One zip: a CSV per table of the organization (every table with `organization_id`,
  plus `bill_payments` through its bills), the private supporting documents, and `manifest.json`
  (format version, counts, SHA-256 per file). Users, sessions, platform provisioning rows and queue
  tables are not included. Each download is audited (`data_export.downloaded`) and limited to 3 an hour.
* **Database**: none. **Tests**: 365 passed, 1 skipped (+2 `DataExportTest`: own organization only,
  manifest checksum, documents, audit, permission). PHPStan only the 3 old errors; Pint, tsc clean.
* **Not built**: queue + progress + expiring link (runs in the request; fine for small books, may
  time out for large ones), payroll records (payroll-app owns them), a run against PostgreSQL, the
  customer-exit process (retention, legal hold, deletion) which needs organizational policy.
* **Deploy**: catalog 1.15.0 must be published to Central for the permission to exist.

## Phase 10c report: overdue advance reminders (2026-12-19)

* **Built**: `finance:advance-reminders` (daily 07:00, every organization). Each open advance past its
  "account for by" date mails its member of staff (`App\Mail\AdvanceReminder`: number, amount still
  outstanding, date), at most once every 7 days per advance (`staff_advances.last_reminded_at`), audited as
  `staff_advance.reminded`. Staff without an email, or inactive, are skipped. The existing block on new
  advances while one is overdue is unchanged.
* **Database**: `2026_12_19_100000_add_reminded_at_to_staff_advances` (nullable column), rolled forward, back,
  forward on local PostgreSQL. **Tests**: 366 passed, 1 skipped (+1). PHPStan only the 3 old errors.
* **Not built**: escalation to approvers or a manager (needs Finance to know who to notify: recipients from
  Central, and the number of days to be set by the organization); in-app notifications; reminder wording
  settings. Mail goes through the app's mailer (`MAIL_MAILER=log` locally); the production scheduler and
  mailer must be running.

## Phase 10d report: statement of changes in equity (2026-12-19)

* **Built**: Reports → Changes in equity (`Statements::changesInEquity`, `finance.reports.view`, XLSX, print).
  Equity at the start, the surplus for the period (profit and loss without year-end closing), contributions
  and other movements, equity at the end, then each equity account's opening, movement and closing, with
  current earnings as its own row. It is read from the balance sheet on both days, so it agrees with it
  (the test checks opening, surplus, other, closing).
* **Database**: none. **Tests**: 367 passed, 1 skipped (+1 in `ReportsTest`). PHPStan only the 3 old
  errors; Pint, prettier, `tsc` clean. Not checked in a browser.
* **Not built**: a restricted / unrestricted split of net assets (restricted money is a liability under
  the chosen "as spent" policy, see Phase 4a; the grant funds statement shows it), comparative columns.
  Presentation of net assets for an NGO needs an accountant's confirmation.

## Phase 10e report: native PDF export (2026-12-19)

* **Built**: every report that exports to Excel now also exports to PDF (`?export=<table>&format=pdf`,
  "PDF:" links beside the Excel ones). `XlsxExport::download` hands over to `App\Support\PdfExport`
  (dompdf, already installed), so there is one engine, no per-report code, and the same route, permission
  and tenant scope as the screen. The PDF has the organization, the title, the filters and period from
  the request, the currency, repeated column headings, page numbers, who generated it and when, a
  prepared / approved signature line, and landscape when there are more than 6 columns.
* **Database**: none. **Tests**: 368 passed, 1 skipped (+1). PHPStan only the 3 old errors; Pint, prettier,
  `tsc` clean. The PDF opens as a valid file; its layout was not looked at (no PDF viewer here).
* **Not built**: organization logo (the logo lives on Central), subtotals (the PDF prints the rows the
  Excel file has), a 3,000-row cap (the PDF says so; Excel has every row), bold total rows.

## Phase 10f report: project closure (2026-12-19)

* **Built**: closing a project (Cost centres & projects → Edit → untick "Open for new lines") now needs a
  reason and nothing left on it (`App\Finance\ProjectClosure`): no open payment requests, no staff
  advances not accounted for, no unpaid bills with spending on it, no open projects under it. The reason
  and the closure are audited (`project.closed`); reopening needs a reason too (`project.reopened`).
  Authorization is the existing `finance.accounts.manage`.
* **Closed values are enforced**: a manual journal naming a closed cost centre, project, activity, fund or
  grant is refused (before, they were only hidden from the pickers). Reversals and product events are
  not affected.
* **Database**: none. **Tests**: 369 passed, 1 skipped (+1 in `DimensionsTest`). PHPStan only the 3 old
  errors; Pint, prettier, `tsc` clean. Not checked in a browser.
* **Not built**: checks for held bill drafts and petty cash vouchers (no project column), a closure
  report (final budget against actual, remaining funds; the existing budget and donor reports serve),
  a separate closure approval (one permission today), project details such as manager and dates
  (dates exist as "open until").

## Phase 10g report: cash forecast (2026-12-19)

* **Built**: Reports → Cash forecast (`App\Finance\CashForecast`, `finance.reports.view`, 4 to 26 weeks,
  default 13, Excel and PDF). Starts from today's bank and cash balances (books' currency accounts) and
  adds, week by week: unpaid invoices and bills by due date (overdue in week 1), grant instalments not yet
  received (grants in the books' currency, not closed), and expense and advance payment requests waiting
  to be paid. Marked "Forecast"; nothing is posted and no balance changes (the test checks no journal is
  created).
* **Left out on purpose**: supplier payment requests (their bills are counted), purchase orders not yet
  billed (no due date), recurring journals, payroll liabilities (payroll-app owns them), grants in a
  donor currency, bank accounts in another currency (named on the page).
* **Database**: none. **Tests**: 370 passed, 1 skipped (+1). PHPStan only the 3 old errors; Pint,
  prettier, `tsc` clean. Not checked in a browser. No statistical or AI forecasting, as the brief asks.
* **Not built**: manual forecast lines (planned receipts or expenses), scenarios, bank-account-level
  detail, recurring expenses and payroll.

## Phase 10h report: donor budget templates (2026-12-19)

* **Built**: Budgets → Budget templates (`finance.budgets.manage`). A template is a donor's layout: expense
  accounts, each with the donor's category name and a share of the total (shares must make 100%), lines
  marked indirect, and an optional ceiling on the indirect share (refused when exceeded). Nothing
  donor-specific is built in. Changing a template saves a new version (`budget_templates.version`) and sets
  the old one aside, kept for history and not usable. "Use" makes an ordinary draft budget (existing
  `Budgets::create` and `save`, so budget approval, control, transfers and reports apply unchanged)
  for a year and optionally a project, activity, fund, grant or cost centre: the total spread by share and
  evenly over the year's months (odd cents in the first month). Audited: `budget_template.created`,
  `.versioned`, `.applied`.
* **Database**: `2026_12_19_110000_create_budget_templates` (`budget_templates`, `budget_template_lines`;
  new tables only), rolled forward, back, forward on local PostgreSQL. **Tests**: 372 passed, 1 skipped
  (+2 `BudgetTemplatesTest`). PHPStan only the 3 old errors; Pint, prettier, `tsc` clean. Not checked in a
  browser.
* **Not built**: activities, outputs and geographic allocation inside a template, funding-period and
  eligible-expenditure rules, an administrative cost limit beyond the indirect ceiling, revision limits per
  donor, duplicating a template under a new name (a new version is the copy), donor-specific report layouts
  (the donor report stays one layout), uneven phasing over the year. The indirect ceiling is checked on the
  template only; later edits to the budget's lines are not held to it.

## Risks and unverified assumptions

* SQLite-only test runs do not prove concurrency (budget hard-stop, numbering, locks).
* Double counting with Projects avoided (user, 2026-12-13): Projects hands grants and funders
  (with the donor portal and funding marketplace), procurement and staff advances to Finance.
  They are off for every organization there (`PROJECTS_FINANCE_OWNED_MODULES`, default
  `grants,procurement,advances`; `App\Support\Modules::financeOwned`): pages refused, menu and
  settings hide them, tables and rows untouched, reversible by emptying the list. Existing
  Projects grant/advance data is not yet moved into Finance (to plan with Phase 4/7/8).
* Income recognition, restricted-fund release and withholding rates need an accountant's decision.

## Phase 11: Payroll merged into Finance (2026-12-19)

ADR-0045 reverses ADR-0010. Matrix row 17 is now **Done in Finance**: `PayrollPosting` posts the
totals-only journal in-process; tests `tests/Feature/Payroll/*` (engine, runs, lifecycle, events,
confidentiality: every Finance role is refused pay pages, payslips, PDFs, the payment export and
the payroll audit; locked-month approval refused; data export excludes `payroll_*`).
Old external `finance.payroll.*` event handlers and `PayrollEventsTest` were removed.
Verified: full suite, PHPStan (3 old errors), tsc, migration round trip on local PostgreSQL.
Not verified: a browser pass of the payroll pages, `npm run build`, concurrency on PostgreSQL.
