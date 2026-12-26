# 23. TUC Book vs TallyPrime: feature comparison, import fidelity, migration playbook, gap roadmap

Date: 26 Dec 2026 (importer fidelity update the same day: sections 2, 2.1, 6 and 9 marked CLOSED where the code now does it). Branch of record: `worktree-agent-ad81dc618ffc43172` (docs only, no app code changed).
Companion to `07-competitor-landscape.md` and `08-feature-component-matrix.md`.

**Important correction to doc 08.** Doc 08 was written on 25 Dec 2026 and still says "no IRN/e-way code anywhere", "Tally import: N",
"inventory: N", "approvals: N". Since then the repo gained `Modules/GstCompliance`, `Modules/TallyImport`, `Modules/Inventory`,
`Modules/Approvals`, `Modules/PaymentLinks`, `Modules/PublicApi`, `Modules/AiAssistant` (docs 15-18, 21). This document reflects the
code as it is now and supersedes the TUC column of doc 08 where they differ.

## 0. Method, sources and confidence

* **Tally claims** cite a URL from the source table below. Research was done 26 Dec 2026 with web search plus page fetches of
  Tally's own help site. Where a feature could only be confirmed from a third-party page, or not at all, it is marked
  **(unverified)**. Release numbers come from Tally's "features release wise" page [T1] and release notes [T2][T3].
* **TUC Book claims** cite `file:line` read from this worktree on 26 Dec 2026. "Code-done" means written and sqlite-tested but never run
  against a real GSP / portal / Postgres production path (doc 16:3, 156-168; doc 21:1).
* Status words: **present** (works, in production or code-done and equivalent), **partial** (part of the feature, or code-done but not live,
  or API only with no UI), **missing**, **better** (TUC Book does it better than Tally for the stated reason).
* Severity = how likely a Tally-using customer is to refuse to migrate without it: **Critical / High / Medium / Low**.
  Effort: **S** (<1 week), **M** (1-4 weeks), **L** (>4 weeks or needs a vendor/regulatory step).
* Not researched / not confirmed: Tally "Audit" (auditor verification) features, Tally LIFO/standard-cost valuation lists, Tally price-level
  official help page, a native Tally mobile app. See section 7.

### Tally sources

| Id | URL | Used for |
|---|---|---|
| T1 | https://help.tallysolutions.com/tallyprime-features-release-wise/ | release in which each feature appeared (1.0 to 7.2.1) |
| T2 | https://help.tallysolutions.com/tally-prime/release-notes-tally-prime/release-notes-tallyprime-7-1/ | Release 7.1 (20 May 2026) |
| T3 | https://help.tallysolutions.com/tally-prime/release-notes-tallyprime-7/ and https://tallysolutions.com/?p=183257 | Release 7.0 |
| T4 | https://help.tallysolutions.com/tally-prime/taxation-compliance/tracking-modifications/ | Edit Log |
| T5 | https://help.tallysolutions.com/tally-prime/accounting/voucher-types-tally/ and https://tallysolutions.com/business-guides/accounting-vouchers-in-tally/ | voucher types, optional vouchers, delivery/receipt notes, stock journal |
| T6 | https://help.tallysolutions.com/tally-prime/financial-controlling/cost-centre-or-profit-centre-tally/ and https://help.tallysolutions.com/budgets/ | cost centres, categories, budgets |
| T7 | https://help.tallysolutions.com/tally-prime/accounting/multi-currency/ and https://help.tallysolutions.com/tally-prime/accounting/currency-in-tallyprime-faq/ | multi-currency, forex gain/loss |
| T8 | https://help.tallysolutions.com/tally-prime/banking-utilities/banking-cheque-printing-tally/ , https://help.tallysolutions.com/payment-advice/ , https://tallysolutions.com/tally/banking-in-tallyprime | cheque printing, payment advice, reconciliation, post-dated cheques |
| T9 | https://help.tallysolutions.com/tally-prime/accounting-financial-reports/ratio-analysis-tally/ , https://help.tallysolutions.com/tally-prime/accounting-financial-reports/funds-flow-report-tally/ , https://help.tallysolutions.com/tally-prime/accounting-financial-reports/accounting-financial-reports-tally/ | ratio analysis, fund flow, cash flow, report catalogue |
| T10 | https://help.tallysolutions.com/security-user-management-in-talllyprime/ and https://help.tallysolutions.com/tally-prime-server/application-configuration-tallyprime-server/security-configuration-in-tallyprime-server | security levels, back-dated voucher control, TallyPrime Server |
| T11 | https://help.tallysolutions.com/tally-prime/payroll/ and https://help.tallysolutions.com/tally-prime/payroll-transactions/pf-payment-tally/ | payroll, PF/ESI/PT |
| T12 | https://help.tallysolutions.com/xml-integration/ and https://help.tallysolutions.com/developer-reference/integration-capabilities/method-specific-integration/xml/ | XML envelope, BILLALLOCATIONS.LIST, ODBC, HTTP port 9000 |
| T13 | https://help.tallysolutions.com/tally-prime/accounting/interest-calculation-tally/ | interest calculation (simple/advanced/compound) |
| T14 | https://help.tallysolutions.com/receivables-payables-tracking-methods/ and https://tallysolutions.com/tally/bill-wise-details-report-in-tally-prime/ | bill-wise: New Ref / Agst Ref / Advance / On Account |
| T15 | https://help.tallysolutions.com/schedule-iii-for-division-i-release-note/ and https://tallysolutions.com/tally/generate-schedule-iii-division-i-financial-statements-tallyprime/ | Schedule III add-on |
| T16 | https://help.tallysolutions.com/manufacturing/ and https://help.tallysolutions.com/tally-prime/inventory/manage-inventory-in-manufacturing-tally/ | BoM, manufacturing journal, stock journal between godowns |
| T17 | https://tallysolutions.com/us/blogs/inventory and https://tallysolutions.com/us/features/inventory-management/ | batches, godowns, groups, categories |
| T18 | https://tallysolutions.com/accounting-software/ai-accounting-software/ (cited by `docs/ai-enterprise/01-market-research-ai-in-accounting.md:93`) | Docs by Ira, ledger prediction (partly unverified there) |
| T19 | https://www.trustradius.com/products/tallyprime/details | price levels/price lists (THIRD PARTY, unverified against Tally) |

### Repo shorthand

