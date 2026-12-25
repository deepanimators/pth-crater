# 05. Security and compliance audit (SOC 2 / ISO 27001 / OWASP ASVS / DPDP 2023)

Date: 2026-12-25. Method: static read-only review of the repository (no database, network or `.env` values touched).
Items marked **(verify)** depend on production environment values that were deliberately not read. Companion: [06-infrastructure-and-ops-audit.md](06-infrastructure-and-ops-audit.md). Earlier gap analysis: `docs/ai-enterprise/03-enterprise-readiness-gap-analysis.md`.

## 1. What is already good (do not regress)

| Area | Evidence |
|---|---|
| Login lockout + path throttles | `app/Http/Middleware/SecurityThrottle.php:25-52`, `config/security.php` (login 5/min, heavy 20/min, import 10/min, exponential lockout to 60 min) |
| TOTP MFA, secret encrypted, bearer tokens only after MFA | `app/Http/Middleware/EnforceMfa.php:23-45`, `Security/MfaController.php:38` (`Crypt::encryptString`), `Mobile/AuthController.php:25-30` |
| 12-char password rule + optional HIBP (k-anonymity) | `app/Rules/StrongPassword.php:19-60`, used in `UserRequest.php:41,62`, `ProfileRequest.php:34` |
| Tamper-evident append-only audit log (hash chain, DB trigger, redaction) | `docs/audit-log.md`, `app/Services/Audit/AuditService.php:29` |
| Backups AES-256-GCM, HKDF key, private bucket | `app/Services/Backup/BackupService.php:13-18,48,113-125` |
| Webhook HMAC verification for marketplace | `Modules/MarketplaceWebhookController.php:36-48,112` (`hash_equals`) |
| Cron endpoints fail closed (404 without secret), constant-time compare | `InternalCronController.php:19-21`, `InternalRefreshController.php:19` |
| Tenant check in most policies (`hasCompany`) and `whereCompany()` scoped queries | `InvoicePolicy.php:36`, `BankAccountsController.php:39`, `BillsController.php:11-20` |
| SSRF posture of outbound clients | marketplace client: `allow_redirects=false`, TLS verify (`MarketplaceClient.php:146`, `Space/SiteApi.php:14`); exchange-rate providers use fixed hosts (`ExchangeRateProvidersTrait.php:12-16`) |
| Storage route blocks traversal + `backups/` | `routes/web.php:30-33` |
| FileDisk credentials encrypted at rest | `app/Models/FileDisk.php:23-49` |
| DPDP erasure by anonymisation + tenant export services | `app/Services/Privacy/CustomerEraser.php`, `TenantExporter.php` |

## 2. Findings (severity ranked)

Severity: Critical = exploitable breach or total control failure; High = material gap, fix in 30 days; Medium = 90 days; Low = hygiene.

