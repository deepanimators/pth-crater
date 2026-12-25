# 06. Infrastructure and operations audit

Date: 2026-12-25. Static, read-only review (no database or network access; `.env` values not read). Companion to
[05-security-and-compliance-audit.md](05-security-and-compliance-audit.md). Items marked **(verify)** need a console check.

## 1. Topology as built

| Layer | Implementation | Evidence |
|---|---|---|
| Compute | Vercel Hobby, single PHP function `api/index.php`, runtime `vercel-php@0.5.5` (PHP 8.1), all routes rewritten to it | `vercel.json:1-18`, `api/index.php` |
| Static | Committed Vite build in `public/build`, served via `handle: filesystem` | `vercel.json:13-15`, `CLAUDE.md` |
| Database | Neon Postgres, pooled (pgbouncer) host for app, unpooled for DDL | `CLAUDE.md` Database rules, `config/database.php:69` |
| Object storage | Cloudflare R2 private bucket `pth-crm`; `visibility=private`, path-style | `config/filesystems.php:73-84` |
| Mail | SES SMTP/API | `config/services.php:23-25`, `config/mail.php` |
| Scheduler | Vercel Cron `0 3 * * *` -> `/internal/cron/run` (recurring invoices, overdue sweep, expired estimates, licence refresh; **no backup task**) | `vercel.json:9-11`, `SchedulerRunner.php:83-95`, `InternalCronController.php` |
| Queue | none (`QUEUE_CONNECTION=sync`) | `config/queue.php:18` |
| CI | GitHub Actions: PHP 8.1 (+8.3 experimental) lint, Pest on Postgres 16 service, `composer audit` (non-blocking), i18n, build manifest check, `api/` hygiene, hard-coded-domain check | `.github/workflows/ci.yml` |
| Preview | Uffizzi PR previews (Docker, MariaDB) | `.github/workflows/uffizzi-*.yml`, `uffizzi/` |

## 2. Findings (severity ranked)

