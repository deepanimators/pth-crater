# 24 - End-to-end flow report (isolated harness, current code)

Date: 2026-12-26/27. Branch `worktree-agent-a34467557afed9dc2` (not pushed, not deployed). Everything below was run for real
against the throwaway local Postgres (`~/.cache/tucbook-e2e`, port 54329, db `tucbook_e2e`) and `php -S 127.0.0.1:8765`; production
and the Neon databases were never contacted (every command ran under `env -i`, parent shell variables did not reach PHP; the
harness guards in `tests/e2e/global-setup.ts` and `setup/seed*.php` stayed in place).

Environment note: the Homebrew formula `php@8.3` on this machine is a symlink to PHP **8.4.5** (no 8.3 binary exists). The app boots
and every spec passes on 8.4 with `-d error_reporting=0` (the harness already does that); production runs PHP 8.1. Behaviour that
differs between 8.1 and 8.4 (see bug 1) is called out.

## Result

| | before (baseline, unchanged code, 14 specs) | after (this branch, 24 specs) |
|---|---|---|
| Specs | 14 | 24 |
| Tests | 120 | 231 |
| Passed | 114 | **229** |
| Failed | 4 | **0** |
| Flaky (passed only on retry) | 0 | **0** |
| Skipped | 2 | 2 |
| Wall time | 4.5 min | 5.4 min |

The 4 baseline "failures" were `test.fail()` tests that now PASS because the bugs they pinned were already fixed in the code
(`06` x3 cross-tenant, `05` DELETE routes); Playwright reports "expected to fail but passed". They are converted to normal
assertions. The 2 skips are unchanged and justified: `09` customer pays online (the portal has no pay-now route; the payment-link
flow is covered in `21`), `12` AI assistant panel (no UI/provider to drive).

### Per spec (final fresh-DB run, `full2`)

| Spec | Tests | Passed | Failed | Skipped | Notes |
|---|---|---|---|---|---|
| 01-auth | 8 | 8 | 0 | 0 | logout test fixed (clicked a dashboard row menu instead of the user menu) |
| 02-company-onboarding | 5 | 5 | 0 | 0 | |
| 03-customers-items-taxes | 8 | 8 | 0 | 0 | |
| 04-sales-documents | 17 | 17 | 0 | 0 | `test.fail` for PDF body / NULL currency converted (bugs fixed, see below) |
| 05-recurring-expenses-payments | 9 | 9 | 0 | 0 | DELETE-route `test.fail` converted |
| 06-tenant-isolation | 11 | 11 | 0 | 0 | 3 `test.fail` converted; list test now searches (list grew past 100 customers) |
| 07-settings | 5 | 5 | 0 | 0 | |
| 08-roles-permissions | 6 | 6 | 0 | 0 | |
| 09-customer-portal | 5 | 4 | 0 | 1 | online payment skipped (no such route) |
| 10-purchases | 7 | 7 | 0 | 0 | |
| 11-accounting-banking | 15 | 15 | 0 | 0 | `test.fail` for clearing a setting converted (bug fixed) |
| 12-audit-backup-ai | 11 | 10 | 0 | 1 | AI panel skipped |
| 13-ux-i18n-theme-a11y | 11 | 11 | 0 | 0 | |
| 14-ui-invoice-create | 2 | 2 | 0 | 0 | waits for the priced line before Save |
| **15-ledger-tieout** (new) | 8 | 8 | 0 | 0 | |
| **16-purchases-itc** (new) | 6 | 6 | 0 | 0 | |
| **17-banking-expenses** (new) | 11 | 11 | 0 | 0 | |
| **18-cron-recurring** (new) | 6 | 6 | 0 | 0 | |
| **19-public-api** (new) | 15 | 15 | 0 | 0 | |
| **20-gst-compliance** (new) | 15 | 15 | 0 | 0 | |
| **21-inventory-approvals-paylinks** (new) | 13 | 13 | 0 | 0 | |
| **22-tally-privacy-audit** (new) | 12 | 12 | 0 | 0 | |
| **23-rbac-session-service-mfa** (new) | 19 | 19 | 0 | 0 | |
| **24-spa-screens** (new) | 6 | 6 | 0 | 0 | |

## Flows covered by the new specs (all through real HTTP / the real browser)

