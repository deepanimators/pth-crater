import axios from 'axios'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'

const BASE = '/api/v1/purchases'

// One small store for every purchases resource (vendors, bills, bill-payments,
// vendor-estimates). The API is uniform: list / show / create / update / delete
// plus a few POST actions (receive, clone, convert).
export const usePurchaseStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc({
    id: 'purchases',

    state: () => ({
      nextNumbers: {},
    }),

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

      list(resource, params) {
        return this.request('get', `/${resource}`, null, params, true)
      },

      show(resource, id) {
        return this.request('get', `/${resource}/${id}`)
      },

      create(resource, data) {
        return this.request('post', `/${resource}`, data)
      },

      update(resource, id, data) {
        return this.request('put', `/${resource}/${id}`, data)
      },

      remove(resource, id) {
        return this.request('delete', `/${resource}/${id}`)
      },

      action(resource, id, name, data = {}) {
        return this.request('post', `/${resource}/${id}/${name}`, data)
      },

      vendorStats(id) {
        return this.request('get', `/vendors/${id}/stats`)
      },

      nextNumber(key) {
        return this.request('get', '/next-number', null, { key }).then(
          (response) => {
            const d = response.data
            return d.nextNumber || ''
          }
        )
      },

      apAging(params) {
        return axios.get('/api/v1/accounting/reports/ap-aging', { params })
      },
    },
  })()
}
