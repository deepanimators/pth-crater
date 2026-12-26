import { createApp } from 'vue'
import * as Sentry from '@sentry/vue'
import App from '@/scripts/App.vue'
import { createI18n } from 'vue-i18n'
import messages from '@/scripts/locales/locales'
import router from '@/scripts/router/index'
import { defineGlobalComponents } from './global-components'
import utils from '@/scripts/helpers/utilities.js'
import _ from 'lodash'
import Maska from 'maska'
import { VTooltip } from 'v-tooltip'
import { syncDirectionWithI18n } from '@/scripts/helpers/direction'

const app = createApp(App)

export default class Crater {
  constructor() {
    this.bootingCallbacks = []
    this.messages = messages
  }

  booting(callback) {
    this.bootingCallbacks.push(callback)
  }

  executeCallbacks() {
    this.bootingCallbacks.forEach((callback) => {
      callback(app, router)
    })
  }

  addMessages(moduleMessages = []) {
    _.merge(this.messages, moduleMessages)
  }

  start() {
    this.executeCallbacks()

    defineGlobalComponents(app)

    app.provide('$utils', utils)

    const i18n = createI18n({
      locale: 'en',
      fallbackLocale: 'en',
      globalInjection: true,
      messages: this.messages,
    })

    window.i18n = i18n

    syncDirectionWithI18n(i18n)

    const { createPinia } = window.pinia

    app.use(router)
    app.use(Maska)
    app.use(i18n)
    app.use(createPinia())
    app.provide('utils', utils)
    app.directive('tooltip', VTooltip)

    if (window.sentry_dsn) {
      Sentry.init({
        app,
        dsn: window.sentry_dsn,
        environment: window.sentry_environment || 'production',
        release: window.sentry_release || undefined,
        tracesSampleRate: 0.1,
        sendDefaultPii: false,
        // third-party scripts injected into the page (browser extensions, the Vercel preview toolbar) are not our bugs
        denyUrls: [/^chrome-extension:\/\//i, /^moz-extension:\/\//i, /^safari-extension:\/\//i, /vercel\.live/i],
      })
    }

    app.mount('body')
  }
}
