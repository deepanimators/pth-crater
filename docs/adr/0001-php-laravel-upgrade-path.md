# ADR 0001: PHP and Laravel upgrade path (plan only)

* Status: **Proposed** (plan only, nothing implemented). Date: 2026-12-21.
* Decision owner: platform maintainer / owner of TUC Now Solutions.
* Related: `docs/ai-enterprise/03` (A1, C1, E2), `docs/ai-enterprise/05` (section 1 hosting, NOW workstream "Platform upgrade"),
  `CLAUDE.md` (deploy safety, Hosting limits).

## Context (facts verified in the repo on 2026-12-21)

* Runtime in production: community runtime `vercel-php@0.5.5` = **PHP 8.1** (`vercel.json`). Pinned because Carbon 2.58 breaks on PHP >= 8.2.
* `composer.json` requires `php: ^7.4 || ^8.0`, `laravel/framework ^8.0`, Sanctum ^2.6, Bouncer `v1.0.0-rc.10`, `barryvdh/laravel-dompdf ^0.9`,
  `spatie/laravel-medialibrary ^8.7`, `spatie/laravel-backup ^6.11`, `silber/bouncer`, `innocenzi/laravel-vite ^0.1.1`,
  `fideloper/proxy`, `fruitcake/laravel-cors`, `crater-invoice/modules ^1.0.0`, `doctrine/dbal ^2.10`, `league/flysystem-aws-s3-v3 ^1.0`.
* Frontend toolchain is also frozen (vite 2.6.14, vue 3.2.4, pinia 2.0.4) and `public/build` is committed.
* Local development already runs PHP 8.4 (lint shows deprecations such as implicit nullable parameters in `app/Rules/RelationNotExist.php`).
* Support dates as recorded in docs/ai-enterprise (secondary sources, **verify against php.net and laravel.com before relying on them**):
  PHP 8.1 security support ended 31 Dec 2025 (already past); PHP 8.2 ends 31 Dec 2026; Laravel 8 is long unsupported; Laravel 12 security ends
  24 Feb 2027; Laravel 13 (PHP 8.3 to 8.5) runs to Mar 2028.
* Platform limits that constrain any plan: read-only filesystem except `/tmp`, no `exec`/`pg_dump`/GD/sodium in the PHP runtime, request body about 64 KB,
  response 4.5 MB, function 300 s, `QUEUE_CONNECTION=sync`, Vercel Hobby (no rollback, one cron per day if used).
* No test baseline on Postgres has been proven green (CI added in `.github/workflows/ci.yml` now measures it).

## Problem

The production stack has no security patches for PHP or Laravel. Staying is a growing liability (enterprise reviews, audit-trail and DPDP duties,
dependency advisories), but a one-shot jump is dangerous because every merge to `master` deploys to production with no rollback.

## Decision (proposed)

1. **Do not upgrade on `master` directly.** Use a long-lived `upgrade/laravel-*` branch and a **separate staging Vercel project + Neon branch**
   (staging does not exist yet; creating it is step 0). Merge only when staging is green.
2. **Upgrade sequentially**, one framework major per merge-ready step, each with the full Pest suite on Postgres and a smoke script:

| Step | Laravel | Min PHP | Runs on current prod (8.1)? | Main work / risk |
|---|---|---|---|---|
| 0 | (8) | 8.1 | yes | CI baseline green on Postgres; fix `^7.4 \|\| ^8.0` to `^8.1`; clean deprecations; staging + test branch; tenant-isolation and money tests (E1) |
| 1 | 9 | 8.0 | yes | Flysystem 1 -> 3 (R2/S3 `FileDisk`, spatie medialibrary 8 -> 9/10, dropbox adapter), swiftmailer -> symfony mailer (SES!), `fruitcake/laravel-cors`/`fideloper/proxy` replaced by built-ins, `$dates` -> casts |
| 2 | 10 | 8.1 | yes | native types in skeleton, Sanctum 3, dompdf 1/2, `doctrine/dbal` 3 (migrations changing columns), Bouncer rc.10 -> stable |
| 3 | 11 | 8.2 | **no**: needs a runtime >= 8.2 | slim skeleton (can be skipped by keeping the old structure), Carbon 3, Sanctum 4; **blocks on vercel-php** |
| 4 | 12 | 8.2 | no | few breaking changes; security ends 24 Feb 2027 (verify) so treat as a stop-over only |
| 5 | 13 | 8.3 | no | target; PHP 8.3 to 8.5; support to Mar 2028 (verify) |

3. **Runtime**: decide between (a) a newer community `vercel-php` release reportedly offering PHP 8.4/8.5 (unofficial; verify releases, check
   `vercel.json` `functions.runtime`, cold-start time, bundle size, missing extensions, read-only FS) and (b) moving the API to containers
   (existing `Dockerfile`/`docker-compose.yml`, AWS ap-south-1 per docs/ai-enterprise/05) which also unlocks queues, cron and no 64 KB cap.
   Steps 0 to 2 are **independent of this decision** and should start now; steps 3 to 5 need it.
4. **Frontend** is a separate track (Vite 2 -> 5+, Vue 3.2 -> latest, axios 0.19 -> 1.x) and must not be mixed into the PHP steps. Rebuilding
   `public/build` stays under the pinned toolchain rules in CLAUDE.md until that track lands; keep old hashed chunks.

## Risks and mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| Unproven tests on Postgres | upgrade regressions undetected | step 0 first; add incident-class tests (boolean `=== 1`, decimals as strings, case-insensitive search `like_op()`, tenant scoping, money in minor units, numbering `INV-/BOS-`) |
| Flysystem/mail changes break R2 uploads, backups, SES mail | no PDFs/logos/emails/backups | targeted tests per file disk and a staged send; verify backup encrypt/decrypt round trip with `scripts/restore-backup.php` |
| Audit-chain advisory lock and ledger triggers behave differently with new DB layer | hung saves, broken chain | run `/audit-logs/verify` and GL reconciliation after each step on staging data copy |
| `vercel-php` community runtime lacks PHP >= 8.2 or has regressions | blocks steps 3+ | evaluate on staging first; keep containers as fallback |
| Carbon 2 -> 3 (date arithmetic, `diffIn*` returns float/sign) | wrong due dates, recurring invoices | unit tests on recurring invoice generation and overdue status |
| Modules kernel (`Crater\Support\Modules`, `crater-invoice/modules`) relies on old package | module loading breaks | keep `modules:status` in the smoke test; consider replacing the package with the in-repo kernel |
| No rollback on Hobby | bad merge = outage | staging gate; small mergeable steps; keep additive migrations; [rollback runbook](../runbooks/rollback.md) |
| Dependency advisories remain until upgraded | audit findings | `composer audit` now runs in CI (non-blocking) to track them |

## Verification gate per step

CI green on Postgres (PHP 8.1 and the new target), i18n check 0 missing, `php -l` clean, staging smoke (login, invoice create/PDF/email, payment,
GL post, audit verify, backup create + restore drill, module status), no new deprecation spam in logs. Owner approval before merge to `master`.

## Consequences

* Short term: maintainers keep PHP 8.1 and Laravel 8 in production; CI runs an **experimental** PHP 8.3 leg that is expected to fail until step 3.
* Calendar estimate in docs/ai-enterprise/05 is about 8 engineer-weeks for the framework/stack upgrade plus about 4 for containerised hosting; treat as +-40%.
* Revisit this ADR when the runtime decision (3) is made; supersede with ADR 0002 (hosting).
