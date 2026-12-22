# Runbook: Backup and Restore

## What is backed up

| Data                     | How                                                             | Where                                                      | Retention                   |
| ------------------------ | --------------------------------------------------------------- | ---------------------------------------------------------- | --------------------------- |
| Database (logical)       | `ops/backup/backup.sh` nightly 02:15 UTC (`miles-backup.timer`) | Off-site bucket, GPG-encrypted                             | 35 days in bucket, 14 local |
| Database (point in time) | WAL archiving on the PostgreSQL server (e.g. pgBackRest/WAL-G)  | Off-site bucket                                            | 7 days of WAL               |
| Audit trail              | `platform:audit-export` hourly, NDJSON with hashes              | `audit` disk: write-once (S3 Object Lock, compliance mode) | 7 years                     |
| HR staff documents       | `ops/backup/backup-files.sh` nightly 02:30 UTC (`miles-backup-files@hr.timer`) | Off-site bucket, GPG-encrypted              | 35 days in bucket, 14 local |
| Product databases (Finance and the others) | `ops/backup/backup.sh` nightly 02:25 UTC, one `miles-backup-db@<database>.timer` per database (`systemctl enable --now miles-backup-db@finance.timer`) | Off-site bucket, GPG-encrypted | 35 days in bucket, 14 local |
| Finance documents        | `ops/backup/backup-files.sh` nightly 02:30 UTC (`miles-backup-files@finance.timer`, archives the product's `storage/app`) | Off-site bucket, GPG-encrypted | 35 days in bucket, 14 local |
| Passport keys, `.env`    | Secret store                                                    | —                                                          | —                           |

`backup.env` names the platform database only; every product database needs its own
`miles-backup-db@` timer enabled, and a product's files its own `miles-backup-files@` timer. **Enabling
them on the server is an operator step: the repository cannot show that it has been done** (check
`systemctl list-timers 'miles-backup*'`).

The Asset Management app (logbook-app) also makes its own encrypted backup of each organization,
with a restoration test in the app: see [asset-backups.md](asset-backups.md).

Redis holds sessions, cache and queued jobs only. Losing it signs everyone out and drops queued jobs;
webhooks and provisioning steps are kept in the database and retried by the scheduler, so nothing is
lost permanently.

## Backup configuration

`/etc/miles/backup.env` (mode 0600, owner `miles-backup`):

```
PGHOST=…  PGPORT=5432  PGUSER=miles_backup  PGPASSWORD=…  PGDATABASE=miles_platform
BACKUP_DIR=/var/backups/miles
BACKUP_GPG_RECIPIENT=backups@milesoftwares.com
BACKUP_UPLOAD_CMD=aws s3 cp --sse aws:kms
```

`miles_backup` needs only `CONNECT` and `SELECT` on every table (`pg_read_all_data`).
`backup.sh` refuses to run in production without `BACKUP_GPG_RECIPIENT`, writes files mode 0600, and
deletes the unencrypted dump on any failure (checked on 2026-10-10).

### Product files

HR keeps staff documents on its private `hr_documents` disk, under
`/srv/miles/shared/products/hr/storage/app/hr-documents` (outside the releases). The database row
describes a document, the file is only in this archive, so the two are restored together.

```bash
install -d -o miles -g miles -m 0700 /var/backups/miles/files
cp ops/systemd/miles-backup-files@.{service,timer} /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now miles-backup-files@hr.timer
```

The service runs as `miles` (the files are written 0600) with the same `backup.env`; the script
refuses to run in production without `BACKUP_GPG_RECIPIENT` and never leaves an unencrypted archive.

Restore: check the `.sha256`, `gpg --decrypt` with the offline key, then into an empty directory
`tar -xzf <archive> -C <dir>` and move `hr-documents/` into the product's `storage/app` (owner
`miles`, mode 0700 directories). A row whose file is missing gives a 404 on download, never another
file: paths are `{organization}/{employee}/{document id}`.

## Restore drill (quarterly, and before go-live)

On a staging or scratch server, never on the production database server:

```bash
aws s3 cp s3://…/db/miles_platform-<stamp>.dump.gpg .
aws s3 cp s3://…/db/miles_platform-<stamp>.dump.gpg.sha256 .
PGHOST=… PGUSER=<role with CREATEDB> APP_DIR=/srv/miles/current/central-app \
  ops/backup/restore.sh miles_platform-<stamp>.dump.gpg miles_restore_<yyyymmdd>
```

`restore.sh`:

1. Checks the SHA-256 (refuses on mismatch), decrypts with the offline GPG key.
2. Refuses to restore over an existing database. It always creates a new one.
3. Restores with `pg_restore --exit-on-error`.
4. Verifies: migration status, **`platform:audit-verify` on the restored copy** (proves no audit row was
   lost or altered), row counts of organizations, users and audit logs.

Record in the drill log: dump timestamp, restore duration, the three counts, verification output.
Compare the audit count and last hash with the newest `audit_exports` row of the same time.

## Restoring production

Only with the incident lead's approval (see [incidents.md](incidents.md)).

1. `php artisan down` on every node.
2. Point-in-time recovery to just before the incident, into a **new** cluster or database. Use the
   nightly dump only if WAL recovery is not possible.
3. Run the `restore.sh` verification steps against it.
4. Switch `DB_HOST`/`DB_DATABASE` in `/srv/miles/shared/.env`, `php artisan optimize`, reload php-fpm,
   `queue:restart`.
5. `php artisan platform:preflight`, then `php artisan up`.
6. Keep the old database untouched for the investigation.

Data written between the recovery point and the incident is lost. Products reconcile through their
own idempotent APIs. Tell affected organizations.

## Audit export

`platform:audit-export` continues after the highest `audit_exports.last_sequence`. Files are
`YYYY/MM/audit-<first>-<last>.ndjson`; each line has `prev_hash` and `hash`, so a copy can be checked
without the database. Upload failure means no `audit_exports` row is written, so the next run retries
the same range. Alert: the newest `audit_exports.created_at` older than 2 hours.
