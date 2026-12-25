# 04 - Mobile audit (`mobile/`)

Scope: Expo SDK 42 / React Native 0.63 / React 16.13 app (`com.tucbook.app`, `app.json` version 6.0.2, iOS build 24, Android code 23).
Builds on `docs/mobile/01-audit.md` (API compatibility), `02-handoff-to-m2-m3.md`, `03-features-parity.md`, `04-branding-settings.md`,
`05-dark-mode.md`. Read-only; no builds or device tests were run.

## 1. Structure
* ~694 JS files under `src/`: `screens/` (24 feature folders), `stores/` (24 redux modules with `action/reducer/saga/service/selectors`),
  `components/` (~45 shared groups), `navigation/` (react-navigation 5: auth, tab and common stack navigators), `utils/`, `theme/`
  (light/dark), `locales/` (15 files), `config/index.js` (API base URL from `app.json` `extra`).
* State: redux 3 + redux-saga + redux-form 8 + redux-persist 5 (+ `redux-storage`, a second, redundant persistence layer).
  Persist whitelist: `auth`, `common`, `company`, `user` only (`src/stores/index.js`) - **business data is never persisted**.
* API client: `src/utils/request.js` (axios 0.21), 60 s timeout, bearer token from `auth.idToken`, 401 + token => `logoutSuccess`,
  64 KB body budget guard (`MAX_REQUEST_BODY_BYTES`), base64 image upload via `utils/image-compress.js`.
* Auth: login form, forgot-password, biometric (`expo-local-authentication`, screen `touch-face-id`), server URL locked to the configured API
  (`LOCK_API_BASE_URL`).

## 2. Screen inventory (`src/navigation/navigation-routes.js`)
Auth: Login, Forgot password, Endpoints (hidden when locked). Tabs: Invoices, Customers, Payments, Expenses, More.
Documents: Create/Edit Invoice, Estimates, Recurring invoices (list/view/create), Items, Customers (+address), Payments, Expenses.
More: Reports (generate via WebView), Categories, Taxes/Taxation, Notes, Payment modes, Item units, Custom fields, Roles, Users, Companies,
Settings (Account, Preferences, Notifications, Touch/Face ID, Endpoint), Update-app-version, Lost-connection.

