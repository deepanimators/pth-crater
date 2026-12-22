# Hub <-> TUC Book billing integration (service API, contract v1)

Status: implemented on branch `feat/service-api-billing`, **off by default** (`SERVICE_API_KEYS_ENABLED=false` => every
`/api/v1/service/*` route is a plain 404). Product: **TUC Book**. The Hub (marketplace) owns commerce; TUC Book is the
system of record for invoices, credit notes, payments against invoices, numbers, GST documents and PDFs.

## 1. Architecture

```
Hub order paid ──outbox──▶ PUT  /customers/by-ref/{ref}      (upsert)
                          POST /invoices   (+ inline `paid`)  (number assigned by Book)
Hub refund ─────outbox──▶ POST /credit-notes                  (tax split pro-rata, refund settlement)
Hub portal / receipts ──▶ GET  /documents/{ref}/pdf-link      → public HMAC link → PDF
Hub daily reconciliation ▶ GET  /documents?external_ref_prefix=hub:&since=…&cursor=…
```
* Auth: `Authorization: Bearer tbk_live_<prefix>_<secret>` (service API key), never a session or Sanctum token.
* Every write is **at-least-once safe**: `Idempotency-Key` (24 h replay) **and** a durable `external_ref` ledger
  (`service_api_documents`, unique per company, never expires). Same ref + same body => `200 replayed:true`; same ref +
  different body => `409 external_ref_conflict` (with the existing id).
* Money is **minor units** (paise). Numbers (`INV-000325/12/2026`, `BOS-…`, `PAY-…`, `CN-…`) are assigned by Book under the
  `companies` row lock, in the same transaction as the insert; the format is the company's setting, never the client's
  (`?format=` / `format` is stripped). Invoices and Bill of Supply share one sequence.
* Accounting: invoices/payments are queued to the ledger by the existing `PostingQueue` (after the response); credit
  notes and refunds post through `SalesNoteService`/`CreditSettlementService`. Nothing new is posted by hand.
* The `module:accounting` licence gate is on the admin **routes** only. Service routes carry no module gate: credit notes
  are statutory tax documents, and ledger posting follows the company's `accounting_enabled` setting (not the licence),
  exactly like invoices. Documented and tested (`test_full_refund_…` asserts no accounting licence is needed).
* Service calls run as a per-company, non-login **service user** (`service+company<ID>@service.invalid`, random unknown
  password, no Sanctum token, no Bouncer abilities: if a service request ever reached an admin route it would be denied).
  It appears in the company's user list; do not delete it (it is re-created on demand).
* The Vercel limits apply: bodies < 64 KB, no queue/cron. PDFs render on request (dompdf, JPEG company logo).

## 2. Configuration

| Env | Default | Meaning |
|---|---|---|
| `SERVICE_API_KEYS_ENABLED` | `false` | master switch (404 when off) |
| `SERVICE_API_RATE_LIMIT` | `120` | requests / minute / key (429 + `Retry-After`) |
| `SERVICE_API_AUTH_FAIL_LIMIT` | `30` | failed key attempts / minute / IP |
| `SERVICE_API_SIGNING_SECRET` | derived from `APP_KEY` | HMAC secret of the public PDF links; **set it** so it can be rotated |
| `SERVICE_API_SIGNING_SECRET_PREVIOUS` | – | old secret accepted during a rotation overlap |

Company prerequisites (Settings): company GSTIN/state (`companies.gstin`), currency, `invoice_number_format` /
`bill_of_supply_number_format` / `payment_number_format`, and **tax types** named `CGST`, `SGST`, `IGST` for every rate the
Hub sells (e.g. CGST 9 %, SGST 9 %, IGST 18 %). A missing rate is `422 tax_type_missing` (never silently created).

## 3. Key lifecycle and rotation runbook

```bash
php artisan book:api-key:create 1 --name="TUC Now Hub" --days=365 [--scopes=customers:write,invoices:write,…]   # secret printed ONCE
php artisan book:api-key:list [--company=1]            # prefix, scopes, state, last use (never secrets)
php artisan book:api-key:rotate <id|prefix> [--revoke-old]   # new key, same company/name/scopes; old stays valid (overlap)
php artisan book:api-key:revoke <id|prefix>            # soft revoke, immediate
```
Scopes: `customers:write`, `invoices:write`, `invoices:read`, `payments:write`, `credit-notes:write`, `documents:read`, `tax:read`
(`invoices:read` and `tax:read` are reserved; no endpoint needs them yet). An invoice with inline `paid` also needs `payments:write`.

