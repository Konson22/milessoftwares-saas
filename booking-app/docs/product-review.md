# Miles Booking: product review and features

Status as of 2026-12-15. Sources: the code in `booking-app/`, the other files in `docs/`,
[ADR-0042](../../docs/adr/0042-miles-booking-general-platform.md),
[ADR-0043](../../docs/adr/0043-booking-calendar-links.md) and the test suite.

## 1. Summary

Miles Booking lets an organization book the things it shares: meeting rooms, vehicles and
equipment. People pick a resource and a time and see at once if it is free. Each resource has its
own approval rules. The calendars, reports and audit trail come from the same data. It is a Miles
platform product: people sign in through Central, each workspace has its own data, and roles are
given on the workspace's access page.

| | |
|---|---|
| **Who it is for** | Offices, NGOs and country offices that share rooms, a vehicle pool and equipment, and that need approvals and a record of who booked what |
| **Stage** | Phase B1 of ADR-0042 (resources and member bookings) is built. Calendar links (ADR-0043) are built |
| **Production** | Deployed (release 20261209155242, commit c1394d0). In Central the product is *planned*: it has no plan or price, the free trial is off and no workspace has access |
| **Quality checks** | 106 Pest tests on PostgreSQL, PHPStan level 7, Pint, TypeScript and build checks |
| **Mobile app** | Not built. Booking works in the phone's browser. A phone app is proposed in section 8 |
| **Stack** | Laravel 13, Inertia 3 + React 19, Tailwind 4, PostgreSQL, FullCalendar 6, Recharts, dompdf, OpenSpout |

**Verdict:** the core is ready to sell for internal resource booking. The double-booking
guarantee, approvals per resource, recurring series and audit trail are stronger than most
tools in this class. To launch, it needs a plan and price in Central, one check in a real
browser, and the uncommitted UI work committed and deployed. It does not yet cover public or
paid booking, appointments or events (phases B2–B6).

## 2. Features

### 2.1 Resources

- **Resource types** set by the workspace (for example meeting room, vehicle, equipment), each
  of kind *space* or *asset*. A type gives its resources default rules and can list extra
  details each resource records, such as a plate number.
- **Two booking modes**: *one booking at a time* (a room, a car) or *a stock of identical units*
  (12 laptops, 4 projectors). In stock mode, bookings can overlap while units remain.
- **Three hours modes**: within opening hours on the same day (rooms); collected and returned
  during opening hours, with loans over several days (vehicles, equipment); or any time.
- **Weekly opening hours**, seats, location, contact person, photos (stored on a private disk),
  status and managers.
- **Live status** on every resource: *Available*, *Occupied*, *Reserved later today* or
  *Unavailable*. A stock shows how many units are free.
- **Maintenance, repair and closure blocks**, for a whole resource or some units of a stock.
  Bookings that fall inside a block are listed and are only cancelled if someone ticks them.
- Rules apply in layers: the resource's own value, then its type's, then the workspace's.

### 2.2 Booking

- Title, purpose, participants, department, remarks, and **several resources in one booking**
  (room + car + projector), with a quantity for stocks.
- **Availability is checked while you type**. The panel says what is wrong (outside opening hours,
  over capacity, already booked, not enough units, too little notice, too far ahead, too long)
  and offers **free alternatives**: the nearest free times that day, then a similar resource at
  the same time.
- **No double booking**: bookings that only touch end to end are allowed, and a cleaning or
  setup buffer can be added after each booking.
- **Recurring bookings**: daily, weekly on chosen weekdays, or monthly, ending on a date or after
  a number of times. Every occurrence is checked. A clash is never skipped silently: the person
  changes the time or excludes that date.
- **Modify** a booking, or a series by scope (this occurrence, this and later ones, all). A
  material change (new time, more people, another resource, more units) goes back for
  approval, but only for the lines it affects.
- **Cancel** with a reason, by scope for a series.
- **Book for someone else** (`bookings.manage_all`).
- **Confidential bookings** and a workspace setting for whether staff see colleagues' titles.
- References numbered per workspace and per year with no gaps: `BK-2026-00001`, `SR-2026-0001`.

### 2.3 Approvals

- One policy per resource: **manual**, **automatic**, or **authorized people** (trusted
  requesters are approved at once). Automatic approval can be limited to N minutes.
- **Each resource is decided by its own managers.** The booking is confirmed once no resource is
  still waiting. If any resource is refused, the whole booking is refused.
- Availability is **checked again when approving**. The approver sees competing requests and
  conflicts.
- A rejection needs a reason.
- A request nobody decides before its start time **expires**. When one request is approved, the
  other requests for the same slot are told it is taken.

### 2.4 Lifecycle

`pending → approved | rejected | cancelled | expired`; `approved → cancelled | completed`. Any
other change is refused. Every change is stored in the status history and the audit trail.
Approved bookings can be marked completed automatically when they end (a setting).

### 2.5 Calendar

