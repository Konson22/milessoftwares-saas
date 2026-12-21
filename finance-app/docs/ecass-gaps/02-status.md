# Status

Baseline 419 passed / 3 skipped. Now 430 passed / 4 skipped (the new skip is Postgres-only). Questions answered 2026-12-21: P1.5 in central-app; P1.3 setting only extends the rules; P1.1 splits cost lines only.

| Gap | Status | Commit | Tests | Demo |
|---|---|---|---|---|
| P1.1 split staff costs (5.9.10) | **Partial**: all but the location column (no location dimension until the dimensions gap). Grant donor report needs no change; tested. New setting `workspaces.payroll_require_allocation` (refuses runs while anyone is unallocated) has no settings-page toggle yet, only the column and enforcement | see git log `5.9.10` | `tests/Feature/Payroll/PayrollAllocationsTest.php` (12, +1 Postgres-only skipped) | Open a person in Payroll, "Pay is charged to": add two lines (Clinic 60%, EU grant 40%), Save. Prepare and approve the month: the journal has debit lines for Salaries and Employer contributions tagged 60/40, one balanced entry with no names. Open the grant's donor report: Salaries shows the 40%. Set 60/30 and Save: refused. |
| 5.1.14 supporting schedules | Committed (was uncommitted work in the tree; ReportsTest 14 passed). NOT deployed: needs your go-ahead | see git log `5.1.14` | `ReportsTest` | Reports > Schedules |  |
| P1.2 donor layouts | not started | | | |
| P1.3 segregation | not started | | | |
| P1.4 demo dataset | not started | | | |
| P1.5 security | not started (central-app) | | | |
| Priority 2 and 3, ops docs | not started | | | |

Deviation recorded for P1.1: the brief says reject a run if any active employee's allocations do not total 100%. People with *no* allocation lines stay untagged (an existing, tested behaviour: "leaves the rest untagged"); people with lines that do not total 100% are rejected. Say the word if you want zero-line people rejected too.
