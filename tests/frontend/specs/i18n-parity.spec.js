// Port of scripts/i18n-check.py: every locale must contain every key of en.json (web + mobile).
import { describe, it, expect } from 'vitest'
import { readdirSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

import baseline from '../fixtures/placeholder-baseline.json'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const TARGETS = { web: 'resources/scripts/locales', mobile: 'mobile/src/locales' }

function flat(node, prefix = '', out = {}) {
  for (const [k, v] of Object.entries(node)) {
    if (v && typeof v === 'object' && !Array.isArray(v)) flat(v, prefix + k + '.', out)
    else out[prefix + k] = v
  }
  return out
}

for (const [label, rel] of Object.entries(TARGETS)) {
  const dir = path.join(root, rel)
  const files = readdirSync(dir).filter((f) => f.endsWith('.json') && f !== 'package.json')
  const en = flat(JSON.parse(readFileSync(path.join(dir, 'en.json'), 'utf8')))

  describe(`i18n parity (${label})`, () => {
    it('en.json is non-empty', () => expect(Object.keys(en).length).toBeGreaterThan(100))

    it.each(files.filter((f) => f !== 'en.json'))('%s parses and has every en key', (file) => {
      const loc = flat(JSON.parse(readFileSync(path.join(dir, file), 'utf8')))
      const missing = Object.keys(en).filter((k) => !(k in loc))
      expect(missing.slice(0, 20), `${missing.length} keys missing in ${file}`).toEqual([])
    })

    // en placeholders ({name}) must survive translation. Pre-existing drift is frozen in
    // fixtures/placeholder-baseline.json (e.g. es "{días}" instead of "{days}"); only NEW drift fails.
    it.each(files.filter((f) => f !== 'en.json'))('%s: no new placeholder drift vs en', (file) => {
      const loc = flat(JSON.parse(readFileSync(path.join(dir, file), 'utf8')))
      const ph = (s) => new Set(s.match(/\{[A-Za-z_]+\}/g) || [])
      const bad = Object.keys(en).filter((k) => {
        if (typeof en[k] !== 'string' || typeof loc[k] !== 'string') return false
        const l = ph(loc[k])
        return ![...ph(en[k])].every((p) => l.has(p))
      })
      const known = baseline[`${label}:${file}`] || []
      expect(bad.filter((k) => !known.includes(k))).toEqual([])
    })
  })
}

describe('i18n: known placeholder drift (documented, not failing)', () => {
  it('baseline is tracked so fixes shrink it', () => {
    const n = Object.values(baseline).reduce((a, v) => a + v.length, 0)
    expect(n).toBeGreaterThan(0)
  })
})

describe('i18n: web locale registry (locales.js)', () => {
  const src = readFileSync(path.join(root, 'resources/scripts/locales/locales.js'), 'utf8')
  const imported = [...src.matchAll(/from '\.\/([\w-]+)\.json'/g)].map((m) => m[1])
  const files = readdirSync(path.join(root, TARGETS.web)).filter((f) => f.endsWith('.json')).map((f) => f.replace('.json', ''))

  it('imports only existing files', () => imported.forEach((c) => expect(files).toContain(c)))
  // FINDING: these JSON files are complete (parity test above) but never imported by locales.js, so users
  // cannot select them. Update this list when they get registered (the test then tells you to shrink it).
  const KNOWN_UNREGISTERED = ['fa', 'fi', 'hi', 'id', 'lt', 'pt', 'ro', 'ru', 'sl', 'tr', 'zh']
  it('locale files not registered in locales.js are exactly the known list', () => {
    expect(files.filter((f) => !imported.includes(f)).sort()).toEqual(KNOWN_UNREGISTERED)
  })
})
