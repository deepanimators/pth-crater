# 01 — Module system research (what exists, what the upstream repo is, what works on Vercel)

Scope: TASK MOD-1. Everything below was verified by reading this repo (`/PTH-Carter`), the installed
`vendor/crater-invoice/modules` package, and the GitHub repo `crater-invoice-inc/modules` (API + raw files,
fetched 2026-12-21). Items I could not verify are marked **UNVERIFIED**.

## 0. TL;DR

| Question | Answer |
|---|---|
| What is `github.com/crater-invoice-inc/modules`? | A **fork of `nwidart/laravel-modules` v8.x** (module *loader*: scans `Modules/`, reads `module.json`, registers providers, activates/deactivates, runs per-module migrations). README: "Powered by github.com/nWidart/laravel-modules". MIT. 419 files, 5 stars, last push **2022-01-05**. It contains **no marketplace, no licence logic, no example modules, no frontend code**. |
| Is it already in this platform? | **Yes.** `composer.json` requires `"crater-invoice/modules": "^1.0.0"` (locked 1.0.0, php >=7.3) and `"Modules\\": "Modules/"` is in autoload; `config/modules.php` is the nwidart config. There is **no `Modules/` directory yet**. |
| Will "that repo" give us a module marketplace? | **No.** It is only the loader. The marketplace/purchase/download side lives in Crater's closed `craterapp.com` service; this repo only contains the *client* for it (`app/Space/ModuleInstaller.php`, `app/Space/SiteApi.php`). |
| Does Crater's built-in installer work on our host? | **No** (download → unzip → copy into `base_path('Modules')` → `module:migrate` needs a writable FS + shelling out to Artisan; Vercel is read-only except `/tmp`). Also its trust model is unsafe (TLS verification disabled, no checksum/signature). |
| What do we do instead? | **Bundle modules in the repo at build time**, and let the marketplace at `https://tucnow.in` control only **entitlement** (who may *enable/use* what), delivered as a **signed licence token** verified offline. Design in `02-module-architecture-design.md`; API in `03-marketplace-api-spec.md`. |
| Biggest non-technical finding | The root `LICENSE` of this codebase is **GNU AGPL-3.0** (while `composer.json` says "MIT" — inconsistent). Selling closed, licence-gated modules that run inside the same process as AGPL core has legal consequences — see §7. **Get legal advice before launch.** |

## 1. The upstream repo `crater-invoice-inc/modules`

