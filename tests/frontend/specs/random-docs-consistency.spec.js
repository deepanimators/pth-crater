// Consistency (property-style): 200 seeded random invoices (docs/fixtures/random-docs-200.json, scripts/gst-random-docs.py) through the
// WEB calculator logic (helpers/gst-math.js + the invoice store getters). The server (tests/Unit/Gst/RandomDocsConsistencyTest.php) and
// the mobile calculator (mobile/__tests__/random-docs-consistency.test.js) assert the SAME expected figures: all three agree.
import { describe, it, expect, beforeEach } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'
import { setActivePinia, createPinia } from 'pinia'
import { useInvoiceStore } from '@/scripts/admin/stores/invoice'
import { lineSubtotal, discountValue, taxAmount, taxableBases } from '@/scripts/helpers/gst-math'

const doc = JSON.parse(
  fs.readFileSync(path.resolve(__dirname, '../../../docs/fixtures/random-docs-200.json'), 'utf8')
)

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


describe('web calculator vs 200 seeded random documents', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('has 200 documents', () => {
    expect(doc.cases.length).toBe(200)
  })

  for (const c of doc.cases) {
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
        expect({ sub_total: r.sub_total, discount_val: r.discount_val, tax: r.tax, total: r.total }).toEqual(want)
        if (mode === 'item') {
          expect(r.lines).toEqual(e.lines.map((l) => [l.line_total, l.taxes]))
        } else {
          expect(r.doc_taxes).toEqual(e.doc_taxes)
        }
      })
    }
  }
})
