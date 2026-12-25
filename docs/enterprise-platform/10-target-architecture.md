# 10 - Target architecture and phased migration (TUC Book)

Status: **Proposed**. Date: 2026-12-25. Decisions and scoring: [09 - options and decisions](09-architecture-options-and-decisions.md).
Builds on [ADR 0001](../adr/0001-php-laravel-upgrade-path.md), [ai-enterprise 05 roadmap](../ai-enterprise/05-enterprise-roadmap.md), [module kernel](../modules/05-kernel-implementation.md).

## End state (about 12-18 months)

Two deployment tiers from **one codebase and one container image**: the SME tier (Vercel + Neon, cheap) and the Enterprise/India tier
(AWS ap-south-1). Tenants carry a `region` and a `tier`; a tenant directory maps them to a database.

```mermaid
flowchart LR
  subgraph Clients
    WEB[Vue 3 SPA]
    MOB[Expo mobile app]
    EXT[Marketplace apps / customer integrations]
  end

  CDN[CDN + WAF + rate limit<br/>Vercel Firewall / CloudFront]
  WEB --> CDN
  MOB --> CDN
  EXT -->|API key / OAuth2| CDN

  subgraph SME["SME tier (Vercel Pro, shared)"]
    VAPI[Laravel API<br/>vercel-php, schedules]
    NEON[(Neon Postgres<br/>RLS, branches for staging)]
    VAPI --> NEON
  end

  subgraph ENT["Enterprise / India tier (AWS ap-south-1)"]
    ALB[ALB]
    WEBSVC[ECS: Laravel web]
    WRK[ECS: queue workers]
    SCH[ECS: scheduler]
    PG[(Aurora/RDS Postgres<br/>RLS + silo option, PITR, replica)]
    REDIS[(ElastiCache Redis<br/>cache, locks, rate limit)]
    SQS[[SQS queues + DLQ]]
    S3[(S3 documents<br/>KMS encrypted)]
    KMS[AWS KMS<br/>per-tenant DEKs]
    ALB --> WEBSVC
    WEBSVC --> PG
    WEBSVC --> REDIS
    WEBSVC --> SQS
    SQS --> WRK
    SCH --> SQS
    WRK --> PG
    WEBSVC --> S3
    WEBSVC -.wrap/unwrap.-> KMS
  end

  CDN -->|tenant.tier = sme| VAPI
  CDN -->|tenant.tier = enterprise| ALB

  DIR[(Tenant directory<br/>tenant -> tier, region, DB)]
  CDN -.route.-> DIR

  subgraph Core["Same Laravel code on both tiers"]
    LEDGER[LedgerService<br/>immutable journal, hard close]
    OUTBOX[(Outbox table)]
    MODS[Module kernel<br/>licence gates]
    API[REST /api/v1 + OpenAPI<br/>keys, idempotency, webhooks]
  end
  LEDGER --> OUTBOX
  OUTBOX --> WH[Webhook dispatcher]
  OUTBOX --> SUM[Summary tables / MVs]
  OUTBOX --> SRCH[Search + embeddings pgvector]

  subgraph AIS["AI service (Node, AI SDK)"]
    COP[Copilot / MCP]
    GW[AI Gateway / Bedrock Mumbai]
    COP --> GW
  end
  COP -->|signed token, tool calls| API

  subgraph Integrations["Adapters (per-tenant credentials)"]
    GSP[GSP: e-invoice, e-way bill x2 vendors]
    PAY[Razorpay etc. + webhooks]
    AA[Account Aggregator via FIU partner]
    IMP[Tally / Zoho import]
  end
  WRK --> GSP
  WEBSVC --> PAY
  PAY -->|signed webhooks| API
  WRK --> AA
  WRK --> IMP

  subgraph Obs["Observability"]
    SENTRY[Sentry]
    OTEL[OpenTelemetry -> Grafana]
    STATUS[Status page + SLO alerts]
  end
  VAPI -.-> SENTRY
  WEBSVC -.-> SENTRY
  WEBSVC -.-> OTEL
  WRK -.-> OTEL
  OTEL --> STATUS

  R2[(Cloudflare R2<br/>SME tier documents, backups)]
  VAPI --> R2
  BKP[Encrypted backups + restore drills<br/>India tier stays in India]
  PG --> BKP
```

Design rules carried by the diagram

1. One writer for the ledger; every posting writes an outbox row in the same transaction; webhooks, summaries, search and AI read the outbox.
2. Every tenant query passes two walls: application scoping and Postgres RLS (`SET LOCAL app.company_id`).
3. Tools for AI and marketplace apps go through the same public API and Bouncer abilities, never raw SQL.
4. No third-party code runs in our process; extensions are out-of-process apps.
5. Secrets, tokens and PII use envelope encryption with per-tenant data keys; the marketplace token never reaches the browser.
6. Anything over about 40 KB moves by presigned upload; anything long-running is a queued, idempotent job.

## Phased migration

Effort in engineer-weeks (ew), one competent engineer, +-40%. Phases overlap with the NOW/NEXT/LATER waves in ai-enterprise/05 and do not replace them.
Each phase ends with a **go/no-go gate**; no phase merges to `master` without the deploy-safety checks in CLAUDE.md.

