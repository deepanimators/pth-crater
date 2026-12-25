# TUC Book — Enterprise Platform Master Plan

Date: 2026-12-25. Synthesises docs 01–10 (and test reports 11a–11e when present). Nothing here has been
implemented; every item is a proposal. Status of claims: findings cite file:line in the linked docs; two Critical
tenant findings were re-verified by hand (see "Verified" below). Competitor/pricing facts are mostly third-party or
background knowledge and must be re-checked before external use.

## 1. Executive summary

TUC Book is a capable India-focused invoicing/accounting SaaS with a real module kernel, GL, banking, purchases,
AI assistant and a hash-chained audit log. It is **not yet enterprise-grade**. Blockers are, in order:

1. **Tenant isolation holes** (cross-tenant user management and bulk deletes) — data-integrity and breach risk.
2. **No safety net**: no automated backups, no restore drill, every `master` commit deploys to production on Hobby
   with no rollback/staging, no error tracking or alerting.
3. **Controls that probably do nothing in production**: rate limits/login lockout on a per-instance/array cache,
   MFA optional, unauthenticated `/storage/{path}`, platform-global settings editable by any tenant owner.
4. **End-of-life stack and 156 composer advisories** (Laravel 8, PHP 8.1).
5. **Missing table-stakes India features**: e-invoice (IRN), e-way bill, GSTR-2B/ITC reconciliation, Tally import,
   inventory/COGS, approval workflows, public API/webhooks.
6. **Platform limits**: Vercel Hobby (non-commercial terms, no queues/cron, 4.5 MB / 64 KB), no India data residency.

Differentiators to keep: audit-logged AI that understands GST/TDS, per-customer Bill of Supply, per-module
licensing marketplace, minor-unit money, tamper-evident audit log.

## 2. Verified by hand (this session)

- `app/Http/Requests/UserRequest.php:43-48`: `companies.*.id` rule is only `required` — no `exists`/ownership check.
- `app/Models/Invoice.php:774-786`: `deleteInvoices($ids)` loops `self::find($id)` with no company scope.
Everything else below is agent-reported and unverified unless noted.

## 3. Prioritised findings (cross-doc)

