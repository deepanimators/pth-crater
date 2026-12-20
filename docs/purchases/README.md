# Purchases & Payables (TUC Book) — backend

Reference layout: **Purchases & Payables** = Vendors · Estimates (Received) · Bill Pay · Payments (Paid) · Expenses.
This release adds the backend for everything except Expenses (already existed). All money is **minor units** (×100, bigint).
Access: owner only (`manage purchases` gate, `SettingsPolicy::managePurchases`). Company scoped by the `company` header.

## Tables (new, nothing existing was altered)
`vendors`, `vendor_addresses` (billing/shipping, own table), `bills`, `bill_items`, `bill_taxes` (bill-level when `bill_item_id` is null,
item-level otherwise, `itc_eligible` flag), `bill_payments`, `vendor_estimates`, `vendor_estimate_items`.
Company settings added per company: `bill_number_format` (`BILL-000001/12/2026`), `bill_payment_number_format` (`PAYOUT-000001`),
`vendor_estimate_number_format` (`VEST-000001`). Numbers use the same `{{SERIES}}{{SEQUENCE}}{{DATE_FORMAT}}` syntax as invoices.

## API (`/api/v1/purchases/…`)
| Endpoint | Notes |
|---|---|
| `GET/POST /vendors`, `GET/PUT/DELETE /vendors/{id}`, `GET /vendors/{id}/stats` | list adds `due_amount`, `total_billed`; filters `search,display_name,contact_name,phone,is_active,orderByField,orderBy,limit`. GSTIN/PAN validated + uppercased; `billing{}`/`shipping{}` address objects; `opening_balance` (+`opening_balance_date`) posts to the ledger. Delete blocked if the vendor has bills (mark inactive). |
| `GET/POST /bills`, `GET/PUT/DELETE /bills/{id}` | create body: `vendor_id, bill_date, due_date?, vendor_bill_number?, bill_number?, tax_per_item?, discount_type/discount, notes, receive?, items[{name,quantity,price,discount_type,discount,expense_category_id?,account_id?,taxes[{tax_type_id,itc_eligible?}]}], taxes[]`. **Totals are recomputed on the server.** Filters: `search,status(DRAFT|RECEIVED|COMPLETED|UNPAID|PARTIALLY_PAID|PAID|OVERDUE|DUE),vendor_id,from_date,to_date`. |
| `POST /bills/{id}/receive`, `POST /bills/{id}/clone` | receive = DRAFT→RECEIVED (posts to ledger) |
| `POST /bills/{id}/attachments` (multipart `file`, ≤48 KB), `DELETE /bills/{id}/attachments/{media}` | stored on the private R2 media disk |
| `GET/POST /bill-payments`, `GET/PUT/DELETE /bill-payments/{id}` | create: `bill_id, amount, payment_date, payment_method_id?, account_id? (cash/bank ledger account), reference?, notes?`. Overpayment and payment on a DRAFT bill are 422. |
| `GET/POST /vendor-estimates`, `GET/PUT/DELETE /vendor-estimates/{id}`, `POST /vendor-estimates/{id}/convert` | received quotations; convert creates a bill (keeps item GST) and marks the estimate CONVERTED |
| `GET /next-number?key=bill\|bill_payment\|vendor_estimate` | next number without reserving it |
| `GET /api/v1/accounting/reports/ap-aging?as_of=&format=json\|csv` | buckets current / 1-30 / 31-60 / 61-90 / 90+, per vendor with bills, plus reconciliation to ledger AP |

Errors: `{success:false, error, message}` with 422 (`purchase_rule`, `vendor_in_use`, …) — never a 500 for business-rule failures.

## Ledger posting (`app/Services/Accounting/PurchasePostingService.php`)
- **Bill (not DRAFT):** Dr expense account(s) of the item (explicit `account_id` → expense category account → `5900`), net of the bill discount (spread
  proportionally, largest-remainder so cents tie out) plus any non-creditable GST · Dr `1300 Input GST` (one line per tax name, eligible only) · Cr `2100 Accounts Payable`.
- **Bill payment:** Dr `2100` · Cr the chosen cash/bank account, else by payment method (cash → `1100`, gateways → `1120`, else `1110`).
- **Vendor opening balance:** Dr `3900 Opening Balance Equity` · Cr `2100` (reverse sign for a debit balance).
- Idempotent (`replaceForSource`, source types `bill`, `bill_payment`, `vendor_opening`); failures are logged to stderr and never break the save.
- Repair/backfill: `php artisan accounting:backfill-ap [--company=ID] [--dry-run]` re-posts everything and prints the AP reconciliation
  (ledger AP = bills outstanding + vendor opening balances).

## Decisions
- Own `vendor_addresses` table instead of adding `vendor_id` to `addresses` → no change to an existing table (no pooled-plan cache risk).
- Own `bill_taxes` table instead of overloading `taxes` for the same reason.
- Input GST is one ledger account (`1300`); the tax name is kept in the line memo. Splitting into 1301/1302/1303 is a roadmap item.
- Owner-only for now (same as accounting); granular Bouncer abilities (`view-bill`, …) are a follow-up when the UI roles are designed.
