# 15. Public API and outbound webhooks (module `public-api`)

Status: **CODE-DONE, not deployed, not run against Postgres.** Built on branch `worktree-agent-a2d418f6dfaecbdc1`
(from `integration/fix-wave-2`). Implements feature-matrix gap #8 (08) and the API / outbox decisions in 09 and 10.
Contract: `docs/api/openapi.yaml` (OpenAPI 3.0.3, hand written, contract-tested).

## Master plan status (fold into `00-enterprise-platform-master-plan.md`, which is untracked in the main checkout)

| ID | Status | What is in the repo | What is still needed |
|---|---|---|---|
| Public API + webhooks (P3 "public API with keys + signed webhooks") | CODE-DONE (not deployed) | `Modules/PublicApi/*`, `docs/api/openapi.yaml`, 70 sqlite tests (`tests/Feature/PublicApi`), SchedulerRunner task `webhook_deliveries` | Run the new migration on the Neon test branch, then prod (backup first, unpooled host); external scheduler hitting `/internal/cron/run` every minute; run the suite against Postgres; invoice/estimate/payment writes, OAuth2, IP allow-list, management UI (all OPEN); invoice/estimate/payment writes now exist (section 3) |

## 1. What it is

A licensed module (`Modules/PublicApi/module.json`, slug `public-api`, `on_disable: hidden`). Every route sits behind
`module:public-api`; the webhook observers and the outbox drain re-check `ModuleGate::allows('public-api', $company)`.
Companies 1 and 2 are grandfathered like every other module. Nothing here paywalls data customers already own: the app's
own `/api/v1` is untouched.

| Surface | Auth | Path |
|---|---|---|
| Public REST API | API key (`Authorization: Bearer tbk_...`) | `/api/public/v1/*` |
| Key + webhook management | Sanctum session/token, **company owner only** | `/api/v1/public-api/*` |

There is **no management UI** in this change (API-only). The endpoints below are what a Settings page would call.
Estimated effort for the page: small (two tables and two forms), but it needs i18n in all locales (CLAUDE.md), so it was left out.

## 2. API keys

* Token: `tbk_<8 char prefix>_<40 char secret>`, 62^48 space, from `random_int`.
* Stored: `public_api_keys.key_hash = sha256(token)` and the prefix (lookup handle, unique). The token is returned **once**
  by `POST /api/v1/public-api/keys` and never again. A fast hash is correct here because the secret is high entropy.
  Comparison is `hash_equals`.
* Per key: `scopes`, `rate_limit_per_minute` (10..6000, default 120), `expires_at`, `revoked_at` (soft revoke, row kept),
  `last_used_at` / `last_used_ip` (written at most once a minute per key), `created_by`.
* Scopes (writes never imply reads): `customers:read|write`, `items:read|write`, `expenses:read|write`,
  `invoices:read|write`, `estimates:read|write`, `payments:read|write`.
* The request is pinned to the key's company: the middleware sets the `company` header, the acting user is the key's
  creator (company owner as fallback) so `creator_id` fields and the audit log are filled, and every query has
  `company_id = key.company_id`. A record id of another tenant is a plain 404.
* Max 25 non-revoked keys per company.

Management: `GET/POST /api/v1/public-api/keys`, `DELETE /api/v1/public-api/keys/{id}` (revoke).

## 3. REST API v1

