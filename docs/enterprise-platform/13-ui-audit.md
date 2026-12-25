# 13 - UI / responsiveness audit (admin app, customer portal, auth)

Method: **STATIC audit only.** No page was rendered, no screenshots were taken, no viewport (1440/768/375) or dark/light pair was
exercised in a browser. Reasons: the isolated E2E stack (`tests/e2e/setup/`) uses one shared Postgres database (`tucbook_e2e`) and
`prepare.sh` runs `migrate:fresh`, which would wipe the other agent's data; the committed `public/build` may also differ from
`resources/` source. Findings below are from reading source (file:line) and grep counts over `resources/scripts` (366 `.vue` files).
Anything phrased "will" is an inference from classes/CSS, not an observation. Builds on `03-frontend-audit.md` and `docs/theme.md`.

Severity: S1 blocks/breaks use or accessibility law-level issue, S2 clear enterprise-quality defect, S3 polish.

## 1. Page-by-page table (inferred behaviour)

Shared shell: `admin/layouts/LayoutBasic.vue:11` (`md:pl-56 xl:pl-64`, `pt-20 md:pt-16`), sidebar `TheSiteSidebar.vue:6,137`
(drawer below `md`, fixed from `md`). Index pages use `BaseTable` (`components/base/base-table/BaseTable.vue:3`): horizontal scroll
container, no card layout on small screens.

| Route | 1440 | 768 | 375 | Sev |
|---|---|---|---|---|
| `/login`, `/forgot-password`, `/reset-password/:token` (`LayoutLogin.vue`) | OK; decorative `h-[300px] w-[420px]` abs element `LayoutLogin.vue:80` | OK | decorative element may clip/overflow, check `overflow-hidden` on parent | S3 |
| `/installation` wizard | OK | OK | wizard nav horizontal (`BaseWizard*`), fixed `96x42` box `Step2PermissionCheck.vue:23` | S3 |
| `/admin/dashboard` | stats grid `DashboardStats.vue:2` (`sm:2 / lg:9` cols) fine; chart fixed `h-[300px]` `LineChart.vue:2` | ok | chart ok but tick labels unverified; tables below scroll | S3 |
| customers index/view/create/edit | table scrolls | table scrolls | table scrolls (no card view), view page tabs | S2 |
| invoices / estimates / recurring index | filter wrapper + 7-col table | horizontal scroll | horizontal scroll; money col `text-right` ok `invoices/Index.vue:358` | S2 |
| invoices/estimates create/edit | ok | items table forces about 800 px min width (`CreateItems.vue:4-11` cols `min-width` 280+120+120+160+120) | whole item grid scrolls sideways; totals box `min-w-[300px]` `CreateTotal.vue:11`; tax popup `min-width:350px; margin-left:62px` `SelectTaxPopup.vue:34` overflows a 375 px viewport | S1 (core flow on phone) |
| invoices/estimates/payments view | PDF viewer | PDF viewer | `BasePdfViewer.vue:480` switches at 768, viewer behaviour unverified | S3 |
| payments index/create/view | like invoices | | | S2 |
| items, expenses, users | simple tables | scroll | scroll | S2 |
| purchases (vendors, bills, vendor estimates, bill payments, ap-aging) | ok | `overflow-x-auto` wrappers (`BillView.vue:51`, `ApAging.vue:23`) | scroll; no cards | S2 |
| accounting (CoA, journals, notes, credits, expense-gst) | ok | `overflow-x-auto` | scroll; `JournalEntryCreate.vue` line grid unverified | S2 |
| banking (accounts, transactions, categories, import modal) | tab strip `overflow-x-auto` `BankTransactions.vue:27` | ok | import preview table scrolls `ImportStatementModal.vue:73` | S2 |
| accounting reports (TB, BS, IS, CF, GL, AR aging) | `overflow-x-auto` cards | ok | scroll; wide numeric tables; no sticky first column; no print stylesheet | S2 |
| `/admin/reports` (sales/expense/P&L/tax) | ok | ok | unverified | S3 |
| `/admin/audit-log` | `AuditLog.vue:64` scroll wrapper | scroll | scroll, long hashes/JSON truncation unverified | S2 |
| `/admin/modules`, `modules/:slug` | cards | ok | unverified | S3 |
| settings (17 pages, `SettingsIndex.vue`) | left menu `hidden xl:block min-w-[240px]` line 28 | menu hidden below xl, falls back to a select/tabs (verify) | `max-width:680/480px` inline styles are fine (not fixed width) | S3 |
| settings/update-app, mail, file-disk, backup | forms | forms | fixed `width:88px` `UpdateAppSetting.vue:235` | S3 |
| settings/customization (NumberCustomizer) | `min-w-[200px]` `NumberCustomizer.vue:99`, scroll wrapper line 11 | ok | scroll | S3 |
| customer portal login/forgot/reset | as admin login | | | S3 |
| customer portal dashboard / invoices / estimates / payments (+ view) | `BaseTable` (`customer/views/invoices/Index.vue:84`) | scroll | scroll, no cards; customers are the most phone-heavy audience | S2 |
| customer portal settings (profile, address) | form | form | form, `max-width:680px` | S3 |
| public invoice `/customer/invoices/view/:hash` | PDF | | PDF on phones relies on viewer | S2 |
| 404 `NotFoundPage` | ok | | | S3 |

