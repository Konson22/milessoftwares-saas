# ADR-0036: Asset requests, reservations, check-out/check-in and one availability service (Miles Assets)

- **Status:** Accepted (2026-11-28) with D1–D5 as decided in §3. Phase 1 built 2026-11-28 (§6); phase 2 built 2026-11-28 (§7); phase 3 built 2026-11-28 (§8); phase 4 built 2026-11-28 (§9); phase 5 built 2026-11-28 (§10).
- **App:** logbook-app (the product sold as Miles Assets; the code, routes and catalog stay
  `logbook`). Phone: logbook-mobile-app.
- **Builds on:** ADR-0032 (vehicle trips), ADR-0033, ADR-0034 (asset platform), ADR-0035 (rental &
  hire, operational only).

## 1. Audit: what exists

| Brief area | State | Where | Note |
|---|---|---|---|
| Asset register, categories, types, lifecycle | **Exists** | `LogResource`, `ResourceCategory`, `Lifecycle`, `AssetTemplates` | one register, kept |
| Operational status | **Exists, derived** | `AssetCondition::required/settle`, `Availability::change` | issue restrictions and in-progress maintenance set it; manual changes are allowed and audited |
| Custody (one accountable holder) | **Exists** | `ResourceAssignment` role `custodian`, `Assignments::makeCustodian` | user, person, department or location; dated by day |
| Operator assignment (may use it) | **Exists** | `ResourceAssignment` role `operator`, `Assignments::assetIdsFor/allows` | by day, no time of day |
| Transfers | **Exists** | `Transfers` (request → approve → receive) | custody and location move on receipt |
| Vehicle trips | **Exists** | `Dispatches` (ADR-0032): planned/started/done/cancelled per day | gives the driver the vehicle for that day; **no overlap check** between trips of one vehicle |
| Vehicle details | **Exists** | `VehicleDetail` (licence class required by the vehicle) | **no driver qualifications on people** |
| External reservations / rentals | **Exists** | `Rentals`, `RentalHandovers`, `RentalItem` (ADR-0035) | overlap prevented by row locks in `Rentals::mustBeFree/conflicts`; handover/return per item with readings |
| Internal requests | **Missing** | — | — |
| Internal reservations | **Missing** | — | the only "reservation" is a rental in status `reserved` |
| Check-out / check-in (internal) | **Missing** | — | rental handover/return covers external hires only |
| Shared availability service | **Missing** | — | each workflow checks its own records (rentals check rentals; disposals check rentals and maintenance; dispatches check nothing) |
| Availability calendar | **Missing** | — | |
| Maintenance | **Exists** | `MaintenanceWork`, `MaintenancePlans` (`take_out_of_service` on a plan or record) | plans have due dates, **no planned period**; only in-progress `take_out_of_service` work blocks today |
| Issues and safety | **Exists** | `LogException` restriction `none/restricted/out_of_service`, clearance | critical issues block through the restriction |
| Inspections | **Exists** | log sheets linked to assets (`log_sheet_resources`), entries, schedules | no "required before use" rule |
| Readings | **Exists** | `Fuel::currentReading`, `MeterEvent` (replace/reset/correct), rental opening/closing | reused |
| Accessories | **Missing** | — | |
| People, departments, positions | **Exists** | `Person`, `Departments`, `WorkspaceMember` | no projects in Logbook (Projects is another app) |
| Notifications, reminders | **Exists** | `Notifications` (dedupe key), `Reminders`, `logbook:operations` | reused |
| Phone outbox | **Exists** | entries (`sync.ts`), tasks (`work.ts`), field actions (`field-actions.ts`, ADR-0034 phase 4) | reused |
| Module entitlements | **Partial** | Central grants the whole `logbook` app; `EffectiveAccess::feature()` exists but Logbook reads no feature | **no way today to switch asset features off for a Logbook-only workspace** |

### Gaps and risks found

1. **No shared availability.** A vehicle can be planned on two trips on the same day, and an internal
   operator assignment can overlap a hire-out; nothing checks across workflows.
2. Custody and assignments are **by day**; reservations need **time**. The two must agree on the
   day (ADR-0034 kept custody by day).
3. `operational_status` can be changed by hand. The brief requires that availability is never
   just a field. Future availability must therefore be computed from records, never stored.
