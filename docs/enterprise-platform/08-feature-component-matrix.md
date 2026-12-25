# 08 - Feature / component matrix and prioritised gap list

Date: 25 Dec 2026. Companion to [07-competitor-landscape.md](07-competitor-landscape.md) (profiles, sources, confidence tags). Prior art that this extends: [general-ledger/02](../general-ledger/02-competitive-research.md) section 6, [ai-enterprise/03-enterprise-readiness-gap-analysis.md](../ai-enterprise/03-enterprise-readiness-gap-analysis.md).

## How to read

- **Y** = shipped and documented; **P** = partial / plan-gated / via add-on or partner / basic; **N** = not offered; **?** none used in this grid, unknown cells are marked P or N conservatively and flagged below.
- **Competitor cells are a coarse, summary-level reading.** Evidence is search summaries plus background knowledge (tags in 07). Treat any single competitor cell as +/- one step; the *pattern* (who has e-invoice, who has approvals) is the signal. Do not quote cells externally without re-checking the vendor page.
- **TUC Book column** was read from the repo on 25 Dec 2026: `Modules/*/module.json`, `app/Services/{Accounting,Gst,Tally}`, `routes/api.php`, `app/Models`. Key facts: no IRN/e-way code anywhere; `Gstr1Service`/`Gstr3bService` produce reports only; `TallyExporter` is export-only; `TdsSection`/`TcsSection` masters with a calculate endpoint; no stock/quantity-on-hand, no payroll, no approval tables; Plaid client exists but is inert until configured; `personal_access_tokens` (Sanctum) and an inbound `webhook_inbox` exist but no outbound webhook dispatcher was found; `docs/general-ledger/08-period-lock-hardening.md` documents period lock (code path not re-verified); Bouncer roles + MFA (`UserMfa`) + hash-chained audit (`AuditLog` module); AiAssistant module is service-backed and metered (document extraction, categorisation, copilot) but marked P because it is not yet shown to be agentic.

**Column key:** TUC = TUC Book; ZB = Zoho Books; ZI = Zoho Invoice; QBO = QuickBooks Online; XER = Xero; TLY = TallyPrime; BSY = Busy; MRG = Marg; VYP = Vyapar; CLR = ClearTax; FBK = FreshBooks; SAG = Sage (Intacct/Business Cloud); ODO = Odoo; ERP = ERPNext/Frappe; NS = NetSuite; SAP = SAP Business One; INK = Invoice Ninja; CRT = Crater upstream; WAV = Wave; BIL = Bill; RZP = Razorpay/RazorpayX; KHB = Khatabook.

Reading notes on specific columns: ZI (Zoho Invoice) is invoicing-only so accounting rows are N; ClearTax is a compliance layer (rows for bookkeeping are N by design); Bill and RZP are payables/payments layers that sync to a ledger elsewhere.

## 1. Matrix

