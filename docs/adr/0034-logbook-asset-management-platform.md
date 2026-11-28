# ADR-0034 — Miles Logbook as an Asset Management and Operational Logbook platform

- **Status:** Accepted (2026-11-27). Extends ADR-0033; its phase 1 stays as built, its phases 2–5
  are replaced by the phases below. Owner chose: lifecycle stage separate from availability
  (decision 2), custody to people, departments and locations (3), one maintenance record with
  the work order as its assigned stage (6), and to build phase 1 next, reporting after it.
- **Context:** the owner's brief "Convert Miles Logbook into an Asset Management and Operational
  Logbook Platform" (34 sections). One asset register, one log sheet engine, one issue engine,
  one maintenance infrastructure. No rebuild, no second auth, no prod change without authorization.

## 1. Audit — what exists and is reused

| Brief area | State | Existing pieces (reused) | Gap |
| --- | --- | --- | --- |
| Asset register (§4, §6) | **Strong** | `log_resources`: code (unique per workspace), name, category → type, kind, manufacturer/model/serial, location, responsible, metadata (spec values), template snapshot, status, **department, acquired_on, operational_status, photos/documents (ADR-0033 ph.1)** | barcode, ownership/cost/supplier/warranty/useful life, commissioning, condition, auto code |
| Categories/types (§4, §5) | **Good** | `log_resource_categories` (9 defaults, custom, archive), `log_asset_templates` (spec fields, measurements, fuel, suggested sheets, versioned) | the brief's 20 defaults as types; per-type issue categories, required documents, inspection/maintenance defaults |
| Asset profile (§7) | **Partial** | resources/show: overview, sheets, assigned, routes, files, fuel, meters, history | entries/inspections/issues/maintenance/costs/lifecycle tabs, summary indicators |
| Lifecycle (§8) | **Missing** | `status` active/inactive/retired; never deleted | stages, disposal request + approval |
| Custody (§9) | **Partial** | `log_resource_assignments` (user, dates, history kept, ends not overwritten), assigned-only sheets | custodian vs operator, department/location targets, condition, acceptance |
| Transfers (§10) | **Missing** | Dispatches (trips) are not transfers | workflow + confirmations |
| Asset-linked sheets (§11) | **Strong** | `log_sheet_resources`, subject field (ADR-0031), entries `resource_id`, schedules per asset, general logbooks untouched | link by category/department/location (rules) |
| Usage records (§12) | **Good** | readings fields, meter events (replaced/reset/corrected), field min/max → exceptions, Calculations | measurement types per category; reading history view |
| Vehicles (§13) | **Good** | Vehicles category, assignments, dispatches, stops, GPS trips, fuel rates, same-car checks | vehicle details (reg, VIN…) as typed spec fields |
| Issues (§14) | **Partial** | `log_exceptions` (reading/check/manual, severity, assignee, evidence, investigations) | lifecycle states, category, safety restriction + clearance, asset condition/impact |
| Maintenance (§15, §16) | **Missing** | Tasks, Schedules (calendar), Reminders, Notifications | maintenance record, approval, work order, costs, usage-based plans |
| Inspections (§17) | **Partial** | check fields on sheets raise exceptions; reviews | Good/Fair/Defective/N/A response type, failed item → issue link |
| QR (§18) | **Missing** | — | token per asset, labels, phone scanner (needs native build) |
| Verification (§19) | **Missing** | — | sessions, observations, reconciliation |
| Locations (§20) | **Good** | `log_locations` hierarchy | location page (assets, issues, history) |
| Documents (§21) | **Partial** | work files on assets (ph.1) | type, reference, issue/expiry, reminders |
| Costs (§22) | **Partial** | fuel rates/consumption, entry currencies | acquisition cost, asset expenses, cost reports |
| People (§23) | **Done (ADR-0033)** | Central SSO, invitations, personnel profiles, positions, roles | — |
| Dashboard/reports (§24, §25) | **Partial** | dashboard, Reports, AssetReports, FuelReports, Trends, exports permission | asset indicators, report groups |
| Mobile/offline (§26, §27) | **Partial** | outbox with client ids, idempotent submit, attachments queue, kit per workspace | My assets, scan, inspections/issues/maintenance offline |