4. No feature gating, so "Logbook-only workspaces" cannot be told apart from asset workspaces.

## 2. Decisions proposed

- **A1. One availability service, `App\Logbook\AssetAvailability`.** It answers "can asset X be
  used or reserved from T1 to T2, and if not, why" and "what holds asset X in a window" (the
  calendar). It reads the authoritative records: lifecycle, issue restrictions, blocking
  maintenance, rentals (reserved/active, inbound agreement period), internal reservations,
  check-outs not returned, vehicle trips, open transfers. Every workflow that commits a hold goes
  through `AssetAvailability::claim()`, which locks the asset row (`SELECT … FOR UPDATE`) and then
  re-checks inside the transaction. This is the pattern rentals already use, now in one place.
  Rentals, dispatches and internal reservations all call it.
- **A2. One table of holds: `log_asset_reservations`.** Columns: asset, `source` (`request`,
  `rental`, `trip`, `maintenance`, `manual`), source id, period (UTC, half-open `[start, end)`),
  status, and who the hold is for.
  - Statuses: `tentative` (has `hold_until`), `confirmed`, `active`, `completed`, `cancelled`,
    `expired`. Confirmed and active block; tentative blocks only until `hold_until`.
  - On pgsql, an exclusion constraint (`btree_gist`, `tstzrange` overlap) per tenant and asset on
    blocking rows is the final guard against two managers booking at once.
  - Rental items and dispatches get a reservation row when created, linked back. Existing rows are
    backfilled by an additive migration; nothing is deleted.
- **A3. Requests are separate from reservations.** `log_asset_requests` and `log_asset_request_lines`
  hold a specific asset, or a category with a quantity.
  - Request statuses: draft → submitted → under_review → approved → (partially_)allocated →
    fulfilled/closed, plus rejected, cancelled and needs_info.
  - Allocation creates reservations, one per asset, and keeps the history of substitutions.
  - Approval never changes custody.
- **A4. Check-out and check-in records, `log_asset_checkouts`.** One record per asset release,
  from a reservation (internal) or a rental item (external).
  - It records opening and closing condition, readings, accessories, inspection entry, photos,
    and the releasing and receiving people.
  - Custody changes only on the receiver's confirmation and goes back on check-in, using a
    temporary custodian assignment (`ResourceAssignment`, role `custodian`, with an end).
  - Rental handover/return (ADR-0035) becomes a check-out of the rental's reservation, reusing
    the same service. The rental pages and API stay as they are.
- **A5. Booking policy per category, overridable per asset**, as `log_booking_policies`:
  - usage policy (not bookable / permanently assigned / shared / temporary / internal reservation
    / external rental / both / restricted);
  - approval required, allowed departments and roles, minimum and maximum duration, advance
    period;
  - required check-out and return inspection sheets, accessory checklist, operator licence
    class, extensions allowed, temporary custody, responsible manager.
  - Assets without a policy behave as today: not in the booking workflow.
- **A6. Blocking maintenance.** A maintenance record gets an optional planned period
  (`planned_from`, `planned_to`) and `blocks_use`. Only blocking records, and in-progress
  `take_out_of_service` work, hold the asset. Reminders and plans never block by themselves.
- **A7. Time rules.**
  - Periods are stored in UTC and entered and shown in the workspace time zone.
  - Periods are half-open, so a booking ending at 10:00 and one starting at 10:00 do not
    conflict.
  - Day-based custody and trips count as the whole local day.
- **A8. Overdue never frees an asset.** A check-out not returned keeps holding the asset past its
  end. Later reservations it touches are flagged as "affected", never cancelled automatically.
- **A9. No money.** No amounts, charges, deposits or settlements anywhere, as in ADR-0035.

## 3. Open decisions (need the owner)

- **D1. Module gating.** Should asset requests, reservations and rentals switch on with a Central
  feature key on the Logbook entitlement (e.g. `assets.booking`), so Logbook-only workspaces never
  see them? Or should they stay on for every Logbook workspace and be controlled by permissions
  only?
- **D2. Rentals onto the shared holds.** Should existing rental items be backfilled into
  `log_asset_reservations` (recommended, one source of truth)? Or should rentals stay in their
  own table, with the availability service only reading them?
- **D3. Driver and operator qualifications.** Should they be a simple licence class and expiry on
  `Person` (recommended), or skipped for now?
