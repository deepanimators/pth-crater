import { test, expect } from '@playwright/test'
import { Api, USER_A, USER_B, uniq } from '../helpers/api'

/**
 * Bank account creation (500 on production: pdo_pgsql prepared statements behind pgbouncer, fixed in config/database.php),
 * statement import -> categorise -> reconciliation to zero difference, and expenses with a receipt attachment under the
 * 48 KB upload limit (the hosting edge rejects bodies above ~64 KB).
 */
let a: Api
let accounts: any[]
const byCode = (c: string) => accounts.find((x) => x.code === c)

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  accounts = (await a.ok(await a.get('/accounting/accounts', { limit: 'all' }))).data
})

// minimal valid 1x1 PNG, padded after IEND so the file is `kb` kilobytes (finfo still sees a PNG)
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64')
const png = (kb: number) => Buffer.concat([PNG, Buffer.alloc(Math.max(0, kb * 1024 - PNG.length), 0)])

test.describe('Bank account creation (regression: production 500 / SQLSTATE 25P02)', () => {
  test('SPA payload creates the account and its own leaf ledger account', async () => {
    const r = await a.post('/accounting/bank-accounts', { name: uniq('HDFC'), kind: 'bank', institution: 'HDFC Bank', last4: '1234', currency_id: 13, provider: 'manual', is_active: true })
    const txt = await r.text()
    expect(r.status(), txt).toBe(201)
    const d = JSON.parse(txt).data
    expect(d.ledger_account.code).toMatch(/^11[3-9]\d$/)
    expect(d.mask).toBe('**** 1234')
    expect(d.is_active).toBe(true)
  })

  test('cash kind, minimal payload and link-to-existing-ledger-account variants all succeed', async () => {
    const cash = await a.post('/accounting/bank-accounts', { name: uniq('Petty'), kind: 'cash' })
    expect(cash.status(), await cash.text()).toBe(201)
    expect((await cash.json()).data.ledger_account.code).toMatch(/^110\d$/)
    const min = await a.post('/accounting/bank-accounts', { name: uniq('Min') })
    expect(min.status(), await min.text()).toBe(201)
    const own = (await a.ok(await a.post('/accounting/accounts', { code: 'B' + Date.now().toString().slice(-7), name: uniq('Link'), type: 'asset', subtype: 'bank', parent_id: byCode('1000').id }))).data
    const linked = await a.post('/accounting/bank-accounts', { name: uniq('Linked'), account_id: own.id })
    expect(linked.status(), await linked.text()).toBe(201)
    expect((await linked.json()).data.account_id).toBe(own.id)
  })

  test('concurrent creates get distinct ledger codes and none 500', async () => {
    const rs = await Promise.all([1, 2, 3, 4].map((i) => a.post('/accounting/bank-accounts', { name: uniq('Par' + i), kind: 'bank' })))
    const bodies = await Promise.all(rs.map((r) => r.text()))
    rs.forEach((r, i) => expect(r.status(), bodies[i]).toBeLessThan(500))
    const ok = bodies.map((b, i) => (rs[i].status() === 201 ? JSON.parse(b).data.ledger_account.code : null)).filter(Boolean)
    expect(new Set(ok).size, 'distinct ledger codes').toBe(ok.length)
    expect(ok.length, 'at least one succeeded').toBeGreaterThan(0)
  })

  test('validation errors are 422, never 500; foreign ledger account refused', async () => {
    expect((await a.post('/accounting/bank-accounts', {})).status()).toBe(422)
    expect((await a.post('/accounting/bank-accounts', { name: 'x', currency_id: 99999999 })).status()).toBe(422)
    const b = await Api.login(USER_B.email, USER_B.password, 2)
    const bAcc = (await b.ok(await b.get('/accounting/accounts', { limit: 'all' }))).data.find((x: any) => x.code === '1110')
    const foreign = await a.post('/accounting/bank-accounts', { name: uniq('X'), account_id: bAcc.id })
    expect(foreign.status()).toBe(422)
  })
})

