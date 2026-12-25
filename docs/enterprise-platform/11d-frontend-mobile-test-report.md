# 11d - Frontend (web) and mobile automated test report

Scope: unit and component tests for `resources/scripts` (Vue 3 / pinia) and `mobile/src` (Expo SDK 42 / redux).
No application source, `package.json`, lock file, `vite.config.ts` or `public/build` was modified. Nothing was committed or deployed.
The only existing file touched is `.gitignore` (added: `/tests/frontend/node_modules`, `/tests/mobile-jest/node_modules`; the root rule `/node_modules` did not cover them).

## Results (last run)

| Suite | Files | Tests | Result |
|---|---|---|---|
| Web (vitest) `tests/frontend` | 12 | 224 | all pass |
| Mobile (jest) `mobile/__tests__` | 9 | 92 (91 pass, 1 skipped on purpose) | all pass |

## Install and run

```bash
# web
cd tests/frontend && npm install --legacy-peer-deps && npm test          # vitest run

# mobile
cd tests/mobile-jest && npm install --legacy-peer-deps && npm test       # jest --config ../../mobile/jest.standalone.config.js --rootDir ../../mobile
```

Both folders carry their own `package.json`; nothing is installed in the repo root or in `mobile/`.
Never point these at production: every axios call is mocked, the mobile API base URL is `https://api.test.invalid`, and `.env` is never read.

## Source -> test map

### Web (`tests/frontend/specs`)

| Source | Test file |
|---|---|
| `helpers/error-handling.js` (incl. `statusText === 'Unauthorized'` -> `authStore.logout()`, legacy `' Unauthorized.'` body, 402 `module_*`, validation errors, code translation) | `helpers.spec.js` |
| `helpers/utilities.js` (`formatMoney` minor units, URL checks, `toFormData`, badge colours), `helpers/module-locked.js`, `services/ls.js` | `helpers.spec.js` |
| `helpers/bill-totals.js`, `email-list.js`, `sanitize-html.js` (XSS), `statement-parser.js`, `accounting.js` (`toMinor`/`fromMinor`/`fiscalRange`) | `pure-helpers.spec.js` |
| `stores/notification.js`, `stores/dialog.js`, `admin/stores/auth.js`, `user.js` (abilities), `customer.js`, `payment.js`, `services/mfa.js` | `stores.spec.js` |
| `admin/stores/invoice.js` (totals getters, tax-per-item vs document tax, BILL_OF_SUPPLY, `selectCustomer`, numbering on edit, CRUD) | `invoice-store.spec.js` |
| `plugins/axios.js` (company + Authorization headers, withCredentials, no hard-coded domain) | `plugins.spec.js` |
| `router/index.js` guard (ability, wildcard `*`, app-loaded gating) using the real route table | `router.spec.js` |
| vuelidate rules as used by forms (required/email/minLength/sameAs/requiredIf/numeric/url) | `vuelidate-forms.spec.js` |
| `components/base/*` (Button, Input, InputGroup, FormatMoney, InvoiceStatusBadge, Card) | `base-components.spec.js` |
| `admin/views/auth/Login.vue` (validation, CSRF -> POST /login -> redirect, failure path, password toggle), `settings/security/MfaChallenge.vue`, `components/ModuleLockedState.vue` | `views.spec.js` |
| `admin/components/estimate-invoice-common/CreateTotal.vue` + `CreateTotalTaxes.vue` (tax rows == total, per-item vs document taxes, BILL_OF_SUPPLY banner and zero tax, discount in minor units) | `invoice-totals-component.spec.js` |
| `admin/components/CustomerContactsEditor.vue`, `RecipientsInput.vue`, `PurchaseStatusBadge.vue` | `admin-components.spec.js` |
| `locales/*.json` + `locales.js` (web), mobile locales (port of `scripts/i18n-check.py`) | `i18n-parity.spec.js` |

### Mobile (`mobile/__tests__`)

| Source | Test file |
|---|---|
| `src/validator/*`, `stores/auth/validator.js` | `validator.test.js` |
| `utils/compare-version.js` | `compare-version.test.js` |
| `stores/root-reducer.js`, auth / invoice / customer / payment / common reducers (incl. locked server URL on REHYDRATE) | `reducers.test.js` |
| `stores/auth/actions.js`, `saga.js` (login, logout with/without biometrics, forgot password) | `auth-actions-saga.test.js` |
| `utils/request.js` (headers, offline, 413 client guard, 401 logout, firewall 403, timeout, error bodies) | `request.test.js` |
| `utils/error-message.js` | `error-message.test.js` |
| `constants/helper.js` (`formatMoney`), `constants/global.js`, `utils/search.js` | `utils-constants.test.js` |
| `locales/*.json`, `locales/use-translation.js` | `i18n.test.js` |
| `components/text`, `loading`, `currency-format` (react-test-renderer) | `components.test.js` |

Config: `mobile/jest.standalone.config.js`, stubs in `mobile/__tests__/mocks/`, deps in `tests/mobile-jest/package.json`.

