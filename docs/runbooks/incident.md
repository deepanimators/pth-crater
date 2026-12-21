# Runbook: incident response (TUC Book)

Last reviewed: 2026-12-21. Small team, Vercel Hobby, no status page, no error tracker yet (gap C4/C8).

## Severity

| Sev | Meaning | Examples | Target response |
|---|---|---|---|
| 1 | Production down or data at risk | login 500 for all, `Application exited with code 1`, cross-tenant data visible, corrupted ledger | immediately |
| 2 | Core flow broken for some | invoice save/PDF fails, email not sent, backups failing | same day |
| 3 | Degraded / cosmetic | slow lists, wrong label | next working day |

## First 15 minutes

1. **Declare** (who is incident lead; note start time in UTC and IST).
2. **Contain**: if data exposure is suspected, take the affected feature offline (module/company setting) rather than guessing;
   do not delete evidence. Do not run diagnostic experiments on production data.
3. **Reproduce locally through the HTTP kernel** (Vercel logs keep only the stack tail). Use the Neon TEST branch for anything
   that writes.
4. **Check the usual suspects**
   * Latest commit on `master` (it is live): [rollback](rollback.md).
   * Bundle error `Cannot find module '/var/task/launcher.launcher'`: something was added under `api/` or the bundle grew.
   * `cached plan must not change result type`: stale pgbouncer plans after DDL: clear idle pooled backends (ask first).
   * Logins/saves hang: long `idle in transaction` sessions holding the audit-chain advisory lock or `companies FOR UPDATE`;
     identify via `pg_stat_activity`; terminate **only sessions you started**, otherwise ask the owner.
   * Request 403 with `x-vercel-mitigated: deny`: body > ~64 KB; compress client-side or batch.
   * Mail/PDF failures: SES credentials/quota, JPEG-only logos for dompdf.
   * Licence/module gating wrong: `php artisan modules:status`; the marketplace is fail-open with a grace period.
5. **Mitigate** by roll-forward revert (rollback.md) or by disabling the feature. Take a backup before any data fix.

## Security incidents

* Suspected key/secret leak: rotate immediately ([secrets-rotation](secrets-rotation.md)), redeploy, review audit log
  (`/audit-logs?event=failed_login`, `verify` chain) for the window.
* Suspected data breach (personal data): preserve logs, notify the owner at once. Under India's DPDP Rules (main duties from
  about May 2027, verify) and CERT-In directions, reporting duties exist (CERT-In: 6 hours for specified incidents, verify
  with counsel). Do not email customers before the owner/counsel agrees on the wording.
* Cross-tenant leak: Sev 1; capture request ids and company ids from the audit log; fix with a regression test in the tenant matrix.

## Communication

No status page exists. Until one does: owner emails affected tenants; keep messages factual (what, since when, impact, next update).
Always say "TUC Book".

## After

Within 3 working days: short post-mortem (timeline, root cause, why not caught, fix, regression test, doc updates). Add to
`docs/` if it changes a procedure. Record new incident classes in the E1 test backlog (docs/ai-enterprise/03).
