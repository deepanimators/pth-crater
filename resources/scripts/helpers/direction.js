import { watch } from 'vue'

// Locales written right-to-left. Add the code here when a new RTL locale file is registered.
export const RTL_LOCALES = ['ar', 'fa']

export function getDirection(locale) {
  const base = String(locale || 'en').toLowerCase().split(/[-_]/)[0]
  return RTL_LOCALES.includes(base) ? 'rtl' : 'ltr'
}

export function applyDocumentDirection(locale, doc = document) {
  const html = doc.documentElement
  html.setAttribute('dir', getDirection(locale))
  html.setAttribute('lang', String(locale || 'en').replace('_', '-'))
}

// Keep <html dir/lang> in sync with the active vue-i18n locale (legacy or composition mode).
export function syncDirectionWithI18n(i18n) {
  const current = () => {
    const l = i18n.global.locale
    return typeof l === 'string' ? l : l && l.value
  }
  applyDocumentDirection(current())
  watch(current, (locale) => applyDocumentDirection(locale))
}
