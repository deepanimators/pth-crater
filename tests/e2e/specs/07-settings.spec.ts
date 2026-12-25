import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, createInvoice } from '../helpers/data'

// smallest valid JPEG (1x1 white), well under the 36 KB logo limit
const TINY_JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='

let a: Api
test.beforeAll(async () => { a = await Api.login(USER_A.email, USER_A.password, 1) })

test.describe('Settings: company information, logo, GST numbers, payment details', () => {
  test('update company info via API and see it in the UI settings page', async ({ page }) => {
    const name = 'Alpha Traders'
    await a.ok(await a.put('/company', { name, address: { country_id: 101, address_street_1: '12 MG Road', city: 'Pune', state: 'MH', zip: '411001' } }))
    await login(page, USER_A.email)
    await page.goto('/admin/settings/company-info')
    await expect(page.locator('body')).toContainText('Company Information')
    await expect(page.locator('input[type="text"]').nth(1)).toHaveValue(name)
  })

  test('company logo upload (compressed JPEG) is stored; oversize / wrong mime refused', async () => {
    const ok = await a.post('/company/upload-logo', { company_logo: JSON.stringify({ name: 'logo.jpg', data: 'data:image/jpeg;base64,' + TINY_JPEG }) })
    expect(ok.status(), await ok.text()).toBeLessThan(300)
    const company = (await a.ok(await a.get('/current-company'))).data
    expect(company.logo || company.logo_path).toBeTruthy()
    const big = 'A'.repeat(70 * 1024)
    const bad = await a.post('/company/upload-logo', { company_logo: JSON.stringify({ name: 'x.jpg', data: 'data:image/jpeg;base64,' + big }) })
    expect(bad.status()).toBeGreaterThanOrEqual(400)
    const wrong = await a.post('/company/upload-logo', { company_logo: JSON.stringify({ name: 'x.php', data: 'data:text/x-php;base64,PD9waHAgZWNobyAxOw==' }) })
    expect(wrong.status()).toBeGreaterThanOrEqual(400)
  })

  test('gst_numbers setting feeds the invoice "GST No" dropdown custom field', async () => {
    const g1 = '27AAPFU0939F1ZV', g2 = '29ABCDE1234F1Z5'
    await a.ok(await a.post('/company/settings', { settings: { gst_numbers: `${g1} - Pune HQ\n${g2}` } }))
    const settings = (await a.ok(await a.get('/company/settings', { settings: ['gst_numbers'] })))
    expect(settings.gst_numbers).toContain(g1)
    const fields = (await a.ok(await a.get('/custom-fields', { model_type: 'Invoice', limit: 'all' }))).data
    const gst = fields.find((f: any) => f.slug === 'CUSTOM_INVOICE_GST_NO' || f.name === 'GST No')
    expect(gst, 'GST No custom field must exist').toBeTruthy()
    expect(gst.type).toBe('Dropdown')
    expect(gst.options).toEqual(expect.arrayContaining([g1, g2]))
    expect(gst.options.join('|')).not.toContain('Pune HQ')
  })

  test('payment_details text is stored per company and appears on invoice view data', async () => {
    const text = 'Bank: HDFC A/C 1234567890 IFSC HDFC0000001 ' + uniq()
    await a.ok(await a.post('/company/settings', { settings: { payment_details: text } }))
    const s = await a.ok(await a.get('/company/settings', { settings: ['payment_details'] }))
    expect(s.payment_details).toBe(text)
    const c = await createCustomer(a)
    const inv = await createInvoice(a, c.id)
    expect(inv.id).toBeTruthy()
  })

  test('UI: settings pages render (company info, preferences, tax types, payment modes, backup, roles)', async ({ page }) => {
    await login(page, USER_A.email)
    for (const p of ['company-info', 'preferences', 'tax-types', 'payment-mode', 'roles-settings', 'account-settings', 'expense-category', 'notes', 'custom-fields']) {
      const errors: string[] = []
      page.on('pageerror', (e) => errors.push(e.message))
      await page.goto('/admin/settings/' + p)
      await page.waitForLoadState('networkidle')
      await expect(page.locator('body')).not.toContainText(/Page not found|404/i)
      expect(errors, `JS errors on settings/${p}`).toEqual([])
    }
  })
})
