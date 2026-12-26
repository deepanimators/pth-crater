import { test, expect, request } from '@playwright/test'
import { Api, USER_A, BASE, PASSWORD, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { totp } from '../helpers/totp'

test.describe('Auth: login / logout / wrong password', () => {
  test('unauthenticated /admin/dashboard redirects to login', async ({ page }) => {
    await page.goto('/admin/dashboard')
    await expect(page).toHaveURL(/\/login/)
  })

  test('valid login lands on dashboard, logout returns to login', async ({ page }) => {
    await login(page, USER_A.email)
    await expect(page.locator('body')).toContainText('Alpha Traders')
    // open the user menu (last headless-ui menu button in the header) and log out
    // (not `.last()` of the whole page: dashboard tables have row action menus too) the right-most menu button inside the top bar
    const menus = page.locator('[id^="headlessui-menu-button"]')
    let target = menus.first()
    for (let i = 0; i < (await menus.count()); i++) {
      const box = await menus.nth(i).boundingBox()
      if (box && box.y < 70) target = menus.nth(i)
    }
    await target.click()
    await page.getByText(/Logout|Log out/i).first().click()
    await expect(page).toHaveURL(/\/login/)
    // session is really gone
    await page.goto('/admin/dashboard')
    await expect(page).toHaveURL(/\/login/)
  })

  test('wrong password shows an error and stays on /login', async ({ page }) => {
    await page.goto('/login')
    await page.locator('input[name="email"]').fill(USER_A.email)
    await page.locator('input[name="password"]').fill('Definitely-Wrong-1!')
    await page.locator('button[type="submit"]').click()
    await expect(page).toHaveURL(/\/login/)
    await expect(page.locator('body')).toContainText(/credentials|incorrect|invalid|do not match/i)
  })

  test('unknown user is rejected with 422 (no user enumeration difference)', async () => {
    const ctx = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json' } })
    await ctx.get('/sanctum/csrf-cookie')
    const st = await ctx.storageState()
    const xsrf = decodeURIComponent(st.cookies.find((c) => c.name === 'XSRF-TOKEN')!.value)
    const bad = await ctx.post('/login', { data: { username: 'nobody@example.test', email: 'nobody@example.test', password: 'x' }, headers: { 'X-XSRF-TOKEN': xsrf } })
    const wrong = await ctx.post('/login', { data: { username: USER_A.email, email: USER_A.email, password: 'wrong-pass' }, headers: { 'X-XSRF-TOKEN': xsrf } })
    expect(bad.status()).toBe(422)
    expect(wrong.status()).toBe(422)
    expect(Object.keys((await bad.json()).errors)).toEqual(Object.keys((await wrong.json()).errors))
  })

  test('protected API without session is 401', async () => {
    const ctx = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json' } })
    expect((await ctx.get('/api/v1/customers')).status()).toBe(401)
    expect((await ctx.get('/api/v1/me')).status()).toBe(401)
  })
})

test.describe('Auth: MFA (TOTP)', () => {
  let admin: Api
  const email = `${uniq('mfa')}@example.test`
  let secret = ''

  test.beforeAll(async () => {
    admin = await Api.login(USER_A.email, USER_A.password, 1)
    const role = (await (await admin.get('/roles')).json()).data[0].name
    await admin.ok(await admin.post('/users', { name: 'Mfa User', email, password: PASSWORD, companies: [{ id: 1, role }] }))
  })

  test('enroll, confirm, then web login without OTP is blocked with mfa_required', async () => {
    const u = await Api.login(email, PASSWORD, 1)
    const enroll = await u.ok(await u.post('/mfa/enroll'))
    secret = enroll.secret
    expect(secret).toMatch(/^[A-Z2-7]+$/)
    // wrong code rejected
    expect((await u.post('/mfa/confirm', { code: '000000' })).status()).toBe(422)
    const conf = await u.ok(await u.post('/mfa/confirm', { code: totp(secret) }))
    expect(conf.recovery_codes.length).toBeGreaterThan(0)

    const fresh = await Api.login(email, PASSWORD, 1) // password ok, no otp
    const r = await fresh.get('/customers')
    expect(r.status()).toBe(403)
    expect((await r.json()).error).toBe('mfa_required')
  })

  test('challenge with a valid code unlocks the session; replay of same code is refused', async () => {
    const u = await Api.login(email, PASSWORD, 1)
    expect((await u.get('/customers')).status()).toBe(403)
    expect((await u.post('/mfa/challenge', { code: '123456' })).status()).toBe(422)
    const code = totp(secret, 1) // next window: the confirm step consumed the current one (replay protection)
    await u.ok(await u.post('/mfa/challenge', { code }))
    expect((await u.get('/customers')).status()).toBe(200)
    const other = await Api.login(email, PASSWORD, 1)
    expect((await other.post('/mfa/challenge', { code })).status(), 'TOTP replay must be rejected').toBe(422)
  })

  test('KNOWN GAP: SPA has no MFA challenge screen, so an enrolled user cannot use the web UI', async ({ page }) => {
    await page.goto('/login')
    await page.locator('input[name="email"]').fill(email)
    await page.locator('input[name="password"]').fill(PASSWORD)
    const apiErrors: number[] = []
    page.on('response', (r) => { if (r.url().includes('/api/v1/') && r.status() === 403) apiErrors.push(r.status()) })
    await page.locator('button[type="submit"]').click()
    await page.waitForTimeout(4000)
    const hasOtpField = await page.locator('input[name*="otp" i], input[placeholder*="code" i]').count()
    // Documenting current behaviour: either a 403 mfa_required storm or a stuck login page; no OTP input exists.
    expect(hasOtpField).toBe(0)
    test.info().annotations.push({ type: 'bug', description: `web login of an MFA-enrolled user: ${apiErrors.length} x 403 mfa_required, no OTP field in SPA (url=${page.url()})` })
  })
})
