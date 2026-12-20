# 02 — Module architecture & licensing design (TUC Book ⇄ tucnow.in marketplace)

Status: **Proposed** (design for MOD-2…MOD-5). Companion docs: `01-module-system-research.md`, `03-marketplace-api-spec.md`.
Product: **TUC Book** (by TUC Now Solutions). Marketplace: **https://tucnow.in** (user-hosted).

## 1. Goals / non-goals

Goals
1. Every *new* capability ships as a **module** from phase 1: `accounting`, `banking`, `purchases`, `audit-log`, `ai-assistant` (+ later `e-invoicing`, `reports-advanced`, `whatsapp`).
2. **Module-level purchase and access**: buy on tucnow.in → the installation becomes entitled → an owner enables it per company → UI + API light up. Expiry/suspension → read-only/locked with a clear CTA; **customer data is never deleted or hidden from export**.
3. Works on **Vercel serverless** (read-only FS, no `exec`, ≤300 s, 64 KB edge body cap, `QUEUE_CONNECTION=sync`).
4. Entitlements verifiable **offline** (signed token), with grace, caching, key rotation.
5. Marketplace API small and versioned (`/api/v1`), able to also serve *other* TUC products later.

Non-goals (explicit)
* Runtime download/installation of PHP code (impossible on this host; unsafe anywhere without signing). Modules are **bundled at build**.
* DRM. Code in an AGPL repo cannot be technically protected (see research §7). The design enforces on the **server side of services** (AI, e-invoicing, bank feeds, signing) and uses signed entitlements as honest-customer licensing for in-process modules.

## 2. Architecture overview

```
 ┌────────────────────────── TUC Book (Laravel 8, Vercel) ──────────────────────────┐
 │  Modules/<Slug>/ (bundled at build)                                              │
 │     module.json ── ModuleRegistry (discover, validate, order by dependency)      │
 │                       │                                                         │
 │  EntitlementStore  ◄──┤  verify RS256 JWT (public key embedded, kid rotation)    │
 │  (DB: module_licenses)│  cache + grace                                           │
 │        ▲              ▼                                                          │
 │  LicenseClient ──► gates: route middleware `module:<slug>`, Gate/Policy,        │
 │  (refresh on        menu filter, bootstrap payload, frontend chunk loader,      │
 │   demand + cron)    observers/jobs (no-op when not enabled), service tokens     │
 └───────┬──────────────────────────────────────────────────────────────────────────┘
         │ HTTPS (TLS verify ON), Bearer install token, request-signing optional
         ▼
 ┌───────────── tucnow.in marketplace (separate repo/app) ───────────────┐
 │ catalogue · plans · orders/payments (Razorpay, Stripe) · webhooks     │
 │ installations · entitlements · signing keys · usage metering · admin  │
 └────────────────────────────────────────────────────────────────────────┘
        (premium services — AI, bank-feed, e-invoice — also live behind it/or siblings and
         require a short-lived service token minted from the same entitlement)
```

## 3. Module kernel (platform side, MOD-2)

### 3.1 Directory layout (bundled)

```
Modules/
  Accounting/
    module.json
    Providers/AccountingServiceProvider.php   (+ RouteServiceProvider)
    Routes/api.php            # mounted by registry under /api/v1/accounting with middleware
    Http/{Controllers,Requests,Resources,Middleware}
    Models/ Services/ Policies/ Observers/ Console/
    Database/{Migrations,Seeders}
    Resources/{lang/*.json, views/(pdf|emails), scripts/ (Vue sources)}
    Config/config.php
    Tests/
  Banking/  Purchases/  AuditLog/  AiAssistant/ ...
```
`composer.json` keeps `"Modules\\": "Modules/"`. Namespace: `Modules\Accounting\…`. Core never imports a module class directly; modules may use core classes and other modules **only through declared dependencies**.

### 3.2 `ModuleRegistry` (replace stale loader + FileActivator)

