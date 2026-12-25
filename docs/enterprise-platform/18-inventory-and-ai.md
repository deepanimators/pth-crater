# 18 - Inventory module and AI assistant module

Status 2026-12-27, branch `worktree-agent-af1d9fcc17badf8da` (not deployed, not merged). Two licence-gated modules, API only
(no web UI yet, see "Not done"). Both ship `module.json`, a provider, migrations (new tables only) and routes under
`api/v1/inventory/*` and `api/v1/ai/*` guarded by `->middleware('module:<slug>')`.

Master plan status: item "inventory + COGS posting" (roadmap step 5) and "AI assistant" are implemented at API level by this
branch. `docs/enterprise-platform/00-enterprise-platform-master-plan.md` does not exist in this branch's base, so it was
NOT edited: when merging, mark both items "API done, UI + owner actions open" and link this file.

---

## 1. Inventory (`Modules/Inventory`, slug `inventory`, depends on `accounting`)

### Model
| Table | Purpose |
|---|---|
| `inventory_warehouses` | warehouses per company (one default; "Main" is auto-created on first need) |
| `inventory_items` | stock-tracking switch for an existing `items` row: sku, track_batches, track_serials, reorder_level/qty, last_unit_cost. **HSN/SAC and GST rate stay on `items`** (`hsn_sac`, `gst_rate`); the API reads and writes `hsn_sac` through the stock item |
| `inventory_balances` | qty + value per (item, warehouse); the row that is locked `FOR UPDATE` |
| `inventory_layers` / `inventory_layer_uses` | receipt cost layers (FIFO order, batch, age) and what each issue consumed (exact reversal) |
| `inventory_movements` | append-only ledger: receipt, issue, adjustment, transfer_out/in, reversal; signed qty and value, running balance, source (invoice / bill / manual) |
| `inventory_batches`, `inventory_serials` | optional batch (expiry, FEFO issue) and serial tracking |

Money is bigint minor units, quantities `decimal(18,4)` handled as integers of 1/10000 in PHP. Every query carries `company_id`.

### Valuation (company setting `inventory_valuation_method`)
* `WEIGHTED_AVG` (default): per item and warehouse, issue cost = balance value x qty / balance qty; issuing the whole balance
  takes the whole value (no rounding residue).
