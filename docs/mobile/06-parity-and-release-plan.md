# Mobile parity, gap register and release plan (TASK M4)

Status date: 2026-12-26. Scope: `mobile/` (Expo SDK 42 / RN 0.63 app `com.tucbook.app`) against the web SPA
(`resources/scripts/admin/**`) and the backend (`routes/api.php`, `routes/security.php`, `Modules/*/routes*.php`).
Read-only analysis: nothing was built, run on a device, or called against production. Every claim carries a `file:line`
reference; anything that could not be verified here is tagged **UNVERIFIED**.

Method: read `docs/mobile/01..05`, `docs/enterprise-platform/*`, `docs/modules/*`, `docs/general-ledger/*`,
`docs/ai-enterprise/*` (targeted by keyword for the non-mobile ones), the web router
(`resources/scripts/admin/admin-router.js`, `views/accounting/routes.js`), all backend route files, and the mobile tree
(`mobile/src/navigation`, `stores/*/service.js`, `app.json`, `config`, `__tests__`). `python3 scripts/i18n-check.py` was run:
web 30 locales and mobile 14 locales (698 keys in `mobile/src/locales/en.json`) all report "All locales complete".

## 0. Key findings (read this first)

1. **The mobile app is a 2021 Crater v6.0.2 client** (`mobile/package.json` `expo ^42.0.0`, RN via
   `expo/react-native/archive/sdk-42.0.0.tar.gz`). It covers the core sales/expense workflow (customers, items, invoices,
   estimates, payments, expenses, recurring invoices, roles, users, settings, company switch) and nothing of the TUC Book
   enterprise layer (dashboard, accounting, purchases, GST, inventory, AI, approvals, payment links, audit, privacy, modules).
2. **Store compliance, not parity, is the blocker.** Docs say SDK 42 will be rejected by the stores
   (`docs/enterprise-platform/04-mobile-audit.md:38-40`, M1 at `:62`; master plan P2-7 at
   `docs/enterprise-platform/00-enterprise-platform-master-plan.md:56`). No store build has ever been uploaded for the new
   identity (`docs/mobile/04-branding-settings.md:25-29`, iOS store id still `null` at
   `mobile/src/screens/update-app-version/update-app-version.js:55`).
3. **Several docs are stale.** The MFA login step IS implemented (`mobile/src/screens/auth/login/login.js:138-157`,
   `mobile/src/stores/auth/saga.js:30-34`, tests at `mobile/__tests__/auth-actions-saga.test.js:120-160`, commit `edee1cf2`) while
   `docs/enterprise-platform/04-mobile-audit.md:63` and the master plan `:40` still list it as missing. The doc says
   `enforceAppVersion` is off by default (`docs/mobile/01-audit.md:42`) but `mobile/app.json:68` now sets it to `true`.
   `docs/enterprise-platform/04-mobile-audit.md:49` says "no tests": there are 11 jest files / 92 tests (commit `53de83b9`,
   `mobile/__tests__/`, `mobile/jest.standalone.config.js`).
4. **Most "new" modules have no UI on web either.** The web router only registers purchases, accounting/banking, audit log,
   modules and core pages (`admin-router.js:60-72,74-80,491-527`). A grep of `resources/scripts` finds no screen calling
   `/payment-links`, `/approvals`, `/ai/`, `/inventory`, `/gst-compliance`, `/privacy`, `/public-api`, `/tally-import`
   (docs confirm: `docs/enterprise-platform/16-gst-compliance.md:164`, `17-imports-payments-approvals.md:7,106`,
   `18-inventory-and-ai.md` "Not done", `14-platform-security-features.md:201-202`, `15-public-api.md:190`). So for those
   features "parity with web" is zero and mobile screens need **backend contract first, then both clients** (or mobile first
   for approvals/AI, where mobile is the natural surface).
5. **Pending owner actions gate parts of the roadmap** (GSP contract, AI provider key, Razorpay keys, external scheduler):
   `docs/enterprise-platform/21-final-status-and-gap-register.md:18-33`. Screens built before these exist can only run against
   fakes.

## 1. Inventory: every web admin screen / backend API group

Legend. **Status**: PRESENT = usable on mobile, PARTIAL = exists but thinner or defective, MISSING = no mobile screen.
**RBAC**: Bouncer ability from `resources/scripts/admin/stub/abilities.js` and the mobile map in
`mobile/src/services/permission-service.js`; "owner" = `meta.isOwner` on the web route; module abilities per
`Modules/*/module.json` and `docs/enterprise-platform/14-platform-security-features.md:89-103`
(`view|create|edit|delete|approve|export-<module>`). **Size** S/M/L = rough effort on the target stack (Phase 1). **Prio**:
P0 = needed for store release or core daily use, P1 = next release, P2 = later / optional. "web-only" = recommended not to build
on mobile (reason given). Licence slug = `->middleware('module:<slug>')` in the route file.

### 1.1 Core (no licence gate)