Rotation: 1) `rotate` => new token; 2) put it in the Hub (`BOOK_API_KEY`) and redeploy; 3) watch `book:api-key:list`
(`last used` of the old key stops moving); 4) `revoke` the old key. Two active keys per integration are allowed.
A leaked key: `revoke` first, then `create`. To revoke every outstanding **PDF link**: rotate `SERVICE_API_SIGNING_SECRET`
(optionally keep the old one in `…_PREVIOUS` for an overlap).

Only `sha256(secret)` is stored; keys are pinned to one company; comparison is constant-time; a `company` header that
differs from the key's company is `403 company_mismatch` (a missing header is fine; the key's company is used).

## 4. Endpoint reference (`/api/v1/service`, JSON)

All POSTs need `Idempotency-Key` (8-100 chars `[A-Za-z0-9_:-]`) else `422 idempotency_key_required`.

| Method + path | Scope | Notes |
|---|---|---|
| `GET /ping` | any | `{company_id, company_name, gstin, scopes[], key_expires_at, now}` |
| `PUT /customers/by-ref/{external_ref}` | customers:write | upsert; `201` created / `200` updated → `{id, external_ref, created}` |
| `POST /invoices` | invoices:write | create (+ inline payment) → `201` / `200 replayed` |
| `POST /invoices/{id}/payments` | payments:write | record a gateway payment |
| `POST /credit-notes` | credit-notes:write | GST credit note + refund settlement |
| `GET /documents/{external_ref}` | documents:read | status, number, totals, `payments[]`, `credit_notes[]`, signed `pdf_url` |
| `GET /documents/{external_ref}/pdf-link?ttl=900` | documents:read | `{url, expires_at}`; ttl 1-86400 |
| `GET /documents?external_ref_prefix=hub:&since=<ISO>&cursor=&limit=` | documents:read | reconciliation list, max 200/page, `next_cursor` |
| `GET /pdf/{invoice\|credit-note}/{id}?expires=&sig=` | none (HMAC) | public, single document |

### Customer
```json
PUT /customers/by-ref/hub:customer:42
{"name":"Acme Pvt Ltd","email":"ap@acme.test","phone":"+9198…","gstin":"29ABCDE1234F1Z5","state_code":"29",
 "gst_treatment":"REGISTERED","document_type":"INVOICE","currency":"INR",
 "billing":{"address_1":"…","address_2":"","city":"Bengaluru","state":"Karnataka","zip":"560001","country_code":"IN"}}
```
`document_type` `BILL_OF_SUPPLY` for zero-tax customers (export / SEZ without tax). `gst_treatment` (REGISTERED, UNREGISTERED,
SEZ, OVERSEAS…) is an additive field; default REGISTERED when a GSTIN is sent, else UNREGISTERED. Use `OVERSEAS` for exports.

### Invoice
```json
POST /invoices   Idempotency-Key: ord-TN-2026-000123
{"external_ref":"hub:order:TN-2026-000123","customer_ref":"hub:customer:42","invoice_date":"2026-12-21","currency":"INR",
 "place_of_supply":"29","reverse_charge":false,
 "items":[{"name":"TUC Book Pro","sac_hsn":"998314","quantity":1,"unit_price":100000,"tax_rate_bp":1800}],
 "taxes":[{"kind":"IGST","rate_bp":1800,"amount":18000}],"sub_total":100000,"tax_total":18000,"total":118000,
 "notes":"Discount WELCOME10 applied in the item value",
 "paid":{"amount":118000,"method":"razorpay","gateway_payment_id":"pay_abc","paid_at":"2026-12-21T10:00:00+05:30"}}
→ 201 {"id":…,"number":"INV-000325/12/2026","status":"COMPLETED","paid_status":"PAID","sub_total":100000,"tax_total":18000,
       "total":118000,"due_amount":0,"pdf_path":"/api/v1/service/documents/hub%3Aorder%3A…/pdf-link","external_ref":"…","replayed":false}
```
* There is **no discount field** in v1: fold discounts into the item values and describe them in `notes` (stored).
* `reverse_charge` must be false. `place_of_supply` is a 2-digit GST state code (`96` = export). `quantity` may be fractional.
* Foreign-currency invoices need `exchange_rate`; the invoice currency must equal the customer's currency.
* The invoice is created `SENT` (issued, never draft) with a custom-field `GST No` of the seller when the company uses it.
* No email is sent for service-created documents.