D14 = `docs/enterprise-platform/14-platform-security-features.md`; D15 = `.../15-public-api.md`; D16 = `.../16-gst-compliance.md`;
D17 = `.../17-imports-payments-approvals.md`; D18 = `.../18-inventory-and-ai.md`; D21 = `.../21-final-status-and-gap-register.md`;
D04 = `.../04-mobile-audit.md`; D05 = `.../05-security-and-compliance-audit.md`; D08 = `.../08-feature-component-matrix.md`;
GL03 / GL06 = `docs/general-ledger/03-gap-analysis.md` / `06-roadmap.md`; AL = `docs/audit-log.md`; API = `routes/api.php`;
RS = `app/Services/Accounting/ReportService.php`; IS = `Modules/TallyImport/Services/ImportService.php`; TP = `Modules/TallyImport/Support/TallyParser.php`;
TX = `app/Services/Tally/TallyExporter.php`.

## 1. Feature-by-feature matrix

### 1.1 Vouchers and accounting core

| # | Tally feature | Tally release / source | TUC Book | Evidence | Severity | Effort |
|---|---|---|---|---|---|---|
| 1 | Hierarchical chart of accounts, groups, ledgers | 1.0 [T1] | present (no Tally "primary group" concept; accounts have type+subtype+parent) | GL03:12; IS:37-50; RS:307-309 | Low | S |
| 2 | Journal voucher | core [T5] | present (balanced, sequential JE numbers, void, reverse) | API:375-385; GL03:13 | Low | S |
| 3 | Sales voucher (tax invoice) | core [T5] | present, per-customer Invoice vs Bill of Supply | CLAUDE.md Product rules; D08:22 | Low | S |
| 4 | Purchase voucher (bill) | core [T5] | present (module `purchases`) | GL06:7; `Modules/Purchases/module.json` | Low | S |
| 5 | Receipt voucher | core [T5] | present, but invoice-linked; ad-hoc receipt against any ledger via bank categorisation or journal | GL03:25; GL06:28 | Medium | M |
| 6 | Payment voucher | core [T5] | partial: bill payments, expenses, bank-line categorisation; no free "pay any ledger" voucher with multi-ledger split | API:385-399; GL03:24 | Medium | M |
| 7 | Contra voucher (cash/bank transfers) | core [T5] | partial: possible as journal; "transfers between own accounts shortcut" is still on the roadmap | GL06:22 | Medium | S |
| 8 | Credit note / Debit note (sales side) | core [T5] | present (`sales-notes`, CDNR-ready, credit settlements) | API:387-395; GL06:8 | Low | S |
| 9 | Debit note / credit note on purchases (vendor credit) | core [T5] | missing (2B CDN matching reports these as `missing_in_books`) | D16:107-108 | High | M |
| 10 | Sales Order / Purchase Order vouchers | core [T5] | partial: estimates and estimate-to-invoice exist; no PO or sales-order stage | API:323-331; D08:37; `Modules/Purchases/module.json` description | High | M |
| 11 | Delivery Note / Receipt Note / Rejection In-Out | core [T5] | missing (inventory has movements, not document vouchers) | D18:56-58 | Medium | M |
| 12 | Stock Journal (godown transfer, consumption) | core [T16] | partial: transfer and adjustment movements exist, no consumption/production journal | D18:56-58, 63 | Medium | M |
| 13 | Optional vouchers and Memorandum vouchers | core [T5] | missing (approvals hold a document out of the ledger, which is a different feature) | D17:81-88 | Low | M |
| 14 | Reversing Journal (auto-reverse on a date) | core [T5] | partial: manual `reverse` endpoint, no auto-reversal date | API:379 | Low | S |
| 15 | Voucher classes, custom voucher types and numbering series | core [T5] | partial: INV/BOS shared sequence; no user-defined types | CLAUDE.md Product rules | Medium | M |
| 16 | Bill-wise details (New Ref / Agst Ref / Advance / On Account) | core [T14] | partial: payment applied to one invoice, excess becomes an advance, credit settlements; no free bill references on arbitrary ledgers/journals | GL06:28; API:387-395 | High | L |
| 17 | Post-dated vouchers/cheques | [T8] | missing | no code found (grep 26 Dec) | Low | M |
| 18 | Interest calculation on overdue bills (simple/advanced/compound) | [T13] | missing | no code found (grep 26 Dec) | Medium | M |
| 19 | Cost centres and cost categories | core [T6] | missing (roadmap C-8) | GL03:57 | High | L |
| 20 | Budgets and controls | core [T6] | missing | GL03:57 | Medium | M |
| 21 | Multi-currency with forex gain/loss | core [T7] | partial: per-document `exchange_rate` and base amounts; no period-end revaluation or gain/loss accounts | RS:729; `app/Services/Accounting/SalesNotePostingService.php:88`; GL03:56 | Medium | L |
| 22 | Back-dated entry restriction / period lock | [T10] | present (single `accounting_lock_date`, enforced in `LedgerService`) | GL03:35; `docs/general-ledger/08-period-lock-hardening.md` | Low | S |
| 23 | Year-end close / carry-forward | core | partial: reports compute current-year earnings dynamically, no closing entry | GL03:58; RS:344-346 | Low | M |
| 24 | Fixed assets register / depreciation | not researched in Tally sources | missing in TUC (journals only) | GL03:54; GL06:18 | Medium | M |
| 25 | Consolidation of group companies | not verified in Tally sources (D08:34 says Y, `[V]` unconfirmed) | missing | GL06:31 | Low | L |

### 1.2 Audit, security, platform

