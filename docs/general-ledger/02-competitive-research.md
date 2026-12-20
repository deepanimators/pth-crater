# 02 – How other platforms do it (research)

Research done 20 Dec 2026 with web searches. Source links are listed per section. Where a source was thin or conflicting, that is said explicitly rather than guessed.

## 1. Chart of accounts

- **QuickBooks Online**: every account has an *account type* (decides which report it lands on: Balance Sheet vs Profit & Loss) and a *detail type* (sub-category, mostly organisational). Accounts can be nested as sub-accounts under a parent; sub-accounts should share the parent's detail type; Intuit suggests locking parent accounts that should not take direct postings. A regional help article states a limit of five sub-accounts per parent – this appears in one regional article only, so treat it as unconfirmed.
  - https://quickbooks.intuit.com/learn-support/en-global/help-article/chart-accounts/learn-account-types-detail-types-quickbooks-online/L2gCy0rfy_ROW_en
  - https://quickbooks.intuit.com/learn-support/en-us/help-article/chart-accounts/create-subaccounts-chart-accounts-quickbooks/L7NLrY7cd_US_en_US
  - https://developer.intuit.com/app/developer/qbo/docs/learn/learn-basic-bookkeeping/accounts
- **TallyPrime (India)**: 28 predefined ledger groups; GST ledgers live under *Duties & Taxes*; statutory *expenses* (e.g. "Rates & Taxes") must go under Indirect Expenses, not Duties & Taxes. Sales vouchers pick CGST + SGST/UTGST for local sales and IGST for inter-state.
  - https://help.tallysolutions.com/ledgers-and-groups/
  - https://help.tallysolutions.com/gst-sales-tally/
- **ERPNext** (India Compliance): GST accounts must be asset or liability accounts, never expense.
  - https://docs.frappe.io/erpnext/period-closing-voucher

**Take-away for us:** five types (asset, liability, equity, income, expense) + a subtype, unlimited parent/child nesting, system accounts that cannot be deleted/retyped, parents that can be flagged "no direct posting", GST accounts only as liability/asset.

## 2. Posting rules and GST

- **Zoho Books (India)**: intra-state supplies carry CGST + SGST, inter-state carries IGST; each tax is tracked in its own liability ledger. Reverse-charge tax is booked **Dr "Reverse Charge Tax Input but not due" (asset) / Cr IGST Payable**, and moved to the normal input account when the credit becomes available. Zoho's articles on ITC claims, offsetting input vs. output tax after GSTR-3B, and TDS exist but the search did not return their entries – we derive those from first principles below.
  - https://www.zoho.com/in/books/kb/gst
  - https://www.zoho.com/in/books/kb/gst/reverse_charge_tax_credit.html
  - https://www.zoho.com/in/books/kb/gst/apply-sgst-cgst-igst.html
- **TDS deducted by a customer** (Sec 194J/194C etc.): the deduction is an **asset (TDS Receivable)**, not an expense and not a reduction of income. Example: fee ₹30,000, customer pays ₹27,000 and deducts ₹3,000 → Dr Bank 27,000, Dr TDS Receivable 3,000, Cr Income 30,000. TDS you deduct from a *supplier* is a liability (TDS Payable). Reconcile TDS Receivable with Form 26AS / TRACES. ERPNext and Business Central India document the same treatment; the Sec 194C 1 %/2 % rates quoted from memory by the research tool were not confirmed by an authoritative page, so we do **not** hard-code rates.
  - https://cleartax.in/s/tds-journal-entry
  - https://docs.frappe.io/erpnext/booking-customer-deducted-tds-in-payment-entry-in-erpnext
  - https://learn.microsoft.com/en-us/dynamics365/business-central/localfunctionality/india/tds-calculation-for-customer
  - https://www.incometaxindia.gov.in/w/section-194j-12
- **GSTR-3B structure** (for the future GST report): Table 3.1 outward supplies (a taxable, b zero-rated, c nil/exempt, d reverse-charge inward, e non-GST); Table 4 eligible ITC (4A available, 4D ineligible). Tables 3.1(a)(b)(c)(e) auto-populate from GSTR-1, 3.1(d) from GSTR-2B. The exact GSTR-1 section → 3B mapping (B2B/B2CL/B2CS) was not in the search results; verify against the portal guide before building filing reports.
  - https://tutorial.gst.gov.in/userguide/returns/GSTR3B.htm
  - https://tutorial.gst.gov.in/userguide/returns/Create_and_Submit_GSTR3B.htm
  - https://help.tallysolutions.com/tally-prime/gst-reports/gstr-3b-report-tally/

