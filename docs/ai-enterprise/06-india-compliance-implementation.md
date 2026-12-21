# 06 - India compliance implementation (B2, B5, B6, B7, B8, B12)

Status: implemented in source. **Migrations `2026_12_26_*` are NOT applied to production.** Code is written so that it runs before the
migrations (every GST column is feature-detected by `Crater\Support\Gst\GstSchema`), but nothing GST-specific works until they run.
All figures marked **[CA]** are unverified assumptions that a chartered accountant must confirm before customers rely on them.
Tests: `tests/Unit/Gst/*` (sqlite :memory:, 31 tests incl. place-of-supply matrix and GSTR totals tied to ledger journals).

## B2 GST data model

| Table | New columns | Notes |
|---|---|---|
| companies | `gstin`, `state_code` | fallback supplier identity; the per-invoice "GST No" dropdown (setting `gst_numbers`) still decides which GSTIN an invoice belongs to |
| customers | `gstin`, `state_code`, `gst_treatment` (REGISTERED, UNREGISTERED, COMPOSITION, SEZ, OVERSEAS, CONSUMER; null = inferred from GSTIN) | validated: format + known state + mod-36 check character (`Crater\Rules\GstinRule`) |
| items | `hsn_sac` (4-8 digits), `gst_rate` | rate is advisory for the suggestion engine only |
| invoice_items | `hsn_sac` | snapshot copied from the item at creation |
| invoices | `place_of_supply` (2-digit code, 96 = foreign), `reverse_charge` | derived from the customer on create when the client sends none; never changed on edit |

* `config/gst.php`: state codes, aliases, treatments, rate slabs, B2CL threshold, UQC map. Data, not logic.
* `PlaceOfSupply::resolve()` (pure): overseas -> EXPORT (IGST); explicit POS -> that state; else customer state_code -> GSTIN prefix -> billing address state name ->
  (unknown) supplier state; SEZ -> always INTER; POS == supplier state -> INTRA (CGST+SGST) else INTER (IGST).
* `GstTaxEngine::suggest()` + `POST /api/v1/gst/tax-suggestion`: returns the company's EXISTING tax types named CGST/SGST/IGST at the right half/full rate, and lists missing ones
  (`create_missing=true` creates them, needs the create-tax-type ability). **It never edits a document**: manual tax types keep working, the invoice calculator and the rule "taxes shown in
  the row equal the taxes in the total" are untouched. The report always shows what was charged and raises `tax_type_differs_from_place_of_supply` when the charge disagrees with the logic.
* Other endpoints: `GET /gst/states`, `GET /gst/validate-gstin?gstin=`.
* **UI not wired**: the committed Vue build cannot be rebuilt here (pinned toolchain). Locale keys under `gst.*` exist in all 31 web locales; the customer/item/invoice forms still need the fields (follow-up).

## B5 GSTR-1 and GSTR-3B

`GET /api/v1/gst/reports/{gstr1|gstr3b}?from_date&to_date[&gstin][&format=summary|json][&download=1]` (ability `view-financial-reports`; max ~3 months per call; response < 4.5 MB hosting limit).

* Source: invoices not in DRAFT in the period (same population the ledger posts), base-currency amounts when the exchange rate is not 1. Taxes come from `taxes.name` (CGST/SGST/UTGST/IGST/CESS) exactly like the ledger account mapping (2200/2210/2220), invoice-level taxes are allocated pro rata on taxable value, the invoice discount likewise.
* GSTR-1: B2B (registered/SEZ/composition recipients with GSTIN), B2CL (inter-state unregistered, invoice value above `gst.b2cl_threshold`), B2CS (aggregated by supply type, POS, rate), exports (WPAY / WOPAY), nil/exempt (table 8; Bill of Supply = exempt, other zero-tax lines = nil), HSN summary (table 12; UQC from unit name).
* GSTR-3B: 3.1(a) taxable, 3.1(b) zero-rated (exports + SEZ), 3.1(c) nil/exempt, 3.2 inter-state to unregistered/composition by POS, 4 ITC from received bills (`bill_taxes.itc_eligible`, non-draft, as "all other ITC"), net liability.
* `reconciliation` in the response compares report vs ledger (sales 4100, CGST 2200, SGST 2210, IGST 2220 on invoice-sourced journals). A non-zero difference is expected when: ledger backfill is missing, non-GST taxes are used (account 2240), rounding (4950) or manual journals.
* Warnings returned: `missing_hsn_sac`, `registered_customer_without_gstin`, `non_gst_tax_present`, `tax_type_differs_from_place_of_supply`, `supplier_state_unknown`, `invoice_number_shortened_for_portal`.

