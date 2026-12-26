# 14. Platform security features: RLS, granular RBAC, DPDP module

Date: 2026-12-27. Branch `worktree-agent-a547ca7e490a7b4e9`. **Not deployed, nothing applied to any database.**
Covers master-plan items P2-3 (tenant scope + RLS, RBAC) and P2-5 (DPDP). Context: `05` (DPDP table, SOC 2 matrix), `09`/`10`
(RLS decision: "pool + RLS as second wall"), `12` (hardening rollout). Everything below was tested on sqlite `:memory:` only.

## 0. What is verified and what is not

| Area | Verified (sqlite, automated) | NOT verified (needs the Neon TEST branch) |
|---|---|---|
| Tenant scope | scope filters by company, off by default, bypass/nesting, qualified column, middleware sets/clears, module still works with scope on | behaviour on real admin flows with scope on in a browser |
| RLS SQL | policy/enable/disable statements are generated, fail closed, identifiers quoted; migration is a no-op on sqlite; connection wrapper issues BEGIN, `set_config`, query, COMMIT/ROLLBACK in the right order (fake PDO) | **that Postgres enforces the policies**, that pgbouncer (transaction mode) keeps `set_config(..., true)` scoped to the transaction, query plans, the app role prerequisites, the audit chain under RLS |
| RBAC | catalogue consistency, verb-to-action mapping, owner bypass, templates additive, role matrix over real HTTP routes, 403 vs allowed, legacy fallback | UI behaviour of the role editor (no front-end build was run) |
| Privacy module | all workflows over HTTP, SLA and 72 h clocks with frozen time, tenant isolation, audit rows, erasure keeps books | Postgres-specific types/locks in the audit chain; legal sufficiency |

## 1. Tenant isolation: Eloquent scope and Postgres RLS

### 1.1 Eloquent global scope (opt-in per model)

* `Crater\Models\Concerns\BelongsToTenant` adds `Crater\Support\Tenancy\TenantScope`: `where <table>.company_id = <current tenant>`.
* Applied to 28 tenant-owned models (accounts, bank_*, bills, bill_payments, categorization rules, credit settlements, customers, estimates,
  expenses, expense categories, invoices, items, journal entries/lines, notes, payments, payment advances/methods, recurring invoices,
  sales notes, taxes/tax types, transactions, units, vendors, vendor estimates, custom fields) and to the five Privacy models.
  `AuditLog` is deliberately not included (global null-company rows, immutable model).
* The scope is **off by default**: env `TENANT_SCOPE=false` (`config/tenancy.php`). It adds nothing when there is no tenant context
  (cron, CLI, customer portal, tests), so it is a safety net for the admin API, not a replacement for `whereCompany()`.
* `Crater\Support\Tenancy\TenantContext`: `set()`, `id()`, `bypass(fn)`, `as($companyId, fn)`. The `tenant` middleware (after `company`) publishes the
  already-authorised `company` header and clears it on terminate. `tenant-bypass` wraps `/internal/*` (cron, backup, licence refresh).
* A test (`TenancyTest`) fails if a model uses the trait but no migration gives its table a `company_id`.
* Run the existing suites with `TENANT_SCOPE=true` to find paths that legitimately cross companies (ownership transfer, company switcher).

### 1.2 Postgres row level security

Migration `2026_12_27_100000_add_rls_company_policies` (Postgres only, no-op on sqlite and every other driver, additive):

1. For every base table with a `company_id` column, except `config('tenancy.rls.exclude')` (`users`, `user_company`, `company_settings`,
   `company_modules`, `licence_events`, `idempotency_keys`: read before a tenant is known), it (re)creates policy `tenant_isolation`:

   ```sql
   USING      ("company_id" = NULLIF(current_setting('app.company_id', true), '')::bigint
               OR COALESCE(current_setting('app.rls_bypass', true), '') = 'on')
   WITH CHECK (same; for audit_logs also OR "company_id" IS NULL)
   ```
   With no setting the policy matches nothing (fail closed). A policy on a table whose RLS is off does nothing, so this step is inert.
2. It switches RLS on (`ENABLE` + `FORCE`) **only if `RLS_ENFORCE=true`**, and only for `config('tenancy.rls.tables')` (phase 1: accounts,
   journal_entries, journal_lines, bank_accounts, bank_transactions, categorization_rules, credit_settlements).
