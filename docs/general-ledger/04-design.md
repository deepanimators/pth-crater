# 04 – Design

This document refines [CONTRACT.md](CONTRACT.md). Table, column, class and endpoint names are exactly those in the contract; nothing here renames them. Where the contract is silent, the decision is stated and flagged **(decision)**.

All amounts are **bigint minor units** (×100). Example "₹1,770.00" is stored as `177000`. Worked examples below use rupees for readability and give the stored values in brackets.

## 1. Principles

1. One writer: only `LedgerService` writes `journal_entries` / `journal_lines`.
2. One journal per source document, replaced idempotently (`replaceForSource`). Re-running a back-fill never duplicates.
3. Posted entries are never edited or physically deleted by users. Corrections are **void** (entry kept, `status=void`, excluded from every report) or **reverse** (a mirror entry with `reverses_entry_id`). Source-driven re-posting (e.g. an invoice is edited) voids the previous entry for that source and posts a new one; both stay in the table, so the audit trail survives.
4. Every report reads only `journal_lines` of non-void entries. The only exception is AR aging, which uses the `invoices` table for due dates and reconciles to the ledger AR balance.
5. Accrual basis. Cash-style reports that already exist stay as they are.
6. Multi-tenant: every row carries `company_id`; every query filters on it; account lookups never cross companies.
7. Hosting limits (Vercel): request bodies ≤ ~64 KB (statement uploads go in ≤40 KB JSON batches parsed in the browser), responses ≤ 4.5 MB, 300 s per request, read-only filesystem (use `/tmp` for temporary files), and Neon pooled connections reject DDL plan changes → run migrations on the unpooled host.

## 2. Chart of accounts

Types: `asset, liability, equity, income, expense`; subtypes as in the contract. Parent/child tree through `parent_id`; a parent flagged **header** (decision: `is_system=false` and a subtype `header`) cannot take postings, mirroring QuickBooks' advice to lock parents. A child must have the same `type` as its parent. System accounts (`is_system=true`) cannot be deleted or have their type changed; they can be renamed.

Default Indian SME chart (seeded per company; codes from the contract):

```
1000 Assets (header)
  1100 Cash                         cash
  1110 Bank                         bank
  1120 Payment gateway clearing     other_current_asset   (Razorpay etc.)
  1200 Accounts Receivable          accounts_receivable
  1300 Input GST                    other_current_asset
  1310 TDS Receivable               other_current_asset
  1500 Fixed Assets                 fixed_asset
2000 Liabilities (header)
  2100 Accounts Payable             accounts_payable
  2200 CGST Payable                 tax_payable
  2210 SGST Payable                 tax_payable
  2220 IGST Payable                 tax_payable
  2230 TDS Payable                  tax_payable
  2290 Other Taxes Payable          tax_payable
3000 Equity (header)
  3100 Owner's Equity               equity
  3200 Retained Earnings            retained_earnings
  3900 Opening Balance Equity       equity
4000 Income (header)
  4100 Sales                        sales
  4900 Other Income                 other_income
  4910 Discounts Given (contra)     sales
  4950 Rounding                     other_income
5000 Expenses (header)
  5100.. one account per expense category (auto-created, "General" today)
  5900 Bank Charges / Uncategorised Expense   operating_expense
```

Account balances use the normal-balance convention: assets and expenses are debit-normal; liabilities, equity and income are credit-normal.

## 3. Posting rules

Source of truth for amounts: the stored minor-unit columns of the document, in the **company base currency** (`base_*` columns when the document currency differs; every current document is INR with exchange rate 1). The foreign amount is stored in the line memo.

### 3.1 Invoice (`status` ≠ DRAFT; posts on SENT/VIEWED/COMPLETED)

```
Dr 1200 Accounts Receivable           total                      (customer_id on the line)
   Cr 4100 Sales                      sub_total − discount_val
   Cr 2200 CGST Payable               Σ tax rows named CGST
   Cr 2210 SGST Payable               Σ tax rows named SGST
   Cr 2220 IGST Payable               Σ tax rows named IGST
   Cr 2290 Other Taxes Payable        Σ any other tax rows
   Cr/Dr 4950 Rounding                total − (sales + taxes)    (only if ≠ 0)
```

