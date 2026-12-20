# Architecture decision records — AI in TUC Book

Format: context → decision → alternatives → consequences. Status values: Proposed / Accepted / Superseded. All are **Proposed** until the owner signs off. Companion document: `02-ai-architecture-and-use-cases.md`.

---

## ADR-001 — AI is assistive: it drafts, a human (or an explicit owner rule) confirms

**Context.** The product is books of account. Errors are silent, compound, and surface at tax time. Peers (QuickBooks, Xero, Zoho) ship AI that suggests and routes to approval.
**Decision.** No AI path may post a journal entry, send an email, merge or delete a record, or change a price without a recorded human confirmation. The only exception is an owner-enabled, per-rule auto-confirm (default off, amount-capped, logged). AI-created objects carry origin and reviewer.
**Alternatives.** Fully autonomous bookkeeping (rejected: unacceptable error cost); suggestions with no tracking (rejected: no audit trail).
**Consequences.** Slightly more clicks; strong audit story; acceptance-rate metric becomes our quality signal.

## ADR-002 — Start with in-process PHP calls plus an async job table; add a Node/AI-SDK service only for streaming tool loops

**Context.** The app runs on Vercel serverless PHP (`vercel-php@0.5.5`), default 300 s function limit, about 1 s cold start, no queue workers (`QUEUE_CONNECTION=sync`). The AI SDK and AI Gateway are Node-first.
**Decision.** Phase 0–1: a provider-neutral `AiGateway` class in `app/Services/Ai/` calling the Messages API over HTTPS, plus an `ai_jobs` table drained by a scheduled endpoint. Phase 2–3: introduce a small TypeScript service (AI SDK + AI Gateway, Workflow/Queues for durable runs) **only** for the chat copilot and MCP server; it must call back into Laravel tools with a per-request signed token so authorisation stays in one place.
**Alternatives.** (a) Node service from day one (rejected: second deploy unit and duplicate auth before we know what we need). (b) PHP only forever (rejected: streaming agent loops are awkward under PHP's runtime). (c) Third-party copilot SaaS (rejected: cannot enforce our tenancy and ability model).
**Consequences.** Fast first release. Two runtimes later; mitigated by keeping tools in Laravel.

## ADR-003 — Async work uses R2 presigned uploads and a database-backed queue drained by a scheduled endpoint

**Context.** Request bodies above about 64 KB are rejected at the edge (403, measured). Documents and statements exceed that. No worker exists.
**Decision.** Files go browser → R2 via a presigned PUT; API calls carry only keys and ids. Jobs live in `ai_jobs` (status machine, idempotency key, attempts) and are processed by an internal endpoint triggered every minute by a Vercel schedule/cron, with a per-run time budget (about 240 s) and safe resumption. Move to Vercel Queues/Workflow if volume or latency demands it.
**Alternatives.** Post base64 through the API (impossible at the limit); Vercel Queues/Workflow immediately (more infrastructure before value is proven); synchronous processing (risks 300 s timeouts and double processing).
**Consequences.** One minute of latency worst case unless the client also pokes the endpoint after upload; idempotent jobs required; cron endpoint must be authenticated by a shared secret.

## ADR-004 — A server-side tool layer is the only way a model touches data

**Context.** "Ask your books" and drafting need data access; our authorisation is Bouncer abilities plus `company_id` scoping.
**Decision.** Each capability is a PHP tool class with a JSON schema, an ability, and company-scoped queries. The model supplies arguments only; user, company and abilities come from the authenticated request. There is **no SQL tool** and no raw-table access. Tools return minor-unit integers plus formatted strings and are row-capped. Tool calls are logged (arguments summary, row count) to `ai_audit_log`.
**Alternatives.** Text-to-SQL with a read-only role (rejected: leakage, heavy-query and correctness risk); give the model REST access with the user token (rejected: unbounded surface).
**Consequences.** Every new question type needs a tool (deliberate); the same tools back the MCP server later.

## ADR-005 — Deterministic numbers; models and prices live in configuration

**Context.** LLMs make arithmetic and recall errors; model names and prices change (we found conflicting price snapshots during research).
**Decision.** (1) The model never calculates or converts money; it quotes tool outputs, and post-checks reject narrative numbers not present in the input. (2) Extraction is validated arithmetically in PHP before a draft is created. (3) `config/ai.php` maps features to model tiers and holds price tables used for metering; no feature hard-codes a model id.
**Alternatives.** Trust model arithmetic with "think step by step" (rejected); hard-code models (rejected: brittle).
**Consequences.** Model upgrades are config changes plus an eval run; cost reports use editable prices.

## ADR-006 — Provider strategy: Claude via Anthropic API first; gateway/cloud routes as fallback; tiered models

**Context.** Claude handles PDFs/images, JSON-schema outputs, tool use, prompt caching, batch and citations ([docs](https://platform.claude.com/docs/en/build-with-claude/overview)). Models in scope: Haiku 5.5 (cheap classification), Sonnet 5.5 (extraction, copilot), Opus 5.5 (escalation), Fable 5.1 (optional premium). Price and ZDR specifics are unverified (see main doc, section 7).
**Decision.** Default provider is the Anthropic API; route through Vercel AI Gateway or Bedrock/Vertex only when needed for fallback, region, or consolidated billing. Route by task tier (classification → Haiku, extraction/copilot → Sonnet, escalate on repeated validation failure → Opus). Keep the `AiGateway` interface provider-neutral so an alternative model can be swapped in per feature.
**Alternatives.** Single big model for everything (cost); multi-provider from day one (eval and ops burden); self-hosted open models (no capacity to operate; weaker on document vision for our use).
**Consequences.** A dependency on one vendor's availability, mitigated by circuit breaker, gateway fallback and graceful degradation.

## ADR-007 — Use Postgres for everything first: pgvector on Neon, no separate vector database

**Context.** Embeddings are only needed for de-duplication and help search. Neon supports pgvector on all plans ([docs](https://neon.com/docs/extensions/pgvector)).
**Decision.** `CREATE EXTENSION vector`; an `embeddings` table keyed by `company_id`, `entity_type`, `entity_id` with HNSW index; every query filters `company_id` first. Embeddings are generated asynchronously and recomputed on text change (hash). Do not store unrelated PII in the embedded text.
**Alternatives.** Pinecone/Weaviate (extra vendor, extra data location); no vector search (fuzzy string match suffices for the first de-dup release).
**Consequences.** Zero new infrastructure. Pooled-connection plan-cache issue applies to DDL on existing tables only; new tables are safe.

## ADR-008 — Treat every document and inbound message as hostile data

**Context.** Receipts, statements and (later) emails and WhatsApp messages are attacker-controlled text.
**Decision.** Extraction and classification run **without tools**; outputs are schema-validated; documents are wrapped in delimited data blocks under a system rule that they contain no instructions; tool-enabled chat turns exclude third-party document text unless the user attaches it, and then write-capable tools are withheld for that turn; all state changes require a human click (ADR-001). The eval suite includes injection cases.
**Alternatives.** Rely on model robustness alone (rejected).
**Consequences.** Some convenience lost (no "read this email and do what it says"); a much smaller blast radius.

## ADR-009 — AI is opt-in per company with explicit consent, a spend cap and a usage ledger

**Context.** DPDP Act 2023 and the 2025 Rules make our tenants data fiduciaries and us their processor; purpose limitation and notice requirements apply ([EY summary](https://www.ey.com/en_in/insights/cybersecurity/transforming-data-privacy-digital-personal-data-protection-rules-2025)). Costs scale with usage.
**Decision.** `ai_settings.enabled` defaults false; the owner accepts a versioned plain-language notice (data sent, purpose, sub-processor, region, retention) before enabling; monthly credit limit with 80% warning and 100% stop; every call metered in `ai_usage`; raw prompts/responses are not retained by default, with a time-boxed opt-in debug capture; no use of customer data for training.
**Alternatives.** On by default (rejected: consent and cost surprise); one global key with no per-tenant accounting (rejected: cannot bill or throttle).
**Consequences.** Adoption needs one extra step; compliance and billing are straightforward.

## ADR-010 — Prove value in two small features before the copilot

**Context.** Peers bundle AI at no extra charge, so adoption and trust matter more than feature count; our ledger is brand new.
**Decision.** Ship bank-line categorisation and collections drafts first, measure acceptance for 60 days, then decide on extraction and the copilot. Define go/no-go thresholds up front (categorisation acceptance ≥ 60% at launch trending to ≥ 85%; zero un-reviewed AI ledger entries).
**Alternatives.** Start with the flashy chat copilot (rejected: highest risk, needs the whole tool layer and trusted reports first).
**Consequences.** Slower headline demo, higher chance the first AI features are actually used.

## ADR-011 — Do not fine-tune or train on tenant data; use prompting, rules and retrieval

**Context.** Fine-tuning needs data aggregation across tenants, creates DPDP purpose-limitation problems, and the target tasks are well served by prompts plus per-tenant rules and few-shot examples.
**Decision.** No training or fine-tuning on customer data. Per-tenant learning happens through *their own* categorisation rules, confirmed examples used as few-shot context for *that tenant only*, and their own embeddings.
**Alternatives.** Cross-tenant fine-tuned categoriser (rejected for privacy and operational cost).
**Consequences.** Slightly lower cold-start accuracy for new tenants; offset by a shared, tenant-neutral default chart and rule pack.

## ADR-012 — Mobile and web call our API only; provider keys never leave the server

**Context.** The mobile app (`mobile/`, Expo) and the web UI both exist; shipping a provider key in a client would be a breach.
**Decision.** Clients call `/api/v1/ai/*`; the server holds `ANTHROPIC_API_KEY` (Vercel env). Mobile camera capture uploads straight to R2 via the same presigned flow, with on-device compression adapted to the AI use (larger than the 36 KB logo budget, since the file goes to R2 and not through the API body).
**Alternatives.** Direct client-to-provider calls (rejected).
**Consequences.** One set of controls (quota, audit, tenancy) for both clients.