3. `down()` disables RLS and drops the policies.

Runtime hook (`Crater\Database\RlsPostgresConnection`, registered by `TenancyServiceProvider` **only when `RLS_ENFORCE=true`**):

* Right after `BEGIN` of the outermost transaction it runs `SELECT set_config('app.company_id', '<int>', true), set_config('app.rls_bypass', 'on|off', true)`.
  `true` = transaction-local (SET LOCAL semantics). pgbouncer in transaction mode may give each transaction a different backend, so a session-level
  `SET` would leak or vanish; a local setting cannot. It uses `PDO::exec` (simple protocol, integer-only interpolation), not a prepared statement
  (prepared statements behind pgbouncer are the suspected cause of P1-5).
* A query that runs **outside** a transaction is wrapped in its own `BEGIN / set_config / query / COMMIT`, so nothing is ever left open (no
  idle-in-transaction sessions, see CLAUDE.md). Cost: three extra round trips per bare query while RLS is enforced. Queries inside a transaction
  (savepoints included) pay nothing.
* Console runs (`artisan`, cron commands) without a tenant bypass (`RLS_CONSOLE_BYPASS`, default true); HTTP system endpoints use `tenant-bypass`.
  Requests with no tenant and no bypass see **no rows** from RLS tables (fail closed).
* Commands: `php artisan rls:apply status|enable|disable [--table=a --table=b] [--dry-run]`. `status` prints per-table state and whether the
  connected role has BYPASSRLS (if yes, nothing is enforced).

Security notes: the settings are not secrets and any code that can run SQL could set them; RLS protects against **application bugs** (a missing
`where company_id`), not against SQL injection or a compromised app role.

### 1.3 Rollout (backup first, Neon TEST branch first)

1. **Backup** (`backup_neon.py` / in-app backup). Never test on production Neon (CLAUDE.md).
2. On the **Neon TEST branch** (unpooled host for DDL): `php artisan migrate --path=database/migrations/2026_12_27_100000_add_rls_company_policies.php`.
   Inert at this point. `php artisan rls:apply status`.
3. **Role prerequisite.** Neon's default owner role is typically in `neon_superuser` (BYPASSRLS) and owns the tables; policies then do nothing.
   Create a least-privilege application role (`NOBYPASSRLS`, DML only, not a superuser) for the app, keep the owner role for migrations/ops
   and cron/backup if they need to see everything. `FORCE ROW LEVEL SECURITY` covers owners but not BYPASSRLS. (Unverified on this Neon project.)
4. Set `RLS_ENFORCE=true` on the **test** deployment, `php artisan rls:apply enable --dry-run`, then `enable`. Run the full suite against the test
   branch (the Postgres Pest job in CI), the cross-tenant matrix (`TenantIsolationMatrixTest`), the E2E suite and a manual login, invoice, PDF,
   bank import, backup and cron pass. Compare query plans of the hot ledger queries (`EXPLAIN ANALYZE`).
5. Roll to production table by table: ledger/banking first (already the default list), watch errors for 24 h, then add tables.
   Add `audit_logs` (phase 1b) only after `AuditService` writes the company-less chain and `verify()` under `TenantContext::bypass`
   (null-company rows are not readable under the policy).
6. **Rollback:** `php artisan rls:apply disable` (instant, per table), or set `RLS_ENFORCE=false` and redeploy (policies stay but are not
   enabled; connection hook off). `migrate:rollback` of this migration drops the policies.
7. After DDL that changes tables, clear stale plans (CLAUDE.md: "cached plan must not change result type").

Known gaps: customer-portal queries (no company header) hit RLS tables with no tenant, so the portal needs a context from the portal slug
before its tables can be enabled; the platform-wide whole-DB backup runs under `tenant-bypass`.

## 2. Granular RBAC

* Abilities are Bouncer abilities named `<action>-<module>`; actions `view, create, edit, delete, approve, export`; modules `accounting`,
  `purchases`, `banking`, `audit-log` (view, export), `privacy` (view, create, edit, approve, export). `config/rbac.php` is the catalogue and the
  role templates; every module ability is also listed in `config/abilities.php`, which feeds the **role editor** (`GET /abilities`), so the editor
  shows them without a UI change (names are API strings, so there are no new locale keys; `python3 scripts/i18n-check.py` reports 0 missing).
  The new abilities appear in the editor's "Common" group because they have no model; no front-end build was run.