* Discovers `Modules/*/module.json` once per process (APCu/opcache-friendly; result cached in a generated PHP file at build via `php artisan modules:cache`, written to `bootstrap/cache` **at build time** — on Vercel the build step may write; at runtime fall back to scan).
* Validates manifest (JSON Schema §3.3), builds a dependency graph (topological order, cycle detection, `requires_platform` semver check against `config('crater.version')`).
* API: `all()`, `get($slug)`, `isInstalled($slug)` (bundled), `isEntitled($slug, ?$companyId)`, `isEnabled($slug, ?$companyId)` (= entitled ∧ enabled for company ∧ dependencies enabled), `state($slug,$companyId)` → `{installed, entitled, enabled, status, reason, expires_at, grace_until, limits}`.
* **Boot behaviour**: the registry registers **only service providers of modules that are enabled for *any* company** (providers must be cheap); each provider boots routes/observers behind the per-request company check (the company is known from the `company` header via `CompanyMiddleware`). Observers/jobs call `ModuleGate::allows('accounting', $companyId)` and no-op otherwise (this is what makes posting stop for tenants without the module while another tenant keeps it).
* Keep the existing `Crater\Services\Module\Module` (script/style registry) for backwards compatibility; add `Module::menu()`.
* DB activator replaces `FileActivator` if the nwidart loader is retained in transition (implements `ActivatorInterface`; `statuses-file` is dropped).

### 3.3 Manifest `module.json` (superset of nwidart's so the loader still reads it)

```json
{
  "name": "Accounting",
  "alias": "accounting",
  "slug": "accounting",
  "version": "1.0.0",
  "description": "General ledger, chart of accounts, journals and financial reports.",
  "keywords": ["accounting","ledger"],
  "priority": 10,
  "providers": ["Modules\\Accounting\\Providers\\AccountingServiceProvider"],
  "aliases": {},
  "files": [],
  "requires": ["Core"],

  "tucbook": {
    "requires_platform": "^1.0",
    "depends_on": [],
    "optional": ["banking","purchases"],
    "category": "finance",
    "scope": "company",
    "abilities": [
      {"name": "manage accounting",  "title": "Manage accounting", "owner_only": true},
      {"name": "view-accounting-reports", "title": "View financial reports"}
    ],
    "menu": [
      {"group": "Accounting", "order": 10, "title": "accounting.chart_of_accounts", "route": "/admin/accounting/accounts",
       "icon": "BookOpenIcon", "ability": "manage accounting", "name": "accounting.accounts"},
      {"group": "Accounting", "order": 20, "title": "accounting.journal_entries", "route": "/admin/accounting/journals", "icon": "ClipboardListIcon", "ability": "manage accounting", "name": "accounting.journals"}
    ],
    "settings_tabs": [{"title": "accounting.settings", "route": "/admin/settings/accounting", "icon": "CalculatorIcon", "ability": "manage accounting", "name": "accounting.settings"}],
    "frontend": {"entry": "Resources/scripts/index.js", "chunk": "accounting", "i18n": "Resources/lang"},
    "migrations": {"path": "Database/Migrations", "tables": ["accounts","journal_entries","journal_lines"]},
    "feature_flags": ["accounting.bank_feeds"],
    "commerce": {"sku": "tb-accounting", "plans": ["starter","pro"], "trial_days": 14, "meter": null},
    "on_disable": "readonly",
    "export_always": true
  }
}
```
`scope`: `company` (entitlement covers N companies and each must be enabled) or `installation`. `on_disable`: `readonly` (default; GETs/reports/exports still allowed) or `hidden`. `export_always: true` guarantees data export endpoints remain open.

A JSON Schema (`docs/modules/module.schema.json`, to be written in MOD-2) validates manifests in CI.

### 3.4 Database (new migrations, MOD-2)

