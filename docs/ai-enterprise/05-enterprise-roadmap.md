# 05 – Enterprise roadmap, hosting decision and cost/risk (TUC Book by TUC Now Solutions)

Companion to [03 – gap analysis](03-enterprise-readiness-gap-analysis.md) and [04 – integrations](04-integrations-catalogue.md).
Source IDs `[S#]` are listed in 03. Audit date 2026-12-20. Effort in engineer-weeks (ew).

---

## Executive summary (one page)

**Verdict.** TUC Book is a capable single-product *SME* invoicing system with a fast-improving GST-aware core (per-customer Bill of
Supply, customer contacts, encrypted backups, multi-tenant companies, a general ledger in build, a mobile app being aligned). It is
**not yet enterprise-grade**. Nine themes block an enterprise security/compliance review or put customers at legal or operational risk:

1. **No audit/edit log** for invoices, payments, expenses or settings – the Companies (Accounts) Rules require accounting software to
   keep an un-disableable edit log (Rule 3(1) proviso, in force since 1 Apr 2023; retention 8 years) [S1][S2][S3].
2. **End-of-life stack**: PHP 8.1 lost security support on 31 Dec 2025, PHP 8.2 loses it on 31 Dec 2026 (11 days from the audit),
   Laravel 8 is long unsupported; Laravel 12 security ends 24 Feb 2027, Laravel 13 (PHP 8.3–8.5) runs to Mar 2028 [S9–S13].
3. **Hosting fit**: community PHP runtime on a plan that appears non-commercial, Ohio database, ~1 s cold starts, a 64 KB request cap,
   no workers, no cron → the scheduler (**recurring invoices and overdue-status jobs**) is **not running today**.
4. **Blind operations**: logs truncate, no error tracking/uptime/status page, no staging, deploys and DDL run from a laptop, one
   pgbouncer plan-cache outage class already hit production twice.
5. **Identity**: no MFA/SSO/lockout/session management; CORS `*`; password rule is length 8.
6. **Tenant isolation** relies solely on application scoping; real cross-tenant bugs were found in this project; no isolation test matrix.
7. **Collections & delivery**: no payment gateway/links/UPI and no email-deliverability controls – the two features that make an
   invoicing product pay for itself.
8. **GST depth**: no GSTIN/HSN/place-of-supply model, credit notes, vendor bills, GSTR export, e-invoicing, Tally export, bulk import.
9. **Quality system**: CI targets PHP 7.4/8.0, upstream tests never run on Postgres, none of the production incidents were caught.

**Recommendation.** Treat the next **16 weeks** as a *hardening-and-compliance release* (all P0, ≈ 60 ew ⇒ 3 engineers + a part-time
DevOps), run in this order: observability/cron/CI/staging (weeks 1–4) → audit trail, MFA, headers, rate limits, tenant tests
(weeks 3–8) → PHP/Laravel upgrade on staging and **containerised deployment in AWS ap-south-1 for the enterprise tier**
(weeks 4–12) → payments, email, GST data model, credit notes, bulk import (weeks 6–16). Then a 6-month **P1 wave** (≈ 97 ew:
SSO, approvals, public API/webhooks, e-invoicing, GSTR/Tally exports, AA bank feeds, AP/bills, DPDP, ISO 27001/SOC 2).
Keep Vercel (upgraded to Pro and a supported runtime) as the **self-serve SME tier** only while it stays economical; do not promise
enterprise SLAs from it.

**Hard dates to plan around**

| Date | Event | Source |
|---|---|---|
| Already in force (1 Apr 2023) | MCA audit-trail (edit log) rule | [S1][S2] |
| 31 Dec 2025 (passed) | PHP 8.1 EOL | [S9][S10] |
| 31 Dec 2026 | PHP 8.2 security support ends | [S9] |
| 24 Feb 2027 | Laravel 12 security support ends | [S11][S12] |
| ~May 2027 (Nov 2025 + 18 months) | Most DPDP Rules duties apply *(verify)* | [S6][S7] |
| Mar 2028 | Laravel 13 security support ends | [S13] |
| 1 Aug 2023 / proposals | E-invoicing threshold ₹5 crore, cut to ₹2 crore reported as proposed *(verify)* | [S4] |

---

