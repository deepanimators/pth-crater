# 07 - Competitor landscape (21 platforms)

Researched 25 Dec 2026 (access date for every URL below) with web search summaries. Extends, does not repeat:
[general-ledger/02-competitive-research.md](../general-ledger/02-competitive-research.md) (COA, posting, bank feeds, period lock),
[ai-enterprise/01-market-research-ai-in-accounting.md](../ai-enterprise/01-market-research-ai-in-accounting.md) (AI features per vendor) and
[modules/01-module-system-research.md](../modules/01-module-system-research.md) (module/marketplace mechanics).
Read [08-feature-component-matrix.md](08-feature-component-matrix.md) for the side-by-side grid and gap list.

**Confidence tags.** `[V]` = seen in a search result from a vendor/official page; `[3P]` = only third-party aggregator/reseller/blog; `[KB]` = from model background knowledge, not re-verified in this pass; `[?]` = conflicting or not found. Prices move; confirm on the vendor page before quoting a customer. Search was summary-level (no full page fetches), so many cells are `[3P]`/`[KB]`.

Note: the baseline table in `ai-enterprise/01` section 2 ("AI: none, no ledger, no audit log") is stale; the repo now has Accounting, Banking, Purchases, AiAssistant and AuditLog modules (see 08).

---

## A. India-first compliance / SME tools

### Zoho Books (and Zoho Invoice)
- **Segment:** SMB to mid-market, services + trading; Zoho Invoice is the free invoicing-only product (no GL) `[KB]`.
- **Pricing (India, per organisation, ex-18% GST):** Free (turnover under Rs 25L), Standard Rs 899, Professional Rs 1,499, Premium Rs 2,999, Elite Rs 5,999, Ultimate Rs 9,999 per month `[3P]`; one reseller says Ultimate is Rs 7,999 `[?]`. Official page `zoho.com/in/books/pricing/new-pricing.html` appeared in results but figures were not confirmed from it.
- **Modules:** invoicing, bills, banking, inventory, projects/time, GST, fixed assets, budgeting, multi-currency, portals, custom functions/workflows.
- **India:** e-invoicing (IRN+QR), e-way bill (auto-detects when it is required, can push e-way details to IRP with the invoice) `[V]`; GSTR-1/3B filing, QRMP/IFF `[3P]`; TDS/TCS `[KB]`; Tally import `[KB]`. Conflict: whether free plan includes e-invoice/GSTR filing `[?]`.
- **Multi-entity / currency:** multiple organisations; multi-currency with revaluation `[KB]`.
- **Approvals / RBAC / audit:** custom approval workflows on bills/invoices on higher plans, roles + custom roles, audit trail/activity log `[KB]`.
- **API / marketplace:** REST API v3 + webhooks, Zoho Marketplace and Deluge custom functions, Zoho Flow `[KB]`.
- **AI:** Zia (see ai-enterprise/01 3.3). **Mobile:** iOS/Android. **Extensibility:** Deluge scripting, custom modules/fields, widgets, connections.
- Sources: https://www.zoho.com/in/books/eway-bill/ ; https://www.zoho.com/in/books/help/e-invoicing/functions-einvoice.html ; https://www.zoho.com/in/books/pricing/new-pricing.html ; https://itforsme.in/pricing/zoho-books-india (all 25 Dec 2026).
- **Lesson for TUC Book:** Zoho wins India SMB on "everything in one subscription at a flat per-org price incl. IRN + e-way + filing". Flat per-org pricing is the anchor we are compared with.