- **D4. Projects.** Should a project be a free-text field or a reference to the Projects app
  (another app, no live link)?
- **D5. Navigation.** Should "Miles Assets" naming go into the UI now (the app title), or stay
  Logbook until the product is renamed in Central?

### Decided (2026-11-28)

- **D1 → permissions only.** No Central feature key. The new screens and routes are on for every
  Logbook workspace and shown only to holders of the new permissions; the server checks them.
- **D2 → backfill.** Rental items and vehicle trips get rows in `log_asset_reservations` (added,
  nothing deleted). The overlap guard and the pgsql exclusion constraint cover every hold.
- **D3 → licence class and expiry on People.** Allocation of a driver or operator checks the class
  the vehicle or policy requires and refuses an expired licence.
- **D4 → free text.** Project is a typed name or code, with no link to the Projects app.
- **D5 → keep "Logbook" in the UI** until the product is renamed in Central (no answer asked;
  this is the default).

## 4. Phases (each: additive migrations, tests, report, then wait)

1. **Availability foundation.**
   - `AssetAvailability` (current and future, with reasons); `log_asset_reservations` with the
     pgsql exclusion constraint.
   - Booking policies; blocking maintenance periods.
   - Rentals and trips claim through the service, with existing holds backfilled.
   - Tests: overlap, concurrency (two transactions), rental vs internal, maintenance, safety,
     inbound period, trips.
2. **Requests and reservations.** Specific and category requests, approval with reasons and
   more-information, allocation (partial, substitution, operator or driver), reservations,
   extensions (original period kept until approved), the availability calendar (day, week, month,
   asset timeline, details hidden from people outside the department) and notifications.
3. **Check-out and check-in.** A shared release and return with confirmation, readings checked
   against history and meter events, accessories checklist, required inspections, return
   outcomes, issues raised from the return, and overdue returns with affected reservations,
   escalation and resolution.
4. **Operational integration.**
   - Vehicle request → allocation → trip, with driver licence and availability checked.
   - Rentals' handover/return on the shared check-out.
   - Maintenance and safety: affected reservations flagged and managers notified.
   - Entries linked to the active check-out; asset profile timeline and calendar.
5. **Reporting and phone.**
   - Dashboard widgets, with current figures shown apart from future bookings.
   - Reports: requests, reservations, usage (actual vs reserved), custody and returns,
     availability; export and print.
   - Phone: browse bookable assets, request, my reservations, QR check-out and check-in with
     offline observations that stay pending until the server confirms.
   - End-to-end scenarios A–I.

## 5. Out of scope

Money of any kind, public booking portals, full dispatch management, procurement, spare-parts
inventory, payroll, continuous tracking, a generic workflow engine.

## 6. Phase 1 as built (2026-11-28, uncommitted, catalog 1.7.0)

- **Migrations (additive).**
  - `2026_11_28_700000_asset_availability_foundation`:
    - `log_asset_reservations` with check constraints. On pgsql, an exclusion constraint
      `log_asset_reservations_no_overlap` (btree_gist, `tstzrange [)`) covers exclusive holds that
      are confirmed or active.
    - `log_booking_policies`, one per category or per asset.
    - `log_maintenance.planned_from/planned_to/blocks_use`.
    - `log_people.licence_classes/licence_expires_on`.
  - `2026_11_28_700100_backfill_asset_holds`: one hold per non-draft rental item and per trip.
    It can run more than once without duplicating. Overlaps made before this change are kept as
    non-exclusive. Its `down` removes only rental and trip holds.
  - Rolled back and re-run on local pgsql.
- **`AssetAvailability`:**
  - `conflicts`, `claim`, `hold`, `settle`, `expireHolds`, `summary`, `timeline`, `affected`,
    `day`, `moment`.
  - Rules: lifecycle; safety (open out-of-service or critical restricting issues, and running
    out-of-service maintenance, block any period that has not ended); planned blocking
    maintenance; holds (exclusive vs trips vs hire-in windows); hire-in windows (use only inside
    them, never hired out again); booking policy (internal or outbound) where a policy exists.
  - **Overdue:** an active hold past its end blocks every new claim from its start on, until the
    asset is returned.
