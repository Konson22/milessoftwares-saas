# Architecture and database

## Layers

| Layer | Where | Responsibility |
|---|---|---|
| Routes | `routes/web.php`, `routes/console.php` | every route under `/{path}` (default `/booking`) behind the `platform` middleware (workspace + platform access); permission middleware per area |
| Platform | `app/Platform`, `app/Support/People.php`, `app/Support/Tenant.php` | provisioning (`SetUpWorkspace`), per-workspace commands (`Workspaces`), access and people from Central, per-workspace validation rules |
| Controllers | `app/Http/Controllers` | thin: validate, authorize (policies/gates), call a service, render an Inertia page |
| Requests | `app/Http/Requests/BookingRequest.php` | booking and recurrence validation |
| Policies | `app/Policies/BookingPolicy.php`, `ResourcePolicy.php` | who may view, change, cancel, decide, complete; resource edit/administer/block |
| Services | `app/Services` | `BookingService` (create, series, update with scope, approve, reject, cancel, complete), `BookingPlan` (a period and its resources), `Availability` (every rule, free units, alternatives), `BlockService`, `RecurrenceRule`, `BookingVisibility`, `ResourceAvailability`, `BookingCalendar` (invites and feeds), `Notifier` |
| Reports | `app/Reports` | `BookingReports` (six reports, role-scoped), `XlsxExport`, PDF views in `resources/views/reports` |
| Support | `app/Support` | `Settings` (cached key/value), `Rules` (resource, then type, then workspace), `References`, `Ics` (iCalendar writer), `Clock` (time zone), `Audit`, `Present` (what the browser receives) |
| Frontend | `resources/js` | React pages per screen; shared shell from `@miles/ui`; dialogs in `components/dialogs.tsx` |

Permissions are keys in `config/booking.php`, declared to Central as `booking.<key>` in
`platform/catalog.json` with four roles (a test checks the two lists match). A person's
permissions are their roles' keys in the workspace, from Central's effective access; the
workspace owner holds every key. Each key is a Gate; the UI hides what a person cannot do, but
the server checks every request. Every business table carries `organization_id` and is scoped
to the current workspace (`BelongsToTenant`).

## Resources and lines

A booking has one period and one or more **lines**, each a resource and a quantity. Resources
belong to a type and are either *exclusive* (one booking at a time) or *pooled* (identical units).

## Booking rules (Availability)

Every line is checked on the live check, on submit and again at approval: resource active;
quantity within its stock; duration; not in the past, minimum notice, maximum days ahead;
participants within its seats; its hours mode (within hours on one day, picked up and returned
during hours, or any time); no active block; and no confirmed booking overlapping
`[starts_at, ends_at + buffer)`, or for a pool, enough units free throughout. Durations, notice,
days ahead and buffer come from the resource, then its type, then Settings. Problems come back as
a list with codes; conflicts offer the nearest free times that day, then the same time with the
first resource swapped for another of its type.

## Lifecycle

`pending → approved | rejected | cancelled | expired`, `approved → cancelled | completed`.
A request still pending at its start time becomes `expired` (`booking:expire-pending`, every
five minutes) and its organizer is told; approving a booking tells the organizers of pending
requests for the same slot that it was taken (`slot_taken`). Anything else
is refused (`InvalidTransition`). Every transition writes `booking_status_history` and the
audit trail.

Each line has its own approval (`not_required`, `pending`, `approved`, `rejected`). The booking is
approved when no line is pending, and rejected when any line is. Changing the period or raising
the number of participants puts every line up for approval again; adding a resource or more units
does so for that line only. Lines approved automatically do not wait. An approved booking with a
line waiting goes back to pending and releases its resources.

## Concurrency

1. The service locks the affected resource rows (`SELECT … FOR UPDATE`, in id order) and
   re-validates inside the transaction.
2. For exclusive resources PostgreSQL enforces the rule regardless of code path: exclusion
   constraint `booking_lines_no_overlap` (GiST, `resource_id WITH =`,
   `tstzrange(starts_at, blocked_until, '[)') WITH &&`, where `holds AND exclusive`), and triggers
   that refuse a line inside a block or a block over a line. `holds` is kept by trigger: true
   while the booking is approved or completed.
3. Pooled units cannot be summed by a constraint: they are counted inside the transaction, under
   the row lock of (1).
4. A 23P01 violation becomes a friendly "someone else just booked this slot" conflict.

`tests/Feature/ConcurrencyTest.php` races two real database sessions to prove (2).

## Database

| Table | Purpose |
|---|---|
| `users` | mirror of platform accounts (uuid = platform subject): name, e-mail |
| `members` | per workspace: a person's department, phone and job title |
| `departments` | per workspace |
| `sessions` | Laravel standard |
| `settings` | per workspace: key → jsonb value |
| `resource_types` | kind, default capacity and hours modes, rules, the details its resources record |
| `resources`, `resource_schedules`, `resource_managers`, `resource_auto_approvers`, `resource_photos` | resources, weekly hours (ISO weekday), managers, trusted requesters, photos (private disk) |
| `resource_blocks` | maintenance, repair, closure; `quantity` for part of a pool; cancelled blocks kept |
| `booking_series` | recurrence rule (frequency, interval, weekdays, end, exclusions) |
| `bookings` | one row per booking/occurrence: period, status, decision, cancellation and completion fields |
| `booking_lines` | one row per resource booked: quantity, period, `blocked_until` = end + buffer, `holds`, approval and who decided |
| `booking_status_history` | append-only transitions |
| `booking_reminders` | (booking, minutes_before) primary key: a reminder is sent once |
| `calendar_feeds` | subscription links: owner, optional resource, token hash and encrypted token |
| `audit_logs` | append-only: actor, action, entity, old/new values, IP, user agent |
| `notifications` | in-app notifications (jsonb) |
| `jobs`, `failed_jobs`, `cache` | queue and cache |

References are numbered per workspace and per year (`reference_counters`, incremented in the
writing transaction, so no gaps): `BK-YYYY-00001` (bookings), `SR-YYYY-0001` (series). They are
unique within a workspace.

## Calendar links

Approved, changed and cancelled e-mails to the organizer and creator carry an iCalendar invite.
`/feeds/{token}.ics` serves a subscription without a session: only `platform.tenant` and a
throttle. Each fetch checks the owner's access again and shows events through
`BookingVisibility`. See [ADR-0043](../../docs/adr/0043-booking-calendar-links.md).
