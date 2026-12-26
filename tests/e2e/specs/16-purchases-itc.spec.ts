import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'

/**
 * Purchase side: vendor -> bill (CGST+SGST) -> receive -> ledger (AP, input GST) -> payment -> GSTR-3B ITC.
 * Money in minor units. A random historic month keeps the GSTR-3B window free of other specs' bills.
 */
const YEAR = 2002 + Math.floor(Math.random() * 22)
const MONTH = String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')
const FROM = `${YEAR}-${MONTH}-01`
const TO = `${YEAR}-${MONTH}-28`
const DATE = `${YEAR}-${MONTH}-12`

let a: Api
let cgst: any, sgst: any, vendor: any
let base: any
const row = (t: any, code: string) => t.rows.find((r: any) => r.code === code) || { debit: 0, credit: 0 }
const net = (t: any, code: string) => row(t, code).debit - row(t, code).credit - (base ? row(base, code).debit - row(base, code).credit : 0)
const tb = async (params: Record<string, string>) => (await a.ok(await a.get('/accounting/reports/trial-balance', params))).data

test.describe.configure({ mode: 'serial' })

function bill(vendorId: number, eligible: boolean) {
  const t = (tt: any) => ({ tax_type_id: tt.id, name: tt.name, percent: 9, amount: 9000, itc_eligible: eligible })
  return {
    vendor_id: vendorId, bill_number: uniq('BILL'), bill_date: DATE, due_date: TO, discount_type: 'fixed', discount: 0,
    tax_per_item: 'YES', exchange_rate: 1, currency_id: 13,
    items: [{ name: 'Paper reams', quantity: 5, price: 20000, discount_type: 'fixed', discount: 0, taxes: [t(cgst), t(sgst)] }],
    taxes: [],
  }
}

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  cgst = (await a.ok(await a.post('/tax-types', { name: 'CGST ' + uniq('p'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
  sgst = (await a.ok(await a.post('/tax-types', { name: 'SGST ' + uniq('p'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
  vendor = (await a.ok(await a.post('/purchases/vendors', { name: uniq('Vendor'), gstin: '27AAPFU0939F1ZV', pan: 'AAPFU0939F' }))).data
  base = await tb({ as_of: new Date(Date.UTC(YEAR, Number(MONTH) - 1, 1) - 86400000).toISOString().slice(0, 10) })
})

let eligibleBill: any
let blockedBill: any

test('bill with eligible CGST+SGST: totals in minor units, receive posts AP + input GST', async () => {
  eligibleBill = (await a.ok(await a.post('/purchases/bills', bill(vendor.id, true)))).data
  expect(eligibleBill.sub_total).toBe(100000)
  expect(eligibleBill.total).toBe(118000)
  await a.ok(await a.post(`/purchases/bills/${eligibleBill.id}/receive`))
  const t = await tb({ from_date: FROM, to_date: TO })
  expect(t.balanced).toBe(true)
  expect(-net(t, '2100'), 'AP credited with the bill total').toBe(118000)
  expect(net(t, '1300'), 'input GST asset debited with both components').toBe(18000)
})

test('bill with ITC-ineligible tax: received, but excluded from GSTR-3B ITC', async () => {
  blockedBill = (await a.ok(await a.post('/purchases/bills', bill(vendor.id, false)))).data
  await a.ok(await a.post(`/purchases/bills/${blockedBill.id}/receive`))
  const g3 = await a.ok(await a.get('/gst/reports/gstr3b', { from_date: FROM, to_date: TO }))
  expect(g3.data.itc.camt, 'only the eligible bill counts').toBe(9000)
  expect(g3.data.itc.samt).toBe(9000)
  expect(g3.data.itc.source).toBe('bills')
  expect(g3.data.liability.camt.net_payable, 'net = outward - ITC').toBe(g3.data.liability.camt.outward - 9000)
})

test('draft bills are not booked: AP unchanged by a DRAFT bill', async () => {
  const before = await tb({ from_date: FROM, to_date: TO })
  await a.ok(await a.post('/purchases/bills', bill(vendor.id, true)))
  const after = await tb({ from_date: FROM, to_date: TO })
  expect(row(after, '2100').credit).toBe(row(before, '2100').credit)
})

test('bill payments settle AP: partial -> PARTIALLY_PAID, full -> PAID, AP back to zero', async () => {
  const pay = (id: number, amount: number) => a.post('/purchases/bill-payments', { bill_id: id, amount, payment_date: DATE, payment_method_id: 1, payment_number: uniq('BP') })
  await a.ok(await pay(eligibleBill.id, 50000))
  let cur = (await a.ok(await a.get(`/purchases/bills/${eligibleBill.id}`))).data
  expect(cur.paid_status).toBe('PARTIALLY_PAID')
  expect(cur.due_amount).toBe(68000)
  await a.ok(await pay(eligibleBill.id, 68000))
  await a.ok(await pay(blockedBill.id, 118000))
  cur = (await a.ok(await a.get(`/purchases/bills/${eligibleBill.id}`))).data
  expect(cur.paid_status).toBe('PAID')
  expect(cur.due_amount).toBe(0)
  const t = await tb({ from_date: FROM, to_date: TO })
  expect(t.balanced).toBe(true)
  expect(net(t, '2100'), 'AP is zero once every bill of the month is paid').toBe(0)
  const ap = await a.get('/accounting/reports/ap-aging')
  expect(ap.status()).toBe(200)
})

test('ITC survives payment: GSTR-3B ITC unchanged after the bills are paid', async () => {
  const g3 = await a.ok(await a.get('/gst/reports/gstr3b', { from_date: FROM, to_date: TO }))
  expect(g3.data.itc.camt).toBe(9000)
})

test('vendor stats reflect billed amount (minor units)', async () => {
  const s = await a.ok(await a.get(`/purchases/vendors/${vendor.id}/stats`))
  expect(JSON.stringify(s)).toMatch(/236000|118000/)
})
