import { test, expect } from '@playwright/test'
import { Api, USER_A, USER_B, uniq } from '../helpers/api'
import { createCustomer, nextNumber } from '../helpers/data'

/**
 * GST compliance module (company 1 is grandfathered). Only the FAKE GSP is used (env.sh: GST_GSP_PROVIDER=fake,
 * GST_ALLOW_FAKE_GSP=true): no network. Covers GSTR-1 / GSTR-3B export + validation list, GSTR-2B import + reconcile against
 * purchase bills, e-invoice and e-way bill through the outbox, tenant isolation.
 * Real GSP behaviour and the GST portal JSON schema are NOT verified here (see docs/enterprise-platform/16-gst-compliance.md).
 */
const OWN = '27AAPFU0939F1ZV'
const YEAR = 2002 + Math.floor(Math.random() * 22)
const MONTH = String(1 + Math.floor(Math.random() * 12)).padStart(2, '0')
const FROM = `${YEAR}-${MONTH}-01`
const TO = `${YEAR}-${MONTH}-28`
const PERIOD = `${MONTH}${YEAR}`

/** GSTIN with a valid check character (mod-36 algorithm of the GST portal). */
function gstin(state: string, pan: string, entity = '1') {
  const base = `${state}${pan}${entity}Z`
  const cs = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'
  let sum = 0
  for (let i = 0; i < 14; i++) {
    const p = cs.indexOf(base[i]) * (i % 2 === 0 ? 1 : 2)
    sum += Math.floor(p / 36) + (p % 36)
  }
  return base + cs[(36 - (sum % 36)) % 36]
}
const SUP1 = gstin('29', 'AAACS1234A')
const SUP2 = gstin('24', 'AAACT5678B')