Modals (`BaseModal.vue`): `sm:block sm:px-2 ... min-h-screen px-4`, content `inline-block align-middle` with
`sm:w-full`; sizes come from `modalSize`. Fixed `max-h-[550px]` body `CustomFieldModal.vue:16`, `SelectTemplateModal.vue:16`
`grid-cols-3` with no responsive prefix (3 template cards in 375 px). No drawer/side panel exists.

## 2. Component-level findings

| # | Sev | Finding | Ref |
|---|---|---|---|
| C1 | S1 | `BaseButton` `loading` shows a spinner but does **not** set `disabled`; only the `disabled` prop reaches the element, so a double click re-submits (invoices, payments, journals). | `components/base/BaseButton.vue:144` |
| C2 | S1 | Sortable table headers use `@click` on `<th>` with no `tabindex`, `role`, `aria-sort` or key handler: not keyboard reachable. | `base-table/BaseTable.vue:28` |
| C3 | S1 | No RTL support at all for `ar`/`fa`: no `dir` attribute on `<html>` (`resources/views/app.blade.php:2` sets only `lang`), no `rtl:` variants, 762 physical `ml/mr/pl/pr/text-left/right` utilities and 0 logical (`ms/me/ps/pe`). Sidebar uses `pl-56`, `border-l-4` (`TheSiteSidebar.vue:100,160`), layout `md:pl-56` (`LayoutBasic.vue:11`). Arabic/Persian UIs will be mirrored wrongly. | repo-wide |
| C4 | S1 | Accessibility baseline: only 32 of 366 components have `aria-*`/`role`, 15 `aria-label`s, 6 `sr-only`; icon buttons in header and tables unlabeled; no skip link; toast root has no `aria-live`. `outline-none` appears 43 times, many without a `focus:` ring replacement. | grep |
| C5 | S2 | `BaseInput` accepts `invalid` styling but no `aria-invalid`/`aria-describedby`; `BaseInputGroup` shows the error as plain red text under the field (`BaseInputGroup.vue:37`), not linked and not announced. Placement is consistent (below), good. | `BaseInput.vue:183,252` |
| C6 | S2 | `BaseButton` size set is inconsistent with `BaseInput`: input is 38 px fixed skeleton (`BaseInput.vue:8`), buttons `md` = `py-2 leading-5` (about 38) but skeleton says 42 (`BaseButton.vue:79`); `lg` and `md` both 42; `xs` has no icon class set; `iconLeftClass` has no `xs`. Totals inputs hard-code `h-[38px]` (`CreateTotal.vue:104`, `CreateItemRow.vue:80`). | as cited |
| C7 | S2 | Variants: 6 button variants, only `primary/white/danger/gray` map icon colours; `primary-outline` has `shadow-inner`, `border-transparent` yet `border-primary-500` (conflicting classes). No `ghost`/`link`/`success`/`warning` variant. | `BaseButton.vue:92-105` |
| C8 | S2 | `BaseModal`: `Dialog` static + overlay, no explicit `aria-labelledby`, left-aligned text hard-coded `text-left`, `border-t-8` accent, header `text-lg`; height is content-driven (`min-h-screen` wrapper) so tall forms scroll the page not the body; no sticky footer. | `BaseModal.vue:5-90` |
| C9 | S2 | `BaseTable` has no mobile card mode, no sticky header, no column chooser, no row selection primitive, no `aria-sort`; sort arrows are text glyphs. Tables are `overflow-hidden` + `sm:rounded-lg` and negative margins `sm:-mx-6 lg:-mx-8`. | `BaseTable.vue:3-13` |
| C10 | S2 | 24 raw `<table>` elements outside `BaseTable` (accounting, purchases, reports) with ad-hoc styling, so header colour, padding, number alignment and empty/loading states diverge. | grep `<table` |
| C11 | S2 | Five near-duplicate status badge components (colour-only status, no icon). | `Base*StatusBadge.vue` |
| C12 | S2 | Contrast: light gray-400 (`#94a3b8` on white about 2.6:1) used for placeholders/icons and `text-gray-400` in many views; fails AA for text. Dark gray-400 `#8291a8` is fine. Already admitted in `docs/theme.md`. | `sass/theme.scss:35` + views |
| C13 | S2 | Global search popover fixed `w-[300px]`, company switcher `w-[250px]`: ok on phones (<=375) but no `max-w-[calc(100vw-2rem)]`; no keyboard navigation (no `keydown` in `GlobalSearchBar.vue`). | `GlobalSearchBar.vue:41`, `CompanySwitcher.vue:47` |
| C14 | S2 | Empty states: `BaseEmptyPlaceholder` used in 34 places, but accounting/purchases raw tables show plain text; no illustration/CTA variants; error states are toasts only (no inline retry). | grep |
| C15 | S3 | No `prefers-reduced-motion` handling anywhere in `resources/sass` (0 hits); `BaseGlobalLoader.vue` uses heavy CSS animation. | sass |
| C16 | S3 | No print stylesheet (`@media print`/`print:` 0 hits). Printing report pages (accounting reports, ledger) prints the app chrome. PDF previews depend on server dompdf, not the SPA. | repo-wide |
| C17 | S3 | `<img>` alt: header logo has alt (`TheSiteHeader.vue:44`); template previews in `SelectTemplateModal.vue:35,40` and sidebar logo `TheSiteSidebar.vue:68` should be checked. | as cited |
| C18 | S3 | Inline `style="width: Npx"` instead of tokens in about 20 places (see section 1). | grep |
| C19 | S3 | Typography: no defined scale; mix of `text-xs/sm/base/lg` per view, headings via `BaseHeading`/`BasePageHeader` only partly adopted. | views |
| C20 | S3 | Currency/number alignment: money columns right-aligned in invoice/payment index; raw tables in accounting rely on per-view classes; no `tabular-nums` utility use verified (grep tabular-nums not run). | views |