| ID | Web screen / route | API endpoint(s) | Mobile | Mobile file(s) | Slug | RBAC | Size | Prio |
|---|---|---|---|---|---|---|---|---|
| C01 | Login `/login` | `POST /v1/auth/login` (Mobile\AuthController) | PRESENT (+MFA step) | `screens/auth/login/login.js:41,138`, `stores/auth/saga.js` | - | - | S | P0 (verify) |
| C02 | Forgot password `/forgot-password` | `POST /v1/auth/password/email` | PRESENT | `screens/auth/forgot-password/` | - | - | S | P0 |
| C03 | Reset password `/reset-password/:token` | `POST /v1/auth/reset/password` | MISSING (mail link opens web; no deep link, `app.json` has no `scheme`) | - | - | - | S | P1 |
| C04 | Server URL (installation) | `/v1/installation/*` | PRESENT-by-design: hidden when locked (`config/index.js` `LOCK_API_BASE_URL`) | `screens/endpoint/` | - | - | - | n/a |
| C05 | MFA login challenge | `POST /v1/auth/login` field `otp`, 422 `otp: mfa_required` | PRESENT | see C01 | - | - | S | P0 (device test) |
| C06 | MFA enrol/disable/recovery (`settings/security/MfaSetting.vue`) | `GET /v1/mfa/status`, `POST enroll|confirm|challenge|recovery-codes|disable` (`routes/security.php:15-20`) | MISSING | - | - | any user | M | P1 (QR scan or "enrol on web" link) |
| C07 | Dashboard `/admin/dashboard` | `GET /v1/dashboard` | MISSING (tabs are Invoices/Customers/Payments/Expenses/More, `navigators/tab-navigator.js:25-29`) | - | - | `dashboard` | M | P0 |
| C08 | Global search | `GET /v1/search`, `/search/user` | MISSING (no call in `stores/*/service.js`) | - | - | per entity | S | P1 |
| C09 | Customers list | `GET /v1/customers` | PRESENT | `screens/customers/list-customers` | - | `view-customer` | - | - |
| C10 | Customer create/edit (document_type, contacts, address) | `POST/PUT /v1/customers`, `POST /customers/delete` | PRESENT (M2 work: `03-features-parity.md:12-14`) | `screens/customers/create-customer`, `customer-address`, `modal/customer-address` | - | `create/edit/delete-customer` | - | - |
| C11 | Customer view (stats, invoices) `/customers/:id/view` | `GET /v1/customers/{id}/stats` | MISSING (list item opens edit form) | - | - | `view-customer` | M | P1 |
| C12 | Items list + create/edit | `GET/POST/PUT /v1/items`, `POST /items/delete` | PRESENT (`reconcileTaxes`, `03-features-parity.md:21`) | `screens/items/*` | - | `view/create/edit/delete-item` | - | - |
| C13 | Item units | `/v1/units` | PRESENT | `screens/item-units` | - | item | - | - |
| C14 | Invoices list | `GET /v1/invoices` | PRESENT | `screens/invoices/list-invoices` | - | `view-invoice` | - | - |
| C15 | Invoice create/edit incl. Bill of Supply numbering | `POST/PUT /v1/invoices`, `GET /next-number?userId=` | PRESENT; BOS banner via `customer-address-block` (`03-features-parity.md:18`); tax pickers not hidden for BOS (`:34`) | `screens/invoices/create-invoice` | - | `create/edit-invoice` | - | P0 (regression test) |
| C16 | Invoice view page `/invoices/:id/view` (PDF, payments, status, e-invoice buttons) | `GET /v1/invoices/{id}`, `/send/preview` | MISSING (no read-only detail screen; list opens the edit form) | - | - | `view-invoice` | M | P0 |
| C17 | Invoice PDF open/share | `invoice_pdf_url` = `/invoices/pdf/{hash}` behind `pdf-auth` | PARTIAL / DEFECT: `Linking.openURL` lands on the web login (`create-invoice.js:223-224`; `02-handoff-to-m2-m3.md:43-48`) | `create-invoice.js` | - | `view-invoice` | M | P0 |
| C18 | Invoice send mail / status change / delete | `POST /invoices/{id}/send`, `/status`, `/delete` | PRESENT | `components/send-mail`, `stores/invoice/service.js` | - | `send-invoice` | - | - |
| C19 | Invoice clone | `POST /v1/invoices/{id}/clone` | MISSING | - | - | `create-invoice` | S | P2 |
| C20 | Estimates list/create/edit | `/v1/estimates`, `/estimates/delete` | PRESENT | `screens/estimates/*` | - | `*-estimate` | - | - |
| C21 | Estimate view page | `GET /v1/estimates/{id}` | MISSING | - | - | `view-estimate` | M | P1 |
| C22 | Estimate send, status, convert to invoice | `/estimates/{id}/send|status|convert-to-invoice` | PRESENT | `stores/estimate/service.js:73-93` | - | `send-estimate` | - | - |
| C23 | Estimate PDF | `estimate_pdf_url` | PARTIAL / DEFECT (same as C17, `create-estimate.js:241-242`) | `create-estimate.js` | - | `view-estimate` | S (shares C17 fix) | P0 |
| C24 | Payments list/create/edit/delete | `/v1/payments`, `/payments/delete` | PRESENT | `screens/payments/*` | - | `*-payment` | - | - |
| C25 | Record payment from an invoice (`payments/:id/create`) | `POST /v1/payments` with invoice | **UNVERIFIED** (not traced in `create-payment.js`) | `screens/payments/create-payment` | - | `create-payment` | S | P0 (verify) |
| C26 | Payment view page + PDF + send | `GET /payments/{id}`, `/send` | PARTIAL (send present, `stores/payment/service.js:57`; no view/PDF) | - | - | `view-payment` | S | P1 |
| C27 | Expenses list/create/edit + receipt | `/v1/expenses`, `/expenses/{id}/upload/receipts`, `/show/receipt` | PRESENT (receipt <= 48 KB base64, `04-branding-settings.md:41-52`) | `screens/expenses/*`, `components/file-picker` | - | `*-expense` | - | - |
| C28 | Expense categories | `/v1/categories` | PRESENT | `screens/categories` | - | `view-expense` | - | - |
| C29 | Recurring invoices list/view/create | `/v1/recurring-invoices`, `/recurring-invoice-frequency` | PRESENT | `screens/recurring-invoices/*` | - | `*-recurring-invoice` | - | - |
| C30 | Reports index (sales by customer/item, P&L, expenses, tax summary) | web routes `GET /reports/...{hash}` (`routes/web.php:72-90`) | PARTIAL: generated HTML in a WebView (`screens/reports/generate-report/generate-report.js:60-64`); not native; token passed by WebView header | `screens/reports/*`, `stores/report/helpers.js` | - | `view-financial-reports` | M | P1 |
| C31 | Settings > Account | `GET/PUT /v1/me`, `/me/settings`, `/me/upload-avatar` | PRESENT (+theme mode, `05-dark-mode.md:9-14`) | `screens/account` | - | any | - | - |
| C32 | Settings > Company info | `PUT /v1/company`, `/company/upload-logo`, `/company/settings` | PRESENT (+`payment_details`, `gst_numbers`, `04-branding-settings.md:61-69`) | `screens/companies/create-company` | - | owner | - | - |
| C33 | Settings > Preferences | `/company/settings` | PRESENT | `screens/preferences` | - | owner | - | - |
| C34 | Settings > Customization (number formats, PDF templates, defaults) | `/number-placeholders`, `/invoices/templates`, `/company/settings` | MISSING | - | - | owner | M | P2 |
| C35 | Settings > Notifications (email toggles) | `/company/settings` | PRESENT | `screens/settings/notification` | - | owner | - | - |
| C36 | Settings > Roles | `/v1/roles`, `/v1/abilities` | PRESENT (legacy ability set; new module abilities not grouped, `14-platform-security-features.md:201`) | `screens/roles/*` | - | owner / `view-role` | S (add module abilities) | P1 |
| C37 | Users list/create/edit/delete | `/v1/users`, `/users/delete` | PRESENT | `screens/users/*` | - | owner | - | - |
| C38 | Tax types | `/v1/tax-types` | PRESENT | `screens/taxes/*`, `screens/taxation` | - | `*-tax-type` | - | - |
| C39 | Notes | `/v1/notes` | PRESENT | `screens/notes/*` | - | `*-all-notes` | - | - |
| C40 | Payment modes | `/v1/payment-methods` | PRESENT | `screens/payment-modes` | - | any | - | - |
| C41 | Custom fields | `/v1/custom-fields` | PRESENT | `screens/custom-field/*` | - | `*-custom-field` | - | - |
| C42 | Exchange-rate providers | `/v1/exchange-rate-providers`, `/currencies/{id}/exchange-rate` | PARTIAL (rate lookup only, `stores/common/service.js:23`; no provider CRUD) | - | - | `*-exchange-rate-provider` | S | P2 |
| C43 | Company switch | `GET /v1/companies`, header `company` (`utils/request.js`) | PRESENT | `screens/companies/company-modal` | - | any | - | - |
| C44 | Create company | `POST /v1/companies` | PRESENT | `screens/companies/create-company` | - | any | - | - |
| C45 | Delete company / transfer ownership | `POST /companies/delete`, `/transfer/ownership/{user}` | MISSING (store-policy relevant: account/data deletion, see 3.8) | - | - | owner | M | P0 for deletion path (can be a web link) |
| C46 | Notifications (in-app inbox / push) | none exists (grep of `routes`, `app/Http`, `Modules` for device tokens: no match) | MISSING; backend missing too | - | - | - | L | P1 |
| C47 | Biometric login | local (`expo-local-authentication`) | PRESENT | `screens/settings/touch-face-id` | - | - | S | P0 (re-test) |
| C48 | Logout (revoke token) | `POST /auth/logout` | PRESENT (`01-audit.md:44`) | `stores/auth/*` | - | - | - | - |
| C49 | Update app screen / version gate | `GET {marketplaceUrl}/api/v1/products/tuc-book-mobile/releases/latest` | PRESENT (fail-open, `stores/common/service.js:55-65`) | `screens/update-app-version` | - | - | S | P0 (store ids) |
| C50 | Lost connection screen | NetInfo | PRESENT | `screens/lost-connection` | - | - | - | - |
| C51 | Mail config, File disk, Backup, Update app (web settings) | `/v1/mail/*`, `/disks`, `/backups`, `/download-backup`, `/check/update` | MISSING-by-design: platform-global/owner admin; Backup download is capped ~4.4 MB (`docs/general-ledger/06-roadmap.md` "Known limits") | - | - | owner | - | web-only |
| C52 | Modules / marketplace page `/admin/modules`, `/modules/:slug` | `GET /v1/modules`, `/{module}`, `POST /connect|disconnect|refresh|enable|disable|checkout` | MISSING | - | - | owner | M | P2 read-only status; **no purchase UI** (store IAP policy, 3.8) |
| C53 | Customer portal (`/{slug}/customer/*`, customer router) | `routes/api.php:673-723` | out of scope: separate guard `auth:customer`; no mobile equivalent planned | - | - | customer | - | n/a |
| C54 | Hub service API `/v1/service/*` | `routes/service.php` | n/a: server-to-server (key auth), never from the app | - | - | service key | - | n/a |

