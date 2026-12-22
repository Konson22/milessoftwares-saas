# E-CASS compliance status report (evidence-based)

Prepared 2026-12-21 from the repository only. No code was changed. Every statement below comes from the code, the tests I ran, or a file I quote. Where the repository cannot show something, it says "Not shown in repo".

**How to read the codes.** The "New code" column is the status the item **will have once branch `feature/ecass-gaps` is released**. None of the 1.16.0 work is merged or released today (see Section A). Until it is released, the matrix must keep the "Old status" for every row whose "Where it stands" is "Branch only". I used **C** only where the feature is built, tested and wired into the UI. Nobody has opened these screens in a browser, so none of the UI is verified visually.

---

## Section A: Build summary

| Item | Value |
|---|---|
| Version in code | **1.16.0** in `platform/catalog.json` since 2026-12-22 (bumped when two purchase-order permissions were added); the CHANGELOG section is "1.16.0 (unreleased, branch feature/ecass-gaps)". Last release known from the repo: 1.15.0. |
| Latest tagged release | **None.** The repository has no git tags. |
| Version deployed in production | **Not shown in repo.** Facts from the repo: release branch `release/2026-12-20-finance` (b00aff7c) carries catalog 1.15.0 and holds equivalents of the three pre-1.16.0 commits; `release/2026-12-16-batch2` carries 1.14.0. Whether either is live cannot be confirmed from the code. |
| Branch / last commit | `feature/ecass-gaps`, `ae71ba3e`, Mon 21 Dec 2026 22:22 +02:00 |
| Relationship to `main` | **Not merged.** `main` last moved on 15 Oct 2026 (`bff955fc`); the branch is 276 commits ahead of it. `release/2026-12-20-finance` is not an ancestor of the branch, and the branch is not in it: the 1.16.0 commits are on no release branch. |
| Test results | **470 passed, 0 failed, 4 skipped** (updated 2026-12-22; the final count is in the commit message of the rates commit). Command: `php artisan test` in `finance-app`, run 2026-12-21 on the HEAD above (SQLite in memory). The 4 skipped tests are PostgreSQL-only database-trigger tests. They were not run on PostgreSQL. |
| Related repo | Sign-in policy work is in `central-app` (commit `e8169473`, same branch). Its suite last ran at 983 passed, 1 skipped. I did not re-run it for this report. |

**Added since 1.15.0 (all on `feature/ecass-gaps`, none released):**
- Percentage split of staff costs across cost centre / project / grant lines (5.9.10), with an optional "require allocation" rule.
- Strict separation-of-duties setting for payments and payroll payout (5.14.05, 5.14.18).
- Demo dataset command `finance:demo-ecass` for an NGO in South Sudan.
- Donor report layouts per grant, with Excel and PDF export (5.3.09).
- Per-organization sign-in security policy in Central: password rules, expiry, history, lockout, inactivity timeout, second factor on recovery, owner alerts (6.2.04, 6.2.06-08).
- Duplicate supplier payment warning when the reference is blank (5.14.16).
- Cash-basis profit and loss (5.1.07).
- Supporting schedules behind the statements, with Excel export (5.1.14).
- Donor eligibility rules per grant, shown on the grant report (5.3.12).
- Delegated approval of supplier bills (5.14.09).
- Documents on supplier payments, grants, budgets, bank reconciliations and payroll runs (5.13.07, .10, .12).
- Scheduled payment runs and daily job `finance:payment-runs` (5.5.10).
- Budget transfers between two budgets (cost centres) (5.4.12).
- Department, location and output dimensions (5.2.03, 5.2.07, 5.3.06, 5.11.12, 5.16.05-06).
- PDF reports without the 3,000-row cut (long reports arrive as a zip of PDF parts), with logo and header (5.12.22).
- Background complete export, an Exports page and `docs/exit-data-handover.md` (6.4.06-08); command `finance:purge-exports`.
- Narrow screens: two-column form grids stack to one column (6.1.04).
- Operations documents in `docs/ops/` and a k6 load-test script.

---

## Section B: Item-by-item

Test files are in `finance-app/tests/Feature/`. "Branch only" means committed on `feature/ecass-gaps`, not in any release branch.

