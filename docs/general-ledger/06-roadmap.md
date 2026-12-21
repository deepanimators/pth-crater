# 06 – Roadmap after the General Ledger release

Ordered by value for a GST-registered Indian small business. Each item lists why peers treat it as standard and what must change in the platform.

## Next (P1/P2)

1. ~~**Vendors, bills and accounts payable**~~ **Done** (module `purchases`, see [../purchases/README.md](../purchases/README.md)): vendors, bills with GST lines, vendor payments, AP aging, posting `Dr Expense, Dr 1300 Input GST, Cr 2100 AP` then `Dr AP, Cr Bank`. Expenses can now carry an optional GST split (`PUT /api/v1/accounting/expenses/{id}/gst`, table `expense_taxes`) that posts Input GST. Still open: vendor advances / overpayment of bills, input GST split into 1301-1303.
2. ~~**Credit notes, debit notes and refunds**~~ **Done** (module `accounting`, migration `2026_12_25_000000_create_sales_notes_advances_expense_taxes`): tables `sales_notes`, `sales_note_items`, `sales_note_taxes`, `credit_settlements`. A credit note posts the reverse of an invoice (`Dr Sales, Dr tax payable, Cr AR`), is applied to open invoices (no journal) or refunded (`Dr AR, Cr Bank`); a debit note posts `Dr AR, Cr Sales, Cr tax payable` and is settled with a receipt. PDF with the company's own JPEG logo; GSTR-1 CDNR/CDNUR export (`GET /api/v1/accounting/sales-notes/cdnr`); Bill of Supply notes carry no tax. Still open: e-invoice (IRN) for notes, notes in foreign currency applied across currencies, a `CDNR` JSON in the portal's exact upload schema.
3. **Period lock hardening and audit log**
   - First release ships a reversible lock date and never hard-deletes journals. Next: an edit/audit log table (who changed which document and what), role-based exceptions to the lock (ERPNext-style), optional irreversible "hard lock" for auditors (Odoo-style, only on explicit request).
4. **GST filing reports**
   - GSTR-1 style summaries (B2B, B2C large/small, exports, nil-rated, credit notes) and GSTR-3B tables (3.1 outward supplies, 4 ITC). Verify the exact portal mapping before building (the portal auto-populates 3B 3.1(a)(b)(c)(e) from GSTR-1 and 3.1(d) from GSTR-2B). HSN/SAC summary. Reverse-charge handling with the "input but not due" holding account. E-invoicing/IRN is a separate project.
5. **TDS**
   - Customer-deducted TDS on payments (`Dr TDS Receivable`) with certificate tracking against Form 26AS, and TDS payable on vendor payments with challan payment entries. Rates come from configuration, not code.
6. **Live bank feeds for India**
   - Plaid does not cover Indian banks. Options: an RBI-registered Account Aggregator through a partner/TSP (consent-based, the aggregator never stores data), or bank-specific APIs. The provider interface in `BankImportService` already isolates this. Also add MT940 and CAMT.053 parsers.
7. **Year-end closing entry** (optional) and **fiscal-year management**: explicit closing journals, prior-year lock, carry-forward report.
8. **Fixed assets and depreciation**: asset register, straight-line / WDV schedules per the Income-tax Act and Companies Act, monthly depreciation journals.
9. **Multi-currency accounting**: revaluation of foreign-currency AR/bank at period end, realised/unrealised FX gain-loss accounts.
10. **Budgets, classes/cost centres, projects**: tagging journal lines; budget vs actual report.
11. **Statement reconciliation sessions**: store the statement closing balance, reconciled flag per line, reconciliation report (what was reconciled when), undo.
12. **Smarter categorisation**: payee memory (like Xero's "Memory"), optional ML suggestion trained on the company's own history; transfers between own accounts shortcut.
13. **Per-bank payment methods**: map each payment method (e.g. "Bank Transfer – SBI") to its own ledger bank account in a settings screen (first release uses defaults plus a simple mapping).
14. **Accountant access role**: read-only plus journal entry, without owner powers; export a full "accountant package" (trial balance, GL, invoices) as a zip.

## Known limits of this release

- A customer payment is applied to one invoice; any excess (or a payment without invoice) becomes a customer advance (table `payment_advances`) that is applied to invoices or refunded under Accounting → Customer Credits. Splitting one payment over several invoices at entry is not possible yet (apply the advance instead). Vendor (bill) payments still cannot exceed the bill.
- Expenses post Input GST only when a GST split is set on the expense (Accounting → Expense GST); the expense form itself has no GST fields yet.
- Combined GST tax types (e.g. "GST 18%") post to Other Taxes Payable unless named CGST/SGST/IGST.
- Reports cover one company at a time (no consolidation across Portmytech and TUC Book).
- Statement upload is limited by the host's ~64 KB request limit; the browser splits files into small batches automatically. Very large statements (> ~20,000 lines) take a few minutes.
- Backups are encrypted exports; downloading is capped at ~4.4 MB by the host (fine for current size).

## Maintenance

- Re-run the reconciliation checks in [04-design.md §8](04-design.md) after any bulk data import.
- After any migration that adds columns, reset idle pooled database connections (Neon pooled host caches plans) – see the project notes on "cached plan must not change result type".
