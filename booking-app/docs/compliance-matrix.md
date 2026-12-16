# Requirements compliance matrix

Classification: **Met** — built and tested; **Met (manual)** — built, verified by the manual
checklist only; **Partial** — part built, gap stated; **Not met** — not built; **Out of scope** —
excluded by the brief.

| Area | Requirement | Status | Where / evidence |
|---|---|---|---|
| Access | Sign-in, sign-out, password reset, invitations | Met | Central single sign-on (platform client); `PlatformTest` |
| Access | Roles and permissions, enforced server-side | Met | `platform/catalog.json`, `config/booking.php`, policies, `PagesTest`, `PlatformTest` |
| Access | Lockout / throttling, password policy, session timeout | Met | Central's sign-in |
| Access | Remove access, keep history | Met | Central access page; `AdministrationTest` |
| Resources | Register of types and resources: seats or units, location, details, photos, hours, status | Met | `ResourceController`, `ResourceTypeController`, `AdministrationTest` |
| Resources | Live availability (available / occupied / later / unavailable) | Met | `ResourceAvailability`, dashboard, resources list |
| Resources | Maintenance / closure blocks, whole or some units, never silently cancelling | Met | `BlockService`, `ConflictTest` |
| Booking | Request with title, purpose, participants, department, several resources, remarks | Met | booking form, `BookingRequest` |
| Booking | Real-time availability check with reasons and alternatives | Met | `/bookings/check`, `ConflictTest` |
| Booking | No double booking, adjacent allowed, buffer | Met | exclusion constraint, `ConflictTest` |
| Booking | Pooled units, several resources, multi-day loans | Met | `ResourceBookingTest` |
| Booking | Concurrency safety | Met | row lock + DB constraint, `ConcurrencyTest` (two sessions) |
| Booking | Capacity, opening hours, notice, advance limit, duration | Met | `Availability`, `ConflictTest` |
| Booking | Modify (re-approval on material change), cancel with reason | Met | `BookingLifecycleTest` |
| Booking | Recurring bookings, conflicts never skipped silently | Met | `RecurrenceTest` |
| Booking | Booking on behalf of others | Met | `bookings.manage_all` |
| Booking | Confidential meetings, visibility settings | Met | `BookingVisibility`, `AdministrationTest` |
| Approval | Manual, automatic, authorized-people policies, decided per resource | Met | `BookingLifecycleTest`, `ResourceBookingTest` |
| Approval | Re-check at approval; competing requests shown | Met | `ConflictTest` |
| Approval | Rejection reason required | Met | `BookingLifecycleTest` |
| Lifecycle | Valid transitions only; history kept | Met | `BookingStatus`, `BookingLifecycleTest` |
| Lifecycle | Auto-complete past meetings | Met | `booking:complete-past`, test |
| Calendar | Day / week / month / list / schedule views, filters | Met (manual) | `calendar/index.tsx`; feed tested in `PagesTest` |
| Notifications | In-app + e-mail for request, approval, rejection, change, cancellation, closure | Met | `NotificationTest` |
| Notifications | After commit, no duplicates, reminders once | Met | `NotificationTest` |
| Reports | Summary, utilization, departments, users, operations, history | Met | `BookingReports`, `ReportsAndAuditTest` |
| Reports | PDF and Excel export, print, role-scoped | Met | `ReportsAndAuditTest` |
| Dashboard | Role-aware dashboards from real data | Met | `DashboardController`, `PagesTest` |
| Audit | Immutable audit trail, no secrets, filters | Met | DB triggers, `ReportsAndAuditTest` |
| Settings | Organization, booking rules, notifications, security | Met | `SettingsController`, `AdministrationTest` |
| UI | Responsive, accessible labels, keyboard use | Met (manual) | no formal WCAG audit — see known limitations |
| Docs | Install, user manual, admin guide, backup, deployment, limitations | Met | `README.md`, `docs/` |
| Testing | Automated tests incl. PostgreSQL concurrency | Met | `php artisan test` |
| Testing | Browser end-to-end tests | Not met | manual checklist instead |
| Integration | External calendars (Outlook/Google/Apple) | Partial | one way: invites and subscription links, `CalendarFeedTest`; no sync back |
| Scope | SSO, payments, multi-tenancy, mobile app | Out of scope | brief exclusions |
