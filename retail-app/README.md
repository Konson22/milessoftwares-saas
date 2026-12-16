# Retail

Miles' retail and wholesale product as an application of its own. **The split is on hold:** Retail
is still served by [`pharmacy-app`](../pharmacy-app/README.md) (`platform/retail.json`,
`routes/retail.php`) at `{workspace}/retail`. Nothing deploys or proxies to this folder yet.

It was copied from pharmacy-app on 2026-11-26 with the Pharmacy module taken out, and is connected
to the platform through [`miles/platform-client`](../packages/platform-client/README.md). Fixes
made in pharmacy-app since then have to be brought over before the work resumes.

Roles and permissions: [`platform/catalog.json`](platform/catalog.json) (Store Manager, Cashier,
Store Keeper).

## Code layout

| Folder                    | Holds                                                      |
| ------------------------- | ---------------------------------------------------------- |
| `app/Modules/MasterData`  | records shared by the other modules                        |
| `app/Modules/Inventory`   | items, batches and stock                                   |
| `app/Modules/Procurement` | purchasing and receiving                                   |
| `app/Modules/Sales`       | sales                                                      |
| `app/Modules/Retail`      | what is particular to a shop                               |
| `app/Http`                | branch choice, currencies, home and reports                |

## Left to do before it replaces the hosted version

- an ADR (this reverses ADR-0003 for Retail);
- the pharmacy-app fixes made after the copy;
- nginx, php-fpm, systemd, deploy and CI entries;
- removing Retail from pharmacy-app, and pointing Central's product at this app.

## Develop

`composer dev` serves it on :9700 with a queue worker and Vite; the database is `retail`.
Registering it takes Retail over from pharmacy-app on this machine:

```bash
cd ../central-app
php artisan platform:local-product retail-app --url=http://127.0.0.1:9700 --fresh
```
