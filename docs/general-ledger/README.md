# TUC Book – Embedded General Ledger

Documentation set for the accounting module added to TUC Book (Laravel 8 + Vue, Postgres on Neon, hosted on Vercel).

## What it is

A complete double-entry accounting layer built into the invoicing app:

- **Chart of accounts** – hierarchical, with a ready-made Indian small-business chart (GST payable/input, TDS, retained earnings…).
- **Journal entries** – balanced debit/credit entries; created automatically by invoices, payments, expenses and categorised bank lines, or entered manually.
- **Reports** – trial balance, balance sheet, income statement, cash flow (indirect), general ledger, accounts-receivable aging; filter by date/account/customer; PDF/CSV/JSON.
- **Bank accounts** – import statements (CSV/OFX), automatic categorisation with rules, matching to payments and expenses; optional Plaid link where the provider is available.
- **Multi-tenant** – each company (Portmytech, TUC Now Solutions, …) has its own ledger.

Owner-only. Controlled by the company setting `accounting_enabled`.

## Reading order

| File | For whom | Content |
|---|---|---|
| [CONTRACT.md](CONTRACT.md) | developers | Tables, services, API endpoints and posting rules every work package follows. |
| [01-current-state.md](01-current-state.md) | everyone | What existed before the release; real data shapes. |
| [02-competitive-research.md](02-competitive-research.md) | product / dev | How QuickBooks, Xero, Zoho Books, ERPNext, Odoo, Tally, Plaid and the Indian Account Aggregator framework do it, with source links and a feature matrix. |
| [03-gap-analysis.md](03-gap-analysis.md) | product / dev | Every gap, priority P0/P1/P2 and which work package fixes it. |
| [04-design.md](04-design.md) | developers / accountants | Posting rules (discounts, rounding, GST, Bill of Supply, partial payments, recurring invoices, expenses, bank lines), period lock, report math with a worked numeric example. |
| [05-user-guide.md](05-user-guide.md) | owners / bookkeepers | Step-by-step usage in plain language. |
| [06-roadmap.md](06-roadmap.md) | product | What remains after this release (bills/AP, credit notes, GST filing, TDS, live Indian feeds…). |

## How to use it (30-second version)

1. Open **Accounting → Chart of Accounts** and review the defaults.
2. Enter **opening balances** once (Journal Entries → New → Opening balance).
3. Add a **Bank Account** and **import a statement**.
4. **Categorise** lines (create rules for repeat items) and **match** deposits to payments.
5. Read **Accounting → Reports**; set a **lock date** after each closed period.

Invoices you send and payments you record post to the ledger automatically – nothing to re-enter.

## Developer quick facts

- Only `Crater\Services\Accounting\LedgerService` writes journals. Posting from documents: `PostingService`. Reports: `ReportService`. Bank import: `BankImportService`, `CategorizationService`.
- Money is `bigint` minor units (×100).
- Run migrations on the **unpooled** Neon host, then reset idle pooled connections.
- Request bodies over ~64 KB are rejected by the host (403): upload statements in ≤40 KB batches.
- Backups (`Settings → Backup`) include the new tables automatically (exporter dumps every public table).
- Verify after back-fill with the checks in [04-design.md §8](04-design.md).

## Naming

User-facing text says **TUC Book**. Internal PHP namespaces remain `Crater\` (inherited from the open-source base) and are not renamed.
