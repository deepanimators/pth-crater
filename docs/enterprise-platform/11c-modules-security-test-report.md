# 11c - Modules and security test report (accounting, banking, purchases, audit log, AI, tenant isolation)

Scope: every bundled module (`Modules/*/module.json`), the embedded ledger, banking, purchases, the audit trail, the AI module
(declared only) and a security pass (IDOR, authz, uploads, secrets, installer). Tests only: no application source, no existing test,
no `phpunit.xml` and no composer file was changed. Nothing was committed or deployed.

## Counts (last run)

| Directory | Tests | Assertions | Skipped (known gaps / not verifiable) | Failures |
|---|---|---|---|---|
| `tests/Feature/Modules` | 112 | 1017 | 9 | 0 |
| `tests/Feature/SecurityExtra` | 42 | 655 | 5 | 0 |
| `tests/Unit/ModulesExtra` | 13 | 89 | 0 | 0 |
| total | 167 | 1761 | 14 | 0 |

The source tree changed while these tests were written (another agent merged the tenancy, security and ledger hardening: period lock,
reversal reposts, signed media URLs, platform-admin gate). Tests were adapted to accept both the old and the hardened behaviour where
that is a legitimate design choice, and every `test_BUG_*` skips only while the weakness still reproduces (it turns into a normal
assertion, i.e. a regression test, once fixed). Four tests that proved cross-tenant user takeover were skipped on the first run and
pass on the final run (fixed upstream, see "Fixed during the run").

## Commands

```bash
# ONE directory per phpunit call (PHPUnit 9 ignores extra path arguments); Pest does not start on PHP 8.4, so use phpunit
vendor/bin/phpunit tests/Unit/ModulesExtra        # ~1 s, no database
vendor/bin/phpunit tests/Feature/Modules          # 1.5-4.5 min (every test migrates a fresh sqlite :memory: schema)
vendor/bin/phpunit tests/Feature/SecurityExtra    # ~1-2 min
vendor/bin/phpunit --verbose <dir>                # prints the BUG/GAP skip reasons
```

Safety: every feature test builds its schema through `Tests\Unit\ModulesExtra\Support\SqliteApp::bootSqliteSchema()`, which fails the
test ("STOP") unless `config('database.default') === 'sqlite'` and the database is `:memory:` (set by `phpunit.xml`). `.env` values are
never read or printed. No test touches Neon, R2, SES or the marketplace (`Http` is not called; storage uses `Storage::fake`).

## sqlite vs Postgres gaps (read before trusting a green run)

The repo's migrations contain Postgres-only statements (plpgsql, `ADD CONSTRAINT`, triggers) and the pest tests in `tests/Feature/*`
cannot boot on sqlite. `tests/Unit/ModulesExtra/Support/PgShimConnection.php` is a sqlite connection that tolerates them:

| Hidden by the shim | Consequence |
|---|---|
| CHECK constraints, deferred journal balance trigger (`journal_lines_balance_trg`), ledger immutability triggers | Only the PHP guards (`LedgerService::normaliseLines`, period lock) are verified. The DB last line of defence needs the Neon TEST branch. |
| `audit_logs_block_mutation` triggers (no UPDATE / DELETE / TRUNCATE) | The tamper tests edit rows directly, which Postgres would refuse. Trigger behaviour is NOT verified (1 skipped test says so). |
| `pg_try_advisory_xact_lock`, `lock_timeout`, `statement_timeout` | Faked as "lock free / lock held". The bounded-wait tests prove the PHP control flow (poll about 2 s, then write anyway; 300 ms for login events) and the source text, not Postgres behaviour. |
| jsonb, `text[]`, `::text` casts, `~` regex, `NOW()` | Rewritten to text / REGEXP / CURRENT_TIMESTAMP. |
| `FOR UPDATE` row locks | sqlite ignores them: numbering races and double payment races are not tested. |
| `ON CONFLICT DO NOTHING RETURNING` | Works on sqlite >= 3.35 (used by the statement import dedupe). |
| `DB::reconnect()` | Would wipe `:memory:`; the shim keeps one shared PDO so failure paths can be exercised. |

## Module to test map

