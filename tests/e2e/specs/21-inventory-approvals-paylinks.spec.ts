import { test, expect, request } from '@playwright/test'
import { createHmac } from 'crypto'
import { Api, BASE, USER_A, USER_B, uniq } from '../helpers/api'
import { createCustomer, createInvoice, createItem, docPayload, nextNumber } from '../helpers/data'

/**
 * Module flows on company 1 (grandfathered): inventory (stock moves with invoices and bills, COGS), approvals gate on
 * bill posting, payment links with the FAKE gateway (PAYMENT_LINKS_DRIVER=fake; no network) incl. signed webhook.
 */
let a: Api
let b: Api

const YEAR = 2002 + Math.floor(Math.random() * 22)
const MONTH = String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')
const FROM = `${YEAR}-${MONTH}-01`
const TO = `${YEAR}-${MONTH}-28`
const D = (day: string) => `${YEAR}-${MONTH}-${day}`

const tb = async (params: Record<string, string>) => (await a.ok(await a.get('/accounting/reports/trial-balance', params))).data
const prior = () => new Date(Date.UTC(YEAR, Number(MONTH) - 1, 1) - 86400000).toISOString().slice(0, 10)
const row = (t: any, code: string) => t.rows.find((r: any) => r.code === code) || { debit: 0, credit: 0 }

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
})

test.describe('Inventory', () => {
  test.describe.configure({ mode: 'serial' })
  let item: any, stock: any, wh: any, cust: any, vendor: any
  let baseTb: any

  test('setup: warehouse, tracked item, opening receipt in minor units (valuation = qty x cost)', async () => {
    baseTb = await tb({ as_of: prior() })
    wh = (await a.ok(await a.post('/inventory/warehouses', { name: uniq('WH'), is_default: true }))).data
    item = await createItem(a, 25000, uniq('Stock'))
    stock = (await a.ok(await a.post('/inventory/items', { item_id: item.id, sku: uniq('SKU'), reorder_level: 5, reorder_qty: 20 }))).data
    expect((await a.post('/inventory/items', { item_id: item.id })).status(), 'same item twice').toBe(422)
    const m = await a.ok(await a.post('/inventory/movements/receipt', { inventory_item_id: stock.id, warehouse_id: wh.id, qty: 10, total_cost: 100000, date: D('01'), reference: 'opening' }))
    expect(m.data.id).toBeTruthy()
    const v = await a.ok(await a.get('/inventory/reports/valuation', { as_of: D('28') }))
    expect(JSON.stringify(v)).toContain('100000')
  })

  test('invoice for 3 units issues stock (7 left) and posts COGS 30000; a DRAFT does not', async () => {
    cust = await createCustomer(a)
    const payload = { ...docPayload(cust.id, { qty: 3, price: 25000 }), invoice_date: D('05'), due_date: TO, invoice_number: await nextNumber(a, 'invoice', cust.id) }
    payload.items[0] = { ...payload.items[0], item_id: item.id, name: item.name } as any
    const inv = (await a.ok(await a.post('/invoices', payload))).data
    let list = (await a.ok(await a.get('/inventory/items', { search: item.name }))).data
    expect(Number(list[0].on_hand), 'draft invoice does not move stock').toBe(10)
    await a.ok(await a.post(`/invoices/${inv.id}/status`, { status: 'SENT' }))
    list = (await a.ok(await a.get('/inventory/items', { search: item.name }))).data
    expect(Number(list[0].on_hand)).toBe(7)
    expect(Number(list[0].stock_value), 'weighted average cost 10000/unit').toBe(70000)
    const t = await tb({ from_date: FROM, to_date: TO })
    expect(t.balanced).toBe(true)
    expect(row(t, '5100').debit - row(baseTb, '5100').debit, 'COGS debited for 3 units at cost').toBe(30000)
    // idempotent re-sync does not issue twice
    const r = await a.ok(await a.post('/inventory/documents/resync', { type: 'invoice', id: inv.id }))
    expect(r.result).toBe('unchanged')
    expect(Number((await a.ok(await a.get('/inventory/items', { search: item.name }))).data[0].on_hand)).toBe(7)
  })

  test('negative stock is blocked: an invoice for 50 units is saved but stock is untouched', async () => {
    const payload = { ...docPayload(cust.id, { qty: 50, price: 25000 }), invoice_date: D('06'), due_date: TO, invoice_number: await nextNumber(a, 'invoice', cust.id) }
    payload.items[0] = { ...payload.items[0], item_id: item.id, name: item.name } as any
    const inv = (await a.ok(await a.post('/invoices', payload))).data
    await a.ok(await a.post(`/invoices/${inv.id}/status`, { status: 'SENT' }))
    expect(Number((await a.ok(await a.get('/inventory/items', { search: item.name }))).data[0].on_hand)).toBe(7)
    const r = await a.ok(await a.post('/inventory/documents/resync', { type: 'invoice', id: inv.id }))
    expect(r.result).toBe('blocked')
    expect((await a.post('/inventory/movements/issue', { inventory_item_id: stock.id, warehouse_id: wh.id, qty: 99 })).status(), 'manual issue beyond stock').toBe(422)
  })

  test('a received bill adds stock at its cost; adjustment and reversal work; ledger stays balanced', async () => {
    vendor = (await a.ok(await a.post('/purchases/vendors', { name: uniq('StockVendor') }))).data
    const bill = (await a.ok(await a.post('/purchases/bills', {
      vendor_id: vendor.id, bill_number: uniq('BILL'), bill_date: D('08'), due_date: TO, discount_type: 'fixed', discount: 0, tax_per_item: 'NO', exchange_rate: 1, currency_id: 13,
      items: [{ item_id: item.id, name: item.name, quantity: 5, price: 12000, discount_type: 'fixed', discount: 0, taxes: [] }], taxes: [],
    }))).data
    await a.ok(await a.post(`/purchases/bills/${bill.id}/receive`))
    const list = (await a.ok(await a.get('/inventory/items', { search: item.name }))).data
    expect(Number(list[0].on_hand), '7 + 5').toBe(12)
    expect(Number(list[0].stock_value), '70000 + 5 x 12000').toBe(130000)
    const adj = await a.ok(await a.post('/inventory/movements/adjustment', { inventory_item_id: stock.id, warehouse_id: wh.id, qty_delta: -2, date: D('09'), note: 'damaged' }))
    expect(adj.data.id).toBeTruthy()
    await a.ok(await a.post(`/inventory/movements/${adj.data.id}/reverse`, {}))
    expect(Number((await a.ok(await a.get('/inventory/items', { search: item.name }))).data[0].on_hand)).toBe(12)
    expect((await tb({ from_date: FROM, to_date: TO })).balanced).toBe(true)
    const re = (await a.ok(await a.get('/inventory/reports/reorder'))).data
    expect(Array.isArray(re)).toBe(true)
  })

  test('tenant isolation: company 2 sees no stock of company 1 and cannot move it', async () => {
    expect((await (await b.get('/inventory/items')).json()).data.map((r: any) => r.id)).not.toContain(stock.id)
    const r = await b.post('/inventory/movements/receipt', { inventory_item_id: stock.id, qty: 1, total_cost: 100 })
    expect(r.status()).toBeGreaterThanOrEqual(400)
    expect(r.status()).toBeLessThan(500)
  })
})