### Not included yet
Credit/debit notes (CDNR/CDNUR; the credit-note work is another stream), documents-issued table 13, amendments, advances (table 11), e-commerce supplies, reverse-charge inward supplies in 3B 3.1(d), interest/late fee, ITC reversal rules, GSTR-2B reconciliation, filing through a GSP.

### Offline-tool JSON: NOT verified against the portal
The key names and structure (`fp` MMYYYY, `b2b[].ctin/inv[].inum/idt/val/pos/rchrg/inv_typ/itms[].itm_det{txval,rt,iamt,camt,samt,csamt}`, `b2cl`, `b2cs{sply_ty,typ,pos,rt,...}`, `exp[].exp_typ`, `nil.inv[].sply_ty`, `hsn.data[]`, 3B `sup_details.osup_det/osup_zero/osup_nil_exmp/isup_rev/osup_nongst`, `inter_sup.unreg_details`, `itc_elg`) were written from memory of the GST offline utility schema. No portal or JSON schema was available in this environment. Before offering "upload to portal": validate the files with the current offline tool / GSTN schema, check `version` and `hash` header fields (we emit placeholders) and the date format. **[CA]**

Specific [CA] points:
1. Invoice numbers are limited to 16 characters on the portal; ours (`INV-000325/12/2026`, 18 chars) are shortened by writing the year with two digits (`INV-000325/12/26`). This differs from the printed number; agree the policy (or change numbering).
2. B2CL threshold set to INR 1,00,000 (`gst.b2cl_threshold`) - recalled as the limit from Aug 2024; older limit was 2.5 lakh.
3. Bill of Supply reported as "exempt" (`gst.bill_of_supply_as`); a composition-dealer BoS would instead be outside GSTR-1 table 8 logic entirely.
4. Services to unregistered recipients with no address use the supplier state as place of supply; goods use the delivery location (we use the billing state; no ship-to logic).
5. SEZ supplies are treated as zero-rated in 3B 3.1(b) and `SEWP/SEWOP` in B2B; confirm LUT/with-payment handling.
6. Rate slabs including 40% reflect the Sept 2025 GST Council decision as recalled; verify.
7. ITC is taken as fully eligible from bills with `itc_eligible = true`, unreconciled with GSTR-2B.

## B6 TDS / TCS

* Rates and thresholds live in `config/tax_india.php` (rates in percent, thresholds in INR). `php artisan tax:seed-sections [company]` copies them into `tds_sections` / `tcs_sections` (basis points, minor units, versioned by `effective_from`; existing rows are never overwritten). Owner edits via `PUT /api/v1/tax/sections/{tds|tcs}/{id}`.
* `TaxDeductionService::compute()` (`POST /tax/sections/{kind}/calculate`): individual/other rate, 20% when no PAN (`max(rate, rate_no_pan)`), single-payment and annual threshold, tax on the cumulative value when a payment crosses the annual threshold.
* **Not done**: GL postings (Dr expense / Cr 2230 TDS payable, TDS receivable on sales), challans, Form 26AS matching, linking a section to a vendor/bill. Another stream owns vendors/bills; wire `tds_section_id` there later.
* **[CA]** Every rate/threshold in `config/tax_india.php` is unverified against the current Finance Act (e.g. 194H 2%, 194J-A 2%, 194I-B threshold 6 lakh, 206C(1H) removed, 194Q). The cumulative-threshold rule is a simplification.

## B7 Tally XML