## 3. Parity matrix vs web
| Web capability | Mobile | Gap |
|---|---|---|
| Sales docs, customers (contacts, document_type), items, payments, expenses, recurring | Yes (M2 parity work done) | Detail views thinner; no PDF in-app until WebView fix (see 02-handoff #1) |
| Dashboard (stats, chart, tables) | No dashboard screen | Missing |
| Purchases (vendors, bills, vendor estimates, AP aging) | No | Missing |
| Accounting (COA, journals, credit/debit notes, banking, 7 reports) | No (only legacy WebView reports) | Missing |
| Audit log, Modules/marketplace, Backup, Mail/file-disk settings | No | Missing (web-only is acceptable for backup/mail) |
| MFA (`settings/security/MfaChallenge.vue`) | No | **Security parity gap**: accounts with MFA cannot log in on mobile unless challenge handled |
| Notifications | Settings screen only; no push | Missing |
| Theme | Light/dark/system (M3) | ~10 files with hard-coded hex, server theme not read back |
| i18n | 14 locales (web 30), 696 keys vs 1912 | Parity gap |
| Offline | Lost-connection screen only (`NetInfo` in `constants/helper.js`) | No offline cache/queue |

## 4. Quality and risk
* **Expo 42 / RN 0.63 (2021)**: unsupported by Apple/Google store requirements (iOS 17/18 SDK, Android target API 34/35, 16 KB page size) -
  new store submissions will be rejected; no New Architecture, Hermes limited; `react-native-web 0.13`, `react-native-appearance` (deprecated),
  `expo-app-loading` (removed), `@react-native-community/toolbar-android` (abandoned), `react-native-actionsheet`, `react-native-elements 1.x`,
  `redux-form 8`, `react-navigation 5 alpha-era ranges (^5.0.0-alpha.37)` - caret on alphas may drift.
* RN dependency is a GitHub tarball (`expo/react-native/archive/sdk-42.0.0.tar.gz`): installs fail if the URL changes/offline CI.
* `expo-updates` OTA present; with `fallbackToCacheTimeout: 0` - confirm release channel strategy, otherwise OTA cannot ship native-incompatible JS.
* Dead deps: `styled-components` + `class-styled` + `react-native-responsive-screen` mixing styling paradigms; `jsconfig` aliases (`@/`, `stores/`) plus `package.json` stubs in `src/*`.
* Accessibility: only 6 `accessibilityLabel/testID` occurrences in ~694 files; no font-scaling policy audit, no screen-reader labels on icon buttons;
  6 `KeyboardAvoidingView` uses (forms long; Android `softwareKeyboardLayoutMode: pan`).
* Permissions in `app.json`: CAMERA, READ_CALENDAR (unused?), READ/WRITE_EXTERNAL_STORAGE, USE_FINGERPRINT (deprecated) - least-privilege review needed.
* No tests, no CI, no crash reporting (Sentry) or analytics; `yarn-error.log` committed; ESLint 6/prettier 1.18 outdated.
* Security: token in redux-persist -> AsyncStorage (unencrypted); should move to `expo-secure-store`; no certificate pinning; no jailbreak check.
* README is 42 lines; build/signing/release steps are not documented in repo.

## 5. Upgrade strategy (recommended)
1. Stop-gap: freeze, document EAS build, publish current OTA only for JS fixes.
2. Stage upgrade SDK 42 -> 44 -> 46 -> 48 -> 50+ (one hop at a time with `expo doctor`), replacing redux-form with react-hook-form, react-native-appearance with RN `Appearance`, and react-navigation 5 -> 6/7.
3. Or rewrite thin client on current Expo (SDK 52+ / RN 0.76) reusing `stores/*/service.js` API layer and `config`; migrate screens module-by-module, starting with Dashboard, Approvals inbox and Notifications (push) which are net-new anyway.
4. Introduce TanStack Query for caching/offline reads before touching sagas.

## 6. Prioritized findings
| # | Priority | Finding | Where | Recommendation |
|---|---|---|---|---|
| M1 | P0 | Expo 42/RN 0.63 will not meet current store SDK/API-level requirements; GitHub-tarball RN dependency | `mobile/package.json` | Plan staged SDK upgrade or rebuild (section 5) before next store release |
| M2 | P0 | MFA not supported in mobile login flow | `src/screens/auth/login`, web `settings/security/Mfa*.vue` | Add TOTP challenge step; block or warn on 401 `mfa_required` |
| M3 | P1 | Token stored in AsyncStorage via redux-persist | `src/stores/index.js` | `expo-secure-store` for token; keep persist for non-secret slices |
| M4 | P1 | No dashboard, purchases, accounting, audit, notifications/push | `navigation-routes.js` | Prioritise Dashboard + approvals + push (expo-notifications, needs backend device tokens) |
| M5 | P1 | No offline cache/queue; data slices not persisted | `src/stores/index.js`, `constants/helper.js` | Read cache (TanStack Query persist) and queued drafts; conflict rules by `updated_at` |
| M6 | P1 | Accessibility labels near zero | whole `src` | Add `accessibilityLabel`/roles to shared components first (`components/button-view`, header, list-view) |
| M7 | P2 | PDF download via `Linking.openURL` lands on web login | `create-invoice.js:221`, `create-estimate.js:239` (per 02-handoff) | Use WebView route with bearer token |
| M8 | P2 | i18n gap: 14 vs 30 locales | `mobile/src/locales` | Generate remaining locales; CI `i18n-check.py` already covers mobile |
| M9 | P2 | Hex literals bypass theme; server theme not read back | `05-dark-mode.md` | Replace with `theme.*`; adopt `/me/settings` on login |
| M10 | P2 | Redundant `redux-storage` + `redux-persist`; mixed styling libs; abandoned deps | `package.json` | Remove duplicates during upgrade |
| M11 | P3 | No tests/CI/crash reporting; permissions over-broad; `yarn-error.log` committed | `mobile/` | EAS + Sentry, Jest smoke, trim permissions, gitignore logs |
