# ADR-0033: Miles Logbook — people, vehicles, issues and maintenance on the log sheet core

- **Status:** Accepted (2026-11-27). Owner chose: D1 Logbook personnel profile, D3 trip = entry,
  D2 four new roles + six permissions, phase by phase with a report after each (D6). D4/D5 as proposed.
- **Source:** the owner's brief "Operational Log Sheets, Vehicle Management and People
  Management Refinement" (2026-11-27).
- **Builds on:** ADR-0025 (Logbook), 0026 (operations), 0027 (recurrence), 0028 (GPS),
  0029 (investigations), 0030 (recording modes, shifts, fuel), 0031 (assets, templates),
  0032 (vehicle trips, assignments, stops).

## 1. Principle

Log sheets stay the product. Every new capability is either:

- **a view over the log sheet engine** (vehicle log sheets, driver reports, inspections, fuel,
  handovers, cleaning, tyres: all of them are entries on published template versions), or
- **a small explicit domain record**, used only where state transitions, approvals, safety or
  reporting need relational integrity: personnel profile, vehicle state, issue lifecycle,
  maintenance record, document expiry.

No second entry engine, no second asset register, no second sign-in, no ledger, no workshop ERP.

## 2. Audit: what exists today (logbook-app, logbook-mobile-app, catalog 1.4.0)

| Area                            | State                | Where / notes                                                                                                                                                                                         |
| ------------------------------- | -------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| SSO, workspaces, tenancy        | **Done**             | Central OIDC via platform-client; `TenantSchema` composite keys; IsolationTest                                                                                                                        |
| Logbooks, sheets, versions      | **Done**             | Immutable published versions; entries keep their version (ADR-0025)                                                                                                                                   |
| Form builder                    | **Mostly**           | 13 field types, conditions, units, normal range, exception rules. **Missing:** sections, calculated fields                                                                                            |
| Recording modes                 | **Done**             | `on_demand`, `scheduled`, `event` in `log_sheet_versions.recording` (ADR-0030)                                                                                                                        |
| Entries, reviews, revisions     | **Done**             | Append-only revisions and reviews; no self-review                                                                                                                                                     |
| Schedules, occurrences, shifts  | **Done**             | On time / late / missed / excused; multi-time schedules; shifts                                                                                                                                       |
| Tasks, recurring, verification  | **Done**             | `log_tasks`, `log_task_series`; verify by another person                                                                                                                                              |
| Exceptions (issues)             | **Partial**          | `log_exceptions`: statuses open/in_progress/resolved/closed, severities low/medium/high/critical, auto from readings. **Missing:** categories, assignment owner + deadline, review/verify lifecycle, links to trip/inspection, safety effect on the asset |
| Investigations                  | **Done**             | ADR-0029, evidence + notes                                                                                                                                                                            |
| Assets (resources)              | **Partial**          | One register `log_resources` + categories → types, template snapshot, metadata, responsible, location, status active/inactive/retired. **Missing:** photos/documents, department, acquisition date, operational status (available/restricted/…) |
| Asset templates / packages      | **Partial**          | Code starters (ACT, GEN, VEH, TMP, INS, MNT, PMP, INC, ITM) + org templates; asset ↔ sheet links. **Missing:** multi-sheet packages applied idempotently, preview, enable/disable per sheet |
| Vehicle trips                   | **Partial**          | Trip = event entry with start/end, odometer, fuel, stops, dispatch, GPS route linked to car (2026-11-27). **Missing:** one-active-trip-per-vehicle/driver guard, odometer continuity flag, unsafe-vehicle block |
| Driver assignments, dispatch    | **Done**             | `log_resource_assignments` (dated, history), `log_dispatches` (ADR-0032)                                                                                                                              |
| Fuel                            | **Partial**          | Fuel rates, meter events, estimates (ADR-0030). **Missing:** fuel purchase record with price/currency/station as a reportable view                                                                    |
| Maintenance                     | **Missing**          | Only a MNT starter sheet. No request → approval → work → verification record                                                                                                                          |
| Preventive maintenance          | **Missing**          | Schedules are time-based only; no mileage/hours thresholds                                                                                                                                            |
| Documents + expiry              | **Missing**          | Attachments exist on entries/tasks only                                                                                                                                                               |
| People                          | **Partial**          | People page lists Central members, invites/cancels via Central, roles, pending logbook access. **Missing:** personnel profile (employee ID, phone, supervisor, position, driver licence), people without login, profile page |
| Departments                     | **Read-only mirror** | Central owns departments (`Departments::all()` via PlatformApi); Logbook only reads and scopes access                                                                                                 |
| Job positions                   | **Missing in Logbook** | Central has a `positions` table; Logbook does not read it                                                                                                                                          |
| Roles & permissions             | **Partial**          | 10 permissions, 6 roles, scopes organization/branch/department. **Missing:** asset/vehicle/maintenance/issue-resolve/export permissions; driver/technician/inspector roles                           |
| Notifications, push, email      | **Done**             | Bell, email, FCM (push off until Firebase); dedup by delivery keys                                                                                                                                    |
| Reports                         | **Partial**          | Entry reports, actionable issues report, fuel/activities, stops CSV, routes GPX. **Missing:** people/department compliance, vehicle utilisation/cost/downtime, maintenance reports                    |
| Audit trail                     | **Done**             | Append-only `log_audit_events`                                                                                                                                                                         |
| Phone app                       | **Partial**          | Offline entries (outbox, idempotent ids), tasks, reviews, trips + GPS, planned trips. **Missing:** report issue, my vehicles, profile/assignments, maintenance status                                 |

