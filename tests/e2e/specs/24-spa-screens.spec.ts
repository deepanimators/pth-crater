import { test, expect, Page } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, createItem } from '../helpers/data'

/**
 * Walks the main SPA screens in a real browser and FAILS on any console error, uncaught exception / unhandled rejection,
 * failed request or HTTP >= 400 response, except 401 (expected after logout / before login). The 401s are recorded as annotations.
 */
type Watch = { problems: string[]; expected401: string[] }

function watch(page: Page): Watch {
  const w: Watch = { problems: [], expected401: [] }
  page.on('pageerror', (e) => w.problems.push(`pageerror: ${e.message}`))
  page.on('console', (m) => {
    if (m.type() !== 'error') return
    const t = m.text()
    // the browser logs one console line for every failed resource; HTTP statuses are judged by the response listener below
    if (/Failed to load resource: the server responded with a status of (401|4\d\d|5\d\d)/.test(t)) return
    w.problems.push(`console.error: ${t.slice(0, 300)}`)
  })
  page.on('requestfailed', (r) => {
    const f = r.failure()?.errorText || ''
    if (/ERR_ABORTED/.test(f)) return // navigation / cancelled XHR when the SPA changes route
    w.problems.push(`requestfailed: ${r.method()} ${r.url()} ${f}`)
  })
  page.on('response', (r) => {
    const s = r.status()
    if (s === 401) w.expected401.push(`${r.request().method()} ${new URL(r.url()).pathname}`)
    else if (s >= 400) w.problems.push(`HTTP ${s}: ${r.request().method()} ${new URL(r.url()).pathname}`)
  })
  return w
}

const report = (w: Watch, label: string) => {
  if (w.expected401.length) test.info().annotations.push({ type: 'expected-401', description: `${label}: ${[...new Set(w.expected401)].join(', ')}` })
  expect(w.problems, `${label}: console / network problems`).toEqual([])
}

let a: Api
test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
})