## 1. Hosting decision: stay on Vercel + Neon, or move to containers?

### Facts that drive the decision

* Our function runtime is the **community** `vercel-php` project, pinned at **0.5.5 / PHP 8.1**; newer releases reportedly add PHP 8.4
  and 8.5 [S18][S19] – so a runtime upgrade *may* be possible without leaving Vercel, but it is not an officially supported Vercel
  runtime, and Carbon 2.58 / Laravel 8 break on PHP ≥ 8.2 (the reason we are pinned).
* Vercel has a Mumbai function region (`bom1`) [S50] but **Neon has no Mumbai Postgres region** (Singapore/Sydney in APAC; check the
  live list) [S16][S17]; today function (Virginia) ↔ database (Ohio) are close but both are far from Indian users.
* Hobby plan: Cron once a day with hour-level precision; Pro allows per-minute cron and 100 jobs [S44]. Our team is on Hobby
  (firewall features unavailable) – Hobby is intended for non-commercial use *(verify terms)*.
* No long-running workers/queues for PHP; request body cap (64 KB) and 4.5 MB response cap; read-only filesystem; ~1 s cold boot.
* The repository already ships a `Dockerfile` and `docker-compose.yml` (Crater upstream) – containerisation is not greenfield.

### Options

| Option | Description | Pros | Cons / risk | Cost ballpark (monthly, **est.**, verify) | Verdict |
|---|---|---|---|---|---|
| **A. Stay: Vercel Pro + Neon Launch/Scale** | Upgrade to Pro; Cron + Neon Scale; try vercel-php 8.4 | Zero migration; fastest short-term; preview deploys | Community runtime; no queues/workers; edge limits; Neon SLA/region/PITR plan-dependent [S16]; hard to promise enterprise SLA; data in US | Vercel Pro ≈ US$20/seat; Neon compute US$0.106 (Launch) – 0.222 (Scale) per CU-hour [S16] ⇒ ≈ US$76–160 per always-on CU-month; total ≈ US$150–400 | **Bridge only (0–6 months)** |
| **B. AWS ap-south-1 containers** | ECS Fargate (web + worker + scheduler) behind ALB/CloudFront, RDS PostgreSQL Multi-AZ, ElastiCache Redis, SQS, S3 or keep R2, Secrets Manager, WAF | Enterprise standard; Mumbai residency; real queues/cron/workers (Horizon); no body cap; SLA-able; ISO/SOC friendly | More ops; needs IaC (Terraform), on-call; cost floor | ≈ ₹30,000–70,000 (US$350–800) for small HA setup *(est. – use AWS calculator)* | **Target for the enterprise tier** |
| **C. Fly.io (Mumbai `bom`) + managed Postgres elsewhere** | Machines near India, billed per second; small VM ≈ US$6.7/mo shared-CPU [S28][S29] | Cheap, simple Docker deploy, workers + cron via machines | Anecdotal routing/latency issues reported [S29 community]; managed Postgres HA story weaker; support tier | ≈ US$50–200 + DB | Viable for staging/SMB tier |
| **D. Render / Railway / DigitalOcean (Bangalore)** | PaaS containers | Simple | Region availability in India differs per vendor *(verify)*; weaker enterprise controls | ≈ US$50–250 | Secondary |

### Decision and gates

1. **Weeks 0–2 (stabilise on A):** upgrade the Vercel team to **Pro**, add Cron for `/cron` (every minute) and daily backups,
   Sentry, uptime; trial `vercel-php` 0.8/0.9 (PHP 8.4) **on a staging project** with the Laravel upgrade branch.
2. **Weeks 2–12 (build B):** containerise from the existing Dockerfile, Terraform the AWS stack, run **staging in containers**, run
   load/k6 and failover tests, rehearse cutover (DNS TTL, DB logical replication from Neon → RDS, R2 stays).
3. **Gate to promote B to production:** p95 < 400 ms on list endpoints, restore drill passed (RPO ≤ 15 min / RTO ≤ 4 h target),
   queue/cron proven, security headers + WAF on, Sentry clean for 2 weeks.
4. **After cutover:** Vercel keeps the marketing site/static assets or is retired; the SME tier can remain on A or move to B
   multi-tenant too (simplest: one platform).