- **Rentals** replace `mustBeFree` and `conflicts` with `AssetAvailability::claim`.
  `Rentals::syncHolds` keeps one hold per item through reserve, change, cancel, extend, handover,
  return and close.
- **Trips:** `Dispatches::plan` claims the trip's local day, from its time when given, with purpose
  `trip`. Holds follow the trip through planned, started, done, cancelled and reopened.
- **Booking rules:**
  - `BookingPolicies` (`logbook.bookings.configure`, or `logbook.manage`) and the
    `resources/booking-rules` page.
  - The asset page's **Bookings** tab: free now and why not, the next 30 days, the rule, and an
    override for this asset.
  - `GET resources/{resource}/availability` returns at most three months. Viewers without asset or
    rental rights see "Not available" without details, except for their own holds.
- **Maintenance:** "Plan the downtime" (approvers only) lists the bookings it falls on and cancels
  none of them. **People:** licence classes and expiry, with `Person::licensedFor`.
  `logbook:operations` expires tentative holds.
- **Permissions:**
  - `logbook.availability.view`: manager, administrator, supervisor, driver, technician,
    inspector, viewer, auditor.
  - `logbook.bookings.configure`: manager, administrator.
- **Verified:**
  - Pest: 374 passed, 2 skipped. 11 new in `AssetAvailabilityTest`.
  - PHPStan at 82 (unchanged); Pint and tsc clean.
  - Concurrency on local pgsql with two connections:
    - An overlapping insert waits on the open transaction and is refused (55P03 under a 2s lock
      timeout; 23P01 once the first commits).
    - Touching periods, cancelled holds and non-exclusive holds are accepted.
- **Not verified:** the new screens in a browser.
- **Known limits:**
  - Hire-in coverage is checked against a single window, not a union of several.
  - Two trips at the same time on one vehicle are not refused (trips are by day).
  - Open transfers do not block.
  - Licences are recorded but not yet checked; that comes with phases 2 and 4 (allocation and
    driver).
  - Central needs the 1.7.0 catalog imported before deploy.

## 7. Phase 2 as built (2026-11-28, uncommitted, catalog 1.8.0)

- **Migration** `2026_11_29_100000_asset_requests` (additive):
  - `log_asset_requests`, `log_asset_request_lines` (a specific asset, or a category and a
    quantity from 1 to 50) and `log_asset_allocations` (the history of substitutions:
    `replaces_id`, reason, who ended it).
  - `log_reservation_extensions` (the original end is kept until a decision).
  - `log_asset_reservations.handover`.
- **`AssetRequests`:**
  - Drafts, submit (booking rules checked per line: usage, departments, roles, durations, how far
    ahead), review, ask for information (changed and resent by the requester), approve and reject
    with a reason, cancel (releases holds).
  - A rule without approval approves on submission.
  - Nobody decides their own request or extension. Approvers' department reach is applied.
  - Allocation goes through `AssetAvailability::claim`. Each asset becomes a confirmed,
    exclusive hold, with partial allocation, replacement and take-back (reasons kept).
  - The operator's licence class is checked against the rule, or the vehicle's class, on the
    first day.
  - Allocators can book directly (an approved request with the same checks).
  - Extensions: one waiting per hold. Only the added time is claimed on approval. The rule's
    maximum still applies.
  - `sweep()` (in `logbook:operations`):
    - Holds needing no handover complete at their end.
    - Holds needing a check-out that never happened expire.
    - A request closes when nothing current is left.
  - `BookingPolicies::needsHandover`: temporary custody, check-out or return sheet,
    accessories, or a temporary or restricted usage.
- **Calendar:**
  - `AssetAvailability::window` (many assets at once) and `redact` (shared with the asset tab).
  - Full detail goes to asset, rental, booking, approval and allocation holders. Department
    detail goes to `requests.view_department`. Everyone else sees full detail only for their own
    holds (as requester or operator).
  - Maintenance and restrictions are always shown.
  - Page `resources/calendar`: day, week, month and timeline views; filters for kind of asset,
    location, kind of hold, department, person and project.
- **Pages:** `requests` (mine, to review, to allocate, all), the request form (also "Book
  directly"), and the request page (decision, allocate with candidates and why not, replace, take
  back, finish, extensions).
