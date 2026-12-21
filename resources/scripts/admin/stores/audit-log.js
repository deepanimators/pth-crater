import axios from 'axios'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'

const BASE = '/api/v1/audit-logs'

export const useAuditLogStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore

  return defineStoreFunc({
    id: 'audit-log',

    state: () => ({}),

    actions: {
      list(params) {
        return axios.get(BASE, { params })
      },

      forRecord(type, id) {
        return axios.get(`${BASE}/for/${type}/${id}`)
      },

      verify(params) {
        return new Promise((resolve, reject) => {
          axios
            .get(`${BASE}/verify`, { params })
            .then(resolve)
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      exportCsv(params) {
        return new Promise((resolve, reject) => {
          axios
            .get(`${BASE}/export`, { params, responseType: 'blob' })
            .then(resolve)
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },
    },
  })()
}
