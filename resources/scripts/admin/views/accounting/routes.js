/**
 * Route records of the Accounting + Banking screens.
 *
 * They are children of the `/admin` route (LayoutBasic) in admin-router.js, so `path` is RELATIVE to /admin:
 *   children: [ ...existing, ...accountingRoutes ]
 * Final URLs: /admin/accounting/..., /admin/banking/..., /admin/reports/accounting/...
 * All screens are owner-only (the API enforces `manage accounting`; the route meta hides them from others).
 */
const ChartOfAccounts = () => import('@/scripts/admin/views/accounting/ChartOfAccounts.vue')
const JournalEntries = () => import('@/scripts/admin/views/accounting/JournalEntries.vue')
const JournalEntryCreate = () => import('@/scripts/admin/views/accounting/JournalEntryCreate.vue')
const BankAccounts = () => import('@/scripts/admin/views/accounting/BankAccounts.vue')
const BankTransactions = () => import('@/scripts/admin/views/accounting/BankTransactions.vue')
const TransactionCategories = () => import('@/scripts/admin/views/accounting/TransactionCategories.vue')
const ReportsIndex = () => import('@/scripts/admin/views/accounting/reports/ReportsIndex.vue')
const TrialBalance = () => import('@/scripts/admin/views/accounting/reports/TrialBalance.vue')
const BalanceSheet = () => import('@/scripts/admin/views/accounting/reports/BalanceSheet.vue')
const IncomeStatement = () => import('@/scripts/admin/views/accounting/reports/IncomeStatement.vue')
const CashFlow = () => import('@/scripts/admin/views/accounting/reports/CashFlow.vue')
const GeneralLedger = () => import('@/scripts/admin/views/accounting/reports/GeneralLedger.vue')
const ArAging = () => import('@/scripts/admin/views/accounting/reports/ArAging.vue')
const SalesNoteIndex = () => import('@/scripts/admin/views/accounting/notes/SalesNoteIndex.vue')
const SalesNoteCreate = () => import('@/scripts/admin/views/accounting/notes/SalesNoteCreate.vue')
const SalesNoteView = () => import('@/scripts/admin/views/accounting/notes/SalesNoteView.vue')
const CustomerCredits = () => import('@/scripts/admin/views/accounting/CustomerCredits.vue')
const ExpenseGst = () => import('@/scripts/admin/views/accounting/ExpenseGst.vue')

const meta = { isOwner: true }

export const accountingRoutes = [
  // Accounting
  { path: 'accounting/accounts', name: 'accounting.accounts', meta, component: ChartOfAccounts },
  { path: 'accounting/journal-entries', name: 'accounting.journal-entries', meta, component: JournalEntries },
  { path: 'accounting/journal-entries/create', name: 'accounting.journal-entries.create', meta, component: JournalEntryCreate },

  // Sales credit / debit notes, customer credits (advances, refunds), expense GST split
  { path: 'accounting/credit-notes', name: 'accounting.credit-notes', meta: { ...meta, noteType: 'credit' }, component: SalesNoteIndex },
  { path: 'accounting/credit-notes/create', name: 'accounting.credit-notes.create', meta: { ...meta, noteType: 'credit' }, component: SalesNoteCreate },
  { path: 'accounting/debit-notes', name: 'accounting.debit-notes', meta: { ...meta, noteType: 'debit' }, component: SalesNoteIndex },
  { path: 'accounting/debit-notes/create', name: 'accounting.debit-notes.create', meta: { ...meta, noteType: 'debit' }, component: SalesNoteCreate },
  { path: 'accounting/sales-notes/:id/view', name: 'accounting.sales-notes.view', meta, component: SalesNoteView },
  { path: 'accounting/sales-notes/:id/edit', name: 'accounting.sales-notes.edit', meta, component: SalesNoteCreate },
  { path: 'accounting/customer-credits', name: 'accounting.customer-credits', meta, component: CustomerCredits },
  { path: 'accounting/expense-gst', name: 'accounting.expense-gst', meta, component: ExpenseGst },

  // Banking & Transactions
  { path: 'banking/accounts', name: 'banking.accounts', meta, component: BankAccounts },
  { path: 'banking/transactions', name: 'banking.transactions', meta, component: BankTransactions },
  { path: 'banking/categories', name: 'banking.categories', meta, component: TransactionCategories },

  // Ledger reports
  { path: 'reports/accounting', name: 'accounting.reports', meta, component: ReportsIndex },
  { path: 'reports/accounting/trial-balance', name: 'accounting.reports.trial-balance', meta, component: TrialBalance },
  { path: 'reports/accounting/balance-sheet', name: 'accounting.reports.balance-sheet', meta, component: BalanceSheet },
  { path: 'reports/accounting/income-statement', name: 'accounting.reports.income-statement', meta, component: IncomeStatement },
  { path: 'reports/accounting/cash-flow', name: 'accounting.reports.cash-flow', meta, component: CashFlow },
  { path: 'reports/accounting/general-ledger', name: 'accounting.reports.general-ledger', meta, component: GeneralLedger },
  { path: 'reports/accounting/ar-aging', name: 'accounting.reports.ar-aging', meta, component: ArAging },
]

export default accountingRoutes