- **Notifications** (category `asset`):
  - Submitted goes to approvers in reach.
  - Approved goes to the requester and allocators.
  - Allocated or replaced goes to the requester and operator; allocated, and rejected, are also
    emailed.
  - Information requests and extensions are notified too.
- **Permissions:**
  - `logbook.requests.create`: contributor, reviewer, driver, technician, inspector, supervisor,
    manager, administrator.
  - `logbook.requests.view_department`: supervisor, reviewer.
  - `logbook.requests.approve`: supervisor, manager, administrator.
  - `logbook.requests.allocate`: manager, administrator.
  - `logbook.availability.view` is now also given to contributor and reviewer, since they request
    assets.
- **Verified:**
  - `AssetRequestsTest`: 10 tests.
  - Full suite before the last test edit: 383 passed, 1 failed (a phase 1 assertion that
    contributors had no availability view, now updated), 2 skipped.
  - The affected files were re-run: 21 passed.
  - PHPStan 82, Pint and tsc clean.
- **Not verified:** the pages in a browser; mail delivery.

## 8. Phase 3 as built (2026-11-28, uncommitted, catalog 1.9.0)

- **Migration** `2026_11_29_200000_asset_checkouts` (additive): `log_asset_checkouts`.
  - Status: pending, then out, then returned or lost. A declined release is cancelled.
  - One open check-out per asset (partial unique index on both drivers).
  - Idempotency keys for release and return.
  - pgsql checks for status, outcome, measure, reading and "outcome only when returned or lost".
  - Rolled back and re-run on local pgsql.
- **`AssetCheckouts`:**
  - **Release:** `logbook.checkouts.manage`, asset managers or Logbook managers.
    - Allowed from 4 hours before the booking starts until it ends, and only for a confirmed
      booking.
    - Nothing new may block the asset in the meantime: lifecycle, safety or maintenance, through
      `AssetAvailability::conflicts`.
    - The asset goes to the assigned operator, else the requester (no one else).
    - Condition is required.
    - A meter reading is required once the asset has one. It is never below
      `AssetCheckouts::lastReading` (the meter history from `Fuel::currentReading`, or the last
      return here, whichever is later, with meter events respected).
    - Every accessory on the rule must be marked present or missing.
    - The check-out inspection entry is required when the rule names a sheet.
  - **Confirmation:**
    - Custody moves only when the receiver confirms; the hold becomes `active`. A release to
      oneself is confirmed at once.
    - With temporary custody, the receiver gets an `operator` assignment for the days, so
      assigned-only sheets accept their entries.
    - The permanent custodian is not replaced. This is a deliberate narrowing of A4, which
      planned a temporary custodian row: one custodian at a time, by day, would have ended and
      re-created the permanent custody on every loan.
    - The receiver (or a keeper) may decline with a reason; the booking stays confirmed.
  - **Return:**
    - Outcome is required. Condition is required unless the asset is lost.
    - The closing reading is not below the opening unless a meter event happened in between.
    - Accessories are checked against those that went out. A missing one turns "good" into
      "incomplete".
    - The return inspection entry is required when the rule names a sheet.
    - Damaged, incomplete, needs attention or lost raises an issue through
      `Exceptions::raiseOnAsset`, linked by the check-out reference. A loss raises a high,
      out-of-service issue, so the asset is blocked until cleared.
    - The hold completes, the usage assignment ends, the asset's condition is updated, and the
      request closes when nothing is left. Lateness is recorded in the audit.
  - **Requests:**
    - Cancelling is refused while a check-out is open.
    - Replace and take-back are refused while a release is pending.
    - `sweep()` leaves a hold with a pending release alone.
  - **Overdue** (`logbook:operations`, `checkouts_overdue`):
    - The holder, the rule's manager and the requester are told once (by email).
    - Whoever holds a booking that the overdue asset runs into, within the next 7 days, is told.
      Their booking is kept.
    - After 24 hours, allocators and check-out keepers are told.
    - Nothing is cancelled, and the active hold keeps blocking (A8).
- **Pages:**
  - Request page: "Check out" (condition, meter, accessories, inspection entry), check-out status,
    "I have it" or "Decline" for the receiver, "Check in" (outcome, condition, closing reading,
    accessories, return entry, what is wrong).
  - `checkouts`: out now, waiting, overdue, history, scoped to what the viewer may see.
