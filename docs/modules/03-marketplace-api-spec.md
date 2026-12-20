# 03 — Marketplace API specification (tucnow.in ⇄ TUC Book)

Version: `v1` (draft, MOD-3 implements, MOD-2 consumes). Base URL: `https://tucnow.in/api/v1` (platform setting `MARKETPLACE_URL=https://tucnow.in`).
All bodies JSON (UTF-8). Times ISO-8601 UTC. Money in **minor units** with ISO currency. Idempotent unless stated.

## 0. Conventions

| Item | Rule |
|---|---|
| Auth (installation) | `Authorization: Bearer <install_token>` (256-bit random, hashed at rest, shown once; created in the tucnow.in account when you "Add installation"). |
| Identity headers | `X-Installation-Id: <uuid>`, `X-Platform-Version: 1.0.0`, `X-Platform: tucbook`, `Accept: application/json`. |
| Request signing (recommended) | `X-Timestamp: <unix>` (±300 s) and `X-Signature: hex(HMAC_SHA256(install_secret, X-Timestamp + "\n" + METHOD + "\n" + path_with_query + "\n" + hex(sha256(body))))`; `install_secret` issued at registration. Replay: marketplace stores `(installation, timestamp, signature)` for 10 min. |
| Idempotency | `Idempotency-Key: <uuid>` required on `POST` that mutate (checkout, register, usage). Same key+body → same response. |
| Versioning | URL major (`/v1`), additive minor changes; unknown fields ignored by clients. Deprecations via `Sunset` header. |
| Errors | RFC 7807-style: `{"error":{"code":"invalid_token","message":"…","status":401,"request_id":"req_…","details":{}}}`. Codes: `invalid_token, installation_not_found, installation_revoked, validation_failed, not_found, rate_limited, signature_invalid, replay_detected, conflict, payment_required, upstream_error`. |
| Rate limits | 60 req/min/installation (catalogue), 12/min (entitlements), headers `RateLimit-Limit/Remaining/Reset`, `Retry-After` on 429. |
| Caching | Catalogue: `ETag`/`If-None-Match`, `Cache-Control: public, max-age=300`. Entitlements: `no-store`. |
| CORS | Not needed (server-to-server). Admin console is separate (`/admin`, session auth). |

## 1. Endpoints used by the platform

### 1.1 `GET /ping`  — token check (replaces craterapp `api/marketplace/ping`)
`200 {"ok":true,"installation_id":"…","account":{"id":"acct_…","name":"TUC Now Solutions"},"server_time":"2026-12-21T08:00:00Z"}` · `401 invalid_token`.

### 1.2 `POST /installations/register`
```json
{"installation_id":"3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66","domain":"tucbook.pthapp.co.in","platform_version":"1.0.0","php_version":"8.1.29",
 "company_count":2,"modules_bundled":[{"slug":"accounting","version":"1.0.0"},{"slug":"banking","version":"1.0.0"}],"environment":"production"}
```
→ `201/200 {"installation_id":"…","install_secret":"<returned once on first registration>","status":"active","public_keys":[{"kid":"tn-2026-12","alg":"RS256","pem":"-----BEGIN PUBLIC KEY-----…"}],"refresh_after":21600}`
Errors: `409 domain_mismatch` (the token is bound to a different domain; fix in tucnow.in or request transfer), `403 installation_revoked`.
The returned `public_keys` are **advisory** (shown in the UI for verification); the platform trusts only keys shipped in its own release (`config/marketplace.php`).

### 1.3 `POST /installations/heartbeat`  (optional, also implied by entitlement refresh)
`{"company_count":2,"active_users_30d":7,"modules":[{"slug":"accounting","version":"1.0.0","enabled_companies":2}],"usage":[{"module":"ai-assistant","metric":"ai_tokens","qty":120345,"period":"2026-12"}]}` → `204`.

