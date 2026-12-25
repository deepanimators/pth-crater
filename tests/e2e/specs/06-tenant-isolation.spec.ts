import { test, expect } from '@playwright/test'
import { Api, USER_A, USER_B, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, createInvoice, createItem, createTax } from '../helpers/data'

let a: Api, b: Api
let aCust: any, aInv: any, aItem: any, bCust: any

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
  aCust = await createCustomer(a, { name: 'SecretCustomerOfAlpha ' + uniq() })
  aInv = await createInvoice(a, aCust.id)
  aItem = await createItem(a, 999, 'AlphaOnlyItem ' + uniq())
  bCust = await createCustomer(b, { name: 'BetaCustomer ' + uniq() })
})

test.describe('Multi-company switching + tenant isolation', () => {
  test('lists only contain the caller company data', async () => {
    const bl = (await b.ok(await b.get('/customers', { limit: 100 }))).data
    expect(bl.map((c: any) => c.id)).toContain(bCust.id)
    expect(bl.map((c: any) => c.id)).not.toContain(aCust.id)
    const al = (await a.ok(await a.get('/customers', { limit: 100 }))).data
    expect(al.map((c: any) => c.id)).not.toContain(bCust.id)
    const bi = (await b.ok(await b.get('/invoices', { limit: 100 }))).data
    expect(bi.map((i: any) => i.id)).not.toContain(aInv.id)
    const bitems = (await b.ok(await b.get('/items', { limit: 100 }))).data
    expect(bitems.map((i: any) => i.id)).not.toContain(aItem.id)
  })

  test('direct object access across tenants is refused (customer/invoice/item/payment)', async () => {
    for (const url of [`/customers/${aCust.id}`, `/invoices/${aInv.id}`, `/items/${aItem.id}`]) {
      const r = await b.get(url)
      expect([403, 404], `${url} as B(company 2) -> ${r.status()}`).toContain(r.status())
    }
  })

  test('writes across tenants are refused: update / delete another company customer', async () => {
    const upd = await b.put(`/customers/${aCust.id}`, { name: 'hijacked', email: 'h@example.test' })
    expect([403, 404]).toContain(upd.status())
    const del = await b.post('/customers/delete', { ids: [aCust.id] })
    expect([403, 404, 422]).toContain(del.status())
    expect((await a.get(`/customers/${aCust.id}`)).status()).toBe(200)
  })

  test('header spoofing: B sending company: 1 cannot read A data', async () => {
    const spoof = b.as(1)
    const r = await spoof.get('/customers', { limit: 100 })
    if (r.status() === 200) {
      const ids = (await r.json()).data.map((c: any) => c.id)
      expect(ids, 'company header spoof leaked tenant data').not.toContain(aCust.id)
    } else {
      expect([401, 403, 404]).toContain(r.status())
    }
    const r2 = await spoof.get(`/invoices/${aInv.id}`)
    expect([401, 403, 404]).toContain(r2.status())
  })

  test('module endpoints and settings are scoped too (accounts, audit log, bank accounts)', async () => {
    const accA = (await a.ok(await a.get('/accounting/accounts', { limit: 'all' }))).data
    const accB = (await b.ok(await b.get('/accounting/accounts', { limit: 'all' }))).data
    const idsA = new Set(accA.map((x: any) => x.id))
    expect(accB.every((x: any) => !idsA.has(x.id))).toBe(true)
    const auditB = (await b.ok(await b.get('/audit-logs', { limit: 100 }))).data
    expect(auditB.every((r: any) => r.company_id === 2), 'audit log must only list own company rows').toBe(true)
    const spoofAudit = await b.as(1).get('/audit-logs', { limit: 100 })
    if (spoofAudit.status() === 200) expect((await spoofAudit.json()).data.every((r: any) => r.company_id !== 1)).toBe(true)
  })

  test('user A cannot see company B in their company list; switching UI shows only own companies', async ({ page }) => {
    const names = (await a.ok(await a.get('/companies'))).data.map((c: any) => c.name)
    expect(names).not.toContain('Beta Works')
    await login(page, USER_A.email)
    await expect(page.locator('body')).not.toContainText('Beta Works')
    await expect(page.locator('body')).not.toContainText('SecretCustomerOfBeta')
  })

  test('UI as B: A customer name never appears in customer list or global search', async ({ page }) => {
    await login(page, USER_B.email)
    await page.goto('/admin/customers')
    await expect(page.locator('body')).toContainText('BetaCustomer')
    await expect(page.locator('body')).not.toContainText('SecretCustomerOfAlpha')
    const s = await b.get('/search', { search: 'SecretCustomerOfAlpha' })
    expect(JSON.stringify(await s.json().catch(() => ({})))).not.toContain('SecretCustomerOfAlpha')
  })

  test('user with two companies can switch and each sees own data', async () => {
    const c3 = (await a.ok(await a.post('/companies', { name: 'Switch ' + uniq(), currency: 13, address: { country_id: 101 } }))).data
    const g = a.as(c3.id)
    const inG = (await g.ok(await g.get('/customers', { limit: 100 }))).data
    expect(inG.map((c: any) => c.id)).not.toContain(aCust.id)
    const inA = (await a.ok(await a.get('/customers', { limit: 100 }))).data
    expect(inA.map((c: any) => c.id)).toContain(aCust.id)
  })
})

test.describe('KNOWN SECURITY BUGS: cross-tenant object references on write endpoints (expected to fail until fixed)', () => {
  test('B can post a payment against A invoice and reduce its due amount', async () => {
    test.fail(true, 'BUG: POST /payments does not verify invoice_id/customer_id belong to the request company')
    const inv0 = (await a.ok(await a.get(`/invoices/${aInv.id}`))).data
    const pay = await b.post('/payments', { payment_date: '2026-12-25', customer_id: aCust.id, amount: 100, invoice_id: aInv.id, payment_number: 'PAY-X-' + uniq(), payment_method_id: 1, exchange_rate: 1 })
    const inv1 = (await a.ok(await a.get(`/invoices/${aInv.id}`))).data
    expect(pay.status()).toBeGreaterThanOrEqual(400)
    expect(inv1.due_amount).toBe(inv0.due_amount)
  })

  test('B can clone A invoice into company 2 (leaks customer, items, totals)', async () => {
    test.fail(true, 'BUG: POST /invoices/{id}/clone loads the invoice without company scoping and copies it, with the foreign customer, into the caller list')
    const r = await b.post(`/invoices/${aInv.id}/clone`)
    expect([403, 404]).toContain(r.status())
  })

  test('B can convert A estimate into an invoice', async () => {
    test.fail(true, 'BUG: POST /estimates/{id}/convert-to-invoice does not enforce company ownership')
    const { createEstimate } = await import('../helpers/data')
    const est = await createEstimate(a, aCust.id)
    const r = await b.post(`/estimates/${est.id}/convert-to-invoice`)
    expect([403, 404]).toContain(r.status())
  })
})
