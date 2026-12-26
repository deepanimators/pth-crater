# 16. GST compliance module (`gst-compliance`)

Status: **CODE-DONE, not live.** Built and unit-tested against a fake GSP and synthetic fixtures. Nothing in this module has ever
talked to a real GSP, the IRP, the e-way bill portal or the GST portal. Read "What is NOT verified" and "Going live" first.

Scope: master plan Phase 3 items 1-4 and 9-10 of the India table stakes (e-invoice IRN + QR, e-way bill, GSTR-2B/IMS + ITC
reconciliation, GSTR-1/3B JSON export, TDS 26Q data / challans / Form 16A data). Decision recorded in
`09-architecture-options-and-decisions.md`: integrate **GSP/ASP APIs behind interfaces, two vendors, never become a GSP**.

## 1. Packaging and gating

* Module folder `Modules/GstCompliance/` (`module.json` slug `gst-compliance`, `depends_on: []`, optional `accounting`, `purchases`).
  It deliberately does not depend on `accounting`: the registry test asserts `dependentsOf('accounting')` is `banking, purchases`.
* Routes: `Modules/GstCompliance/Routes/api.php`, mounted in `routes/api.php` as
  `/api/v1/gst-compliance/*` with `->middleware('module:gst-compliance')`. All controllers are owner-only (`manage accounting`).
* Background work (outbox, e-way validity sweep) is gated per company with `ModuleGate::allows('gst-compliance', $companyId, true)`
  inside `OutboxService`; a gate error fails open (same rule as the posting observers).
