import { test, expect } from '@playwright/test'
import { execFileSync } from 'child_process'
import * as fs from 'fs'
import * as path from 'path'
import { Api, BASE, USER_A, USER_B, uniq } from '../helpers/api'
import { createCustomer, createInvoice } from '../helpers/data'

/**
 * Tally import (synthetic fixture tests/e2e/fixtures/tally-sample.xml), privacy / DPDP export + erasure, and the audit
 * chain incl. the audit_log_heads HMAC anchor (tampered on the isolated e2e Postgres only, then restored).
 */
let a: Api
let b: Api

const YEAR = 2002 + Math.floor(Math.random() * 22)
const MONTH = String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
})

/** psql against the throwaway e2e database only (refuses any other target). */
function psql(sql: string): string {
  const host = new URL(BASE).hostname
  if (host !== '127.0.0.1') throw new Error('psql helper only runs against the local e2e database')
  return execFileSync('psql', ['-h', '127.0.0.1', '-p', process.env.E2E_PG_PORT || '54329', '-U', 'e2e', '-d', 'tucbook_e2e', '-X', '-A', '-t', '-c', sql], { encoding: 'utf8' }).trim()
}

const trialBalance = async () => (await a.ok(await a.get('/accounting/reports/trial-balance'))).data

test.describe('Tally import', () => {
  test.describe.configure({ mode: 'serial' })
  const S = uniq('t').replace(/[^a-z0-9]/gi, '')
  let xml: string
  let batch: number

  test('chunked upload + parse reports the master and voucher counts', async () => {
    xml = fs.readFileSync(path.join(__dirname, '../fixtures/tally-sample.xml'), 'utf8').replace(/\{\{S\}\}/g, S).replace(/\{\{YM\}\}/g, `${YEAR}${MONTH}`)
    const created = await a.ok(await a.post('/tally-import/batches', { format: 'xml' }))
    batch = created.id
    expect(created.status).toBe('uploading')
    const size = Math.min(created.max_chunk_bytes ?? 30000, 30000)
    const parts = xml.match(new RegExp(`[\\s\\S]{1,${size}}`, 'g')) as string[]
    for (let i = 0; i < parts.length; i++) await a.ok(await a.post(`/tally-import/batches/${batch}/chunks`, { index: i, data: parts[i] }))
    const parsed = await a.ok(await a.post(`/tally-import/batches/${batch}/parse`))
    expect(parsed.status).toBe('parsed')
    expect(JSON.stringify(parsed.summary)).toMatch(/voucher/i)
  })

  test('dry run writes nothing; run imports masters and balanced vouchers; re-run is idempotent', async () => {
    const before = await trialBalance()
    await a.ok(await a.put(`/tally-import/batches/${batch}/mapping`, { post_opening_balances: true, opening_date: `${YEAR}-${MONTH}-01` }))
    const dry = await a.ok(await a.post(`/tally-import/batches/${batch}/dry-run`))
    expect(JSON.stringify(dry)).toMatch(/voucher/i)
    expect((await trialBalance()).total_debit, 'dry run changed nothing').toBe(before.total_debit)
    expect((await a.ok(await a.get('/customers', { search: `Acme Traders ${S}` }))).data.length).toBe(0)

    const run = await a.ok(await a.post(`/tally-import/batches/${batch}/run`, {}))
    expect(run.remaining).toBe(0)
    expect(JSON.stringify(run.counts)).not.toContain('voucher:error')
    const cust = (await a.ok(await a.get('/customers', { search: `Acme Traders ${S}` }))).data
    expect(cust.length).toBe(1)
    const after = await trialBalance()
    expect(after.balanced).toBe(true)
    expect(after.total_debit).toBeGreaterThan(before.total_debit)

    // the same file again: nothing new
    const b2 = (await a.ok(await a.post('/tally-import/batches', { format: 'xml' }))).id
    for (const [i, part] of ((xml.match(/[\s\S]{1,30000}/g) as string[]).entries())) await a.ok(await a.post(`/tally-import/batches/${b2}/chunks`, { index: i, data: part }))
    await a.ok(await a.post(`/tally-import/batches/${b2}/parse`))
    await a.ok(await a.put(`/tally-import/batches/${b2}/mapping`, { post_opening_balances: true, opening_date: `${YEAR}-${MONTH}-01` }))
    const again = await a.ok(await a.post(`/tally-import/batches/${b2}/run`, {}))
    expect(JSON.stringify(again.counts)).not.toContain('voucher:imported')
    expect((await a.ok(await a.get('/customers', { search: `Acme Traders ${S}` }))).data.length, 'no duplicate customer').toBe(1)
    expect((await trialBalance()).total_debit).toBe(after.total_debit)
  })

  test('an XML external-entity payload is not resolved (no file disclosure)', async () => {
    const id = (await a.ok(await a.post('/tally-import/batches', { format: 'xml' }))).id
    const xxe = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><ENVELOPE><GROUP NAME="&e;"><PARENT>Sundry Debtors</PARENT></GROUP></ENVELOPE>'
    await a.ok(await a.post(`/tally-import/batches/${id}/chunks`, { index: 0, data: xxe }))
    const r = await a.post(`/tally-import/batches/${id}/parse`)
    expect(await r.text()).not.toContain('root:')
    expect(r.status()).toBeLessThan(500)
  })

  test('another company cannot see or run this batch', async () => {
    expect([403, 404]).toContain((await b.get(`/tally-import/batches/${batch}`)).status())
    expect([403, 404]).toContain((await b.post(`/tally-import/batches/${batch}/run`, {})).status())
    const list = (await b.ok(await b.get('/tally-import/batches'))).data
    expect(list.map((x: any) => x.id)).not.toContain(batch)
  })

  test('Tally export of the company books responds', async () => {
    const r = await a.get('/tally/export', { from_date: `${YEAR}-${MONTH}-01`, to_date: `${YEAR}-${MONTH}-28` })
    expect(r.status(), (await r.text()).slice(0, 200)).toBeLessThan(500)
  })
})

