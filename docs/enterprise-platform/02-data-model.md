# 02 - Data model (domain ER summary and table inventory)

Date: 2026-12-25. Source: `database/migrations/` (140 files; 72 `Schema::create` calls (includes Bouncer and loop-created `tds_sections`/`tcs_sections`)), `app/Models/` (59 models), `routes`, static reading only (no database was queried,
so row counts and the applied-migration state are **not** verified here; for production figures see [general-ledger/01-current-state](../general-ledger/01-current-state.md),
which was measured on 2026-12-20). Companion: [01-backend-audit.md](01-backend-audit.md).

Conventions (from [CLAUDE.md](../../CLAUDE.md) and verified in migrations): money is `bigint` minor units (x100) with `base_*` twins in company currency, e.g. invoices
`database/migrations/2017_04_12_090759_create_invoices_table.php:29-33` and `2021_07_16_072458_add_base_columns_into_invoices_table.php`; new modules use signed `bigInteger`
(`...create_general_ledger_tables.php:52-53,74-75`). Tenant key is `company_id` (header `company`); the ids are `unsignedInteger` while newer tables use `bigIncrements` primary keys.
Percent/rate columns are `decimal`; basis points (TDS/TCS) are integers (`...create_tds_tcs_tables.php:26-28`).

---

## 1. Domain map

```
                         +--------------------- PLATFORM / TENANCY ----------------------+
                         | companies 1--* user_company *--1 users 1--1 user_mfa          |
                         | companies 1--* company_settings   settings(global)            |
                         | companies 1--* company_modules    module_licenses(global)     |
                         | Bouncer: roles/abilities/permissions/assigned_roles (scope=company id)
                         +----------------------------------------------------------------+
                                     |
     SALES (core)                    |                     GENERAL LEDGER (module accounting)
  customers 1--* addresses           |             accounts (tree, parent_id) 1--* journal_lines *--1 journal_entries
  customers 1--* customer_contacts   |                   ^                    ^                       (source_type/source_id polymorphic,
  customers 1--* invoices 1--* invoice_items                |                   |                        reverses_entry_id self FK)
                invoices 1--* taxes (invoice or item)       |                   |
  invoices *--1 recurring_invoices                          |         BANKING (module banking)
  customers 1--* estimates 1--* estimate_items              |   bank_accounts *--1 accounts   bank_accounts 1--* bank_transactions
  invoices 1--* payments *--1 payment_methods               |   bank_transactions -> journal_entries, accounts, categorization_rules
  payments 1--0..1 payment_advances 1--* credit_settlements |
  customers 1--* sales_notes (credit/debit) 1--* sales_note_items/_taxes     PURCHASES (module purchases)
  expenses *--1 expense_categories ; expenses 1--* expense_taxes   vendors 1--* vendor_addresses ; vendors 1--* bills 1--* bill_items
  items *--1 units ; media (spatie) polymorphic              bills 1--* bill_taxes ; bills 1--* bill_payments ; vendors 1--* vendor_estimates 1--* _items
                                                              |
     INDIA TAX                    PLATFORM SERVICES           |      COMPLIANCE
  tax_types / taxes (GST split)   idempotency_keys            |   audit_logs (append-only, hash chain)
  tds_sections / tcs_sections     webhook_inbox  cron_leases  |   privacy_requests (DPDP)  email_logs
  customers.gstin/state_code      usage_spool  licence_events |   file_disks (global!)  backups = encrypted files in R2, no table
  items.hsn_sac/gst_rate          personal_access_tokens  password_resets  notifications
```

Posting links are **by convention, not FK**: `journal_entries.source_type/source_id` point at invoices, payments, expenses, bills, bill payments, sales notes, advances
(`...create_general_ledger_tables.php:47-48`, orphan cleanup in `app/Services/Accounting/PostingService.php:415` and `app/Console/Commands/AccountingBackfill*.php`).

---

## 2. Table inventory by domain

Legend: **T** = has `company_id` (tenant column), **FK** = declared foreign key to `companies`, **$** = money columns. "Idx" lists non-PK indexes. Line numbers are the `Schema::create`.