Evidence (GitHub API):
* `description: "Crater Modules"`, `license: MIT`, default branch `master`, `pushed_at 2022-01-05`, 5 stars, not archived.
* Top-level files: `composer.json` (package `crater-invoice/modules`, namespace `Nwidart\Modules\`, Laravel provider
  `Nwidart\Modules\LaravelModulesServiceProvider`, alias `Module`), `config/config.php`, `src/**`, `tests/**`.
* `README.md` is 5 lines: *"Crater Modules — Powered by https://github.com/nWidart/laravel-modules"*.
* `CHANGELOG.md` is nwidart's changelog (8.0 = Laravel 8 support, 2020-10-03).
* What `src/` contains (matches `vendor/crater-invoice/modules` locally): `FileRepository`, `Module`, `Json`, `Collection`, `Activators/FileActivator`,
  `Commands/*` (module:make, module:migrate, module:seed, module:enable/disable, module:publish*, make-* generators with stubs), `Publishing/*`, `Migrations/Migrator`, `Providers/*`.

Module anatomy produced by the stubs (`src/Commands/stubs/json.stub`, `scaffold/provider.stub`):

```
Modules/<Studly>/
  module.json        {"name","alias","description","keywords","priority","providers":[...],"aliases":{},"files":[],"requires":[]}
  composer.json
  Config/config.php  Database/{Migrations,Seeders,factories}  Http/{Controllers,Middleware,Requests}
  Providers/<Studly>ServiceProvider.php (registerConfig, registerViews, registerTranslations, loadMigrationsFrom(module_path(...)))
  Providers/RouteServiceProvider.php   Routes/{web,api}.php   Resources/{views,lang,assets}   Tests/
```

Activation state is kept by `FileActivator` in a **JSON file** (`config/modules.php` → `statuses-file => base_path('storage/app/modules_statuses.json')`,
cache key `activator.installed`, 7-day cache lifetime). `scan.enabled=false`, `cache.enabled=false`.

### What Crater adds on top (in *this* repo, not in the modules package)

* **Registering frontend assets from PHP**: `app/Services/Module/Module.php` (facade `Crater\Services\Module\ModuleFacade`) holds static arrays
  `$scripts`, `$styles`, `$settings` with `Module::script($name,$path)` / `Module::style(...)`.
  Routes `GET /modules/scripts/{script}` and `/modules/styles/{style}` (`routes/web.php:36-38`, `ScriptController`/`StyleController`) stream those files (`Content-Type: application/javascript|text/css`).
  `resources/views/app.blade.php` loops `ModuleFacade::allScripts()` and emits `<script type="module" src="/modules/scripts/{name}">` **before** `window.Crater.start()`.
* **Frontend hook**: `resources/scripts/Crater.js` exposes `window.Crater.booting((app, router) => {...})` (callbacks run in `start()` before the app mounts), `addMessages(msgs)` (merges i18n) and `window.router`, `window.pinia`, `window.Vue`, `window.VueRouter`, `window.Vuelidate` are exported by `main.js` so a module bundle can be built as an external IIFE/ES module that does not bundle Vue.
  A module therefore adds routes with `router.addRoute('admin', {...})` (parent route `path:'/admin'` in `admin/admin-router.js:163`), registers stores with `window.pinia.defineStore`, and messages with `Crater.addMessages`.
* **Menu**: backend menus are built with `lavary/laravel-menu` in `AppServiceProvider::addMenus()` from `config('crater.main_menu')`, `setting_menu`, `customer_menu`; `BootstrapController` returns them filtered by `User::checkAccess()` (ability/owner_only). A module's provider can append with `\Menu::get('main_menu')->add(...)->data(...)` (**UNVERIFIED against a real Crater module — no public module source exists**; mechanism is inferred from `GeneratesMenuTrait` + `AppServiceProvider::generateMenu`, which require `->data('icon','name','owner_only','ability','model','group')`).
* **Which modules are on**: table `modules` (`name, version, installed, enabled`, migration `2021_12_15_053223`), model `Crater\Models\Module`; bootstrap returns `'modules' => Module::where('enabled', true)->pluck('name')` → `globalStore` → `moduleStore.enableModules` (only used today for `salesTaxUSEnabled`).
* **Authorization**: gate `manage modules` (`ModulesPolicy::manageModules` → owner only).
* **Events**: `ModuleInstalledEvent`, `ModuleEnabledEvent`, `ModuleDisabledEvent`.

## 2. The marketplace client in this repo (contract with craterapp.com)

`config/crater.php:49 'base_url' => 'https://craterapp.com'`. `SiteApi::getRemote($url,$data,$token)` builds a Guzzle client with **`'verify' => false`** (TLS verification disabled), base_uri `base_url/`, headers:
`Accept: application/json`, `Referer: <this site url>`, `crater: <installed version setting>`, `Authorization: Bearer <api_token>` (token stored in `settings.api_token`, entered on *Settings → Modules → Connect your installation*, `resources/scripts/admin/views/modules/Index.vue`). Timeouts 100 s.

| Our route (admin, `manage modules`) | Calls craterapp.com | Notes |
|---|---|---|
| `GET /api/v1/modules/check?api_token=` | `GET api/marketplace/ping` | 200 JSON = token valid; else `{error:'invalid_token'}` |
| `GET /api/v1/modules` | `GET api/marketplace/modules[?is_dev=1]` | JSON `{modules:[...]}` → `ModuleResource` collection; 401 → `{error:'invalid_token'}` |
| `GET /api/v1/modules/{module}` | `GET api/marketplace/modules/{slug}` | returns module + `modules` (related) |
| `POST /api/v1/modules/download` | `GET api/marketplace/modules/file/{module}?version=` | **binary zip**, 401/404/500 return JSON error; saved to `storage/app/temp-*/upload.zip` |
| `POST /api/v1/modules/unzip` | – | `ZipArchive->extractTo(storage/app/temp2-*)` |
| `POST /api/v1/modules/copy` | – | `File::copyDirectory(temp, base_path('Modules'))` |
| `POST /api/v1/modules/complete` | – | `Module::register(); Artisan::call('module:migrate X --force'); module:seed; module:enable`; upsert `modules` row; fire events |
| `POST /api/v1/modules/upload` | – | upload own zip (`UploadModuleRequest`) |
| `POST /api/v1/modules/{m}/enable|disable` | – | flips `modules.enabled` and the FileActivator |

Module object fields consumed by the UI (`ModuleResource`): `id, slug, module_name, name, average_rating, cover, faq, highlights, latest_module_version{module_version,crater_version,created_at}, is_dev, license, long_description, monthly_price, yearly_price, purchased, reviews, screenshots, short_description, type, author{name,avatar}, video_link, video_thumbnail, links`. Derived locally: `installed`, `enabled`, `installed_module_version`, `update_available` (compares module version and `crater_version` ≥ platform version).
`purchased=false` ⇒ `checkPurchased()` **force-disables** the module locally (the only licence enforcement Crater has: a UI-time call, trivially bypassed).

Install UI (`views/modules/View.vue:810-840`) runs 4 sequential POSTs: `download` → `unzip` → `copy` → `complete`.
CLI equivalent: `php artisan install:module {module} {version}` (`InstallModuleCommand` → `ModuleInstaller::complete`).

### Security observations (real issues in the stock client)
1. `verify => false` → MITM can swap the module zip → **remote code execution** (the zip is copied into `Modules/` and its PHP is loaded).
2. No checksum/signature on the download; no zip-slip protection beyond `extractTo`.
3. `File::deleteDirectory` condition in `copyFiles()` is inverted (`if (! isDirectory) deleteDirectory`), so an existing module is **not** removed before overwrite.
4. The token is sent as `Referer`+`Authorization`; there is no installation identity, no replay protection, no revocation beyond the live check.
5. Licence enforcement is advisory only (flag on the catalogue response).

## 3. What cannot run on Vercel (our host)

Hard constraints observed during this project: read-only filesystem except `/tmp` (storage is relocated to `/tmp/storage` by `bootstrap/app.php`), no `exec`/`composer`, PHP 8.1 on `vercel-php@0.5.5` **without GD, zip(UNVERIFIED), sodium(reported absent by TASK V; confirm with a one-off `extension_loaded` check)**, 300 s function cap, request bodies >64 KB rejected at the edge (403), 4.5 MB response cap, no persistent processes, `QUEUE_CONNECTION=sync`.

| Stock step | Works on Vercel? | Why |
|---|---|---|
| download zip to `storage/app/temp-*` | partly | `/tmp/storage` is writable but ephemeral per instance |
| unzip | maybe | needs `ext-zip` (UNVERIFIED) |
| copy into `base_path('Modules')` | **No** | `/var/task` is read-only |
| `Artisan::call('module:migrate')` at request time | **No** (and unsafe) | writes to read-only FS for cache; long-running DDL in a request; pgbouncer plan-cache hazard we already hit |
| `FileActivator` writing `base_path('storage/app/modules_statuses.json')` | **No** | read-only path (note: `config/modules.php` uses `base_path`, not `storage_path`) |
| `Module::register()` scanning `Modules/` each request | works (read) but slow-ish | no cache (`cache.enabled=false`) |
| `/modules/scripts/{name}` streaming files | works | reads shipped files |

Conclusion: **runtime installation of module code is impossible and undesirable here.** Modules must ship inside the deployed bundle (built by Vercel from git), and "install" becomes "run migrations in the deploy step" + "enable/entitle" in the database.

## 4. Would `crater-invoice-inc/modules` "work" for us?

Honest assessment:

| Aspect | Verdict | Evidence / required change |
|---|---|---|
| Laravel 8 / PHP 8.1 | **Works as a loader** | Already installed & booting (`config/modules.php`, `Module::` facade). Package declares `php >=7.3`; fork based on nwidart 8.x which supports Laravel 8. nwidart current line is 13.x/PHP 8.3+ (not an upgrade path while we are on Laravel 8, which is itself EOL). |
| Gives us a marketplace? | **No** | No server code in repo; marketplace API was Crater Inc's private service. We must build `tucnow.in`. |
| Module install pipeline | **No** | See §3; replace by bundled modules + entitlement. |
| Activation store | **Needs change** | `FileActivator` writes JSON on a read-only path. Replace with a DB-backed activator (`modules` table / `module_licenses`) implementing `Nwidart\Modules\Contracts\ActivatorInterface` (config `activators.*.class`). |
| Per-tenant enablement | **Missing** | nwidart activation is global. We need per-company enablement (design §4). |
| Frontend contract | **Works, with rules** | Scripts registered via `ModuleFacade::script`; Vue 3 app exposes `window.Crater/router/pinia/Vue`. Ours bundles module frontends into the main Vite build as lazy chunks (preferred) instead of separate ES modules. |
| Licence enforcement | **Missing** | Must add signed entitlements + middleware (design §5-§6). |
| Version constraints | **Partial** | `module.json` has `requires` (module names) but no platform semver range; add `requires_platform`. |
| Licence of the loader | **OK (MIT)** | Fork of MIT nwidart; keep notices. The *platform* licence is AGPL-3.0 (see §7). |
| Maintenance | **Risk** | Forked 2022, 5 stars, no activity. Acceptable because we only use the loader; consider vendoring the ~1.6 kLOC (`src/*.php`) or switching to a ~300-line custom `ModuleRegistry` (recommended — design §3) so we aren't tied to a stale fork. |

**Recommendation:** keep `crater-invoice/modules` only for its generators/`module_path()` helpers during the transition, but implement our own `ModuleRegistry` + DB activator. Do not use the stock installer.

## 5. How other marketplaces/licensing systems do entitlements (relevant patterns)

* **Signed offline-verifiable licence tokens** — vendor signs a JWT/blob with a private key, products embed the public key and verify with no network call; claims carry expiry, features/entitlements, limits; short expiry + refresh = revocation window; a configured **offline grace window** (commonly 30–90 days for desktop, hours–days for cached online validation). Public implementations found (search 2026-12): Ed25519/EdDSA JWT verifiers pin `alg` (never trust the header), license libs listing expiry/features/hostnames/versions/limits as signed constraints. Sources: <https://docs.rs/fallow-license/2.99.0/src/fallow_license/lib.rs.html>, <https://pkg.go.dev/github.com/openbkn-ai/licverify@v0.5.0>, <https://infosecwriteups.com/asymmetric-signing-machine-fingerprinting-and-offline-grace-periods-building-a-license-system-d8dd5678e1cb>. (Search did not return Keygen's own docs; **UNVERIFIED** details of Keygen/LemonSqueezy/Paddle licence APIs — the design does not depend on them.)
* **Payments → entitlement via webhooks**: Razorpay signs webhooks with `HMAC-SHA256(raw_body, webhook_secret)` in header `X-Razorpay-Signature` (separate secrets for test/live), dedupe with `x-razorpay-event-id`, subscription events `subscription.activated|charged|cancelled` (plus halted/completed/pending — confirm against Razorpay's events reference, which the search did not return). Sources: <https://razorpay.com/docs/webhooks/validate-test.md>, <https://razorpay.com/docs/sg/api/payments/recurring-payments/webhooks.md>, <https://hookdeck.com/webhooks/platforms/guide-to-razorpay-webhooks-features-and-best-practices>. Stripe equivalent: `Stripe-Signature` with timestamped HMAC; Checkout Sessions + `customer.subscription.*` / `invoice.paid` events (standard, well documented — not re-fetched here).
* **WordPress/Shopify/Odoo app stores**: catalogue + one-click install, vendor-side licence server, periodic licence ping, soft-disable when invalid (never delete customer data). Odoo/ERPNext apps are bundled at deploy; subscriptions tracked by an "enterprise code"/site key.

## 6. Inventory of in-flight features that will become modules (current file locations)

(Agents are still writing these; the refactor is a *later* task — see design §9.)

| Feature | Current code (all under `app/` unless noted) |
|---|---|
| Accounting / ledger | `Services/Accounting/{LedgerService,AccountResolver,ChartOfAccountsSeeder,PostingService,PostingQueue,ReportService,LedgerException}.php`; `Http/Controllers/V1/Admin/Accounting/{Accounting,Accounts,JournalEntries,Reports}Controller.php`; `Models/{Account,JournalEntry,JournalLine}.php`; `Providers/AccountingServiceProvider.php` (invoice/payment/expense observers); policy `SettingsPolicy::manageAccounting` + gate `manage accounting` (AuthServiceProvider); routes `routes/api.php:351 prefix /accounting`; migration `2026_12_21_000000_create_general_ledger_tables`; views `resources/views/app/pdf/accounting/*`; docs `docs/general-ledger/*` |
| Banking | `Services/Accounting/{BankAccountService,BankImportService,BankMatchingService,BankReconciliationService,CategorizationService,PlaidClient}.php`, `Parsers/*`, `Models/{BankAccount,BankTransaction,CategorizationRule}.php`, `Http/Resources/{BankAccount,BankTransaction,CategorizationRule}Resource.php` + controllers (being added) |
| Purchases & Payables | Task AP1 in progress: vendors/bills/bill_items/bill_payments/vendor_estimates models, controllers under `/api/v1/purchases/*`, observers |
| Audit log | `Services/Audit/*` (Task AUD1 in progress), `audit_logs` table (append-only trigger) |
| Backups to R2 | `Services/Backup/BackupService.php`, `Http/Controllers/V1/Admin/Backup/*`, `scripts/restore-backup.php` |
| Customer contacts | `Models/CustomerContact.php`, `customer_contacts` table, `Customer::contacts()`, `CustomerRequest`, send-mail multi-recipient |
| Bill of Supply | `Customer.document_type`, `SerialNumberFormatter`, `invoice1/partials/table-pth` |
| AI | docs only (`docs/ai-enterprise/*`) |
| Frontend today | `resources/scripts/admin/**` — new Accounting screens not yet built (TASK F later) |

## 7. Licensing/legal risks (read before selling modules)

* Root `LICENSE` = **GNU AGPL-3.0** (verified); `composer.json` says `"license": "MIT"` (inconsistent; Crater's upstream is AGPL-3.0 per its LICENSE — **UNVERIFIED whether upstream also carries extra attribution terms**; re-read the upstream README/LICENSE headers before shipping).
* AGPL-3.0 §13: if you run a *modified* version for users over a network you must offer those users the **Corresponding Source** of the modified program. A module loaded into the same PHP process and extending its classes is, in the usual reading, part of the combined work → must be AGPL too. Consequence: **a code-level paywall on AGPL-covered code cannot be enforced legally against someone who obtains the source** (they may remove the check and redistribute under AGPL). Crater Inc can sell closed modules because it is the copyright holder and can dual-license; **we are not** the copyright holder of upstream Crater code (our own new files are ours; the combined work is still AGPL where it derives from Crater).
* Practical options (choose with counsel): (A) *Open-core*: modules are AGPL source too; monetise **the marketplace service, hosted/managed version, support/SLA, updates, signed builds, AI credits** — licensing check is a convenience, not a lock. (B) Put premium logic in **separate network services** (own process, own repo, called over HTTP/MCP with the entitlement token) so it is not a combined work — e.g. the AI service, e-invoicing/GSP connector, bank-feed connector; keep thin client modules in the app. (C) Contact upstream for a commercial licence. The technical design below supports A and B equally; it keeps entitlement **server-side** wherever value lives in a service.
* Don't paywall data the customer already created; grandfather existing tenants (design §8).
* Trademark: stock Crater has "Powered by Crater" attribution in places; this project already rebranded to TUC Book — check upstream terms (UNVERIFIED) before commercial launch.

## 8. Findings that affect the plan

1. `Modules/` directory is absent but `Modules\\` PSR-4 is already mapped → creating `Modules/<Name>/` is zero-config for autoload (still need `composer dump-autoload` at build; Vercel runs `composer install`).
2. Activation JSON path must move to the DB.
3. `config('crater.base_url')` is hard-wired to `https://craterapp.com`; UI strings in `en.json` ("Login to https://craterapp.com and connect this installation…") were partly rewritten; the screen still says craterapp (screenshot from the user).
4. `ModuleResource` assumes the Crater catalogue schema; our marketplace must either mimic it or we write a new resource (design chooses a new, versioned schema and a thin adapter so the existing Index/View Vue screens keep working during transition).
5. Menus: only `config('crater.*_menu')` + provider additions; no ordering/groups API — the user's reference sidebar uses groups (Purchases & Payables / Sales & Receivables / Accounting / Banking & Transactions / Administration) → needs a `group` + `order` field and a group header render (frontend change; `menuGroups` in `globalStore`).
