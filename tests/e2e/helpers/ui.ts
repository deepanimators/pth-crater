import { Page, expect } from '@playwright/test'
import { BASE, PASSWORD } from './api'

/** Log in through the real login form and wait for the dashboard. Optionally pick the company via localStorage first. */
export async function login(page: Page, email: string, password = PASSWORD) {
  await page.goto('/login')
  await page.locator('input[name="email"]').fill(email)
  await page.locator('input[name="password"]').fill(password)
  await page.locator('button[type="submit"]').click()
  await page.waitForURL(/\/admin\/dashboard/, { timeout: 30_000 })
}

/** vue-multiselect inside the field whose label contains `label`: open it and pick the option. */
export async function pick(page: Page, label: string, option: string) {
  const field = page.locator(`xpath=//label[contains(normalize-space(.),'${label}')]/following-sibling::div[1]`).first()
  await field.locator('[tabindex="0"]').first().click()
  await field.locator('li', { hasText: option }).first().click()
}

export async function mobileLogin(page: Page, email: string) { await login(page, email) }

/** Collect uncaught page errors so specs can assert the SPA did not crash. */
export function trackErrors(page: Page) {
  const errors: string[] = []
  page.on('pageerror', (e) => errors.push(e.message))
  return errors
}

export const adminUrl = (p: string) => BASE + '/admin/' + p.replace(/^\//, '')
export { expect }