| Flow | Spec | What is asserted |
|---|---|---|
| customer -> CGST/SGST tax types -> INV and BOS invoices -> payments -> credit note | 15 | BOS carries no tax; **trial balance balances**; AR = 168000 after posting and **0 after full payment**; CGST/SGST payable 9000/9000, 8100/8100 after the 118.00 credit note; **GSTR-1 totals = ledger**, GSTR-3B `reconciliation.tied` true, CDNR row; all money in minor units |
| purchases: vendor GSTIN -> bill (CGST+SGST) -> receive -> payment | 16 | AP credited 118000, input GST 18000, DRAFT bill not booked, ITC-ineligible tax excluded from GSTR-3B ITC, AP back to 0 after payments |
| bank account create (production 500), statement import, categorise, reconciliation | 17 | SPA payload / cash / minimal / linked-ledger variants 201; 4 concurrent creates; 422 not 500 on bad input; ledger balance = statement closing balance, `difference` 0 then -2000 after undo |
| expenses with attachment | 17 | 30 KB PNG accepted and read back byte-for-byte, 60 KB refused 422 (limit 48 KB), `.html` refused, other tenant 403/404 |
| `/internal/cron/run`: CRON_SECRET (bearer + `X-Cron-Secret`) and hub-signed X-Signature v2 | 18 | 404 without/with wrong credentials, stale ts / other installation / version 1 / signature minted for `/backup` refused; due recurring invoice generated exactly once; BOS recurring has no tax; paused one not generated |
| Public API keys | 19 | key shown once; revoked -> 401; `invoices/estimates/payments:write` with Idempotency-Key (replay returns same row + `Idempotent-Replayed`, reuse with another body 422); read-only/write-only scope denial 403; cross-tenant read/update/pay/create denied; same idempotency string in two companies does not collide |
| GST compliance with the fake GSP | 20 | GSTR-1/3B export + download + range limit + foreign GSTIN refused; GSTR-2B import -> exact / mismatch / missing_in_books, claimable ITC (lower amount on mismatch), upsert on re-import, IMS, CSV; credentials never echoed; DRAFT and BOS refused for e-invoice; IRN generated through the outbox and idempotent; e-way bill generate/vehicle/cancel; tenant isolation |
| inventory | 21 | opening receipt valuation; DRAFT invoice does not move stock, SENT invoice issues 3 of 10 and posts COGS 30000; negative stock blocked + `resync` reports `blocked`; bill receipt adds stock at cost; adjustment + reverse; other tenant denied |
| approvals gate | 21 | bill in the rule band is received but AP is not credited until approved; rejected stays out; out-of-band posts immediately; other tenant cannot decide |
| payment links (fake gateway) | 21 | secrets never returned; DRAFT/under/over amount refused; signed pay page 200, tampered signature 403; webhook bad signature 401, unknown key 404, signed event records one payment, redelivery `duplicate`, same gateway payment id under another event id ignored |
| Tally import | 22 | fixture `tests/e2e/fixtures/tally-sample.xml`; chunked upload, parse, dry run writes nothing, run, re-run idempotent, XXE not resolved, other tenant 404 |
| privacy / DPDP | 22 | principal export audit-logged and tenant scoped; erasure needs `confirm`, anonymises the customer, keeps the invoice, cannot be completed twice |
| audit chain + `audit_log_heads` HMAC | 22 | verify true for both companies; UPDATE/DELETE on `audit_logs` refused by the DB trigger; tampered head HMAC and a moved head hash are detected, restored head verifies again |
| RBAC matrix, `RBAC_LEGACY_FALLBACK=false` | 23 | accounting+purchases viewer: 200 reads, 403 writes (create/reverse), 403 on every ungranted module; `edit-accounting` no longer opens banking/gst/approvals/tally/payment-links; inventory clerk create but not approve/settings; GST viewer view but not run; owner control; backups never open |
| session cookie on a second hostname | 23 | primary host -> `Domain=127.0.0.1`; second known host -> host-only; unknown host unchanged; real browser login + navigation on `localhost:8765` |
| service (hub) API | 23 | no/bad key refused; customer upsert by ref (201 then 200); GST invoice (118000) with Idempotency-Key replay; same ref + different body refused; gateway payment -> PAID, replay not double-paid, books balance; document + pdf-link; service key unusable as admin token |
| MFA login | 23 | enrol/confirm, recovery codes, 403 `mfa_required` on every business endpoint, TOTP challenge, recovery code single use, wrong password never reaches MFA, disable needs a valid code |
| SPA in the browser | 24 | login (wrong password), dashboard, 17 main screens, invoice create with **live totals** (3 x 500.00 -> 1,500.00 -> 2 x -> 1,000.00, saved sub_total 100000), settings save, logout. Any console error / pageerror / failed request / HTTP >= 400 except 401 fails the test; 401s are recorded as annotations (none occurred on the happy paths) |

## Product bugs found and fixed (each with a regression test)