### TallyPrime (Tally Solutions)
- **Segment:** Indian SMB, accountants/CAs, traders and manufacturers; the incumbent desktop standard.
- **Pricing:** Silver Rs 22,500 lifetime (single PC), Gold Rs 67,500 (multi-user, single LAN) ex-GST `[V/3P]`; annual rental Silver about Rs 8,100/yr, "Rs 750/month" `[V]`; support (TSS) extra. Same features in both editions; Gold = unlimited concurrent users.
- **Features:** accounting, inventory (batch, BOM, godowns), GST, e-invoice, e-way bill, banking, payroll, multi-company, TDL customisation.
- **India:** the reference implementation. Release 7.0 added ITC reduction in IMS, one-step cancel of e-invoice+e-way+voucher, 30-day e-invoice session; 7.1 added AI document automation (TallyIra) and IMS reconciliation; 7.2.1 notes add e-invoicing for RCM and import purchases (voluntary from 15 Dec 2026, mandatory for eligible purchases from 1 Jan 2027, `[V]` from Tally release notes only; verify against the GSTN notice).
- **Multi-entity:** multi-company within one install; consolidation reports. **Currency:** multi-currency. **Banking:** reconciliation, bank statement import, ConnectedBanking (`[KB]`). **Audit:** edit log (MCA audit-trail compliant) `[KB]`. **RBAC:** security levels/users, Gold only for multi-user.
- **API/extensibility:** TDL (Tally Definition Language), XML/ODBC/JSON integration, huge CA/partner ecosystem; no webhooks, no app store in the SaaS sense. **Mobile:** companion apps (Tally on Mobile / Tally Anywhere `[KB]`).
- Sources: https://tallysolutions.com/buy-tally/ ; https://tallysolutions.com/tallyprime-total-cost-of-ownership-india (see "business-guides/tallyprime-total-cost-of-ownership-india/") ; https://help.tallysolutions.com/release-notes-tallyprime-7-2-1/ ; https://help.tallysolutions.com/tally-prime/release-notes-tallyprime-7/ (25 Dec 2026).
- **Lesson:** customers' accountants live in Tally. Import/export parity (vouchers, masters, GSTR JSON) is a switching-cost reducer. We export to Tally; we cannot import.

### Busy (Busy Infotech)
- **Segment:** Indian SME traders/distributors/manufacturers wanting desktop ERP cheaper than SAP.
- **Pricing:** about Rs 16,500 Standard / Rs 22,000 Enterprise perpetual; about Rs 8,000 per 360 days rental, ex-GST `[3P]`. A "Magic Smart" tier allows 10,000 e-way bills/e-invoices `[3P]`.
- **Features:** accounting, inventory (batch, serial, multi-godown), GST, POS, payroll, MIS, multi-company, multi-branch. IRP e-invoice and e-way integration, WhatsApp sharing `[3P]`. Tally data import `[KB]`.
- **API:** limited (APIs add-on `[KB]`). **AI:** none found `[?]`. **Mobile:** companion app.
- Sources: https://www.techbloat.com/software/busy/ ; https://itforsme.in/pricing/gst-billing-software-india (25 Dec 2026).

### Marg ERP
- **Segment:** pharma, FMCG distribution, retail, hospitals in India; strong in Tier-2/3.
- **Pricing:** conflicting: Nano Rs 5,550, Basic Rs 10,300, Silver Rs 13,900, Gold Rs 26,000 ex-GST `[3P]` vs Rs 8,100 one-time `[3P]` vs Rs 4,800-6,900/yr `[3P]` `[?]`.
- **Features:** industry editions (pharma batch/expiry, scheme/discount handling), inventory, GST, e-invoice and e-way built in `[3P]`, payroll, multi-godown, mobile order-taking app for salesmen `[KB]`.
- **API/ecosystem:** reseller-led distribution; limited public API `[KB]`.
- Sources: https://itforsme.in/pricing/marg-erp-india ; https://mybillbook.in/blog/tally-prime-vs-marg-erp/ (25 Dec 2026).

### Vyapar
- **Segment:** micro/small retailers and traders, mobile-first.
- **Pricing:** about Rs 3,420-4,399 per year (desktop+mobile Silver) `[3P]`, lower tier caps e-way bills at 10/month `[3P]`.
- **Features:** GST invoices, inventory, barcode, POS, party ledger/reminders, e-invoice and e-way (plan dependent) `[3P]`, WhatsApp sharing, multi-device sync. No true double-entry GL `[KB]`. Tally export `[KB]`.
- **Multi-entity:** multiple firms per login `[KB]`. **RBAC:** staff roles on higher plans. **AI:** minimal `[?]`. **API:** very limited.
- Sources: https://www.itforsme.in/pricing/vyapar-india ; https://www.getapp.com/finance-accounting-software/a/vyapar/ (25 Dec 2026).

