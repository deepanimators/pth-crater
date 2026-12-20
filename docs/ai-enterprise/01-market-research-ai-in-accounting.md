# 01 – Market research: how accounting platforms use AI (and what an Indian-SME invoicing SaaS should copy)

Research date: 20 Dec 2026. Method: web search (standard-mode queries, ~30), no page fetches (only search-result summaries were available), plus a read of this repository and `docs/general-ledger/*`.
Companion file: [`01-feature-catalogue.csv`](01-feature-catalogue.csv) (one row per vendor × capability, with confidence flag).

> **How to read confidence.** Almost every performance number below is a **vendor claim** (V). A few are from third-party / academic sources (T). Nothing here is an independent head-to-head benchmark on Indian GST invoices. Where a claim could not be confirmed it is marked **[unverified]**. Several sources are dated in late 2026 and some dates conflict between sources; verify any date or price against the vendor's own page before you build a business case on it.

---

## 1. Executive summary

1. **AI in accounting has moved from "chat assistant" (2023-24) to "agents that do the work and ask for approval" (2025-26).** Intuit (QuickBooks agents), Xero (JAX superagent), Zoho (Zia agents), Sage (Finance Intelligence agent), NetSuite (Autonomous Close), Digits (agentic ledger) all converged on the same shape: *an agent proposes or performs a bounded task, a human approves, everything is logged*.
2. **The things that are table stakes now** are: receipt/invoice capture with LLM-OCR, bank-transaction categorisation suggestions, "ask a question about my books" chat, overdue-invoice insights and payment reminders. **Differentiators**: reconciliation agents with an approval queue, autonomous close/continuous close, policy-checking agents (Ramp), cash-flow forecasting, WhatsApp/SMS-native capture (Refrens, Xero beta), and exposing your data to the customer's own AI via **MCP** (Xero, Zoho Books, FreshBooks, Intuit).
3. **Pricing pattern:** big vendors **bundle** AI into existing tiers (Intuit Intelligence "no additional cost" on paid QBO per Intuit's SG page; Xero JAX free during beta; Oracle finance agents "no additional cost"); specialist AP tools charge per invoice/seat. Nobody in the SME segment sells "AI" as a standalone paid add-on any more except receipt scanning (Wave, ~US$8-16/month, sources conflict).
4. **Biggest real risks for us:** (a) wrong numbers presented confidently (hallucination / bad joins), (b) tenant data leaking through a shared prompt/context, (c) **prompt injection through uploaded invoices/PDFs/bank narrations**, (d) India compliance: **DPDP Rules 2025**, GST audit trail / edit-log rule (Companies (Accounts) Rules 3(1) proviso, FY 2023-24 onward), RBI payment-data localisation if we ever touch payment data, (e) cost and latency on a serverless host with a 64 KB request body limit and 300 s function limit.
5. **Recommendation in one line:** ship a *governed, tool-calling* assistant (LLM picks from a fixed set of read-only tools over our own API/ledger; never free-form SQL), add *LLM-vision invoice/receipt capture into a review queue*, *bank-line categorisation with rules + LLM suggestions into the ledger-backed approval queue* (this plugs straight into the General Ledger being built), *collections reminders* (WhatsApp/email), and an **MCP server** — in that order — all behind per-tenant feature flags, an audit log, and an India-region model endpoint. Details in §8; see also `02-ai-architecture-and-use-cases.md` and `02-adr-ai-platform.md` in this folder (written by other tasks; not reviewed here).

---

## 2. Baseline: what *this* platform has today (grounding)

Verified from the repo and `docs/general-ledger/01-current-state.md` (20 Dec 2026):

| Area | State |
|---|---|
| Product | Laravel 8 + Vue 3 SPA, Postgres 18 on Neon, Vercel serverless (vercel-php 0.5.5 / PHP 8.1), R2 for files, mobile app (Expo/React Native) in `mobile/`. Brand: **TUC Book** by TUC Now Solutions. |
| Documents | Customers (+ contacts, per-customer Bill of Supply), items, estimates, invoices (GST: CGST/SGST/GST18), payments (108), expenses (3, no GST/vendor), recurring invoices, PDF templates, email send with PDF, multi-tenant (2 companies today). |
| Ledger | **Not yet** — being built (`docs/general-ledger/CONTRACT.md`): chart of accounts, journals, bank accounts/transactions, categorisation rules, reports. |
| AI | **None.** No LLM SDK, no embeddings, no OCR, no AI tables (repo grep for LLM/OpenAI/Anthropic/Gemini found only unrelated substrings). |
| Background work | `QUEUE_CONNECTION=sync`, `CACHE_DRIVER=array`, session in cookie, **no real queue or scheduler on Vercel** (Crater's artisan schedule such as invoice-overdue checks and recurring invoices has no cron runner configured — a prerequisite for any proactive agent). |
| Hosting limits that shape the design | 300 s max function duration, 4.5 MB response cap, **request bodies > ~64 KB rejected with 403 by the edge** (so file uploads must go direct-to-storage or be client-compressed), read-only FS (`/tmp` only), no outbound long-lived workers. |
| Security posture | Sanctum cookie/token auth, Bouncer roles; owner-only pattern (`isOwner()`); no audit log table; no field-level edit log (relevant to MCA audit-trail rule); backups now encrypted to R2. |
| Assets that make AI cheap to add | Clean REST API with resources per entity (also used by the mobile app); all money in minor units; GL contract with posting service and categorisation-rule table; email log; custom fields; R2 object storage. |

---

## 3. Vendor-by-vendor findings

Legend: **V** = vendor source, **T** = third-party/academic source. Dates are the dates in the sources.

### 3.1 Intuit QuickBooks — *Intuit Assist → Intuit Intelligence + "virtual team of AI agents"*
- 1 Jul 2025: Intuit announced proactive AI agents for QuickBooks Online (US first): agents manage leads, track payments, send invoices, reconcile books, categorise transactions and flag errors; users review/approve; a "business feed" summarises what agents did. Later additions: Payroll agent, Sales Tax agent, enhanced Payments agent, Finance/Accounting/Projects agents; UK launch 20 Nov 2025; Canada release. (V: [Intuit press release](https://investors.intuit.com/news-events/press-releases/detail/1258/intuit-introduces-ground-breaking-virtual-team-of-ai-agents-to-fuel-growth-for-businesses), [QuickBooks agents page](https://quickbooks.intuit.com/r/product-update/innovation-agentic-ai-2025/), [help article](https://quickbooks.intuit.com/learn-support/en-us/help-article/alerts-notifications/innovations-ai-agents-coming-quickbooks-online/L3AxZPc8R_US_en_US))
- "Intuit Intelligence" = unified "Ask anything" layer across payments, payroll, accounting, tax; availability described as coming soon on some pages and rolling out on others [timing unverified]. (V: [Fortune](https://fortune.com/article/intuit-intelligence/))
- Packaging: an Intuit **Singapore** page says Intuit Intelligence incl. agents is currently at no additional cost; QBO pricing page ties reconciliation/customer agents to Plus and project agent to Advanced; July 2025 list prices US$38/75/115/275 per month (T: [NerdWallet](https://www.nerdwallet.com/article/small-business/business-software/how-much-does-quickbooks-cost), V: [QBO pricing](https://quickbooks.intuit.com/pricing/)). US terms need checking.
- Claims: "saves up to 12 hours a month" (Intuit survey, **V**). English-only at launch.
- Human-in-the-loop: yes, approve/review; activity feed.
- MCP: a QuickBooks Online MCP server is reported as official by a third-party review, **not confirmed from Intuit's own site** (T: [DEV Community review](https://dev.to/grove_chatforest/accounting-bookkeeping-mcp-servers-quickbooks-xero-zoho-books-beancount-and-more-2kgg)).

### 3.2 Xero — *JAX (Just Ask Xero)*
- Beta from March 2025 (create invoices/quotes by SMS/WhatsApp, forwarded email → quote, help Q&A); Sept 2025 "AI financial superagent" coordinating multiple agents; planned automation of reconciliation, data entry, getting paid; proprietary **"JAX Assure"** control layer claimed to improve accuracy vs LLM-only (V: [Xero media release](https://www.xero.com/media-releases/xeros-ai-financial-superagent-jax-launches-powerful-new-features/), [JAX page](https://www.xero.com/jax/)).
- Packaging: free to subscribers during beta; Xero reserves right to change pricing; respects user permissions (can only see what the user can see). Price rises on plans in 2025-26 (T: [UHY](https://www.uhy-uk.com/insights/xero-price-changes-2025), others) — correlation with AI is Xero's "more value in higher plans" statement (V).
- **Data/API stance:** Dec 2025 reports: new usage-based API fees and a ban on using API data to train AI/ML models (T: [AccountingWEB](https://www.accountingweb.co.uk/tech/accounting-software/xeros-api-shift-who-owns-the-accounting-data)) — relevant if we ever integrate with Xero and a warning about how vendors treat data rights.
- MCP: official `XeroAPI/xero-mcp-server` (MIT) — contacts, chart of accounts, invoices, OAuth2 (V: [mcpservers.org listing](https://mcpservers.org/servers/XeroAPI/xero-mcp-server)).

### 3.3 Zoho Books / Zoho Finance — *Zia*
- "Ask Zia" chat (e.g. "how many invoices are overdue this week?", P&L status), creates transactions in the background; AI-assisted **bank categorisation** (customer/vendor/account suggestions; documented as **Early Access**); invoice insights (overdue/outstanding, reminders); admin chooses provider/model under *AI Preferences*; some features enabled on request (V: [Zoho Books AI help (IN)](https://www.zoho.com/in/books/help/ai-features/ai-features.md)).
- May 2026 release notes: AI custom-field types (Image-to-Text, Keyword Extraction, Sentiment) (V: [Zoho community update](https://help.zoho.com/portal/en-gb/community/topic/zoho-books-product-updates-may-2026?page=1)). Zia Invoice Agent flags overdue invoices; AI-assisted reconciliation suggests ledger mappings (V: Zoho blog/academy).
- **India:** Zoho Books is a GST Suvidha Provider (file returns from the product), e-invoice IRN+QR, supports GSTN **Invoice Management System** accept/reject for ITC (V: [Zoho Books India](https://www.zoho.com/in/books/powerful-accounting-software/)). Whether purchase-invoice AI scanning is shipped in India is **unclear** (user requests exist; docs not found).
- MCP: official Zoho Books MCP (admin approval before actions) (V: [Zoho blog](https://www.zoho.com/blog/books/model-context-protocol-accounting-software.html)).

### 3.4 FreshBooks
- Read-only ChatGPT plugin (free add-on), later an Anthropic **MCP connector** (press release dated Sept 2026 per search listing); non-AI 2025 features include audit log report and financial lock (V: [FreshBooks MCP release](https://www.freshbooks.com/press/releases/freshbooks-anthropicmcpconnector), [ChatGPT](https://www.freshbooks.com/ai/chatgpt)). Strategy = **"bring your own AI"** instead of building a proprietary copilot.

### 3.5 Sage — *Sage Copilot / Intacct agents*
- Copilot GA to early adopters Dec 2024; variance analysis GA Feb 2025; Finance Intelligence Agent announced Nov 2025 (US/UK early adopters Dec 2025); agents for Close, AP, Time, Assurance; **"agents always require user approval"**; Agent Marketplace + AI Workspaces (Nov 2026 release) (V: [Sage press](https://www.sage.com/en-us/news/press-releases/2025/11/sage-announces-finance-intelligence-agent-to-power-high-performance-finance-teams/), [Sage Copilot](https://www.sage.com/en-us/sage-copilot/), [Intacct vision 2026](https://www.sage.com/en-us/news/press-releases/2026/11/sage-intacct-sets-out-its-vision-for-an-agentic-finance-platform-with-ai-workspaces/)).

### 3.6 Oracle NetSuite / Fusion
- NetSuite Next (Oct 2025): agentic workflows for reconciliations and close; Autonomous Close (exception-management agent, close-management agent), SuiteAgent framework to build own agents; customer claims of close from ~20 days to 2-3 (V, not verified). Oracle Fusion finance agents included at no extra cost (V: [Oracle press](https://www.oracle.com/news/announcement/ai-world-oracle-ai-agents-help-finance-leaders-accelerate-business-insights-and-boost-efficiency-2025-10-15/)). Analyst view: "zero-day close" is roadmap, customer results thin, close is hard to hand to agents (T: [Futurum](https://futurumgroup.com/insights/netsuite-autonomous-suite-is-zero-day-close-real-or-roadmap/), [CIO](https://www.cio.com/article/4131284/netsuite-touts-ai-driven-finance-transformation-but-analysts-urge-caution.html)).

### 3.7 SAP — not researched in depth (search budget); treat as enterprise-only, out of scope for SME comparison. **[gap]**

### 3.8 Odoo and ERPNext/Frappe
- **Odoo:** native *document digitization* (OCR + AI) for vendor bills uses Odoo's paid IAP credits; many third-party modules offer Tesseract/OpenAI/own-model alternatives (V/T: [Odoo docs](https://www.odoo.com/documentation/18.0/applications/finance/accounting/vendor_bills/invoice_digitization.html), Odoo Apps listings).
- **ERPNext:** no official native assistant found; community apps — *changAI* (RAG chatbot, MIT), *Ask ALYF* (uses existing role permissions, extracts structured data from PDFs/images), *Frappe Assistant Core* (free MCP server for Claude/ChatGPT, AGPL), Noviz AI (managed multi-tenant) (T: [Frappe Cloud marketplace](https://cloud.frappe.io/marketplace/apps/frappe_assistant_core), [Frappe forum](https://discuss.frappe.io/t/open-source-erpnext-ai-assistant-with-permission-aware-queries/164109)). Lesson: **permission-aware** querying is the community's selling point.

### 3.9 Wave
- Receipts add-on (OCR+AI; price figures conflict: US$8, US$11/96 yr, US$16) with mobile capture/email forwarding; one G2 review says AI categorisation "requires too much manual correction" (T: [eWEEK](https://www.eweek.com/artificial-intelligence/best-receipt-scanner-apps/), [G2 review](https://www.g2.com/survey_responses/wave-receipts-review-4509978)). No official 2025 AI announcement found.

### 3.10 Expense/spend: Ramp, Brex, Expensify
- **Ramp Policy Agent** (Ramp Plus): reads the company's written expense policy and checks every card transaction/reimbursement; Ramp claims ~85% fewer manual reviews with 99%+ accuracy and 7x (or 15x on another page) more out-of-policy spend caught vs rules (V — conflicting figures: [Ramp policy agent](https://ramp.com/blog/ramp-policy-agent-ga-launch), [overview](https://support.ramp.com/policy-agent-overview)). LLM-based receipt OCR.
- Expensify SmartScan (date/amount/merchant), report-level policy flags; Brex auto-generated receipts/memos and rule-based approval routing (V comparison pages; no independent accuracy data).

### 3.11 AP automation: Vic.ai, Stampli, Tipalti, BILL
- Vic.ai: ">99% accuracy" (V), third-party range 97-99%; Stampli "Billy" three-way matching 97-100% (V) but a third-party report says new deployments start at 40-60% and reach 70-80% by day 90 (T, uncertain provenance); Tipalti 96.8% field-level on 50 complex invoices in 28-30 s (T test); Stampli argues "touchless AP is a myth" (V, competitive). **Lesson: quote accuracy on your own sample; expect a learning curve; keep humans on exceptions.**

### 3.12 Autonomous bookkeeping: Digits, Pilot, Docyt
- **Digits**: "Autonomous/Agentic General Ledger" (Mar 2025; agents inside the ledger, 2026). Claims 97.8% production categorisation accuracy; 2026 internal benchmark of 17,792 transactions: **93.5% for the ledger vs <73% for any frontier LLM tested**; ~95% of transactions posted without human touch; beat 12 outsourced accountants 97.8% vs 79.1% (V, self-reported: [Accounting Today](https://www.accountingtoday.com/news/digits-says-its-new-ai-agents-can-automate-95-of-bookkeeping-tasks), [Digits blog](https://digits.com/blog/introducing-digits-accounting-agents/)). Takeaway for us: **raw LLM categorisation is not enough; accuracy comes from the ledger context (history, rules, vendor memory)** — exactly what our GL + `categorization_rules` can supply.
- **Pilot**: human-reviewed, QuickBooks-based service (V comparison page). **Docyt**: no usable results found **[gap]**.

### 3.13 India-specific
| Vendor | What was found | Confidence |
|---|---|---|
| **TallyPrime 7.x** | AI-assisted invoice → voucher ("Docs by Ira" document processing), ledger prediction/voucher-type suggestion/narration auto-fill (V + promotional reseller blogs), Schedule III statements, bank integrations, smarter GST compliance; third-party AI add-ons (Qosh, VouchrIt, Vyapar TaxOne/Suvit) ([Tally AI](https://tallysolutions.com/accounting-software/ai-accounting-software/), [7.1 notes](https://tallysolutions.com/?p=201730)). Some reseller blogs list scanning as "future possibility" → **partly unverified**. | Med |
| **Zoho Books India** | See §3.3. GSP, e-invoice, IMS; AI limited to Zia chat/categorisation/insights. | Med-High |
| **Refrens** | "Refrens Eagle": forward bills to a dedicated **WhatsApp** number → AI scans and adds for review; FREYA assistant answers questions on live books; AI on WhatsApp without login (V: [Refrens announcement](https://feedback.refrens.com/announcements/automatically-scan-bills-received-on-whatsapp-with-refrens-ai)). | Med (V) |
| **Vyapar** | "Vyapar AI" launched by HDFC Bank (Global Fintech Fest, 2026): conversational multilingual layer for MSMEs; Vyapar claims >2M merchants (V: [HDFC blog](https://www.hdfc.bank.in/blogs/expert-talks/hdfc-bank-launches-vyapar-ai-to-simplify-digital-business)). Feature list not found. | Low-Med |
| **myBillBook** | Purchase-bill capture from photo; no AI claims found (a competitor says it has none). | Low |
| **Khatabook, ClearTax, GSTZen, Masters India** | **No usable results.** Marked as gap — need a dedicated follow-up. | — |
| **GST portal / Account Aggregator** | GSTN is an FIP on RBI's **Account Aggregator** framework; consent-based fetch of GSTR-1/3B for cash-flow underwriting (T: [Setu](https://setu.co/blog/the-gst-data-tale-on-account-aggregator), [Sahamati](https://sahamati.org.in/?p=1258834)); coverage patchy, most lenders still use direct GSP APIs. | Med |

---

## 4. Capability-by-capability analysis

For each: **who** · **how it works** · **reported results** · **packaging** · **privacy/risks**. (Full row-level data in the CSV.)

### 4.1 Copilot chat over your books ("ask a question")
- **Who:** Intuit (Ask anything), Xero JAX, Zoho Zia, Sage Copilot, FreshBooks (via ChatGPT/MCP), Refrens FREYA, Vyapar AI, ERPNext community assistants.
- **How:** LLM + *tools* (fixed set of read operations) or retrieval over help docs; strongest designs run the query through a **governed semantic layer** instead of free-form SQL. Research: the *presence of a semantic-layer document* explained "essentially all" accuracy variance across three frontier models, and a semantic-only prompt still violated row-level security on 35-47% of questions until a code-level validation/retry loop was added (T: [arXiv 2604.25149](https://arxiv.org/abs/2604.25149), [GROUND paper](https://arxiv.org/pdf/2608.26157) — second paper checked from one excerpt only). dbt/M1 case: LLM emits a *metric request*, deterministic layer produces SQL (V).
- **Results:** no independent accuracy numbers for vendor copilots.
- **Packaging:** bundled/free (Xero beta, Intuit, Zoho on request, Sage Copilot early adopters).
- **Privacy/risk:** permission inheritance (Xero: only data the user may see). Wrong joins give plausible wrong numbers.

### 4.2 Natural-language reports and insights
- Overdue/outstanding summaries, P&L Q&A (Zoho, Intuit Advanced Reporting/KPI library, Sage variance analysis GA Feb 2025). Implementation = pre-built reports + NL front end. **Cheapest win for us** because our GL reports are deterministic.

### 4.3 Invoice and receipt extraction (LLM vision / IDP)
- **Who:** Ramp/Expensify/Brex (receipts), Vic.ai/Stampli/Tipalti/BILL (AP), Odoo digitization, Tally "Docs by Ira", Refrens Eagle (WhatsApp), Wave Receipts, Xero (forwarded email → quote).
- **How:** OCR → fields (header, tax IDs, line items) → *review queue* → post. Modern approach is multimodal LLM with a JSON schema.
- **Benchmarks (T):** an Aug 2025 academic study of 8 multimodal models (GPT-5, Gemini 2.5, Gemma 3) found multimodal vision generally beat text-parsing pipelines, results vary by model and document ([arXiv 2509.04469](https://arxiv.org/abs/2509.04469)); a single-author blog benchmark found Textract/GPT-4o/Gemini close (~90-91%) on invoice-level fields and separated on **line-item tables** (low reliability, [HackerNoon](https://hackernoon.com/the-best-ai-models-for-invoice-processing-benchmark-comparisons)); a vendor-run test found Claude Sonnet 3.5 top overall (old model, vendor sells IDP, [AIMultiple](https://aimultiple.com/invoice-ocr)). **No apples-to-apples current benchmark exists → run our own eval on 200+ real Indian GST invoices.**
- **Indian specifics:** GSTIN validation (15-char checksum), HSN/SAC, CGST/SGST vs IGST by place of supply, e-invoice QR (decode the QR for ground truth), multi-language. These let us **verify** LLM output with deterministic checks, which most global tools cannot.
- **Packaging:** bundled in expense/AP tools; Odoo charges IAP credits.

### 4.4 Bank-feed categorisation and reconciliation matching
- **Who:** Zoho (suggest category/customer/account; Early Access), Intuit (reconciliation + categorise agents, Plus tier), Xero (AI auto-reconcile reported to graduate from beta in 2026 — T tracker, unverified), Digits (ledger-harnessed), Wave (users say weak), Plaid Enrich/PFC taxonomy (confidence_level per transaction, ~95% typical category fill rate, V).
- **How:** (1) deterministic rules and remembered payee→account mappings, (2) exact/fuzzy matching to open invoices/bills by amount/date/reference (India: **UTR/reference in narration** is key, but extraction is uneven across banks), (3) LLM/classifier suggests account with confidence, (4) human accepts in bulk.
- **Results:** Digits 93.5-97.8% (self-reported); others unpublished.
- **Our fit:** the GL contract already has `bank_transactions`, `categorization_rules`, `status` workflow → add *suggestion + confidence* columns later.

### 4.5 Cash-flow forecasting
- Float (direct-method rolling forecast from Xero/QBO/FreeAgent, one-way sync), Pulse (AI-assisted manual), Flowsense (90-day forecast, anomalies); no independent accuracy data (T: [Float AI info page](https://floatapp.com/ai-info-page), roundups). For us: **statistical, not LLM** — use invoice due dates + historical days-to-pay per customer; LLM only to *explain* the result.

### 4.6 Collections / dunning agents
- HighRadius, Tesorio (V: 30% DSO reduction, "33-day average" listed), Kolleno; Intuit Customer Hub/Payments agents; Zoho Zia Invoice Agent. All DSO figures are vendor case studies; advice common to Zuora/Kolleno: segment by value/risk, human outreach for large accounts. SME-friendly version = **polite reminder sequences via email + WhatsApp** with payment link, tone tuned per customer; WhatsApp pricing is now **per template message** since 1 Jul 2025 (India: marketing ≈ 7.5× utility; third-party rate listings conflict — check Meta's rate card: [Meta pricing](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing)).

### 4.7 Anomaly, fraud and duplicate detection
- Ramp (policy agent), NetSuite exception-management agent, Intuit "flag potential errors". Duplicate-invoice detection is classical (vendor+amount+date+number hashing) and needs no LLM. Fraud via **invoice prompt injection / bank-detail swap** is the new risk (see §6).

### 4.8 GST / TDS compliance assistant (India)
- Facts that bound the product: e-invoice (IRN) is mandatory above a turnover threshold (₹5 crore in several 2026 sources; one source says ₹2 crore — **[unverified]**, check CBIC); **GSTR-2B** is the basis for ITC (Rule 36(4) omitted) and GSTN's **Invoice Management System** lets buyers accept/reject/pend invoices (Zoho supports it) (T: [Tally e-invoicing 2026](https://tallysolutions.com/business-guides/e-invoicing-compliance-rules-in-2026/), [GSTR-2B](https://tallysolutions.com/gst/gstr-2b-reconciliation-mismatches-how-to-fix/)).
- AI opportunities: GSTR-2B vs purchase-register reconciliation with fuzzy matching; HSN/SAC and rate suggestion; place-of-supply check; plain-language explanations of notices. We found **no authoritative public data on ClearTax/Masters India/GSTZen AI features** — follow-up needed.

### 4.9 Tax-code / account suggestion
- Tally (ledger prediction), Zoho (account/vendor suggestion), Intuit Sales Tax agent. Same engine as 4.4 with an HSN/SAC → GST-rate lookup table (deterministic).

### 4.10 PO / contract matching (three-way match)
- Stampli Billy, Tipalti, Vic.ai. We have no purchase orders or bills (AP) module → **out of scope until AP exists** (listed in GL roadmap).

### 4.11 Voice / WhatsApp / SMS interfaces
- Xero beta (invoice by SMS/WhatsApp, email → quote), Refrens (WhatsApp bill capture, chat without login), Vyapar AI (multilingual). In India WhatsApp is the dominant channel → highest-leverage interface for SMEs. Requires WhatsApp Business Platform onboarding (BSP), opt-in, template approval, and per-message cost.

### 4.12 MCP servers / agent APIs
- Official: Xero (`XeroAPI/xero-mcp-server`, MIT), Zoho Books MCP (admin approval before actions), FreshBooks MCP connector, Intuit (reported), Frappe Assistant Core (open source), Apideck unified MCP (third-party). Pattern: **read-heavy tools, writes behind approval, OAuth/PAT scoped per user and tenant**. Cheap for us: our REST API already exists; add a thin MCP wrapper with token scopes.

### 4.13 Autonomous / continuous close
- NetSuite Autonomous Close, Sage Close agent, Digits "continuous close". Overclaimed today (T analysts) and needs a mature ledger — **roadmap, not now**.

---

## 5. Table stakes vs differentiators vs hype (as of Dec 2026)

| Tier | Capabilities |
|---|---|
| **Table stakes** (customers will expect) | Receipt/invoice capture to a draft; categorisation *suggestions*; chat Q&A on own data; overdue insights + reminders; email-to-document; role-aware answers; audit trail of AI actions |
| **Differentiators** | Reconciliation agent with approval queue; WhatsApp-native capture and collections; policy/anomaly agent; GST/IMS/2B reconciliation; cash-flow forecast with scenarios; MCP / bring-your-own-AI; multilingual (Hindi/Tamil etc.) voice |
| **Hype / immature** | "Fully autonomous bookkeeping" (best claim ~93-98% self-reported, still needs review); "zero-day close"; "touchless AP" (competitors dispute it); 99%+ OCR claims without sample-based proof; LLM free-form text-to-SQL for finance |

---

## 6. Risk register (with mitigations)

| # | Risk | Why it matters here | Mitigation |
|---|---|---|---|
| R1 | **Hallucinated or wrong numbers** | Finance answers get acted on; plausible-wrong joins are the main failure mode (T: text-to-SQL surveys) | Tool-calling over fixed reports/APIs only; show the *source report + filters* with every number; no LLM arithmetic (compute server-side); golden-question test suite; "I don't know" path |
| R2 | **Tenant isolation** | Multi-tenant SaaS: one leaked row is a breach | Company scope enforced in code at tool layer (never in prompt); per-request context contains one tenant only; no cross-tenant caches/embeddings; row-level security test suite; log tenant id on every AI call |
| R3 | **Prompt injection via documents** (invoice PDFs, bank narrations, email bodies) | Documented attack: hidden text instructs the agent to change a vendor's bank account; OWASP lists prompt injection as LLM01 (T: [A2AS paper](https://arxiv.org/pdf/2510.13825), [demiliani](https://demiliani.com/2026/11/13/ai-and-prompt-injections-the-invoice-that-approves-itself/), [Snyk](https://snyk.io/de/articles/prompt-injection-exploits-invisible-pdf-text-to-pass-credit-score-analysis/)). The "73% of deployments affected" figure circulating is **unverified** | Treat document text as data (delimiter tags); extraction agents have **no tools** and return JSON only; writes require human confirmation for bank accounts, amounts, tax IDs; strip hidden/zero-size text before the LLM; output schema validation; deterministic cross-checks (GSTIN checksum, totals = sum of lines) |
| R4 | **DPDP Act 2023 + DPDP Rules 2025** | Rules notified 13/14 Nov 2025 with staggered commencement; 18-month window to ~13 May 2027 for main duties; penalties up to ₹250 crore for failing reasonable security safeguards (T: [PIB](https://pib.gov.in/PressReleasePage.aspx?PRID=2190655), [EY](https://www.ey.com/en_in/insights/cybersecurity/transforming-data-privacy-digital-personal-data-protection-rules-2025), [Khaitan](https://www.khaitanco.com/sites/default/files/2025-11/ERGO%20-%20Digital%20Personal%20%20Data%20Protection%20Rules%20-%2015%20November%202025.pdf)). We process customers' customers' personal data (names, emails, phones, GSTIN of proprietors) → we are a **processor**; our tenants are **fiduciaries**. *The processor/AI-specific reading is our inference — no source in this research spells it out; get legal advice.* | DPA with tenants; sub-processor list incl. the LLM provider; purpose limitation (no training on tenant data); retention/erasure hooks; breach process; consent/notice text for AI features; data-subject request tooling |
| R5 | **RBI payment-data localisation** | RBI 2018 directive: payment-system data stored only in India (cross-border foreign component may be copied abroad). Applies to payment system providers; relevant if we store gateway/UPI/card data beyond order metadata (T: [RBI FAQ](https://rbi.org.in/Commonperson/english/Scripts/FAQs.aspx?Id=2995)). One April 2026 item about a new notification could not be classified (restatement or new) — verify | Keep payment-instrument data at the gateway (Razorpay); don't send it to LLMs; use India-region compute where bank data is processed |
| R6 | **GST / MCA audit trail** | Companies (Accounts) Rules 3(1) proviso: accounting software must keep an **audit trail/edit log of each change to books of account that cannot be disabled**, effective FY starting on/after 1 Apr 2023; auditors report on it (Rule 11(g)); daily backups served in India (Rule 3(5)) (T: [Deloitte](https://www2.deloitte.com/in/en/pages/risk/articles/mandatory-accounting-audit-trail-feature.html), [Taxguru](https://taxguru.in/company-law/audit-trail-compliance-rule-3-1-rule-11-practitioners-guide.html)). **Not re-checked for post-2024 amendments.** AI-made postings must be attributable | Every AI-originated journal/edit carries actor=`ai:<agent>` + approver id + model/version + prompt hash; append-only; no silent deletes (void/reverse only, already in GL design) |
| R7 | **SOC 2 / ISO 27001 expectations** | Enterprise buyers and Indian banks/NBFCs ask for them; cost/time estimates from Indian vendors vary wildly (SOC 2 ≈ ₹5-25 lakh, ISO 27001 ≈ ₹3-15 lakh, 3-9 months incl. Type II observation window) (T vendor blogs: [TCSA](https://www.tcsa.in/resources/soc-2-vs-iso-27001-which-does-your-saas-need-first)). ISO 42001 (AI management) **not researched** | Design controls now (access logs, change management, vendor review); decide certification after first enterprise ask |
| R8 | **LLM data residency & vendor terms** | Claude inference now available *in India* via Amazon Bedrock (Mumbai/Hyderabad; reported Sept-Oct 2026, dates differ by source) — not the same as Anthropic's direct API (T: [AWS blog](https://aws.amazon.com/blogs/machine-learning/amazon-bedrock-expands-claude-model-availability-to-india-cross-region-inference/), [Anthropic regional compliance](https://claude.com/regional-compliance)). Azure OpenAI Central India and Vertex Mumbai: **not verified** | Make provider/region a per-tenant setting; default to an India-region endpoint for financial data; zero-retention terms in contract; keep an abstraction layer |
| R9 | **Cost and latency** | Per-token cost × invoice volume; Vercel 300 s limit; sync queue | Cache; small models for classification, larger for chat; per-tenant monthly AI budget and metering; async jobs via a real queue/cron |
| R10 | **Automation bias / accountability** | Users click "approve all" | Confidence thresholds, sampling audits, "undo/void" paths, show reasoning + evidence |
| R11 | **Platform data rights** | Xero forbids using API data to train AI (Dec 2025 reports) | When importing from other platforms keep licences in mind; never train on tenant data |

---

## 7. Lessons learned from the market

1. **Bundle, don't meter** (at SME price points); meter only expensive heavy features (OCR volume, WhatsApp messages) with fair-use limits.
2. **Approval queues beat autonomy.** Every serious vendor (Intuit, Sage, Xero) ships "agent proposes, human approves, activity feed shows what happened".
3. **Accuracy comes from context, not a bigger model** — Digits' ledger beat raw frontier LLMs; semantic layers explained nearly all variance in text-to-SQL research. Our GL + rules + history is the moat.
4. **Claims are marketing.** Quote accuracy only from your own sample; initial deployments run far below steady-state (Stampli third-party: 40-60% at launch → 70-80% at 90 days).
5. **Be an AI-friendly platform, not only an AI product** (FreshBooks, Xero, Zoho, Frappe: MCP/connector so customers use their own assistant).
6. **Permission-aware by construction** (Xero, ERPNext community assistants).
7. **Start where the data is already structured** (overdue invoices, P&L, GL reports) before open-ended copilots.
8. **Local channel matters** (WhatsApp in India: Refrens, Xero beta).
9. **Vendors restrict data rights** (Xero API/AI clause) — define your own data-use policy early.

---

## 8. What a small multi-tenant Indian-SME invoicing/accounting SaaS (this platform) should copy

Prioritised, with the platform's constraints in mind. (Architecture, integration and phased-roadmap documents follow in this folder.)

| P | Feature | Why / evidence | Fits our stack how |
|---|---|---|---|
| **P0** | **AI governance foundation**: `ai_runs` audit table, per-tenant feature flags + monthly budget, provider abstraction, India-region default, redaction, prompt/response retention policy, eval harness | R1-R9; MCA audit trail | Laravel service + migration; env-selectable provider; works on Vercel |
| **P0** | **Document capture → review queue** (invoice/receipt PDF/photo → draft expense/bill with GSTIN/HSN/tax split validated deterministically) | Table stakes; Indian checks make it verifiable | Upload straight to R2 (64 KB edge limit), then a function call to the LLM with a JSON schema; result into `draft` tables |
| **P0** | **Bank-line categorisation + reconciliation suggestions** into the GL approval queue | Zoho/Intuit/Digits; our GL contract already models it | Extend `bank_transactions` (confidence, suggestion, matched candidates); rules first, LLM second |
| **P1** | **Governed copilot** ("ask about my books") using read-only tools (reports, lists, aging) with citations | Table stakes; permission-aware | Tool layer = existing resources/ReportService; never raw SQL |
| **P1** | **Collections assistant**: overdue detection, draft reminders (email + WhatsApp), promise-to-pay tracking | Intuit, Zoho; high ROI for Indian SMEs with long DSO (our data: ₹66.9 lakh outstanding) | Needs a real scheduler (Vercel Cron/Schedules) and WhatsApp BSP |
| **P1** | **MCP server + scoped API tokens** | Xero/Zoho/FreshBooks pattern; cheap | Thin wrapper over REST; PATs with scopes; writes need approval |
| **P1** | **GST assistant**: GSTR-2B ↔ purchase register match, HSN/rate suggestions, GSTIN validation, e-invoice readiness checks | India differentiator; deterministic core | Needs AP/bills + GST data access (GSP or portal upload) |
| **P2** | Cash-flow forecast + scenario (statistical) with LLM explanation | Float/Pulse pattern | Compute in SQL/PHP from due dates & payment history |
| **P2** | Anomaly/duplicate detection on documents and bank lines | Ramp/NetSuite | Deterministic hashing + rules, LLM for explanation |
| **P2** | WhatsApp capture/query bot | Refrens, Xero | After P0 flows are stable |
| **P3** | Autonomous/continuous close, PO matching | Hype/immature or needs AP | Defer |

**What not to copy:** free-form LLM SQL over production tables; "agent can edit bank details"; silent auto-posting without review; training on tenant data; one global LLM context shared across tenants.

---

## 9. Open questions / gaps in this research (verify before committing budget)

1. **No data** found on: Khatabook, ClearTax, Masters India, GSTZen, Docyt, SAP AI, ISO 42001, Azure OpenAI Central India, Vertex AI Mumbai. Needs a second research pass.
2. Exact **commencement dates** of DPDP Rules provisions (sources differ by a day on notification date) and whether **processors** carry direct statutory duties (our reading: duties flow via fiduciary contracts; confirm with counsel).
3. **E-invoice threshold** conflict (₹5 cr vs ₹2 cr) — check the latest CBIC notification.
4. **Post-2024 amendments** to the audit-trail rule were not checked.
5. **WhatsApp India rate card** — only third-party figures found (utility ≈ ₹0.13, marketing ≈ ₹0.86 per message in one listing; also a note that utility messages inside the service window are free, with an end date that differs between sources).
6. All **accuracy and savings figures** are vendor-reported; no independent benchmark on Indian GST invoices.
7. Intuit Intelligence availability/pricing outside the US and exact timing of Xero JAX GA.

---

## 10. Sources (all consulted 20 Dec 2026 via search summaries; confidence per claim noted inline)

Intuit/QuickBooks: investors.intuit.com press release 1 Jul 2025 · quickbooks.intuit.com/r/product-update/innovation-agentic-ai-2025 · QBO help article L3AxZPc8R · fortune.com/article/intuit-intelligence · nerdwallet.com QuickBooks cost.
Xero: xero.com/media-releases/xeros-ai-financial-superagent-jax-launches-powerful-new-features · xero.com/jax · uhy-uk.com/insights/xero-price-changes-2025 · accountingweb.co.uk (API shift) · mcpservers.org Xero MCP.
Zoho: zoho.com/in/books/help/ai-features · zoho.com/in/books/powerful-accounting-software · Zoho community May/Oct 2026 product updates · zoho.com/blog/books/model-context-protocol-accounting-software.
Sage: sage.com press releases Nov 2025, Feb 2025, Jun 2025, Nov 2026 · sage.com/en-us/sage-copilot.
Oracle: oracle.com press release 15 Oct 2025 · accountingtoday.com NetSuite agents · siliconangle 7 Oct 2025 · cio.com · futurumgroup.com.
FreshBooks: freshbooks.com/press/releases/freshbooks-anthropicmcpconnector · freshbooks.com/ai/chatgpt.
Odoo/ERPNext: odoo.com documentation 18.0 invoice digitization · cloud.frappe.io marketplace (Frappe Assistant Core, changAI, Ask ALYF) · discuss.frappe.io threads.
Wave: eweek.com receipt scanner guide (Sept 2025) · G2.
Expense: ramp.com policy agent GA/overview/blog · ramp vs brex vs expensify.
AP: stampli.com (vs Vic.ai; touchless myth) · tipalti.com AI invoice processing · vic.ai · g2.com.
Autonomous bookkeeping: accountingtoday.com Digits 95% · digits.com blog · cpapracticeadvisor.com 11 Mar 2025 · pymnts.com · pilot.com/pilot-vs-digits.
India: tallysolutions.com AI accounting software/7.1 notes · refrens feedback announcement · hdfc.bank.in Vyapar AI · setu.co / sahamati.org.in (Account Aggregator, GST FIP) · tallysolutions.com e-invoicing 2026 & GSTR-2B.
Regulatory: pib.gov.in PRID 2190655 · ey.com DPDP Rules 2025 · khaitanco.com ERGO 15 Nov 2025 · rbi.org.in FAQs Id 2995 · deloitte.com/in mandatory audit trail · taxguru.in audit trail guide · icai journal.
LLM/security/research: arxiv.org/abs/2509.04469 · hackernoon invoice benchmark · aimultiple.com/invoice-ocr · arxiv.org/abs/2604.25149 · arxiv.org/pdf/2608.26157 · arxiv.org/pdf/2510.13825 (A2AS) · demiliani.com (2026-11-13) · snyk.io invisible PDF text.
Infra/residency: aws.amazon.com blogs (Bedrock Claude India) · claude.com/regional-compliance · developers.facebook.com WhatsApp pricing · plaid.com docs (Enrich, PFC).
Cash-flow: floatapp.com/ai-info-page · G2/GetApp comparisons.
Compliance certs: tcsa.in, cybersigmacs.com, incorpx.io (vendor blogs).
