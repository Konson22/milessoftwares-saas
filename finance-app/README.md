# Product template ("finance")

The starting point for every Miles Softwares product (Pharmacy, Retail, School, ...): Laravel 13 +
Inertia + React, connected to the platform through
[`miles/platform-client`](../../packages/platform-client/README.md).

```bash
php templates/new-product.php pharmacy "Pharmacy" 8400   # creates pharmacy-app/ and prints the next steps
```

The script renames every `finance` (code, URL path, permissions, cookie, database) and the
display name, and leaves this folder untouched. Change the template here when every future product
should get the change.

## What a product gets

- **Lives at `{workspace}/finance`.** Every route is registered under the path
  (`routes/web.php`); the web server passes it through unchanged. Built assets go to
  `public/finance/build`.
- **Platform sign-in**, no passwords. `users` mirrors platform users (uuid = platform subject).
- **Every page behind `platform`**: the workspace comes from the host, the member's platform
  access is checked on every request, catalog permissions work with `->can(...)` and `@can`.
- **Tenant-owned data** with `BelongsToTenant` (`app/Models/Record.php`), fail closed.
- **Provisioning**: `App\Platform\SetUpWorkspace` prepares each newly entitled organization
  (`workspaces` row with its currency and time zone).
- **The platform's browser policy** (CSP with nonces, frame denial) and its look (Tailwind theme,
  UI kit, fonts), with the workspace header in `resources/js/layouts/product-layout.tsx`.
- **Tests** with `InteractsWithPlatform`: `actingAsMember('acme', ['finance.records.view'])`, no
  network.

`Record` and the records pages are an example: replace them with the product's own features.

## Develop

```bash
composer setup        # install, .env, key, migrate, build
composer dev          # php artisan serve on :8500, queue, Vite
composer ci:check     # format, lint, types, Pint, PHPStan, Pest
```

Catalog (roles and permissions): `platform/catalog.json`. Register with the local platform:
`cd ../../central-app && php artisan platform:local-product templates/product-app --url=http://127.0.0.1:8500`.

## Payroll

Payroll is its own application, `payroll-app` ([ADR-0010](../docs/adr/0010-standalone-payroll.md)).
Finance only books what it sends: `finance.payroll.posted` (one summarised journal per approved
run, no one's own pay) and `finance.payroll.paid`, posted by `App\Finance\PostEvent` like any
other product's events.

## Demo books for an NGO in South Sudan (E-CASS)

```bash
php artisan finance:demo-ecass "<workspace name or organization id>" --month=2026-03   # local
php artisan finance:demo-ecass "<workspace>" --month=2026-03 --force                    # anywhere else
```

Never runs by itself. Open Finance in the workspace once first. It loads, through the application's own
services (so the books balance): an NGO chart (programme, training, travel, vehicle, sub-grant and audit
accounts), cost centres Juba HQ, Wau and Torit field offices, a project, two donors (EU, USAID) with a grant
each (EUR and USD when the plan allows other currencies, otherwise the books' currency, with a warning), SSP/USD/EUR
rates, a budget for Juba HQ, a month of grant receipts, bills (one paid with withholding tax), payments,
journals and a payroll split between the grants, prepared, approved and paid by three different demo users.
Tax, withholding and payroll bands are **placeholders labelled "set by E-CASS"**: edit them. It switches on strict
separation of duties and "everyone is allocated" for that organization. It stops if cost centre JUBA-HQ exists.
Not covered: bank reconciliation, fixed assets, petty cash and staff advances.
