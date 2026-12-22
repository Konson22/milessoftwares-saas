# Restore drill: 21 December 2026 (local development database)

**What this is, and is not.** A real backup and restore of the Finance database using the repository's own script (`ops/backup/backup.sh`), run on the developer machine against the local `finance` database. It shows the script, the encryption, the checksum and the restore work end to end. It is **not** a production restore test: the data is development data, the machine is not the production server, and the times below say nothing about the 8-hour RTO on production. No data-loss window was measured.

| Field | Value |
|---|---|
| Date and operator | 2026-12-21, Claude (automated), on the developer machine |
| Environment | Windows 11, PostgreSQL 17.x, Git Bash; database `finance` (14 MB; 188 journals, 401 journal lines, 17 audit events, 50 migrations) |
| Backup | `PGDATABASE=finance BACKUP_GPG_RECIPIENT=<throwaway key> PG_BIN=... bash ops/backup/backup.sh` |
| Result of backup | `finance-<stamp>.dump.gpg` (75 KB) and `.sha256`; the unencrypted dump was removed by the script, as designed |
| Backup time (dump, encrypt, checksum) | 1 s |
| Checksum verified | yes (`sha256sum -c`: OK) |
| Decrypt and restore into a new database | 4 s in total (`gpg --decrypt`, `createdb`, `pg_restore --exit-on-error`), exit code 0 |
| Journals, journal lines, audit events, attachments, migrations: live vs restored | 188/401/17/0/50 and 188/401/17/0/50: identical |
| Debits minus credits over all journal lines, restored | 0 |
| Documents checked against their SHA-256 | not applicable: the local database holds no attachments |
| Audit chain verified | not done: `restore.sh` verifies the platform's audit chain with a Central command and does not apply to Finance |
| Cleanup | scratch database dropped, throwaway key and files deleted |
| Problems found | none |
| Result | pass (local) |

**Still needed for the submission:** the same drill on a server restored from the real off-site backup, with a realistic data volume and the Finance documents archive, recording the elapsed time against the 8-hour RTO and the age of the dump against the 24-hour RPO. Use the template in `backup-and-restore.md`.