| # | Bug | Fix (file:line) | Test |
|---|---|---|---|
| 1 | **Bank account create 500 on production** (SQLSTATE 25P02). Root cause (evidence, see below): pdo_pgsql prepares every statement as a named server-side statement and, on PHP 8.1, sends a SQL-level `DEALLOCATE pdo_stmt_*` when the statement is destroyed; behind Neon's pgbouncer (transaction pooling) that DEALLOCATE targets a name the pooler/backend does not know, fails and aborts the open transaction, so the next statement in `BankAccountService::create`'s `DB::transaction` answers 25P02. | `config/database.php:70-74` sets `PDO::PGSQL_ATTR_DISABLE_PREPARES` (env `DB_DISABLE_PREPARES=false` reverts); comment in `BankAccountsController.php` updated | `17` (all variants), `tests/e2e/setup/pooler-prepare-repro.php` (named statements alive: 2 -> 0) ; full 231-test suite runs with the option on |
| 2 | **Concurrent bank-account creates -> HTTP 500** (double click / two tabs): both pick the same free ledger code, the loser fails `accounts_company_id_code_unique`. Reproduced locally (4 parallel POSTs), also a plausible second cause of the production error. | `app/Services/Accounting/BankAccountService.php:70` serialises code allocation with the company row lock (same lock the ledger uses) | `17` "concurrent creates" |
| 3 | **POST `/internal/cron/run` and `/internal/cron/backup` answered 419 (CSRF)** before the credentials were checked, so the documented hub-signed POST scheduler (and any POST cron) could never work. GET (Vercel Cron) was unaffected. | `app/Http/Middleware/VerifyCsrfToken.php:27` excludes `internal/cron/*` (the controllers authenticate with CRON_SECRET / HMAC) | `18` |
| 4 | **GSTR-2B report/fetch 500**: `'period' => 'required|regex:/^(0[1-9]|1[0-2])...$/'` - the `|` inside the string rule is split by the validator (`preg_match(): No ending delimiter`). | `Modules/GstCompliance/Http/Controllers/Gstr2bController.php:28,38` array-syntax rules | `20` |
| 5 | **Invoice/estimate/payment PDF fallback body was corrupt** (HTTP status/header block before `%PDF-`): `response()->make($pdf->stream())`. | `app/Traits/GeneratesPdfTrait.php:29` uses `$pdf->output()` | `04` "PDF body starts with %PDF-" |
| 6 | **Customer created without `currency_id` -> every PDF for it 500s.** | `app/Http/Requests/CustomerRequest.php:176-186` defaults to the company currency on create | `04` NULL-currency test |
| 7 | **Clearing a company setting (`payment_details`, `gst_numbers`, `accounting_lock_date`) -> 500** (`company_settings.value` NOT NULL, empty string converted to null). | `app/Models/CompanySetting.php:48` stores `''` | `11` |
| 8 | **Fake payment gateway reused the same link id per request**, so a company's second payment link hit the unique `(company, provider, gateway_link_id)` key (dev/e2e only). | `Modules/PaymentLinks/Gateways/FakeGateway.php:27` random suffix | `21` |
| 9 | Tests that pinned already-fixed bugs (cross-tenant payment/clone/convert, DELETE routes 500) turned red by design ("expected to fail but passed"); converted to normal assertions. | `06`, `05` | - |

### Bank-account 500: what is proven and what is not

* Proven locally: the SPA payload creates the account (201) on this code; the concurrent-create race (bug 2) reproduced and is fixed;
  `pooler-prepare-repro.php` shows default pdo_pgsql keeps named server-side statements (2 alive in the session) and with the new
  option there are 0, i.e. nothing is left to `DEALLOCATE`.
* NOT reproducible here: the pgbouncer failure itself. No pgbouncer is installed, and PHP 8.4 closes statements at protocol level
  (no SQL `DEALLOCATE`), so the mechanism that fails on PHP 8.1 + Neon cannot be triggered on this machine.
* Therefore bug 1 is a root-cause fix backed by the documented hypothesis (`docs/integrations/hub-billing.md` section 8, audit F7/P1-5)
  and by the commit trail; **verify on the Neon TEST branch / after deploy** with `POST /api/v1/accounting/bank-accounts` and the
  hub-billing guard `GET /api/v1/service/ping` (200). Risk of the option itself: parameters are sent with `PQexecParams` (no plan reuse),
  a standard setting for transaction poolers; all 231 e2e tests pass with it, and it can be switched off with one env var.

## Bugs / gaps found and NOT fixed (with reason)