| # | Tally feature | Tally release / source | TUC Book | Evidence | Severity | Effort |
|---|---|---|---|---|---|---|
| 26 | Edit Log (who changed what, masters and vouchers) | 2.1 [T1][T4]; Summary with drill-down 6.1 [T1] | **better**: append-only hash chain, `verify`, export, per-record history, IP/user-agent/request id; caveat: bulk query-builder writes and auto-posted journals are not logged on their own | AL:1-5, 15-30; API:432-446 | n/a (advantage) | S (packaging) |
| 27 | Security levels / user roles (Owner, Data Entry, custom) | [T10] | present: Bouncer abilities, custom roles, module abilities; legacy fallback still on | D14:1-5; D21:27 | Low | S |
| 28 | MFA / SSO | not found in Tally sources (D08:67 marks Tally N, unverified) | partial: TOTP MFA exists but OFF by default and not enforced; no SSO; mobile cannot complete MFA | D05:32; D04:32 | Medium | M |
| 29 | Multi-company | core [T10] | present (tenant per company, header `company`, Postgres RLS as second wall, code-done and off by default) | D14:16-63; D08:33 | Low | S |
| 30 | TallyPrime Server / LAN multi-user | [T10] | **better**: cloud multi-user by design, no server install | CLAUDE.md (Stack) | n/a | n/a |
| 31 | Backup (Auto Backup, TallyDrive) | 7.0 [T1][T3] | present: in-app AES-encrypted export to private R2 bucket; Neon PITR not verified | CLAUDE.md Database rules; GL03:44 | Low | S |
| 32 | Integration: XML over HTTP, ODBC, JSON import/export | XML [T12]; JSON 7.0 [T1] | **better** for modern integration: documented REST API with scoped keys, idempotency keys, signed outbound webhooks (code-done, not deployed) | D15:1-16, 34-98 | n/a | n/a |
| 33 | Excel import with templates | 4.0 [T1] | missing (only bank-statement CSV/OFX import) | GL03:22; IS (XML/JSON only) | High | M |
| 34 | Dashboards | 4.0 [T1] | present | `resources/scripts/admin/views/dashboard` | Low | S |
| 35 | WhatsApp for Business | 4.0 [T1] | missing | D08:25 | Medium | M |
| 36 | OAuth e-mailing | 7.1 [T2] | present via SES (different mechanism) | CLAUDE.md (Stack) | Low | S |
| 37 | Invoice print templates, logos, watermarks | 7.1 [T2] | partial: 3 invoice templates, company logo only | D16:76; CLAUDE.md Product rules | Low | M |
| 38 | Digital signature on PDFs | 2.1 [T1] | missing | none found | Low | M |
| 39 | Mobile | Tally: mobile-responsive browser reports 2.0 [T1]; no native app found (unverified) | **better** (native Expo app, web is responsive); caveat: Expo SDK 42 needs a platform upgrade | `mobile/`; D04:62 | n/a | L (upgrade) |
| 40 | AI: document-to-voucher, ledger prediction | Docs by Ira 7.x [T2][T18, partly unverified] | partial: copilot, bill extraction, proposals with human confirm, PII redaction, budget caps; API only, no UI, OCR provider is a fake | D18:68-109 | Medium | L |
| 41 | Payroll with PF/ESI/PT, Form 24Q/16 | core; 24Q/16 updates 6.0 [T1][T11] | missing (deliberately deferred: partner) | D08:46, 117 | Medium | L |

### 1.3 GST, TDS/TCS and compliance

| # | Tally feature | Tally release / source | TUC Book | Evidence | Severity | Effort |
|---|---|---|---|---|---|---|
| 42 | GST tax model, HSN, multi-GSTIN, RCM, ITC | multi-GSTIN 3.0 [T1] | present | D16:18-19; D08:48-49 | Low | S |
| 43 | e-Invoice (IRN + QR) | 1.1 [T1] | **partial**: payload builder, validation, cancel, SVG QR on PDF, outbox; NEVER run against a GSP/IRP, vendor adapters are inert skeletons | D16:3, 36, 56-82, 158 | **Critical** | M (vendor sandbox, certification) |
| 44 | e-Invoice sandbox practice mode | 1.1.4 [T1] | missing (FakeGsp is for tests only) | D16:35 | Low | S |
| 45 | e-Way Bill (standalone and with e-invoice) | 2.0 / 3.0.1 [T1] | partial: Part A/B, vehicle, extend, cancel, validity sweep; not live | D16:84-95 | **Critical** | M |
| 46 | Cancel e-invoice, e-way bill and voucher together | 7.0 [T3] | missing (cancel flows exist separately; invoice edit/delete is not blocked after IRN) | D16:74, 81-82 | Medium | S |
| 47 | e-Invoice for RCM purchases / imports | 7.2.1 banner [T1]; date unverified | missing | D16:61-65 (B2B outward only) | Low | M |
| 48 | Connected GST: file GSTR-1/3B from the product | 5.0 [T1] | missing (offline JSON only; filing through GSP not built) | D16:117-122; D08:51 | **Critical** | L |
| 49 | GSTR-1 / GSTR-3B reports and offline JSON | JSON 3.0.1 [T1] | partial: reports present and free; JSON has a placeholder `hash`, validator reports it on purpose; portal upload unverified | D16:117-122, 198 | High | S |
| 50 | GSTR-2A/2B reconciliation | 3.0 [T1] | partial: b2b + cdnr only; five match levels; no vendor credit notes to match against | D16:97-115 | High | M |
| 51 | IMS (accept/reject/pending, reset, recompute 2B) | 6.1 [T1]; ITC reduction 7.0 [T3] | partial: accept/reject/pending pushed through GSP outbox, not live; no reset/recompute | D16:112-115 | High | M |
| 52 | Online GSTIN / HSN validation, supplier details by GSTIN | 2.0 [T1]; 7.1 [T2] | partial: format + check-character validation offline, no portal lookup | D16:62-63; API:449 | Low | S |
| 53 | HSN summary split B2B/B2C (Apr 2025) | 6.0 [T1] | present in GSTR-1 report HSN section (not verified against portal) | D16:119-121 (validator checks HSN/UQC) | Medium | S |
| 54 | TDS: sections, thresholds, 194Q, challans | 194Q 5.0 [T1] | partial: sections, compute, challans, 26Q data/CSV; no FVU file, no 194Q-specific automation verified, **GL posting of TDS open** | D16:124-137; `config/tax_india.php:4-20` | High | M |
| 55 | TDS/TCS returns 24Q/26Q/27EQ, new e-TDS forms | 6.0 [T1]; Forms 138/140/143/144 in 7.1 [T2] | partial: 26Q data only; 24Q/27EQ missing; new forms missing | D16:133-137; D08:56 | Medium | M |
| 56 | TCS calculation | 1.1.4 [T1] | partial: TCS section masters and `calculate` endpoint | API:465-469 | Medium | M |
| 57 | e-Payments / Connected Banking (18+ banks) | 2.0 / 6.0 [T1]; 7.0 PrimeBanking [T3] | missing (payouts N, live feed partial via Plaid which does not cover India) | D08:40, 61; GL03:23 | Medium | L |
| 58 | Payment Request (links/QR) with status tracking | 3.0 [T1] | **better**: Razorpay links with signed webhooks, partial payments, exactly-once posting, refund status; per-company keys; caveat: code-done, real gateway call never tested | D17:48-77, 109-110 | n/a | S (live test) |
| 59 | Bank reconciliation | 6.0 enhanced [T1] | present (rules, auto-categorise and match suggestion are a plus); no reconciliation sessions with closing balance | GL03:26; GL06:21 | Medium | M |
| 60 | Cheque printing and payment advice | [T8] | missing | no code found (grep 26 Dec) | Medium | M |