| Capability | TUC | ZB | ZI | QBO | XER | TLY | BSY | MRG | VYP | CLR | FBK | SAG | ODO | ERP | NS | SAP | INK | CRT | WAV | BIL | RZP | KHB |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| **Sales & documents** | | | | | | | | | | | | | | | | | | | | | | |
| Invoices, estimates/quotes, recurring | Y | Y | Y | Y | Y | Y | Y | Y | Y | N | Y | Y | Y | Y | Y | Y | Y | Y | Y | P | N | P |
| Credit / debit notes | Y | Y | Y | Y | Y | Y | Y | Y | Y | N | Y | Y | Y | Y | Y | Y | Y | P | N | P | N | P |
| Per-customer Bill of Supply vs Tax Invoice | Y | P | N | N | N | Y | Y | Y | Y | N | N | N | P | P | N | N | N | N | N | N | N | P |
| Online payment links / gateway on invoice | P | Y | Y | Y | Y | N | P | P | P | N | Y | Y | Y | Y | Y | P | Y | Y | Y | Y | Y | Y |
| Customer portal | P | Y | Y | Y | P | N | N | N | N | N | Y | Y | Y | Y | Y | P | Y | Y | N | Y | N | N |
| WhatsApp/SMS sending and reminders | N | P | N | N | N | P | Y | Y | Y | N | N | N | P | P | N | N | N | N | N | N | N | Y |
| **Accounting core** | | | | | | | | | | | | | | | | | | | | | | |
| Chart of accounts + manual journals (double entry) | Y | Y | N | Y | Y | Y | Y | Y | N | P | P | Y | Y | Y | Y | Y | N | N | Y | N | N | N |
| Trial balance / balance sheet / P&L / cash flow | Y | Y | N | Y | Y | Y | Y | Y | P | N | P | Y | Y | Y | Y | Y | N | N | Y | N | N | N |
| Period lock / hard close | Y | Y | N | Y | Y | Y | P | P | N | N | N | Y | Y | Y | Y | Y | N | N | P | P | N | N |
| Fixed assets / depreciation | N | Y | N | P | Y | Y | Y | P | N | N | N | Y | Y | Y | Y | Y | N | N | N | N | N | N |
| Budgets / cost centres / classes / dimensions | N | Y | N | Y | Y | Y | Y | P | N | N | N | Y | Y | Y | Y | Y | N | N | N | P | N | N |
| Multi-currency + FX revaluation | P | Y | Y | Y | Y | Y | P | P | N | N | Y | Y | Y | Y | Y | Y | Y | Y | P | Y | N | N |
| Multi-entity / multi-company | Y | Y | P | P | Y | Y | Y | Y | P | Y | P | Y | Y | Y | Y | Y | P | Y | P | Y | P | N |
| Consolidation / intercompany | N | P | N | P | P | Y | P | N | N | N | N | Y | Y | Y | Y | Y | N | N | N | P | N | N |
| **Purchases / payables** | | | | | | | | | | | | | | | | | | | | | | |
| Vendors, bills, bill payments | Y | Y | N | Y | Y | Y | Y | Y | Y | N | P | Y | Y | Y | Y | Y | Y | N | Y | Y | Y | N |
| Purchase orders + goods receipt, 3-way match | N | P | N | P | P | Y | Y | Y | Y | N | N | Y | Y | Y | Y | Y | P | N | N | Y | N | N |
| OCR / AI bill capture | P | Y | P | Y | Y | P | N | N | N | P | P | Y | P | P | Y | P | N | N | Y | Y | N | N |
| Expense claims / receipts app | P | Y | Y | Y | Y | N | N | N | P | N | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | P |
| Vendor payouts (bank/UPI/NEFT bulk) | N | P | N | P | P | P | P | N | N | N | N | P | N | P | P | P | N | N | N | Y | Y | N |
| **Inventory & operations** | | | | | | | | | | | | | | | | | | | | | | |
| Inventory (stock, valuation, batch/serial, godowns) | N | Y | N | Y | P | Y | Y | Y | Y | N | N | Y | Y | Y | Y | Y | P | N | N | N | N | P |
| Manufacturing / BOM | N | N | N | P | N | Y | Y | P | N | N | N | P | Y | Y | Y | Y | N | N | N | N | N | N |
| POS / barcode | N | P | N | Y | P | Y | Y | Y | Y | N | N | P | Y | Y | P | P | N | N | N | N | N | P |
| Projects / time tracking | N | Y | Y | Y | Y | N | N | N | N | N | Y | Y | Y | Y | Y | Y | Y | N | N | N | N | N |
| Payroll | N | P | N | Y | Y | Y | Y | Y | N | N | P | Y | Y | Y | Y | Y | N | N | P | N | Y | N |
| **India compliance** | | | | | | | | | | | | | | | | | | | | | | |
| GST tax model (CGST/SGST/IGST, HSN, RCM, ITC) | Y | Y | Y | N | N | Y | Y | Y | Y | Y | N | P | Y | Y | P | Y | N | N | N | N | P | P |
| GSTIN validation / multi-GSTIN | Y | Y | Y | N | N | Y | Y | Y | Y | Y | N | P | Y | Y | P | Y | N | N | N | N | N | P |
| GSTR-1 / 3B report generation | Y | Y | Y | N | N | Y | Y | Y | Y | Y | N | P | Y | Y | P | Y | N | N | N | N | N | N |
| GSTR filing from product (via GSP) | N | Y | P | N | N | Y | P | P | P | Y | N | N | P | Y | P | P | N | N | N | N | N | N |
| GSTR-2A/2B/IMS reconciliation + ITC matching | N | Y | N | N | N | Y | P | P | P | Y | N | N | P | Y | P | P | N | N | N | N | N | N |
| E-invoice (IRN + QR via IRP) | N | Y | Y | N | N | Y | Y | Y | Y | Y | N | N | Y | Y | Y | Y | N | N | N | N | N | N |
| E-way bill | N | Y | Y | N | N | Y | Y | Y | Y | Y | N | N | Y | Y | P | P | N | N | N | N | N | N |
| TDS / TCS computation | P | Y | N | N | N | Y | Y | P | P | Y | N | N | Y | Y | P | Y | N | N | N | N | Y | N |
| TDS/TCS return filing (24Q/26Q/27EQ) | N | P | N | N | N | P | N | N | N | Y | N | N | P | P | N | N | N | N | N | N | Y | N |
| Tally export | Y | Y | N | N | N | Y | P | P | Y | Y | N | N | P | P | N | N | N | N | N | N | Y | P |
| Tally import (vouchers/masters) | N | Y | N | N | N | Y | Y | Y | Y | Y | N | N | P | P | N | N | N | N | N | N | P | N |
| **Banking** | | | | | | | | | | | | | | | | | | | | | | |
| Statement import (CSV/OFX/MT940/PDF) | Y | Y | N | Y | Y | Y | Y | P | P | P | Y | Y | Y | Y | Y | Y | Y | N | Y | Y | Y | N |
| Live bank feeds (India AA/bank APIs) | P | Y | N | N | N | P | N | N | N | N | N | N | P | P | N | N | N | N | N | N | Y | P |
| Rules + auto-match + reconciliation | Y | Y | N | Y | Y | Y | P | P | N | P | P | Y | Y | Y | Y | Y | P | N | P | Y | Y | N |
| **Controls & security** | | | | | | | | | | | | | | | | | | | | | | |
| Approval workflows (multi-step, amount-based) | N | Y | N | P | P | P | P | P | N | P | N | Y | P | Y | Y | Y | N | N | N | Y | P | N |
| Granular RBAC / custom roles | Y | Y | P | Y | Y | Y | P | P | P | Y | P | Y | Y | Y | Y | Y | P | P | P | Y | Y | N |
| Tamper-evident audit trail / edit log | Y | P | N | Y | Y | Y | P | P | N | P | N | Y | Y | Y | Y | Y | N | N | N | Y | P | N |
| MFA / SSO | P | Y | Y | Y | Y | N | N | N | N | Y | Y | Y | Y | Y | Y | Y | Y | N | Y | Y | Y | N |
| Data export / backup | Y | Y | Y | Y | Y | Y | Y | Y | Y | P | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | P | P |
| **Platform** | | | | | | | | | | | | | | | | | | | | | | |
| Public REST API (documented, token/OAuth) | P | Y | Y | Y | Y | P | P | N | N | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | Y | N |
| Outbound webhooks / events | N | Y | Y | Y | Y | N | N | N | N | P | Y | P | Y | Y | P | P | Y | N | N | Y | Y | N |
| App store / marketplace | P | Y | Y | Y | Y | P | N | N | N | N | P | Y | Y | Y | Y | Y | N | N | P | Y | P | N |
| Low-code extensibility (custom fields, workflows, scripts) | P | Y | Y | P | P | Y | N | N | N | N | P | P | Y | Y | Y | Y | P | P | N | P | N | N |
| Native mobile app | Y | Y | Y | Y | Y | P | P | Y | Y | P | Y | P | Y | P | P | P | Y | Y | Y | Y | Y | Y |
| **AI** | | | | | | | | | | | | | | | | | | | | | | |
| AI assistant / NL Q&A over books | P | Y | N | Y | Y | P | N | N | N | P | P | Y | P | P | P | P | N | N | N | P | P | N |
| AI categorisation / document extraction | P | Y | P | Y | Y | P | N | N | N | P | P | Y | P | P | P | P | P | N | P | Y | N | N |
| Agentic actions (collections, close, anomaly) | N | P | N | P | P | N | N | N | N | N | N | P | N | N | P | N | N | N | N | P | N | N |

