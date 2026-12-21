# Hosting architecture

Status: describes the production design. Items marked **verify** were not checked against the live server when this was written.

## Platform
- Hostinger VPS KVM 1, Paris data centre, Ubuntu 26.04, about 50 GB disk, 1 vCPU, 4 GB RAM plus swap.
- One server runs every Miles product: nginx (TLS terminated, Cloudflare in front), PHP-FPM (one pool per app, `ondemand`, so idle apps cost no memory), PostgreSQL (one database per product, one role per product), Redis (cache, sessions, locks), and one queue worker plus scheduler timer per product.
- Finance is a separate Laravel application with its own database (`finance`). It has no login of its own: sign-in is through Miles Central (OAuth/OIDC), so passwords, MFA and security policy live in Central.

## Request path
Browser -> Cloudflare (DNS, TLS, WAF/DDoS) -> nginx on the VPS (Cloudflare origin certificate, HSTS) -> PHP-FPM pool `finance` -> PostgreSQL / Redis. Finance calls Central for sign-in and catalog and receives platform webhooks.

## Data and tenancy
Every row carries `organization_id`; all queries are scoped by the tenant trait. Journals are append-only (database triggers on PostgreSQL). Documents are stored on the private disk (`storage/app/private`), never publicly served, and listed with SHA-256 checksums.

## Capacity and limits
- Sized for tens of organizations and about 20 concurrent users on Finance (see `load-test/`). One VPS is a single point of failure: see `business-continuity.md`.
- Scale-up path: resize the VPS (more vCPU/RAM, minutes of downtime), then move PostgreSQL to its own server.

## Deployment
Release directories with an atomic `current` symlink, migrations run in the release, previous release kept for rollback (`miles-deploy`). Migrations are additive.

## Environments
Local development, and production. **verify:** a staging environment is not defined; use a restored backup (see `backup-and-restore.md`) to rehearse risky changes.

## Data residency
Primary data and backups on the Paris VPS (EU). **verify:** where off-site backup copies are stored (see `backup-and-restore.md`).
