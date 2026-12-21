# Runbook: deploy (TUC Book)

Last reviewed: 2026-12-21. Owner: platform maintainer. Applies to Vercel Hobby + vercel-php 0.5.5 (PHP 8.1) + Neon Postgres.

**There is no staging branch and no rollback.** Every commit on `master` is auto-pushed to GitHub and Vercel deploys it to
PRODUCTION. Treat `git commit` on `master` as `deploy`. (See [rollback](rollback.md) for what to do when it goes wrong.)

## Before committing

1. Work from a clean tree; re-read files other agents may have edited. Never commit secrets (`.env`, dumps, keys).
2. `php -l` every changed PHP file (CI lints all of them, but CI runs after the deploy has already started).
3. Boot the app locally through the HTTP kernel: `GET /login` must answer 200/302. No half-written providers, observers or
   routes may be registered.
4. Tests: run Pest against the **Neon TEST branch** (`DATABASE_URL_TEST` / `DB_TEST_*`) or local Postgres, never production.
5. `python3 scripts/i18n-check.py` must report all locales complete (web and mobile).
6. If you touched the frontend: rebuild with the pinned toolchain only (vite 2.6.14, vue 3.2.4, pinia 2.0.4, php shim for
   `php artisan vite:config`), restore `yarn.lock`/`package-lock.json` afterwards, keep the old hashed chunks in
   `public/build` (open tabs would 404 otherwise). CI checks that `manifest.json` only references existing files.
7. Bundle size: `.vercelignore` must keep excluding `mobile`, `docs`, `scripts`, `tests`, `*.md`. Do not add files under `api/`
   (each becomes a function; a broken bundle shows `Cannot find module '/var/task/launcher.launcher'` / "Application exited with code 1").

## Database changes (DDL) first

1. **Backup first** (see [restore](restore.md)): in-app Settings > Backup, plus the full logical export script to `~/Backups/pth-crater/`.
2. Run migrations on the Neon test branch, then production through the **unpooled** host (`DATABASE_URL_UNPOOLED`).
3. Make migrations additive and backwards compatible (the previous code version keeps serving until the new deployment is live;
   there is no way back to it). Use expand/contract: add nullable column, deploy code, backfill, only later drop.
4. After DDL that changes an existing table, clear stale prepared plans on the pgbouncer pooled host
   (`pg_terminate_backend` on idle pgbouncer backends, if permitted) or lists 500 with
   `cached plan must not change result type`. Ask the owner before terminating sessions you did not start.
5. Never leave long "idle in transaction" sessions: they hold the audit-chain advisory lock and ledger `companies FOR UPDATE`
   and make logins/saves hang.

## Deploy

1. `git commit` + push `master` (only when the task or owner says so). Vercel builds automatically.
2. Environment changes (Vercel dashboard) only apply to deployments built **afterwards**: change env, then redeploy.
3. Watch the deployment in the Vercel dashboard until "Ready".

## Smoke test after every deploy (within 5 minutes)

* `GET https://tucbook.pthapp.co.in/login` returns 200; log in as an owner; open dashboard, an invoice list, one invoice PDF
  (logo present, JPEG), Settings > Backup list.
* Create + delete a draft invoice in a throwaway company; check Audit log shows both rows and `GET /api/v1/audit-logs/verify`
  reports `verified: true`.
* Vercel function logs: no `Application exited with code 1`, no repeated 500s. Logs keep only the stack tail; reproduce locally
  through the HTTP kernel instead of guessing.
* If anything fails, go to [rollback](rollback.md) immediately; do not debug on production for long.

## Facts not verified in this repo

* Whether Vercel Hobby offers promote-previous-deployment from the dashboard: CLAUDE.md states "no rollback"; treat that as
  authoritative until the owner confirms otherwise.
