# Architecture and database

## Layers

| Layer | Where | Responsibility |
|---|---|---|
| Routes | `routes/web.php`, `routes/console.php` | every route under `/{path}` (default `/booking`) behind the `platform` middleware (workspace + platform access); permission middleware per area |
| Platform | `app/Platform`, `app/Support/People.php`, `app/Support/Tenant.php` | provisioning (`SetUpWorkspace`), per-workspace commands (`Workspaces`), access and people from Central, per-workspace validation rules |
| Controllers | `app/Http/Controllers` | thin: validate, authorize (policies/gates), call a service, render an Inertia page |
| Requests | `app/Http/Requests/BookingRequest.php` | booking and recurrence validation |
| Policies | `app/Policies/BookingPolicy.php`, `HallPolicy.php` | who may view, change, cancel, decide, complete; hall edit/administer/block |
| Services | `app/Services` | `BookingService` (create, series, update with scope, approve, reject, cancel, complete), `Availability` (every rule + alternatives), `BlockService`, `RecurrenceRule`, `BookingVisibility`, `HallAvailability`, `Notifier` |
| Reports | `app/Reports` | `BookingReports` (six reports, role-scoped), `XlsxExport`, PDF views in `resources/views/reports` |
| Support | `app/Support` | `Settings` (cached key/value), `Clock` (time zone), `Audit`, `Present` (what the browser receives) |
| Frontend | `resources/js` | React pages per screen; shared shell from `@miles/ui`; dialogs through Inertia UI Modal |

Permissions are keys in `config/booking.php`, declared to Central as `booking.<key>` in
`platform/catalog.json` with four roles (a test checks the two lists match). A person's
permissions are their roles' keys in the workspace, from Central's effective access; the
workspace owner holds every key. Each key is a Gate; the UI hides what a person cannot do, but
the server checks every request. Every business table carries `organization_id` and is scoped
to the current workspace (`BelongsToTenant`).

## Booking rules (Availability)

A request is checked, in this order, on the live check, on submit and again at approval:
valid times; duration within Settings; not in the past, minimum notice, maximum days ahead;
hall active; participants ≤ capacity; inside the hall's opening hours on that day; requested
equipment available in the hall; no active block; no confirmed booking overlapping
`[starts_at, ends_at + buffer)`. Problems come back as a list with codes; conflicts offer the
nearest free slots in the same hall and the same time in other halls.

## Lifecycle

`pending → approved | rejected | cancelled | expired`, `approved → cancelled | completed`.
A request still pending at its start time becomes `expired` (`booking:expire-pending`, every
five minutes) and its organizer is told; approving a booking tells the organizers of pending
requests for the same slot that it was taken (`slot_taken`). Anything else
is refused (`InvalidTransition`). Every transition writes `booking_status_history` and the
audit trail. A material change (hall, date, time, more participants, equipment) to an approved
booking sends it back to pending unless the hall approves it automatically.

## Concurrency

1. The service locks the affected hall rows (`SELECT … FOR UPDATE`, in id order) and
   re-validates inside the transaction.
2. PostgreSQL enforces the rule regardless of code path: exclusion constraint
   `bookings_no_overlap` (GiST, `hall_id WITH =`, `tstzrange(starts_at, blocked_until, '[)') WITH &&`,
   for `approved`/`completed`); triggers `bookings_guard_blocks` and `hall_blocks_guard_bookings`.
3. A 23P01 violation becomes a friendly "someone else just booked this slot" conflict.

`tests/Feature/ConcurrencyTest.php` races two real database sessions to prove (2).

## Database

| Table | Purpose |
|---|---|
| `users` | mirror of platform accounts (uuid = platform subject): name, e-mail |
| `members` | per workspace: a person's department, phone and job title |
| `departments` | per workspace |
| `sessions` | Laravel standard |
| `settings` | per workspace: key → jsonb value |
| `halls`, `hall_schedules`, `hall_managers`, `hall_auto_approvers`, `hall_photos` | halls, weekly hours (ISO weekday), managers, trusted requesters, photos (private disk) |
| `equipment`, `hall_equipment` | equipment catalogue and per-hall quantities |
| `hall_blocks` | maintenance, closures, reserved periods; cancelled blocks kept |
| `booking_series` | recurrence rule (frequency, interval, weekdays, end, exclusions) |
| `bookings` | one row per meeting/occurrence; `blocked_until` = end + buffer; status, decision, cancellation and completion fields |
| `booking_equipment` | requested equipment per booking |
| `booking_status_history` | append-only transitions |
| `booking_reminders` | (booking, minutes_before) primary key: a reminder is sent once |
| `audit_logs` | append-only: actor, action, entity, old/new values, IP, user agent |
| `notifications` | in-app notifications (jsonb) |
| `jobs`, `failed_jobs`, `cache` | queue and cache |

References are numbered per workspace and per year (`reference_counters`, incremented in the
writing transaction, so no gaps): `BK-YYYY-00001` (bookings), `SR-YYYY-0001` (series). They are
unique within a workspace.
