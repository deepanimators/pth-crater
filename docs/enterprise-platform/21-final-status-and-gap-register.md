# Final status and gap register (2026-12-26)

Everything below was verified from real output unless marked **unverified**.

## Live in production (master, deployed, smoke-tested)
- All fix waves: tenancy/auth, security, functional, GST compliance, Public API (incl. invoice/estimate/payment writes), Tally, payment links, approvals, inventory + AI assistant, privacy (DPDP), granular RBAC for the new modules, ledger hardening (refund reversal, approval gate on backfill, purchase posting licence gate), Plaid webhook signature verification, unique company slug.
- Sentry: backend (`sentry/sentry-laravel`, project `tucbook-api`) and SPA (`@sentry/vue`, project `tucbook-frontend`, DSN via `SENTRY_FRONTEND_DSN`).
- Frontend rebuilt (pinned toolchain); `public/build` pruned to the last three manifests (802 files / 60 MB crashed the Vercel function on start; 480 files / 35 MB boots).
- Session cookie is host-only on the legacy hostname, so login sticks on both domains.
- `PLATFORM_ADMIN_EMAILS` set in Vercel Production.
- The 15 pending migrations were applied to the production Neon DB on the unpooled host after a logical backup (`~/Backups/pth-crater/neon-20261226-202319-pre-migrations/prod.dump`). Production uses `artisan migrate` (140 applied before).
- Test matrix on sqlite: all suites green (see 11a-11e and the run log); 2 + 5 skips are known-bug tests.

## Built, off by default
- Hub-brokered credentials (`MARKETPLACE_CREDENTIALS_ENABLED=false`): doc 20.
- Hub-signed scheduler calls accepted on `/internal/cron/run` and `/internal/cron/backup` (existing secrets still work).

## Open items (cannot be closed from this repo)
| Item | Owner | Why |
|---|---|---|
| Hub branch `hub-integration` (scheduler trigger, vault, LLM proxy) is committed locally, not pushed/deployed | owner | hub deploy + hub DB migrations 0014/0015 + `VAULT_MASTER_KEY`, `CRON_SECRET`, LLM provider key needed |
| Per-minute scheduler pinger (Vercel Hobby crons are daily) | owner | external pinger or Vercel Pro |
| GSP vendor contract + sandbox creds; hub GSP/bank/email relay | owner | commercial |
| Razorpay platform keys | owner | each customer's own keys stay per-company |
| Vercel Pro / region, protected `production` branch, staging project | owner | plan / repo settings |
| Turn off the Vercel preview toolbar on production | owner | dashboard setting; causes report-only CSP noise |
| `RBAC_LEGACY_FALLBACK=false` after `roles:seed-templates --refresh` per company | owner | behaviour change for non-owner users |
| Laravel 9 dependency branch (156 -> 62 advisories) | owner | needs two DDL changes + staging |
| Sentry capture not yet observed end to end | **unverified** | no error has occurred since deploy |
| Bank-account create 500 and audit-log failures: no further errors seen after the migrations; the bank-account POST itself was not re-run (needs a logged-in session) | **unverified** | Update 2026-12-27: root-cause fix on branch `worktree-agent-a34467557afed9dc2` (PDO `DISABLE_PREPARES`, concurrent-create race), see doc 24; the pgbouncer mechanism itself cannot be reproduced locally, verify on the Neon test branch / after deploy |
| Old audit rows keep raw email/phone (hash chain forbids rewriting) | documented retention exception | doc 14 |
| Audit head HMAC does not stop an attacker holding APP_KEY, nor a deleted head row | residual risk | doc 14 |
| Postgres-only suites (`tests/Feature/Security`, `bulkReplace`) | CI / Neon test branch | sqlite cannot run them |
