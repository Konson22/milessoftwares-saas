# Miles Booking — Meeting Hall Booking and Management System

A Miles platform product for booking meeting halls: real-time availability, booking
requests, approval workflows, recurring meetings, maintenance blocks, notifications,
utilization reports (PDF and Excel) and a read-only audit trail.

Developed by **Miles Softwares**, owned by **Miles Global Link**. The bundled data describe a
fictional organization ("Demo Country Office"); nothing in the application represents or is
endorsed by any real organization.

- Stack: Laravel 13 (PHP 8.4), Inertia 3 + React 19 + TypeScript, Tailwind 4, PostgreSQL 15+
  (17 used in development), FullCalendar 6, Recharts, dompdf, OpenSpout.
- A platform product (`miles/platform-client`, ADR-0038 revision): people sign in through
  Central, each workspace has its own halls, bookings and settings, and roles come from
  [`platform/catalog.json`](platform/catalog.json) and are given on the workspace's access page.
- Port **9800** in development, served at `http://{workspace}.tatook.localhost/booking`.

Documentation: [`docs/`](docs/) — architecture, database, user manual, administrator guide,
testing checklist, backup and recovery, deployment, known limitations and the requirements
compliance matrix. Design decision: [ADR-0038](../docs/adr/0038-miles-booking.md).

## Install (development)

Requirements: PHP 8.4 with `pdo_pgsql`, `gd`, `zip`, `intl`; Composer 2; Node 22+; PostgreSQL
with the `btree_gist` extension available (it ships with PostgreSQL; the migration enables it).

```bash
cp .env.example .env            # then set DB_PASSWORD
composer install
npm install                     # @miles/ui is linked from ../packages/ui
php artisan key:generate
createdb booking                # and booking_test for the test suite
php artisan migrate
npm run build                   # or: composer dev (server, queue, scheduler, Vite)
php artisan serve --port=9800

# from central-app: register Booking, write its PLATFORM_* clients into booking-app/.env
# and give a workspace access (Central then provisions it)
php artisan platform:local-product booking-app --url=http://127.0.0.1:9800 --entitle=<workspace>
```

Apache (`ops/local-dev/apache-dev.conf`) proxies `/booking/` on workspace hosts to :9800.

`composer dev` runs the web server on :9800, a queue worker (`queue:listen --tries=3`), the
scheduler (`schedule:work`) and Vite together. E-mails are queued: without a worker they wait
in the `jobs` table. In development `MAIL_MAILER=log` writes them to `storage/logs`.

Scheduled commands (run by `schedule:run` every minute in production):

| Command | When | What |
|---|---|---|
| `booking:send-reminders` | every 5 min | one reminder per booking per configured interval (deduplicated in the database), in every workspace |
| `booking:complete-past` | every 15 min | approved meetings that have ended become Completed (if enabled in that workspace's Settings) |

Both take `--workspace=<slug>` to run for one workspace.

## Demonstration data

`php artisan booking:demo-data <workspace>` (not in production) fills a workspace with
fictional data. Its eight people are names only, marked "(demo)": they cannot sign in. To try
the roles, give real accounts Booking roles on the workspace's access page:

| Role (catalog key) | Can |
|---|---|
| Administrator (`booking_administrator`) | everything |
| Hall Manager (`booking_hall_manager`) | decides requests and blocks periods for the halls they manage (set on People or the hall) |
| Staff (`booking_staff`) | requests and manages their own bookings |
| Guest (`booking_guest`) | read-only occupancy calendar |

The workspace owner can do everything without a role.

Halls: **Main Conference Hall** (MCH, 50 seats, manual approval, Mon–Fri 07:30–18:00 and
Sat 09:00–13:00) and **Executive Meeting Room** (EMR, 15 seats, automatic for authorized people
up to 4 hours). Six departments, six weeks of past bookings, today's and upcoming meetings, a
weekly recurring series and two maintenance blocks.

## Tests and checks

```bash
php artisan test            # 73 Pest tests on PostgreSQL (database booking_test)
vendor/bin/phpstan analyse  # level 7
vendor/bin/pint --test
npm run types:check && npm run build
```

The suite covers sign-in and throttling, page access per role, the booking lifecycle, manual,
automatic and authorized approval, invalid transitions, overlap and adjacency (half-open
intervals), buffer, capacity, opening hours, maintenance blocks, recurring series (no silent
skipping), notifications (after commit, once only, reminders), report totals and exports,
audit immutability and secrets, and two real PostgreSQL sessions racing for the same slot.