- **Permission:** `logbook.checkouts.manage` for manager, administrator and supervisor.
- **Verified:**
  - `AssetCheckoutsTest`: 7 tests, covering confirmation and custody, decline, timing,
    accessories, the required inspection, readings against history, outcomes and issues, loss
    blocking the asset, overdue notices, escalation and affected bookings, idempotent release,
    and page scope.
  - PHPStan 82, Pint and tsc clean.
- **Not verified:**
  - The pages in a browser.
  - Whether the notices are delivered.
  - Rentals still use their own handover (phase 4 moves them onto this).
- **Known limits:** the inspection entry is pasted as an ID (no picker yet); the phone has no
  check-out screen yet (phase 5).

## 9. Phase 4 as built (2026-11-28, uncommitted, no catalog change)

- **Migration** `2026_11_29_300000_asset_operational_links` (additive):
  - `log_asset_reservations.flagged_at/flag_reason`.
  - `log_dispatches.asset_allocation_id`.
  - `log_asset_checkouts.rental_item_id/party_name`, with `holder_id` nullable (a check
    constraint keeps it for internal check-outs).
  - Outbound rental items already handed over are backfilled. The reference is the agreement's
    plus the item.
  - The one-open partial index is recreated after the column change, because SQLite rebuilds the
    table and had dropped its condition.
  - Rolled back and re-run on local pgsql.
- **Vehicle booking → trip:** "Plan a trip" on a booking (allocators).
  - `Dispatches::plan` takes `allocation_id`. The day must fall inside the booking, and its own
    booking is left out of the clash check. Other bookings, hires and trips still clash.
  - The driver is the operator, else the requester. The trip is linked to the allocation.
  - **Driver licence for every trip:** where the booking rule or the vehicle names a licence
    class, the driver needs a valid licence of that class on People for the day. Before deploy,
    existing vehicles with a class need their drivers' licences recorded, or their trips will be
    refused.
  - Ending the booking (take back, replace, cancel) cancels its planned trips, and is refused
    while one has started.
- **Rentals on the shared check-out:**
  - `Rentals::syncHolds` keeps a check-out row per outbound item through
    `AssetCheckouts::mirrorRental`: out on handover; returned on return, with readings,
    condition, entries, and "damaged" with the issue when one was raised.
  - `RentalHandovers` stays the workflow; its pages and API are unchanged.
  - Outbound handover is refused while the asset is checked out on something else. Its opening
    reading is checked against `AssetCheckouts::lastReading`.
  - Rentals keep their own reminders: `AssetCheckouts::overdue` skips them.
  - Hired-in assets are not checked out.
- **Affected bookings:**
  - `AssetAvailability::recheck(resource)` runs after every `AssetCondition::settle` (issues,
    restrictions, maintenance start and finish) and after `MaintenanceWork::schedule`.
  - Coming confirmed or tentative bookings that lifecycle, safety or maintenance now falls on are
    flagged with the reason; nothing is cancelled. Whoever a booking is for, its operator,
    responsible manager and creator are told, along with allocators (bookings) or rental
    managers (rentals).
  - `recheckFlagged()` in `logbook:operations` clears flags once the cause is gone.
  - Flags show on the calendar (red outline), the request page and the asset's next 30 days.
- **Entries and the asset profile:**
  - Each check-out lists the entries its holder recorded on the asset while it was out (read
    access applies).
  - The asset's Bookings tab shows its last 10 check-outs, internal and rentals.
- **Verified:**
  - `AssetIntegrationTest`: 3 tests, covering trip inside booking and licence, trip cancelled
    with the booking, flag on restriction and on blocking maintenance and clearing, rental
    register, reading history across rentals, and the asset page.
  - `AssetCheckoutsTest` and `AssetRequestsTest` now assert a redirect on every success. A 500 had
    hidden the SQLite index problem above.
  - PHPStan 82, Pint and tsc clean.
- **Not verified:** the pages in a browser; whether the notices are delivered.

## 10. Phase 5 as built (2026-11-28, uncommitted, no catalog change)

- **Migration** `2026_11_29_400000_asset_request_phone_keys` (additive): `log_asset_requests.client_key`,
  unique per tenant, so a request sent again from the phone returns the same request.
