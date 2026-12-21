# Business continuity

## Objectives
RPO 24 h, RTO 8 h (see `backup-and-restore.md`).

## Single points of failure
| Component | Risk | Mitigation |
|---|---|---|
| One VPS | host failure, data-centre issue | daily encrypted off-site backups; documented rebuild; provider snapshot as extra |
| Miles Central (sign-in) | Finance cannot sign in if Central is down | same server and backup policy; sessions already open keep working until they expire |
| Cloudflare / DNS | outage or misconfiguration | DNS records documented; origin reachable directly by IP for the operator |
| Email (SMTP) | invitations and alerts delayed | queued and retried; owner can still approve inside the app |
| Operator | one person knows the system | this documentation; credentials in a sealed copy held by the owner |

## Scenarios and actions
- **Server lost:** rebuild per the restore procedure on a new VPS (about 4-6 h), restore the newest backup, repoint DNS.
- **Database corrupt or bad deploy:** roll back the release (previous release directory), then restore the database from the last dump if data was damaged.
- **Ransomware / compromise:** treat as S1 (`incident-response.md`), rebuild from clean image, restore backups taken before the compromise, rotate every secret.
- **Region/provider failure:** restore to another provider from the off-site copy.

## While Finance is down
Organizations can continue on paper or a spreadsheet and enter the transactions afterwards with their real dates (backdating is allowed in open periods). The complete export taken earlier (Finance > Exports) gives them their books to read.

## Testing
- Quarterly: restore test (template in `backup-and-restore.md`).
- Yearly: table-top exercise of "server lost", recording the time taken against the 8-hour target.
- After each test, update this file with what changed.

## Communication
Status message to organizations by email within 1 hour of an S1/S2; updates every 2 hours until resolved; final note with cause.