## 2. Decisions

1. **One register.** Vehicles, generators, computers… are `log_resources` rows. Descriptive specs
   stay template fields (`metadata`); only values the system validates get columns.
2. **Lifecycle ≠ availability.** New `lifecycle_stage` (registered, received, commissioned, active,
   temporarily_inactive, decommissioned, disposed, retired); `operational_status` (ph.1) stays the
   availability. "Under maintenance" is an availability state, not a lifecycle stage. The existing
   `status` is kept and derived from the stage, so every current query and report keeps working.
3. **Custody extends assignments.** `log_resource_assignments` gains `role` (custodian | operator)
   and a target (person profile, department or location); at most one open custodian per asset;
   existing rows become operators. History stays append-only.
4. **Transfers** are a new record (`log_asset_transfers`) whose completion moves custody and
   location in the same transaction; nothing moves before the incoming confirmation.
5. **Issues extend `log_exceptions`** (ADR-0033 §2.4): category, impact, safety restriction,
   clearance, and the lifecycle reported → under_review → assigned → in_progress → resolved →
   closed (+ deferred, reopened, duplicate, awaiting_parts). Existing open/in_progress/resolved/
   closed rows map 1:1.
6. **Maintenance is one record** `log_maintenance` (request → approved → assigned (the work
   order) → in_progress → completed → verified; rejected/cancelled), with `log_maintenance_issues`
   so one work order covers several issues. Plans `log_maintenance_plans` (date, interval, km,
   hours, cycles; first due wins) produce one due occurrence each, deduplicated.
7. **Inspections are log sheets** with a new condition field type (Good/Fair/Defective/N/A,
   configurable); a defective item raises or links an issue. A later "Good" never closes an open
   critical issue.
8. **QR codes** carry an opaque random token only; scanning resolves it after sign-in, inside the
   workspace, through normal permissions.
9. **No accounting.** Costs are recorded in their original currency; reports read fuel and
   maintenance from their own records, the expense register holds only what neither covers.

## 3. Phases (each: additive migrations, tests, report, then the next)

1. **Asset foundation** — navigation (Asset Management · Operational Records · Maintenance &
   Condition · Operational Management · People & Organization · Reports & Administration);
   the brief's default categories/types with spec fields, issue categories, required documents and
   suggested sheets (template packages, applied idempotently); registration fields (barcode,
   ownership, cost + currency, supplier, warranty, useful life, commissioning, condition, auto
   code); lifecycle stage; custody (custodian/operator, department/location targets); profile
   page with summary indicators and entries/issues tabs; vehicle details fields.
2. **Condition and maintenance** — measurement types + reading history; inspection field type +
   failed item → issue; issue lifecycle and safety restriction/clearance; maintenance requests,
   approval (SoD), work orders, costs, verification; preventive plans; notifications.
3. **Lifecycle and accountability** — transfers; QR tokens and labels; verification sessions +
   reconciliation; documents with type/expiry and reminders; disposal request/approval; expenses
   and cost reports.
4. **Reporting and mobile** — asset dashboard; report groups (§25); phone: My assets, Scan,
   inspections, issues, maintenance, verification, handover confirmation, offline queues;
   end-to-end tests. Scanning needs `expo-camera` and a native EAS build.

## 4. Catalog (1.6.0, phase by phase)

New permissions where no existing one fits: `assets.assign`, `assets.transfer`,
`assets.transfer.approve`, `assets.verify`, `assets.dispose`, `assets.dispose.approve`,
`maintenance.work_orders`, `maintenance.verify`, `documents.view`, `finance.view`,
`audit.view`. Reused: `assets.manage`, `vehicles.operate`, `issues.resolve`,
`maintenance.request`, `maintenance.approve`, `reports.export`. SoD: a requester never approves
their own transfer, disposal or maintenance.

## 5. Out of scope