### 1.4 `GET /modules`  — catalogue
Query: `?platform=1.0.0&category=&q=&channel=stable`. Response (ETag):
```json
{"data":[{
  "slug":"accounting","name":"Accounting","category":"finance","status":"published",
  "short_description":"Double-entry ledger, chart of accounts and financial reports.",
  "long_description":"…markdown…","highlights":["Trial balance","Balance sheet","Cash flow"],
  "cover":"https://tucnow.in/media/accounting/cover.png","screenshots":["https://…"],"video_link":null,
  "latest_version":"1.2.0","released_at":"2026-12-10T00:00:00Z","requires_platform":"^1.0","depends_on":[],"bundled_since":"1.0.0",
  "plans":[{"code":"starter","name":"Starter","interval":"month","price":{"INR":49900,"USD":600},"limits":{"companies":1,"users":3},"trial_days":14},
           {"code":"pro","name":"Pro","interval":"year","price":{"INR":499000,"USD":6000},"limits":{"companies":5,"users":25},"trial_days":14}],
  "bundles":["tuc-book-pro"],"author":{"name":"TUC Now Solutions","avatar":null},"license":"AGPL-3.0|commercial","links":{"docs":"https://tucnow.in/docs/accounting","changelog":"…"}
}],"meta":{"total":5,"bundles":[{"slug":"tuc-book-pro","name":"TUC Book Pro","includes":["accounting","banking","purchases","audit-log"],"price":{"INR":1499000}}]}}
```
Legacy adapter: platform maps `latest_version → latest_module_version.module_version`, `plans[0].price → monthly_price/yearly_price` so the old Vue cards keep working until MOD-5.

### 1.5 `GET /modules/{slug}` — detail (same object + `versions[]`, `faq[]`, `reviews[]`, `related[]`).

### 1.6 `GET /entitlements`  — the licence
Query: `?installation_id=…&since_version=3&companies=c_9f2a,c_71bd` (opaque, platform-generated company handles; see §3).
`200`:
```json
{"token":"<JWT, see §2>","expires_at":"2026-12-28T08:00:00Z","refresh_after":"2026-12-21T14:00:00Z","entitlement_version":3,
 "entitlements":[{"module":"accounting","status":"active","plan":"pro","source":"marketplace","expires_at":"2027-12-21T08:00:00Z","companies":["*"],"limits":{"companies":2,"users":10}}],
 "revocations":[],"messages":[{"level":"info","text":"Banking trial ends in 14 days","module":"banking"}]}
```
`304` if `If-None-Match: "ev3"` matches. The unsigned `entitlements` array is **informational only**; the platform enforces from the verified token.
Errors: `401 invalid_token`, `403 installation_revoked`.

### 1.7 `GET /entitlements/revocations?since=<ISO>` → `{"data":[{"jti":"lic_…","revoked_at":"…","reason":"chargeback"}]}`

### 1.8 `POST /checkout`  — start a purchase
```json
{"installation_id":"…","items":[{"module":"accounting","plan":"pro","interval":"year"}],"bundle":null,"companies":["c_9f2a"],
 "currency":"INR","return_url":"https://tucbook.pthapp.co.in/admin/modules?checkout=success","cancel_url":"https://tucbook.pthapp.co.in/admin/modules?checkout=cancel",
 "billing":{"name":"TUC Now Solutions","gstin":"33AAAAA0000A1Z5","email":"billing@…","address":{…}}}
```
→ `201 {"checkout_id":"chk_…","url":"https://rzp.io/… | https://checkout.stripe.com/…","provider":"razorpay|stripe","expires_at":"…"}`. The platform opens `url`; on return calls `/entitlements?refresh=1`.
`GET /checkout/{id}` → `{"status":"pending|paid|failed|expired","entitlement_version":4}`.

### 1.9 `GET /subscriptions` / `POST /subscriptions/{id}/portal`
List subscriptions for the installation's account; `portal` returns a hosted manage/cancel/invoice URL (Razorpay/Stripe customer portal or tucnow.in page).

### 1.10 `POST /service-tokens`  — short-lived token for out-of-process features
`{"module":"ai-assistant","company":"c_9f2a","scope":["extract","chat"],"ttl":300}` → `{"token":"<JWT aud=svc:ai-assistant, exp ≤ 5min>","expires_at":"…","limits":{"ai_credits_remaining":42000}}` — `402 module_not_licensed` if no live entitlement. Services (AI, bank-feed, e-invoice) verify this JWT with the same keys.

