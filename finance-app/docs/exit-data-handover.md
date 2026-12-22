# Exit and data handover (RFQ 6.4.06-08)

How an organization takes its books out of Miles Finance, completely and verifiably, at the end of
a contract or at any time. The export is part of the product: no support ticket and no fee.

## Who can ask, and how

- Members with the permission **Export all data** (`finance.data.export`). Nobody else sees the page.
- **Export all data** > *Prepare in the background* (or *Exports* > *Prepare complete export*).
  Large organizations should use the background option: it is built after the page returns and does
  not hold up the browser. *Download export* is the immediate version for small books.
- At most three requests per hour per member.
- The export is listed under **Exports**, for the person who asked only, with its size and SHA-256.
  It is **kept for 7 days**, then removed (the request stays in the audit trail).
- Large PDF reports (more than 3,000 rows) use the same mechanism and arrive as a zip of numbered PDF
  parts; nothing is dropped up to 50,000 rows, above which the last part says so and Excel has every row.

## What the zip holds

| Path | Content |
|---|---|
| `README.txt` | A short description of the layout. |
| `manifest.json` | Format version, organization id, time, and for every table its file, row count and SHA-256; for every document its file, size and SHA-256. |
| `data/<table>.csv` | One file per record type: chart of accounts, journals and journal lines, fiscal years and periods, suppliers, bills, supplier payments, invoices and receipts, bank statements and matches, budgets, grants and donors, fixed assets and depreciation, petty cash, advances, approvals, dimensions, tax codes and returns, the audit trail, and the rest. First row = column names. |
| `documents/<id>-<name>` | Every supporting document attached to any record, as uploaded. |

Conventions: UTF-8, comma separated, quoted where needed; dates ISO (`2026-10-05`); amounts are
**integers in minor units** (12345 is 123.45 in a two-decimal currency); identifiers are UUIDs, so rows
join by `*_id` columns (for example `journal_lines.journal_id` to `journals.id`, `journal_lines.account_id`
to `accounts.id`, dimension columns to `dimension_values.id`).

**Not included:** passwords and platform credentials (Finance holds none: sign-in is through Miles
Central) and platform internals. The **payroll** (`payroll_*` tables) is in the package only when the person who
requested the export may see everyone's pay (`finance.payroll.pay.view`, organization-wide); otherwise ask a payroll administrator (payroll documents are left out the same way).

## Checking the copy

1. Compare the file's SHA-256 shown on **Exports** with `sha256sum <file>`.
2. For each entry in `manifest.json`, compare the row count with the number of CSV lines minus one, and
   the checksum with `sha256sum data/<table>.csv`.
3. Spot-check totals: the sum of `debit_minor` equals the sum of `credit_minor` over `journal_lines`; the
   trial balance printed from Finance on the day of the export matches the balances computed from the CSV.

Journals are append-only: a correction is a reversing journal, so the files carry the full history and
reproduce every report the system produced.

## Moving to another system

1. Export and verify as above while the subscription is active.
2. Import `accounts`, `fiscal_years`/`fiscal_periods`, opening balances (the closing balances of the last
   closed year, from `journal_lines`), then open items (unpaid `bills`, `invoices`) and, if wanted, the
   full journal history. The export is the complete history; the new system decides how much to load.
3. Keep the zip and its manifest as the archive of record. Finance keeps it for 7 days only.

## After exit

- The organization asks the platform administrator to close the account. Finance data is retained for the
  period in the service agreement, then deleted. Deletion is requested in writing by the organization owner;
  the same export should be taken first.
- Audit records of export requests, readiness and download (`export.requested`, `export.ready`,
  `export.downloaded`) are part of the audit trail and appear in the export itself.

## For operators

- The export is built in the web process after the response (`ExportJobs`), so no queue worker is
  required. Tune with `FINANCE_PDF_ROW_LIMIT` and `FINANCE_PDF_PART_ROWS`; set `FINANCE_EXPORTS_INLINE=true`
  to build during the request.
- `php artisan finance:purge-exports` (scheduled daily at 03:00) removes exports after their 7 days.
- An export that fails shows *Failed* with the reason on the Exports page and in the audit trail; the
  member can ask again.
- Restore from a backup is a separate procedure: see `docs/ops/backup-and-restore.md`.
