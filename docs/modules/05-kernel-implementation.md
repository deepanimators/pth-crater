# 05 — Module kernel: implementation notes (MOD-2)

Status: **implemented in source, not yet migrated/deployed.** Companion docs: `01-module-system-research.md`,
`02-module-architecture-design.md` (design, binding), `03-marketplace-api-spec.md` (marketplace contract).
Product: **TUC Book** (by TUC Now Solutions). Marketplace: **https://tucnow.in**.

## 1. What shipped in this change

| Area | Files |
|---|---|
| Config | `config/marketplace.php` |
| Registry / manifests | `app/Support/Modules/ModuleRegistry.php`, `Modules/{Accounting,Banking,Purchases,AuditLog,AiAssistant}/module.json`, `Modules/README.md` |
| Licence | `LicenseVerifier.php` (RS256 via ext-openssl), `LicenceException.php`, `MarketplaceClient.php`, `MarketplaceSettings.php`, `EntitlementService.php`, `ModuleGate.php`, `ModuleCatalogue.php`, `RemoteInstallGuard.php` (all `app/Support/Modules/`) |
| Gate | `app/Http/Middleware/EnsureModuleEnabled.php` (alias `module`, registered in `app/Http/Kernel.php`), `Gate 'use-module'`, `Crater\Models\Module::enabledFor()` |
| Provider | `app/Providers/ModuleServiceProvider.php` (registered in `config/app.php`) |
| Models | `ModuleLicense`, `CompanyModule`, `LicenceEvent` |
| Migration (NOT applied) | `database/migrations/2026_12_22_000000_create_module_kernel_tables.php` |
| API | rewritten `Modules/*Controller` (catalogue, connect/disconnect/refresh, enable/disable, checkout), `InternalRefreshController` (cron), routes in `routes/api.php` + `routes/web.php` |
| CLI | `php artisan modules:status`, `modules:refresh`, `modules:grant-local {slug}` |
| Hardening | settings API refuses marketplace keys; bootstrap never returns the token; `SiteApi` TLS verification on; stock download/unzip/copy endpoints answer **410** |
| Tests | `tests/Unit/Modules/ModuleKernelTest.php` (23 tests, 186 assertions; sqlite memory + faked HTTP + throwaway key) |
| Misc | `public/favicon.ico` (stops `/favicon.ico` 500/404), `Modules/` stray package copy removed |

## 2. How the licence flow works

```
owner pastes install token (Settings → Modules → Connect)
  POST /api/v1/modules/connect  (or legacy GET /modules/check?api_token=)
    → GET  tucnow.in/api/v1/ping                       (token check)
    → store token ENCRYPTED (Crypt) in settings.marketplace_install_token
    → POST tucnow.in/api/v1/installations/register     (installation uuid, domain, bundled modules)
    → GET  tucnow.in/api/v1/entitlements               (JWT)  → verify → store in settings + mirror to module_licenses
every request to a gated route:
    EnsureModuleEnabled → EntitlementService::state(slug, company)   (memoised per request)
    after the response (terminate): refresh if past `refresh_after` (soft TTL, jittered ±20 %, never blocks the user)
```

### Truth sources (strongest first)
1. **Grandfathered companies** — env `MARKETPLACE_GRANDFATHERED_COMPANY_IDS` (default `1,2` = Portmytech, TUC Now Solutions). Permanent, independent of the marketplace. An owner can still switch a module off.
2. **The stored marketplace token, re-verified on every process start** (signature, `iss`, `aud`, `sub` = installation id, `nbf/iat` ± skew, anti-rollback `ver`, revoked `jti`). `module_licenses` rows are only a mirror for the UI: editing them unlocks nothing.
3. **Manual rows** (`modules:grant-local`) — honoured only if `MODULES_ALLOW_LOCAL_GRANTS=true` (default off in production).

### State machine (`EntitlementService::state`)
`locked` (not entitled) → `disabled` (entitled, owner off) → `active | trial` → `grace` (past `exp`, up to `grace_days`: full function + `X-Module-Grace-Until` header) → `expired` (read-only, or hidden if the manifest says `on_disable: hidden`). `suspended` for revoked/suspended entitlements. A module whose `depends_on` modules are not active is `locked` with reason `dependency_missing`.