## 3. Bank feeds and reconciliation

- **Plaid Transactions (global)**: `/transactions/sync` is cursor based – first call without a cursor, store `next_cursor`, loop while `has_more`; returns `added`, `modified`, `removed`. A pending transaction that posts arrives as *removed + added*. Listen for the `SYNC_UPDATES_AVAILABLE` webhook. Plaid does not cover Indian banks.
  - https://plaid.com/docs/api/products/transactions/
  - https://plaid.com/docs/transactions/sync-migration/
  - https://plaid.com/docs/transactions/webhooks/
- **India**: the official route is the **Account Aggregator (AA) framework** (RBI-regulated NBFC-AAs; banks, NBFCs, depositories, GSTN are Financial Information Providers; businesses are Financial Information Users; strictly consent-based; the AA may not store data). An FIU needs to be a regulated entity or work through an FIU/TSP partner – so for TUC Book the practical path is statement **file import** now, AA via a partner later. (RBI page still shows the 2025 directions as draft in one place; confirm status before relying on it.)
  - https://financialservices.gov.in/account-aggregator-framework
  - https://rbi.org.in/SCRIPts/BS_ViewMasDirections.aspx?id=12936
- **Statement file formats**: OFX (XML/SGML; each transaction in `STMTTRN`; `FITID` = bank transaction id used for de-duplication; `TRNAMT` negative = money out), MT940 (SWIFT tagged fields, `:61:` lines), CAMT.053 (ISO 20022 XML, successor to MT940). Indian banks mostly offer CSV/XLS/PDF, a few OFX/MT940 – CSV + OFX covers the common case.
  - https://wiki.gnucash.org/wiki/Online_Banking_Formats
  - https://en.wikipedia.org/wiki/MT940
  - https://docs.mollie.com/changelog/new-export-format-for-bank-statements-camt053
  - https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_1508961121.html
- **Xero reconciliation**: four mechanisms – *Rule* (bank rule), *Match* (an existing record has the same amount etc.), *Memory* (how you coded similar lines before), *Prediction* (how other users coded). It auto-reconciles only when highly confident and suggests the rest. Known weaknesses reported by users: matching is mostly by amount so a payment can pair with the wrong invoice; only the first matching bank rule is suggested; people ask for "rules only" auto-reconcile. (Community forum evidence, not official docs.)
  - https://blog.xero.com/product-updates/bank-reconciliation-evolution-at-xero/
  - https://xero.com/us/accounting-software/reconcile-bank-transactions
- **Wave / FreshBooks**: both auto-categorise but (per NerdWallet) neither lets users build custom bank rules; double-entry reports and reconciliation sit behind paid tiers; sources conflict on Wave's free-tier contents.
  - https://www.nerdwallet.com/business/software/learn/freshbooks-vs-wave
  - https://learn.g2.com/wave-vs-quickbooks-online