### Payment
`POST /invoices/{id}/payments` `{amount, method: razorpay|stripe|upi, gateway_payment_id, paid_at, external_ref?}`; default
`external_ref` = `hub:payment:<gateway_payment_id>` (also the ref used by inline `paid`, so the two paths dedupe against each other).
Method "Razorpay"/"Stripe"/"UPI" is created on demand. Larger than due => `422 exceeds_due`.

### Credit note
```json
POST /credit-notes
{"external_ref":"hub:refund:rf_1","invoice_ref":"hub:order:TN-2026-000123","amount":59000,
 "reason_code":"SERVICE_CANCELLED","reason":"Customer cancelled",
 "refund":{"amount":59000,"method":"razorpay","gateway_refund_id":"rfnd_1","refunded_at":"2026-12-22T09:00:00+05:30"}}
```
Send exactly one of `amount` (tax-inclusive total) or `items[{name,quantity,unit_price,sac_hsn?,tax_rate_bp?}]`.
By `amount`, taxable value and every tax row of the original invoice are scaled pro-rata with the largest-remainder method, so
the parts add up to `amount` to the paisa (CGST/SGST stay within 1 paisa of each other). The note is linked to the invoice
(`original_invoice_number/date`, GSTR-1 CDNR ready), dated, numbered `CN-…`, reduces the receivable and, with `refund`, books the
REFUND settlement (Dr AR, Cr bank/cash by the payment method). Without `refund` it is applied to the open invoice balance.
Reason mapping to the GSTR-1 reasons: SERVICE_CANCELLED/CHARGEBACK → `sales_return`, DUPLICATE → `correction_in_invoice`,
GOODWILL → `post_sale_discount`, OTHER → `others`; the original code is kept in `reason`.

## 5. GST rules (shared fixtures: `docs/fixtures/gst-cases.json`, asserted by both repos)

* line = round_half_up(qty × unit_price); line tax = round_half_up(line × rate_bp / 10000), integers only.
* Intra-state (place of supply = company state): CGST = floor(tax/2), SGST = tax − CGST. Inter-state, SEZ and export: IGST.
  OVERSEAS recipient or POS `96` => export. Bill of Supply: no tax at all.
* Server recomputes. `total_mismatch` (422, `details:{expected,received,supply}`) unless the **tolerance rule** holds, for
  tax-inclusive prices where gross − taxable can be 1 paisa away from round(taxable × rate): every tax kind within ±1 minor unit
  of the recomputed one, same kinds, `sub_total` exact, `total == sub_total + tax_total`, and `total == paid.amount` when
  `paid` is present. Then the **client's tax is stored** (the customer paid it) and `service_api_audit.tax_rounding_adjust` records the paise.
* `tax_split_mismatch` (422): same total, but CGST/SGST/IGST differ from Book's place-of-supply decision.
* Divergence found while aligning with the Hub's fixtures: Book originally rounded each component separately (a 12 350 line @18 %
  gave 1112 + 1112); the Hub rounds the tax and splits it (1111 + 1112). Book now uses the Hub's rule; all Hub cases pass (the negative-amount clamp is Hub-side and skipped).

## 6. Error codes

`{ "error": "<code>", "message": "…", "details": {…} }`

