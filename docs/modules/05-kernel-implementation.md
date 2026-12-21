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