| RFQ item | Old status | New code | Where it stands | Response text for the matrix | Evidence | Remaining limitation |
|---|---|---|---|---|---|---|
| 5.1.07 Accrual and cash-basis reporting | Partial | P | Branch only | The system reports on an accrual basis. The profit and loss statement can also be run on a cash basis, counting money in and out on its date and apportioning invoices and bills by payments in the period. | `app/Finance/CashBasis.php`; `ReportController::profitAndLoss` (`?basis=cash`); `ReportsTest` (3 cash-basis tests) | Cash basis applies to the profit and loss only; balance sheet and cash flow stay accrual. Not available together with a dimension filter. Credit-note apportionment is untested. |
| 5.1.14 Notes and supporting schedules | Partial | P | Branch only | Account-level supporting schedules sit behind each balance sheet and income and expenditure line, for any period, and export to Excel. | `Statements.php`; `reports/schedules.tsx`; `ReportsTest` (schedules test, line 340) | Schedules are account breakdowns. Free-text explanatory notes to the statements are not built. |
| 5.2.03 Organisation and department | Partial | C | Branch only | Departments are a dimension of their own. Entries, bills and reversals carry a department, accounts can require one, and reports can be split by department. | `DimensionValue::DEPARTMENT`; migration `2026_12_21_160000`; `DimensionsTest` ("department, location and output") ; `ReportController` P&L `by` kind | Must be switched on per organization. The new demo dataset does not use departments. |
| 5.2.07 Geographic location and field office | Configurable | C | Branch only | Locations (such as field offices) are a dimension of their own and are carried on entries and bills. Reports can be split by location. | Same as 5.2.03 | Same as 5.2.03. Until released, field offices work only as cost centres. |
| 5.2.11 Direct and indirect expenditure | Configurable | C | Released (budget templates, 1.15.0 code); Branch only (account flag and report) | Each expense account can be marked direct or indirect. A report splits spending for any period into direct, indirect and not classified, with the indirect share, and exports to Excel. Donor budget templates also flag indirect lines and enforce an indirect-cost ceiling. | `Finance/BudgetTemplates.php`; `ReportController::directIndirect`; `accounts.cost_nature`; `BudgetTemplatesTest`; `ReportsTest` | An account is wholly direct or wholly indirect (no split of one account). Nothing is classified until the organization does it. Not checked in a browser. |
| 5.3.06 Budget by activity, output, location, category | Partial | P | Branch only | A budget can be scoped to one cost centre, project, activity, output or location value, and donor templates budget by category. | `budgets.cost_centre_id` scope; `Budgets::create(... $scope)`; `BudgetTemplates`; `DimensionsTest` | One dimension value per budget. No budget grid across several dimensions at once. Output and location budgets are not covered by their own test. |
| 5.3.09 Donor-specific financial reports | Partial | C | Branch only | Each grant can be reported in the donor's own budget categories, showing budget, period, cumulative, variance and percent spent, in the grant currency and the books' currency, with Excel and PDF export. | `Finance/DonorLayouts.php`; `DonorLayoutsTest` (5 tests) | Starter layouts are "EU-style" and "USAID-style" and must be checked and edited per donor. They are not official donor formats. |
| 5.3.12 Ineligible, unsupported or misallocated spend | Partial | P | Branch only | Each grant can carry eligibility rules: accounts the donor does not fund, a ceiling on one line, and a document required above an amount. The grant report lists spending that breaks a rule or falls outside the grant period. | `Finance/GrantEligibility.php`; `GrantEligibilityController`; `GrantsTest` (2 tests) | A grant can refuse hand-made journal lines that break the rules (off by default); bills, payments and other apps' entries are only flagged, as is the document rule. Only three rule types. |
| 5.4.12 Budget reallocation and transfer controls | Partial | C | Branch only | A budget transfer can move funds between expense accounts and months, or from one cost centre's budget to another's in the same year. Each needs a reason and a different approver, and is audited. | `Finance/BudgetTransfers.php`; migration `2026_12_21_150000`; `BudgetVersionsTest` (transfer tests at lines 148, 212, 246) | None found. |
| 5.5.10 Payment scheduling and due dates | Partial | P | Branch only | Payment runs can be scheduled for a day. On that day one payment request per supplier is raised for the bills due, and it goes through normal review and approval. | `Finance/PaymentRuns.php`; command `finance:payment-runs`; `PaymentRunsTest` (4) | Bills in the books' currency only. Needs the server scheduler running (not shown in repo). Not checked in a browser. |
| 5.5.11 Withholding tax and statutory deductions | Partial | CF | Released (1.15.0 code; deployment not shown) | Withholding tax rates are set up by the organization with effective dates, applied to supplier payments, reported, and cleared when the authority is paid. The rates are entered by the organization. | `Finance/Withholding.php`; `WithholdingTest`; demo rates in `SeedEcassDemo.php` | No South Sudan rates are built in. Demo rates are placeholders labelled "set by E-CASS". |
| 5.5.15 Procurement and purchase order link | Partial | P | Released (Procurement link, 1.15.0 code); Branch only (orders raised in Finance) | Orders from Miles Procurement arrive in Finance as commitments against budgets and follow amendments. Orders can also be raised in Finance and matched to bills, two-way or three-way. | `PurchaseOrderCommitment`; `PurchaseOrderCommitmentsTest` (4); `RaisedOrdersTest` (5) | Procurement orders need Miles Procurement and are read only in Finance. Finance orders are basic (see 5.13.05). |
| 5.7.12 Field office cash management | Configurable | CF | Released (1.15.0 code; deployment not shown) | Each field office can hold its own petty cash fund with an imprest limit, with advances and replenishments approved by someone else. | `Finance/PettyCash.php`; `PettyCashTest` | The fund is tied to an office by how the organization names and tags it; no separate field-office cash screen. |
| 5.7.15 Automated bank reconciliation | Partial | P | Released (1.15.0 code; deployment not shown) | Bank statements are imported from CSV or Excel. The system suggests and automatically matches single candidates, applies posting rules, matches groups of lines together, and reconciles to the books. | `Finance/Reconciliation.php`; `ReconciliationTest`; `ReconciliationGroupsTest` | No live bank feeds. Statements are uploaded files. |
| 5.9.06 Statutory payroll deductions and tax | Configurable | CF | Released (1.15.0 code); rate confirmation Branch only | Payroll applies income tax bands and statutory deductions from rules the organization sets, with a South Sudan starter set. A rule set is marked confirmed with its source, and runs warn while it is not. | `Finance/Payroll/Presets.php`; `Models/StatutoryRule.php`; `PayrollCalculatorTest`; `PayrollRatesConfirmationTest` | The starter rates have not been checked against current law by us. The organization must confirm them. |
| 5.9.07 Pension and statutory contributions | Partial | P | Released (1.15.0 code); rate confirmation Branch only | Employee and employer social security contributions are calculated from set rates, with an optional cap, and posted to the payroll journal. Each rate set records who confirmed it against the law, when and from what source. | `Presets.php`; `PayrollCalculatorTest`; `PayrollRatesConfirmationTest` | Rates are a starter set until the organization confirms them. No remittance schedule or fund-specific return. |
| 5.9.10 Staff cost allocation (percentage splits) | Partial | C | Branch only | A person's pay can be charged to several cost centre, project and grant lines by percentage from a date. The payroll journal splits by those shares, adds up exactly and is not changed by later edits. | `Finance/Payroll/Runs.php`; `PayrollAllocationsTest` (13 tests) | Cost lines only: no location on allocations. People with no allocation stay untagged unless "require allocation" is turned on (no settings screen for that switch). |
| 5.10.14 Asset movement and maintenance history | TPI | C | Branch only (updated 2026-12-22) | Each fixed asset keeps a history of moves (location, custodian, cost centre, project, grant), impairments and revaluations, and a log of maintenance jobs with date, who did it, cost and next service due. | `FixedAssets::transfer`; `Finance/AssetLog.php`; `Models/AssetEvent.php`; `FixedAssetsTest` (log test) | A page lists services due or overdue; no e-mail reminders. Full asset management stays in Miles Assets. |
| 5.10.15 Physical verification records | TPI | C | Branch only (updated 2026-12-22) | Physical verifications are recorded on the asset with the date, who checked, the result (found, damaged, found elsewhere, not found) and where it was found. Entries cannot be changed. | `Finance/AssetLog.php`; `FixedAssetsTest` (log test) | An exception list of unverified assets exists; no count-sheet import. |
| 5.11.12 Outstanding advances by employee, project, location and age | Partial | P | Released (1.15.0 code); dimensions Branch only | Outstanding staff advances are listed by employee with ageing buckets (not due, 1-30, 31-60, 61-90, over 90 days). Overdue advances are mailed weekly. | `Finance/Advances.php` (`ageing`); `AdvancesTest` | The advance is not tagged by project or location, so no report by project or location. |
| 5.12.22 Export to Excel and PDF | Partial | P | Branch only | Reports export to Excel and PDF. PDFs carry the organization logo and name; long reports arrive as a zip of numbered PDF parts, kept for seven days. | `app/Support/PdfExport.php`; `Finance/ExportJobs.php`; `ExportJobsTest` (3) | Cut at 50,000 rows (the last part says so). Logo fetch was never tested with a real logo (only a stand-in image). Large PDFs are slow: see Section C. |
| 5.13.01 Supporting documents on every transaction | Partial | P | Branch only | Documents can be attached to journals, bills, invoices, payment requests, supplier payments, grants, budgets, bank reconciliations, payroll runs, petty cash vouchers, staff advances and customer receipts. They are stored privately with a checksum. | `Finance/Attachments.php` (`SUBJECTS`); `AttachmentsTest` (6) | Not on every record type: payroll payments, transfers between accounts and journals posted by other apps have no place for documents. |
| 5.13.05 Purchase orders | Partial | P | Branch only (updated 2026-12-22) | Purchase orders can be raised in Finance with lines (quantity and unit price), approved by a second person, held against the budget, receipted line by line, printed as a PDF and matched to supplier bills. Orders from Miles Procurement also show with their remaining balance. | `Finance/PurchaseOrders.php`; `RaisedOrderController`; `RaisedOrdersTest` (5); `PurchaseOrderCommitmentsTest` | One expense account per order (not per line); books currency only; an approved order cannot be edited. |
| 5.13.06 Contracts and agreements | Partial | P | Branch only | Contract and agreement files can be attached to bills, grants and budgets as supporting documents and marked as contracts; a register lists them by type. | `Attachments.php`; `AttachmentsTest` | A register of files by type only: no parties, dates or renewal reminders. |
| 5.13.07 Bank statements (attached to the reconciliation) | Partial | C | Branch only | The bank statement file can be attached directly to a bank reconciliation. | `Attachments.php` (`bank-statements`); `AttachmentsTest` | None found. |
| 5.13.08 Delivery notes | Partial | P | Released (1.15.0 code; deployment not shown) | Delivery notes can be attached to bills as supporting documents. | `Attachments.php` (`bills`) | Documents can be typed "delivery note" and listed in the register; no delivery-note record and no three-way match. |
| 5.13.10 Payroll schedules (attached to the payroll journal) | Partial | C | Branch only | Documents can be attached to a payroll run, visible only to people who may see pay. | `Attachments.php` (`payroll-runs`); `AttachmentsTest` | The payment-instruction export is not attached automatically. |
| 5.13.12 Donor approvals and budget revisions | Partial | C | Branch only | Donor approvals can be attached directly to a grant, and budget revision approvals to the budget. | `Attachments.php` (`grants`, `budgets`); `AttachmentsTest` | None found. |
| 5.14.05 Segregation of duties | Partial | C | Branch only | With strict separation switched on, whoever prepared or approved a payment or a payroll cannot also pay it out. The setting is audited and needs a specific permission. | `Finance/PaymentPolicy.php`; `StrictSegregationTest` (4 tests); `ApprovalRulesController` | Off for organizations that already existed; on for new ones. Covers payments and payroll payout, not every workflow. |
| 5.14.09 Approval delegation (bills) | Partial | C | Branch only | An approver who is away can hand supplier bill approval to a colleague for set dates and up to an amount. Delegates cannot approve their own bills and every use is recorded. | `Finance/Delegations.php`; `BillApprovals.php`; `DelegationsTest` (2 bill tests) | None found. |
| 5.14.16 Duplicate payments and invoices | Partial | C | Branch only | A supplier payment with no reference, for the same supplier and amount within seven days of another payment or open request, is stopped until the preparer confirms it is not a duplicate. | `PaymentRequests::possibleDuplicates`; `DuplicatePaymentTest` (4) | Only blank-reference supplier payments. A matching-reference check was released separately in 1.15.0 (commit `de5351eb`), not re-tested here. |
| 5.14.18 No self-initiation, approval and authorisation | Partial | C | Branch only | With strict separation on, one person cannot prepare, approve and pay the same payment or payroll. | `StrictSegregationTest`; `PaymentPolicy.php` | As 5.14.05. |
| 5.15.02 IFRS | Subject to review | P | Not started (no review on file) | The system keeps double-entry books with balanced, append-only journals and produces the standard statements. Whether the reports meet IFRS is for the organization's accountant to confirm. | `Finance/Ledger.php`; `Statements.php`; no review document in repo | No independent accounting review is on file. Compliance is not demonstrated. |
| 5.15.03 IAS | Subject to review | P | Not started (no review on file) | As above: the books follow double entry and the statements are standard. Compliance with specific IAS standards is for the organization's accountant to confirm. | Same as 5.15.02 | Same as 5.15.02. Depreciation, impairment and revaluation exist (`FixedAssets.php`). |
| 5.15.08 South Sudan statutory requirements | Configurable | CF | Branch only (demo); Released (1.15.0 code; deployment not shown) for payroll presets | Currency, tax codes, withholding rates and payroll statutory rules are set up by the organization. A demo dataset for a South Sudan NGO shows them in use. | `SeedEcassDemo.php`; `EcassDemoTest`; `Payroll/Presets.php` | All rates are placeholders to be confirmed locally. No built-in South Sudan filings. |
| 5.15.09 Professional accounting review | Subject to review | P | Not started | A professional accounting review is performed by the customer's accountant. The system provides the audit trail, locked periods and exports an accountant needs. | `AuditTrailTest`; `PeriodsTest`; no review record | The software cannot provide a review. None has been done. |
| 5.16.05 Multiple departments | Configurable | CF | Branch only | An organization can set up as many departments as it needs, switch them on, and report by department. | Same as 5.2.03; `DimensionsTest` | As 5.2.03. |
| 5.16.06 Multiple field offices | Configurable | CF | Branch only | An organization can set up as many locations or field offices as it needs, switch them on, and report by location. | Same as 5.2.07 | As 5.2.07. |
| 6.1.04 Responsive on desktop, laptop and tablet | To be demonstrated | P | Branch only | The interface uses a responsive layout. Two-column forms stack to one column on narrow screens and wide tables scroll sideways. | `resources/js/components/lines-editor.tsx` and 5 pages (commit `5fac3d8d`) | No browser check at tablet or phone width. No automated test. |
| 6.1.05 Secure remote access | To be demonstrated | P | Released (deployment not shown) | Finance is reached over HTTPS only. Sign-in goes through Miles Central, which supports a second factor. | `docs/ops/hosting-architecture.md`; `ops/nginx/`; Central Fortify 2FA | No VPN or IP allow-list. TLS on the live site is not shown in the repo. |
| 6.1.06 Scalable hosting capacity | To be demonstrated | P | Branch only (docs) | The service runs on a single VPS sized for tens of organizations, and can be resized. A load-test script for 20 concurrent users is provided. | `docs/ops/hosting-architecture.md`; `docs/ops/load-test/finance.js`; `ops/load/platform.js` | **No load test has been run.** No capacity result exists. |
| 6.1.07 Documented hosting architecture | Partial | P | Branch only | Hosting architecture is documented: provider, region, components, request path, tenancy, deployment and scaling path. | `docs/ops/hosting-architecture.md`; `docs/architecture.md` | Items marked "verify" in the document were not checked against the live server. |
| 6.2.02 Encryption at rest | Partial | P | Branch only (docs) | Sign-in secrets and secret fields are encrypted by the application, and backups are encrypted with GPG before upload. | `docs/ops/encryption-at-rest.md`; `ops/backup/backup.sh` (`BACKUP_GPG_RECIPIENT` required in production) | Disk and database volume encryption is **not shown** and not claimed. `SESSION_ENCRYPT` defaults to false in code. |
| 6.2.04 Strong password policies | To be demonstrated | C | Branch only (central-app) | Each organization sets password length, character rules, expiry and reuse history for its members. In production the platform default is 12 characters with mixed case, letters, numbers, symbols and a breach check. | `central-app` `SecurityPolicy.php`, `PolicyPassword`; `AppServiceProvider.php:57`; `SecurityPolicyTest` (10) | Organization rules default to off and the owner turns them on. Lives in Central, not Finance. |
| 6.2.06 Session management and automatic logout | To be demonstrated | C | Branch only (central-app) | Organizations can set an inactivity timeout, and the owner can end a member's sessions. Sessions otherwise last 120 minutes by default. | `EnforceSessionState`; `MemberAccountController::revokeSessions`; `SecurityPolicyTest`; `finance-app/config/session.php:35` | Inactivity timeout is off until set. |
| 6.2.07 Secure account recovery | To be demonstrated | C | Branch only (central-app) | Organizations can require a second factor before a password can be reset. | `Actions/Fortify/ResetUserPassword.php`; `SecurityPolicyTest` | Off by default. No admin-led MFA reset. |
| 6.2.08 Suspicious login monitoring | To be demonstrated | P | Branch only (central-app) | Repeated failed sign-ins lock the account for a set time, and the organization owner is alerted. | `LoginLockout`; `OwnerSecurityAlerts`; `SecurityPolicyTest` | Lockout is off until configured. Alerts go to the owner only, with no in-app inbox. No location or device analysis. |
| 6.2.09 Protection against unauthorised access | Partial | P | Released (1.15.0 code; deployment not shown) | Access is by permission, data is separated per organization, sensitive actions need a second person, and every action is audited. | `BelongsToTenant`; `PlatformAccessTest`; `AuditTrailTest`; `PayrollConfidentialityTest` | No penetration test or independent security assessment in repo. |
| 6.2.10 Incident response procedure | Partial | P | Branch only (docs) | A documented incident response procedure covers severity levels, containment, evidence, notification and review. | `docs/ops/incident-response.md`; `docs/runbooks/incidents.md` | Contacts are blank. Never exercised. |
| 6.3.03 Secure backup storage | Partial | P | Released scripts; deployment not shown | Backups run nightly, are encrypted with GPG, checksummed and can be uploaded off-site. | `ops/backup/backup.sh`; `ops/systemd/miles-backup.timer` (02:15 UTC); `docs/runbooks/backup-restore.md` | That an off-site bucket is configured on the live server is not shown. Finance database is covered by the same dump of the platform database only if configured. |
| 6.3.05 Documented restoration procedure | To be demonstrated | C | Released (runbook); docs Branch only | A step-by-step restoration procedure exists, including a restore drill and checks of balances and the audit trail. | `docs/runbooks/backup-restore.md`; `ops/backup/restore.sh`; `docs/ops/backup-and-restore.md` (aligned 2026-12-22) | Untested for Finance in practice. That the Finance database has its own backup job is not shown. |
| 6.3.06 Disaster recovery arrangements | To be demonstrated | P | Branch only (docs) | Disaster recovery steps are documented for loss of the server, a bad deployment, compromise or provider failure. | `docs/ops/business-continuity.md` | Not rehearsed. Single server. |
| 6.3.09 Evidence of restore testing | To be demonstrated | P | Branch only (updated 2026-12-22) | A restore test report template is provided, and a backup and restore with the system's own script was run and recorded on 2026-12-21 (encrypted dump, checksum check, restore, identical record counts, debits equal credits). | `docs/ops/restore-drill-2026-12-21.md`; `docs/ops/backup-and-restore.md` | The drill was on a developer machine with development data, not production: it is no evidence of the 8-hour RTO or 24-hour RPO. The go-live sign-off in `docs/production-checklist.md` is blank. |
| 6.3.10 Business continuity | Partial | P | Branch only (docs) | A business continuity plan lists single points of failure, scenarios, a manual fallback and a communication plan. | `docs/ops/business-continuity.md` | Not tested. |
| 6.4.06 Complete data export | Partial | P | Branch only | The full books can be exported as a zip with one CSV per record type, the documents and a manifest of counts and checksums. A background option avoids timeouts. | `Finance/DataExport.php`; `Finance/ExportJobs.php`; `DataExportTest`; `ExportJobsTest` | Payroll is excluded by design. Runs in the web process after the response, not on a queue. Three requests per hour. |
| 6.4.07 Data in common formats | Partial | P | Released (1.15.0 code) for CSV; Branch only for background | Data exports as CSV with a JSON manifest, documents as uploaded, and reports as Excel and PDF. | `DataExport.php`; `XlsxExport.php` | Payroll excluded. No bulk import-ready format for another system. |
| 6.4.08 Data migration at contract end | Partial | P | Branch only (docs) | An exit guide describes the package, how to check it with checksums and how to load it into another system. | `docs/exit-data-handover.md` | No migration tool or assisted migration. The export is kept for seven days only. |
| 6.4.11 Hosting, processor and transfer disclosure | Partial | P | Not started | Hosting provider, region and components are documented. Third parties the product can send data to are listed in Section C. | `docs/ops/hosting-architecture.md`; `config/services.php` | No data-protection or sub-processor disclosure document is in the repo. |