| ID | Sev | Finding | Evidence | Std. mapping | Recommended fix |
|---|---|---|---|---|---|
| S-01 | **High** | Rate limiting and lockout rely on `Cache`/`RateLimiter`. Project docs record `CACHE_DRIVER=array` (per-request, empty next request) and config default is `file` on a read-only per-instance `/tmp`. Either way counters are not shared across serverless instances, so brute-force limits and the progressive lockout are effectively inoperative. **(verify prod value)** | `SecurityThrottle.php:43-50,60-66`, `config/cache.php:20`, `docs/ai-enterprise/03-...:124`, `api/index.php:3-6` | ASVS 2.2.1, SOC2 CC6.1, ISO A.8.5 | Shared store (Upstash Redis / DB cache driver with `cache` table). Add a DB-backed lockout column as fallback. Add Vercel Firewall rate-limit rule on `/login`, `/api/v1/auth/login`. |
| S-02 | **High** | Sessions use the cookie driver (stateless): logout, password change or account disable cannot revoke a stolen cookie until it expires (120 min default). `AuthenticateSession` is commented out so password change does not kill other sessions. `session.encrypt=false` (cookie itself is encrypted by `EncryptCookies`, but not by the session layer). | `config/session.php:21,34,49`, `Kernel.php:39`, `docs/ai-enterprise/03-...:54` | ASVS 3.3, 3.7; SOC2 CC6.1/6.6 | Move to `database` session driver on Neon (pooled) and enable `AuthenticateSession`; idle timeout 30 min, absolute 12 h. |
| S-03 | **High** | `SESSION_SECURE_COOKIE` is absent from the env key list and defaults to `null`, so the session cookie is not flagged `Secure` unless forced elsewhere. `same_site=lax` only. | `config/session.php:169,197` ; `.env` key list (key not present) | ASVS 3.4.1, ISO A.8.24 | Set `SESSION_SECURE_COOKIE=true` and `SESSION_SAME_SITE=lax`; add HSTS header (none emitted today, see S-07). |
| S-04 | **High** | MFA is OFF by default and not enforced for owners/admins: `SECURITY_MFA_ENABLED=false`, `ENFORCE_ADMINS=false`. Bearer tokens (mobile) never expire (`SANCTUM_TOKEN_EXPIRATION` null) and carry no abilities (`createToken($name)` = `*`). No device/token management UI. | `config/security.php:11-16`, `config/sanctum.php` expiration, `Mobile/AuthController.php:32-35` | ASVS 2.8, 3.5; SOC2 CC6.1; ISO A.8.5 | Turn on MFA for owner/admin immediately (grace date), set token expiry (e.g. 30 d) + refresh, scope abilities, add "revoke tokens" endpoint, recovery-code hashing check. |
| S-05 | **High** | Public, unauthenticated media route serves any object in the media disk by path (`/storage/{path}`, cache 1 day public). Expense receipts, avatars, bill attachments are only protected by path obscurity. Media path is `CustomPathGenerator::getBasePath` (id based, see file). | `routes/web.php:26-40`, `app/Generators/CustomPathGenerator.php:13-25` | ASVS 4.2.1/12.4, SOC2 C1.1, DPDP s.8(5) | Serve private media through an authorised controller or short-lived R2 presigned URLs; `Cache-Control: private`. Keep only company logos public. |
| S-06 | **High** | Backup is a full-database export of every tenant. It is gated by `manage backups` = `isOwner()` where "owner" is per company, so any tenant owner who has the module can create/list/download a backup that contains **all** companies' data (decryptable with `APP_KEY`, which is not tenant-held; download is size-capped so mostly blocked at 4.4 MB, but R2 listing exposes the path). **(verify who is "owner" in the data model)** | `SettingsPolicy.php:23-30`, `BackupService.php:181-245`, `DownloadBackupController.php:12-45`, routes `api.php:493-497` | SOC2 CC6.1/C1.1, ISO A.5.15, ASVS 4.1/4.2 | Restrict backup to a platform super-admin ability (separate from company owner) or remove the in-app UI; per-tenant export via `TenantExporter` only. |
| S-07 | **Medium** | CSP is Report-Only; policy allows `'unsafe-inline' 'unsafe-eval'` for scripts, `connect-src https:` and `img-src https:` (exfil channels). No `Strict-Transport-Security`, no COOP/CORP. `X-Frame-Options: SAMEORIGIN` only. | `SecurityHeaders.php:25-47` | ASVS 14.4, OWASP A05 | Add HSTS (`max-age=31536000; includeSubDomains`), enforce CSP after report review, drop `unsafe-eval` (needs vue runtime-only build), narrow `connect-src`. |
| S-08 | **Medium** | RBAC inconsistency: 8 policies and ~50 controllers (accounting, purchases, banking, exchange rate, general) have no per-model `hasCompany` check and rely on a coarse `guard()` (`manage accounting`/`manage purchases` = owner only) plus `whereCompany()`. Safe today only because the single ability is "owner" and every query is hand-scoped. No global tenant scope; one missed `whereCompany()` is a cross-tenant leak. `CompanyMiddleware` silently substitutes the user's first company if the `company` header is not theirs (no 403, no audit event). | `Accounting/AccountingController.php:19-24`, `Purchases/PurchasesController.php:19-22`, `CompanyMiddleware.php:23-24`, `ScopeBouncer.php:34-36`; `grep -L hasCompany app/Policies` (CompanyPolicy, CustomerPolicy, NotePolicy, RolePolicy, ModulesPolicy, UserPolicy, OwnerPolicy, SettingsPolicy) | ASVS 4.1.3, 4.2.1; SOC2 CC6.3 | Eloquent global `CompanyScope` trait on all tenant models (fail closed), 403 on header mismatch, per-model policy for accounting/purchases, automated cross-tenant IDOR test per route. Customer/Note/Role/User policies need `hasCompany` on the target. |
| S-09 | **Medium** | `PdfMiddleware` accepts any authenticated guard (web, sanctum, customer) and does not check that the document belongs to the caller's company/customer; protection is only the unguessable `unique_hash`. | `PdfMiddleware.php:19-23`, `routes/web.php:110-122` | ASVS 4.2.1 | Authorise against the invoice's company/customer after binding. |
| S-10 | **Medium** | Plaid webhook is an unauthenticated STUB (acknowledges only; JWT verification is a TODO) on a public route. | `PlaidController.php:156-160`, `api.php:208` | ASVS 13.2, SOC2 CC6.6 | Implement `Plaid-Verification` JWT (ES256) check before any processing, or remove route until used. |
| S-11 | **Medium** | File upload hardening is inconsistent: expense receipt takes base64 with a client-supplied file name and no MIME/extension/size allow-list in the request class; avatar allows `gif,jpg,png` by extension only; no AV scan; media served inline from the app origin. Module ZIP upload (`mimes:zip`, 20 MB) is an arbitrary-code path if module extraction ever writes executable PHP. | `UploadReceiptController.php:22-31`, `UploadExpenseReceiptRequest.php`, `AvatarRequest.php:31-32`, `UploadModuleRequest.php:30-31`, `media-library.php:15` | ASVS 12.1-12.5, OWASP A04 | Validate decoded MIME with finfo, force server-generated names, extension allow-list, `Content-Disposition: attachment` + `nosniff` for non-images, signature-verify module zips (RSA) and restrict to platform admins. |
| S-12 | **Medium** | Legacy Crater self-updater routes (`/update/download`, `unzip`, `copy`, `delete`, `migrate`) are exposed to the company owner role. On Vercel the FS is read-only, but the code path downloads and copies remote archives; it must be removed from the product build. | `api.php:~580-592` (update group), `Update/*Controller.php:24` | ASVS 10.2, 14.2; SOC2 CC8.1 | Delete the routes and controllers (supply chain/RCE surface) or hard-disable behind `APP_ENV`. |
| S-13 | **Medium** | `Installation` wizard routes (`/installation/*`, DB config, set-domain, login, finish) are protected only by `redirect-if-installed`, which depends on a `database_created` marker that `api/index.php` recreates on every cold start and on `profile_complete` setting being readable. A transient DB failure or missing setting row re-opens the installer. | `RedirectIfInstalled.php:17-23`, `api/index.php:11-14`, `api.php:186-203` | ASVS 14.1, OWASP A05 | Remove installation routes in production builds; fail closed when the setting cannot be read. |
| S-14 | **Medium** | `GET mail/config` returns the SMTP password to the browser (`mail_password => config('mail.password')`), and the mail environment is written to `.env` (non-functional on Vercel). SES key/secret are env-only (good) but company SMTP settings path stores plaintext. | `MailConfigurationController.php:48-57`, `Space/EnvironmentManager.php:305` | ASVS 8.3, 2.10 | Never return stored secrets (mask), store per-company mail credentials encrypted (as FileDisk does). |
| S-15 | **Medium** | Exchange-rate provider API keys are stored in the DB without the `FileDisk`-style encryption; the AI assistant module and Plaid access tokens (`access_token_encrypted`) rely on app-level `APP_KEY` with no KMS/rotation (APP_KEY rotation breaks all backups, see runbook). | `ExchangeRateProvider.php:18` (casts only), `BankAccount.php:11`, `docs/runbooks/restore.md:40-42` | ISO A.8.24, SOC2 CC6.1 | Encrypt provider keys; adopt envelope encryption (key id per record) so APP_KEY rotation is possible; keep an offline copy of old keys. |
| S-16 | **Medium** | CSRF exception for `login` plus `supports_credentials=false` CORS is fine, but `TrustProxies::$proxies` is unset (`null`) with `HEADER_X_FORWARDED_ALL`: with no trusted-proxy list, Laravel ignores forwarded headers and the throttle uses the Vercel edge IP, so all users can share one IP bucket (or `X-Forwarded-For` can be spoofed if set to `*`). **(verify)** | `TrustProxies.php:15-22`, `SecurityThrottle.php:28,38` | ASVS 8.3, 2.2 | Set `$proxies='*'` only behind Vercel (it strips client-supplied XFF), key limits on `x-vercel-forwarded-for`/real IP. |
| S-17 | **Medium** | DPDP: no consent log, privacy notice, data-principal request workflow, breach-notification procedure, retention scheduler or sub-processor register in product (erase/export exist only as services/CLI). Data resides in US region (Neon) with no cross-border note. Audit logs hold IP, user agent and names indefinitely. | `docs/ai-enterprise/03-...:103-104`, `Privacy/*`, `docs/runbooks/incident.md` (no breach clock) | DPDP s.5-8, 12, 16; ISO A.5.34 | See section 4. |
| S-18 | **Low** | Dependency age: `laravel/framework 8.83.16` (EOL; no security fixes since Jan 2023), `sanctum 2.15.1`, `dompdf 1.2.2` (published CVE history on remote resources/font handling), `guzzle 7.4.4` (several later security releases), `symfony/* 5.4.9`, `aws-sdk 3.225.1`, `league/flysystem 1.1.9`, `laravel-medialibrary 8.10.2`, `monolog 2.7.0`, `commonmark 2.3.3`, `axios ^0.19` (frontend, known SSRF/ReDoS advisories), `chart.js ^2`, Vue/Vite pinned to 2021 toolchain. PHP 8.1 is out of security support (Dec 2025). Reasoned from versions only; run `composer audit` / `npm audit`. | `composer.lock`, `package.json`, `.github/workflows/ci.yml` (`composer audit` is `continue-on-error`), `docs/adr/0001` | ASVS 14.2, SOC2 CC7.1, ISO A.8.8 | Track ADR-0001 upgrade (Laravel 10/11, PHP 8.3), make `composer audit`/`npm audit` blocking at high severity, enable Dependabot, pin and upgrade axios. |
| S-19 | **Low** | Password policy lacks history, expiry guidance (NIST: no forced expiry is fine), breach check disabled by default and fails open. Forgot-password has its own throttle `10/2min` but email enumeration behaviour is not verified. | `config/security.php:19-21`, `api.php:170` | ASVS 2.1 | Default `check_compromised=true`, uniform reset response, notify user on password/email/MFA change. |
| S-20 | **Low** | `SECURITY.md` still points to `security@craterapp.com` (upstream, not TUC). Product name policy also forbids "Crater". No disclosure policy, no security.txt. | `SECURITY.md:5` | SOC2 CC2.3, ISO A.5.6 | Replace with TUC contact, add `/.well-known/security.txt`. |
| S-21 | **Low** | DB default `sslmode=prefer` in config (production sets `DB_SSLMODE`, but default allows plaintext fallback). | `config/database.php:69` | ASVS 9.1, ISO A.8.24 | Default to `require`/`verify-full`. |
| S-22 | **Low** | `Customer` portal and `email_log:token` routes are public bearer-token links (by design); token expiry/revocation not evidenced. | `routes/web.php:129-137` | ASVS 4.2 | Expiring, revocable tokens; log accesses. |
| S-23 | **Info** | Tracked files `.env.example`, `.env.testing` exist (no real secrets assumed; not read). `.env` is git-ignored (`.gitignore:9`). `.env` contains a `VERCEL_OIDC_TOKEN` key locally; treat as short-lived, never commit. | `.gitignore:9` | SOC2 CC6.1 | Add secret scanning (gitleaks) to CI. |

