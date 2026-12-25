import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login, pick } from '../helpers/ui'
import { createCustomer, createTax } from '../helpers/data'

test.describe.configure({ mode: 'serial' })

test.describe('Customers (UI + API)', () => {
  let a: Api
  test.beforeAll(async () => { a = await Api.login(USER_A.email, USER_A.password, 1) })

  test('UI: create an INVOICE customer through the form', async ({ page }) => {
    const name = uniq('UiCust')
    await login(page, USER_A.email)
    await page.goto('/admin/customers/create')
    await page.locator('input[name="name"]').first().fill(name)
    await page.locator('input[name="email"]').fill(`${name}@example.test`)
    await page.getByRole('button', { name: /Save Customer/i }).click()
    await expect(page).toHaveURL(/\/admin\/customers\/\d+\/view/, { timeout: 20_000 })
    const list = (await a.ok(await a.get('/customers', { search: name }))).data
    expect(list).toHaveLength(1)
    expect(list[0].document_type).toBe('INVOICE')
  })

  test('UI: create a BILL_OF_SUPPLY customer by choosing Document type', async ({ page }) => {
    const name = uniq('UiBos')
    await login(page, USER_A.email)
    await page.goto('/admin/customers/create')
    await page.locator('input[name="name"]').first().fill(name)
    await pick(page, 'Document type', 'Bill of Supply')
    await page.getByRole('button', { name: /Save Customer/i }).click()
    await expect(page).toHaveURL(/\/admin\/customers\/\d+\/view/, { timeout: 20_000 })
    const list = (await a.ok(await a.get('/customers', { search: name }))).data
    expect(list[0].document_type).toBe('BILL_OF_SUPPLY')
  })

  test('list page shows the customer; search is case-insensitive', async ({ page }) => {
    const c = await createCustomer(a, { name: 'CaseSensitiveCheck Zed' })
    const lower = (await a.ok(await a.get('/customers', { search: 'casesensitivecheck zed' }))).data
    const upper = (await a.ok(await a.get('/customers', { search: 'CASESENSITIVECHECK' }))).data
    expect(lower.map((x: any) => x.id)).toContain(c.id)
    expect(upper.map((x: any) => x.id)).toContain(c.id)
    await login(page, USER_A.email)
    await page.goto('/admin/customers')
    await expect(page.locator('body')).toContainText('CaseSensitiveCheck Zed')
  })

  test('edit customer, document type switch persists; duplicate email rejected; delete works', async () => {
    const c = await createCustomer(a)
    const upd = await a.ok(await a.put(`/customers/${c.id}`, { name: c.name + ' v2', email: c.email, document_type: 'BILL_OF_SUPPLY' }))
    expect(upd.data.document_type).toBe('BILL_OF_SUPPLY')
    const dup = await a.post('/customers', { name: 'dup', email: c.email })
    expect(dup.status()).toBe(422)
    await a.ok(await a.post('/customers/delete', { ids: [c.id] }))
    expect((await a.get(`/customers/${c.id}`)).status()).toBe(404)
  })

  test('validation: name required, invalid document type rejected', async () => {
    expect((await a.post('/customers', { name: '' })).status()).toBe(422)
    expect((await a.post('/customers', { name: 'x', document_type: 'CHEQUE' })).status()).toBe(422)
  })
})

test.describe('Items and tax types', () => {
  let a: Api
  test.beforeAll(async () => { a = await Api.login(USER_A.email, USER_A.password, 1) })

  test('UI: create an item via the form and see it in the list', async ({ page }) => {
    const name = uniq('UiItem')
    await login(page, USER_A.email)
    await page.goto('/admin/items/create')
    await page.locator('input[type="text"]').nth(1).fill(name) // [0] is the global search box
    await page.locator('input[type="tel"]').first().fill('250') // price (money input)
    await page.getByRole('button', { name: /Save Item/i }).click()
    await expect(page).toHaveURL(/\/admin\/items(\?|$)/, { timeout: 20_000 })
    const items = (await a.ok(await a.get('/items', { search: name }))).data
    expect(items).toHaveLength(1)
    expect(items[0].price).toBe(25000) // minor units
  })

  test('tax type CRUD + unique name per company', async () => {
    const t = await createTax(a, 12, uniq('VAT'))
    expect(t.percent).toBe(12)
    expect((await a.post('/tax-types', { name: t.name, percent: 5 })).status()).toBe(422)
    const upd = await a.ok(await a.put(`/tax-types/${t.id}`, { name: t.name, percent: 15 }))
    expect(upd.data.percent).toBe(15)
  })

  test('item search is case-insensitive and price stays in minor units', async () => {
    const name = 'MixedCaseItem' + Date.now()
    await a.ok(await a.post('/items', { name, price: 12345 }))
    const res = (await a.ok(await a.get('/items', { search: name.toLowerCase() }))).data
    expect(res).toHaveLength(1)
    expect(res[0].price).toBe(12345)
  })
})
