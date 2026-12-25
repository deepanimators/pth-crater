import { test, expect } from '@playwright/test'
import { Api, USER_A, PASSWORD, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, docPayload } from '../helpers/data'

let a: Api
let limited: Api
const email = `${uniq('viewer')}@example.test`
const roleName = uniq('Viewer')

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  const abilities = [
    { ability: 'view-customer', model: 'Crater\\Models\\Customer' },
    { ability: 'view-custom-field', model: 'Crater\\Models\\CustomField' },
    { ability: 'dashboard', model: null },
  ]
  await a.ok(await a.post('/roles', { name: roleName, abilities }))
  await a.ok(await a.post('/users', { name: 'Limited Viewer', email, password: PASSWORD, companies: [{ id: 1, role: roleName }] }))
  limited = await Api.login(email, PASSWORD, 1)
})

test.describe('Roles and permissions', () => {
  test('role with only view-customer: can list customers, cannot create/edit/delete', async () => {
    await createCustomer(a)
    expect((await limited.get('/customers')).status()).toBe(200)
    expect((await limited.post('/customers', { name: 'nope', email: uniq('n') + '@example.test' })).status()).toBe(403)
    const c = await createCustomer(a)
    expect((await limited.put(`/customers/${c.id}`, { name: 'x', email: c.email })).status()).toBe(403)
    expect((await limited.post('/customers/delete', { ids: [c.id] })).status()).toBe(403)
  })

  test('no access to invoices, items, expenses, users, roles, backups for that role', async () => {
    for (const url of ['/invoices', '/items', '/expenses', '/users', '/roles', '/backups']) {
      const r = await limited.get(url)
      expect([401, 403], `${url} -> ${r.status()}`).toContain(r.status())
    }
  })

  test('limited user cannot create users/roles/companies (privilege escalation)', async () => {
    const evilEmail = uniq('e') + '@example.test'
    const mk = await limited.post('/users', { name: 'Evil', email: evilEmail, password: PASSWORD, companies: [{ id: 1, role: 'super admin' }] })
    expect([403, 422]).toContain(mk.status())
    const users = (await a.ok(await a.get('/users', { limit: 100, search: evilEmail }))).data
    expect(users.find((u: any) => u.email === evilEmail), 'escalation user must not exist').toBeUndefined()
    const rn = uniq('r')
    expect([403, 422]).toContain((await limited.post('/roles', { name: rn, abilities: [{ ability: 'view-customer', model: 'Crater\\Models\\Customer' }] })).status())
    expect((await (await a.get('/roles')).json()).data.find((r: any) => r.name === rn)).toBeUndefined()
    const cr = await limited.post('/companies', { name: 'x', address: { country_id: 101 } })
    expect([403, 422]).toContain(cr.status())
  })

  test('UI: limited user sees Customers but no Invoices/Items/Settings in the sidebar', async ({ page }) => {
    await login(page, email)
    const nav = page.locator('body')
    await expect(nav).toContainText('Customers')
    await expect(page.getByRole('link', { name: 'Invoices', exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Items', exact: true })).toHaveCount(0)
    await page.goto('/admin/invoices')
    await expect(page).not.toHaveURL(/\/admin\/invoices$/)
  })

  test('owner can edit the role and the change takes effect; abilities list is exposed', async () => {
    const roles = (await a.ok(await a.get('/roles'))).data
    const role = roles.find((r: any) => r.name === roleName)
    await a.ok(await a.put(`/roles/${role.id}`, { name: roleName, abilities: [
      { ability: 'view-customer', model: 'Crater\\Models\\Customer' },
      { ability: 'view-custom-field', model: 'Crater\\Models\\CustomField' },
      { ability: 'view-invoice', model: 'Crater\\Models\\Invoice' },
      { ability: 'dashboard', model: null }] }))
    const fresh = await Api.login(email, PASSWORD, 1)
    expect((await fresh.get('/invoices')).status()).toBe(200)
    const c = await createCustomer(a)
    expect((await fresh.post('/invoices', { ...docPayload(c.id), invoice_date: '2026-12-25', due_date: '2027-01-10', invoice_number: 'INV-NOPE-' + uniq() })).status()).toBe(403)
  })

  test('users cannot access a company they are not a member of via header', async () => {
    const other = limited.as(2)
    const r = await other.get('/customers')
    expect([401, 403, 404]).toContain(r.status())
  })
})
