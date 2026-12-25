# 11b - Core API feature-test report

Scope: HTTP feature tests for the core API in `routes/api.php` + `routes/web.php` (everything outside `Modules/*`; purchases/vendors/bills and `api/v1/modules/*` are left to the module agents).
Written: 2026-12-25. Tests: `tests/Feature/Api/*Test.php` (13 files, 215 tests). Application source, existing tests, phpunit.xml and composer files were not touched.

## How to run

```
# DB guard: every test class asserts config database.default=sqlite and database=:memory: in setUp() and throws otherwise.
php vendor/bin/pest tests/Feature/Api                      # all (~1-2 min)
php vendor/bin/pest tests/Feature/Api/InvoiceApiTest.php   # one file
php vendor/bin/pest --filter test_cross_tenant tests/Feature/Api
```
Never needed: `.env` (phpunit.xml `<server>` forces sqlite `:memory:`; `.env.testing` is APP_ENV=testing). `artisan route:list` requires `APP_ENV=testing` here because the dev `.env` fails to parse (multi-line PUBLIC KEY value) - unrelated to this work.

## Result of the last full run

| | count |
|---|---|
| Tests | 215 |
| Passed | 185 (at final run; a handful flipped skip->pass while other agents merged tenancy fixes during this session) |
| Failed | 0 |
| Skipped | 30 -> each skip is a documented finding (`BUG:` / `SQLITE GAP:` / `SUSPECTED`), see below. Skips auto-turn into passes once the bug is fixed (no test edit needed). |

Per file (tests): Auth 14, ResourceCrudTenant 43 (7 resources x 6 behaviours + 1), Invoice 24, Estimate 15, PaymentExpense 23, UsersRolesCompanies 23, CustomerPortal 9, SettingsAndMisc 18, MiscRoutes 25, AccountingSalesNotes 6, ItemsCustomers 11, RouteIntegrity 3, Smoke 1.

## IMPORTANT: sqlite vs Postgres gaps (not hidden)

1. **The existing test suite cannot boot on sqlite at all.** Migrations `2026_12_21_000000_create_general_ledger_tables` and `2026_12_21_100000_create_audit_logs_table` contain Postgres-only DDL (`CREATE OR REPLACE FUNCTION ... plpgsql`, constraint triggers, partial indexes, `text[]`). `RefreshDatabase` therefore fails in every pre-existing Feature test (`near "OR": syntax error`). To get the new tests running without editing migrations, `tests/Feature/Api/ApiTestCase.php` migrates from a patched temp copy where raw `DB::statement/unprepared` calls in 2026_* migrations go through `PgOnlySql` (runs on pgsql, no-op on sqlite). Consequences: DB-level CHECK/trigger protections (balanced journal, append-only audit log, ledger immutability) are NOT exercised.
2. `AppServiceProvider::boot()` registers the menus only if the `abilities` table exists at boot - never true on a fresh `:memory:` DB, so `GET /bootstrap` would 500 in tests. `ApiTestCase` calls `addMenus()` after migrating.
3. sqlite-only 500s recorded as SQLITE GAP skips: `GET currencies/<built-in function id>/exchange-rate` and `/active-provider` (`whereJsonContains`), `GET audit-logs/verify` (`changed_fields::text`), `POST backups` (BackupService is PostgreSQL-only). Verify these on the Neon TEST branch.
4. Postgres-specific behaviours not reproducible here: case-sensitive `LIKE` (search tests use `like_op()` and pass on sqlite regardless), real booleans/decimal-as-string, advisory locks in audit chain, pgbouncer plans.
5. Mail/Notification are faked for every test (`ApiTestCase::setUp`). A first draft of the customer-portal forgot-password test reached a real SMTP host from `.env.testing` (the 500 was "Failed to authenticate on SMTP server"); that is now impossible. Exchange-rate-provider creation validates the key by outbound HTTP, so providers are seeded by factory instead.

## Findings (bugs) - each is a skipped test that names file:line

Status column reflects the working tree at the final run. HEAD moved to "Merge tenancy isolation fixes / security hardening" while I worked; the first-run results below that now pass are listed as **fixed upstream**.