**Other items that changed (not in your list):**

| Item | Old status | New code | Where it stands | Response text | Evidence | Limitation |
|---|---|---|---|---|---|---|
| Exports page (requester-only background exports) | n/a | C | Branch only | Large exports are prepared in the background, listed on an Exports page with size and checksum, available only to the person who asked, and removed after seven days. | `ExportController`; `ExportJobsTest` | See 6.4.06. |
| Audit of new actions | n/a | C | Branch only | Requesting, completing and downloading an export, delegation use, rule changes and security-policy changes are written to the audit trail. | `ExportJobsTest`; `StrictSegregationTest`; `SecurityPolicyTest` | None found. |

---

## Section C: Facts for the proposal and hosting disclosure

**Password policy, session timeout, MFA**
- Organization policy (Central): minimum length, mixed case, numbers, symbols, expiry days, reuse history, lockout attempts and minutes, inactivity timeout, second factor on recovery. Defaults from `central-app/database/migrations/*security_polic*`: complexity flags false, history 0, **lockout minutes 15, lockout attempts null (off), idle timeout null (off), expiry null (off)**, owner alerts on.
- Platform password default: `AppServiceProvider.php:57`: in production `Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised()`; none outside production.
- Finance session: `finance-app/config/session.php:35`: `SESSION_LIFETIME` default **120 minutes**; `SESSION_ENCRYPT` default **false** (line 50). `docs/production-checklist.md` line 19 lists `SESSION_ENCRYPT=true` as a go-live step.
- MFA: two-factor columns and handling exist in Central (`User.php`, Fortify). Whether MFA is enforced per user is **Not shown in repo**.