### 1.4 Inventory

| # | Tally feature | Tally release / source | TUC Book | Evidence | Severity | Effort |
|---|---|---|---|---|---|---|
| 61 | Stock items, groups, units, HSN/GST on stock item | 3.0 [T1] | partial: stock tracking is a switch on `items`; no stock groups/categories; units are items' existing units | D18:15-25 | Medium | M |
| 62 | Godowns / locations | [T17] | present (warehouses) | D18:19 | Low | S |
| 63 | Batches with expiry, serial/tracking | [T17] | present (batch FEFO, serials) | D18:22, 32 | Low | S |
| 64 | Valuation methods | Tally list of methods not verified here | partial: FIFO and weighted average only | D18:27-32 | Medium | M |
| 65 | Bill of Materials and manufacturing journal (by-products, scrap) | [T16] | missing (deliberately deferred) | D18:63; D08:118 | Medium | L |
| 66 | Price levels / price lists | only third-party source [T19] (unverified) | missing | none found | Medium | M |
| 67 | Zero-valued entries, free items | help page title only; semantics not verified | unverified in TUC (no test found) | n/a | Low | S |
| 68 | Sales returns restock, landed cost, stock take | [T17] partial | missing | D18:61-63 | Medium | M |
| 69 | Stock Summary / valuation / ageing / reorder reports | core | partial: ledger, valuation, ageing, reorder reports (API only, no UI) | D18:56-58, 104 | High | M |
| 70 | Invoice-to-COGS posting | core | present (Dr COGS / Cr Inventory on invoice; bill reclass) | D18:34-48 | Low | S |

### 1.5 Counts (rows 1-70, counted by script from the TUC Book column)

**present 18, partial 24, missing 22, better 5, unverified 1** (total 70). "Better" rows: 26 (audit chain), 30 (server-less multi-user), 32 (API/webhooks), 39 (mobile), 58 (payment links).

## 2. Voucher-type mapping and what the Tally importer does

Importer facts: `IS:32` accepts exactly `sales, purchase, receipt, payment, journal, contra`; anything else returns `skipped` with a note (IS:587-589).
Every accepted voucher becomes **one balanced journal entry** (`source_type = tally_voucher`) via `LedgerService::replaceForSource` (IS:644-662). It does **not**
create TUC Book invoices, bills, payments, credit notes, stock movements or bank transactions. The XML reader pulls only GUID, voucher type, number, date,
narration, party ledger and the ledger lines (`ISDEEMEDPOSITIVE` decides Dr/Cr), TP:107-153. Party-ledger lines are posted to the AR (1200, customer tagged) / AP (2100) system accounts resolved through `AccountResolver::system()` (26 Dec: no longer hard-coded codes).

| Tally voucher type [T5] | Importer today | Lands in TUC Book as | Fidelity risk |
|---|---|---|---|
| Sales | imported | journal entry (AR customer-tagged / sales / GST ledgers) | **High**: no invoice document, so invoice list, AR aging (reads `invoices`, RS:727-738), GSTR-1, e-invoice and payment links do not see it; GL AR and AR aging will disagree |
| Purchase | imported | journal entry (vendor-tagged AP 2100) | High: no bill, so AP aging (reads `bills`), GSTR-2B matching (reads `bills`, D16:104) and ITC do not see it |
| Receipt | imported | journal entry | High: not linked to an invoice; invoice stays "due" while GL AR is reduced |
| Payment | imported | journal entry | High: same, for bills |
| Journal | imported | journal entry | Low: exact fit |
| Contra | imported | journal entry (cash/bank both sides) | Low; bank-account statement matching will not know these lines |
| Credit Note / Debit Note | **CLOSED 26 Dec: imported** | journal entry posted as written (credit note: Dr sales return / Dr tax, Cr customer AR; debit note: Dr vendor AP, Cr purchase return / tax), the exact direction of `SalesNotePostingService::buildNoteEntry` | Medium: still journals, not `sales_notes` documents (GSTR-1 CDNR and 2B CDN matching do not see them); sales credit note against a vendor etc. is posted as written and flagged in the dry run |
| Delivery Note / Receipt Note / Rejection In/Out | skipped, **now counted per type in the dry run and run result (`skipped`) and in the error report** | nothing | Low accounting impact (non-accounting vouchers), High stock impact |
| Stock Journal / Manufacturing Journal | skipped, listed with counts as above | nothing | Medium (stock quantities) |
| Sales Order / Purchase Order | skipped, listed with counts as above | nothing | Medium (open orders lost) |
| Memorandum / Optional / Reversing Journal | skipped | nothing | Low; optional vouchers are not in Tally's books either [T5] |
| Payroll | skipped | nothing | Medium, no payroll module |

### 2.1 Master and data fidelity risks

