import { APIRequestContext, Browser, BrowserContext, Page, expect, request } from '@playwright/test'

export const PASSWORD = 'E2e-Passw0rd!x'
export const USER_A = { email: 'e2e-a@example.test', password: PASSWORD, companyId: 1, slug: 'alpha-traders' }
export const USER_B = { email: 'e2e-b@example.test', password: PASSWORD, companyId: 2, slug: 'beta-works' }
export const BASE = process.env.E2E_BASE_URL || 'http://127.0.0.1:8765'

export const uniq = (p = 'e2e') => `${p}-${Date.now().toString(36)}${Math.floor(Math.random() * 1e4)}`

/** Cookie-session API client mirroring the SPA (sanctum csrf cookie + `company` header). */
export class Api {
  constructor(public ctx: APIRequestContext, public companyId: number) {}

  static async login(email: string, password: string, companyId: number): Promise<Api> {
    const ctx = await request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json', Referer: BASE + '/', Connection: 'close' /* php -S drops keep-alive sockets: avoids sporadic ECONNRESET */ } })
    await ctx.get('/sanctum/csrf-cookie')
    const api = new Api(ctx, companyId)
    const r = await ctx.post('/login', { data: { username: email, email, password }, headers: await api.xsrf() })
    if (!r.ok()) throw new Error(`login failed ${r.status()} ${await r.text()}`)
    return api
  }

  async xsrf() {
    const st = await this.ctx.storageState()
    const c = st.cookies.find((c) => c.name === 'XSRF-TOKEN')
    return c ? { 'X-XSRF-TOKEN': decodeURIComponent(c.value) } : {}
  }
  async headers() {
    return { ...(await this.xsrf()), company: String(this.companyId), Accept: 'application/json' }
  }
  as(companyId: number) { return new Api(this.ctx, companyId) }

  async get(url: string, params?: Record<string, any>) {
    return this.ctx.get('/api/v1' + url, { params, headers: await this.headers() })
  }
  async post(url: string, data: any = {}) {
    return this.ctx.post('/api/v1' + url, { data, headers: await this.headers() })
  }
  async put(url: string, data: any = {}) {
    return this.ctx.put('/api/v1' + url, { data, headers: await this.headers() })
  }
  async del(url: string) {
    return this.ctx.delete('/api/v1' + url, { headers: await this.headers() })
  }
  /** assert 2xx and return parsed JSON */
  async ok(r: Awaited<ReturnType<Api['get']>>) {
    const body = await r.text()
    expect(r.status(), `${r.url()} -> ${body.slice(0, 400)}`).toBeLessThan(300)
    return body ? JSON.parse(body) : {}
  }
}

/** UI login. */
export async function uiLogin(page: Page, email: string, password: string, companyId = 1) {
  await page.goto('/login')
  await page.locator('input[name="email"]').fill(email)
  await page.locator('input[name="password"]').fill(password)
  await page.locator('button[type="submit"]').click()
}

/** Browser context already logged in (cookies copied from an Api session) with company preselected. */
export async function authedContext(browser: Browser, email: string, password: string, companyId: number): Promise<BrowserContext> {
  const ctx = await browser.newContext({ baseURL: BASE })
  const page = await ctx.newPage()
  await uiLogin(page, email, password, companyId)
  await page.waitForURL(/\/admin\//, { timeout: 30_000 })
  await page.close()
  return ctx
}