```
modules                (existing: id,name,version,installed,enabled,timestamps)  + slug unique, bundled bool, manifest_hash, source (bundled|marketplace)
module_licenses        id, slug, status (active|trial|expired|suspended|revoked|grace), plan, source (marketplace|grandfathered|manual),
                       limits jsonb, scope (company|installation), company_ids jsonb null, starts_at, expires_at, grace_until,
                       token_kid, token_jti, payload jsonb, verified_at, last_checked_at, created/updated
module_company_settings id, company_id, slug, enabled bool, enabled_by, enabled_at, config jsonb      -- per-company switch
installation          singleton row in `settings`: installation_id (uuid), install_token (encrypted), registered_at, last_heartbeat_at, last_ok_at, marketplace_url
licence_events         append-only log: id, at, type (refresh_ok|refresh_fail|verify_fail|enabled|disabled|expired|grace_start|revoked), slug, detail jsonb
```
All new tables are additive (no plan-cache risk); run migrations in the **deploy step**, not at request time.

### 3.5 Licence client (MOD-2)

* `LicenseClient::register()` – first connect: user pastes the **install token** (from tucnow.in account) on *Settings → Modules → Connect to TUC Book Marketplace* (replaces the craterapp.com text). Platform calls `POST /api/v1/installations/register` with `installation_id` (uuid generated locally), `domain` (APP_URL host), `platform_version`, `company_count`, `php`, `modules_bundled[]`.
* `LicenseClient::refresh()` – `GET /api/v1/entitlements?installation_id=…` → `{token: <JWT>, expires_at, refresh_after}`; verify (§5.2); upsert `module_licenses` rows from claims; store `payload`.
* **When**: (1) *on demand* if `last_checked_at` older than `refresh_after` (default 6 h) — executed in `terminate()` (after the response) with a 3 s timeout and a DB advisory lock so concurrent instances don't stampede; (2) **Vercel Cron** (`vercel.json` `crons`/Schedules) hitting `GET /internal/modules/refresh` (guarded by `CRON_SECRET` header) daily; (3) manual "Check licence now" button; (4) on `ModuleEnabledEvent` / after checkout return (`?session=…`).
* **Failure behaviour (offline grace)**: refresh failure never blocks users. Token `exp` is short (default 7 d) and carries `grace_days` (default 14). Status machine: `active` → (past exp) `grace` (full function, banner) → (past grace) `expired` (read-only). Clock skew tolerance ±5 min on `nbf/iat`; `exp` uses server clock plus 5 min leeway.
* Heartbeat piggybacks on refresh (`POST /installations/heartbeat` optional): `company_count`, `active_users_30d`, bundled versions, usage counters (§6.3).

### 3.6 Gating points (all must agree; server is authoritative)

1. **Route middleware** `module:accounting` (alias registered in `Kernel`) applied to the module's route group. Resolves company from header; if not enabled → `402`:
   ```json
   {"success":false,"error":"module_not_licensed","module":"accounting","reason":"not_entitled|not_enabled|expired|suspended|dependency_missing","message":"The Accounting module is not active for this company.","buy_url":"https://tucnow.in/modules/accounting?installation=…","manage_url":"/admin/modules/accounting","grace_until":null}
   ```
   For `on_disable=readonly`, `GET`/export routes pass; write verbs get `402 module_read_only`.
2. **Policies/Gates**: abilities declared in the manifest are registered by the registry **only if** the module is enabled for the company; core abilities unaffected.
3. **Observers / jobs / schedulers**: `ModuleGate::allows($slug,$companyId)` (cached per request via `RequestMemo`).
4. **Menu**: `GeneratesMenuTrait::generateMenu` filters module items by `ModuleGate`; unlicensed modules may show as a *locked* teaser (configurable) linking to the catalogue.
5. **Bootstrap payload**: `modules` becomes `[{slug,version,status,enabled,limits,expires_at,grace_until,reason,menu:[…],routes:[…]}]` (keep legacy `['Name', …]` list under `modules_enabled` for the existing Vue store).
6. **Frontend loader** imports a module chunk only when `enabled`.
7. **Service tokens** for out-of-process features (AI, e-invoicing, bank feeds): platform calls tucnow.in `POST /api/v1/service-tokens {module, company, scope}` → short-lived (5 min) JWT; the service verifies it, so these cannot be used without a *live* entitlement (the one real server-side lock).
8. **Data export** endpoints (`/export`, backups, CSV) are never gated.

