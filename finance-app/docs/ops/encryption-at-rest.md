# Encryption at rest and in transit

Status: what the application does, and what must be confirmed at the hosting layer (**verify**).

## In transit
- All public traffic is HTTPS (Cloudflare edge certificate, Cloudflare origin certificate on nginx, "Full (strict)"). HSTS is sent.
- Application to PostgreSQL and Redis is on the loopback interface of the same server and not exposed publicly.

## In the application (done)
- Passwords are hashed (bcrypt/argon) in Central; Finance stores none.
- Two-factor secrets and recovery codes, API/OAuth client secrets and `encrypted` model attributes use Laravel encryption (AES-256-CBC/GCM with `APP_KEY`).
- Supporting documents carry a SHA-256 checksum so tampering is detectable.
- Backups are encrypted before leaving the server (see `backup-and-restore.md`).

## At the disk layer (**verify, not enforced by the application**)
- Hostinger VPS disks are not documented as encrypted by default. Options, in order of effort:
  1. Encrypt the backup archives (done, above) so the copies that leave the server are protected.
  2. Move PostgreSQL's data directory and `storage/app/private` onto a LUKS volume (`cryptsetup`). This protects against a stolen disk image, not against an attacker on the running server. The key must be entered or fetched at boot; plan for that in the restart runbook.
  3. Column-level encryption for specific sensitive fields (already used for secrets).
- Record the outcome here once chosen. Until a disk-level control is in place, answer the RFQ item as: application-level encryption of secrets and encrypted backups, with volume encryption planned.

## Key management
- `APP_KEY` and the backup passphrase are stored outside the repository: in the server `.env` (mode 600, owner `miles`) and in a sealed copy held by the owner. Losing `APP_KEY` makes encrypted attributes unreadable: keep an offline copy.
- Rotation: generate a new key, re-encrypt affected attributes with a one-off command, keep the old key until done. Rotate the backup passphrase yearly and when staff with access leave.