| ID | Sev | Area | Finding | Source |
|---|---|---|---|---|
| P0-1 | Critical | Tenancy | Any owner can list/edit/delete any user and attach users to any company/role | 01 F1 |
| P0-2 | Critical | Tenancy | Bulk deletes (invoices, customers, payments, recurring, users, items, estimates, expenses) unscoped by company | 01 F2 |
| P0-3 | Critical | Backup/DR | No scheduled backup, no off-site copy, restore depends on `APP_KEY`, no drill, PITR unverified | 06 |
| P0-4 | Critical | Deploy | Every master commit → prod, no rollback/staging, CI not gating | 06 |
| P0-5 | Critical | Mobile | MFA absent from mobile login; tokens never expire | 04, 05 |
| P1-1 | High | Platform-global | `file_disks`, whole-DB backup, `GET /mail/config` SMTP password, global `POST /settings`, marketplace token gated by tenant owner | 01 F3, 05 |
| P1-2 | High | AuthZ | Customer/Note/Role policies lack tenant checks (verify on test branch) | 01 F4 |
| P1-3 | High | Throttle | Rate limit/lockout depend on cache; `.env` has `CACHE_DRIVER=array` (check Vercel env) | 01 F5, 05 |
| P1-4 | High | Data exposure | `/storage/{path}` unauthenticated; guessable receipt/PDF paths | 01 F6, 05 |
| P1-5 | High | Code hygiene | ~180-line diagnostic harness in `BankAccountsController::store` (lines 100-284); bank-account creation broken on pooled Neon host (likely pgbouncer prepared statements) | 01 F7 |
| P1-6 | High | Supply chain | `composer audit`: 156 advisories/25 packages incl. criticals (laravel/framework, dompdf, jmespath, php-svg-lib) | 01 F8 |
| P1-7 | High | Observability | No error tracker, uptime probe or alerting | 06 |
| P1-8 | High | Sessions | No `SESSION_SECURE_COOKIE`, no HSTS, cookie sessions not revocable | 05 |
| P1-9 | High | Licensing | Hobby plan is non-commercial; move to Pro before paying tenants | 06, 09 |
| P2-1 | Med | Ledger | Posting best-effort, no retry, no hard period lock, reposts hard-delete entries, GST account chosen by tax-type name | 01 F10 |
| P2-2 | Med | Modules | Observers not gated by `ModuleGate` despite AGENTS.md | 01 F11 |
| P2-3 | Med | RBAC | Single owner-only gate; hand-written `whereCompany()`; `CompanyMiddleware` silently swaps mismatched company header | 05 |
| P2-4 | Med | Surface | Legacy self-update/installer routes, Plaid stub, weak upload validation | 05 |
| P2-5 | Med | Compliance | No DPDP consent log, DSR workflow, breach clock, cross-border record | 05 |
| P2-6 | Med | Frontend | No axios interceptor (fragile `statusText==='Unauthorized'` logout), 27 MB `public/build`, 8.5 MB vendor x2, no chunk splitting, unreproducible build | 03 |
| P2-7 | Med | Mobile | Expo 42/RN 0.63 fails store requirements; no tests/CI/crash reporting | 04 |
| P3 | Low | Tests | No tests for ledger, banking, purchases, audit, backup services (being addressed by test agents) | 01 F19 |
| P3 | Low | Docs | `file-disks.md`, throttle doc, AGENTS.md contradict code; `ai-enterprise/01` baseline stale | 01 §6, 07 |

### Status update 2026-12-25 (branch `worktree-agent-a5d93f45a5cba6ad7`, not deployed)

| ID | Status | What changed / what is still open |
|---|---|---|
| P1-1 | Done in code, needs env | `platform admin` gate (`config/platform.php`, `PLATFORM_ADMIN_EMAILS`, default deny) now guards file disks, backups, global `GET/POST /settings`, mail config (read + write), marketplace connect/disconnect and the legacy module install endpoints. `GET /mail/config` masks SMTP/SES/Mailgun secrets (masked value sent back on save keeps the stored secret). Open: UI still shows these menu entries to owners (they get 403); `file_disks` still has no `company_id`; whole-DB backups are platform-wide by design. |
| P1-3 | Done in code, needs env/migration | Limiter + lockout use `Crater\Support\ThrottleStore` (`SECURITY_THROTTLE_STORE`, auto `database` when `CACHE_DRIVER=array` outside local, falls back if table missing); migration `2026_12_26_130000_create_cache_table`. Open: verify 429 on 6th login against the deployed config. |
| P1-4 | Done in code | `/storage/{path}` -> `MediaController`: `logo` collection public; everything else needs a valid signed URL (minted by `AppUrlGenerator`, TTL `MEDIA_SIGNED_URL_TTL`, default 12h, hour-rounded) or an authenticated member of the owning company (customer: own avatar/documents). Open: `Invoices/<number>.pdf` key collision across tenants is not fixed (path generator unchanged); named-PDF authorisation matches by file name. |
| P1-5 | Partially done | Harness removed. Root cause NOT confirmed in commits `780a622c..247de9a1` (hypothesis: prepared statements behind pgbouncer), so no PDO option was changed; documented in `BankAccountsController::store`. Open: try `PDO::ATTR_EMULATE_PREPARES` / unpooled host on the Neon test branch and add a create-bank-account test there. |
| P1-8 | Done in code | `SESSION_SECURE_COOKIE` defaults true outside local/testing; HSTS (`SECURITY_HSTS_MAX_AGE`, `SECURITY_HSTS_SUBDOMAINS`) added to `SecurityHeaders` (nosniff/Referrer-Policy already existed). Open: cookie sessions are still not server-side revocable. |
| P2-4 | Done | `update/*` routes registered only when `UpdatesGuard::inPlaceAllowed()` (local); Plaid webhook stub removed; `installation/*` routes kept (blocked by `redirect-if-installed` on an installed system). Uploads: receipts/avatars/bill attachments limited to 48 KB and jpg/png(/gif/pdf); base64 rule checks decoded size; client file names sanitised (`safe_upload_name`). |
| Related | P0-5 partly | Per-company setting `enforce_mfa_for_admins` = YES (or `SECURITY_MFA_ENFORCE_ADMINS`) enforces MFA enrolment; Sanctum token expiry default 365 days (`SANCTUM_TOKEN_EXPIRATION` minutes). Rollout: see `docs/enterprise-platform/12-hardening-rollout.md`. Also fixed `Invoice::applyFilters` `paid_status` bug (F-misc). |