| Item | What the importer does | Risk |
|---|---|---|
| Ledger groups | Tally primary groups are skipped; user groups become header accounts `T00001...` with type from the parent chain (IS:37-50, 416-449); unknown chain is an error until `mapping.group_types` is set | Group hierarchy preserved, but TUC Book accounts have only 5 types, so Tally's Dr/Cr nature, "Nett Debit/Credit Balances" flags and Schedule III grouping are lost; Capital vs Reserves both map to `equity` |
| Ledger to party | Sundry Debtors chain becomes Customer, Sundry Creditors becomes Vendor (IS:684-701); a name match links instead of duplicating | Customers created from ledgers have no credit period, state code, GST treatment (only `gstin`, email, phone, address are read, TP:58-78); a customer under another group (e.g. Branch/Divisions, Loans & Advances) is an account, so customer-tagging is lost |
| Opening balances | **CLOSED 26 Dec.** Opt-in (`post_opening_balances`), dated at `mapping.opening_date`, default the export's `BOOKSFROM`. Account ledgers: Dr/Cr vs Opening Balance Equity. Customers (and vendors with bill detail, or debit openings): journal on the AR / AP system account (customer tagged) vs Opening Balance Equity. Vendor credit balances without bill detail keep `vendors.opening_balance`. Sign rule verified against Tally's documentation, see section 9 | Low. Residual: no multi-currency opening (forex amount lost) |
| Bill-wise details | **CLOSED 26 Dec.** Ledger-master `BILLALLOCATIONS.LIST` (opening bills: reference, date, credit period, amount) and voucher `BILLALLOCATIONS.LIST` (New Ref / Agst Ref / Advance / On Account) are parsed and stored per reference in `tally_ledger_lines`; the AR / AP aging reports add them (section 9.3) | Medium: bills are references on journal lines, not `invoices`/`bills` documents (no payment links, e-invoice, GSTR); an `Agst Ref` that names a bill outside the export stays as a negative item |
| GST ledgers | **CLOSED 26 Dec.** `Duties & Taxes` ledgers (by `GSTDUTYHEAD`/`TAXTYPE`, falling back to name) map onto the system accounts: CGST 2200, SGST/UTGST 2210, IGST 2220, TDS 2230, TCS and Cess 2240, any "Input"/ITC ledger 1300, round-off 4950; shown in the dry-run `preview.tax_mapping`, overridable per ledger with `mapping.tax_map`. Unrecognised duties stay plain liability accounts | Medium: GSTR-3B still reads documents, so imported months are not in it (unchanged, see P0-1); RCM and Cess-input have no dedicated system account (Cess input goes to 1300) |
| Stock items | Name, parent, base unit (matched by name only, never created), rate (first token of `RATE`), HSN, description (IS:542-582, TP:80-98) | Medium: no opening quantity/value, no batches, godown, stock groups, alternate units, GST rate; inventory valuation starts empty |
| Units | Matched by name in `units`; unmatched leaves `unit_id` null (IS:564-571) | Low |
| Godowns, batches, cost centres, cost categories, budgets | Not parsed (no tags read) | Medium to High: dimensions disappear; allocation to cost centres in voucher lines is dropped silently |
| Narration | Kept (200 chars in line memo, 120 in header memo, IS:625, 650) | Low: truncated |
| Multi-currency | Not handled: amounts parsed with `TallyDecimal::minor` which reads the first number of a string like `$100 @ 83` (TallyDecimal.php:13-29) | High for forex companies: foreign amount/rate lost, forex gain/loss ledgers imported as plain accounts |
| Voucher dates/numbers | Date `YYYYMMDD` parsed; Tally voucher number is stored only in the memo; GUID used for idempotency | Low; original numbering is not a first-class field |
| Re-import | Idempotent by payload hash (IS:22-27); a changed voucher replaces its journal | Good |
| Period lock | Imports go through `LedgerService` and respect the lock date | Set the lock after the migration cut-over, not before |
| Scale | 40 KB chunks, 5000-record dry run, run in bounded batches (IS:30-31; D17:14-24) | Large companies (100k+ vouchers) need many requests; no UI exists (D17:104-107) |
| Tally JSON | Flat schema only, not Tally Prime native JSON (D17:113); native JSON is a 7.0 feature [T1] | Medium |
| Tests | Hand-written samples, no recorded real Tally export | Unverified against production data |

## 3. Report catalogue: Tally vs TUC Book

| Tally report | Source | TUC Book | Evidence | Notes on conventions |
|---|---|---|---|---|
| Trial Balance (Dr/Cr columns, group drill-down) | [T9] | present | RS:209; API:401-402; `accounting/reports/TrialBalance.vue` | Debit/credit columns, optional tree; total check; no Tally "Opening / Transactions / Closing" three-column layout |
| Balance Sheet | [T9] | partial | RS:301-361, 367 | Sections: current assets, fixed assets, current liabilities, long-term liabilities, equity. Balances use **normal-balance** sign per account (RS:149-155), so a contra balance prints negative. Equity includes "Retained earnings (prior years)" and "Current year earnings" computed dynamically (RS:344-346), no closing entry. **Not Schedule III**: no Division I vertical format, no "non-current/current" split with notes, no share capital / reserves heads |
| Schedule III (Division I) financial statements | add-on from Release 6.0, Excel add-on 7.1 [T15] | missing | RS:307-309 (section names) | Needed by companies under the Companies Act; vertical format; effort L plus CA sign-off |
| Profit & Loss | [T9] | present (accrual) with compare range | RS:467-519 | Grouping: operating income, other income, COGS, opex; gross profit and net income. Tally's Dr/Cr "T-format" and Indian trading + P&L split (Trading account then P&L) are not reproduced; uses gross profit = operating income - COGS (RS:467-519 region), a different presentation from Tally's Trading A/c |
| Cash Flow | [T9] | present (indirect) | RS:521 | Tally also has Cash Flow Projection (not in TUC Book) |
| Fund Flow | [T9] | missing | none | Low |
| Ratio Analysis (principal ratios, drill-down) | [T9] | missing | none | Low-Medium; cheap to add on existing GL (S) |
| Day Book | [T9 lists it only in a catalogue] | partial | `journal-entries` index (API:384); `generalLedger` RS:620 | No single date-wise list of all voucher types across documents; journal list covers the ledger |
| Ledger Vouchers / Account Book | [T9] | present | RS:620-725 (running balance, account/customer filter, paging) | |
| Group Summary / Group Vouchers | [T9] | partial | trial balance tree RS:209 | no group-level voucher drill |
| Outstandings: Receivables | [T14] | partial | RS:727-811 (buckets 0-30...), reads `invoices` | Ageing buckets present; no bill-wise "On Account/Advance" lines; does not include journal-posted AR |
| Outstandings: Payables | [T14] | present | `app/Services/Accounting/ApAgingService.php:16`; API:386 | Reads `bills` |
| Stock Summary, Item/Godown/Batch Summary | [T17] | partial | D18:56-58 (valuation, ledger, ageing, reorder) | API only, no web UI (D18:104) |
| Sales/Purchase Register, GST reports | [T1] | partial | API:452 (gstr1/gstr3b); `views/reports/SalesReports.vue`, `TaxReport.vue` | no purchase register in GST format |
| Bank reconciliation statement | [T8] | present | API:392 | no reconciliation history/sessions (GL06:21) |
| Cost centre / budget variance reports | [T6] | missing | GL03:57 | |
| Interest calculation / overdue reports | [T13] | missing | none | |
| Edit Log Summary | 6.1 [T1] | present (better) | AL; API:432-446 | |
| Exception reports (negative stock, etc.) | 1.0 [T1] | partial | D18:56 (reorder only) | |