- Day, Week, Month and List views, plus **Schedule** (one row per resource for one day).
- Filters: type, resource, department, status, title.
- Drag across empty time, or click a free slot in Schedule, to start a booking there.
- Pending requests appear dashed: the time is asked for but not confirmed.
- What each person sees in the calendar follows the visibility rules, and the filtering is done
  in the database query.

### 2.6 Google, Outlook and Apple calendars (one way)

- Approved, changed and cancelled e-mails to the organizer carry an **iCalendar invite**.
- **Subscription links** for your own bookings or for one resource. The token is stored hashed
  and encrypted. Access is checked again on every fetch. A person can renew or remove a link,
  and each change is recorded in the audit trail.

### 2.7 Notifications

- In-app bell and e-mail for: request received, approved, rejected, modified, cancelled,
  expired, slot taken, reminders and closures.
- Notifications are sent only after the database commit and never twice. Each reminder is sent
  once per interval (enforced by the database). E-mail can be switched on or off per event.

### 2.8 Dashboards and reports

- **Dashboards by role**: staff see their upcoming bookings, what is free now and notifications.
  Managers and administrators also see today's schedule, pending approvals, utilization and
  trends.
- **Six reports**: summary, utilization (booked hours ÷ available hours, per unit, blocks
  excluded), departments, users, approvals and cancellations, history.
- Filters by dates, type, resource, department, organizer and status. **PDF and Excel export**
  and print. What each report shows depends on the person's role. Every export is recorded in
  the audit trail.

### 2.9 Administration

- **Settings**: organization (name, logo, time zone, formats, working days, hours), booking
  rules (durations, notice, days ahead, cancel/modify deadlines, buffer, recurrence limits,
  reminders, auto-complete, visibility), notifications.
- **People**: department, phone, job title and managed resources. Accounts and roles come from
  Central. Removing someone's access shuts them out within a minute and keeps their history.
- **Departments** and **resource types**.
- **Audit trail**: read-only, with old and new values, IP address and user agent. Database
  triggers refuse edits and deletes, and secrets are never stored in it.

### 2.10 Roles (catalog 2.0.0, 18 permissions)

| Role | Can |
|---|---|
| Administrator | everything |
| Resource Manager | approve, block and edit the resources they manage; reports for those resources |
| Staff | request and manage their own bookings; their own reports |
| Guest | read-only calendar showing when resources are booked |

The workspace owner can do everything without a role. Every permission is checked on the server,
and the UI only hides what a person cannot do.

## 3. Strengths

1. **Double booking is impossible, even when two people book at the same moment.** A PostgreSQL
   exclusion constraint blocks overlaps for one-at-a-time resources, whatever code path writes
   the booking. Stocks are counted while the resource row is locked. Triggers stop a booking
   inside a block and a block over a booking. A test runs two real database sessions against
   each other to prove it.
2. **Approval per resource** fits real organizations: the fleet manager approves the car and the
   facilities manager approves the room, in the same booking.
3. **Nothing is lost silently**: recurring clashes, blocks over bookings and buffer changes are
   shown to a person and never applied without a decision.
4. **Audit trail that cannot be changed**, even directly in the database. This matters to
   donors and auditors.
5. **Working with Google, Outlook and Apple calendars needs no setup**: there is no OAuth
   consent or Google app review. Invites and subscription links work with every calendar app.
6. **It shares the platform's sign-in, workspaces, roles and billing**, so it can be sold next to
   the other Miles apps without its own user management.
7. **Documented**: user manual, admin guide, architecture, operations, requirements compliance
   matrix, known limitations.

## 4. Gaps and weaknesses