## 3. OWASP ASVS v4 level 2 snapshot

| Chapter | Status | Notes |
|---|---|---|
| V1 Architecture | Partial | ADRs exist; no threat model or data-flow diagram. |
| V2 Authentication | Partial | Strong password rule, MFA available but off (S-04), throttling unreliable (S-01). |
| V3 Session | Fail | Cookie sessions, no server revoke, Secure flag unset (S-02, S-03). |
| V4 Access control | Partial | Good policies in core modules; accounting/purchases coarse; no global scope (S-08). |
| V5 Validation | Partial | FormRequests widely used; upload gaps (S-11). |
| V7 Errors/Logging | Partial | Audit log strong; app logging goes to stderr only; no alerting (see doc 06). |
| V8 Data protection | Partial | Secrets in responses (S-14), public media (S-05). |
| V9 Communications | Partial | TLS by Vercel/Neon; HSTS missing (S-07), `sslmode` default (S-21). |
| V10 Malicious code | Partial | Updater and module upload (S-11, S-12). |
| V12 Files | Fail | S-05, S-11. |
| V13 API | Partial | Idempotency middleware present; Plaid stub (S-10). |
| V14 Config | Partial | Headers partial; EOL stack (S-18). |

## 4. DPDP Act 2023 / GDPR readiness