## 2. Prioritised gap list

Classification: **Table stakes** = most India-relevant competitors have it and customers will not switch without it; **Differentiator** = few have it or few do it well, and we have an edge (audit, modules, AI, price); **Skip** = poor fit for our segment, hosting limits (Vercel: no queues/cron, 64 KB bodies, no exec) or cost/benefit. Effort: S under 2 weeks, M 2-6, L 6+. All are modules behind licence checks per CLAUDE.md.

### 2.1 Table stakes (build; in order)

| # | Gap | Evidence | Effort | Notes / approach |
|---|---|---|---|---|
| 1 | **E-invoice (IRN + QR) and cancel-IRN** | Zoho, Tally, Busy, Marg, Vyapar, Odoo, ERPNext, NetSuite, SAP B1 all have it (07). Tally 7.2.1 extends to RCM/import purchases from Jan 2027 `[V]`. | L | Integrate a GSP/ASP API (do not become a GSP); store IRN/ack/QR on invoice; QR must render in the JPEG-only dompdf; failure queue needs an external trigger (no workers). Threshold-aware (turnover limit config). New module `gst-compliance`. |
| 2 | **E-way bill** (from invoice and standalone) | Same set as above. | M | Reuse the GSP credential store from #1. Vehicle/transporter fields, Part-B update, cancel, extend. |
| 3 | **GSTR-2B / IMS reconciliation + ITC matching** | Zoho, Tally 7.1, ClearTax, ERPNext India Compliance. We only have outward GSTR-1/3B reports. | M | Import 2B JSON (file first, API later); match to bills in Purchases; mark ITC eligible/ineligible; feeds GSTR-3B table 4. |
| 4 | **GSTR-1/3B JSON export + (later) filing via GSP** | Zoho/Tally/ClearTax file in-product; we produce reports. | S export, M filing | Ship offline-tool JSON first (low risk); filing needs GSP + OTP flow. |
| 5 | **Tally import** (masters + vouchers, XML/Excel) | Tally-centric accountants; Zoho, Busy, Marg, Vyapar, ClearTax import. We export only. | M | Migration is the sales unlock; also Zoho/QBO CSV importers. |
| 6 | **Inventory** (qty on hand, valuation, batch/expiry, godowns, stock adjustments) | Tally, Busy, Marg, Vyapar, Zoho, Odoo, ERPNext, SAP, NS, QBO. `items`/`invoice_items` carry quantity only. | L | The biggest functional hole for traders. Needs COGS posting into the GL and negative-stock rules. Own module. |
| 7 | **Approval workflows** (amount-based, multi-step) for bills, journals, expenses, credit notes | ERPNext, NetSuite, SAP, Zoho, Sage, Bill, Odoo. We have none. | M | State machine + approver roles; reuse Bouncer abilities and audit chain; notifications via email (no queue). |
| 8 | **Documented public API + API keys + outbound webhooks** | Zoho, QBO, Xero, Odoo, ERPNext, NS, Invoice Ninja. We have Sanctum tokens and an inbound webhook inbox only. | M | Versioned `/api/v1` contract, scoped keys per company, signed webhooks (invoice.created, payment.received...), delivery log with retry via cron endpoint. Also unlocks Zapier/Razorpay. |
| 9 | **Payment collection on invoice** (Razorpay / UPI link, auto-reconcile) | Zoho, QBO, Xero, FBK, Wave, Khatabook, Razorpay. TUC: P. | S-M | Payment-link + webhook -> payment record -> GL; Razorpay first. |
| 10 | **TDS return support** (Form 26Q data/FVU-ready export, challan tracking, 26AS match) | Tally P, ClearTax, RazorpayX. We have sections and computation. | M | Export-first (CSV for utility), certificate (Form 16A) PDF. |