## 3. i18n expansion and RTL

* Text-expansion risk: `whitespace-nowrap` is the `BaseButton` default (`BaseButton.vue:9`), so long German/Finnish/Russian
  labels stretch buttons and toolbars (page header action rows have no wrap strategy verified). Sidebar width is fixed `w-56/64`.
* Table headers are nowrap in practice; long translated headings widen columns and force more horizontal scroll.
* RTL: see C3. No `lang`-driven `dir`. Pickers (`BaseDatePicker`), pagination arrows and the `->`/arrow glyphs would also need flipping.
* 30 web locales are complete by key; content quality of non-English files is unverified (`03` notes many may be English).

## 4. Design-system gap list

| Area | Gap |
|---|---|
| Tokens | colour tokens exist (`theme.scss`, gray/primary RGB channels); missing: semantic tokens (success/warning/info/danger, text-muted/disabled, focus-ring), radius, shadow, z-index scale, motion tokens. `red`/`teal` use raw Tailwind palette (`tailwind.config.js`) and are not themed for dark. |
| Spacing/type scale | none documented; only `88: 22rem` spacing extension. No density tokens. |
| Breakpoints | Tailwind defaults used (797 responsive-prefix uses). No documented policy for table to card at `<md`; admin shell switches at `md`, settings menu at `xl`. |
| Shared patterns missing | bulk-actions bar (only select-all delete), command palette (search is entity only, no shortcut), saved views / persisted filters, notification centre (toasts only), density toggle, column chooser, sticky table header, drawer/side panel, inline-edit cell, ConfirmDelete dialog, unified EmptyState/ErrorState, skeleton for raw tables, breadcrumbs on every page, form dirty-guard, keyboard shortcut map, skip link, `aria-live` region, print stylesheet, RTL layer, `BaseStatusBadge`. |
| Governance | no Storybook/visual regression, no axe/pa11y job, no lint rule for raw colours/fixed px/physical margins. |

## 5. Fix list (ordered by severity)