| Status | Codes |
|---|---|
| 401 | `invalid_key`, `key_revoked`, `key_expired` |
| 403 | `scope_missing`, `company_mismatch`, `invalid_signature` (PDF link) |
| 404 | `not_found` (feature off), `customer_not_found`, `invoice_not_found`, `document_not_found` |
| 409 | `external_ref_conflict` (`details.existing_id`), `request_in_progress` (`Retry-After`) |
| 410 | `link_expired` |
| 422 | `amount_out_of_range`, `zero_total_invoice`, `validation_failed`, `idempotency_key_required`, `idempotency_key_reused`, `total_mismatch`, `tax_split_mismatch`, `tax_type_missing`, `place_of_supply_undetermined`, `invalid_tax_rate`, `currency_mismatch`, `unknown_currency`, `exceeds_due`, `exceeds_invoice`, `unsupported_invoice`, `accounting_rule` |
| 429 | `rate_limited`, `too_many_attempts` |
| 503 | `db_unsafe_prepares` (startup self-test, see §8 step 0) |

The Hub retries only 408/429/5xx/network; 4xx are terminal.

## 7. Security model

Hashed, scoped, company-pinned, rotatable, audited keys; constant-time compare (dummy compare for unknown prefixes); per-key
rate limit and a failure limiter keyed by (key prefix + IP) with a per-IP ceiling that only ever counts/blocks INVALID credentials (a valid key is never locked out);
**RateLimiter uses the default cache store: production needs a shared one (`CACHE_DRIVER=database`/redis); with `array` or per-lambda `file` the counters are per instance**; flag off => 404; `service_api_audit` stores key id, company, route, status, error code, Idempotency-Key,
external_ref, IP, duration — **never bodies or PII** (failures are audited only for prefixes that match an existing key, at most one row per (code, key) per minute, never for 429s from the failure limiter; retention: `php artisan book:api-audit:prune [--days=90]`, run from an external trigger, there is no cron);
service user cannot log in and has no abilities; signed PDF links are HMAC-SHA256 over `v1|company|kind|id|expires`
with a separate secret, one document, ttl ≤ 24 h (also enforced at verification), uniform 403 for unknown id and bad signature,
`Cache-Control: private, no-store`, throttled; the public path matches the existing `*/pdf/*` per-IP throttle too.
TLS is terminated by Vercel; never log the key.

## 8. Rollout (production)

0. **Prerequisite: the bank-account 25P02 fix must be live first.** On Neon's pgbouncer the 2nd Laravel prepared statement
   inside a transaction can fail in production with SQLSTATE 25P02 (hypothesis: PDO `DEALLOCATE` rejected through the pooler;
   candidate fix `PDO::PGSQL_ATTR_DISABLE_PREPARES` in the `pgsql` options of `config/database.php`, verified for boolean
   inserts on the test branch; NOT changed in this branch). The service endpoints run many statements per transaction, so they
   would fail half-way. Guard: every service request first runs (once per PHP process, cached; a failure is re-tested after 30 s)
   a 3-statement self-test in a transaction on the live connection and answers `503 db_unsafe_prepares` (+ `Retry-After`) when
   it fails. Do not enable the flag until `GET /api/v1/service/ping` answers 200 in production.
1. **Backup** first (scratchpad `backup_neon.py`, full logical export to `~/Backups/pth-crater/`, never to R2).
2. Merge the branch to `master` **only when ready to deploy** (every master commit auto-deploys). The flag is off, the new
   code is inert (routes 404; `external_ref` is only written by service calls; `SerialNumberFormatter`, `SalesNoteService`
   and `IdempotencyKey` changes are behaviour-preserving for existing routes).