## 4. Licensing model

| Dimension | Decision |
|---|---|
| Unit | **Module per installation**, with optional **company limit** (`limits.companies`) and **seat limit** (`limits.users`). Each company must be *enabled* by an owner within the entitled count. |
| Plans | per module: `starter` / `pro` (limits differ); trial 14 days (`status=trial`, `expires_at`), then `expired`. |
| Bundles | `tuc-book-pro` = accounting + banking + purchases + audit-log; `tuc-book-ai` = ai-assistant (+ credits). A bundle is just an entitlement set sharing one subscription. |
| Billing | Monthly/yearly subscriptions (Razorpay Subscriptions for INR, Stripe for USD) + one-time purchase option; module `monthly_price`/`yearly_price` fields exist in the legacy UI contract. |
| Metering | AI tokens / bank-feed connections / e-invoice IRNs reported in heartbeat or measured by the service itself; limits inside the token (`limits.ai_credits_month`). |
| Revocation | Token short-lived (7 d) + `revoked` list endpoint (`GET /entitlements/revocations?since=`) checked on refresh; revoked `jti` cached. |
| Grandfathering | `source=grandfathered`, no `expires_at`, for existing production tenants (**Portmytech, TUC Now Solutions** and any company that already holds data created by features that were later modularised). Issued by marketplace admin as a perpetual entitlement; also seeded locally as a fallback row so a marketplace outage never locks existing users. |

### Core vs module (what is NOT paywalled)

| Capability | Decision | Reason |
|---|---|---|
| Invoices, estimates, recurring, payments, expenses, customers (+contacts), items, taxes, units, notes, custom fields, settings, users/roles, basic sales/expense/P&L/tax PDF reports, mobile API, multi-company, email sending, PDF templates (incl. logo), **Bill of Supply (per-customer)** | **CORE** | These are the base product the customer already owns; Bill of Supply is statutory (GST). |
| Backups: manual encrypted export to R2, restore script | **CORE** | Data safety; paywalling backups erodes trust. (*Scheduled* backups/retention policies/off-site targets could become `backups-pro` later.) |
| Audit **capture** (append-only write path) | **CORE-light** | The MCA edit-log rule makes capture a compliance baseline; cheap to run. |
| Audit log **viewer, verify, export, history panels** | **MODULE `audit-log`** | UI/tooling value-add. |
| General ledger, chart of accounts, journals, ledger reports, AR aging (ledger), auto-posting | **MODULE `accounting`** | New product surface. Posting observers disabled without module. |
| Bank accounts/feeds/import/categorisation/reconciliation, Plaid | **MODULE `banking`** (depends `accounting`) | Needs ledger; external service costs. |
| Vendors, bills, bill payments, vendor estimates, AP aging | **MODULE `purchases`** (depends `accounting` for posting; may run without ledger posting in "no-posting" mode — decide in MOD-4) | New product surface. |
| AI copilot, extraction, categorisation suggestions | **MODULE `ai-assistant`** (service-backed, metered) | Per-token cost. |
| Later: `e-invoicing` (IRN/IRP), `whatsapp`, `reports-advanced`, `payments-gateway` | MODULES | |

### Lifecycle states

`bundled` (code present) → `entitled` (valid licence row) → `enabled` (owner switched on for company; dependencies enabled; migrations applied by deploy) → `active` (all gates pass). Transitions out: `grace` (licence lapsed within grace), `readonly` (expired; `on_disable`), `disabled` (owner off), `revoked`/`suspended` (marketplace). **Disabling never drops tables**; re-enabling is instant. Version upgrades come with platform deploys; the marketplace only advertises `latest_version` (informational "update available" = redeploy).