### 2.1 Platform and tenancy
| Table | Created | T | Key columns / notes | Idx / FK |
|---|---|---|---|---|
| `companies` | `2014_10_11_071840_create_companies_table.php:16` | - (is the tenant) | `owner_id` (`2021_07_06_070204...:20`), `slug` nullable, `unique_hash`; GST columns `gstin`, `state_code` (`2026_12_26_100000_add_gst_columns.php:29-30`) | owner FK; **no unique on slug/name-lowercase** |
| `users` | `2014_10_12_000000_create_users_table.php:16` | legacy `company_id` (cascade) | `email` unique (case-sensitive, :19), `role` string (super admin/admin/user), `creator_id` | FKs currency, company, creator |
| `user_company` | `2021_07_01_060700_create_user_company_table.php:16` | yes | membership pivot | idx user, company (`2026_12_20_200000...:68-71`) |
| Bouncer tables | `2021_06_28_105334_create_bouncer_tables.php` | `scope` column = company id | roles, abilities, permissions, assigned_roles | scoped by `ScopeBouncer` (`app/Http/Middleware/ScopeBouncer.php:34-44`) |
| `user_settings` | `2020_09_26_100951...:16` | no (per user) | key/value | idx user+key |
| `user_mfa` | `2026_12_23_000000_create_user_mfa_table.php:19` | no | TOTP secret (encrypted), recovery codes, `last_used_step` | FK user cascade |
| `personal_access_tokens` | `2019_12_14_000001...:16` | no | Sanctum tokens, no expiry by default | - |
| `password_resets`, `notifications` | 2014 / 2017 | no | legacy | - |
| `settings` | `2016_05_13_060834_create_settings_table.php:15` | **no (global)** | install/profile flags, marketplace token (encrypted by `MarketplaceSettings`); value widened to text `2026_12_22_100000...` | writable by tenant owners (audit F3d) |
| `company_settings` | `2019_09_26_145012...:16` | yes | option/value per company (accounting_enabled, gst_numbers, save_pdf_to_disk ...) | idx (company, option) |
| `file_disks` | `2020_09_07_103054_create_file_disks_table.php:16` | **no (global)** | driver, encrypted credentials JSON, `set_as_default` | shared by all tenants (audit F3a) |
| `email_logs` | `2020_11_23_074154_create_email_logs_table.php:16`, token `2021_12_13_093701...:20` | **no** | polymorphic `mailable`, public link token (unique) | company derivable only via mailable |
| `media` | `2019_09_14_120124_create_media_table.php:14` | **no** | spatie polymorphic; path from `CustomPathGenerator` (not tenant aware) | - |
| `currencies`, `countries` | 2014 / 2017 | no | reference data | - |

### 2.2 Module kernel (licensing)
| Table | Created | T | Notes |
|---|---|---|---|
| `module_licenses` | `2026_12_22_000000_create_module_kernel_tables.php:19` | no (installation) | mirror of the verified marketplace token (`slug` unique); source marketplace/grandfathered/manual; `limits`, `company_handles` JSON |
| `company_modules` | `:40` | yes, **no FK** | per-company switch; unique (company_id, slug) |
| `licence_events` | `:56` | nullable, no FK | append-only decision log (not trigger-protected) |
| `usage_spool` | `2026_12_24_100000_create_usage_spool_table.php:15` | no (opaque handle) | metering outbox, unique `event_id` |

