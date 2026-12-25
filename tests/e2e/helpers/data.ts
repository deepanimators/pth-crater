import { Api, uniq } from './api'

export async function createCustomer(api: Api, over: Record<string, any> = {}) {
  const n = uniq('cust')
  const r = await api.ok(await api.post('/customers', { name: `Cust ${n}`, email: `${n}@example.test`, document_type: 'INVOICE', currency_id: 13, ...over }))
  return r.data
}
export async function createTax(api: Api, percent = 18, name = uniq('GST')) {
  const r = await api.ok(await api.post('/tax-types', { name, percent, compound_tax: 0, collective_tax: 0 }))
  return r.data
}
export async function createItem(api: Api, price = 10000, name = uniq('Item')) {
  const r = await api.ok(await api.post('/items', { name, price, description: 'e2e item' }))
  return r.data
}
export async function nextNumber(api: Api, key: 'invoice' | 'estimate' | 'payment', customerId?: number) {
  const r = await api.ok(await api.get('/next-number', { key, ...(customerId ? { customer_id: customerId } : {}) }))
  return r.nextNumber as string
}

/** Build an invoice/estimate payload. Money in minor units. qty*price subtotal; optional single tax. */
export function docPayload(customerId: number, opts: { qty?: number; price?: number; tax?: { id: number; name: string; percent: number } | null } = {}) {
  const qty = opts.qty ?? 2
  const price = opts.price ?? 10000
  const sub = qty * price
  const taxAmt = opts.tax ? Math.round((sub * opts.tax.percent) / 100) : 0
  const taxes = opts.tax ? [{ tax_type_id: opts.tax.id, name: opts.tax.name, percent: opts.tax.percent, amount: taxAmt, compound_tax: false }] : []
  return {
    customer_id: customerId, discount_type: 'fixed', discount: 0, discount_val: 0, sub_total: sub, total: sub + taxAmt, tax: taxAmt,
    template_name: 'invoice1', exchange_rate: 1, notes: '',
    items: [{ name: 'Widget', description: '', quantity: qty, price, discount: 0, discount_type: 'fixed', discount_val: 0, tax: taxAmt, total: sub, unit_name: '', taxes }],
    taxes,
  }
}
export async function createInvoice(api: Api, customerId: number, opts: Parameters<typeof docPayload>[1] = {}, extra: Record<string, any> = {}) {
  const invoice_number = await nextNumber(api, 'invoice', customerId)
  const r = await api.ok(await api.post('/invoices', { ...docPayload(customerId, opts), invoice_date: '2026-12-25', due_date: '2027-01-10', invoice_number, ...extra }))
  return r.data
}
export async function createEstimate(api: Api, customerId: number, opts: Parameters<typeof docPayload>[1] = {}) {
  const estimate_number = await nextNumber(api, 'estimate', customerId)
  const r = await api.ok(await api.post('/estimates', { ...docPayload(customerId, opts), estimate_date: '2026-12-25', expiry_date: '2027-01-10', estimate_number }))
  return r.data
}