## 5. Security design

### 5.1 Keys & algorithm
* **RS256 (RSA-3072)** for the licence JWT (works with `openssl_verify`, available on `vercel-php`; `ext-sodium` reported absent by TASK V — if later confirmed present, EdDSA is a drop-in because the verifier pins `alg` per `kid`). Private key only in tucnow.in's secret store (Vercel env/KMS); platform embeds the **public key set** (`config/marketplace.php` → `keys: {kid => PEM}`), rotated by shipping a new `kid` in a platform release **before** the marketplace starts signing with it (overlap ≥ 60 days).
* Verifier **pins** `alg` to the one configured for that `kid` and rejects `none`/HS256/alg switching; checks `iss`, `aud`, `sub`(=installation_id), `nbf`, `exp`, `jti` not revoked, and `ent[].cmp` (company binding).
* Token stored encrypted at rest? It is not secret (it is a signed statement) but bind it to the installation (`sub`) so copying it to another install fails (installation_id is a random uuid; a *shared* uuid is detectable server-side by heartbeat domain mismatch → flag).

### 5.2 Transport/API security
* TLS verification **on** (`verify=true`), pinned host `tucnow.in`; no redirects off-host (SSRF): the marketplace URL is config only, never user-supplied after bootstrap (the admin field only accepts the **install token**; `MARKETPLACE_URL` is env).
* Requests: `Authorization: Bearer <install_token>` + `X-Installation-Id` + `X-Platform-Version` + optional `X-Signature: HMAC-SHA256(install_secret, ts + "\n" + method + "\n" + path + "\n" + sha256(body))` + `X-Timestamp` (replay window 5 min) + `Idempotency-Key` for mutating calls.
* Install token: random 256-bit, **hashed** server-side (argon2/sha256 with pepper), shown once, revocable, scoped `installation:read,entitlements:read,heartbeat:write,checkout:create`.
* Webhooks (payment providers → marketplace): verify raw-body HMAC (`X-Razorpay-Signature`, `Stripe-Signature`), dedupe by event id (`x-razorpay-event-id`), idempotent handlers, replay-safe, then mint entitlement and bump `entitlement_version`.
* Rate limits both sides; refresh jitter (±20 %) to avoid thundering herd across many installs.
* Never execute code obtained from the marketplace. The stock `download/unzip/copy` endpoints are **removed**; `UploadModuleController` disabled.

### 5.3 Tamper resistance (honest limits)
Local checks can be removed by anyone with the source (AGPL). Mitigations that actually hold: (1) premium value lives in **services** verifying live service tokens; (2) support/updates/signed builds/AI credits/hosted version are commercial levers; (3) licence events + domain mismatch detection for abuse follow-up; (4) offline token cannot be *forged* without the private key, which protects honest customers from accidental over-use and gives clean UX.

## 6. Frontend contract (Vue 3, MOD-5)