Full EAM/ERP, warehouse stock, procurement, accounting/depreciation, workshop ERP, fleet ERP,
facilities ERP, HR/payroll, continuous tracking. Finance, Procurement, HR, Projects and Inventory
get integration points only (ids and events), no live connections.

## 6. Risks

- Issue lifecycle change touches reports and the phone (IssuesReportTest, ActionableReportsTest).
- `status` derivation must keep entry forms, links and schedules refusing retired assets.
- Catalog 1.6.0 needs Central re-import on prod; phone features need EAS builds.
- Scope: four phases of this size are several weeks of work; each phase ships alone.

## 7. Phase 1 as built (2026-11-27, local, uncommitted)

- **Migrations** (additive, tested up/down on pgsql): `2026_11_27_100000_create_log_people`,
  `2026_11_27_110000_add_asset_operational_fields`, `2026_11_28_100000_asset_register_foundation`
  (registration columns, `lifecycle_stage` backfilled from `status`, `log_vehicle_details`,
  custody columns on `log_resource_assignments` with `user_id` now nullable, `log_sheets.starter_key`).
- **Services:** `Lifecycle` (allowed transitions, reasons, audit; `disposed` only via phase 3),
  `Availability`, `Assignments::makeCustodian` (one custodian at a time, previous ends the day
  before), `Vehicles`, `AssetCodes` (VEH-0001…), `AssetPackages` (idempotent per logbook),
  `ResourceCategories::ensure` now adds missing defaults (Machinery and tools, Office equipment
  and furniture, Warehouse equipment) to existing workspaces; `matches()` accepts a default
  category by its singular name, so the Generator starter sheet takes a Diesel generator.
- **Web:** navigation in six groups (Vehicles = the register filtered to Vehicles); asset page
  summary, lifecycle and custody panel, Details tab, Photos & documents tab, availability panel,
  "Set up its log sheets"; asset form with ownership/acquisition, vehicle panel, automatic code,
  starting stage.
- **Not in phase 1:** purchase costs use a plain ISO code (shared `EntryCurrencies` arrives with
  cost reports in phase 3); issue categories and required documents per type come with phases 2
  and 3; no phone changes (phase 4); projects as custody targets deferred.

## 8. Phase 2 as built (2026-11-27, local, uncommitted)

- **Migration** `2026_11_28_200000_condition_and_maintenance` (additive, up/down tested on pgsql):
  issue category, impact, restriction + clearance, deferral date, duplicate link; statuses
  `awaiting_parts`, `deferred`, `duplicate`; `log_maintenance`, `log_maintenance_issues`,
  `log_maintenance_plans`; work files may belong to a maintenance record.
- **Issues** (`Exceptions`): a restricted / out-of-service issue sets the asset's availability at
  once (`AssetCondition`); it stays until someone clears it after the fix (out of service:
  not the resolver); it cannot close or be deferred while it restricts; reopening brings the
  restriction back. Holders of `issues.resolve` work issues they reach. Lowering availability
  only undoes what an issue or record put there; an inactive asset is never touched.
- **Maintenance** (`MaintenanceWork`, references `MR-…`; `MNT` is the equipment-maintenance
  sheet code): request → approve/reject (not the requester) → work order (member and/or outside
  provider) → start (optionally "under maintenance") → complete (work, parts, hours, cost in its
  currency, reading) → verify (not whoever completed it) or send back; cancel with a reason.
  Verifying resolves the covered issues and restarts the plan's cycle.
- **Plans** (`MaintenancePlans`): days and/or odometer / hour-meter usage, early by lead days or
  usage, first due wins, one approved preventive record per cycle (`plan_cycle` unique), opened
  by `logbook:operations`; a cancelled preventive record skips its cycle.
- **Inspections:** the sheet builder's "Inspection item" adds a Good / Fair / Defective / N/A
  single choice whose Defective answer raises an issue through the existing exception engine
  (no new field type, so the phone renders it unchanged).
- **Web:** Maintenance list and record pages, Maintenance tab on the asset, issue page with
  category, restriction banner, clearance, awaiting parts, defer, duplicate, request maintenance.
