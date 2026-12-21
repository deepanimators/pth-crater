import axios from 'axios'
import { defineStore } from 'pinia'
import { API } from '@/scripts/helpers/accounting'

/**
 * Chart of accounts, journal entries and the ledger reports.
 * Actions reject with the axios error: the pages use `useGate().run()` (helpers/accounting.js) so access errors
 * (402 module_not_licensed, 403 accounting_disabled) render the gate card and other errors a notification.
 */
export const useAccountingStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc({
    id: 'accounting',

    state: () => ({
      accounts: [],
      accountsLoaded: false,
      tree: [],
      entries: [],
      entriesMeta: { current_page: 1, last_page: 1, total: 0 },
    }),

    getters: {
      /** postable accounts: active, not a group */
      postableAccounts: (state) =>
        state.accounts.filter((a) => a.is_active && a.subtype !== 'group'),
    },

    actions: {
      // ------------------------------------------------------------- accounts

      async fetchAccounts(params = {}) {
        const res = await axios.get(`${API}/accounts`, {
          params: { limit: 'all', ...params },
        })
        this.accounts = res.data.data
        this.accountsLoaded = true

        return res
      },

      async ensureAccounts() {
        if (!this.accountsLoaded) {
          await this.fetchAccounts()
        }

        return this.accounts
      },

      async fetchTree(params = {}) {
        const res = await axios.get(`${API}/accounts/tree`, {
          params: { with_balances: 1, ...params },
        })
        this.tree = res.data.data

        return res
      },

      async createAccount(data) {
        const res = await axios.post(`${API}/accounts`, data)
        this.accountsLoaded = false

        return res
      },

      async updateAccount(id, data) {
        const res = await axios.put(`${API}/accounts/${id}`, data)
        this.accountsLoaded = false

        return res
      },

      async deleteAccount(id) {
        const res = await axios.delete(`${API}/accounts/${id}`)
        this.accountsLoaded = false

        return res
      },

      // ------------------------------------------------------------- journal

      async fetchEntries(params = {}) {
        const res = await axios.get(`${API}/journal-entries`, { params })
        this.entries = res.data.data
        this.entriesMeta = res.data.meta || this.entriesMeta

        return res
      },

      fetchEntry(id) {
        return axios.get(`${API}/journal-entries/${id}`)
      },

      createEntry(data) {
        return axios.post(`${API}/journal-entries`, data)
      },

      voidEntry(id) {
        return axios.post(`${API}/journal-entries/${id}/void`)
      },

      reverseEntry(id, date) {
        return axios.post(`${API}/journal-entries/${id}/reverse`, { date })
      },

      // ------------------------------------------------------------- reports

      async fetchReport(name, params = {}) {
        const res = await axios.get(`${API}/reports/${name}`, {
          params: { format: 'json', ...params },
        })

        return res.data.data
      },
    },
  })()
}
