# ADR-0035 — Rental & Hire Management (operational only)

- **Status:** Accepted (2026-11-27). Owner chose D-R1 internal custodian stays, D-R2 retired with
  "Returned to provider", D-R3 different verifier with override, and to build after ADR-0034
  phase 2 (R1–R3 then follow in order).
- **Context:** the owner asked to refine "the Rental & Hire Management module" to operational
  management, asset accountability and rental tracking, removing every financial part. Inspection
  (2026-11-27) found **no rental code, tables, routes or earlier specification** in the repository:
  the only mention was ADR-0033 §5, which listed rental as out of scope. So nothing is removed or
  migrated away; this ADR is the specification, written operational-only from the start, and it
  reverses that out-of-scope line for operational rental tracking only.
- **Builds on:** ADR-0034 (one asset register, lifecycle vs availability, custody, inspections as
  log sheets, shared issues, one maintenance record, work files, reminders).

## 1. Scope

**In:** inbound agreements (we hire an asset in) and outbound agreements (we hire one out);
customers and providers; reservations against availability; rental periods and extensions;
contract documents and terms; handovers and returns with opening/closing readings, condition and
photos; operational log sheets during the rental; return inspections; damage and issue reporting;
maintenance responsibility; upcoming and overdue return notifications; utilisation and
operational reports; complete rental and custody history; closing once the return is verified.

**Out (never built):** charge calculations, deposits and refunds, extra charges and penalties,
payments, balances, settlements, rental income/expenditure, profitability, invoicing and billing,
financial dashboards or reports, financial permissions or approvals. No amount field exists on any
rental record. Finance stays the place for money (ADR-0034 §9, §30: integration points only).

## 2. What is reused (no duplicates)

| Need | Reused from |
| --- | --- |
| The hired asset | `log_resources` (inbound: `ownership_type` rented/leased) |
| Availability | ADR-0034 `operational_status` + a derived "on hire" state (never stored) |
| Who is accountable | ADR-0034 custody (`log_resource_assignments`) |
| Readings | readings fields + meter events (replaced/reset/corrected) |
| Handover / return condition | inspection log sheets (ADR-0034 §2.7) linked by entry id |
| Damage | `log_exceptions` (ADR-0034 issue lifecycle), linked to the agreement |
| Maintenance during a hire | `log_maintenance` (ADR-0034 phase 2), linked to the agreement |
| Documents | work files, new owner `rental_agreement_id` |
| Reminders | `log_reminders` + notifications, deduplicated |
| History | audit trail (`subject_type` rental) + asset timeline |

## 3. Database (all additive)

- **`log_rental_parties`** — customers and providers: `kind` (customer, provider, both), name,
  contact person, phone, email, address, reference, notes, `active`. Archived, never deleted.
- **`log_rental_agreements`** — `reference` (RNT-0001, unique per workspace), `direction`
  (inbound, outbound), `party_id`, `status`, `starts_at`, `ends_at` (agreed return), `terms`
  (text), `maintenance_by` (owner, hirer, shared) + `maintenance_note`, `pickup_location_id`,
  `return_location_id`, `department_id`, `responsible_id`, `created_by`, `closed_by`,
  `closed_at`, `cancelled_reason`, timestamps.
- **`log_rental_items`** — one row per asset on the agreement: `log_resource_id`,
  `handed_over_at/by`, `opening_reading` + `reading_measure`, `handover_condition`,
  `handover_entry_id`, `returned_at/by`, `closing_reading`, `return_condition`,
  `return_entry_id`, `verified_at/by`, `verification_note`.
- **`log_rental_extensions`** — append-only: `previous_ends_at`, `new_ends_at`, reason, by, at.
- **Links:** nullable `rental_agreement_id` on `log_work_files`, `log_exceptions`,
  `log_maintenance`; entries link through the item's entry ids.
- **Constraints:** status and direction checks; closing reading ≥ opening unless a meter event
  on that asset falls between them; one asset never on two reserved/active agreements over the
  same period (service check under row lock; pgsql exclusion constraint where available).

## 4. Lifecycle

`draft → reserved → active (handed over) → returned (awaiting verification) → closed`;
`draft/reserved → cancelled` with a reason. An extension moves `ends_at` (refused if it collides
with another reservation). **Overdue** is derived: active and `ends_at` passed. **Closing:** every
item returned and its condition verified by someone allowed to close; open damage issues stay
open and linked (closing never resolves them); no financial step exists or is asked for.
Partial returns: items return one by one; the agreement is `returned` when the last one is.

## 5. Permissions (catalog, no financial ones)

`logbook.rentals.view`, `logbook.rentals.manage` (parties, agreements, reservations,
extensions, documents), `logbook.rentals.handover` (record handovers and returns, readings,
condition: drivers, technicians, inspectors), `logbook.rentals.close` (verify returns and close).
SoD (warn): the person who recorded a return does not verify it. Granted to Manager and
Administrator in full; Supervisor gets close; Driver, Technician and Inspector get handover.

## 6. Navigation, pages, dashboard

