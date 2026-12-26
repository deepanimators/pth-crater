import { test, expect, request, APIRequestContext } from '@playwright/test'
import { Api, BASE, USER_A, USER_B, uniq } from '../helpers/api'
import { createCustomer, createInvoice, createTax, docPayload } from '../helpers/data'

/**
 * Public API (module public-api): keys are minted by the owner in the admin API, then used as `Authorization: Bearer tbk_...`
 * on /api/public/v1/*. Covers idempotency, scope denial, cross-tenant denial, revocation and the expected error envelope.
 */
let a: Api
let b: Api
let rw: { token: string; id: number } // read+write key of company 1
let ro: { token: string; id: number } // invoices:read only
let bKey: { token: string; id: number } // company 2 key
let aCust: any
let tax: any

const bearer = async (token: string): Promise<APIRequestContext> =>
  request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Authorization: `Bearer ${token}` } })

async function mint(api: Api, scopes: string[], name = uniq('key')) {
  const r = await api.ok(await api.post('/public-api/keys', { name, scopes }))
  return { token: r.token as string, id: r.data.id as number }
}

const invoiceBody = (customerId: number) => {
  const { customer_id, items, taxes, ...rest } = docPayload(customerId, { qty: 3, price: 20000, tax: { id: tax.id, name: tax.name, percent: 18 } })
  return { customer_id, ...rest, invoice_date: '2026-12-25', due_date: '2027-01-10', items, taxes }
}

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
  tax = await createTax(a, 18)
  aCust = await createCustomer(a)
  rw = await mint(a, ['customers:read', 'customers:write', 'invoices:read', 'invoices:write', 'estimates:read', 'estimates:write', 'payments:read', 'payments:write'])
  ro = await mint(a, ['invoices:read'])
  bKey = await mint(b, ['customers:read', 'customers:write', 'invoices:read', 'invoices:write', 'payments:write'])
})

test.describe('Authentication and envelope', () => {
  test('missing, malformed and unknown keys answer 401 with the error envelope', async () => {
    const anon = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Connection: 'close' } })
    const r = await anon.get('/api/public/v1/invoices')
    expect(r.status()).toBe(401)
    expect(JSON.stringify(await r.json())).toContain('invalid_api_key')
    const bad = await bearer('tbk_notarealkey000000000000000000000000')
    expect((await bad.get('/api/public/v1/invoices')).status()).toBe(401)
  })

  test('the plaintext token is shown once and never listed again', async () => {
    const list = await a.ok(await a.get('/public-api/keys'))
    expect(JSON.stringify(list)).not.toContain(rw.token)
    expect(list.data.find((k: any) => k.id === rw.id)).toBeTruthy()
  })

  test('a revoked key stops working immediately', async () => {
    const k = await mint(a, ['invoices:read'])
    const c = await bearer(k.token)
    expect((await c.get('/api/public/v1/invoices')).status()).toBe(200)
    await a.ok(await a.del(`/public-api/keys/${k.id}`))
    const r = await c.get('/api/public/v1/invoices')
    expect(r.status()).toBe(401)
    expect(JSON.stringify(await r.json())).toContain('api_key_revoked')
  })
})