- **Dashboard** (`BookingReports::tiles`): shown only to members who see all bookings, allocate, or
  run check-outs.
  - **Now:** checked out (with how many wait for the receiver), overdue check-ins, requests waiting
    for a decision (with how many are approved and wait for allocation).
  - **Coming:** bookings starting in the next 7 days, today, and how many are affected.
  - The two rows are kept apart, so a full diary never reads as use.
- **Reports** (`reports/bookings`, `BookingReports`, export CSV or PDF per section):
  - requests (by status and department, approval rate, median hours to decide);
  - reservations (by kind, future, affected);
  - usage (reserved hours up to now against checked-out hours, bookings never collected);
  - custody and returns (on time, late, still out, overdue now, lost, outcomes, by holder);
  - availability (held share of the period, blocking maintenance hours, restricted now).
  - Hours and counts only, never amounts. At most a year at once.
  - Who sees what: requests follow `AssetRequests::visible`. The other sections are shown only to
    members who see all bookings, allocate, or run check-outs. The page needs Read reports.
- **Phone API** (`Api\BookingController`, `BookingPhone`), under `api/v1/bookings`:
  - `GET bookings`: my requests (open, or changed in the last 14 days), my check-outs, the
    categories that can be booked and, for check-out keepers, the desk. The desk lists bookings
    ready to release (starting within 4 hours, no open check-out) and what is out.
  - `GET bookings/assets?from&to&category`: assets whose rule allows internal booking, with
    free/taken over the period. Members with `logbook.availability.view` see the same reasons as
    the calendar (kind and period, no names). Others see general words ("Booked", "Under
    maintenance").
  - `POST bookings/requests`: save and send in one transaction. A refusal leaves no draft. The
    key returns the same request.
  - `POST bookings/allocations/{id}/checkout` (release key), `checkouts/{id}/confirm` and
    `decline` (the same when repeated), `checkouts/{id}/return` (return key). All of them go
    through `AssetCheckouts`, so the phone follows the web's rules.
  - `AssetPhone::detail` (scan and asset page) now carries `booking`: the release ready here, the
    open check-out (holder or keeper only), and whether this asset can be booked.
  - `me.can.bookings` shows the screen to requesters and keepers.
- **Phone app** (logbook-mobile-app):
  - New field-outbox kinds: `book`, `release`, `confirm`, `decline`, `checkin`. The action id is
    the server key. Booking actions name their asset as the item, so they also show on the asset
    page.
  - A refusal (422) stays on the phone with the server's reason until dismissed: these are the
    offline observations that stay pending until the server confirms.
  - `bookings.tsx` has three tabs:
    - **Mine:** what I hold, with "I have it" or "Decline", and my requests with their state.
    - **Book:** a period chosen with the phone's date and time picker (`DateTimeField`; typed
      only in the web build), then the server's free/taken list, choose assets, purpose, project, send.
    - **Desk:** ready to go out (check-out form) and out now (check-in form).
  - The asset page (after a scan) shows the release or check-in form and "Book this asset". There
    is a drawer entry with a count of releases to confirm or overdue items held.
  - The Bookings overview is cached to read offline. Availability is always asked of the server.
- **Verified:**
  - `BookingPhoneTest`: 3 tests. Browse and reasons; the request key, and a refusal leaving no
    draft; scan → release twice with one key → receiver-only confirm, repeated → hidden from
    others → check-in twice with one key.
  - `BookingReportsTest`: 3 tests. Pages and exports; figures for 8 h reserved against 10 h
    actual, a 2 h late return, tiles while out and late, the booking ahead kept separate, CSV
    content; closed without Read reports, and tiles hidden.
  - Phone jest: 72 tests, 3 new (period parsing, one release per booking, a refused check-in kept
    with its reason).
  - Full Logbook suite: 400 passed, 2 skipped. PHPStan at 82 (unchanged), Pint and tsc clean on
    web and phone.
- **Not verified:**
  - The pages, and the phone screens on a device. The phone needs an EAS build.
  - Whether the notices are delivered.
- **Known limits:**
  - A booking rule that requires a check-out or return inspection sheet must be released or
    checked in on the web, because the phone has no entry picker for it.
  - Answering an approver's question, extensions and cancelling stay on the web.
  - The brief's end-to-end scenarios A–I are not in the repository, so they are not written as a
    named suite. The flows are covered by the feature tests of phases 1 to 5.
