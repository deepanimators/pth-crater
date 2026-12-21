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
Title keys already exist in every locale: `navigation.*` (added by the sidebar work) plus `accounting.reports` for the ledger-reports entry.
Icons are heroicons v1 *outline* names (what `BaseIcon` accepts).

| Group (title key) | Entry (title key) | URL | Icon | Visible when |
|---|---|---|---|---|
| `navigation.group_accounting` | `navigation.chart_of_accounts` | `/admin/accounting/accounts` | `BookOpenIcon` | owner |
| | `navigation.journal_entries` | `/admin/accounting/journal-entries` | `ClipboardListIcon` | owner |
| `navigation.group_banking` | `navigation.bank_accounts` | `/admin/banking/accounts` | `LibraryIcon` | owner |
| | `navigation.transactions` | `/admin/banking/transactions` | `SwitchHorizontalIcon` | owner |
| | `navigation.transaction_categories` | `/admin/banking/categories` | `ViewGridIcon` | owner |
| `navigation.group_administration` (next to the existing Reports entry) | `accounting.reports` | `/admin/reports/accounting` | `DocumentReportIcon` | owner |

Notes
* The existing **Reports** page (`/admin/reports`: sales, profit & loss, expenses, taxes) is untouched; the ledger reports live under `/admin/reports/accounting` and are listed on the "Accounting reports" index page. Either add the entry above or a link inside the existing Reports page.
* "New journal entry" is reached from the list page button (`/admin/accounting/journal-entries/create`).
* Transactions deep links: `/admin/banking/transactions?bank_account_id=<id>&status=<uncategorized|categorized|matched|ignored>` (used by the bank cards and the reconcile dialog).
* Module licensing: when the API answers `402 module_not_licensed` every page shows a "Buy module" card (payload `buy_url` / `manage_url`), so the menu can stay visible; MOD-5 may hide the entries for unlicensed companies if it prefers.
* Money, dates and number formats come from the company currency / `moment_date_format` setting; all pages are owner-only and mobile friendly (tables stack on small screens).
