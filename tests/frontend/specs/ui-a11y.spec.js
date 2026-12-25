// UI audit fixes (docs/enterprise-platform/13-ui-audit.md): a11y, RTL groundwork, responsive item editor, print/motion CSS.
import { describe, it, expect, afterEach } from 'vitest'
import { nextTick, defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { readFileSync, readdirSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import * as sass from 'sass'
import { mountApp } from '../support/mount'
import BaseTable from '@/scripts/components/base/base-table/BaseTable.vue'
import BaseInput from '@/scripts/components/base/BaseInput.vue'
import BaseInputGroup from '@/scripts/components/base/BaseInputGroup.vue'
import BaseTextarea from '@/scripts/components/base/BaseTextarea.vue'
import BaseMultiselect from '@/scripts/components/base-select/BaseMultiselect.vue'
import NotificationRoot from '@/scripts/components/notifications/NotificationRoot.vue'
import NotificationItem from '@/scripts/components/notifications/NotificationItem.vue'
import {
  getDirection,
  applyDocumentDirection,
  syncDirectionWithI18n,
  RTL_LOCALES,
} from '@/scripts/helpers/direction'
import { createI18n } from 'vue-i18n'
import messages from '@/scripts/locales/locales'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const read = (rel) => readFileSync(path.join(root, rel), 'utf8')

describe('BaseTable sortable headers', () => {
  const columns = [
    { key: 'name', label: 'Name' },
    { key: 'note', label: 'Note', sortable: false },
  ]
  const mountTable = () =>
    mountApp(BaseTable, {
      props: { columns, data: [{ name: 'b', note: 'x' }, { name: 'a', note: 'y' }] },
      global: { stubs: { BaseTablePagination: true, BaseIcon: true } },
    })

  it('renders sortable labels as buttons and leaves other headers plain', async () => {
    const w = mountTable()
    await nextTick()
    const ths = w.findAll('th')
    expect(ths[0].find('button[type="button"]').exists()).toBe(true)
    expect(ths[1].find('button').exists()).toBe(false)
    expect(ths[1].attributes('aria-sort')).toBeUndefined()
  })

  it('exposes aria-sort (none, ascending, descending) and toggles via keyboard-activated button click', async () => {
    const w = mountTable()
    await nextTick()
    expect(w.findAll('th')[0].attributes('aria-sort')).toBe('none')
    await w.findAll('th')[0].find('button').trigger('click')
    expect(w.findAll('th')[0].attributes('aria-sort')).toBe('ascending')
    await w.findAll('th')[0].find('button').trigger('click')
    expect(w.findAll('th')[0].attributes('aria-sort')).toBe('descending')
  })
})

describe('toast live region and close button', () => {
  it('NotificationRoot is a polite live region', () => {
    const w = mountApp(NotificationRoot)
    expect(w.attributes('role')).toBe('status')
    expect(w.attributes('aria-live')).toBe('polite')
  })

  it('NotificationItem close button has an accessible name', () => {
    const w = mountApp(NotificationItem, { props: { notification: { id: 'a', type: 'error', message: 'm' } } })
    expect(w.find('button').attributes('aria-label')).toBe('Close')
  })
})

describe('form errors are linked to the control', () => {
  const group = (control, error) =>
    mountApp(BaseInputGroup, {
      props: { label: 'L', error },
      slots: { default: control },
    })
  const Wrap = (Comp, props) =>
    defineComponent({
      components: { BaseInputGroup, Comp },
      setup: () => () => h(BaseInputGroup, { label: 'L', error: props.error }, () => h(Comp, props.attrs)),
    })

  it('BaseInput inside a group with an error gets aria-invalid + aria-describedby pointing at the error element', () => {
    const w = mountApp(Wrap(BaseInput, { error: 'Required', attrs: { modelValue: '' } }))
    const input = w.find('input')
    const errEl = w.find('[role="alert"]')
    expect(errEl.text()).toBe('Required')
    expect(errEl.attributes('id')).toBeTruthy()
    expect(input.attributes('aria-invalid')).toBe('true')
    expect(input.attributes('aria-describedby')).toBe(errEl.attributes('id'))
  })

  it('BaseTextarea behaves the same', () => {
    const w = mountApp(Wrap(BaseTextarea, { error: 'Too long', attrs: { modelValue: '' } }))
    expect(w.find('textarea').attributes('aria-invalid')).toBe('true')
    expect(w.find('textarea').attributes('aria-describedby')).toBe(w.find('[role="alert"]').attributes('id'))
  })

  it('BaseMultiselect root gets aria-invalid and aria-describedby', () => {
    const w = mountApp(Wrap(BaseMultiselect, { error: 'Pick one', attrs: { modelValue: null, options: ['a', 'b'] } }))
    const el = w.find('[aria-invalid="true"]')
    expect(el.exists()).toBe(true)
    expect(el.attributes('aria-describedby')).toBe(w.find('[role="alert"]').attributes('id'))
  })

  it('no error: no aria-invalid / aria-describedby and no alert element', () => {
    const w = mountApp(Wrap(BaseInput, { error: '', attrs: { modelValue: '' } }))
    expect(w.find('input').attributes('aria-invalid')).toBeUndefined()
    expect(w.find('input').attributes('aria-describedby')).toBeUndefined()
    expect(w.find('[role="alert"]').exists()).toBe(false)
  })

  it('standalone BaseInput honours the invalid prop', () => {
    const w = mountApp(BaseInput, { props: { modelValue: '', invalid: true } })
    expect(w.find('input').attributes('aria-invalid')).toBe('true')
    expect(w.find('input').attributes('aria-describedby')).toBeUndefined()
  })

  it('an explicit aria-describedby attr wins', () => {
    const w = mountApp(Wrap(BaseInput, { error: 'E', attrs: { modelValue: '', 'aria-describedby': 'mine' } }))
    expect(w.find('input').attributes('aria-describedby')).toBe('mine')
  })

  it('two groups get distinct error ids', () => {
    const a = group('<input/>', 'A')
    const b = group('<input/>', 'B')
    expect(a.find('[role="alert"]').attributes('id')).not.toBe(b.find('[role="alert"]').attributes('id'))
  })
})

describe('document direction from locale', () => {
  afterEach(() => {
    document.documentElement.removeAttribute('dir')
    document.documentElement.removeAttribute('lang')
  })

  it('ar and fa are rtl, everything else ltr', () => {
    expect(RTL_LOCALES).toEqual(['ar', 'fa'])
    expect(getDirection('ar')).toBe('rtl')
    expect(getDirection('fa')).toBe('rtl')
    expect(getDirection('fa-IR')).toBe('rtl')
    expect(getDirection('en')).toBe('ltr')
    expect(getDirection('pt_BR')).toBe('ltr')
    expect(getDirection(undefined)).toBe('ltr')
  })

  it('applyDocumentDirection sets dir and lang on <html>', () => {
    applyDocumentDirection('pt_BR')
    expect(document.documentElement.getAttribute('dir')).toBe('ltr')
    expect(document.documentElement.getAttribute('lang')).toBe('pt-BR')
    applyDocumentDirection('ar')
    expect(document.documentElement.getAttribute('dir')).toBe('rtl')
  })

  it('syncDirectionWithI18n follows locale changes (legacy vue-i18n as in Crater.js)', async () => {
    const i18n = createI18n({ locale: 'en', fallbackLocale: 'en', messages: { en: {}, ar: {} } })
    syncDirectionWithI18n(i18n)
    expect(document.documentElement.getAttribute('dir')).toBe('ltr')
    i18n.global.locale = 'ar'
    await nextTick()
    expect(document.documentElement.getAttribute('dir')).toBe('rtl')
    i18n.global.locale = 'en'
    await nextTick()
    expect(document.documentElement.getAttribute('dir')).toBe('ltr')
  })
})

describe('locale registry and placeholders', () => {
  it('every locale json is registered in locales.js', () => {
    const files = readdirSync(path.join(root, 'resources/scripts/locales'))
      .filter((f) => f.endsWith('.json'))
      .map((f) => f.replace('.json', '').replace('-', '_'))
      .sort()
    expect(Object.keys(messages).map((k) => k.toLowerCase()).sort()).toEqual(files)
    for (const l of ['fa', 'fi', 'hi', 'id', 'lt', 'pt', 'ro', 'ru', 'sl', 'tr', 'zh']) {
      expect(messages[l].general.save).toBeTruthy()
    }
  })

  it('no placeholder uses a translated (non-ASCII) name such as {días}', () => {
    const bad = []
    for (const [loc, msgs] of Object.entries(messages)) {
      const walk = (n, p) => {
        for (const [k, v] of Object.entries(n)) {
          if (v && typeof v === 'object') walk(v, `${p}${k}.`)
          else if (typeof v === 'string' && /\{[^}]*[^\x00-\x7F][^}]*\}/.test(v)) bad.push(`${loc}:${p}${k}`)
        }
      }
      walk(msgs, '')
    }
    expect(bad).toEqual([])
  })

  it('es/nl/pt-br/vi day/month/year placeholders match en', () => {
    for (const l of ['es', 'nl', 'pt_BR', 'vi']) {
      expect(messages[l].invoices.days).toMatch(/^\{days\}/)
      expect(messages[l].invoices.months).toMatch(/\{months\}/)
      expect(messages[l].invoices.years).toMatch(/\{years\}/)
    }
  })

  it('new a11y strings exist in every web locale', () => {
    for (const [loc, m] of Object.entries(messages)) {
      for (const k of ['close', 'skip_to_content', 'toggle_menu']) expect(m.general[k], `${loc}.${k}`).toBeTruthy()
    }
  })
})