test.describe('Writes: invoices, estimates, payments with idempotency', () => {
  let c: APIRequestContext
  let inv: any
  test.beforeAll(async () => {
    c = await bearer(rw.token)
  })

  test('creating an invoice without Idempotency-Key is refused (422)', async () => {
    const r = await c.post('/api/public/v1/invoices', { data: invoiceBody(aCust.id) })
    expect(r.status()).toBe(422)
    expect(JSON.stringify(await r.json())).toContain('idempotency_key_required')
  })

  test('invoice create: 201, totals in minor units, numbered by the app; same key replays the same invoice', async () => {
    const key = uniq('idem-inv')
    const body = invoiceBody(aCust.id)
    const r1 = await c.post('/api/public/v1/invoices', { data: body, headers: { 'Idempotency-Key': key } })
    const t1 = await r1.text()
    expect(r1.status(), t1).toBe(201)
    inv = JSON.parse(t1).data
    expect(inv.total).toBe(70800)
    expect(inv.invoice_number).toMatch(/^(INV|BOS)-/)

    const r2 = await c.post('/api/public/v1/invoices', { data: body, headers: { 'Idempotency-Key': key } })
    expect(r2.status()).toBe(201)
    expect(r2.headers()['idempotent-replayed']).toBe('true')
    expect((await r2.json()).data.id).toBe(inv.id)
    const list = (await a.ok(await a.get('/invoices', { customer_id: aCust.id, limit: 50 }))).data
    expect(list.filter((i: any) => i.id === inv.id)).toHaveLength(1)
    expect(list.filter((i: any) => i.total === 70800).length, 'exactly one invoice was created').toBe(1)

    const reuse = await c.post('/api/public/v1/invoices', { data: { ...body, notes: 'different' }, headers: { 'Idempotency-Key': key } })
    expect(reuse.status()).toBe(422)
    expect(JSON.stringify(await reuse.json())).toContain('idempotency_key_reused')
  })

  test('invoice is readable through the API and tenant data matches the admin view', async () => {
    const r = await c.get(`/api/public/v1/invoices/${inv.id}`)
    expect(r.status()).toBe(200)
    expect((await r.json()).data.total).toBe(70800)
    const admin = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
    expect(admin.total).toBe(70800)
  })

  test('payment against the API invoice reduces it; PAID once settled', async () => {
    const pr = await c.post('/api/public/v1/payments', {
      data: { customer_id: aCust.id, invoice_id: inv.id, amount: 30000, payment_date: '2026-12-26', payment_method_id: 1, exchange_rate: 1 },
      headers: { 'Idempotency-Key': uniq('idem-pay') },
    })
    expect(pr.status(), await pr.text()).toBe(201)
    let cur = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
    expect(cur.paid_status).toBe('PARTIALLY_PAID')
    expect(cur.due_amount).toBe(40800)
    const pr2 = await c.post('/api/public/v1/payments', {
      data: { customer_id: aCust.id, invoice_id: inv.id, amount: 40800, payment_date: '2026-12-26', payment_method_id: 1, exchange_rate: 1 },
      headers: { 'Idempotency-Key': uniq('idem-pay') },
    })
    expect(pr2.status(), await pr2.text()).toBe(201)
    cur = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
    expect(cur.paid_status).toBe('PAID')
    expect(cur.due_amount).toBe(0)
  })

  test('estimate create works with estimates:write and replays idempotently', async () => {
    const { customer_id, items, taxes, ...rest } = docPayload(aCust.id, { tax: { id: tax.id, name: tax.name, percent: 18 } })
    const body = { customer_id, ...rest, estimate_date: '2026-12-25', expiry_date: '2027-01-10', items, taxes }
    const key = uniq('idem-est')
    const r1 = await c.post('/api/public/v1/estimates', { data: body, headers: { 'Idempotency-Key': key } })
    expect(r1.status(), await r1.text()).toBe(201)
    const id = (await r1.json()).data.id
    const r2 = await c.post('/api/public/v1/estimates', { data: body, headers: { 'Idempotency-Key': key } })
    expect((await r2.json()).data.id).toBe(id)
  })

  test('customer create validates input (422) and returns the new customer', async () => {
    const bad = await c.post('/api/public/v1/customers', { data: {}, headers: { 'Idempotency-Key': uniq('idem-c') } })
    expect(bad.status()).toBe(422)
    const ok = await c.post('/api/public/v1/customers', { data: { name: uniq('ApiCust'), email: `${uniq('a')}@example.test`, currency_id: 13 }, headers: { 'Idempotency-Key': uniq('idem-c') } })
    expect(ok.status(), await ok.text()).toBe(201)
  })
})

