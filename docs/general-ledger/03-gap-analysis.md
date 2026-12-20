# 03 – Gap analysis

Priority: **P0** = required by the product brief, release blocker. **P1** = strongly expected by any accounting user, cheap enough to add in the same release. **P2** = valuable, scheduled in the roadmap.

"Fixed by" names the work package in [CONTRACT.md](CONTRACT.md) / [04-design.md](04-design.md):
**B1** schema + ledger core + chart of accounts · **B2** auto-posting + back-fill + reconciliation to documents · **B3** reports · **B4** bank accounts, statement import, categorisation rules, reconciliation · **F** frontend (Accounting menu, screens, TUC Book strings) · **Docs** this folder. (Names are indicative: map them to the actual task owners.)

## A. Items in the user's brief

| # | Gap | Pri | Fixed by | Notes |
|---|---|---|---|---|
| A1 | No chart of accounts (hierarchical) | P0 | B1 + F | `accounts` with parent/child, type + subtype, system accounts, Indian SME default chart seeded for every company (1 and 2 today; new companies via hook). |
| A2 | No double-entry journal | P0 | B1 | `journal_entries` + `journal_lines`, `LedgerService` as the only writer, balanced-entry invariant in code and DB, sequential `JE-######` numbers, void/reverse (never hard delete). |
| A3 | Documents do not post to a ledger | P0 | B2 | Invoice, payment, expense posting rules, idempotent `replaceForSource`, back-fill 305 invoices / 108 payments / 3 expenses per company, reconciliation: Σ AR = Σ invoices.due_amount. |
| A4 | No trial balance | P0 | B3 | As-of-date, debit/credit columns, totals equal. |
| A5 | No balance sheet | P0 | B3 | Assets = Liabilities + Equity including current-year earnings. |
| A6 | No income statement (accrual) | P0 | B3 | Existing P&L PDF is cash-style and stays; new one is ledger based. |
| A7 | No cash flow statement | P0 | B3 | Indirect method; ending cash equals cash + bank accounts. |
| A8 | No general ledger report / account drill-down | P1 | B3 | Needed to audit every other report (running balance per account). |
| A9 | No flexible filtering | P0 | B3 + F | From/to date presets, account, customer, source type; JSON, PDF, CSV output. |
| A10 | No bank accounts | P0 | B4 + F | A bank account is a ledger account of subtype bank/cash plus feed settings. |
| A11 | No statement import | P0 | B4 + F | CSV (column mapper) and OFX; de-duplication; browser parses and uploads in ≤40 KB JSON batches because of the ~64 KB edge limit. |
| A12 | No live bank feed | P1 | B4 | Provider interface + Plaid client behind `PLAID_CLIENT_ID/SECRET`; returns 501 when unset. Plaid does not cover Indian banks → live feed for India is roadmap (Account Aggregator via partner). |
| A13 | No categorisation rules | P0 | B4 + F | Priority ordered rules (contains/starts with/regex, in/out direction), auto-categorise button, "create rule from this transaction". |
| A14 | No categorisation → journal entries | P0 | B4 | Categorised bank line posts `Dr/Cr bank ↔ chosen account`; changing or ignoring the line voids the entry. |
| A15 | No reconciliation / matching | P0 | B4 + F | Suggest matches to existing payments (deposits) and expenses (withdrawals) by amount + date window + name similarity; matched lines do **not** post a second entry. |
| A16 | No Accounting menu / UI | P0 | F | Sidebar group, owner-only, TUC Book naming. |
| A17 | No opening balances | P0 | B1 + F | Manual journal against 3900 Opening Balance Equity with a guided screen. |
| A18 | No manual journal entries | P0 | B1 + F | Required for depreciation, accruals, corrections. |

## B. Gaps beyond the brief that peers cover (cheap to add now)

| # | Gap | Pri | Fixed by | Notes |
|---|---|---|---|---|
| B-1 | **Period lock** (no edits on or before a date) | P1 | B1 | One company setting `accounting_lock_date`; `LedgerService` refuses post/void/replace on or before it; document edits that would rewrite locked postings are rejected with a clear message. Peer behaviour: ERPNext frozen date, Odoo lock date, QBO closing date. |
| B-2 | **Audit trail** | P1 | B1 | Journals are never deleted: void keeps the row with `status=void`; creator and timestamps recorded; `reverses_entry_id` links reversals. A separate edit log is roadmap. |
| B-3 | AR aging report | P1 | B3 | Buckets 0-30/31-60/61-90/90+ by invoice due date (the brief's "flexible filtering" implies aging is expected). |
| B-4 | GST ledgers: CGST/SGST/IGST payable, Input GST, TDS payable/receivable | P1 | B1 + B2 | Seeded accounts; IGST posting only when an IGST tax type exists (none today → note in docs). |
| B-5 | Rounding account | P1 | B1 + B2 | ±₹0.01 differences exist in imported data; each posting adds a balancing rounding line. |
| B-6 | Payment method → bank/cash account mapping | P1 | B2 + F | Today payment methods are labels; posting needs to know which ledger account receives the money. Default: Bank 1110; Cash → 1100; gateway → clearing account. |
| B-7 | Expense categories → expense accounts | P1 | B2 | Auto-create an expense account per category; "General" exists today. |
| B-8 | Export of reports (CSV, PDF) | P1 | B3 | PDF uses the company's own logo (already solved for other PDFs). |
| B-9 | Documentation and user guide | P1 | Docs | This folder. |
| B-10 | Backup includes the new tables | P1 | B1 | The R2 backup exporter dumps every public table automatically; verify after migration. |

## C. Gaps that stay open after this release (see [06-roadmap.md](06-roadmap.md))

| # | Gap | Pri |
|---|---|---|
| C-1 | Vendors and bills (accounts payable), vendor payments, input tax credit from bills | P2 |
| C-2 | Credit notes / refunds / debit notes (not in the current document model) | P2 |
| C-3 | GST filing reports (GSTR-1 / GSTR-3B summaries), reverse charge, e-invoicing | P2 |
| C-4 | TDS receivable posting on payments (customer deducted TDS) and TDS payable on vendor payments | P2 |
| C-5 | Fixed assets and depreciation schedule | P2 |
| C-6 | Multi-currency revaluation / FX gain-loss | P2 |
| C-7 | Live Indian bank feed through an Account Aggregator partner | P2 |
| C-8 | Budgeting and cost centres / classes | P2 |
| C-9 | Full edit audit log and hard lock | P2 |
| C-10 | Year-end closing entry (income & expense → retained earnings) | P1/P2 (reports compute current-year earnings dynamically, so closing is not required to get correct statements) |
