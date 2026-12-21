# Backup and restore

Targets: **RPO 24 hours** (at most one day of data lost), **RTO 8 hours** (service restored within a working day).

## What is backed up
| Item | How | Frequency | Retention |
|---|---|---|---|
| Finance database | `pg_dump -Fc finance` | daily 02:00 | 14 daily, 8 weekly, 12 monthly |
| Platform database (Central) | `pg_dump -Fc` | daily 02:10 | same |
| Documents | `storage/app/private` (rsync/tar) | daily 02:30 | same |
| Server config | `.env` files, nginx, php-fpm | on change + weekly | 12 |
| Complete export per organization | Finance > Exports (zip + manifest) | on request | 7 days on server |

Backups are encrypted (`gpg --symmetric` or `age`), checksummed, and copied **off the server** (a different provider or region) after each run. **verify:** at the time of writing the schedule, the off-site copy and the encryption step must be configured by the operator; scripts below show the intended procedure. Do not rely on the provider's snapshot alone.

## Example script (daily)
```bash
set -euo pipefail
d=/root/backups/$(date +%Y%m%d-%H%M)
mkdir -p "$d"
sudo -u postgres pg_dump -Fc finance > "$d/finance.dump"
sudo -u postgres pg_dump -Fc miles_platform > "$d/platform.dump"
tar -C /srv/miles/shared/products/finance -czf "$d/documents.tgz" storage/app/private
( cd "$d" && sha256sum * > SHA256SUMS )
tar -C "$(dirname "$d")" -cf - "$(basename "$d")" | age -p -o "$d.tar.age"   # or gpg --symmetric
rclone copy "$d.tar.age" offsite:miles-backups/        # off-site
find /root/backups -maxdepth 1 -mtime +14 -exec rm -rf {} +
```

## Restore procedure (RTO 8 h)
1. Provision a server (same OS) or use the existing one. Install the stack (see `hosting-architecture.md`).
2. Fetch and decrypt the newest good backup; verify `sha256sum -c SHA256SUMS`.
3. `createdb finance` and `pg_restore --clean --if-exists -d finance finance.dump` (and the platform database).
4. Restore documents to `storage/app/private`; restore `.env` and nginx config.
5. `php artisan migrate --force` (only adds what the release needs), `php artisan config:cache`, reload PHP-FPM.
6. Check: sign in, trial balance balances, `select sum(debit_minor)-sum(credit_minor) from journal_lines` = 0, open a document, run a report.
7. Point DNS/Cloudflare at the new server if the IP changed.

Single-organization recovery: restore into a scratch database and use the organization's complete export format to compare, never overwrite live data blindly.

## Restore test (do at least quarterly; first one before go-live)
Report template, copy per test:

| Field | Value |
|---|---|
| Date / operator | |
| Backup used (name, age) | |
| Checksums verified | yes / no |
| Time to restore database | |
| Time to restore documents | |
| Total elapsed (target < 8 h) | |
| Journals debit = credit | yes / no |
| Trial balance matches production on backup date | yes / no |
| Sample documents open and match SHA-256 | yes / no |
| Problems found / fixes | |
| Result | pass / fail |

No restore test has been recorded yet. Until one passes, the RPO/RTO are targets, not demonstrated results.
