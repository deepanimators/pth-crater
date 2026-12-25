# Runbook: backup and restore (TUC Book)

Last reviewed: 2026-12-27. Never upload dumps to R2/public places. Never run restore tests against production.

## Backups that exist today

| Backup | How | Where | Retention |
|---|---|---|---|
| In-app Backup page (Settings > Backup) | `app/Services/Backup/BackupService.php`: logical export of all tables, constraints, indexes, trigger functions (audit append-only, ledger guard), AES-256-GCM encrypted with a key derived from `APP_KEY`, magic `CRBK1`, archive `*.tar.gz.enc` | private R2 bucket under `backups/`: `BACKUP_DISK` (separate bucket, see below) when set, otherwise the media bucket `pth-crm` | newest 30 (`BACKUP_KEEP`) and optionally `BACKUP_RETAIN_DAYS`; the newest 7 are never pruned. Manual from the page, **scheduled via the trigger below** |
| Full logical export to the laptop | scratchpad `backup_neon.py` (not in the repo; keep a copy with the owner) | `~/Backups/pth-crater/neon-<timestamp>.tar.gz` | manual; latest on 2026-12-20 20:32 |
| Neon point-in-time restore | Neon console, restore to a new branch | Neon | window depends on plan (verify) |

Download size through the app is capped ~4.4 MB by the host (4.5 MB response limit); use the laptop script when larger.

**Take a backup before any data or DDL change** (CLAUDE.md).

## Scheduled backup (P0-3)

Vercel has no cron daemon for long jobs, so an external scheduler calls a secret-protected route. It reuses
`BackupService` (whole-platform logical export, AES-256-GCM, key derived from `APP_KEY`) and the `CronLease` pattern
(`app/Services/Backup/ScheduledBackup.php`, a lease named `backup` so two triggers never overlap).

| Item | Value |
|---|---|
| Route | `GET|POST https://<primary domain>/internal/cron/backup` |
| Auth | header `X-Backup-Secret: <BACKUP_CRON_SECRET>` (or `Authorization: Bearer`). Unset secret or wrong value answers **404**. Not the same secret as `CRON_SECRET`. |
| Destination | disk named by `BACKUP_DISK` (`r2_backup` in `config/filesystems.php`), a **separate private** R2 bucket (`R2_BACKUP_*` env). The run refuses (`503 not_configured`) if the disk is missing, equals the media disk, has public visibility or a public `url` (`BackupService::isPrivateBackupDisk`). |
| Response | `200 {"ok":true,"status":"done","path":...,"bytes":...}`; `503` on failure/not configured; `{"status":"busy"}` while another run holds the lease |
| Retention | `BACKUP_KEEP` newest files (default 30), plus `BACKUP_RETAIN_DAYS` (default 0 = off) which drops older files but never below the newest 7 |
| Scope | the whole database (all tenants). It is an operator-only disaster-recovery artefact: never expose it to customers, never hand it to a tenant. Per-tenant exports (DPDP, `TenantExporter`) are a separate code path scoped by `company_id` and never read these files. |

Owner setup (one time):

1. Create a **second** R2 bucket (for example `pth-crm-backups`), no public access, no custom domain, no r2.dev URL. Create an API token
   scoped to that bucket only (object read/write). Optional: bucket lifecycle rule as a second retention layer.
2. Vercel env (then redeploy, env applies to new builds only): `BACKUP_DISK=r2_backup`, `R2_BACKUP_BUCKET`, `R2_BACKUP_ACCESS_KEY_ID`,
   `R2_BACKUP_SECRET_ACCESS_KEY`, `R2_BACKUP_ENDPOINT` (or reuse `R2_ENDPOINT`), `BACKUP_CRON_SECRET` (long random).
3. Schedule the trigger outside Vercel (GitHub Actions `schedule`, cron-job.org, Cloudflare Workers cron):
   `curl -fsS -m 290 -X POST -H "X-Backup-Secret: $BACKUP_CRON_SECRET" https://<primary domain>/internal/cron/backup`
   daily at a quiet hour; alert when it exits non-zero (HTTP 503). Vercel Hobby crons are once a day and cap at the function limit, so the
   existing `vercel.json` cron is kept for `/internal/cron/run` only.
