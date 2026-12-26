import { describe, it, expect, vi } from 'vitest'
import { computeTotals, itemsToPayload, itemsFromApi, blankItem } from '@/scripts/helpers/bill-totals'
import { parseEmails, isValidEmailList, isValidOptionalEmailList, defaultRecipients, recipientChoices, validateContacts } from '@/scripts/helpers/email-list'
import { sanitizeHtml } from '@/scripts/helpers/sanitize-html'
import * as sp from '@/scripts/helpers/statement-parser'
import { toMinor, fromMinor, fiscalRange } from '@/scripts/helpers/accounting'
import moment from 'moment'

describe('bill-totals (minor units, tax rows == total)', () => {
  const taxTypes = [{ id: 1, name: 'GST', percent: 18 }, { id: 2, name: 'Cess', percent: 5 }]
  it('computes rows, tax map and total consistently', () => {
    const r = computeTotals(
      [{ quantity: 2, price: 100, taxes: [{ id: 1 }, { id: 2 }], discount_type: 'fixed', discount: 0 }],
      taxTypes, 'fixed', 0
    )
    expect(r.subTotal).toBe(20000)
    expect(r.rows[0]).toEqual({ total: 20000, tax: 3600 + 1000 })
    expect(r.taxes.reduce((a, t) => a + t.amount, 0)).toBe(r.tax)
    expect(r.total).toBe(20000 + 4600)
  })
  it('item percentage discount and document discount', () => {
    const r = computeTotals([{ quantity: 1, price: 1000, discount_type: 'percentage', discount: 10, taxes: [{ id: 1 }] }], taxTypes, 'percentage', 10)
    expect(r.rows[0].total).toBe(90000)
    // the document discount (10% of 900.00 = 90.00) reduces the value tax is charged on (Tally): 18% of 810.00
    expect(r.rows[0].tax).toBe(14580)
    expect(r.discountVal).toBe(9000)
    expect(r.total).toBe(90000 - 9000 + 14580)
  })
  it('fixed discount cannot exceed gross', () => {
    const r = computeTotals([{ quantity: 1, price: 10, discount_type: 'fixed', discount: 50 }], [], 'fixed', 9999)
    expect(r.rows[0].total).toBe(0)
    expect(r.total).toBe(0)
  })
  it('same tax on two rows aggregates into one tax line', () => {
    const r = computeTotals([{ quantity: 1, price: 100, taxes: [{ id: 1 }] }, { quantity: 1, price: 50, taxes: [{ id: 1 }] }], taxTypes, 'fixed', 0)
    expect(r.taxes).toHaveLength(1)
    expect(r.taxes[0].amount).toBe(1800 + 900)
  })
  it('handles empty inputs', () => {
    expect(computeTotals(null, null, 'fixed', 0).total).toBe(0)
  })
  it('itemsToPayload converts to minor units and itemsFromApi reverses it', () => {
    const p = itemsToPayload([{ name: 'a', quantity: '2', price: '12.34', discount_type: 'fixed', discount: '1.5', taxes: [{ id: 1 }] }], false)
    expect(p[0]).toMatchObject({ quantity: 2, price: 1234, discount: 150, taxes: [{ tax_type_id: 1, itc_eligible: false }] })
    const back = itemsFromApi([{ name: 'a', quantity: 2, price: 1234, discount_type: 'fixed', discount: 150, taxes: [{ tax_type_id: 1, name: 'GST', percent: '18' }] }])
    expect(back[0].price).toBeCloseTo(12.34)
    expect(back[0].discount).toBeCloseTo(1.5)
    expect(back[0].taxes[0].tax_name).toBe('GST (18%)')
  })
  it('percentage discount is not scaled', () => {
    expect(itemsToPayload([{ quantity: 1, price: 1, discount_type: 'percentage', discount: 12 }])[0].discount).toBe(12)
  })
  it('blankItem defaults', () => {
    expect(blankItem()).toMatchObject({ quantity: 1, price: 0, taxes: [] })
  })
})