Rule of thumb: **no enterprise SLA or SOC 2 scope on the current Vercel-PHP setup.**

---

## 2. Roadmap

Assumed team: 3 engineers (1 backend lead, 1 full-stack, 1 frontend/mobile) + 0.5 DevOps + part-time QA/security reviewer.
Sizes use the effort figures in 03/04; items are referenced by their 03 ids.

### NOW – "Trust & stability" release (weeks 0–16, P0, ≈ 60 ew)

| Weeks | Workstream | Items (03 id) | ew |
|---|---|---|---|
| 0–2 | **Operations baseline** | Cron (C2) 0.5 · Observability: Sentry, OTel, JSON logs, `/health`, uptime, status page (C4) 1.5 · Scheduled + off-site backups, restore drill (C6) 1.5 | 3.5 |
| 0–4 | **Release engineering** | CI on PHP 8.4/8.5, composer lock, audit, PHPStan (E2) 1.5 · Staging + Neon branch (E3) 1 · Release/migration checklist (C9) 2 | 4.5 |
| 2–8 | **Tests** | Postgres baseline, incident-class tests, tenant matrix, PDF/GD/no-GD, GL invariants, Playwright smoke (E1) | 4 |
| 3–8 | **Security & identity** | Audit trail (A7/B1) 3 · MFA/2FA for admins (A2) 2.5 · Password/session/lockout (A5) 1.5 · CORS/rate limits/WAF (A11) 1.5 · Security headers + ZAP (A12) 1 · Tenant isolation: global scopes, RLS, matrix (A13) 4 | 13.5 |
| 4–12 | **Platform upgrade & hosting** | PHP/Laravel 8→13, Carbon 3, Sanctum 4, Vite 5+, axios 1 (A1) 8 · Containerised prod in AWS ap-south-1 (C1) 4 · Queues/workers (C3) 2.5 | 14.5 |
| 6–12 | **Collections & delivery** | Integration framework + webhook inbox (04 §1) 3 · Presigned uploads (04 §1a) 1.5 · SES + bounces/DMARC (D6) 1.5 · Razorpay links/UPI/webhooks/reconcile (D3) 4 | 10 |
| 8–16 | **GST & books basics** | GST data model + place of supply (B2) 4.5 · Credit/debit notes (F1) 3 · Bulk import/export & opening balances (F10) 2.5 · General ledger release (docs/general-ledger) – separate stream | 10 |

Exit criteria for NOW: the *minimum enterprise-ready checklist* (section 3) is ticked.

### NEXT – "Enterprise features" wave (months 5–10, P1, ≈ 97 ew)

* **Identity/governance**: SSO SAML/OIDC (A3) · approvals/maker-checker & granular RBAC (A6) · API keys/IP allow-list (A8) ·
  secrets rotation + field encryption (A9/A10) · pen-test (A14) · portal hardening (A15).
* **Compliance**: GSTR-1/3B JSON + HSN summary (B5) · e-invoicing via GSP (B3) · TDS/TCS (B6) · Tally/Zoho exports (B7) ·
  DPDP programme: notice/consent/erasure/breach runbook (B8) · period lock and auditor role (B12) · **ISO 27001 → SOC 2** (B10).
* **Platform**: public API + OpenAPI + webhooks + sandbox (D1/D2) · bank feeds via AA partner + statement presets (D4) ·
  WhatsApp/SMS (D7) · idempotency (C5) · Multi-AZ/DR (C7) · caching & load tests (C10) · data lifecycle (C11) · SLA/status (C8).
* **Product depth**: vendors/bills/AP (F2) · FX revaluation (F5) · subscription billing/dunning (F6) · online-pay portal (F7) ·
  multi-GSTIN/branches (F9).
* **Quality**: migration lint (E4) · runbooks/API docs (E5) · WCAG audit (E6).

### LATER – "Differentiators" (months 10+, P2, ≈ 34 ew)

SCIM (A4) · e-way bill (B4) + inventory (F4) · GDPR pack (B11) · e-sign (D8) · CRM/helpdesk/Zapier/MCP (D10–D12) · OCR for bills (D14) ·
template builder (F8) · performance budgets & i18n (E7/E8) · AI features (see the AI documents in this folder).

### Parallel tracks already in flight (do not duplicate)

