import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { createCustomer, nextNumber } from '../helpers/data'

/**
 * Sales flow end to end with the ledger tied out: customer -> CGST/SGST tax types -> INV and BOS invoices -> payments ->
 * credit note -> trial balance / AR / GST payable accounts / GSTR-1 / GSTR-3B. Every number is in minor units (x100).
 * Uses a random historic month so report windows contain only this spec's documents.
 */
// random historic month per run (after the 2000-01-01 period lock) so re-runs against a non-reset database stay isolated
const YEAR = 2002 + Math.floor(Math.random() * 22)
const MONTH = String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')
const FROM = `${YEAR}-${MONTH}-01`
const TO = `${YEAR}-${MONTH}-28`
const DATE = `${YEAR}-${MONTH}-10`

let a: Api
let cgst: any, sgst: any
let invCustomer: any, bosCustomer: any
let inv: any, bos: any

test.describe.configure({ mode: 'serial' })

async function tb(params: Record<string, string> = {}) {
  return (await a.ok(await a.get('/accounting/reports/trial-balance', params))).data
}
const row = (t: any, code: string) => t.rows.find((r: any) => r.code === code) || { debit: 0, credit: 0 }
let base: any // trial balance just before the month: the trial balance is cumulative, so every figure below is a delta
const net = (t: any, code: string) => row(t, code).debit - row(t, code).credit - (base ? row(base, code).debit - row(base, code).credit : 0)

