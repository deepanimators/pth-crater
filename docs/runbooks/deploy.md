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

## CI gate and the composer audit policy (P0-4)

`.github/workflows/ci.yml` runs on every push to `master` and every pull request: `php -l` on all PHP, Pest on a Postgres service container,
PHPUnit on sqlite `:memory:` (`tests/Unit/Generated`, `tests/Unit/Ledger`), i18n completeness, committed-build consistency, and frontend/mobile
tests when spec files exist. A pull request template (`.github/pull_request_template.md`) carries the production-safety checklist.

`composer audit` prints the full advisory list but **fails the build only for advisories rated `critical`**. Reason: the Laravel 8 stack carries
known lower-severity advisories (ADR 0001) and a gate that is always red is ignored. Advisories without a severity are treated as non-critical,
so read the log. Tighten to `high` once the upgrade path (ADR 0001) lands.

## Owner steps: deploy only from a protected branch (cannot be done from the repo)

Today `master` is both the working branch and production. Target: production deploys only from `production`, which only accepts merges of
green pull requests. Nothing below can be changed by an agent; it needs the GitHub and Vercel owners.

1. **Create the branch**: `git branch production master && git push origin production` (done once, from an up-to-date `master`).
2. **GitHub > Settings > Branches > Add rule** for `production`: require a pull request before merging (1 approval if there is a second person),
   require status checks to pass (`PHP 8.1`, `Unit tests (sqlite :memory:)`, `i18n check (web + mobile)`, `Committed build consistency`),
   require branches to be up to date, block force pushes and deletions, include administrators. Also add a lighter rule on `master`
   (required checks, no force push).
3. **Vercel > Project > Settings > Git > Production Branch**: change `master` to `production`. From then on every other branch (including `master`)
   gets a *preview* deployment only. Preview deployments use the same environment variables unless you scope them: set **Preview**-scoped
   env vars to the Neon TEST branch (`DATABASE_URL` / `DATABASE_URL_UNPOOLED`) so previews can never write to production data, and leave
   `BACKUP_*`, `CRON_SECRET`, `BACKUP_CRON_SECRET` unset for Preview.
4. **Release flow**: work on `master`/feature branches -> pull request into `production` -> CI green -> merge = production deploy. A bad deploy is still
   rolled forward (see [rollback](rollback.md)), but it now needs a reviewed PR to get there, and a preview URL exists for the smoke test before merge.
5. **Update docs**: replace "every commit on `master` deploys to production" in `CLAUDE.md` / `AGENTS.md` with the branch rule, and
   change the "Deploy" section above (push `production`, not `master`).
6. Verify: push a trivial commit to `master`, confirm Vercel shows a *Preview* deployment, then merge a PR to `production` and confirm *Production*.
   Also point the uptime probe (`GET /health`, see [observability](observability.md)) at the primary domain.

Until step 3 is done, the old rule stays in force: treat every commit on `master` as a production deploy.
