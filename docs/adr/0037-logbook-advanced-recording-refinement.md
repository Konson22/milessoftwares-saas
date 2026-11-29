# ADR-0037: Advanced Logbook and log sheet refinement (Miles Assets)

- **Status:** Accepted (2026-11-28) with D1–D6 as decided in §4. Built phase by phase.
- **App:** logbook-app (sold as Miles Assets; code, routes and catalog stay `logbook`). Phone:
  logbook-mobile-app.
- **Brief:** `docs/briefs/miles-assets-advanced-logbook-refinement.md` (47 sections, 6 phases),
  pasted 2026-11-28 and saved here so it is not lost.
- **Builds on:** ADR-0025 (Logbook), 0026 (operations, `show_if`), 0027 (recurrence),
  0028 (GPS), 0029 (reports, investigations), 0030 (recording modes, shifts, fuel),
  0031 (asset templates), 0032 (vehicle trips), 0034–0036 (asset platform, rentals, bookings).

## 1. Audit: what exists (brief §2 classes: working / incomplete / to refine / missing / duplicated / obsolete)

| Brief area | Class | Where | Note |
|---|---|---|---|
| §5 Logbook → sheet → version → entry | **Working** | `Logbooks`, `Sheets`, `LogSheetVersion`, `Entries` | versions are immutable; an entry keeps its version |
| §5 Template (reusable config) | **Working** | `StarterTemplates` (9), `AssetTemplates`, duplicate sheet | starters are code, not workspace data |
| §6 Logbook categories | **Missing** | — | logbooks have no category; asset categories exist (`ResourceCategory`) but are for assets |
| §7 Sheet: name, code, description, instructions, review, status, published version | **Working** | `LogSheet` | |
| §7 Sheet: category, effective from/to, notification and display settings | **Missing** | — | |
| §7 Sheet: assigned users and departments | **Incomplete** | logbook access (`logbook_access`), schedule `responsible_id` | access is per logbook; no per-sheet assignment |
| §7 / §16 Associated assets, categories, vehicles, locations | **Working (assets)**, **missing (locations, departments, projects)** | `log_sheet_resources`, `SheetAssets`, field `resource_type` | |
| §8 Scheduled, event, on-demand | **Working** | `Recording::MODES` | |
| §8 Shift-based | **Working (optional/required shift on entries)** | `Shifts` | no "shift responsibility" for expected entries |
| §8–9 Session-based | **Incomplete** | entry-as-session (ADR-0030 §4.4: `activity_started_at/ended_at`, opening and closing readings), trips (ADR-0032) | no pause/resume, intermediate readings, operator handover, or conflict check for exclusive assets outside trips |
| §10 Visual builder with live preview | **Working** | `sheets/show.tsx` | no sections, no drag between sections |
| §11 Field types | **Working (13)**, **missing**: sections/headings, signature, location field, rating/condition, checklist, reference to rental/booking/entry, table (repeating rows), calculated, system fields | `Fields::TYPES` | |
| §12 Field configuration (required, help, default, limits, normal range, unit, summable) | **Working** | `Fields::SETTINGS` | missing: regex/length patterns per type, read-only, per-asset thresholds |
| §13 Conditional logic | **Incomplete** | `show_if {field, in}`: one condition, "is one of", show only | missing: operators (=, ≠, >, <, ≥, ≤, contains, empty, between), AND/OR, "require when", "warn when", cycle check |
| §14 Calculated fields | **Missing (generic)** | `Calculations` is fuel only (ADR-0030 snapshot) | no formula fields |
| §15 Repeating rows | **Missing** | — | |
| §16 Entry from asset profile pre-fills the asset | **Working** | `AssetPhone::detail` sheets, `start(sheet, {resourceId})` | from a rental, booking or check-out: **missing** (phase 4 of ADR-0036 lists the entries, it does not pre-fill) |
| §17 Assignments and responsibility models | **Missing** | — | one `responsible_id` per schedule; `resource_id` per schedule (asset) |
| §18 Schedules (daily/weekly/monthly, several times a day, overnight, late window, reminders, pause/resume/end) | **Working** | `Schedules`, `Recurrence` | missing: every N hours/days, fortnightly, quarterly, "on asset use" |
| §19 Expected occurrences (open/completed/late/missed/excused, explicit link) | **Working** | `ScheduleOccurrence` | per-asset and per-person generation only via one schedule per asset |
| §20 Entry metadata (who, when written and happened, device, location, shift, asset) | **Working** | `Entry` | |
| §21 Review (separation of duties, version-bound, returned → resubmitted) | **Working** | `Entries::review` | missing: multi-level review |
| §22 Corrections keep history | **Working (before review)**, **missing (after review)** | `log_entry_revisions` | a reviewed entry cannot be corrected; no "correction request" |
| §23 Versioning | **Working** | | missing: "effective from", retire old version |
| §24 Industry packages | **Incomplete** | 9 starters, asset templates | no package (logbook + sheets + schedules) installed together |
| §25 Automatic exceptions | **Working** | `raise_exception`, `exception_values` | missing: "create maintenance request", "notify", "restrict asset" actions |
| §26 Thresholds | **Incomplete** | per-field normal range | missing: per-asset/category thresholds, warning vs critical bands |
| §27 Display formats: form | **Working** | | |
| §27 Table, calendar, timeline, session, measurement, print | **Incomplete** | Reports has table, timeline, trends, map, PDF (ADR-0029) | no per-sheet table/calendar view; no session view |
| §28 Configuration lifecycle (draft → published → archived) | **Working** | | |
| §29 Logbook dashboard | **Working** | `home.tsx` | |
| §30 Reports: submission, user, department, asset, measurement, review, exception | **Working (most)** | `Reports`, `Issues`, `Trends` | department report and session report **missing** |
| §31 Configurable (saved) report definitions | **Missing** | — | |
| §32 Reporting accuracy (summable, once-counted fuel, timeliness apart from review) | **Working** | ADR-0029/0030 | |
| §33–35 Asset, vehicle, rental, reservation, maintenance integration | **Working (largely)** | ADR-0031–0036 | pre-fill from a check-out or rental is missing (see §16) |
| §36 People, departments, permissions | **Working** | Central roles, `Departments`, `Person` | no "position" assignments for sheets |
| §37 Notifications and reminders | **Working** | `Notifications`, `Reminders`, push | |
| §38–39 Phone, offline, sync, conflicts | **Working** | `sync.ts`, outbox, kit | the phone renders only today's field types and `show_if`; every phase that changes the definition must ship its phone renderer in the same phase |
| §40–41 Integrity, tenant isolation, audit | **Working** | append-only triggers, `TenantSchema` | |