* `php artisan tally:export {company} --from --to --out --tally-company` writes `masters.xml` then `vouchers-NN.xml` (each < ~4 MB, resumable cursor). HTTP: `GET /api/v1/tally/export?type=masters|vouchers&from_date&to_date[&after_id]` (header `X-Tally-Next-After-Id` when cut).
* Masters: customers as Sundry Debtors (GSTIN, state, registration type), GL accounts used (Sales Accounts, Duties & Taxes with GST duty head, Bank/Cash, ...). Vouchers: Sales (invoices) and Receipt (payments) built from POSTED journals, so the export equals the books; receivables are booked on the customer ledger. Debit = negative amount + `ISDEEMEDPOSITIVE Yes`.
* Requires accounting postings to exist (journals); tenants without a ledger export masters only. No bill-wise allocations, no inventory/stock items, no credit notes (journal vouchers) yet.
* **Not tested in a live Tally**: envelope/tag names follow the commonly documented import format; import masters first, then vouchers, and read Tally's import log (it fails silently on unknown ledgers). Ledger names must be unique in Tally; a customer named like a GL account is skipped in the masters file (first wins). **[CA]**

## B8 DPDP

* `php artisan dpdp:export {company} [--customer=ID] [--out=DIR] [--max-part-bytes=4000000]`: ZIP parts of NDJSON (one table per file), read in batches of 500 rows, raw cap per part 4,000,000 bytes (<= 4.4 MB zipped), `manifest.json` with sha256 per part. Excludes password hashes, remember tokens, API/gateway/SMTP credentials and marketplace tokens; company-scoped only. Deliver privately; never to R2 public paths. Output path default `storage/app` is read-only on Vercel: run it from a workstation against the unpooled DB, or via an external job.
* `php artisan dpdp:erase-customer {company} {customer} [--force] [--drop-gstin] [--reason=]`: dry run by default. Anonymises the customer (name -> "Erased customer #id", email/phone/website/contact names/password removed, portal off), deletes contacts and customer custom-field values, blanks address lines (keeps state/country), blanks invoice e-mail log recipients/bodies, sets `customers.anonymised_at`, records a `privacy_requests` row and an audit event. Invoices, payments and ledger lines are untouched.
* Retained deliberately (legal review **[CA]**): GSTIN/state/treatment (GST record keeping; use `--drop-gstin` for individuals if counsel agrees), the append-only `audit_logs` rows (hash chain; old values of the erased person remain in historic rows), accounting documents (statutory retention, 8 years per `03` B1).
* Not built: consent log, privacy notice, breach runbook, DPO contact, processor agreements, retention scheduler, self-service portal requests.

## B12 Auditor role and period lock

* `php artisan roles:ensure-auditor [company]` creates the per-company Bouncer role `auditor` ("Auditor") with every `view-*` ability + dashboard, including the new `view-accounting` and `view-audit-log` abilities (config/abilities.php). Assign it from Settings -> Users like any role.
* Enforcement in depth: (1) no create/edit/delete ability; (2) middleware `read-only-role` (after `bouncer`, all authenticated API routes) answers `403 read_only_role` to any non-GET request of an auditor who is not the owner (own profile, logout and `mfa/*` excepted); (3) `AccountingController::guard()` lets auditors use the GET endpoints of the ledger, bank pages and GL reports; the audit-log policy allows `view-audit-log`. GST reports and Tally export use `view-financial-reports`.
* Purchases (`manage purchases`) stays owner-only; extend `SettingsPolicy::managePurchases` the same way if auditors need bills.
* Period-lock hardening: see `docs/general-ledger/08-period-lock-hardening.md`. **The lock itself (setting `accounting_lock_date`) is still not implemented in code.**
* Tip: require MFA for the auditor role (security stream `config/security.php`).

## Production steps (owner, in order)
1. Back up (`backup_neon.py`), then on the UNPOOLED host run migrations `2026_12_26_100000`, `110000`, `120000`; afterwards clear stale pgbouncer plans (CLAUDE.md).
2. `php artisan tax:seed-sections`, `php artisan roles:ensure-auditor` (run against the real DB only by the owner).
3. Set company GSTIN/state (companies columns) and customer GST fields; backfill `invoice_items.hsn_sac` is optional (reports fall back to `items.hsn_sac`).
4. Never run the test suite or experiments against production; use the Neon test branch.
