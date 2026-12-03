# Runbook: launching Miles Assets Management System for sale

Prepared 2026-12-03. Owner decisions the same day: name "Miles Assets Management System", demo pricing
(USD 49), go-ahead to commit and deploy, demonstration workspace in **Miles Global**. Asset Management is the `logbook` application (`logbook-app`), renamed for
display only (ADR-0039 D1); it is sold to any client like the other products (WHO is one client).

## 0. What is shipping

| Area | What | Where |
| --- | --- | --- |
| Asset Management | ADR-0039 phases A–E (allocation rules, handovers, movements, transfers, register refinements, verification, approvals, reporting centre, import, backups) and ADR-0040 O1–O6 (branches/offices/stores/staff, subcategories, office/staff/store assignments, movement paths, dashboards, reports, verification scopes, navigation) | `logbook-app/` (uncommitted), catalog **1.14.1** |
| Central | ERP product renamed "Miles Assets Management System"; public `/apps/assets` page now the real product (linked to the `logbook` application, before the Logbook page); `assets-standard` plan in the local seeder | `central-app/database/erp-products.json`, `resources/content/marketing-catalog.json`, `database/seeders/LocalPlansSeeder.php`, `tests/Feature/Marketing/MarketingSiteTest.php` |
| Sales material | Profile deck (13 slides) | `docs/marketing/miles-assets-profile.pptx` |
| Docs | ADR-0039 §14, ADR-0040 §4–§9, runbooks `asset-backups.md` and this one | `docs/` |

Not part of this launch (other work in the same working tree, commit separately or leave out):
`booking-app/`, `central-app/public/images/hero/*`, the Booking marketing entry and test.

Checks done locally on 2026-12-03: logbook-app SQLite 529 passed / 2 skipped, PostgreSQL 531 passed
(`--processes=4`), PHPStan at its baseline (76), TypeScript clean, Vite build ok; central-app marketing
tests 72 passed.

## 1. Commit (on `products/mel-collect`, as the previous Logbook releases)

Two commits, so the product and the Central wording can be reverted apart:

1. `logbook-app/` + `docs/adr/0039*`, `docs/adr/0040*`, `docs/briefs/asset-tracer-*`, `docs/runbooks/asset-backups.md`,
   `docs/runbooks/backup-restore.md`: "Assets Management: organization, assignment types, movements,
   dashboards, reports, import, backups (ADR-0039 A–E, ADR-0040 O1–O6)".
2. `central-app/database/erp-products.json`, `central-app/resources/content/marketing-catalog.json`
   (only the `assets` and `logbook` entries), `central-app/database/seeders/LocalPlansSeeder.php`,
   `central-app/tests/Feature/Marketing/MarketingSiteTest.php` (only the slug order line),
   `docs/marketing/miles-assets-profile.pptx`, `docs/runbooks/assets-launch.md`: "Central: sell Miles
   Assets Management".

The marketing catalog and its test also hold the uncommitted Booking entry: stage hunks with
`git add -p`, or commit Booking first.

## 2. Production deploy

Release as usual (`docs/runbooks/deploy.md`), `PRODUCTS` already includes `logbook`:

```bash
# before: a dump of the logbook database (all migrations are additive, but backups are cheap)
sudo -u postgres pg_dump -Fc logbook > /root/backups/logbook-before-assets-launch-$(date -u +%Y%m%d-%H%M%S).dump
ops/deploy/deploy.sh <commit>
```

`deploy.sh` migrates every product (18 new logbook migrations, `2026_12_04_100000` …
`2026_12_10_200000`, all additive; one backfills custody assignment types and movement detail and
adds a one-open-custody unique index), imports catalogs (**1.14.1**: organization permission and role
templates) and syncs `erp-products.json` (the product name).

Before running it, check that no asset has two open custody rows, or the new unique index fails the
migration:

```sql
select organization_id, log_resource_id, count(*) from log_resource_assignments
where role = 'custodian' and ends_on is null group by 1, 2 having count(*) > 1;
```

New settings in the shared logbook `.env` (see `asset-backups.md`): `LOGBOOK_BACKUP_KEY` (generate and
store a copy in the secret store **before** the first backup), `LOGBOOK_BACKUP_DISK` (an off-site
disk), optionally `LOGBOOK_BACKUP_TIME`, `_RETENTION_DAYS`, `_KEEP`. The scheduler timer already runs
`schedule:run`, which now includes `logbook:backups`.

After the deploy:

- `curl -fsS https://milessoftwares.com/up`, open a workspace's `/logbook`: Organization › Dashboard,
  Assets, Operations, Physical verification, Administration › Import and Backups appear for a manager.
- Administration › Backups › **Back up now**, then **Verify by restoring**: it must pass.
- Rollback: the previous release (`ops/deploy/rollback.sh`); the migrations are additive and stay.

## 3. Plan and price on Central (admin → Plans)

Demo pricing (owner, 2026-12-03):

| Field | Value |
| --- | --- |
| Code | `assets-standard` |
| Name | Assets Management System |
| Product | Miles Assets Management System (`logbook`) |
| Applications | Miles Assets Management System (`logbook`) |
| Price | USD 49 per workspace per month |
| Trial | 14 days |
| Public, status | public, active (allowed: the product is `pilot`) |

The application has no per-plan features, so one plan with every feature (a cheaper tier would unlock
the same things). If a "Logbook Standard" plan exists on production, retire it (keep existing
subscriptions; nothing new on it). Then admin → Applications → Miles Assets Management System: **allow free
trials**, so the public page shows "Start a free trial".

## 4. Public site

Deployed with the release: `/apps/assets` (product page, now linked to the application, trial button
once trials are allowed) and `/apps/logbook` (the log-sheet view of the same app). Search titles and
descriptions are within the SEO test limits. The Android app is described as coming soon until it is
on Google Play.

## 5. Demonstration workspace

On production, a workspace kept only for demonstrations (never a client's):

1. Use the **Miles Global** workspace (owner's choice); give it the plan or a trial.
2. Open `/logbook` in it once (the demo is made by its first member).
3. From `/srv/miles/current/logbook-app`, with the organization id from Central:

```bash
php artisan logbook:asset-demo <organization-id> --slug=<slug> --production --dry-run
php artisan logbook:asset-demo <organization-id> --slug=<slug> --production
```

It creates three branches (Juba head office, Wau, Malakal), departments, ten offices and stores,
sixteen staff, the ICT category set, 38 assets with specifications, office, staff and store
assignments with handover forms, allocation rules, a transfer received, one in transit and one
waiting for approval, a damaged return, a repair in progress and an open verification count. Fictional
people and places only; three demo users at `demo.miles.invalid` cannot sign in. It refuses a workspace
that already has assets, and the data stays (the audit trail is append-only).

## 6. Sales material

`docs/marketing/miles-assets-profile.pptx` (13 slides, same style as the Finance deck). It has no
screenshots yet: once the demonstration workspace exists, add two or three (organization dashboard,
an asset with its handover form, a transfer) as was done for Finance. The price on the closing slide
is the proposed one; update it if the approved price differs.