### Status update 2026-12-25 (branch `worktree-agent-af87673e4e4eb5d54`, not deployed): skipped security/tenancy tests fixed

Each fix turned a documented `BUG:` skip in `tests/Feature/{Api,SecurityExtra,Modules}` into a passing test (the skips were conditional, so no test body was weakened).

| Area | Status | Change |
|---|---|---|
| `transferOwnership` | Done | membership check un-inverted (only existing members of the company can receive ownership). |
| Estimate convert / invoice clone | Done | `authorize('view')` on the source + source company must equal the `company` header (404 otherwise). |
| Invoice / estimate / recurring / payment / expense / item requests | Done | `customer_id`, `invoice_id`, `payment_method_id`, `expense_category_id`, `unit_id`, `taxes.*.tax_type_id` must exist in the caller's company (422); `Customer::find()` calls are company-scoped (unknown customer is 422, not 500). `POST recurring-invoices/delete` now validates every id (foreign id = 422). |
| Invoice/estimate/payment PDF by hash | Done | `PdfMiddleware` checks the user belongs to the document's company (customer guard: own document only). |
| Customer portal slug | Done | `CustomerPortalMiddleware` rejects a `{company:slug}` that is not the customer's company (404). |
| Public link expiry | Done | `getInvoice/getEstimate/getPayment` data endpoints enforce `EmailLog::isExpired()` (403). |
| `POST /installation/login` | Done | only answers on a pristine install (exactly one user and one company), otherwise 403; no more null-user crash. |
| Hard accounting lock | Done | `accounting_hard_lock_date` is raise-only through `POST /company/settings` (422 when lowered/cleared/malformed). |
| Company settings allow-list | Done | `config/company_settings.php` (exact keys + prefixes; reserved `marketplace_*`, `module_*`, `license*`, `api_*`, `secret*`, `token*` refused, 422). Add new keys there. |
| Audit chain tail | Done in code, needs migration | `audit_log_heads` anchor (migration `2026_12_28_000000_create_audit_log_heads_table`, additive, not run anywhere); `verify()` flags deletion of the newest rows. Until the migration is applied the anchor is skipped silently. Open: the anchor is in the same database an attacker with write access could edit; export/sign the head off-site for full assurance. |
| Upload extension | Done | `safe_upload_name($name, $dataUri)` takes the extension from the detected content, not the client name. |
| Marketplace install token | Done | `modules/check` is `POST` body only (the old GET with `?api_token=` is gone; the compiled legacy screen that used it must use `POST /modules/connect`). |
| Company slug | Done | `slug` unique validation in `CompanyRequest` (no DB unique index yet: existing duplicates would break the migration). |
| Unscoped ids | Done | `BankImportService`, `CategorizationService`, `PostingService::replace`, `BankAccountsController` (destroy / foreign ledger id = 422 instead of 500) are now company scoped; Purchases controllers were already scoped. |

