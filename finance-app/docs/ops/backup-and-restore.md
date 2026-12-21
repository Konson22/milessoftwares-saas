# Backup and restore

Targets: **RPO 24 hours** (at most one day of data lost) and **RTO 8 hours** (service back within a working day). These are targets. No timed restore has been recorded yet (see the test report at the end).

This document describes how Finance is covered by the platform's backup tooling. The authoritative runbook is `docs/runbooks/backup-restore.md` and the scripts are in `ops/backup/`; read those first. Nothing here replaces them.

## What the repository provides

| Item | Where | Detail |
|---|---|---|
| Nightly logical dump | `ops/backup/backup.sh`, `ops/systemd/miles-backup.timer` | 02:15 UTC; `pg_dump` custom format; GPG-encrypted (the script refuses to run in production without `BACKUP_GPG_RECIPIENT`); `.sha256` next to each file; unencrypted dump removed on any failure |
| Off-site copy | `BACKUP_UPLOAD_CMD` in `/etc/miles/backup.env` | Runs after each dump with the file path appended (the runbook example is an S3 bucket with KMS) |
| Retention | runbook | 14 days local (`BACKUP_RETENTION_DAYS`), 35 days in the bucket |
| Point-in-time recovery | runbook | WAL archiving on the PostgreSQL server, 7 days of WAL |
| Audit trail copy | `platform:audit-export` | Hourly, hash-chained NDJSON on a write-once disk |
| Restore | `ops/backup/restore.sh` | Verifies the checksum, decrypts, refuses to restore over an existing database, `pg_restore --exit-on-error`, then checks migrations and the audit chain |
| Complete export per organization | Finance > Exports | Zip of CSV + documents + manifest, kept 7 days; a customer-side copy, not a substitute for server backups |

## What is not shown by the repository

- The runbook's `backup.env` names `PGDATABASE=miles_platform`. `backup.sh` dumps one database per run. **Whether the Finance database (and the Finance private documents directory) has its own timer and upload is not shown in the repo.** The operator must confirm that the Finance database is dumped (one run per database, as for each other product) and that Finance documents (`storage/app/private`, outside the releases) are archived with `ops/backup/backup-files.sh`, as is done for HR documents.
- Whether the off-site upload and WAL archiving are enabled on the live server.
- Whether any restore has been performed.

## Restore procedure for Finance (target: under 8 hours)

Do this on a scratch server first; for production, only with the incident lead's approval (`docs/runbooks/backup-restore.md`, "Restoring production").

1. Fetch the newest `finance-<stamp>.dump.gpg` and its `.sha256` from the off-site bucket.
2. `ops/backup/restore.sh finance-<stamp>.dump.gpg finance_restore_<yyyymmdd>` (checks, decrypts, restores into a new database).
3. Restore the documents archive into `storage/app/private` of the Finance release, owner `miles`.
4. Check the books: `select sum(debit_minor) - sum(credit_minor) from journal_lines;` must be 0; open the trial balance and compare with the last one printed before the incident; open three documents and compare their SHA-256 with `attachments.sha256`.
5. Switch `DB_DATABASE` in the Finance `.env`, `php artisan optimize`, reload PHP-FPM, `php artisan queue:restart`.
6. If a single organization is affected, restore into a scratch database and compare against that organization's complete export (Finance > Exports); never overwrite live rows by hand.

## Restore test report (copy per test; at least quarterly and before go-live)

| Field | Value |
|---|---|
| Date and operator | |
| Dump used (name, timestamp) | |
| Checksum verified | yes / no |
| Time to fetch and decrypt | |
| Time to restore the database | |
| Time to restore documents | |
| Total elapsed (target under 8 h) | |
| Data-loss window (time of dump to time of test event; target under 24 h) | |
| Debits equal credits | yes / no |
| Trial balance matches | yes / no |
| Sample documents match their checksums | yes / no |
| Audit chain verified | yes / no |
| Problems and fixes | |
| Result | pass / fail |

**No restore test has been recorded.** Until one passes, state the RPO and RTO as targets only.