**Sign-convention notes.** TUC Book stores debit and credit as separate minor-unit columns (CLAUDE.md "Money is stored in minor units"; RS:149-155) and prints
normal-balance positives, so liability and equity accounts show positive credits; Tally shows Dr/Cr suffixes. The importer normalises Tally's convention
(debit line = `ISDEEMEDPOSITIVE=Yes`, negative amount; TX:13, TP:148) correctly for ledger lines, and `abs()`s the amount. Opening-balance sign
(TP:72) is the one place that depends on an assumption about Tally's export (unverified against a real file). A reconciliation must therefore compare **net
Dr/Cr per ledger**, not printed signs.

## 4. Migration playbook for a Tally customer

**Pre-conditions (owner, per CLAUDE.md):** enable `accounting` and `tally-import` for the company (SKU `tb-tally-import`, D17:5-7), take a full logical
backup first, do the import in a **test company or Neon test branch** before production, keep the Tally company live until sign-off, and do not set the
period lock until the tie-outs pass.

### 4.1 Export from Tally
1. In TallyPrime, set the financial period (e.g. 1 April of the opening year to today) and export **Masters** (Groups, Ledgers, Stock Items, Units) and **Vouchers** as
   XML (Export > Data/Exchange, or `Alt+E`). XML is the documented import/export format [T12]. JSON (7.0) is NOT the flat schema TUC Book reads (D17:113).
2. Also export (as Excel/PDF, for the reconciliation): Trial Balance, Balance Sheet, P&L, Ledger Outstandings (bill-wise), GST Return summary (GSTR-3B period-wise), Stock Summary, Day Book count by voucher type.
3. Record the Tally voucher count per type (Day Book summary). The importer reports skipped types; counts must match imported + skipped + errored.
4. If the export file is large, split by month; the API takes 40 KB chunks (D17:14-24).

### 4.2 Import
1. `POST /api/v1/tally-import/batches`, upload chunks, `parse`, then `PUT mapping` with `group_types` for any custom group whose chain is ambiguous, `party_kinds` for
   ledgers that are parties outside Sundry Debtors/Creditors, `post_opening_balances: true` and `opening_date` (first day of the financial year) (IS:206-240).
2. `dry-run`: read the plan and error report; fix mapping; repeat (IS:242-324, D17:21-24). No UI exists yet; use the API (D17:104-107).
3. `run` in bounded batches until `remaining = 0`; download `errors?format=csv`.
4. Handle what the importer does not: customer opening balances, bill-wise outstandings, stock opening, credit/debit notes, orders, GST ledger mapping (see section 2). Recommended manual steps:
   enter customer openings as opening invoices (so AR aging works), post Tally credit notes through `sales-notes`, enter stock opening via `POST inventory/movements/receipt`, and reclassify imported GST ledgers to TUC Book's system GST accounts with a journal.

### 4.3 Reconciliation checklist (all four must pass before cut-over)
| Tie-out | Tally source | TUC Book source | Rule |
|---|---|---|---|
| Trial balance | Trial Balance as of the cut-over date, ledger by ledger | `GET accounting/reports/trial-balance` (RS:209) | net Dr/Cr per ledger equal to the paisa; group totals equal; total Dr = total Cr. Differences go to a differences log, never a plug to Opening Balance Equity without CA approval |
| GST ledger | GST ledger balances (CGST/SGST/IGST/Cess, input and output, RCM) and GSTR-3B for each month | imported GST accounts (after reclass) and `GET gst/reports/gstr3b` (API:452) | output tax and ITC per month equal; because the importer posts journals (not invoices), GSTR-3B from TUC Book will NOT include imported months: file those from Tally and use TUC Book from the cut-over date |
| Outstanding bills | Ledger Outstandings (bill-wise) per party | AR aging (RS:727) / AP aging (`ApAgingService.php:16`) vs GL AR 1200 / AP 2100 per customer/vendor | party totals equal; **expected to fail for imported history** because journals do not populate `invoices`/`bills`; use opening invoices for the open items only |
| Stock | Stock Summary (qty and value per item, per godown) | `GET inventory/reports/valuation` (D18:56-58) | qty and value equal per item and warehouse; valuation method must match (Tally method vs FIFO/WA, D18:27-32) |
| Voucher counts | Day Book count per type | `tally-import/batches/{id}` summary (IS:326-338) | imported + unchanged + skipped + error = Tally count |
| Bank | Bank reconciliation statement | `bank-accounts/{id}/reconciliation` (API:392) | closing book balance equal; unreconciled items carried over |

### 4.4 Cut-over
Lock the Tally company (security level), run a final delta export of vouchers after the cut-over date (re-import is idempotent, IS:22-27), set `accounting_lock_date` to the
cut-over, train users, keep Tally read-only for the statutory retention period.

## 5. Where TUC Book is better than Tally

| Area | Why | Evidence |
|---|---|---|
| Cloud, multi-user, any device | No server/LAN install, web + native mobile app, tenant isolation with Postgres RLS as second wall | CLAUDE.md (Stack); D14:1-63; `mobile/` |
| Tamper-evident audit trail | Hash chain + verification + export + per-record history; Tally Edit Log [T4] records changes but offers no verify/export of a chain (this claim about Tally is unverified) | AL:1-5, 31-45; API:432-446 |
| API and integrations | Scoped API keys, idempotency keys, signed webhooks, OpenAPI | D15:1-98 |
| Approvals | Amount-based, multi-step, no self-approval, delegation, append-only action trail; Tally approval is via security/voucher authorisation (unverified, not researched) | D17:79-102 |
| Payment collection | Razorpay payment links, auto-reconcile, partial payments, exactly-once webhooks | D17:48-77 |
| Privacy | DPDP toolkit: consent, SLA clock, breach register, erasure | `Modules/Privacy/module.json`; D14 |
| AI with controls | Consent, kill switch, budget, PII redaction, human-confirmed proposals | D18:68-109 |
| Licensing/modules | Pay per module (marketplace), grandfathered tenants | CLAUDE.md Product rules; `docs/modules/05-kernel-implementation.md` |
| Per-customer Invoice vs Bill of Supply | Same shared numbering, no tax on BOS | CLAUDE.md Product rules; D08:22 |
| Bank statement import and rules | Rule-based categorisation and match suggestion | GL03:21-26 |

