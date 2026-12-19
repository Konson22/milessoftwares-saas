# ADR-0045: Payroll is part of Finance again

- Status: Accepted (2026-12-19), built, not deployed
- Supersedes: [ADR-0010](0010-payroll-own-application.md) (Payroll as its own application)
- Code: `finance-app` (`App\Finance\Payroll`, `App\Http\Controllers\Payroll`, `payroll_*` tables, pages under `payroll/`)

## Context

ADR-0010 made payroll standalone. `payroll-app` was never deployed and held no data. The
product owner asked to bring it into Finance (2026-12-19): one product, one login, and the
payroll journal posts to the books in the same transaction instead of through an outbox.

## Decision

- The payroll engine, models and screens move into `finance-app`. Tables are `payroll_*`
  (additive migration `2026_12_19_120000_create_payroll_tables`; triggers and the one-run-per-month
  index are PostgreSQL only). No data is migrated: payroll-app was never deployed.
- Payroll is a plan feature, `finance.payroll` (routes under `/payroll`, 404 without it).
- Pay stays confidential. Permissions are `finance.payroll.*`; **no Finance role holds any**. The
  payroll audit trail is its own append-only table behind `finance.payroll.audit.view`, not
  `audit_events`. The data export leaves `payroll_*` out.
- Approval posts one totals-only journal (never one person's pay) inside the approval transaction
  through `PayrollPosting`. A locked month refuses the approval and nothing is saved.
- HR events `payroll.employee.joined/left` and `payroll.timesheet.submitted` are accepted by
  Finance's event endpoint (`/finance/events`); HR's `PLATFORM_PAYROLL_EVENTS_URL` points there.
- Preparer, reviewer and approver of a run must differ (enforced per run, so the catalog's
  role-level pairs for payroll are warn-only).

## Left for later

- Delete `payroll-app` and retire Central's `payroll` product (needs the owner's go-ahead).
- Publish catalog 1.15.0 to Central; add `finance.payroll` to plans.
- Link `payroll_employees` to `StaffMember`; allocate staff cost to project/grant dimensions.
- Money fields in the payroll screens assume two decimals (the server is currency-aware).
