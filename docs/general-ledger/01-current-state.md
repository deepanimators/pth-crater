# 01 – Current state (before the General Ledger release)

Verified on 20 Dec 2026 against the repository and the production Neon database (Postgres 18).

## What the brief asks for vs. what exists

| Brief item | Exists today? | Evidence |
|---|---|---|
| Double-entry ledger (balanced debits/credits) | **No** | No `accounts`, `journal_entries`, `journal_lines` tables; no model/service with "ledger", "journal" in `app/`, `database/`, `routes/`, `resources/scripts`. |
| Hierarchical chart of accounts | **No** | No `accounts` table. `expense_categories` is a flat list (1 row: "General"). |
| Trial balance / balance sheet / income statement / cash flow | **No** | Only 5 PDF "reports" exist (see below); none is derived from a ledger. |
| Bank connections / statement import / reconciliation | **No** | No `bank_accounts` / `bank_transactions` tables, no Plaid/OFX/CSV code. `payment_methods` are just labels (Bank Transfer, Cash, Check, Credit Card, Razorpay…). |
| Smart categorisation → journal entries | **No** | Nothing to categorise or post to. |

## Related capabilities that DO exist (the raw material for the ledger)

**Documents and master data** (all multi-tenant by `company_id`, money in minor units ×100, `bigint`):

| Area | Table(s) | Notes |
|---|---|---|
| Customers | `customers`, `addresses`, `customer_contacts` | 48 per company; `document_type` INVOICE / BILL_OF_SUPPLY per customer. |
| Invoices | `invoices`, `invoice_items`, `taxes` | 305 invoices in Portmytech (₹82.6 lakh total, 2015-09-22 … 2026-09-18). Columns: `sub_total`, `discount_val`, `tax`, `total`, `due_amount`, `status` (DRAFT/SENT/COMPLETED), `paid_status` (UNPAID/PARTIALLY_PAID/PAID), plus `base_*` columns for exchange rate. Invariant verified: `total = sub_total − discount_val + tax` (non-draft: 756,249,458 − 1,100,000 + 62,270,051 = 817,419,509 in minor units). |
| Estimates | `estimates`, `estimate_items` | Same shape as invoices; 0 rows today. |
| Recurring invoices | `recurring_invoices` | Template only; generated invoices are normal invoices (`recurring_invoice_id`). |
| Payments | `payments` | 108 rows. Linked to one `invoice_id`, `payment_method_id`, `amount`, `payment_date`. |
| Expenses | `expenses`, `expense_categories` | 3 rows. Single amount, **no tax split, no vendor, no paid-from account**, optional `payment_method_id`. |
| Taxes | `tax_types`, `taxes` | Tax types per company: GST 18 %, CGST 9 %, SGST 9 % (both companies after the sync). Tax rows are per invoice or per invoice item. No IGST type, no TDS type. |
| Payment methods | `payment_methods` | Labels, plus gateway `driver` (Razorpay). Not tied to any bank account. |
| `transactions` | `transactions` | **Payment-gateway transaction records** (Stripe/Razorpay style). Empty. Unrelated to accounting transactions – the new code must not reuse this name. |
| Custom fields | `custom_fields`, `custom_field_values` | Used for "GST No" on invoices. |
| Multi-currency | `currencies`, `exchange_rate_logs`, `base_*` columns | Documents store both document and base-currency amounts. All data today is INR. |
| Multi-tenant | `companies`, `user_company` | Company 1 = Portmytech, company 2 = TUC Now Solutions. |
| Roles / abilities | Bouncer (`roles`, `abilities`, `permissions`), `SettingsPolicy::manage*` | Owner-only pattern (`isOwner()`) already used for backups and mail settings. |

**Existing reports** (`app/Http/Controllers/V1/Admin/Report/`, templates in `resources/views/app/pdf/reports/`):
Sales by customer, Sales by item, Profit & Loss, Expenses, Tax summary. They query documents directly (invoices / payments / expenses), PDF only. The Profit & Loss report is cash-style (payments received minus expenses) and is not tied to a chart of accounts. There is no balance sheet, no cash flow, no trial balance, no general ledger, no aging.

## Data-quality facts the design has to respect

- Invoice status mix (Portmytech, ₹ = DB minor units ÷ 100): 49 COMPLETED/PAID (total ₹10,93,639.55); 20 SENT/PARTIALLY_PAID (total ₹8,46,374.00, still due ₹3,73,610.00); 233 SENT/UNPAID (total ₹62,34,181.54, all due); 3 DRAFT (₹82,420.00). Total outstanding AR = ₹66,90,211.54 (matches `Σ due_amount` = 669,021,154 minor units). Drafts must not post to the ledger.
- Payments can be for an invoice only; there is no "unapplied/advance" payment concept.
- Expenses carry no GST, so input tax credit cannot be derived from them today.
- A few Perfex-migrated invoices have a ±₹0.01 difference between item tax rows and the stored tax total (e.g. invoice 255); posting needs a rounding line so every journal still balances.
- Invoice numbers are now `INV-######/MM/YYYY` or `BOS-######/MM/YYYY` (Bill of Supply = no tax).
- Data is Postgres; money is `bigint`, so ledger columns use `bigint` minor units as well.
- Hosting constraints: Vercel function limit 300 s / 4.5 MB response, edge rejects request bodies above ~64 KB (403), read-only filesystem (`/tmp` only), no `pg_dump`. Files go to private R2 storage.

## Conclusion

The platform is a document system (quote → invoice → payment) with simple PDF reports, not an accounting system. Everything in the brief is new, but the document tables hold enough data to **back-fill** a complete ledger: AR from invoices, bank/cash from payments, expenses from expenses. Opening balances and bank statements must come from the user.