| Gap | Impact | Planned in |
|---|---|---|
| No public booking page; only members can book | Cannot serve venues, clinics or rentals that take outside customers | B4 |
| No prices, invoices or payments | Cannot charge for halls, vehicles or equipment | B5, B6 (Flutterwave chosen) |
| No services/appointments (booking a person's time) | Not usable for consultations or inspections | B2 |
| No events with seats, tickets or a waitlist | Not usable for trainings or conferences | B3 |
| Rooms are booked within one day only | A three-day workshop needs a daily series | — |
| No check-out/return record; units are counted, not told apart | No record of who collected a laptop or its condition. Miles Assets covers that today | — |
| Calendars are one way, with no Teams/Zoom links | Changes made in Outlook are not seen by Booking | Google API push later (opt-in) |
| No drag-to-move in the calendar | Changes go through the Modify form | — |
| No browser end-to-end tests, no formal WCAG audit | UI regressions are found by hand | — |
| No mobile app; the web pages work on a phone's browser | No push notifications, no quick approval from a phone, no scanning of a vehicle or item label | Section 8 |
| English only | Weaker fit for non-English field offices | — |
| Attendance is not recorded; completion is assumed | No no-show reporting | B7 |

## 5. Open risks and unverified points

- **Not yet sellable**: Central lists Booking as *planned* with no plan, price or trial. Nobody
  can use it on production until those are set and a workspace is given access.
- **Uncommitted work**: the working tree holds UI and docs changes to 27 booking-app files
  (pages, layout, filters, CSS, docs) that have not been committed or deployed.
- **No browser check recorded**: tests render every page per role over HTTP, but nobody has done
  a recorded visual pass at desktop and phone widths.
- **E-mail depends on the queue worker and SMTP** in each environment. In-app notifications work
  without them.
- **PostgreSQL only**: the exclusion constraint and the triggers are part of the design.
- The public page and online payments (B4–B6) will bring new attack surface: guest abuse,
  payment webhooks and checkout holds. ADR-0042 covers this, but nothing is built yet.

## 6. Recommendations

1. **Launch internal booking now**: commit and deploy the pending UI work, do one Playwright pass
   at desktop and phone widths, then add a plan and price in Central, switch the trial on and
   give the demo workspace access.
2. **Next phase: B4 + B5** (public page, prices and offline payments). Selling to venues and
   rental businesses needs these, and they depend on no outside provider. B2 (appointments) and
   B3 (events) can come after, depending on which customers ask.
3. Add a short **check-out/return** step for equipment (who collected it, when, its condition),
   or link to Miles Assets. This is the most common request from fleet and IT teams.
4. Add a small **Playwright smoke suite** (book, approve, cancel) before B4 adds public pages.
5. Build the **phone app** (section 8) after the launch, once real workspaces use Booking. Its
   biggest gain is approvals and reminders that reach managers away from their desks.

## 7. Roadmap (ADR-0042)

| Phase | Content | State |
|---|---|---|
| B1 | Resources, member bookings, approvals, recurrence, calendar, reports | **Built, deployed** |
| — | Calendar links (ADR-0043) | **Built, deployed** |
| B2 | Services and appointments | Not started |
| B3 | Events, sessions, tickets, waitlist, check-in | Not started |
| B4 | Public booking page, guest bookings | Not started |
| B5 | Prices, taxes, deposits, invoices, offline payments | Not started |
| B6 | Online payments (Flutterwave) | Not started |
| B7 | Revenue and no-show reports, discount codes, polish | Not started |
| M1 | Phone app for members and managers (section 8) | Proposed, not in ADR-0042 |

## 8. Mobile app

### 8.1 Current state

- **There is no Miles Booking phone app.** People use the web pages in the phone's browser.
  They work at phone width, but there are no push notifications, no home-screen icon and no
  camera use.
- **Booking has no API for a phone.** booking-app has web routes only. A phone app needs a
  `api/v1` with token sign-in first, the same way Logbook and Petrol do it.
- **The `booking-mobile-app` folder is not Booking's app.** It holds the Miles Logbook phone app
  (package `com.tatook.logbook`, product path `logbook`). Git still tracks those files as
  `logbook-mobile-app`, so the folder was renamed on disk only. Its *Bookings* screen reserves
  assets through Miles Assets (ADR-0036), not through Miles Booking.

### 8.2 Proposed scope (M1)

An Android app (Expo, like the other Miles phone apps) for the people who book and the people
who approve. Administration stays on the web.

| Screen | What it does |
|---|---|
| Sign-in | Through Central (OIDC with PKCE, or Google through Central), tokens kept in the phone's secure store. Reuses the Logbook app's sign-in code |
| Home | Upcoming bookings, requests waiting, what is free now |
| New booking | Resource, time, quantity and participants, with the same live availability check and free alternatives as the web |
| My bookings | Upcoming, pending, past; modify or cancel (with series scope) |
| Approvals | For resource managers: approve, or reject with a reason; availability is checked again on the server |
| Schedule | Today's schedule by resource, read-only |
| Scan | Scan a resource's label to see whether it is free and book it on the spot |
| Notifications | Push for approvals, rejections, changes, expiry and reminders, next to the in-app bell |

### 8.3 Design choices

- **Online only.** A booking is only valid once the server has checked it and the database has
  accepted it, so the phone never confirms a booking offline. It can keep a read-only copy of
  your upcoming bookings for when the signal drops.
- **The server keeps every rule.** The phone shows the server's availability result and never
  copies the rules, so the web and the phone cannot disagree.
- **Safe retries.** Every create or change carries an idempotency key, so a request repeated on a
  bad connection books once.
- **Same roles and visibility** as the web: Guest sees occupancy only, confidential bookings stay
  hidden.

### 8.4 Work needed

1. Booking API (`api/v1`): session from a Central token, me/permissions, resources, availability
   check, bookings (create, modify, cancel), approvals, schedule, notifications, push tokens.
   Each endpoint needs feature tests, including role checks and the idempotency key.
2. The phone app: a new Expo project with its own package name, icon and EAS project, reusing
   the shared sign-in and API client code from the other Miles phone apps.
3. Push delivery from the `Notifier` service, alongside e-mail and the in-app bell.
4. Rename the Logbook app's folder back (or move it in git) before creating the new project, so
   the two apps are not confused.