### 1.2 Accounting, banking, purchases (modules `accounting`, `banking`, `purchases`, `audit-log`)

All owner-only on web today (`views/accounting/routes.js:28`, `admin-router.js:506`); the API enforces `manage accounting`
and, per `14-platform-security-features.md:89-103`, the finer `<action>-accounting|purchases|banking` abilities
(`RBAC_LEGACY_FALLBACK` still on, `21-final-status-and-gap-register.md:26`). No mobile screen exists for any row.

| ID | Web screen / route | API endpoint(s) (`routes/api.php`) | Mobile | Slug | RBAC | Size | Prio |
|---|---|---|---|---|---|---|---|
| A01 | Chart of accounts `accounting/accounts` | `GET /accounting/accounts`, `/accounts/tree`, CRUD (`:375-380`) | MISSING | accounting | view/create/edit-accounting | M | P1 |
| A02 | Journal entries list `accounting/journal-entries` | `GET /accounting/journal-entries`, `/void`, `/reverse` | MISSING | accounting | view/approve-accounting | M | P1 |
| A03 | Journal entry create | `POST /accounting/journal-entries` | MISSING | accounting | create-accounting | M | P2 (low value on phone) |
| A04 | Credit notes list/create/view/edit | `/accounting/sales-notes*` (`:388-392`) | MISSING | accounting | create-accounting | L | P1 |
| A05 | Debit notes list/create | same `sales-notes` with type | MISSING | accounting | create-accounting | (in A04) | P2 |
| A06 | Customer credits (advances, refunds) | `/accounting/credit-settlements*` (`:394-396`) | MISSING | accounting | view/create-accounting | M | P2 |
| A07 | Expense GST split | `GET/PUT /accounting/expenses/{expense}/gst` | MISSING; also expense form has no GST fields (`docs/general-ledger/06-roadmap.md` "Known limits") | accounting | edit-accounting | S | P1 |
| A08 | Ledger reports index + Trial balance, Balance sheet, Income statement, Cash flow, General ledger, AR aging (6 pages) | `GET /accounting/reports/{report}` (`:403`) | MISSING (only 4 legacy WebView reports exist) | accounting | view/export-accounting | M | P1 |
| A09 | Bank accounts + reconciliation view | `/accounting/bank-accounts*`, `/{id}/reconciliation`, `/summary` (`:405-412`) | MISSING | banking | view-banking | M | P1 |
| A10 | Bank transactions (categorise, match, ignore, undo, auto-categorise) | `/accounting/bank-transactions*` (`:414-418`) | MISSING | banking | edit-banking | M | P1 (swipe-to-categorise is a good mobile UX) |
| A11 | Transaction categories + bank rules | `/accounting/transaction-categories`, `/rules` | MISSING | banking | edit-banking | S | P2 |
| A12 | Statement import + Plaid link | `POST /bank-accounts/{id}/import|import/preview`, `/plaid/*` | MISSING-by-design (64 KB batches `docs/general-ledger/06-roadmap.md`; Plaid link needs native SDK) | banking | create-banking | L | P2 / web-only |
| A13 | Vendors list/create/view/edit | `/purchases/vendors*`, `/vendors/{id}/stats` (`:480-482`) | MISSING | purchases | view/create-purchases | M | P1 |
| A14 | Bills list/create/view/edit, receive, clone, attachments | `/purchases/bills*` (`:484-492`) | MISSING | purchases | view/create/approve-purchases | L | P1 |
| A15 | Bill payments list/create | `/purchases/bill-payments*` | MISSING | purchases | create-purchases | M | P1 |
| A16 | Vendor (received) estimates list/create, convert | `/purchases/vendor-estimates*` | MISSING | purchases | create-purchases | M | P2 |
| A17 | AP aging | `GET /accounting/reports/ap-aging` (`:401`, needs `purchases` too) | MISSING | accounting+purchases | view-purchases | S | P1 |
| A18 | Audit log (list, detail, verify chain, export, per-record trail) | `/audit-logs*` (`:432-442`) | MISSING | audit-log | view/export-audit-log (owner-only on web) | M | P1 read-only; export web-only |

### 1.3 GST / India compliance (no web UI for rows G03-G11 either)

| ID | Capability | API endpoint(s) | Mobile | Slug | RBAC | Size | Prio |
|---|---|---|---|---|---|---|---|
| G01 | GSTR-1 / GSTR-3B reports (free, in web `TaxReport`? web only shows legacy tax summary) | `GET /v1/gst/reports/{gstr1|gstr3b}` (`routes/api.php:452`) | MISSING | none (free) | accounting view | M | P1 |
| G02 | GSTIN validation, state list, tax suggestion | `GET /gst/states`, `/gst/validate-gstin`, `POST /gst/tax-suggestion` | MISSING (GST No is a company-settings dropdown only, `03-features-parity.md:20`) | none | - | S | P1 (GSTIN check on customer form) |
| G03 | GSP credentials | `/gst-compliance/credentials*` | MISSING | gst-compliance | edit-accounting | S | web-only (secrets) |
| G04 | E-invoice IRN request/cancel/list | `/gst-compliance/einvoices*` | MISSING; web neither; IRN-locked invoices must not be editable (`16-gst-compliance.md:187`) | gst-compliance | edit-accounting | M | P1 after GSP live |
| G05 | E-way bill create/vehicle/extend/cancel | `/gst-compliance/ewaybills*` | MISSING; field use case (driver/vehicle update on phone) | gst-compliance | edit-accounting | M | P1 after GSP live |
| G06 | GSTR-2B import/fetch/report, IMS actions | `/gst-compliance/gstr2b/*` | MISSING | gst-compliance | edit-accounting | M | P2 |
| G07 | GSTR JSON export | `GET /gst-compliance/export/{gstr1|gstr3b}` | MISSING (share file) | gst-compliance | export-accounting | S | P2 |
| G08 | TDS deductions, challans, outstanding, 26Q, 16A | `/gst-compliance/tds/*` | MISSING | gst-compliance | edit-accounting | M | P2 / web-only |
| G09 | TDS/TCS section masters + calculate | `/v1/tax/sections/*` (`:465-470`) | MISSING | none (owner `manage accounting`) | edit-accounting | S | P2 |
| G10 | Outbox (retry queue) | `/gst-compliance/outbox*` | MISSING | gst-compliance | edit-accounting | S | web-only |
| G11 | Tally export | `GET /v1/tally/export` | MISSING | none | export-accounting | S | P2 (share file) |

