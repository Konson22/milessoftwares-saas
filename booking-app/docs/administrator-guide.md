# Administrator guide

## First steps after installation

1. The workspace owner signs in from the workspace (`/booking`). Central set the workspace up
   when it got access: its name, time zone and the standard equipment list.
2. **Settings → Organization**: name, logo, time zone, date/time format, working days and
   default hours.
3. **Settings → Booking rules**: durations, notice, days ahead, cancellation and modification
   deadlines, preparation buffer (a new buffer also applies to every upcoming booking, and is
   refused while it would leave two approved bookings or a booking and a block without a gap),
   recurrence limits, reminders, auto-completion, whether staff
   see other people's meeting titles.
4. **Settings → Notifications**: e-mail on/off per event, footer. Mail server settings live in
   `.env` (`MAIL_*`), never in the database.
5. **Departments**, **Meeting Halls** (capacity, hours, equipment, approval policy, managers,
   photos), **Equipment list**.
6. **People**: invite colleagues and give them a Booking role on the workspace's access page in
   Central (the People page links to it). Then set each person's department, phone, job title
   and the halls they manage on Booking's People page.

## Roles

| Role | Can |
|---|---|
| Administrator | everything |
| Hall Manager | dashboard, calendar, own bookings; approve, block and edit the halls they manage; reports for those halls |
| Staff | calendar, request and manage own bookings, own reports |
| Guest | read-only occupancy calendar |

Roles are Booking's catalog roles, given on the workspace's access page in Central; the
workspace owner can do everything. A change applies within a minute.

## Approval policies per hall

- **Manual**: every request waits for a hall manager.
- **Automatic**: valid requests are approved at once.
- **Authorized people**: requests from the listed people are approved at once; others wait.
- Optional limit: automatic approval only up to N minutes.

## People

Removing someone's Booking access in Central (or their workspace membership) shuts them out of
Booking within a minute. Their bookings and history stay, so the audit trail stays complete.

## Reports

Reports and Analytics: general summary, hall utilization (reserved ÷ available operating
hours, blocks excluded), departments, users, approvals and cancellations, booking history.
Filter by dates, hall, department, organizer, status; export PDF or Excel; print. Every export
is recorded in the audit trail. Hall managers see their halls; staff see their own bookings.

## Audit trail

Read-only list of booking changes, decisions, blocks, hall, people and settings changes and
exports, with old and new values and IP address. Records cannot
be edited or deleted, even directly in the database (triggers refuse it).

## Operations

See [operations.md](operations.md) for deployment, the queue worker, the scheduler, backups
and recovery.
