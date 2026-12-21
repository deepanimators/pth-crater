# Runbook: backup and restore (TUC Book)

Last reviewed: 2026-12-21. Never upload dumps to R2/public places. Never run restore tests against production.

## Backups that exist today

| Backup | How | Where | Retention |
|---|---|---|---|
| In-app Backup page (Settings > Backup) | `app/Services/Backup/BackupService.php`: logical export of all tables, constraints, indexes, trigger functions (audit append-only, ledger guard), AES-256-GCM encrypted with a key derived from `APP_KEY`, magic `CRBK1`, archive `*.tar.gz.enc` | private R2 bucket `pth-crm` under `backups/` | newest 30 (`KEEP`), manual only; **no schedule** (no cron on Vercel yet) |
| Full logical export to the laptop | scratchpad `backup_neon.py` (not in the repo; keep a copy with the owner) | `~/Backups/pth-crater/neon-<timestamp>.tar.gz` | manual; latest on 2026-12-20 20:32 |
| Neon point-in-time restore | Neon console, restore to a new branch | Neon | window depends on plan (verify) |

Download size through the app is capped ~4.4 MB by the host (4.5 MB response limit); use the laptop script when larger.

**Take a backup before any data or DDL change** (CLAUDE.md).

## Restore drill (do quarterly; time it; record RPO/RTO observed)

1. Create a scratch Postgres (local Docker `postgres:16` or a **new Neon branch**; never production).
2. Decrypt and unpack:
   ```bash
   php scripts/restore-backup.php crater-YYYYMMDD-HHMMSS.tar.gz.enc ./restore-out --key=base64:<APP_KEY>
   ```
   The key defaults to `APP_KEY` in `./.env`. The output folder contains `README.txt`.
3. Load in the order given by the generated README: schema/data files, then
   `psql DB -f constraints_indexes.sql`, then `psql DB -f triggers.sql` (functions + append-only audit trigger and ledger balance guard).
   Use the **unpooled** host for DDL.
4. Verify:
   * row counts per table vs the live database at the backup time;
   * `SELECT` trial-balance reconciles (debits = credits), see `docs/general-ledger/04-design.md` section 8;
   * audit chain: point a local app at the restored DB and call `GET /api/v1/audit-logs/verify`: `verified: true`;
   * log in, open an invoice and render its PDF.
5. Record: backup age (achieved RPO), elapsed time (achieved RTO), problems found. Delete the scratch database and decrypted files.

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

No scheduled backup, no off-site second provider copy, no timed restore drill on record yet. Neon PITR retention not verified.
