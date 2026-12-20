# 04 – Integrations catalogue for TUC Book

Companion to [03 – gap analysis](03-enterprise-readiness-gap-analysis.md) (source IDs `[S#]` are defined there) and
[05 – roadmap](05-enterprise-roadmap.md). Prices are **ballparks from the cited pages or marked `(est.)`**; always get a quote.
Status column: **P0/P1/P2** = priority, **Effort** = engineer-weeks (ew), **Build/Buy** = our recommendation.

---

## 1. Integration architecture (build once, reuse for every connector)

Every item below needs the same plumbing; building it first avoids ten bespoke one-offs.

1. **`integrations` + `integration_credentials` tables** (per company): provider key, status, config JSON, credentials encrypted with
   an envelope key (KMS/`APP_KEY` derivative → Laravel `encrypted:array` cast), `last_synced_at`, `error_count`.
2. **Connector interface**: `connect()`, `health()`, `pull(cursor)`, `push(event)`, `webhook(payload)`; one class per provider under
   `app/Integrations/<Provider>/`. Feature flag per provider (`laravel/pennant`).
3. **Inbound webhook inbox**: `POST /webhooks/{provider}` verifies the provider signature, writes `webhook_events` (unique
   `provider+event_id` → idempotent), returns 2xx immediately, processes on the queue (needs C3 queue). Required for Razorpay,
   WhatsApp, SES bounces, GSP callbacks, bank aggregators.
4. **Outbox + retries**: outgoing calls (e-invoice, WhatsApp, payment link create) go through queue jobs with exponential backoff,
   a dead-letter list and a per-company delivery log screen.
5. **Secrets & isolation**: credentials never in logs (log redaction middleware); each job sets `company_id` context; tenants can
   disconnect/revoke.
6. **Hosting constraints that shape the design today** (see 03 §0): no worker/cron on current Vercel setup, 64 KB request-body edge
   limit (webhook payloads are small, bank statement/receipt uploads are not), 4.5 MB response limit, ~1 s cold start. Large
   imports must be chunked client-side or go through a presigned direct-to-R2 upload (see 1a).

   1a. **Direct-to-R2 presigned uploads** (needed for receipts, statements, attachments): `POST /uploads/presign` returns a
   short-lived R2 PUT URL (browser uploads bypass the 64 KB limit), then the app registers the object. Effort 1.5 ew, P0 for
   attachments.

7. **Public API + webhooks + MCP** (section 8) sit on top of the same event bus: `invoice.created|sent|paid|voided`,
   `payment.received`, `customer.updated`, `journal.posted`, `bank_transaction.categorized`.

**Framework effort:** 3 ew (tables, interface, inbox, outbox, UI shell). Depends on queue/cron (03 C2/C3).

---

## 2. Payments & collections (P0 for revenue impact)

| Option | What it gives | Pricing ballpark | Notes | Fit |
|---|---|---|---|---|
| **Razorpay** (Payment Gateway + Payment Links + UPI) | Standard payment links (partial payments supported), UPI payment links, reminders, bulk upload, webhooks | Domestic **2% + 18% GST** on cards/UPI/netbanking/wallets, no setup/AMC fee as published [S23]; check live page (blog vs docs wording differs) | UPI *collect* flow is deprecated – use UPI **intent** [S25]; payment links standard vs UPI link feature differences [S24] | **Recommended first gateway** (India default, best docs) |
| **Cashfree** | PG, payment links, auto-collect virtual accounts (bank-transfer reconciliation), payouts | not captured in research (verify) | Virtual accounts per customer make NEFT/RTGS receipts auto-reconcile – valuable for B2B invoices | Second gateway; strong for B2B |
| **PayU** | PG + links | not captured (verify) | – | Optional |
| **Stripe India** | International cards; invite-only/limited for Indian businesses *(verify current onboarding)* | not captured (verify) | Existing `config/services.php` stub; `transactions` table already scaffolded | Only for export invoices |
| **RazorpayX / bank APIs** | Vendor payouts (needs AP), current-account statements | verify | Phase 2 with vendor bills | Later |

