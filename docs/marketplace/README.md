> Mirror of the executive summary. Full documentation (6 documents) lives in the marketplace project: `/Users/deepak/Downloads/Projects/TucNow-Marketplace/docs/` (01-landscape-and-references … 06-enterprise-checklist).

# TucNow Hub — research outcome and recommendation (executive summary)

Date: 2026-12-21 · Owner: TUC Now Solutions · Scope: make **https://tucnow.in** an enterprise-grade marketplace + subscription/licensing hub for **TUC Book (and its modules), TucDesk, Omni Extractor, Detiq (Data Grabber)** and future products.

Evidence key used across the docs: **[S]** sourced in this research (link given), **[K]** general knowledge not re-verified, **[?]** sources conflict — verify. Not legal or tax advice.

## 1. The answer in five lines

1. **Build a thin custom hub on the Postgres core you already have** (Next.js + Neon; 25 tables, signed licence JWTs, Razorpay/Stripe webhooks, 37 tests). Do not adopt a billing engine now: none of the open-source engines (Lago AGPL, Kill Bill Apache-2.0, Flexprice AGPL, OpenMeter Apache-2.0) does **India GST tax invoices, Razorpay UPI AutoPay or licence tokens** out of the box [S], and each adds a service to run.
2. **Razorpay is the primary rail, Cashfree the backup, Stripe is optional** (new Indian Stripe accounts are invite-only [S]). Merchant-of-record services (Paddle/Lemon Squeezy) don't fit domestic INR GST invoicing and pay out in USD or via PayPal [S].
3. **The hard parts are India-specific, so design for them first:** RBI e-mandate limits (no-AFA recurring debits ≤ ₹15,000; first debit and mandate changes need AFA [S]), Razorpay can't modify UPI/eMandate subscriptions through its API (cancel + recreate [S]) ⇒ **the Hub owns proration**; GST invoice engine (CGST/SGST vs IGST, export with LUT, gap-free numbering, credit notes, IRN above ₹5 crore [S/?]); TDS deducted by business customers (rate ambiguity [?]).
4. **One identity + one licence service for all products:** the Hub becomes an **OIDC provider** ("Sign in with TUC Now", Better Auth plugin now, Zitadel/WorkOS later for SAML/SCIM) and issues **signed licence JWTs** with product audiences, JWKS, per-entitlement expiry, seats and limits. Products verify offline and fail open during outages (7-day token + 14-day grace). Contract and code in `04-product-integration-contract.md`.
5. **AGPL is the biggest strategic risk.** TUC Book's base (Crater) is AGPL-3.0 [S]; closed paid add-ons running inside it are a legal gray area [S]. Plan to monetise what cannot be copied — hosting, **service tokens** (AI, bank feeds, e-invoice via GSP), support, updates — and get an open-source-licensing opinion before launch.

## 2. What exists today vs the target (short)

| Area | Today | Gap (see `05` for the full table) |
|---|---|---|
| Hub API, licence JWT, webhooks, admin, portal | ✔ built, tested, **not deployed** | deploy + production hardening (Phase 0) |
| Products/modules | Only TUC Book modules per installation | product ▸ module hierarchy, org-level entitlements, product instances |
| Billing | Payment links, simple renewals, 3-day dunning | Razorpay Subscriptions/UPI AutoPay, renewals engine, proration, coupons |
| **GST invoicing** | none | **P0** tax-invoice engine, credit notes, IRN hook, TDS |
| SSO | none | OIDC provider + MFA |
| Usage | events ingested | wallet/credits, rating, invoices |
| Catalogue | API only | public `/catalog`, `/products/{slug}`, `/pricing` pages |
| Partner / third-party | none | referral + rev-share (Phase 2–3) |
| Platform client (TUC Book) | licence gating, 23 tests | point UI to **tucnow.in**, JWKS option, webhook receiver |

## 3. Reference projects worth studying (details and licences in `01`)

Kill Bill (catalog/proration state machine), Lago and Flexprice (usage + credits), OpenMeter (metering), Polar (benefits UX), Keygen / EDD Software Licensing / Atlassian Licensing API (licence vocabulary), Paymenter (Laravel client-area + extensions), Odoo Apps, Atlassian and Frappe marketplaces (publisher + rev-share: 30% commission / 75–84% to partner / 80-20 after $500 [S]), Better Auth / Zitadel (OIDC).

## 4. Roadmap and cost

| Phase | What | Weeks (team ≈3) | Engineer-weeks |
|---|---|---|---|
| 0 | Deploy hub, Razorpay live, admin MFA, email, monitoring, legal pack | 4–6 | ~12 |
| 1 | Multi-product core, org/memberships, catalogue pages, GST invoices, autopay, coupons, dunning, webhooks, JWKS, TucDesk onboarded | 8–10 | ~45 |
| 2 | OIDC SSO, seats, usage + credit wallet, proration, e-invoice, TDS, partners, RBAC, analytics, AWS Mumbai if needed | 10–12 | ~55 |
| 3 | Third-party publishers, payouts (PA-compliant), SAML/SCIM, SOC 2 programme | 12+ | ~40 |

Estimated run cost Phase 1: **$100–300/month** infrastructure + gateway fees (~2% + GST, confirm contract) — estimates, see `03` §12.

## 5. Decisions needed from you

1. **Seller entity + GST facts:** legal name, GSTIN/state, LUT filed?, turnover vs ₹5 crore (IRN).
2. **AGPL strategy** (counsel): service-gated value vs dual-licence of code we solely own.
3. **Phase-1 product scope:** TUC Book modules + which second product first (recommend TucDesk).
4. **Price list**, trial and refund policy (doc 02 has placeholders).
5. **Prepaid credits vs postpaid usage** for AI/extraction (recommend prepaid).
6. **Hosting:** stay on Vercel + Neon until Phase 1 ends, then decide on AWS Mumbai for enterprise.
7. **Admin identity:** passkeys/TOTP now; SAML later via Zitadel/WorkOS?
8. **Third-party publishers:** in or out of scope for year 1 (PA regulation makes it a Phase-3 topic).

## 6. Immediate fixes already identified

* The platform still shows **craterapp.com** in the *Connect your installation* screen because `config/crater.php` has `'base_url' => 'https://craterapp.com'` and two Vue links (`/auth/customer/register`, `/modules/{slug}`) assume Crater's site. The fix is to read `MARKETPLACE_URL` (default `https://tucnow.in`), link **Sign up & Get Token → `/signup`** and **view module → `/products/tucbook/{slug}`** (requires the catalogue pages of Phase 1; until then link to `/portal`).
* `composer.json` declares MIT while the repository `LICENSE` is AGPL-3.0 — reconcile.

## 7. Files

| File | Content |
|---|---|
| `01-landscape-and-references.md` | OSS and commercial references with licences, India facts, AGPL reality check |
| `02-business-and-pricing-models.md` | What is sold, pricing models, plan structure, billing mechanics, legal/operating model |
| `03-target-architecture.md` | Bounded contexts, data model, APIs, SSO, licence service, GST/tax, payments, security, hosting, costs, build-vs-buy |
| `04-product-integration-contract.md` | SDK-level contract with PHP/Node/Python samples (OIDC, licence JWT, usage, webhooks) |
| `05-gap-analysis-and-roadmap.md` | Exact gaps (hub + platform client), phased roadmap, acceptance criteria, legal risks |
| `06-enterprise-checklist.md` | Security / compliance / ops checklist with launch gates |