### 1.11 `POST /usage`  (metering) `{"events":[{"id":"evt_…","module":"ai-assistant","metric":"ai_tokens","qty":1532,"at":"…","company":"c_9f2a"}]}` → `202`; deduped by `id`.

## 2. Licence token (JWT) — format

* Compact JWS, **RS256** (RSA-3072), header `{"alg":"RS256","typ":"JWT","kid":"<key id>"}`. Verifier pins the alg for the `kid`; any other alg ⇒ reject.
* Claims:

| Claim | Meaning |
|---|---|
| `iss` | `https://tucnow.in` (must equal configured issuer) |
| `aud` | `tucbook-installation` (services use `svc:<module>`) |
| `sub` | installation uuid (must equal local `installation_id`) |
| `jti` | licence id (revocation key) |
| `iat`,`nbf`,`exp` | issued / not-before / expiry (≈ 7 days) — leeway 300 s |
| `refresh_after` | when the platform should refresh (≈ +6 h) |
| `grace_days` | days after `exp` the platform keeps working (full) before going read-only (default 14) |
| `ver` | entitlement_version (monotonic; platform rejects a lower `ver` than the one stored — anti-rollback) |
| `acct`, `dom`, `tier` | account id, bound domain (mismatch ⇒ warning only), commercial tier |
| `ent[]` | `{m: module slug, st: active\|trial\|suspended, plan, src: marketplace\|grandfathered\|manual, exp: epoch\|null, cmp: ["*"] or opaque company handles, lim: {…}}` |
| `rev[]` | revoked `jti`s since last token (also fetched from §1.7) |

### 2.1 Example (real signature produced with a **throwaway** key — not a production key)

