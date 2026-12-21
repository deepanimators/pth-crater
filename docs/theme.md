# Light / dark / system theme

Status: implemented in source (web + customer portal). Mobile follows the device scheme and now has a manual switch.
Ships with the next frontend rebuild (`public/build` is committed; see CLAUDE.md).

## How it works
* `darkMode: 'class'` in `tailwind.config.js`. The class `dark` on `<html>` switches design tokens.
* Tokens live in `resources/sass/theme.scss` as comma-separated RGB channels (same format as `--color-primary-*`).
  Tailwind `gray-50…900` and `black` resolve to them (`tailwind.config.js`, `withOpacityValue`), so every existing
  utility (`text-gray-500`, `border-gray-200`, `bg-gray-100`, `text-black` …) flips with no component changes.
* `white` is **not** a token (`text-white` on buttons must stay white). Surfaces that use `bg-white` are remapped to
  `--c-surface` in the `.dark` block (opacity utilities such as `bg-white bg-opacity-75` keep working).
* Opt-outs: add `keep-white` to a `bg-white` element that must stay white in dark mode (switch knobs, radio dots, the PDF
  paper). White badges inside `<header>` stay white automatically (company logo badge).
* No flash: an inline script in `resources/views/app.blade.php` reads `localStorage.theme` and sets `html.dark` before first paint.
* Runtime: `resources/scripts/helpers/theme.js` (`initTheme`, `useTheme`, `setThemeMode`, `adoptUserTheme`), started in `main.js`.
  `system` mode follows `prefers-color-scheme` live.
* Persistence: `localStorage.theme` (instant, works before login) and `user_settings.theme` (`PUT /api/v1/me/settings`,
  adopted at bootstrap in `stores/global.js`). Default is `light` (existing users are not surprised).
* UI: `components/ThemeSwitcher.vue` — `segmented` (Settings → Account Settings → Appearance), `mini` (header and customer-portal
  user dropdowns), `icon` (login pages).

## Token map
| Token | Light | Dark | Used for |
|---|---|---|---|
| `--c-surface` (`bg-white`) | 255 255 255 | 17 24 39 | cards, modals, inputs |
| `gray-50` | 248 250 252 | 22 31 48 | table headers, hover rows |
| `gray-100` | 241 245 249 | 11 17 32 | page background |
| `gray-200` | 226 232 240 | 38 48 68 | borders, dividers |
| `gray-300` | 203 213 225 | 56 69 92 | strong borders |
| `gray-400` | 148 163 184 | 130 145 168 | placeholders, icons |
| `gray-500` | 100 116 139 | 148 163 184 | secondary text |
| `gray-600` | 71 85 105 | 176 189 206 | muted body text |
| `gray-700` | 51 65 85 | 203 213 225 | body text |
| `gray-800` | 30 41 59 | 226 232 240 | headings |
| `gray-900` | 15 23 42 | 241 245 249 | strong headings |
| `black` | 4 4 5 | 248 250 252 | `text-black` |
| brand text `text-primary-400…700` | primary-400…700 | primary-300 | readable brand colour on dark |
Status tints (`bg-green-100`, `text-red-700`, …) and third-party widgets (flatpickr, multiselect, Tiptap, tooltips, skeleton
placeholders, autofill, scrollbars) are overridden in the same file. Charts read the theme at runtime (`LineChart.vue`).

## Rules for new code
* Use the gray scale and `bg-white` as usual — do not hard-code hex colours in templates or scoped CSS; if you must (canvas, SVG),
  read `useTheme().isDark` or use `rgb(var(--c-…))`.
* Text on a coloured background (gradients, primary buttons) must use `text-white`, never `text-gray-50/100`.
* Documents (PDF, invoice page preview) stay white paper in both themes: add `keep-white`.
* Black-on-transparent images (logos) get `theme-logo-plate` (white plate in dark mode).

## Contrast
`python3 scripts/theme-contrast.py` prints WCAG ratios for the token pairs (dark must pass; light is the unchanged Tailwind slate
palette and is shown for reference: gray-500 on the page background and gray-400 placeholders are legacy sub-AA pairs).

## Testing
1. Scratch build (never into `public/build`): copy `resources/` + package files to a temp dir, `yarn install --frozen-lockfile`,
   build with the php shim (see CLAUDE.md), serve statically with an SPA fallback, screenshot with headless Chrome
   (`--screenshot`, `/login?theme=dark`; the test page sets `localStorage.theme` from the query).
2. Verified: login page light/dark, a component mock (cards, status badges, table, inputs, switch, header logo badge).
   **Not verified (needs a running backend):** dashboard chart, invoice/estimate editors, modals, Tiptap notes, flatpickr popup,
   multiselect dropdowns, Accounting/Purchases/Audit screens, PDF viewer shell, customer portal pages.
