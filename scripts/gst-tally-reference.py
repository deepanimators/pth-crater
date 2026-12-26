#!/usr/bin/env python3
"""
Reference implementation of the Tally Prime GST arithmetic + the generator of docs/fixtures/tally-gst-cases.json.

Rules implemented (sources: docs/enterprise-platform/22-gst-vs-tally-verification.md, section 2):
  R1  amount            = round_half_up(qty * rate) to 2 decimals (paise)
  R2  item discount     = fixed amount or percentage of the amount; taxable = amount - discount
  R3  invoice discount  = apportioned to the lines by value (last line takes the remainder); tax is on the discounted value
  R4  GST ledger amount = round_half_up(taxable * ledger_rate / 100) per tax ledger; CGST and SGST are separate ledgers,
                          each at half the GST rate, each rounded on its own; IGST at the full rate; cess on the taxable value
  R5  per-line (item mode, tax_per_item=YES) rounds every line; per-ledger (doc mode, tax_per_item=NO) rounds the ledger total
  R6  invoice rounding (optional round-off ledger, "Normal" rounding, limit 1) = nearest rupee, .50 rounds up
  R7  tax-inclusive rate: tax ledger = round(inclusive * rate / (100 + rate)); the difference goes to the FIRST ledger (sales)
  R8  GSTR-1 placement: registered buyer -> B2B; overseas -> EXP; unregistered inter-state above the B2CL limit -> B2CL
      (limit Rs 2.5 lakh until 31-Jul-2024, Rs 1 lakh from 1-Aug-2024, strictly greater); otherwise B2CS; no tax lines -> nil/exempt
All amounts are integers in paise; the arithmetic uses exact fractions (no floats).

Run:  python3 scripts/gst-tally-reference.py            (rewrites docs/fixtures/tally-gst-cases.json)
"""
import json
import os
import sys
from fractions import Fraction as F