Header:
```json
{
  "alg": "RS256",
  "typ": "JWT",
  "kid": "tn-2026-12"
}
```
Payload:
```json
{
  "iss": "https://tucnow.in",
  "aud": "tucbook-installation",
  "sub": "3f1c2d5e-9a47-4c0b-8e51-7b2c0d9f1a66",
  "jti": "lic_01JHXXEXAMPLE",
  "iat": 1797840000,
  "nbf": 1797839940,
  "exp": 1798444800,
  "refresh_after": 1797861600,
  "grace_days": 14,
  "ver": 3,
  "acct": "acct_7Q2K9",
  "dom": "tucbook.pthapp.co.in",
  "tier": "pro",
  "ent": [
    {
      "m": "accounting",
      "st": "active",
      "plan": "pro",
      "src": "marketplace",
      "exp": 1829376000,
      "cmp": [
        "*"
      ],
      "lim": {
        "companies": 2,
        "users": 10
      }
    },
    {
      "m": "banking",
      "st": "trial",
      "plan": "starter",
      "src": "marketplace",
      "exp": 1799049600,
      "cmp": [
        "c_9f2a"
      ],
      "lim": {
        "bank_connections": 3
      }
    },
    {
      "m": "audit-log",
      "st": "active",
      "plan": "pro",
      "src": "grandfathered",
      "exp": null,
      "cmp": [
        "*"
      ],
      "lim": {}
    }
  ],
  "rev": []
}
```
Token:
```
eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCIsImtpZCI6InRuLTIwMjYtMTIifQ.eyJpc3MiOiJodHRwczovL3R1Y25vdy5pbiIsImF1ZCI6InR1Y2Jvb2staW5zdGFsbGF0aW9uIiwic3ViIjoiM2YxYzJkNWUtOWE0Ny00YzBiLThlNTEtN2IyYzBkOWYxYTY2IiwianRpIjoibGljXzAxSkhYWEVYQU1QTEUiLCJpYXQiOjE3OTc4NDAwMDAsIm5iZiI6MTc5NzgzOTk0MCwiZXhwIjoxNzk4NDQ0ODAwLCJyZWZyZXNoX2FmdGVyIjoxNzk3ODYxNjAwLCJncmFjZV9kYXlzIjoxNCwidmVyIjozLCJhY2N0IjoiYWNjdF83UTJLOSIsImRvbSI6InR1Y2Jvb2sucHRoYXBwLmNvLmluIiwidGllciI6InBybyIsImVudCI6W3sibSI6ImFjY291bnRpbmciLCJzdCI6ImFjdGl2ZSIsInBsYW4iOiJwcm8iLCJzcmMiOiJtYXJrZXRwbGFjZSIsImV4cCI6MTgyOTM3NjAwMCwiY21wIjpbIioiXSwibGltIjp7ImNvbXBhbmllcyI6MiwidXNlcnMiOjEwfX0seyJtIjoiYmFua2luZyIsInN0IjoidHJpYWwiLCJwbGFuIjoic3RhcnRlciIsInNyYyI6Im1hcmtldHBsYWNlIiwiZXhwIjoxNzk5MDQ5NjAwLCJjbXAiOlsiY185ZjJhIl0sImxpbSI6eyJiYW5rX2Nvbm5lY3Rpb25zIjozfX0seyJtIjoiYXVkaXQtbG9nIiwic3QiOiJhY3RpdmUiLCJwbGFuIjoicHJvIiwic3JjIjoiZ3JhbmRmYXRoZXJlZCIsImV4cCI6bnVsbCwiY21wIjpbIioiXSwibGltIjp7fX1dLCJyZXYiOltdfQ.H85Ccqmll57q5_NwTYYBm0TkTHUnacduo0AteECNYNv2EmI-TVgCOzrlHVYEnvSNmb3akQzaDdCZj2lBRNUiXfnljR1QCWdRIw5bXZkjT2-KqrVGzZMqev8LpT7obpaCTA4u0cgkzNJpY723ff3vZSoBqy0ttBhM4QX59LkgxFTxlP3uVptEQxSHWqC3MwR5s8IEHcrGWGgOQ9tPvqbzO-2EE5tYTE939o_xKKJRMbb0LfxaBtQ6QDlMjfFgrjUToHM-UmovOqkeJv_hesjIVELFOpnF-iOXA51eqGTNtHISxDmBFginvNSsTGNJPAXNci5lMMYYJYhH3n4PY6Ft1PloVnkc8kRl4pETmkwNTSMkN5oqd3Zrxb5iupLq1bGdHquaFafHDbz5Dcye7c8jhjsbgIT47jdGm01k7in-v9kGXM4zMnkBLP7rLQ3WGJ3SX5WW_hwrJg5tmcMwwdU5LWODe6p0ko7qiQ1qGzFX5tGY_A7srpIA-0-GJEPBmLF9
```
Public key for this example (`kid` `tn-2026-12`):
```
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAwJtsmv87PY3IhQfpsgHK
Nctn2flzMyXvUob7ilL62A9rXC4d7itbcKr6Dqhwz9IqBDsuqjsfTEMsumLH/dbp
91wK2K8A+J66L3He2ukV8jeIQt1j+VOsSRcDDEn87SpdVoQce31ccwlUH5hdVwMQ
+9VzgSDuljmNG3wQxRCgA0HSajxdV5RvdJVVGMLX1sEmnBxV4VcH9+hJhuZcjvVy
wKxGly7jnKFGDFYwTgAKWD+lpm/GEAUYN+BOjp4NGFyMacfAFiSlD5TL4zWGSLs7
oCZGVdoPsCtuLwrB9vXWdzOCWiFgS4usBL3uwyybySoJx7wN5Q6HW2FmunsJNH0Z
LytJOYtyHhrgbN9+pDlX0L9sl5JR+mriInaMgOckrtHjbilsOAJVQuwes5WmQqyu
19cQBKsJakhlmituyf55ZK8q6ZxdvtiSXklDgLLqjXjwSjQ7s/ncAo3nWTplhWkw
Bkf2gz+M0CrYTpfiNlAqwGxk4R81AhlCUoNbiZyPOUN3AgMBAAE=
-----END PUBLIC KEY-----
```
Verify (shell): split the token at the last `.`, base64url-decode the signature, then
`openssl dgst -sha256 -verify pub.pem -signature sig.bin <(printf '%s' "$HEADER.$PAYLOAD")` → `Verified OK`.