### 1.4 Other enterprise modules

| ID | Capability | API endpoint(s) | Mobile | Slug | RBAC | Size | Prio |
|---|---|---|---|---|---|---|---|
| E01 | Inventory: warehouses, stock items, movements (receipt/issue/adjust/transfer/reverse), reports (ledger, valuation, ageing, reorder), settings | `/inventory/*` (`Modules/Inventory/Routes/api.php`) | MISSING; web none; good fit for phone (stock count, receipts) | inventory | `manage inventory` (owners only today, `18-inventory-and-ai.md` "Not done") | L | P1/P2 |
| E02 | AI assistant: chat, proposals confirm/reject, extract bill (photo), usage, settings | `/ai/*` (chat throttle 30/min, extract-bill 20/min) | MISSING; web none; photo-to-bill is a natural phone feature but the 64 KB body cap (`CLAUDE.md`) and OCR provider "fake/none only" (`18-inventory-and-ai.md` owner step 5) block it | ai-assistant | `use ai assistant` | L | P1 (chat) / P2 (extract) |
| E03 | Approvals: rules, requests inbox, approve/reject/comment/cancel, delegations | `/approvals/*` (`Modules/Approvals/routes.php`) | MISSING; web none; **best mobile-first feature (approve on the go)** | approvals | `manage accounting` for rules; approver = member | M | P0/P1 for module release |
| E04 | Payment links: create for invoice, list, cancel, settings | `/payment-links/*` (`Modules/PaymentLinks/routes.php`) | MISSING; web none; needs owner Razorpay keys (`21-final-status...:25`) | payment-links | `manage accounting` | M | P1 |
| E05 | Tally import: batches, chunk upload, map, dry-run, run, errors | `/tally-import/*` | MISSING; large-file chunked upload (<= 40 KB per call, `CLAUDE.md`) makes this web-only | tally-import | owner | - | web-only |
| E06 | Privacy / DPDP: overview, consents, requests (SLA), breaches (72 h), transfers, retention, principal export | `/privacy/*` (`Modules/Privacy/Routes/api.php`) | MISSING; web none (`14-platform-security-features.md:201`) | privacy | `view|create|edit|approve|export-privacy` | L | P2 (read-only dashboard of SLA/breach clocks), rest web-only |
| E07 | Public API keys + webhooks management | `/v1/public-api/keys`, `/webhooks/*` | MISSING; web none (`15-public-api.md:190`) | public-api | owner | - | web-only (secrets are shown once) |
| E08 | Public API v1 data plane | `/api/public/v1/*` (API-key auth) | n/a for the app | public-api | key scopes | - | n/a |
| E09 | Backup | `/v1/backups`, `/download-backup` | MISSING-by-design (see C51) | - | owner | - | web-only |

### 1.5 Counts

Counts below are over the rows that are applicable features (n/a, by-design and web-only rows are listed separately).

| | PRESENT | PARTIAL | MISSING | by-design / web-only / n/a |
|---|---|---|---|---|
| 1.1 Core (54 rows) | 33 | 5 | 12 | 4 (C04, C51, C53, C54) |
| 1.2 Accounting/banking/purchases/audit (18 rows) | 0 | 0 | 18 | 0 |
| 1.3 GST (11 rows) | 0 | 0 | 11 | 0 |
| 1.4 Enterprise modules (9 rows) | 0 | 0 | 7 | 2 (E08 n/a, E09 by-design) |
| **Total (92 rows)** | **33** | **5** | **48** | **6** |

(C25 is counted as PRESENT but UNVERIFIED. PARTIAL = C17, C23, C26, C30, C42. Of the MISSING rows, recommended web-only:
G03, G10, A12, E05, E07 and most of E06. Counts hand-tallied from the tables.)

## 2. Mobile-specific work planned in the docs and not done yet

Every open sentence found (file:line):

