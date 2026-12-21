# Incident response

## Roles
- **Incident lead:** the operator on call (owner of the platform until delegated).
- **Communications:** the account owner who talks to affected organizations.
- **Scribe:** records times and actions (use the template below).

## Severity
| Level | Meaning | Response target | Examples |
|---|---|---|---|
| S1 | Data exposure, data loss, or service down for all | start within 30 min, update every hour | breach, DB corruption, server down |
| S2 | One organization or feature unavailable, or ledger integrity doubt | within 2 h | failed deploy, posting errors |
| S3 | Degraded, workaround exists | next business day | slow report, email delays |

## Steps
1. **Detect and declare.** Anyone who sees something wrong tells the lead. Note the time.
2. **Contain.** Suspected account: revoke sessions and reset the second factor in Central (Members > revoke sessions); disable the user. Suspected leak: rotate the affected key (`APP_KEY`, OAuth secrets, SMTP password), maintenance mode if needed (`php artisan down`).
3. **Preserve evidence.** Do not delete logs. The audit trail is append-only; export it (Reports > Audit) and copy web/auth logs before rotating.
4. **Assess.** Which organizations, which data, since when? Use the audit trail and Central's sign-in events.
5. **Eradicate and recover.** Fix the cause, deploy, or restore from backup (`backup-and-restore.md`). Check that journals still balance.
6. **Notify.** Affected organizations are told without undue delay and within 72 hours of confirming a personal-data breach, with what happened, what data, what we did, what they should do. Regulators as the law and contracts require.
7. **Review.** Within 5 working days: timeline, root cause, what worked, actions with owners.

## Contacts (fill in)
Operator, owner, hosting provider support, Cloudflare, email provider.

## Incident record template
```
ID / severity:
Detected (time, by):
Declared (time):
Systems / organizations affected:
Data involved:
Timeline of actions:
Root cause:
Recovery (time):
Notifications sent (who, when):
Follow-up actions (owner, due):
```

## Built-in controls that help
Audit trail of every action; per-organization security policy (lockout, session timeout, MFA, password rules) and alerts to the owner; session revocation; segregation-of-duties blocks; append-only journals.