| ID | Sev | Finding | Evidence | Recommendation |
|---|---|---|---|---|
| I-01 | **Critical** | **No automated backup and no off-site copy.** The only scheduler (daily cron) has no backup task; the in-app backup is manual, same R2 account/provider as the data it protects, encrypted only with `APP_KEY` (single point; loss makes all backups unreadable). Laptop script is outside the repo ("keep a copy with the owner"). RPO is effectively "last time someone clicked", RTO unmeasured. Neon PITR window plan-dependent and unverified. | `docs/runbooks/restore.md:7-13,48-50`, `SchedulerRunner.php:83-95`, `BackupService.php:28` | Add `backup` task to the scheduler (daily export to R2) plus weekly copy to a second provider/region; verify Neon PITR retention (Hobby/Free is short); keep an offline escrow of `APP_KEY`; run and time a quarterly restore drill. Note the 4.5 MB response and 300 s function limits: stream export in table chunks or run from GitHub Actions with `pg_dump` against the unpooled host (read-only role). |
| I-02 | **Critical** | **Direct-to-production deploy, no rollback, no staging.** Every `master` commit auto-deploys to prod on Hobby (no instant rollback, no promotion, no protected branches evidenced). CI runs but does not gate the deploy (Vercel deploys on push independent of Actions). A broken provider/observer reaches customers; DB cannot be rolled back with code. | `CLAUDE.md` Deploy safety, `docs/runbooks/rollback.md:3-5`, `ci.yml:3-6` | Move to Vercel Pro (rollback, preview/production promotion, deployment protection, cron per minute, longer logs), set deploy to a `production` branch updated only by a passing-CI PR, branch protection with required checks and 1 review, preview deployments on a Neon branch per PR. |
| I-03 | **High** | **Observability gap.** No error tracker, APM, uptime probe, status page, or alerting (documented gap). Logs go to `stderr` and "keep only the stack tail". Request IDs exist only inside audit rows. Cron failures return JSON to Vercel only; nobody is paged. | `docs/runbooks/incident.md:3`, `config/logging.php:64-68`, no `sentry`/`bugsnag` in `composer.json`, `routes/security.php:23-27` | Sentry (PHP + Vue) with release tags, Better Stack/UptimeRobot on `/api/ping` (`routes/api.php:143`) and a DB-touching deep health check, log drain to a retained store (Axiom/Datadog), alerts on 5xx rate, cron `ok=false`, lock-wait, queue of failed mail. |
| I-04 | **High** | **Rate limiting/cache cannot be shared across instances** (CACHE_DRIVER array/file, session cookie). Same root cause as S-01: no shared state tier (Redis) for throttles, locks (`Cache::lock` per-process: `docs/modules/05-kernel-implementation.md:155`), idempotency, or settings cache. | `config/cache.php:20`, `docs/ai-enterprise/03-...:124` | Upstash Redis (HTTP) or Neon-backed `cache`/`sessions` tables; use DB advisory locks for critical sections (already used for the audit chain). |
| I-05 | **High** | **Hobby-plan scalability ceilings** (see section 4): 4.5 MB response, ~64 KB body (edge 403), 300 s max, cold starts, 12-function/100 GB-hr/1M-invocation fair-use style limits, cron once per day with hour-level jitter, no concurrency/queue, commercial use prohibited on Hobby (licence/ToS risk for a paid SaaS). | `AGENTS.md` Hosting limits, `vercel.json:9-11` | Move to Pro (commercial use allowed) before onboarding paying tenants; presigned R2 uploads/downloads for anything > 40 KB / 4 MB; background work to an external worker (Vercel Queues/Workflow, QStash, or a small container). |
| I-06 | **High** | **DR undefined.** Only aspirational targets exist (RPO <= 15 min, RTO <= 4 h) with no mechanism that meets them (no PITR confirmed, no standby, no IaC to rebuild Vercel project/env/domains). Single region (Neon US, single Vercel region) and single-vendor accounts with owner-held credentials. | `docs/ai-enterprise/05-enterprise-roadmap.md:80,156`, `docs/runbooks/restore.md:48` | Publish targets: RPO 15 min (Neon PITR on paid plan) / RTO 4 h; document env export procedure (`vercel env pull` sealed copy), DNS/Domain runbook, Neon region move (ap-south/Singapore) for latency and residency; second-owner access on Vercel/Neon/Cloudflare/GitHub (bus factor). |
| I-07 | **Medium** | **Neon pooling hazards.** Transaction pooling breaks session state: documented outages from stale plans after DDL ("cached plan must not change result type"), advisory locks held by `idle in transaction` sessions, prepared statement deallocate issues (recent bisect commits). Locks used: audit chain advisory lock, `companies FOR UPDATE`. | `AGENTS.md` Database rules, `docs/runbooks/incident.md:20-24`, git log (`bank account diagnostics ... prepared statement`) | Set `PDO::ATTR_EMULATE_PREPARES=true` (or `options` `prepareThreshold=0` equivalent) on the pooled connection; `statement_timeout`, `idle_in_transaction_session_timeout` (e.g. 15 s) and `lock_timeout` as role defaults; DDL only via unpooled in a migration job. |
| I-08 | **Medium** | **Secrets handling is manual.** Secrets live in Vercel env and a local `.env`; rotation is a manual quarterly cadence with no evidence log; `APP_KEY` doubles as backup key and cannot be rotated safely; one `VERCEL_OIDC_TOKEN` and DB credentials sit in the developer's `.env`; legacy `/cron` route compares token with loose `==`. No secret scanning in CI. | `docs/runbooks/secrets-rotation.md:6-12`, `CronJobMiddleware.php:17`, `.gitignore:9` | gitleaks in CI, separate `BACKUP_KEY`, envelope encryption, `hash_equals` in `CronJobMiddleware`, rotation log, use least-privilege DB roles (app role without DDL/trigger disable so audit trigger cannot be dropped: `docs/audit-log.md` notes the app role can switch the trigger off). |
| I-09 | **Medium** | **Audit log chain not externally anchored.** Append-only trigger and hash chain are strong, but a DB admin can rewrite the whole chain consistently. Writes use bounded lock timeouts (good) but verification runs on demand only. | `docs/audit-log.md` (Tamper evidence), `AuditLogsController::verify` (`api.php:430`) | Daily cron task: compute head hash per company and store it off-DB (R2 object-lock/WORM, or email to auditor); alert on `verify` failure; revoke DDL from the app role. |
| I-10 | **Medium** | **R2 usage.** Bucket private (good), but media is proxied through an unauthenticated app route (S-05); backups live in the same bucket/account as live media under `backups/` (blast radius of one leaked token); no object versioning/lifecycle/object-lock evidenced; one set of keys for read/write/delete. | `config/filesystems.php:73-84`, `routes/web.php:26-40`, `BackupService.php:48` | Separate buckets/tokens (media vs backups vs audit anchors), enable R2 lifecycle + versioning, token scoped per bucket, presigned URLs. |
| I-11 | **Medium** | **SES mail.** No evidence of bounce/complaint handling (SNS webhook), suppression list, sending-quota alerts, or DMARC enforcement checks; mail runs synchronously inside the request (sync queue) so SES latency/failures block saves and PDF mails. | `config/mail.php`, `QUEUE_CONNECTION=sync`, `runbooks/incident.md:22` | SNS bounce/complaint endpoint with suppression, DMARC p=quarantine, async mail via external queue, quota alarm. |
| I-12 | **Medium** | **CI/CD gaps.** `composer audit` is `continue-on-error`; no `npm audit`, SAST (Larastan/Psalm), secret scan, SBOM, container scan, or dependency update bot; `uffizzi-build.yml` runs on `pull_request` (fine) but no `permissions:` block on those workflows, third-party actions not pinned to SHAs; build artefact is committed, not reproducibly built in CI (only manifest-consistency check). | `.github/workflows/ci.yml` (`Composer audit` step), `uffizzi-build.yml`, `AGENTS.md` pinned toolchain | Blocking audits at high severity, Dependabot/Renovate, Larastan level 5+, CodeQL, pin actions by SHA, add `permissions: contents: read` to every workflow, reproducible build job that diffs `public/build`. |
| I-13 | **Medium** | **Docker artefacts are upstream Crater leftovers and diverge from production.** MariaDB (`pdo_mysql`) while prod is Postgres; hard-coded `crater`/`crater` and root password in compose; DB port 33006 published on all interfaces; `nginx:1.17-alpine` (EOL), `php:8.0-fpm-alpine` cron image (EOL), `composer:latest` unpinned, container user added to `root` group, no healthchecks, no read-only FS/limits. Not used for production but can mislead and is used by Uffizzi previews. | `Dockerfile:1-34`, `docker-compose.yml:9-55`, `docker-compose/cron.dockerfile:1-8` | Either delete (production does not use it) or modernise: Postgres 16, PHP 8.1/8.3 pinned digests, non-root, no published DB port, secrets via env file, healthchecks. |
| I-14 | **Medium** | **Vercel bundle fragility.** Production correctness depends on file hygiene (nothing but `index.php` under `api/`, `.vercelignore` exclusions); failure mode is total outage ("Application exited with code 1"). CI checks the `api/` rule but not bundle size or boot. `vendor/` is not tracked (installed at build) so a Composer change at deploy time can alter production without a commit diff. | `.vercelignore`, `vercel.json:5-8`, `ci.yml` (Bundle hygiene), `git ls-files vendor` = 0 | Add CI step that boots the HTTP kernel (`GET /login` 200/302) and measures bundle size; lock Composer in CI to `--no-scripts` parity with Vercel build. |
| I-15 | **Low** | Cron on Hobby: single daily run at 03:00 UTC, can fire any time within the hour; overlap protected by `CronLease` and wall-clock budget (default 40 s) so large tenants will be starved. Recurring invoices therefore post up to a day late. | `vercel.json:9-11`, `SchedulerRunner.php:14-72`, `config/cron.php:8` | Pro plan (per-minute crons) or external trigger (QStash/GitHub Actions) hitting `/internal/cron/run`; alert when last run age > 26 h. |
| I-16 | **Low** | Function `maxDuration`/memory not pinned in `vercel.json`; PDF/report generation and imports (heavy throttle 20/min) run inline. | `vercel.json:4-8` | Set `functions.api/index.php.maxDuration`/`memory` per tier; move PDFs to async job with R2 result. |
| I-17 | **Low** | Data retention schedule absent (email logs, exchange-rate logs, `cron_leases`, idempotency keys, audit rows beyond 8 yrs, backups older than newest 30). | `BackupService.php:85`, `docs/audit-log.md` retention procedure | Add `retention` cron task with documented periods; record in policy. |