test.describe('Scope denial', () => {
  test('a read-only key cannot write; a key without a resource scope cannot read it', async () => {
    const c = await bearer(ro.token)
    expect((await c.get('/api/public/v1/invoices')).status()).toBe(200)
    const w = await c.post('/api/public/v1/invoices', { data: invoiceBody(aCust.id), headers: { 'Idempotency-Key': uniq('idem-ro') } })
    expect(w.status()).toBe(403)
    expect(JSON.stringify(await w.json())).toContain('insufficient_scope')
    expect((await c.get('/api/public/v1/customers')).status()).toBe(403)
    expect((await c.post('/api/public/v1/payments', { data: {}, headers: { 'Idempotency-Key': uniq('idem-ro') } })).status()).toBe(403)
  })

  test('a write-only key (no :read) cannot read', async () => {
    const k = await mint(a, ['invoices:write'])
    const c = await bearer(k.token)
    expect((await c.get('/api/public/v1/invoices')).status()).toBe(403)
  })

  test('the management API refuses an unknown scope', async () => {
    expect((await a.post('/public-api/keys', { name: 'x', scopes: ['invoices:delete'] })).status()).toBe(422)
  })
})

test.describe('Cross-tenant denial', () => {
  let bInv: any
  test.beforeAll(async () => {
    const bCust = await createCustomer(b)
    bInv = await createInvoice(b, bCust.id)
  })

  test("company 1's key cannot read, list, update or pay company 2's invoice", async () => {
    const c = await bearer(rw.token)
    expect((await c.get(`/api/public/v1/invoices/${bInv.id}`)).status()).toBe(404)
    const list = await (await c.get('/api/public/v1/invoices', { params: { limit: 100 } })).json()
    expect(list.data.map((i: any) => i.id), 'ids are global, numbers are per company').not.toContain(bInv.id)
    const upd = await c.put(`/api/public/v1/invoices/${bInv.id}`, { data: { notes: 'hijack' }, headers: { 'Idempotency-Key': uniq('idem-x') } })
    expect([403, 404, 422]).toContain(upd.status())
    const pay = await c.post('/api/public/v1/payments', {
      data: { customer_id: bInv.customer_id, invoice_id: bInv.id, amount: 100, payment_date: '2026-12-26', payment_method_id: 1, exchange_rate: 1 },
      headers: { 'Idempotency-Key': uniq('idem-x') },
    })
    expect(pay.status(), await pay.text()).toBeGreaterThanOrEqual(400)
    const after = (await b.ok(await b.get(`/invoices/${bInv.id}`))).data
    expect(after.due_amount).toBe(bInv.total)
  })

  test("company 1's key cannot create an invoice for company 2's customer", async () => {
    const bCust = await createCustomer(b)
    const c = await bearer(rw.token)
    const r = await c.post('/api/public/v1/invoices', { data: invoiceBody(bCust.id), headers: { 'Idempotency-Key': uniq('idem-x') } })
    expect(r.status(), await r.text()).toBeGreaterThanOrEqual(400)
    expect(r.status()).toBeLessThan(500)
  })

  test("an idempotency key of company 1 does not collide with the same string used by company 2", async () => {
    const shared = 'shared-key-' + Date.now()
    const ca = await bearer(rw.token)
    const cb = await bearer(bKey.token)
    const aCustomer = await ca.post('/api/public/v1/customers', { data: { name: uniq('A'), currency_id: 13 }, headers: { 'Idempotency-Key': shared } })
    const bCustomer = await cb.post('/api/public/v1/customers', { data: { name: uniq('B'), currency_id: 13 }, headers: { 'Idempotency-Key': shared } })
    expect(aCustomer.status(), await aCustomer.text()).toBe(201)
    expect(bCustomer.status(), await bCustomer.text()).toBe(201)
    expect((await aCustomer.json()).data.id).not.toBe((await bCustomer.json()).data.id)
  })
})
