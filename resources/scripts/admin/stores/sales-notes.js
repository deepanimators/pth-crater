import axios from 'axios'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'

const BASE = '/api/v1/accounting'

// Sales credit/debit notes, customer credits (advances) and the expense GST split.
export const useSalesNoteStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc({
    id: 'sales-notes',

    actions: {
      request(method, url, data = null, params = null, quiet = false) {
        return new Promise((resolve, reject) => {
          axios({ method, url: BASE + url, data, params })
            .then(resolve)
            .catch((err) => {
              if (!quiet) handleError(err)
              reject(err)
            })
        })
      },

      list(params) {
        return this.request('get', '/sales-notes', null, params, true)
      },
      show(id) {
        return this.request('get', `/sales-notes/${id}`)
      },
      create(data) {
        return this.request('post', '/sales-notes', data)
      },
      update(id, data) {
        return this.request('put', `/sales-notes/${id}`, data)
      },
      remove(id) {
        return this.request('delete', `/sales-notes/${id}`)
      },
      nextNumber(noteType) {
        return this.request('get', '/sales-notes/next-number', null, { note_type: noteType }).then(
          (r) => r.data.nextNumber || ''
        )
      },

      openCredits(customerId = null) {
        return this.request('get', '/credit-settlements/open', null, customerId ? { customer_id: customerId } : null, true)
      },
      reconciliation() {
        return this.request('get', '/credit-settlements/reconciliation', null, null, true)
      },
      settle(data) {
        return this.request('post', '/credit-settlements', data)
      },
      undoSettlement(id) {
        return this.request('delete', `/credit-settlements/${id}`)
      },

      expenseGst(id) {
        return this.request('get', `/expenses/${id}/gst`)
      },
      saveExpenseGst(id, taxes) {
        return this.request('put', `/expenses/${id}/gst`, { taxes })
      },
    },
  })()
}