describe('stylesheets', () => {
  const compile = (rel) => sass.compile(path.join(root, rel)).css

  it('a11y.scss: reduced motion and print rules', () => {
    const css = compile('resources/sass/components/a11y.scss')
    expect(css).toMatch(/@media \(prefers-reduced-motion: reduce\)/)
    expect(css).toMatch(/animation-duration: 0\.01ms !important/)
    expect(css).toMatch(/@media print/)
    expect(css).toMatch(/header\.fixed/)
  })

  it('rtl.scss mirrors physical utilities under [dir=rtl], incl. responsive, and skips elements using both sides', () => {
    const css = compile('resources/sass/components/rtl.scss')
    expect(css).toMatch(/\[dir=rtl\] \.ml-3:not\(\[class\*=mr-\]\) \{\s*margin-left: 0;\s*margin-right: 0\.75rem;/)
    expect(css).toMatch(/\[dir=rtl\] \.pr-10:not\(\[class\*=pl-\]\) \{\s*padding-right: 0;\s*padding-left: 2\.5rem;/)
    expect(css).toMatch(/\[dir=rtl\] \.left-0:not\(\[class\*=right-\]\) \{\s*left: auto;\s*right: 0;/)
    expect(css).toMatch(/\[dir=rtl\] \.text-left \{\s*text-align: right;/)
    expect(css).toMatch(/\.md\\:pl-56:not/)
    expect(css).toMatch(/@media \(min-width: 768px\)/)
  })

  it('crater.scss imports the new partials and light gray-400 token is AA', () => {
    const main = read('resources/sass/crater.scss')
    expect(main).toMatch(/components\/a11y\.scss/)
    expect(main).toMatch(/components\/rtl\.scss/)
    expect(read('resources/sass/theme.scss')).toMatch(/:root \{[^}]*--c-gray-400: 100, 116, 139;/s)
  })
})

describe('responsive item editor and shell (source contracts)', () => {
  it('SelectTaxPopup no longer pins min-width:350px + margin-left:62px inline (overflowed 375px)', () => {
    const src = read('resources/scripts/admin/components/estimate-invoice-common/SelectTaxPopup.vue')
    expect(src).not.toMatch(/min-width:\s*350px/)
    expect(src).not.toMatch(/margin-left:\s*62px/)
    expect(src).toMatch(/max-w-\[350px\]/)
    expect(src).toMatch(/sm:min-w-\[350px\]/)
  })

  it('CreateTotal only forces min-width from sm up', () => {
    const src = read('resources/scripts/admin/components/estimate-invoice-common/CreateTotal.vue')
    expect(src).not.toMatch(/^\s+min-w-\[300px\]$/m)
    expect(src).toMatch(/sm:min-w-\[300px\]/)
  })

  it('CreateItems stacks rows below md using data-label cells', () => {
    const items = read('resources/scripts/admin/components/estimate-invoice-common/CreateItems.vue')
    const row = read('resources/scripts/admin/components/estimate-invoice-common/CreateItemRow.vue')
    expect(items).toMatch(/@media \(max-width: 767px\)/)
    expect(items).toMatch(/content: attr\(data-label\)/)
    expect(row).toMatch(/item-row-table/)
    expect((row.match(/:data-label=/g) || []).length).toBe(5)
  })

  it('admin layout has a skip link targeting a focusable <main id="main-content">; menu toggle is a labelled button', () => {
    const layout = read('resources/scripts/admin/layouts/LayoutBasic.vue')
    expect(layout).toMatch(/href="#main-content"/)
    expect(layout).toMatch(/general\.skip_to_content/)
    expect(layout).toMatch(/id="main-content"\s+tabindex="-1"/)
    const header = read('resources/scripts/admin/layouts/partials/TheSiteHeader.vue')
    expect(header).toMatch(/aria-label="\$t\('general\.toggle_menu'\)"/)
    expect(header).toMatch(/role="button"/)
  })
})
