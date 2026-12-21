import axios from 'axios'
import { defineStore } from 'pinia'
import { API } from '@/scripts/helpers/accounting'

/** Bank accounts, statement import, bank transactions, categories and categorisation rules. */
export const useBankingStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc({
    id: 'banking',

    state: () => ({
      summary: {
        total_balance: 0,
        active_accounts: 0,
        recent_transactions_count: 0,
        plaid_configured: false,
        accounts: [],
      },
      bankAccounts: [],
      transactions: [],
      transactionsMeta: { current_page: 1, last_page: 1, total: 0 },
      categories: [],
      rules: [],
    }),

    actions: {
      // ------------------------------------------------------------- accounts

      async fetchSummary() {
        const res = await axios.get(`${API}/bank-accounts/summary`)
        this.summary = res.data

        return res
      },

      async fetchBankAccounts(params = {}) {
        const res = await axios.get(`${API}/bank-accounts`, { params })
        this.bankAccounts = res.data.data

        return res
      },

      createBankAccount(data) {
        return axios.post(`${API}/bank-accounts`, data)
      },

      updateBankAccount(id, data) {
        return axios.put(`${API}/bank-accounts/${id}`, data)
      },

      deleteBankAccount(id) {
        return axios.delete(`${API}/bank-accounts/${id}`)
      },

      fetchReconciliation(id, asOf = null) {
        return axios.get(`${API}/bank-accounts/${id}/reconciliation`, {
          params: asOf ? { as_of: asOf } : {},
        })
      },

      // ------------------------------------------------------------- import

      importPreview(id, payload) {
        return axios.post(`${API}/bank-accounts/${id}/import/preview`, payload)
      },

      importRows(id, payload) {
        return axios.post(`${API}/bank-accounts/${id}/import`, payload)
      },

      // ------------------------------------------------------------- transactions

      async fetchTransactions(params = {}) {
        const res = await axios.get(`${API}/bank-transactions`, { params })
        this.transactions = res.data.data
        this.transactionsMeta = res.data.meta || this.transactionsMeta

        return res
      },

      fetchTransaction(id) {
        return axios.get(`${API}/bank-transactions/${id}`)
      },

      categorize(id, data) {
        return axios.post(`${API}/bank-transactions/${id}/categorize`, data)
      },

      matchTransaction(id, data) {
        return axios.post(`${API}/bank-transactions/${id}/match`, data)
      },

      ignoreTransaction(id) {
        return axios.post(`${API}/bank-transactions/${id}/ignore`)
      },

      undoTransaction(id) {
        return axios.post(`${API}/bank-transactions/${id}/undo`)
      },

      autoCategorize(data = {}) {
        return axios.post(`${API}/bank-transactions/auto-categorize`, data)
      },

      // ------------------------------------------------------------- categories & rules

      async fetchCategories(params = {}) {
        const res = await axios.get(`${API}/transaction-categories`, { params })
        this.categories = res.data.data

        return res
      },

      createCategory(data) {
        return axios.post(`${API}/transaction-categories`, data)
      },

      updateCategory(id, data) {
        return axios.put(`${API}/transaction-categories/${id}`, data)
      },

      deleteCategory(id) {
        return axios.delete(`${API}/transaction-categories/${id}`)
      },

      async fetchRules(params = {}) {
        const res = await axios.get(`${API}/rules`, { params })
        this.rules = res.data.data

        return res
      },

      createRule(data) {
        return axios.post(`${API}/rules`, data)
      },

      updateRule(id, data) {
        return axios.put(`${API}/rules/${id}`, data)
      },

      deleteRule(id) {
        return axios.delete(`${API}/rules/${id}`)
      },

      // ------------------------------------------------------------- plaid

      plaidLinkToken() {
        return axios.post(`${API}/plaid/link-token`)
      },

      plaidExchange(data) {
        return axios.post(`${API}/plaid/exchange`, data)
      },

      plaidSync(bankAccountId) {
        return axios.post(`${API}/plaid/sync`, { bank_account_id: bankAccountId })
      },
    },
  })()
}
