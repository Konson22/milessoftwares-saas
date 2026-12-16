# Miles Finance & Accounting — E-CASS RFQ response pack

**Tender:** Supply, configuration, implementation and support of an advanced online cloud-based Finance and
Accounting Management System
**RFQ reference:** E-CASS/RFQ/FIN-SYS/2026/001
**Buyer:** Environmental and Climate Action South Sudan (E-CASS), Juba
**Prepared:** 11 December 2026, from the code in this repository (`finance-app`, `project-management`,
`payroll-app`, `central-app`, `ops/`)

This file is the working pack for the bid: what the RFQ asks, how our Finance application answers each
requirement today, what is missing, and the pre-filled answers for Annex A and Annex D. Every claim below was
checked against the code. Where something is built but not yet live, or not built, it says so. The RFQ
explicitly penalises over-claiming (section 5.15, section 11B "any deviation must be clearly disclosed",
section 12 "static screenshots… will not constitute proof").

---

## 1. Tender at a glance

| Item | Detail |
| --- | --- |
| Issued | 9 December 2026 |
| **Clarification questions due** | **20 December 2026**, by email, subject "Clarification – E-CASS/RFQ/FIN-SYS/2026/001" |
| **Closing date** | **31 December 2026** (South Sudan local time) |
| Submit to | tenders@e-cass.org (or by hand: Wadi Be'sor Compound, Jebel Lemon, Sherikat, 500 m east of Kush Bank, before Garang Akok Bridge, Juba) |
| Who may bid | Registered companies owning or licensed to supply commercial finance software; not individual consultants |
| Prices | USD, itemised, taxes shown; total for the initial period plus annual recurring cost |
| Contract | At least 12 months implementation + subscription, renewable |
| Payment (indicative) | 20% mobilisation and approved configuration · 30% implementation, configuration, migration · 30% UAT, commissioning, training · 20% handover and acceptance |
| Demonstration | Shortlisted vendors give a live demo of a full NGO scenario (section 12) |
| Technical threshold | E-CASS may require 70% technical before looking at price |

### Evaluation weights

| Area | Weight | Our position (see section 4) |
| --- | --- | --- |
| Core accounting and financial management | 25% | Strong |
| Project, donor, budget and grant management | 15% | Good with Miles Projects; budget hard-stop missing |
| Internal controls, audit trail, compliance | 10% | Strong |
| Cloud security, data protection, disaster recovery | 10% | **Weakest area** — single server, off-site backups not configured, no written RPO/RTO |
| Implementation, migration, training | 10% | Good (local team in Juba) |
| Vendor experience, capacity, references | 10% | **Weak** — products in early access, no named customer references yet |
| Support and SLA | 5% | Good (local, same time zone) |
| Commercial competitiveness | 15% | Strong (low list prices) |

---

## 2. Readiness verdict

**Bid, but fix two things before 31 December and disclose the rest honestly.** (The budget hard-stop,
supporting documents, duplicate-bill detection and approval delegation were built on 11 Dec 2026; see the
note at the end of this section.)

What wins points for us:

- A real double-entry ledger with the controls E-CASS lists almost word for word: maker–checker–approver
  payment requests, nobody approving their own payment or journal (owners included), entries never edited
  (only reversed), months locked in order, an append-only audit trail, and warnings when one person holds
  two duties that should be separate.
- Multi-currency done properly: original currency and rate kept on every document, rates never overwritten,
  realised and unrealised exchange gains and losses, revaluation.
- NGO workflow in Miles Projects: funders, grants, grant amendments and disbursements, budget versions,
  staff advances and their retirement with receipts, expense documents, purchase requests → orders → goods
  received → supplier invoices, all posting into Finance.
- A team in Juba that sets up, migrates data, trains and supports, in the same time zone.

What costs us points and must be handled:

1. **Disaster recovery (10%).** Production is one Hostinger VPS (1 vCPU, 4 GB) behind Cloudflare. Nightly
   encrypted database dumps run, a restore has been tested (3 Dec 2026), but **backups are still on the
   server's own disk**; the off-site copy is not configured. Before submission: configure the off-site
   bucket, write down RPO/RTO, and consider a larger server or a dedicated one for E-CASS.
2. **References (10%).** The RFQ asks for three client references. Finance, Projects and Procurement are
   in early access. PRODUCT.md forbids naming a customer without the owner's confirmation. The owner must
   decide what references to give; if none, say so and offer a pilot period or acceptance-linked payments.

Also disclose (not blocking, but must be in the compliance matrix as gaps): donor/grant/location/activity
coding inside Finance (it lives in Projects), restricted/unrestricted funds, cash-basis reporting, notes to
the financial statements, fixed-asset custodian/location/serial fields in Finance (they live in Miles Assets
Management), encryption at rest of the whole database, and payroll not yet live on production.

**Built on 11 Dec 2026 (finance-app, tested, not yet deployed to production):**

- **Budget control** (5.4): an organisation setting. With it on, a bill or expense payment request that
  would take an expense account over its budget for the year (the cost centre's budget, else the
  organisation-wide one) is refused, or held for approval, until someone who sets budgets allows it with a
  reason. Spending already posted and requests still waiting both count. Every override is in the audit
  trail. Limits to state: petty cash vouchers and manual journals are not checked (they are already
  controlled by their own approval), and a year without a budget is not controlled.
- **Supporting documents** (5.13): PDF, Word, Excel, CSV and image files (up to 10 MB) on journals, bills,
  invoices and payment requests. Added by those who prepare the record, downloadable by those who may see
  it, audited, never deleted.
- **Duplicate supplier invoices** (5.5, 5.14): the same supplier reference on the same supplier is refused,
  whatever the case or spacing.
- **Approval delegation** (5.14): an approver hands payment approval to a named colleague for set dates
  (up to 90 days), optionally up to an amount, with a reason. Revocable at any time; stops if the approver
  loses approval. Each approval made under it says on whose behalf, and the separation-of-duties rules still
  apply to the delegate. Delegations, revocations and delegated approvals are audited.

Deploy these before the demo and run them through the demo script once.

---

## 3. Proposed solution

| | |
| --- | --- |
| Product | **Miles Finance & Accounting** (with Miles Projects for grants, budgets and advances; Miles Payroll and Miles Assets Management as options) |
| Owner and developer | Miles Global Link Co. Ltd (brand: Miles Global Softwares). Built in-house; we own the source code. |
| Version | Finance catalogue 1.13.0 (December 2026); status on the public site: early access |
| Deployment | Multi-tenant SaaS, browser-based, at milessoftwares.com. Each organisation is isolated by tenant; each product has its own database. |
| Technology | Laravel (PHP 8.5), PostgreSQL, React (Inertia), nginx, Cloudflare in front |
| Sign-in | One account for all Miles applications (Central): email + password, Google, passkeys, optional two-step codes |
| Access | Any modern browser on desktop, laptop or tablet; responsive layout |
| Hosting | Hostinger VPS (Ubuntu), proxied through Cloudflare (TLS). **Hosting location to confirm with Hostinger before quoting** (RFQ 6.4 asks for data location and cross-border transfers). |

### How the pieces fit for an NGO

```
Miles Projects (programme side)                 Miles Finance (books)
  funders, grants, amendments, disbursements  ──►  grant income, by project
  budget versions and budget lines                  budget against actual (cost centre)
  staff advances, retirements + receipts      ──►  employee advances, settled or written off
  expenses with documents, petty cash boxes   ──►  project costs (project dimension), petty cash funds
  purchase request → order → goods → invoice  ──►  supplier bills → payment requests → approval → paid
Miles Payroll (option, not yet live)          ──►  one journal per payroll run, no individual salaries in Finance
```

The Projects → Finance link is switched on per organisation (`PROJECTS_FINANCE_INTEGRATION` and
`projects:finance-mode`). It has been tested end to end locally (harness 17/17) but has not yet run for a
live customer. Plan to switch it on and test it in E-CASS's UAT.

---

## 4. Compliance matrix

Use these classifications in the submission (RFQ section 11B):

- **C** — Compliant: standard functionality
- **CF** — Configurable: standard configuration
- **CD** — Custom development needed
- **TP** — Third-party integration needed
- **NA** — Not available

"Projects", "Payroll" and "Assets" mean our own Miles modules, not third parties. State in the bid whether
each is included in the price.

### 5.1 Core financial accounting and general ledger

| Requirement | Class | How |
| --- | --- | --- |
| General ledger | C | Account history per account with running balance |
| Journal create, review, approve, post, reverse | C | Journals numbered without gaps (JV-000001…); optional approval above an amount by a second person; reverse creates the opposite entry |
| Automated debit/credit postings | C | Invoices, bills, payments, transfers, depreciation, revaluation, recurring journals and events from other apps all post automatically |
| Configurable chart of accounts | C | Ready-made chart; rename, add, deactivate |
| Periods, financial years, period-end controls | C | Fiscal years and months; months lock in order |
| Accrual accounting | C | Invoices and bills post on issue |
| Cash-basis reporting | **NA** | Not built. Offer as CD if E-CASS needs it |
| Trial balance | C | Any date, filterable by project or cost centre |
| GL transaction reports | C | |
| Statement of financial position | C | Balance sheet on any date (not filtered by dimension) |
| Statement of financial performance | C | Profit and loss / income and expenditure, by period, comparative, and with one column per project or cost centre |
| Cash flow statement | C | Operating / investing / financing |
| Changes in net assets / funds | **CD** | Not a dedicated report; equity movements visible in the GL. Build for restricted/unrestricted funds (see 5.2) |
| Notes and supporting schedules | **NA** | Reports export to Excel for preparing notes |
| Opening balances, controlled adjustments | C | Opening balances screen; adjustments by journal with approval |
| Period closing and reopening restrictions | C | Month lock/unlock by Chief Accountant; year close carries the result to equity, reopen recorded in the audit trail |
| Comparative reporting | C | Profit and loss against an earlier period; ratios against the previous period |
| Double-entry integrity, no unbalanced postings | C | Enforced in the ledger service; amounts stored as integers |

### 5.2 Chart of accounts and dimensions

| Requirement | Class | How |
| --- | --- | --- |
| Flexible CoA, codes and names set by E-CASS | C | |
| Department / cost centre | C | Cost centre dimension |
| Project and programme | C | Project dimension (programme grouping in Projects) |
| Donor / funding source, grant reference | CF (Projects) | Funders and grants in Projects; Finance reports by project. **Inside Finance there is no donor or grant dimension** |
| Location / field office | CF | Use cost centres for field offices; or a dedicated dimension = CD |
| Activity and output | CF (Projects) | Activities and budget lines in Projects |
| Budget line, cost category | CF (Projects) | Cost categories on project expenses |
| Direct / indirect classification | CD | Not modelled |
| Restricted / unrestricted funds | **CD** | Not modelled in Finance |
| One transaction, many dimensions, consolidated and segmented reports without duplication | C (2 dimensions) | Each journal line carries a project and a cost centre; reports filter or split by them. More dimensions = CD |
| Mandatory coding on chosen accounts | C | A dimension can be made compulsory per account |

### 5.3 Project, grant and donor financial management (Projects module)

| Requirement | Class | How |
| --- | --- | --- |
| Multiple projects and grants | C | Projects + grants, grant allocations |
| Donor-specific budgets, ceilings, dates | C | Grants with amounts and dates; budget versions per project |
| Allocation by activity, output, location, category | CF | Budget lines by activity and category; location via cost centre |
| Expenditure against each donor budget | C | Spend vs budget per project/grant |
| Project income and expenditure statements | C | Finance profit and loss filtered by project |
| Donor financial reports | CF | Grant reports with documents in Projects; donor-format templates = CD |
| Grant balances, unspent funds | C | |
| Advances, commitments, outstanding obligations | C | Staff advances; purchase-order commitments |
| Ineligible / unsupported expenditure | CF | Expense approval with documents; rejected/unsupported expenses flagged in approval; a dedicated "ineligible" report = CD |
| Project closure and final report | CF | |
| Consolidated reporting across grants | C | Finance holds the consolidated books |

### 5.4 Budgeting and budgetary control

| Requirement | Class | How |
| --- | --- | --- |
| Annual organisational budget | C | Month by month per account; copy last year ± % |
| Project / donor budgets | C (Projects) | Budget versions and lines |
| Departmental budgets | C | Budget per cost centre |
| Approved, revised, forecast versions | CF (Projects) | Budget versions and change requests in Projects; Finance budgets have one version per budget |
| Revisions with documented approval | C (Projects) | Change requests |
| Budget vs actual, utilisation %, variances | C | Budget against actual report, monthly, with difference |
| Alerts near/over limit | CF | Over-budget badges and dashboard; requests over budget show the overrun to the approver; no notification alerts |
| Reallocation and transfer controls | CF (Projects) | Through budget revisions |
| Monthly / quarterly / annual reports | C | Any period range |
| Cash-flow forecasting, projections | **CD** | Not built |
| **Block spending above budget unless an authorised, recorded override** | **C** | Budget control setting: bills and expense payment requests over an expense account's yearly budget are refused or held until someone who sets budgets allows it with a reason (audited). Not applied to petty cash vouchers or manual journals |

### 5.5 Accounts payable and suppliers

| Requirement | Class | How |
| --- | --- | --- |
| Supplier register, details | C | |
| Purchase invoices (bills), verification, approval | C | Bills with tax; payment through approved payment requests |
| Payment vouchers | C | Payment requests (request → check → approve → pay) |
| Supplier statements, AP ageing | C | Aged payables (current, 30, 60, 90+) |
| Advance payments to suppliers | CF | Payment request of kind "expense"/journal; a supplier-advance ledger = CD |
| Payment scheduling, due dates | C | Due dates on bills, ageing |
| Withholding tax and statutory deductions | CF | Tax codes for purchases; withholding-specific handling to confirm with E-CASS's accountant |
| Supporting documents | C | Files on bills and payment requests (also invoices and journals) |
| Payment history | C | |
| **Duplicate invoice detection** | C | A supplier's invoice reference can be recorded once; a repeat is refused and names the existing bill |
| PR → PO → GRN → invoice matching | C (Projects / Procurement) | Purchase request, quotes, order, goods received, supplier invoice in Projects; Miles Procurement (beta) also sends bills |

### 5.6 Receivables, income and grant receipts

| Requirement | Class | How |
| --- | --- | --- |
| Donor grants and other income | C | "Money in" in Finance; grant receipts from Projects post as grant income |
| Donor receivables, instalments, disbursements | C (Projects) | Grant disbursements |
| Bank and cash receipts, allocation to projects | C | |
| Receivable ageing | C | Aged receivables |
| Grant income recognition and reconciliation | CF | Recognised on receipt; deferred income recognition = CD |
| Deferred income, restricted funds | **CD** | |
| Funding received / used / outstanding | C (Projects) | |

### 5.7 Cash, bank and treasury

| Requirement | Class | How |
| --- | --- | --- |
| Many bank, cash, mobile money, card accounts | C | Each is an account with its own balance |
| Petty cash | C | Imprest funds, one custodian, receipt photos/PDFs, independent checks and counts, top-up by approved request |
| Cashbook | C | Account history of each cash/bank account |
| Bank reconciliation, statement import | C | CSV upload, automatic matching, bank rules, manual match, reconciled status, reconciliation report |
| Other statement formats (MT940, CAMT, OFX) | **CD** | CSV only |
| Outstanding deposits / unpresented payments | C | Unmatched lines on the reconciliation report |
| Reconciliation adjustments with approval | CF | Statement-only lines entered by accountants; money out still goes through approval |
| Cash position | C | Banking page and finance dashboard |
| Cash-flow forecast | **CD** | |
| Advances, retirements, liquidations | C (Projects) | See 5.11 |
| Field office cash | CF | Separate cash accounts / petty cash funds per office |
| Inter-account / inter-office transfers | C | Transfers, also across currencies |
| Foreign currency bank accounts | C | |
| Automatic bank feeds | **TP** | No bank API connections; CSV import |

### 5.8 Multi-currency

| Requirement | Class | How |
| --- | --- | --- |
| SSP and USD, other currencies | C | Any ISO currency; books currency chosen at set-up |
| Configurable rates, history kept | C | A day's rate is used until the next one; history never overwritten |
| Transaction and functional currency recorded | C | Original currency, rate and amount kept on each document |
| Realised and unrealised gains/losses, revaluation | C | Revaluation run posts unrealised gains/losses |
| Multi-currency reconciliation | C | Per account in its currency |
| Clear reporting of currencies and rates | C | |

### 5.9 Payroll (Payroll module — option)

| Requirement | Class | How |
| --- | --- | --- |
| Employee pay records, monthly runs, allowances, deductions, PAYE, social security | C (built) | Miles Payroll: runs, adjustments, optional review by a second person, payslips (PDF), payment batches, reversal of an unpaid run, own audit trail |
| Posted to GL automatically | C | One journal per run; payments posted per batch |
| Staff cost allocation by project/donor/department | CF | To confirm: run totals post to Finance; per-project split = CD if required |
| Confidential access | C | Individual salaries are not visible in Finance; bank details encrypted |
| **Status** | **Disclose** | **Built and tested, not yet deployed to production.** Quote as an optional module with a go-live date, or exclude |

### 5.10 Fixed assets

| Requirement | Class | How |
| --- | --- | --- |
| Register, categories, cost, date, life, residual | C | Finance fixed assets |
| Straight-line and declining balance | C | |
| Monthly depreciation posting | C | One-click depreciation run |
| Accumulated depreciation, NBV, disposal gain/loss | C | |
| Location, custodian, serial, funding source, verification, movements, maintenance | C (Assets) | Miles Assets Management System (live since 3 Dec 2026): custody, transfers, verification, labels/scan, repairs. **Not linked to Finance depreciation** — the two registers are separate today |
| Impairment / revaluation of assets | **CD** | |
| Audit trail of additions, transfers, disposals | C | |

### 5.11 Advances and liquidations (Projects module)

| Requirement | Class | How |
| --- | --- | --- |
| Staff, travel, supplier advances; approval and payment | C | Staff advances in Projects; paid through Finance payment approval |
| Liquidation/retirement with receipts, review, approval | C | Advance retirements with lines and documents |
| Automatic clearing | C | Settled advances clear the employee advances account; unrecovered ones written off |
| Ageing, overdue alerts, outstanding by person/project | CF | Outstanding lists; overdue notifications to confirm |

### 5.12 Reports and dashboards

All required reports exist except: **notes to the statements, restricted/unrestricted fund report,
depreciation schedule as a separate report (to confirm), payroll reports (in Payroll, not live).**
Every Finance report downloads to **Excel (.xlsx)**; PDF is by the browser's print/save as PDF (no
generated PDF). Dashboards: finance management (cash, receivables, payables, approvals waiting, budget),
accounting (items to approve, reconciliations, months, tax), administration. Also: financial ratios with
previous-period comparison.