### Gate responses (route middleware `module:<slug>`)
| Situation | HTTP | body |
|---|---|---|
| not entitled / suspended / not bundled / dependency missing / expired+hidden | **402** | `{success:false,error:"module_not_licensed",module,reason,message,buy_url,manage_url,grace_until}` |
| licensed, owner switched it off for this company | **403** | `{error:"module_disabled",reason:"not_enabled",manage_url}` |
| licence expired, module read-only, write verb | **402** | `{error:"module_read_only",…}` (GET/HEAD/OPTIONS still pass) |
| `…/export` routes of modules with `export_always` | always pass | data is never held hostage |

### Where the gates are applied (`routes/api.php`)
`/accounting/*` → `module:accounting`; the bank/rules/categories/Plaid block → also `module:banking`; `/reports/ap-aging` and `/purchases/*` → `module:purchases`; `/audit-logs/*` → `module:audit-log`. Core features (invoices, estimates, payments, expenses, customers, items, taxes, settings, backups, Bill of Supply) are **not** gated. Observers (ledger posting etc.) are not gated yet — MOD-4 wraps them in `ModuleGate::allows(...)`.

> **Decision (as instructed):** with no marketplace token/licence, new-feature modules are **locked for every company except the grandfathered ones**. Existing production tenants are therefore unaffected by this change; a *third* company would get `402 module_not_licensed` on accounting/banking/purchases/audit-log until it is licensed.

## 3. Environment variables

| Var | Default | Purpose |
|---|---|---|
| `MARKETPLACE_URL` | `https://tucnow.in` | marketplace host (config only; https enforced, private/loopback hosts refused, redirects never followed) |
| `MARKETPLACE_API_PREFIX` | `/api/v1` | |
| `MARKETPLACE_PUBLIC_KEY` / `MARKETPLACE_PUBLIC_KEY_ID` | – / `tn-default` | PEM public key (use `\n` for newlines in Vercel) and its `kid` |
| `MARKETPLACE_PUBLIC_KEYS` | – | JSON key set `{"kid":{"alg":"RS256","pem":"…"}}` (rotation: ship the new kid ≥ 60 days before the marketplace signs with it) |
| `MARKETPLACE_ISSUER` / `MARKETPLACE_AUDIENCE` | `https://tucnow.in` / `tucbook-installation` | expected claims |
| `MARKETPLACE_GRANDFATHERED_COMPANY_IDS` | `1,2` | permanent access |
| `MARKETPLACE_CLOCK_SKEW` | `300` | seconds |
| `MARKETPLACE_REFRESH_AFTER` | `21600` | default soft TTL when the token has no `refresh_after` |
| `MARKETPLACE_GRACE_DAYS` | `14` | when the token has no `grace_days` |
| `MARKETPLACE_CONNECT_TIMEOUT` / `MARKETPLACE_TIMEOUT` / `MARKETPLACE_RETRIES` | `3` / `8` / `2` | HTTP behaviour |
| `MODULES_ALLOW_LOCAL_GRANTS` | `true` outside production | honour `source=manual` licences |
| `MODULES_ALLOW_REMOTE_INSTALL` | `false` | legacy ZIP installer; only with `APP_ENV=local` |
| `MODULES_INJECT_MENU` | `false` | append manifest `menu` entries to the sidebar (turn on when the MOD-5 pages exist) |
| `PLATFORM_VERSION` | `1.0.0` | advertised + checked against `requires_platform` |
| `CRON_SECRET` | – | enables `GET /internal/modules/refresh` (Bearer or `X-Cron-Secret`); 404 when unset |

No key is configured by default: **until `MARKETPLACE_PUBLIC_KEY[S]` is set, no marketplace licence can verify** (`php artisan modules:status` warns). Grandfathered tenants are unaffected.

## 4. Operations

