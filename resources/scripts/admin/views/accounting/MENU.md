# Menu + routing hand-off for TASK F2

Nothing in `router/`, the sidebar/menu config or `config/crater.php` was edited by F1.

## 1. Routes
`resources/scripts/admin/views/accounting/routes.js` exports `accountingRoutes` (default export too). The `path`s are
**relative to `/admin`** (they are children of the LayoutBasic route in `admin/admin-router.js`):

```js
import { accountingRoutes } from '@/scripts/admin/views/accounting/routes'
// inside { path: '/admin', component: LayoutBasic, children: [ ...existing, ...accountingRoutes ] }
```

All records carry `meta: { isOwner: true }` (the API is owner-only: gate `manage accounting`).
Names: `accounting.accounts`, `accounting.journal-entries`, `accounting.journal-entries.create`, `banking.accounts`,
`banking.transactions`, `banking.categories`, `accounting.reports`, `accounting.reports.{trial-balance|balance-sheet|income-statement|cash-flow|general-ledger|ar-aging}`.

## 2. Menu entries (sidebar groups follow the reference design)
Titles are i18n keys that already exist in every locale (`accounting.menu.*`). Icon names are heroicons v1 *outline* names (what `BaseIcon` accepts).

| Group (title key) | Entry (title key) | Route (url) | Icon | Visible when |
|---|---|---|---|---|
| `accounting.menu.group_accounting` ("Accounting") | `accounting.menu.chart_of_accounts` | `/admin/accounting/accounts` | `BookOpenIcon` | owner |
| | `accounting.menu.journal_entries` | `/admin/accounting/journal-entries` | `ClipboardListIcon` | owner |
| `accounting.menu.group_banking` ("Banking & Transactions") | `accounting.menu.bank_accounts` | `/admin/banking/accounts` | `LibraryIcon` | owner |
| | `accounting.menu.transactions` | `/admin/banking/transactions` | `SwitchHorizontalIcon` | owner |
| | `accounting.menu.transaction_categories` | `/admin/banking/categories` | `ViewGridIcon` | owner |
| `accounting.menu.group_administration` ("Administration") — existing Reports entry | `accounting.menu.accounting_reports` | `/admin/reports/accounting` | `DocumentReportIcon` | owner |

Notes
* Group headings: `accounting.menu.group_accounting`, `accounting.menu.group_banking`. "Purchases & Payables", "Sales & Receivables" and "Administration" are F2's.
* The existing **Reports** page (`/admin/reports`: sales, profit & loss, expenses, taxes) is untouched; the ledger reports live under `/admin/reports/accounting` and are linked from the new "Accounting reports" index page. Either add the entry above or a link inside the existing Reports page.
* "Journal entry → New" is reached from the list page button (`/admin/accounting/journal-entries/create`).
* Module licensing: when the API answers `402 module_not_licensed` every page shows a "Buy module" card (payload `buy_url` / `manage_url`), so the menu can stay visible; F2/MOD-5 may hide the entries for unlicensed companies if it prefers.