* `FIFO`: issues consume layers oldest first (batch-tracked items: earliest expiry first); transfers keep each layer's received date.
* Layers exist in both modes so batches, ageing and reversals behave the same.
* Negative stock (`inventory_negative_stock`): `block` (default, 422 "Insufficient stock for X") or `allow` (shortfall costed at the item's last receipt cost; later stock first covers the negative quantity). Known simplification: no true-up of the shortfall cost.

### Ledger posting (existing `LedgerService::replaceForSource`, one entry per source, idempotent)
Account **codes** come from company settings: `inventory_asset_account` (default 1400, created on demand), `inventory_cogs_account` (5100), `inventory_grni_account` (2150, created on demand), `inventory_adjustment_account` (5100).

| Event | Entry |
|---|---|
| Invoice not DRAFT, stock-tracked lines | Dr COGS / Cr Inventory (valuation cost), from the default warehouse |
| Bill not DRAFT, stock-tracked lines | Dr Inventory / Cr the expense account the bill debited (reclassification, bill discount spread by line) |
| Manual receipt (no bill) | Dr Inventory / Cr GRNI |
| Adjustment | Dr/Cr Inventory against the adjustment account |
| Transfer | none (same asset account) |
| DRAFT / deleted document | its movements are reversed, entry removed |

Hooks (`InventoryServiceProvider`) note changed invoices/bills; `InventoryQueue` syncs them after the request and only when
`ModuleGate::allows('inventory', company, true)` and `inventory_auto_post` is not `NO`. A sync that cannot post (insufficient
stock under `block`, locked period) changes nothing, writes an audit event `InventoryDocumentSync` and the document save is never
failed; fix the cause and call `POST /inventory/documents/resync {type,id}`.

Period lock: every movement, reversal and ledger entry checks `accounting_lock_date` (company setting; same key as
`docs/general-ledger/08`), old and new date for reversals: "Period is locked until DD/MM/YYYY".

Concurrency: one DB transaction per operation with deadlock retry (3), balance row `lockForUpdate` (transfers lock source then destination); sqlite ignores the lock (tests only). **Not load-tested on Postgres.**

### API (`/api/v1/inventory`, writes need owner or ability `manage inventory`)
`GET/POST/PUT warehouses`, `GET/POST/PUT items`, `GET movements`, `POST movements/{receipt|issue|adjustment|transfer}`, `POST movements/{id}/reverse`,
`GET reports/{ledger|valuation|ageing|reorder}`, `GET/PUT settings`, `POST documents/resync`. Validation errors 422, business-rule errors 422 `{message}`.

### Limits and known gaps
* Credit notes / sales returns do not restock yet. Bill-linked receipts do not create GRNI (they reclassify the bill's expense); matching a bill to an earlier GRNI receipt is a manual journal.
* Invoice lines use the default warehouse (invoice items have no warehouse column). Serial items auto-pick oldest in-stock serials.
* Landed cost, stock take workflow, kits/BOM, multi-currency valuation: not built.
* Reversing a receipt whose stock was already used is refused (post an adjustment).

---

## 2. AI assistant (`Modules/AiAssistant`, slug `ai-assistant`)

Implements ADR-001..012 (`docs/ai-enterprise/02-adr-ai-platform.md`) for the first release: read-only copilot, proposals for writes, extraction interface.

| ADR | Where |
|---|---|
| 001 human confirms | `ProposalService` + `ai_proposals`; the only write tool (`propose_bill_draft`) creates a *pending proposal*; `POST /ai/proposals/{id}/confirm` by a signed-in user runs `CreateBillDraftExecutor` (a DRAFT bill through `BillService`, never received/posted; notes carry origin + confirming user) |
| 004 tool layer | `Services/Tools/*`: `search_invoices`, `search_customers`, `explain_ledger_balance`, `get_tax_context`, `propose_bill_draft`. Model supplies arguments only; company/user come from the request; every query scoped by `company_id`; no SQL tool; row caps |
| 005 deterministic numbers | tools return minor-unit integers + formatted strings; the system prompt forbids model arithmetic; extraction arithmetic is re-checked in PHP. **Not done:** post-check that narrative numbers appear in tool output |
| 006 provider abstraction | `AiProvider` interface; `GatewayProvider` (OpenAI-compatible `{base}/chat/completions`, bearer key, optional `providerOptions`), `FakeProvider`, `UnconfiguredProvider` (default, fails closed). Models in `config/ai.php`, none hard-coded |
| 008 hostile data | tool results and extracted text are wrapped in `<untrusted_data>` blocks that cannot be closed from inside, scanned for instruction patterns; a hit **withholds write tools server-side** for the rest of the turn; client history accepts only `user`/`assistant` roles; extraction runs with no tools |
| 009 consent, budget, ledger | `ai_settings` (off by default, versioned notice consent by owner, company kill-switch, monthly token limit), `ai_usage` ledger, global `AI_KILL_SWITCH`; 80 % warning, 100 % stop (429), estimate-before-call |
| 012 keys on server | clients only call `/api/v1/ai/*` |
| 003 async/R2 | bill extraction takes an R2 key under `ai-uploads/{company_id}/` (no file bytes through the 64 KB API limit). No `ai_jobs` queue yet (synchronous call) |

PII redaction before anything is sent: GSTIN, PAN, Aadhaar, IFSC, e-mail, phone, Luhn-valid card numbers, labelled bank account numbers; placeholders are restored in the answer and in echoed tool arguments. Names, amounts and invoice numbers are not redacted (needed to answer).

Audit (via `AuditService`, tamper-evident chain; sink interface `AuditSink` for tests): `AiRequest` (created: hash of the question, length, redaction counts; updated: tokens, rounds, tools, proposals; status_changed: blocked by budget/kill-switch/disabled/provider down, injection suspected), `AiToolCall` (tool, status, redacted argument summary, proposal id), `AiProposal` (created, confirmed/rejected/failed/expired), `AiExtraction`, `AiSettings`. Raw prompts and answers are never stored.

### Endpoints (`/api/v1/ai`; use = owner or ability `use ai assistant`; settings = owner only)
`GET/PUT settings`, `GET usage`, `POST chat {message, history[]}` (throttle 30/min), `POST extract-bill {file_key, mime}` (throttle 20/min, returns `{draft, validation, proposal_id, vendor_match}`), `GET proposals`, `POST proposals/{id}/confirm|reject`.
Errors: 402 module not licensed, 403 `ai_disabled` (reason not_enabled / kill_switch / kill_switch_global), 429 `ai_budget_exceeded`, 503 `ai_unavailable`, 422 others.

### Environment (all optional; with none of them AI cannot run)
`AI_PROVIDER=gateway|fake|none`, `AI_GATEWAY_URL` (https), `AI_GATEWAY_API_KEY`, `AI_MODEL_CHAT`, `AI_GATEWAY_PROVIDER_OPTIONS` (JSON), `AI_GATEWAY_TIMEOUT`, `AI_OCR_PROVIDER=fake|none`, `AI_KILL_SWITCH`.

### OWNER ACTIONS (cannot be done by code)
1. **Provider key.** Create the AI Gateway (or other OpenAI-compatible) key and set `AI_GATEWAY_URL`, `AI_GATEWAY_API_KEY`, `AI_MODEL_CHAT` and `AI_PROVIDER=gateway` in Vercel env (new deployment needed). Never in the repo, never in the client.
2. **Residency routing.** Decide where prompts may be processed (DPDP notice). Put the routing in `AI_GATEWAY_PROVIDER_OPTIONS` as the gateway expects (for Vercel AI Gateway the documented key is `providerOptions.gateway` with `only` / `order`; **verify against the current gateway docs and test that traffic really stays in the chosen region before enabling for customers**; this repo cannot verify it).
3. **Consent notice.** Have counsel approve the plain-language notice (data sent, purpose, sub-processor, region, retention) and bump `ai.notice_version` when it changes; owners must accept the current version to enable AI (consent user + time are stored).
4. **Licence/commerce.** Activate SKU `tb-ai-assistant` (meter `ai_tokens`) and `tb-inventory` in the marketplace; companies 1 and 2 are grandfathered.
5. **OCR provider.** Only `fake` and "none" exist. Choose a vision/OCR provider and implement `OcrProvider`; then R2 presigned upload under `ai-uploads/{company_id}/`.
6. **Run migrations** (unpooled host, after a backup per CLAUDE.md) for both modules; they create new tables only.
7. Set sensible per-company token limits (default 200 000 tokens/month) and verify the price table for metering (ADR-005 says prices live in config; no price table is wired yet, only tokens are metered).

### Not done / unverified
* No chat panel or inventory UI: the web build is a committed Vite artifact that must be rebuilt with the pinned toolchain; out of scope for this change. Locale files untouched, `scripts/i18n-check.py` passes (no UI strings added). API messages are English.
* `GatewayProvider` was tested only against `Http::fake`; no real gateway call was made. Streaming, prompt caching, retries/circuit breaker, `ai_jobs` queue and pgvector are not built.
* `CreateBillDraftExecutor` (real `BillService`) is covered only through a recording stand-in in unit tests, not end to end on Postgres.
* The tamper-evident audit writer is Postgres-only; unit tests assert audit calls through an in-memory sink. Verify rows on the Neon TEST branch.
* The Bouncer abilities `manage inventory` / `use ai assistant` are declared in the manifests; granting them to roles is not wired, so today only owners can use the APIs.
* Tests in the main checkout that this branch does not contain (`tests/Feature/Modules/AuditLogTest.php` skipped `test_BUG_NOT_IMPLEMENTED_ai_actions_are_audited`, `ModuleLicenceSecretsTest` "AI has no routes" and its five-slug registry check) must be updated when merged; the new test `Tests\Unit\Ai\AssistantTest::test_ai_actions_audit` is the replacement for the skipped one.

## 3. Tests

sqlite `:memory:` only, no network, no real model:
`php vendor/bin/pest`-free runner used here: `php vendor/phpunit/phpunit/phpunit tests/Unit/Inventory tests/Unit/Ai tests/Unit/Modules`.
* `tests/Unit/Inventory` (16 tests): valuation WA/FIFO, negative stock, transfer, adjustment, reversal, period lock, batches/serials, reports, tenant isolation, invoice/bill sync, GRNI, HTTP gate/ability/validation.
* `tests/Unit/Ai` (22 tests): redaction, guardrails, tenant-scoped tools, consent/kill-switch/budget, injection withholding, proposals, extraction, gateway client (Http faked), HTTP surface, `test_ai_actions_audit`.
* The real `LedgerService` numbering is Postgres-only SQL, so tests bind a recording ledger with the same balance rule; run the module against the Neon TEST branch before release.