## 6. Prioritised gap-closure roadmap

Order reflects what blocks a Tally customer from switching. "Exit criteria" must be demonstrated on a Neon TEST branch or a GSP/portal sandbox, never production.

| Pri | Gap | Why | Effort | Exit criteria |
|---|---|---|---|---|
| P0-1 | Import creates real documents: sales to invoices, purchases to bills, receipts/payments to payments with bill allocation, credit/debit notes to notes (IS:584-666 today only journals) | Without this AR/AP aging, GSTR-1/2B, e-invoice and payment links ignore all history | L | Round trip on a real anonymised Tally export: invoice list, AR aging, AP aging, GSTR-1 equal Tally for the period; tie-out checklist 4.3 passes automatically |
| P0-2 | **CLOSED 26 Dec (journal based)** Customer opening balances and bill-wise outstandings (parse `BILLALLOCATIONS.LIST`, [T12]) | #1 migration tie-out | M | Per-party outstanding equals Tally Ledger Outstandings to the paisa: tested on a TallyPrime-layout fixture (GL AR == AR aging, GL AP == AP aging, `GET .../tie-out`); not yet run on a live Tally export |
| P0-3 | Go live on a real GSP: e-invoice, e-way bill, GSTR-2B/IMS (adapters are skeletons, D16:36, 158-180) | Table stakes; most Tally GST customers use these daily | M + vendor | Sandbox: generate/cancel IRN, e-way lifecycle, 2B fetch with recorded fixtures replacing synthetic ones; CA sign-off on payload mapping |
| P0-4 | UI for the new modules (import, GST compliance, inventory, approvals, AI), all locales, web + mobile | Everything above is API-only (D17:104-107, D16:144, D18:104) | L | `python3 scripts/i18n-check.py` reports 0 missing; end-to-end Playwright flows |
| P1-5 | GSTR-1/3B filing via GSP (Connected GST equivalent), real `hash` in JSON | Tally 5.0 [T1]; D16:122 | L | Sandbox filing accepted; reconciled to portal totals |
| P1-6 | Vendor credit/debit notes + purchase orders + receipt notes | Purchase side completeness; 2B CDN matching (D16:107) | M | CDN rows match to books; PO -> receipt -> bill chain |
| P1-7 | Cost centres/categories and budgets on journal lines | Tally core [T6]; GL03:57 | L | cost-centre P&L and budget variance equal a Tally sample |
| P1-8 | Schedule III Division I balance sheet/P&L, group-nature mapping on accounts, Trading/P&L split | Companies Act customers [T15] | L | CA signs off a statutory statement from sample data |
| P1-9 | Contra/payment/receipt generic vouchers, cheque printing and payment advice, post-dated cheques | Daily Tally workflow [T8] | M | cheque and advice PDFs match bank templates |
| P1-10 | TDS GL posting, 24Q/27EQ, FVU file, 194Q | D16:137; [T1] | M | Posted TDS payable ties to challans and 26Q |
| P2-11 | Excel import with templates; Tally native JSON | [T1] | M | Round trip on sample files |
| P2-12 | Inventory completeness: stock groups, price lists, BoM/manufacturing journal, restock on credit note, landed cost | D18:61-63; [T16] | L | Stock summary and cost sheet tie to Tally |
| P2-13 | Interest on overdue bills; forex revaluation; fixed assets; consolidation; ratio analysis, fund flow | GL03:54-57 | M each | per-feature CA review |
| P2-14 | MFA on by default, SSO, mobile MFA | D05:32; D04:32 | M | owner accounts enforce MFA |
| P2-15 | Payroll via partner integration | D08:117 | L | partner sandbox |

## 7. Unverified or not researched (do not rely on these)

* Tally "Audit" auditor features, LIFO/standard-cost valuation lists, price levels from Tally's own documentation (only T19, a third party), zero-valued entries semantics.
* Whether Tally has a native mobile app (none found; the only mobile feature found is mobile-responsive browser reports in 2.0 [T1]).
* The release in which Tally added RCM/import e-invoice (7.2.1 appears only as a banner on [T1]); Tally-side release dates before 7.1 (only 7.1 is dated, 20 May 2026 [T2]).
* D08's Tally column (read from search summaries; `[V]` tags there are unconfirmed).
* All TUC Book GST behaviour against a real GSP/portal (D16:156-168), the importer against a real Tally export (D17:113), AI against a real gateway (D18:105).

## 8. Counts

Counted with `awk` over the section 1 tables on the first word of the TUC Book column: **present 18, partial 24, missing 22, better 5, unverified 1** (70 rows).
Recount if rows are edited.

## 9. Importer fidelity update (26 Dec 2026): sign convention, opening AR/AP, tax mapping, notes, aging, tie-out

### 9.1 Sign convention (verified, with sources)