* Module UI sources in `Modules/<X>/Resources/scripts/**` compiled by the **main Vite build** (`import.meta.glob('/Modules/*/Resources/scripts/index.js')`) into **lazy chunks** (one per module, e.g. `accounting.<hash>.js`) in `public/build/assets` (already committed to git today; keep the committed-build workflow or move the build to Vercel — separate decision).
* `index.js` default-exports `register({app, router, pinia, i18n, bootstrap})` which: `router.addRoute('admin', route)` for each page (lazy `() => import('./views/…')`), defines stores with `window.pinia.defineStore`, merges `Resources/lang/*.json` via `window.Crater.addMessages`.
* **Loader** (new, in `Crater.js`/`main.js`): after `bootstrap` returns `modules[]`, for each `enabled` (or `readonly`) module run `await import()` → `register()`. Disabled/unlicensed modules never load; the router `beforeEach` redirects unknown module routes to `/admin/modules/<slug>?locked=1`.
* **Menu**: server-driven (manifest `menu[]` → bootstrap `main_menu` items with `group` and `order`). `globalStore.menuGroups` already groups by `group`; extend sidebar to render **group headings** and order groups exactly as the reference design: *Dashboard, Items → Purchases & Payables → Sales & Receivables → Accounting → Banking & Transactions → Administration (Team, Reports, Audit Log, Settings)*. Core items keep their group names; module items declare theirs.
* **Settings tabs**: manifest `settings_tabs[]` appended to `setting_menu`.
* **Locked state UI**: any API `402 module_not_licensed` is intercepted by the axios plugin → toast + route to the module page with *Buy/Start trial* CTA; list pages show a `ModuleLockedState` component.
* **Modules page** (replaces `views/modules/Index.vue/View.vue`): catalogue (from marketplace `GET /modules` merged with local registry), status chips (*Included / Owned / Trial n days / Expired / Not purchased*), per-company **Enable/Disable** toggle, **Buy / Manage subscription** (opens `buy_url` in new tab), **Check licence now**, last-checked time, grace banner. Remove the 4-step installer UI.
* Mobile: bootstrap `modules[]` is consumed by the Expo app to show/hide matching screens (accounting etc. web-only initially).

## 7. Marketplace server (MOD-3) — recommendation

* **Stack**: TypeScript **Next.js (App Router) on Vercel + Neon Postgres + Drizzle ORM**, `jose` for JWT signing (RS256), Razorpay & Stripe SDKs, Zod schemas → generated OpenAPI. Rationale: serverless-friendly, native crypto/JWT tooling, trivial webhooks, shares skills with the existing TanStack/Lovable `TucNow` site; no PHP runtime limits. Alternative: Laravel 11 + Cashier on a container host (equally valid; pick if the team prefers PHP — the API contract is identical).
* **Location**: `/Users/deepak/Downloads/Projects/TucNow` exists (contains `tuc-now/`, a Lovable/TanStack-Start + Supabase marketing app, `github-extractor`, `Identity-Platform` (empty)). It is **not** a marketplace API; do not overwrite. Create **`/Users/deepak/Downloads/Projects/TucNow-Marketplace`** (own git repo) and later route `tucnow.in/api/*` to it (or mount under the existing site if desired).
* **Tables**: `accounts` (buyer orgs) · `users` · `installations` (id uuid, account_id, domain, token_hash, secret, platform_version, first_seen, last_seen, company_count, status) · `products` (slug, name, description, category, media, requires_platform, depends_on, public) · `product_versions` (version, changelog, min_platform, released_at, channel) · `plans` (product_id, code, interval, price_inr, price_usd, limits jsonb, trial_days) · `bundles`/`bundle_items` · `orders` · `payments` (provider, provider_ids, amount, status) · `subscriptions` (provider ids, status, current_period_end) · `entitlements` (installation_id, product_slug, plan, status, limits, starts/expires, source, version) · `entitlement_events` (audit) · `signing_keys` (kid, alg, public_pem, status, not_before, retire_at) · `webhook_events` (provider, event_id unique, payload, processed_at) · `usage_events` (installation, module, metric, qty, period) · `service_tokens_issued` · `admin_users` + `audit_log`.
* **Admin console**: catalogue CRUD, plans, grants (grandfather/manual/trial), install lookup & revoke, signing-key rotation, webhook inspector, MRR dashboard, abuse flags (domain mismatch).
* **Checkout**: `POST /installations/{id}/checkout {sku,plan,interval,company_ids?}` → returns Razorpay hosted subscription/payment link (INR) or Stripe Checkout URL; success webhook creates/extends entitlements; platform learns via next refresh (or immediate `?refresh=1` after redirect).

## 8. Mapping of this platform's features → module slugs

