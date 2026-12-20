# Mobile app audit (TASK M1) — API compatibility and cross-cutting code

Scope: `mobile/` (Expo SDK 42 / React Native 0.63, redux-saga, react-navigation 5, Crater v6.0.2 from 2022)
against the current backend (`routes/api.php`, `app/Http/Resources/*`) deployed at https://crmapp.pthapp.co.in
(Laravel 8 on Vercel, Postgres 18 on Neon, Sanctum). Product name in user-visible text: **TUC Book**.

How it was checked
* Read every file of the API layer: `config/`, `src/utils/request.js`, `src/utils/header.js`, `src/constants/*`,
  all 24 `src/stores/*/service.js`, the sagas/reducers, the auth flow, the endpoint/login screens, the
  list/pagination components and the report/webview screens.
* Extracted every endpoint the app calls (92 call sites) and matched each against `routes/api.php` and `routes/web.php`.
* Ran the REAL backend through the Laravel HTTP kernel (scratchpad `local/` copy, Neon unpooled, a Sanctum token minted with
  `createToken('mobile-test')` inside a transaction that was rolled back) for 41 endpoints x 2 tenants (company 1 and 2)
  — all returned 200; shapes are in `docs/mobile/api-contract-run.txt`. Re-checked numeric/boolean types of the key payloads.
* Syntax check: `@babel/parser` (jsx, flow, classProperties, dynamicImport, optional chaining) over every `.js` in
  `mobile/src` + `mobile/config`: **693 files, 0 errors** (run after the fixes below).

## 1. Endpoint match (mobile call → backend route)

All 92 calls resolve to existing routes. The only route that does not exist on this deployment is
`POST /api/m/sales-tax-us/current-tax` (Crater "Sales Tax US" paid module). It is only called when the company setting
`sales_tax_us_enabled` is true (`stores/taxation/saga.js` returns early otherwise), so it is dormant here.
`/ping` -> `/api/ping`, `/app/version`, `/auth/login`, `/auth/password/email`, `/{invoices|estimates}/{id}/status`,
`/next-number`, `/{...}/delete`, `/expenses/{id}/upload/receipts`, `/me/upload-avatar`, `/company/upload-logo`,
`/reports/...` (web routes, `auth:sanctum`) all verified.

## 2. Findings

Status: FIXED = fixed in this task, HANDOFF = belongs to TASK M2/M3 (see `02-handoff-to-m2-m3.md`), NOTE = informational/backend.