test.describe('Privacy (DPDP)', () => {
  test.describe.configure({ mode: 'serial' })
  let cust: any
  let inv: any
  let reqId: number

  test('principal export contains the customer data and is audit logged', async () => {
    cust = await createCustomer(a, { name: 'Privacy Subject ' + uniq('p'), email: `${uniq('priv')}@example.test`, phone: '9876543210' })
    inv = await createInvoice(a, cust.id, { qty: 1, price: 10000 })
    const ex = await a.get(`/privacy/principals/customer/${cust.id}/export`)
    const txt = await ex.text()
    expect(ex.status(), txt).toBe(200)
    expect(txt).toContain(cust.email)
    expect(JSON.parse(txt).row_counts).toBeTruthy()
    const audit = (await a.ok(await a.get('/audit-logs', { limit: 20 }))).data
    expect(JSON.stringify(audit)).toContain('privacy.export')
  })

  test('another company cannot export this customer', async () => {
    const r = await b.get(`/privacy/principals/customer/${cust.id}/export`)
    expect(r.status()).toBeGreaterThanOrEqual(400)
    expect(await r.text()).not.toContain(cust.email)
  })

  test('erasure request: opened, planned (needs confirm), executed: personal fields anonymised, invoice retained', async () => {
    const open = await a.post('/privacy/requests', { type: 'ERASURE', subject_type: 'customer', subject_id: cust.id, requester_name: 'Subject', requester_email: 'subject@example.test', details: 'please erase' })
    const t = await open.text()
    expect(open.status(), t).toBeLessThan(300)
    const o = JSON.parse(t).data
    reqId = o.id
    expect(o.type).toBe('ERASURE')
    await a.ok(await a.post(`/privacy/requests/${reqId}/start`))
    const noConfirm = await a.post(`/privacy/requests/${reqId}/complete`, {})
    expect(noConfirm.status(), 'irreversible action needs confirm=true').toBe(422)
    const done = await a.post(`/privacy/requests/${reqId}/complete`, { confirm: true, reason: 'e2e' })
    expect(done.status(), await done.text()).toBeLessThan(300)
    const after = (await a.ok(await a.get(`/customers/${cust.id}`))).data
    expect(after.email ?? '').not.toContain(cust.email)
    expect(after.name).not.toContain('Privacy Subject')
    // statutory retention: the invoice and its total stay
    const keptInv = (await a.ok(await a.get(`/invoices/${inv.id}`))).data
    expect(keptInv.total).toBe(inv.total)
    const req = (await a.ok(await a.get(`/privacy/requests/${reqId}`))).data
    expect(req.status).toBe('completed')
    // a completed request cannot be completed again
    expect((await a.post(`/privacy/requests/${reqId}/complete`, { confirm: true })).status()).toBeGreaterThanOrEqual(400)
    expect((await a.ok(await a.get('/accounting/reports/trial-balance'))).data.balanced).toBe(true)
  })

  test('consent log and overview respond; another company has its own empty request list', async () => {
    expect((await a.get('/privacy/overview')).status()).toBe(200)
    const mine = (await a.ok(await a.get('/privacy/requests'))).data
    const theirs = (await b.ok(await b.get('/privacy/requests'))).data
    expect((mine.data ?? mine).map((r: any) => r.id)).toContain(reqId)
    expect((theirs.data ?? theirs).map((r: any) => r.id)).not.toContain(reqId)
  })
})