test.describe('Approvals gate', () => {
  test.describe.configure({ mode: 'serial' })
  const AMOUNT = 7777700 // a value no other spec uses, so the rule (7,777,000 - 7,777,999) is isolated
  let rule: any, vendor: any, me: any
  let baseTb: any

  const makeBill = async () =>
    (await a.ok(await a.post('/purchases/bills', {
      vendor_id: vendor.id, bill_number: uniq('APR'), bill_date: D('11'), due_date: TO, discount_type: 'fixed', discount: 0, tax_per_item: 'NO', exchange_rate: 1, currency_id: 13,
      items: [{ name: 'Machine', quantity: 1, price: AMOUNT, discount_type: 'fixed', discount: 0, taxes: [] }], taxes: [],
    }))).data

  test('rule: bills in the isolated amount band need one approval step', async () => {
    baseTb = await tb({ from_date: FROM, to_date: TO }) // cumulative as of TO: everything booked before the rule is the baseline
    me = (await a.ok(await a.get('/me'))).data
    vendor = (await a.ok(await a.post('/purchases/vendors', { name: uniq('AprVendor') }))).data
    const r = await a.post('/approvals/rules', {
      name: uniq('Big bills'), document_type: 'bill', min_amount: 7777000, max_amount: 7777999, mode: 'sequential', allow_self_approval: true, is_active: true,
      steps: [{ type: 'user', ref: String(me.id) }],
    })
    expect(r.status(), await r.text()).toBeLessThan(300)
    rule = (await r.json()).data ?? (await r.json())
    expect(rule.id ?? rule.rule?.id).toBeTruthy()
  })

  test('a matching bill is received but NOT posted to the ledger until approved', async () => {
    const bill = await makeBill()
    await a.ok(await a.post(`/purchases/bills/${bill.id}/receive`))
    const held = await tb({ from_date: FROM, to_date: TO })
    expect(row(held, '2100').credit - row(baseTb, '2100').credit, 'AP not credited while approval is pending').toBe(0)
    const reqs = (await a.ok(await a.get('/approvals/requests', { status: 'pending' }))).data
    const mine = (reqs.data ?? reqs).find((r: any) => String(r.document_id) === String(bill.id))
    expect(mine, JSON.stringify(reqs).slice(0, 400)).toBeTruthy()
    const ok = await a.post(`/approvals/requests/${mine.id}/approve`, { comment: 'ok' })
    expect(ok.status(), await ok.text()).toBeLessThan(300)
    const after = await tb({ from_date: FROM, to_date: TO })
    expect(row(after, '2100').credit - row(baseTb, '2100').credit, 'AP credited after approval').toBe(AMOUNT)
    expect(after.balanced).toBe(true)
  })

  test('a rejected bill never reaches the ledger; below-band bills post immediately', async () => {
    const before = await tb({ from_date: FROM, to_date: TO })
    const bill = await makeBill()
    await a.ok(await a.post(`/purchases/bills/${bill.id}/receive`))
    const reqs = (await a.ok(await a.get('/approvals/requests', { status: 'pending' }))).data
    const mine = (reqs.data ?? reqs).find((r: any) => String(r.document_id) === String(bill.id))
    const rej = await a.post(`/approvals/requests/${mine.id}/reject`, { comment: 'no budget' })
    expect(rej.status(), await rej.text()).toBeLessThan(300)
    const after = await tb({ from_date: FROM, to_date: TO })
    expect(row(after, '2100').credit).toBe(row(before, '2100').credit)
    const small = (await a.ok(await a.post('/purchases/bills', {
      vendor_id: vendor.id, bill_number: uniq('SMALL'), bill_date: D('12'), due_date: TO, discount_type: 'fixed', discount: 0, tax_per_item: 'NO', exchange_rate: 1, currency_id: 13,
      items: [{ name: 'Pens', quantity: 1, price: 5000, discount_type: 'fixed', discount: 0, taxes: [] }], taxes: [],
    }))).data
    await a.ok(await a.post(`/purchases/bills/${small.id}/receive`))
    const t = await tb({ from_date: FROM, to_date: TO })
    expect(row(t, '2100').credit - row(after, '2100').credit).toBe(5000)
  })

  test('company 2 cannot see or decide company 1 requests; rule is removed at the end', async () => {
    const reqs = (await a.ok(await a.get('/approvals/requests'))).data
    const first = (reqs.data ?? reqs)[0]
    const r = await b.post(`/approvals/requests/${first.id}/approve`, {})
    expect(r.status()).toBeGreaterThanOrEqual(400)
    const list = (await b.ok(await b.get('/approvals/requests'))).data
    expect((list.data ?? list).map((x: any) => x.id)).not.toContain(first.id)
    const id = rule.id ?? rule.rule?.id
    expect((await a.del(`/approvals/rules/${id}`)).status()).toBeLessThan(300)
  })
})

