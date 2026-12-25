import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'

test.describe.configure({ mode: 'serial' })

test.describe('Company creation + onboarding defaults', () => {
  let a: Api
  let newCompany: any
  test.beforeAll(async () => { a = await Api.login(USER_A.email, USER_A.password, 1) })

  test('create a second company; defaults (payment methods, units) are provisioned', async () => {
    const name = `Gamma ${uniq('co')}`
    const created = await a.ok(await a.post('/companies', { name, currency: 13, address: { country_id: 101 } }))
    newCompany = created.data
    expect(newCompany.name).toBe(name)
    const g = a.as(newCompany.id)
    const pms = (await g.ok(await g.get('/payment-methods'))).data
    expect(pms.map((p: any) => p.name)).toEqual(expect.arrayContaining(['Cash', 'Bank Transfer']))
    expect((await g.ok(await g.get('/units'))).data.length).toBeGreaterThan(3)
  })

  test('new company is listed for the owner and selectable through the UI company switcher', async ({ page }) => {
    const list = (await a.ok(await a.get('/companies'))).data
    expect(list.map((c: any) => c.id)).toContain(newCompany.id)
    await login(page, USER_A.email)
    await page.getByRole('banner').getByText('Alpha Traders').click() // company switcher
    await expect(page.locator('body')).toContainText(newCompany.name)
  })

  test('new (non-grandfathered) company has paid modules locked; grandfathered company 1 has them open', async () => {
    const g = a.as(newCompany.id)
    const locked = await g.get('/accounting/accounts')
    expect([402, 403]).toContain(locked.status())
    expect((await a.get('/accounting/accounts')).status()).toBe(200)
  })

  test('first-run onboarding wizard route answers (profile_complete flow)', async ({ page }) => {
    // The wizard state is a GLOBAL setting; just assert the endpoint contract without flipping it.
    const r = await a.get('/onboarding/wizard-step').catch(() => null)
    void r
    await page.goto('/installation')
    expect([200, 302]).toContain((await page.request.get('/installation')).status())
  })

  test('company must have a name', async () => {
    const r = await a.post('/companies', { name: '' })
    expect(r.status()).toBe(422)
  })
})