- **Asset management → Rentals & hire**: agreements with tabs Reservations · On hire · Due and
  overdue · Awaiting verification · Closed; Customers & providers as a tab. The asset page gets a
  **Rentals** tab (its agreements and dates).
- **Dashboard tiles (permission-scoped):** hired out now, hired in now, returns due in 7 days,
  overdue returns, reservations starting this week, returns awaiting verification.

## 7. Notifications

Upcoming return (configurable days before), due today, overdue (daily until returned),
reservation starting; to the agreement's responsible person and rental managers. One per
agreement, kind and day (deduplicated like schedule reminders).

## 8. Reports (operational only)

Agreement register; utilisation per asset and category (days on hire ÷ days available);
inbound vs outbound days; overdue history (how late, how often, per party); damage and issues
per agreement and party; usage per rental (closing − opening reading); maintenance during
hires. Filters, print and export under `logbook.reports.export`. No amounts anywhere.

## 9. APIs and phone

Web routes under `rentals/...` for the above. Phone API: my handovers and returns today,
record handover/return (readings, condition, photos, inspection entry), report damage. A
handover or return can be prepared offline (client id, idempotent) but **changes the agreement
only when the server accepts it**; a conflict (agreement changed, extended or cancelled) is
shown, never overwritten. Scanning the asset opens its open handover/return (ADR-0034 §18).

## 10. Tests

Agreement lifecycle and refused transitions; double-booking refused (overlap, extension
collision); handover sets opening reading and condition; closing reading below opening refused
unless a meter event; partial returns; close refused until every item is returned and verified;
verifier ≠ recorder warning; damage issue stays open after close; overdue derivation and one
notification per day; permissions per action and tenant isolation; utilisation report figures;
no amount fields in any rental payload; phone idempotent handover and conflict.

## 11. Phases

- **R1** (needs only ADR-0034 phase 1, done): parties, agreements, items, reservations and
  availability, extensions, documents, navigation, catalog permissions.
- **R2** (after ADR-0034 phase 2: inspections, issues, maintenance): handovers and returns with
  readings, condition and inspections, damage, verification and closing.
- **R3**: notifications, dashboard tiles, reports, phone flows.

## 12. Owner decisions (settled 2026-11-27, the proposed option each time)

- **D-R1 — Custody during an outbound hire.** Proposed: our internal custodian stays
  accountable; the agreement records who holds it. (Alternative: the customer becomes a custody
  target for the hire period.)
- **D-R2 — An inbound asset given back to its provider.** Proposed: its lifecycle moves to
  *retired* with the note "Returned to provider" (records kept). (Alternative: a new stage.)
- **D-R3 — Verification.** Proposed: a different person verifies a return than the one who
  recorded it, as a warning that can be overridden by someone with close permission.

## 13. R1 as built (2026-11-28, local, uncommitted)

- **Migration** `2026_11_28_400000_rentals_and_hire` (additive; up/down/up tested on pgsql):
  `log_rental_parties`, `log_rental_agreements`, `log_rental_items` (with the R2 handover and
  return columns, still empty), `log_rental_extensions` (append-only). `rental_agreement_id` is
  added to `log_work_files` (now a fifth possible owner in the owner check), `log_exceptions`
  and `log_maintenance` (links for R2). None of these tables has a column for an amount; a
  test checks the column names for money words.
- **Catalog:** the four permissions in §5 went into **1.6.0**, alongside ADR-0034 phase 3.
  That version was never imported, so it stays one release and one Central re-import.
  - Manager and Administrator hold all four.
  - Supervisor holds view and close.
  - Driver, Technician and Inspector hold view and handover.
  - Auditor holds view.
  - Separation of duties (warn): handover vs close.
  - Report readers (`reports.view`) also see rentals, read-only.
- **Parties:** customer, provider or both.
  - Kept by rental managers.
  - The kind cannot drop a side that already has agreements.
  - A party is archived (never deleted) only once it has nothing in progress.
- **Agreements** (`Rentals`, `RNT-…`):
  - draft → reserved → cancelled (with a reason). Handover, return and closing come in R2.
  - Direction and party must agree: a customer for hired out, a provider for hired in.
  - Times are entered in workspace time and stored in UTC.
  - Draft and reserved agreements can be changed; edits are checked against the page's revision.
- **Availability:** a draft holds nothing.
  - Reserving, changing a reserved agreement and extending all check that no asset is on another reserved or active agreement in an overlapping period. A return and a start at the same moment do not count as overlapping.
  - The assets' rows are locked during that check, so two reservations cannot both win. This replaces the pgsql exclusion constraint mentioned in §3, which would need the btree_gist extension.
  - A disposed, retired or inactive asset is refused.
  - The asset's rental state (hired out, hired in or reserved) is worked out when shown, never stored.
- **Extensions:** reserved or active agreements only. Moving the return later is refused if it collides with another booking, and every extension keeps the earlier date.
- **Documents:** contract documents and photos on the agreement, kept by rental managers until it is closed or cancelled. Downloads go through the agreement's view check.
- **Web:**
  - Rentals & hire page, with tabs for reservations, on hire, due and overdue, awaiting verification, drafts, closed, all, and customers & providers.
  - Search and a direction filter.
  - Agreement form, with a searchable asset checklist.
  - Agreement page: assets, terms, maintenance responsibility, documents, extensions and history.
  - A Rentals tab on the asset page, and a menu entry under Asset management.