**Design**: `PaymentGateway` connector (section 1). Flow: invoice → "Pay now" link (signed, expiring) → gateway page → webhook
`payment.captured` (HMAC-SHA256 verified with the webhook secret) → create `payments` row against the invoice (idempotent on
gateway payment id) → GL posting (`Dr Gateway clearing, Cr AR`; settlement later: `Dr Bank, Dr fees, Cr clearing` as designed
in docs/general-ledger/04-design.md). Reconciliation: pull settlement reports (Razorpay settlements API) nightly via cron; match
settlement lines to bank transactions in the bank module.
Also: partial payments, refunds → credit note (03 F1), payment reminders/dunning (7), tenant-specific keys (each company
connects its own gateway account; we never touch funds → no RBI PA licence on us).

Effort: **4 ew** (Razorpay + framework use), +2 ew per additional gateway. Depends on: queue, webhook inbox, GL clearing accounts.

---

## 3. Banking

| Option | Use | Cost / constraints | Notes |
|---|---|---|---|
| **Statement import (CSV/OFX/MT940/CAMT.053/Excel)** | Baseline for every bank | Free | Already designed in the GL work (`BankImportService`); add bank-specific CSV presets (HDFC, ICICI, SBI, Axis, Kotak, Yes) – 1.5 ew; presigned upload for files over 40 KB |
| **Account Aggregator (RBI-regulated, consent-based)** | Live feeds for Indian accounts | AA licence needs net-owned fund ≥ ₹2 crore for the aggregator itself [S15]; we would be an **FIU** (Financial Information User) – must be a regulated entity or work through a TSP/partner; 989 FIUs live and 17 AAs registered per the government page [S14] | Providers to evaluate: **Finvu, OneMoney, Setu (AA gateway), Perfios, Anumati**. Per-fetch pricing not found in research – get quotes. Realistic route: partner TSP (Setu/Finarkein/Perfios) so we don't need FIU status ourselves *(verify)* |
| **Plaid** | US/EU/CA bank feeds | Does not cover Indian banks | Keep as optional connector for foreign-entity customers (`PlaidClient` placeholder in GL contract) |
| **Direct bank APIs** (ICICI, HDFC, Yes Bank, Axis, RazorpayX, Open, Zoho-like "bank feeds") | Statement/real-time balance, payouts | Corporate onboarding per bank (weeks) | Only on demand by enterprise customers; use an aggregator like **Setu/Zwitch/Decentro** to avoid N integrations *(verify)* |
| **Virtual accounts** (Cashfree/Razorpay/Decentro) | Per-invoice/per-customer collection account → auto reconciliation | Per-VA monthly fee *(verify)* | Excellent for B2B receivables |

Effort: import presets 1.5 ew (P1), AA via partner 4–6 ew (P1), virtual accounts 2 ew (P2). Depends on: bank module, queue, KMS-encrypted tokens.

---

## 4. Statutory & tax (India)

| Integration | Why | Providers / pricing seen | Notes |
|---|---|---|---|
| **E-invoicing (IRP: IRN + signed QR)** | Mandatory above ₹5 crore aggregate turnover (rule as reported; confirm) [S4][S5] | ClearTax (API modes: GSP vs direct) [S21], Masters India [S22], Cygnet, IRIS, GSTZen [S20] – price points seen: ~₹1.2–₹20 per invoice depending on tier, ~₹2/invoice + licence, 18 paise/invoice for large packs, ~₹15,000 signer certificate [S20] *(secondary pages; verify)* | If an ERP is already registered with a GSP for e-way bill it can reuse that GSP for e-invoice [S20 page]. Need: IRN & QR on PDF; 24 h cancel window; schema validation; retry/queue; credit note e-invoice |
| **E-way bill** | Goods > ₹50,000; states set intra-state limits [S45] | same GSPs; Cygnet e-way support was reported missing in one ERP doc | Only if inventory/goods are added |
| **GST returns (GSTR-1, 3B) export + filing** | Replace Tally/Zoho dependency | JSON export first (offline tool/portal upload) [S49]; later GSP filing APIs (ClearTax, GSTZen, Masters India) | Verify current GSTN schemas and Aug-2026 API advisory (reported effective 1 Aug 2026) *(verify)* |
| **GSTIN validation/lookup** | Auto-fill name/address, detect cancelled GSTINs | GSP APIs (ClearTax/Masters India/Karza/Surepass), per-call ₹0.5–2 *(est.)* | Cache results; checksum validation is free |
| **TDS/TRACES, 26AS** | Reconcile TDS credit | Provider APIs (Karza/Zoho-style) *(verify)* | P2 |
| **Tally** | The default accounting tool of Indian CAs | Tally accepts XML on port 9000 or by file import; masters (ledgers under groups) must exist before vouchers; XML errors can fail silently – validate against a test company [S30][S31] | Deliver as **export file** (not live socket – our SaaS can't reach a customer's LAN); optional Windows "TUC Book Tally Bridge" agent later |
| **Zoho Books / QuickBooks** | Migration & CA collaboration | CSV exports, or their REST APIs for migration | Mostly one-way export/import tools |