**Encryption at rest**
- Backups: GPG, required in production (`ops/backup/backup.sh` lines 22-24).
- Application secrets: encrypted by Laravel (`APP_KEY`). Not verified in this review beyond `docs/ops/encryption-at-rest.md`.
- Disk and database volume: **Not shown in repo.**

**Backups**
- Frequency and retention: `docs/runbooks/backup-restore.md` says database dump nightly 02:15 UTC (`ops/systemd/miles-backup.timer`), 35 days in the off-site bucket, 14 local; WAL archiving 7 days; audit export hourly; documents nightly.
- Whether these are running on production: **Not shown in repo.**
- **Timed restore test: none recorded.** `docs/production-checklist.md` sign-off is blank. The RPO of 24 hours and RTO of 8 hours are targets only; no achieved restore time or data-loss window exists.

**Load test**
- Scripts: `docs/ops/load-test/finance.js`, `ops/load/platform.js`. **No results anywhere in the repo.**

**Export limits that still apply**
- Excel exports are streamed with no row cap in the code.
- PDF: 3,000 rows are built while the user waits (`config/finance.php`, `FINANCE_PDF_ROW_LIMIT`). Longer reports are split into parts of 1,500 rows (`FINANCE_PDF_PART_ROWS`) and capped at **50,000 rows** (`ExportJobs::MAX_ROWS`).
- Complete export and background export: **3 requests per 60 minutes** per route (`routes/web.php` lines 156, 161). Background files are kept **7 days**.
- Speed measured during this work (ad hoc, not in the repo): a 500-row PDF took 7 seconds and 124 MB; a 3,000-row PDF took about 193 seconds and 1.2 GB peak while another test run was using the machine. Large PDFs are slow and memory-hungry; this is why they run after the response.
- Payroll is excluded from the complete export.
- Exports run in the web process (no queue worker); a very large one holds a PHP worker for its duration.