- **Tests:** `tests/Feature/RentalsTest.php` (7 tests). Full suite 348 passed, 2 skipped;
  tsc, Pint and Prettier clean. PHPStan 82: the baseline plus the existing `PresentsWork:178`
  warning, counted once per controller that uses the trait.
- **Next (R2):** handovers and returns with readings, condition and inspection entries;
  damage issues and maintenance linked to the agreement; verification by someone other than
  the recorder (override with a note); closing without any settlement; inbound give-back
  retires the asset with "Returned to provider".

## 14. R2 as built (2026-11-28, local, uncommitted)

- **No migration:** R1 already created the handover, return and verification columns and the
  `rental_agreement_id` links.
- **Handover** (`RentalHandovers::handover`, by holders of rentals.handover or rental managers):
  - Recorded per asset on a reserved agreement or one on hire. It needs the condition, and
    optionally an odometer or hour-meter opening reading, a note and an inspection entry.
  - The time defaults to now and cannot be in the future.
  - An outbound asset that is out of service, under maintenance or inactive is refused.
  - The first handover puts the agreement on hire. Custody does not change (D-R1).
- **Return** (per asset, on hire):
  - It needs the condition. If a meter was read at handover, a closing reading is also
    required, and it cannot be below the opening one unless a meter event (replaced, reset,
    corrected) happened in between.
  - Optional damage raises an issue linked to the agreement and the asset. If the damage
    restricts the asset, its availability changes.
  - The last return makes the agreement "returned" and notifies holders of rentals.close and
    the responsible person.
  - Damage can also be reported at any time while the asset is out.
- **Verification** (holders of rentals.close): per returned asset. Whoever recorded the return
  verifies it only by overriding with a note (D-R3); the history notes the override.
- **Closing:** needs every asset returned and verified, and takes an optional note. There is no
  settlement step.
  - Damage issues stay open, and the close records how many are still open.
  - A hired-in asset not booked on another agreement is given back (D-R2): its stage becomes
    retired, its availability inactive with the note "Returned to provider (RNT-…)", and its
    assignments end.
- **Integrity:** a disposal cannot be completed while the asset is on a reserved, active or
  returned agreement.
- **Agreement page:** per-asset handover, return, verify and report-damage actions. It shows
  usage (closing − opening) and per-asset overdue. The "Damage, issues and maintenance" panel
  lists issues linked to the agreement and maintenance on its assets while they were out;
  maintenance is matched by asset and period (or the link) and is not stored on the agreement.
- **Tests:** `tests/Feature/RentalHandoverTest.php` (6 tests). Full suite 354 passed,
  2 skipped; tsc, Pint and Prettier clean; PHPStan unchanged (82).
- **Next (R3):** upcoming, due and overdue return notifications (once per agreement, kind and
  day); dashboard tiles; utilisation and operational reports; the phone API (my handovers and
  returns today, idempotent, conflicts shown).

## 15. R3 as built (2026-11-28, local, uncommitted)

- **Migration** `2026_11_28_500000_rental_reminders_and_phone` (additive):
  - `log_rental_agreements.remind_days_before` (default 2, 0 = none, the form caps it at 30).
  - `log_rental_items.handover_key` and `return_key`, unique per workspace.
- **Notices** (`RentalReminders::send`, run by `logbook:operations` as `rental_notices`):
  - Kinds: upcoming return (the agreement's days before), due today, overdue (daily until
    returned, also by email), and a reservation starting today.
  - Sent to the responsible person and the rental managers. The dedupe key
    `rental:{id}:{kind}:{local day}` limits each kind to one notice per agreement per day.
- **Dashboard tiles** (`RentalReports::tiles`, only for members who see rentals):
  - hired out and hired in;
  - returns due in 7 days, and hires starting this week;
  - overdue returns;
  - returns to verify.
- **Report** `reports/rentals` (Rental report in Reports & administration; needs rental access
  plus reports.view, rentals.manage or logbook.manage). Filters: period, direction, category.
  - Agreement register: days out, days late, usage, issues, maintenance while out.
  - Utilisation per asset and per category: days out and share of the period.
  - Asset-days by direction.
  - Customers and providers: late returns, days late, issues.
  - Days, counts and readings only; the test checks that no amount words appear.
- **Phone API** (`/api/v1/rentals`, for handover holders):
  - `GET rentals`: agreements on hire, or reserved and starting by tonight, with each asset's
    next step.
  - `GET rentals/{id}`.
  - `POST …/items/{item}/handover` and `…/return`: each needs a client `key`, and a resend
    with the same key returns the stored result unchanged. A write that no longer fits
    returns 409 `conflict` with the current agreement; field errors stay 422.
- **Tests:** `tests/Feature/RentalOperationsTest.php` (4). Full suite 358 passed, 2 skipped;
  tsc, Pint and Prettier clean; PHPStan 82 (unchanged).
- **Not done:** the phone app screens. These belong to ADR-0034 Phase 4 (mobile), which uses
  this API.