### ClearTax (Clear)
- **Segment:** mid-market and enterprise finance/tax teams plus CAs; compliance-first, not a bookkeeping product (ClearTax Books exists but is minor `[KB]`).
- **Pricing:** sales-led, volume-based; aggregator figures conflict and are unreliable `[?]`. Source: https://capterra.com/p/265637/ClearTax-GST/ (25 Dec 2026).
- **Features:** GST returns (GSTR-1/3B/9), 2A/2B reconciliation and ITC matching, e-invoicing, e-way bill, TDS/TCS filing, ERP connectors (SAP, Oracle, Tally, Zoho) `[KB/3P]`. ClearTax is the preconfigured GSP in NetSuite's India SuiteApp `[V]`.
- **API:** strong; they are the compliance API that others embed (GSP/ASP). **AI:** reconciliation matching; "Clear AI" claims `[KB]`.
- **Lesson:** build vs buy for IRN/e-way/GSTR filing. A GSP/ASP API (ClearTax, Masters India, IRIS, Cygnet, etc.) is the way an SME SaaS gets there; we should not become a GSP.

### Khatabook
- **Segment:** nano/kirana merchants; ledger (udhaar) first, now GST billing, payments, loans.
- **Pricing:** free core; paid plans on request `[?]`; user claims (2.5 crore merchants) unverified `[?]`.
- **Features:** credit/debit ledger, payment reminders over WhatsApp/SMS, basic GST billing and inventory, bank feed (3P claims), payments collection `[3P]`. No accounting/compliance depth.
- Sources: https://www.capterra.com/p/197475/KhataBook/ ; https://www.softwares.com/software/khatabook (25 Dec 2026).
- **Lesson:** distribution through WhatsApp reminders and a collect-now link is what small merchants value; it is a cheap feature for us.

### Razorpay / RazorpayX
- **Segment:** payments gateway (Razorpay) plus business banking/payouts/payroll/TDS for startups and SMEs (RazorpayX).
- **Features:** current accounts with partner banks (Axis, YES, RBL, IDFC FIRST, ICICI per different pages `[V]`), bulk payouts (50,000 in one OTP claimed), vendor payments, pay TDS/advance tax/GST in-app, payroll with auto-file and pay of TDS/PF/PT/ESIC across 28 states+8 UTs, 25+ HRMS integrations `[V]`; 2-way sync with Tally, QuickBooks, Zoho Books `[V]`; "source-to-pay" and AI payouts pages `[V]`.
- **Pricing:** not found `[?]`. **API:** extensive REST + webhooks. **Role for us:** an integration partner (payment links, payouts, reconciliation), not a bookkeeping competitor.
- Sources: https://razorpay.com/x/accounting-payouts/ ; https://razorpay.com/x/current-accounts/ (25 Dec 2026).

---

## B. Global SMB accounting

### QuickBooks Online (Intuit)
- **Segment:** global SMB, accountants (ProAdvisor channel). India: no localised QBO (Intuit exited India QuickBooks) `[KB]`.
- **Pricing (US):** Simple Start $38, Essentials $85, Plus $140, Advanced $340 per month; Essentials/Plus/Advanced rose for renewals on or after 1 Aug 2026 (from $75/$115/$275) `[3P]`. Users: 1/3/5 `[3P]`.
- **Features:** invoicing, bills, bank feeds, inventory (Plus+), projects, time, payroll (separate subscription), multi-currency (Essentials+), classes/locations, budgets, recurring, approval workflows (Advanced) `[KB]`.
- **Multi-entity:** weak in QBO (QBO Advanced multi-entity; Intuit Enterprise Suite for real multi-entity) `[KB]`. **Audit:** audit log. **RBAC:** standard/custom roles (Advanced). **API:** REST/GraphQL, webhooks, OAuth; App Store with 750+ apps `[KB]`. **AI:** Intuit Assist/Intelligence agents (ai-enterprise/01 3.1). **Mobile:** yes.
- Sources: https://quickbooks.intuit.com/r/product-update/quickbooks-price-changes/ ; https://www.nerdwallet.com/article/small-business/quickbooks-pricing (25 Dec 2026).

