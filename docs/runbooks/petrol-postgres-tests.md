# Petrol: PostgreSQL and concurrency tests

The petrol suite runs on SQLite by default (fast, in memory). Row locks do
nothing there, so the money and litre guarantees that depend on
`lockForUpdate` are proved on PostgreSQL, locally and in CI.

## Safety rules

- Only ever a database whose name ends in `_test`. `tests/ConcurrencyTestCase.php`
  and `tests/Concurrency/worker.php` both refuse anything else.
- Never the local dev database (`petrol`), never a production host.
- The concurrency tests commit real rows (truncation between tests, not
  rollback), because worker processes need to see them.

## Local run

Create the test database once (local PostgreSQL 17, user `miles`):

```sh
createdb -h 127.0.0.1 -U miles petrol_test
```

Then, from `petrol-app/`:

```sh
PW=$(grep '^DB_PASSWORD=' .env | cut -d= -f2-)
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=petrol_test \
DB_USERNAME=miles DB_PASSWORD="$PW" php artisan test
```

Only the race tests: add `--testsuite=Concurrency`. On SQLite these tests
are skipped.

## What the race tests prove

`tests/Concurrency/ConcurrencyTest.php` starts several PHP processes
(`tests/Concurrency/worker.php`) that act at the same instant on the same
rows, then checks the database:

| Race | Must hold |
| --- | --- |
| Four sales of 2,000 L on a 5,000 L tank | two post, two are refused, tank never below zero |
| One phone submission sent three times at once | one sale, one Finance invoice |
| Dip posted by three approvers at once | one count movement |
| Dip posted while sales run | the dip shortage survives the sales |
| Same handover confirmed three times | safe credited once |
| Two outflows that together exceed a safe | one confirms, one is refused |
| Drawer expense approved by two people at once | one cash movement, one Finance event |
| Sale cancellation approved by two people at once | one stock return, one Finance void |
| Delivery approved three times at once | one stock receipt, one Finance bill |
| Shift submitted while sales run | every posted sale is inside the shift figures or refused |

Each worker reports `ok`, a clean `refused` (a validation answer), or an
`exception`; any exception, deadlock included, fails the test.

Removing the safe lock in `Custody::confirm` makes the overdraw test fail
(checked 2026-12-04), so the harness does detect a missing lock.

## CI

`.github/workflows/tests.yml` runs the petrol job against a `postgres:17`
service (`petrol_test`), like the finance and payroll jobs.