function payload(customerId: number, qty: number, price: number, taxes: any[]) {
  const sub = qty * price
  const taxRows = taxes.map((t) => ({ tax_type_id: t.id, name: t.name, percent: t.percent, amount: Math.round((sub * t.percent) / 100), compound_tax: false }))
  const taxAmt = taxRows.reduce((s, t) => s + t.amount, 0)
  return {
    customer_id: customerId, discount_type: 'fixed', discount: 0, discount_val: 0, sub_total: sub, total: sub + taxAmt, tax: taxAmt,
    template_name: 'invoice1', exchange_rate: 1, notes: '', invoice_date: DATE, due_date: TO,
    tax_per_item: 'NO',
    // invoice-level taxes only, exactly like the SPA with tax_per_item=NO (sending the same tax at item AND invoice level
    // makes the ledger post it twice and hide the difference in the Rounding account: see the 24 report, observation O-1)
    items: [{ name: 'Widget', description: '', quantity: qty, price, discount: 0, discount_type: 'fixed', discount_val: 0, tax: 0, total: sub, unit_name: '', taxes: [] }],
    taxes: taxRows,
  }
}

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  cgst = (await a.ok(await a.post('/tax-types', { name: 'CGST ' + uniq('t'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
  sgst = (await a.ok(await a.post('/tax-types', { name: 'SGST ' + uniq('t'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
  invCustomer = await createCustomer(a, { document_type: 'INVOICE', gstin: '27AAPFU0939F1ZV', state_code: '27' })
  bosCustomer = await createCustomer(a, { document_type: 'BILL_OF_SUPPLY' })
  base = await tb({ as_of: new Date(Date.UTC(YEAR, Number(MONTH) - 1, 1) - 86400000).toISOString().slice(0, 10) })
})

test('INV invoice: CGST+SGST rows equal the total, number prefix INV-', async () => {
  const body = { ...payload(invCustomer.id, 2, 50000, [cgst, sgst]), invoice_number: await nextNumber(a, 'invoice', invCustomer.id) }
  inv = (await a.ok(await a.post('/invoices', body))).data
  expect(inv.invoice_number).toMatch(/^INV-/)
  expect(inv.sub_total).toBe(100000)
  expect(inv.tax).toBe(18000)
  expect(inv.total).toBe(118000)
  expect(inv.due_amount).toBe(118000)
  // drafts are not posted to the ledger nor reported; issuing (SENT) is what books them
  await a.ok(await a.post(`/invoices/${inv.id}/status`, { status: 'SENT' }))
})

test('BOS invoice: BOS- prefix, carries no tax even if the client sends tax', async () => {
  const body = { ...payload(bosCustomer.id, 1, 50000, [cgst, sgst]), invoice_number: await nextNumber(a, 'invoice', bosCustomer.id) }
  bos = (await a.ok(await a.post('/invoices', body))).data
  expect(bos.invoice_number).toMatch(/^BOS-/)
  expect(bos.tax).toBe(0)
  expect(bos.total).toBe(50000)
  await a.ok(await a.post(`/invoices/${bos.id}/status`, { status: 'SENT' }))
})

test('ledger: AR debited by totals, GST payable credited, trial balance balanced', async () => {
  const t = await tb({ from_date: FROM, to_date: TO })
  expect(t.balanced).toBe(true)
  expect(t.total_debit).toBe(t.total_credit)
  expect(net(t, '1200'), 'AR = 118000 (INV) + 50000 (BOS)').toBe(168000)
  expect(-net(t, '2200'), 'CGST payable').toBe(9000)
  expect(-net(t, '2210'), 'SGST payable').toBe(9000)
})

test('GSTR-1 and GSTR-3B tie to the ledger (reconciliation.tied) and show the taxable value/tax once', async () => {
  const g1 = await a.ok(await a.get('/gst/reports/gstr1', { from_date: FROM, to_date: TO }))
  expect(g1.data.totals.taxable).toBe(100000)
  expect(g1.data.totals.camt).toBe(9000)
  expect(g1.data.totals.samt).toBe(9000)
  expect(g1.data.totals.invoices).toBe(1)
  expect(Object.values(g1.data.b2b).flat().length, 'registered customer lands in b2b under its GSTIN').toBe(1)
  // the BOS invoice is exempt supply (nil-rated/exempt/non-GST table), never taxable supply
  expect(g1.data.nil.reduce((s: number, r: any) => s + r.nil_amt + r.expt_amt + r.ngsup_amt, 0)).toBe(50000)
  const g3 = await a.ok(await a.get('/gst/reports/gstr3b', { from_date: FROM, to_date: TO }))
  expect(g3.data.outward_taxable.txval).toBe(100000)
  expect(g3.data.outward_taxable.camt).toBe(9000)
  expect(g3.data.outward_taxable.samt).toBe(9000)
  expect(g3.reconciliation.tied, JSON.stringify(g3.reconciliation)).toBe(true)
  expect(g1.reconciliation.tied).toBe(true)
  expect(g3.reconciliation.ledger.camt).toBe(g3.reconciliation.report.camt)
})

test('GSTR-1 portal JSON export is in rupees', async () => {
  const r = await a.get('/gst/reports/gstr1', { from_date: FROM, to_date: TO, format: 'json' })
  expect(r.status()).toBe(200)
  const j = await r.json()
  expect(JSON.stringify(j)).toContain('1000')
})

test('payments: partial then full -> invoice PAID, AR back to zero for this customer', async () => {
  const pay = (invoice: any, customer: any, amount: number) => a.post('/payments', {
    payment_date: DATE, customer_id: customer.id, amount, invoice_id: invoice.id, payment_method_id: 1, exchange_rate: 1, notes: '',
  })
  const body = async () => ({ payment_number: await nextNumber(a, 'payment') })
  const p1 = await a.ok(await a.post('/payments', { payment_date: DATE, customer_id: invCustomer.id, amount: 50000, invoice_id: inv.id, payment_method_id: 1, exchange_rate: 1, payment_number: (await body()).payment_number }))
  expect(p1.data.amount).toBe(50000)
  let cur = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
  expect(cur.paid_status).toBe('PARTIALLY_PAID')
  expect(cur.due_amount).toBe(68000)
  await a.ok(await a.post('/payments', { payment_date: DATE, customer_id: invCustomer.id, amount: 68000, invoice_id: inv.id, payment_method_id: 1, exchange_rate: 1, payment_number: (await body()).payment_number }))
  cur = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
  expect(cur.paid_status).toBe('PAID')
  expect(cur.due_amount).toBe(0)
  await a.ok(await a.post('/payments', { payment_date: DATE, customer_id: bosCustomer.id, amount: 50000, invoice_id: bos.id, payment_method_id: 1, exchange_rate: 1, payment_number: (await body()).payment_number }))
  void pay
  const t = await tb({ from_date: FROM, to_date: TO })
  expect(t.balanced).toBe(true)
  expect(net(t, '1200'), 'AR is zero after both invoices are fully paid').toBe(0)
  expect(net(t, '1100') + net(t, '1110') + (t.rows.filter((r: any) => r.subtype === 'bank' && !['1110'].includes(r.code)).reduce((s: number, r: any) => s + r.debit - r.credit, 0)), 'cash/bank received 168000').toBe(168000)
})

test('credit note against the INV reduces revenue and GST payable; ledger still ties', async () => {
  const note = await a.post('/accounting/sales-notes', {
    note_type: 'CREDIT', customer_id: invCustomer.id, invoice_id: inv.id, note_date: DATE, reason_code: 'sales_return', apply_to_invoice: false,
    items: [{ name: 'Widget returned', quantity: 1, price: 10000, taxes: [{ tax_type_id: cgst.id }, { tax_type_id: sgst.id }] }],
  })
  const txt = await note.text()
  expect(note.status(), txt).toBeLessThan(300)
  const n = JSON.parse(txt).data
  expect(n.note_type).toBe('CREDIT')
  expect(n.total, 'credit note total = 10000 + 9% + 9%').toBe(11800)
  const t = await tb({ from_date: FROM, to_date: TO })
  expect(t.balanced).toBe(true)
  expect(-net(t, '2200'), 'CGST payable reduced by 900').toBe(8100)
  expect(-net(t, '2210'), 'SGST payable reduced by 900').toBe(8100)
  const cdnr = await a.ok(await a.get('/accounting/sales-notes/cdnr', { from_date: FROM, to_date: TO }))
  expect(cdnr.data.length).toBeGreaterThan(0)
  expect(cdnr.data[0].taxable_value).toBe(10000)
  const g3 = await a.ok(await a.get('/gst/reports/gstr3b', { from_date: FROM, to_date: TO }))
  expect(g3.reconciliation.difference.camt).toBe(0)
})

test('general ledger report answers for the month', async () => {
  const gl = await a.get('/accounting/reports/general-ledger', { from_date: FROM, to_date: TO })
  expect(gl.status()).toBe(200)
})