- **Discounts**: Crater stores `discount_val` (money) and computes tax on the discounted base, so sales income is posted **net** of discount (`sub_total − discount_val`). Per-item discounts are already folded into `sub_total` / `discount_val`. No separate discount expense line is needed; account 4910 is available for manual journals if the user prefers gross reporting (roadmap).
- **GST 18 % as a single tax**: the invoice tax row name decides. A row whose name contains `CGST` → 2200, `SGST` or `UTGST` → 2210, `IGST` → 2220. A combined row named like `GST 18%` is split 50/50 into CGST/SGST only when the tax type is explicitly marked intra-state (the contract allows this when the tax name says so); otherwise (decision) it is posted to 2290 Other Taxes Payable and flagged in the reconciliation report. Today company 1 invoices use separate CGST + SGST rows or no tax.
- **Bill of Supply** (number prefix `BOS-`, customer `document_type=BILL_OF_SUPPLY`): tax lines are absent; the same rule yields `Dr AR / Cr Sales`. If an old BOS invoice still carries a tax amount, the tax is posted like any invoice (no silent drops) and listed as an exception.
- **Rounding**: tax rows imported from Perfex can differ from `tax` by ±0.01; the difference goes to 4950 so each entry balances exactly.
- **Draft → sent**: posting occurs at the transition. **Edit**: `replaceForSource` voids the old journal and posts a new one dated with the invoice date. **Delete / back to draft**: void the journal.
- **Invoice date** becomes `entry_date`; journal memo = `Invoice INV-… – <customer>`.
- **Recurring invoices**: the template (`recurring_invoices`) never posts; each generated invoice is an ordinary invoice and posts when it is created as SENT.
- **Estimates**: never post. Converting an estimate creates an invoice, which posts.

### 3.2 Payment

```
Dr <receiving account>                amount
   Cr 1200 Accounts Receivable        amount             (customer_id)
```

- Receiving account is chosen from the payment method (decision, stored as a company-level mapping; defaults): Cash → 1100; Bank Transfer / Check / Credit Card / any bank-named method → 1110 (or the specific bank account when the user maps "Bank Transfer – SBI" to a bank account); gateway methods (Razorpay) → 1120 clearing until the bank deposit is matched.
- A payment is always against exactly one invoice and cannot exceed its due amount (validated by the app), so **overpayments / advances do not exist today**. If later allowed, the excess goes to a liability "Customer Advances" (roadmap) rather than a negative AR.
- Payment edit/delete → `replaceForSource` / void. Date = `payment_date`.
- **TDS deducted by the customer** (Sec 194J/194C etc.) is not modelled in payments today. When it is, the entry is `Dr Bank (cash received), Dr 1310 TDS Receivable (deducted), Cr 1200 AR (full invoice share)`; TDS Receivable is an asset reconciled to Form 26AS. Rates are never hard-coded.

### 3.3 Expense

```
Dr 5xxx <expense account of the category>   amount
   Cr <paying account by payment method>    amount     (default 1110 Bank)
```