### Status update 2026-12-27 (branch `worktree-agent-a547ca7e490a7b4e9`, not deployed): RLS, granular RBAC, DPDP module

Details, rollout and test commands: `14-platform-security-features.md`. Status words: CODE-DONE = in repo and tested on sqlite, needs the Neon TEST branch or owner action before production.

| ID | Status | What is in the repo | What is still needed |
|---|---|---|---|
| P2-3 tenant scope | CODE-DONE (off by default) | `BelongsToTenant` trait + `TenantScope` on 28 tenant-owned models, `tenant` middleware sets `TenantContext` from the authorised `company` header; env `TENANT_SCOPE` (default false) | Turn on in staging, watch for cross-company admin paths (ownership transfer, company switcher), then production |
| P2-3 RLS | CODE-DONE (off by default, Postgres-only, UNVERIFIED on Postgres) | Inert policies migration (every `company_id` table except login-time ones), `RlsPostgresConnection` (`set_config(..., true)` after BEGIN, per-query short transaction when no transaction is open), `rls:apply status|enable|disable`, env `RLS_ENFORCE` (default false), `tenant-bypass` on `/internal/*` | Backup, Neon TEST branch dry run, least-privilege app role without BYPASSRLS, enable table by table (phase 1 = ledger + banking), audit_logs phase 1b needs the null-company chain bypass |
| P2-3 RBAC | CODE-DONE | Abilities `view/create/edit/delete/approve/export-<module>` for accounting, purchases, banking, audit-log, privacy; templates Owner, Admin, Accountant, Viewer, Auditor, Sales (`roles:seed-templates`, also on company creation); Accounting/Banking/Purchases/Audit controllers use them, owners unchanged; role editor lists the abilities automatically (API driven) | Run `roles:seed-templates` per company after deploy; set `RBAC_LEGACY_FALLBACK=false` once old Auditor roles are refreshed; the Vue role editor groups the new abilities under "Common" (no front-end build was done) |
| P2-5 DPDP | CODE-DONE (module `privacy`, not deployed) | Consent log, request workflow (access, correction, erasure, nominee) with SLA clock, breach register with 72 h clock, transfer register, retention settings + due report, tenant-scoped export, anonymising erasure, all audit-logged | Migration on the unpooled host after a backup; legal review of the clocks (configurable) and of the anonymisation scope; UI pages (API only); retention enforcement job; known gap: model observers write customer e-mail/phone into the append-only audit log |

## 4. Feature gaps vs market (from 07/08)

Table-stakes, in order: (1) e-invoice IRN+QR via GSP; (2) e-way bill; (3) GSTR-2B/IMS + ITC reconciliation;
(4) Tally import; (5) inventory + COGS posting; (6) approval workflows; (7) public API with keys + signed webhooks;
(8) Razorpay/UPI payment links with auto-reconcile; (9) GSTR JSON export then GSP filing; (10) TDS 26Q/challan/Form 16A.
Defer/skip: becoming a GSP, full payroll, manufacturing/POS, consolidation, low-code scripting.
Prerequisite for 1–3, 7–9: async/retry infrastructure (external cron trigger now; queues on container tier).

## 5. Target architecture (summary of 09/10)

- Hosting: Vercel Pro now (SME tier); AWS ap-south-1 container tier (ECS, Aurora, KMS, SQS) for enterprise/data residency. No Node rewrite.
- Tenancy: shared schema + Postgres RLS (`SET LOCAL`), tenant directory for future DB-per-tenant silo.
- Ledger: keep journal tables; add DB immutability triggers, hard period close, outbox.
- Async: DB queue + schedule-triggered endpoints → SQS/Redis workers on container tier.
- API: REST + generated OpenAPI, hashed scoped API keys, idempotency keys, signed webhooks from outbox.
- Integrations: adapter interfaces, two GSP vendors, Razorpay first, bank feeds via partner (not own AA FIU).
- Upgrade: incremental Laravel 8 → 13 on PHP 8.4. Note PHP 8.2 security support reportedly ends 2026-12-31 (verify).
- Observability: Sentry week 1, then OpenTelemetry + SLOs (99.5% SME / 99.9% enterprise — proposal).