### 5.13 Supporting documents

| Requirement | Class | How |
| --- | --- | --- |
| Attach documents to every transaction | C | Journals, bills, invoices and payment requests carry files; petty cash vouchers carry receipts; Projects expenses, grant reports and the document library (with versions) carry theirs. Bank transfers and receipts recorded directly in Banking do not (attach to the payment request instead) |
| PDF, Excel, Word, images | C | PDF, DOC/DOCX, XLS/XLSX, CSV, JPG/PNG/WEBP/HEIC, up to 10 MB each; added, never deleted, audited |

### 5.14 Internal controls

| Requirement | Class | How |
| --- | --- | --- |
| Role-based access, per-user roles | C | Finance Manager, Chief Accountant, Accountant, Finance Officer, Cashier, Auditor, System Administrator |
| Segregation of duties | C | Standard roles never combine conflicting duties; warnings on eight conflicting pairs |
| Maker–checker–authoriser | C | Request → optional check → approve → pay, each by a different person |
| Approval limits | C | Payment limit, journal limit, petty cash limit |
| Multi-level approval | CF | Up to three steps (request, check, approve); more levels by amount = CD |
| **Delegation with documented authorisation** | C | Payment approval delegated to a named colleague for set dates, optional amount limit, with a reason; revocable; audited; delegated approvals name the approver they stand in for. Journal approval is not delegable |
| No unauthorised posting or payment | C | Every way money leaves a bank goes through approval above the limit |
| Restricted payroll/banking data | C | |
| Period lock, controlled reopen | C | |
| Controlled adjustments and reversals | C | |
| Audit log of user activity and changes, timestamps | C | Append-only audit trail with who, when, before/after |
| Duplicate payment/invoice flags | C | Payment requests to the same bill are prevented; a supplier's invoice reference can be recorded only once |
| No silent deletion or alteration of posted entries | C | Posted entries cannot be edited or deleted |