- Expenses carry no GST today, so no Input GST line. When a tax split is added, the entry becomes `Dr Expense (net), Dr 1300 Input GST, Cr Bank/Payable`. Reverse-charge purchases (Zoho's "input but not due" pattern: Dr asset "Reverse charge tax input not due", Cr tax payable, then move to Input GST when the credit becomes available) are roadmap.
- Expense with a customer (billable) keeps `customer_id` on the expense line.

### 3.4 Bank transactions (categorised)

A statement line with amount `a` (+ deposit, − withdrawal) on bank account B (ledger account L):

- **Categorise** to account X: deposit → `Dr L a, Cr X a`; withdrawal → `Dr X |a|, Cr L |a|`. One entry per bank transaction (`source_type=bank_transaction`).
- **Match** to an existing payment/expense: **no new journal** – the document's own journal already moved the bank account; the match only marks both sides reconciled. A payment posted to 1110 and matched to a deposit on the same ledger account is therefore never double-counted. Payments posted to clearing 1120 and matched to a deposit generate a transfer `Dr bank L, Cr 1120` (decision) so the clearing account returns to zero.
- **Ignore** (e.g. transfer between own accounts handled elsewhere): no entry; any previous entry is voided.
- Transfers between two own bank accounts: categorise both legs to each other's ledger account; a "transfer" shortcut is roadmap.

### 3.5 Opening balances and manual entries

Opening balance for a bank account = manual journal dated one day before the first transaction: `Dr Bank / Cr 3900 Opening Balance Equity` (or the reverse). The opening-balance screen offers: cash/bank balances, AR (not needed: AR comes from back-filled invoices), AP (none yet), fixed assets, loans, owner's capital; the balancing figure lands in 3900 and is shown so the accountant can reclassify to 3100/3200. Manual journal entries accept N lines and must balance.

### 3.6 Multi-currency

Post in base currency using `base_*` columns; keep the document currency amount in the memo. No revaluation or FX gain/loss in this release (roadmap C-6).

## 4. Period lock and audit trail (recommended, cheap)

- Setting `accounting_lock_date` (company setting, owner only). `LedgerService::post/void/replaceForSource/reverse` throw a domain exception when the **entry date ≤ lock date**; controllers return 422 with the message "Period is locked until DD/MM/YYYY". Document controllers that call posting surface the same message and reject the edit (the document keeps its old data).
- Audit: no physical deletes of journals; `creator_id`, `created_at`, void timestamp and reason recorded; `reverses_entry_id` links. Year-end *closing* is not required because the reports compute current-year earnings from income − expense; an optional closing entry can be added later.
- Hard lock (irreversible, Odoo style) is deliberately **not** offered: reversible lock first, hard lock only on accountant request (roadmap).

## 5. Reports – definitions and worked example

Common filters: `from_date`, `to_date`, optional `account_id`, `customer_id`, `source_type`, `format=json|pdf|csv`. Status `void` entries are always excluded.

### Worked example (all numbers in rupees; stored values ×100)

Company starts 1 Dec 2026 with ₹50,000 in the bank (opening balance entry), then:

1. **Invoice** INV-000345/12/2026, items Domain Name ₹3,500 + SSL ₹12,000 → sub_total ₹15,500.00 `[1550000]`; fixed discount ₹500.00 `[50000]`; CGST 9 % and SGST 9 % on the discounted base ₹15,000 → ₹1,350 each, `tax` = ₹2,700.00 `[270000]`; total ₹17,700.00 `[1770000]`; status SENT, due 19 Jan 2027.
   - Journal: `Dr 1200 AR 17,700.00` | `Cr 4100 Sales 15,000.00` | `Cr 2200 CGST 1,350.00` | `Cr 2210 SGST 1,350.00` → debits 17,700 = credits 17,700 ✔.
2. **Payment** of ₹10,000 by bank transfer on 20 Dec: `Dr 1110 Bank 10,000.00` | `Cr 1200 AR 10,000.00`. AR is now ₹7,700.00 (`due_amount` becomes `[770000]`; matches).
3. **Expense** ₹1,180 "General" paid from the bank on 22 Dec: `Dr 5100 Expense: General 1,180.00` | `Cr 1110 Bank 1,180.00`.
4. **Opening balance** `Dr 1110 Bank 50,000.00` | `Cr 3900 Opening Balance Equity 50,000.00` (dated 30 Nov).

**Trial balance as of 31 Dec 2026**

| Account | Debit | Credit |
|---|---:|---:|
| 1110 Bank (50,000 + 10,000 − 1,180) | 58,820.00 | |
| 1200 Accounts Receivable (17,700 − 10,000) | 7,700.00 | |
| 2200 CGST Payable | | 1,350.00 |
| 2210 SGST Payable | | 1,350.00 |
| 3900 Opening Balance Equity | | 50,000.00 |
| 4100 Sales | | 15,000.00 |
| 5100 Expense: General | 1,180.00 | |
| **Totals** | **67,700.00** | **67,700.00** |

**Income statement 1–31 Dec 2026**: Income 15,000.00 − Expenses 1,180.00 = **Net income 13,820.00**.

**Balance sheet 31 Dec 2026**: Assets = Bank 58,820.00 + AR 7,700.00 = **66,520.00**. Liabilities = 1,350 + 1,350 = **2,700.00**. Equity = Opening Balance Equity 50,000.00 + current-year earnings 13,820.00 = **63,820.00**. Liabilities + Equity = 66,520.00 = Assets ✔.

**Cash flow (indirect), 1–31 Dec**: Net income 13,820.00; increase in AR −7,700.00; increase in tax payables +2,700.00 → **Net cash from operating activities 8,820.00** (= 10,000 received − 1,180 expense ✔). Investing 0. Financing: owner's opening capital +50,000.00 (opening balance entry classified as financing). **Net change in cash 58,820.00**; opening cash 0; **closing cash 58,820.00** = Bank + Cash balances ✔.

**General ledger – account 1200** (invoice dated 18 Dec): 18 Dec invoice Dr 17,700.00, balance 17,700.00 Dr; 20 Dec payment Cr 10,000.00, balance 7,700.00 Dr.

**AR aging as of 31 Dec 2026** (uses `invoices`): INV-000345 is due 19 Jan 2027 with ₹7,700.00 outstanding, so it is not yet overdue. Buckets follow the contract (0-30, 31-60, 61-90, 90+) and are measured in days past the due date, with not-yet-due amounts shown in the first bucket (0-30). Σ aging = ledger AR 7,700.00 ✔; the report prints this reconciliation line.

### Cash flow classification rule
Cash accounts = subtype `cash` + `bank` (+ clearing 1120 treated as cash equivalent). Each non-cash journal line on an entry that touches cash is classified by the *other* account's subtype: receivables/payables/tax/other current → operating; fixed_asset → investing; equity / long-term liabilities → financing. Entries between non-cash accounts feed the operating adjustment through balance changes (AR, payables). The statement ends with a check line "Closing cash per ledger − closing cash per statement = 0".

### Balance sheet "current-year earnings"
`Σ(income) − Σ(expense)` from the first day of the fiscal year (company setting `fiscal_year` start month, default April for India – decision; Crater's existing setting is used if present) up to the as-of date, shown as a line under equity; prior-year earnings roll into Retained Earnings automatically in the same way, so no closing entry is needed.

## 6. Bank import design

- **Parsing in the browser**: CSV (user maps date, description, debit/credit or signed amount, optional reference/balance columns; supports `dd/mm/yyyy`, `dd-mm-yyyy`, `yyyy-mm-dd`, Indian number formats with commas, Dr/Cr suffix) and OFX (`STMTTRN`: `DTPOSTED`, `TRNAMT`, `FITID`, `NAME`/`MEMO`). MT940 / CAMT.053 are roadmap (formats researched in [02](02-competitive-research.md)).
- Upload as normalised JSON rows in batches of ≤ 40 KB (≈ 150 rows); the server validates, computes `fingerprint = sha1(date|amount|normalised description|bank_account_id)` and ignores duplicates (unique key + `external_id` when OFX gives `FITID`). Response reports `inserted`, `duplicates`, `errors`.
- **Categorisation order**: (1) rules by `priority` then id, first match wins; (2) exact-amount/date-window match suggestions against open payments (deposits) and expenses (withdrawals) – scoring: amount equal (required), date within ±7 days (+), customer/payee name tokens appearing in the description (+), invoice number appearing (strong +), so a same-amount wrong invoice loses to the invoice number match; (3) otherwise `uncategorized`. `auto-categorize` applies only high-confidence results (rule match, or match score above threshold) and never overwrites user decisions.
- **Learning** (cheap "memory"): "create rule from this transaction" stores a `contains` rule from the cleaned description; `times_applied` counts use.
- **Plaid** (optional, global): `link-token` → Link in the browser → `exchange` public token → `sync` with `/transactions/sync` and the stored `cursor`; pending→posted arrives as removed+added; `access_token_encrypted` uses `APP_KEY` encryption. Without env keys the endpoints return 501 `not configured`.

## 7. Authorization and feature flag

Owner-only through a `manage accounting` ability following the `manageBackups` pattern (`$user->isOwner()`); company setting `accounting_enabled` YES/NO (default YES for existing companies) hides the menu and rejects API calls when NO.

## 8. Reconciliation checks run after back-fill

1. Σ AR ledger balance = Σ `invoices.due_amount` (non-draft) per company.
2. Σ journal debits = Σ credits globally and per entry.
3. Bank + cash ledger = Σ payments − Σ expenses (+ opening and bank-categorised entries).
4. Number of posted invoice journals = number of non-draft invoices; payments and expenses likewise.
5. Balance sheet balances for the as-of dates today and 31 March of each financial year.

Exceptions (combined GST rows, BOS invoices with tax, rounding > ₹1) are listed, never silently dropped.

## 9. Sales notes, customer credits and expense GST (module `accounting`)

Tables (migration `2026_12_25_000000`): `sales_notes` (+`sales_note_items`, `sales_note_taxes`), `credit_settlements`, `payment_advances`, `expense_taxes`. All rows carry `company_id`; money is minor units.

| Source (`journal_entries.source_type`) | Entry |
|---|---|
| `sales_note`, CREDIT | Dr 4100 Sales (taxable value), Dr 2200/2210/2220/2240 tax payable (by tax name), Cr 1200 AR (customer) |
| `sales_note`, DEBIT | Dr 1200 AR, Cr 4100, Cr tax payable |
| `credit_settlement` REFUND (credit note or advance) | Dr 1200 AR, Cr bank/cash (chosen account, else by payment method) |
| `credit_settlement` RECEIPT (debit note) | Dr bank/cash, Cr 1200 AR |
| `credit_settlement` APPLY | none: reduces `invoices.due_amount` only (AR control account unchanged) |
| `expense` with `expense_taxes` | Dr expense (net), Dr 1300 Input GST (eligible only), Cr bank/cash; amount is tax-inclusive |

Advances: a payment without invoice, or above the invoice's due amount, stores the unapplied part in `payment_advances` (the payment journal still posts Dr bank, Cr AR for the whole amount). APPLY/REFUND of an advance or credit note lock the company row, never exceed the document balance or the invoice due, and refuse another customer's invoice.

AR sub-ledger identity (check 1 of section 8 extended): ledger 1200 = open invoices − unapplied credit notes − unapplied advances + open debit notes; `GET /api/v1/accounting/credit-settlements/reconciliation` returns every term and the difference (must be 0).

GST fields stored on each note for GSTR-1 CDNR/CDNUR: reason code (`sales_return`, `post_sale_discount`, `deficiency_in_services`, `correction_in_invoice`, `change_in_pos`, `finalization_of_provisional_assessment`, `others`), place of supply, supplier and recipient GSTIN, original invoice number/date, `pre_gst`, `taxable_value` and the CGST/SGST/IGST/Cess/other split. A note on a Bill of Supply (BOS- invoice or BILL_OF_SUPPLY customer) is forced to zero tax.

API (`/api/v1/accounting`, middleware `module:accounting`): `GET|POST sales-notes`, `GET|PUT|DELETE sales-notes/{id}`, `GET sales-notes/{id}/pdf`, `GET sales-notes/next-number`, `GET sales-notes/cdnr?from_date&to_date&format=json|csv`, `GET credit-settlements/open`, `GET credit-settlements/reconciliation`, `GET|POST credit-settlements`, `DELETE credit-settlements/{id}` (undo), `GET|PUT expenses/{id}/gst`.
