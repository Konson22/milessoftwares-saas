# Load test: 20 concurrent users

Goal: show Finance stays responsive with 20 users working at once. Run against a **restored copy or a staging copy**, never production during working hours.

## Tool
[k6](https://k6.io) (single binary). Sign-in goes through Central, so the script takes a session cookie from a real sign-in.

## Preparation
1. Seed the NGO demo books: `php artisan finance:demo-ecass (see its --help)` (see README, "Demo books for an NGO in South Sudan").
2. Sign in as a user with reports and journals permissions; copy the Finance session cookie (`finance_session`, `XSRF-TOKEN`) from the browser.
3. `export BASE=https://<host>/finance COOKIE='finance_session=...; XSRF-TOKEN=...'`

## Run
```
k6 run load-test/finance.js
```
20 virtual users for 5 minutes (1 minute ramp). The script reads pages and reports only, so it does not alter data; writes are exercised by hand or by the Pest suite.

## Pass criteria
- p95 response time < 2 s for pages, < 5 s for reports.
- Error rate < 1 %.
- Server: CPU average < 80 %, no PHP-FPM `max_children` warnings, memory not swapping.

## Record results
| Date | Server size | Users | p95 pages | p95 reports | Errors | CPU max | Notes |
|---|---|---|---|---|---|---|---|

No run has been recorded yet; the numbers above are targets. One-vCPU hosts may need `pm.max_children` raised or a larger plan to meet them.
