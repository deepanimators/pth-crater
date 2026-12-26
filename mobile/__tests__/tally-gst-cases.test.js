// Tally Prime reference corpus (docs/fixtures/tally-gst-cases.json, docs/enterprise-platform/22-gst-vs-tally-verification.md)
// run through the MOBILE calculators: the item screen (CreateItem class methods) and the document totals
// (components/final-amount/final-amount-calculation.js).
jest.mock('@/stores', () => ({store: {getState: () => ({}), dispatch: jest.fn()}}));
jest.mock('@/utils/notification', () => ({showNotification: jest.fn()}));
jest.mock('@/components', () => ({}));
jest.mock('@/select-modal', () => ({}));
jest.mock('@/navigation', () => ({routes: {}}));
jest.mock('@/navigation/navigation-action', () => ({navigateTo: jest.fn()}));
const fs = require('fs');
const path = require('path');
import {setCalculationRef} from 'stores/common/helpers';
import * as calc from '@/components/final-amount/final-amount-calculation';
import {CreateItem} from '@/screens/items/create-item/create-item';

const corpus = JSON.parse(
  fs.readFileSync(path.resolve(__dirname, '../../docs/fixtures/tally-gst-cases.json'), 'utf8')
).cases;

const record = (engine, c, ok, detail = '') => {
  if (process.env.TALLY_RESULTS_FILE) {
    fs.appendFileSync(
      process.env.TALLY_RESULTS_FILE,
      JSON.stringify({engine, case: c.id, ok, detail}) + '\n'
    );
  }
};

// the item screen: price/quantity/discount/taxes of one item -> {total, taxes: {name: amount}}
function itemScreen(it, comps) {
  const inst = new CreateItem({
    dispatch: jest.fn(),
    formValues: {
      quantity: it.qty,
      price: it.price,
      discount_type: it.disc ? it.disc.type : 'none',
      discount: it.disc ? (it.disc.type === 'percentage' ? it.disc.value : it.disc.value / 100) : 0,
      taxes: comps.map((k, n) => ({tax_type_id: n + 1, name: k.name, percent: String(k.percent), compound_tax: false}))
    }
  });
  const taxes = {};
  comps.forEach(k => (taxes[k.name] = inst.getTaxValue(k.percent)));
  return {total: inst.subTotal(), taxes};
}

function mobileDocument(c, mode) {
  const e = c.expected;
  const bos = c.doc_type === 'BILL_OF_SUPPLY';
  const screens = c.items.map((it, i) => itemScreen(it, e.lines[i].components));
  const selectedItems = c.items.map((it, i) => ({
    total: screens[i].total,
    taxes:
      mode === 'item' && !bos
        ? e.lines[i].components.map((k, n) => ({
            tax_type_id: n + 1,
            name: k.name,
            percent: String(k.percent),
            compound_tax: false,
            amount: screens[i].taxes[k.name]
          }))
        : []
  }));
  const docTaxes =
    mode === 'doc' && !bos
      ? e.lines[0].components.map((k, n) => ({id: n + 1, name: k.name, percent: String(k.percent), compound_tax: false}))
      : [];
  setCalculationRef({
    props: {
      selectedItems,
      formValues: {
        customer: {document_type: c.doc_type},
        discount: c.doc_discount ? (c.doc_discount.type === 'percentage' ? c.doc_discount.value : c.doc_discount.value / 100) : 0,
        discount_type: c.doc_discount ? c.doc_discount.type : 'fixed',
        taxes: docTaxes
      },
      taxTypes: []
    }
  });

  const lines = calc.itemsWithTaxes(selectedItems).map(it => [
    it.total,
    Object.fromEntries((it.taxes || []).map(t => [t.name, t.amount]))
  ]);
  return {
    sub_total: calc.total(),
    discount_val: calc.totalDiscount(),
    tax: calc.tax() + calc.CompoundTax() + calc.itemTaxTotal(),
    total: calc.finalAmount(),
    lines,
    doc_taxes: Object.fromEntries(docTaxes.map(t => [t.name, calc.getTaxValue(t.percent)]))
  };
}

const applicable = corpus.filter(c => !c.engines && !c.note_type);

describe('mobile calculators vs Tally corpus', () => {
  applicable.forEach(c =>
    c.modes.forEach(mode => {
      it(`${c.id} [${mode}]`, () => {
        const e = c.expected;
        const r = mobileDocument(c, mode);
        const want = {
          sub_total: e.sub_total,
          discount_val: e.discount_val,
          tax: mode === 'item' ? e.tax : e.doc_tax,
          total: mode === 'item' ? e.total : e.doc_total
        };
        const got = {sub_total: r.sub_total, discount_val: r.discount_val, tax: r.tax, total: r.total};
        let ok = JSON.stringify(got) === JSON.stringify(want);
        if (mode === 'item') {
          ok = ok && JSON.stringify(r.lines) === JSON.stringify(e.lines.map(l => [l.line_total, l.taxes]));
        } else {
          ok = ok && JSON.stringify(r.doc_taxes) === JSON.stringify(e.doc_taxes);
        }
        record('mobile-' + mode, c, ok, ok ? '' : JSON.stringify({got, want, lines: r.lines, doc_taxes: r.doc_taxes}));
        expect(got).toEqual(want);
        if (mode === 'item') {
          expect(r.lines).toEqual(e.lines.map(l => [l.line_total, l.taxes]));
        } else {
          expect(r.doc_taxes).toEqual(e.doc_taxes);
        }
      });
    })
  );

  it('roundMoney does not drift on binary floats and never returns fractional paise', () => {
    expect(calc.roundMoney(1.005 * 100)).toBe(101);
    expect(calc.roundMoney(499.5)).toBe(500);
    expect(calc.roundMoney('12.5')).toBe(13);
  });
});
