import { test, expect, request } from '@playwright/test'
import { createHash, createHmac } from 'crypto'
import { Api, BASE, USER_A } from '../helpers/api'
import { createCustomer, createTax, docPayload } from '../helpers/data'

/**
 * HTTP scheduler (/internal/cron/run): CRON_SECRET (bearer / X-Cron-Secret) and the hub-signed X-Signature v2 call.
 * Env comes from setup/env.sh (CRON_SECRET) and setup/seed-hub.php (installation id + install secret).
 * Signing recipe = app/Support/Cron/HubSignedRequest.php:
 *   hmac_sha256(installSecret, "v2\n<ts>\n<METHOD>\n<host>\n<installationId>\n<path>\nsha256(body)")
 */
const CRON_SECRET = 'e2e-cron-secret'
const HUB_SECRET = 'e2e-hub-install-secret'
const HUB_ID = 'ins_e2e0123456789abcdef'

let a: Api

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
})

const sign = (over: Partial<{ ts: number; path: string; secret: string; id: string; version: string; body: string }> = {}) => {
  const o = { ts: Math.floor(Date.now() / 1000), path: '/internal/cron/run', secret: HUB_SECRET, id: HUB_ID, version: '2', body: '{"job":"run","source":"tucnow-hub"}', ...over }
  const host = new URL(BASE).hostname
  const sig = createHmac('sha256', o.secret).update(['v2', o.ts, 'POST', host, o.id.toLowerCase(), o.path, createHash('sha256').update(o.body).digest('hex')].join('\n')).digest('hex')
  return { body: o.body, headers: { 'Content-Type': 'application/json', 'X-Timestamp': String(o.ts), 'X-Signature': sig, 'X-Signature-Version': o.version, 'X-Installation-Id': o.id } }
}

async function cronCtx() {
  return request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Connection: 'close' } })
}

async function dueRecurring(customerId: number) {
  const tax = await createTax(a, 18)
  const r = await a.ok(await a.post('/recurring-invoices', {
    ...docPayload(customerId, { tax }), starts_at: '2026-10-15', frequency: '0 0 1 * *', status: 'ACTIVE', limit_by: 'NONE', send_automatically: false,
  }))
  expect(new Date(r.data.next_invoice_at).getTime(), 'schedule is already due').toBeLessThan(Date.now())
  return r.data
}

const invoicesOf = async (customerId: number) => (await a.ok(await a.get('/invoices', { customer_id: customerId, limit: 50 }))).data

test.describe('Scheduler endpoint auth', () => {
  test('no credentials, wrong secret, and a non-hub signature all answer 404 (route is invisible)', async () => {
    const c = await cronCtx()
    expect((await c.post('/internal/cron/run')).status()).toBe(404)
    expect((await c.post('/internal/cron/run', { headers: { Authorization: 'Bearer nope' } })).status()).toBe(404)
    expect((await c.post('/internal/cron/run', { headers: { 'X-Cron-Secret': 'nope' } })).status()).toBe(404)
    const bad = sign({ secret: 'not-the-install-secret' })
    expect((await c.post('/internal/cron/run', { data: bad.body, headers: bad.headers })).status()).toBe(404)
    await c.dispose()
  })

  test('hub signature is refused when stale, for another installation, wrong version, or bound to another path', async () => {
    const c = await cronCtx()
    for (const over of [{ ts: Math.floor(Date.now() / 1000) - 3600 }, { id: 'ins_other' }, { version: '1' }]) {
      const s = sign(over)
      expect((await c.post('/internal/cron/run', { data: s.body, headers: s.headers })).status(), JSON.stringify(over)).toBe(404)
    }
    // a signature minted for /internal/cron/backup cannot start a run
    const s = sign({ path: '/internal/cron/backup' })
    expect((await c.post('/internal/cron/run', { data: s.body, headers: s.headers })).status()).toBe(404)
    await c.dispose()
  })
})

test.describe('Recurring invoices via the scheduler', () => {
  test('CRON_SECRET bearer run generates the due recurring invoice exactly once (idempotent)', async () => {
    const cust = await createCustomer(a)
    const rec = await dueRecurring(cust.id)
    expect(rec.status).toBe('ACTIVE')
    expect(await invoicesOf(cust.id)).toHaveLength(0)

    const c = await cronCtx()
    const r1 = await c.post('/internal/cron/run', { headers: { Authorization: `Bearer ${CRON_SECRET}` } })
    const t1 = await r1.text()
    expect(r1.status(), t1).toBe(200)
    const j1 = JSON.parse(t1)
    expect(j1.status).toBe('done')
    expect(j1.tasks.recurring_invoices.generated, t1).toBeGreaterThanOrEqual(1)
    expect(j1.tasks.recurring_invoices.failed).toBe(0)
    const made = await invoicesOf(cust.id)
    expect(made).toHaveLength(1)
    expect(made[0].total).toBe(rec.total)
    expect(made[0].invoice_number).toMatch(/^INV-/)

    // second trigger right away: nothing is due any more, no duplicate invoice
    const r2 = await c.get('/internal/cron/run', { headers: { 'X-Cron-Secret': CRON_SECRET } })
    expect(r2.status()).toBe(200)
    expect(await invoicesOf(cust.id)).toHaveLength(1)
    const after = (await a.ok(await a.get(`/recurring-invoices/${rec.id}`))).data
    expect(new Date(after.next_invoice_at).getTime(), 'next run moved into the future').toBeGreaterThan(Date.now())
    await c.dispose()
  })

  test('hub-signed (X-Signature v2) run generates a due recurring invoice for a Bill of Supply customer without tax', async () => {
    const cust = await createCustomer(a, { document_type: 'BILL_OF_SUPPLY' })
    await dueRecurring(cust.id)
    const c = await cronCtx()
    const s = sign()
    const r = await c.post('/internal/cron/run', { data: s.body, headers: s.headers })
    const txt = await r.text()
    expect(r.status(), txt).toBe(200)
    expect(JSON.parse(txt).tasks.recurring_invoices.generated).toBeGreaterThanOrEqual(1)
    const made = await invoicesOf(cust.id)
    expect(made).toHaveLength(1)
    expect(made[0].invoice_number).toMatch(/^BOS-/)
    expect(made[0].tax).toBe(0)
    await c.dispose()
  })

  test('a paused recurring invoice is not generated', async () => {
    const cust = await createCustomer(a)
    const rec = await dueRecurring(cust.id)
    await a.ok(await a.put(`/recurring-invoices/${rec.id}`, { ...docPayload(cust.id), starts_at: '2026-10-15', frequency: '0 0 1 * *', status: 'ON_HOLD', limit_by: 'NONE', send_automatically: false }))
    const c = await cronCtx()
    const r = await c.post('/internal/cron/run', { headers: { Authorization: `Bearer ${CRON_SECRET}` } })
    expect(r.status()).toBe(200)
    expect(await invoicesOf(cust.id)).toHaveLength(0)
    await c.dispose()
  })

  test('a fresh hub signature is accepted (replay refusal is unit-tested: e2e cache is per request)', async () => {
    test.info().annotations.push({ type: 'not-covered', description: 'HubSignedRequest replay protection uses Cache::add; the e2e server runs CACHE_DRIVER=array (per request), so replay is covered by tests/Unit/Cron/HubSignedRequestTest only.' })
    const c = await cronCtx()
    const s = sign()
    const first = await c.post('/internal/cron/run', { data: s.body, headers: s.headers })
    expect(first.status()).toBe(200)
    await c.dispose()
  })
})
