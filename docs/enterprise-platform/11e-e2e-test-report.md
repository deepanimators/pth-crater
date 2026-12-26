# 11e - End-to-end browser test report (Playwright)

> Superseded for current numbers by `24-e2e-flow-report.md` (24 specs, 231 tests, 0 failed). The bug list below is historic: bugs 1-5, 7 and 8 are fixed in code.

Date: 2026-12-25. Code under test: `master` at `1d7d1e06` (other agents merged tenancy/security fixes into the same tree while these
tests were being written; the suite always runs against the working tree, so re-run after every merge).
Location: `tests/e2e/` (own `package.json`, `playwright.config.ts`; nothing else in the repo was changed).

## Result (final run, fresh database, headless Chromium)

| | count |
|---|---|
| Specs (files) | 14 |
| Tests | 120 |
| Passed (incl. 8 "expected failure" tests that document open bugs, see below) | 118 |
| Skipped with reason | 2 |
| Unexpected failures | 0 |
| Flaky (passed only on retry) | 0 in the final run (see flakiness notes for two earlier intermittent cases) |
| Wall time | about 2.5-4 minutes |

Expected-failure tests use `test.fail(true, reason)`: the suite is green while the bug exists, and turns RED ("expected to fail but
passed") the moment somebody fixes it, which is the signal to delete the `test.fail` line.

## Safety (hard rules)

* Never targets production. `global-setup.ts` aborts unless the base URL host is `localhost`/`127.0.0.1` and the DB (read from
  `setup/env.sh`, the only env the test server receives) is host `127.0.0.1`/`localhost`, name contains `e2e`, no `DATABASE_URL`,
  no `neon|prod|pthapp|tucbook|crmapp|vercel|amazonaws` in the target. `setup/seed.php` repeats the DB guard.
* Isolated database: a throwaway local Postgres 15+ cluster in `~/.cache/tucbook-e2e` on port 54329 (db `tucbook_e2e`). SQLite is
  not possible: migrations use Postgres-only DDL (plpgsql triggers). The Neon TEST branch was NOT used. The production `.env` is
  never read: the server runs with `APP_ENV=e2e` and a one-line marker file `.env.e2e` in the repo root (Laravel then loads that
  empty file instead of `.env`; `.env` currently fails to parse because of an unquoted `MARKETPLACE_PUBLIC_KEY`, which is
  pre-existing and only matters locally). All values come from `tests/e2e/setup/env.sh`; mail=`log`, no R2/AWS keys, marketplace
  URL points at a closed port, throwaway `APP_KEY`.
* Local side effects outside `tests/e2e/`: the gitignored install marker `storage/app/database_created` (needed or the menu is not
  registered) and `.env.e2e` (non-secret, untracked, safe to delete).

## Setup / run / teardown

```bash
cd tests/e2e
npm install && npx playwright install chromium      # once
npm test                                            # = prepare DB (migrate:fresh + seed), start php -S 127.0.0.1:8765, run all
E2E_SKIP_PREPARE=1 npx playwright test specs/04     # iterate on one spec without re-seeding (data accumulates, specs use unique values)
npm run report                                      # HTML report; traces/screenshots of failures in test-results/
npm run db:stop                                     # stop the throwaway Postgres  (bash setup/teardown.sh --wipe also deletes its data)
```
Seed users (password `E2e-Passw0rd!x`): A `e2e-a@example.test` owner of company 1 "Alpha Traders" (set as platform admin via
`PLATFORM_ADMIN_EMAILS` in env.sh), B `e2e-b@example.test` owner of company 2 "Beta Works". Companies 1 and 2 are grandfathered, so
paid modules are open; companies created during tests (3, 4, ...) are not, which is used to test locked modules.

## Journey -> spec map

| Journey | Spec | Style |
|---|---|---|
| Login, logout, wrong password, no user enumeration, 401 | `01-auth` | UI + API |
| MFA enrol / confirm / challenge / TOTP replay | `01-auth` | API (RFC 6238 in `helpers/totp.ts`) |
| Company creation, defaults, UI company switcher, module locking for non-grandfathered company, onboarding route | `02-company-onboarding` | API + UI |
| Customer CRUD, INVOICE vs BILL_OF_SUPPLY, validation, case-insensitive search | `03-customers-items-taxes` | UI forms + API |
| Items (minor units), tax types | `03-customers-items-taxes` | UI + API |
| Invoice create/edit/send/PDF/partial+full payment/overpayment->advance/clone/delete/duplicate number | `04-sales-documents` | API + UI view |
| Bill of Supply: BOS- number, shared sequence, no tax, edit keeps number, type change does not renumber | `04-sales-documents`, `14-ui-invoice-create` | API + real browser form |
| Estimate -> convert to invoice (INV and BOS) | `04-sales-documents` | API + UI list |
| Full UI invoice creation (customer picker, item line, save) | `14-ui-invoice-create` | browser |
| Recurring invoice, expense CRUD, standalone payment/advance, payment delete | `05-recurring-expenses-payments` | API + UI |
| Multi-company switching + tenant isolation (lists, direct access, writes, header spoofing, audit, accounts) | `06-tenant-isolation` | API + UI |
| Company info, logo upload (+oversize/mime), `gst_numbers` dropdown, `payment_details`, settings pages load | `07-settings` | API + UI |
| Roles/permissions: limited role, escalation attempts, sidebar, role edit | `08-roles-permissions` | API + UI |
| Customer portal login/logout, view invoices, wrong password, own-data-only | `09-customer-portal` | UI + API |
| Purchases: vendor (UI), GSTIN validation, bill, receive, bill payments, vendor estimate convert, isolation | `10-purchases` | UI + API |
| Accounting: chart, journal entry (balanced/unbalanced/reverse/void), trial balance, reports+CSV, period lock, isolation | `11-accounting-banking` | API + UI |
| Banking: account, CSV preview/import/idempotency, categorize/undo/ignore, match, reconciliation, isolation | `11-accounting-banking` | API + UI |
| Audit log (rows, hash chain, export, append-only, isolation, permission) | `12-audit-backup-ai` | API + UI |
| Backup page: encrypted file, only platform admins, no cross-tenant access by tenant owners | `12-audit-backup-ai` | API (decrypts with APP_KEY) + UI |
| Language switch, dark mode (toggle, persistence, system pref), mobile viewport, axe-core a11y, keyboard login | `13-ux-i18n-theme-a11y` | browser |

## Could not run / skipped (with reasons)

* **AI assistant panel with stubbed provider** (`12`, skipped): `Modules/AiAssistant` contains only `module.json`; there is no
  route, controller or SPA component to drive, and no provider client to stub. Test `GET /api/v1/ai/chat` asserts 404/405.
* **Customer pays an invoice online** (`09`, skipped): the portal has no pay-now/gateway route; payment is offline text.
* **Onboarding wizard UI**: `profile_complete` is a GLOBAL setting, flipping it would redirect every test; only the route is
  asserted. Sending real mail, Plaid, R2, marketplace purchase flows are out of scope (stubbed/logged only).
* **MFA through the UI**: the SPA has no OTP screen (see bug 6), so MFA is tested at API level.

## Bugs found (repro and status)

All reproduced against the isolated local app. "Test" is the spec that pins it.

1. **Cross-tenant write: payment on another company's invoice** (security, HIGH). As user B (company 2):
   `POST /api/v1/payments {customer_id:<A's customer>, invoice_id:<A's invoice>, amount:100, ...}` with header `company: 2` returns 200,
   creates a company-2 payment row and reduces A's invoice `due_amount` (20000 -> 19900, status PARTIALLY_PAID).
   Test: `06 ... B can post a payment against A invoice` (expected failure).
2. **Cross-tenant read+write: clone another company's invoice** (HIGH). B: `POST /api/v1/invoices/<A invoice id>/clone` -> 201; the clone
   (A's customer name, items, totals) appears in B's invoice list. Test: `06 ... B can clone A invoice`.
3. **Cross-tenant: convert another company's estimate to an invoice** (HIGH). B: `POST /api/v1/estimates/<A id>/convert-to-invoice` -> 200.
   Test: `06 ... B can convert A estimate`.
   (Other cross-tenant reads/writes tested - customers, items, invoices, vendors, bills, accounts, journals, bank accounts, audit log, header
   spoofing, portal - are properly refused.) The `da4d7403` merge mentions tenancy fixes; bugs 1-3 still reproduced at `1d7d1e06`.
4. **Invoice PDF fallback body is corrupt** (MEDIUM). When no stored PDF exists, `GET /invoices/pdf/{hash}` returns
   `Content-Type: application/pdf` but the body starts with `HTTP/1.0 200 OK\r\nCache-Control...` then the PDF:
   `GeneratesPdfTrait::getGeneratedPDFOrStream` does `response()->make($pdf->stream())` and dompdf 0.9 `stream()` already returns a
   Response (stringified with headers). Test: `04 ... PDF body starts with %PDF-`.
5. **Customer with NULL currency -> PDF 500** (LOW). `POST /customers` without `currency_id` succeeds (the form always sends one); invoice
   PDF then throws `Attempt to read property "code" on null` in `table-pth.blade.php`. Test: `04 ... NULL currency_id`.
6. **SPA cannot complete MFA** (MEDIUM, when `SECURITY_MFA_ENABLED=true`). After password login an enrolled user gets
   `403 mfa_required` on API calls and the SPA has no OTP field (only locales mention MFA). `POST /login` accepts `otp` but the form never
   sends it. Test annotation in `01 ... KNOWN GAP`.
7. **DELETE routes without controller methods -> HTTP 500** (LOW). `DELETE /expenses/{id}`, `/payments/{id}`, `/customers/{id}` are routed
   but the controllers only implement the bulk `POST .../delete` ("Method ... destroy does not exist"). Test: `05 ... Route hygiene`.
8. **Cannot clear a company setting** (MEDIUM). `POST /company/settings {settings:{payment_details:""}}` -> 500
   (`company_settings.value` NOT NULL; empty string becomes null). Same for `gst_numbers`, `accounting_lock_date`. Test: `11 ... clearing a company setting`.
9. **Accessibility, critical axe rules** (MEDIUM): unlabeled form inputs on login/customer forms (`label`), icon-only buttons without names
   (`button-name` x12 on the dashboard), logo without `alt` (`image-alt`), plus `color-contrast` (serious). Baseline is pinned; the test fails on any NEW critical rule.
10. **Overpayment is accepted** (observation): `POST /payments` with amount > due returns 200, caps the invoice at PAID/0 and keeps the excess as
    advance (intended, `payment_advances`); but it never answers an error code. Documented in `04`.
11. **Invoice dated inside a locked period is accepted** (HTTP 200) while ledger postings are refused (observation, `11`). The period lock itself works
    (journal entries, bank categorisation). `docs/general-ledger/08-period-lock-hardening.md` says "not implemented", but `PeriodLock` exists: doc is stale.
12. Failed `POST /invoices` with a malformed payload (missing item `discount_type`) answers 500 and can burn a number (gap in the INV/BOS sequence);
    the SPA always sends the field, so low priority.

Positive checks worth knowing: backups are now platform-admin only (tenant owners get 403, no cross-tenant export); audit chain verifies;
BOS never carries tax even when the client sends it; shared INV/BOS sequence; numbers never change on edit or on customer type change.

## Flakiness notes

* `04 ... UI: invoice list and view page render the invoice` failed twice in full-file runs with "No Invoices yet!" and passed on 10 isolated reruns
  (not reproduced in the last two full runs). The test now records the invoice-list API responses in the assertion message. Config has `retries: 1`.
* The first API call after `migrate:fresh` once timed out at 15 s (php -S worker cold start). Not seen again.
* Tests run with 1 worker against one DB; they create uniquely named data and never depend on absolute counts. The period-lock test restores the lock to 2000-01-01.
* `php -S` with `PHP_CLI_SERVER_WORKERS=4` stands in for Vercel PHP; request-size/edge limits (64 KB) and read-only FS are NOT emulated.

## Maintenance

* When a bug above is fixed, remove its `test.fail(...)` line (the run will say "expected to fail but passed").
* Add new money values in minor units; add new journeys as `specs/NN-name.spec.ts`; use `helpers/data.ts` factories and `Api` for setup, UI for the journey itself.
* The a11y allow-list is `KNOWN_CRITICAL` in `13-ux-i18n-theme-a11y.spec.ts`; shrink it as issues are fixed.