def rhu(x):
    """round half up (values here are never negative)."""
    x = F(x)
    return int((x + F(1, 2)) // 1) if x >= 0 else -int((-x + F(1, 2)) // 1)


def rs(p):
    return '%d.%02d' % (p // 100, p % 100)


def pct(x):
    x = F(x)
    return ('%f' % float(x)).rstrip('0').rstrip('.')


def components(supply, rate, cess):
    comps = []
    if rate > 0:
        if supply == 'intra':
            comps = [('CGST', F(rate) / 2), ('SGST', F(rate) / 2)]
        else:
            comps = [('IGST', F(rate))]
    if cess:
        comps.append(('CESS', F(cess)))
    return comps


def calc(c):
    """Return expected dict for case c (dict with items, supply, doc_discount, ...)."""
    notes = []
    lines = []
    sub = 0
    for i, it in enumerate(c['items']):
        gross = rhu(F(str(it['qty'])) * it['price'])
        d = it.get('disc')
        dv = 0
        if d:
            dv = rhu(F(gross) * F(str(d['value'])) / 100) if d['type'] == 'percentage' else min(gross, d['value'])
        tot = gross - dv
        notes.append('L%d: %s x %s = %s%s -> %s' % (i + 1, it['qty'], rs(it['price']), rs(gross),
                     (' - discount %s = %s' % (rs(dv), rs(tot))) if dv else '', rs(tot)))
        lines.append({'gross': gross, 'item_discount': dv, 'line_total': tot})
        sub += tot
    dd = c.get('doc_discount')
    disc = 0
    if dd:
        disc = rhu(F(sub) * F(str(dd['value'])) / 100) if dd['type'] == 'percentage' else min(sub, dd['value'])
        notes.append('document discount %s on %s = %s' % (('%s%%' % dd['value']) if dd['type'] == 'percentage' else 'fixed', rs(sub), rs(disc)))
    net = sub - disc
    # R3: apportion by value, last line takes the remainder (same rule as GstSalesReader)
    allocated = 0
    n = len(lines)
    for i, l in enumerate(lines):
        if disc and sub > 0:
            t = (net - allocated) if i == n - 1 else rhu(F(l['line_total']) * net / sub)
        else:
            t = l['line_total']
        allocated += t
        l['taxable'] = t
        if disc:
            notes.append('L%d taxable after document discount = %s' % (i + 1, rs(t)))
    rate_of = lambda it: it.get('rate', 0)
    for i, (l, it) in enumerate(zip(lines, c['items'])):
        l['rate'] = rate_of(it)
        l['cess_rate'] = it.get('cess', 0)
        l['components'] = [{'name': n_, 'percent': float(p)} for n_, p in components(c['supply'], l['rate'], l['cess_rate'])]
        l['taxes'] = {}
        for name, p in components(c['supply'], l['rate'], l['cess_rate']):
            amt = rhu(F(l['taxable']) * p / 100)
            l['taxes'][name] = amt
            notes.append('L%d %s %s%% x %s = %s' % (i + 1, name, pct(p), rs(l['taxable']), rs(amt)))
    tax = sum(sum(l['taxes'].values()) for l in lines)
    total = sub - disc + tax
    exp = {'lines': [{k: l[k] for k in ('gross', 'item_discount', 'line_total', 'taxable', 'rate', 'cess_rate', 'components', 'taxes')} for l in lines],
           'sub_total': sub, 'discount_val': disc, 'tax': tax, 'total': total}
    # per-ledger rounding (doc mode) for single-rate documents
    rates = {(it.get('rate', 0), it.get('cess', 0)) for it in c['items']}
    if len(rates) == 1:
        r_, cs_ = next(iter(rates))
        ledger = {}
        for name, p in components(c['supply'], r_, cs_):
            ledger[name] = rhu(F(net) * p / 100)
        exp['doc_taxes'] = ledger
        exp['doc_tax'] = sum(ledger.values())
        exp['doc_total'] = net + exp['doc_tax']
        if exp['doc_taxes'] != {k: sum(l['taxes'].get(k, 0) for l in lines) for k in ledger}:
            notes.append('per-ledger rounding differs: %s -> %s' % ({k: rs(v) for k, v in ledger.items()}, rs(exp['doc_total'])))
    notes.append('sub_total %s - discount %s + tax %s = %s' % (rs(sub), rs(disc), rs(tax), rs(total)))
    if c.get('round_to_rupee'):
        g = rhu(F(total, 100)) * 100
        exp['round_off'] = g - total
        exp['grand_total'] = g
        notes.append('round-off to nearest rupee: %s -> %s (%+d paise)' % (rs(total), rs(g), g - total))
    else:
        exp['round_off'] = 0
        exp['grand_total'] = total
    c['_notes'] = notes
    return exp


def gstr1(c, exp):
    b = c['buyer']
    thr = 25000000 if c['date'] < '2024-08-01' else 10000000
    zero_tax = exp['tax'] == 0
    if b['treatment'] == 'OVERSEAS':
        sec = 'exp'
    elif b['treatment'] in ('REGISTERED', 'SEZ', 'COMPOSITION'):
        sec = 'b2b'
    elif c['supply'] == 'inter' and exp['grand_total'] > thr:
        sec = 'b2cl'
    else:
        sec = 'b2cs'
    if zero_tax and sec in ('b2cs', 'b2cl') or (zero_tax and sec == 'b2b' and b['treatment'] != 'SEZ' and not c.get('rcm')):
        sec = 'nil'
    if c.get('note_type'):
        sec = {'b2b': 'cdnr', 'b2cl': 'cdnur'}.get(sec, sec)
    return {'section': sec, 'rchrg': bool(c.get('rcm')), 'b2cl_threshold': thr}


CASES = []


def case(id_, title, rule, supply='intra', items=None, buyer=None, **kw):
    c = {'id': id_, 'title': title, 'rules': rule, 'supply': supply, 'doc_type': kw.pop('doc_type', 'INVOICE'),
         'buyer': buyer or {'treatment': 'REGISTERED'}, 'date': kw.pop('date', '2026-12-10'), 'items': items}
    c.update(kw)
    CASES.append(c)


REG = {'treatment': 'REGISTERED'}
UNREG = {'treatment': 'UNREGISTERED'}
I = lambda qty, price, rate=18, **k: dict(qty=qty, price=price, rate=rate, **k)

# --- supply basics (R4)
case('intra_18', 'Intra-state 18%: CGST 9 + SGST 9', 'R4', 'intra', [I(1, 100000)])
case('inter_18', 'Inter-state 18%: IGST 18', 'R4', 'inter', [I(1, 100000)])
case('intra_5_qty', 'Intra-state 5%, 3 x 333.33', 'R1,R4', 'intra', [I(3, 33333, 5)])
case('intra_12', 'Intra-state 12%', 'R4', 'intra', [I(2, 45050, 12)])
case('intra_28', 'Intra-state 28%', 'R4', 'intra', [I(1, 999900, 28)])
case('intra_3_gold', 'Intra-state 3% (gold): 1.5 + 1.5', 'R4', 'intra', [I(1, 6234500, 3)])
case('intra_025_diamond', 'Intra-state 0.25%: CGST 0.125 + SGST 0.125 (needs 3 decimal places in the tax type)', 'R4', 'intra', [I(1, 10000000, 0.25)], storage_gap='tax_types.percent is decimal(5,2): 0.125 cannot be stored')
case('nil_rated_registered', 'Nil-rated (0%) supply to a registered buyer -> nil table', 'R4,R8', 'intra', [I(1, 50000, 0)])
# --- discount (R2, R3)
case('disc_item_fixed', 'Item fixed discount reduces the taxable value', 'R2', 'intra', [I(10, 100000, 18, disc={'type': 'fixed', 'value': 100000})])
case('disc_item_pct', 'Item 10% discount (Tally help worked example: 10 x 1000, 10% -> 9000, GST 1620)', 'R2', 'intra', [I(10, 100000, 18, disc={'type': 'percentage', 'value': 10})])
case('disc_item_pct_rounding', 'Item 12.5% discount on 123.45 -> 15.43125 rounds to 15.43', 'R2', 'inter', [I(1, 12345, 18, disc={'type': 'percentage', 'value': 12.5})])
case('disc_doc_fixed', 'Invoice discount fixed 100.00 on 1000.00, tax on 900.00', 'R3', 'intra', [I(1, 100000)], doc_discount={'type': 'fixed', 'value': 10000})
case('disc_doc_pct', 'Invoice discount 7.5% on 2500.00', 'R3', 'inter', [I(1, 250000)], doc_discount={'type': 'percentage', 'value': 7.5})
case('disc_doc_multi_rate', 'Invoice discount 100.00 apportioned over an 18% and a 5% line by value', 'R3', 'intra', [I(1, 200000, 18), I(1, 100000, 5)], doc_discount={'type': 'fixed', 'value': 10000})
case('disc_item_and_doc', 'Item discount 50.00 then invoice discount 10%', 'R2,R3', 'intra', [I(2, 50000, 12, disc={'type': 'fixed', 'value': 5000}), I(1, 30000, 12)], doc_discount={'type': 'percentage', 'value': 10})
case('disc_doc_remainder', 'Invoice discount 0.01 over three equal lines: last line takes the remainder', 'R3', 'intra', [I(1, 100, 18), I(1, 100, 18), I(1, 100, 18)], doc_discount={'type': 'fixed', 'value': 1})
# --- multi rate
case('multi_rate_intra', 'Three rates on one intra-state invoice (18/12/5)', 'R4', 'intra', [I(2, 150000, 18), I(1, 80000, 12), I(5, 2500, 5)])
case('multi_rate_inter', 'Three rates on one inter-state invoice (28/18/5)', 'R4', 'inter', [I(1, 500000, 28), I(3, 35000, 18), I(10, 1200, 5)])
# --- cess
case('cess_28_intra', 'Cess 12% on taxable value next to 28% GST (CGST 14 + SGST 14 + CESS 12)', 'R4', 'intra', [I(1, 1000000, 28, cess=12)])
case('cess_inter', 'Cess 15% next to IGST 28%', 'R4', 'inter', [I(2, 750000, 28, cess=15)])
# --- additional charges
case('freight_same_rate', 'Freight billed on the invoice, taxed at the goods rate (18%)', 'R9', 'intra', [I(1, 1000000, 18), I(1, 50000, 18, desc='Freight')])
case('freight_mixed_highest', 'Goods 5% + 18%, freight billed at the highest rate 18% (law: mixed supply). Tally apportions by value instead', 'R9', 'intra', [I(1, 300000, 5), I(1, 200000, 18), I(1, 25000, 18, desc='Freight')])
# --- bill of supply / exempt
case('bos_exempt', 'Bill of Supply: no tax, exempt table', 'R8', 'intra', [I(2, 150000, 0)], doc_type='BILL_OF_SUPPLY')
case('bos_discount', 'Bill of Supply with an invoice discount', 'R3,R8', 'intra', [I(1, 100000, 0)], doc_type='BILL_OF_SUPPLY', doc_discount={'type': 'percentage', 'value': 5})
# --- RCM
case('rcm_registered', 'Outward RCM to a registered buyer: no tax in the voucher, B2B with reverse charge Y', 'R10', 'intra', [I(1, 100000, 0)], rcm=True)
case('rcm_unregistered', 'RCM item sold to an unregistered buyer: supplier pays the tax, shown in B2CS', 'R10', 'intra', [I(1, 100000, 18)], buyer=UNREG, rcm=True)
# --- export / SEZ
case('export_lut', 'Export under LUT: no IGST, table 6A', 'R11', 'inter', [I(1, 1000000, 0)], buyer={'treatment': 'OVERSEAS'})
case('export_wpay', 'Export with payment of IGST 18%', 'R11', 'inter', [I(1, 1000000, 18)], buyer={'treatment': 'OVERSEAS'})
case('sez_wpay', 'SEZ supply with payment of IGST (inter-state treatment even in the supplier state)', 'R11', 'inter', [I(1, 400000, 18)], buyer={'treatment': 'SEZ', 'state': '33'})
case('sez_wopay', 'SEZ supply without payment of tax (LUT)', 'R11', 'inter', [I(1, 400000, 0)], buyer={'treatment': 'SEZ', 'state': '33'})
# --- B2CL / B2CS (R8)
case('b2cl_above', 'Inter-state unregistered 1,18,000.00 -> B2CL', 'R8', 'inter', [I(1, 10000000, 18)], buyer=dict(UNREG, state='29'))
case('b2cs_below', 'Inter-state unregistered 59,000.00 -> B2CS', 'R8', 'inter', [I(1, 5000000, 18)], buyer=dict(UNREG, state='29'))
case('b2cl_boundary_equal', 'Invoice value exactly 1,00,000.00 -> B2CS (limit is "more than")', 'R8', 'inter', [I(1, 8474576, 18)], buyer=dict(UNREG, state='29'),
     note='84,745.76 + 18% (15,254.24) = 1,00,000.00')
case('b2cl_boundary_plus', 'Invoice value 1,00,000.01 -> B2CL', 'R8', 'inter', [I(1, 8474577, 18)], buyer=dict(UNREG, state='29'))
case('b2cs_intra_large', 'Intra-state unregistered 2,36,000.00 stays B2CS (B2CL is inter-state only)', 'R8', 'intra', [I(1, 20000000, 18)], buyer=UNREG)
case('b2cl_pre_aug2024_small', 'July 2024: 1,50,000.00 inter-state unregistered -> B2CS (limit was 2.5 lakh)', 'R8', 'inter', [I(1, 12711864, 18)], buyer=dict(UNREG, state='29'), date='2024-07-15')
case('b2cl_pre_aug2024_large', 'July 2024: 3,00,000.00 inter-state unregistered -> B2CL', 'R8', 'inter', [I(1, 25423729, 18)], buyer=dict(UNREG, state='29'), date='2024-07-15')
# --- invoice rounding (R6)
case('roundoff_down', 'Total 1,180.30 rounds down to 1,180.00 (round-off -0.30)', 'R6', 'intra', [I(1, 100026, 18)], round_to_rupee=True)
case('roundoff_up', 'Total 1,180.60 rounds up to 1,181.00 (round-off +0.40)', 'R6', 'intra', [I(1, 100050, 18)], round_to_rupee=True)
case('roundoff_half', 'Total x.50 rounds up (Normal rounding: 0.5 or more)', 'R6', 'inter', [I(1, 100042, 18)], round_to_rupee=True)
# --- rounding edges (R1, R4, R5)
case('edge_qty_fraction', 'qty 1.5 x 3.33 = 4.995 -> 4.99 vs 5.00: amount 499.5 paise rounds half up to 500', 'R1', 'intra', [I(1.5, 333, 18)])
case('edge_tax_x005', 'Taxable 0.55 at 9% = 0.0495 -> 0.05 and 0.05 at 9% = 0.0045 -> 0.00', 'R4', 'inter', [I(1, 55, 9), I(1, 5, 9)])
case('edge_half_paise', 'Taxable 0.50 at 18% intra: each component 0.045 -> 0.05 (half up); total tax 0.10, not 0.09', 'R4', 'intra', [I(1, 50, 18)])
case('edge_odd_paise_split', 'Taxable 1.05 at 18% intra: 9.45 paise each -> 9 + 9 = 18 (Tally); rounding the total first would give 19 = 9 + 10', 'R4', 'intra', [I(1, 105, 18)])
case('edge_per_line_vs_ledger', 'Two lines of 10.05 at 5% inter: per line 0.5025 -> 0.50 + 0.50 = 1.00; per ledger 20.10 x 5% = 1.005 -> 1.01', 'R5', 'inter', [I(1, 1005, 5), I(1, 1005, 5)])
case('edge_per_line_vs_ledger_intra', 'Three lines of 3.30 at 12% intra: per line 0.198 -> 0.20 x 3 = 0.60 per component; ledger 9.90 x 6% = 0.594 -> 0.59', 'R5', 'intra', [I(1, 330, 12), I(1, 330, 12), I(1, 330, 12)])
case('edge_big_amount', 'Large invoice 9,99,999.99 at 18% inter', 'R4', 'inter', [I(1, 99999999, 18)])
case('edge_fractional_qty_price', 'qty 0.333 x 100.00 = 33.30 at 5%', 'R1,R4', 'intra', [I(0.333, 10000, 5)])
# --- tax inclusive (R7): engines of the app have no tax-inclusive mode (feature gap), reference only
case('incl_simple', 'MRP 118.00 inclusive of 18% -> taxable 100.00, GST 18.00', 'R7', 'inter', [I(1, 11800, 18)], inclusive=True)
case('incl_rounding', '100.00 inclusive of 18% intra: components 100*9/118 = 7.627 -> 7.63 each; sales ledger takes the difference 84.74', 'R7', 'intra', [I(1, 10000, 18)], inclusive=True)
# --- credit / debit notes
case('credit_note_intra', 'Credit note against intra-state 18%: exact reverse of the invoice', 'R12', 'intra', [I(1, 100000, 18)], note_type='CREDIT')
case('credit_note_inter_unreg_large', 'Credit note against an inter-state B2CL invoice -> CDNUR', 'R12', 'inter', [I(1, 10000000, 18)], buyer=dict(UNREG, state='29'), note_type='CREDIT')


def main():
    out = []
    for c in CASES:
        c.setdefault('modes', None)
        if c.get('inclusive'):
            # R7: gross is the inclusive amount
            it = c['items'][0]
            incl = rhu(F(str(it['qty'])) * it['price'])
            comps = components(c['supply'], it['rate'], 0)
            tax_parts = {n: rhu(F(incl) * p / (100 + it['rate'])) for n, p in comps}
            taxable = incl - sum(tax_parts.values())
            exp = {'inclusive_amount': incl, 'taxable': taxable, 'taxes': tax_parts, 'sub_total': taxable, 'discount_val': 0,
                   'tax': sum(tax_parts.values()), 'total': incl, 'round_off': 0, 'grand_total': incl}
            c['_notes'] = ['inclusive %s; tax ledger = incl x comp%% / (100+rate): %s; sales = %s - %s = %s' % (
                rs(incl), {n: rs(v) for n, v in tax_parts.items()}, rs(incl), rs(sum(tax_parts.values())), rs(taxable))]
            c['engines'] = ['reference']
            c['expected'] = exp
        else:
            exp = calc(c)
            c['expected'] = exp
            c['modes'] = ['item', 'doc'] if ('doc_taxes' in exp and c['doc_type'] == 'INVOICE' and exp['tax'] > 0) else ['item']
            c['gstr1'] = gstr1(c, exp)
        c['arithmetic'] = c.pop('_notes')
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'docs', 'fixtures', 'tally-gst-cases.json')
    doc = {
        'version': 1,
        'description': 'Tally Prime reference corpus for the GST arithmetic of TUC Book. Expected values are computed by scripts/gst-tally-reference.py '
                       '(exact fraction arithmetic, rules R1-R12 of docs/enterprise-platform/22-gst-vs-tally-verification.md) and spot-checked by hand; '
                       'each case carries its arithmetic. All money is in minor units (paise). Supplier state 33 (Tamil Nadu).',
        'modes': {'item': 'tax_per_item=YES: every line rounds each tax component on its own (per-line)',
                  'doc': 'tax_per_item=NO: invoice-level tax types round once per tax ledger (per-ledger, how Tally totals a ledger)'},
        'cases': CASES,
    }
    with open(path, 'w') as fh:
        json.dump(doc, fh, indent=2)
        fh.write('\n')
    print('wrote', len(CASES), 'cases to', os.path.normpath(path))


if __name__ == '__main__':
    sys.exit(main())