```bash
php artisan modules:status                 # bundled modules, per-company state, marketplace/licence summary
php artisan modules:refresh                # fetch + verify the licence now
php artisan modules:grant-local accounting # ops/dev grant (needs MODULES_ALLOW_LOCAL_GRANTS=true; --force in production; --revoke)
```
Optional Vercel Cron (Hobby = daily): add `{"crons":[{"path":"/internal/modules/refresh","schedule":"0 3 * * *"}]}` to `vercel.json` **after** setting `CRON_SECRET` and connecting to the marketplace (otherwise the cron gets 404s).

### Migration (apply later, with a backup, on the UNPOOLED host)
`2026_12_22_000000_create_module_kernel_tables` creates `module_licenses`, `company_modules`, `licence_events` (additive; no plan-cache risk). Until it is applied, the gate still works for grandfathered companies and from the verified token (table lookups are guarded; enabling a module for a new company needs `company_modules`).

## 5. Building a module

```
Modules/Reports/
  module.json                       # manifest (below)
  Providers/ReportsServiceProvider.php   # optional; listed in "providers"
  Routes/api.php  Http/…  Models/…  Services/…
  Database/Migrations/…             # loaded automatically (loadMigrationsFrom) — applied by the deploy step
  Resources/{lang,views,scripts}/…
```
`module.json` (nwidart-compatible superset):
```json
{
  "name": "Reports", "slug": "reports-advanced", "version": "1.0.0", "description": "…", "priority": 60, "providers": [],
  "tucbook": {
    "requires_platform": "^1.0", "depends_on": ["accounting"], "category": "finance", "scope": "company",
    "abilities": [{"name": "view advanced reports", "title": "View advanced reports"}],
    "menu": [{"group": "Reports", "order": 10, "title": "reports.advanced", "route": "/admin/reports/advanced", "icon": "ChartBarIcon", "ability": "view advanced reports", "name": "reports.advanced"}],
    "migrations": {"path": "Database/Migrations", "tables": []},
    "commerce": {"sku": "tb-reports-advanced", "plans": ["starter","pro"], "trial_days": 14},
    "on_disable": "readonly", "export_always": true
  }
}
```
Rules: slug `^[a-z][a-z0-9-]{1,40}$`; `depends_on` must exist and be acyclic (a broken manifest is skipped and listed by `modules:status`, it never breaks boot); route groups use `->middleware('module:<slug>')`; observers/jobs call `ModuleGate::allows('<slug>', $companyId[, $write])` and no-op when false; providers must be cheap (they boot on every request). The marketplace must list the same `slug` to sell it.

## 6. Test vector (throwaway key — not a production key)

`kid` `tn-test-2026-12`… (generated for this document; RS256, 3072-bit). Claims: `sub` `3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66`, `exp` `2113000000`, `grace_days` 14, `ver` 3, entitlements `accounting` (active, all companies, limits companies=2/users=10) and `banking` (trial). `LicenseVerifier` result at `now=1800000000`: **active**; at `exp+3d`: **grace**; at `exp+20d`: **expired**.