* `Crater\Support\Rbac\Rbac::allows($user, $module, $action)`: owner always true (unchanged); others need the ability in the current company scope.
  `Rbac::actionFor($request)` maps the HTTP verb: GET view (`/export` = export), POST create (approval verbs `void, reverse, receive, convert,
  categorize, auto-categorize, match` = approve), PUT/PATCH edit, DELETE delete.
* Controllers: `AccountingController::guard()` (banking controllers declare `module() = 'banking'`), `PurchasesController::guard()`,
  `PrivacyController::guard()` call `Rbac::authorize()` instead of the single owner-only `manage accounting|purchases` gate; the audit export uses gate
  `export audit log`. The legacy gates `manage accounting` / `manage purchases` (used by the TDS/TCS masters) now mean `edit-<module>`.
  **Do not pass arguments to `Gate::authorize()`:** Bouncer's `Gate::before` hook treats the first argument as a model class (found by the HTTP test).
* **Templates** (`roles:seed-templates [company] [--refresh]`, also run for new companies in `Company::setupRoles`): Owner (all), Admin (all module
  abilities except audit export and privacy approve), Accountant (view/create/edit/approve/export on accounting, purchases, banking; no delete, no
  audit log), Viewer (view only), Auditor (view + export, audit log, read-only through `EnsureReadOnlyRole`), Sales (customers, invoices, estimates,
  payments; no finance modules). Existing roles with the same name are never touched; `--refresh` only adds abilities, never revokes.
  The `view-*` wildcard in a template never grants module abilities (only the `modules` list does).
* **Behaviour changes to expect:** (a) non-owner members with a role now get what the role grants; before, only owners could write and only the
  Auditor could read accounting. (b) Banking reads used to be covered by `view-accounting`; (c) the audit CSV export used to be covered by
  `view-audit-log`. For (b) and (c) `RBAC_LEGACY_FALLBACK=true` (default) keeps the old Auditor working; run `roles:seed-templates --refresh`
  per company, then set `RBAC_LEGACY_FALLBACK=false` (otherwise `view-audit-log` also opens the export).
* Deploy steps: backup; `php artisan roles:seed-templates` (adds six roles per company, additive); verify the Roles screen; fallback off later.
* **Marketplace modules (fix).** `inventory` (view, create, edit, approve), `ai-assistant` (view, create; AI settings stay owner-only),
  `gst-compliance` (view, create), `approvals` (view, create, edit, delete = rules), `tally-import` (view, create, edit), `payment-links`
  (view, create, edit) and `public-api` (view, create, edit, delete = keys and webhooks) are now RBAC modules in `config/rbac.php`, listed in
  `config/abilities.php` (role editor) and granted by the templates (Admin: all, public-api view only; Accountant: inventory, gst, approvals
  view, tally, payment links; Viewer: inventory view; Auditor: inventory, gst, approvals view; Sales: inventory view, payment links view/create).
  Controllers call `Rbac::authorize()` (owner always passes; others get 403): Inventory via a constructor middleware, AI `authorizeUse`, GST
  `BaseController::guard`, Approvals rules, Tally/PaymentLinks via `module()`, PublicApi management via `OwnerOnly::owner()` (name kept).
  `legacy_map` keeps `manage inventory`, `use ai assistant` and `edit-accounting` (the former "manage accounting" gate) working while
  `RBAC_LEGACY_FALLBACK=true`; run `roles:seed-templates --refresh` per company, then turn the fallback off. Behaviour change: inventory reads
  and AI use used to be open to every company member and now need `view-inventory` / `view|create-ai-assistant`.
* Not done: `Modules/*/module.json` ability lists still say owner-only (they are descriptive; menus are not injected by default); object-level
  checks (own records only) and approval limits are future work.

## 3. DPDP module `Modules/Privacy` (slug `privacy`)

