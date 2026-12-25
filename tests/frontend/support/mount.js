import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createRouter, createMemoryHistory } from 'vue-router'
import { i18n } from '../setup'
import utils from '@/scripts/helpers/utilities'

// Reusable base components (a curated list: the app registers all of them globally via import.meta.glob).
import BaseInput from '@/scripts/components/base/BaseInput.vue'
import BaseInputGroup from '@/scripts/components/base/BaseInputGroup.vue'
import BaseButton from '@/scripts/components/base/BaseButton.vue'
import BaseCustomTag from '@/scripts/components/base/BaseCustomTag.vue'
import BaseIcon from '@/scripts/components/base/BaseIcon.vue'
import BaseFormatMoney from '@/scripts/components/base/BaseFormatMoney.vue'
import BaseContentPlaceholders from '@/scripts/components/base/BaseContentPlaceholders.vue'
import BaseContentPlaceholdersText from '@/scripts/components/base/BaseContentPlaceholdersText.vue'
import BaseContentPlaceholdersBox from '@/scripts/components/base/BaseContentPlaceholdersBox.vue'

export const baseComponents = {
  BaseInput, BaseInputGroup, BaseButton, BaseCustomTag, BaseIcon, BaseFormatMoney,
  BaseContentPlaceholders, BaseContentPlaceholdersText, BaseContentPlaceholdersBox,
}

export function makeRouter(routes = []) {
  return createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { template: '<div/>' } }, ...routes],
  })
}

export function mountApp(component, options = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = options.router || makeRouter()
  return mount(component, {
    ...options,
    global: {
      plugins: [pinia, i18n, router],
      components: { ...baseComponents, ...(options.components || {}) },
      provide: { $utils: utils, utils, ...(options.provide || {}) },
      directives: { tooltip: {} },
      stubs: { teleport: true, ...(options.stubs || {}) },
      ...(options.global || {}),
    },
  })
}