### Xero
- **Segment:** SMB + accountants/bookkeepers in AU/NZ/UK; limited India presence (no GST engine) `[KB]`.
- **Pricing:** USD list on regional pages: Starter $32, Standard $54, Premium $82 per month from 1 Nov 2026 (up from $29/$50/$75) `[V]`; Canada rose 1 Apr 2026 `[V]`.
- **Features:** unlimited users (since 2025 `[KB]`), bank feeds with rules/match/memory/prediction (see GL doc), multi-currency (Premium), expense claims, projects, inventory (basic), payroll (regional), Xero HQ for practices.
- **API/marketplace:** open API, webhooks, 1,000+ apps in Xero App Store, strong OAuth2 developer program `[KB]`. **AI:** JAX (ai-enterprise/01 3.2). **Audit:** history & notes per record. **Approvals:** basic invoice/bill approvals.
- Sources: https://www.xero.com/ie/pricing-plans/update/ ; https://www.xero.com/hk/pricing-plans/?region=hk (25 Dec 2026).

### FreshBooks
- **Segment:** freelancers, agencies, service SMB (US/CA).
- **Pricing:** Lite $23, Plus $43, Premium $70 per month; Select custom; extra team members $11/month; client caps 5/50/unlimited `[3P, Oct 2026]`. Older $21/$38/$65 figures also circulate `[?]`.
- **Features:** invoicing, time tracking, projects, expenses, proposals, retainers, payments (own processor), basic double-entry reports; payroll via partner `[KB]`. No inventory/GST. **API:** REST + webhooks `[KB]`. **AI:** invoice/expense assist `[KB]`.
- Sources: https://saascrmreview.com/freshbooks-pricing/ ; https://www.capterra.com/p/142390/FreshBooks/pricing/ (25 Dec 2026).

### Wave
- **Segment:** US/CA freelancers and micro-businesses; owned by H&R Block.
- **Pricing:** Starter $0; Pro $19/month ($190/yr) US; no trial. From 1 Jun 2026 legacy businesses without payments/payroll migrated to Starter; automatic bank import moved to Pro `[3P/V]`. Payments about 2.9% + fixed fee; payroll add-on figures conflict ($25 base vs $40/employee) `[?]`; Wave Advisors from $149/month.
- **Features:** invoicing, double-entry bookkeeping, receipts, payments, payroll (limited states). No inventory, multi-currency on paid only `[KB]`. **API:** GraphQL public API `[KB]`. **AI:** minimal.
- Sources: https://www.waveapps.com/pricing ; https://support.waveapps.com/hc/en-us/articles/26449863006612 (25 Dec 2026).
- **Lesson:** free tier gets squeezed; Wave paywalled bank imports. Do not make automation the free hook.

### Sage (Business Cloud Accounting, Intacct, Sage 50/200, Sage X3)
- **Segment:** SMB (Business Cloud) up to mid-market (Intacct, X3). Sage India sells Sage 50 / Sage X3 via partners `[KB]`.
- **Pricing:** Intacct quote-based, "from GBP 1,200/month" `[V]`; Business Cloud Accounting tiers local (e.g. ZAR 270-490/month, 1-2 users) `[V]`; per-country price lists.
- **Features:** Intacct: multi-entity (strong), dimensions, revenue recognition, project accounting, approvals, audit trail, AP automation, consolidation; Copilot included in Intacct with Financial Intelligence agent `[V]`.
- **API:** REST/XML; Sage Marketplace. **India GST:** Sage X3/Intacct via partner packs `[KB]`.
- Sources: https://www.sage.com/master/sage-business-cloud/intacct/pricing/ (25 Dec 2026).

---

## C. ERP / platforms