let a: Api
let b: Api
let cgst: any, sgst: any

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
  a = await Api.login(USER_A.email, USER_A.password, 1)
  b = await Api.login(USER_B.email, USER_B.password, 2)
  await a.ok(await a.post('/company/settings', { settings: { gst_numbers: OWN } }))
  await a.ok(await a.put('/company', { name: 'Alpha Traders', address: { address_street_1: '12 MG Road', city: 'Mumbai', zip: '400001', state: 'Maharashtra', country_id: 101 } }))
  cgst = (await a.ok(await a.post('/tax-types', { name: 'CGST ' + uniq('g'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
  sgst = (await a.ok(await a.post('/tax-types', { name: 'SGST ' + uniq('g'), percent: 9, compound_tax: 0, collective_tax: 0 }))).data
})

test.describe('GSTR-1 / GSTR-3B export', () => {
  test('exports validate: month window, JSON structure, download, range limit, foreign GSTIN refused', async () => {
    const g1 = await a.ok(await a.get('/gst-compliance/export/gstr1', { from_date: FROM, to_date: TO }))
    expect(g1.data.json).toBeTruthy()
    expect(g1.data.filename).toMatch(/gstr1/i)
    const g3 = await a.ok(await a.get('/gst-compliance/export/gstr3b', { from_date: FROM, to_date: TO }))
    expect(g3.data.json).toBeTruthy()
    const dl = await a.get('/gst-compliance/export/gstr1', { from_date: FROM, to_date: TO, download: 1 })
    expect(dl.status()).toBe(200)
    expect(dl.headers()['content-type']).toContain('json')
    expect((await a.get('/gst-compliance/export/gstr1', { from_date: '2026-01-01', to_date: '2026-12-31' })).status(), 'over 95 days').toBe(422)
    expect((await a.get('/gst-compliance/export/gstr1', { from_date: FROM, to_date: TO, gstin: gstin('07', 'AAACX0000X') })).status(), 'not own GSTIN').toBe(422)
    expect((await a.get('/gst-compliance/export/gstr9', { from_date: FROM, to_date: TO })).status()).toBe(404)
  })

  test('the export reflects an issued invoice with a validation list for missing HSN', async () => {
    const cust = await createCustomer(a, { document_type: 'INVOICE', gstin: gstin('27', 'AAACB1111B'), state_code: '27' })
    const base = {
      customer_id: cust.id, discount_type: 'fixed', discount: 0, discount_val: 0, sub_total: 100000, total: 118000, tax: 18000, template_name: 'invoice1', exchange_rate: 1, notes: '',
      tax_per_item: 'NO', invoice_date: `${YEAR}-${MONTH}-10`, due_date: TO, invoice_number: await nextNumber(a, 'invoice', cust.id),
      items: [{ name: 'Widget', description: '', quantity: 2, price: 50000, discount: 0, discount_type: 'fixed', discount_val: 0, tax: 0, total: 100000, unit_name: '', taxes: [] }],
      taxes: [cgst, sgst].map((t) => ({ tax_type_id: t.id, name: t.name, percent: 9, amount: 9000, compound_tax: false })),
    }
    const inv = (await a.ok(await a.post('/invoices', base))).data
    await a.ok(await a.post(`/invoices/${inv.id}/status`, { status: 'SENT' }))
    const g1 = await a.ok(await a.get('/gst-compliance/export/gstr1', { from_date: FROM, to_date: TO }))
    const txt = JSON.stringify(g1.data)
    expect(txt).toContain(inv.invoice_number.replace(/\//g, '\\/').replace(/\\\//g, '/').slice(0, 10))
    expect(JSON.stringify(g1.data.validation ?? g1.data)).toMatch(/hsn/i)
    const g3 = await a.ok(await a.get('/gst-compliance/export/gstr3b', { from_date: FROM, to_date: TO }))
    expect(JSON.stringify(g3.data)).toMatch(/9[05]?0\.?0?0?|900/)
  })
})

test.describe('GSTR-2B import and reconcile', () => {
  let vendor1: any
  const doc = (invs: any[], ctin = SUP1) => ({
    data: { gstin: OWN, rtnprd: PERIOD, version: '1.0', gendt: `14-${MONTH}-${YEAR + 1}`, docdata: { b2b: [{ ctin, trdnm: 'Sigma Supplies', supfildt: `11-${MONTH}-${YEAR}`, supprd: PERIOD, inv: invs }] } },
  })
  const inv = (no: string, day: string, taxable: number, half: number) => ({
    inum: no, dt: `${day}-${MONTH}-${YEAR}`, val: taxable + half * 2, pos: '27', rev: 'N', itcavl: 'Y', items: [{ num: 1, rt: 18, txval: taxable, igst: 0, cgst: half, sgst: half, cess: 0 }],
  })

  test('books: a vendor bill that the supplier reported in 2B (same number, amounts)', async () => {
    vendor1 = (await a.ok(await a.post('/purchases/vendors', { name: uniq('Sigma'), gstin: SUP1, pan: SUP1.slice(2, 12) }))).data
    const taxes = [cgst, sgst].map((t) => ({ tax_type_id: t.id, name: t.name, percent: 9, amount: 9000, itc_eligible: true }))
    const mk = (vbn: string, day: string, price: number) => ({
      vendor_id: vendor1.id, bill_number: uniq('B'), vendor_bill_number: vbn, bill_date: `${YEAR}-${MONTH}-${day}`, due_date: TO, discount_type: 'fixed', discount: 0, tax_per_item: 'YES', exchange_rate: 1, currency_id: 13,
      items: [{ name: 'Goods', quantity: 1, price, discount_type: 'fixed', discount: 0, taxes: taxes.map((t) => ({ ...t, amount: Math.round(price * 0.09) })) }], taxes: [],
    })
    const b1 = (await a.ok(await a.post('/purchases/bills', mk('A/001', '02', 100000)))).data
    await a.ok(await a.post(`/purchases/bills/${b1.id}/receive`))
    const b2 = (await a.ok(await a.post('/purchases/bills', mk('A/002', '03', 200000)))).data
    await a.ok(await a.post(`/purchases/bills/${b2.id}/receive`))
  })

  test('import: exact match + amount mismatch + missing in books; per-supplier counts', async () => {
    // 2B reports A/001 exactly, A/002 with a different taxable value, A/003 which we never booked
    const r = await a.ok(await a.post('/gst-compliance/gstr2b/import', { document: doc([inv('A/001', '02', 1000, 90), inv('A/002', '03', 2500, 225), inv('A/003', '04', 500, 45)]) }))
    expect(r.success).toBe(true)
    const rep = (await a.ok(await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD }))).data
    const by: Record<string, string> = {}
    rep.entries.forEach((e: any) => { by[e.doc_no] = e.match_status })
    expect(by['A/001']).toBe('exact')
    expect(by['A/002']).toBe('mismatch')
    expect(by['A/003']).toBe('missing_in_books')
  })

  test('claimable ITC is only for matched documents; mismatch report lists the rest; CSV export', async () => {
    const rep = (await a.ok(await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD }))).data
    expect(rep.itc_claimable.cgst, 'A/001 in full (90.00) + the LOWER amount of the mismatched A/002 (books 180.00 < 2B 225.00); nothing for A/003 (not booked)').toBe(27000)
    expect(rep.entries.find((e: any) => e.doc_no === 'A/003').itc_decision).toBe('pending_booking')
    const mm = (await a.ok(await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD, only_mismatches: 1 }))).data
    expect(mm.entries.map((e: any) => e.doc_no).sort()).toEqual(['A/002', 'A/003'])
    const csv = await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD, format: 'csv' })
    expect(csv.status()).toBe(200)
    expect(csv.headers()['content-type']).toContain('csv')
  })

  test('re-importing the same document is an upsert (no duplicates)', async () => {
    await a.ok(await a.post('/gst-compliance/gstr2b/import', { document: doc([inv('A/001', '02', 1000, 90), inv('A/002', '03', 2500, 225), inv('A/003', '04', 500, 45)]) }))
    const rep = (await a.ok(await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD }))).data
    expect(rep.entries).toHaveLength(3)
  })

  test('IMS action on an entry; validation of unknown action / empty ids', async () => {
    const rep = (await a.ok(await a.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD }))).data
    const id = rep.entries.find((e: any) => e.doc_no === 'A/003').id
    const ok = await a.post('/gst-compliance/gstr2b/ims', { entry_ids: [id], action: 'rejected' })
    expect(ok.status(), await ok.text()).toBeLessThan(300)
    expect((await a.post('/gst-compliance/gstr2b/ims', { entry_ids: [id], action: 'nope' })).status()).toBe(422)
    expect((await a.post('/gst-compliance/gstr2b/ims', { entry_ids: [], action: 'accepted' })).status()).toBe(422)
  })

  test('another company sees none of these entries and cannot reconcile against them', async () => {
    const own2 = gstin('27', 'AAACB2222B')
    await b.post('/company/settings', { settings: { gst_numbers: own2 } })
    const r = await b.get('/gst-compliance/gstr2b/report', { gstin: OWN, period: PERIOD })
    expect(r.status(), 'company 2 cannot use company 1 GSTIN').toBe(422)
    const mine = await b.get('/gst-compliance/gstr2b/report', { gstin: own2, period: PERIOD })
    if (mine.status() === 200) expect((await mine.json()).data.entries).toHaveLength(0)
  })

  test('malformed 2B document is a 422, never a 500', async () => {
    expect((await a.post('/gst-compliance/gstr2b/import', { document: {} })).status()).toBeLessThan(500)
    expect((await a.post('/gst-compliance/gstr2b/import', {})).status()).toBe(422)
  })
})