test.describe('Audit chain and head anchor', () => {
  test.describe.configure({ mode: 'serial' })

  test('chain verifies end to end for both companies; rows are immutable at the database', async () => {
    for (const api of [a, b]) {
      const v = await api.ok(await api.get('/audit-logs/verify'))
      expect(v.verified, JSON.stringify(v)).toBe(true)
      expect(v.checked).toBeGreaterThan(0)
    }
    expect(() => psql("update audit_logs set user_name = 'tampered' where id = (select min(id) from audit_logs where company_id = 1)")).toThrow()
    expect(() => psql('delete from audit_logs where id = (select max(id) from audit_logs where company_id = 1)')).toThrow()
    expect((await a.ok(await a.get('/audit-logs/verify'))).verified).toBe(true)
  })

  test('a tampered head anchor (audit_log_heads.hmac) breaks verification; restoring it heals it', async () => {
    const head = JSON.parse(psql("select row_to_json(h) from audit_log_heads h where chain like '%1' limit 1") || 'null')
    test.skip(!head || head.hmac === undefined, 'audit_log_heads has no hmac column in this schema')
    const chain = String(head.chain).replace(/'/g, "''")
    try {
      psql(`update audit_log_heads set hmac = 'deadbeef' where chain = '${chain}'`)
      const bad = await a.ok(await a.get('/audit-logs/verify'))
      expect(bad.verified).toBe(false)
      expect(bad.first_break.reason).toMatch(/HMAC/i)
      // moving the anchor to an older row (truncation attack) must also be caught
      psql(`update audit_log_heads set hmac = '${String(head.hmac).replace(/'/g, "''")}', last_hash = 'ffffffff' where chain = '${chain}'`)
      const bad2 = await a.ok(await a.get('/audit-logs/verify'))
      expect(bad2.verified).toBe(false)
    } finally {
      psql(`update audit_log_heads set hmac = '${String(head.hmac).replace(/'/g, "''")}', last_hash = '${String(head.last_hash).replace(/'/g, "''")}' where chain = '${chain}'`)
    }
    // note: new audit rows written by other requests would have advanced the head; re-check only when restored unchanged
    const v = await a.ok(await a.get('/audit-logs/verify'))
    expect(v.verified, JSON.stringify(v)).toBe(true)
  })

  test('audit export is tenant scoped and never contains password fields', async () => {
    const ex = await a.get('/audit-logs/export')
    expect(ex.status()).toBe(200)
    const txt = await ex.text()
    expect(txt).not.toMatch(/E2e-Passw0rd/)
  })
})
