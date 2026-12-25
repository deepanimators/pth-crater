# 11a - Generated unit test report

Scope: `tests/Unit/Generated/*` and `tests/Support/SqliteTestCase.php` (new files only; no app source, phpunit.xml or existing tests touched).

## Commands
```
php -d error_reporting=24575 -d display_errors=0 vendor/bin/phpunit tests/Unit/Generated
```
(The PHP 8.4 CLI emits vendor deprecations that Whoops turns into failures; the `-d error_reporting` flag hides them.)
Result: **81 tests, 319 assertions, 0 failures, 1 skipped (known bug)**.

## Safety
`SqliteTestCase::setUp()` throws unless `database.default=sqlite` and database is `:memory:` (phpunit.xml forces it). `DbSafetyTest` asserts the same. No `.env` value is read or printed; the production Neon DB is never contacted.

## Environment findings (important)
1. **The stock harness cannot run on sqlite.** `tests/Pest.php` applies `RefreshDatabase`, which runs `migrate:fresh`; `database/migrations/2026_12_21_000000_create_general_ledger_tables.php:91` (`CREATE OR REPLACE FUNCTION ... plpgsql`) and `2026_12_21_100000_create_audit_logs_table.php` are Postgres-only and throw on sqlite. All existing Pest tests in tests/Unit and tests/Feature that boot the app fail in setUp (7 of 7 sampled). Not fixed (out of scope).
2. Workaround: `tests/Support/SqliteTestCase` (plain PHPUnit class, so Pest's `uses()` does not apply) runs every migration file individually and tolerates failures. Four migrations fail on sqlite: general_ledger_tables, add_bank_feed_columns, audit_logs_table, sales_notes_advances_expense_taxes (`NOW()` in a data copy; its `Schema::create` calls run before the failure, so `sales_notes` exists). **Ledger tables (accounts, journal_*, bank_*, audit_logs) are absent -> LedgerService, PostingService, BankImport/Matching/Reconciliation, ReportService, AuditService/Observers cannot be unit tested on sqlite.**
3. `PRAGMA foreign_keys=OFF` is set after migrating, so rows can be inserted without full parent graphs. FK/cascade behaviour is therefore not tested.
4. Existing factories assume seeded `User::find(1)`; tests use `SqliteTestCase::row()` (auto-fills NOT NULL columns) instead.

## Postgres vs sqlite gaps (not hidden)
- `like_op()` returns `LIKE` on sqlite; the `ILIKE` branch is untested (and sqlite LIKE is case-insensitive for ASCII, so "case-insensitive search" assertions prove less than on Postgres).
- No `FOR UPDATE`, jsonb, advisory locks, plpgsql triggers, DB CHECK constraints (journal debit/credit) tested.
- Booleans/decimals come back as native types on sqlite; string-coercion of Postgres values is tested only through `setRawAttributes` on model casts.

## Coverage map (source -> test)
| Source | Test |
|---|---|
| app/Support/{Recipients,RequestMemo,BillOfSupply,EagerLoads}.php | SupportTest.php |
| app/Rules/{EmailList,EmailListOptional,GstinRule,StrongPassword,Base64Mime,RelationNotExist}.php | RulesTest.php |
| app/Space/helpers.php (like_op, clean_slug, respondJson, pdf_logo_attrs, format_money_pdf, getCustomFieldValueKey, get_page_title), app/Space/DateFormatter.php, app/Generators/* | HelpersTest.php |
| app/Services/SerialNumberFormatter.php (INV/BOS numbering, tenant scoping, no renumber on edit) | ServicesNumberingAndTaxTest.php |
| app/Services/Purchases/{PurchaseNumbers,BillCalculator}.php | ServicesNumberingAndTaxTest.php |
| app/Services/Tax/TaxDeductionService.php | ServicesNumberingAndTaxTest.php |
| app/Support/Security/Totp.php (RFC 6238 vectors), app/Support/Cron/CronLease.php, SchedulerRunner overdue/expired/housekeeping, Console CheckInvoiceStatus / CheckEstimateStatus | SecurityCronTest.php |
| Models Invoice, Estimate, Bill, SalesNote, Account, Tax, Customer (constants, casts, accessors, scopes, boot hook) | ModelsTest.php |
| Policies OwnerPolicy, ModulesPolicy, InvoicePolicy; Events; Jobs (3 PDF jobs); updates Listener base; Mail TestMail; both reset-password Notifications | PoliciesAndEventsTest.php |
| DB guard / migration gap | DbSafetyTest.php |

Already covered elsewhere (not duplicated): GST (tests/Unit/Gst), module kernel (tests/Unit/Modules), ReleaseService, basic model tests (tests/Unit/*Test.php, which cannot currently boot on sqlite).

## Bugs / quirks found
- **BUG** app/Models/Invoice.php:262-263 - `scopeApplyFilters` calls `wherePaidStatus($filters->get('status'))` for the `paid_status` filter; it should pass `paid_status`. Test `ModelsTest::test_invoice_paid_status_filter_uses_paid_status_value` (@group bug) is skipped with this explanation and auto-passes once fixed.
- Quirk app/Space/helpers.php:41 `get_page_title()` returns `null` (docblock says string) when `database_created` is missing.
- Quirk app/Support/Recipients.php `parse()` keeps the LAST spelling of case-insensitive duplicates.

## Gaps left (not covered)
Accounting services (all), Audit services/observers, BackupService, TallyExporter, CustomerEraser/TenantExporter, PlaidClient/Parsers, remaining Purchases services (Bill/Vendor/VendorEstimate), Gst services beyond existing tests, ModuleInstaller/Updater/SiteApi/EnvironmentManager (Space), mail classes other than TestMail (SendInvoiceMail etc. need EmailLog + PDF), most remaining Console commands (Accounting backfill, Dpdp*, Tally, Modules*, UpdateCommand, ResetApp), the 19 other Policies (same Bouncer pattern as InvoicePolicy), Traits (GeneratesPdf, ExchangeRateProviders, HasCustomFields, GeneratesMenu), Models other than listed (User, Company, Payment, Expense, Item, Vendor, JournalEntry, etc.), version listeners v1-v3.