### 2.3 Sales (core)
| Table | Created | T | $ columns | Idx / FK |
|---|---|---|---|---|
| `customers` | `2021_06_28_111647_create_customers_table.php:16`; `document_type` `2026_12_20_100000...`; GST `2026_12_26_100000...:32-34`; `anonymised_at` `2026_12_26_120000...:33` | yes | - | company FK; email unique dropped `2021_12_09_065718...`; idx `customers_company_idx` |
| `customer_contacts` | `2026_12_20_300000_create_customer_contacts_table.php:15` | yes | - | FK customer cascade, 2 idx |
| `addresses` | `2019_08_30_072639...:16` | yes | - | FK country, user, company, customer |
| `invoices` | `2017_04_12_090759...:16` (+ `base_*`, `currency_id`, sales-tax, `overdue`, GST `place_of_supply`, `reverse_charge` `2026_12_26_100000...:41-42`) | yes | `sub_total,total,tax,discount_val,due_amount` + `base_*` | idx company+date/paid_status/sequence, customer, `unique_hash` (non-unique), recurring (`2026_12_20_200000...:15-20`) |
| `invoice_items` | `2017_04_12_091015...:16` (+`hsn_sac`) | yes | `price,discount_val,tax,total` + base | idx invoice, company |
| `estimates`, `estimate_items` | `2017_05_05_055609...:16`, `2017_10_02_123501...:16` | yes | same shape | idx company+date/sequence, customer, hash |
| `recurring_invoices` | `2021_07_09_063502...:16` | yes | totals | `next_invoice_at` CAS claim (`SchedulerRunner.php:14-24`) |
| `payments` | `2019_09_03_135234...:16` | yes | `amount, base_amount` | idx company+date, customer, invoice; FK invoice cascade |
| `payment_methods` | `2019_09_02_053155...:17` | yes | - | company FK; also gateway driver |
| `payment_advances` | `2026_12_25_000000_create_sales_notes_advances_expense_taxes.php:142` | yes | `amount, settled_amount` | FK payment cascade |
| `credit_settlements` | `:117` | yes | `amount` | 3 idx; links advance/credit note to invoice |
| `sales_notes`, `sales_note_items`, `sales_note_taxes` | `:22, :74, :98` | yes | `taxable_value, cgst/sgst/igst/cess_amount, total, balance` | 4 idx on header, CDNR-ready |
| `expenses`, `expense_categories`, `expense_taxes` | `2018_11_02_133956...:16`, `2018_11_02_133825...:16`, `...sales_notes_advances_expense_taxes.php:162` | yes | `amount, base_amount`; GST split in `expense_taxes.amount` | idx company+date, customer, category |
| `items`, `units` | `2017_04_11_081227...:16`, `2017_04_11_064308...:17` | yes | `price`; `hsn_sac`, `gst_rate` decimal(5,2) (`2026_12_26_100000...:36-37`) | company FK |
| `taxes`, `tax_types` | `2019_09_21_052548...:16`, `2019_09_21_052540...:16` | yes (FK on tax_types only; `taxes.company_id` FK without cascade) | `taxes.amount, base_amount`; belongs to invoice, estimate, or an item | idx per owner column |
| `custom_fields`, `custom_field_values` | `2020_02_01_063235...:16`, `...063509...:16` | yes | e.g. "GST No" | idx valuable morph |
| `notes` | `2020_10_17_074745...:16` | yes | reusable note templates | idx company |
| `exchange_rate_logs`, `exchange_rate_providers` | 2021 | yes | rate history/providers | company FK |
| `transactions` | `2021_12_04_122255...:16` | yes | **payment-gateway** transactions (Stripe/Razorpay style), not accounting | invoice FK; do not reuse the name |
| `modules` | `2021_12_15_053223_create_modules_table.php:16` | no | legacy Crater module registry | superseded by module kernel |

### 2.4 General ledger (module `accounting`) - [design](../general-ledger/04-design.md)
| Table | Created | $ | Constraints |
|---|---|---|---|
| `accounts` | `2026_12_21_000000_create_general_ledger_tables.php:17` | - | unique (company, code), CHECK `type` in asset/liability/equity/income/expense (:37), self FK `parent_id`, idx (company,type), `is_system` |
| `journal_entries` | `:41` | `total_debit,total_credit` | unique (company, number), CHECK balanced (:64) and status posted/void (:65), self FK `reverses_entry_id`, idx (company, source_type, source_id) **non-unique** (:57), (company,entry_date), (company,status) |
| `journal_lines` | `:69` | `debit,credit` | CHECK non-negative and one-sided (:88), deferred constraint trigger re-sums lines vs header (:91-113), idx entry, (company,account), customer; **no FK to companies**; `customer_id` has no FK |
| `bank_accounts` | `:117` (+ feed columns `2026_12_21_100000_add_bank_feed_columns.php`) | `statement_closing_balance` | FK account, company; `access_token_encrypted`, `cursor` |
| `bank_transactions` | `:141` | `amount` | unique (bank_account, fingerprint) and partial unique (bank_account, external_id) (:158,167), CHECK status (:168), FKs account/entry/rule/company, idx (company,status), (account,date), `raw` jsonb |
| `categorization_rules` | `:172` | - | CHECK match/direction (:190), idx (company,is_active,priority) |

