# Hardening rollout: Vercel env and order of operations

Covers master-plan items P1-1, P1-3, P1-4, P1-8, P2-4 and the MFA/token-expiry work. Nothing here is deployed yet.
Env changes apply only to deployments built afterwards (CLAUDE.md).

## 1. Before deploying (order matters)

1. Back up the production database (`backup_neon.py`), per CLAUDE.md.
2. Run the new migration `2026_12_26_130000_create_cache_table` on the UNPOOLED Neon host (additive, creates table `cache`).
   Until it exists, `ThrottleStore` silently keeps the default cache store, so deploying first is safe but not protective.
3. Set the Vercel env below, then deploy.

## 2. Vercel env

| Variable | Value | Why |
|---|---|---|
| `PLATFORM_ADMIN_EMAILS` | comma-separated e-mails of the installation operators (required) | Without it nobody can use file disks, backups, mail server config, global settings or marketplace connect (default deny). |
| `CACHE_DRIVER` | `database` (recommended) | Rate limiter and login lockout need a shared store. If left as `array`, `ThrottleStore` auto-switches limiter/lockout to `database` once the table exists. |
| `SECURITY_THROTTLE_STORE` | optional, e.g. `database` or `redis` | Explicit override for the limiter store. |
| `SESSION_SECURE_COOKIE` | `true` (now the default outside local/testing) | Cookie only over HTTPS. Set `false` only for a plain-HTTP dev host. |
| `SECURITY_HSTS_MAX_AGE` | default `31536000`; `0` disables | HSTS only sent on HTTPS requests outside local/testing. |
| `SECURITY_HSTS_SUBDOMAINS` | `false` (default) | Enable only if every `*.pthapp.co.in` subdomain serves HTTPS. |
| `MEDIA_SIGNED_URL_TTL` | minutes, default `720` | Lifetime of signed `/storage` URLs for receipts, attachments, avatars. |
| `SANCTUM_TOKEN_EXPIRATION` | minutes, default `525600` (365 d); `0` = never | Mobile/API bearer tokens. Measured from token creation. |
| `SECURITY_MFA_ENABLED` / `SECURITY_MFA_ENFORCE_ADMINS` / `SECURITY_MFA_GRACE_UNTIL` | existing flags | Global MFA enforcement for owner/admin. |

## 3. Token expiry rollout (no abrupt logouts)

Sanctum 2 has no per-token expiry; the setting is compared with `created_at`, so lowering it logs out every token older
than the new value at once. Therefore: deploy with the 365-day default (only year-old tokens stop working), announce,
then step down (for example 180 d = `259200`, then 90 d = `129600`) one release at a time. Mobile users simply log in again.
First-party cookie sessions are unaffected (they follow `SESSION_LIFETIME`).

## 4. MFA enforcement for owners/admins

- Global: `SECURITY_MFA_ENABLED=true`, `SECURITY_MFA_ENFORCE_ADMINS=true`, `SECURITY_MFA_GRACE_UNTIL=YYYY-MM-DD`.
- Per company: company setting `enforce_mfa_for_admins` = `YES` (Settings API `POST /company/settings`, owner only). It applies
  to any user who belongs to that company and is owner/admin; the grace date still applies. Enrolled users are always challenged.

## 5. Behaviour changes to expect

- Owners who are not in `PLATFORM_ADMIN_EMAILS` get 403 on disks, backups, mail config, global settings, marketplace
  connect/disconnect. The Vue menu entries are not hidden yet.
- `/storage/<id>/<file>` for non-logo media answers 404 without a signed URL or a session/bearer of a member of the owning
  company. Company logos (PDF, e-mail, login/portal) stay public. API resources emit signed URLs automatically; copy-pasted old
  URLs only work while the viewer is logged in.
- Uploads: receipts, avatars and bill attachments are capped at 48 KB (jpg/png, plus gif for avatars, pdf for receipts/bills).
- `update/*` routes exist only when `UPDATES_ALLOW_IN_PLACE=true` and `APP_ENV=local`; the Plaid webhook route is gone.

## 6. Known open items

- Bank-account creation failure on the pooled host (P1-5): cause unconfirmed; see note in `BankAccountsController::store`.
- `Invoices/<number>.pdf` object keys are not tenant-scoped (collision/overwrite across companies).
- Verify on the deployed environment that the 6th login attempt returns 429.