describe('email-list', () => {
  it('parseEmails splits on , ; and whitespace', () => {
    expect(parseEmails('a@b.co, c@d.co;e@f.co  g@h.co')).toHaveLength(4)
    expect(parseEmails(null)).toEqual([])
  })
  it('validators', () => {
    expect(isValidEmailList('a@b.co,c@d.co')).toBe(true)
    expect(isValidEmailList('')).toBe(false)
    expect(isValidEmailList('a@b')).toBe(false)
    expect(isValidOptionalEmailList('')).toBe(true)
    expect(isValidOptionalEmailList('bad')).toBe(false)
  })
  it('defaultRecipients dedupes case-insensitively and includes receive_emails contacts only', () => {
    const c = { email: 'A@x.co', contacts: [{ email: 'a@x.co', receive_emails: true }, { email: 'b@x.co', receive_emails: true }, { email: 'c@x.co', receive_emails: false }] }
    expect(defaultRecipients(c)).toBe('A@x.co, b@x.co')
    expect(defaultRecipients(null)).toBe('')
  })
  it('recipientChoices', () => {
    const c = { name: 'Co', contact_name: 'Bob', email: 'a@x.co', contacts: [{ name: 'D', email: 'A@x.co' }, { name: 'E', email: 'e@x.co' }] }
    expect(recipientChoices(c)).toEqual([{ name: 'Bob', email: 'a@x.co' }, { name: 'E', email: 'e@x.co' }])
  })
  it('validateContacts flags missing name, bad email and duplicates', () => {
    const m = { name: 'N', email: 'E', duplicate: 'D' }
    const r = validateContacts([{ name: '', email: 'a@x.co' }, { name: 'b', email: 'bad' }, { name: 'c', email: 'A@x.co' }, { name: 'd', email: 'ok@x.co' }], m)
    expect(r).toEqual({ 0: { name: 'N' }, 1: { email: 'E' }, 2: { email: 'D' } })
  })
})

describe('sanitize-html (XSS)', () => {
  it('strips scripts, event handlers and non-http links', () => {
    const out = sanitizeHtml('<p onclick="x()">hi<script>alert(1)</script><a href="javascript:alert(1)">l</a><img src=x onerror=alert(1)></p>')
    expect(out).not.toMatch(/script|onclick|javascript:|onerror|<img/i)
    expect(out).toContain('hi')
  })
  it('keeps safe http links and forces rel/target', () => {
    const out = sanitizeHtml('<a href="https://x.co" style="color:red">x</a>')
    expect(out).toContain('href="https://x.co"')
    expect(out).toContain('noopener')
    expect(out).not.toContain('style=')
  })
  it('unwraps unknown elements but keeps text; drops iframes/comments', () => {
    expect(sanitizeHtml('<div>a<iframe src="x"></iframe><!-- c --></div>')).toBe('a')
    expect(sanitizeHtml('')).toBe('')
  })
})