| Slug | Contents | Depends | Menu group |
|---|---|---|---|
| `accounting` | accounts, journals, ledger, posting observers, reports (TB, BS, IS, CF, GL, AR aging), opening balances, period lock | – | Accounting |
| `banking` | bank accounts, imports (CSV/OFX), rules, categories, matching, reconciliation, Plaid | accounting | Banking & Transactions |
| `purchases` | vendors, vendor estimates, bills, bill payments, AP aging, input GST | accounting (posting) | Purchases & Payables |
| `audit-log` | viewer, verify chain, export, per-record history | – | Administration |
| `ai-assistant` | copilot, extraction, suggestions (service-backed) | – (uses accounting/banking tools when present) | – (side panel) |
| future `e-invoicing`, `whatsapp`, `reports-advanced` | | | |

## 9. Refactor plan (MOD-4) — file move map (LATER, after in-flight agents finish)

Do not move while TASKs C1/D1/E1/AP1/AUD1/F/W are editing. When quiet (`git status` clean, tests green):

| From | To |
|---|---|
| `app/Services/Accounting/{LedgerService,AccountResolver,ChartOfAccountsSeeder,PostingService,PostingQueue,ReportService,LedgerException}.php` | `Modules/Accounting/Services/` (namespace `Modules\Accounting\Services`) |
| `app/Models/{Account,JournalEntry,JournalLine}.php` | `Modules/Accounting/Models/` |
| `app/Http/Controllers/V1/Admin/Accounting/{AccountingController,AccountsController,JournalEntriesController,ReportsController}.php`, `AccountRequest`, `JournalEntryRequest`, `Account/JournalEntry/JournalLine Resources` | `Modules/Accounting/Http/…` |
| `app/Providers/AccountingServiceProvider.php` (observers) | `Modules/Accounting/Providers/AccountingServiceProvider.php` (observers wrapped in `ModuleGate`) |
| routes `routes/api.php` `prefix('/accounting')` block | `Modules/Accounting/Routes/api.php` (mounted by registry with `module:accounting`) |
| migration `2026_12_21_000000_create_general_ledger_tables` (+bank columns) | split: accounting tables → `Modules/Accounting/Database/Migrations`, bank tables → `Modules/Banking/Database/Migrations`. **Keep migration filenames & `migrations` table rows unchanged** (paths added via `loadMigrationsFrom`) so Neon does not re-run them. |
| `resources/views/app/pdf/accounting/*` | `Modules/Accounting/Resources/views/pdf/` (view namespace `accounting::`) |
| `Services/Accounting/{Bank*,Categorization*,PlaidClient,Parsers/*}`, bank models/resources/controllers | `Modules/Banking/…` |
| Purchases (AP1) models/controllers/observers | `Modules/Purchases/…` |
| `Services/Audit/*` viewer/controllers | `Modules/AuditLog/…` (capture observer stays core) |
| `SettingsPolicy::manageAccounting` + `AuthServiceProvider` gate | module provider `Gate::define` (conditional) |
| `docs/general-ledger/*` | `Modules/Accounting/docs` (symlink or keep) |

Steps: (1) land MOD-2 kernel with *no behaviour change* (all modules "grandfathered" for existing companies); (2) move one module at a time (Accounting first), run the ledger test script + reconciliation; (3) flip gating on only after marketplace grants exist; (4) delete dead stock installer code; (5) bump bootstrap payload + frontend loader.

## 10. Task breakdown