## 3. Runbook review

| Runbook | Last reviewed | Assessment | Missing |
|---|---|---|---|
| `docs/runbooks/deploy.md` | 2026-12-21 | Good additive-migration discipline | Approval gate, smoke test script, post-deploy verification automation |
| `docs/runbooks/rollback.md` | 2026-12-21 | Honest about Hobby limits; roll-forward procedure | Feature-flag kill switch inventory |
| `docs/runbooks/incident.md` | 2026-12-21 | Sev table, usual suspects (strong tribal knowledge) | On-call rota, comms templates, DPDP 72 h breach clock, post-mortem template, status page |
| `docs/runbooks/restore.md` | 2026-12-21 | Detailed drill and CLI (`scripts/restore-backup.php`) | Drill has never been timed; gaps listed in file are accurate (I-01) |
| `docs/runbooks/secrets-rotation.md` | 2026-12-21 | Per-secret table | Rotation evidence log; owner/second-owner |

## 4. Vercel Hobby scalability limits and design consequences

| Limit | Value | Impact on TUC Book | Mitigation |
|---|---|---|---|
| Request body | ~64 KB effective at edge (403 `x-vercel-mitigated: deny`) | Uploads, imports (bank statements, Tally, CSV) | Client compression, batches <= 40 KB, presigned R2 PUT (already policy) |
| Response | 4.5 MB | Backup download, large reports/GSTR JSON, PDFs of long invoices | Presigned R2 GET, pagination, async report build |
| Duration | 10 s default / up to 300 s configured | Imports, backup export, cron | Chunked jobs, cursor-based cron with lease (exists) |
| Filesystem | read-only except `/tmp` per instance | Sessions/cache/file throttles not shared (S-01/S-02), env-writing installer/mail config non-functional | Shared Redis/DB stores; delete env-writing features |
| Cron | 1 job/day, hourly jitter | Recurring invoices, overdue sweeps late | Pro or external trigger |
| Queues/workers | none (`sync`) | Mail, PDF, webhooks inline; retries impossible | Vercel Queues/Workflow or QStash |
| Instances | stateless, cold starts, one function for all routes | p95 latency, no per-route scaling or tuning | Split heavy routes into separate functions after Pro |
| DB connections | each invocation opens a pgbouncer connection | Neon connection ceiling under burst (plan-dependent) | Pooled host only, short `idle_in_transaction` timeout, per-role limits |
| Plan terms | Hobby is non-commercial | Licensing/ToS risk for paid customers | Upgrade before GA |
| Logs | short retention, tail only | Poor forensics (SOC 2 CC7.2) | Log drain |