S1
1. `BaseButton.vue:144` bind `:disabled="disabled || loading"` and `aria-busy`. Small, safe, high value.
2. RTL layer: set `dir` from locale in `app.blade.php:2` plus JS on locale change; migrate `ml/mr/pl/pr/left/right` to logical utilities
   (or add `rtl:` overrides) starting with the shell (`LayoutBasic.vue:11`, `TheSiteSidebar.vue:100,160`, `TheSiteHeader.vue`).
3. Invoice/estimate/bill item editor on phones: stack each line as a card below `md` (`CreateItems.vue`, `CreateItemRow.vue:6-13`),
   fix tax popup offset (`SelectTaxPopup.vue:34`), drop `min-w-[300px]` on totals (`CreateTotal.vue:11`).
4. Keyboard/a11y: make sortable `<th>` focusable buttons with `aria-sort` (`BaseTable.vue:28`); label icon-only buttons; add skip link in
   `LayoutBasic.vue`; give `NotificationRoot.vue` `role="status" aria-live`; replace bare `outline-none` with `focus-visible` rings.

S2
5. Add a `BaseTable` `mobile="cards"` mode and use it for customer portal lists (`customer/views/*/Index.vue`) and the main admin lists.
6. Replace the 24 raw `<table>` usages with `BaseTable` or one shared `DataTable` (sticky header, numeric right align, `tabular-nums`, empty/loading).
7. `BaseInput`/`BaseTextarea`/`BaseMultiselect`: `aria-invalid`, `aria-describedby` linking `BaseInputGroup` error (`BaseInputGroup.vue:37`).
8. Raise light-mode placeholder/icon gray-400 to a token that reaches 4.5:1 (or restrict to decorative use); re-run `scripts/theme-contrast.py`.
9. Modal: `aria-labelledby`, sticky footer, body `max-h` with internal scroll, full-width sheet below `sm`; `grid-cols-3` to `grid-cols-1 sm:grid-cols-3` in `SelectTemplateModal.vue:16`.
10. Unify buttons/inputs heights (one 40 px control height token), fix `primary-outline` conflicting border classes, add `xs` icon classes.
11. Global search keyboard navigation and a command palette (Ctrl/Cmd+K).
12. Merge status badges into `BaseStatusBadge` with icon + text.

S3
13. Add `@media print` for report pages; `motion-reduce` handling; replace inline px widths with tokens.
14. Add axe/Playwright responsive snapshots (375/768/1440, light/dark) to the e2e suite after this audit is verified in a browser.

## 6. Not verified

* Everything visual: actual overflow, truncation, wrapping, dark-mode rendering, focus ring visibility, modal fit on a 375 px screen,
  PDF/print rendering, RTL appearance, real contrast pixels (only token hex values were reasoned about).
* Table behaviour on mobile is inferred from the `BaseTable` markup, not observed.
* Whether committed `public/build` matches `resources/` source.
* Per-page empty/loading/error states beyond grep counts; `tabular-nums` coverage; module-provided pages (`Modules/*`) and mobile app were not covered.
* Pages not opened line-by-line: most views were assessed from grep patterns and a handful of components read in full
  (`BaseButton`, `BaseModal` head, `BaseTable` head, `BaseInput` head, layouts), so unlisted defects will exist.

## 7. Remediation status (source only; `public/build` NOT rebuilt)

Done in `resources/` (needs a rebuild with the pinned toolchain to reach users): C1 (`BaseButton` loading disables + `aria-busy`), C2
(sortable headers are buttons with `aria-sort`), C3 groundwork (`dir`/`lang` from locale in `helpers/direction.js`; `sass/components/rtl.scss`
mirrors physical utilities because Tailwind 3.0.6 has neither `ms-/me-/ps-/pe-` nor `rtl:`), C4 (toast `role=status aria-live`, skip link,
labelled icon buttons in header/toast/file uploader), C5 (`aria-invalid`/`aria-describedby` via `BaseInputGroup`), C12 (light `gray-400` token
now 4.76:1), C15/C16 (`sass/components/a11y.scss`), item editor stacked as cards below `md` and tax popup/totals no longer force overflow
at 375 px (not verified in a browser), 401 handling no longer depends on `statusText`, 11 locale files registered, placeholder drift fixed in
es/nl/pt-br/vi. Mobile: login MFA step (`otp` is sent with the credentials; the API answers 422 `otp: mfa_required`).
Still open: card mode for `BaseTable`, raw `<table>` migration, modal fixes, global search keyboard nav, button/input height tokens, status
badges, mirroring of `space-x-*`/`translate-x-*`/arrow glyphs, skip link on the customer layout, bare `outline-none` focus rings.
