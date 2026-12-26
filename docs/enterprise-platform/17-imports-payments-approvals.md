# 17 - Tally import, payment links, approvals

Three licensed modules (`Modules/TallyImport`, `Modules/PaymentLinks`, `Modules/Approvals`). Each has a `module.json`,
migrations under `Database/Migrations` (loaded by `ModuleServiceProvider`, new tables only), routes gated by
`->middleware('module:<slug>')`, and code in the `Modules\<Name>` namespace (already PSR-4 mapped in `composer.json`).
Companies 1 and 2 are grandfathered, everyone else needs the marketplace entitlement (`tally-import`, `payment-links`,
`approvals`; all depend on `accounting`). Status: **backend and tests done; no web/mobile UI yet** (see "Not done").

Run the tests (sqlite `:memory:`, hand-built schema, no network, mail faked):
`vendor/bin/phpunit tests/Unit/Modules/Enterprise` (36 tests).

## 1. Tally import (`/api/v1/tally-import/*`, owner only)

Flow (every step is a separate small request, bodies stay under the 64 KB Vercel limit):

| Step | Endpoint |
|---|---|
| create batch (optionally with <= 40 KB `content`) | `POST /batches {format?: xml or json, content?}` |
| upload the file in chunks of <= 40000 bytes | `POST /batches/{id}/chunks {index, data}` (idempotent per index) |
| parse and store one record per Tally object | `POST /batches/{id}/parse` |
| mapping overrides (optional) | `PUT /batches/{id}/mapping {group_types, party_kinds, post_opening_balances, opening_date, tax_map}` |
| dry-run preview (writes nothing, up to 5000 records) | `POST /batches/{id}/dry-run` |
| import in bounded batches until `remaining = 0` | `POST /batches/{id}/run {limit<=1000, retry_errors}` |
| error report (JSON, or `?format=csv`) | `GET /batches/{id}/errors` |
| tie-out report | `GET /batches/{id}/tie-out` |

Mapping rules

* Groups: Tally primary groups are not created; user groups become header accounts (codes `T00001`...), type from the parent chain
  (Capital -> equity, Sales/Direct+Indirect Income -> income, Purchase/Expenses -> expense, Loans/Duties/Provisions/Creditors -> liability,
  Assets/Bank/Cash/Stock/Debtors -> asset). Unknown chains are errors until `group_types` is given.
* Ledgers: under Sundry Debtors -> customer, Sundry Creditors -> vendor, everything else -> account. Override with `party_kinds`.
  An existing account/customer/vendor/item with the same name (case-insensitive) is linked, not duplicated.
