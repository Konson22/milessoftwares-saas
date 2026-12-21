# Codebase map for the E-CASS gaps

Written 2026-12-21 from reading the code. "Not inspected" means I did not open it yet; do not rely on it.

## Stack
- Laravel 13 / PHP 8.4, Inertia 3 + React + Tailwind, Pest 5. DomPDF (`barryvdh/laravel-dompdf`) for PDF, OpenSpout for xlsx.
- A **product app** at `{workspace}/finance` (port 8500). It has **no passwords or sessions of its own**:
  sign-in, MFA, sessions and password rules are in **central-app** (Fortify, `app/Modules/Identity`),
  reached through `miles/platform-client`. Finance mirrors platform users in `users`.
- Tenancy: `BelongsToTenant` on every model, fail closed. Permissions come from `platform/catalog.json` (version 1.15.0).
- Tests: `php artisan test` in `finance-app`, SQLite in-memory, `InteractsWithPlatform` (`actingAsMember(...)`). Baseline today: **419 passed, 3 skipped** (the brief says 418; the extra one is the uncommitted reports-schedules work in the tree).

## Layout
- `app/Finance/*` domain services (one class per concern): `Ledger` (posting), `JournalApprovals`, `BillApprovals`,
  `PaymentRequests`, `PaymentPolicy`, `ApprovalLevels`, `Delegations`, `Budgets`, `BudgetControl`, `BudgetTransfers`,
  `BudgetApprovals`, `Grants`, `Reports`, `Statements`, `Dashboards`, `Attachments`, `Audit`, `DataExport`,
  `FixedAssets`, `Advances`, `PettyCash`, `Reconciliation`, `Tax`, `Withholding`, `Periods`, `YearEnd`, `Payables`, `Receivables`.
- `app/Finance/Payroll/*` payroll: `Runs` (lifecycle), `Calculator`, `PayrollPosting` (journals), `Staff`, `Structure`.
- `app/Http/Controllers/*` thin controllers; `routes/web.php`; pages in `resources/js/pages`.
- `app/Support/PdfExport.php` (`ROW_LIMIT = 3000`), `XlsxExport.php`.
- 51 migrations in `database/migrations`.

## Data model (the parts the gaps touch)
- **Journals**: `Journal` + `JournalLine`. Lines carry one column per dimension kind: `cost_centre_id, project_id, activity_id, fund_id, grant_id`.
  Dimensions are rows of `DimensionValue(kind, code, name, parent_id, starts_on, ends_on, manager)`; `DimensionValue::KINDS` lists the kinds.
  Posted entries are append-only, corrected by reversal (`Ledger`).
- **Bills / payments**: `Bill`, `BillDraft`, `BillPayment`, `SupplierPayment`, `PaymentRequest` (prepared_by, reviewed_by, approved_by, multi-level via `ApprovalLevels`).
- **Budgets**: `Budget` (optionally one `cost_centre_id`), `BudgetLine` (account x period), `BudgetTransfer` (account/period moves inside one budget, approval + audit), `BudgetTemplate`.
- **Grants**: `Donor`, `Grant`, `GrantInstalment`, `GrantReceipt`, `GrantRecognition`; spending is read from journal lines tagged with the grant dimension.
- **Payroll**: `Employee` (one `cost_centre_id/project_id/grant_id`), `Payslip` (copies them), `PayrollRun`, `RunAdjustment`, `PayrollPayment`. Posting in `PayrollPosting::approved` groups pay by that single combination ("shortcut: one allocation per person").
- **Attachments**: `Attachment` polymorphic, subjects whitelisted in `Attachments::SUBJECTS`, 10 MB, local disk.
- **Audit**: `Audit` service writes `AuditEvent`; payroll has its own `PayrollAuditEvent`.
- **Approvals/permissions**: permissions in `platform/catalog.json`; segregation rules in `PaymentRequests::refusal`, `JournalApprovals`, `BillApprovals`; delegation in `Delegations` (payments and journals only).
- **Export**: `DataExport::build` (synchronous zip), `XlsxExport`, `PdfExport`.

## Findings that change the brief
1. **P1.5 is not a finance-app change.** Finance has no login. Password policy, lockout, sessions, recovery, MFA and sign-in alerts live in central-app,
   shared by every product. central-app already has `SecurityAlertType::NewSignIn`, `AuthenticationEvent`, `UserSession`, a `login` rate limiter and `Password::defaults()`.
2. **P1.3 is mostly built.** Nobody reviews/approves their own payment request, approves what they reviewed, or pays out what they prepared/reviewed/approved
   (`PaymentRequests::refusal`, "Not a setting, and owners are held to it"); same for manual journals and bills. Gaps: the case *below the approval limit*
   (preparer may pay, by design), direct payments and supplier payments outside requests, payroll run steps, and a setting + 3-user tests.
3. **P1.1** is exactly the "shortcut" comment in `PayrollPosting`; the migration `2026_12_20_110000` stores a single allocation on employee and payslip.
4. **5.4.12** already exists for account-to-account/period transfers inside a budget; what is missing is cost-centre to cost-centre.
5. **5.14.09** delegations exist for payments and journals (`Delegations::SCOPES`); bills are not a scope.
6. **Attachments** already exist; the whitelist `Attachments::SUBJECTS` needs checking against the list in 5.13.07/10/12 (not yet done).
7. **Grant-side** (donor layouts, eligibility) is greenfield apart from `UnsupportedSpending` (an "unsupported spend" concept already exists; to be read before building 5.3.12).

## Where each gap goes
| Gap | Where | Exists? |
|---|---|---|
| P1.1 split staff costs | new `payroll_allocations`; `PayrollPosting`, `Runs::prepare/approve`, `Grants` report | single allocation only |
| P1.2 donor layouts | new `Finance/DonorLayouts`, tables, controller, xlsx/pdf via `XlsxExport`/`PdfExport` | no |
| P1.3 SoD | `PaymentRequests`, `JournalApprovals`, `BillApprovals`, `Payroll\Runs`, `Workspace` setting | mostly |
| P1.4 demo data | new artisan command | no |
| P1.5 security | **central-app** | partial (alerts, rate limit) |
| Cash basis | `Statements`, `Reports` (budget vs actual) | no |
| Eligibility 5.3.12 | new; touches `Ledger`/`PostEvent` hooks, `UnsupportedSpending` | partial concept |
| Bill delegation | `Delegations::SCOPES`, `BillApprovals` | payments/journals only |
| Duplicate detection | `Payables`/`BillController` (a duplicate *reference* check shipped in de5351eb) | reference only |
| More attachments | `Attachments::SUBJECTS` | to check |
| Scheduled payment runs | new, on `PaymentRequests` | no |
| Cost-centre budget transfer | `BudgetTransfers`, `BudgetControl` | account/period only |
| New dimensions | `DimensionValue::KINDS` + `journal_lines` columns + report filters | 5 kinds |
| PDF limit/logo | `PdfExport` | limit 3000, no logo (not inspected: logo source) |
| Exit package | `DataExport`, queue | synchronous, no payroll (payroll is in its own tables here) |
| Responsive | `resources/js` | not inspected |
