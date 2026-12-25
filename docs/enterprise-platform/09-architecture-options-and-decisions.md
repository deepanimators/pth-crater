# 09 - Architecture options and decisions (TUC Book by TUC Now Solutions)

Status: **Proposed** (analysis only, nothing implemented). Date: 2026-12-25. Companion: [10 - target architecture](10-target-architecture.md).
Extends, does not repeat: [ADR 0001](../adr/0001-php-laravel-upgrade-path.md), [ai-enterprise 03/05](../ai-enterprise/05-enterprise-roadmap.md),
[ADR-001..012 AI](../ai-enterprise/02-adr-ai-platform.md), [GL design](../general-ledger/04-design.md), [module kernel](../modules/05-kernel-implementation.md),
[runbooks](../runbooks/incident.md). Where those already decide something, this file only points to it and adds what was missing.

## How to read the scores

Each option is scored 1 (poor) to 5 (best) on five equal-weight criteria, total out of 25:
**F** fit to our constraints (small team, Laravel 8 codebase, Postgres, India SMEs to mid-market), **R** low migration risk,
**C** low cost, **E** enterprise capability (SLA, isolation, compliance), **O** low operational burden.
Scores are the author's judgement, not measurements. Facts marked *(verify)* come from web searches of vendor pages or secondary sources
and must be re-checked before a contract or customer promise. Costs are indicative orders of magnitude, in USD unless stated.

Facts verified for this document on 2026-12-25 (all *(verify)* at purchase time):