test.describe('Payment links (fake gateway)', () => {
  test.describe.configure({ mode: 'serial' })
  const WH_SECRET = 'whsec-e2e-' + Date.now()
  let hook: string
  let inv: any
  let link: any

  test('settings: credentials saved, secrets never returned', async () => {
    const r = await a.put('/payment-links/settings', { key_id: 'rzp_test_e2e1234', key_secret: 'secret-e2e-key', webhook_secret: WH_SECRET, enabled: true })
    const txt = await r.text()
    expect(r.status(), txt).toBeLessThan(300)
    expect(txt).not.toContain('secret-e2e-key')
    expect(txt).not.toContain(WH_SECRET)
    const d = JSON.parse(txt)
    expect(d.configured).toBe(true)
    hook = d.webhook_path
    expect(hook).toMatch(/\/api\/v1\/webhooks\/payment-links\/[A-Za-z0-9]{40}/)
  })

  test('a link for a DRAFT invoice is refused; for an issued invoice it is created with a signed pay page', async () => {
    const cust = await createCustomer(a)
    inv = await createInvoice(a, cust.id, { qty: 1, price: 100000 })
    expect((await a.post(`/payment-links/invoices/${inv.id}`, {})).status(), 'draft').toBe(422)
    await a.ok(await a.post(`/invoices/${inv.id}/status`, { status: 'SENT' }))
    expect((await a.post(`/payment-links/invoices/${inv.id}`, { amount: 50 })).status(), 'below 1.00').toBe(422)
    expect((await a.post(`/payment-links/invoices/${inv.id}`, { amount: 999999999 })).status(), 'above due').toBe(422)
    const r = await a.post(`/payment-links/invoices/${inv.id}`, { amount: 100000, accept_partial: true })
    const txt = await r.text()
    expect(r.status(), txt).toBeLessThan(300)
    link = JSON.parse(txt)
    link = link.data ?? link
    expect(link.status).toBe('created')
    expect(link.amount).toBe(100000)
    expect(link.short_url).toMatch(/^https:\/\/fake-gateway\.test\/plink_fake/)
    const anon = await request.newContext({ extraHTTPHeaders: { Connection: 'close' } })
    const page = await anon.get(link.pay_url)
    expect(page.status()).toBe(200)
    expect(await page.text()).toContain('Amount due')
    const tampered = await anon.get(link.pay_url.replace(/signature=[^&]+/, 'signature=deadbeef'))
    expect(tampered.status()).toBe(403)
    await anon.dispose()
  })

  test('webhook: bad signature 401, unknown key 404; a signed payment event records the payment exactly once', async () => {
    const anon = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Connection: 'close' } })
    const gid = link.short_url.split('/').pop() // the fake gateway puts its link id in the short url
    const body = JSON.stringify({ event: 'payment_link.partially_paid', payload: { payment_link: { entity: { id: gid } }, payment: { entity: { id: 'pay_e2e_' + Date.now(), amount: 40000, status: 'captured' } } } })
    const sig = createHmac('sha256', WH_SECRET).update(body).digest('hex')
    expect((await anon.post(hook, { data: body, headers: { 'Content-Type': 'application/json', 'X-Razorpay-Signature': 'bad' } })).status()).toBe(401)
    expect((await anon.post('/api/v1/webhooks/payment-links/' + 'x'.repeat(40), { data: body, headers: { 'Content-Type': 'application/json', 'X-Razorpay-Signature': sig } })).status()).toBe(404)
    const evId = 'evt_' + Date.now()
    const send = () => anon.post(hook, { data: body, headers: { 'Content-Type': 'application/json', 'X-Razorpay-Signature': sig, 'X-Razorpay-Event-Id': evId } })
    const r1 = await send()
    expect(r1.status(), await r1.text()).toBe(200)
    const r2 = await send()
    expect((await r2.json()).status, 'redelivery is acknowledged without a second payment').toBe('duplicate')
    const cur = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
    expect(cur.due_amount).toBe(60000)
    expect(cur.paid_status).toBe('PARTIALLY_PAID')
    // the second capture of the SAME gateway payment id with another event id is ignored too
    const dupPay = JSON.stringify({ event: 'payment_link.partially_paid', payload: { payment_link: { entity: { id: gid } }, payment: { entity: { id: JSON.parse(body).payload.payment.entity.id, amount: 40000, status: 'captured' } } } })
    const r3 = await anon.post(hook, { data: dupPay + ' ', headers: { 'Content-Type': 'application/json', 'X-Razorpay-Signature': createHmac('sha256', WH_SECRET).update(dupPay + ' ').digest('hex'), 'X-Razorpay-Event-Id': 'evt_other_' + Date.now() } })
    expect(r3.status()).toBe(200)
    expect((await a.ok(await a.get(`/invoices/${inv.id}`))).data.due_amount).toBe(60000)
    await anon.dispose()
  })

  test('cancel the link; company 2 cannot read or cancel it', async () => {
    expect((await b.get(`/payment-links/${link.id}`)).status()).toBeGreaterThanOrEqual(400)
    expect((await b.post(`/payment-links/${link.id}/cancel`)).status()).toBeGreaterThanOrEqual(400)
    const c = await a.post(`/payment-links/${link.id}/cancel`)
    expect(c.status(), await c.text()).toBeLessThan(300)
  })
})
