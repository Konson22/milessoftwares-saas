# Administrator guide

## First steps after installation

1. The workspace owner signs in from the workspace (`/booking`). Central set the workspace up
   when it got access: its name, time zone and three resource types to start from (meeting
   room, vehicle, equipment).
2. **Settings → Organization**: name, logo, time zone, date/time format, working days and
   default hours.
3. **Settings → Booking rules**: durations, notice, days ahead, cancellation and modification
   deadlines, preparation buffer (a new buffer also applies to every upcoming booking, and is
   refused while it would leave two approved bookings or a booking and a block without a gap),
   recurrence limits, reminders, auto-completion, whether staff
   see other people's booking titles. These are the workspace's defaults: a resource type or a
   single resource can set its own durations, notice, days ahead and buffer.
4. **Settings → Notifications**: e-mail on/off per event, footer. Mail server settings live in
   `.env` (`MAIL_*`), never in the database.
5. **Departments**, **Resource Types**, then **Resources** (see below).
6. **People**: invite colleagues and give them a Booking role on the workspace's access page in
   Central (the People page links to it). Then set each person's department, phone, job title
   and the resources they manage on Booking's People page.

## Roles

| Role | Can |
|---|---|
| Administrator | everything |
| Resource Manager | dashboard, calendar, own bookings; approve, block and edit the resources they manage; reports for those resources |
| Staff | calendar, request and manage own bookings, own reports |
| Guest | read-only occupancy calendar |

Roles are Booking's catalog roles, given on the workspace's access page in Central; the
workspace owner can do everything. A change applies within a minute.

## Resource types and resources

A **type** groups what people book and gives new resources their defaults. Its kind (space or
asset) is fixed once created. It can list details each resource records, such as a plate number.

A **resource** is one bookable thing, or a stock of identical ones:

- **How it is booked**: *one booking at a time* (a room, a car) or *several identical units*
  (12 laptops). This is fixed once created. The number of units cannot drop below what is
  already booked.
- **Opening hours**: *within opening hours, same day* (rooms); *pick up and return during opening
  hours* (vehicles and equipment, which may stay out for days); or *any time*.
- **Booking rules**: leave one empty to use the type's value, then the workspace's. Loans over
  several days need a longest duration that allows them.
- Seats (spaces), location, contact, photos, status and managers. Managers edit their own
  resources; only an administrator changes status, approval policy, units and managers.

**Block period** takes a resource out for maintenance, repair or closure. For a stock you can
block some units and leave the rest bookable.

## Approval policies per resource

When a booking holds several resources, each is decided by its own managers. The booking is
confirmed when none is left waiting; refusing one refuses the whole booking.

- **Manual**: every request waits for one of the resource's managers.
- **Automatic**: valid requests are approved at once.
- **Authorized people**: requests from the listed people are approved at once; others wait.
- Optional limit: automatic approval only up to N minutes.

## People

Removing someone's Booking access in Central (or their workspace membership) shuts them out of
Booking within a minute. Their bookings and history stay, so the audit trail stays complete.

## Reports

Reports and Analytics: general summary, utilization (reserved ÷ available hours, counted per unit, blocks
excluded), departments, users, approvals and cancellations, booking history.
Filter by dates, resource type, resource, department, organizer, status; export PDF or Excel; print. Every export
is recorded in the audit trail. Resource managers see their resources; staff see their own bookings.

## Audit trail

Read-only list of booking changes, decisions, blocks, resource, calendar link, people and settings changes and
exports, with old and new values and IP address. Records cannot
be edited or deleted, even directly in the database (triggers refuse it).

## Calendar links

People can subscribe to their own bookings, or to one resource, from Google Calendar, Outlook or
Apple Calendar. A link opens without signing in and shows what its owner may see, so it must be
kept private. It stops working when the owner loses access to Booking, makes a new link or
removes it. Creating, renewing and removing links is in the audit trail.

## Operations

See [operations.md](operations.md) for deployment, the queue worker, the scheduler, backups
and recovery.