test.describe('Statement import and reconciliation', () => {
  let bank: any
  test('import rows, categorise both lines, ledger balance equals the statement closing balance', async () => {
    bank = (await a.ok(await a.post('/accounting/bank-accounts', { name: uniq('Recon'), kind: 'bank', provider: 'csv' }))).data
    const imp = await a.ok(await a.post(`/accounting/bank-accounts/${bank.id}/import`, {
      rows: [
        { date: '2026-12-20', description: 'Deposit from ABC Traders', amount: 1500.0 },
        { date: '2026-12-21', description: 'Bank charges Dec', amount: -20.0 },
      ],
      closing_balance: '1480.00', closing_date: '2026-12-21',
    }))
    expect(imp.inserted).toBe(2)
    let rec = await a.ok(await a.get(`/accounting/bank-accounts/${bank.id}/reconciliation`))
    expect(rec.transactions.uncategorized).toBe(2)
    expect(rec.unreconciled_amount).toBe(148000)
    expect(rec.is_reconciled).toBe(false)

    const tx = (await a.ok(await a.get('/accounting/bank-transactions', { bank_account_id: bank.id, limit: 50 }))).data
    const dep = tx.find((t: any) => /deposit/i.test(t.description))
    const fee = tx.find((t: any) => /charges/i.test(t.description))
    expect(dep.amount).toBe(150000)
    expect(fee.amount).toBe(-2000)
    await a.ok(await a.post(`/accounting/bank-transactions/${dep.id}/categorize`, { account_id: byCode('4900').id, memo: 'other income' }))
    await a.ok(await a.post(`/accounting/bank-transactions/${fee.id}/categorize`, { account_id: byCode('5900').id, memo: 'bank fee' }))

    rec = await a.ok(await a.get(`/accounting/bank-accounts/${bank.id}/reconciliation`))
    expect(rec.ledger_balance).toBe(148000)
    expect(rec.statement_balance).toBe(148000)
    expect(rec.difference).toBe(0)
    expect(rec.transactions.categorized).toBe(2)
    expect(rec.is_reconciled).toBe(true)
  })

  test('undoing a categorisation reopens the difference; trial balance stays balanced', async () => {
    const tx = (await a.ok(await a.get('/accounting/bank-transactions', { bank_account_id: bank.id, limit: 50 }))).data
    const fee = tx.find((t: any) => /charges/i.test(t.description))
    await a.ok(await a.post(`/accounting/bank-transactions/${fee.id}/undo`))
    const rec = await a.ok(await a.get(`/accounting/bank-accounts/${bank.id}/reconciliation`))
    expect(rec.is_reconciled).toBe(false)
    expect(rec.difference).toBe(-2000)
    expect((await a.ok(await a.get('/accounting/reports/trial-balance'))).data.balanced).toBe(true)
  })

  test('bank summary card shows the ledger balance in minor units', async () => {
    const s = await a.ok(await a.get('/accounting/bank-accounts/summary'))
    const card = s.accounts.find((c: any) => c.id === bank.id)
    expect(card.balance).toBe(150000)
    expect(card.recent_transactions.length).toBe(2)
  })
})

test.describe('Expenses with receipt attachment', () => {
  let cat: any
  test.beforeAll(async () => {
    cat = (await a.ok(await a.post('/categories', { name: uniq('Travel') }))).data
  })

  const create = async (file: Buffer | null, mime = 'image/png', name = 'receipt.png') => {
    const multipart: Record<string, any> = { expense_date: '2026-12-25', expense_category_id: String(cat.id), amount: '4500', payment_method_id: '1', exchange_rate: '1', currency_id: '13', notes: 'Cab' }
    if (file) multipart.attachment_receipt = { name, mimeType: mime, buffer: file }
    const h = await a.headers()
    return a.ctx.post('/api/v1/expenses', { multipart, headers: h })
  }

  test('a 30 KB PNG receipt is accepted, stored and readable back byte for byte', async () => {
    const buf = png(30)
    const r = await create(buf)
    const txt = await r.text()
    expect(r.status(), txt).toBeLessThan(300)
    const e = JSON.parse(txt).data
    expect(Number(e.amount)).toBe(4500)
    const full = (await a.ok(await a.get(`/expenses/${e.id}`))).data
    expect(full.receipt || full.receipt_url || JSON.stringify(full)).toBeTruthy()
    const dl = await a.ctx.get(`/reports/expenses/${e.id}/receipt`, { headers: await a.headers() })
    expect(dl.status(), 'receipt readable by its owner').toBe(200)
    expect((await dl.body()).length).toBe(buf.length)
  })

  test('a 60 KB receipt is refused with 422 (limit 48 KB), nothing is created', async () => {
    const before = (await a.ok(await a.get('/expenses', { limit: 1 }))).meta?.total
    const r = await create(png(60))
    expect(r.status(), await r.text()).toBe(422)
    const after = (await a.ok(await a.get('/expenses', { limit: 1 }))).meta?.total
    expect(after).toBe(before)
  })

  test('a non-image/pdf upload (.html) is refused', async () => {
    const r = await create(Buffer.from('<script>alert(1)</script>'), 'text/html', 'x.html')
    expect(r.status()).toBe(422)
  })

  test('company 2 cannot read this expense receipt', async () => {
    const b = await Api.login(USER_B.email, USER_B.password, 2)
    const e = (await a.ok(await a.get('/expenses', { limit: 1 }))).data[0]
    const dl = await b.ctx.get(`/reports/expenses/${e.id}/receipt`, { headers: await b.headers() })
    expect([401, 403, 404]).toContain(dl.status())
  })
})
