# 03 - Frontend (web) audit

Scope: `resources/scripts` (Vue 3 + Pinia + vue-router 4), `resources/views`, `resources/sass`, `tailwind.config.js`,
`vite.config.ts`, committed `public/build`. Read-only audit; nothing was built, committed or deployed.
Builds on `docs/theme.md`. `python3 scripts/i18n-check.py` only reads files; it was run.

## 1. Route inventory (`resources/scripts/admin/admin-router.js`, `customer/customer-router.js`)
All views are lazy (`() => import()`); 366 `.vue` files in total.

| Area | Routes (under `/admin` unless noted) | Guard |
|---|---|---|
| Auth/install | `/login`, `/forgot-password`, `/reset-password/:token`, `/installation`, `/customer/invoices/view/:hash` (public invoice page) | none |
| Dashboard | `dashboard` (Stats, Chart, Table) | ability |
| Sales | customers (index/create/:id/edit/:id/view), invoices, estimates, payments, recurring-invoices (index/create/view/edit), items, expenses | `abilities.*` |
| Purchases | vendors, bills, bill payments, vendor estimates, `purchases/ap-aging` | `isOwner` only |
| Accounting/Banking | `views/accounting/routes.js` merged via `import.meta.globEager`: chart of accounts, journal entries, credit/debit notes, customer credits, expense GST, bank accounts/transactions/categories, 7 accounting reports | `meta` in routes.js |
| Reports | `reports` (sales, expenses, P&L, tax) | VIEW_FINANCIAL_REPORT |
| Admin | users, roles-settings, modules (+`:slug`), audit-log, settings (17 sub-pages incl. backup, file-disk, mail, MFA, update-app) | ability / `isOwner` |
| Customer portal (`/:company/customer`) | login, forgot/reset, dashboard, invoices(+view), estimates(+view), payments(+view), settings (profile, address) | `requiresAuth` |

Notes: `isOwner` is the only coarse gate for Purchases/Audit/Accounting - no per-feature ability (roles UI cannot delegate them).
Router guard (`router/index.js`) redirects unauthorised users to `account.settings` (a settings page, not a 403 page).
Dead/sample files: `admin/views/SampleTable.vue`, `customer/views/SamplePage.vue`, `BaseCheckon.vue`.

## 2. Component library
Global `Base*` set (62 files in `components/base`, registered in `global-components.js`): Button, Input, Textarea, Money,
Select/Multiselect, DatePicker/TimePicker, Modal, Dialog, Dropdown, Tab, Wizard, Card, Page/PageHeader, Breadcrumb, Badge
(per-status variants), Table (`base-table`), Editor (Tiptap, 300 KB chunk), PdfViewer, FileUploader, Placeholders (skeletons),
notification toasts, ThemeSwitcher, CompanySwitcher, GlobalSearchBar.
Domain components: `admin/components` (BillItemsEditor, CustomerContactsEditor, RecipientsInput, charts, custom-fields, modals).

Gaps vs enterprise expectations: no DataGrid (column chooser, sticky header, virtual scroll, row selection), no Drawer/SidePanel,
no Stepper-with-approval, no Timeline/ActivityFeed component (audit log is its own page), no ConfirmDelete pattern shared
(each store builds dialogs), no form-level dirty-state guard, no EmptyState with CTA variants beyond `BaseEmptyPlaceholder`,
no Command palette (GlobalSearchBar is entity search only), no inline-edit table cell, no tags/labels, no file gallery.
Status badges are 5 near-duplicate files (`Base*StatusBadge.vue`) - candidates for one `BaseStatusBadge` with a map.

## 3. State and API-client patterns
* Pinia 2.0.4, one store per entity (`admin/stores/*.js`, `customer/stores/*.js`, shared `stores/dialog|modal|notification`).
  Options-style stores calling `axios` directly and wrapping in `new Promise` + `handleError` (`helpers/error-handling.js`);
  `window.Crater`, `window.axios`, `window.router`, `window.pinia` globals are used by module plugins (needed for the module kernel).