* **General ledger** (docs/general-ledger): chart of accounts, journals, auto-posting, reports, bank import. Audit trail (A7)
  should reuse its append-only discipline; period lock (B12) is defined there.
* **Mobile** (docs/mobile): new store identity `com.tucbook.app`; its API contract run should become a CI job (E1).
* **Branding/name**: product "TUC Book" by TUC Now Solutions – update legal pages, DPAs and status page accordingly.

---

## 3. Minimum enterprise-ready checklist (P0 only)

A tenant's security/IT team should be able to say "yes" to every line:

Status on 2026-12-21 (verified in the repo, not in production): `[x]` done, `[~]` partial/built but unproven, `[ ]` missing. Detail in the "Implementation status" table of doc 03.

**Security & identity**
- [~] MFA available and enforceable for owner/admin roles (A2)
- [~] Password ≥ 12 + breached-password check, login lockout/throttle, session/token expiry, active-session list (A5)
- [~] CORS restricted; per-route rate limits; WAF/bot protection in front (A11)
- [~] CSP (at least report-only), frame-ancestors, referrer/permissions policy, ZAP baseline clean (A12)
- [ ] Automated cross-tenant authorization test matrix in CI + global company scope + RLS on tenant tables (A13)
- [ ] Supported runtime: PHP ≥ 8.3 on Laravel 13 (or 12 only as a short stop), dependency audit in CI (A1)

**Compliance & audit**
- [~] Immutable edit log (built 2026-12-21: hash chain, append-only trigger, export; no tests, not proven in prod) for all financial documents and settings, exportable, retained ≥ 8 years (A7/B1) [S1]
- [ ] GST data model (GSTIN, HSN/SAC, place of supply) and credit notes (B2/F1)
- [ ] Bulk import/export with opening balances (F10)

**Reliability & operations**
- [ ] Scheduler and queues running (recurring invoices, status jobs, mail, PDFs) (C2/C3)
- [ ] Error tracking, structured logs with request/company ids, uptime monitor, health endpoint, status page (C4)
- [~] Daily automated backups with an off-site copy (manual encrypted export exists; no schedule/off-site/drill); restore drill executed and timed; RPO/RTO published (C6)
- [~] Staging environment, CI from lock file (CI rewritten 2026-12-21, unproven; no staging; no rollback on Hobby), migration checklist, one-click rollback (C9/E2/E3)
- [ ] Hosting on a commercially licensed, SLA-backed platform in an India region for enterprise customers (C1/B9)

**Delivery & collections**
- [ ] Email domain authentication (DKIM/SPF/DMARC), bounce/complaint suppression (D6) [S43]
- [ ] Online payment (UPI/cards/netbanking) with reconciliation (D3)

**Quality**
- [~] Test suite green on Postgres (CI job added 2026-12-21; baseline not yet proven green) with regression tests for every production incident class (E1)

---

## 4. Cost summary (indicative; confirm with quotes)

### One-time / project (people at internal cost, excluded) – external spend

| Item | Ballpark | Basis |
|---|---|---|
| Pen-test (CERT-In empanelled) | ₹1.5–5 lakh | *(est.)* |
| ISO 27001 certification | ₹2–15 lakh + ₹60–80k/yr surveillance | vendor-sourced range [S33] |
| SOC 2 Type II (readiness + CPA audit) | ₹5–15 lakh (Type I ₹3–8 lakh) | vendor-sourced [S32][S34] |
| Compliance automation platform | ₹8–15 lakh/yr (Sprinto) – US$20–60k/yr (Vanta/Drata) | wide variance [S32] |
| E-invoice signer certificate | ≈ ₹15,000 per configuration/year | one provider page [S20] |
| Laravel upgrade tooling (optional Laravel Shift) | per-version fee | *(verify)* |

### Recurring run-rate (small production footprint)