| # | Where (file:line) | Problem | Fix / decision | Status |
|---|---|---|---|---|
| 1 | `config/index.js` (was 1 line) + `stores/common/reducer.js:8-21`, `screens/endpoint/*` | The server URL was a user-typed "endpoint" persisted in redux; no configured default, so the app could not be pre-pointed at crmapp.pthapp.co.in and any stale persisted URL survived upgrades. | `config/index.js` now exports `API_BASE_URL` from `app.json` `expo.extra.apiBaseUrl` (default `https://crmapp.pthapp.co.in`, trailing slash stripped), `LOCK_API_BASE_URL` (default true), `ENFORCE_APP_VERSION`, `APP_NAME='TUC Book'`. Reducer initial state is built from it. | FIXED |
| 2 | `stores/common/reducer.js:33-40` | redux-persist rehydrates the saved `common` slice over the initial state, so an old URL (e.g. a former demo server) would still be used after the app is locked. | `REHYDRATE` case re-applies `API_BASE_URL` when locked while keeping the rest of the persisted slice (theme, locale...). | FIXED |
| 3 | `stores/common/saga.js:46-60` | `saveEndpointURL` trusted whatever the user typed. | When locked the saga ignores the typed value and pings/saves `API_BASE_URL`. | FIXED |
| 4 | `screens/auth/login/login.js:76` | Login screen always showed the gear that opens the "server URL" screen. | Hidden when the URL is locked. (The same screen is still reachable from Settings -> see handoff M3 #1.) | FIXED / HANDOFF |
| 5 | `utils/request.js:142` | `company: selectedCompany?.id ?? 1` — before the company is known every request was sent for company **1**, which is the wrong tenant for a user whose first company is another one (TUC Now = company 2). The server (`CompanyMiddleware`) already falls back to the user's first company. | Header is only sent when a company is selected. Verified: request without header returns the user's first company (HTTP 200). | FIXED |
| 6 | `utils/request.js` catch (old line ~139) | `.catch(function({response}) { const {status} = response ...` throws `TypeError` for every failure with no response (offline mid-request, DNS, TLS, timeout), crashing the saga's `handleError`; no request timeout either. | Catch now handles `!response` and throws a `{status:0,data:{message}}` error shaped like an axios response (so `handleError(e)` shows a message); 60 s timeout added. | FIXED |
| 7 | `utils/request.js:187` | Vercel's firewall answers **403** (header `x-vercel-mitigated: deny`) to any request body above ~64 KB before it reaches Laravel; the app showed a generic error. | 403 with that header is translated to a readable message. | FIXED |
| 8 | `utils/request.js:129` | Image uploads (`createImageFormData`) put the whole base64 image in a multipart field; anything above ~60 KB of base64 is rejected by the edge (see 7). | Requests are refused client-side with a readable error (`413`-shaped) if `image.base64.length > MAX_REQUEST_BODY_BYTES` (60 KB, exported from config). The pickers must compress below this (handoff M3 #3). | FIXED / HANDOFF |
| 9 | `utils/request.js:182` | 401 dispatched `logoutSuccess` even when no token was sent (e.g. login/ping), and `Authorization: Bearer null` was sent on unauthenticated calls. | `Authorization` header only when a token exists; 401 logs out only if a token was sent. | FIXED |
| 10 | `stores/common/saga.js:106-125` | Version gate: `parseInt('6.0.2') < parseInt(serverVersion)` compares only the major number (6.0.6 vs 6.1.0 both "6"), and `/app/version` returns the **web server version** (`settings.version` = 6.0.6 here), not a mobile release; a major bump on the server would have forced the "update from store" screen pointing to a Play Store listing that is not ours. | Gate is off by default (`extra.enforceAppVersion=false`); when enabled it uses the full semver `compare-version` util. Expo OTA check unchanged (no `updates.url` configured -> no-op). | FIXED |
| 11 | `screens/auth/login/login.js:41` | `device_name` was the user's e-mail, so every Sanctum token ("personal_access_tokens") has the same name and cannot be told apart/revoked per device. | `utils/device-name.js`: `TUC Book - <device name>` (<=100 chars) using `expo-device`. | FIXED |
| 12 | `stores/auth/*`, `screens/more/more-list.js:32` | Logout only flipped `isLogin` locally: the Sanctum token stayed valid server-side (and persisted in AsyncStorage) forever. | New `LOGOUT` action/saga: when biometric login is **not** enabled it calls `POST /auth/logout` (revokes the token) and clears the saved token; with biometric login the token is kept because that flow re-uses it (documented trade-off). 401-driven logouts still use the plain local action (no loop). | FIXED |
| 13 | `stores/company/saga.js:174-186` | After updating a company with a new logo the saga stored the company fetched **before** the upload, so the header/company switcher kept the old logo until a restart. | Re-fetch `/current-company` and the companies list after the logo upload. | FIXED |
| 14 | `app.json` | No place for runtime config. | `expo.extra` = `{apiBaseUrl, lockApiBaseUrl:true, enforceAppVersion:false}` (surgical addition; M3 owns the rest of the file). | FIXED |
| 15 | `utils/request.js` + `stores/*/service.js` | Boolean/number typing: the web had `tax_per_item === 1` bugs on Postgres. In the mobile code every flag goes through `isBooleanTrue` (`'YES' | 1 | true`), no `=== 1` comparisons exist, money is always `/ 100` on values that JS coerces (`'1770000' / 100` works). Checked live payloads: invoice `tax_per_item/discount_per_item` = `'YES'/'NO'` strings, item `tax_per_item` = `true`, `enable_portal`/`sent`/`allow_edit`/`overdue` = real booleans, all money ints. **One string**: customer list `due_amount`/`base_due_amount` = `'1770000'` (Postgres `sum()` -> numeric string). | No mobile change needed (`formatMoney` coerces). Backend nicety: cast in `CustomerResource` (not done, other agents' file). | NOTE |
| 16 | `src/components/send-mail/send-mail-preview.js:27`, `generate-report.js:59` | Build URLs from `endpointApi`/`endpointURL` — still correct because both always hold the configured server. | none | OK |
| 17 | `stores/common/reducer.js` bootstrap case | `...payload` spreads the whole bootstrap (menus, `config`, `companies`, `current_company`) into the **persisted** `common` slice, growing AsyncStorage on every login. | Left as is (works; shrinking it risks breaking selectors). | NOTE |
| 18 | `utils/request.js` / `store` | The Sanctum token is persisted unencrypted in AsyncStorage (`auth.idToken`). `expo-secure-store` is not a dependency. | Recommend moving to SecureStore when the SDK is upgraded. | NOTE |
| 19 | `src/index.js:16-18` | `console.warn = () => {}` and `LogBox.ignoreAllLogs()` hide every warning/error in development and production. | Left (behaviour change risks), but it explains why failures were invisible. | NOTE |
| 20 | `stores/taxation/service.js:8` | Sales-Tax-US module endpoint (see section 1). | dormant, no change | NOTE |

### Backend findings (read-only; not edited because files are claimed by other agents)
* `GET /api/v1/next-number?key=invoice&userId=<id>`: the mobile app already sends `userId` (customer id) on every customer change in the invoice/estimate/payment forms, so per-customer Bill of Supply numbering works in the app: customer 12 (SKI, `BILL_OF_SUPPLY`) -> `BOS-000344/12/2026`, customer 5 -> `INV-000344/12/2026`, no customer -> `INV-...`.
  * Minor: `SerialNumberFormatter::setCustomer` does not check that the customer belongs to the requesting company — company 2 + customer 12 (a company-1 customer) returns `BOS-000001/12/2026` (document type leak only; no data leak). Suggest scoping the customer lookup by `company_id`.
* `/api/v1/invoices/{id}/pdf` style URLs (`invoice_pdf_url`) are `/invoices/pdf/{hash}` behind the `pdf-auth` middleware: they need a session **or** a Bearer token. The app opens them with `Linking.openURL` (system browser, no token) -> redirect to the web login. See handoff M2 #1.
* List responses: `{data, links:{first,last,prev,next}, meta:{current_page,last_page,per_page(string),total,...}}`. The app's `infinite-scroll` reads `links.next` and `meta.current_page` — verified present for customers, invoices, estimates, payments, expenses, items, tax-types, units, categories, payment-methods, notes, users (note: `custom-fields`, `roles`, `currencies`, `countries` with `limit=all` return only `{data}`, which the app handles because it only reads `data`).

## 3. Contract test summary (41 endpoints, company 1 and 2)

All 200. Slowest were laptop-to-Neon round trips (3–40 s per call from a laptop in India; production runs next to the database).
Keys the app reads and their presence: `bootstrap.{current_user.is_owner, current_user_abilities, current_company, current_company_settings.moment_date_format|fiscal_year, current_company_currency, companies}` OK;
`/invoices/templates -> invoiceTemplates`, `/estimates/templates -> estimateTemplates`, `/timezones -> time_zones`, `/date/formats -> date_formats`, `/abilities -> abilities`, `/next-number -> nextNumber`, `/recurring-invoice-frequency -> next_invoice_at` OK.
New fields available to the app: `customers[].document_type`, `customers[].contacts[]`, company settings `payment_details`, `gst_numbers`, company `logo` (JPEG URL), `invoice.taxes[]`.
