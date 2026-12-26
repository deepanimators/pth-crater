#!/usr/bin/env python3
"""Seeded random invoices for the web / mobile / server consistency test (docs/fixtures/random-docs-200.json).

Same case schema and the same exact-fraction rules (scripts/gst-tally-reference.py calc(): R1-R5) as the Tally corpus, so the
three calculators can be asserted against one referee. Deterministic: seed 20261227, 200 documents, minor units (paise).

    python3 scripts/gst-random-docs.py        # rewrites docs/fixtures/random-docs-200.json
"""
import importlib.util
import json
import os
import random
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location('tally_ref', os.path.join(HERE, 'gst-tally-reference.py'))
ref = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ref)

SEED = 20261227
COUNT = 200
RATES = [0, 0.25, 3, 5, 12, 18, 28]
QTYS = [1, 1, 1, 2, 3, 5, 10, 0.5, 1.5, 2.25, 0.75, 12.5, 100]


def money(rng):
    pick = rng.random()
    if pick < 0.15:
        return rng.randint(1, 500)                 # tiny amounts: every rounding edge
    if pick < 0.7:
        return rng.randint(500, 500000)
    return rng.randint(500000, 25000000)


def discount(rng, gross_hint):
    pick = rng.random()
    if pick < 0.6:
        return None
    if pick < 0.8:
        return {'type': 'fixed', 'value': rng.randint(1, max(1, gross_hint // 2))}
    return {'type': 'percentage', 'value': rng.choice([1, 2.5, 5, 7.5, 10, 12.5, 15, 18, 20, 33.33, 0.5])}


def main():
    rng = random.Random(SEED)
    cases = []
    for n in range(COUNT):
        supply = rng.choice(['intra', 'inter'])
        single = rng.random() < 0.45                # single-rate documents can also be run in per-ledger (doc) mode
        base_rate = rng.choice(RATES)
        items = []
        for _ in range(rng.randint(1, 5)):
            price = money(rng)
            qty = rng.choice(QTYS)
            it = {'qty': qty, 'price': price, 'rate': base_rate if single else rng.choice(RATES)}
            d = discount(rng, int(price * qty))
            if d:
                it['disc'] = d
            if it['rate'] == 28 and rng.random() < 0.2:
                it['cess'] = rng.choice([1, 5, 12, 15])
            items.append(it)
        if single:
            for it in items:
                it.pop('cess', None)
            cess = rng.choice([0, 0, 0, 12])
            if base_rate == 28 and cess:
                for it in items:
                    it['cess'] = cess
        c = {'id': 'rnd_%04d' % (n + 1), 'title': 'random document %d' % (n + 1), 'rules': 'R1-R5', 'supply': supply, 'doc_type': 'INVOICE',
             'buyer': {'treatment': 'REGISTERED'}, 'date': '2026-12-10', 'items': items}
        dd = discount(rng, 10 ** 6)
        if dd and rng.random() < 0.5:
            c['doc_discount'] = dd
        exp = ref.calc(c)
        c.pop('_notes', None)
        c['expected'] = exp
        c['modes'] = ['item', 'doc'] if ('doc_taxes' in exp and exp['tax'] > 0) else ['item']
        cases.append(c)

    doc = {'version': 1, 'seed': SEED, 'count': COUNT,
           'description': '200 seeded random invoices; expected values from the exact-fraction reference of scripts/gst-tally-reference.py. '
                          'Run through the web calculator (vitest), the mobile calculator (jest) and the server recomputer (phpunit): all must agree.',
           'cases': cases}
    path = os.path.join(HERE, '..', 'docs', 'fixtures', 'random-docs-200.json')
    with open(path, 'w') as fh:
        json.dump(doc, fh, indent=1)
        fh.write('\n')
    both = sum(1 for c in cases if 'doc' in c['modes'])
    print('wrote %d documents (%d also in per-ledger mode) to %s' % (len(cases), both, os.path.normpath(path)))


if __name__ == '__main__':
    sys.exit(main())