- **Permissions:** catalog 1.5.0 already had `maintenance.request`, `maintenance.approve` and
  `issues.resolve`; no catalog change in phase 2 (verify uses `maintenance.approve`).
- **Not in phase 2:** no phone screens (phase 4); measurement types per category and a reading
  history view beyond the existing Meters tab; maintenance cost reports (phase 3).

## 9. Phase 3 as built (2026-11-27, local, uncommitted)

- **Migration** `2026_11_28_300000_asset_accountability` (additive, up/down tested on pgsql):
  `log_resources.qr_token` (unique); `log_asset_transfers`; `log_verifications` and
  `log_verification_items`; document fields on `log_work_files` (`doc_type`, `doc_reference`,
  `issued_on`, `expires_on`); `log_asset_disposals` (one open per asset); `log_asset_expenses`.
- **Catalog 1.6.0:** `assets.transfer`, `assets.transfer.approve`, `assets.verify`,
  `assets.dispose`, `assets.dispose.approve`. Manager and Administrator hold all five;
  Supervisor holds transfer, transfer approve, verify and dispose (not dispose approve);
  Inspector holds verify; Technician holds transfer. Separation-of-duties warnings:
  transfer vs transfer approve, dispose vs dispose approve. **Needs re-import into Central.**
- **Transfers** (`Transfers`, `TR-…`): request (new custodian and/or location, reason) →
  approve or reject (not the requester) → the receiving member confirms receipt, with
  condition; for a person, department or location, an approver or asset manager confirms
  for them. Custody (`Assignments::makeCustodian`) and location move in one transaction
  only then. One open transfer per asset; cancel with a reason. Custody is kept by day, so
  a custodian set today is replaced from tomorrow: receipt says so instead of failing.
- **Disposal** (`Disposals`, `DSP-…`): request (method, reason) → approve or reject (not
  the requester) → recorded as done by an approver (date not in the future, recipient,
  optional amount with its currency). Refused while maintenance is open. Completion ends
  custody and assignments, sets the stage to *disposed* (`Lifecycle::dispose`, the only way
  there) and availability to inactive. Nothing is deleted.
- **Verification counts** (`Verifications`, `VC-…`): scope is a location (with the places in
  it), a department and/or a category; each asset is found, missing, damaged or found
  elsewhere (missing and damaged need a note); unexpected assets are added by code,
  barcode or label code. Closing needs every asset checked. It keeps a summary, raises one
  issue per missing (high) or damaged (medium) asset, saves the conditions seen, and moves
  assets found elsewhere when the closer chooses. An unexpected asset is noted, not moved.
- **QR labels** (`AssetQr`): a 32-character random token per asset, made on first use. The
  label holds only `…/logbook/a/{token}`, which goes through sign-in and the workspace
  (host) before the asset page's own checks. Replacing a label invalidates the old one.
  The printable labels page shows the code and the asset code only; drawn in the browser
  (`qrcode` npm package).
- **Documents** (`AssetDocuments`): document files on an asset get a type, a reference,
  issue and expiry dates. Expiry reminders (`log_reminders`, subject `document`) go 30 days
  and 7 days before and on the day at 08:00 workspace time, to the responsible person and
  asset managers. Expired / soon / valid badges.
- **Costs** (`AssetCosts`): per currency, never converted or added across currencies.
  Covers purchase cost, completed or verified maintenance cost, and other expenses
  (insurance, licence, tyres, parts, outside repair, cleaning, rent, other). Asset managers
  record and remove expenses, and removal is audited. The Asset costs report filters by
  category and period.
- **Web:** asset page Transfers tab (with disposal) and Costs tab; Documents and QR label in
  Photos & documents. New pages: Transfers, Verification counts (list and count), QR
  labels, Asset costs. New navigation entries.
- **Tests:** `tests/Feature/AccountabilityTest.php` (7 tests). Full suite 341 passed,
  2 skipped; tsc, Pint and Prettier clean. PHPStan 81, which is the baseline 80 plus the
  existing `PresentsWork:178` warning counted for the new controller.