| # | Finding | Where | Status at final run |
|---|---|---|---|
| 1 | `GET customers/<built-in function id>`, `PUT customers/<built-in function id>`, `GET customers/<built-in function id>/stats` returned another tenant's customer (policy checks ability only) | app/Policies/CustomerPolicy.php:38 | show/update now pass (fixed upstream). `customers/<built-in function id>/stats` re-verify (MiscRoutes). |
| 2 | notes show/update/delete cross-tenant (200) | NotesController / NotePolicy | fixed upstream (tests pass) |
| 3 | `POST items/delete`, `POST customers/delete`, `payments/delete`, `expenses/delete`, `estimates/delete`, `invoices/delete`, `recurring-invoices/delete` deleted other tenants' rows | Item::destroy at ItemsController.php:96, Customer::deleteCustomers, Payment/Expense/Estimate/Invoice delete helpers | items, customers, invoices, expenses, payments, estimates now pass; **recurring-invoices/delete still deletes B's rows (skip)** |
| 4 | `POST estimates/<built-in function id>/convert-to-invoice` converts another tenant's estimate | app/Http/Controllers/V1/Admin/Estimate/ConvertEstimateController.php | open |
| 5 | `POST invoices/<built-in function id>/clone` clones another tenant's invoice | app/Http/Controllers/V1/Admin/Invoice/CloneInvoiceController.php:22 | open |
| 6 | Invoice can be created for another tenant's customer; payment can be recorded on another tenant's invoice (B due 10000 -> 9500) or for B's customer; expense can use B's category; item can carry B's tax type; unknown customer_id is a 500 | InvoicesRequest.php (customer_id no exists/company rule; getInvoicePayload `Customer::find()->currency_id`), PaymentRequest.php, ExpenseRequest.php, Item.php:143-149 | open (5 skips) |
| 7 | Editing an unpaid invoice's total flips it to PARTIALLY_PAID (status computed against the OLD total) | app/Models/Invoice.php:420 (`changeInvoiceStatus($data['due_amount'])` before `update($data)` at :422) | open |
| 8 | Payments accept amount > invoice due (due becomes 0 / negative handling) | PaymentRequest.php / Payment::createPayment | open |
| 9 | Routes registered for controller methods that do not exist -> 500 `BadMethodCallException`:    - GET customers/create, customers/{{id}}/edit, items/create, items/{{id}}/edit, units/create, units/{{id}}/edit, custom-fields/create, custom-fields/{{id}}/edit
   - DELETE customers/{{id}}, items/{{id}}, invoices/{{id}}, estimates/{{id}}, payments/{{id}}, expenses/{{id}}, recurring-invoices/{{id}}, users/{{id}}
   - GET backups/{{id}}, PUT backups/{{id}} | routes/api.php apiResource() | open (`RouteIntegrityTest`) |