Posting map (see `PostingService.php:10-16`, `PurchasePostingService.php`, `SalesNotePostingService.php`): invoice -> Dr 1200 AR / Cr 4100 sales, tax accounts 2200 CGST / 2210 SGST / 2220 IGST / 2240 other, rounding 4950;
payment -> Dr cash/bank (1110 default, map in `company_settings.accounting_payment_account_map`) / Cr 1200; expense -> Dr category account (5200 parent) / Cr cash/bank, eligible GST to 1300; TDS payable 2230 exists but is not posted to.
Chart of accounts seeded by `ChartOfAccountsSeeder.php`, system roles resolved by `AccountResolver.php:23`.

### 2.5 Purchases (module `purchases`)
Created in `2026_12_21_200000_create_purchases_tables.php`: `vendors` (:18, `opening_balance` bigint), `vendor_addresses` (:44), `bills` (:65; `sub_total,tax,total,due_amount,discount_val`, `base_*`, 4 idx, `vendor_estimate_id`),
`bill_items` (:109), `bill_taxes` (:139), `bill_payments` (:163; `amount,base_amount`, `account_id` paid-from), `vendor_estimates` (:192; `converted_bill_id`), `vendor_estimate_items` (:223).
All carry `company_id` (FK cascade on the headers; child tables rely on the parent FK). Numbering settings per company: `bill_number_format`, `bill_payment_number_format`, `vendor_estimate_number_format` inserted at :251-262.

### 2.6 Compliance, audit, platform services
| Table | Created | Notes |
|---|---|---|
| `audit_logs` | `2026_12_21_100000_create_audit_logs_table.php:22` | `company_id` nullable (no FK by design), `old_values/new_values` jsonb, `changed_fields text[]` (:48), `prev_hash/hash char(64)`, microsecond `created_at`; BEFORE UPDATE/DELETE/TRUNCATE triggers (:51-67); idx (company,created_at), (auditable), user, (company,id) |
| `privacy_requests` | `2026_12_26_120000_create_privacy_requests_table.php:16` | DPDP export/erasure log; FK company cascade |
| `tds_sections`, `tcs_sections` | `2026_12_26_110000_create_tds_tcs_tables.php:21` | rates in basis points, thresholds minor units, unique (company, code, effective_from); seeded from `config/tax_india.php` (figures flagged unverified) |
| `idempotency_keys` | `2026_12_24_000000_create_idempotency_and_webhook_inbox_tables.php:19` | `key_hash` unique, request hash, stored response body, `expires_at` idx; **no FK** |
| `webhook_inbox` | `:39` | unique (provider,event_id) - exactly-once webhooks |
| `cron_leases` | `:54` | TTL lease for the HTTP scheduler |

---

## 3. Tenancy matrix (where `company_id` is missing)

Tables without `company_id` that hold tenant-attributable data: `file_disks`, `email_logs`, `media`, `user_settings`, `user_mfa`, `audit_logs.user_id` rows, `webhook_inbox`.
Tables without a DB-level company FK although they have the column: `journal_lines`, `company_modules`, `licence_events`, `idempotency_keys`, `audit_logs`, `bill_items/bill_taxes` (parent FK only).
There is **no row-level security and no Eloquent global scope**; isolation = controller `whereCompany()` + policies ([audit F2, F4, F12](01-backend-audit.md)).
Cascade risk: `companies -> *` FKs cascade deletes to ledger, audit-independent data (`...create_general_ledger_tables.php:34,60`), while `journal_lines.account_id` is `no action`
so deleting an account used by lines is blocked (`:85`).

## 4. Index review