Public key:
```
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAurTRxtAvPJAc3TUT01Ts
z0Q4tV2nXuhwvnSxRelgHTW7q7K1MfRBOgVanzDGWjrQjEHRrNzTRduuYQ/wudz9
i1rArRHANK3aKfUsF7d92R8BlKAv7w+jOfStvSO/cj0Ko2fThQY/1hVLlsS749pn
B4GbNwLiwC9fn/vnWncZ844+uU1ym5XqGFbyKrNb5fpooGHUR+oqhcBDTNHbI1cj
OVYmywDJP7j4z/9gWXQJ7m68lj8uuiO9s+BRJxIdKwt2IFY8taBxdeEUEdJpzVV0
I131GiabqLLAQxiGaAd8N+HsncYsLcPdVPaddFOuNiCDm2eIgr+YASfZRhk73tdX
HixiypZWHavv4ESkSFCJIN/dihZpRVIAmM91Bj9T6Qrgj9kdyghE8ry+o/n777I0
9AP9Z/HJZYLJfNdXQH3gFy68gytSUqBhjzy8XMUSIY7tPFjrUrf7auB71Zkv8Rmb
jNWl3Jm6Fi2P9AJGcql8AFet4fNM9bTo9BuOwM0CWt/LAgMBAAE=
-----END PUBLIC KEY-----
```
Token:
```
eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCIsImtpZCI6InRuLXRlc3QtMjAyNi0xMiJ9.eyJpc3MiOiJodHRwczovL3R1Y25vdy5pbiIsImF1ZCI6InR1Y2Jvb2staW5zdGFsbGF0aW9uIiwic3ViIjoiM2YxYzJkNWUtOWE0Ny00YzBiLThlNTEtN2IyYzBkOWYxYTY2IiwianRpIjoibGljX1RFU1RWRUNUT1IwMSIsImlhdCI6MTc5Nzg0MDAwMCwibmJmIjoxNzk3ODM5OTQwLCJleHAiOjIxMTMwMDAwMDAsInJlZnJlc2hfYWZ0ZXIiOjE3OTc4NjE2MDAsImdyYWNlX2RheXMiOjE0LCJ2ZXIiOjMsImFjY3QiOiJhY2N0X1RFU1QiLCJkb20iOiJ0dWNib29rLnB0aGFwcC5jby5pbiIsInRpZXIiOiJwcm8iLCJlbnQiOlt7Im0iOiJhY2NvdW50aW5nIiwic3QiOiJhY3RpdmUiLCJwbGFuIjoicHJvIiwic3JjIjoibWFya2V0cGxhY2UiLCJleHAiOjIxMTMwMDAwMDAsImNtcCI6WyIqIl0sImxpbSI6eyJjb21wYW5pZXMiOjIsInVzZXJzIjoxMH19LHsibSI6ImJhbmtpbmciLCJzdCI6InRyaWFsIiwicGxhbiI6InN0YXJ0ZXIiLCJzcmMiOiJtYXJrZXRwbGFjZSIsImV4cCI6MjExMjAwMDAwMCwiY21wIjpbIioiXSwibGltIjpbXX1dLCJyZXYiOltdfQ.NiKVRP1HDbpjC9ulyUaJpzMT_hPX1aUd8zkW83_drZchEUGYGMdaAEX6ggksr5pd-xXxcRN18AUnPFBL6xDfFPgrl80g-wStILjsDdwcoFMmt1R8f7j0LW4OyoCTt0T4UlmOA44pgK4siLSNtNtQLnemxVYQ8szI7zGZWGT5EcW3XV67PMXZ6S2xclURfAMn85yGl_mejxmmnLI8JW5X2v2a2ooGvJnQY2j64dsVa2x4Ew4w_ItN30eS6_-Wq9KwiU3ba12WTiXlSwgPvooW27MyH3SiL3CSZO8bb3_1sKokfG9TYIXs2a2DR0tzTykXBb8A2mj-QoWlByLWBdAUWpy5Lz7kpjUnFodbh6eI0VQ1YZokec4hd1E1goI0FjOXdtE58TWZNTqoLYLQtaHUb0opAcG3Dq_F8xuBboUbx8pYUo3jPhm5yg5QR-22LA4IXiLFIu4JjMAw7oPccY4MCFZs18-wG1MvY6Uq3VvSXVZjWx8pjI1mvlz2R3CyQcT-
```
Check with OpenSSL: split at the last `.`, base64url-decode the signature into `sig.bin`, then
`openssl dgst -sha256 -verify pub.pem -signature sig.bin <(printf '%s' "$HEADER.$PAYLOAD")` → `Verified OK`.
(The `kid` in this vector is `tn-test-2026-12`; configure `MARKETPLACE_PUBLIC_KEYS='{"tn-test-2026-12":{"alg":"RS256","pem":"…"}}'` to try it locally, with `sub` = your installation id.)

## 7. Tests

`tests/Unit/Modules/ModuleKernelTest.php` — verifier matrix (valid, tampered payload, unknown kid, alg `none`/`HS256`, wrong iss/aud/sub, future nbf, skew tolerance, wrong key), phase transitions, registry (valid, cycle, missing dep, bad slug, unsupported platform, bad JSON), semver, gate truth table (grandfathered, locked, entitled-not-enabled, dependency missing, company handle binding, grace → read-only, trial, suspended, stale token vs perpetual grandfathered, DB edits cannot unlock, revoked/tampered stored token), middleware 402/403/read-only/grace header/export bypass, client safety (https only, private hosts, redirects not followed, network failure), connect/refresh (encrypted token, rows mirrored, anti-rollback, failed refresh keeps the old licence), catalogue merge, enable/disable rules (licence, dependencies, company limit, dependents), remote install 410, reserved settings.
Run (sqlite in-memory, never touches a real database): `DB_CONNECTION=sqlite DB_DATABASE=:memory: DATABASE_URL= vendor/bin/phpunit tests/Unit/Modules`.