* axios 0.19 (EOL, known advisories) configured in `plugins/axios.js`: request interceptor adds `Authorization` and `company`
  header. **There is no response interceptor**: 401/419/402/5xx handling depends on every caller invoking `handleError`;
  `handleError` detects logout via `statusText === 'Unauthorized'` (fragile: HTTP/2 has no statusText).
* No request cancellation, retry/backoff, dedupe or caching; list pages re-fetch on every mount. No optimistic updates.
* Large stores: `invoice.js` 544 lines, `Index.vue` 543 lines - totals logic is duplicated across invoice/estimate/bill stores
  (`helpers/bill-totals.js` exists only for purchases).
* Persistence: `services/ls.js` (localStorage: token, selectedCompany); token in localStorage is XSS-exposed (Sanctum SPA cookies
  are also enabled - pick one).

## 4. i18n
* `scripts/i18n-check.py`: web 30 locales x 1912 keys: **all complete (0 missing)**; mobile 14 locales x 696 keys: complete.
  The check counts key presence only: many non-English files may hold English text (use `--verbose` for identical long strings).
* Web has 2094 lines in en.json; hard-coded English exists in `helpers/error-handling.js` ("Please check your internet connection...")
  and in some `views/accounting`/`purchases` strings - recommend a lint rule (`vue-i18n/no-raw-text`).
* Web has 30 locales but mobile only 14 (parity gap); RTL (`ar`, `fa`) - check logical properties (`ml-`/`mr-` utilities dominate; no `rtl:` variants found).
* Number/currency/date formats: company preferences drive moment formats; `moment` (maintenance mode, 70 KB+) still core.

## 5. Accessibility
* Only 63 `aria-*`/`role=` attributes across 366 components; no skip link, no focus trap beyond HeadlessUI dialogs, no `aria-live`
  for toasts (`notifications/NotificationRoot.vue`), icon-only buttons largely lack labels, no keyboard navigation for custom table/rows.
* Contrast: `docs/theme.md` admits light-mode legacy pairs (gray-400 placeholders, gray-500 on page bg) are below AA.
* Positive: HeadlessUI primitives, `color-scheme` meta, dark-mode contrast verified via `scripts/theme-contrast.py`.
* No automated a11y test (axe/pa11y). Colour-only status badges (no icon/text alternative in some tables).

## 6. Performance and build strategy
* `public/build` is 27 MB, 296 files, committed with old hashed chunks retained on purpose. Largest: `vendor.*.js` **8.5 MB each (two copies)**,
  `main.*.js` 1.8-2.3 MB, `BaseEditor` 300 KB, `LineChart` 178 KB. Vendor at 8.5 MB means the build is unminified/sourcemapped or contains
  duplicated dependencies (e.g. moment locales, chart.js 2, i18n full build). `vite.config.ts` aliases `vue-i18n` to the **cjs** build
  (no tree-shaking, runtime compiler incl.) and defines no `manualChunks`, no `build.sourcemap` control, no compression.
* Route-level lazy loading is good; but `main` entry is 1.8 MB: all 30 locale JSON files are likely statically imported by
  `locales/locales.js` and `plugins/i18n.js` - lazy-load one locale at a time.
* No service worker / PWA (manifest only for icons), no HTTP caching strategy beyond hashed filenames, no `<link rel=preload>`.
* The `public/build` accumulation will grow ~5-10 MB per release; define a retention policy (keep last N + entry referenced by open tabs).
* Dev dependency drift: `package.json` lists `vite ^2.6.1`, `vue ^3.2.0-beta.5`, `@tiptap/* 2.0.0-beta`, `chart.js ^2.7`, `axios ^0.19`,
  `vue-i18n ^9.1.7`; the pinned toolchain in CLAUDE.md (vite 2.6.14, vue 3.2.4) is required to reproduce the build -
  no lockfile guarantee is committed (it is restored after build), so builds are not reproducible from the repo.
* Tests: `npm test` is only ESLint; there are no Vue unit/e2e tests (only PHP Pest tests in `tests/`).