| 10 | `CompaniesController@transferOwnership` membership check is inverted: refuses members ("User does not belongs to this company"), accepts outsiders and makes them super admin | app/Http/Controllers/V1/Admin/Company/CompaniesController.php:64 | open - privilege escalation |
| 11 | Creator of a new company gets no abilities in it (`assign('super admin')` under the old Bouncer scope) -> 403 after switching | CompaniesController.php:25 | now passes (fixed upstream); guarded by `test_creator_has_abilities_in_new_company` |
| 12 | Customer-portal routes do not bind `{company}` slug to the authenticated customer's company | api/v1/{company}/customer/* | open |
| 13 | Public link expiry not enforced on data endpoints `GET customer/{invoices,estimates,payments}/{token}` (only `/view/{token}` enforces) | app/Http/Controllers/V1/Customer/InvoicePdfController.php:55 (+Estimate/Payment) | open |
| 14 | `reports/*` PDFs 500 without from_date/to_date (no validation) | Report controllers, e.g. CustomerSalesReportController.php:33 | open |
| 15 | SUSPECTED: reports/* live in routes/web.php with only `auth:sanctum` (no ScopeBouncer), so on a fresh process `ReportPolicy` may 403 even for owners; passes only after any api/v1 call set the scope in the same process | routes/web.php:78, app/Policies/ReportPolicy.php | confirm on deployed instance |
| 16 | `POST mail/config` / `mail/test` with empty/unknown `mail_driver` -> TypeError 500 (rules() returns null) before authorisation | app/Http/Requests/MailEnvironmentRequest.php:24 | open |
| 17 | `GET /mfa/status` 500 for token clients (`$request->session()` with no session store) | app/Http/Controllers/V1/Admin/Security/MfaController.php:23 | open |
| 18 | `broadcasting/auth` always 500 (`api.auth` middleware alias not defined) | app/Providers/BroadcastServiceProvider.php:18 | open (dead feature, low) |
| 19 | `invoices/pdf/{hash}` served to any authenticated user of another tenant who knows the hash | routes/web.php PdfMiddleware | open (capability URL; medium) |
| 20 | `UsersController@index`, `UserPolicy`, `UserRequest companies.*.id` listed/modified users and attached users to companies across tenants | UsersController.php:26, UserPolicy | fixed upstream during session (company-member scope, `companies.*.id` owner check, role-in-scope check) |

Observations (not asserted as bugs): `PUT invoices/{id}` accepts a client-supplied new `invoice_number` (existing numbers are kept only when the client resends the same number); `Invoice::updateInvoice` deliberately renumbers an unsent DRAFT when its customer changes (comment in code) - this is in tension with "existing numbers never change on edit" in CLAUDE.md. Tests assert: same number on edit, number kept after customer document_type flips, BoS tax stripped on create/edit/estimate/recurring, INV-/BOS- share one sequence.

Behaviour changes seen mid-session (tests adjusted): `CompanyMiddleware` now answers 403 for a foreign `company` header (previously silent fallback); `/settings`, `/mail/*`, `/disks`, `/backups` are platform-admin only (`config('platform.admin_emails')`); `update/*` routes are only registered when `UpdatesGuard::inPlaceAllowed()`; `UserRequest` requires the role to exist in the target company.

## Route -> test coverage

"Explicit tests" = test files that name the route; "Guest 401 sweep" = `RouteIntegrityTest::test_every_authenticated_api_route_rejects_guests_with_401` walks every `auth:sanctum` api route (404 from param constraints and 429 from throttle-before-auth are tolerated and covered by explicit tests). Resource routes under units/tax-types/categories/payment-methods/notes/items/customers are driven by a data provider in `ResourceCrudTenantTest` (401, happy CRUD, 422, search case-insensitivity, pagination, 4 cross-tenant behaviours). MFA challenge/disable/recovery routes are covered by the pre-existing `tests/Feature/Security/MfaTest.php`.

| Method | URI | Explicit tests | Guest 401 sweep |
|---|---|---|---|
| GET | `/` | AccountingSalesNotes, Auth, CustomerPortal, Estimate, Invoice, ItemsCustomers, MiscRoutes, PaymentExpense, ResourceCrudTenant, SettingsMisc, SmokeTest.php, UsersRolesCompanies | n/a |
| GET | `admin/{vue?}` | MiscRoutes | n/a |
| GET | `api/cron` | MiscRoutes | n/a |
| GET | `api/ping` | Auth, MiscRoutes | n/a |
| GET | `api/v1/abilities` | UsersRolesCompanies | yes |
| GET | `api/v1/accounting/accounts` | - | yes |
| POST | `api/v1/accounting/accounts` | - | yes |
| GET | `api/v1/accounting/accounts/tree` | - | yes |
| GET | `api/v1/accounting/accounts/{account}` | - | yes |
| PUT | `api/v1/accounting/accounts/{account}` | - | yes |
| DELETE | `api/v1/accounting/accounts/{account}` | - | yes |
| GET | `api/v1/accounting/bank-accounts` | - | yes |
| POST | `api/v1/accounting/bank-accounts` | - | yes |
| GET | `api/v1/accounting/bank-accounts/summary` | - | yes |
| GET | `api/v1/accounting/bank-accounts/{bank_account}` | - | yes |
| PUT | `api/v1/accounting/bank-accounts/{bank_account}` | - | yes |
| DELETE | `api/v1/accounting/bank-accounts/{bank_account}` | - | yes |
| POST | `api/v1/accounting/bank-accounts/{bank_account}/import` | - | yes |
| POST | `api/v1/accounting/bank-accounts/{bank_account}/import/preview` | - | yes |
| GET | `api/v1/accounting/bank-accounts/{bank_account}/reconciliation` | - | yes |
| GET | `api/v1/accounting/bank-transactions` | - | yes |
| POST | `api/v1/accounting/bank-transactions/auto-categorize` | - | yes |
| GET | `api/v1/accounting/bank-transactions/{bank_transaction}` | - | yes |
| POST | `api/v1/accounting/bank-transactions/{bank_transaction}/categorize` | - | yes |
| POST | `api/v1/accounting/bank-transactions/{bank_transaction}/ignore` | - | yes |
| POST | `api/v1/accounting/bank-transactions/{bank_transaction}/match` | - | yes |
| POST | `api/v1/accounting/bank-transactions/{bank_transaction}/undo` | - | yes |
| GET | `api/v1/accounting/credit-settlements` | AccountingSalesNotes | yes |
| POST | `api/v1/accounting/credit-settlements` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/credit-settlements/open` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/credit-settlements/reconciliation` | AccountingSalesNotes | yes |
| DELETE | `api/v1/accounting/credit-settlements/{credit_settlement}` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/expenses/{expense}/gst` | - | yes |
| PUT | `api/v1/accounting/expenses/{expense}/gst` | - | yes |
| GET | `api/v1/accounting/journal-entries` | - | yes |
| POST | `api/v1/accounting/journal-entries` | - | yes |
| GET | `api/v1/accounting/journal-entries/{journal_entry}` | - | yes |
| POST | `api/v1/accounting/journal-entries/{journal_entry}/reverse` | - | yes |
| POST | `api/v1/accounting/journal-entries/{journal_entry}/void` | - | yes |
| POST | `api/v1/accounting/plaid/exchange` | - | yes |
| POST | `api/v1/accounting/plaid/link-token` | - | yes |
| POST | `api/v1/accounting/plaid/sync` | - | yes |
| POST | `api/v1/accounting/plaid/webhook` | - | n/a |
| GET | `api/v1/accounting/reports/ap-aging` | - | yes |
| GET | `api/v1/accounting/reports/{report}` | - | yes |
| GET | `api/v1/accounting/rules` | - | yes |
| POST | `api/v1/accounting/rules` | - | yes |
| GET | `api/v1/accounting/rules/{rule}` | - | yes |
| PUT | `api/v1/accounting/rules/{rule}` | - | yes |
| DELETE | `api/v1/accounting/rules/{rule}` | - | yes |
| GET | `api/v1/accounting/sales-notes` | AccountingSalesNotes | yes |
| POST | `api/v1/accounting/sales-notes` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/sales-notes/cdnr` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/sales-notes/next-number` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/sales-notes/{sales_note}` | AccountingSalesNotes | yes |
| PUT | `api/v1/accounting/sales-notes/{sales_note}` | AccountingSalesNotes | yes |
| DELETE | `api/v1/accounting/sales-notes/{sales_note}` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/sales-notes/{sales_note}/pdf` | AccountingSalesNotes | yes |
| GET | `api/v1/accounting/transaction-categories` | - | yes |
| POST | `api/v1/accounting/transaction-categories` | - | yes |
| PUT | `api/v1/accounting/transaction-categories/{transaction_category}` | - | yes |
| DELETE | `api/v1/accounting/transaction-categories/{transaction_category}` | - | yes |
| GET | `api/v1/app/version` | Auth | n/a |
| GET | `api/v1/audit-logs` | MiscRoutes | yes |
| GET | `api/v1/audit-logs/export` | MiscRoutes | yes |
| GET | `api/v1/audit-logs/for/{type}/{id}` | MiscRoutes | yes |
| GET | `api/v1/audit-logs/verify` | MiscRoutes | yes |
| GET | `api/v1/audit-logs/{id}` | MiscRoutes | yes |
| GET | `api/v1/auth/check` | Auth | yes |
| POST | `api/v1/auth/login` | Auth | n/a |
| POST | `api/v1/auth/logout` | Auth | yes |
| POST | `api/v1/auth/password/email` | Auth | n/a |
| POST | `api/v1/auth/reset/password` | Auth | n/a |
| GET | `api/v1/backups` | MiscRoutes, SettingsMisc, UsersRolesCompanies | yes |
| POST | `api/v1/backups` | MiscRoutes, SettingsMisc, UsersRolesCompanies | yes |
| GET | `api/v1/backups/{backup}` | MiscRoutes | yes |
| PUT | `api/v1/backups/{backup}` | MiscRoutes | yes |
| DELETE | `api/v1/backups/{backup}` | MiscRoutes | yes |
| GET | `api/v1/bootstrap` | SettingsMisc | yes |
| GET | `api/v1/categories` | PaymentExpense, ResourceCrudTenant, UsersRolesCompanies | yes |
| POST | `api/v1/categories` | PaymentExpense, ResourceCrudTenant, UsersRolesCompanies | yes |
| GET | `api/v1/categories/{category}` | ResourceCrudTenant | yes |
| PUT | `api/v1/categories/{category}` | ResourceCrudTenant | yes |
| DELETE | `api/v1/categories/{category}` | ResourceCrudTenant | yes |
| GET | `api/v1/check/update` | MiscRoutes | yes |
| POST | `api/v1/companies` | UsersRolesCompanies | yes |
| GET | `api/v1/companies` | UsersRolesCompanies | yes |
| POST | `api/v1/companies/delete` | UsersRolesCompanies | yes |
| PUT | `api/v1/company` | SettingsMisc, UsersRolesCompanies | yes |
| GET | `api/v1/company/has-transactions` | SettingsMisc | yes |
| GET | `api/v1/company/mail/config` | SettingsMisc | yes |
| GET | `api/v1/company/settings` | SettingsMisc, UsersRolesCompanies | yes |
| POST | `api/v1/company/settings` | SettingsMisc, UsersRolesCompanies | yes |
| POST | `api/v1/company/upload-logo` | - | yes |
| GET | `api/v1/config` | SettingsMisc | yes |
| GET | `api/v1/countries` | Auth, SettingsMisc | n/a |
| POST | `api/v1/csp-report` | Auth | n/a |
| GET | `api/v1/currencies` | MiscRoutes, SettingsMisc | yes |
| POST | `api/v1/currencies/bulk-update-exchange-rate` | MiscRoutes | yes |
| GET | `api/v1/currencies/used` | SettingsMisc | yes |
| GET | `api/v1/currencies/{currency}/active-provider` | MiscRoutes | yes |
| GET | `api/v1/currencies/{currency}/exchange-rate` | MiscRoutes | yes |
| GET | `api/v1/current-company` | UsersRolesCompanies | yes |
| GET | `api/v1/custom-fields` | SettingsMisc | yes |
| POST | `api/v1/custom-fields` | SettingsMisc | yes |
| GET | `api/v1/custom-fields/create` | - | yes |
| GET | `api/v1/custom-fields/{custom_field}` | SettingsMisc | yes |
| PUT | `api/v1/custom-fields/{custom_field}` | SettingsMisc | yes |
| DELETE | `api/v1/custom-fields/{custom_field}` | SettingsMisc | yes |
| GET | `api/v1/custom-fields/{custom_field}/edit` | - | yes |
| GET | `api/v1/customers` | Invoice, ItemsCustomers, MiscRoutes, ResourceCrudTenant, UsersRolesCompanies | yes |
| POST | `api/v1/customers` | Invoice, ItemsCustomers, MiscRoutes, ResourceCrudTenant, UsersRolesCompanies | yes |
| GET | `api/v1/customers/create` | ResourceCrudTenant | yes |
| POST | `api/v1/customers/delete` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/customers/{customer}` | Invoice, ItemsCustomers, MiscRoutes, ResourceCrudTenant | yes |
| PUT | `api/v1/customers/{customer}` | Invoice, ItemsCustomers, MiscRoutes, ResourceCrudTenant | yes |
| DELETE | `api/v1/customers/{customer}` | Invoice, ItemsCustomers, MiscRoutes, ResourceCrudTenant | yes |
| GET | `api/v1/customers/{customer}/edit` | ResourceCrudTenant | yes |
| GET | `api/v1/customers/{customer}/stats` | MiscRoutes, ResourceCrudTenant | yes |
| GET | `api/v1/dashboard` | MiscRoutes, UsersRolesCompanies | yes |
| GET | `api/v1/date/formats` | SettingsMisc | yes |
| GET | `api/v1/disk/drivers` | MiscRoutes | yes |
| GET | `api/v1/disks` | MiscRoutes, SettingsMisc | yes |
| POST | `api/v1/disks` | MiscRoutes, SettingsMisc | yes |
| GET | `api/v1/disks/{disk}` | MiscRoutes | yes |
| PUT | `api/v1/disks/{disk}` | MiscRoutes | yes |
| DELETE | `api/v1/disks/{disk}` | MiscRoutes | yes |
| GET | `api/v1/download-backup` | MiscRoutes | yes |
| GET | `api/v1/estimates` | Estimate | yes |
| POST | `api/v1/estimates` | Estimate | yes |
| POST | `api/v1/estimates/delete` | Estimate | yes |
| GET | `api/v1/estimates/templates` | Estimate | yes |
| GET | `api/v1/estimates/{estimate}` | Estimate | yes |
| PUT | `api/v1/estimates/{estimate}` | Estimate | yes |
| DELETE | `api/v1/estimates/{estimate}` | Estimate | yes |
| POST | `api/v1/estimates/{estimate}/convert-to-invoice` | Estimate | yes |
| POST | `api/v1/estimates/{estimate}/send` | Estimate | yes |
| GET | `api/v1/estimates/{estimate}/send/preview` | Estimate | yes |
| POST | `api/v1/estimates/{estimate}/status` | Estimate | yes |
| GET | `api/v1/exchange-rate-providers` | MiscRoutes | yes |
| POST | `api/v1/exchange-rate-providers` | MiscRoutes | yes |
| GET | `api/v1/exchange-rate-providers/{exchange_rate_provider}` | MiscRoutes | yes |
| PUT | `api/v1/exchange-rate-providers/{exchange_rate_provider}` | MiscRoutes | yes |
| DELETE | `api/v1/exchange-rate-providers/{exchange_rate_provider}` | MiscRoutes | yes |
| GET | `api/v1/expenses` | PaymentExpense | yes |
| POST | `api/v1/expenses` | PaymentExpense | yes |
| POST | `api/v1/expenses/delete` | PaymentExpense | yes |
| GET | `api/v1/expenses/{expense}` | PaymentExpense | yes |
| PUT | `api/v1/expenses/{expense}` | PaymentExpense | yes |
| DELETE | `api/v1/expenses/{expense}` | PaymentExpense | yes |
| GET | `api/v1/expenses/{expense}/show/receipt` | PaymentExpense | yes |
| POST | `api/v1/expenses/{expense}/upload/receipts` | PaymentExpense | yes |
| GET | `api/v1/gst/reports/{report}` | MiscRoutes | yes |
| GET | `api/v1/gst/states` | MiscRoutes | yes |
| POST | `api/v1/gst/tax-suggestion` | MiscRoutes | yes |
| GET | `api/v1/gst/validate-gstin` | MiscRoutes | yes |
| POST | `api/v1/installation/database/config` | MiscRoutes | n/a |
| GET | `api/v1/installation/database/config` | MiscRoutes | n/a |
| POST | `api/v1/installation/finish` | MiscRoutes | n/a |
| POST | `api/v1/installation/login` | MiscRoutes | n/a |
| GET | `api/v1/installation/permissions` | MiscRoutes | n/a |
| GET | `api/v1/installation/requirements` | MiscRoutes | n/a |
| PUT | `api/v1/installation/set-domain` | MiscRoutes | n/a |
| GET | `api/v1/installation/wizard-step` | MiscRoutes | n/a |
| POST | `api/v1/installation/wizard-step` | MiscRoutes | n/a |
| GET | `api/v1/invoices` | AccountingSalesNotes, Invoice, ItemsCustomers, MiscRoutes, PaymentExpense, SettingsMisc, UsersRolesCompanies | yes |
| POST | `api/v1/invoices` | AccountingSalesNotes, Invoice, ItemsCustomers, MiscRoutes, PaymentExpense, SettingsMisc, UsersRolesCompanies | yes |
| POST | `api/v1/invoices/delete` | Invoice | yes |
| GET | `api/v1/invoices/templates` | Invoice | yes |
| GET | `api/v1/invoices/{invoice}` | Invoice, PaymentExpense | yes |
| PUT | `api/v1/invoices/{invoice}` | Invoice, PaymentExpense | yes |
| DELETE | `api/v1/invoices/{invoice}` | Invoice, PaymentExpense | yes |
| POST | `api/v1/invoices/{invoice}/clone` | Invoice | yes |
| POST | `api/v1/invoices/{invoice}/send` | Invoice | yes |
| GET | `api/v1/invoices/{invoice}/send/preview` | Invoice | yes |
| POST | `api/v1/invoices/{invoice}/status` | Invoice, PaymentExpense | yes |
| GET | `api/v1/items` | ItemsCustomers, ResourceCrudTenant | yes |
| POST | `api/v1/items` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/items/create` | ResourceCrudTenant | yes |
| POST | `api/v1/items/delete` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/items/{item}` | ItemsCustomers, ResourceCrudTenant | yes |
| PUT | `api/v1/items/{item}` | ItemsCustomers, ResourceCrudTenant | yes |
| DELETE | `api/v1/items/{item}` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/items/{item}/edit` | ResourceCrudTenant | yes |
| GET | `api/v1/mail/config` | SettingsMisc | yes |
| POST | `api/v1/mail/config` | SettingsMisc | yes |
| GET | `api/v1/mail/drivers` | SettingsMisc | yes |
| POST | `api/v1/mail/test` | SettingsMisc | yes |
| GET | `api/v1/me` | SmokeTest.php, UsersRolesCompanies | yes |
| PUT | `api/v1/me` | SmokeTest.php, UsersRolesCompanies | yes |
| GET | `api/v1/me/settings` | UsersRolesCompanies | yes |
| PUT | `api/v1/me/settings` | UsersRolesCompanies | yes |
| POST | `api/v1/me/upload-avatar` | - | yes |
| POST | `api/v1/mfa/challenge` | Auth | yes |
| POST | `api/v1/mfa/confirm` | Auth | yes |
| POST | `api/v1/mfa/disable` | Auth | yes |
| POST | `api/v1/mfa/enroll` | Auth | yes |
| POST | `api/v1/mfa/recovery-codes` | Auth | yes |
| GET | `api/v1/mfa/status` | Auth | yes |
| GET | `api/v1/next-number` | Invoice | yes |
| GET | `api/v1/notes` | ResourceCrudTenant | yes |
| POST | `api/v1/notes` | ResourceCrudTenant | yes |
| GET | `api/v1/notes/{note}` | ResourceCrudTenant | yes |
| PUT | `api/v1/notes/{note}` | ResourceCrudTenant | yes |
| DELETE | `api/v1/notes/{note}` | ResourceCrudTenant | yes |
| GET | `api/v1/number-placeholders` | SettingsMisc | yes |
| GET | `api/v1/payment-methods` | ResourceCrudTenant | yes |
| POST | `api/v1/payment-methods` | ResourceCrudTenant | yes |
| GET | `api/v1/payment-methods/{payment_method}` | ResourceCrudTenant | yes |
| PUT | `api/v1/payment-methods/{payment_method}` | ResourceCrudTenant | yes |
| DELETE | `api/v1/payment-methods/{payment_method}` | ResourceCrudTenant | yes |
| GET | `api/v1/payments` | PaymentExpense | yes |
| POST | `api/v1/payments` | PaymentExpense | yes |
| POST | `api/v1/payments/delete` | PaymentExpense | yes |
| GET | `api/v1/payments/{payment}` | PaymentExpense | yes |
| PUT | `api/v1/payments/{payment}` | PaymentExpense | yes |
| DELETE | `api/v1/payments/{payment}` | PaymentExpense | yes |
| POST | `api/v1/payments/{payment}/send` | PaymentExpense | yes |
| GET | `api/v1/payments/{payment}/send/preview` | PaymentExpense | yes |
| GET | `api/v1/recurring-invoice-frequency` | SettingsMisc | yes |
| GET | `api/v1/recurring-invoices` | SettingsMisc | yes |
| POST | `api/v1/recurring-invoices` | SettingsMisc | yes |
| POST | `api/v1/recurring-invoices/delete` | SettingsMisc | yes |
| GET | `api/v1/recurring-invoices/{recurring_invoice}` | SettingsMisc | yes |
| PUT | `api/v1/recurring-invoices/{recurring_invoice}` | SettingsMisc | yes |
| DELETE | `api/v1/recurring-invoices/{recurring_invoice}` | SettingsMisc | yes |
| GET | `api/v1/roles` | UsersRolesCompanies | yes |
| POST | `api/v1/roles` | UsersRolesCompanies | yes |
| GET | `api/v1/roles/{role}` | UsersRolesCompanies | yes |
| PUT | `api/v1/roles/{role}` | UsersRolesCompanies | yes |
| DELETE | `api/v1/roles/{role}` | UsersRolesCompanies | yes |
| GET | `api/v1/search` | MiscRoutes, UsersRolesCompanies | yes |
| GET | `api/v1/search/user` | UsersRolesCompanies | yes |
| GET | `api/v1/settings` | SettingsMisc | yes |
| POST | `api/v1/settings` | SettingsMisc | yes |
| GET | `api/v1/supported-currencies` | SettingsMisc | yes |
| GET | `api/v1/tally/export` | MiscRoutes | yes |
| GET | `api/v1/tax-types` | ItemsCustomers, ResourceCrudTenant | yes |
| POST | `api/v1/tax-types` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/tax-types/{tax_type}` | ResourceCrudTenant | yes |
| PUT | `api/v1/tax-types/{tax_type}` | ResourceCrudTenant | yes |
| DELETE | `api/v1/tax-types/{tax_type}` | ResourceCrudTenant | yes |
| POST | `api/v1/tax/sections/seed` | MiscRoutes | yes |
| GET | `api/v1/tax/sections/{kind}` | MiscRoutes | yes |
| POST | `api/v1/tax/sections/{kind}/calculate` | MiscRoutes | yes |
| PUT | `api/v1/tax/sections/{kind}/{id}` | MiscRoutes | yes |
| GET | `api/v1/timezones` | SettingsMisc | yes |
| POST | `api/v1/transfer/ownership/{user}` | UsersRolesCompanies | yes |
| GET | `api/v1/units` | ItemsCustomers, ResourceCrudTenant | yes |
| POST | `api/v1/units` | ItemsCustomers, ResourceCrudTenant | yes |
| GET | `api/v1/units/create` | ResourceCrudTenant | yes |
| GET | `api/v1/units/{unit}` | ResourceCrudTenant | yes |
| PUT | `api/v1/units/{unit}` | ResourceCrudTenant | yes |
| DELETE | `api/v1/units/{unit}` | ResourceCrudTenant | yes |
| GET | `api/v1/units/{unit}/edit` | ResourceCrudTenant | yes |
| POST | `api/v1/update/copy` | MiscRoutes | yes |
| POST | `api/v1/update/delete` | MiscRoutes | yes |
| POST | `api/v1/update/download` | MiscRoutes | yes |
| POST | `api/v1/update/finish` | MiscRoutes | yes |
| POST | `api/v1/update/migrate` | MiscRoutes | yes |
| POST | `api/v1/update/unzip` | MiscRoutes | yes |
| GET | `api/v1/used-currencies` | SettingsMisc | yes |
| GET | `api/v1/users` | UsersRolesCompanies | yes |
| POST | `api/v1/users` | UsersRolesCompanies | yes |
| POST | `api/v1/users/delete` | UsersRolesCompanies | yes |
| GET | `api/v1/users/{user}` | UsersRolesCompanies | yes |
| PUT | `api/v1/users/{user}` | UsersRolesCompanies | yes |
| DELETE | `api/v1/users/{user}` | UsersRolesCompanies | yes |
| POST | `api/v1/{company}/customer/auth/password/email` | CustomerPortal | n/a |
| POST | `api/v1/{company}/customer/auth/reset/password` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/bootstrap` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/countries` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/dashboard` | CustomerPortal | n/a |
| POST | `api/v1/{company}/customer/estimate/{estimate}/status` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/estimates` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/estimates/{id}` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/expenses` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/expenses/{id}` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/invoices` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/invoices/{id}` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/me` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/payment-method` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/payments` | CustomerPortal | n/a |
| GET | `api/v1/{company}/customer/payments/{id}` | CustomerPortal | n/a |
| POST | `api/v1/{company}/customer/profile` | CustomerPortal | n/a |
| POST | `auth/logout` | Auth, MiscRoutes | n/a |
| GET|POST|HEAD | `broadcasting/auth` | MiscRoutes | n/a |
| GET | `customer/estimates/view/{email_log}` | MiscRoutes | n/a |
| GET | `customer/estimates/{email_log}` | MiscRoutes | n/a |
| GET | `customer/invoices/view/{email_log}` | MiscRoutes | n/a |
| GET | `customer/invoices/{email_log}` | CustomerPortal, MiscRoutes | n/a |
| GET | `customer/payments/view/{email_log}` | MiscRoutes | n/a |
| GET | `customer/payments/{email_log}` | MiscRoutes | n/a |
| GET | `estimates/pdf/{estimate}` | MiscRoutes | n/a |
| GET | `forgot-password` | MiscRoutes | n/a |
| GET | `installation` | MiscRoutes | n/a |
| GET|POST|HEAD | `internal/cron/run` | MiscRoutes | n/a |
| GET | `invoices/pdf/{invoice}` | Invoice, MiscRoutes | n/a |
| POST | `login` | Auth, CustomerPortal, Invoice, ItemsCustomers, MiscRoutes | n/a |
| GET | `login` | Auth, CustomerPortal, Invoice, ItemsCustomers, MiscRoutes | n/a |
| GET | `payments/pdf/{payment}` | MiscRoutes | n/a |
| GET | `reports/expenses/{expense}/download-receipt` | - | yes |
| GET | `reports/expenses/{expense}/receipt` | - | yes |
| GET | `reports/expenses/{hash}` | MiscRoutes | yes |
| GET | `reports/profit-loss/{hash}` | MiscRoutes | yes |
| GET | `reports/sales/customers/{hash}` | MiscRoutes | yes |
| GET | `reports/sales/items/{hash}` | MiscRoutes | yes |
| GET | `reports/tax-summary/{hash}` | MiscRoutes | yes |
| GET | `reset-password/{token}` | MiscRoutes | n/a |
| GET | `sanctum/csrf-cookie` | MiscRoutes | n/a |
| GET | `storage/{path}` | MiscRoutes | n/a |
| POST | `{company}/customer/login` | CustomerPortal, ItemsCustomers | n/a |
| POST | `{company}/customer/logout` | CustomerPortal | n/a |
| GET | `{company}/customer/{vue?}` | CustomerPortal, ItemsCustomers | n/a |

## Uncovered / thinly covered routes (honest list)

Core routes with no explicit functional test (only the guest-401 sweep): 8
- GET `api/v1/accounting/expenses/{expense}/gst`
- PUT `api/v1/accounting/expenses/{expense}/gst`
- POST `api/v1/company/upload-logo`
- GET `api/v1/custom-fields/create`
- GET `api/v1/custom-fields/{custom_field}/edit`
- POST `api/v1/me/upload-avatar`
- GET `reports/expenses/{expense}/download-receipt`
- GET `reports/expenses/{expense}/receipt`

Accounting-module routes outside sales-notes/credit-settlements (general ledger, journal entries, bank accounts/transactions/rules, Plaid, accounting reports): 42 routes, guest-401 sweep only. They post to the ledger whose integrity relies on Postgres triggers, so meaningful tests belong on the Neon TEST branch.

Not exercised at all: file uploads (`company/upload-logo`, `me/upload-avatar`, expense receipts; need R2/GD/size-limit scenarios), actual SMTP/PDF mail attachment content, `internal/cron/run` with a valid token, the installer write paths (`installation/finish|database/config` write `.env`/storage; only the closed-once-installed redirect is tested), Plaid, exchange-rate provider create (outbound HTTP).