## 5. Operations maturity (SOC 2 availability and change management view)

| Control | State | Gap |
|---|---|---|
| A1.2 Backups and recovery infrastructure | Gap | I-01, I-06 |
| A1.3 Recovery testing | Gap | no drill on record |
| CC7.2 Monitoring | Gap | I-03 |
| CC7.4 Incident response | Partial | rota, comms, post-mortems |
| CC8.1 Change management | Partial | I-02, I-12 |
| CC9.1 Business continuity | Gap | single maintainer knowledge, no BCP |
| CC6.1 Infrastructure access | Partial | shared owner credentials, no SSO/MFA evidence on Vercel/Neon/Cloudflare/GitHub (verify) |
| Capacity management | Gap | no load test, no budgets (`docs/ai-enterprise/03` C10) |

## 6. 30/60/90 plan

1. 30 days: scheduled encrypted backup + second-provider copy + first timed restore drill (I-01); Sentry + uptime + log drain (I-03); verify Neon PITR and set DB timeouts/emulate prepares (I-07); gitleaks + blocking audits + Dependabot (I-12); second owner on all vendor consoles.
2. 60 days: Vercel Pro (commercial use, rollback, per-minute cron), protected `production` branch with required checks (I-02, I-05); Redis for cache/throttle/sessions (I-04); separate R2 buckets/tokens and audit-chain anchoring (I-09, I-10); SES bounce handling (I-11).
3. 90 days: async job tier (mail, PDF, imports); region decision (Mumbai/Singapore) and DR rehearsal; delete or modernise Docker/Uffizzi (I-13); load test with p95 budgets; SOC 2 Type I readiness assessment.