describe('statement-parser', () => {
  it('detectDelimiter', () => {
    expect(sp.detectDelimiter('a;b;c\n1;2;3')).toBe(';')
    expect(sp.detectDelimiter('a\tb\n1\t2')).toBe('\t')
    expect(sp.detectDelimiter('a,b\n1,2')).toBe(',')
  })
  it('parseCsv handles quotes, doubled quotes, embedded newlines', () => {
    const { rows } = sp.parseCsv('a,b\n"x, y","he said ""hi"""\n"l1\nl2",z', ',')
    expect(rows[1]).toEqual(['x, y', 'he said "hi"'])
    expect(rows[2]).toEqual(['l1\nl2', 'z'])
  })
  it('analyzeCsv -> rowsFromTable with debit/credit columns and footers skipped', () => {
    const csv = 'Bank X\nDate,Narration,Withdrawal Amt.,Deposit Amt.,Closing Balance\n01/04/2026,Rent,5000.00,,95000\n02/04/2026,Sales,,1200.50,96200.50\nTotal,,,,\n'
    const a = sp.analyzeCsv(csv)
    expect(a.headerRow).toBe(1)
    expect(a.mapping).toMatchObject({ date: 0, description: 1, debit: 2, credit: 3, balance: 4 })
    const rows = sp.rowsFromTable(a.table, a.headerRow, a.mapping)
    expect(rows).toHaveLength(2)
    expect(rows[0]).toMatchObject({ debit: '5000.00' })
    expect(rows[1]).toMatchObject({ credit: '1200.50', balance: '96200.50' })
  })
  it('OFX detection and parse', () => {
    const ofx = '<OFX><STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20260105<TRNAMT>-250.00<FITID>1<NAME>Shop</STMTTRN></OFX>'
    expect(sp.isOfx(ofx)).toBe(true)
    expect(sp.isOfx('a,b')).toBe(false)
    const r = sp.parseOfx(ofx)
    expect(JSON.stringify(r)).toContain('250')
  })
  it('addOccurrences numbers identical lines across the file', () => {
    const r = sp.addOccurrences([{ date: 'd', description: 'x', amount: '1' }, { date: 'd', description: 'x', amount: '1' }, { date: 'd', description: 'x', amount: '1' }])
    expect(r.map((x) => x.occurrence)).toEqual([undefined, 1, 2])
  })
  it('makeBatches respects row and byte limits', () => {
    const rows = Array.from({ length: 1000 }, (_, i) => ({ date: '2026-01-01', description: 'row ' + i, amount: '1' }))
    const batches = sp.makeBatches(rows)
    expect(batches.flat()).toHaveLength(1000)
    batches.forEach((b) => {
      expect(b.length).toBeLessThanOrEqual(sp.MAX_BATCH_ROWS)
      expect(JSON.stringify(b).length).toBeLessThanOrEqual(sp.MAX_BATCH_BYTES)
    })
  })
  it('toISODate formats', () => {
    expect(sp.toISODate('2026-1-5')).toBe('2026-01-05')
    expect(sp.toISODate('5-Jan-26')).toBe('2026-01-05')
    expect(sp.toISODate('05/01/2026')).toBe('2026-01-05')
    expect(sp.toISODate('garbage')).toBeNull()
  })
  it('closingFromRows picks balance of the latest date', () => {
    expect(sp.closingFromRows([{ date: '02/01/2026', balance: '10' }, { date: '01/01/2026', balance: '5' }])).toEqual({ balance: '10', date: '2026-01-02' })
    expect(sp.closingFromRows([{ date: 'x' }])).toBeNull()
  })
})

describe('accounting money helpers', () => {
  it('toMinor / fromMinor round trip, commas, junk', () => {
    expect(toMinor('1,234.5')).toBe(123450)
    expect(toMinor('0.29')).toBe(29)
    expect(toMinor('1.005')).toBe(100) // FINDING: float rounding (1.005*100=100.4999..) rounds down; half-up would give 101
    expect(toMinor('abc')).toBe(0)
    expect(toMinor('')).toBe(0)
    expect(toMinor(null)).toBe(0)
    expect(fromMinor(123450)).toBe('1234.50')
    expect(fromMinor(0)).toBe('')
  })
  it('fiscalRange uses company fiscal_year start month', async () => {
    const { useCompanyStore } = await import('@/scripts/admin/stores/company')
    const c = useCompanyStore()
    c.selectedCompanySettings = { fiscal_year: '4-3' }
    expect(fiscalRange(moment('2026-02-10'))).toEqual(['2025-04-01', '2026-03-31'])
    expect(fiscalRange(moment('2026-05-10'))).toEqual(['2026-04-01', '2027-03-31'])
    c.selectedCompanySettings = { fiscal_year: '1-12' }
    expect(fiscalRange(moment('2026-05-10'))).toEqual(['2026-01-01', '2026-12-31'])
  })
})
