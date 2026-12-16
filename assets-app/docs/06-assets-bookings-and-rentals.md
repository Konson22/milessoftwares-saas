# 6. Assets, bookings and rentals

Logbook keeps one register of the things an organization logs against, and runs their whole
operational life on it: who holds them, whether they can be used, what is wrong with them, their
maintenance, who has booked them, who has them now, and hires in and out. Everything is
operational: there are no values, depreciation, charges or invoices. Costs, where recorded, stay
in their own currency and are never converted.

These pages are under **Asset management**, **Maintenance & condition** and **Asset reports** in
the menu. What each person sees depends on their permissions.

## The asset register

**Asset register** lists every asset. **Vehicles** is the same register filtered to vehicles.
**Register an asset** starts from an asset template (Generator, Vehicle, Cold Storage Room, Air
Conditioner, Refrigerator / Freezer, Water Pump, General Equipment, or the workspace's own). The
code is given automatically (for example `VEH-0001`) unless typed.

An asset has:

- an identity: code, name, category and type, make, model, serial number, barcode, photos;
- ownership (owned, leased, rented, donated, borrowed), acquisition (when, from whom, purchase
  cost in its currency), department, location and condition (new, good, fair, poor, unusable);
- a **lifecycle stage** (registered, received, commissioned, active, temporarily inactive,
  decommissioned, retired, disposed): changed only through allowed steps, each with a reason, and
  _disposed_ only through a disposal. Only commissioned and active assets take new records;
- an **availability** (available, restricted, out of service, under maintenance, inactive), kept
  apart from the stage: an asset can be active and out of service today;
- a **custodian**: the one person, department or location responsible for it, by day;
- vehicle details on vehicles (plate, fuel type, licence class needed…);
- **documents** with a type, reference and expiry date. Reminders go 30 and 7 days before and on
  the day, to the responsible person and asset managers.

The **asset page** shows all of it in tabs: details, log sheets that record it, schedules and
missed readings, records, issues, maintenance, transfers, bookings, rentals, costs, meters and
history. **Set up its log sheets** creates the sheets its template suggests and links them.

**Assignments** (Drivers on vehicles): a manager assigns people to an asset for a period. A sheet
set to _assigned only_ then lets the author choose only the assets assigned to them that day, and
the server refuses any other at submission.

The **Asset dashboard** gives the totals (available, out of service, open maintenance, no
custodian), what waits (transfers, counts, disposals, rentals, bookings), breakdowns by stage,
availability, condition and category, and what needs attention.

## Issues and condition

An **issue** (the exception of [Operations](03-operations.md), on an asset) has a category, an
impact and a severity. It can:

- **restrict** the asset or take it **out of service** at once; the restriction stays until
  someone clears it after the fix (for out of service, not the person who resolved it), and the
  issue cannot be closed or deferred while it restricts;
- wait for parts, be deferred to a date, or be marked a duplicate of another;
- lead to a maintenance request.

Issues come from inspections (a _Defective_ answer), readings past a threshold (see
[Log sheets](02-log-sheets-and-entries.md#thresholds)), returns and check-ins, verification
counts, the phone (**Report issue** after scanning) or by hand.

## Maintenance

A maintenance record (`MR-…`) goes: **request → approve** (not by the requester) **→ work order**
(a member and/or an outside provider) **→ start** (optionally putting the asset under
maintenance) **→ complete** (work done, parts, hours, cost, reading) **→ verify** (not by whoever
completed it) or send back. It can be cancelled with a reason. Verifying resolves the issues it
covered.

- **Planned downtime:** approvers can plan when the work will block the asset; the page lists the
  bookings it falls on, which are flagged, never cancelled.
- **Preventive plans:** every so many days, kilometres or running hours, opened early by lead
  days or usage, one record per cycle.

## Transfers, disposal, counts and labels

- **Transfers** (`TR-…`): request a new custodian and/or location with a reason, approve (not the
  requester), and the receiver **confirms receipt** with the condition. Custody and location move
  only then.
- **Disposal** (`DSP-…`): request with the method and reason, approve (not the requester), then
  record it done. It is refused while maintenance is open or the asset is on a rental. Nothing is
  deleted.
- **Verification counts** (`VC-…`): count a location, department and/or category; mark each asset
  found, missing, damaged or found elsewhere; add unexpected ones by code. Closing raises an issue
  for each missing or damaged asset.
- **QR labels:** each asset gets a label with a random code. Scanning it on the phone opens the
  asset (after sign-in, in its own workspace only). Replacing a label voids the old one.

## Bookings: requests, the calendar and rules

- **Asset requests:** anyone allowed asks for a specific asset or for a number of a category, for
  a period, purpose and project. Approvers (not the requester, within their departments) approve,
  reject or ask for more information. Allocators then pick the assets, see why others are not
  free, replace or take back with a reason. Allocators can also **book directly**.
- **Booking rules** per category, or per asset: who may book (usage, departments, roles), how
  long and how far ahead, whether approval is needed, a licence class for drivers and operators,
  whether a check-out is needed, accessories, and the inspection sheets for check-out and return.
- **One availability check** decides for every part of Logbook whether an asset can be used over
  a period: its stage, safety issues, blocking maintenance, existing bookings, trips and hires.
  Two bookings can never take the same exclusive asset at the same time.
- The **availability calendar** shows bookings by day, week, month or timeline, filtered by kind,
  location, department, person and project. People see the details of their own bookings; others
  see "Not available" with no names.
- **Extensions** of a booking are asked for and decided like requests.
- When an issue, a restriction or planned maintenance falls on a coming booking, the booking is
  **flagged** with the reason and the people concerned are told. Nothing is cancelled.

## Check-outs and check-ins

- **Release** (by check-out keepers): from 4 hours before the booking until it ends; condition,
  meter reading (never below the asset's last), accessories and the check-out inspection when the
  rule asks.
- The receiver **confirms** ("I have it") or declines. Custody for the period moves only on
  confirmation.
- **Check in:** the outcome (good order, needs cleaning, needs attention, damaged, accessories
  missing, lost), condition, closing
  reading, accessories, the return inspection. Anything wrong raises an issue; a loss takes the
  asset out of service.
- **Overdue:** the holder, the rule's manager and the requester are told; whoever has the next
  booking is warned; after 24 hours allocators are told. An overdue asset is never freed by
  itself.
- A vehicle booking can have **trips planned inside it**; the driver needs a valid licence of the
  class asked for.

## Rentals and hire

**Rentals & hire** covers assets hired **out** to customers and hired **in** from providers.

- **Customers and providers** are kept as parties.
- An **agreement** (`RNT-…`) goes: draft → reserved → on hire (handed over) → returned (awaiting
  verification) → closed; or cancelled with a reason. **Overdue** is when it is on hire past its
  end. Extensions keep the earlier date.
- **Handover** per asset: condition, opening meter reading, note, inspection entry. An asset out of
  service or under maintenance is not handed out.
- **Return** per asset: condition, closing reading (never below the opening unless the meter was
  replaced or reset), damage (raises an issue linked to the agreement).
- **Verification** of each return by someone allowed to close (not whoever recorded it, unless
  they override with a note), then **closing**. Damage issues stay open after closing.
- A hired-in asset given back to its provider is retired with a note.
- Reminders before the return date, on the day and daily while overdue.
- Condition checks can be recorded on a log sheet started from the rental item (see the
  _Rental Condition Check_ starter), with the asset and agreement filled in.

## Asset reports

- **Asset costs:** purchase, maintenance and other expenses, per currency, by category and period.
- **Booking report:** requests (approval rate, time to decide), reservations, usage (reserved
  against checked-out hours), custody and returns (on time, late, lost), availability.
- **Rental report:** the agreement register, utilisation per asset and category, days by
  direction, late returns and issues per customer or provider.

All three show hours, days and counts. The booking and rental reports never show amounts. Each
exports to CSV or PDF.

## On the phone

**My assets**, **Scan a label**, the asset page (report an issue, ask for maintenance, confirm a
transfer, start an inspection with the asset chosen, release or check in), **Bookings** (mine,
book an asset, the check-out desk), counts by scanning, and **Rentals today** (handovers and
returns). See [The phone app](04-phone-app.md).
