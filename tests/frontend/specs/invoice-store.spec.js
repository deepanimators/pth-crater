import { describe, it, expect, vi, beforeEach } from 'vitest'

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), defaults: {}, interceptors: { request: { use: vi.fn() } } } }))
vi.mock('vue-router', async (orig) => ({ ...(await orig()), useRoute: () => ({ query: {}, params: {} }) }))
import axios from 'axios'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'

const ok = (data) => Promise.resolve({ data })
beforeEach(() => Object.values(axios).forEach((f) => f.mockReset && f.mockReset()))

function setup(items, opts = {}) {
  const s = useInvoiceStore()
  s.newInvoice.items = items
  s.newInvoice.customer = { id: 1, document_type: opts.docType || 'INVOICE' }
  s.newInvoice.tax_per_item = opts.taxPerItem || 'NO'
  s.newInvoice.taxes = opts.taxes || []
  s.newInvoice.discount_val = opts.discountVal || 0
  return s
}

describe('invoice totals (minor units)', () => {
  it('sub total sums item totals; total = subtotal - discount + taxes', () => {
    const s = setup([{ total: 100000, tax: 0 }, { total: 50000, tax: 0 }], {
      taxes: [{ amount: 15000, compound_tax: false }], discountVal: 5000,
    })
    expect(s.getSubTotal).toBe(150000)
    expect(s.getSubtotalWithDiscount).toBe(145000)
    expect(s.getTotalTax).toBe(15000)
    expect(s.getTotal).toBe(160000)
  })

  it('simple and compound taxes are separated and both included in total tax', () => {
    const s = setup([{ total: 100000 }], { taxes: [{ amount: 1800, compound_tax: false }, { amount: 200, compound_tax: true }] })
    expect(s.getTotalSimpleTax).toBe(1800)
    expect(s.getTotalCompoundTax).toBe(200)
    expect(s.getTotalTax).toBe(2000)
  })

  it('tax-per-item: total tax equals the sum of the tax shown on each row', () => {
    const items = [{ total: 100000, tax: 1800 }, { total: 200000, tax: 3600 }]
    const s = setup(items, { taxPerItem: 'YES', taxes: [{ amount: 999999, compound_tax: false }] })
    expect(s.getTotalTax).toBe(items.reduce((a, i) => a + i.tax, 0))
    expect(s.getTotal).toBe(300000 + 5400)
  })

  it('tax_per_item null behaves as NO (uses document taxes)', () => {
    const s = setup([{ total: 1000, tax: 50 }], { taxPerItem: null, taxes: [{ amount: 10 }] })
    s.newInvoice.tax_per_item = null
    expect(s.getTotalTax).toBe(10)
  })

  it('BILL_OF_SUPPLY never carries tax even if rows/doc have tax', () => {
    const s = setup([{ total: 100000, tax: 1800 }], { docType: 'BILL_OF_SUPPLY', taxPerItem: 'YES', taxes: [{ amount: 1800 }] })
    expect(s.isBillOfSupply).toBe(true)
    expect(s.getTotalTax).toBe(0)
    expect(s.getTotal).toBe(100000)
  })

  it('isBillOfSupply false with no customer or INVOICE customer', () => {
    const s = useInvoiceStore()
    s.newInvoice.customer = null
    expect(s.isBillOfSupply).toBe(false)
    s.newInvoice.customer = { document_type: 'INVOICE' }
    expect(s.isBillOfSupply).toBe(false)
  })
})

describe('invoice store actions', () => {
  it('selectCustomer for BILL_OF_SUPPLY strips taxes from doc and rows', async () => {
    axios.get.mockImplementation((url) =>
      url.startsWith('/api/v1/customers/') ? ok({ data: { id: 5, document_type: 'BILL_OF_SUPPLY' } }) : ok({ nextNumber: 'BOS-000001/12/2026' })
    )
    const s = useInvoiceStore()
    s.newInvoice.taxes = [{ amount: 5 }]
    s.newInvoice.items = [{ taxes: [{ id: 1 }], tax: 99 }]
    await s.selectCustomer(5)
    expect(s.newInvoice.customer_id).toBe(5)
    expect(s.newInvoice.taxes).toEqual([])
    expect(s.newInvoice.items[0].taxes).toEqual([])
    expect(s.newInvoice.items[0].tax).toBe(0)
  })

  it('selectCustomer for INVOICE keeps taxes and requests next number (new doc only)', async () => {
    axios.get.mockImplementation((url) =>
      url.startsWith('/api/v1/customers/') ? ok({ data: { id: 5, document_type: 'INVOICE' } }) : ok({ nextNumber: 'INV-000009/12/2026' })
    )
    const s = useInvoiceStore()
    s.newInvoice.taxes = [{ amount: 5 }]
    await s.selectCustomer(5)
    expect(s.newInvoice.taxes).toHaveLength(1)
    await vi.waitFor(() => expect(s.newInvoice.invoice_number).toBe('INV-000009/12/2026'))
  })

  it('selectCustomer on an existing invoice does NOT renumber (numbers never change on edit)', async () => {
    axios.get.mockImplementation((url) => ok({ data: { id: 5, document_type: 'INVOICE' } }))
    const s = useInvoiceStore()
    s.newInvoice.id = 77
    s.newInvoice.invoice_number = 'INV-000001/12/2026'
    await s.selectCustomer(5)
    expect(axios.get).toHaveBeenCalledTimes(1)
    expect(s.newInvoice.invoice_number).toBe('INV-000001/12/2026')
    expect(s.isEdit).toBe(true)
  })

  it('addItem / removeItem / deselectItem', () => {
    const s = useInvoiceStore()
    const n = s.newInvoice.items.length
    s.addItem()
    expect(s.newInvoice.items).toHaveLength(n + 1)
    s.removeItem(0)
    expect(s.newInvoice.items).toHaveLength(n)
    s.newInvoice.items[0].name = 'x'
    s.deselectItem(0)
    expect(s.newInvoice.items[0].name).toBe('')
  })

  it('addInvoice posts, appends response.invoice', async () => {
    axios.post.mockReturnValue(ok({ invoice: { id: 1 } }))
    const s = useInvoiceStore()
    await s.addInvoice({ a: 1 })
    expect(axios.post).toHaveBeenCalledWith('/api/v1/invoices', { a: 1 })
    expect(s.invoices).toEqual([{ id: 1 }])
  })

  it('updateInvoice PUTs to /invoices/:id and replaces list entry', async () => {
    axios.put.mockReturnValue(ok({ data: { id: 2, total: 9 } }))
    const s = useInvoiceStore()
    s.invoices = [{ id: 1 }, { id: 2, total: 1 }]
    await s.updateInvoice({ id: 2 })
    expect(axios.put.mock.calls[0][0]).toBe('/api/v1/invoices/2')
    expect(s.invoices[1].total).toBe(9)
  })

  it('selectAllInvoices toggles', () => {
    const s = useInvoiceStore()
    s.invoices = [{ id: 1 }, { id: 2 }]
    s.selectAllInvoices()
    expect(s.selectedInvoices).toEqual([1, 2])
    s.selectAllInvoices()
    expect(s.selectedInvoices).toEqual([])
  })

  it('getInvoice parses id', () => {
    const s = useInvoiceStore()
    s.invoices = [{ id: 3 }]
    expect(s.getInvoice('3')).toEqual({ id: 3 })
  })

  it('resetCurrentInvoice restores stub', () => {
    const s = useInvoiceStore()
    s.newInvoice.id = 5
    s.resetCurrentInvoice()
    expect(s.newInvoice.id).toBeNull()
  })
})
