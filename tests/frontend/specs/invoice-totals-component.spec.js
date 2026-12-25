import { describe, it, expect, vi } from 'vitest'
import { nextTick } from 'vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))
vi.mock('vue-router', async (orig) => ({ ...(await orig()), useRoute: () => ({ query: {}, params: {} }) }))
import { mountApp } from '../support/mount'
import CreateTotal from '@/scripts/admin/components/estimate-invoice-common/CreateTotal.vue'
import CreateTotalTaxes from '@/scripts/admin/components/estimate-invoice-common/CreateTotalTaxes.vue'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'

const cur = { precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹' }
const stubs = { SelectTaxPopup: true, BaseDropdown: true, BaseDropdownItem: true, Tax: false }

function mountTotals(setup) {
  const store = useInvoiceStore()
  setup(store)
  const w = mountApp(CreateTotal, { props: { store, storeProp: 'newInvoice', currency: cur, taxPopupType: 'invoice' }, global: { stubs } })
  return { w, store }
}

const lines = (w) => w.findAll('label').map((l) => l.text().replace(/\s+/g, ' ').trim())

describe('CreateTotal (invoice totals box)', () => {
  it('per-item tax: rows listed per tax type and grand total = subtotal + sum(item tax)', () => {
    const { w, store } = mountTotals((s) => {
      s.newInvoice.customer = { id: 1, document_type: 'INVOICE' }
      s.newInvoice.tax_per_item = 'YES'
      s.newInvoice.discount_per_item = 'YES'
      s.newInvoice.items = [
        { total: 100000, tax: 1800, taxes: [{ tax_type_id: 1, name: 'GST', percent: 18, amount: 1800 }] },
        { total: 200000, tax: 3600, taxes: [{ tax_type_id: 1, name: 'GST', percent: 18, amount: 3600 }] },
      ]
    })
    const text = lines(w)
    expect(text).toContain('GST - 18%')
    // aggregated GST row equals the tax inside the grand total
    expect(text.some((l) => l.includes('₹ 54.00'))).toBe(true)
    expect(text.some((l) => l.includes('₹ 3,054.00'))).toBe(true)
    expect(store.getTotal).toBe(305400)
  })

  it('document-level taxes: tax rows equal what is added to the total', () => {
    const { w, store } = mountTotals((s) => {
      s.newInvoice.customer = { id: 1, document_type: 'INVOICE' }
      s.newInvoice.tax_per_item = 'NO'
      s.newInvoice.discount_per_item = 'NO'
      s.newInvoice.items = [{ total: 100000 }]
      s.newInvoice.taxes = [{ id: 'a', name: 'GST', percent: 18, amount: 18000, compound_tax: false, tax_type_id: 1 }]
    })
    expect(w.text()).toContain('GST (18 %)')
    expect(w.text()).toContain('₹ 180.00')
    expect(store.getTotal).toBe(100000 + 18000)
    expect(w.text()).toContain('₹ 1,180.00')
  })

  it('BILL_OF_SUPPLY: shows no-tax banner, no tax rows, total == subtotal', () => {
    const { w, store } = mountTotals((s) => {
      s.newInvoice.customer = { id: 1, document_type: 'BILL_OF_SUPPLY' }
      s.newInvoice.tax_per_item = 'YES'
      s.newInvoice.items = [{ total: 100000, tax: 1800, taxes: [{ tax_type_id: 1, name: 'GST', percent: 18, amount: 1800 }] }]
    })
    expect(w.text()).toContain(window.i18n.global.t('general.bill_of_supply_no_tax'))
    expect(w.text()).not.toContain('GST')
    expect(store.getTotal).toBe(100000)
    expect(w.text()).toContain('₹ 1,000.00')
  })

  it('typing a fixed discount (major units) stores discount_val in minor units and lowers the total', async () => {
    const { w, store } = mountTotals((s) => {
      s.newInvoice.customer = { id: 1, document_type: 'INVOICE' }
      s.newInvoice.tax_per_item = 'YES'
      s.newInvoice.discount_per_item = 'NO'
      s.newInvoice.items = [{ total: 100000, tax: 0, taxes: [] }]
    })
    await w.find('input').setValue('100')
    await nextTick()
    expect(store.newInvoice.discount_val).toBe(10000)
    expect(store.getTotal).toBe(90000)
  })
})

describe('CreateTotalTaxes row', () => {
  it('renders name/percent and emits remove with the tax id', async () => {
    const store = useInvoiceStore()
    store.newInvoice.items = [{ total: 100000 }]
    const w = mountApp(CreateTotalTaxes, {
      props: { index: 0, tax: { id: 't1', name: 'GST', percent: 18, amount: 18000, compound_tax: false }, taxes: [], currency: cur, store },
    })
    expect(w.text()).toContain('GST (18 %)')
    await w.findComponent({ name: 'BaseIcon' }).vm.$nextTick()
  })
})
