# Embedded General Ledger — shared contract (all agents must follow)

Status: nothing of the below exists yet in the repo or Neon (verified: no ledger/accounts/journal/bank tables;
`transactions` is the payment-gateway table and is unrelated). Stack: Laravel 8, Postgres 18 (Neon, UNPOOLED host for DDL),
Vue 3 + Vite frontend (committed build in public/build), multi-tenant by `company_id` (header `company`), money stored in
minor units (x100, bigint) like the rest of Crater. Namespace `Crater\`.

## Tables (all have company_id, created_at, updated_at)
accounts: id, company_id, parent_id null FK accounts, code varchar(20), name, type enum-string
  (asset|liability|equity|income|expense), subtype string null (cash,bank,accounts_receivable,other_current_asset,fixed_asset,
  accounts_payable,tax_payable,other_current_liability,equity,retained_earnings,sales,other_income,cost_of_goods,operating_expense,...),
  is_system bool default false (system accounts can't be deleted/retyped), is_active bool default true, description null.
  UNIQUE(company_id, code).
journal_entries: id, company_id, entry_date date, number varchar (JE-000001 per company sequence), memo null,
  source_type varchar null (invoice|payment|expense|bank_transaction|manual|opening_balance), source_id bigint null,
  status varchar default 'posted' (posted|void), reverses_entry_id null, creator_id null, total_debit bigint, total_credit bigint.
  UNIQUE(company_id, number). INDEX(company_id, source_type, source_id). Invariant: total_debit = total_credit (enforced in code
  AND by a deferred constraint trigger or CHECK on totals).
journal_lines: id, journal_entry_id FK cascade, company_id, account_id FK, debit bigint default 0, credit bigint default 0,
  memo null, customer_id null, line_no smallint. CHECK (debit>=0 AND credit>=0 AND NOT (debit>0 AND credit>0)).
bank_accounts: id, company_id, account_id FK accounts (the ledger bank/cash account), name, institution null, last4 null,
  currency_id null, provider varchar default 'manual' (manual|csv|plaid), provider_item_id null, provider_account_id null,
  access_token_encrypted text null, cursor text null, last_synced_at null, is_active bool.
bank_transactions: id, company_id, bank_account_id FK, txn_date date, description text, amount bigint (signed: +deposit/-withdrawal,
  minor units), external_id varchar null, fingerprint varchar (sha1 of date|amount|normalised description|account) for de-dup,
  status varchar default 'uncategorized' (uncategorized|categorized|matched|ignored), category_account_id null,
  journal_entry_id null, matched_type null (payment|expense), matched_id null, raw jsonb null.
  UNIQUE(bank_account_id, fingerprint) (plus UNIQUE(bank_account_id, external_id) where external_id not null).
categorization_rules: id, company_id, name, match_type (contains|starts_with|regex), pattern, direction (any|in|out),
  account_id FK, priority int default 100, is_active bool, times_applied int default 0.

## Services / code layout
app/Models/{Account,JournalEntry,JournalLine,BankAccount,BankTransaction,CategorizationRule}.php
app/Services/Accounting/LedgerService.php  — the ONLY writer of journal tables:
  post(int $companyId, array{date,memo,source_type,source_id,lines:[{account_id|account_code,debit,credit,memo,customer_id}]}) : JournalEntry
  (validates balance, same company, active accounts, locks/sequence numbering inside a transaction; idempotent repost via
  replaceForSource(companyId, sourceType, sourceId, entryData|null) which voids+deletes previous posting for that source and posts anew),
  void(JournalEntry), reverse(JournalEntry, date).  Account lookup by system key: AccountResolver::system($companyId, 'ar'|'sales'|
  'cgst_payable'|'sgst_payable'|'igst_payable'|'cash'|'bank'|'undeposited'|'expense_default'|'retained_earnings'|'opening_balance_equity'|...).
app/Services/Accounting/ChartOfAccountsSeeder.php — default INDIAN SME chart (codes: 1000 assets … 1100 Cash, 1110 Bank, 1200 Accounts
  Receivable, 1300 Input GST, … 2000 liabilities, 2100 Accounts Payable, 2200 CGST Payable, 2210 SGST Payable, 2220 IGST Payable, 2230 TDS
  Payable …, 3000 equity (3100 Owner's Equity, 3200 Retained Earnings, 3900 Opening Balance Equity), 4000 income (4100 Sales,
  4900 Other Income, 4910 Discounts given contra), 5000 expenses by Crater expense categories) applied to EVERY company (1 and 2 now,
  new companies via Company created hook / setupDefaults).
app/Services/Accounting/PostingService.php — maps Crater documents to journals (see Posting rules).
app/Services/Accounting/ReportService.php — trial balance, balance sheet, income statement, cash flow, general ledger, AR aging.
app/Services/Accounting/BankImportService.php (+ Parsers/CsvParser, OfxParser, optional PlaidClient) , CategorizationService.php.
Controllers under app/Http/Controllers/V1/Admin/Accounting/*, routes in routes/api.php under prefix `accounting` inside the same
auth/company middleware group as other admin routes.  Authorization: owner/admin only via a new SettingsPolicy-style ability
`manage accounting` (use `$user->isOwner()` pattern like manageBackups).  Feature flag: company setting `accounting_enabled` ('YES'/'NO')
default YES for existing companies.

## API (JSON, same conventions as Crater: {data:[...]} with meta for lists)
GET/POST /api/v1/accounting/accounts, GET/PUT/DELETE /accounts/{id}, GET /accounts/tree
GET/POST /api/v1/accounting/journal-entries, GET /journal-entries/{id}, POST /journal-entries/{id}/void, POST /{id}/reverse
GET /api/v1/accounting/reports/{trial-balance|balance-sheet|income-statement|cash-flow|general-ledger|ar-aging}?from_date&to_date&format=json|pdf|csv
GET/POST /api/v1/accounting/bank-accounts, PUT/DELETE /{id}, POST /{id}/import (multipart or small base64 JSON <60KB!) ,
GET /api/v1/accounting/bank-transactions?bank_account_id&status, POST /bank-transactions/{id}/categorize {account_id, memo, create_rule},
POST /{id}/match {type,id}, POST /{id}/ignore, POST /bank-transactions/auto-categorize, CRUD /accounting/rules,
POST /api/v1/accounting/plaid/link-token | exchange | sync  (return 501 'not configured' when PLAID_CLIENT_ID/PLAID_SECRET env missing).
HOSTING LIMIT: Vercel edge rejects request bodies > ~64 KB with 403 — design uploads accordingly (chunk statement imports client-side
in ≤40 KB batches posted as JSON rows, or parse in the browser and send normalised rows).

## Posting rules (accrual, Indian GST; amounts minor units; one journal per source; replaced idempotently)
Invoice (status SENT/VIEWED/COMPLETED/paid; skip DRAFT): Dr Accounts Receivable (invoice total) ;
  Cr Sales (sub_total − discount) ; Cr CGST/SGST/IGST Payable per tax rows (map tax type name: contains CGST|SGST|IGST|GST18 → split
  GST 18% into CGST 9 + SGST 9 only if tax name says so; unknown taxes → "Other Taxes Payable"); rounding diff to 'Rounding'.
  Bill of Supply (number prefix BOS-): no tax lines. Customer_id on AR line.
Payment: Dr Bank/Cash/Undeposited (by payment method mapped to a bank account; default Bank) ; Cr Accounts Receivable.
Expense: Dr expense account (by expense category → account, auto-create per category) ; Cr Bank/Cash by payment method.
Credit/void/delete of source → void/delete its journal. Backfill all existing documents for companies 1 and 2 (305 invoices,
108 payments, 3 expenses) and reconcile: Σ AR ledger balance == Σ invoices.due_amount; Bank = payments − expenses.
Opening balances: manual journal against 3900 Opening Balance Equity.

## Reports definitions
Trial balance (as of date, per account debit/credit balance, totals equal), Balance sheet (assets = liabilities + equity incl. current-year
earnings), Income statement (income − expense for range), Cash flow (indirect: net income ± working-capital changes, investing/financing
from asset/equity accounts, ending cash = cash+bank accounts), General ledger (lines per account with running balance), AR aging buckets
(0-30, 31-60, 61-90, 90+ by invoice due date from invoices table).

## Frontend (TASK F, last): new sidebar group "Accounting" (Chart of Accounts, Journal Entries, Bank Accounts, Bank Transactions, Reports
→ Trial Balance, Balance Sheet, Income Statement, Cash Flow, General Ledger, AR Aging), guarded by ability; TUC Book naming; en.json strings.
