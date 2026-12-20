#!/usr/bin/env python3
"""Report locale keys missing versus en.json for the web app and the mobile app.

Usage: python3 scripts/i18n-check.py [--verbose]
Exits non-zero if any locale file is missing keys or fails to parse.
"""
import collections
import glob
import json
import os
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TARGETS = {
    'web': os.path.join(ROOT, 'resources/scripts/locales'),
    'mobile': os.path.join(ROOT, 'mobile/src/locales'),
}


def flat(node, prefix=''):
    out = collections.OrderedDict()
    for key, value in node.items():
        if isinstance(value, dict):
            out.update(flat(value, prefix + key + '.'))
        else:
            out[prefix + key] = value
    return out


def main():
    verbose = '--verbose' in sys.argv
    failed = False
    for label, folder in TARGETS.items():
        en_path = os.path.join(folder, 'en.json')
        if not os.path.exists(en_path):
            continue
        en = flat(json.load(open(en_path, encoding='utf-8'), object_pairs_hook=collections.OrderedDict))
        print('== %s (%d keys in en.json)' % (label, len(en)))
        for path in sorted(glob.glob(os.path.join(folder, '*.json'))):
            name = os.path.basename(path)
            if name in ('en.json', 'package.json'):
                continue
            try:
                loc = flat(json.load(open(path, encoding='utf-8'), object_pairs_hook=collections.OrderedDict))
            except ValueError as exc:
                print('  %-12s PARSE ERROR: %s' % (name, exc))
                failed = True
                continue
            missing = [k for k in en if k not in loc]
            same = [k for k in en if k in loc and loc[k] == en[k] and isinstance(en[k], str) and len(en[k]) > 25]
            status = 'ok' if not missing else 'MISSING %d' % len(missing)
            print('  %-12s %s%s' % (name, status, ('  (identical-to-English long strings: %d)' % len(same)) if same and verbose else ''))
            if missing:
                failed = True
                if verbose:
                    for key in missing:
                        print('      -', key)
    print('FAILED' if failed else 'All locales complete.')
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
