# 03 – Enterprise-readiness gap analysis (TUC Book by TUC Now Solutions)

Date of audit: 2026-12-20. Scope: Indian SMEs up to mid-market, multi-tenant SaaS (invoicing + accounting).
Companion documents: [04 – integrations catalogue](04-integrations-catalogue.md), [05 – roadmap](05-enterprise-roadmap.md),
[docs/general-ledger](../general-ledger/README.md), [docs/mobile](../mobile/04-branding-settings.md).

How to read the grades

* **Grade**: `OK` (meets enterprise expectation), `Partial` (exists but not enterprise-grade), `Missing`.
* **Priority**: `P0` = blocks enterprise/audit/security review or is a legal/safety exposure; `P1` = expected by mid-market buyers
  within 6–12 months; `P2` = differentiator / later.
* **Effort** is in engineer-weeks (ew) for one competent Laravel/Vue engineer, excluding vendor lead times.
* **Confidence** of external facts: statements marked *(verify)* come from secondary sources (blogs, vendor pages) and must be
  confirmed against the primary source (gazette, portal, vendor price sheet) before a contract or a promise to a customer.
* Source IDs like `[S4]` point to the list at the bottom of this file; docs 04 and 05 reuse the same IDs.

---

## Implementation status (verified against the repo on 2026-12-21)

The "audited facts" in section 0 are the **2026-12-20 baseline**. Since then the following was built; status is what the code shows, not what is deployed or proven in production.
Legend: **Done** (built and tested) · **Partial** (built, untested/unscheduled/unproven, or incomplete) · **Missing**.

| Area | Gap ids | Status | Evidence / what is still open |
|---|---|---|---|
| Audit trail / edit log | A7, B1 | **Partial (built)** | `app/Services/Audit/*`, `audit_logs` migration `2026_12_21_100000`, hash chain, append-only trigger, `/audit-logs` list/verify/export API, module `Modules/AuditLog`. Open: no automated tests under `tests/`, owner-only viewer UI not verified here, 8-year purge procedure manual, not shown to be running in production |
| General ledger | docs/general-ledger | **Partial (built)** | migration `2026_12_21_000000`, `app/Services/Accounting/*` (Ledger, Posting, Reports, Bank import/matching/reconciliation, categorisation, Plaid client), module `Accounting`. Open: no GL feature tests in `tests/`, period lock/credit notes/GST returns per `docs/general-ledger/06-roadmap.md` |
| Purchases / AP | F2 | **Partial (built)** | migration `2026_12_21_200000`, `app/Services/Purchases/*`, `ApAgingService`, module `Purchases` (vendors, bills, vendor estimates, AP aging). Open: no tests, no GST input posting verification |
| Module kernel (licensing) | docs/modules | **Partial (built)** | `app/Support/Modules/*`, migration `2026_12_22_000000`, `config/marketplace.php`, `module:<slug>` route middleware, `Modules/*/module.json` (all manifests `status: declared`; code still in `app/`), tests in `tests/Unit/Modules/*`. Open: no marketplace key configured by default, hub not yet in production, file move MOD-4 not done |
| Backup | C6 | **Partial** | `BackupService` AES-256-GCM to private R2, keep 30, `scripts/restore-backup.php`. Open: no schedule, no off-site copy, no restore drill on record |
| CI | E2 | **Partial (built, unproven)** | `.github/workflows/ci.yml` replaced the upstream PHP 7.4/8.0 workflow. Open: never run on GitHub, no PHPStan/`npm audit`, no preview deploy |
| Runbooks / ADR | E5, C9, C8 | **Partial** | `docs/runbooks/*`, `docs/adr/0001`. Open: no OpenAPI, no staging environment, no status page |
| Cron/scheduler | C2 | **Missing** | `vercel.json` has no `crons`; `/cron` route has no caller |
| Queues | C3 | **Missing** | `QUEUE_CONNECTION=sync` |
| Observability | C4 | **Missing** | no Sentry/health endpoint/uptime found in repo |
| Staging environment | E3 | **Missing** | none |
| MFA / password policy / headers / throttle | A2, A5, A11, A12 | **Partial (built by a parallel change, commit `135cb6a6`, 2026-12-21)** | `app/Support/Security/Totp.php`, `UserMfa`, `EnforceMfa` (`mfa` middleware in `routes/api.php`), `SecurityHeaders`, `SecurityThrottle`; tests in `tests/Feature/Security/*` (some still untracked at the time of writing). Not reviewed or run by this status pass; CORS `*`/CSP/WAF/ZAP state not re-verified |
| Payments, GST data model, credit notes, e-invoice | D3, B2-B5, F1 | **Missing** | not found in repo |
| Multi-product hub (separate repo `TucNow-Marketplace`) | module marketplace | **Partial** | see that repo's `docs/05-gap-analysis-and-roadmap.md` |

## 0. Where the platform really stands today (audited facts)

Everything below was read from the repository / production configuration, not assumed.