**Third-party services the app can send data to**
- `config/services.php` lists Postmark, Resend, AWS (SES, region default `us-east-1`) and Slack as optional env-configured services. Which one production uses: **Not shown in repo** (Finance's `.env.example` does not select one).
- Business logo: fetched by HTTP from the logo URL stored in Central when a PDF is built (`PdfExport::logo`).
- Sign-in, tenancy and catalog: Miles Central (same operator).
- Cloudflare in front of the site, and Hostinger VPS in Paris per `docs/ops/hosting-architecture.md`. These come from the brief and are not verifiable from the code.
- SMS, storage and monitoring providers: **Not shown in repo.**

**Operations documents created**
- `finance-app/docs/ops/hosting-architecture.md`, `encryption-at-rest.md`, `backup-and-restore.md`, `incident-response.md`, `business-continuity.md`
- `finance-app/docs/ops/load-test/README.md`, `finance.js`
- `finance-app/docs/exit-data-handover.md`
- Existing, older: `docs/runbooks/backup-restore.md`, `docs/runbooks/incidents.md`, `docs/production-checklist.md`, `docs/security-review.md`

---

## Section D: Demo readiness

Demo dataset: `php artisan finance:demo-ecass` (see its `--help`; refuses outside local without `--force`). It loads a balanced demo month for a South Sudan NGO, with placeholder rates. It does not enable departments, locations or outputs.

Ready to show **on the branch** (nothing below has been looked at in a browser; run through it first):
- Staff cost split: Payroll > employee > allocation lines (e.g. 60/40) > run payroll > journal shows split lines.
- Strict separation: Approval rules > turn on strict separation > try to pay out a payroll you prepared.
- Donor report layouts: Grants > a grant > Report > donor layout (EU-style starter) > export to Excel and PDF.
- Donor eligibility: Grants > grant report > "Donor eligibility" > add a rule > see flagged lines.
- Cash-basis P&L: Reports > Profit and loss > Basis: Cash.
- Supporting schedules: Reports > Schedules.
- Duplicate payment: Payment requests > new supplier payment, same supplier and amount, blank reference > warning and confirmation box.
- Bill delegation: Bill approvals > Delegate > deputy approves in your place.
- Scheduled payment run: Payment runs > schedule > Raise now.
- Cost-centre transfer: Budgets > a budget > transfer > "To budget".
- Department, location, output: Dimensions settings > switch on > tag a journal line > P&L by department.
- Documents on grants, budgets, reconciliations, payroll runs: open the record > Documents panel.
- Large PDF in parts: Reports > General ledger over a big period > PDF > Exports page > Download (needs many rows).
- Complete export: Export all data > Prepare in the background > Exports > Download.
- Security policy (in Central): Manage > Security > set rules.

Ready to show on **released code** (assuming 1.15.0 is what runs): bank reconciliation with suggested matches, withholding tax, petty cash, advances ageing, purchase-order commitments (needs Procurement), fixed asset transfer and impairment.

---

## Section E: Honest gaps

- **Nothing from 1.16.0 is released.** It is on one branch, with no tag, no release branch and no catalog version bump. Do not tell the client these are live until they are deployed.
- **Production version is unknown from the repo.** Do not state a deployed version in the submission without checking the server.
- **Nothing was tested in a browser.** The 464 passing tests are backend and request tests on SQLite. The 4 PostgreSQL-only tests were skipped; the migrations were not run on PostgreSQL.
- **No restore test, no load test, no incident exercise.** RPO 24 h, RTO 8 h and 20-user capacity are unproven targets.
- **Off-site backup, disk encryption and the scheduler are not shown to be running on production.**
- **Backups (updated 2026-12-22).** Systemd timers for Finance's database and documents now exist in `ops/systemd/` and the runbook lists them; that they are enabled on the server is not shown. A local drill passed (`docs/ops/restore-drill-2026-12-21.md`). **Backup documents were fixed:** `docs/ops/backup-and-restore.md` now follows `ops/backup/` and `docs/runbooks/backup-restore.md` (14 days local, 35 days off-site, 7 days of WAL). The runbook's `backup.env` names only `miles_platform`: **that the Finance database and documents have their own backup job is not shown.**
- **Statutory rates are placeholders.** Payroll presets say "confirm against the current Financial Act". Demo withholding rates are labelled "set by E-CASS". Do not claim built-in South Sudan compliance.
- **IFRS, IAS and professional review (5.15.02, .03, .09):** nothing in the repo supports a compliance claim.
- **Donor layouts are starter templates** ("EU-style", "USAID-style") and are not official donor formats.
- **Eligibility rules refuse only hand-made journal lines, and only when switched on per grant;** bills, payments and other apps' entries are flagged, not stopped.
- **Cash basis** covers the profit and loss only.
- **Large PDFs** are slow, memory-hungry and capped at 50,000 rows; the logo was only tested with a stand-in image.
- **Exports run inside the web process**, with no queue worker.
- **Payroll is excluded from the complete export.**
- **Documents** are not attachable to every record type (not payroll payments or transfers), and there is no delivery-note record.
- **Advances** cannot be reported by project or location.
- **Strict separation is off for existing organizations** until someone turns it on.
- **Security policy lives in Central.** Admin MFA reset, alerts to anyone but the owner, and an alert inbox are not built.
- **A date-sensitive claim:** this report is from 2026-12-21; re-run the tests and re-check release state before signing the declaration.