## 6. Phased roadmap

Gates are exit criteria, not dates; sizing is rough (S ≤1 wk, M 2–4 wk, L 1–3 mo).

**Phase 0 — Stop the bleeding (S–M).** P0-1, P0-2 (scope every `find`/`whereIn` by company; validate
`companies.*.id` ownership; add real cross-tenant tests with non-empty bodies), P1-4 (authenticate media route or
signed URLs), P1-1 (gate global admin to a platform-admin role; stop returning SMTP password), P1-8 (secure cookie,
HSTS), P1-5 (remove diagnostic harness; fix pgbouncer prepared-statement issue), confirm Vercel env
`CACHE_DRIVER` (P1-3), nightly encrypted backup to separate bucket + one restore drill (P0-3), Sentry + uptime probe (P1-7).
Gate: cross-tenant test suite green on Neon test branch; restore drill documented; alerting live.

**Phase 1 — Safe delivery (M).** Move off auto-deploy-to-prod: PR checks (php -l, tests, composer audit blocking for
criticals), staging project, Vercel Pro (P0-4, P1-9). Enforce MFA for owners/admins; token expiry + mobile MFA (P0-5).
Redis/Upstash or DB-backed cache for throttle. Remove legacy installer/update routes (P2-4).
Gate: deploys gated by CI; rollback procedure proven.

**Phase 2 — Platform hardening (M–L).** Laravel/PHP upgrade path, clearing composer advisories (P1-6); global
tenant scope + Postgres RLS (P2-3); granular RBAC; ledger hardening — retry, period lock, immutability triggers,
outbox (P2-1); `ModuleGate` on observers (P2-2); DPDP programme (P2-5).
Gate: `composer audit` clean of criticals; RLS on; period lock enforced in DB.

**Phase 3 — India table-stakes (L).** Async infra (queue + scheduled triggers), GSP adapter → e-invoice, e-way bill,
GSTR-2B/ITC recon, Tally import, public API + webhooks, Razorpay links, approval workflows, TDS returns.
Gate: e-invoice in sandbox then pilot tenants.

**Phase 4 — Scale and differentiate (L).** Inventory/COGS, AWS India tier, read replica + summary tables, CA workspace,
WhatsApp collections, AI cost/guardrail tuning, mobile upgrade or rebuild (P2-7), web bundle splitting and toolchain
upgrade (P2-6).

## 7. Testing

Test strategy and reports: 11a (unit), 11b (API feature), 11c (modules + security), 11d (frontend/mobile),
11e (E2E). Tests run on sqlite `:memory:` (PHP) or isolated local DBs; never production Neon. sqlite does not
reproduce Postgres behaviour (booleans, `FOR UPDATE`, `like_op`, jsonb) — validate those on the Neon test branch.
Tests that expose bugs above are kept as `skip('BUG: …')` so the suite stays green; un-skip as each fix lands.
No claim of "100% coverage" is made; each report lists what is not covered.

## 8. Open questions for the owner

1. Is Vercel env `CACHE_DRIVER` really `array`? Is PITR enabled on Neon and what retention?
2. Is the legacy `crmapp` domain still required (affects session/cookie scoping)?
3. Target SLOs and RPO/RTO — the numbers here are proposals.
4. Which GSP vendor, and is a paid Vercel Pro / AWS budget approved?
5. Should the stray docs commit `21b9e154` be kept as is?

## 9. Document index

00 this plan · 01 backend audit · 02 data model · 03 frontend · 04 mobile · 05 security/compliance ·
06 infra/ops · 07 competitors · 08 feature matrix · 09 architecture options · 10 target architecture · 11a–e tests.
