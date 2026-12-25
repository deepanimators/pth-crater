import { test, expect } from '@playwright/test'
import { createDecipheriv, hkdfSync } from 'crypto'
import { execFileSync } from 'child_process'
import * as fs from 'fs'
import * as os from 'os'
import * as path from 'path'
import { Api, USER_A, USER_B, uniq } from '../helpers/api'
import { login } from '../helpers/ui'
import { createCustomer } from '../helpers/data'

let a: Api, b: Api

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
})

test.describe('Audit log', () => {
  test('creating a customer writes an audit row with actor, event and new values', async () => {
    const c = await createCustomer(a, { name: 'AuditMe ' + uniq() })
    const rows = (await a.ok(await a.get('/audit-logs', { limit: 50 }))).data
    const row = rows.find((r: any) => r.auditable_type === 'Customer' && String(r.auditable_id) === String(c.id))
    expect(row, 'audit row for customer create').toBeTruthy()
    expect(row.event).toBe('created')
    expect(row.user_name).toBe('Alice Owner')
    expect(row.company_id).toBe(1)
    expect(JSON.stringify(row.new_values)).toContain('AuditMe')
  })

  test('hash chain verifies; export works; log is append-only (no update/delete route)', async () => {
    const v = await a.ok(await a.get('/audit-logs/verify'))
    expect(v.verified).toBe(true)
    expect(v.first_break).toBeNull()
    expect((await a.get('/audit-logs/export')).status()).toBe(200)
    const rows = (await a.ok(await a.get('/audit-logs', { limit: 1 }))).data
    for (const m of ['put', 'delete'] as const) {
      const r = await (m === 'put' ? a.put(`/audit-logs/${rows[0].id}`, { event: 'x' }) : a.del(`/audit-logs/${rows[0].id}`))
      expect([404, 405], `${m} on audit-logs`).toContain(r.status())
    }
  })

  test('audit log only shows own-company rows (B cannot read A rows)', async () => {
    const rows = (await b.ok(await b.get('/audit-logs', { limit: 100 }))).data
    expect(rows.every((r: any) => r.company_id === 2)).toBe(true)
    const aRow = (await a.ok(await a.get('/audit-logs', { limit: 1 }))).data[0]
    expect([403, 404]).toContain((await b.get(`/audit-logs/${aRow.id}`)).status())
  })

  test('UI: audit log page lists events', async ({ page }) => {
    await login(page, USER_A.email)
    await page.goto('/admin/audit-log')
    await expect(page.locator('body')).toContainText(/Audit/i)
    await expect(page.locator('body')).toContainText(/Customer|created|Invoice/i)
  })

  test('non-owner role cannot read the audit log', async () => {
    const roleName = uniq('NoAudit')
    await a.ok(await a.post('/roles', { name: roleName, abilities: [{ ability: 'view-customer', model: 'Crater\\Models\\Customer' }] }))
    const email = `${uniq('na')}@example.test`
    await a.ok(await a.post('/users', { name: 'No Audit', email, password: 'E2e-Passw0rd!x', companies: [{ id: 1, role: roleName }] }))
    const u = await Api.login(email, 'E2e-Passw0rd!x', 1)
    expect([401, 403]).toContain((await u.get('/audit-logs')).status())
  })
})

function appKey(): Buffer {
  const env = fs.readFileSync(path.join(__dirname, '../setup/env.sh'), 'utf8')
  const m = env.match(/APP_KEY="base64:([^"]+)"/)
  if (!m) throw new Error('APP_KEY not found in setup/env.sh')
  return Buffer.from(m[1], 'base64')
}
function decryptBackup(blob: Buffer): Buffer {
  expect(blob.slice(0, 5).toString()).toBe('CRBK1')
  const key = Buffer.from(hkdfSync('sha256', appKey(), Buffer.alloc(0), 'crater-backup-v1', 32))
  const d = createDecipheriv('aes-256-gcm', key, blob.slice(5, 17))
  d.setAuthTag(blob.slice(17, 33))
  return Buffer.concat([d.update(blob.slice(33)), d.final()])
}

test.describe('Backup page', () => {
  test('owner creates an AES-GCM encrypted backup; file is not plaintext and is listed', async () => {
    const r = await a.ok(await a.post('/backups'))
    expect(r.success).toBe(true)
    const list = await a.ok(await a.get('/backups'))
    expect(list.backups.map((x: any) => x.path)).toContain(r.path)
    const dl = await a.ctx.get('/api/v1/download-backup', { params: { path: r.path }, headers: await a.headers() })
    expect(dl.status()).toBe(200)
    const blob = await dl.body()
    expect(blob.slice(0, 5).toString()).toBe('CRBK1')
    expect(blob.includes('Alpha Traders')).toBe(false)
    await a.del(`/backups/${encodeURIComponent(r.path)}`)
  })

  test('tenant owners that are not platform admins cannot create/list/download backups (whole-DB export)', async () => {
    // Backups are a whole-database logical export. Only PLATFORM_ADMIN_EMAILS may use them (env.sh makes user A one).
    for (const r of [await b.get('/backups'), await b.post('/backups')]) expect(r.status(), 'company-2 owner').toBe(403)
    const mine = await a.ok(await a.post('/backups'))
    const dl = await b.ctx.get('/api/v1/download-backup', { params: { path: mine.path }, headers: await b.headers() })
    expect(dl.status(), 'tenant owner must not download a backup file').toBe(403)
    const spoof = b.as(1) // B is not a member of company 1
    for (const r of [await spoof.get('/backups'), await spoof.post('/backups')]) expect([401, 403, 404]).toContain(r.status())
    await a.del(`/backups/${encodeURIComponent(mine.path)}`)
  })

  test('a backup made by the platform admin is whole-database (documented behaviour): contains other tenants, so it must stay platform-only', async () => {
    const marker = 'TenantMarker-' + uniq()
    await createCustomer(b, { name: marker })
    const made = await a.ok(await a.post('/backups'))
    const dl = await a.ctx.get('/api/v1/download-backup', { params: { path: made.path }, headers: await a.headers() })
    const plain = decryptBackup(await dl.body())
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-bk-'))
    fs.writeFileSync(path.join(dir, 'b.tgz'), plain)
    execFileSync('tar', ['-xzf', path.join(dir, 'b.tgz'), '-C', dir])
    const files = execFileSync('find', [dir, '-type', 'f']).toString().split('\n').filter(Boolean)
    const has = files.some((f) => fs.readFileSync(f).includes(marker))
    await a.del(`/backups/${encodeURIComponent(made.path)}`)
    fs.rmSync(dir, { recursive: true, force: true })
    expect(has, 'platform backup includes every tenant (design); access control is what protects it').toBe(true)
  })

  test('UI: backup settings page renders for owner', async ({ page }) => {
    await login(page, USER_A.email)
    await page.goto('/admin/settings/backup')
    await expect(page.locator('body')).toContainText(/Backup/i)
  })
})

test.describe('AI assistant panel', () => {
  test.skip('AI assistant panel answers a prompt (provider stubbed)', async () => {
    // SKIPPED (not built): Modules/AiAssistant ships only module.json (no providers/routes) and the SPA has no assistant/copilot
    // component or API route (grep resources/scripts, routes/*.php). There is nothing to drive in a browser and no provider
    // client to stub. Re-enable by stubbing the provider via page.route('**/api/v1/ai/**') once the panel exists.
  })

  test('module manifest advertises the ability but no HTTP surface exists yet', async () => {
    const r = await a.get('/ai/chat')
    expect([404, 405]).toContain(r.status())
  })
})
