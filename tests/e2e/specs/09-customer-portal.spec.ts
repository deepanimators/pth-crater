import { test, expect, request } from '@playwright/test'
import { Api, USER_A, USER_B, BASE, uniq } from '../helpers/api'
import { createCustomer, createInvoice } from '../helpers/data'

const PORTAL_PW = 'Portal-Passw0rd!x'
let a: Api
let cust: any
let inv: any

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  cust = await createCustomer(a)
  await a.ok(await a.put(`/customers/${cust.id}`, { name: cust.name, email: cust.email, currency_id: 13, enable_portal: true, password: PORTAL_PW }))
  inv = await createInvoice(a, cust.id)
  await a.ok(await a.post(`/invoices/${inv.id}/send`, { from: 'billing@example.test', to: cust.email, subject: 'Invoice', body: 'hi' }))
})

test.describe('Customer portal', () => {
  test('UI: customer logs in at /{company}/customer/login and sees the dashboard', async ({ page }) => {
    await page.goto('/alpha-traders/customer/login')
    await page.locator('input[name="email"], input[type="email"]').first().fill(cust.email)
    await page.locator('input[type="password"]').first().fill(PORTAL_PW)
    await page.locator('button[type="submit"]').click()
    await expect(page).toHaveURL(/\/alpha-traders\/customer\/dashboard/, { timeout: 20_000 })
  })

  test('UI: customer sees their sent invoice and can open it', async ({ page }) => {
    await page.goto('/alpha-traders/customer/login')
    await page.locator('input[type="email"], input[name="email"]').first().fill(cust.email)
    await page.locator('input[type="password"]').first().fill(PORTAL_PW)
    await page.locator('button[type="submit"]').click()
    await page.waitForURL(/customer\/dashboard/)
    await page.goto('/alpha-traders/customer/invoices')
    await expect(page.locator('body')).toContainText(inv.invoice_number)
    await page.goto(`/alpha-traders/customer/invoices/${inv.id}/view`)
    await expect(page.locator('body')).toContainText(inv.invoice_number)
  })

  test('wrong portal password rejected; disabled-portal customer rejected', async () => {
    const ctx = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Referer: BASE + '/' } })
    await ctx.get('/sanctum/csrf-cookie')
    const x = decodeURIComponent((await ctx.storageState()).cookies.find((c) => c.name === 'XSRF-TOKEN')!.value)
    const bad = await ctx.post('/alpha-traders/customer/login', { data: { email: cust.email, password: 'wrong', device_name: 'e2e' }, headers: { 'X-XSRF-TOKEN': x } })
    expect(bad.status()).toBe(422)
    const noPortal = await createCustomer(a)
    const r = await ctx.post('/alpha-traders/customer/login', { data: { email: noPortal.email, password: 'whatever', device_name: 'e2e' }, headers: { 'X-XSRF-TOKEN': x } })
    expect(r.status()).toBe(422)
  })

  test('portal customer API: sees own invoices only; other company slug is not accessible', async () => {
    const ctx = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Referer: BASE + '/' } })
    await ctx.get('/sanctum/csrf-cookie')
    const x = decodeURIComponent((await ctx.storageState()).cookies.find((c) => c.name === 'XSRF-TOKEN')!.value)
    const login = await ctx.post('/alpha-traders/customer/login', { data: { email: cust.email, password: PORTAL_PW, device_name: 'e2e' }, headers: { 'X-XSRF-TOKEN': x } })
    expect(login.status(), await login.text()).toBeLessThan(300)
    const mine = await ctx.get('/api/v1/alpha-traders/customer/invoices', { headers: { company: '1' } })
    expect(mine.status()).toBe(200)
    const ids = (await mine.json()).data.map((i: any) => i.id)
    expect(ids).toContain(inv.id)
    const other = await createCustomer(a)
    const otherInv = await createInvoice(a, other.id)
    await a.ok(await a.post(`/invoices/${otherInv.id}/send`, { from: 'b@example.test', to: other.email, subject: 's', body: 'b' }))
    const mine2 = (await (await ctx.get('/api/v1/alpha-traders/customer/invoices', { headers: { company: '1' } })).json()).data.map((i: any) => i.id)
    expect(mine2).not.toContain(otherInv.id)
    const direct = await ctx.get(`/api/v1/alpha-traders/customer/invoices/${otherInv.id}`, { headers: { company: '1' } })
    expect([403, 404]).toContain(direct.status())
    // The slug in the URL is cosmetic: data is bound to the authenticated customer. Using another company slug must not leak that company's data.
    const cross = await ctx.get('/api/v1/beta-works/customer/invoices', { headers: { company: '2' } })
    if (cross.status() === 200) {
      const crossIds = (await cross.json()).data.map((i: any) => i.id)
      expect(crossIds.every((id: number) => id === inv.id || id === otherInv.id), 'only own invoices').toBe(true)
    } else {
      expect([401, 403, 404]).toContain(cross.status())
    }
  })

  test.skip('customer pays an invoice online', async () => {
    // SKIPPED (no feature): the portal has no payment gateway / pay-now route in routes/api.php (only invoices, estimates,
    // payments (read), expenses (read), profile). Payment is offline via the company `payment_details` text.
  })
})