test.describe('SPA screens are clean', () => {
  test('login screen and a wrong password: only the expected 4xx, no console errors', async ({ page }) => {
    const w = watch(page)
    await page.goto('/login')
    await expect(page.locator('input[name="email"]')).toBeVisible()
    await page.locator('input[name="email"]').fill(USER_A.email)
    await page.locator('input[name="password"]').fill('definitely-wrong')
    // a failed login is a 422/401 from the API: allowed here only, and only for the login call
    const failed = page.waitForResponse((r) => r.url().includes('/login') && r.request().method() === 'POST')
    await page.locator('button[type="submit"]').click()
    expect([401, 422]).toContain((await failed).status())
    w.problems = w.problems.filter((p) => !/\/login$/.test(p))
    report(w, 'login')
  })

  test('dashboard after a real login loads without errors', async ({ page }) => {
    const w = watch(page)
    await login(page, USER_A.email)
    await page.waitForLoadState('networkidle')
    await expect(page.locator('body')).toContainText(/Dashboard/i)
    report(w, 'dashboard')
  })

  const screens: [string, string, RegExp][] = [
    ['customers list', '/admin/customers', /Customers/i],
    ['customer create form', '/admin/customers/create', /Customer/i],
    ['invoices list', '/admin/invoices', /Invoices/i],
    ['estimates list', '/admin/estimates', /Estimates/i],
    ['payments list', '/admin/payments', /Payments/i],
    ['expenses list', '/admin/expenses', /Expenses/i],
    ['items list', '/admin/items', /Items/i],
    ['recurring invoices', '/admin/recurring-invoices', /Recurring/i],
    ['reports', '/admin/reports', /Report/i],
    ['purchases: vendors', '/admin/purchases/vendors', /Vendors/i],
    ['purchases: bills', '/admin/purchases/bills', /Bills/i],
    ['accounting: chart of accounts', '/admin/accounting/accounts', /Cash/i],
    ['banking: accounts', '/admin/banking/accounts', /Bank/i],
    ['settings: company info', '/admin/settings/company-info', /Company/i],
    ['settings: preferences', '/admin/settings/preferences', /Preferences/i],
    ['settings: tax types', '/admin/settings/tax-types', /Tax/i],
    ['settings: roles', '/admin/settings/roles-settings', /Role/i],
  ]
  test('main screens render without console errors, uncaught promises or failed requests', async ({ page }) => {
    test.setTimeout(240_000)
    await login(page, USER_A.email)
    const all: string[] = []
    for (const [name, url, text] of screens) {
      const w = watch(page)
      await page.goto(url)
      await page.waitForLoadState('networkidle')
      await expect(page.locator('body'), name).toContainText(text)
      if (w.problems.length) all.push(`${name}: ${w.problems.join(' | ')}`)
      if (w.expected401.length) test.info().annotations.push({ type: 'expected-401', description: `${name}: ${[...new Set(w.expected401)].join(', ')}` })
      page.removeAllListeners('pageerror'); page.removeAllListeners('console'); page.removeAllListeners('requestfailed'); page.removeAllListeners('response')
    }
    expect(all, 'screens with problems').toEqual([])
  })

  test('invoice create: totals update live as quantity and price change; save navigates to the view page', async ({ page }) => {
    const cust = await createCustomer(a, { name: `Live-${uniq()}`, document_type: 'INVOICE' })
    const item = await createItem(a, 50000, uniq('LiveLine'))
    const w = watch(page)
    await login(page, USER_A.email)
    await page.goto('/admin/invoices/create')
    await page.getByRole('button', { name: /New Customer/i }).first().click()
    await page.getByPlaceholder(/Search/i).last().fill(cust.name)
    await page.getByText(cust.name, { exact: false }).first().click()
    await page.locator('span[class*="bg-multiselect-caret"]').first().click()
    await page.keyboard.type(item.name)
    await page.getByText(item.name, { exact: false }).first().click()
    // qty 1 x 500.00
    await expect(page.locator('body')).toContainText('500.00')
    const qty = page.locator('input[type="number"], input[inputmode="decimal"]').first()
    await qty.fill('3')
    await qty.blur()
    await expect(page.locator('body'), 'sub total follows the quantity (3 x 500.00)').toContainText('1,500.00')
    await qty.fill('2')
    await qty.blur()
    await expect(page.locator('body')).toContainText('1,000.00')
    const created = page.waitForResponse((r) => r.url().includes('/api/v1/invoices') && r.request().method() === 'POST')
    await page.getByRole('button', { name: /Save Invoice/i }).click()
    const resp = await created
    expect(resp.status(), await resp.text()).toBeLessThan(300)
    const inv = (await resp.json()).data
    expect(inv.sub_total, 'minor units: 2 x 50000').toBe(100000)
    await expect(page).toHaveURL(/\/admin\/invoices\/\d+\/view/, { timeout: 20_000 })
    await page.waitForLoadState('networkidle')
    report(w, 'invoice create')
  })

  test('settings: saving company information shows a success toast and no errors', async ({ page }) => {
    const w = watch(page)
    await login(page, USER_A.email)
    await page.goto('/admin/settings/company-info')
    await page.waitForLoadState('networkidle')
    await page.getByRole('button', { name: /Save/i }).first().click()
    await expect(page.locator('body')).toContainText(/updated|saved|success/i, { timeout: 15_000 })
    report(w, 'settings save')
  })

  test('logout returns to the login screen; protected API answers 401 afterwards (recorded, expected)', async ({ page }) => {
    const w = watch(page)
    await login(page, USER_A.email)
    await page.evaluate(async () => {
      await fetch('/auth/logout', { method: 'POST', headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] || ''), Accept: 'application/json' } })
    })
    const r = await page.request.get('/api/v1/customers', { headers: { company: '1', Accept: 'application/json' } })
    expect(r.status()).toBe(401)
    await page.goto('/admin/customers')
    await page.waitForURL(/\/login/, { timeout: 20_000 })
    w.problems = w.problems.filter((p) => !/auth\/logout/.test(p))
    report(w, 'logout')
  })
})