| # | Open item | Source |
|---|---|---|
| 1 | PDF download/open is broken (invoice, estimate, payment): use WebView with bearer, `?preview=1` on Android | `docs/mobile/02-handoff-to-m2-m3.md:43-48`; `docs/enterprise-platform/04-mobile-audit.md:68` (M7) |
| 2 | Hide Settings > Endpoint menu when `LOCK_API_BASE_URL` | `02-handoff-to-m2-m3.md:61-62` (**UNVERIFIED** whether done) |
| 3 | Hide tax pickers for `BILL_OF_SUPPLY` customers (optional) | `02-handoff-to-m2-m3.md:56-57`; `03-features-parity.md:34` |
| 4 | Customer `due_amount` is a numeric string; backend cast suggested | `01-audit.md:47` |
| 5 | Token in AsyncStorage unencrypted; move to `expo-secure-store` "when SDK is upgraded" | `01-audit.md:50`; `04-mobile-audit.md:64` (M3), `:50` |
| 6 | `console.warn = () => {}` and `LogBox.ignoreAllLogs()` hide failures | `01-audit.md:51`; confirmed `mobile/src/index.js:21-23` |
| 7 | Persisted `common` slice grows with the whole bootstrap on every login | `01-audit.md:49` |
| 8 | Biometric login keeps the token server-side (trade-off) | `01-audit.md:44` |
| 9 | Company-scoped customer lookup in `next-number` can leak document type across tenants (backend) | `01-audit.md:56` |
| 10 | Sales-Tax-US module endpoint does not exist (dormant) | `01-audit.md:20-23,52` |
| 11 | Other locales lacked `tucbook.*` keys (now resolved: i18n-check clean) | `03-features-parity.md:32` (stale) |
| 12 | `expo install expo-image-manipulator react-native-view-shot` to confirm SDK-42 pins | `04-branding-settings.md:55-56` |
| 13 | White-background logo flatten and image manipulator paths untested on device; transparent logos may turn black on Android | `04-branding-settings.md:86-89` |
| 14 | New store identity: create listing/signing, set `IOS_APP_STORE_ID`; new Expo project/channel from the slug change | `04-branding-settings.md:25-29` |
| 15 | Hard-coded hex colours in ~10 files break dark mode; server theme not read back after login | `05-dark-mode.md:16-18`; `04-mobile-audit.md:70` (M9). Re-count here: 9 non-theme files contain 6-digit hex literals |
| 16 | No device/emulator verification of any M1-M3 change | `03-features-parity.md:35`; `05-dark-mode.md:16`; `04-branding-settings.md:84-89` |
| 17 | No dashboard, purchases, accounting, audit, notifications/push | `04-mobile-audit.md:65` (M4), `:28-31` |
| 18 | No offline cache/queue; data slices not persisted | `04-mobile-audit.md:66` (M5), `:36` |
| 19 | Accessibility labels near zero (6 occurrences in ~694 files; re-counted: 6) | `04-mobile-audit.md:46,67` (M6) |
| 20 | i18n gap: mobile 14 locales/698 keys vs web 30 | `04-mobile-audit.md:34,69` (M8); `03-frontend-audit.md:52,56` |
| 21 | Redundant `redux-storage` + `redux-persist`; abandoned/mixed libs | `04-mobile-audit.md:71` (M10), `:41-45` |
| 22 | No CI for mobile builds, no crash reporting, permissions over-broad, `yarn-error.log` committed | `04-mobile-audit.md:49,72` (M11) |
| 23 | Upgrade or rebuild decision (staged 42->44->46->48->50+, or thin client on SDK 52+ reusing `stores/*/service.js`) | `04-mobile-audit.md:53-57`, `00-enterprise-platform-master-plan.md:56,149` |
| 24 | OTA: `expo-updates` present, `fallbackToCacheTimeout: 0`, no `updates.url`; channel strategy unconfirmed | `04-mobile-audit.md:44`; `01-audit.md:42`; `mobile/app.json:19-21` |
| 25 | Marketplace mobile release: publish real release; iOS store id for `store_urls.ios`; other products reuse the API | `docs/modules/06-updates-via-marketplace.md:74-79` |
| 26 | Mobile tokens never expire (365 d default; step down 180 d, 90 d "one release at a time") | `00-enterprise-platform-master-plan.md:40,135`; `12-hardening-rollout.md:24,31`; `05-security-and-compliance-audit.md:32` (S-04) |
| 27 | GST: "UI (invoice action buttons, e-way form, 2B reconciliation, IMS, TDS screens) with all locales for web and mobile" | `16-gst-compliance.md:186-189`; `:144,164` |
| 28 | Tally import, payment links, approvals: "no Vue or mobile screens"; add strings to every locale | `17-imports-payments-approvals.md:106-108`; `ai-enterprise/05-enterprise-roadmap.md:238-239` |
| 29 | Inventory + AI: no chat panel or inventory UI; abilities not grantable to non-owners | `18-inventory-and-ai.md` "Not done / unverified" (section 2) |
| 30 | Privacy pages (consent, requests with SLA badges, breach clock, transfers, retention); role editor grouping of new abilities | `14-platform-security-features.md:201-202` |
| 31 | Public API: no management UI | `15-public-api.md:190` |
| 32 | Role-based mobile access for module abilities (accountant/auditor/sales templates) must be reflected in `permission-service.js` | `14-platform-security-features.md:102-103`; `mobile/src/services/permission-service.js` |
| 33 | Accountant access role + "accountant package" (CA workspace) | `docs/general-ledger/06-roadmap.md` item 14; `08-feature-component-matrix.md:109` (D7) |
| 34 | Account-aggregator bank feeds for India (affects any mobile bank screens) | `docs/general-ledger/06-roadmap.md` item 6 |
| 35 | Marketplace/Modules frontend: Modules page, 402 interceptor (`module_not_licensed`) | `docs/modules/05-kernel-implementation.md:152`; `admin-router.js:506` |
| 36 | Mobile is not in CI beyond an "only if present" jest job | `.github/workflows/ci.yml:128-148` |
| 37 | Feature matrix: native mobile app is "Y" for most competitors; ours "P" | `08-feature-component-matrix.md:74` |

## 3. Release readiness

### 3.1 SDK / store requirements (what must change)

Facts verified in the repo: `mobile/package.json` pins `expo ^42.0.0`, `react 16.13.1`, RN tarball `sdk-42.0.0`;
`react-native-web ~0.13`, `react-native-appearance` (deprecated), `expo-app-loading` (removed upstream),
`@react-navigation/*` `^5.0.0-alpha.x` caret ranges, `redux 3`, `redux-form 8`.
Facts **UNVERIFIED here** (no network; from model knowledge, check the live policy pages before committing dates):

* **Google Play target API**: new apps and updates must target a recent API level (API 35 since 31 Aug 2025; a newer level is
  expected after Aug 2026) and Android 15+ targets need 16 KB page-size compatible native libs (from 1 Nov 2025). Expo SDK 42
  targets API 30. Result: Play will reject the upload.
* **Apple**: uploads must be built with a current Xcode/iOS SDK (Xcode 16 / iOS 18 from Apr 2025; Xcode 26 / iOS 26 SDK
  announced for Apr 2026). RN 0.63 / Expo 42 does not build with modern Xcode without patches. Apple also requires a privacy
  manifest (`PrivacyInfo.xcprivacy`) and "required reason" API declarations for AsyncStorage-style APIs; current Expo SDKs ship them.
* Therefore the app **must move to a currently supported Expo SDK (target: latest stable at start of Phase 1; verify with
  `npx expo-doctor` and the Expo release notes)**.

Upgrade options (from `04-mobile-audit.md:53-57`), with my recommendation:

| Option | Pros | Cons |
|---|---|---|
| A. Staged hops 42->44->46->48->50->latest | keeps 694 files and history | 5+ breaking hops, redux-form/RN-navigation 5/`react-native-elements 1.x`/`toolbar-android` break, each hop needs a device test; expo 42 packages are pinned to RN 0.63 |
| B. **New Expo shell on latest SDK, port screens module by module, reuse `stores/*/service.js`, `config`, `utils/request.js`, `utils/image-compress.js`, locales** | clean toolchain, EAS builds from day one, TanStack Query for caching (`04-mobile-audit.md:56`), removes redux-form/redux-storage | rewrite of ~24 screen folders; needs a feature-freeze on the old tree |
| C. Keep SDK 42 with OTA only | zero effort | cannot ship to stores; rejected |

Recommendation: **B**, timeboxed with a 3-day spike (Phase 0) that proves login + bootstrap + invoice list on the new shell
before committing. The API layer is already contract-tested (`01-audit.md:12-16`, 41 endpoints x 2 tenants).
**Decision needed from owner** (touches product and cost); A is acceptable if the owner prefers history-preserving diffs.

### 3.2 Permissions, privacy labels, data-safety form, assets

Current `mobile/app.json`:

* Android permissions `CAMERA`, `READ_CALENDAR`, `READ_EXTERNAL_STORAGE`, `WRITE_EXTERNAL_STORAGE`, `USE_FINGERPRINT`,
  `USE_BIOMETRIC`, `VIBRATE`, `com.htc.launcher.permission.READ_SETTINGS` (`app.json:44-53`). No source file uses the native
  calendar (calendar hits are date-format select modals) -> **UNVERIFIED but likely** remove `READ_CALENDAR`, the HTC permission,
  `USE_FINGERPRINT` (deprecated); modern image picker/document picker do not need legacy storage permissions on API 33+.
  Target: `CAMERA` (only if receipt camera kept), `USE_BIOMETRIC`, nothing else (least privilege, flagged `04-mobile-audit.md:48`).