* Vercel docs state the **Hobby plan is for non-commercial personal use** under its fair-use policy ([Vercel Hobby](https://vercel.com/docs/plans/hobby)). TUC Book is a commercial SaaS: moving to Pro is a compliance fix, not an upgrade option.
* Vercel Workflow Hobby allowance: 50,000 events/month; Queues are billed at standard rates; Schedules are **beta**; one search result says Hobby schedules may run every 15 minutes, which conflicts with our earlier note of once per day, so re-test ([Workflow pricing](https://vercel.com/docs/workflows/pricing), [Schedules limits](https://vercel.com/docs/schedules/limits)).
* **Neon's documented regions are Frankfurt, London, Singapore, Sydney (APAC/EU) plus US; Mumbai is not listed**, and a project's region cannot be changed after creation ([Neon regions](https://neon.com/docs/introduction/regions)).
* **Laravel Cloud lists Singapore and Sydney in APAC, no Mumbai** ([Laravel Cloud pricing](https://laravel.com/cloud/docs/pricing)).
* Neon plans (late 2026 snapshot): Free/Launch 100 projects, Scale 1,000; compute about $0.106/CU-h (Launch), $0.222/CU-h (Scale), storage $0.35/GB-month; branches share storage ([Neon plans](https://neon.com/docs/introduction/plans)).
* Laravel 12 security ends 24 Feb 2027; Laravel 13 (PHP 8.3 to 8.5) security to **17 Mar 2028** ([Laravel releases](https://laravel.com/docs/13.x/releases)).
* PHP 8.2 security ends **31 Dec 2026** (six days away); 8.3 to 31 Dec 2027; 8.4 to 31 Dec 2028 ([php.net supported versions](https://php.net/supported-versions), [endoflife.date](https://endoflife.date/PHP)).
* DPDP Rules 2025 were notified 13/14 Nov 2025; most duties (notice, security safeguards, breach reporting) apply at 18 months, about **13 May 2027** ([PIB](https://static.pib.gov.in/WriteReadData/specificdocs/documents/2025/nov/doc20251117695301.pdf), [Taxmann](https://www.taxmann.com/post/blog/analysis-indias-dpdp-act-and-rules/)). The 72-hour breach figure rests on one source only; confirm with counsel.
* E-invoicing applies above INR 5 crore aggregate turnover (PAN-wide) since 1 Aug 2023; 30-day IRP reporting window for AATO of INR 10 crore and above from 1 Apr 2025 ([Tally e-invoicing](https://tallysolutions.com/gst/e-invoicing-threshold/)); commercial blog, confirm on the GST portal / CBIC notifications.
* Account Aggregator FIU eligibility is limited to entities regulated by RBI, SEBI, IRDAI or PFRDA ([Sahamati](https://sahamati.org.in/onboarding-for-participants)): **TUC Book cannot be an FIU itself**; it must go through a partner.

---

## 1. Hosting and runtime

Existing decision to build on: ai-enterprise/05 section 1 and ADR 0001 step 3 (stay on Vercel for SME tier, containers in AWS ap-south-1 for enterprise). This section adds the missing comparison and the **database region finding**, which changes the plan.

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Stay Vercel Hobby + vercel-php 0.5.5 | 2 | 5 | 5 | 1 | 3 | 16 | Non-commercial plan, EOL PHP 8.1, no cron/queues, 64 KB body cap. Not defensible for paying customers. |
| B. Vercel **Pro** + community vercel-php (newer release, PHP 8.3+) | 3 | 4 | 4 | 2 | 3 | 16 | Fixes licence and cron (per-minute) quickly; runtime still unofficial, 64 KB cap partly a plan/WAF matter, no India DB. Bridge only. |
| C. Vercel Fluid / Node services rewrite of API | 2 | 1 | 3 | 3 | 3 | 12 | Official runtimes, good for AI streaming, but a rewrite of the whole Laravel API for no data-residency gain. Use Node only for the AI/MCP service (ADR-002). |
| D. Laravel Cloud | 4 | 4 | 3 | 3 | 5 | 19 | Best DX, workers/cron/queues/scale-to-zero. **No Mumbai** region listed (Singapore nearest). Fine for non-residency tier. *(verify regions)* |
| E. **AWS ECS Fargate (ap-south-1) + ALB + RDS/Aurora Postgres + ElastiCache + SQS** | 4 | 3 | 2 | 5 | 2 | 16 | Only option with proven Mumbai for compute, DB, KMS, S3, SES. Existing `Dockerfile`. Needs DevOps (Terraform). Cost floor about $250-600/month prod+staging. |
| F. Fly.io / Render / Railway | 3 | 3 | 4 | 3 | 4 | 17 | Cheaper, simple, but India regions are thin or absent (Fly has `bom` *(verify)*; Render/Railway: none known). Weak compliance story (no KMS, thin audit). |
| G. Forge on VPS (e.g. AWS Lightsail/EC2 Mumbai, DigitalOcean Bangalore) | 3 | 4 | 4 | 3 | 2 | 16 | Cheap and familiar to Laravel; single-VM HA is on us; compliance by hand. |
| H. India cloud (E2E Networks, Tata IZO, Yotta) | 2 | 2 | 4 | 4 | 2 | 14 | Strong residency pitch for BFSI/government; smaller managed-service catalogue. Revisit only for a named customer requirement. |

**Key finding.** Neon has no Mumbai region, so "app in Mumbai, DB in Singapore" gives ~60-80 ms per query round trip and no residency. Today's Ohio DB is worse for Indian users. Residency therefore needs a Postgres in India (RDS/Aurora ap-south-1 first, Indian-cloud second), which pulls the API next to it (option E). Neon stays excellent for staging, test branches, previews and the non-residency SME tier.

**Recommendation (two-tier, staged).**
1. Now (weeks 0-4): option B. Upgrade to Vercel Pro (licence compliance), per-minute Schedules, staging project + Neon branch, newest vetted vercel-php; keep PHP at the version the upgrade branch certifies.
2. Weeks 8-20: option E as the **enterprise/residency tier**: same Laravel image, ECS Fargate (web, worker, scheduler services), Aurora PostgreSQL Serverless v2 or RDS in ap-south-1, S3 ap-south-1 for documents, KMS, SES ap-south-1. Keep Vercel for the SPA/CDN and SME tier.
3. Decide after 2 quarters whether the SME tier also moves (one platform is cheaper to run); option D replaces E only if Laravel Cloud adds an Indian region and a DB with residency.

**Migration effort.** B: 1 ew. E: about 8-12 ew (container hardening, Terraform, CI/CD, secrets, DB migration with `pg_dump` from Neon unpooled host, cutover runbook, observability). **Cost.** B: about $20-60/user-month plus usage *(verify)*; E: $250-600/month floor, scales with tenants.

---

## 2. Multi-tenancy

Today: shared schema, `company_id` on rows, app-level scoping only; cross-tenant bugs have occurred (gap 03 item 6).

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Shared schema + `company_id` (status quo) | 4 | 5 | 5 | 2 | 5 | 21 | Simple; isolation depends on every query being right. |
| B. A + **Postgres RLS** as a second wall | 4 | 3 | 5 | 4 | 4 | 20 | `SET LOCAL app.company_id` per transaction (safe under pgbouncer transaction mode, unlike session `SET`); policy `company_id = current_setting(...)::bigint`. App DB role must not own tables nor have BYPASSRLS. Cost: tests, migration for ~100 tables, admin/cron paths need an explicit bypass role. |
| C. Schema per tenant | 2 | 1 | 3 | 3 | 2 | 11 | Migrations x N tenants; pgbouncer search_path pitfalls; worst of both for a small team. Reject. |
| D. Database (Neon project / RDS instance) per tenant | 2 | 2 | 2 | 5 | 2 | 13 | Strong isolation, per-tenant restore, per-tenant region. Neon includes 100-1,000 projects per plan, so it is feasible for a handful of enterprise silos only. Fleet migrations and connection management needed. |
| E. **Hybrid pool + silo**: B for everyone, D for tenants that contract for it | 4 | 3 | 4 | 5 | 3 | 19 | Standard SaaS "pool/silo" model. Needs a tenant directory (`tenant -> connection`) and a migration runner that iterates silos. |

**Recommendation.** Adopt B within 2 quarters (staged table by table; start with ledger, audit, banking tables; add the cross-tenant test matrix first). Build the tenant directory so E is possible, but do not provision silos until a customer pays for it. Neon branching: use for staging/test (already in CLAUDE.md), never as a per-tenant mechanism. Effort 6-8 ew for RLS; 4 ew for the silo plumbing later.

---

## 3. Ledger design

Today: `journal_entries` + `journal_lines`, one writer `LedgerService`, void/reverse, idempotent `replaceForSource`, `accounting_lock_date` (reversible), audit hash chain.

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Keep model; harden in the database | 5 | 5 | 5 | 4 | 4 | 23 | Add: balanced-entry constraint trigger (deferred), no UPDATE/DELETE trigger on posted lines (as the audit log already does), gapless per-company entry sequence, entry hash linked to the audit chain, hard period close. |
| B. Full event sourcing (events as truth, ledger as projection) | 2 | 1 | 2 | 4 | 1 | 10 | Replays, temporal queries; but needs event store, snapshots, projections, upcasting. Wrong cost for an SME book where the ledger itself is already append-only. |
| C. Dedicated ledger engine (TigerBeetle, Formance, Postgres-native like pgledger) | 2 | 2 | 3 | 4 | 2 | 13 | Great for payments/wallets at high throughput; our volume is low and reports/COA/tax logic matter more. Revisit only if we hold customer funds. |

**Recommendation: A**, plus an **outbox** table written in the same transaction as each posting (feeds webhooks, search, analytics, AI; see section 4). Period close levels: soft lock (exists) -> **close with checklist** (reconciled bank accounts, no unposted drafts, GST period filed) -> hard lock requiring owner + accountant, reversible only by an audited unlock entry. Year-end closing entry optional (design 04 already computes current-year earnings). Corrections only by reversal in a later open period. Effort 4-6 ew. Note design 04 section 4 chose reversible lock first; this adds the enterprise hard-lock the roadmap deferred.

---

## 4. Async work (queues, schedules)

ADR-003 (AI) chose a DB-backed job table drained by a scheduled endpoint. Generalise it, then graduate.

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Laravel `database` queue driver drained by schedule-triggered endpoint (Vercel) | 4 | 5 | 5 | 2 | 4 | 20 | Works on Vercel today; latency = schedule interval; 300 s per run; must be idempotent. Row-lock contention on Postgres (`FOR UPDATE SKIP LOCKED` is used by Laravel). |
| B. Vercel Queues / Workflow | 3 | 3 | 3 | 3 | 4 | 16 | Durable steps and retries; Node-first, PHP integration is an HTTP consumer; Queues/Schedules maturity *(verify, beta)*. Good for the Node AI service only. |
| C. **SQS + Laravel queue workers (ECS service), EventBridge Scheduler or `schedule:work`** | 4 | 3 | 3 | 5 | 3 | 18 | Native Laravel driver; DLQ; per-tenant fairness via queue naming/limits; goes with hosting option E. |
| D. Redis (ElastiCache/Upstash) + Horizon | 4 | 3 | 3 | 4 | 3 | 17 | Best DX and dashboards; Redis is another stateful dependency; also gives cache, rate limit, locks. |

**Recommendation.** Now: A, with a standard `jobs`/`failed_jobs` table, an authenticated `POST /internal/queue/drain` and `/internal/schedule/run` triggered by Vercel Schedules (Pro), a time budget of about 240 s and idempotency keys. On the container tier: C (SQS) for durability and D (Redis) for cache/rate limit/locks; Horizon only if Redis is the queue. Mandatory patterns on every tier: transactional outbox, idempotent consumers, retry with jitter, dead-letter review screen, per-company concurrency caps. Effort A: 2 ew; C/D: 3 ew with hosting E. This unblocks recurring invoices and overdue status (gap C2/C3).

---

## 5. Module / plugin system and marketplace

Existing: in-repo kernel (`module.json`, `module:<slug>` middleware, RS256 entitlement JWT, grace states), marketplace at tucnow.in; MOD-4 (moving code into `Modules/`) pending.

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. First-party modules only, licence-gated (current) | 5 | 5 | 5 | 4 | 5 | 24 | Finish MOD-4; no third-party code runs in our process. |
| B. Third-party in-process PHP modules (WordPress style, Crater original) | 2 | 2 | 3 | 1 | 1 | 9 | Code execution in our tenant-shared runtime; the stock download/unzip endpoints are already disabled (410) for this reason. Reject. |
| C. **Out-of-process apps**: OAuth app + scopes + webhooks + embedded UI via iframe/remote components | 3 | 3 | 3 | 5 | 4 | 18 | The Shopify/Xero/Zoho model; safe, language-agnostic, needs the public API (section 6) first. |
| D. Sandboxed server-side scripting (WASM/V8 isolates) | 1 | 1 | 2 | 4 | 1 | 9 | Interesting later, large investment. |

**Recommendation.** A now (finish MOD-4, wrap observers in `ModuleGate::allows()`, add module health and usage metering), then C when the public API and webhooks ship; the marketplace then lists *apps* with OAuth scopes, review, and revenue share. Keep rule: never paywall data customers already own, export always allowed (kernel `export_always`). Effort: A 3 ew; C 8-10 ew after section 6.

---

## 6. API strategy

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. REST `/api/v1` + OpenAPI 3.1 generated from code, personal/company API keys, webhooks | 5 | 4 | 4 | 4 | 4 | 21 | Matches Stripe/Xero/Zoho norms and our SPA already speaks REST. |
| B. GraphQL (Lighthouse) | 2 | 2 | 2 | 3 | 2 | 11 | Little demand from accounting integrators; authorisation and cost-limiting per field is hard on a tenant-scoped ledger. Reject for now. |
| C. gRPC/tRPC | 1 | 2 | 3 | 2 | 3 | 11 | No external ecosystem. Reject. |

**Recommendation: A.**
* **Spec:** generate OpenAPI (Scramble or Scribe, *(verify)*) in CI; contract tests; publish docs; version by URL, additive changes only, 12-month deprecation with `Sunset` header.
* **Keys:** company-scoped API keys (hashed with SHA-256, shown once, prefix `tuc_live_`), scopes mapped onto Bouncer abilities, IP allow-list, last-used, rotation; OAuth2 authorization-code (Passport or a thin server) for marketplace apps.
* **Rate limits:** Laravel `RateLimiter` keyed `company_id + key`, backed by Redis on container tier, DB/edge (Vercel Firewall) on Vercel; headers `RateLimit-*`/`Retry-After`; plan-based tiers (e.g. 60/min SME, 600/min enterprise, tunable).
* **Idempotency:** `Idempotency-Key` on POST for invoices/payments.
* **Webhooks:** from the outbox; HMAC-SHA256 signature with timestamp, retries with backoff for 24-72 h, delivery log and replay UI, per-endpoint secret.
* **Body-size cap:** presigned R2 uploads for anything above ~40 KB (CLAUDE.md limit) - the API contract must document it.
Effort 8-10 ew.

---

## 7. Integrations (India)

Principle: one **provider-adapter interface per capability**, vendor chosen per tenant, credentials per company encrypted, every call logged, failures never block posting.

| Capability | Options | Recommendation |
|---|---|---|
| GST e-invoice (IRP) and e-way bill | (1) Direct IRP integration: needs GSP/ASP registration and heavy ops. (2) **GSP/API aggregator** such as ClearTax, Masters India, Adaequare, or similar ASP APIs. (3) Build only JSON export and let users upload manually. | (2) behind an `EInvoiceProvider` + `EwayBillProvider` interface; implement **two vendors** to avoid lock-in; start with JSON export (3) as MVP. Store IRN, ack no./date, signed QR on the invoice; cancel within the IRP window; 30-day reporting guard for AATO >= INR 10 crore. Compare price per IRN, uptime, sandbox, support SLAs in a vendor RFP *(no vendor pricing was verified here)*. |
| GSTR-1/3B/2B reconcile | GSP API (same vendors) vs file export | Export first, 2B reconciliation via GSP later. |
| Bank feeds | (1) Account Aggregator: **we cannot be FIU** (regulated-entity rule), so use a licensed FIU/TSP partner; (2) bank statement upload (exists: GL doc 07); (3) Plaid (exists, not useful for India); (4) bank APIs via partners (Razorpay X, Cashfree, Setu) | Statement upload + categorisation stays the baseline; add AA through a partner that acts as FIU (e.g. Setu, Finvu/OneMoney class, *verify commercial terms and consent flows*) once DPDP consent model is live. |
| Payments (collections) | Razorpay, Cashfree, PayU, Stripe (limited in India) | Razorpay first (already referenced as clearing account 1120), webhook-driven reconciliation into the ledger; never store card data (PCI SAQ-A via hosted checkout/UPI links). |
| Tally / Zoho / Busy import-export | Tally XML (vouchers/masters), Zoho Books/Invoice API or CSV | Import first (migration is the sales blocker): CSV templates + Tally XML master/voucher export reader; Zoho via API with OAuth; run as async import jobs with dry-run and reconciliation report. |
| Email deliverability | SES (in use) | SPF/DKIM/DMARC per tenant domain, bounce/complaint webhooks. |

Effort: adapter framework 3 ew; e-invoice 8-10 ew; payments 4-6 ew; AA partner 4-6 ew; import 6 ew.

---

## 8. AI layer

Binding decisions already exist (ADR-001..012: assistive only, deterministic numbers, tool layer in Laravel, opt-in with spend cap, pgvector, no training on tenant data). Only open points are decided here.

| Topic | Options | Recommendation |
|---|---|---|
| Gateway | Direct Anthropic API / Vercel AI Gateway / Bedrock | Keep the provider-neutral `AiGateway` (ADR-006). Route through **Vercel AI Gateway** for fallback and spend visibility on the Vercel tier; **Bedrock ap-south-1 / Mumbai-hosted models** on the residency tier *(verify model availability and inference-profile region routing)*. |
| Runtime | PHP in-process vs Node AI service | ADR-002: PHP first; Node (AI SDK) service for chat/MCP only, calling Laravel tools with a signed per-request token. |
| RAG | pgvector in Postgres vs vector DB | pgvector (ADR-007), `company_id` filter first; with RLS (section 2) the vector table is also isolated. Hybrid keyword (`tsvector`) + vector for help/policy search. |
| OCR for bills | Claude vision/PDF, Textract, Google Document AI, open-source | Claude document input for extraction into a schema, arithmetic-validated in PHP (ADR-005); Textract as cheap fallback for high-volume plain scans *(verify price)*; GSTIN/HSN validated against masters. |
| Agents | Autonomous vs assisted | Tool-calling, read tools by default; write tools create **drafts** with human confirm (ADR-001); step and token budgets per run. |
| Guardrails | Prompt rules only vs layered | Layered: tenant opt-in, hostile-document handling (ADR-008), schema validation, number post-check, PII redaction before logs, per-tenant spend cap, eval suite with injection cases in CI, kill switch per feature. |

Effort follows ai-enterprise/05; no new items except residency routing (2 ew).

---

## 9. Observability and SRE

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Sentry + Vercel logs + uptime ping | 4 | 5 | 5 | 2 | 5 | 21 | Fast win; logs truncated (known). |
| B. **Sentry (errors/perf) + OpenTelemetry (traces/metrics/logs) -> Grafana Cloud or Datadog + synthetic checks + status page** | 4 | 4 | 3 | 5 | 4 | 20 | OTel PHP auto-instrumentation for Laravel/PDO/HTTP; works on containers; on vercel-php limited *(verify)*. |
| C. Self-hosted Prometheus/Grafana/Loki | 3 | 2 | 3 | 4 | 1 | 13 | Ops burden too high for team size. |

**Recommendation: A in week 1, B with the container tier.** Add: `/health` (liveness) and `/ready` (DB, queue lag), request id propagated into audit log and Sentry, tenant id as a tag (never PII), slow-query log, queue-lag and failed-job alerts, DB connection/lock-wait alerts (the "idle in transaction" incident class). **Initial SLOs** (propose; owner to confirm): API availability 99.5% monthly for SME tier, 99.9% enterprise; p95 read latency < 800 ms, p95 write < 1.5 s; invoice PDF generation p95 < 10 s; async job age p95 < 5 min; audit-chain verify clean daily; RPO 1 h / RTO 4 h enterprise (needs PITR). Error-budget policy: freeze feature merges when 50% of monthly budget burns in a week. Public status page. Effort A 1 ew, B 3 ew.

---

## 10. PHP / Laravel upgrade path vs rewrite

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Follow ADR 0001: sequential 8 -> 9 -> 10 (on PHP 8.1) -> 11/12 -> **13**, on a staging branch | 5 | 3 | 3 | 5 | 4 | 20 | Each step shippable; needs tests first. |
| B. Big-bang jump to Laravel 13 on a fresh skeleton, port the app | 3 | 2 | 3 | 5 | 3 | 16 | Fewer intermediate states, but no bisectability; use Rector/Laravel Shift to do the mechanical steps. |
| C. Rewrite (Node/TypeScript, Go, or new Laravel greenfield) | 1 | 1 | 1 | 4 | 2 | 9 | Year of no feature progress; loses the tested money/GST semantics. |

**Recommendation: A**, with Shift/Rector automation and the CI baseline as step 0 (ADR 0001 stays authoritative). Updated target: **Laravel 13 on PHP 8.4** (8.4 security to end 2028, inside Laravel 13's window; 8.5 once extensions are proven). Because PHP 8.2 loses security support on 31 Dec 2026 and 8.1 already has, mitigate in the meantime by (a) WAF rules, (b) `composer audit` gating high advisories, (c) a time-boxed commercial support option if the runtime stays 8.1 beyond Q1 2027 *(verify vendors, e.g. Zend/TuxCare)*. The frontend track (Vite 2 -> current, Vue 3.2 -> current) stays separate. Effort per ADR: about 8 ew + 4 ew container; treat +-40%.

---

## 11. Search, reporting, analytics

| Option | F | R | C | E | O | Total | Notes |
|---|--:|--:|--:|--:|--:|--:|---|
| A. Postgres only: proper indexes, `pg_trgm`/`tsvector`, summary tables | 5 | 5 | 5 | 3 | 5 | 23 | Our tenants have thousands to low millions of rows. |
| B. A + **materialised views / incremental summaries** for trial balance, aging, dashboards, refreshed by the outbox/scheduler; **read replica** for reports and exports | 5 | 4 | 4 | 4 | 4 | 21 | Neon read replicas exist; RDS replica on container tier. Replica lag must be shown ("as of"). |
| C. Dedicated search (Typesense/OpenSearch/Meilisearch) | 2 | 3 | 3 | 3 | 2 | 13 | Only if Postgres FTS proves inadequate for global search. |
| D. OLAP (ClickHouse / DuckDB on Parquet in S3) for cross-tenant or heavy analytics | 2 | 2 | 2 | 4 | 2 | 12 | Later; export from outbox to Parquet; strictly tenant-partitioned. |

**Recommendation: A now, B in the enterprise phase** (balance-by-period summary table per account maintained inside the posting transaction makes trial balance O(accounts), avoids full scans). D only on a concrete need (benchmarking, anomaly detection, multi-entity consolidation). Report exports above the 4.5 MB response cap go via async job to R2 with a signed link. Effort 4 ew.

---

## 12. Data residency, DPDP, encryption and key management

Posture: tenant = **data fiduciary**, TUC Now Solutions = **data processor** (see ADR-009), but we are the fiduciary for our own users/staff/leads. Legal conclusions below need counsel review.

| Topic | Options | Recommendation |
|---|---|---|
| Residency | (A) Neon Singapore/US; (B) AWS Mumbai Postgres + S3; (C) Indian cloud | DPDP does not by itself mandate India-only storage (cross-border allowed unless a country is restricted by notification; sector rules such as RBI payment-data storage can require local copies) *(verify with counsel)*. Offer **B as an enterprise "India region" option**; keep a `tenant.region` attribute, document sub-processors and locations per region (R2 location, SES region, AI provider region). Note Neon has no Mumbai; R2 has no India jurisdiction option *(verify)*, so documents on the India tier go to S3 ap-south-1. |
| DPDP duties (about 13 May 2027) | Ad hoc vs programme | Build: consent/notice records, purpose limitation per tenant, data principal rights workflows (access, correction, erasure) honouring the **8-year accounting retention** (erasure of books is not possible; document the legal-retention exemption), breach runbook with Board and principal notification (extend `docs/runbooks/incident.md`), processor agreement (DPA) template, retention schedule, children's data exclusion, grievance officer contact. Pair with ISO 27001/SOC 2 plan from ai-enterprise/05. |
| Encryption in transit/rest | Provider default vs managed keys | TLS 1.2+ everywhere; DB/volume/S3 encrypted at rest with **customer-isolated KMS keys on the India tier**. |
| Application-level encryption | Laravel `encrypted` casts (APP_KEY) vs envelope encryption | **Envelope encryption**: AWS KMS (or Cloudflare/Vault) master key per environment, **data-encryption key per tenant** cached in memory, stored wrapped; used for PAN, bank account numbers, API credentials, GSP tokens, marketplace tokens, backup archives. Blind index (HMAC) for searchable fields. Supports crypto-shredding on tenant exit. |
| Key rotation | Manual vs scheduled | Annual KMS auto-rotation; DEK rewrap on demand; extend `docs/runbooks/secrets-rotation.md` with APP_KEY rotation procedure (Laravel supports previous keys, *verify for 13*). Bring-your-own-key only for named enterprise contracts. |
| Backups | In-app AES to R2 | Keep; add PITR at the DB, cross-region copy inside India for the India tier, quarterly restore drill with evidence. |
| Access | Staff production access | Break-glass, SSO + MFA for staff, no standing prod DB credentials, audit of every staff data access (append to the tamper-evident log). |

Effort: DPDP programme 6-8 ew (plus counsel); envelope encryption 4 ew; India region as part of hosting E.

---

## Summary of decisions

| # | Topic | Decision | Phase |
|--:|---|---|---|
| 1 | Hosting | Vercel Pro bridge; AWS ap-south-1 containers for enterprise/residency tier | 0 then 2 |
| 2 | Tenancy | Shared schema + Postgres RLS; silo-per-tenant option via tenant directory | 1 |
| 3 | Ledger | Keep JournalEntry; DB-level immutability, hard close, outbox; no event sourcing | 1 |
| 4 | Async | DB queue + schedule endpoints now; SQS workers + Redis on containers | 0 then 2 |
| 5 | Modules | Finish first-party kernel; later OAuth out-of-process apps | 1 then 3 |
| 6 | API | REST + OpenAPI, keys, OAuth, webhooks, idempotency; no GraphQL | 2 |
| 7 | Integrations | Adapter interfaces; 2 GSPs; Razorpay; AA via partner; Tally/Zoho import | 2-3 |
| 8 | AI | ADR-001..012 as is; Gateway + Bedrock Mumbai for residency | 2-3 |
| 9 | Observability | Sentry week 1; OTel + SLOs with containers | 0 then 2 |
| 10 | Upgrade | Incremental to Laravel 13 on PHP 8.4; no rewrite | 0-2 |
| 11 | Reporting | Postgres, summary tables, replica; OLAP only on demand | 2-3 |
| 12 | Residency/DPDP/keys | India region option, envelope encryption per tenant, DPDP programme before May 2027 | 1-3 |

## Open questions for the owner

1. Are there paying customers on Hobby today (licence exposure)? If yes, upgrade to Pro immediately.
2. Is there a signed or likely enterprise customer that requires India-only data? That decides whether phase 2 starts now.
3. Appetite for a part-time DevOps/SRE hire or a managed-services partner for the container tier.
4. Budget ceiling for GSP and AA partner fees (pass through to customers or bundled).