| # | Finding | Why not fixed |
|---|---|---|
| O-1 | `POST /invoices` accepts the same tax at item level **and** invoice level; the ledger posts both and silently hides the difference in the Rounding account (a 118.00 invoice posted CGST 180.00 + SGST 180.00 and a Dr Rounding 180.00). The SPA and the mobile app send one level only (`tax_per_item`), so only API clients that double-send are hit. The shared test helper `docPayload` double-sends; spec 15 sends one level on purpose. | Needs an owner decision (reject at validation vs. choose by `tax_per_item`) and touches `PostingService::invoiceTaxRows`, GST readers and Tally/public-API payloads. Documented here and in `15`. |
| O-2 | **SPA cannot complete MFA**: `MfaChallenge.vue` exists but is not routed/built (`public/build` has no `mfa/challenge`). An enrolled user gets 403 `mfa_required` on every API call after a password login. Covered at API level in `01` and `23`; `23` records the UI behaviour as a known gap. | Fix = wire the component into the router/axios 403 handler and rebuild `public/build` with the pinned toolchain (vite 2.6.14 ...), which rewrites hundreds of committed assets that go straight to production. Not done in an e2e task. |
| O-3 | Authorization runs after validation on some accounting endpoints: a viewer posting an empty journal gets 422 instead of 403 (no data leaks; a valid body gets 403). | Low risk; changing the order is a controller-wide refactor. |
| O-4 | Hub-signed call **replay protection** cannot be exercised end to end: `HubSignedRequest` uses `Cache::add` and the harness runs `CACHE_DRIVER=array` (per request). Covered by `tests/Unit/Cron/HubSignedRequestTest.php`; `18` asserts the accept path only. | Switching the harness cache driver changes throttle/lockout behaviour of the older specs. |
| O-5 | Real GSP behaviour, the GST portal JSON schema, real Razorpay, real Plaid/SES/R2, request-size limits (64 KB edge) and the read-only filesystem of Vercel are not emulated by `php -S` (only the app-level 48 KB upload limit is asserted). | Out of scope for the isolated harness. |
| O-6 | Legacy sqlite unit suites (`tests/Unit` model tests, `tests/Feature/Admin|Api|Customer`) fail on sqlite in this environment: 92 of 623 tests, all `near "OR": syntax error` from the plpgsql migrations or missing tables. None involve the changed files; they need Postgres (CI / Neon test branch). The new fixes are covered by the e2e specs instead. | Environment, not code. |
| O-7 | Not covered end to end: mobile app (`mobile/`), AI assistant (no UI/provider), TDS/TCS endpoints, GST e-invoice cancel and GSTR-2B `fetch` through the fake GSP, customer-portal online payment, Plaid. | Time; listed so nobody assumes they are covered. |

## Flaky / environment notes

* `php -S` closes idle keep-alive sockets: the Playwright API client sends `Connection: close` (`helpers/api.ts`) to avoid
  sporadic `ECONNRESET`. Two single `ECONNRESET`s were seen before that change and none after (3 full runs).
* A cold `php -S` start can take about 30 s for the first request; specs create uniquely named data and use a random historic
  month (2002-2024) for ledger/GST windows so re-runs against a non-reset database stay isolated (trial balance is cumulative,
  so specs 15, 16, 21 use deltas against a baseline).
* The DB is wiped on every `npm test` (`setup/prepare.sh`: `migrate:fresh`, seeds, hub identity + service key).

## Harness changes

* `setup/env.sh`: `CRON_SECRET`, `SERVICE_API_KEYS_ENABLED`, `GST_GSP_PROVIDER=fake` + `GST_ALLOW_FAKE_GSP`, `PAYMENT_LINKS_DRIVER=fake`,
  `RBAC_LEGACY_FALLBACK=false`, `localhost:8765,localhost` added to `SANCTUM_STATEFUL_DOMAINS` (second hostname).
* `setup/seed-hub.php` (called by `prepare.sh`): hub installation id + install secret (for signed cron calls) and a service API key
  written to the gitignored `tests/e2e/.auth/service-key.txt`.
* `setup/pooler-prepare-repro.php`: evidence script for bug 1.
* `fixtures/tally-sample.xml`: synthetic Tally export (shape of the unit-test fixture, unique names per run).

## Re-run

```bash
cd tests/e2e
npm install && npx playwright install chromium        # once (browsers already cached on this machine)
# always from a scrubbed environment so no production DB_*/DATABASE_URL*/APP_KEY/R2_*/SENTRY_*/AI_* variable can reach PHP:
env -i PATH="/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin" HOME="$HOME" LC_ALL=en_US.UTF-8 npx playwright test            # fresh DB, all 24 specs
env -i PATH="..." HOME="$HOME" LC_ALL=en_US.UTF-8 E2E_SKIP_PREPARE=1 npx playwright test specs/17     # one spec on the existing DB
env -i PATH="..." HOME="$HOME" LC_ALL=en_US.UTF-8 php tests/e2e/setup/pooler-prepare-repro.php       # evidence for bug 1
bash tests/e2e/setup/teardown.sh [--wipe]                                                               # stop (and delete) the throwaway Postgres
```
`LC_ALL` is required, otherwise `pg_ctl` refuses to start ("postmaster became multithreaded during startup"). Verify the scrub first:
`env -i ... env | grep -c DB_` must print 0. Teardown at the end of this run: throwaway Postgres stopped, no php server left, port 8765 free.