## Findings surfaced by the tests

1. **Mobile has no MFA step** (matches audit item M2). Recorded as `it.skip('BUG: mobile login has no MFA step ...')` in `auth-actions-saga.test.js`: a 403 `mfa_required` after login should request a TOTP code and POST `/mfa/challenge`. A companion test asserts the auth store currently contains no mfa/totp/challenge code and will fail (intentionally) once MFA is added, prompting you to un-skip.
2. **11 web locale files are never registered** in `resources/scripts/locales/locales.js` (fa, fi, hi, id, lt, pt, ro, ru, sl, tr, zh): complete JSON, unreachable by users. Test pins the list.
3. **Placeholder drift in translations**: Spanish uses `{días}` instead of `{days}` (estimates/invoices days/months/years, `validation.password_length`), plus similar cases in nl, pt-br, vi, el, hr, sr; `modules.version_not_supported` lacks `{version}` in English only. Frozen in `tests/frontend/fixtures/placeholder-baseline.json`; only new drift fails. Mobile has more drift (i18n-js `%{}` vs `{}` syntax in several locales); same baseline mechanism.
4. **`toMinor('1.005')` returns 100** (float rounding of `Math.round(n*100)`); a half-up user would expect 101. Pinned in `pure-helpers.spec.js`.
5. **`BaseButton` `loading` does not disable the button**; callers must also pass `:disabled` (the Login button does not, so double submit is only guarded by the handler).
6. **HTTP/2 401s**: `handleError` only logs out when `statusText === 'Unauthorized'` (or the legacy body). Behind HTTP/2 `statusText` is empty, so such a 401 shows a toast but does not log out. Pinned as current behaviour.
7. **Mobile has no BILL_OF_SUPPLY handling in code** (`document_type` appears only in locale files). No test was written for it because there is nothing to exercise; the web invoice flow is covered.

## Not covered, and why

- Heavy web views (`InvoiceCreate.vue`, customer create page, payments pages, settings pages) are not mounted end to end: they pull in modals, tiptap, flatpickr, v-money3, headless popovers and many global components. Their logic is covered through the stores (`invoice`, `customer`, `payment`) and the totals component. Adding them needs more stubs than value.
- `BaseMoney`, `BaseDatePicker`, `BaseModal`, `BaseDialog`, `BaseEditor`, `BaseTable`, `BaseMultiselect` not mounted (third-party widgets not installed in the harness).
- Customer-portal stores (`customer/stores`) and most remaining admin stores (estimate, expense, accounting, banking, ...) are not individually tested; they follow the same axios -> state pattern as the covered stores.
- Mobile: only leaf components render (`Text`, `Loading`, `CurrencyFormat`). Screens, navigation, redux-form screens and the remaining ~15 sagas are not covered: the `@/components` barrel imports the whole app (pickers, modals, expo modules) and the Expo SDK 42 native modules cannot run under node. A device or Detox/Maestro run is needed for those.
- No coverage tooling is configured (coverage numbers not produced).

## Toolchain caveats

- **Runtime versions differ from production.** Web tests run on vitest 0.34 + vite 4.5 + vue 3.2.47 + pinia 2.0.4 + vue-i18n 9.14 (production: vite 2.6.14, vue 3.2.4, vue-i18n ^9.1.7). vite 2.6 cannot host a modern vitest; vue 3.2.4 is below `@vitejs/plugin-vue` 4's minimum (3.2.25). Behavioural differences are possible, though the pinia and vue 3.2 APIs used are the same.
- **vue-i18n is installed in composition mode** (`legacy: false`) in `tests/frontend/setup.js`. In legacy mode `useI18n()` inside components returned empty strings for `validation.*` messages under 9.14, which hid vuelidate error text. Verify in a browser that production (vue-i18n 9.1.7, legacy) renders those messages; the tests cannot prove that.
- Sass is installed in the harness only so `<style lang="scss">` blocks compile; PostCSS/tailwind is disabled (the root `postcss.config.js` is bypassed via `css.postcss.plugins = []`).
- A small resolver plugin in `tests/frontend/vitest.config.mjs` resolves bare imports (`vue`, `pinia`, ...) from `tests/frontend/node_modules`, because the repo root has no `node_modules`.
- Router test imports the real route table; `import.meta.globEager` still works on vite 4 (removed in vite 5, so do not bump vite beyond 4).
- Mobile: jest 26 + `react-native` 0.63.4 from npm (the app uses the Expo fork tarball for SDK 42) + `babel-preset-expo` 8.3.0 + react 16.13.1. `react-native/jest-preset` is used; `expo-*`, netinfo, async-storage are stubbed in `mobile/__tests__/mocks`. `FormData` is a recording stand-in (`__tests__/setup.js`).
- jest prints a harmless watchman "recrawl" warning on this checkout; run `watchman watch-del` per its message to silence it.
- `package-lock.json` files inside `tests/frontend` and `tests/mobile-jest` are generated by npm and are not the repo-root lock files.
