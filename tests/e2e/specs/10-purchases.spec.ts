import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createTax } from '../helpers/data'

let a: Api
let vendor: any
let tax: any

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  tax = await createTax(a, 18, uniq('GSTP'))
})

const billPayload = (vendorId: number, number: string, price = 5000, qty = 2, withTax = false) => ({
  vendor_id: vendorId, bill_number: number, bill_date: '2026-12-25', due_date: '2027-01-10', discount_type: 'fixed', discount: 0,
  tax_per_item: 'NO', exchange_rate: 1, currency_id: 13,
  items: [{ name: 'Paper', quantity: qty, price, discount_type: 'fixed', discount: 0, taxes: withTax ? [{ tax_type_id: tax.id, name: tax.name, percent: 18, amount: Math.round(price * qty * 0.18) }] : [] }],
  taxes: [],
})

test.describe('Purchases: vendor -> bill -> bill payment', () => {
  test('UI: create a vendor through the form', async ({ page }) => {
    const name = uniq('UiVendor')
    await login(page, USER_A.email)
    await page.goto('/admin/purchases/vendors/create')
    await page.locator('input[type="text"]').nth(1).fill(name)
    await page.getByRole('button', { name: /Save/i }).first().click()
    await expect(page).toHaveURL(/purchases\/vendors$/, { timeout: 20_000 })
    const v = (await a.ok(await a.get('/purchases/vendors', { search: name }))).data
    expect(v.length).toBe(1)
    vendor = v[0]
  })

  test('vendor GSTIN / PAN validation', async () => {
    const bad = await a.post('/purchases/vendors', { name: uniq('v'), gstin: 'NOT-A-GSTIN' })
    expect(bad.status()).toBe(422)
    const ok = await a.post('/purchases/vendors', { name: uniq('v'), gstin: '27AAPFU0939F1ZV', pan: 'AAPFU0939F' })
    expect(ok.status()).toBeLessThan(300)
  })

  let bill: any
  test('create bill, receive it (posts to ledger), UI list shows it', async ({ page }) => {
    bill = (await a.ok(await a.post('/purchases/bills', billPayload(vendor.id, uniq('BILL'))))).data
    expect(bill.sub_total).toBe(10000)
    expect(bill.status).toBe('DRAFT')
    await a.ok(await a.post(`/purchases/bills/${bill.id}/receive`))
    bill = (await a.ok(await a.get(`/purchases/bills/${bill.id}`))).data
    expect(['RECEIVED', 'SENT', 'APPROVED', 'OPEN']).toContain(bill.status)
    await login(page, USER_A.email)
    await page.goto('/admin/purchases/bills')
    await expect(page.locator('body')).toContainText(bill.bill_number)
  })

  test('partial bill payment -> PARTIALLY_PAID; full -> PAID; overpay refused; payment number unique', async () => {
    const pay = (amount: number, num?: string) => a.post('/purchases/bill-payments', { bill_id: bill.id, amount, payment_date: '2026-12-25', payment_method_id: 1, payment_number: num })
    const p1 = await a.ok(await pay(4000, uniq('BP')))
    expect(p1.data.amount).toBe(4000)
    let cur = (await a.ok(await a.get(`/purchases/bills/${bill.id}`))).data
    expect(cur.paid_status).toBe('PARTIALLY_PAID')
    expect(cur.due_amount).toBe(6000)
    const over = await pay(999999, uniq('BP'))
    expect(over.status(), 'bill overpayment must be refused').toBeGreaterThanOrEqual(400)
    await a.ok(await pay(6000, uniq('BP')))
    cur = (await a.ok(await a.get(`/purchases/bills/${bill.id}`))).data
    expect(cur.paid_status).toBe('PAID')
    expect(cur.due_amount).toBe(0)
    const dup = uniq('BP')
    const b2 = (await a.ok(await a.post('/purchases/bills', billPayload(vendor.id, uniq('BILL'))))).data
    await a.ok(await a.post(`/purchases/bills/${b2.id}/receive`))
    await a.ok(await a.post('/purchases/bill-payments', { bill_id: b2.id, amount: 100, payment_number: dup, payment_date: '2026-12-25' }))
    const d = await a.post('/purchases/bill-payments', { bill_id: b2.id, amount: 100, payment_number: dup, payment_date: '2026-12-25' })
    expect(d.status()).toBe(422)
  })

  test('bill totals with item tax; AP aging report responds', async () => {
    const b = (await a.ok(await a.post('/purchases/bills', billPayload(vendor.id, uniq('BILLT'), 10000, 1, true)))).data
    expect(b.sub_total).toBe(10000)
    expect(b.total).toBeGreaterThanOrEqual(10000)
    expect((await a.get('/accounting/reports/ap-aging')).status()).toBe(200)
  })

  test('vendor estimate -> convert to bill', async () => {
    const ve = await a.post('/purchases/vendor-estimates', {
      vendor_id: vendor.id, estimate_number: uniq('VE'), estimate_date: '2026-12-25', expiry_date: '2027-01-10', discount_type: 'fixed', discount: 0, exchange_rate: 1, currency_id: 13,
      items: [{ name: 'Chairs', quantity: 1, price: 7000, discount_type: 'fixed', discount: 0, taxes: [] }], taxes: [],
    })
    expect(ve.status(), await ve.text()).toBeLessThan(300)
    const id = (await ve.json()).data.id
    const conv = await a.post(`/purchases/vendor-estimates/${id}/convert`)
    expect(conv.status(), await conv.text()).toBeLessThan(300)
  })

  test('tenant isolation: company 2 cannot read this vendor/bill', async () => {
    const b = await Api.login('e2e-b@example.test', 'E2e-Passw0rd!x', 2)
    expect([403, 404]).toContain((await b.get(`/purchases/vendors/${vendor.id}`)).status())
    expect([403, 404]).toContain((await b.get(`/purchases/bills/${bill.id}`)).status())
    const pay = await b.post('/purchases/bill-payments', { bill_id: bill.id, amount: 1 })
    expect(pay.status()).toBeGreaterThanOrEqual(400)
  })
})
