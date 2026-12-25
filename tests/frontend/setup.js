import { vi, beforeEach } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import { readFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const en = JSON.parse(
  readFileSync(path.join(here, '../../resources/scripts/locales/en.json'), 'utf8')
)

// Mirrors resources/scripts/plugins/i18n.js (stores read window.i18n.global at call time).
export const i18n = createI18n({
  legacy: false,
  locale: 'en',
  fallbackLocale: 'en',
  messages: { en },
  silentTranslationWarn: true,
  silentFallbackWarn: true,
  missingWarn: false,
  fallbackWarn: false,
})
window.i18n = i18n

beforeEach(() => {
  setActivePinia(createPinia())
  window.router = { push: vi.fn() }
  localStorage.clear()
})