### Odoo
- **Segment:** SMB to mid-market ERP, strong in services/manufacturing; huge partner base. Community (LGPL) and Enterprise.
- **Pricing (India):** about Rs 580/user/month Standard, Rs 1,080 Custom; a Rs 195 "Light User" seat reported `[3P]`; older Rs 890 `[?]`. E-invoice runs on IAP credits (20 free, then packs e.g. 1,000 for EUR 15) `[3P]`.
- **Modules:** accounting, invoicing, inventory, MRP, CRM, HR, payroll, POS, e-commerce, studio.
- **India:** l10n_in with GST, e-invoice, e-way bill (`l10n_in_ewaybill`, stock variant), TDS/TCS, GSTR reports; Odoo 20 adds Bill of Entry and deeper TDS `[3P, news]`. Odoo 19/20 AI: marketing only `[?]`.
- **Extensibility:** Python/ORM module system, Studio low-code, App Store, XML-RPC/JSON-RPC API, webhooks (automation rules) `[KB]`. **Audit/RBAC:** access groups, record rules, chatter log, hash-chained lock (see GL doc).
- Sources: https://oec.sh/odoo-pricing/india.md ; https://www.chittorgarh.com/article/odoo-20-strengthens-business-operations-with-deeper-india-specific-compliance-features/706/ (25 Dec 2026).

### ERPNext / Frappe (and Frappe Books)
- **Segment:** SMB/mid-market, services and manufacturing; open source (GPL), self-host or Frappe Cloud. Frappe Books is a separate free desktop bookkeeping app for micro-businesses `[KB]`.
- **Pricing:** no per-user pricing, pay for hosting (India page) `[V]`; Frappe Cloud tier figures not found `[?]`.
- **India:** the open-source **India Compliance** app: GST, e-invoice, e-way bill (incl. bulk JSON), GSTR-1/3B, 2A/2B reconciliation, TDS `[V]`; API calls via an India Compliance Account may cost money `[V]`.
- **Extensibility:** Frappe framework (DocTypes, custom fields, server scripts, client scripts, workflows, REST API, webhooks, Frappe Marketplace); the strongest low-code extension model in this list `[KB]`. **Approvals:** configurable Workflow engine. **RBAC:** role permissions + user permissions, field-level permlevels. **Audit:** version log per document.
- Sources: https://docs.frappe.io/erpnext/india-compliance-app ; https://frappe.io/erpnext/india (25 Dec 2026).

### NetSuite (Oracle)
- **Segment:** mid-market and enterprise, multi-subsidiary/OneWorld.
- **Pricing:** quote-only; typical base licence plus per-user, five-figure USD/year and up `[KB]`. No India localisation price found `[?]`.
- **India:** India Localization SuiteTax Engine SuiteApp integrates with GSPs and IRP (ClearTax preconfigured) for e-invoices on invoices/credit memos/cash sales/vendor credits `[V]`; e-way bill support, with an Aug 2026 enhancement reported then put on hold by GSTN advisory `[V/?]`.
- **Strengths:** OneWorld multi-entity + intercompany + consolidation, multi-currency, advanced approvals, SuiteFlow workflows, SuiteScript, SuiteTalk REST/SOAP, SuiteApp marketplace, system notes audit trail, granular RBAC. **AI:** Oracle AI features in NetSuite (see ai-enterprise/01 3.6); India-specific AI not verified `[?]`.
- Sources: https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_160007282193.html ; https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_1543359686.html (25 Dec 2026).

### SAP Business One
- **Segment:** SME/small mid-market ERP via partners; manufacturing/distribution.
- **Pricing:** no public list; cloud about USD 95-250 per named user/month, Seidor lists $188 Professional, $138 Starter Pack, $187 Financial user `[3P]`; on-prem USD 3,500-5,500 per user + 18-22% maintenance `[3P]`; India implementations Rs 14-75 lakh for 5-50 users `[3P]` (reseller-sourced). A Top10ERP "$5,000/user/month" figure is almost certainly an error `[?]`.
- **India:** GST localisation; e-invoice/e-bill since FP2102 `[V]`; e-way via add-ons/partners `[3P]`.
- **Features:** financials, inventory/MRP, sales/purchasing, banking, multi-company, approval procedures, authorisations, DI-API / Service Layer REST, SAP Store add-ons `[KB]`.
- Sources: https://help.sap.com/doc/c3f12af7d32e408da54125e07ab862e8/10.0/en-US/How_to_Work_with_GST_in_the_India_Localization_of_SAP_Business_One.pdf ; https://seidor.com/en-us/blog/sap-business-one-pricing (25 Dec 2026).