| Obligation | State | Gap |
|---|---|---|
| Notice and consent (s.5, 6) | Missing | No privacy notice/consent capture for customer contacts (TUC Book customers are Data Fiduciaries; TUC Now Solutions is Data Processor) - need DPA template and in-app notice fields. |
| Purpose limitation, minimisation (s.6, 8) | Partial | Audit log stores IP/user agent; document retention. |
| Data principal rights: access, correction, erasure (s.11-13) | Partial | `CustomerEraser` anonymises; `TenantExporter` exports; no UI or request register; statutory retention (8 yrs books) conflict is handled by anonymisation (good). |
| Security safeguards (s.8(5)) | Partial | Encrypted backups, TLS; see S-05/S-06. |
| Breach notification to Board and principals (s.8(6)) | Missing | No 72h runbook step, no breach register; add to `docs/runbooks/incident.md`. |
| Retention and deletion (s.8(7)) | Partial | Only audit-log retention procedure documented; no scheduled purge for inactive tenants, email logs, backups older than 30. |
| Cross-border transfer (s.16) | Gap | Neon (US) and R2 global; no transfer register. |
| Grievance officer / DPO contact | Missing | Publish. |
| Children's data | N/A | B2B product. |

## 5. SOC 2 (Trust Services Criteria) control gap matrix

