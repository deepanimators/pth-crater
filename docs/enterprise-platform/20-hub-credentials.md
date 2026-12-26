# 20 - Hub-managed third-party credentials

Goal: TUC Book should not need to hold vendor secrets (LLM, GSP, Plaid). The TUC Now marketplace hub holds them and hands
the installation a short-lived **service token** (`POST /service-tokens`, aud `svc:<module>`, <= 5 min) that is only valid
against the hub's own proxies.

## Design (Book side, implemented)

- `MarketplaceClient::serviceToken($module, $companyHandle, $scope, $ttl)` - signed request through the existing path.
  `company` is the hub handle (`c_xxxxxxxx`, `EntitlementService::companyHandle`), never the numeric id.
- `Crater\Support\Modules\HubCredentialClient::token($module, $companyId, $scope): ?string`
  - cached encrypted (`Crypt`) until `expires_at - 30 s`, key per company + module + scope;
  - returns `null` (never throws) when disabled, not registered, unlicensed (402 `module_not_licensed`, negative cache >= 5 min)
    or the hub is down/5xx (negative cache 60 s); callers fall back;
  - the token is never logged, never put in a response; proxy URLs must be https (http only in local/testing);
  - each fresh fetch is spooled as a `credential_token` usage event via `UsageReporter`.
- Resolution order: **hub -> per-company row -> env**.

| Consumer | Hub module / scope | Hub path | Fallback |
|---|---|---|---|
| `Modules/AiAssistant/.../GatewayProvider` | `ai-assistant` / `chat` | `{MARKETPLACE_PROXY_AI_URL}/chat/completions`, Bearer service token | `AI_GATEWAY_URL` + `AI_GATEWAY_API_KEY` |
| `Modules/GstCompliance/Gsp` (`GspGateway`, `HubGsp`) | `e-invoicing` / `irn, eway` | `POST {MARKETPLACE_PROXY_GSP_URL}/{operation}` (+ `Idempotency-Key`) | per-company `gst_gsp_credentials` row |
| `app/Services/Accounting/PlaidClient` | `banking` / `bank_feed` | `{MARKETPLACE_PROXY_PLAID_URL}/transactions/sync` etc., no client_id/secret | `PLAID_CLIENT_ID` + `PLAID_SECRET` |

Razorpay stays per-company: those are the customer's own merchant keys, not TUC Now's, so the hub never holds them.

### Env flags (all default off, production behaviour unchanged)

- `MARKETPLACE_CREDENTIALS_ENABLED=true` master switch (`config/marketplace.php` -> `credentials`).
- `MARKETPLACE_PROXY_AI_URL`, `MARKETPLACE_PROXY_GSP_URL`, `MARKETPLACE_PROXY_PLAID_URL` (https).
- `MARKETPLACE_CREDENTIALS_TOKEN_TTL` (default 120, clamped 30..300), `MARKETPLACE_CREDENTIALS_NEGATIVE_TTL` (default 60).

### UI exposure

Backend only, booleans: GST `CredentialStore::describe()` rows carry `managed_by_tuc_now`; the bank-accounts summary carries
`plaid_managed_by_tuc_now`. No frontend strings were added (the flags are available for a later "Managed by TUC Now" badge,
which will need all locales). Tokens and secrets never reach the frontend.

## What the hub still has to build

1. **Secrets vault** for vendor keys (LLM, GSP, Plaid), per installation/company mapping, rotation, audit.
2. **Proxies** that accept a `svc+jwt` (verify aud/scope/company, `introspect`/revocation) and call the vendor:
   LLM chat (OpenAI-compatible), GSP relay (`/generate-irn`, `/get-irn`, `/cancel-irn`, `/generate-ewb`, `/update-ewb-vehicle`,
   `/extend-ewb`, `/cancel-ewb`, `/get-ewb`, `/gstr2b`, `/ims-actions`; normalised results as in `GspClient`; errors as
   `{error:{code,message}}` with 401/404/409/422/429/5xx mapped by `HubGsp`), and a Plaid-shaped proxy. Plaid webhooks must be
   re-signed/forwarded by the hub.
3. **Email/SMS relay** (SES/SMS keys held by the hub) - not wired on the Book side yet.
4. **Scheduler trigger** (Vercel has no cron/queue workers): a hub-driven call into Book's internal endpoints.
5. **Credit balance**: enforce `limits` (e.g. `ai_credits_remaining`) in the proxies and surface it back via the token response.
