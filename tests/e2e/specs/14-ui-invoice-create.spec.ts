import { test, expect } from '@playwright/test'
import { Api, USER_A, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer, createItem } from '../helpers/data'

// Full browser journey: pick a customer, add an item line, save, land on the invoice view page.
test.describe('UI invoice creation journey', () => {
  let a: Api
  test.beforeAll(async () => { a = await Api.login(USER_A.email, USER_A.password, 1) })

  for (const type of ['INVOICE', 'BILL_OF_SUPPLY'] as const) {
    test(`create a ${type} invoice from the form: number prefix and tax behaviour`, async ({ page }) => {
      const cust = await createCustomer(a, { name: `Ui${type === 'INVOICE' ? 'Inv' : 'Bos'}-${uniq()}`, document_type: type })
      const item = await createItem(a, 50000, uniq('UiLine'))
      await login(page, USER_A.email)
      await page.goto('/admin/invoices/create')
      await page.getByRole('button', { name: /New Customer/i }).first().click()
      await page.getByPlaceholder(/Search/i).last().fill(cust.name)
      await page.getByText(cust.name, { exact: false }).first().click()
      // item row: type the item name into the item autocomplete and choose it
      await page.locator('span[class*="bg-multiselect-caret"]').first().click()
      await page.keyboard.type(item.name)
      await page.getByText(item.name, { exact: false }).first().click()
      await expect(page.locator('body')).toContainText('500.00') // the line is priced before Save is pressed
      const created = page.waitForResponse((r) => r.url().includes('/api/v1/invoices') && r.request().method() === 'POST')
      await page.getByRole('button', { name: /Save Invoice/i }).click()
      const resp = await created
      expect(resp.status(), await resp.text()).toBeLessThan(300)
      const inv = (await resp.json()).data
      expect(inv.invoice_number.startsWith(type === 'INVOICE' ? 'INV-' : 'BOS-')).toBe(true)
      expect(inv.sub_total).toBe(50000)
      if (type === 'BILL_OF_SUPPLY') expect(inv.tax).toBe(0)
      await expect(page).toHaveURL(/\/admin\/invoices\/\d+\/view/, { timeout: 20_000 })
    })
  }
})