## 8. Known gaps / next steps
* MOD-3 (marketplace server) must implement `03-marketplace-api-spec.md`; the platform only trusts keys shipped in its own release.
* MOD-4 moves feature code into `Modules/<Name>/` and wraps observers in `ModuleGate`.
* MOD-5 frontend: Modules page (Buy/Enable/Check licence), `402` interceptor, sidebar groups, loader. Bootstrap now also returns `module_states` (the legacy `modules` name list is unchanged for the existing Vue store).
* Licence refresh after the response relies on `terminate()`; on Vercel the function may be frozen right after the response — the optional daily cron is the reliable path.
* `Cache::lock` is per-process with `CACHE_DRIVER=array`; concurrent refreshes are harmless (idempotent upserts) but not de-duplicated across instances.

## 9. Platform reliability + marketplace contract additions (2026-12-24: C2, C4, C5, C7)

Status: **implemented in source, not migrated/deployed.** Migrations: `2026_12_24_000000_create_idempotency_and_webhook_inbox_tables` (`idempotency_keys`, `webhook_inbox`, `cron_leases`) and `2026_12_24_100000_create_usage_spool_table` (`usage_spool`). All additive; apply on the UNPOOLED host after a backup. Everything degrades to a no-op while a table is missing.

### 9.1 HTTP scheduler (C2) — `GET|POST /internal/cron/run`
`schedule:run` never runs on Vercel (QUEUE=sync, no cron daemon), so recurring invoices, overdue sweeps etc. did not execute. The route (guarded by `CRON_SECRET` via `Authorization: Bearer` or `X-Cron-Secret`; **404 when unset**) runs `Crater\Support\Cron\SchedulerRunner`:

1. recurring invoices with `next_invoice_at <= now` (max 50/run). Each occurrence is **claimed** with a compare-and-swap on `next_invoice_at` before generation, so overlapping/retried triggers never create the same invoice twice; a failure restores the old date (retried next run). Note: the model's own `updateNextInvoiceDate()` recomputes from `starts_at` (stays in the past for old schedules); the runner re-sets the future date after generating.
2. overdue invoices, 3. expired estimates (bulk UPDATE, max 500/run, no model events)
4. marketplace licence refresh, 5. usage spool flush (C4), 6. housekeeping (expired idempotency keys, inbox rows > 30 days)

*Locking*: a TTL lease row in `cron_leases` (atomic UPDATE/INSERT, waits `CRON_LOCK_WAIT` s, then answers `{"status":"busy"}`). A Postgres **session** advisory lock is NOT used: behind pgbouncer (transaction mode) it leaks to another backend, and an xact-level lock would need a long idle-in-transaction session (forbidden by CLAUDE.md). The lease expires by itself if the function is killed.
*Bounded*: wall-clock budget `CRON_MAX_SECONDS` (default 40) checked between tasks and items; leftovers are reported as `truncated` and handled by the next trigger.
*Schedule*: `vercel.json` has `{"path":"/internal/cron/run","schedule":"0 3 * * *"}`. Hobby = once per day (hour precision), so a recurring invoice due at 09:00 is generated the next 03:00 run and an hourly cron expression would be late. For finer granularity use Vercel Pro (`*/15 * * * *`) or ANY external trigger: `curl -fsS -H "Authorization: Bearer $CRON_SECRET" https://tucbook.pthapp.co.in/internal/cron/run` every 5-15 min (cron-job.org, GitHub Actions `schedule`, UptimeRobot with custom header). Overlap is safe. The old `/internal/modules/refresh` route stays.

