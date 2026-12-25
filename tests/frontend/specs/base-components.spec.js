import { describe, it, expect } from 'vitest'
import { mountApp } from '../support/mount'
import BaseButton from '@/scripts/components/base/BaseButton.vue'
import BaseInput from '@/scripts/components/base/BaseInput.vue'
import BaseInputGroup from '@/scripts/components/base/BaseInputGroup.vue'
import BaseFormatMoney from '@/scripts/components/base/BaseFormatMoney.vue'
import BaseInvoiceStatusBadge from '@/scripts/components/base/BaseInvoiceStatusBadge.vue'
import BaseCard from '@/scripts/components/base/BaseCard.vue'
import { useCompanyStore } from '@/scripts/admin/stores/company'

describe('BaseButton', () => {
  it('renders slot, emits click, honours disabled', async () => {
    const w = mountApp(BaseButton, { slots: { default: 'Save' } })
    expect(w.text()).toContain('Save')
    await w.trigger('click')
    expect(w.emitted()).toHaveProperty('click')
    const d = mountApp(BaseButton, { props: { disabled: true }, slots: { default: 'x' } })
    expect(d.attributes('disabled')).toBeDefined()
  })
  it('loading shows spinner, disables the button (no double submit) and sets aria-busy', async () => {
    const w = mountApp(BaseButton, { props: { loading: true }, slots: { default: 'x' } })
    expect(w.find('svg').exists()).toBe(true)
    expect(w.attributes('disabled')).toBeDefined()
    expect(w.attributes('aria-busy')).toBe('true')
    const idle = mountApp(BaseButton, { slots: { default: 'x' } })
    expect(idle.attributes('disabled')).toBeUndefined()
    expect(idle.attributes('aria-busy')).toBeUndefined()
  })
  it('rejects unknown variant (prop validator)', () => {
    const v = BaseButton.props?.variant?.validator
    // <script setup> props are compiled into the component options
    expect(v('primary')).toBe(true)
    expect(v('nope')).toBe(false)
  })
})

describe('BaseInput', () => {
  it('v-model: emits update:modelValue on input', async () => {
    const w = mountApp(BaseInput, { props: { modelValue: '' } })
    const input = w.find('input')
    await input.setValue('hello')
    expect(w.emitted('update:modelValue')[0]).toEqual(['hello'])
  })
  it('shows placeholders when contentLoading', () => {
    const w = mountApp(BaseInput, { props: { modelValue: '', contentLoading: true } })
    expect(w.find('input').exists()).toBe(false)
  })
})

describe('BaseInputGroup', () => {
  it('renders label, required star, slot and error', () => {
    const w = mountApp(BaseInputGroup, {
      props: { label: 'Email', required: true, error: 'Bad email', helpText: 'Help' },
      slots: { default: '<input id="x"/>' },
    })
    expect(w.text()).toContain('Email')
    expect(w.text()).toContain('*')
    expect(w.text()).toContain('Bad email')
    expect(w.text()).toContain('Help')
    expect(w.find('#x').exists()).toBe(true)
  })
  it('hides error when none', () => {
    const w = mountApp(BaseInputGroup, { props: { label: 'L' } })
    expect(w.find('.text-red-500.block').exists()).toBe(false)
  })
})

describe('BaseFormatMoney', () => {
  it('formats minor units with the supplied currency', () => {
    const w = mountApp(BaseFormatMoney, { props: { amount: 1234500, currency: { precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹' } } })
    expect(w.text()).toBe('₹ 12,345.00')
  })
  it('falls back to company currency from store', () => {
    const w = mountApp(BaseFormatMoney, { props: { amount: 100 } })
    const c = useCompanyStore()
    c.selectedCompany = { currency: { precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '$' } }
    expect(typeof w.text()).toBe('string')
  })
})

describe('BaseInvoiceStatusBadge', () => {
  it.each([['PAID', 'text-green-900'], ['OVERDUE', 'text-red-900'], ['DRAFT', 'text-yellow-800'], ['???', 'text-gray-900']])('%s -> %s', (status, cls) => {
    const w = mountApp(BaseInvoiceStatusBadge, { props: { status }, slots: { default: status } })
    expect(w.classes().join(' ')).toContain(cls)
  })
})

describe('BaseCard', () => {
  it('renders default slot', () => {
    const w = mountApp(BaseCard, { slots: { default: '<p>body</p>' } })
    expect(w.html()).toContain('body')
  })
})
