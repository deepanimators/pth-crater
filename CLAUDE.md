# TUC Book — instructions for AI agents and contributors

Product: **TUC Book**, by **TUC Now Solutions** (the company/tenant name stays "TUC Now Solutions").
Never write "Crater" or "TUC Now" (alone) in user-facing text; use "TUC Book". Code identifiers (`Crater\` namespace,
`window.Crater`) are not renamed.
Stack: Laravel 8 + Vue 3/Vite (committed build in `public/build`), Postgres on Neon, Cloudflare R2 (private bucket `pth-crm`),
SES mail, hosted on Vercel (vercel-php 0.5.5, PHP 8.1). Mobile app: `mobile/` (Expo SDK 42, app id `com.tucbook.app`).
Domains: `https://tucbook.pthapp.co.in` (primary), `https://crmapp.pthapp.co.in` (legacy). Never hard-code domains — use env
(`APP_URL`, `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS`).

## Deploy safety (read first)
- Every commit on `master` is auto-pushed to GitHub and Vercel auto-deploys it to PRODUCTION. Hobby plan: no rollback.
  Unfinished or broken code reaches production. Before committing/deploying: `php -l` every changed PHP file, boot the app
  locally (HTTP kernel `GET /login` must answer 200/302), and never leave half-written providers/observers registered.
- The Vercel bundle must stay small: `.vercelignore` excludes `mobile`, `docs`, `scripts`, `tests`, `*.md`. Do not add
  `api/php.ini` or other files under `api/` (every file there becomes a function). A broken bundle shows as
  `Cannot find module '/var/task/launcher.launcher'` / "Application exited with code 1".
- `public/build` keeps old hashed chunks so open tabs don't 404; rebuild only with the pinned toolchain (vite 2.6.14,
  vue 3.2.4, pinia 2.0.4, php shim for `php artisan vite:config`; restore `yarn.lock`/`package-lock.json` afterwards).
- Env changes on Vercel apply only to deployments built afterwards.

## Database rules
- **Never run tests, rollback-tests, backfills experiments or long transactions against the production Neon database.**
  Use the Neon TEST BRANCH: connection string in `DATABASE_URL_TEST` / `DB_TEST_*` (see `.env`; ask the owner to create the
  branch if empty). Long "idle in transaction" sessions on production hold advisory/row locks (audit log chain, ledger
  `companies FOR UPDATE`) and make logins/saves hang.
- DDL and imports use the **unpooled** host (`DATABASE_URL_UNPOOLED`); the app uses the pooled pgbouncer host. After DDL that
  changes an existing table, clear stale plans (`pg_terminate_backend` on idle pgbouncer backends if permitted) or lists 500
  with "cached plan must not change result type".
- **Take a backup before any data/DDL change**: `python scripts` equivalent = scratchpad `backup_neon.py` (full logical export to
  `~/Backups/pth-crater/`). Never upload dumps to R2/public places; the in-app Backup page writes AES-encrypted archives to
  the private bucket under `backups/`.
- Money is stored in minor units (x100, bigint). Postgres returns real booleans (not 1/0) and decimals as strings — never
  compare with `=== 1`. Searches must be case-insensitive (`like_op()`).
- Multi-tenant: everything is scoped by `company_id` (header `company`). Never read another company's data; copies between
  tenants are explicit one-off scripts.

## Hosting limits (Vercel) — design for them
- Request bodies > ~64 KB are rejected at the edge with 403 (`x-vercel-mitigated: deny`). Uploads must be compressed client-side
  (logo ≤ ~36 KB base64, other images ≤ 48 KB); send big data in batches ≤ 40 KB or presigned-upload to R2.
- Response ≤ 4.5 MB, function ≤ 300 s, read-only filesystem (only `/tmp`), no `exec`/`pg_dump`/GD/sodium in the PHP runtime.
  PDFs: dompdf can only embed **JPEG** logos here (company logos are stored as JPEG on white). No queue workers/cron
  (`QUEUE_CONNECTION=sync`), so long jobs need an external trigger.
- Logs keep only the stack tail; reproduce errors locally via the HTTP kernel instead of guessing.

## Product rules
- Per-customer document type: `customers.document_type` INVOICE | BILL_OF_SUPPLY. Numbers: `INV-000325/12/2026`,
  `BOS-000325/12/2026` (shared sequence). Existing numbers never change on edit. Bill of Supply carries no tax.
- PDF/email logos always come from the **company's own logo** (Settings → Company Information), never hard-coded.
- Taxes shown in the row must equal the taxes in the total; item taxes belong to the current company's tax types.
- GST No is a dropdown fed by the company setting `gst_numbers`; bank/offline payment text is `payment_details`.
- New features ship as MODULES behind licence checks (see `docs/modules/`, kernel notes in `docs/modules/05-kernel-implementation.md`): declare `Modules/<Name>/module.json`, gate routes with `->middleware('module:<slug>')` and observers/jobs with `ModuleGate::allows()`; do not paywall data customers already own. Companies 1 and 2 are grandfathered (`MARKETPLACE_GRANDFATHERED_COMPANY_IDS`); never store the marketplace token in plaintext or expose it to the frontend.
- Audit log is append-only and tamper-evident; writes must never block a request (bounded lock timeouts).
- Translations: every new UI string needs all locales (`python3 scripts/i18n-check.py` must report 0 missing) for web and mobile.

## Working agreement for agents
- Re-read a file right before editing it; other agents edit the same tree concurrently. Make small targeted edits.
- Do not commit or deploy unless the task says so (commits auto-deploy!). Keep secrets out of the repo and of logs.
- Ask before destructive actions (deleting data, killing DB sessions you did not start, rewriting history, paid services).
- Docs live in `docs/` (general-ledger, ai-enterprise, modules, mobile); update them when behaviour changes.
