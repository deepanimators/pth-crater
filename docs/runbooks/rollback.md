# Runbook: rollback (TUC Book)

Last reviewed: 2026-12-21. **Reality: Vercel Hobby, no rollback.** The only way back is to roll **forward** with a new commit,
and the database cannot be rolled back by redeploying code.

## Decision tree

1. **Is production serving errors for everyone?** (login 500, "Application exited with code 1", `Cannot find module '/var/task/launcher.launcher'`)
   -> go to *Code roll-forward* now; skip investigation.
2. **Is one feature broken but the app usable?** -> disable it via its module/feature flag or company setting if available
   (modules: `modules:status`, `ModuleGate`), then fix forward. Do not hurry a risky revert.
3. **Is data wrong?** -> stop writes if possible, **take a backup before touching anything**, then see [restore](restore.md)
   and [incident](incident.md). Redeploying code never repairs data.

## Code roll-forward

```bash
git log --oneline -10                    # find the bad commit(s)
git revert --no-edit <bad-sha>           # new commit that undoes it (never rewrite history on master)
php -l <each reverted php file>          # sanity
# boot HTTP kernel locally: GET /login must be 200/302
git push origin master                   # this IS the production deploy
```

* Reverting a migration commit does **not** undo the DDL that already ran. Because deploy.md requires additive migrations,
  the previous code normally still works against the new schema. If it does not, write a corrective forward migration; run it
  on the unpooled host and clear stale plans (see deploy.md).
* Build artefacts: if the bad commit rebuilt `public/build`, revert it as a whole; old hashed chunks must remain so open tabs
  keep working.
* Environment change caused it? Revert the env value in Vercel **and redeploy** (env applies only to new builds).

## Data rollback options (all destructive: ask the owner first)

| Situation | Option | Cost |
|---|---|---|
| Few rows wrong | Re-create from the audit log `old_values` (per-record history `GET /audit-logs/for/{type}/{id}`) or ledger reversal journals | low |
| Table wiped / bad backfill | Restore the table from the latest encrypted backup into a **scratch** database, copy rows back in a transaction | medium |
| Whole database corrupted | Neon point-in-time restore to a **new branch** (retention depends on plan, verify in the Neon console), validate, then re-point `DATABASE_URL*` and redeploy | high |

Never restore over production in place without a fresh backup of the current state first.

## After the rollback

* Smoke test (deploy.md), then write a short incident note (incident.md). Add a regression test for the failure class.
