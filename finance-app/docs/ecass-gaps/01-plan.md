# Plan (draft, awaiting answers on the questions at the end)

Branch `feature/ecass-gaps`, cut from `release/2026-12-19`. The tree already holds someone's uncommitted
reports-schedules work (`Statements.php`, `ReportController.php`, `ReportsTest.php`, `navigation.ts`, `routes/web.php`, `reports/schedules.tsx`)
plus assets-app and central-app edits. **My commits stage only my own files** and never include those.

Every migration is additive (new tables/nullable columns) with a working `down()`; nothing existing is dropped or rewritten.

## Priority 1
**P1.1 Split staff costs (5.9.10)**
- New table `payroll_allocations` (employee, cost_centre, project, grant, location, percent basis points, effective_from/to). Validation: active lines total 10000 bp on every date.
- `PayrollPosting::approved`: split `earnings` and `employer contributions` per slip by allocation, using largest-remainder rounding so minor units sum exactly. Journal stays one balanced entry, grouped, no names.
- `Runs::prepare`: refuse when any active employee's allocations do not total 100% (employees with *no* lines keep today's behaviour only if the old single allocation is set; otherwise refuse, per the brief). Migration backfills one 100% line from the existing single allocation.
- Grant report: staff cost per grant comes from journal lines tagged with the grant, so it works once lines are tagged.
- **Deviation to confirm:** employee deductions (PAYE, social security, other) are liabilities, not costs. I would keep them untagged and only split the cost lines. Tagging liability lines by cost centre adds nothing for budgets or grants.
- Files: migration, `PayrollAllocation` model, `Payroll/Staff`, `Runs`, `PayrollPosting`, employee page, tests.

**P1.2 Donor layouts (5.3.09)**: tables `donor_layouts`, `donor_layout_rows` (category, account ids, budget line refs); service computes budget / period / cumulative / variance / % spent in grant and reporting currency; xlsx and pdf export; seed EU-style and USAID-style layouts. Risk: currency conversion method must be named on the report.

**P1.3 Segregation of duties (5.14.05/18)**: a `workspaces` setting `strict_segregation` (default on). The unconditional rules stay. The setting extends them to the cases that are open today: a request below the approval limit paid by its preparer, direct supplier payments, payroll prepare/approve/pay by one person. Three-user tests. See question 2.

**P1.4 Demo dataset (5.5.11, 5.9.06, 5.15.08)**: `php artisan finance:demo-ecass` (refuses in production unless `--force`), seeds through the real services so the books balance. Tax and payroll bands labelled "set by E-CASS".

**P1.5 Security (6.2.04, 6.2.06-08)**: lives in **central-app**, affects every product and every tenant. Needs your decision (question 1). Finance can only show a link.

## Priority 2 and 3
Taken in the order in the brief after Priority 1. Where a feature already exists (bill delegation partly, attachments, budget transfers) the work is the delta only. Each gets a migration only where a column or table is genuinely needed.

## Not planned until asked
Priority 3 (purchase orders, asset movement log), load test and ops docs are written last; the ops docs describe the Hostinger VPS from the brief and from repo deploy files, and anything I cannot confirm from the repo is marked as an assumption.

## Risks
- The full suite takes ~2 minutes; run per commit.
- Changing posting logic (P1.1) touches payroll journals. Existing posted journals are never rewritten; only new runs use allocation lines.
- 5.14 "block on" a rule that is already unconditional: a setting that can switch it *off* would weaken today's control.

## Questions
1. P1.5: do the work in central-app (shared by all products), or only document it?
2. P1.3: setting only extends the rules (recommended), or can it switch the existing ones off?
3. Branch: OK to commit on `feature/ecass-gaps` with only my files, leaving the other uncommitted changes alone?
