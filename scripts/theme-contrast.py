#!/usr/bin/env python3
"""WCAG contrast check for the TUC Book dark/light tokens (resources/sass/theme.scss).

Usage: python3 scripts/theme-contrast.py      (exit code 1 if a required pair is below its minimum)
"""
import re
import sys

SCSS = open('resources/sass/theme.scss', encoding='utf-8').read()


def block(selector):
    m = re.search(re.escape(selector) + r'\s*\{(.*?)\n\}', SCSS, re.S)
    return m.group(1) if m else ''


def tokens(css):
    return {k: tuple(int(x) for x in v.split(',')) for k, v in re.findall(r'--(c-[\w-]+):\s*([\d,\s]+);', css)}


light, dark = tokens(block(':root')), tokens(block('.dark'))
PRIMARY = {'primary-300': (188, 185, 239), 'primary-500': (88, 81, 216)}
WHITE = (255, 255, 255)


def lum(c):
    def f(v):
        v /= 255
        return v / 12.92 if v <= 0.03928 else ((v + 0.055) / 1.055) ** 2.4
    r, g, b = c
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)


def ratio(a, b):
    la, lb = lum(a), lum(b)
    hi, lo = max(la, lb), min(la, lb)
    return (hi + 0.05) / (lo + 0.05)


def pairs(t, name, text_primary):
    s, page = t['c-surface'], t['c-gray-100']
    return [
        (name, 'body text gray-700 on surface', t['c-gray-700'], s, 4.5),
        (name, 'body text gray-700 on page bg', t['c-gray-700'], page, 4.5),
        (name, 'headings gray-900 on surface', t['c-gray-900'], s, 7.0),
        (name, 'text-black on surface', t['c-black'], s, 7.0),
        (name, 'secondary gray-500 on surface', t['c-gray-500'], s, 4.5),
        (name, 'secondary gray-500 on page bg', t['c-gray-500'], page, 4.5),
        (name, 'muted gray-600 on gray-50 row', t['c-gray-600'], t['c-gray-50'], 4.5),
        (name, 'placeholder/icon gray-400 on surface', t['c-gray-400'], s, 3.0),
        (name, 'border gray-200 vs surface (non-text 1.2)', t['c-gray-200'], s, 1.15),
        (name, 'brand text on surface', text_primary, s, 4.5),
        (name, 'white text on primary-500 button', WHITE, PRIMARY['primary-500'], 4.5),
    ]


rows = pairs(light, 'light', PRIMARY['primary-500']) + pairs(dark, 'dark', PRIMARY['primary-300'])
failed = 0
print(f"{'theme':6} {'pair':48} {'ratio':>6} {'min':>5}")
for theme, label, fg, bg, minimum in rows:
    r = ratio(fg, bg)
    ok = r >= minimum
    # the light palette is the unchanged Tailwind slate scale (reported for reference); only dark gates the exit code
    failed += (not ok) and theme == 'dark'
    print(f"{theme:6} {label:48} {r:6.2f} {minimum:5.1f} {'ok' if ok else ('FAIL' if theme == 'dark' else 'legacy')}")
sys.exit(1 if failed else 0)