Effort: e-invoice **5–7 ew**; GSTR export **6–8 ew**; Tally export **3 ew**; GSTIN lookup **0.5 ew**. P1 (e-invoice P0 when a customer crosses the threshold).

---

## 5. Messaging & email

| Channel | Provider | Pricing ballpark | Compliance notes |
|---|---|---|---|
| **Transactional email** | **Amazon SES** (ap-south-1), SendGrid, Postmark, Resend | SES ≈ **US$0.10 per 1,000** emails (à-la-carte) [S42] | **DKIM + SPF alignment, DMARC** (`p=none` minimum), one-click unsubscribe for bulk, spam complaints < 0.1%, bounce/complaint webhooks (SNS) to suppress addresses [S43]. Custom MAIL FROM domain per tenant (white-label sender) is an enterprise ask |
| **Inbound email parsing** | SES inbound → S3 → queue, or Postmark inbound | similar | "Forward the vendor bill to bills@tenant.tucbook…" → creates draft bill (needs AP + OCR) |
| **WhatsApp Business API** | Meta Cloud API directly or BSP (Gupshup, Wati, AiSensy, Twilio, Sinch) | Meta per-message since 1 Jul 2025; third-party sources list India **marketing ≈ ₹1.09**, **utility/authentication ≈ ₹0.145** per message, service messages free up to 1,000/number/month (rule from Oct 2026 per one source); BSPs add platform fees/markups *(verify on Meta's India rate card)* [S26][S27] | Template pre-approval; opt-in capture (also a DPDP consent record). Use for invoice sent, payment reminder, receipt |
| **SMS (DLT)** | MSG91, Gupshup, Kaleyra, Twilio | ≈₹0.15–0.25/SMS *(est.)* | TRAI DLT registration of sender ID and templates; OTP flows |
| **Slack/Teams/Google Chat** | Webhooks/apps | Free | Notifications: invoice paid, overdue digest |
| **Push** | FCM/APNs via Expo | Free | Mobile app (docs/mobile) |

Effort: SES + bounce handling **1.5 ew (P0)**, WhatsApp **3 ew (P1)**, SMS DLT **1.5 ew**, Slack/Teams **1 ew**. Depends on queue + webhook inbox.

---

## 6. Identity & workspace

| Integration | Notes | Effort |
|---|---|---|
| Google / Microsoft sign-in (OIDC) | Socialite providers; link to existing email | 1 ew |
| Enterprise SSO SAML/OIDC (Okta, Entra) | `creativecrafts/laravel-sso`, `jeffersongoncalves/laravel-saml2`, or WorkOS/SSOJet [S35][S36][S37] | 3–4 ew |
| SCIM provisioning | WorkOS Directory Sync or own `/scim/v2` | 3 ew (P2) |
| Google/Outlook Calendar | Due-date and payment-promise reminders | 1.5 ew (P2) |
| Google Drive/OneDrive/Dropbox attachments | Storage connectors (Dropbox driver already in composer) | 1 ew each (P2) |

---

## 7. Business apps & automation

| Integration | Use | Effort / priority |
|---|---|---|
| **CRM** – HubSpot, Zoho CRM, Salesforce | Deal won → draft invoice; sync customers | 2 ew each (P2) |
| **Helpdesk – TucDesk (own), Freshdesk, Zendesk** | Show customer's open invoices in tickets; ticket → quote | 1.5 ew (P2) |
| **Payroll/HR** (Zoho Payroll, Razorpay Payroll) | Journal import | P2 |
| **E-commerce/POS** (Shopify, WooCommerce) | Orders → invoices (GST-aware) | 3 ew (P2) |
| **Zapier / Make / n8n** | Needs public API + webhooks (section 8); publish a Zapier app *(Zapier requires an approved integration)* | 2 ew after API (P2) |
| **E-sign** – Digio, Leegality, Zoho Sign, DocuSign | Quote acceptance / contracts with Aadhaar eSign | 2 ew (P2) |
| **OCR for bills & receipts** – Google Document AI, AWS Textract, Azure Form Recognizer, India-specific (Veryfi/Klippa/ Zoho-style) | Auto-create expenses/bills; pricing per page (≈US$1.5–10 per 1,000 pages *(est.)*) | 3 ew (P2) |

---

## 8. Public API, webhooks, MCP (platform openness)

| Item | Design | Effort | Pri |
|---|---|---|---|
| **REST API v1 (public)** | Stable subset of `/api/v1` with resource-based auth via **API keys** (hashed, scoped, per company, rotation, last-used), idempotency keys, cursor pagination, rate limits per key (e.g. 60/min default) | 3–4 ew | P1 |
| **OpenAPI 3.1 spec** | Generate with `dedoc/scramble` (or Scribe), publish at `/docs/api` (Redoc/Stoplight), contract tests in CI; mobile contract run (docs/mobile/api-contract-run.txt) reuses it | 1 ew | P1 |
| **Outbound webhooks** | Subscriptions per company (`events[]`, URL, secret), `X-TucBook-Signature: t=…,v1=hmac_sha256`, 5-minute replay window, retries (exponential up to 24 h), delivery log + manual replay, auto-disable after N failures | 2 ew | P1 |
| **MCP server** | Expose read/write tools (list invoices, create draft invoice, categorize bank transaction) over MCP with per-key scopes and human-confirmation for writes; mirrors the AI work in docs/ai-enterprise (other documents) | 2 ew | P2 |
| **Sandbox tenant** | Demo company with seeded data + test keys | 1 ew | P1 |
| **Developer portal** | Docs, changelog, status, SDK snippets (curl/JS/Python) | 1.5 ew | P2 |

Versioning policy: `/v1` frozen for 12 months after `/v2`; additive changes only; deprecation headers (`Sunset`, `Deprecation`).

---

## 9. Storage & files

| Item | State | Recommendation |
|---|---|---|
| Object storage | Cloudflare R2 (private bucket `pth-crm`), served through `/storage/{path}` PHP route (subject to 4.5 MB response and cold-start cost) | Serve via short-lived signed URLs or a Cloudflare Worker/custom domain instead of proxying through PHP; virus scan (ClamAV Lambda/Cloudflare) for portal uploads |
| Uploads | 64 KB edge limit forced client-side compression (36–48 KB) | Presigned direct upload (1a); keep compression for logos only |
| Backups | Encrypted export to R2 | Second copy in another provider/region; object lock for WORM retention |
| Documents | Attachments on invoices/expenses missing | Attachment model with direct upload + OCR hook |

---

## 10. Recommended integration sequence

1. **Now (0–6 weeks)**: framework + webhook inbox (3 ew), SES + bounces (1.5), presigned uploads (1.5), Razorpay links + webhook + reconciliation (4), cron/queue prerequisites.
2. **Next (6–16 weeks)**: public API + OpenAPI + keys + webhooks (6), Tally export (3), GSTR-1/3B JSON (6–8), bank import presets (1.5), WhatsApp (3), SSO (3–4).
3. **Later (16+ weeks)**: e-invoicing via GSP (5–7, earlier on customer demand), AA bank feeds via partner (4–6), CRM/helpdesk/Zapier/MCP/e-sign/OCR (≈2 each), e-way bill if inventory ships.

## 11. Vendor due-diligence checklist (use for every connector)

DPA and subprocessor list; data location; uptime SLA; webhook signature scheme & retry policy; sandbox availability; rate limits;
pricing at 10× volume; exit/export path; India support hours; security attestations (ISO 27001/SOC 2); RBI/NPCI/GSTN
accreditation as applicable (GSP must be GSTN-empanelled *(verify list)*).