| Area | Fact | Evidence |
|---|---|---|
| Codebase | Crater v6 fork (2022 upstream, never rebased), Laravel **8**, composer `php: ^7.4 \|\| ^8.0`, Vue 3.2-beta, Vite **2.6**, Tailwind 3, axios 0.19, Sanctum 2.6, Bouncer **1.0.0-rc.10**, spatie medialibrary 8, dompdf 0.9 | `composer.json`, `package.json` |
| Runtime | Vercel serverless via the **community** `vercel-php@0.5.5` runtime on **PHP 8.1** (pinned because Carbon 2.58 breaks on PHP ≥ 8.2). PHP 8.1 reached end of life on 31 Dec 2025 [S9][S10]; Laravel 8 is far past security support (Laravel's current table starts at 12.x [S11][S12]) | `vercel.json`, `api/index.php` |
| Filesystem | Read-only except `/tmp`; storage path relocated at boot; "installed" marker recreated per cold start | `api/index.php`, `bootstrap/app.php` |
| Edge limits | Vercel edge firewall rejects request bodies > ~64 KB with 403 on our plan (measured: 61 KB passes, 66 KB denied); responses ≤ 4.5 MB; ~1 s PHP cold boot per request | measured in production, see `docs/mobile/04-branding-settings.md` |
| Plan | Vercel team is on a plan where IP bypass/firewall features are unavailable ("Pro and Enterprise plans include it") – i.e. **Hobby**, whose terms are non-commercial *(verify with Vercel terms)* | `vercel firewall overview` response |
| Region/DB | Function region `iad1`, Neon Postgres 18 in `us-east-2` (Ohio). Neon lists no Mumbai Postgres region (Singapore/Sydney in APAC) *(verify)* [S16][S17]. Pooled (pgbouncer) vs unpooled host split caused "cached plan must not change result type" 500s after DDL | production incidents 2026-12-19/20 |
| Queues/cron | `QUEUE_CONNECTION=sync`; mail is sent synchronously inside the request; `app/Console/Kernel.php` schedules `check:invoices:status`, `check:estimates:status` and **recurring-invoice generation**, but **nothing invokes `schedule:run`** on Vercel and `vercel.json` has no `crons`. The `/cron` webhook route exists (`CronJobMiddleware`, header `x-authorization-token`) but no caller is configured | `app/Console/Kernel.php`, `routes/api.php:567`, `vercel.json` |
| Auth | Sanctum cookie SPA (`SESSION_DRIVER=cookie`) + bearer tokens for mobile (`Admin/Mobile/AuthController`), customer portal guard. Password rule is `min:8` only. Only `password/email` has a dedicated throttle (10 per 2 min); API group throttle 180/min. No login lockout, no 2FA, no SSO, no SCIM | `app/Http/Requests/UserRequest.php`, `routes/api.php`, `app/Http/Kernel.php` |
| Authorization | Bouncer abilities scoped per company; many settings gated by `isOwner()`; no approval workflows, no field-level permissions, no custom-role UI beyond Crater's | `app/Policies`, `ScopeBouncer` |
| Tenant isolation | Application-level only (`whereCompany`, `company` header, Bouncer scope). No Postgres RLS. We already found cross-tenant leakage classes during this project: item taxes pointing at another company's `tax_type_id`; `CustomField::where('model_type','Item')` unscoped in PDF builders | `app/Models/Tax.php` guard, `docs/ai-enterprise` audit |
| Audit trail | **None** for edits/deletes of invoices, payments, expenses, customers, items (no activity-log package, no table). Journals (new GL) are append-only by design [docs/general-ledger/04-design.md] | repo-wide search |
| Observability | `LOG_CHANNEL=stderr` → Vercel logs, which **truncate long messages** (we lost exception heads several times). No Sentry/APM/uptime/status page; no health endpoint beyond Crater's ping | production debugging |
| Backups | Manual "Backup" page now writes AES-256-GCM-encrypted logical exports to private R2 (`backups/`), keeps 30; no schedule; restore is a CLI helper. Neon's own PITR retention depends on plan *(verify)* | `app/Services/Backup/BackupService.php`, `scripts/restore-backup.php` |
| Security headers | Vercel sets HSTS; no CSP, X-Frame-Options, Referrer-Policy, Permissions-Policy from the app. CORS `paths: api/*`, `allowed_origins: ['*']` | `config/cors.php`, curl headers |
| Tests/CI | Pest suite exists (≈24 feature files, ≈3,000 lines under `tests/Feature`), **CI matrix is PHP 7.4/8.0** with `composer update` (not lock) and php-cs-fixer; tests never exercised our Postgres/Vercel paths; none caught the production invoice-save bugs found during this project | `.github/workflows/ci.yaml`, `tests/` |
| API | Internal Sanctum API (≈150 routes in `routes/api.php`). No OpenAPI spec, no public API keys, no webhooks (outbound), no rate-limit tiers, no versioning policy beyond `/v1` | `routes/api.php` |
| Payments | `transactions` table and Stripe config stub only; **no payment gateway, no payment links, no webhooks** | `config/services.php`, migrations |
| India compliance | GST No is a free custom field (now dropdown from company setting). **No** GSTIN on customers, HSN/SAC on items, place-of-supply logic, e-invoice/IRN/QR, e-way bill, GSTR-1/3B exports, TDS/TCS, RCM. The "sales_tax_*" columns are Crater's US sales-tax module, not GST | repo-wide search |
| Product depth | Invoices, estimates, recurring invoices, payments, expenses, items, taxes, custom fields, customer portal, PDF templates, multi-tenant companies, per-customer Bill of Supply, customer contacts. **Missing**: credit/debit notes, vendors/bills/AP, purchase orders, inventory, approvals, multi-branch/GSTIN-per-branch, multi-currency gain/loss, general ledger (being added, see docs/general-ledger) | `app/Models` |
| Mobile | Expo SDK 42 app, API-compatible work in progress (docs/mobile) | `mobile/` |

---

## A. Security & identity

| # | Capability | What leaders do | Our state | Grade | Pri | Recommended solution (vendor / package, price ballpark) | Effort | Depends on |
|---|---|---|---|---|---|---|---|---|
| A1 | **Runtime & dependency currency** (PHP, Laravel, JS) | Supported runtimes only; automated CVE scanning | PHP 8.1 EOL since 31 Dec 2025 [S9][S10]; PHP 8.2 loses security support 31 Dec 2026 *(this month)*; Laravel 8 unsupported; Laravel 12 security ends 24 Feb 2027, Laravel 13 (PHP 8.3–8.5) supported to Mar 2028 [S11][S12][S13]; Vite 2/axios 0.19 old | Missing | **P0** | Upgrade path 8→9→10→11→12→13 stepwise (or Laravel Shift, paid per-version) with PHP 8.4, Carbon 3, Sanctum 4, Bouncer 1.0, medialibrary 11, dompdf 2/3, Vite 5+, axios 1.x; enable Dependabot/`composer audit`/`npm audit` in CI | 6–10 | Tests (E1), staging (E3); hosting runtime decision (see 05) |
| A2 | **MFA / 2FA** (TOTP + recovery codes, WebAuthn later) | Enforced for admins; org-level policy | None | Missing | **P0** | Laravel Fortify TOTP (basic TOTP only [S37]) or `ssntpl/neev` for WebAuthn/email OTP; enforce for owner/admin roles; trusted-device cookie | 2–3 | Session hardening (A5) |
| A3 | **SSO** (SAML 2.0 / OIDC: Google Workspace, Entra ID, Okta) | Per-tenant IdP configuration, JIT provisioning, enforce-SSO flag | None (email/password only) | Missing | P1 (P0 for the first enterprise deal) | `creativecrafts/laravel-sso` (OIDC+SAML, tenant-aware) or `jeffersongoncalves/laravel-saml2` (multi-tenant SAML) [S35][S36]; or buy: WorkOS/SSOJet/Auth0 (per-connection pricing ≈ US$125/connection/month for WorkOS list price *(verify)*) [S37] | 3–4 | A2, tenant model |
| A4 | **SCIM user provisioning** | Okta/Entra push users and groups | None | Missing | P2 | WorkOS Directory Sync or own SCIM 2.0 endpoints (`/scim/v2/Users`) | 3 | A3 |
| A5 | **Session & password policy** | Idle/absolute timeout, device list + revoke, breach-password check, lockout/backoff, complexity | `min:8` only; cookie sessions; no lockout or device management; Sanctum tokens have no expiry/scopes | Partial | **P0** | `Password::min(12)->uncompromised()` rule, login throttle (per IP+email) + lockout, token expiry & abilities, "active sessions" screen, forced re-auth for sensitive actions (`password.confirm`) | 1.5 | – |
| A6 | **Granular RBAC + approval workflows** | Custom roles per module/action, maker-checker on high-risk docs (payments, credit notes, journals, period lock), delegation | Bouncer roles per company exist but coarse; many screens owner-only; no approvals | Partial | P1 | Extend abilities to every route (policy test matrix), add `approval_requests` (document, rule, approver, status) + email/WhatsApp notify; threshold rules (amount > X) | 4–6 | Audit log (A7) |
| A7 | **Immutable audit trail / edit log** | Who/what/when/old→new for every financial document; tamper-evident; 8-year retention | **Built 2026-12-21** (`app/Services/Audit/*`, `audit_logs` hash chain + append-only trigger, verify/export API, module `audit-log`); no automated tests yet, not verified in production | **Partial (built)** | **P0** | `spatie/laravel-activitylog` or custom `audit_events` (append-only, hash-chained: `hash = sha256(prev_hash + payload)`), model observers on invoices, payments, expenses, customers, items, taxes, settings; DB role with INSERT-only; export CSV; keep ≥ 8 years. Needed for **Companies (Accounts) Rules 2014, Rule 3(1) proviso – accounting software must keep an edit log of every change with dates, cannot be disabled, from 1 Apr 2023** [S1][S2][S3] | 3 | – |
| A8 | **IP allow-list, API keys & scoped tokens** | Per-tenant IP rules, key rotation, read-only keys | Sanctum personal tokens only (mobile) | Missing | P1 | `api_keys` table (hashed, prefix, scopes, last-used, expiry), middleware, per-key rate limit; IP allow-list per company (Vercel firewall rules need Pro/Enterprise) | 2 | Public API (D1) |
| A9 | **Secrets management** | Vault / managed secrets, rotation, no secrets in repo/logs | Vercel env (encrypted), `.env` local; mail/DB creds long-lived; backup key = `APP_KEY` | Partial | P1 | Move to AWS Secrets Manager/Doppler/Vercel env with rotation runbook; separate keys per concern (`BACKUP_KEY`, integration credential KEK); KMS-wrapped per-tenant integration credentials | 1.5 | – |
| A10 | **Encryption at rest/in transit; per-tenant encryption** | TLS 1.2+, DB/volume encryption, field-level for PII/credentials, optional BYOK | TLS via Vercel/Neon; Neon storage encrypted by provider *(verify)*; passwords hashed; bank details/Plaid tokens will need field encryption; backups encrypted (new) | Partial | P1 | Laravel `encrypted` casts for secrets/PII fields; envelope encryption with KMS; document provider attestations | 1–2 | A9 |
| A11 | **WAF, rate limits, bot protection** | Edge WAF + app throttles per route class + per tenant | Global `throttle:180,1`; CORS `*`; Vercel firewall limited on current plan | Partial | **P0** | Restrict CORS to our origins; per-route limits (login 5/min, PDF/report 20/min, import 10/min); Cloudflare (free/Pro ≈ US$20/mo) or Vercel Pro firewall in front; Turnstile on login/forgot | 1.5 | Hosting decision |
| A12 | **Security headers & OWASP hygiene** | CSP, HSTS preload, frame-ancestors, referrer/permissions policy, ASVS L2 | HSTS only (by Vercel) | Partial | **P0** | Middleware adding CSP (report-only first), `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `frame-ancestors 'self'`; run OWASP ZAP baseline in CI; target ASVS 5.0 L2 [S46] | 1 | – |
| A13 | **Multi-tenant isolation assurance** | RLS or schema/DB-per-tenant for regulated tiers; cross-tenant tests | App-level scoping only; real leakage bugs found in this project | Partial | **P0** | (1) Automated two-tenant authorization matrix test for every route (ASVS V8.4.1 cross-tenant controls [S47][S48]); (2) global Eloquent scope on `company_id` for all tenant tables; (3) Postgres RLS (`USING company_id = current_setting('app.company_id')`, `FORCE ROW LEVEL SECURITY`, non-BYPASSRLS app role) as defence in depth; (4) job/impersonation paths reviewed | 4 | Tests (E1) |
| A14 | **Penetration test / bug bounty / vuln disclosure** | Annual external pen-test; security.txt | None | Missing | P1 | CERT-In empanelled vendor (₹1.5–5 lakh per web app *(estimate, verify)*) after A1/A5/A12/A13; `/.well-known/security.txt` | 1 + vendor | A1–A13 |
| A15 | **Customer-portal security** | Magic-link or OTP login, signed public links with expiry, rate limits | Password portal; `automatically_expire_public_links` setting exists | Partial | P1 | Signed expiring PDF/pay links, OTP option, throttle `/customer` routes | 1.5 | – |

---

## B. Compliance (India first, then global)

| # | Capability | What leaders do | Our state | Grade | Pri | Solution (vendor, ballpark) | Effort | Depends on |
|---|---|---|---|---|---|---|---|---|
| B1 | **Accounting audit trail (MCA)** | Tally Prime, Zoho Books, ERPNext ship an always-on edit log; auditors report on it [S1][S2][S3] | See A7 (built 2026-12-21; viewer/report UI and 8-year retention procedure documented in `docs/audit-log.md`) | **Partial (built)** | **P0** | As A7. Also include a "audit-trail report" screen/export and a statement that logging cannot be disabled; retention 8 years [S1] | (in A7) | – |
| B2 | **GST data model** | GSTIN per customer/branch, HSN/SAC on items, place of supply → CGST+SGST vs IGST automatically, reverse charge, composition scheme, e-commerce TCS | Free-text GST No custom field; tax types chosen by hand | Missing | **P0** | Add `gstin`, `state_code`, `gst_treatment` to customers; HSN/SAC + GST rate to items; `place_of_supply` on documents; tax engine choosing intra/inter-state; GSTIN checksum validation + (optional) GSTIN lookup API via GSP | 4–5 | Multi-branch (F9) |
| B3 | **E-invoicing (IRN + signed QR via IRP)** | Zoho Books/Tally/Cleartax generate IRN via GSP/direct API; mandatory for aggregate turnover **> ₹5 crore** (as of 1 Aug 2023; a cut to ₹2 crore was reported as proposed) *(verify on e-invoice portal/CBIC)* [S4][S5] | None | Missing | P1 (P0 for any customer above the threshold; **many SMEs below it do not need it**) | Integrate a GSP/API provider: ClearTax, Masters India, Cygnet, IRIS, GSTZen; reseller price points seen: from ~₹1.2–₹20 per invoice by tier, ~₹2/invoice + licence, 18 paise/invoice for volume packs plus a ~₹15,000 signer certificate *(verify, secondary pages)* [S20][S21][S22]; QR printed on PDF; cancel within 24 h flow | 5–7 | B2, queue (C5) |
| B4 | **E-way bill** | Generated from the invoice for goods > ₹50,000 (state thresholds differ) [S45] | None | Missing | P2 (service businesses rarely need it; relevant if inventory/goods are added) | Same GSP as B3 (Cygnet's e-way support was noted as missing in one ERP doc [S22 note]) | 2–3 | B3, inventory (F4) |
| B5 | **GSTR-1 / GSTR-3B preparation + JSON export, HSN summary, ITC reconciliation (GSTR-2B)** | Zoho/Tally export JSON for the GST portal; reconcile purchases with 2B; QRMP/IFF support [S49] | None; reports are PDF-only (sales, P&L, expenses, tax summary) | Missing | P1 | Build from GL + documents: B2B/B2C/CDNR/export/nil-rated tables, HSN summary, 3B 3.1/4 tables; portal mapping must be verified against current GSTN schema; later GSP-based filing (ClearTax/GSTZen APIs) | 6–8 | B2, credit notes (F1), vendors/bills (F2) |
| B6 | **TDS/TCS** | Section-wise rates, deduct on vendor payments, track TDS receivable vs Form 26AS, challans | None | Missing | P1 | Rates in configuration (not code); `tds_sections` master; postings in GL (see docs/general-ledger/06-roadmap.md) | 3 | GL, F2 |
| B7 | **Tally / accounting export** | Tally XML (masters then vouchers; XML posted to port 9000 or imported via file; vendors warn the format fails silently) [S30][S31] | None | Missing | P1 | Export module producing Tally XML for ledgers (Sundry Debtors, Sales, CGST/SGST/IGST) + sales/receipt vouchers; CSV/Excel templates; also Zoho/QuickBooks CSV | 3 | GL mapping |
| B8 | **DPDP Act 2023 + Rules 2025** | Notice & consent, purpose limitation, data principal rights (access, correction, erasure), breach reporting to the Board (reported 72 h detailed report) and to individuals, retention limits, consent managers; rollout over ~18 months from Nov 2025 [S6][S7][S8] *(verify dates on Gazette/MeitY)* | None implemented | Missing | P1 (hard deadline mid-2027) | Data map (customers, contacts, bank data); privacy notice; consent log; export/erase endpoints for customer & contacts (respecting accounting retention); breach runbook; DPO/grievance contact; processor agreements with subprocessors (Vercel, Neon, R2, SES) | 3–4 | Audit log |
| B9 | **Data residency / localisation** | Region choice per tenant; RBI payment-data localisation for payment system data | Data in Ohio (Neon) and Cloudflare R2 (global); no Mumbai | Missing | P1 (P0 for BFSI/government customers) | AWS ap-south-1 Postgres/S3, or Neon Singapore with disclosure; keep payment credentials/PAN with gateway; document cross-border transfer basis under DPDP *(verify §16 notified-country list)* | see 05 hosting | Hosting decision |
| B10 | **SOC 2 / ISO 27001** | Required in enterprise vendor reviews | None | Missing | P1 | Compliance automation (Vanta/Drata/Sprinto; reported ₹8–15 lakh/yr Sprinto, US$20–60k/yr Vanta/Drata, wide variance) + auditor: SOC 2 Type II ≈ ₹5–15 lakh over 6–12 months; ISO 27001 ≈ ₹2–15 lakh + ₹60–80k/yr surveillance (vendor-sourced ranges) [S32][S33][S34]; start with ISO 27001 (shares 40–85% of controls with SOC 2) | 6–10 (spread over 9–12 months) | A1–A13, policies |
| B11 | **GDPR for foreign customers** | DPA, SCCs, EU rep if targeting EU | None | Missing | P2 | DPA template, subprocessor list, cookie/consent banner on portal | 1 | B8 |
| B12 | **Audit-ready period close** | Period lock, closing entries, auditor access role | Planned in GL docs (reversible lock) | Missing | P1 | Per docs/general-ledger/04-design.md; plus read-only "Auditor" role | 2 | GL |

---

## C. Reliability & operations

| # | Capability | What leaders do | Our state | Grade | Pri | Solution | Effort | Depends |
|---|---|---|---|---|---|---|---|---|
| C1 | **Hosting fit for a financial SaaS** | Long-running workers, cron, region choice, no 64 KB body cap, support SLA | Community PHP runtime on a non-commercial plan; 1 s cold start; no workers; edge body limit; Ohio DB | **Missing/Partial** | **P0** | See the evaluation in doc 05 §Hosting: stay on Vercel **Pro** short-term, move to containers in AWS ap-south-1 (or equivalent) for the enterprise tier. `Dockerfile` and `docker-compose` already exist in the repo | 3–5 (containerise + IaC + cutover) | A1 |
| C2 | **Cron / scheduler** | `schedule:run` every minute | **Not running** – recurring invoices and overdue-status jobs do not execute. **Implemented (source, not deployed):** `GET/POST /internal/cron/run` (CRON_SECRET) + `vercel.json` daily cron; see docs/modules/05 §9 | Partial | **P0** | Vercel Cron (Pro: per-minute; Hobby: once per day, hour precision [S44]) hitting the protected `/cron` route, or containers with a scheduler | 0.5 | C1 (plan) |
| C3 | **Queues & async jobs** | Mail, PDF, imports, webhooks, bank sync off the request path with retries/DLQ | `sync` queue; mail inline; PDF inline | Missing | **P0** | Redis/SQS queue + worker (containers) or Vercel Queues/Workflow *(PHP support to verify)*; `jobs`/`failed_jobs` tables; Horizon when on containers | 2–3 | C1 |
| C4 | **Observability** | Error tracking, tracing, metrics, uptime, structured logs, alerting | stderr logs, truncated by platform | **Missing** | **P0** | Sentry (Laravel SDK, 5 min; list price per seat/event *(verify)*) + OpenTelemetry → Grafana Cloud/Datadog; JSON logs with request id & company id; `/health` (DB, storage, queue); uptime via BetterStack/UptimeRobot; status page | 1.5 | – |
| C5 | **Idempotency & retries** | Idempotency keys on POSTs and webhook inbox | None. **Implemented (source, not deployed):** `idempotent` middleware, `webhook_inbox`, signed marketplace webhook; see docs/modules/05 §9 | Partial | P1 | `Idempotency-Key` middleware for create endpoints; webhook inbox table with unique event id; outbox pattern for outgoing events | 2 | C3 |
| C6 | **Backup/restore & DR** | Automated backups, PITR, restore drills, documented RPO/RTO | Manual encrypted export to private R2 (30 kept) + laptop logical export script; restore CLI `scripts/restore-backup.php`; no schedule, no off-site second copy, no timed drill; runbook `docs/runbooks/restore.md` (2026-12-21); Neon PITR *(verify plan retention)* | Partial | **P0** | Daily scheduled export to R2 + weekly to a **second provider/region**; quarterly restore drill with timing; define targets (e.g. RPO ≤ 15 min via PITR, RTO ≤ 4 h) and publish | 1.5 | C2 |
| C7 | **Multi-region / HA** | Multi-AZ DB, multi-AZ app, optional DR region | Single region, single DB | Missing | P1 | RDS Multi-AZ or Neon HA tier *(verify)*; cross-region snapshot copy | 2 | C1 |
| C8 | **SLA & status communication** | 99.9% published SLA, status page, incident process | None | Missing (incident runbook written 2026-12-21: `docs/runbooks/incident.md`; no status page/SLA) | P1 | Status page (BetterStack/Instatus ≈ US$0–30/mo *(verify)*); incident runbook; SLA only after C1/C7 (Neon's 99.95% SLA is plan-dependent and sources conflict [S16]) | 1 | C4 |
| C9 | **Release engineering** | CI/CD, preview + staging env with prod-like DB, migrations safe (expand/contract), feature flags, canary/blue-green | Every commit on `master` auto-deploys to production (Hobby, no rollback); DDL against prod; no staging; pgbouncer plan-cache incident class. Deploy/rollback runbooks written 2026-12-21 (`docs/runbooks/`) | Missing | **P0** | GitHub Actions: test → build → deploy staging → smoke → promote; Neon branches (or snapshot DB) for staging; migration checklist (additive, `CREATE INDEX CONCURRENTLY`, unpooled host, plan-cache reset); flags via `laravel/pennant` | 2 | E1 |
| C10 | **Performance & scalability** | Budgets, load tests, caching, read replicas | Query counts fixed this month (e.g. invoice list 952→49); no cache layer (`CACHE_DRIVER=array`); per-request settings memo only | Partial | P1 | Redis cache for settings/menus/abilities; k6 load tests (100 concurrent tenants); p95 budgets in CI; DB indexes reviewed; PDF generation queued | 2–3 | C3 |
| C11 | **Data lifecycle** | Retention policies, soft-delete + purge, legal hold, tenant export/offboarding | Hard deletes exist for some documents | Partial | P1 | Soft deletes on financial docs (never hard-delete posted documents), tenant export ZIP, offboarding purge job | 2 | A7, B8 |

---

## D. Integrations & platform openness

(Details, vendors and pricing in [04](04-integrations-catalogue.md).)

| # | Capability | Peer reference | Our state | Grade | Pri | Effort |
|---|---|---|---|---|---|---|
| D1 | Public REST API + OpenAPI spec + API keys | Zoho Books API, Xero API, QuickBooks API | Internal API only | Missing | P1 | 3–4 |
| D2 | Outbound webhooks with HMAC signing, retries, delivery log | Xero/Stripe-style | None | Missing | P1 | 2 |
| D3 | Payment gateway + payment links + UPI + auto-reconcile | Zoho Books (Razorpay/Cashfree/PayU/Stripe), Tally (via bridge) | None | Missing | **P0** for collections value | 4 |
| D4 | Bank feeds (AA / statement import) | Zoho Books, Xero, QuickBooks | Designed in GL docs (CSV/OFX; Plaid not India) | Partial (planned) | P1 | 4–6 |
| D5 | E-invoicing / e-way bill GSP | Zoho, Tally, ClearTax | None | Missing | P1 | see B3/B4 |
| D6 | Email deliverability (SES/SendGrid, DKIM/SPF/DMARC, bounces/complaints, inbound parse) | All | SMTP sync send, no bounce handling | Partial | **P0** (invoices must land in inbox) | 1.5 |
| D7 | WhatsApp Business + SMS (DLT) invoice/reminder delivery | Zoho Books (WhatsApp), Vyapar | None | Missing | P1 | 3 |
| D8 | E-sign (quotes/contracts) | Zoho Sign, Digio, Leegality | None | Missing | P2 | 2 |
| D9 | Accounting/ERP exports (Tally, Zoho, QuickBooks) | – | None | Missing | P1 | see B7 |
| D10 | CRM/helpdesk/chat (HubSpot, TucDesk, Slack/Teams) | – | None | Missing | P2 | 1–2 each |
| D11 | Zapier/Make/n8n connectors | Zoho/Xero | None | Missing | P2 | 2 (after D1/D2) |
| D12 | MCP server / AI-agent access | emerging | None | Missing | P2 | 2 (after D1) |
| D13 | Google/Microsoft SSO & calendar | – | None | Missing | P1 | with A3 |
| D14 | Document OCR for bills/receipts | Zoho Expense, Xero Hubdoc, Dext | None | Missing | P2 | 3 |

---

## E. Quality & engineering system

| # | Capability | Our state | Grade | Pri | Solution | Effort |
|---|---|---|---|---|---|---|
| E1 | Automated tests | ≈24 Pest feature files (3,000 lines) from upstream; assume green on MySQL/SQLite, **untested on Postgres/our changes**; no frontend tests; no contract tests; found-in-prod bugs: invoice 500s, boolean `=== 1` bugs, tax-type mismatches | Partial | **P0** | Re-baseline on Postgres in CI; add tests for every incident class (tenant isolation matrix, money math, numbering, PDF render with/without GD, email multi-recipient, GL balance invariants); Playwright smoke for login→invoice→PDF; mobile API-contract run (docs/mobile) in CI | 4 |
| E2 | CI/CD | **Rewritten 2026-12-21** (`.github/workflows/ci.yml`: PHP 8.1 + experimental 8.3, `composer install` from lock, `composer audit`, `php -l`, Pest on Postgres 16, i18n-check, `public/build` manifest check). Not yet executed on GitHub; no PHPStan, no `npm audit`, no preview deploys | Partial (built, unproven) | **P0** | PHP 8.4/8.5 matrix, `composer install` from lock, `composer audit`, `npm audit`, php-cs-fixer + PHPStan/Larastan level 5+, build artefact check (`public/build` consistency), preview deploys | 1.5 |
| E3 | Environments | Prod only; Neon branching available | Missing | **P0** | `staging` Vercel project + Neon branch refreshed nightly (scrubbed) | 1 |
| E4 | Migration safety | DDL run manually; no down-time rules | Partial | P1 | See C9; `strong_migrations`-style lint (Laravel `squawk`/custom) | 1 |
| E5 | Documentation & runbooks | docs/general-ledger, docs/mobile, `docs/audit-log.md`, `docs/modules`; **runbooks (deploy, rollback, restore, incident, secrets-rotation) and ADR 0001 added 2026-12-21**; no API docs/OpenAPI yet | Partial | P1 | Runbooks (deploy, rollback, restore, incident), architecture decision records, OpenAPI (Scramble/Scribe) | 2 |
| E6 | Accessibility (WCAG 2.1 AA) | Upstream Crater UI, not audited | Unknown | P1 | axe-core in CI, keyboard/ARIA pass on invoice flow | 2 |
| E7 | Performance budgets | JS bundle large (hundreds of lazy chunks); no budgets | Partial | P2 | Vite upgrade, bundle analyser, route-level budgets | 1.5 |
| E8 | i18n/l10n | 31 locales upstream, only en maintained for new strings; INR/GST formats | Partial | P2 | Translation workflow (Crowdin file exists), Hindi/Tamil priority | 1.5 |

---

## F. Product depth vs peers (what mid-market finance teams expect)

| # | Feature | Zoho Books | QuickBooks | Xero | NetSuite | Tally Prime | Odoo | Us | Pri | Effort |
|---|---|---|---|---|---|---|---|---|---|---|
| F1 | Credit notes / debit notes / refunds | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✘ | **P0** (GST requires CDNR) | 3 |
| F2 | Vendors, bills, purchase orders, vendor payments (AP) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✘ (expenses only) | **P0/P1** | 6–8 |
| F3 | Approvals/maker-checker | ✔ (GST filing approval, bill approvals) [S38] | ✔ | ✔ | ✔ | limited | ✔ | ✘ | P1 | see A6 |
| F4 | Inventory (items stock, GRN, valuation) | ✔ | ✔ | add-on | ✔ | ✔ | ✔ | ✘ | P2 | 8–10 |
| F5 | Multi-currency with FX gain/loss | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | Partial (exchange rates exist, no revaluation) | P1 | 3 |
| F6 | Recurring billing / subscriptions, proration, dunning, auto-charge | ✔ (Zoho Subscriptions) | ✔ | ✔ | ✔ | ✘ | ✔ | Partial (recurring invoices only; scheduler not running) | P1 | 4–5 |
| F7 | Client portal (pay online, statements, approve quotes) | ✔ | ✔ | ✔ | ✔ | ✘ | ✔ | Partial (portal exists, no pay) | P1 | 2 (with D3) |
| F8 | Quote → invoice, attachments, templates builder | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | Partial (convert exists; templates fixed) | P2 | 3 (builder) |
| F9 | Multi-branch/multi-GSTIN per company | ✔ (each GSTIN is an org [S40]) | ✔ | ✔ | ✔ | ✔ | ✔ | ✘ | P1 | 3–4 |
| F10 | Bulk import/export (customers, items, invoices, opening balances) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✘ (we used one-off scripts) | **P0** for onboarding | 2–3 |
| F11 | Reports library incl. aging, GST, cash flow, budgets | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | Partial → GL release adds core | P1 | see GL |
| F12 | Mobile app | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | Partial (Expo app being aligned) | P1 | see docs/mobile |
| F13 | Peer-specific: QuickBooks left India (2023) [S41]; Xero has no native India e-invoicing/GST filing [S40]; Zoho covers e-invoice/e-way/GST filing with multi-GSTIN [S38][S39] | – | – | – | – | – | – | **Opportunity**: GST-native, India-first positioning vs Xero/QBO; Zoho/Tally are the real competitors | – | – |

---

## G. Top gaps ranked (P0 only)

1. A7/B1 audit trail (legal exposure for any customer that is a company under the Companies Act).
2. A1 end-of-life PHP/Laravel; C1 hosting fit; C9/E3 release safety and staging.
3. C2/C3 scheduler + queues (recurring invoices silently do not run today).
4. C4 observability (errors currently invisible).
5. A2/A5/A11/A12/A13 identity & edge hardening, tenant-isolation tests.
6. D3/D6 payments and email deliverability (revenue + trust).
7. B2/F1/F10 GST data model, credit notes, bulk import (without these, GST customers cannot run their books).
8. C6 scheduled/off-site backups with restore drills.
9. E1/E2 tests and CI that reflect reality.

---

## Sources

* [S1] Tally – Audit trail (edit log) rule from 1 April 2023: https://tallysolutions.com/erp-software/mca-notification-regarding-audit-trail-in-accounting-software/ (secondary; also https://tallysolutions.com/accounting/key-requirements-of-audit-trail-rule-issued-by-mca)
* [S2] Deloitte – Mandatory accounting audit trail feature: https://www2.deloitte.com/in/en/pages/risk/articles/mandatory-accounting-audit-trail-feature.html
* [S3] ICAI CA Journal – Audit trail requirements & responsibilities: https://cajournal.icai.org/article-details/audit-trail-requirements-responsibilities (primary MCA notification not fetched; confirm Rule 3(1) text)
* [S4] Tally – e-invoicing threshold: https://tallysolutions.com/gst/e-invoicing-threshold/
* [S5] Tally – e-invoicing in GST: https://tallysolutions.com/gst/e-invoice-in-gst
* [S6] YourStory – DPDP Rules 2025, 18-month rollout: https://yourstory.com/2025/11/digital-personal-data-protection-dpdp-rules-2025-rollout-over-18-months
* [S7] India Briefing – DPDP Rules 2025: https://www.india-briefing.com/news/dpdp-rules-2025-india-data-protection-law-compliance-40769.html
* [S8] PIB document on DPDP Rules: https://static.pib.gov.in/WriteReadData/specificdocs/documents/2025/nov/doc20251117695301.pdf
* [S9] PHP supported versions: https://www.php.net/supported-versions
* [S10] PHP.watch – PHP 8.1 EOL: https://php.watch/news/2025/12/php-81-eol
* [S11] Laravel 12 release notes (support table): https://laravel.com/docs/12.x/releases
* [S12] endoflife.date – Laravel: https://endoflife.date/laravel
* [S13] Laravel News – Laravel 13: https://laravel-news.com/laravel-13
* [S14] Account Aggregator framework (Dept. of Financial Services): https://financialservices.gov.in/account-aggregator-framework
* [S15] RBI – NBFC Account Aggregator Directions: https://www.rbi.org.in/scripts/NotificationUser.aspx?Id=12936
* [S16] Neon pricing/plans: https://neon.com/pricing
* [S17] Neon roadmap/regions: https://neon.com/docs/introduction/roadmap
* [S18] vercel-php README: https://github.com/vercel-community/php/blob/master/README.md
* [S19] vercel-php PHP 8.4/8.5 support: https://dev.to/nx1/vercel-php-php-84-php-85-18ch
* [S20] GSTZen e-invoicing API pricing: https://gstzen.in/e-invoicing-api-integration-pricing
* [S21] ClearTax – API integration modes: https://cleartax.in/s/e-invoicing-api-integration-modes
* [S22] Masters India – choosing e-invoicing integration: https://www.mastersindia.co/gst/how-can-you-decide-which-type-of-e-invoicing-integration-to-opt-for/
* [S23] Razorpay pricing: https://razorpay.com/pricing/
* [S24] Razorpay payment links: https://razorpay.com/payment-links/
* [S25] Razorpay UPI docs: https://razorpay.com/docs/payments/payment-methods/upi.md
* [S26] Meta – WhatsApp Business Platform pricing: https://developers.facebook.com/docs/whatsapp/pricing
* [S27] Wati – message-based pricing explained: https://support.wati.io/en/articles/11561662-message-based-pricing-all-you-need-to-know
* [S28] Fly.io pricing: https://fly.io/docs/pricing/
* [S29] getdeploying – Fly.io regions/prices: https://getdeploying.com/flyio
* [S30] Tally – XML integration: https://help.tallysolutions.com/xml-integration/
* [S31] Tally – import data: https://help.tallysolutions.com/tally-prime/data-management/import-data
* [S32] Cybersigma – SOC 2 cost/timeline India: https://www.cybersigmacs.com/blog/soc-2-audit-cost-timeline-india/
* [S33] TCSA – ISO 27001 cost India 2026: https://www.tcsa.in/resources/iso-27001-cost-india-2026
* [S34] TÜV SÜD – SOC 2 in India: https://www.tuvsud.com/en-in/knowledge-hub/articles/soc-2-compliance-india
* [S35] creativecrafts/laravel-sso: https://packagist.org/packages/creativecrafts/laravel-sso
* [S36] jeffersongoncalves/laravel-saml2: https://packagist.org/packages/jeffersongoncalves/laravel-saml2
* [S37] WorkOS – authentication solutions for Laravel 2026: https://workos.com/blog/top-authentication-solutions-laravel-2026
* [S38] Zoho – GST compliant accounting: https://www.zoho.com/gst
* [S39] Zoho Books India: https://www.zoho.com/in/books/
* [S40] Patron Accounting – Xero vs Zoho Books: https://www.patronaccounting.com/blog/xero-vs-zoho-books-comparison
* [S41] Aaxonix – Zoho Books vs QuickBooks India 2026: https://aaxonix.com/resources/zoho-books-vs-quickbooks-india-2026/
* [S42] Amazon SES pricing: https://aws.amazon.com/ses/pricing
* [S43] AWS – bulk sender requirements with SES: https://aws.amazon.com/blogs/messaging-and-targeting/navigate-bulk-sender-requirements-with-amazon-ses
* [S44] Vercel – Cron Jobs usage & pricing: https://vercel.com/docs/cron-jobs/usage-and-pricing and Schedules limits https://vercel.com/docs/schedules/limits
* [S45] Taxmann – e-way bill limit: https://www.taxmann.com/post/blog/e-way-bill-limit
* [S46] OWASP ASVS: https://owasp.org/www-project-ASVS/
* [S47] ASVS 5 V8.4.1 cross-tenant controls (third party): https://www.safeguard.sh/resources/blog/asvs-5-v8-4-1-cross-tenant-controls
* [S48] Multi-tenant authorisation guide (third party): https://nhimg.org/multi-tenant-authorisation-guide
* [S49] Busy – guide to GSTR-1 (IFF/QRMP): https://busy.in/gst/a-guide-to-gstr-1/
* [S50] Vercel – Mumbai (bom1) regional pricing: https://vercel.com/docs/pricing/regional-pricing/bom1

### Verification backlog (do before relying on these in a contract or customer promise)

1. MCA Companies (Accounts) Rules 2014 Rule 3(1) proviso – read the notification text; confirm 8-year retention and "cannot be disabled" wording.
2. E-invoice turnover threshold and late-reporting window – CBIC/e-invoice portal notifications (secondary sites disagree: ₹5 crore vs a reported cut to ₹2 crore).
3. DPDP Rules 2025 effective dates per rule (consent-manager rule after 1 year; most duties after 18 months) – Gazette/MeitY.
4. Neon: current region list (Mumbai?), PITR retention per plan, SLA per plan – docs on neon.com.
5. Vercel: whether the current plan permits commercial use; Pro limits for firewall request-body inspection (the 64 KB denial) – Vercel terms/support.
6. vercel-php newer releases (reported PHP 8.4/8.5 support) – stability and Carbon/Laravel compatibility test on staging.
7. All vendor prices – request quotes (GSP, WhatsApp BSP, SOC 2 platform, Sentry, Cloudflare).
