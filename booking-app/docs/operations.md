# Deployment, backup and recovery

## Production deployment

- Ubuntu 24.04, Nginx or Apache with PHP-FPM 8.4, PostgreSQL 15+, Supervisor, HTTPS (Let's
  Encrypt).
- `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `DB_*`,
  `SESSION_SECURE_COOKIE=true`, `SESSION_PATH=/booking`, `PLATFORM_*` (written by Central's
  `platform:local-product`, or the clients issued for production), `PLATFORM_HSTS=true` once
  HTTPS works, `MAIL_*`, `QUEUE_CONNECTION=database`, `TRUSTED_PROXIES` if behind a proxy.
- The web server sends `/booking/` on workspace hosts to the app; deploys import
  `platform/catalog.json` into Central.
- Release steps:

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
```

- Supervisor: `php artisan queue:work --tries=3 --max-time=3600` (at least one worker).
- Cron: `* * * * * php /path/artisan schedule:run >> /dev/null 2>&1`.
- The database user needs ownership of the schema for migrations; the migration runs
  `CREATE EXTENSION IF NOT EXISTS btree_gist` (superuser once, or pre-create it).
- Storage: `storage/app/private` holds resource photos and each workspace's logo; back it up.

## Backup

| What | How | When |
|---|---|---|
| Database | `pg_dump -Fc booking > booking-YYYYMMDD.dump` | daily, keep 30 days; weekly copy off-site |
| Files | `storage/app/private` (tar or rsync) | daily |
| Configuration | `.env` (store securely, it holds secrets) | on change |

Test a restore at least quarterly.

## Recovery

1. Install the release that matches the backup (same migrations).
2. `createdb booking && pg_restore -d booking booking-YYYYMMDD.dump`
3. Restore `storage/app/private` and `.env`.
4. `php artisan config:cache`, start the queue worker and the scheduler.
5. Sign in, open the calendar and the audit trail to confirm data is present.

The audit trail and status history are append-only by trigger; a restore brings back exactly
what was backed up.