Module kernel pattern (`docs/modules/05`): `module.json` (provider, migrations path, `export_always: true`, `on_disable: readonly`), routes under
`/api/v1/privacy` with `module:privacy` (402 when not licensed; companies 1 and 2 are grandfathered), RBAC `*-privacy`. **API only, no Vue pages yet.**
Migration `Modules/Privacy/Database/Migrations/2026_12_27_110000_create_privacy_module_tables.php` is additive (4 new tables; nullable columns on
the existing `privacy_requests`) and loads with `php artisan migrate` through `ModuleServiceProvider`. Apply on the unpooled host after a backup.

| Capability | Endpoint(s) | Behaviour |
|---|---|---|
| Consent log | `POST/GET /consents`, `GET /consents/current` | Append-only (a withdrawal is a new line); principal by id or by reference (e-mail/phone for leads); current state = latest line per purpose; notice version recorded. |
| Data-principal requests | `/requests` (+ `start`, `extend`, `reject`, `complete`, `export`) | Types ACCESS, CORRECTION, ERASURE, NOMINEE. Reference `DSR-000123`. **SLA clock:** due = received + `PRIVACY_REQUEST_SLA_DAYS` (default 30, company setting `privacy_request_sla_days` overrides); states on_track / due_soon (<= 5 days) / overdue / closed; one extension (reason, <= 30 days); `?overdue=1`; overview counts. |
| Breach register | `/breaches` (+ `notify-board`, `notify-principals`, `close`) | **Clock starts at `discovered_at` (immutable)**, Board notification due after `PRIVACY_BREACH_NOTIFY_HOURS` (default 72); states on_track / due_soon (<= 12 h) / overdue / notified; late notification is recorded; closing needs the Board notification and a root cause. |
| Cross-border transfers | `/transfers` | Recipient, country, purpose, data categories, safeguard, legal basis; entries are ended, never deleted. |
| Retention | `GET/PUT /retention`, `GET /retention/due` | Per-category months and action (review; anonymise only for inactive customers). The due report is **read-only**: it lists what is past retention (inactive customers, old audit rows, old withdrawn-consent lines). No automatic purge exists yet. |
| Settings | `GET/PUT /settings`, `GET /overview` | Grievance officer, notice version, SLA days. |
| Export | `GET /requests/{id}/export`, `GET /principals/{customer|vendor|user}/export`, ACCESS completion | JSON, tenant-scoped (a foreign id is 404), whitelisted columns (no password hashes, tokens, social ids), at most 1000 rows per section with a `truncated` note (4.5 MB response limit). Audit-logged. Not a ZIP: `dpdp:export` stays the batch tool for whole tenants. |
| Correction | request type CORRECTION | Applies name, email, phone, contact name, company name, website only; tax fields are refused. |
| Erasure | request type ERASURE | Needs `confirm=true`. Customers reuse `CustomerEraser` (new `$record=false` argument so the request keeps one register row); vendors are anonymised the same way; team-member accounts are refused (owner removes them). **Anonymise, not delete:** invoices, payments, ledger lines, GSTIN/PAN and the audit trail stay (statutory retention, ledger and audit immutability). |

Every action writes an audit event (`privacy.consent.grant|withdraw`, `privacy.request.open|start|extend|reject|done`, `privacy.export`,
`privacy.breach.report|update|board|principals|close`, `privacy.transfer.add|edit|end`, `privacy.retention.set`, `privacy.settings`). **Personal
values are never copied into the trail** (ids, types and changed field names only), because the trail is append-only.

Assumptions and legal caveats (counsel to confirm): the 30-day request SLA and the 72 h breach clock are configuration, not statute quotes; DPDP
Act s.8(6) and the Rules govern the actual Board/principal notification content and timing; the role split (customer = Data Fiduciary, TUC Now
Solutions = Processor) per `05`; no consent-capture UI or privacy notice page exists; minors/guardian consent is not modelled.