### 5.15 Standards

Supports double-entry accrual accounting and the statements IFRS-based reporting needs. We must **not**
claim that the software guarantees IFRS or tax compliance (the RFQ says so). Limitations to state: no
fund-accounting reports (restricted/unrestricted), no notes generator, no cash-basis report, South Sudan
tax returns produced from configured tax codes (to be validated with E-CASS's accountant).

### 5.16 Users and organisation

| Requirement | Class | How |
| --- | --- | --- |
| Many users across departments and offices, simultaneous access | C | |
| Central oversight, restricted access by role | C | |
| User monitoring, suspension, deactivation | C | Central sign-in events; members removed or roles changed by the owner/admin |
| Number of users included, cost of extra users | **Decide** | Owner to set (see section 8) |

### 6. Cloud hosting, security and data protection

| Requirement | Class | Status |
| --- | --- | --- |
| Genuinely online, no server at E-CASS | C | |
| Reputable provider, high availability | **Partial** | One Hostinger VPS (1 vCPU / 4 GB) with Cloudflare in front. No second server or failover. Disclose; propose a larger or dedicated server |
| Browser access, responsive, remote access | C | |
| Documented hosting architecture | CF | Write up from `ops/` (nginx, php-fpm, systemd, PostgreSQL) |
| HTTPS/TLS | C | Cloudflare + TLS |
| Encryption at rest | **Partial** | Backups are GPG-encrypted; payroll bank details encrypted; the live database disk is not encrypted by us. Disclose |
| Multi-factor authentication | C | Two-step codes (authenticator app) and passkeys on the shared sign-in. Optional per user; to make it compulsory for E-CASS = small CD |
| Strong passwords | C | Minimum 12 characters, mixed case, numbers, symbols, checked against known breached passwords |
| Session management, automatic logout | C | Sessions end after 120 minutes idle (configurable) |
| Secure account recovery | C | Email reset links |
| Suspicious login monitoring | CF | Sign-in events recorded; login throttling; no alerting to the customer |
| Incident response procedure | CF | `docs/runbooks/incidents.md` exists; adapt into a customer-facing procedure |
| Automated backups, encrypted, retention | C | Nightly database dump 02:15 UTC and files 02:30 UTC, GPG-encrypted, 14-day local retention, checksums |
| **Off-site backup storage** | **Gap** | **Not configured** (upload command exists, no bucket set). Fix before submission |
| Restore procedure and tested restore | C | `ops/backup/restore.sh`, `docs/runbooks/backup-restore.md`; restore check passed 3 Dec 2026; runbook asks for quarterly drills |
| Point-in-time recovery (WAL) | **Gap** | Planned in the runbook, not set up |
| Defined RPO / RTO | **Decide** | With nightly dumps only: RPO up to 24 h. Propose RTO (for example 8 working hours) once off-site restore is tested |
| Data ownership, export, exit, deletion | C / CF | Reports export to Excel; full data export at exit to be offered as a service (database extract); state deletion on termination in the contract |
| Hosting location, sub-processors | **Decide** | Hostinger (VPS), Cloudflare (proxy/TLS), Google (optional sign-in), mail provider. Confirm the data-centre country |

### 7–9. Implementation, training, support

All can be met with the local team. See sections 6 and 7 of this pack.

---

## 5. Gaps and what to do about them

| # | Gap | RFQ ref | Suggested action | Size (rough) |
| --- | --- | --- | --- | --- |
| 1 | Off-site backups not configured; no RPO/RTO; single server | 6.1, 6.3 | Configure off-site bucket now; test restore from it; write RPO/RTO; price a dedicated server option | Ops, days |
| 2 | ~~Budget hard-stop with recorded override~~ | 5.4 (mandatory) | **Built 11 Dec 2026**; deploy before the demo | Done |
| 3 | ~~Attachments on Finance documents~~ | 5.13, demo | **Built 11 Dec 2026**; deploy before the demo | Done |
| 4 | ~~Duplicate bill detection~~ | 5.5, 5.14 | **Built 11 Dec 2026** (same supplier + reference) | Done |
| 5 | Restricted / unrestricted funds, changes in net assets | 5.1, 5.2, 5.6 | Fund dimension + report | CD, 1–2 weeks |
| 6 | Donor / grant / location dimension inside Finance | 5.2 | Either rely on Projects (state it) or add dimensions | CD |
| 7 | ~~Approval delegation~~ | 5.14 | **Built 11 Dec 2026** for payment approval | Done |
| 8 | Cash-flow forecast, cash-basis report, notes | 5.1, 5.4, 5.7 | Quote as CD or "not included" | CD |
| 9 | Payroll not live | 5.9 | Deploy payroll-app (runbook `docs/runbooks/payroll.md`) or quote as phase 2 | Ops + test |
| 10 | Asset register not linked to Finance depreciation | 5.10 | State both registers; link later | CD |
| 11 | Compulsory MFA for the organisation | 6.2 | Organisation setting forcing two-step sign-in | CD, days |
| 12 | References | 10, 11A | Owner decides; offer pilot / acceptance-linked payments | Owner |

Everything quoted as custom development must be priced and dated separately (RFQ section 4 and 11C).

---

## 6. Live demonstration plan (RFQ section 12)

Use a demo workspace with realistic NGO data (a demo organisation, not a real customer). Status per step:

| Demo step | Ready? | Where |
| --- | --- | --- |
| Create a project and donor budget | Yes | Projects: project, funder, grant, budget version |
| Record a transaction | Yes | Projects expense or Finance bill |
| Apply accounting codes and project dimensions | Yes | Project + cost centre on lines |
| Review and approval | Yes | Payment request: request → check → approve → pay |
| Post to GL | Yes | Journal and account history |
| Budget utilisation and variance | Yes | Budget against actual; project spend; an over-budget request held for an authorised override |
| Bank reconciliation | Yes | CSV upload, auto-match |
| Multi-currency transaction | Yes | USD bill paid from an SSP account, gain/loss |
| Staff advance and liquidation | Yes (needs integration on) | Projects advance → Finance → retirement |
| Fixed asset and depreciation | Yes | Finance fixed assets |
| Trial balance and statements | Yes | Reports |
| Donor-specific report | Partly | Profit and loss by project; grant report in Projects |
| Supporting documents and audit history | Yes (after deploy) | Open a bill or payment request, download its document, then the audit trail |
| Permissions and segregation of duties | Yes | Show the refused self-approval and the SoD warning |

Before the demo: switch on the Projects → Finance link for the demo workspace and rehearse the full chain.

---

## 7. Implementation, training and support (draft answers)

### Implementation plan (proposal, to confirm with E-CASS)

| Week | Activity | Milestone / payment |
| --- | --- | --- |
| 1 | Kick-off, needs assessment, review of current chart and reports | |
| 1–2 | Chart of accounts, cost centres, projects, funders, grants, currencies, roles, approval limits | Approved configuration → **20%** |
| 2–4 | Opening balances and agreed history from spreadsheets; budgets; bank accounts; petty cash funds | Implementation and migration done → **30%** |
| 4–5 | Testing and financial validation (trial balance ties to the old books), UAT with E-CASS staff, fixes | |
| 5–6 | Training by role; commissioning | UAT, commissioning, training → **30%** |
| 6 | Handover: manuals, admin guide, sign-off | Operational acceptance → **20%** |

Custom developments (section 5) run alongside and are accepted separately.

### Training (by role, on E-CASS's own data)

Finance staff (journals, bills, payment requests, reconciliation, advances, assets, closing); managers and
approvers (approvals, dashboards, budget reports); budget holders (project budgets, spend); system
administrator (users, roles, approval rules, audit trail); senior management (dashboards, statements).
Materials: the Finance user guide (`finance-app/docs/`, to be rebranded and exported), exercises,
attendance sheets. State the number of sessions and participants in the quotation (owner to decide, for
example 5 sessions, up to 15 people).

### Support and SLA (proposed answer to RFQ section 9)

| Class | RFQ response target | Our proposal | Resolution target (to set) |
| --- | --- | --- | --- |
| Critical | 1 hour | Confirm 1 hour, 7 days | e.g. 8 hours workaround |
| High | 4 working hours | Confirm | e.g. 2 working days |
| Medium | 1 working day | Confirm | e.g. 5 working days |
| Low | 2 working days | Confirm | Next release |

Channels: phone/WhatsApp +211 920 079 070, email support@milessoftwares.com, office visits in Juba.
Hours: Monday–Friday 8:00–17:00 East Africa Time (to confirm), critical issues any time. Updates, security
patches and support included in the subscription (owner to confirm). Uptime commitment: do not promise
more than the single-server setup can deliver (for example 99.0% monthly) until hosting is upgraded.

---

## 8. Annex A — Vendor information and quotation form (draft answers)

Fields marked **[owner]** need company records the repository does not hold.

### Section 1: Company information

| Particular | Answer |
| --- | --- |
| Registered company name | Miles Global Link Co. Ltd |
| Trading name | Miles Global Softwares |
| Country of registration | South Sudan **[owner: confirm]** |
| Year established | **[owner]** |
| Registration certificate number | **[owner]** |
| Tax identification number | **[owner]** |
| Registered business address | Juba town, former GPOC building, 1st floor, office No. 9, Juba, South Sudan |
| Contact person / position | **[owner]** |
| Telephone | +211 920 079 070 |
| Official email | support@milessoftwares.com |
| Website | https://milessoftwares.com |

### Section 2: Software product information

| Particular | Answer |
| --- | --- |
| Name of proposed system | Miles Finance & Accounting (with Miles Projects) |
| Developer / owner | Miles Global Link Co. Ltd (own product, own source code) |
| Current version | Finance 1.13.0 (December 2026) |
| Cloud hosting provider | Hostinger (VPS) with Cloudflare **[confirm data-centre location]** |
| Deployment model | Multi-tenant cloud (SaaS), web browser |
| Licensing model | Annual subscription per organisation **[owner: per user or per organisation]** |
| Number of users included | **[owner]** |
| Number of organisations supported | One E-CASS workspace; branches/offices as cost centres; unlimited projects |
| Multi-currency | ☒ Yes |
| NGO/donor accounting | ☒ Yes (with Miles Projects) |
| Mobile/remote access | ☒ Yes (browser on any device; no Finance phone app) |
| Payroll module included | ☐ Yes ☐ No — **[owner: Payroll is built but not live; tick No or quote as an option]** |
| Fixed asset module included | ☒ Yes |
| Bank reconciliation | ☒ Yes |
| Data export | ☒ Yes (Excel) |

### Section 3: Quotation summary (USD) — **[owner sets every figure]**

| Cost component | Amount | Notes |
| --- | --- | --- |
| Initial setup and configuration | | Chart, dimensions, roles, approval rules |
| Software licence / subscription (12 months) | | Public list price: Finance Standard USD 20/month per workspace; Projects and other modules priced separately |
| Implementation and deployment | | |
| Data migration | | Opening balances + agreed history |
| Training and capacity building | | Sessions × participants |
| Cloud hosting and storage | | Included in subscription, or dedicated server option |
| Technical support and maintenance | | Included in subscription? |
| Additional modules / integrations | | Projects, Payroll, Assets |
| Other charges (custom development, section 5) | | Itemise each gap |
| Applicable taxes | | |
| **Total initial contract cost** | | |
| **Annual recurring cost** | | |

### Section 4: Implementation commitment

| Particular | Draft answer |
| --- | --- |
| Implementation period | 6 weeks from signed contract and kick-off **[owner]** |
| Proposed go-live date | **[owner]** (for example mid-February 2027 if signed mid-January) |
| Training duration | **[owner]** |
| Warranty / defect correction | **[owner]** (for example 90 days after acceptance) |
| Technical support period | Throughout the subscription |
| SLA availability | **[owner]** — see section 7 |
| Quotation validity | **[owner]** (for example 90 days) |
| Contract duration | 12 months, renewable |

### Section 5: Documentation checklist

Company registration certificate · business licence · tax documents · company profile · technical proposal
(this pack, rewritten for E-CASS) · compliance matrix (section 4) · itemised quotation · evidence of
software ownership (our own product: a statement on letterhead, optionally a repository/IP declaration) ·
client references **[owner]** · implementation and training plan · SLA · vendor declaration and conflict of
interest disclosure.

### Section 6: Authorised representative declaration

To be signed and stamped by the authorised director **[owner]**.

---

## 9. Annex D — PSEAH declaration

This annex is about the company, not the software. Nothing in the repository shows whether Miles Global
Link has these policies, so **no answer is pre-filled**. The owner must answer truthfully.

Sections 1 and 2: company details (as Annex A) and a signed commitment to zero tolerance for sexual
exploitation, abuse and harassment, including reporting incidents to E-CASS and no retaliation.

Section 3 asks Yes / No / N/A for: a written safeguarding/PSEAH policy · a staff code of conduct covering
SEAH · PSEAH training for staff · a reporting mechanism · a complaints procedure · background/reference
checks where legal · disciplinary procedures · and further questions in the form.

If the company has none of these, adopt a short PSEAH policy and code of conduct before signing, brief the
staff who will work on the E-CASS contract, keep the attendance record, and name a focal person for
reports. Answering "Yes" without them would be a false declaration.

---

## 10. Clarification questions to send by 20 December 2026

1. How many named users, and how many field offices and active grants?
2. Is payroll in scope for the first year, and how many employees?
3. What accounting system or spreadsheets are used today, and how many years of history must be migrated?
4. Which donors' report formats are required (for example USAID, EU, UN agencies)?
5. Is there a requirement on the country where data is hosted?
6. Which banks are used, and can they export statements as CSV?
7. Will E-CASS accept specified items as custom development delivered within the contract, with acceptance
   tied to each item?
8. Is the 70% technical threshold confirmed, and how will references be scored for new products?

---

## 11. Before submitting — checklist

- [ ] Owner decisions: prices, users included, payroll in or out, references, SLA hours, validity period
- [ ] Off-site backups configured and a restore from them tested; RPO/RTO written
- [ ] Hosting location confirmed with Hostinger; sub-processor list
- [ ] Custom development items priced and dated (section 5)
- [ ] Technical proposal on letterhead: rename "Tatook" to "Miles" in `finance-app/docs` before reusing it
- [ ] Compliance matrix exported (Excel or Word) with the C / CF / CD / TP / NA codes
- [ ] Annex A completed, signed, stamped
- [ ] Annex D answered truthfully, signed, stamped
- [ ] Company documents: registration, licence, tax
- [ ] Demo workspace prepared, Projects → Finance link switched on and rehearsed
- [ ] Subject line and RFQ reference on every document; sent to tenders@e-cass.org before 31 December 2026

---

## 12. Sources in this repository

- Finance features and controls: `finance-app/docs/02-features.md`, `03-roles-and-controls.md`,
  `05-reports.md`, `06-connected-applications.md`; code in `finance-app/app/Finance/` (Ledger, Periods,
  YearEnd, Statements, Budgets, Reconciliation, Revaluations, FixedAssets, PettyCash, PaymentRequests,
  PostEvent, Audit); dimensions in `finance-app/app/Models/DimensionValue.php` (project, cost centre only)
- Projects (grants, advances, procurement): `project-management/app/Models/`;
  integration switch `project-management/config/finance_integration.php`
- Payroll: `payroll-app/`, `docs/runbooks/payroll.md`
- Sign-in security: `central-app/config/fortify.php` (two-step codes, passkeys),
  `central-app/app/Providers/AppServiceProvider.php` (password rules), `central-app/config/session.php`
- Backups: `ops/backup/`, `ops/systemd/miles-backup*.timer`, `docs/runbooks/backup-restore.md`
- Tender documents: `OneDrive/MILES GLOBAL LINK/ToR/` (RFQ, Annex A, Annex D)
