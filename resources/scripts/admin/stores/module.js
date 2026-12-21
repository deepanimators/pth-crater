import axios from 'axios'
import { defineStore } from 'pinia'
import { handleError } from '@/scripts/helpers/error-handling'
import { useNotificationStore } from '@/scripts/stores/notification'

// Settings -> Modules: bundled modules + their licence state, the marketplace connection and
// the per-company enable switches. The server (app/Support/Modules) is the source of truth;
// nothing here decides who may use a module.
export const useModuleStore = (useWindow = false) => {
  const defineStoreFunc = useWindow ? window.pinia.defineStore : defineStore
  const { global } = window.i18n

  const notify = (type, message) => {
    useNotificationStore().showNotification({ type, message })
  }

  // Readable message for a failed module action (402 / 409 / 422 payloads carry `message`).
  const failureMessage = (err, fallbackKey) => {
    const data = err && err.response && err.response.data
    if (data && data.message) return data.message
    if (data && data.error === 'dependency_missing' && data.missing) {
      return global.t('modules.requires_modules', { modules: data.missing.join(', ') })
    }
    return global.t(fallbackKey)
  }

  return defineStoreFunc({
    id: 'modules',

    state: () => ({
      currentModule: {},
      modules: [],
      meta: {
        connected: false,
        error: null,
        marketplace_url: null,
        licence: null,
      },
      loaded: false,
      loadFailed: false,
      apiToken: null,
      currentUser: {
        api_token: null,
      },
      enableModules: [],
    }),

    getters: {
      salesTaxUSEnabled: (state) => state.enableModules.includes('SalesTaxUS'),
      isConnected: (state) => !!state.meta.connected,
    },

    actions: {
      // GET /api/v1/modules -> {data:[modules], meta:{connected, error, licence...}}
      // Never rejects: the page must always render the bundled modules.
      async fetchModules() {
        try {
          const response = await axios.get('/api/v1/modules')
          this.modules = response.data.data || []
          this.meta = Object.assign(
            { connected: false, error: null, marketplace_url: null, licence: null },
            response.data.meta || {}
          )
          this.loadFailed = false
          return response
        } catch (err) {
          this.loadFailed = true
          handleError(err)
          return null
        } finally {
          this.loaded = true
        }
      },

      fetchModule(slug) {
        return new Promise((resolve, reject) => {
          axios
            .get(`/api/v1/modules/${slug}`)
            .then((response) => {
              this.currentModule = response.data.data || {}
              if (response.data.meta && response.data.meta.modules) {
                this.modules = response.data.meta.modules
              }
              if (response.data.meta && 'connected' in response.data.meta) {
                this.meta.connected = !!response.data.meta.connected
              }
              resolve(response)
            })
            .catch((err) => {
              handleError(err)
              reject(err)
            })
        })
      },

      // POST /api/v1/modules/connect {api_token}
      async connect(token) {
        try {
          const response = await axios.post('/api/v1/modules/connect', {
            api_token: token,
          })
          if (response.data.success) {
            this.apiToken = 'connected'
            this.currentUser.api_token = null
            notify('success', global.t('modules.connected_ok'))
          }
          return response
        } catch (err) {
          const data = err.response && err.response.data
          notify(
            'error',
            (data && data.message) || global.t('modules.invalid_api_token')
          )
          return null
        }
      },

      async disconnect() {
        try {
          const response = await axios.post('/api/v1/modules/disconnect')
          if (response.data.success) {
            this.apiToken = null
            notify('success', global.t('modules.disconnected'))
          }
          return response
        } catch (err) {
          handleError(err)
          return null
        }
      },

      // POST /api/v1/modules/refresh -> {success, changed, licence, states}
      async refresh() {
        try {
          const response = await axios.post('/api/v1/modules/refresh')
          if (response.data.success) {
            notify('success', global.t('modules.licences_refreshed'))
          } else if (response.data.error && response.data.error !== 'not_connected') {
            notify('error', global.t('modules.marketplace_offline'))
          }
          return response
        } catch (err) {
          notify('error', failureMessage(err, 'modules.marketplace_offline'))
          return null
        }
      },

      // POST /api/v1/modules/{slug}/enable|disable -> {success, state}
      async toggleModule(slug, enable) {
        try {
          const response = await axios.post(
            `/api/v1/modules/${slug}/${enable ? 'enable' : 'disable'}`
          )
          if (response.data.success) {
            notify(
              'success',
              global.t(enable ? 'modules.module_enabled' : 'modules.module_disabled')
            )
          }
          return response
        } catch (err) {
          notify('error', failureMessage(err, 'general.something_went_wrong'))
          return null
        }
      },

      enableModule(slug) {
        return this.toggleModule(slug, true)
      },

      disableModule(slug) {
        return this.toggleModule(slug, false)
      },

      // POST /api/v1/modules/{slug}/checkout -> {success, url}
      async checkout(slug, payload = {}) {
        try {
          const response = await axios.post(
            `/api/v1/modules/${slug}/checkout`,
            payload
          )
          return response
        } catch (err) {
          const data = err.response && err.response.data
          if (data && data.error === 'not_connected') {
            notify('error', global.t('modules.connect_first'))
          } else {
            notify('error', failureMessage(err, 'modules.checkout_failed'))
          }
          return null
        }
      },
    },
  })()
}