Present: tenant+date composites for invoices/estimates/payments/expenses and FK indexes (`2026_12_20_200000_add_performance_indexes.php:14-79`, applied idempotently via doctrine at :83-118);
ledger composites (`...general_ledger_tables.php:30-33,56-59,81-83`); audit chain/lookup (`...audit_logs_table.php:42-45`).
Suggested additions: `invoices(company_id, status)` and `(company_id, invoice_number)` (the `Rule::unique` in `app/Http/Requests/InvoicesRequest.php:44` filters by both); make `invoices.unique_hash`,
`estimates.unique_hash`, `payments.unique_hash` unique; `companies.slug` unique; functional unique `lower(users.email)`; unique partial index on live `journal_entries (company_id, source_type, source_id)`
where `source_type <> 'manual'` and `status='posted'`; `email_logs.company_id` (derive and backfill); `bank_transactions (company_id, txn_date)`.

## 5. Money handling review

- Storage: integer minor units everywhere; base currency twin columns on documents; `exchange_rate` stored as decimal and applied with float in a few places
  (`app/Services/Gst/GstSalesReader.php:83`, `app/Services/Accounting/SalesNoteService.php:215-216,353-355`, `CreditSettlementService.php:214-225`). Floats are used only for rate multiplication followed by `round()`.
- Ledger converts with `(int) round((float) ...)` and rejects negative or two-sided lines (`LedgerService.php:176-188`); rounding difference <= tolerance goes to an account (`:216-227`).
- Postgres returns decimals as strings and booleans as `true/false`; the code consistently casts (`(int)`, `=== true` in `AuditService.php:251`); the rule "never compare with `=== 1`" is followed in new code.
- Display rounding for GST JSON (`round($minor/100, 2)` in `Gstr1Service.php:166`, `Gstr3bService.php:198`) is the only float-to-decimal step; amounts in filings should be formatted with fixed 2 decimals.

## 6. Postgres-only constructs (portability and upgrade impact)

Raw SQL/DDL that only runs on Postgres: all `CHECK`/trigger DDL in `...general_ledger_tables.php:37,64,88,91-113,167-168,190` and `...audit_logs_table.php:48-67`; `jsonb`/`text[]` writes and
`pg_try_advisory_xact_lock`/`set_config` in `AuditService.php:214-247`; `~` regex numbering and `cast(substring(...))` in `LedgerService.php:135-136` and `PostingService.php:332-333`;
window functions and `RETURNING` in `BankAccountsController.php:58-65`, `PostingService.php:385`, `ReportService.php:655`; `information_schema` backup in `BackupService.php:183`.
`like_op()` switches `ILIKE`/`LIKE` by driver (`app/Space/helpers.php:202-205`). Consequence: the default `phpunit.xml` (sqlite, lines 23-24) cannot migrate the ledger; use the Postgres service as CI does
(`.github/workflows/ci.yml:77`) and keep tests on the Neon TEST branch per [CLAUDE.md](../../CLAUDE.md).

## 7. Migration hygiene

- 140 files; the first ~120 are upstream Crater (version-bump migrations `update_crater_version_*` do data work). New migrations are mostly idempotent (`Schema::hasTable` guards) but the three kernel tables and `usage_spool` are not.
- Two migrations share a timestamp (`2026_12_21_100000_add_bank_feed_columns.php`, `2026_12_21_100000_create_audit_logs_table.php`); order is alphabetical, harmless today.
- One filename contains a space (`2018_11_02_133825_create_ expense_categories_table.php`).
- Future-dated prefixes (`2026_12_26_*`) are later than "today" (2026-12-25) but sort correctly; keep the unpooled-host rule and the plan-cache reset after DDL ([runbooks/deploy.md](../runbooks/deploy.md)).
- Applied state of `2026_12_22_000000_create_module_kernel_tables` is documented as "NOT applied" ([05-kernel](../modules/05-kernel-implementation.md):3,17,90); verify with `php artisan migrate:status` on the Neon TEST branch before relying on `company_modules`.
- Seeders: `database/seeders/{DatabaseSeeder,DemoSeeder,CurrenciesTableSeeder,CountriesTableSeeder,UsersTableSeeder}.php`; 25 factories under `database/factories/`.