### Duplicated or obsolete

- **Two "starter" catalogues:** `StarterTemplates` (log sheets) and `AssetTemplates` (asset types).
  They are different things and stay; the brief's "template packages" join them as bundles (§3 A8).
- **Navigation:** Reports appears four times (Reports & analytics, Asset costs, Booking report,
  Rental report); "Missing entries" is a filter of Schedules, and "Activity history" is the Audit
  trail. Keep one page each, reached from the brief's groups (§3 A1).
- **Fuel calculations** (`Calculations`) are a special case of calculated fields. They stay as they
  are (their snapshot and rates are audited figures); the formula engine does not replace them.
- **Obsolete:** the docs (`logbook-app/docs/*.md`, `miles-logbook-features.md`) predate
  ADR-0030–0036 (13 field types, no assets). Rewrite in phase 5.

### Bug found during this audit (fixed 2026-11-28)

`log_sequences.code` was `varchar(12)`. "investigation" (ADR-0029, **deployed**), "asset_request"
and "asset_checkout" (ADR-0036) are longer, so the first reference of each failed on PostgreSQL
("value too long"). SQLite, used by the tests, ignores the length. Migration
`2026_11_29_500000_widen_log_sequence_codes` makes it 40 (non-destructive). A unit test now checks
every sequence code. **Production: investigations cannot be opened until this is deployed.**

## 2. Principles kept (brief §3, §46)

One entry engine, one builder, one version system, one schedule engine, one review, one issue
system, one report layer, one database, one web app, one phone app. Definitions live in the
immutable sheet version (fields json), so every new behaviour (logic, formulas, rows) is versioned
for free and an entry keeps the rules it was written under. The server re-validates and
re-calculates everything; the phone is a renderer of the same definition. No user code is ever
executed. No money.

## 3. Proposed design

- **A1. Navigation** (brief §4), inside the existing sidebar:
  - **Overview:** Dashboard; My work (tasks, due entries, active sessions in one page).
  - **Recordkeeping:** Logbooks (with their sheets); Entries (tabs: all, mine, drafts).
  - **Configuration:** Templates (starters and packages); Schedules; Assignments.
  - **Monitoring and control:** Reviews; Issues; Missing entries (Schedules, missed); Reports;
    Activity history (audit trail).
  - The asset groups stay as built. Each page appears once, by permission.
- **A2. Logbook categories:** `log_categories`, per workspace, seeded with the brief's list, plus
  custom ones; logbooks and sheets carry an optional category for filtering and packages. No
  per-category module.