Legend: Implemented / Partial / Gap. "Evidence" = what an auditor could be shown today.

| TSC | Control objective | State | Evidence today | Gap / action |
|---|---|---|---|---|
| CC1.x | Governance, ethics, board oversight | Gap | `CODE_OF_CONDUCT.md` (upstream) | Policies set: infosec, acceptable use, HR security; named owners. |
| CC2.1-2.3 | Communication of security info; disclosure | Gap | `SECURITY.md` points upstream (S-20) | Customer-facing security page, status page, incident comms. |
| CC3.x | Risk assessment | Partial | `docs/ai-enterprise/03` gap analysis | Formal risk register, annual review. |
| CC4.x | Monitoring of controls | Gap | none | Internal audit calendar, quarterly access review. |
| CC5.x | Control activities | Partial | Runbooks, CI | Map controls to owners. |
| CC6.1 | Logical access | Partial | Bouncer RBAC, MFA (off), throttles | S-01..S-04, S-08. |
| CC6.2/6.3 | Provisioning, deprovisioning, least privilege | Partial | Roles, auditor read-only role (`EnsureReadOnlyRole`) | No SCIM/SSO, no access review, no offboarding checklist for Vercel/Neon/R2 consoles. |
| CC6.6 | Boundary protection | Partial | Vercel edge, CORS allow-list (`config/cors.php:18`), throttles | No WAF rules documented, Plaid stub (S-10), HSTS (S-07). |
| CC6.7 | Data transmission/disposal | Partial | TLS, encrypted backups | Disposal/retention schedule (S-17). |
| CC6.8 | Malware prevention | Gap | none | Upload scanning (S-11), dependency scanning. |
| CC7.1 | Vulnerability management | Gap | `composer audit` non-blocking (`ci.yml`) | S-18; pen test. |
| CC7.2 | Anomaly detection and monitoring | Gap | stderr logs only; CSP report log | Error tracker, alerting (doc 06). |
| CC7.3-7.5 | Incident response and recovery | Partial | `docs/runbooks/incident.md`, `rollback.md` | Post-mortem template, breach clock, tabletop exercise. |
| CC8.1 | Change management | Partial | CI (lint, Pest, i18n, bundle hygiene), runbook deploy | Direct-to-master auto-deploy to prod, no required review/branch protection, no staging (doc 06). |
| CC9.x | Vendor/third-party risk | Gap | none | Sub-processor register (Vercel, Neon, Cloudflare, AWS SES, Plaid, marketplace), DPAs, SOC 2 reports collected. |
| A1.1-1.3 | Availability, backup, recovery | Partial | Manual encrypted backups, restore runbook | No schedule/off-site/drill, RPO/RTO undefined (doc 06). |
| C1.1-1.2 | Confidentiality | Partial | Private bucket, redaction | S-05, S-06, S-14. |
| PI1.x | Processing integrity | Implemented/Partial | Ledger guard triggers, idempotency, audit chain | Reconciliation job not scheduled; chain not externally anchored. |
| P1-P8 | Privacy | Partial | Eraser/exporter services | See section 4. |

## 6. Priority roadmap

1. Week 1: S-03 (Secure cookie), S-04 (enable MFA for owners, token expiry), S-06 (restrict backups), S-01 (shared throttle store + Vercel firewall rule), S-12/S-13 (remove updater/installer routes).
2. Month 1: S-02 (database sessions), S-05 (private media), S-07 (HSTS, enforce CSP), S-10, S-11, S-14, SECURITY.md, secret scanning, blocking audits.
3. Quarter: S-08 global tenant scope plus automated IDOR suite, S-17 DPDP workflow, S-18 framework/PHP upgrade, third-party pen test, SOC 2 Type I readiness.
