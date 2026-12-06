# Runbook: Asset Management backups and restore (per organization)

ADR-0039 phase E2 (WHO Asset Tracer RFP brief §30). These backups are **in addition to** the
server-level database dumps and WAL archiving in [backup-restore.md](backup-restore.md): those
protect the whole server; these give each organization (for example WHO South Sudan) its own
encrypted, verifiable copy of its records and documents that it can download and own.

## What one backup holds

One AES-256 encrypted ZIP per organization (`logbook-backups/{organization}/BK-YYYYMMDD-NNNN.zip` on
`LOGBOOK_BACKUP_DISK`):

- every table holding the organization's records (assets, custody, handovers, movements,
  transfers, maintenance, verification, policies and exceptions, imports, the organization
  structure, logbooks and entries, **the audit trail**), one JSON object per line;
- the users those records name (id, name, email: enough to rebuild an empty database);
- every document the organization stored (asset documents and photos, entry attachments,
  verification photos, import files);
- `manifest.json`: row counts, record-id digests and SHA-256 of every table and file.

Not included, on purpose: Central's integration queues (`platform_*`), phone push tokens
(devices register again) and the backup list itself.

## Server requirement

The restoration check builds its isolated database with SQLite: the server needs the PHP SQLite
extension (`apt-get install php8.5-sqlite3`, then reload php-fpm). Installed on production 2026-12-03;
before that the first check failed with "could not find driver".

## Configuration (`logbook-app/.env`)

| Setting | Default | Notes |
| --- | --- | --- |
| `LOGBOOK_BACKUPS` | `true` | the daily run |
| `LOGBOOK_BACKUP_TIME` | `02:00` | server time; staggered after the 02:15 UTC database dump is fine |
| `LOGBOOK_BACKUP_DISK` | `local` | use an off-site disk (S3 bucket) in production |
| `LOGBOOK_BACKUP_KEY` | — | **set it** (`openssl rand -base64 48`) and store a copy in the secret store, away from the server. Without it a key derived from `APP_KEY` is used: losing `APP_KEY` would make every backup unreadable. Changing it makes older backups need the old key. |
| `LOGBOOK_BACKUP_RETENTION_DAYS` | `30` | older ones are deleted… |
| `LOGBOOK_BACKUP_KEEP` | `7` | …but the newest 7 always stay |

The scheduler runs `logbook:backups` daily (needs the usual `schedule:run` cron). It exits non-zero
when any backup fails, and tells every member with `logbook.manage` in the app. Add
`--verify` to the schedule (in `routes/console.php`) to prove each one restores, at the cost of a
migration run per organization.

## Monitoring

Administration › Backups (managers and auditors): each backup with its size, record and document
counts, status, and the last restoration test (passed/failed, how long the restore took, what did
not match). A backup is only trusted after **Verify by restoring** has passed.

## Restoration test (what "Verify by restoring" does)

1. Copies the archive, checks its SHA-256, decrypts it, checks each table's and file's SHA-256.
2. Builds an **isolated** SQLite database from the app's migrations (never the live database).
3. Loads the records, then compares every table's row count and record ids with the manifest, and
   checks that every document a record points to is in the archive, intact.
4. Records passed/failed, the problems, and the elapsed seconds (the measured restore time).

## Disaster recovery

On the replacement server, after deploying the same release and running migrations:

```bash
php artisan logbook:restore-backup BK-20261203-0001 --connection=pgsql
```

The command refuses a database that already holds the organization's records. Documents are written
back to the private disk (existing files are never replaced). Then check Administration › Backups and
the asset register, and re-run `platform:catalog-import` on Central if Central was also rebuilt.

The archive is also the organization's **complete export** (records, history, documents) for brief
§30 ownership: managers can download it; every download is in the audit trail.

## Recovery objectives (for stakeholder approval)

| Objective | Proposed | Basis |
| --- | --- | --- |
| RPO (data that could be lost) | 24 hours with these backups alone; minutes with the server's WAL archiving | daily backup; WAL in backup-restore.md |
| RTO (time to restore one organization) | 8 hours including a new server | the measured restore time on each verified backup is a small part; provisioning dominates |

**Do not claim disaster recovery works until a restoration test has passed on the production data and
a full drill (new server + `logbook:restore-backup`) has been done and dated here.**

| Drill date | Backup | Restore time | Result | By |
| --- | --- | --- | --- | --- |
| 2026-12-03 | BK-20261203-0002 (Miles Global demo workspace) | 6 s | restore check **passed** in an isolated database on the production server (not yet a full new-server drill) | Claude, at the owner's request |