## 7. UX gaps vs enterprise expectations
| Capability | Current state | Evidence |
|---|---|---|
| Bulk actions | Only multi-select delete on a few index pages (`selectAllField`-style in Index.vue); no bulk send/approve/mark paid/export | invoices/estimates `Index.vue` |
| Saved views / filters | None persisted (filters reset on navigation); no column chooser | `BaseFilterWrapper.vue` |
| Keyboard shortcuts | None app-wide (only multiselect/option editor key handlers); no command palette | grep `keydown` = 2 files |
| Dashboards | One fixed dashboard (stats, line chart, 2 tables); no widgets, date-range compare, drill-down, role-based dashboards | `views/dashboard/*` |
| Approval flows | None in UI (documents go draft -> sent); no approver inbox | - |
| Notifications | Toasts only; no in-app notification centre, no unread badge, no email digest preferences beyond `NotificationsSetting.vue` | `stores/notification.js` |
| Onboarding | Installation wizard only; no per-company setup checklist, product tour, sample data | `installation/Installation.vue` |
| Import/export | CSV exports on reports only; import via scripts, not UI (bank statement parser exists) | `helpers/statement-parser.js` |
| Session | No idle timeout, no session list/revoke (MFA exists) | `settings/security/*` |
| Collaboration | No comments/@mentions, attachments on documents limited | - |
| Global search | Entity search bar (`GlobalSearchBar.vue`), no recent items/shortcuts | - |

## 8. Prioritized findings
| # | Priority | Finding | Where | Recommendation |
|---|---|---|---|---|
| F1 | P0 | No global axios response interceptor; 401/419/422 handling inconsistent; logout detection via `statusText` | `plugins/axios.js`, `helpers/error-handling.js` | Central interceptor (401 -> logout, 402 module, 429/5xx toast), key on status not text |
| F2 | P0 | Non-reproducible build; stack frozen on Vite 2.6/Vue 3.2.4/axios 0.19/chart.js 2/tiptap beta; lockfile restored away | `package.json`, CLAUDE.md | Commit lockfile + CI scratch build; plan Vite 5 + Vue 3.4 + axios 1.x upgrade on a branch |
| F3 | P1 | 8.5 MB vendor chunk, 1.8 MB entry, cjs vue-i18n alias, all locales eager | `public/build/assets`, `vite.config.ts` | manualChunks, esm-bundler vue-i18n, lazy locale loading, drop moment locales, visualise with rollup-plugin-visualizer |
| F4 | P1 | Token in localStorage + cookie session both enabled | `services/ls.js`, `plugins/axios.js` | Prefer HttpOnly Sanctum cookie; CSP header |
| F5 | P1 | Accessibility: 63 aria hits/366 components, no live region for toasts, icon buttons unlabeled, light contrast legacy | `components/notifications`, `docs/theme.md` | Axe in CI; aria-live on `NotificationRoot`; labels; fix gray-400/500 pairs |
| F6 | P1 | Authorization UI coarse: `isOwner` for Purchases/Accounting/Audit | `admin-router.js` | Add abilities, extend `RolesSettings.vue` |
| F7 | P1 | No bulk actions / saved views / column chooser / keyboard shortcuts | list pages | Build `BaseDataTable` v2 + `useSavedViews` composable (localStorage + `user_settings`) |
| F8 | P2 | No notification centre or approval inbox | `stores/notification.js` | Notifications store + backend feed; badge in `TheSiteHeader.vue` |
| F9 | P2 | Hard-coded English in error handler; no lint for raw text; mobile has 14 vs web 30 locales | `helpers/error-handling.js` | i18n lint; align locale sets |
| F10 | P2 | Duplication: 5 status badges, invoice/estimate/bill totals logic, stores calling axios directly | `components/base`, `stores/*` | Shared composables / API service layer |
| F11 | P2 | Dead sample files, `window.*` globals, `moment` | `SampleTable.vue`, `main.js` | Remove samples (after confirming), migrate to dayjs |
| F12 | P3 | No frontend tests (lint only) | `package.json` | Vitest for stores/helpers, Playwright smoke for login/invoice/PDF |
| F13 | P3 | `public/build` grows with each release | `public/build` (27 MB) | Retention script keeping chunks referenced by last N manifests |