Rule used by `TallyParser` and the importer (stored values are signed minor units with **Debit positive**, the negation of Tally's number):

| Where in the Tally XML | Debit | Credit | Evidence |
|---|---|---|---|
| Voucher ledger entry `AMOUNT` | `ISDEEMEDPOSITIVE` = Yes, **negative** amount | `ISDEEMEDPOSITIVE` = No, positive | Tally's own sample XML: party ledger of a sales voucher has `ISDEEMEDPOSITIVE` Yes with `AMOUNT` -215476.00 and the sales ledger No with +21546.00 (https://help.tallysolutions.com/sample-xml/ ; https://help.tallysolutions.com/?p=149474 "Understanding Integration - Transactions") |
| Voucher `BILLALLOCATIONS.LIST` `AMOUNT` | same sign as its ledger entry (party Dr: negative) | positive | same page: `BILLALLOCATIONS.LIST` of a sales party ledger carries `<BILLTYPE>New Ref</BILLTYPE>` and `<AMOUNT>-21546.00</AMOUNT>`; the page says the block is mandatory only for party ledgers |
| Ledger `OPENINGBALANCE` and the per-bill `OPENINGBALANCE` inside `BILLALLOCATIONS.LIST` | **negative** (debit balance, e.g. a debtor) | positive (e.g. a creditor) | **Not stated on a Tally page I could fetch.** Tally's docs show only a positive `OPENINGBALANCE` (a stock item, 25 qty) and a negative `TNETBALANCE` of -13240.00 in a trial-balance response (https://help.tallysolutions.com/?p=108645). The Dr-negative rule for ledger openings comes from third-party integrations that apply "the same sign rule to ledger OPENINGBALANCE (a debit balance is negative)" (https://github.com/Pirainuthal/laravel-tally-export README) and is consistent with the voucher rule above. Treat as **verified by consistency, not by an official sentence**: one outlier source (https://www.trulyinvoice.com/blog/standard-tally-xml-tags-for-sales-vouchers) says negative = credit. |

Practical check for every migration: compare the tie-out's per-ledger balances with the Trial Balance exported from Tally (section 4.3); when the export carries `CLOSINGBALANCE`,
`closing_vs_computed` in the tie-out is non-zero for every ledger if the opening sign were reversed (closing minus computed opening + movements). The tie-out itself cannot detect a sign error, because both sides come from the same file.
`ISDEEMEDPOSITIVE` rather than the amount's sign decides Dr/Cr in vouchers (unchanged); bill allocations inherit the side of their entry.

**Fixture honesty.** No live TallyPrime was available, so `tests/Fixtures/tally/tallyprime-masters-vouchers.xml` is built to the documented TallyPrime layout
(`ENVELOPE/BODY/IMPORTDATA/REQUESTDATA/TALLYMESSAGE`, `LEDGER NAME=`, `ALLLEDGERENTRIES.LIST`, `ISDEEMEDPOSITIVE`, `BILLALLOCATIONS.LIST`, `VOUCHER VCHTYPE= REMOTEID= VCHKEY=`), with the sign rules above. It is
real-format, not a captured export. Replace it with an anonymised real export when one is available (open item).

### 9.2 What changed in the importer

* **Opening AR/AP** (`ImportService::postPartyOpening`): one journal per party ledger against Opening Balance Equity, dated `mapping.opening_date` (default the export's `BOOKSFROM`/`STARTINGFROM`, else today),
  idempotent per Tally ledger through `replaceForSource` (re-import with the same payload changes nothing; a changed payload reverses and reposts). One `tally_ledger_lines` row per bill, plus an `On Account` row for any part
  of the opening that the bills do not cover.
* **Voucher bill allocations**: New Ref / Advance create or add to a reference, Agst Ref nets against it, On Account has no reference. Due date = voucher date + `BILLCREDITPERIOD` days when given.
* **Dry run** (`POST /batches/{id}/dry-run`) returns `preview`: opening date, opening totals per customers / vendors / accounts (count, Dr, Cr, bills, un-referenced remainder), `tax_mapping` (ledger, suggested, effective, account code), voucher counts, credit/debit note counts and `skipped` (voucher type to count). It writes nothing.
* **Tax mapping**: `PUT /batches/{id}/mapping {tax_map: {"Output CGST": "cgst_payable" | ... | "none"}}`; allowed targets `cgst_payable, sgst_payable, igst_payable, tds_payable, other_tax_payable, input_gst, rounding`, `none` keeps a plain account. Invalid values are dropped.
* **Credit / debit notes**: voucher types `credit note` and `debit note` are posted as written (Tally already writes them as the reversing entry). Direction matches `SalesNotePostingService` (Dr sales return and tax payable, Cr 1200 customer-tagged); the dry run flags an unusual direction.
* **AR/AP resolver**: party lines use `AccountResolver::system($company, 'ar'|'ap')`.
* New table `tally_ledger_lines` (module migration `2026_12_28_000000_create_tally_ledger_lines.php`, must be migrated before the first import; the importer skips recording lines if it is missing). Existing ledger payload hashes changed (new fields), so the first re-import of an already imported file reports ledgers as `update` once and is unchanged afterwards. Customers with an opening balance now get an opening journal on that re-import (opt-in flag `post_opening_balances` as before).

### 9.3 How imported party balances reach the aging reports (and why GL AR == AR aging)

Imported sales/purchases are journal entries, not `invoices`/`bills`. `ReportService::arAging` and `ApAgingService::report` therefore add `ImportedPartyBalances::open()` (reads `tally_ledger_lines`):
per party, open bill references (New Ref + opening bills + Agst Ref + Advance netted by reference, aged from their due date) and the un-referenced remainder ("on account", counted as not yet due). AR rows carry
`imported_total`, the detail view lists `imported_items`; AP bills carry `imported: true`. Vendor credit openings without bill detail stay in `vendors.opening_balance`, which the AP aging already counts once.
Test `test_gl_ar_and_ap_equal_the_aging_reports_after_import` shows GL AR (1200) == AR aging total (`reconciled: true`) and GL AP == AP aging + vendor openings (`difference: 0`) with a native invoice next to the imported balances.
Caveat: `arAging` ignores `invoices.invoice_date <= as_of` (pre-existing); the SQL day arithmetic now also runs on sqlite (`julianday`) so it can be tested.

### 9.4 Tie-out report

`GET /api/v1/tally-import/batches/{id}/tie-out` returns per Tally ledger `tally_balance` (opening if posted + the voucher entries the importer posts; Dr positive), `tally_closing` (the file's `CLOSINGBALANCE` when present) and `imported_balance`,
`difference` and a `differences` list, `gl_checks` that recompute the live journal lines per target account (AR/AP control and mapped system accounts) against the recorded lines, and `unposted_voucher_types`. Differences are listed, never plugged.
Limit: Tally's trial balance as exported from the UI is not parsed; the "Tally TB" is computed from the same file (masters + vouchers), plus the optional `CLOSINGBALANCE` per ledger as a cross-check.

### 9.5 Still open (with reasons)

| Item | Why |
|---|---|
| Invoices / bills / payments / notes as documents (P0-1) | Large: needs item, tax and numbering mapping per voucher; the journal approach is kept deliberately, so GSTR-1/2B, e-invoice and payment links still ignore history |
| Credit/debit notes as `sales_notes` documents (CDNR) | same as above |
| Multi-currency openings and vouchers | `TallyDecimal::minor` reads the first number; needs forex amount/rate fields |
| Stock items opening quantity/value, godowns, batches | No stock opening mapping; out of scope of this change |
| Real-export fixture | No live Tally access; the fixture is documentation-format |
| Cess-input, RCM and TDS-receivable system accounts | The chart has no dedicated accounts; mapped to 1300/2240 or left as plain accounts |
| Tally-side trial balance file parsing | not built |