| Area | Tests |
|---|---|
| (a) module gating, licence, grandfathering | `Feature/Modules/ModuleGateRoutesTest` (every `api/v1/accounting|purchases|audit-logs` route carries `module:<slug>`, banking and ap-aging need two gates, slugs exist in manifests, 402 for an unlicensed company on read and write, 403 module_disabled, core routes never gated, forged company header); `Unit/Modules/ModuleKernelTest` (existing, verifier/registry/middleware matrix) |
| (a) marketplace token | `ModuleLicenceSecretsTest` (install token and secret stored encrypted, canaries never in bootstrap / modules / config / settings / me responses, settings API cannot overwrite marketplace keys, DB edits cannot unlock, owner-only management, ZIP installer and updater dead, manifests valid, tables declared in manifests exist) |
| (a) observers / jobs gated | `ModuleLicenceSecretsTest::test_BUG_posting_and_audit_observers...` (passes now), `AccountingLedgerTest::test_posting_queue_does_not_post_for_a_company_without_the_accounting_licence` |
| (b) ledger | `AccountingLedgerTest`: debits = credits, negative / two-sided / unknown / inactive / group / foreign account refused, minor units and rounding line, numbering per company, reversal, void, `replaceForSource` (history kept, idempotent), period lock (post, void, reverse, replace, API, soft vs hard date, per company), trial balance, income statement, balance sheet equation, cash flow tie, general ledger scope, journal API owner-only, validation, IDOR, mass assignment |
| (b) GSTR | `GstReportsTest`: GSTR-3B intra / inter / nil split, drafts, periods, company scope, ITC from received bills only, GSTR-1 totals, tie-out of report vs ledger (4100 / 2200 / 2210 / 2220), GSTIN checksum, endpoint scope |
| (c) banking | `BankingTest`: money parsing, own ledger account per bank account, import minor units + dedupe + bad rows + identical lines, categorise / undo journals, rule types / direction / priority / regex safety / tenant rules, reconciliation, API IDOR on 14 routes, import limits, mass assignment, token never in responses, Plaid endpoints and webhook |
| (d) purchases | `PurchasesTest`: calculator (item / bill level, discount cap, compound, foreign tax type), bill lifecycle and payments (draft, overpay, partial, delete restores due), numbering, foreign vendor, estimate to bill, TDS sections / thresholds / no-PAN / annual crossing, API owner-only, IDOR on vendor, bill, payment, estimate, mass assignment |
| (e) AI assistant | no server code exists (manifest only). `ModuleLicenceSecretsTest::test_ai_assistant_module_is_declared_but_has_no_server_code` fails the day routes appear; `AuditLogTest::test_BUG_NOT_IMPLEMENTED_ai_actions_are_audited` is a placeholder skip. Fake provider, tool calls, guardrails and cross-tenant retrieval are NOT covered. |
| (f) audit log | `AuditLogTest`: chain links and verify, per-company and global chains, tamper detection (content, user, event, timestamp, ip, deleted row, forged row), bounded lock, failures swallowed, queue on transaction / drop on rollback, redaction + truncation, model events, read-only routes, owner-only API, tenant scope, export is audited, unlicensed 402 |
| (g) tenant isolation | `SecurityExtra/ModuleEndpointIdorTest`: company 2 owner calls all 97 module route/method pairs with company 1 ids and both headers (194 requests): no marker leaks, no 2xx on bound GET, no company 1 row changed; second pass proves a member without ability is refused everywhere |
| (g) authz, header swap, mass assignment, rate limits | `UsersAuthzTest`: forged / missing / garbage company header, user without company, cross-tenant user read / update / delete / attach (fixed), member cannot manage users / roles / companies, `PUT /me` ignores role, customer create ignores company_id, company update cannot change owner, login lockout 429, import throttle, report throttle |
| (g) uploads, /storage, secrets, installer | `UploadsStorageSecretsTest`: path tricks and backups blocked, signed URL binds path and expiry, public media / inline HTML, bill attachment size and type, base64 uploads refuse html / svg / php, logo owner-only, receipt scope, mail config owner and platform-admin gates and masking, disk credentials masked, installer redirects when installed, updater and module ZIP routes dead, legacy token in query, cron endpoints, marketplace webhook |
| repo rules | `Unit/ModulesExtra/PlatformInvariantsTest`: canonical JSON, hash covers every field, redaction, money parsing, reserved keys, grandfather default `[1,2]`, unique slugs / SKUs, `api/` holds only `index.php`, `.vercelignore`, no hard-coded domains, no tracked secrets, no "Crater" in en.json |