3. Run DDL on the **UNPOOLED** host (`DATABASE_URL_UNPOOLED`): `php artisan migrate --force`
   (`2026_12_27_000000_create_service_api_tables` = new tables only; `2026_12_27_000100_add_external_ref_columns` ALTERs
   customers/invoices/payments/sales_notes: nullable column (`ADD COLUMN IF NOT EXISTS`, `lock_timeout` 5 s) + `CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS` (the migration is
   non-transactional so writes are not blocked; invalid leftovers of an interrupted build are dropped and rebuilt; both idempotent).
   Run it **off-peak**, on the unpooled host, after terminating idle-in-transaction sessions. `down()` drops the indexes only and keeps the columns (data).
4. After the ALTERs, clear stale pgbouncer plans (`pg_terminate_backend` on idle pgbouncer backends if permitted), else lists
   fail with "cached plan must not change result type".
5. Company setup: GSTIN/state, number formats, CGST/SGST/IGST tax types (see §2). Create the tax types for each Hub rate.
6. Set Vercel env `SERVICE_API_KEYS_ENABLED=true` and `SERVICE_API_SIGNING_SECRET` (apply only to deployments built afterwards → redeploy).
7. `php artisan book:api-key:create <company> --name="TUC Now Hub" --days=365`, hand the token to the Hub (`BOOK_API_KEY`).
8. Hub: `BOOK_INVOICING=shadow`, check `GET /ping` (company_id and gstin) and reconciliation, then `on`.

Rollback: set `SERVICE_API_KEYS_ENABLED=false` (instant 404; data stays). Keys can be revoked individually.

## 9. Compliance notes and what is NOT implemented

* Invoices carry seller GSTIN (via the `GST No` custom field and the company profile), SAC/HSN per line, place of supply and the
  tax split; credit notes are dated, numbered, linked to the original invoice, and appear in GSTR-1 CDNR (`/accounting/sales-notes/cdnr`).
  Section 34 CGST: a credit note must be declared in the return of the month of issue and no later than **30 November following the
  financial year** (or the annual return date, whichever is earlier). Retention ≥ 6 years. Confirm with the accountant.
* **Not implemented:** e-invoicing (IRN / QR) — required above the aggregate-turnover threshold (₹5 crore at the time of writing; confirm);
  the field `irn` is reserved only conceptually, no column exists yet. Reverse charge (must be `false`). Discount fields,
  debit notes, invoice cancellation/amendment via the service API, per-line GST on foreign-currency export refunds beyond the
  pro-rata of the original invoice, an admin UI for keys (CLI only, so no new UI strings).
* Limits and decisions: a line or document above 3 000 000 000 minor units is `422 amount_out_of_range` (field-level caps answer `validation_failed`);
  a zero-total invoice is refused (`zero_total_invoice`); `quantity` has at most 6 decimals; every `base_*` conversion is rounded half-up (bigint columns).
* Credit notes: check + issue + refund run in ONE transaction (`companies FOR UPDATE`, then the invoice row), so parallel notes cannot over-credit or
  over-refund; by-item notes are also capped per tax kind (CGST/SGST/IGST) to what remains on the invoice; Bill of Supply is decided by `customers.document_type`.
* Dedupe: a unique violation on `(company_id, external_ref)` during creation (stale-claim takeover, parallel twin) completes as `200 replayed` (or 409
  `external_ref_conflict` when the colliding reference is not this request's document); the ledger row is re-created if it was lost.
* The per-company service user gets its `user_company` row once (key creation / first call, exists-guarded, unique-email race tolerant) and is excluded from the admin user list and counts.
* Tax-inclusive pricing is the Hub's concern; Book always receives net item values + the Hub's tax and applies the tolerance rule.

## 10. Tests

`tests/Unit/ServiceApi/*` (pure; run in the default hermetic suite) and `tests/Feature/ServiceApi/*` (pgsql only: the Neon **TEST** branch or a
LOCAL loopback Postgres; they refuse any other host and skip on sqlite). Feature tests create one throw-away company per class and delete it
afterwards (`tearDownAfterClass` boots its own app for the cleanup). Concurrency tests spawn real PHP processes (`tests/Support/create_invoices.php`,
`tests/Support/parallel_ops.php`).

Run locally (fast; the remote test branch stalls from some networks): `initdb` a throw-away cluster, `createdb`, `php artisan migrate --force`
(the full 142-migration chain runs on an empty database), then phpunit with the env pointing at 127.0.0.1.

Verified results (local PostgreSQL 15, 2026-12-22): see the final table below, kept honest by the last full run.

| Suite | Result |
|---|---|
| `tests/Unit/ServiceApi` | 45 tests, 5334 assertions, 0 failures, 1 skipped (Hub negative-amount clamp is Hub-side) |
| `tests/Feature/ServiceApi` | 66 tests (46 original + 20 hardening), 0 failures (see commit message for the assertion count) |

Not verified: behaviour on Neon/pgbouncer (25P02 self-test only exercised on the local direct connection; its failure path is unit-simulated),
dompdf PDF rendering with a real company logo on Vercel (rendered locally only), shared-cache behaviour of the rate limiters in production.
