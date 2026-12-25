// Mobile locale parity (port of scripts/i18n-check.py) + translation service behaviour.
const fs = require('fs');
const path = require('path');

const dir = path.join(__dirname, '../src/locales');
const files = fs.readdirSync(dir).filter(f => f.endsWith('.json') && f !== 'package.json');
const flat = (node, prefix = '', out = {}) => {
  Object.keys(node).forEach(k => {
    const v = node[k];
    if (v && typeof v === 'object' && !Array.isArray(v)) flat(v, prefix + k + '.', out);
    else out[prefix + k] = v;
  });
  return out;
};
const en = flat(JSON.parse(fs.readFileSync(path.join(dir, 'en.json'), 'utf8')));

describe('mobile locale parity', () => {
  it('en.json is non-empty', () => expect(Object.keys(en).length).toBeGreaterThan(100));

  it.each(files.filter(f => f !== 'en.json'))('%s has every key of en.json', file => {
    const loc = flat(JSON.parse(fs.readFileSync(path.join(dir, file), 'utf8')));
    const missing = Object.keys(en).filter(k => !(k in loc));
    expect(missing.slice(0, 20)).toEqual([]);
  });

  it('every locale file is registered in use-translation.js', () => {
    const src = fs.readFileSync(path.join(dir, 'use-translation.js'), 'utf8');
    const registered = [...src.matchAll(/from '\.\/(\w+)\.json'/g)].map(m => m[1]);
    expect(files.map(f => f.replace('.json', '')).filter(c => !registered.includes(c))).toEqual([]);
  });
});

describe('translation service', () => {
  it('translates, switches locale and falls back to English', () => {
    const {TranslationService} = require('locales/use-translation');
    const t = TranslationService.t;
    expect(t('login.invalid')).toBe(en['login.invalid']);
    TranslationService.setLocale('fr');
    const fr = flat(JSON.parse(fs.readFileSync(path.join(dir, 'fr.json'), 'utf8')));
    expect(t('login.invalid')).toBe(fr['login.invalid']);
    TranslationService.setLocale('xx');
    expect(t('login.invalid')).toBe(en['login.invalid']);
    TranslationService.setLocale('en');
  });

  it('interpolates {{placeholders}} / %{placeholders}', () => {
    const {TranslationService} = require('locales/use-translation');
    const key = Object.keys(en).find(k => /%\{\w+\}|\{\{\w+\}\}/.test(String(en[k])));
    if (!key) return;
    const name = (String(en[key]).match(/%\{(\w+)\}|\{\{(\w+)\}\}/) || []).slice(1).find(Boolean);
    expect(TranslationService.t(key, {[name]: 'ZZZ'})).toContain('ZZZ');
  });
});