- **Not in phase 3:** phone screens and camera scanning (phase 4); verification by
  scanning on the phone; labels for monitored locations; cost conversion of any kind.

## 10. Phase 4 as built (2026-11-28, local, uncommitted)

- **Migration** `2026_11_28_600000_asset_phone_keys` (additive): `client_key` on
  `log_exceptions` and `log_maintenance`, unique per workspace.
- **Shared issue service:** `Exceptions::raiseOnAsset` raises an issue on an asset from the field,
  with no logbook needed. Rental damage (ADR-0035) and phone reports both use it. A restriction
  settles the asset's availability.
- **Phone API** (`/api/v1`, `Api\AssetController` and `AssetPhone`):
  - `GET assets`: my assets (in my custody, assigned to me today, or on a transfer approved to
    me), each with its role and open issues, plus the open counts for people who verify.
  - `GET assets/{id}` and `GET assets/scan?code=…` return the asset's state, custodian, open
    issues and maintenance, documents expiring in 30 days, rental state, the open transfer
    (with whether I can receive it), the linked writable sheets for inspections, and what I may do.
    - A scan accepts the label's scan address (`…/a/{token}`), the bare token, a code or a barcode.
    - It resolves only inside the signed-in workspace; another workspace's token is a 404.
  - `POST assets/{id}/issues`: allowed for the custodian, today's assignee, task managers,
    asset managers and issue resolvers.
  - `POST assets/{id}/maintenance`: needs maintenance.request.
  - Both POSTs carry the phone's `key`; a resend returns the same record.
  - `POST transfers/{id}/receive`: repeating my own receipt is the same answer; a transfer that is
    not approved gets 409.
  - `GET verifications`, `GET verifications/{id}`, `POST …/items/{item}` and `POST …/found` (by
    scanned code: an expected asset is marked found, an unexpected one is added).
    - These need assets.verify; a closed count gets 409.
  - `me.can` gains `rentals`, `verify` and `requestMaintenance`, so the phone shows only what
    applies.
- **Web asset dashboard** `resources/overview` (Asset dashboard, first in Asset management):
  - Totals: in service, out of service, open maintenance, no custodian today.
  - Pending transfers, counts, disposals and rentals.
  - Breakdowns by stage, availability, condition and category, drawn as solid bars.
  - Attention lists: out of service, high and critical issues, overdue maintenance, documents
    expiring in 30 days.
  - The asset reports grouped in one panel (asset readings, costs, rentals, counts, transfers,
    QR labels), each shown only to those who may open it.
- **Phone** (logbook-mobile-app, `expo-camera ~57.0.6`, config plugin with camera text and no
  audio):
  - Screens: My assets, Scan a label (camera plus typed code), the asset page (report issue, ask
    for maintenance, confirm receipt, start an inspection with the asset already chosen), a count
    (scan to mark found, answer each asset), and Rentals today (handover and return with
    condition, meter, reading, damage).
  - Menu group "Assets".
  - The field outbox (`logbook/field-actions.ts`) keeps every action encrypted per workspace and
    person. Each action's id is the server key. Offline and server errors retry with backoff; a
    409, 403 or 422 is kept and marked until dismissed. A double tap queues once, and a count
    item answered again sends the last answer.
  - My assets are cached to read offline. The outbox flushes every minute, on reconnect and on
    returning to the app.
- **Tests:**
  - Server: `tests/Feature/AssetPhoneTest.php` (5). Full suite 363 passed, 2 skipped.
  - Phone: `field-actions.test.ts` (5). Jest 69 passed.
  - tsc, Pint, Prettier and expo lint clean; PHPStan 82 (unchanged).
- **Not run:**
  - The phone screens have not been opened on a device or emulator. Scanning needs a new native
    EAS build, because expo-camera is a native module.
  - The web asset dashboard has not been checked in a browser.
- **Not in phase 4:** photos on phone issue reports (they are added on the web); closing or
  reconciling a count on the phone (done on the web); labels for monitored locations.