**Duplication found:** none significant. Two naming overlaps to settle: "Resources" (code) vs
"Assets" (brief) — the UI already says assets in places; "Exceptions" vs "Issues".

## 3. Decisions

### Settled by the brief and the codebase

1. **One asset register.** A vehicle is a `log_resources` row in the Vehicles category, with a
   1:1 `log_vehicle_details` row for vehicle-only attributes (registration, VIN, engine, year,
   fuel type, tank, transmission, ownership, odometer at registration).
2. **Central stays the identity and organisation source.** Invitations, memberships, departments
   and positions are Central's; Logbook reads them through PlatformApi. No password, no auth
   table.
3. **Log sheet engine for observations.** Driver reports, inspections, fuel purchases, handovers,
   cleaning, tyres, condition reports and expenses are log sheets in a **Vehicle package**.
   Reports read their fields through the existing field-role mapping (ADR-0030 `activity`,
   ADR-0031 subject) plus new field roles (e.g. `fuel_litres`, `amount`, `currency`).
4. **Issues extend exceptions**, not a new table: add category, owner, deadline, safety flag,
   source links and the lifecycle below. "Issues & Exceptions" in the menu.
5. **Maintenance is a new record** `log_maintenance` (request → approved → in progress →
   completed → verified), linked to one or more issues and optionally to tasks. Costs with
   currency; no parts inventory, no ledger.
6. **Vehicle availability is derived**, with one stored override: `log_resources.operational_status`
   (available / restricted / under_maintenance / out_of_service / inactive) changed only through
   audited transitions; "in use" is derived from open trips; "maintenance due" is a separate flag.
7. **No continuous tracking.** GPS stays opt-in per trip (ADR-0028).

### Owner decisions needed

- **D1 — Personnel without a login.** Proposed: a Logbook `log_people` profile per person per
  workspace (`user_id` nullable, unique when set), holding employee ID, phone, position,
  supervisor, employment status and driver licence. A person without login can be named in
  entries (driver, assignee) but cannot submit, review or approve.
- **D2 — New catalog roles.** Proposed catalog 1.5.0: keep the 6 roles, add **Driver**,
  **Technician**, **Inspector**, **Supervisor**, and new permissions `logbook.assets.manage`,
  `logbook.vehicles.operate`, `logbook.issues.resolve`, `logbook.maintenance.request`,
  `logbook.maintenance.approve`, `logbook.reports.export`. Needs the catalog re-published to
  Central (local and prod).
- **D3 — Trip record.** Proposed: keep **the trip entry** as the single source of truth
  (ADR-0030 "entry is the session"), add server guards (one open trip per vehicle and per
  driver, odometer continuity, unsafe-vehicle block) and an offline conflict state on the phone.
  The alternative, a separate `log_trips` table, duplicates the entry.
- **D4 — Issue lifecycle.** Proposed: reported → under_review → assigned → in_progress →
  resolved → closed (verified), plus deferred, duplicate, rejected, reopened. Old rows map
  open→reported, in_progress→in_progress, resolved→resolved, closed→closed.
- **D5 — Preventive maintenance by mileage/hours.** Proposed: `log_maintenance_plans` (interval
  days and/or km and/or hours, whichever first) evaluated from odometer/hour readings already in
  entries; produces one upcoming maintenance + notification, never duplicates.
- **D6 — Order.** The brief's 5 phases, with the phone work done inside each phase (not all at the
  end), so drivers get each feature when its server side ships.

## 4. Phases (each: migrations additive, tests, report, then next)

1. **Foundation:** navigation regrouped (Recordkeeping · Assets & Vehicles · Operations · People
   & Organisation · Administration); personnel profiles + profile page; positions from Central;
   catalog 1.5.0 roles/permissions; asset fields (department, acquisition, photos, documents,
   operational status); template packages applied idempotently.
2. **Vehicles:** vehicle details; Vehicle Management area (filtered views); Vehicle package (15
   sheets per §12 of the brief); trip guards; daily driver report pre-filled from trips/fuel;
   fuel purchase view; inspections with Good/Defective/N/A → issue.
3. **Issues & maintenance:** issue lifecycle + categories + safety restriction and clearance;
   maintenance records, approvals, verification; preventive plans; notifications.
4. **Reports & documents:** people/department compliance, vehicle utilisation/cost/downtime,
   maintenance and asset reports, export permission; documents with expiry reminders; incidents
   and handovers (custody after acceptance).
5. **Phone:** home (My vehicles, Report issue), profile/assignments, issue + maintenance status,
   offline conflict reconciliation, end-to-end tests.

## 5. Out of scope (from the brief)

Fleet ERP, dispatch system, rental, HR/payroll, workshop ERP, spare-parts stock, accounting,
continuous GPS surveillance.

## 6. Risks

- Catalog changes need Central re-publish and role re-sync on prod (see retire-role tooling).
- Exceptions lifecycle change touches reports (IssuesReportTest, ActionableReportsTest).
- Phone features need native EAS builds already pending; push stays off until Firebase exists.
