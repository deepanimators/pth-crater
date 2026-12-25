## What and why

<!-- One paragraph. Link the audit finding / plan item (e.g. P2-1) if there is one. -->

## Production safety (a merge to the production branch deploys to PRODUCTION; Vercel Hobby has no rollback)

- [ ] `php -l` clean on every changed PHP file; app boots locally (`GET /login` answers 200/302)
- [ ] CI is green (lint, sqlite unit tests, Postgres Pest, i18n, build consistency)
- [ ] No secrets, `.env`, dumps or keys in the diff; nothing added under `api/`; bundle still small (`.vercelignore` unchanged or justified)
- [ ] Migrations are additive and backwards compatible; backup taken and run on the **Neon test branch** first (never tested on production)
- [ ] New UI strings exist in all locales (`python3 scripts/i18n-check.py` reports 0 missing), web and mobile
- [ ] Tenant isolation: every new query is scoped by `company_id`; money in minor units; searches case-insensitive
- [ ] New feature sits behind a module/licence check (`->middleware('module:<slug>')`, `ModuleGate::allows()`), data customers own is not paywalled
- [ ] Docs under `docs/` updated if behaviour changed

## How it was tested

<!-- Commands and results. Say what could NOT be verified (e.g. Postgres-only code that needs the Neon test branch). -->

## Owner actions after merge

<!-- Env vars to set on Vercel (then redeploy: env applies only to new builds), migrations to run, buckets, etc. "None" if none. -->