* **Not paywalled:** the existing `GET /gst/reports/gstr1|gstr3b` endpoints, the GST columns/data model and the IRN/QR block on the
  invoice PDF (printed whenever an IRN exists: it is the customer's own legal data).
* Marketplace SKU `tb-gst-compliance` is declared in `module.json`; the SKU, price and plan must be created in the marketplace
  (owner action). Companies 1 and 2 are grandfathered by `MARKETPLACE_GRANDFATHERED_COMPANY_IDS`.
* Migration `Modules/GstCompliance/Database/Migrations/2026_12_28_100000_create_gst_compliance_tables.php`: only new tables
  (`gst_gsp_credentials`, `gst_outbox`, `gst_einvoices`, `gst_ewaybills`, `gst_gstr2b_imports`, `gst_gstr2b_entries`,
  `tds_challans`, `tds_deductions`). **Not run anywhere.** Run on the unpooled host after a backup (CLAUDE.md), then clear stale
  pgbouncer plans. Until then every module path is inert (`OutboxRunner` answers `not_migrated`).

## 2. GSP layer (`Modules/GstCompliance/Gsp`)

| Piece | Role |
|---|---|
| `GspClient` | Vendor-neutral interface: authenticate, generate/get/cancel IRN, generate/vehicle/extend/cancel/get e-way bill, get GSTR-2B, set IMS actions. Normalised array results (documented on the interface). |
| `GspGateway` | Per company + GSTIN: loads credentials, caches the token (encrypted), refreshes when < `token_skew_seconds` remain, refreshes once on an `auth` error, retries `transient`/`rate_limit` inline (2 retries, backoff 0.3 s / 1.2 s, honours Retry-After up to 5 s). |
| `GspException` + `GspErrorMapper` | Kinds: auth, validation, duplicate, not_found, rate_limit, transient, permanent. Vendor error codes map through `config('gst_compliance.error_codes')`, else by HTTP status. Messages are truncated and carry no request bodies. |
| `CredentialStore` | `gst_gsp_credentials`: secret payload and token encrypted with `Crypt` (APP_KEY). Write-only from the API; `describe()` returns only which keys are set. Credentials, tokens and signed documents are never written to audit or logs. Interim for the envelope-encryption target in doc 09. |
| `FakeGsp` | In-memory adapter for tests/local: idempotency keys, `duplicate` (2150) for a re-keyed document, scripted failures, controllable clock, optional RS256 signing of the QR JWT. Refused outside `local`/`testing` unless `GST_ALLOW_FAKE_GSP=true`. |
| `ClearTaxAdapter`, `MastersIndiaAdapter` | **Inert skeletons.** Disabled by config and answering `adapter_disabled` / `adapter_not_implemented`; they contain no endpoint, header or field name and make no HTTP call. Written only to fix the extension point for two vendors. |

Idempotency: every generate call carries a stable key (`einv-gen:<hash(company, invoice, payload hash)>`, `ewb-gen:...`). A lost
response followed by a retry returns the same IRN/EWB; if the IRP reports a duplicate for a re-keyed payload, the service recovers the
existing IRN with `getIrn` instead of failing. The IRN is also computed locally the way the IRP defines it (SHA-256 of supplier
GSTIN, financial year, document type, number) only for that recovery path.

## 3. Async: outbox + scheduler (no workers on Vercel)

* `gst_outbox`: one row per job (`einvoice.generate|cancel`, `ewb.generate|vehicle|extend|cancel`, `ims.sync`), unique per
  `(company_id, idempotency_key)`.
* `OutboxService::process()` claims rows with a compare-and-swap UPDATE and a lease (`locked_until`, 120 s), so two triggers never
  run a job twice and a crashed run is retried after the lease expires.
* Backoff (seconds) per attempt: 60, 300, 900, 3600, 21600, 43200, 86400; `max_attempts` 8 then `dead`. Non-retryable errors
  (validation, permanent, not_found) go dead at once and the domain row is updated (`failed`, or restored for cancel/vehicle).
* Trigger: `SchedulerRunner` task `gst_compliance` (added to `app/Support/Cron/SchedulerRunner.php`) runs on the existing
  `GET|POST /internal/cron/run`; a company can press "run now" (`POST /gst-compliance/outbox/run`) which drains only its own jobs.
  **Owner action:** the external scheduler must hit `/internal/cron/run` at least every 5 minutes (it already must for recurring
  invoices); retries are only as prompt as that trigger.

## 4. E-invoice (IRN, QR)

Builder `EInvoice/EInvoicePayloadBuilder` produces the INV-1.1 payload from the same normalised lines GSTR-1 uses
(`GstSalesReader`), so e-invoice, GSTR-1 and ledger agree.

* Eligible: non-draft **B2B tax invoice** to a registered recipient with a valid GSTIN. Excluded with explicit codes: Bill of Supply
  (`bill_of_supply_excluded`), draft, B2C/B2CL, exports, SEZ (`sez_not_supported`), non-GST tax lines.
* Validated (all problems returned together with field paths): seller/buyer GSTIN format + check character, state codes, PIN (6
  digits), name/address/location lengths, HSN 4-8 digits, CGST+SGST for intra-state vs IGST for inter-state decided by supplier state
  vs place of supply (a wrong charge is an error), CGST = SGST, tax = rate x taxable within Rs 1, invoice total ties to the lines
  within Rs 1 (the difference is sent as `RndOffAmt`), document number charset/length. The invoice number is shortened to 16
  characters with the same rule as GSTR-1 (`INV-000325/12/2026` becomes `INV-000325/12/26`; warning
  `invoice_number_shortened_for_irp`); the number on the printed invoice never changes.
* Golden payload: `tests/Unit/GstCompliance/fixtures/einvoice_inv1_payload.json`.
* States (`gst_einvoices.status`): `pending` -> `generated` -> `cancel_pending` -> `cancelled`; `failed` on rejection or exhausted
  retries (fix and request again); a rejected cancel returns to `generated` with the reason in `last_error`.
* Stored as returned: IRN, ack no, ack date, signed invoice (JWT), signed QR (JWT). `Support\Jwt::verify()` can verify the RS256
  signature against the NIC public key/certificate once the owner supplies it (not wired into a setting yet).
* Cancel: only `generated`, reason 1-4, remark 1-100 chars, within `einvoice.cancel_window_hours` (24) of the ack date (checked
  locally, GSP not called after the window; issue a credit note instead). A cancelled IRN blocks re-reporting the same number.
* PDF: partial `resources/views/app/pdf/invoice/partials/einvoice.blade.php`, included at the end of all three invoice templates.
  Shows IRN, ack no/date and the QR. **QR as SVG, not JPEG:** the Vercel runtime has no GD, so `Qr\QrEncoder` (own
  dependency-free QR encoder, byte mode, level L, versions 1-40) draws the signed-QR JWT and `QrRenderer` emits an SVG data URI that
  dompdf renders as vector graphics. Verified: the matrix of seven sizes (v1...v40) and a PDF page rendered by dompdf were decoded
  with an independent decoder (macOS CoreImage) back to the exact input; golden hashes are pinned in `QrTest`.
* Not done: blocking edits/deletes of an invoice that has a generated IRN (needs a hook in the invoice save/delete path; owner/product
  decision on credit-note flow). Listed under follow-ups.

## 5. E-way bill

`Ewb/EwayBillPayloadBuilder` (Part A from the invoice, Part B transport) + `EwayBillService`.

* Goods only: service lines (HSN 99...) are left out and flagged `service_lines_left_out`; an all-service invoice is rejected
  (`no_goods`). Value below `ewb.threshold` (Rs 50,000, config) is a warning, not an error. Unregistered buyer is sent as `URP`.
* Part B: vehicle (`^[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}$` after normalisation) or transporter GSTIN; transport mode 1-4; distance 0-4000 km.
* Operations: generate, vehicle update (reason 1-4, history kept), extend (only from 8 h before to 8 h after expiry), cancel
  (within 24 h, reason 1-4, remark). One active bill per invoice.
* Validity tracking: `valid_upto` from the portal is authoritative; `validity()` derives `valid` / `expiring` (< 8 h) / `expired`;
  `expectedValidityDays()` shows the 1 day per 100 km rule (20 km for over-dimensional cargo); the scheduler marks bills `expired`
  after expiry + the 8 h extension grace. Reuses the GSP credentials and outbox of the e-invoice flow.

## 6. GSTR-2B, ITC, IMS

* Import: `POST /gst-compliance/gstr2b/import` with the portal JSON, or `.../fetch` through the GSP. The document's GSTIN must be one
  of the company's GSTINs (tenant guard). Re-import of the same payload is a no-op; entries are upserts keyed by
  supplier + document so a large file can be sent in several partial documents (Vercel's 64 KB body limit) in any order. The user's IMS
  decision survives a re-import. Handled: `b2b`, `cdnr`; other sections (`b2ba`, `cdnra`, `isd`, `impg`, ...) are reported in
  `skipped_sections`, never silently dropped.
* Match levels against purchase bills (`bills` + `vendors.gstin` + `bill_taxes`), per company only: `exact` (supplier, normalised
  number, date, all amounts), `tolerance` (same number, every component within Rs 1), `fuzzy` (same supplier, amounts within tolerance
  and number differs by <= 2 edits / leading zeros / prefix, or different number with the date within 5 days), `mismatch` (same
  number, amounts differ), `missing_in_books`; plus `books_not_in_2b`. Best match wins globally and a bill is used once.
  Credit/debit notes have no vendor-credit-note record yet, so they are `missing_in_books` with an ITC `reversal` decision.
* ITC decision per entry: `eligible`, `ineligible_2b` (2B says N), `rcm`, `blocked_in_books` (a bill tax line has
  `itc_eligible = false`), `hold` (mismatch: the lower of 2B and books is claimable), `pending_booking`, `reversal`. Report totals give
  claimable ITC and reversals by component.
* IMS: `accepted | rejected | pending` per entry. The local decision is saved immediately and pushed through the GSP by the outbox;
  `ims_synced` shows what the portal has. The system only **suggests** accept for exact/tolerance matches and never rejects on its own.
* Mismatch report: JSON or CSV (`format=csv`, rupees), excluding exact matches and including books-only lines.
* GSTR-3B can take table 4(A)(5) from the reconciliation (`itc_from_2b=1`); with no 2B for the period it falls back to the books.

## 7. GSTR-1 / GSTR-3B offline JSON

The free report builders remain the source. `Export/GstrJsonExporter` adds a validation list with JSON paths (GSTIN, period,
invoice number length/charset, `dd-mm-yyyy`, 2-decimal non-negative amounts, rate slabs, POS, HSN/UQC, section presence), the 3B
`inward_sup` block (zero rows, because inward exempt/nil/non-GST supplies are not tracked), and an audit entry. The file's
`hash` is still the placeholder `hash` and the validator reports `placeholder_hash` on purpose. Filing through a GSP (OTP flow) is not built.

## 8. TDS (26Q, challans, Form 16A data)

`Tds/TdsService` + `Tds/Form26Q`, using the existing `TdsSection` masters (rates in basis points, effective-dated) through
`TaxDeductionService::compute` (threshold, annual cumulative, no-PAN 20%).

* Deductions (`tds_deductions`): from a vendor/bill or free-form deductee; one per bill + section; PAN format checked; FY and quarter
  derived. Challans (`tds_challans`): BSR (7 digits), serial, deposit date, amounts; `pending` -> `paid` -> `verified`. Allocation
  links deductions to a challan (same section, total <= challan TDS).
* Tracking: undeposited deductions with due date (7th of next month, 30 April for March) and overdue flag; open challans.
* 26Q data: deductor (TAN/PAN from company settings `tds_tan`, `tds_pan`), challan annexure, deductee annexure (code 01/02,
  `PANNOTAVBL`), totals tie-out and an issue list (`ready` only when empty), plus CSVs in rupees. **The NSDL/Protean FVU text file and
  filing are not generated**: feed the CSVs to the NSDL RPU or a preparation tool.
* Form 16A data per deductee for a quarter/year. The statutory Form 16A comes from TRACES after the 26Q is processed.
* GL posting of TDS (Dr expense / Cr TDS payable) remains the open item in `docs/general-ledger/06-roadmap.md`.

## 9. API summary (`/api/v1/gst-compliance`, header `company`)

`credentials` (GET, POST, POST test) / `einvoices` (GET, `{invoice}` GET, `/request`, `/cancel`) / `ewaybills` (GET, POST, `{id}` GET,
`/vehicle`, `/extend`, `/cancel`) / `gstr2b/import|fetch|report|ims` / `export/gstr1|gstr3b` / `tds/deductions|challans|challans/{id}/allocate|verify|outstanding|26q|16a`
/ `outbox` (GET, `/run`, `/{id}/retry`). The company always comes from the `company` header; client-sent GSTINs must be one of the
company's own. No frontend or mobile screens or i18n strings exist yet (API only), so the `i18n-check` requirement is not triggered.

## 10. Tests

`tests/Unit/GstCompliance/*` (sqlite :memory: only, asserted in the base class; `Http::fake` throws on any request as a tripwire):
QrTest (8), GspGatewayTest (13), OutboxTest (11), EInvoiceTest (21), EwayBillTest (17), Gstr2bTest (15), TdsTest (14),
ExportAndWiringTest (10). Run with Pest/PHPUnit as the repo does. Fixtures in `tests/Unit/GstCompliance/fixtures/`
(`gstr2b_122026.json`, `gsp_errors.json`, `einvoice_inv1_payload.json`) are **synthetic**, written from the public documents'
layout, not recordings of real GSP/portal traffic. Tenant isolation is tested for credentials, outbox retry, e-invoice, e-way bill,
GSTR-2B import/reconcile/IMS, TDS and the PDF block. Audit entries are asserted through `Support\Audit::capture()`: the real hash chain is
Postgres-only, so a real write of these events must be checked once on the Neon test branch.

## 11. What is NOT verified

1. No call to any real GSP, IRP, e-way bill portal or GST portal was made; the vendor adapters are skeletons. The normalised
   result shapes are the module's own contract, not a vendor's.
2. INV-1.1 field names/limits, the e-way bill JSON, the GSTR-2B JSON layout, the GSTR-1/3B offline format (keys, `version`,
   `hash`), IRN hash input order/format, cancel windows (24 h) and e-way thresholds were written from the authors' understanding of
   public documents with no sandbox or schema validator available. Treat them as UNVERIFIED defaults in `config.php`.
3. `error_codes` only contains three illustrative codes.
4. No frontend/mobile UI; no HTTP-level feature tests with Sanctum/Bouncer (route middleware is asserted structurally).
5. The migration was never run on Postgres (sqlite only); `jsonb`/pgbouncer behaviour of the new tables is untested.
6. QR decodability was checked with CoreImage on macOS and by rendering through dompdf; not with a GST e-invoice QR reader app, and
   not on the Vercel PHP 8.1 runtime.
7. Rule values that need a CA: e-way threshold and state exceptions, 8 h extension window, TDS due dates, 26Q deductee codes.

## 12. Going live (owner actions)

1. **Choose the GSP(s)** (master plan open question 4): sign sandbox contracts with two vendors (e.g. ClearTax, Masters India) covering
   e-invoice, e-way bill, GSTR-2B/IMS; get sandbox credentials, API docs, price per IRN/EWB and SLA. Budget approval for fees.
2. **Implement and certify each adapter** against the vendor sandbox: authenticate, generate/cancel IRN, e-way bill calls, GSTR-2B, IMS;
   replace the synthetic fixtures with recorded sandbox responses; extend `error_codes`; confirm field names, date formats, the FY
   format in the IRN hash, the cancel window and duplicate-IRN behaviour. Flip `GST_CLEARTAX_ENABLED` / `GST_MASTERSINDIA_ENABLED` only for
   the certified adapter. Vendor certification / go-live sign-off is the vendor's process; NIC IRP onboarding of the taxpayer is done
   through the GSP and needs the taxpayer's e-invoice API registration and credentials per GSTIN.
3. **Taxpayer prerequisites per customer company**: e-invoice applicability by turnover, GSP/API username-password or OTP-based
   credentials (`POST /credentials`), NIC public certificate for QR verification, company GSTIN(s) in Settings, TAN/PAN settings for TDS.
4. **Platform**: back up, run the migration on the unpooled host, clear pgbouncer plans; create the marketplace SKU `tb-gst-compliance`;
   set `GST_GSP_PROVIDER`; schedule `/internal/cron/run` every <= 5 minutes; keep `GST_ALLOW_FAKE_GSP` unset in production.
5. **Verification on the Neon TEST branch**: run the migration, a real audit-chain write for each event, and the outbox with the sandbox.
6. **CA sign-off** on payload mapping (HSN, rates, rounding), the 2B ITC rules (hold/blocked/RCM), the GSTR-1/3B JSON upload to the portal
   or offline tool, and the TDS rates/due dates (`config/tax_india.php` is also unverified).
7. **Product follow-ups**: UI (invoice action buttons, e-way form, 2B reconciliation screen, IMS actions, TDS screens) with all locales
   for web and mobile; block edit/delete of an invoice with a generated IRN and drive cancellation through credit notes; wire NIC public
   key verification of the signed QR; vendor credit notes for 2B CDN matching; GSTR filing through the GSP; envelope encryption for
   credentials; e-invoice for credit/debit notes, SEZ and exports; metering per IRN for the marketplace.

## 13. Master plan status (fold into `00-enterprise-platform-master-plan.md`, which is untracked in the main checkout)

| Item | Status | Notes |
|---|---|---|
| Table stakes 1: e-invoice IRN + QR via GSP | CODE-DONE (not live) | interface, fake, builder, outbox, cancel, PDF QR (SVG); vendor adapters are skeletons |
| Table stakes 2: e-way bill | CODE-DONE (not live) | Part A/B, vehicle, extend, cancel, validity sweep |
| Table stakes 3: GSTR-2B/IMS + ITC reconciliation | CODE-DONE (not live) | b2b + cdnr; GSP fetch untested against a real vendor |
| Table stakes 9: GSTR-1/3B JSON export | CODE-DONE | offline JSON + validator; portal upload unverified; GSP filing OPEN |
| Table stakes 10: TDS 26Q / challan / 16A | CODE-DONE | data + CSV; FVU file and GL posting OPEN |
| Async infrastructure for GSP retries | CODE-DONE | outbox + `SchedulerRunner` task; needs external trigger |

## Update: GSTR-1 notes, HSN digits, totals recompute

The GSTR-1 JSON export and the free report now include credit/debit notes (CDNR / CDNUR, B2CS and nil netting), warn about HSN codes shorter than the turnover band requires (`gst_aggregate_turnover`; 4 digits up to INR 5 crore, 6 above), and invoice/estimate saves are recomputed on the server (`TOTALS_RECOMPUTE` = off | warn | enforce, default warn). Details, rule sources, rollout and the open items: `docs/enterprise-platform/22-gst-vs-tally-verification.md` section 9.