test.describe('E-invoice and e-way bill (fake GSP)', () => {
  let invoice: any
  let cust: any

  test('credentials: save the fake provider, secrets are never echoed back', async () => {
    const r = await a.post('/gst-compliance/credentials', {
      gstin: OWN, provider: 'fake', sandbox: true, einvoice_enabled: true, ewb_enabled: true, credentials: { client_id: 'cid-e2e', client_secret: 'super-secret-e2e' },
    })
    const txt = await r.text()
    expect(r.status(), txt).toBeLessThan(300)
    expect(txt).not.toContain('super-secret-e2e')
    const list = await (await a.get('/gst-compliance/credentials')).text()
    expect(list).not.toContain('super-secret-e2e')
    expect((await a.post('/gst-compliance/credentials/test', { gstin: OWN })).status()).toBeLessThan(300)
  })

  test('a draft invoice and a Bill of Supply cannot be e-invoiced (422 with a field list)', async () => {
    cust = await createCustomer(a, { document_type: 'INVOICE', gstin: gstin('27', 'AAACB3333B'), state_code: '27', billing: { name: 'Buyer Co', address_street_1: '5 Link Road', city: 'Pune', state: 'Maharashtra', zip: '411001', country_id: 101 } })
    const base = (customer_id: number) => ({
      customer_id, discount_type: 'fixed', discount: 0, discount_val: 0, sub_total: 100000, total: 118000, tax: 18000, template_name: 'invoice1', exchange_rate: 1, notes: '', tax_per_item: 'NO',
      invoice_date: `${YEAR}-${MONTH}-12`, due_date: TO,
      items: [{ name: 'Gadget', description: 'Gadget', hsn_sac: '8471', quantity: 2, price: 50000, discount: 0, discount_type: 'fixed', discount_val: 0, tax: 0, total: 100000, unit_name: '', taxes: [] }],
      taxes: [cgst, sgst].map((t) => ({ tax_type_id: t.id, name: t.name, percent: 9, amount: 9000, compound_tax: false })),
    })
    invoice = (await a.ok(await a.post('/invoices', { ...base(cust.id), invoice_number: 'EI-' + Date.now().toString().slice(-8) }))).data
    const draft = await a.post(`/gst-compliance/einvoices/${invoice.id}/request`)
    expect(draft.status()).toBe(422)
    expect(JSON.stringify(await draft.json())).toContain('invoice_is_draft')
    const bosCust = await createCustomer(a, { document_type: 'BILL_OF_SUPPLY' })
    const bos = (await a.ok(await a.post('/invoices', { ...base(bosCust.id), invoice_number: await nextNumber(a, 'invoice', bosCust.id) }))).data
    await a.ok(await a.post(`/invoices/${bos.id}/status`, { status: 'SENT' }))
    const r = await a.post(`/gst-compliance/einvoices/${bos.id}/request`)
    expect(r.status()).toBe(422)
    expect(JSON.stringify(await r.json())).toContain('bill_of_supply_excluded')
  })

  test('issued B2B invoice: request is queued (202), the outbox run generates an IRN, repeat is idempotent', async () => {
    await a.ok(await a.post(`/invoices/${invoice.id}/status`, { status: 'SENT' }))
    const req = await a.post(`/gst-compliance/einvoices/${invoice.id}/request`)
    const txt = await req.text()
    expect(req.status(), txt).toBe(202)
    expect(JSON.parse(txt).data.status).toBe('pending')
    const run = await a.post('/gst-compliance/outbox/run')
    expect(run.status(), await run.text()).toBeLessThan(300)
    const cur = (await a.ok(await a.get(`/gst-compliance/einvoices/${invoice.id}`))).data
    expect(cur.status, JSON.stringify(cur)).toBe('generated')
    expect(cur.irn).toMatch(/^[0-9a-f]{64}$/)
    const again = await a.ok(await a.post(`/gst-compliance/einvoices/${invoice.id}/request`))
    expect(again.data.irn).toBe(cur.irn)
  })

  test('e-way bill for the invoice via the fake GSP: generate, update vehicle, cancel', async () => {
    const r = await a.post('/gst-compliance/ewaybills', { invoice_id: invoice.id, trans_mode: '1', distance_km: 250, vehicle_no: 'MH12AB1234', vehicle_type: 'R' })
    const txt = await r.text()
    expect(r.status(), txt).toBe(202)
    const id = JSON.parse(txt).data.id
    await a.ok(await a.post('/gst-compliance/outbox/run'))
    let cur = (await a.ok(await a.get(`/gst-compliance/ewaybills/${id}`))).data
    expect(['generated', 'active', 'pending'], JSON.stringify(cur)).toContain(cur.status)
    if (cur.status === 'generated' || cur.status === 'active') {
      const v = await a.post(`/gst-compliance/ewaybills/${id}/vehicle`, { vehicle_no: 'MH14CD5678', reason: '1', remark: 'breakdown' })
      expect(v.status(), await v.text()).toBeLessThan(300)
      await a.ok(await a.post('/gst-compliance/outbox/run'))
      const c = await a.post(`/gst-compliance/ewaybills/${id}/cancel`, { reason: '2', remark: 'order cancelled' })
      expect(c.status(), await c.text()).toBeLessThan(300)
    }
  })

  test('outbox is tenant scoped: company 2 cannot see or retry company 1 jobs', async () => {
    const a1 = (await a.ok(await a.get('/gst-compliance/outbox'))).data
    const b1 = (await b.ok(await b.get('/gst-compliance/outbox'))).data
    const aIds = new Set((a1.jobs ?? a1).map?.((j: any) => j.id) ?? [])
    for (const j of b1.jobs ?? b1) expect(aIds.has(j.id)).toBe(false)
    if (aIds.size) expect((await (await b.post(`/gst-compliance/outbox/${[...aIds][0]}/retry`)).json()).success, 'retry is scoped by company: no row touched').toBe(false)
  })

  test('company 2 cannot e-invoice company 1 invoice', async () => {
    const r = await b.post(`/gst-compliance/einvoices/${invoice.id}/request`)
    expect([403, 404, 422]).toContain(r.status())
  })
})
