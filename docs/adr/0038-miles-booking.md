# ADR-0038: Miles Booking, a meeting hall booking application

- **Status:** Accepted (2026-12-02). Decision 1 revised the same day: Booking is a platform
  product (see "Revision" below). Uncommitted at the time of writing.
- **App:** `booking-app` (port 9800), served at `{workspace}.tatook.localhost/booking`. Registered
  in Central's application registry as `booking` (status beta, so the public site shows it as
  early access, with a free trial). Catalog: `booking-app/platform/catalog.json`.
- **Origin:** a full product brief pasted 2026-12-02 ("Miles Booking — Meeting Hall Booking and
  Management System"), written as a demonstration for a tender for meeting hall booking
  software. The demo data describe a fictional "Demo Country Office"; no client branding.

## Decisions

1. ~~Standalone, not a platform product.~~ **Superseded 2026-12-02: a platform product.**
   See "Revision" below.
2. **React instead of Vue.** The brief names Vue; every Miles app uses Inertia + React +
   TypeScript and the shared `@miles/ui` shell, so Booking does too. Same server-driven Inertia
   model, same capabilities.
3. **Conflicts are prevented by PostgreSQL, not only by code.** A `btree_gist` exclusion
   constraint (`bookings_no_overlap`) on `(hall_id, tstzrange(starts_at, blocked_until, '[)'))`
   for approved and completed bookings; triggers refuse blocks over confirmed bookings and
   confirmed bookings inside blocks (SQLSTATE 23P01). The service also locks the hall row
   (`SELECT … FOR UPDATE`) and re-validates inside the transaction; a constraint violation is
   turned into a friendly conflict with alternatives. Intervals are half-open, so 09:00–10:00
   and 10:00–11:00 do not collide; the preparation buffer extends `blocked_until`.
4. **Pending requests do not hold the hall.** They may overlap; only one can be approved. The
   requester and approver see competing requests.
5. **Times are stored in UTC** (`timestamptz`) and entered and shown in the organization's time
   zone from Settings (default Africa/Juba).
6. **Recurring series are all-or-nothing.** Every occurrence is checked; a conflict refuses the
   series and lists the dates. The requester may exclude dates explicitly; nothing is skipped
   silently.
7. **Notifications after commit, once.** In-app notices are written after the transaction
   commits; e-mails are queued (`afterCommit`) and deduplicated; reminders are claimed in
   `booking_reminders` (primary key booking + interval) before sending.
8. **Audit is append-only.** `audit_logs` and `booking_status_history` refuse UPDATE and DELETE
   by trigger. Secrets (passwords, tokens) are stripped before recording.
9. **Visibility.** Staff see other people's bookings as occupancy, or with title and organizer
   if Settings allow; confidential meetings are always occupancy-only for others.

## Consequences

- PostgreSQL is required (exclusion constraints, `tstzrange`, triggers); SQLite cannot run the
  test suite.
- People, accounts and roles are managed in Central (the workspace's access page), like every
  other Miles product.

## Revision (2026-12-02): a platform product

The first build followed the tender brief: its own logins, password reset, invitations, a
Roles page and one organization. Selling it from the public site with a free trial needs the
platform, so Booking was converted the same day, like Logbook:

- **Sign-in through Central** (`miles/platform-client`): no passwords, invitations, password
  reset or lockout settings in the app. `users.id` is the platform subject (uuid); local rows
  are a mirror for names and foreign keys.
- **Workspaces.** Every business table carries `organization_id` (`BelongsToTenant`); codes are
  unique per workspace; settings, the logo, in-app notifications and the scheduled commands
  (`--workspace=`) are per workspace. The app is served at `/booking` on workspace hosts.
- **Roles from the catalog.** The 18 permissions are `booking.*` keys in
  `platform/catalog.json`, with four roles (Administrator, Hall Manager, Staff, Guest). The
  workspace owner has every permission. Roles are given on Central's access page; Booking's own
  Roles and Users pages are gone. A **People** page keeps what only Booking knows: department,
  phone, job title and the halls a person manages (`members`).
- **Provisioning** (`App\Platform\SetUpWorkspace`) names the workspace and adds the standard
  equipment list. `php artisan booking:demo-data {workspace}` adds the fictional halls and
  meetings outside production; its demo people are names only and cannot sign in.
- **Guest access** is now a role (Guest), not a setting.

The standalone build is kept at `D:/srv/backups/booking-app-standalone-20261202.tgz`.
Decisions 2-9 are unchanged.
