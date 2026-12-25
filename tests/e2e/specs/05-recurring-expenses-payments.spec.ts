import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, createTax, createInvoice, docPayload, nextNumber } from '../helpers/data'

let a: Api
let tax: { id: number; name: string; percent: number }
let cust: any

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  const t = await createTax(a, 5, uniq('GST5'))
  tax = { id: t.id, name: t.name, percent: 5 }
  cust = await createCustomer(a)
})

test.describe('Recurring invoices', () => {
  test('create an active monthly recurring invoice, next run computed; list page shows it', async ({ page }) => {
    const r = (await a.ok(await a.post('/recurring-invoices', {
      ...docPayload(cust.id, { tax }), starts_at: '2027-01-01', frequency: '0 0 1 * *', status: 'ACTIVE', limit_by: 'NONE', send_automatically: false,
    }))).data
    expect(r.status).toBe('ACTIVE')
    expect(r.frequency).toBe('0 0 1 * *')
    expect(r.next_invoice_at).toBeTruthy()
    expect(r.total).toBe(21000)
    await login(page, USER_A.email)
    await page.goto('/admin/recurring-invoices')
    await expect(page.locator('body')).toContainText(cust.name)
  })

  test('recurring invoice for a Bill of Supply customer carries no tax', async () => {
    const bos = await createCustomer(a, { document_type: 'BILL_OF_SUPPLY' })
    const r = (await a.ok(await a.post('/recurring-invoices', {
      ...docPayload(bos.id, { tax }), starts_at: '2027-01-01', frequency: '0 0 1 * *', status: 'ACTIVE', limit_by: 'NONE', send_automatically: false,
    }))).data
    expect(r.tax).toBe(0)
    expect(r.total).toBe(20000)
  })

  test('invalid cron frequency is rejected', async () => {
    const r = await a.post('/recurring-invoices', { ...docPayload(cust.id, {}), starts_at: '2027-01-01', frequency: 'not a cron', status: 'ACTIVE', limit_by: 'NONE' })
    expect(r.status()).toBe(422)
  })
})

test.describe('Expenses', () => {
  test('expense category + expense CRUD (minor units), UI list shows it', async ({ page }) => {
    const cat = (await a.ok(await a.post('/categories', { name: uniq('Travel') }))).data
    const e = (await a.ok(await a.post('/expenses', {
      expense_date: '2026-12-25', expense_category_id: cat.id, amount: 4500, payment_method_id: 1, notes: 'Taxi to client', exchange_rate: 1, currency_id: 13,
    }))).data
    expect(e.amount).toBe(4500)
    const upd = (await a.ok(await a.put(`/expenses/${e.id}`, { expense_date: '2026-12-25', expense_category_id: cat.id, amount: 5500, notes: 'Taxi to client', exchange_rate: 1, currency_id: 13 }))).data
    expect(upd.amount).toBe(5500)
    await login(page, USER_A.email)
    await page.goto('/admin/expenses')
    await expect(page.locator('body')).toContainText(cat.name)
    await a.ok(await a.post('/expenses/delete', { ids: [e.id] }))
    expect((await a.get(`/expenses/${e.id}`)).status()).toBe(404)
  })

  test('expense requires category and amount', async () => {
    expect((await a.post('/expenses', { expense_date: '2026-12-25', currency_id: 13 })).status()).toBe(422)
  })
})

test.describe('Payments and advances', () => {
  test('standalone payment (no invoice) is accepted and listed; payment numbers are unique', async ({ page }) => {
    const num = await nextNumber(a, 'payment')
    const p = (await a.ok(await a.post('/payments', { payment_date: '2026-12-25', customer_id: cust.id, amount: 7000, payment_number: num, payment_method_id: 1, exchange_rate: 1, notes: 'advance' }))).data
    expect(p.amount).toBe(7000)
    expect(p.invoice_id).toBeNull()
    const dup = await a.post('/payments', { payment_date: '2026-12-25', customer_id: cust.id, amount: 1, payment_number: num, payment_method_id: 1, exchange_rate: 1 })
    expect(dup.status()).toBe(422)
    await login(page, USER_A.email)
    await page.goto('/admin/payments')
    await expect(page.locator('body')).toContainText(num)
  })

  test('deleting a payment restores the invoice due amount', async () => {
    const i = await createInvoice(a, cust.id, { qty: 1, price: 10000 })
    const p = (await a.ok(await a.post('/payments', { payment_date: '2026-12-25', customer_id: cust.id, amount: 4000, invoice_id: i.id, payment_number: await nextNumber(a, 'payment'), payment_method_id: 1, exchange_rate: 1 }))).data
    expect(((await a.ok(await a.get(`/invoices/${i.id}`))).data).due_amount).toBe(6000)
    await a.ok(await a.post('/payments/delete', { ids: [p.id] }))
    expect(((await a.ok(await a.get(`/invoices/${i.id}`))).data).due_amount).toBe(10000)
  })

  test('customer sees advance credit via accounting credit settlements endpoint', async () => {
    expect((await a.get('/accounting/credit-settlements/open', { customer_id: cust.id })).status()).toBe(200)
  })
})

test.describe('Route hygiene', () => {
  test('KNOWN BUG: DELETE /expenses/{id} and /payments/{id} are routed to controllers without destroy() -> HTTP 500', async () => {
    test.fail(true, 'apiResource routes exist for DELETE expenses/{id}, payments/{id}, customers/{id} but the controllers only implement the bulk POST .../delete; the API answers 500 instead of 405/404')
    const c = await createCustomer(a)
    for (const url of [`/customers/${c.id}`, '/expenses/999999', '/payments/999999']) {
      const r = await a.del(url)
      expect(r.status(), `DELETE ${url}`).toBeLessThan(500)
    }
  })
})