### 9.2 Idempotency (C5)
Route middleware `idempotent` (on the authenticated API group; acts only on `POST /api/v1/{invoices,payments,customers,expenses}` carrying `Idempotency-Key: <8-100 chars of A-Za-z0-9_-:.>`). Scope = user + company + key. Same key + same body -> the stored 2xx answer is replayed with `Idempotent-Replayed: true` (24 h); same key + different body -> 422 `idempotency_key_reused`; concurrent duplicate -> 409 `idempotency_in_progress` (+`Retry-After`); non-2xx answers are not stored (the key is released). Clients (web axios, mobile) must still send the header on create calls; nothing changes for clients that do not.

### 9.3 Marketplace webhook receiver (C5 client)
`POST /api/v1/marketplace/webhook` (public, throttled). Standard-Webhooks style: `webhook-id`, `webhook-timestamp` (+-300 s), `webhook-signature: v1,<base64 hmac-sha256(install_secret, "id.ts.body")>`; the install secret is the one issued at registration (stored encrypted; `whsec_<base64>` form also accepted). 404 while no secret exists. Every event is inserted into `webhook_inbox` with unique `(provider,event_id)`; duplicates answer 200 `duplicate`. `entitlement.updated`, `subscription.past_due|cancelled`, `licence.revoked` answer 202 and then **pull** the licence after the response (`EntitlementService::refresh(true)`, locked + anti-rollback). Other types are stored as `ignored`. Webhooks are hints; the signed licence stays the truth.

### 9.4 Buy / upgrade CTA (C2/C7)
`MarketplaceClient::buyUrl()` now adds `return_url=<APP_URL>/admin/modules/<slug>?checkout=success` (from APP_URL only; the marketplace must only honour return URLs on the registered installation domain). `ModuleLockedState.vue` (the 402 card) shows a "Payment received" banner with a "Check licence now" button (`POST /api/v1/modules/refresh`) when `?checkout=success`, and appends `return_url` for the current page when the server link has none. **Needs a front-end build** (`public/build`) with the pinned toolchain to go live.

### 9.5 JWKS + claims v2 (licence)
`MARKETPLACE_JWKS_URL` (off by default) lets `LicenseVerifier` resolve an unknown `kid` from the marketplace JWKS (https, marketplace host only, RSA/RS256/`use=sig`, >= 2048 bit, cached `MARKETPLACE_JWKS_TTL` s, stale copy kept 24 h, 30 s failure cool-down). Static/shipped keys always win and unknown kids still fail. `LicenseVerifier::normalize()` maps v2 entitlement names (`module/status/limits/source/companies`) onto the v1 short keys, exposes `acct` as `_acct` and `seats.purchased` as `_seats` (also in `EntitlementService::summary()` as `account_id`, `seats_purchased`); per-entitlement `exp` was already honoured; `aud` may be an array; unknown claims are ignored. v1 tokens are unchanged.

### 9.6 Usage spool (C4)
`UsageReporter::record($module,$metric,$qty,$companyId,$dims)` writes to `usage_spool` (no network, deduped by event id). `flush()` (called by the scheduler) posts `{"events":[...]}` to `POST /usage` in batches <= 40 000 bytes / 500 events with a stable per-batch `Idempotency-Key`; on failure rows back off 1 min -> 6 h (25 attempts max) and stay spooled; sent rows are purged after 7 days. Nothing calls `record()` yet — metering call sites (AI assistant, bank sync) are the next step.

### 9.7 Env vars
`CRON_SECRET` (required for the scheduler), `CRON_MAX_SECONDS` (40), `CRON_LOCK_WAIT` (3), `MARKETPLACE_JWKS_URL` (empty), `MARKETPLACE_JWKS_TTL` (600). Set `CRON_SECRET` on Vercel (Production) BEFORE the next deploy that contains the cron entry, otherwise the daily cron gets 404.

### 9.8 Tests
`tests/Feature/Platform/{IdempotencyKeyTest,MarketplaceWebhookTest,InternalCronTest}.php`, `tests/Unit/Modules/{JwksClaimsV2Test,UsageSpoolTest}.php` (sqlite memory, Http faked). Locally PHP 8.4 breaks Carbon 2.58 (`setLastErrors(false)`); use PHP <= 8.1 (the deploy runtime) or a bootstrap that pre-loads a patched `Carbon\Traits\Creator`.
