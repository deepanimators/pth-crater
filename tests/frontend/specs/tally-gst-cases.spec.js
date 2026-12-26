// Tally Prime reference corpus (docs/fixtures/tally-gst-cases.json, docs/enterprise-platform/22-gst-vs-tally-verification.md)
// run through the WEB calculators: the invoice/estimate form maths (helpers/gst-math.js, used by CreateItemRow,
// CreateItemRowTax and CreateTotal) + the invoice store getters, and the purchase-document helper (bill-totals.js).
import { describe, it, expect, beforeEach } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'
import { setActivePinia, createPinia } from 'pinia'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'
import { lineSubtotal, discountValue, taxAmount, taxableBases, roundMoney } from '@/scripts/helpers/gst-math'
import { computeTotals } from '@/scripts/helpers/bill-totals'

const corpus = JSON.parse(
  fs.readFileSync(path.resolve(__dirname, '../../../docs/fixtures/tally-gst-cases.json'), 'utf8')
).cases

const record = (engine, c, ok, detail = '') => {
  if (process.env.TALLY_RESULTS_FILE) {
    fs.appendFileSync(process.env.TALLY_RESULTS_FILE, JSON.stringify({ engine, case: c.id, ok, detail }) + '\n')
  }
}

// the form: what CreateItemRow / CreateItemRowTax / CreateTotal compute, step by step
function webInvoice(c, mode) {
  const bos = c.doc_type === 'BILL_OF_SUPPLY'
  const rows = c.items.map((it) => {
    const gross = lineSubtotal(it.price, it.qty)
    const dv = it.disc ? discountValue(gross, it.disc.type, it.disc.value) : 0
    return { gross, total: gross - dv }
  })
  const sub = rows.reduce((a, r) => a + r.total, 0)
  const D = c.doc_discount ? discountValue(sub, c.doc_discount.type, c.doc_discount.value) : 0
  const bases = taxableBases(rows.map((r) => r.total), sub - D)
  const e = c.expected

  const store = useInvoiceStore()
  store.newInvoice.customer = { id: 1, document_type: c.doc_type }
  store.newInvoice.discount_val = D
  store.newInvoice.tax_per_item = mode === 'item' ? 'YES' : 'NO'
  store.newInvoice.discount_per_item = 'NO'

  const lineTaxes = []
  store.newInvoice.items = c.items.map((it, i) => {
    const comps = e.lines[i].components
    const taxes = mode === 'item' && !bos
      ? comps.map((k, n) => ({ tax_type_id: n + 1, name: k.name, percent: k.percent, amount: taxAmount(bases[i], k.percent) }))
      : []
    lineTaxes.push(Object.fromEntries(taxes.map((t) => [t.name, t.amount])))
    return { total: rows[i].total, tax: taxes.reduce((a, t) => a + t.amount, 0), taxes }
  })
  if (mode === 'doc' && !bos) {
    store.newInvoice.taxes = e.lines[0].components.map((k, n) => ({
      id: 'x' + n, tax_type_id: n + 1, name: k.name, percent: k.percent, compound_tax: false,
      amount: taxAmount(sub - D, k.percent),
    }))
  } else {
    store.newInvoice.taxes = []
  }

  return {
    sub_total: store.getSubTotal,
    discount_val: D,
    tax: store.getTotalTax,
    total: store.getTotal,
    lines: rows.map((r, i) => [r.total, lineTaxes[i]]),
    doc_taxes: Object.fromEntries((store.newInvoice.taxes || []).map((t) => [t.name, t.amount])),
  }
}

const applicable = corpus.filter((c) => !c.engines && !c.note_type)

describe('web invoice/estimate form vs Tally corpus', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('has the corpus', () => {
    expect(corpus.length).toBeGreaterThanOrEqual(40)
  })

  for (const c of applicable) {
    for (const mode of c.modes) {
      it(`${c.id} [${mode}]`, () => {
        const e = c.expected
        const r = webInvoice(c, mode)
        const want = {
          sub_total: e.sub_total,
          discount_val: e.discount_val,
          tax: mode === 'item' ? e.tax : e.doc_tax,
          total: mode === 'item' ? e.total : e.doc_total,
        }
        const got = { sub_total: r.sub_total, discount_val: r.discount_val, tax: r.tax, total: r.total }
        let ok = JSON.stringify(got) === JSON.stringify(want)
        if (mode === 'item') {
          const wl = e.lines.map((l) => [l.line_total, l.taxes])
          ok = ok && JSON.stringify(r.lines) === JSON.stringify(wl)
        } else {
          ok = ok && JSON.stringify(r.doc_taxes) === JSON.stringify(e.doc_taxes)
        }
        record('web-form-' + mode, c, ok, ok ? '' : JSON.stringify({ got, want }))
        expect(got).toEqual(want)
        if (mode === 'item') {
          expect(r.lines).toEqual(e.lines.map((l) => [l.line_total, l.taxes]))
        } else {
          expect(r.doc_taxes).toEqual(e.doc_taxes)
        }
      })
    }
  }

  it('roundMoney does not drift on binary floats', () => {
    expect(roundMoney(1.005 * 100)).toBe(101)
    expect(roundMoney(0.285 * 100)).toBe(29)
    expect(roundMoney(499.5)).toBe(500)
    expect(lineSubtotal(333, 1.5)).toBe(500)
    expect(taxAmount(50, 9)).toBe(5)
  })
})

describe('web purchase helper (bill-totals) vs Tally corpus', () => {
  for (const c of applicable.filter((x) => x.doc_type === 'INVOICE' && x.modes.includes('item'))) {
    it(`${c.id}`, () => {
      const e = c.expected
      const types = {}
      let n = 0
      const items = c.items.map((it, i) => ({
        quantity: it.qty,
        price: it.price / 100,
        discount_type: it.disc ? it.disc.type : 'fixed',
        discount: it.disc ? (it.disc.type === 'percentage' ? it.disc.value : it.disc.value / 100) : 0,
        taxes: e.lines[i].components.map((k) => {
          const key = k.name + '|' + k.percent
          types[key] = types[key] || { id: ++n, name: k.name, percent: k.percent }
          return { id: types[key].id }
        }),
      }))
      const r = computeTotals(items, Object.values(types), c.doc_discount ? c.doc_discount.type : 'fixed', c.doc_discount ? (c.doc_discount.type === 'percentage' ? c.doc_discount.value : c.doc_discount.value / 100) : 0)
      const got = { sub: r.subTotal, disc: r.discountVal, tax: r.tax, total: r.total, rows: r.rows.map((x) => [x.total, x.tax]) }
      const want = { sub: e.sub_total, disc: e.discount_val, tax: e.tax, total: e.total, rows: e.lines.map((l) => [l.line_total, Object.values(l.taxes).reduce((a, b) => a + b, 0)]) }
      const ok = JSON.stringify(got) === JSON.stringify(want)
      record('web-bill-totals', c, ok, ok ? '' : JSON.stringify({ got, want }))
      expect(got).toEqual(want)
    })
  }
})