**Audit trail and personal data (fixed, `fix: audit PII`).** The generic model observers used to store customer/vendor e-mail and phone in
`audit_logs.old_values/new_values`, which an append-only, hash-chained table cannot scrub after erasure. Design chosen: **mask at write time,
keep the chain untouched.** `AuditService::clean()` replaces the value of every attribute whose name is e-mail / phone / mobile
(`/(^|_)(e_?mail|phone|mobile|msisdn)(_|$)/i`, nested keys included) by `[pii:<16 hex>]`, an HMAC-SHA256 of the lower-cased value keyed with an
APP_KEY-derived sub-key (`AuditService::piiToken()`). The hash covers the token, so chain verification is unaffected, nothing personal is in
the chain, and an auditor can still see *that* a value changed or look a known address up by computing its token. Erasure therefore needs no row
edit. Trade-offs: the token is a pseudonym, not anonymous data, for anyone holding APP_KEY (rotating APP_KEY breaks token correlation, not
the chain); rows written **before** this change still hold raw values and cannot be rewritten without breaking their hashes. They are a
documented statutory-retention exception until a redaction-tombstone migration is designed (store `redacted_at` + hash of the original
inside the signed payload, which needs a chain version bump and Postgres trigger change, not done here). Name, address and tax identifiers are
unchanged (names live in `auditable_label`).

**Audit head anchor HMAC.** `audit_log_heads` (one row per chain: last id + hash, added so that deleting the newest rows is detectable) is now
sealed with `hmac = HMAC-SHA256(chain|last_id|last_hash|updated_at)` using an APP_KEY-derived sub-key (`AuditService::headSignature()`);
`moveHead()` writes it on every audit write and `verify()` checks it before comparing the head with the tail (missing or wrong HMAC =
`first_break` "failed its HMAC check"). Someone with only database access can no longer truncate the chain and rewrite the head to match.
Migration `2026_12_29_000000_add_hmac_to_audit_log_heads` adds the nullable column and signs the existing heads (backup first, unpooled
host); until it runs, signing/verification is skipped (the old behaviour). Residual risk: an attacker who also has APP_KEY can re-sign;
deleting the head row of a chain is not flagged (the next write recreates it); a rotated APP_KEY invalidates all head signatures until the next
write of each chain (fix: re-run the migration's signing loop).

## 4. Environment and commands

| Variable / command | Default | Purpose |
|---|---|---|
| `TENANT_SCOPE` | false | Eloquent tenant scope |
| `RLS_ENFORCE` | false | RLS connection hook and enable-on-migrate |
| `RLS_CONSOLE_BYPASS` | true | artisan runs bypass RLS |
| `RBAC_LEGACY_FALLBACK` | true | old Auditor roles keep banking read and audit export |
| `PRIVACY_REQUEST_SLA_DAYS` / `PRIVACY_REQUEST_MAX_EXTENSION_DAYS` | 30 / 30 | request SLA |
| `PRIVACY_BREACH_NOTIFY_HOURS` | 72 | breach clock |
| `php artisan rls:apply status\|enable\|disable` | | per-table RLS switch |
| `php artisan roles:seed-templates [company] [--refresh]` | | role templates |

## 5. Tests

```
php -d memory_limit=1G -d error_reporting=24575 -d display_errors=0 vendor/bin/pest \
  tests/Unit/Generated/TenancyTest.php tests/Unit/Generated/RbacTest.php \
  tests/Feature/Modules/ModuleRbacRoutesTest.php tests/Feature/Modules/PrivacyModuleTest.php
```
sqlite `:memory:` only (`SqliteTestCase`, `PlatformTestCase`). Existing suites touched: the two bundled-module counts (5 -> 6) in
`ModuleKernelTest` and `PlatformInvariantsTest`. The stock `tests/Unit/*Test.php` files that boot through `RefreshDatabase` still fail on sqlite
(plpgsql migration), as documented in `11a`; they are unchanged by this work.

Local setup used: a worktree-local `vendor/` (copied `composer/`, `phpunit/phpunit`, `pestphp/pest`, symlinks for the rest) so `Crater\` resolves to the
worktree; verified with `ReflectionClass`.

## 6. Open items

1. Neon TEST branch run of RLS (section 1.3), application role without BYPASSRLS, portal context, audit_logs phase 1b.
2. Front-end: group the new abilities by module in the role editor, Privacy pages (consent, requests with SLA badges, breach clock, transfers,
   retention), then a `public/build` rebuild with the pinned toolchain.
3. Retention enforcement job (needs the external cron trigger), SLA/breach reminder e-mails, DPO notice page.
4. Audit log: tombstone redaction of rows written before the write-time masking (section 3).
5. Counsel review of clocks, anonymisation scope and the processor/fiduciary split.