- **A3. Field definition, version 2** (in the version's `fields` json, additive; old versions read
  as today):
  - **Sections** (`type: section`, a heading with an optional description).
  - **New types:** `checklist` (items pass/fail/n.a.), `rating` (condition scale), `signature`,
    `location` (a GPS point), `reference` (a rental, booking, check-out, entry or task),
    `calculated`, `table` (repeating rows). System fields (who, when, device) stay on the entry,
    not in the form.
  - **Settings:** read-only, pattern for text, warning band beside the normal range, per-asset
    thresholds (A7).
- **A4. Rules** (replaces `show_if` for new versions; `show_if` keeps working):
  `rules: [{when: {all|any: [{field, op, value}]}, then: show|require|warn}]` with the operators
  =, ≠, >, <, ≥, ≤, contains, is empty, is not empty, between, is one of.
  - A hidden field is not asked, not required, does not raise exceptions, and its value is
    dropped on save (today's rule, kept).
  - Cycles and references to later or unknown fields are refused at publish.
  - One evaluator, specified once, implemented in PHP and TypeScript and checked against one
    shared table of test cases (`tests/fixtures/rules.json`) run by Pest and Jest.
- **A5. Calculated fields** (see D1): structured operations, not free text:
  - difference, sum, average, minimum, maximum, count, product, ratio, percentage, round;
  - duration between two date/times; over fields or a table column.
  - A unit check, an explicit "missing" result (never 0), "cannot divide by zero", fixed decimal
    places.
  - Stored in the version; computed on the phone for display and always recomputed on the
    server at save and submit. The server value wins.
- **A6. Repeating rows** (see D2): a `table` field with columns (any simple type, rules per row,
  calculated columns), minimum and maximum rows, column totals, averages, minimum and maximum.
  - Each row has a stable id.
  - Stored inside the entry's values, so revisions, review and audit apply unchanged.
  - Not used where a row needs its own custody, approval or issue (the brief's own limit).
- **A7. Thresholds:** optional per asset or category for a sheet's number field (warning and
  critical bands) in `log_sheet_thresholds`, falling back to the field's normal range. Exceptions
  use the band.
- **A8. Template packages:** a package installs a logbook, its sheets (from starters), schedules
  and assignments in one step. Vehicle, generator, cold storage, security, rental, ICT,
  facilities and general first.
- **A9. Assignments and responsibility** (see D4): `log_sheet_assignments` (sheet, who: user /
  department / position / custodian / operator / location / asset / shift, from, to, active)
  plus a responsibility model on the schedule: individual, shared, per asset, per department, per
  shift.
  - Occurrence generation reads the model. Shared work gives one occurrence that anyone assigned
    completes (no duplicates). Per-asset work gives one per asset. Individual work gives one per
    person.
  - Today's schedules become "shared" (one occurrence, the responsible person reminded), so their
    figures do not change.
- **A10. Sessions** (see D3): keep entry-as-session. Add `log_session_events` (pause, resume,
  intermediate reading, observation, handover with the receiver's confirmation) on the session
  entry.
  - An exclusive asset (vehicles, or a booking rule saying so) refuses a second open session.
  - Trips stay the vehicle source; a vehicle session is the trip's entry, not a second record.
  - The phone keeps a session open across restarts (already true for trips) and never ends it by
    itself.
- **A11. Corrections after review:** a "correction request" on a reviewed entry: the author (or a
  manager) gives the reason, a new revision is written, and it is reviewed again. The previous
  reviewed revision stays visible. Nothing is overwritten.
- **A12. Context pre-fill:** starting an entry from a check-out, booking, rental item or trip
  fills its asset, booking or rental reference and opening reading; the entry is linked
  (`context_type/context_id`) and appears on that record and in the asset history.
- **A13. Views and reports:**
  - **Per-sheet views:** table (columns = fields, rows = entries), calendar (by day, with
    expected and missed), timeline, session view (open, closed, duration, usage), measurement
    view (a number over time with its bands), print (paper-like sheet, a week per page).
  - **Reports:** a department report and a session report.
  - **Saved report definitions** (`log_report_definitions`): filters, columns, grouping and
    period; private or shared. No BI tool.
- **A14. Phone:** every phase ships the phone renderer for what it adds (rules, formulas, rows,
  sections, new types, sessions). An old phone build that receives a version it cannot render
  says "Update the app to fill this sheet" instead of sending a wrong entry. The kit carries the
  definition version number.

## 4. Open decisions (need the owner)

- **D1. Formulas: structured or typed expressions?** *Recommended: structured* (choose an
  operation and its fields). It covers every example in the brief §14, cannot fail to parse, and
  is identical on web and phone. Typed expressions (`closing - opening`) need a parser in PHP and
  TypeScript kept in step.
- **D2. Repeating rows: inside the entry or in their own table?** *Recommended: inside the
  entry's values* (one revision, one review, one audit, works offline as today). A separate table
  only pays when rows need their own lifecycle, which the brief excludes.
- **D3. Sessions: extend entry-as-session (ADR-0030) or a new session record?** *Recommended:
  extend.* A new record would be a second source of truth beside entries and trips.
- **D4. Responsibility models: all five now, or individual + shared + per-asset first?**
  *Recommended: all five on one generator,* with department and shift resolving to "any member of
  it" (no duplicates).
- **D5. Multi-level review** (brief §21 mentions it): *Recommended: defer.* It is not in the
  brief's phase list and today's single review with separation of duties holds.
- **D6. Projects:** free text, as decided for ADR-0036 D4. *Recommended.*

### Decided (2026-11-28)

- **D1 → structured** operations. **D2 → rows inside the entry.** **D3 → extend
  entry-as-session** with session events. **D4 → all five** responsibility models on one generator.
  **D5 → deferred.** **D6 → free text** (default, not asked).

## 5. Phases (each: additive migrations, phone in the same phase, tests, report)

1. **Foundation** (built 2026-11-28, uncommitted: migration `2026_11_30_100000`, `SheetAssignments`, `LogCategories`, Assignments page, nav regroup, `SheetAssignmentsTest` 9 tests; the phone needed no change, its due list is filtered on the server; Templates/packages and Active sessions nav items come with phases 3–4). Navigation (A1), logbook categories (A2), sheet settings (category,
   effective from/to), assignments with responsibility models (A9, D4) and occurrence generation
   on them; existing schedules migrated to "shared" with figures unchanged; permission matrix.
2. **Builder and engine** (built 2026-11-28, uncommitted: `FormLogic` + identical TS copies `resources/js/lib/form-logic.ts` / phone `src/logbook/form-logic.ts`, shared case table `tests/fixtures/form-logic.json` run by Pest and jest; types section, checklist, rating, signature, location, calculated, table; builder rule/calculation/column editors; kit sends `engine`; from this build a phone refuses a newer engine with "Update the app to fill this sheet" (builds already installed cannot fill the new types, and the server re-checks every entry, rules included). The `reference` type moves to phase 3, with the sessions it points at.) Sections, new field types, rules (A4), calculated fields (A5, D1),
   repeating rows (A6, D2), publish-time checks (cycles, unknown fields, units), the shared
   test-case table run on both sides; phone renderer; the "update the app" guard (A14).
3. **Recording** (step a built 2026-11-29, uncommitted: migration `2026_12_01_100000_session_events`, `Sessions`, `log_session_events`, `log_entries.held_by/paused_seconds`, booking policy `exclusive_use`; web session panel; phone `SessionCard`, offline events, online handover, "Handed to you" list; `SessionsTest` 4 tests. The one-asset guard counts open web sessions, finished entries and live trips: a phone session offline is refused only when it syncs. Step b built 2026-11-29: `log_entry_corrections` (migration `2026_12_01_200000`), `Entries::requestCorrection` by the author or a logbook manager, back to returned, resubmission a new revision always reviewed again; `EntryCorrectionsTest`. Step c built 2026-11-29: `EntryContexts`, `log_entries.context_type/context_id` (migration `2026_12_01_300000`), start from a check-out, booking, rental item or trip (`entries/new?context=checkout:<id>`; asset, opening reading and reference filled; same asset enforced), entries listed on check-outs and rental items; `reference` field type (`refers_to`: rental, booking, checkout, entry, task; value is the record's code, checked to exist; engine 2); `EntryContextsTest`. Phone sends `context` and fills `reference`, but has no screen starting from a record yet. Step d built 2026-11-29: `Recurrence` hourly (schedules only, 1/2/3/4/6/8/12 h, saved as a day of readings), every_n_days, fortnightly, quarterly for schedules and task series, counted from the start date; `interval` column, frequency widened to 16 (migration `2026_12_01_400000`); `ScheduleFrequenciesTest`. Phase 3 complete, uncommitted.) Sessions with events, pauses, handover and the exclusive-asset guard (A10, D3);
   corrections after review (A11); context pre-fill from check-outs, bookings, rentals and trips
   (A12); schedule frequencies (every N hours/days, fortnightly, quarterly).
4. **Operations** (step a built 2026-11-29, uncommitted: `log_sheet_thresholds` + `log_exceptions.threshold_id/band` (migration `2026_12_02_100000`), `Thresholds` (asset > type/category > sheet, else the field's normal range), raised in `Exceptions::fromSubmission`; actions at the warning band or past a critical limit: restrict or take out of service, maintenance request with the issue linked (urgent when critical), notify up to 10 people; Thresholds card on the sheet page; `ThresholdsTest`. Server-side only: the phone's live range hint still uses the field's normal range. Step b built 2026-11-29: `Packages` (vehicle, generator, cold storage, security, rental, ICT, facilities, general) install a logbook with its category, sheets from the starters (published with default schedules, or drafts), assignments to the assets' custodians or operators and to the chosen department; taken codes move to the next free one (INS2); three new starters (security patrol, visitor log, rental condition check: 12 now); Packages page from Logbooks; `PackagesTest`. Phase 4 complete, uncommitted.) Thresholds (A7) and automatic actions (maintenance request, notify, restrict
   asset); template packages (A8), high-priority set first.
5. **Views and reports** (step a built 2026-11-29, uncommitted: `SheetViews`; Reports views Calendar (month, entries, flagged, expected met/late/missed; a day opens the table), Sessions (open first, duration less pauses, usage and fuel), Measurement (one number field over time, dots by band, limit lines from the asset's threshold, else sheet-wide, else the normal range); `reports/sheet.pdf` prints a sheet a page per week with a sign-off line; view links on the sheet page; `Thresholds::forAsset`; `SheetViewsTest`. Step b built 2026-11-29: `DepartmentReports`; Reports view Departments (a row per Central department of its logbooks, whole workspace its own row: logbooks, sheets, entries, awaiting review, returned, expected/on time/late/missed and on-time rate, open and critical exceptions, overdue tasks, totals); session report under Sessions (closed sessions by asset and by person: count, time less pauses, km, running hours, fuel); both as CSV/PDF via `reports/{departments|sessions}.{csv|pdf}`; `DepartmentReportsTest`. Step c built 2026-11-29: `log_report_definitions` (migration `2026_12_02_200000`), `SavedReports`: name, view, checked filters, period (fixed dates, or rolling: today, last 7/30 days, this week/month/year, last month, worked out on opening), view options (month, field), private or shared with every reader of reports; opening runs the reader's own reach; author or Logbook manager changes or removes; audited; bar on Reports (open, save, update with these filters, remove); `SavedReportsTest`. Columns and grouping are those of the chosen view, not chosen per report. Step d built 2026-11-29: logbook-app/docs rewritten for ADR-0032..0037: 01 overview (availability: live vs built), 02 sheets and entries (packages, modes, 16 field types, rules, calculations, tables, thresholds, 12 starters, sessions, corrections, record contexts, every report view, print, saved reports, menu groups), 03 operations (frequencies, assignments and responsibility), 04 phone (menu groups, sessions, update guard, assets/scan/bookings/rentals), 05 access (10 roles, department roles, more separation of duties), new 06 assets, bookings and rentals, customer features page. Phase 5 complete, uncommitted.) (Phase 6 built 2026-11-29: tests/Feature/AcceptanceTest.php runs §45 A-K through the real routes, 10 pass, D is a todo because there is no daily driver report; found and fixed two gaps: failed checks could not restrict their asset (new exception_restriction field setting on yes/no, choice and checklist fields) and a back-dated entry turned a missed occurrence into completed (it is now late, timeliness kept on review). Phone: all field types known, 99 jest tests pass, conflict cases already covered by ApiTest. ADR-0037 complete apart from D, uncommitted.) (Scenario D built 2026-11-29: recording.day_summary snapshots the asset's day into calculation.day at submission (DaySummary: trips, km, odometer, fuel added/estimated, open issues, read from existing entries, never copied); a failed check on an asset with an open issue for the same sheet+field or same field label is linked through log_exception_entries (migration 2026_12_03_100000) instead of opening another, escalating its restriction only upward. AcceptanceTest 11/11. ADR-0037 complete, uncommitted.) Per-sheet table, calendar, timeline, session, measurement and print
   views; department and session reports; saved report definitions; docs rewritten.
6. **Phone and acceptance.** Remaining phone polish, offline and conflict cases, and the brief's
   acceptance scenarios (§45) as one named suite.

Out of scope (§46): a separate form app or database, per-asset entry engines, duplicate trip,
issue or maintenance systems, BI, user code, money, surveillance, IoT.