## Open findings (tests marked `test_BUG_*` skip while they reproduce)

| # | Severity | Finding | Where |
|---|---|---|---|
| 1 | Medium | Installer login authenticates the first super admin with no credentials whenever `profile_complete` is not exactly `COMPLETED` (RedirectIfInstalled fails open). Safe today only because the flag is set. | `app/Http/Controllers/V1/Installation/LoginController.php:21`, `app/Http/Middleware/RedirectIfInstalled.php:19-20` |
| 2 | Medium | The "hard" accounting lock is an ordinary company setting: the tenant owner can lower or clear it with `POST /company/settings`. Needs a product decision (raise-only / platform admin / audited). | `app/Services/Accounting/PeriodLock.php:18`, `UpdateCompanySettingsController.php:38` |
| 3 | Medium | Audit hash chain cannot detect deletion of the NEWEST rows (no external anchor of the head hash). | `app/Services/Audit/AuditService.php:318` (`verify`) |
| 4 | Low | Upload file extension comes from the client name, not from the validated bytes (`logo.html` with PNG content is stored as `.html`). | `CompanyController.php:84,119`, `app/Space/helpers.php:228` |
| 5 | Low | `GET /modules/check?api_token=` puts the marketplace install token in the URL (access logs, Referer). | `Modules/ApiTokenController.php:20` |
| 6 | Low | Company slug is only `nullable`, no unique rule or index: a tenant can claim another tenant's customer portal slug. | `app/Http/Requests/CompanyRequest.php:32-34` |
| 7 | Low | `MailEnvironmentRequest::rules()` returns null for a missing driver, so a TypeError gives HTTP 500 before `authorize()`. | `app/Http/Requests/MailEnvironmentRequest.php:25` |
| 8 | Low | `POST /accounting/bank-accounts` with a foreign or unknown `account_id` answers 500 `bank_account_create_failed` instead of 422 (no data crosses tenants). | `BankAccountsController.php:114-121` |
| 9 | Low | `POST /company/settings` stores any key (also `marketplace_*`) in `company_settings`; not exploitable because the gate reads the global settings table. | `UpdateCompanySettingsController.php:38` |
| 10 | Low | Compound tax ordering ignores the tax type's own compound flag when the request does not repeat it (5000 instead of 5500 in the test). | `app/Services/Purchases/BillCalculator.php:113` |
| 11 | Hygiene | `JournalEntry`, `JournalLine` and `AuditLog` have no model-level update / delete guard; only the Postgres triggers (not verified here) stop edits. | `app/Models/JournalLine.php`, `app/Models/AuditLog.php` |
| 12 | Info | `.env.testing` (upstream fixture) is tracked; `.env.e2e` is an empty marker. Values were not printed; confirm `.env.testing` holds placeholders only. | repo root |

## Fixed during the run (observed by re-running)

Cross-tenant user read / update / password change / delete / attach (the four `test_BUG_owner_of_company_b_*` tests now pass), company header now answers 403 for a
foreign company and for users without a company, media route requires signed URL or member session, receipts / attachments capped and
type-checked, mail config and disks are platform-admin only and masked, Plaid webhook removed, bank-account diagnostics removed, posting
queue gated by the accounting licence, period lock and reversal-based reposts added.

## Not covered / follow-ups

- AI assistant behaviour (nothing to test yet).
- Postgres-only enforcement (balance trigger, immutability triggers, advisory lock timeouts, CHECK constraints): needs the Neon TEST branch.
- Concurrency (two simultaneous posts, double bill payment, numbering races): `FOR UPDATE` is a no-op on sqlite.
- PDF / email rendering, Tally export, credit / debit notes (sales notes), credit settlements and customer advances beyond route IDOR.
- Mobile app, frontend, MFA flows (existing `tests/Feature/Security` covers TOTP), marketplace webhook signatures (existing `MarketplaceWebhookTest`).
- Each feature test migrates a fresh schema (about 1-2 s), so the suites are slow; a shared schema snapshot would cut run time by about 5x.

## Housekeeping notes

- `Storage::fake()` empties `storage/framework/testing/disks/public`, which another agent accidentally committed (`1/f.png`, `2/r.pdf`);
  they were restored with `git checkout` after the runs. They should be untracked and ignored.
- Some of these test files were already picked up by another agent's commit; no commit was made by this work.