Read: `customers, items, invoices (+items), estimates (+items), payments, expenses` as `GET /{resource}` and `GET /{resource}/{id}`.
Write (re-using the app's own FormRequests and model methods, so validation, observers and audit behave exactly like the app):
`POST/PUT customers`, `POST/PUT items`, `POST/PUT expenses`, `POST/PUT invoices`, `POST/PUT estimates`, `POST/PUT payments`.

**Document writes (invoices, estimates, payments), scopes `invoices:write` / `estimates:write` / `payments:write`.** They run
through the same `InvoicesRequest` / `EstimatesRequest` / `PaymentRequest` and `Invoice::createInvoice`, `updateInvoice`,
`Estimate::createEstimate`, `Payment::createPayment` (payment application + customer advances) as the admin app, so
numbering (INV-/BOS- per customer document type, shared sequence), Bill of Supply no-tax, place of supply, period locks, ledger
posting observers, audit log and webhooks are unchanged. Rules specific to the public API:

* `POST` requires an `Idempotency-Key` (422 `idempotency_key_required`); a retry replays the first answer, so no second document
  or number is created. `PUT` accepts one optionally.
* The tenant is always the key's company (body `company_id` is ignored; `customer_id`, `invoice_id` of another company fail
  the same company-scoped `exists` rules with 422; `PUT` of another company's document is 404).
* `invoice_number` / `estimate_number` / `payment_number` may be omitted: the app's own formatter assigns the next number
  for that customer; on `PUT` an omitted number keeps the existing one (numbers never change on edit).
* The client cannot set status/paid status/creator and cannot trigger e-mail (`invoiceSend`, `estimateSend` are dropped); documents are
  created as drafts. Line items default to no discount/tax. Totals are still client-computed (as in the app), so a client
  is trusted for its own company's figures; a server-side totals engine remains a possible hardening.
* Accounting rule failures (period lock, advance already applied) answer 409 `accounting_rule`; an invoice edit the model
  refuses (customer change after payment, total below paid amount) answers 409 with the model's reason as the code.
* No PDF is generated on write (the admin app queues one); it is created on first download.

* Money: integer minor units (x100). Dates ISO-8601 (`date` fields `Y-m-d`). Only whitelisted fields are serialised
  (`Modules/PublicApi/Support/Serializer.php`); the OpenAPI test fails if a field is added without being documented.
* **Cursor pagination**: `?limit=1..100` (default 25), `?cursor=` (opaque, from `next_cursor`), ordered by id ascending.
  Response `{ "data": [...], "has_more": bool, "next_cursor": string|null }`. Small equality filters per resource
  (see the spec).
* **Idempotency-Key** on POST/PUT: same engine and table as the app's (`idempotency_keys`) but scoped by API key.
  Completed 2xx answers replay for 24 h with `Idempotent-Replayed: true`; same key + different body = 422
  `idempotency_key_reused`; concurrent duplicate = 409 `idempotency_in_progress`. If the table is missing the middleware
  is inert (never blocks a write).
* **Rate limit**: per key, fixed 60 s window, headers `X-RateLimit-Limit`, `X-RateLimit-Remaining`, 429 + `Retry-After`.
  Plus an IP throttle (300/min) in front of auth. The counter lives in the Laravel cache store, so it is only as global as
  that store (see "Unverified").
* **Error envelope** (everything under `/api/public/*`, including 404s and licence errors):

```json
{ "error": { "code": "validation_failed", "message": "The request is invalid.", "details": { "email": ["..."] }, "request_id": "req_ab12..." } }
```

Codes: `invalid_api_key`, `api_key_revoked`, `api_key_expired`, `insufficient_scope`, `not_found`, `validation_failed`,
`invalid_cursor`, `invalid_limit`, `invalid_idempotency_key`, `idempotency_key_reused`, `idempotency_in_progress`,
`currency_locked`, `rate_limited`, `module_not_licensed` / `module_disabled` / `module_read_only`, `method_not_allowed`,
`internal_error`. `X-Request-Id` is on every response.

Versioning: URL (`/v1`), additive changes only; a breaking change needs `/v2` and a `Sunset` header on `/v1`.

## 4. Outbound webhooks

Registry per company (`public_api_webhook_endpoints`): `url`, `events` (list or `["*"]`), `status` (`active|disabled`),
encrypted secret. The signing secret `whsec_...` is generated server side, stored with `Crypt::encryptString` (APP_KEY),
returned **once** on create/rotate. Max 10 endpoints per company.

Events (`GET /api/v1/public-api/webhooks/events`): `customer.created`, `customer.updated`, `invoice.created`,
`invoice.updated`, `invoice.paid`, `invoice.deleted`, `estimate.created`, `payment.received`, `expense.created`
(+ `ping` from "send test event"). They are emitted by model observers, so changes made through the app, the public API,
imports or recurring generation all fire them.

### Outbox
`WebhookDispatcher::emit()` runs inside the business transaction (so a rolled-back invoice never produces an event) and
inserts one `pending` row per subscribed endpoint into `public_api_webhook_deliveries`. It never throws, checks the licence
and the table's existence first, and coalesces `*.updated` while an unsent event for the same resource exists.
**The payload is rendered at send time from the current state of the resource** (so `invoice.created` fired before the
line items were written still carries them); deleted resources use a small snapshot.

### Delivery
`SchedulerRunner` has a new task `webhook_deliveries` (between `usage_flush` and `housekeeping`), so the existing
`GET|POST /internal/cron/run` trigger drains the outbox. Rows are claimed with a compare-and-swap lease (`locked_until`),
each attempt is logged in `public_api_webhook_attempts`, the per-run budget is respected, and old rows
(30 days) are pruned.

* Success = any 2xx. Redirects are **not** followed. Timeout 10 s (connect 4 s). Response bodies are not stored.
* Backoff after failed attempt n: 1 m, 5 m, 30 m, 2 h, 6 h, 12 h, 24 h; after 8 attempts the delivery is `dead`
  (can be replayed). An endpoint with 25 consecutive failed attempts is switched to `disabled`.
* A licence lapse defers (does not consume attempts).
* Replay: `POST /api/v1/public-api/webhooks/deliveries/{id}/replay` creates a new delivery with the **same event id**,
  so receivers can de-duplicate on `id` / `TUCBook-Event-Id`.
* Payload cap `PUBLIC_API_WEBHOOK_MAX_BYTES` (default 65536): larger events are sent as
  `{"data":{"object":{"id":N,"truncated":true}},"truncated":true}`; fetch the object through the API.

### Request format
```
POST <endpoint url>
Content-Type: application/json
User-Agent: TUCBook-Webhooks/1
TUCBook-Event: invoice.paid
TUCBook-Event-Id: evt_5f0c...            (stable across retries and replays)
TUCBook-Delivery: 1234                   (delivery row id)
TUCBook-Signature: t=1798372800,v1=<hex hmac-sha256>

{"id":"evt_5f0c...","object":"event","api_version":"v1","type":"invoice.paid","created":"2026-12-27T10:00:00+00:00","data":{"object":{...}}}
```
Verify: `hmac_sha256(secret, t + "." + rawBody)` equals `v1` (constant-time compare) and reject if `|now - t|` is more than
5 minutes (replay protection). PHP: `hash_equals(hash_hmac('sha256', $t.'.'.$raw, $secret), $v1)`.
Node: `crypto.timingSafeEqual(Buffer.from(crypto.createHmac('sha256', secret).update(t+'.'+raw).digest('hex')), Buffer.from(v1))`.

### SSRF protection (`Support/Ssrf.php`)
Checked at registration **and** immediately before every delivery:
https only in production (http/https elsewhere), ports 443/8443 only in production, no credentials in the URL, no
`localhost` / single-label / `.local` / `.internal` / `.localdomain` / `.lan` hosts, and **every** resolved A/AAAA address
must be globally routable (blocks 0/8, 10/8, 100.64/10, 127/8, 169.254/16 incl. cloud metadata, 172.16/12, 192.0.0/24,
192.168/16, 198.18/15, documentation ranges, multicast, 240/4; for IPv6 only 2000::/3 minus 2001:db8::/32, 2002::/16,
2001::/32, so `::1`, `::ffff:x`, NAT64, ULA and link-local are refused). **DNS rebinding**: the delivery connects to the
exact IP it validated (`CURLOPT_RESOLVE` pin), so a name that flips between check and connect cannot reach an internal
address; a blocked target marks the delivery `dead` with `blocked:<reason>`.

Management: `GET/POST /webhooks/endpoints`, `PUT/DELETE /webhooks/endpoints/{id}`, `POST .../{id}/rotate-secret`,
`POST .../{id}/test`, `GET /webhooks/deliveries?endpoint_id=&status=&event_type=`, `POST /webhooks/deliveries/{id}/replay`,
`GET /webhooks/events` (all under `/api/v1/public-api`).

## 5. Data model

Migration `Modules/PublicApi/Database/Migrations/2026_12_27_000000_create_public_api_tables.php`, **additive only** (four new
tables: `public_api_keys`, `public_api_webhook_endpoints`, `public_api_webhook_deliveries`, `public_api_webhook_attempts`).
Rollout: backup (CLAUDE.md), unpooled host, run on the Neon test branch first. The observers check that the tables exist and
swallow errors, so deploying the code before the migration cannot break an invoice save (it just emits nothing).

## 6. Operations

* **Trigger**: webhooks are only as timely as the scheduler. Vercel Hobby cron is daily, so point an external pinger at
  `/internal/cron/run` (CRON_SECRET) every minute. Without it, deliveries wait for the next trigger.
* Env: `PUBLIC_API_WEBHOOK_MAX_BYTES`, `PUBLIC_API_WEBHOOK_DISABLE_AFTER`, `PUBLIC_API_WEBHOOK_MAX_ATTEMPTS`
  (defaults in `Modules/PublicApi/config.php`, which also holds the retry schedule and limits).
* Request bodies to the API are subject to the Vercel ~64 KB edge limit like everything else; responses stay far below 4.5 MB
  because lists are capped at 100 rows.
* Only handler change outside the module: `app/Exceptions/Handler.php` renders the envelope for `api/public/*`.

## 7. Tests (sqlite `:memory:` only; never a real database)

`tests/Feature/PublicApi/` (70 tests): `PublicApiV1Test` (auth, revoked/expired, scopes, rate limit, tenant isolation, cursor
walk, create/update, idempotency incl. cross-tenant, licence, JSON 404), `WebhooksTest` (key + endpoint management, owner-only,
secret encryption/shown once, SSRF matrix incl. IPv6 and production rules, emission scoping, coalescing, signature check,
exponential backoff to dead, transport error, endpoint auto-disable, DNS rebind block, payload cap, replay, tenant-scoped
replay/ping, SchedulerRunner integration), `OpenApiContractTest` (documented routes exist with matching scopes; every routed
public path is documented; real success and error responses validate against the schemas with no undocumented fields).
`tests/Support/PublicApiTestCase.php` runs the migrations tolerantly because four Postgres-only migrations (ledger/audit
triggers, a `NOW()` seed) cannot run on sqlite. `tests/Support/MiniYaml.php` reads the spec (no yaml library on this stack).

## 8. Not done / unverified

* Not run on Postgres (the suite is sqlite). Case-insensitive search (`like_op()`) is not used because filters are exact matches.
* Rate-limit counters use the default cache store; if production uses a per-instance store (file/array) the limit is per
  instance, not global. Verify `CACHE_DRIVER` before relying on it.
* `CURLOPT_RESOLVE` pinning is exercised only through `Http::fake` (no real network in tests); verify one real delivery
  on the test deployment.
* No OAuth2, no IP allow-list (09 suggested both), scopes are not mapped to Bouncer abilities, no management UI,
  no per-endpoint secret overlap during rotation (old secret dies immediately).
* The OpenAPI file is hand written and kept honest by the contract test; it is not generated from code.
* `vendor/` in this worktree is a symlink farm; full-suite and Pest runs were not repeated here.