* iOS: only `NSFaceIDUsageDescription` (`app.json:31-33`); `usesIcloudStorage: true` (`:30`) with no iCloud feature visible -> remove.
  Camera/photo strings: add explicit `NSCameraUsageDescription`, `NSPhotoLibraryUsageDescription` (receipts, logo, avatar) via
  the image-picker config plugin; TUC Book-specific wording.
* **Apple privacy nutrition labels / Play Data safety** (data collected, from the code and docs): name, email, phone, address,
  business/financial data (customer, invoice, payment, expense records), photos (receipts, logo, avatar), user id/device name
  (`utils/device-name.js` -> token name, `01-audit.md:43`), crash diagnostics (after Sentry, 3.5). In transit: TLS only.
  Not collected for tracking; no ads; no ATT prompt needed if no analytics SDK shares data. Data deletion: see 3.8. Provide
  privacy-policy URL (DPDP notice text needs counsel review, `18-inventory-and-ai.md` owner step 3 is the analogous process).
* Icons/splash: `assets/icon.png` 1024x1024 opaque, adaptive icon, splash 1242x2436 already produced (`04-branding-settings.md:10-14`).
  Still needed: store screenshots (6.7", 6.5", 5.5", iPad since `supportsTablet: true` at `app.json:27`), feature graphic 1024x500, monochrome
  themed adaptive icon (Android 13+), Play 512x512 icon. Consider `supportsTablet: false` to avoid iPad screenshot/layout requirements.
* App Store review needs a **demo account** with MFA disabled and sample data; Apple rejects apps whose only login is unavailable to reviewers.

### 3.3 Deep links

`app.json` has no `scheme`, `ios.associatedDomains` or `android.intentFilters` (verified, `grep` returned nothing); `expo-linking` is
installed. Needed for: password-reset mail links (`/reset-password/:token`, C03), push-notification taps (approvals, payment received),
payment-link returns, invoice share links (`/customer/invoices/view/:hash`, `admin-router.js:152-156`). Plan: scheme `tucbook://`, universal links
on the primary domain (`https://tucbook.pthapp.co.in`, `CLAUDE.md`) with `apple-app-site-association` and `assetlinks.json` served from
`public/.well-known/` (small static files, within the Vercel bundle rule), never hard-coded in source beyond `app.json`.

### 3.4 Push notifications

No backend support: no device-token table or endpoint exists (grep of `routes/`, `app/Http`, `Modules` found none). Required:
migration (device tokens per user+company), `POST/DELETE /v1/me/devices`, an Expo push sender on events (approval requested/decided,
payment received, invoice overdue), preferences, and a scheduler trigger (no queue workers: `QUEUE_CONNECTION=sync`, `CLAUDE.md`;
external pinger still an open owner item, `21-final-status-and-gap-register.md:23`). Mobile: `expo-notifications`, FCM credentials
(Android) and APNs key (iOS), permission prompt at a sensible moment (iOS `NSUserNotifications` is runtime), notification deep links (3.3).
Respect the 4.5 MB response and 64 KB body limits (tiny payloads).

### 3.5 Crash reporting / analytics

None in the app (`04-mobile-audit.md:49`; grep for sentry in `mobile/src` finds nothing). Backend (`tucbook-api`) and SPA
(`tucbook-frontend`) already report to Sentry (`21-final-status-and-gap-register.md:7`; capture "not yet observed end to end", `:29`).
Plan: new project `tucbook-mobile`, `@sentry/react-native` with the Expo config plugin and debug-ID source maps via EAS (same
approach as commit `a29cf248` for the SPA), DSN from EAS secret (never in repo), release = `app version+build`, scrub PII (customer names,
amounts, emails; DPDP) with `beforeSend`, disable session replay, tag `company_id` only as an opaque number. **Remove**
`console.warn = () => {}` / `LogBox.ignoreAllLogs()` (`mobile/src/index.js:21-23`) so breadcrumbs work. Analytics: none initially (keeps
privacy labels minimal); add product analytics only after a DPDP consent design.

### 3.6 Versioning, `enforceAppVersion`, OTA

* Versions today: `version 6.0.2`, iOS `buildNumber 24`, Android `versionCode 23` (`app.json:11,29,41`), inherited from the Crater listing
  while `com.tucbook.app` is a new listing (`04-branding-settings.md:25-29`). The server reports its own version (6.0.6, `01-audit.md:42`),
  which is not a mobile version. **Policy proposal**: semver for the app independent of the server (`7.0.0` = first store release on the new SDK);
  `buildNumber`/`versionCode` auto-incremented by EAS (`eas.json` does not exist today; add it with `autoIncrement` and
  `appVersionSource: remote`); the API stays backward-compatible per `Accept`-less `/api/v1`; breaking server changes bump a
  `min_supported` in the marketplace release record instead of the app.
* `enforceAppVersion: true` is now in `app.json:68`. Behaviour (`stores/common/saga.js:113-146`, `stores/common/service.js:55-65`): GET
  `${marketplaceUrl}/api/v1/products/tuc-book-mobile/releases/latest?platform=..&current=..&channel=stable`, 8 s timeout, **fail-open**
  (any error returns `null` and the app continues). `mandatory` or `current < min_supported` opens a blocking screen; optional is offered once per version.
  Risks: (a) the store link is `play.google.com/...com.tucbook.app` and iOS falls back to an App Store *search* because the id is `null`
  (`update-app-version.js:55-60`) - never publish a mandatory release before both listings are live; (b) the marketplace release row
  for 6.1.0 is itself still an open item (`06-updates-via-marketplace.md:75`); (c) `MARKETPLACE_URL` defaults to `https://tucnow.in`
  (`config/index.js`); (d) the update screen must not be the only thing a reviewer sees on first launch.
* OTA: `expo-updates ~0.8.2` with no `updates.url` and no `runtimeVersion` (`app.json:19-21`), so OTA is a no-op today. The saga reloads
  the app immediately after a download (`saga.js:149-153`), which can interrupt a half-filled invoice. Plan: EAS Update with
  `runtimeVersion: {policy: "appVersion"}`, channels `production`/`preview`, JS-only fixes allowed (Apple permits), apply on next
  cold start rather than reloading mid-form, and never ship a native-incompatible change through OTA.
* The saga's day-based check `setLastOTACheckDate` stores state in the persisted `common` slice (`saga.js:101-148`).

### 3.7 API base URL, network behaviour and hosting limits

* Base URL: `app.json:65` `apiBaseUrl` = `https://crmapp.pthapp.co.in` (the **legacy** domain); the primary is `https://tucbook.pthapp.co.in`
  (`CLAUDE.md`). `lockApiBaseUrl` true hides the endpoint screen and ignores user input (`01-audit.md:33-35`). Decision: ship the primary
  domain in new builds, keep the legacy domain alive; because bearer tokens are not cookie-bound the move does not log users out
  (`21-final-status-and-gap-register.md:9` concerns only cookies). Keep the value in `app.json extra` only (project rule: no domain constants in source).
* Timeout 60 s (`utils/request.js:155`), no-response errors turn into readable messages (`:170`), Vercel firewall 403 translated (`:187`).
  Cold starts and the Neon wake-up make first calls slow (`01-audit.md:62`): add a skeleton/retry UX and `/ping` warm-up at launch.
* **64 KB request body limit** (edge 403, `CLAUDE.md`; `01-audit.md:39-40`): client guard `MAX_REQUEST_BODY_BYTES` = 60 KB
  (`config/index.js`; `utils/request.js:129`). Implications for new features: invoice/estimate payloads with many lines and the embedded
  `customer` object grow (`03-features-parity.md:33`) - add a size pre-check and split nothing silently; receipts/logo limited to 36-48 KB
  base64 (`04-branding-settings.md:41-52`) which is low-quality for OCR/AI bill capture (E02). Needed backend work: presigned upload to
  R2 (`CLAUDE.md`) plus a `confirm upload` call; no such endpoint exists today (**UNVERIFIED**: not found in `routes/api.php`).
  Bank statements and Tally files stay web-only (chunking <= 40 KB).
* **4.5 MB response limit** (`CLAUDE.md`): lists are paginated and the app reads `links.next`/`meta.current_page`
  (`01-audit.md:58`), but lookups use `limit=all` (tax types, units, custom fields, roles, currencies, countries): watch items/customers
  pickers on big tenants, use search-as-you-type with `limit`, and keep reports as server-rendered/paginated JSON for the native versions.
* **Idempotency**: the backend supports `Idempotency-Key` on POST `/invoices|/payments|/customers|/expenses`
  (`app/Http/Middleware/IdempotencyKey.php:18-24`, replay for 24 h) but the mobile client never sends it (no occurrence in `mobile/src`).
  On flaky mobile networks a retry after a timeout can create duplicate invoices/payments. P0: add a per-submit UUID header
  (8-100 chars `[A-Za-z0-9_-:.]`) to those four create calls.
* Rate limits: `throttle:180,1` per IP on the `api` group (`app/Http/Kernel.php:47`); login 5/min with exponential lockout
  (`05-security-and-compliance-audit.md:10`): show a clear 429 message and honour `Retry-After`.
* Token lifetime: `SANCTUM_TOKEN_EXPIRATION` default 365 days, `0` never (`12-hardening-rollout.md:24`). A 401 with a token logs out
  (`01-audit.md:41`). With biometric login the token is retained (`01-audit.md:44`); on expiry the user must sign in with password + MFA:
  test this flow and its copy.
* **Offline**: only a Lost-connection screen (`04-mobile-audit.md:36`); persisted slices are `auth, common, company, user` only
  (`mobile/src/stores/index.js:12`). Plan: read cache for dashboard, lists and last-viewed documents (TanStack Query persister,
  `04-mobile-audit.md:56`), clear on logout and on company switch (tenant isolation), a queue for *draft* expenses (receipt capture) with
  conflict rule by `updated_at` (`04-mobile-audit.md:66`); no offline invoicing (numbering is server-side, `next-number`).

### 3.8 Store-policy risks specific to this product

* **Account deletion**: Apple (5.1.1(v)) and Google require an in-app (and for Google, web) path to delete an account when accounts can be
  created in the app. The app can create companies (`POST /v1/companies`, C44) and the backend has `companies/delete`; there is no in-app flow
  and no user-level "delete my account/data" endpoint was found (**UNVERIFIED**; DPDP erasure is request-based in module `privacy`,
  `14-platform-security-features.md:134`). Add a Settings > Delete account screen that files an ERASURE request or opens a web URL.
* **In-app purchase rules**: module purchase (`POST /modules/{module}/checkout`) must not be exposed in the iOS app (digital features sold outside
  IAP). Show licence state read-only ("managed on the web") for C52; confirm wording with App Review before release.
* **Sign-in**: no third-party social login, so Sign in with Apple is not required.
* **Reviewer access**: demo company, MFA-less demo user, and a note about the B2B nature of the app.

### 3.9 Accessibility and i18n

* Accessibility: 6 `accessibilityLabel|testID` in the whole of `mobile/src` (re-counted; `04-mobile-audit.md:46`). Needed: labels and roles on
  `components/button-view`, header, `list-view`, icon-only buttons; dynamic type (`allowFontScaling` audit), 44x44 pt touch targets, contrast in both
  themes (9 files with hex literals), screen-reader order on forms, error announcements, RTL for `ar` (commit `edee1cf2` added RTL groundwork, **UNVERIFIED** on device).
* i18n: every new string needs all 14 mobile locales in the same change; `python3 scripts/i18n-check.py` must print "All locales complete"
  (CI job `ci.yml:151`). Today: 698 keys, clean (ran in this task). Web has 30 locales vs mobile 14 (`03-frontend-audit.md:52,56`): decide whether
  mobile adds the 16 missing locales (P2). Machine-translate then have a native speaker review financial terms (GST, TDS, IRN) - **do not translate tax acronyms**.
  Dates/numbers: company `moment_date_format` already used (`04-branding-settings.md:76-81`); money in minor units /100 (`01-audit.md:47`).
* Tests today: 11 jest files, 92 tests, harness in `tests/mobile-jest` (`mobile/jest.standalone.config.js:1-8`), CI job only runs "if present"
  (`ci.yml:128-148`); no component rendering of screens and no E2E.

## 4. Phased implementation plan

Assumptions: one to two mobile engineers, backend support half-time; phases are 1-2 weeks; every phase ends on a green CI (jest +
`i18n-check` + `eas build --profile preview` for both platforms from Phase 1) and a device smoke test (not possible in this analysis).
Backend/owner dependencies are marked **[BE]** / **[OWNER]**. Production data is never touched: tests use the Neon TEST branch (`CLAUDE.md`).

### Phase 0 (week 1): decisions, baseline, spike
* [OWNER] Decide A/B/C of 3.1; Apple Developer + Google Play accounts for `com.tucbook.app`; privacy-policy and delete-account URLs; primary domain for the app.
* Fix the stale docs (this file supersedes the MFA/tests/enforce statements); remove `yarn-error.log`; add `eas.json`; create Sentry project `tucbook-mobile`.
* Spike: new Expo shell, login (+MFA) + bootstrap + invoice list against a staging/test deployment.
* Tests: existing jest suite green; spike smoke script (Maestro) logs in and lists invoices.
* **Exit**: written decision, spike demo, risk list updated.

### Phase 1 (2 weeks): store-compliant foundation (upgrade)
* New SDK shell with navigation, theme (light/dark/system), i18n (14 locales), `utils/request.js` port (timeouts, 64 KB guard, 403 mapping),
  auth with `expo-secure-store` (token), biometric, company switch, `config` from `app.json extra`, deep-link scheme.
* Port the P0 core screens that exist today: customers, items, invoices, estimates, payments, expenses, recurring, settings (module by module, behind
  the same `stores/*/service.js` contracts).
* Tests: port the 11 jest files; contract tests (`01-audit.md:12-16`) re-run; Maestro flows: login, create invoice, record payment, add expense with receipt.
* **Exit**: iOS + Android builds on the current SDK with the required target API/Xcode, no use of removed modules, `npx expo-doctor` clean, all existing features
  at parity with 6.0.2, i18n clean.

### Phase 2 (2 weeks): store submission hardening
* Permissions trimmed (3.2), iOS usage strings, privacy manifest, Play data-safety and App Store labels, screenshots, demo account, delete-account flow.
* PDF fix (C17/C23/C26): authenticated download to cache + share sheet (or WebView with bearer + `?preview=1` on Android) for invoice, estimate, payment.
* `Idempotency-Key` on creates (3.7); 429/401/402 handling (`module_not_licensed`); token-expiry UX; remove log suppression, add Sentry; EAS Update channels and
  `runtimeVersion`; version policy; marketplace release row [BE/OWNER]; store ids in update screen.
* Tests: unit tests for idempotency and 429 handling; manual matrix (iPhone small/large, Android 8/13/15, tablet if enabled, TalkBack/VoiceOver smoke);
  TestFlight + Play internal track + Play pre-launch report.
* **Exit**: store submission accepted into review (iOS) and closed/internal testing live (Android). Crashes visible in Sentry from a test build.

### Phase 3 (2 weeks): P0 parity
* Dashboard (C07), invoice/estimate/payment/customer **view** screens (C16, C21, C26, C11), record payment from invoice (C25), expense camera capture,
  global search (C08), MFA enrol or link (C06), reset-password deep link (C03).
* Offline read cache + queued expense drafts (3.7), accessibility pass on shared components, dark-mode hex clean-up (9 files), read server theme (`05-dark-mode.md:18`).
* Tests: jest for selectors/cache invalidation on company switch; Maestro for view->PDF->share; a11y audit checklist.
* **Exit**: every PRESENT/PARTIAL core row in 1.1 is PRESENT and verified on devices; 0 missing locale keys.

### Phase 4 (2 weeks): push + approvals + payment links
* [BE] device-token table/endpoints and event senders; mobile `expo-notifications`, deep links to approval/invoice. Approvals inbox (E03: list, detail,
  approve/reject/comment, delegations read). Payment links (E04: create from invoice view, share/copy link, status, cancel).
* Role-aware menus: mirror the new abilities in `permission-service.js` (`14-platform-security-features.md:89-103`); handle `402 module_not_licensed` with a read-only "not enabled" state.
* Tests: contract tests against the Neon TEST branch; push delivery on real devices; fake gateway for payment links (`17-imports-payments-approvals.md:113`).
* **Exit**: approvals approved from a push on both platforms; payment link created and paid in Razorpay test mode [OWNER keys].

### Phase 5 (2 weeks): accounting + banking (read-first)
* Chart of accounts, journal list/detail/reverse, six ledger reports + AR aging (A01, A02, A08), bank accounts/transactions with swipe categorise (A09, A10), credit notes (A04),
  expense GST split (A07), audit log read-only (A18).
* Reports as native views over `GET /accounting/reports/{report}` with pagination to respect 4.5 MB; export via share sheet.
* Tests: tenant-isolation tests (two companies), money /100 and `string` decimal coercion tests, period-lock error mapping.
* **Exit**: trial balance on mobile equals web for the same company/date on the test branch.

### Phase 6 (2 weeks): purchases
* Vendors, bills (+attachments within the 48 KB budget or presigned upload), bill payments, vendor estimates, AP aging (A13-A17).
* Tests: bill->payment->ledger posting on the test branch; attachment size guard.
* **Exit**: purchase flow parity with web `views/purchases/*`.

### Phase 7 (2 weeks): GST and compliance (depends on owner/GSP)
* GSTR-1/3B report viewer + share of JSON (G01, G07), GSTIN validation on customer form (G02), invoice-view buttons for e-invoice/e-way (G04, G05) only when
  the GSP adapter is certified [OWNER: `21-final-status-and-gap-register.md:21-33`; `16-gst-compliance.md:166-189`]; lock edit/delete on IRN-bearing invoices;
  TDS read-only views (G08).
* Tests: fake GSP (`GST_ALLOW_FAKE_GSP`) in staging only; never enabled in production builds.
* **Exit**: e-invoice IRN generated and cancelled against the vendor sandbox from the app.

### Phase 8 (2 weeks): inventory, AI, privacy-lite, polish
* Inventory (E01: stock levels, receipt/issue/adjust/transfer, reorder report), AI chat + proposal confirm/reject (E02; photo bill capture only after presigned upload + OCR provider),
  privacy dashboard read-only for owners (E06), modules status read-only (C52).
* Localise for the 16 extra web locales if approved; a11y audit with a screen reader; performance budget (cold start, list scroll); Play/App Store listing updates.
* **Exit**: all rows tagged P1 in section 1 are PRESENT; remaining rows are explicit "web-only" with in-app "open on web" links.

Explicitly **web-only** (no mobile build planned): backup/disk/mail (C51), Tally import (E05), public API keys and webhooks (E07), GSP credentials and outbox (G03, G10),
bank statement/Plaid import (A12), module purchase/checkout (C52).

## 5. Top 10 risks

1. Expo SDK 42/RN 0.63 will be rejected by both stores and cannot build on current Xcode (3.1) - **UNVERIFIED dates; verify the live policies in Phase 0**.
2. New store identity `com.tucbook.app` has never been submitted; ids, signing and listings do not exist (`04-branding-settings.md:25-29`, `update-app-version.js:55`).
3. Duplicate invoices/payments on flaky networks: backend idempotency exists, the app never sends the key (3.7).
4. PDF open/share is broken for invoices, estimates and payments (`create-invoice.js:223`); customers cannot get the document from the phone.
5. No account/data deletion path and a possible In-App-Purchase conflict if module checkout is exposed (3.8) - review rejection risk.
6. Every module (accounting, purchases, GST, approvals, AI, inventory) has no mobile UI and, for most, no web UI; vendors (GSP, Razorpay, OCR/AI provider) are owner-pending, so
   built screens could only be tested against fakes (`21-final-status-and-gap-register.md:18-33`).
7. Production safety: every `master` commit auto-deploys (`CLAUDE.md`); backend changes the mobile plan needs (device tokens, presigned upload, delete-account) are migrations - must go via a backup and the Neon TEST branch first.
8. Token and PII handling: tokens in unencrypted AsyncStorage, 365-day bearer tokens, no certificate pinning (`01-audit.md:50`, `12-hardening-rollout.md:24`); no crash reporting while log output is suppressed (`index.js:21-23`).
9. Hosting limits shape UX: 64 KB bodies (receipts 36-48 KB, no big statements/Tally files), 4.5 MB responses (`limit=all` lookups, reports), Neon/Vercel cold starts and 60 s timeout.
10. Unverified everything on device: no M1-M3 change was ever run on a simulator or phone; MFA step, biometric, logo flatten, RTL and dark mode need real-device proof; docs partly stale (MFA, tests, `enforceAppVersion`).

## 6. Not verified in this analysis

* Any behaviour on a device or emulator; any live store policy (3.1 values are from model knowledge); App Store review outcomes.
* C25 (record payment from invoice) and the Settings > Endpoint hiding (`02-handoff-to-m2-m3.md:61`) were not traced.
* Whether `expo-image-picker` SDK 42 injects default iOS usage strings; whether `READ_CALENDAR` is used by a transitive native module.
* Backend: no endpoint was called; route lists come from the route files only. Whether a user-level delete-account or presigned-upload endpoint exists beyond those routes.
* Web feature "TaxReport" scope versus GSTR-1/3B (only the report builders' routes were read).
* Counts in 1.5 are hand-tallied from the tables; treat +/-2 as judgment on PARTIAL/UNVERIFIED rows.