| Phase | Window | Goals | Main work (ew) | Exit gate |
|---|---|---|---|---|
| **0 Stabilise** | weeks 0-6 | Stop the bleeding; make change safe | Vercel Pro upgrade (licence); staging project + Neon branch (1); Sentry, `/health`, uptime, status page (1); CI green on Postgres incl. incident-class tests (3); Vercel Schedules calling `/internal/schedule/run` + `database` queue drain, recurring invoices live (2); ADR 0001 steps 0-1 start (Laravel 8 -> 9) | CI green, staging smoke passes, scheduler running in prod, errors visible in Sentry |
| **1 Harden the core** | weeks 4-18 | Isolation, ledger integrity, compliance base | Tenant isolation test matrix (2) then **RLS** on ledger/audit/banking/documents (6); ledger DB triggers, hard close, outbox (5); Laravel 10 on PHP 8.1 (3); finish MOD-4, gate observers (3); envelope encryption (4); DPDP gap assessment + counsel (2); MFA/SSO per gap doc | RLS enforced with zero test failures, ledger reconciliation clean, restore drill recorded, PHP/Laravel on supported versions or documented exception |
| **2 Platform** | weeks 14-36 | Containers, India tier, public API | Terraform + ECS + Aurora ap-south-1 + KMS + SQS + Redis (10); data migration/cutover runbook for first India tenant (3); Laravel 11-13 on PHP 8.4 (6); REST/OpenAPI, API keys, OAuth, idempotency, webhooks (9); OTel + SLO dashboards (3); read replica + summary tables (4); DPDP programme build (6) | First enterprise tenant live in India region, SLO dashboard green 30 days, pen test (external) with no criticals, **before ~13 May 2027** DPDP duties in place for new processing |
| **3 Ecosystem and compliance depth** | months 9-18 | Revenue features and partners | E-invoice/e-way bill via two GSPs (10); GSTR exports and 2B reconcile (6); payments + reconciliation (5); AA via FIU partner (5); Tally/Zoho import (6); out-of-process app marketplace (9); AI copilot Node service + Bedrock Mumbai routing (per AI roadmap + 2); SOC 2 Type I / ISO 27001 audit (per roadmap) | 5 paying enterprise tenants, e-invoice success rate >= 99% (excluding IRP outages), SOC 2 Type I report |
| **4 Optional scale** | on demand | Only if triggered | Silo databases for named tenants (4); OLAP/Parquet export (4); consolidate SME tier onto containers; dedicated search | Trigger fired (customer contract, measured p95 breach, cost crossover) |

### Cutover pattern for moving a tenant between tiers (phase 2)

1. Take and verify an encrypted backup (runbook `restore.md`), freeze writes for the tenant (maintenance flag, minutes).
2. Export tenant rows by `company_id` from the unpooled Neon host to the target; reconcile row counts, ledger trial balance, audit-chain verify.
3. Switch the tenant directory entry; CDN routes to the new tier; keep the old copy read-only for the rollback window (7-14 days), then crypto-shred.
4. Rollback = flip the directory entry back and replay writes captured in the outbox (documented per tenant, rehearsed on staging first).

## Cost envelope (indicative, USD/month, *verify with vendor quotes*)

| Item | Phase 0-1 | Phase 2+ (with 1 India tier) |
|---|---|---|
| Vercel Pro seats + usage | 40-150 | 40-150 |
| Neon (Launch/Scale) | 15-300 | 15-300 |
| AWS ECS + Aurora + Redis + SQS + KMS + S3 + data transfer | 0 | 400-1,200 |
| Sentry / Grafana / uptime | 30-100 | 100-400 |
| GSP / payment / AA partner fees | 0 | usage-based, pass through |
| Pen test, counsel, SOC 2 (one-time/annual) | counsel only | 8k-30k/yr *(wide range)* |

## Risks specific to this plan

| Risk | Mitigation |
|---|---|
| RLS regression locks out cron/admin paths or slows queries | dedicated bypass role for system jobs, staged rollout table by table on staging data, query-plan checks, feature flag per table |
| Two tiers double the operational surface | same image and config, infrastructure as code, one runbook set, shared CI; sunset SME-on-Vercel if cost crossover favours containers |
| Neon pooled-plan cache errors after DDL (known) | DDL via unpooled host; Aurora/RDS Proxy behaves differently, test migrations in phase 2 staging |
| Upgrade steps collide with module and RLS work | strict ordering: tests -> upgrade step -> RLS; no two structural changes in the same deploy |
| Vendor fees (GSP/AA) erode margin | adapter interface, two vendors, pass-through pricing |
| DPDP interpretation changes | counsel review each phase; keep processor/fiduciary mapping in the DPA |

## What changes in existing docs when this is accepted

* Supersede ADR 0001 section 3 (runtime) with a new ADR 0002 (hosting) taken from 09 section 1; add rows to `docs/adr/README.md`.
* Extend `docs/runbooks/` with: tenant tier cutover, DPDP breach notification, KMS/APP_KEY rotation, queue/DLQ handling.
* Update `docs/modules/` with the out-of-process app model once the public API ships.