---

## D. Open-source invoicing

### Invoice Ninja
- **Segment:** freelancers/small agencies; self-host or hosted; the most active open-source invoicing app.
- **Pricing:** Free, Pro about $14/month, Enterprise about $18/user/month; a top "premium/white-label" tier reported at $280-300/month after a 1 Jul 2026 increase (figures conflict) `[3P/?]`. White-label licence is a self-host option `[KB]`.
- **Features:** invoices, quotes, recurring, expenses, tasks/time, vendors/POs, credits, payment gateways (many), client portal, custom fields, bank feeds (Yodlee/Nordigen) `[KB]`, e-invoicing for EU (Peppol, ZUGFeRD) `[KB]`. No GL or India GST.
- **API:** full REST v5 + webhooks, mobile apps, plugin-ish "templates/custom modules" `[KB]`. API v5 details not verified in this pass `[?]`.
- Source: https://invoiceninja.com/pricing-plans/ ; https://costbench.com/changelog/invoice-ninja-price-increase-2026-07/ (25 Dec 2026).

### Crater (upstream: crater-invoice / crater-invoice-inc)
- **Segment:** self-hosted invoicing for freelancers; our code base origin (Laravel + Vue).
- **State:** upstream looks inactive: issue threads call it dead and a fork maintainer says they will continue `[3P]`; no recent release history found `[?]`. Source: https://www.github.com/crater-invoice/crater/issues/1254 (25 Dec 2026). Marketplace/modules story is in modules/01.
- **Features (stock):** invoices, estimates, payments, expenses, recurring, multi-currency, taxes, custom fields, roles, REST API, Android/iOS apps. No GL, no India compliance. TUC Book has diverged heavily (GL, GST, banking, purchases, audit, MFA).

### Bill (formerly Bill.com)
- **Segment:** US SMB and accountants; AP/AR automation and spend.
- **Pricing:** Essentials $49, Team $65, Corporate $89 per user/month; Enterprise custom `[3P, Nov 2026]`.
- **Features:** invoice capture (OCR/AI), approval workflows (basic on Essentials, advanced on Team+), 2/3-way match (procurement add-on), vendor portal, ACH/check/international payments, multi-entity (Team+), sync to QBO/Xero/NetSuite/Sage, API `[3P/KB]`. No GL (syncs to the accounting system of record).
- Sources: https://www.corpay.com/resources/blog/bill-com-pricing ; https://www.bill.com/product/pricing (25 Dec 2026).

---

## E. Competitive takeaways (full list in 08)

1. **India table stakes are now: IRN/e-invoice, e-way bill, GSTR filing/reconciliation (2B/IMS), TDS/TCS, Tally in/out.** Zoho, Tally, Busy, Marg, Vyapar, Odoo, ERPNext, NetSuite and SAP B1 all list e-invoice. Nearly all of them integrate a GSP/ASP rather than being one.
2. **Pricing anchors:** Rs 750-1,500/month (Tally rental, Zoho Standard/Pro) per org; Vyapar about Rs 3-4k/yr. Our paid-module model must sit under Zoho Professional (Rs 1,499) for a comparable bundle.
3. **Extensibility moat:** ERPNext (DocTypes, workflows, webhooks), Odoo (modules/Studio), Zoho (Deluge), Xero/QBO (OAuth + app stores). TUC Book has a module kernel and signed marketplace webhooks but no public developer API/webhook contract.
4. **AI is converging on:** document capture, bank categorisation, natural-language Q&A, collections. Tally (TallyIra), Zoho (Zia), Intuit, Xero (JAX), Sage Copilot, Bill all ship it; AI alone is no longer a differentiator, but audited, India-aware AI (GST/TDS explain) is.
5. **Free-tier erosion** (Wave paywalled bank import; Invoice Ninja and QBO raised prices; Xero raising Nov 2026) supports a modest-price, module-based model.

## Sources not fetched / open items
- No official page was fully fetched; all figures need a vendor-page check before external use.
- Not researched: Zoho Invoice specifics, Frappe Cloud prices, Razorpay pricing, Khatabook paid plans, Sage India, Crater upstream release history.