| ID | Owner (agent) | Deliverables | Acceptance |
|---|---|---|---|
| **MOD-2** Platform module kernel | backend agent | `ModuleRegistry`, manifest schema + validator, DB migrations (§3.4), `LicenseClient`, `LicenseVerifier` (RS256 + kid set), `EntitlementStore`, `ModuleGate`, middleware `module:`, 402 payload, bootstrap `modules[]`, `ModuleController` rewrite (list/state/enable/disable per company/refresh/connect/disconnect), removal of stock download/unzip/copy, `config/marketplace.php`, Vercel cron route, artisan `modules:cache`, `modules:status`, grandfather seeder, unit tests (verifier with generated key pair, grace transitions, tamper, clock skew, revocation) | `php artisan modules:status` lists bundled modules; with a test token disabled module → 402; expired → grace → read-only; no network → still works within grace; tests green |
| **MOD-3** Marketplace server | backend/full-stack agent | repo `TucNow-Marketplace` per §7; endpoints per `03-marketplace-api-spec.md`; Razorpay+Stripe checkout & webhooks; admin console; key mgmt; seed catalogue (5 modules + bundle); OpenAPI + Postman; deploy docs for Vercel+Neon; E2E test with a local TUC Book instance | install registers, catalogue visible, test-mode purchase flips entitlement and token verifies in platform |
| **MOD-4** Feature→module refactor | refactor agent (after quiet period) | §9 move map, observers gated, route group mounting, tests/reconciliation unchanged | ledger reconciliation script still ties; no route 404s; grandfathered tenants unaffected |
| **MOD-5** Frontend | frontend agent | Modules page (catalogue/buy/enable), loader, group-aware sidebar per reference, locked-state UI, `402` interceptor, per-module chunks, i18n keys + translations, rebuild | Matches reference sidebar; locked module shows CTA; enabling loads chunk without reload |
| **MOD-6** Mobile | mobile agent | consume `modules[]`, hide unlicensed screens | |
| **MOD-7** Docs/legal | you + counsel | AGPL strategy (§ research 7), EULA/ToS, privacy, pricing page | |

Suggested order: MOD-2 ∥ MOD-3 (contract frozen by `03`) → MOD-4 → MOD-5 → MOD-6; ~3–4 engineer-weeks each for MOD-2/3, 2 for MOD-4/5 (estimates, no benchmarks).

## 11. Observability & operations
* Structured logs for every licence decision (`licence_events`), metrics: refresh success rate, token age, grace entries, 402 counts per module, verify failures by `kid`.
* Alerts: marketplace unreachable > 24 h, verify failure spikes, key nearing retirement, webhook failures (marketplace side).
* Runbooks: rotate key, revoke install, manual grant (offline token file import for air-gapped customers: `php artisan modules:license:import <token>`), outage procedure ("fail open within grace").

## 12. Test plan
* Unit: JWT verify matrix (bad sig, wrong `kid`, `alg` swap, expired, `nbf` future, wrong `sub`, revoked `jti`, tampered claims), gate truth table (entitled×enabled×dep×status×method), manifest validation, dependency cycles.
* Integration (local Laravel kernel with rolled-back transactions): middleware → 402 shape; observers no-op when gated; menu filtering; bootstrap payload; grandfather fallback.
* Contract tests: platform ⇄ marketplace using recorded fixtures + `schemathesis`/OpenAPI from `03`.
* E2E (Playwright): buy in test mode → entitlement → enable → menu appears → disable → read-only.
* Chaos: marketplace down, slow (3 s timeout), returns 500/garbled, clock skew ±10 min.
* Security: SSRF attempts via admin fields, token replay, webhook forgery, signature-with-old-key.

## 13. Risks & open decisions
1. **AGPL strategy** (A open-core vs B separate services vs C commercial licence) — business/legal; design supports A+B.
2. Premium modules in-process are removable → rely on service tokens for what truly must be locked.
3. `ext-sodium`/`ext-zip` availability on `vercel-php@0.5.5` unverified → design uses openssl only.
4. Vercel Cron availability/limits on the current plan (Hobby: daily cron only) → on-demand refresh is the primary path.
5. Multi-tenant installation identity: one installation_id per deployment; companies are scoped inside the token (`cmp`). If you later host many customers on one deployment (SaaS), entitlement should become **per company/account** (the token claim `cmp` already supports lists) and `installation` = *your* deployment.
6. Committed `public/build` vs build-on-Vercel affects how module frontends ship; MOD-5 must decide.
7. Pricing/packaging and tax (GST on SaaS, Razorpay vs Stripe for INR/USD) need owner decisions.
