# 04 — Marketplace server (MOD-3): what was built and how the platform client (MOD-2) calls it

Repo: `/Users/deepak/Downloads/Projects/TucNow-Marketplace` (own git repo, 1 commit). Next.js 15 (App Router) + TypeScript + Neon Postgres + drizzle + jose + zod + vitest.
Implements `03-marketplace-api-spec.md` exactly; `openapi.yaml` in that repo is kept in sync by `npm run openapi:check`.
Not deployed. No cloud resources created. Verified locally: typecheck, ESLint, 37 tests (PGlite), production build, and a real end-to-end `scripts/smoke.sh` run against the built server + local Postgres.

## 1. Endpoints (all `https://tucnow.in/api/v1`, `Authorization: Bearer tn_…`)

| Method & path | Purpose | Notes |
|---|---|---|
| `GET /ping` | token check | 200 `{ok, installation_id, account, server_time}` / 401 / 403 revoked |
| `POST /installations/register` | bind token to deployment | needs `Idempotency-Key`. First call → **201 + `install_secret` (once)**; later → 200. 409 `domain_mismatch` if the token is bound to another domain. |
| `POST /installations/heartbeat` | counters + usage snapshot | 204 |
| `GET /modules`, `GET /modules/{slug}` | catalogue | `ETag`/`If-None-Match` → 304, `Cache-Control: public, max-age=300` |
| `GET /entitlements` | **signed licence** | `409` until registered; `?refresh=1` forces a new token; `If-None-Match: "ev<N>"` + `since_version=<N>` → 304 |
| `GET /entitlements/revocations?since=` | revoked licence ids | |
| `POST /checkout` | start purchase | needs `Idempotency-Key`; prices computed server-side; returns `{checkout_id,url,provider,amount,currency,expires_at}` |
| `GET /checkout/{id}` | `pending|paid|failed|expired` + `entitlement_version` | |
| `GET /subscriptions`, `POST /subscriptions/{id}/portal` | manage | portal returns the tucnow.in portal URL |
| `POST /service-tokens` | ≤5-min JWT `aud=svc:<module>` | 402 `module_not_licensed` if no live entitlement |
| `POST /usage` | metering events | dedupe by event id; 202 `{accepted,duplicates}` |

Errors: `{"error":{"code","message","status","request_id","details"}}`. Rate limits: 60/min catalogue, 12/min entitlements (`RateLimit-*`, `Retry-After`).

## 2. What the platform must send

* Headers: `Authorization: Bearer <install_token>`, `X-Installation-Id: <local uuid>` (must equal the uuid sent at register), `X-Platform-Version`, `Accept: application/json`.
* **Register once** after the user pastes the token: `{installation_id (uuid generated locally and stored), domain (APP_URL host), platform_version, php_version, company_count, modules_bundled[]}`. Store the returned `install_secret` **encrypted** (shown only on the first, 201 response).
* **Request signing** (recommended; once a secret exists the server verifies it whenever the headers are present): `X-Timestamp: <unix>`, `X-Signature: hex(HMAC_SHA256(install_secret, ts + "\n" + METHOD + "\n" + path_with_query + "\n" + hex(sha256(body))))`. Reusing a signature → 409 `replay_detected`; ±300 s window.
* Mutating calls (`register`, `checkout`) carry `Idempotency-Key: <uuid>`; the same key+body replays the stored response, the same key with another body → 409.
* TLS verification **on**; marketplace host only from `MARKETPLACE_URL` env; timeout ≤ 3 s for refresh in `terminate()`.

## 3. Licence JWT verification (PHP, openssl only)

Algorithm `RS256`, header `kid`; the platform trusts **only keys shipped in its release** (`config/marketplace.php`), never the `public_keys` returned by register.
Generate/export the snippet with `npm run keys:generate <kid>` (writes `public-keys/<kid>.php.txt`) or `npm run keys:public`:

```php
'keys' => [
  'tn-2026-12' => ['alg' => 'RS256', 'pem' => <<<'PEM'
-----BEGIN PUBLIC KEY-----
…
-----END PUBLIC KEY-----
PEM],
],
```
Checks (same order as `verifyLicence()` in `src/lib/licence.ts`): pinned alg for `kid` → `openssl_verify(SHA256)` → `iss == https://tucnow.in`, `aud == tucbook-installation`, `sub == local installation_id`, `nbf/exp` with ±300 s leeway, `ver >= stored ver` (anti-rollback, store the highest seen), `jti ∉ revoked`.
Claims: `ent[] = {m, st(active|trial|suspended), plan, src(marketplace|grandfathered|manual), exp|null, cmp["*" or c_xxxxxxxx], lim{}}`, `rev[]`, `grace_days`, `refresh_after`, `dom`, `acct`, `tier`.
Behaviour to implement: use `ent[]` only from the **verified** token; absent module ⇒ not entitled; after `exp` keep working for `grace_days`, then read-only.
Company handle: `c_` + first 8 hex of `sha256(installation_id + ":" + company_id)`.

## 4. Refresh strategy

`refresh_after` (≈ +6 h) → refresh in `terminate()` with a DB advisory lock; daily Vercel cron `GET /internal/modules/refresh`; manual “Check licence now”; after checkout return call `GET /entitlements?refresh=1`.
Use `If-None-Match: "ev<ver>"&since_version=<ver>` to get cheap 304s. Failure never blocks users (grace). Jitter ±20 %.

## 5. Purchase flow

1. UI “Buy” → `POST /checkout {items:[{module,plan,interval}] | bundle, companies:[c_…], currency, return_url, cancel_url, billing}` → open `url` in a new tab.
2. Razorpay (INR) / Stripe (other) completes → signed webhook → marketplace fulfils idempotently → entitlement rows + `entitlement_version++`.
3. On return the platform calls `GET /checkout/{id}` (optional) then `GET /entitlements?refresh=1`.
4. Dependencies (`banking` ⇒ `accounting`) are enforced server-side (409 `conflict`, `details.requires`).
5. Dry-run mode (no payment keys, non-production or `ALLOW_DRY_RUN_CHECKOUT=true`): `url` = `/checkout/{id}` simulated page.

## 6. Data model (Postgres)
`accounts, users, installations (client_id = platform uuid, token hash, encrypted secret, domain, entitlement_version), products, product_versions, plans, bundles, bundle_items, checkouts, orders, payments, subscriptions, entitlements, entitlement_events, licences (jti → revocation), signing_keys, webhook_events (provider,event_id unique), usage_events, service_tokens_issued, idempotency_keys, rate_limits, request_nonces, audit_log, order_sequence`. Migration: `drizzle/0000_*.sql`.

## 7. Seed / grandfathering
`npm run db:seed` creates the 8-module catalogue (accounting, banking, purchases, audit-log, ai-assistant, reports-advanced, e-invoicing, backups; INR/USD **placeholder prices**, starter/pro plans, 14-day trial), bundles `tuc-book-pro` (accounting+banking+purchases+audit-log) and `tuc-book-ai`, registers signing keys, and pre-provisions account **TUC Now Solutions** with an installation for `tucbook.pthapp.co.in` holding **perpetual `grandfathered` entitlements for every module** (`cmp:["*"]`), which covers both existing tenants (Portmytech, TUC Now Solutions). The install token is printed once. MOD-2 should also seed a local grandfather fallback so a marketplace outage never locks them.

## 8. Open decisions (owner)
1. **AGPL / licensing strategy** (see research §7): in-process modules cannot be technically locked; value should sit in service tokens (AI, bank feeds, e-invoicing).
2. Real prices, GST on SaaS invoices (the marketplace stores amounts; invoice PDFs for orders are not generated yet), Razorpay **Subscriptions** (recurring autopay) vs the current payment-link + renew-by-checkout; the Stripe path already uses `mode=subscription`.
3. Whether `tucnow.in` hosts the marketing site and this app together (route `/api/*` + `/portal` + `/admin` + `/webhooks` to this project).
4. Admin hardening: add TOTP/SSO before exposing `/admin` publicly; currently password + lockout + `ADMIN_EMAILS`.
5. Key custody (KMS) and the 60-day rotation overlap process; the platform release must ship the public key before it is activated.
6. Neon region/plan, backups and a status page.