4. Verify: first run, then list the bucket (object under `backups/`, non-empty), then do the restore drill below with that file.

Limits: the export is built in memory inside one function (300 s, memory-bound). When the database outgrows that, the route will start
failing with 503 (visible in the trigger's alert); switch to the laptop script or a runner with `pg_dump` and keep this route for small tenants.
Backups survive only if `APP_KEY` survives (keep an offline copy, see [secrets-rotation](secrets-rotation.md)).

## Restore drill (do quarterly and after any change to backup code; time it; record RPO/RTO observed)

Checklist (tick each, copy into the incident/ops log with date and who ran it):

- [ ] **Pick the artefact**: newest object in the backup bucket (`BACKUP_DISK`), not a hand-made file. Note its timestamp (achieved RPO = now minus that).
- [ ] **Download** it to an encrypted laptop folder (or `rclone`/R2 console). Never to a shared drive. Never into the media bucket.
- [ ] **Scratch target**: local Docker `postgres:16` or a NEW Neon branch. Never production. Record the start time (RTO clock).
- [ ] **Decrypt and unpack**:
      `php scripts/restore-backup.php crater-YYYYMMDD-HHMMSS.tar.gz.enc ./restore-out --key=base64:<APP_KEY>` (key defaults to `APP_KEY` in `./.env`).
      A wrong key fails with "Decryption failed": that is the signal your `APP_KEY` copy is wrong.
- [ ] **Load** in the order of the generated `README.txt` (unpooled host for DDL): `schema.sql`, `data/*.tsv` via `\copy`, `constraints_indexes.sql`,
      `sequences.sql`, `triggers.sql` (functions, audit append-only, ledger balance guard and, once applied, ledger immutability triggers).
- [ ] **Row counts** equal `manifest.json` for every table.
- [ ] **Ledger**: trial balance reconciles (debits = credits per company, `docs/general-ledger/04-design.md` section 8); no `posting_outbox` rows stuck in `dead`.
- [ ] **Audit chain**: point a local app at the restored DB, `GET /api/v1/audit-logs/verify` returns `verified: true`.
- [ ] **App smoke**: log in, open an invoice and render its PDF (company JPEG logo), Settings > Backup lists files.
- [ ] **Tenant isolation spot check**: log in as two different companies and confirm each sees only its own customers.
- [ ] **Record**: backup age (RPO), elapsed time (RTO), problems, fixes to this runbook. Then delete the scratch database and every decrypted file.
- [ ] **Neon PITR**: once per drill also restore to a new branch from a timestamp, and write the retention window the Neon plan really offers (still unverified).

## Restoring into production (disaster only; owner approval required)

1. Stop the bleeding (see [incident](incident.md)); take a fresh backup of the current state even if it is damaged.
2. Prefer a Neon PITR restore to a **new branch**, validate it as above, then switch `DATABASE_URL`, `DATABASE_URL_UNPOOLED`
   (and test vars unchanged) in Vercel and redeploy (env applies only to new builds).
3. Otherwise load a decrypted logical backup into a fresh Neon branch/database the same way and switch over.
4. After the switch clear stale pgbouncer plans; check audit chain, ledger balance, backups list, mail, R2 file access.

## Secrets needed

`APP_KEY` (decrypts backups; losing it makes every backup unreadable: keep an offline copy), R2 credentials, Neon credentials.
See [secrets-rotation](secrets-rotation.md): rotating `APP_KEY` makes **old backups undecryptable** with the new key, so keep the old key.

## Gaps (tracked in docs/ai-enterprise/03, C6)

Scheduled backup now exists (owner setup above) but is not live until `BACKUP_DISK`, the second bucket and the external trigger are configured. Still open: off-site second provider copy, a timed restore drill on record, Neon PITR retention not verified.