* Stock items -> items (price = rate in minor units, HSN, unit matched by name).
* Vouchers (sales, purchase, receipt, payment, journal, contra, credit note, debit note) -> one balanced journal entry each through
  `LedgerService` (`source_type = tally_voucher`). Party lines hit the AR / AP system accounts resolved with `AccountResolver`
  (customer tagged). Credit/debit notes are posted as Tally writes them (same direction as the app's sales credit note). Stock
  journals, delivery/receipt notes, orders etc. are skipped and listed with counts in the dry-run/run `skipped` field. Unbalanced
  vouchers are errors (nothing posted).
* Duties & Taxes ledgers (CGST/SGST/IGST/Cess, input/output, TDS/TCS) and round-off ledgers map onto the system GST/tax accounts, not new
  liability accounts; `preview.tax_mapping` in the dry run shows the suggestion, `mapping.tax_map` overrides (`none` = plain account).
* Opening balances (opt-in, dated `opening_date`, default the export's BOOKSFROM): account ledgers vs Opening Balance Equity; customer and
  vendor ledgers as opening AR/AP (journal on the AR/AP account vs Opening Balance Equity, customer tagged) with one row per bill
  (`BILLALLOCATIONS.LIST`) in `tally_ledger_lines`; vendor credit balances without bill detail still go to `vendors.opening_balance`.
  The dry-run `preview` shows the totals before anything is written. Imported party balances appear in the AR/AP aging reports and tie to the GL
  (docs/enterprise-platform/23, section 9).
* `GET /batches/{id}/tie-out`: per-ledger Tally balance vs imported balance, difference list and GL checks.
* Idempotent: `tally_external_ids` maps (company, kind, Tally name/GUID) to the target row; same payload hash = `unchanged`,
  changed payload = update (voucher journal replaced). Re-uploading the same export creates nothing.
* JSON input is the flat schema: `{"groups":[{name,parent}],"ledgers":[{name,parent,opening_balance,opening_type,email,phone,gstin}],
  "stock_items":[{name,unit,rate,hsn}],"vouchers":[{guid,type,number,date,narration,entries:[{ledger,amount,side:"Dr"|"Cr"}]}]}`.
  XML is Tally's `ENVELOPE/.../TALLYMESSAGE` export (entities are never resolved).

Owner steps: none besides licensing. Take a backup before the first real import (see CLAUDE.md), import into a company with
`accounting` enabled, run `dry-run` first and read the error report.

## 2. Payment links (`/api/v1/payment-links/*`, public pay page and webhook)

* Adapter interface `PaymentGateway` with `RazorpayGateway` (real) and `FakeGateway` (tests/staging: `PAYMENT_LINKS_DRIVER=fake`).
* Per-company credentials, encrypted with the app key (`Crypt`), write-only over the API:
  `PUT /payment-links/settings {key_id, key_secret, webhook_secret}`; `GET` shows only whether they are set and the last 4 of the key id.
  Rotating `APP_KEY` makes stored credentials unreadable: re-enter them.
* `POST /payment-links/invoices/{invoice} {amount?, expires_in_days?, accept_partial?}` creates a Razorpay payment link (INR only,
  amount in paise, `1.00 <= amount <= due`). `POST /payment-links/{id}/cancel`.
* Public pay page `GET /api/v1/pay/{token}` requires a valid signed URL (`pay_url` in the link payload), shows the invoice of the
  link's own company and sends the payer to the Razorpay short URL. Never trusts a `company` header.
* Webhook `POST /api/v1/webhooks/payment-links/{key}`: `{key}` is a per-company random path segment that selects the company; the body
  must carry a valid `X-Razorpay-Signature` (HMAC-SHA256 of the raw body with that company's webhook secret) or the answer is 401.
  Events: `payment_link.paid|partially_paid|cancelled|expired`, `refund.processed`.
* Reconciliation: each captured payment creates a TUC Book Payment through `Payment::createPayment` (invoice due and paid status updated,
  excess kept as customer advance) and is posted to the ledger (`PostingQueue::flush`). Partial payments accumulate on the link
  (`partially_paid` -> `paid`). Refunds update `refunded_amount` and the status (`partially_refunded`/`refunded`); **reversing the receipt
  in the books remains a manual action**.
* Exactly once: `webhook_inbox` (event id) + unique `(company_id, gateway_payment_id)` inserted before the payment inside the same
  transaction. A failed delivery returns 500 so Razorpay retries; the retry is processed once.

Owner actions (per company that wants payment links)

1. Razorpay Dashboard -> Account & Settings -> API keys: generate a key; note the Key Id and Key Secret.
2. Choose a webhook secret (random 24+ chars) and save key id, key secret and webhook secret with `PUT /payment-links/settings`.
   `GET /payment-links/settings` then returns `webhook_path`.
3. Razorpay Dashboard -> Webhooks -> add `https://<your-domain><webhook_path>` with that secret and the events
   `payment_link.paid`, `payment_link.partially_paid`, `payment_link.cancelled`, `payment_link.expired`, `refund.processed`.
4. Use test-mode keys first. Set `PAYMENT_LINKS_DRIVER=fake` on preview/staging deployments so they can never reach Razorpay.
5. Payments land under a payment method named "Razorpay" (auto-created), which the posting rules map to account 1120 Undeposited Funds;
   reconcile the settlement to the bank from the bank feed as usual.

## 3. Approvals (`/api/v1/approvals/*`)

* Rules per company (owner only): `document_type` (`bill`, `expense`, `bill_payment`, `journal_entry`), amount band
  (`min_amount`..`max_amount`, minor units; the most specific matching rule wins), approvers as steps (`user` id or `role`
  name, `owner` = the company owner), `mode` `sequential` (one step per approver, in order) or `any_of` (one approval suffices),
  `allow_self_approval` (default **false**).
* States: `pending`, `approved`, `rejected`, `cancelled`, `superseded`. Gating: `PurchasePostingService::syncBill/syncBillPayment`,
  `PostingService::syncExpense` and `POST /accounting/journal-entries` ask `ApprovalGate`. A document that matches a rule is **not in
  the ledger** until approved (journal entries are parked as a request and answered `202`, then posted on approval). Changing the
  amount after approval pulls the document out of the ledger and starts a new request. Fails closed once the module is active.
* Controls: no self-approval (also not through a delegation), one person cannot supply two approvals of one request, a rejection needs
  a comment, decided requests are immutable, role approvers are limited to members of the company.
* Delegation: `POST /approvals/delegations {to_user_id, starts_at, ends_at}` lets a colleague act for you inside the window
  (recorded as `on_behalf_of`); revocable.
* Trail: `approval_actions` is append-only (submit, comment, approve, reject, cancel, supersede, release) and every action is also sent to the
  audit log. Mail goes through the configured mailer (SES): approvers when a step opens, the requester on the outcome.
* Users: `POST /approvals/requests {document_type, document_id}` (re)submits an existing document, `GET /approvals/requests`,
  `GET /approvals/requests/{id}`, `POST .../approve|reject|comments|cancel`.

Owner actions: create the rules (API until the screen exists), make sure the approvers are members of the company, and check the mail
(SES) configuration so notifications are delivered.

Known limits: bulk paths (`accounting:backfill`, `PostingService::bulkReplace`) bypass the gate; a vendor payment awaiting approval has
already reduced the bill's due amount, only its ledger entry waits; invoices and credit notes are not gated.

## Not done / unverified

* No Vue or mobile screens (the web build uses the pinned vite 2.6.14 toolchain and was not rebuilt), so there are no new UI strings and
  no locale changes; `python3 scripts/i18n-check.py` still reports all locales complete. When screens are built, add their strings to
  every locale (web and mobile).
* `InvoicePaymentRecorder` (the real `Payment::createPayment` path) and the real `RazorpayGateway` HTTP calls have no automated
  end-to-end test: the suite uses a fake recorder and `Http::fake`. Verify one test-mode payment on a preview deployment.
* Everything ran on sqlite; Postgres-only pieces (deferred balance trigger, audit hash chain, row locks) were not exercised. Audit events
  are emitted but were asserted only through each module's own trail tables.
* Tally JSON support is the flat schema above, not Tally Prime's native JSON; XML is tested with a fixture in the documented TallyPrime layout (`tests/Fixtures/tally/`), not a captured export from a live Tally. New table `tally_ledger_lines` (module migration `2026_12_28_...`) must be migrated first. Tests: `tests/Unit/Modules/Enterprise/TallyImportFidelityTest.php`.