### 2.2 Differentiators (where we can win)

| # | Opportunity | Why it differentiates | Effort |
|---|---|---|---|
| D1 | **Audited, India-aware AI**: GST/TDS "explain this entry", categorise with citations, per-action audit hash | Competitors' AI (Zia, Intuit Assist, JAX, TallyIra) is generic or not auditable; we already have the audit chain + AiAssistant module. See ai-enterprise/01 sections 4.8, 8. | M |
| D2 | **WhatsApp collections + payment link** (reminders, statement, pay-now) | Khatabook/Vyapar/Marg/Busy win on this; Zoho/Tally are weaker. Cheap for the value. | S-M |
| D3 | **Module marketplace with per-module licensing** (customers pay only for GST, Inventory, AI...) | Zoho bundles by tier; Odoo is per user; ERPNext is free but self-run. Fine-grained price fits SME. Needs the public API (#8). | M |
| D4 | **Per-customer Invoice vs Bill of Supply** (already built) | Only Tally/Busy/Marg/Vyapar do this natively; Zoho P. Market it to composition-scheme/mixed traders. | done |
| D5 | **Tamper-evident hash-chain audit + MCA audit-trail evidence export** | Tally/Zoho/ERPNext have edit logs; few offer verification + export for statutory audit. Module `AuditLog` exists. | S (packaging) |
| D6 | **Bank statement import + rules + reconciliation, India AA feed** (via RazorpayX/AA aggregator) | Tally/Zoho lead; open-source ERPs are weak. We have rules/matching; add AA (see GL doc 07). | M |
| D7 | **CA / accountant workspace** (multi-client switch, review queue, Tally-compatible export) | Xero/QBO win via accountant channel; in India CAs drive adoption. Multi-company exists; needs a practice view. | M |
| D8 | **Vendor bill AI capture -> approval -> payout (RazorpayX/UPI)** | Bill and RazorpayX show demand; no SME India tool joins capture, GST ITC check and payout. | L |

### 2.3 Skip / defer

| Item | Reason |
|---|---|
| Become a GSP/ASP ourselves | Regulated, costly; integrate ClearTax/others instead. |
| Full payroll (statutory PF/ESI/PT/TDS-192) | Large compliance surface; partner with RazorpayX Payroll or Zoho Payroll via API. |
| Manufacturing/MRP, POS hardware | Odoo/ERPNext/Busy/Marg territory; revisit only after inventory ships. |
| Consolidation / intercompany eliminations | Mid-market feature; our segment is single entities and CA firms. Revisit with multi-GSTIN branches. |
| Own payment gateway or current account | Partner with Razorpay/AA providers. |
| Fixed assets, budgets, dimensions | Defer until after approvals/inventory; cheap to add later on the existing GL (S-M each). |
| Desktop/offline client (Tally model) | Out of stack; mobile app and PWA cover field use. |
| Low-code scripting (Deluge/Frappe style) | Large attack surface on a shared Vercel runtime; module system is the safe extension path. |

### 2.4 Cross-cutting prerequisites (all of the above)

1. **A cron/queue trigger** (external scheduler hitting `InternalCronController`) is required for retries on IRN/e-way/GSTR, webhooks and reminders; Vercel has no workers.
2. **GSP credential vault** per company (encrypted; never to frontend, same rule as marketplace token).
3. **Compliance feature flags per company and per financial year** (turnover threshold, QRMP, composition) so rules change without deploys.
4. **i18n** for every new string (CLAUDE.md `scripts/i18n-check.py`), and docs update per feature.
5. **Verify before building:** GSTN rule dates (e.g., e-invoice for purchases from 1 Jan 2027 `[V]` Tally notes only; e-way enhancements reported on hold `[V]`), and competitor pricing in 07 `[3P]`.

### 2.5 Top 10 summary (rank order)

E-invoice IRN; e-way bill; GSTR-2B/ITC reconciliation; Tally import + migration tooling; inventory with COGS; approval workflows; public API + outbound webhooks; Razorpay/UPI payment links; GSTR JSON/filing; TDS return export. Differentiators to ride alongside: audited AI, WhatsApp collections, CA workspace.
