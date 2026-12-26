// Real CreateItemRow + CreateItemRowTax components: per-item taxes are whole paise per tax ledger and are charged on the
// item's share of the document discount (Tally). Regression for docs/enterprise-platform/22-gst-vs-tally-verification.md.
import { describe, it, expect, vi } from 'vitest'
import { nextTick } from 'vue'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))
vi.mock('vue-router', async (orig) => ({ ...(await orig()), useRoute: () => ({ query: {}, params: {} }) }))
import { mountApp, makeRouter } from '../support/mount'
import { i18n } from '../setup'
import { createPinia, setActivePinia } from 'pinia'
import CreateItemRow from '@/scripts/admin/components/estimate-invoice-common/CreateItemRow.vue'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'
import { useTaxTypeStore } from '@/scripts/admin/stores/tax-type'

const cur = { precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹' }
const stubs = { BaseItemSelect: true, BaseMoney: true, BaseDropdown: true, BaseDropdownItem: true, DragIcon: true, BaseCustomInput: true, BaseMultiselect: true, BaseDropdownItem_: true }

function mountRows(items, discountVal) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = makeRouter()
  const store = useInvoiceStore()
  const taxTypes = useTaxTypeStore()
  taxTypes.taxTypes = [{ id: 1, name: 'CGST', percent: 9, compound_tax: false }, { id: 2, name: 'SGST', percent: 9, compound_tax: false }]
  store.newInvoice.customer = { id: 1, document_type: 'INVOICE' }
  store.newInvoice.tax_per_item = 'YES'
  store.newInvoice.discount_per_item = 'NO'
  store.newInvoice.discount_val = discountVal
  store.newInvoice.items = items.map((i) => ({ id: i.id, quantity: i.qty, price: i.price, discount_val: 0, discount: 0, discount_type: 'fixed', total: i.qty * i.price, taxes: [
    { id: 't1' + i.id, tax_type_id: 1, name: 'CGST', percent: 9, compound_tax: false, amount: 0 },
    { id: 't2' + i.id, tax_type_id: 2, name: 'SGST', percent: 9, compound_tax: false, amount: 0 },
  ] }))
  return items.map((_, index) =>
    mountApp(CreateItemRow, {
      props: { store, storeProp: 'newInvoice', itemData: store.newInvoice.items[index], index, currency: cur, invoiceItems: store.newInvoice.items, type: 'invoice' },
      global: { plugins: [pinia, i18n, router], stubs, mocks: { $tc: (k) => k, $t: (k) => k } },
    })
  )
}

describe('CreateItemRow + CreateItemRowTax (per-item tax mode)', () => {
  it('taxes are whole paise per ledger (no fractional paise leak into the total)', async () => {
    const [w] = mountRows([{ id: 1, qty: 1, price: 105 }], 0)
    await nextTick()
    const store = useInvoiceStore()
    const taxes = store.newInvoice.items[0].taxes
    // 1.05 x 9% = 9.45 paise -> 9 each (Tally: every tax ledger rounds on its own)
    expect(taxes.filter((t) => t.tax_type_id).map((t) => t.amount)).toEqual([9, 9])
    expect(store.newInvoice.items[0].tax).toBe(18)
    w.unmount()
  })

  it('a document discount reduces the value tax is charged on (apportioned by value)', async () => {
    const ws = mountRows([{ id: 1, qty: 1, price: 200000 }, { id: 2, qty: 1, price: 100000 }], 10000)
    await nextTick()
    const store = useInvoiceStore()
    // net 2900.00 -> lines 1933.33 / 966.67 ; 9% of each, per component
    expect(store.newInvoice.items[0].taxes.filter((t) => t.tax_type_id).map((t) => t.amount)).toEqual([17400, 17400])
    expect(store.newInvoice.items[1].taxes.filter((t) => t.tax_type_id).map((t) => t.amount)).toEqual([8700, 8700])
    // total = sub_total - discount + tax = 3000.00 - 100.00 + 522.00
    expect(store.getTotal).toBe(300000 - 10000 + 52200)
    ws.forEach((w) => w.unmount())
  })
})