| Item | Monthly ballpark |
|---|---|
| Vercel Pro (bridge) | ≈ US$20/seat *(verify)* |
| Neon Launch/Scale compute (1 CU always-on) | ≈ US$76 / US$160 [S16] |
| AWS ap-south-1 HA baseline (target) | ≈ ₹30–70k *(est.)* |
| Sentry/uptime/status page | ≈ US$30–100 *(est.)* |
| Cloudflare (WAF/Turnstile) | US$0–25 |
| SES email | ≈ US$0.10 per 1,000 [S42] (plus dedicated IP if needed) |
| WhatsApp | per message: utility ≈ ₹0.145, marketing ≈ ₹1.09 *(verify with Meta)* [S26][S27] |
| Razorpay | 2% + GST per transaction, paid by the tenant [S23] |
| E-invoice GSP | ≈ ₹1.2–20 per invoice by tier + licence *(verify)* [S20] |

### People

Now (≈ 60 ew) ≈ 4–5 months with 3 engineers + 0.5 DevOps; Next (≈ 97 ew) ≈ 6 months with 4–5 engineers; Later ≈ 34 ew.
Total to a credible "enterprise-ready" posture ≈ 12 months. Do not start SOC 2 observation until the NOW release has been stable
for ~8 weeks, otherwise the observation window will be full of control failures.

---

## 5. Risk register

| # | Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|---|
| R1 | PHP/Laravel upgrade breaks money maths, PDFs or Bouncer scoping (8→13 spans five majors; Bouncer is a release candidate, medialibrary/dompdf major bumps) | High | High | Upgrade one major at a time on staging with the expanded test suite (E1), shadow-run PDF diffs, feature-freeze during the window |
| R2 | Migration off Neon/Vercel loses data or extends downtime | Med | High | Logical replication, rehearsed cutover, backup verified by restore, rollback plan, off-peak window |
| R3 | Audit-trail gap discovered by a customer's statutory auditor | Med | High | A7/B1 first among security items; document statement of compliance |
| R4 | Tenant data leak via app-layer scoping bug | Med | Critical | A13 matrix + RLS + pen-test; treat any leak as P0 incident with breach process (DPDP 72 h report to the Board reported [S6]) |
| R5 | Vercel plan/terms enforcement (non-commercial Hobby use) | Med | High | Move to Pro immediately; plan B hosting |
| R6 | Scheduler not running → missed recurring invoices (revenue/trust) | **Already occurring** | High | C2 this week; backfill missed recurring runs, notify affected tenants |
| R7 | GST/e-invoice rules change (threshold ₹5 → ₹2 crore proposal, API schema advisories) | Med | Med | Keep GSP abstraction; track GSTN advisories; verify thresholds before marketing claims |
| R8 | Vendor lock-in / price changes (WhatsApp BSPs, GSPs) | Med | Med | Connector interface (04 §1); at least two providers per category |
| R9 | Scope creep: AI + GL + mobile + enterprise at once | High | Med | Single prioritised backlog, WIP limits, release trains |
| R10 | Key-person risk (all knowledge in one repo fork) | Med | High | Runbooks (E5), ADRs, pair on upgrades |
| R11 | Edge/WAF 64 KB limit surprises on new features (imports, attachments, large invoices) | High while on Vercel | Med | Presigned uploads, chunked imports, size budgets in CI |

---

## 6. Assumptions and items to verify before committing externally

1. Everything marked *(verify)* – especially e-invoice thresholds, DPDP dates, Neon regions/SLA/PITR, Vercel commercial-use terms, vendor prices.
2. Current customers are SMEs below the e-invoicing threshold; if a prospect is above it, B3 moves to P0.
3. Team size and cost are assumptions; re-plan after the first two-week sprint velocity.
4. The research used secondary sources for several Indian regulatory facts; legal review (CA/lawyer) is required before publishing
   compliance claims (MCA audit trail, GST, DPDP).
5. AI features are specified in the other documents in `docs/ai-enterprise/`; they depend on the same foundations (audit log,
   per-tenant isolation, queue, secrets, data-processing agreements with model vendors).

---

## 7. Implementation status (enterprise platform)

| Item | Status |
|---|---|
| Tally import (masters + vouchers, dry-run, idempotent) | Backend done (`Modules/TallyImport`), no UI. See `docs/enterprise-platform/17-imports-payments-approvals.md` |
| Razorpay links/UPI/webhooks/reconcile (D3) | Backend done (`Modules/PaymentLinks`, fake gateway + tests); needs owner keys and one test-mode payment; no UI |
| Approvals / maker-checker (A6, document gating part) | Backend done (`Modules/Approvals`); granular RBAC and UI still open |