PHP verifier sketch (platform, no extra libs):
```php
[$h,$p,$s] = explode('.', $jwt);
$hdr = json_decode(b64u($h), true);
$key = config('marketplace.keys')[$hdr['kid']] ?? throw new LicenceException('unknown_kid');
if (($hdr['alg'] ?? null) !== $key['alg']) throw new LicenceException('alg_mismatch');
if (openssl_verify("$h.$p", b64u($s), $key['pem'], OPENSSL_ALGO_SHA256) !== 1) throw new LicenceException('bad_signature');
$c = json_decode(b64u($p), true);   // then check iss, aud, sub, nbf/exp (±300 s), ver >= stored, jti not revoked
```

## 3. Company handles
Platform company ids are integers local to each deployment. The platform derives an **opaque handle** `c_` + first 8 hex of `sha256(installation_id + ":" + company_id)` for use in the token `cmp` list and checkout; the marketplace never learns company names. `"*"` = every company in the installation up to `lim.companies` enabled by the owner.

## 4. Webhooks (payment providers → marketplace, *not* platform)
| Provider | Endpoint | Verification | Events used |
|---|---|---|---|
| Razorpay | `POST /webhooks/razorpay` | `X-Razorpay-Signature` = hex HMAC-SHA256(raw body, webhook secret; live/test secrets differ); dedupe `x-razorpay-event-id` | `payment.captured`, `payment.failed`, `subscription.activated`, `subscription.charged`, `subscription.halted`, `subscription.cancelled`, `subscription.completed` (confirm exact list in Razorpay's event reference), `refund.processed` |
| Stripe | `POST /webhooks/stripe` | `Stripe-Signature` (timestamp + HMAC, 5 min tolerance) | `checkout.session.completed`, `invoice.paid`, `invoice.payment_failed`, `customer.subscription.updated|deleted`, `charge.refunded` |
Handlers: verify → insert into `webhook_events(provider,event_id UNIQUE)` → process in a transaction → update `subscriptions/payments/entitlements`, bump `entitlement_version`, write `entitlement_events` → `200` quickly; failures are retried by the provider; reconcile nightly by listing provider subscriptions.

## 5. Status mapping
`subscription active/charged` → entitlement `active` (`expires_at` = period end + 3 days dunning) · `trialing` → `trial` · `halted/past_due` → `active` until `expires_at` then `grace` (client side) · `cancelled` → `active` until period end then `expired` · refund/chargeback → `revoked` (jti in `rev`) · admin grant → `source=manual|grandfathered`.

## 6. OpenAPI 3.1 (abridged, authoritative field shapes above)

```yaml
openapi: 3.1.0
info: {title: TUC Now Marketplace API, version: 1.0.0}
servers: [{url: https://tucnow.in/api/v1}]
security: [{installToken: []}]
components:
  securitySchemes:
    installToken: {type: http, scheme: bearer}
  parameters:
    InstallationId: {name: X-Installation-Id, in: header, required: true, schema: {type: string, format: uuid}}
    IdempotencyKey: {name: Idempotency-Key, in: header, required: true, schema: {type: string, format: uuid}}
  schemas:
    Error: {type: object, required: [error], properties: {error: {type: object, required: [code, message, status], properties: {code: {type: string}, message: {type: string}, status: {type: integer}, request_id: {type: string}, details: {type: object}}}}}
    Plan: {type: object, required: [code, interval, price], properties: {code: {type: string}, name: {type: string}, interval: {enum: [month, year, once]}, price: {type: object, additionalProperties: {type: integer}}, limits: {type: object}, trial_days: {type: integer}}}
    Module: {type: object, required: [slug, name, latest_version], properties: {slug: {type: string}, name: {type: string}, category: {type: string}, short_description: {type: string}, long_description: {type: string}, highlights: {type: array, items: {type: string}}, cover: {type: string, format: uri}, screenshots: {type: array, items: {type: string, format: uri}}, latest_version: {type: string}, requires_platform: {type: string}, depends_on: {type: array, items: {type: string}}, plans: {type: array, items: {$ref: '#/components/schemas/Plan'}}, bundles: {type: array, items: {type: string}}, links: {type: object}}}
    Entitlement: {type: object, required: [module, status], properties: {module: {type: string}, status: {enum: [active, trial, suspended, expired, revoked]}, plan: {type: string}, source: {enum: [marketplace, grandfathered, manual]}, expires_at: {type: [string, 'null'], format: date-time}, companies: {type: array, items: {type: string}}, limits: {type: object}}}
    EntitlementResponse: {type: object, required: [token, expires_at, refresh_after, entitlement_version], properties: {token: {type: string, description: Compact JWS RS256}, expires_at: {type: string, format: date-time}, refresh_after: {type: string, format: date-time}, entitlement_version: {type: integer}, entitlements: {type: array, items: {$ref: '#/components/schemas/Entitlement'}}, revocations: {type: array, items: {type: object}}, messages: {type: array, items: {type: object}}}}
paths:
  /ping: {get: {operationId: ping, responses: {'200': {description: ok}, '401': {description: invalid_token, content: {application/json: {schema: {$ref: '#/components/schemas/Error'}}}}}}}
  /installations/register:
    post:
      operationId: registerInstallation
      parameters: [{$ref: '#/components/parameters/IdempotencyKey'}]
      requestBody: {required: true, content: {application/json: {schema: {type: object, required: [installation_id, domain, platform_version], properties: {installation_id: {type: string, format: uuid}, domain: {type: string}, platform_version: {type: string}, php_version: {type: string}, company_count: {type: integer}, modules_bundled: {type: array, items: {type: object, properties: {slug: {type: string}, version: {type: string}}}}, environment: {type: string}}}}}}
      responses: {'200': {description: registered}, '201': {description: created}, '409': {description: domain_mismatch}}
  /installations/heartbeat: {post: {operationId: heartbeat, responses: {'204': {description: ok}}}}
  /modules: {get: {operationId: listModules, parameters: [{name: platform, in: query, schema: {type: string}}, {name: q, in: query, schema: {type: string}}], responses: {'200': {description: catalogue, content: {application/json: {schema: {type: object, properties: {data: {type: array, items: {$ref: '#/components/schemas/Module'}}, meta: {type: object}}}}}}, '304': {description: not modified}}}}
  /modules/{slug}: {get: {operationId: getModule, parameters: [{name: slug, in: path, required: true, schema: {type: string}}], responses: {'200': {description: module}, '404': {description: not found}}}}
  /entitlements: {get: {operationId: getEntitlements, parameters: [{name: installation_id, in: query, schema: {type: string}}, {name: since_version, in: query, schema: {type: integer}}, {name: companies, in: query, schema: {type: string}}], responses: {'200': {description: licence, content: {application/json: {schema: {$ref: '#/components/schemas/EntitlementResponse'}}}}, '304': {description: unchanged}, '403': {description: installation_revoked}}}}
  /entitlements/revocations: {get: {operationId: revocations, parameters: [{name: since, in: query, schema: {type: string, format: date-time}}], responses: {'200': {description: list}}}}
  /checkout: {post: {operationId: createCheckout, parameters: [{$ref: '#/components/parameters/IdempotencyKey'}], responses: {'201': {description: checkout url}}}}
  /checkout/{id}: {get: {operationId: getCheckout, parameters: [{name: id, in: path, required: true, schema: {type: string}}], responses: {'200': {description: status}}}}
  /subscriptions: {get: {operationId: listSubscriptions, responses: {'200': {description: list}}}}
  /subscriptions/{id}/portal: {post: {operationId: subscriptionPortal, parameters: [{name: id, in: path, required: true, schema: {type: string}}], responses: {'200': {description: portal url}}}}
  /service-tokens: {post: {operationId: serviceToken, responses: {'200': {description: short-lived JWT}, '402': {description: module_not_licensed}}}}
  /usage: {post: {operationId: reportUsage, responses: {'202': {description: accepted}}}}
```

## 7. Platform → user-facing flows (for MOD-5)
1. *Connect*: paste install token → `POST /installations/register` → `GET /entitlements` → modules page shows owned/trial/locked.
2. *Buy*: "Buy" → `POST /checkout` → new tab → pay → return URL → platform `GET /entitlements?refresh=1` → status chips update.
3. *Enable per company*: toggle → local row (`module_company_settings`) within `limits.companies`; migrations already applied by deploy.
4. *Expiry*: banner during grace (shows `grace_until`), read-only after; "Renew" → `POST /checkout`.
5. *Disconnect*: remove token → modules fall back to grandfathered/free set only.