**Take-away for us:** import → de-duplicate by `FITID`/fingerprint → apply user rules (priority ordered, contains/starts-with/regex, direction) → suggest matches to existing payments/expenses by amount **and** date window **and** reference/name similarity (fixing Xero's amount-only weakness) → user confirms → posting. Keep a Plaid-shaped provider interface so a Plaid- or AA-backed provider can plug in without schema change.

## 4. Period locking, closing, audit trail

- **ERPNext**: *Period Closing Voucher* moves income/expense net balances into retained earnings but does **not** lock the period; *Accounts Frozen Till Date* blocks normal users; an *Accounting Period* is a selective lock that even the frozen-date exception role cannot bypass. Suggested order: approve adjustments → closing voucher → freeze.
  - https://docs.frappe.io/erpnext/period-closing-voucher
  - https://docs.frappe.io/erpnext/closing-accounting-books-in-erpnext
  - https://docs.frappe.io/erpnext/user/manual/en/accounts-settings
- **Odoo**: lock dates (current docs: one *Lock Everything* date that blocks editing and posting on or before it; admins can create temporary exceptions; a *Hard Lock* is irreversible and meant for jurisdictions requiring inalterability). Older versions also had a "tax lock date" that moves late invoices to the next open period with automatic cut-off entries. Before year-end: reconcile banks, run the tax report, reconcile balance-sheet accounts, book depreciation.
  - https://www.odoo.com/documentation/19.0/applications/finance/accounting/reporting/year_end.html
  - https://www.odoo.com/forum/help-1/how-to-deal-with-lock-dates-186025
- **India**: the Companies Act audit-trail rule (edit log, non-disableable) applies to companies using accounting software from FY 2023-24 – the ledger therefore never hard-deletes posted entries: it voids/reverses and keeps the trail. (Statement of rule is general knowledge; confirm with the company's auditor.)

## 5. Reports and cash flow

- **Indirect-method cash flow**: start with net income; add back non-cash expenses (depreciation, amortisation); subtract increases / add decreases in current assets (receivables, inventory); add increases / subtract decreases in current liabilities (payables, taxes payable); investing and financing are built from changes in long-term assets, debt and equity. Result must equal the change in cash + bank balances.
  - https://quickbooks.intuit.com/global/resources/cash-flow/operating-cash-flow
  - https://openstax.org/books/principles-financial-accounting/pages/16-3-prepare-the-statement-of-cash-flows-using-the-indirect-method
  - https://corporatefinanceinstitute.com/resources/accounting/indirect-method

## 6. Feature matrix – TUC Book before this release vs. peers

Legend: ✔ yes, ◐ partial, ✘ no. Peer columns reflect public documentation and are summarised, not exhaustive.

| Capability | TUC Book (today) | QuickBooks Online | Xero | Zoho Books (India) | ERPNext |
|---|---|---|---|---|---|
| Invoices, estimates, recurring | ✔ | ✔ | ✔ | ✔ | ✔ |
| Payments applied to invoices | ✔ | ✔ | ✔ | ✔ | ✔ |
| Expenses | ◐ (amount only, no tax/vendor) | ✔ | ✔ | ✔ | ✔ |
| Vendors / bills (AP) | ✘ | ✔ | ✔ | ✔ | ✔ |
| Credit notes / refunds | ✘ | ✔ | ✔ | ✔ | ✔ |
| Chart of accounts (hierarchical) | ✘ | ✔ | ✔ | ✔ | ✔ |
| Double-entry journals / manual journals | ✘ | ✔ | ✔ | ✔ | ✔ |
| Auto-posting of documents | ✘ | ✔ | ✔ | ✔ | ✔ |
| GST (CGST/SGST/IGST) tax types | ◐ (rates only) | ✘ (generic tax) | ✘ | ✔ | ✔ |
| GST ledgers / ITC / reverse charge / TDS | ✘ | ✘ | ✘ | ✔ | ✔ |
| Trial balance | ✘ | ✔ | ✔ | ✔ | ✔ |
| Balance sheet | ✘ | ✔ | ✔ | ✔ | ✔ |
| Income statement / P&L | ◐ (cash style PDF) | ✔ | ✔ | ✔ | ✔ |
| Cash flow statement | ✘ | ✔ | ✔ | ✔ | ✔ |
| General ledger report | ✘ | ✔ | ✔ | ✔ | ✔ |
| AR / AP aging | ✘ | ✔ | ✔ | ✔ | ✔ |
| Bank feeds (live) | ✘ | ✔ | ✔ | ✔ (India banks) | ◐ (via plugins) |
| Statement import (CSV/OFX) | ✘ | ✔ | ✔ | ✔ | ✔ |
| Bank rules / auto-categorise | ✘ | ✔ | ✔ | ✔ | ✔ |
| Reconciliation workflow | ✘ | ✔ | ✔ | ✔ | ✔ |
| Period lock / frozen date | ✘ | ✔ (closing date) | ✔ (lock dates) | ✔ | ✔ |
| Audit trail | ◐ (email logs only) | ✔ | ✔ | ✔ | ✔ |
| Multi-currency with revaluation | ◐ (base_* only) | ✔ | ✔ | ✔ | ✔ |
| Multi-company | ✔ | ◐ | ✔ | ✔ | ✔ |

This release targets every row marked ✘/◐ that is in the user's brief; the rest is in [06-roadmap.md](06-roadmap.md).
