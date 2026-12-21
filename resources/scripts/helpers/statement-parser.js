/**
 * Bank statement parsing in the browser. The hosting edge rejects request bodies above ~64 KB, so a statement is
 * parsed here and posted to /accounting/bank-accounts/{id}/import in batches of at most MAX_BATCH_ROWS rows /
 * MAX_BATCH_BYTES bytes. Amounts stay exactly as the bank prints them (major units, "1,234.50", "500 Dr"):
 * the server normalises them.
 */

export const MAX_BATCH_ROWS = 400
export const MAX_BATCH_BYTES = 32000

export const FIELDS = [
  'date',
  'description',
  'debit',
  'credit',
  'amount',
  'balance',
  'reference',
]

const HEADER_PATTERNS = {
  date: [
    /^(txn|transaction|posting|post)\s*date$/i,
    /^date$/i,
    /^value\s*date$/i,
    /date/i,
  ],
  description: [
    /narration/i,
    /particulars/i,
    /description/i,
    /details/i,
    /remarks?/i,
    /memo/i,
  ],
  debit: [/withdrawal/i, /debit/i, /paid\s*out/i, /money\s*out/i, /^dr\.?$/i],
  credit: [/deposit/i, /credit/i, /paid\s*in/i, /money\s*in/i, /^cr\.?$/i],
  amount: [/^amount/i, /amount\s*\(/i, /^amt/i],
  balance: [/balance/i],
  reference: [/chq|cheque/i, /ref/i, /utr/i, /txn\s*id|transaction\s*id/i],
}

// ----------------------------------------------------------------- CSV

export function detectDelimiter(text) {
  const lines = text
    .split(/\r?\n/)
    .filter((l) => l.trim() !== '')
    .slice(0, 25)
  let best = ','
  let bestScore = -1

  for (const d of [',', ';', '\t', '|']) {
    const counts = lines.map((l) => l.split(d).length - 1)
    const withAny = counts.filter((c) => c > 0)
    if (!withAny.length) continue

    const max = Math.max(...counts)
    const common = counts.filter((c) => c === max).length
    const score = max * 2 + common

    if (score > bestScore) {
      bestScore = score
      best = d
    }
  }

  return best
}

/** RFC-4180 style parser (quotes, doubled quotes, newlines inside quotes). */
export function parseCsv(text, delimiter = null) {
  const d = delimiter || detectDelimiter(text)
  const rows = []
  let row = []
  let field = ''
  let quoted = false
  const src = text.replace(/^﻿/, '')

  for (let i = 0; i < src.length; i++) {
    const c = src[i]

    if (quoted) {
      if (c === '"') {
        if (src[i + 1] === '"') {
          field += '"'
          i++
        } else {
          quoted = false
        }
      } else {
        field += c
      }
    } else if (c === '"') {
      quoted = true
    } else if (c === d) {
      row.push(field)
      field = ''
    } else if (c === '\n' || c === '\r') {
      if (c === '\r' && src[i + 1] === '\n') i++
      row.push(field)
      field = ''
      if (row.some((x) => x.trim() !== '')) rows.push(row)
      row = []
    } else {
      field += c
    }
  }

  row.push(field)
  if (row.some((x) => x.trim() !== '')) rows.push(row)

  return { rows, delimiter: d }
}

export function detectMapping(headers) {
  const map = {}
  const used = new Set()

  // debit/credit first: "Withdrawal Amt." must not be mistaken for the single amount column
  for (const field of ['debit', 'credit', 'date', 'description', 'balance', 'amount', 'reference']) {
    for (const pattern of HEADER_PATTERNS[field]) {
      const idx = headers.findIndex((h, i) => !used.has(i) && pattern.test(String(h).trim()))

      if (idx !== -1) {
        map[field] = idx
        used.add(idx)
        break
      }
    }
  }

  return map
}

function looksLikeHeader(cells) {
  const map = detectMapping(cells)

  return (
    map.date !== undefined &&
    (map.description !== undefined || map.amount !== undefined) &&
    (map.amount !== undefined || map.debit !== undefined || map.credit !== undefined)
  )
}

/**
 * @returns {{table:string[][], headerRow:number, headers:string[], mapping:object, delimiter:string}}
 */
export function analyzeCsv(text, delimiter = null) {
  const { rows, delimiter: d } = parseCsv(text, delimiter)
  let headerRow = rows.findIndex((cells) => looksLikeHeader(cells))

  if (headerRow === -1) headerRow = 0

  const headers = (rows[headerRow] || []).map((h) => String(h).trim())

  return {
    table: rows,
    headerRow,
    headers,
    mapping: detectMapping(headers),
    delimiter: d,
  }
}

const hasDigit = (s) => /\d/.test(String(s || ''))

/** rows -> import rows using the (possibly user adjusted) column mapping. */
export function rowsFromTable(table, headerRow, mapping) {
  const out = []
  const get = (cells, field) => {
    const idx = mapping[field]

    if (idx === undefined || idx === null || idx === '') return ''

    return String(cells[idx] === undefined ? '' : cells[idx]).trim()
  }

  for (let i = headerRow + 1; i < table.length; i++) {
    const cells = table[i]
    const date = get(cells, 'date')

    // footer / summary lines have no date
    if (!date || !hasDigit(date)) continue

    const row = { date, description: get(cells, 'description') }
    const debit = get(cells, 'debit')
    const credit = get(cells, 'credit')
    const amount = get(cells, 'amount')

    if (mapping.amount !== undefined && mapping.amount !== '' && amount) {
      row.amount = amount
    } else {
      if (debit) row.debit = debit
      if (credit) row.credit = credit
    }

    if (row.amount === undefined && row.debit === undefined && row.credit === undefined) continue

    const balance = get(cells, 'balance')
    const reference = get(cells, 'reference')

    if (balance) row.balance = balance
    if (reference) row.external_id = reference

    out.push(row)
  }

  return out
}

// ----------------------------------------------------------------- OFX / QFX

export function isOfx(text) {
  return /<OFX>|<STMTTRN>/i.test(text)
}

function ofxDate(v) {
  const m = String(v || '').match(/^(\d{4})(\d{2})(\d{2})/)

  return m ? `${m[1]}-${m[2]}-${m[3]}` : ''
}

export function parseOfx(text) {
  const rows = []
  const blocks = text.match(/<STMTTRN>[\s\S]*?(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>|$)/gi) || []

  for (const block of blocks) {
    const tag = (name) => {
      const m = block.match(new RegExp(`<${name}>([^<\\r\\n]*)`, 'i'))

      return m ? m[1].trim() : ''
    }

    const date = ofxDate(tag('DTPOSTED'))
    const amount = tag('TRNAMT')

    if (!date || amount === '') continue

    const name = tag('NAME')
    const memo = tag('MEMO')
    const description = [name, memo].filter((x, i, a) => x && a.indexOf(x) === i).join(' - ')
    const row = { date, description: description || tag('TRNTYPE'), amount }
    const fitid = tag('FITID')

    if (fitid) row.external_id = fitid

    rows.push(row)
  }

  const bal = text.match(/<LEDGERBAL>[\s\S]*?<BALAMT>([^<\r\n]*)[\s\S]*?<DTASOF>([^<\r\n]*)/i)

  return {
    rows,
    closingBalance: bal ? bal[1].trim() : null,
    closingDate: bal ? ofxDate(bal[2]) : null,
  }
}

// ----------------------------------------------------------------- batching

/** identical lines (same day / amount / text) are real: number them across the WHOLE file before batching. */
export function addOccurrences(rows) {
  const seen = {}

  return rows.map((r) => {
    const key = [r.date, r.description, r.amount, r.debit, r.credit].join('|')
    const n = seen[key] === undefined ? 0 : seen[key] + 1
    seen[key] = n

    return n > 0 ? { ...r, occurrence: n } : r
  })
}

export function makeBatches(rows) {
  const batches = []
  let current = []
  let bytes = 2

  for (const row of rows) {
    const size = JSON.stringify(row).length + 1

    if (current.length >= MAX_BATCH_ROWS || bytes + size > MAX_BATCH_BYTES) {
      batches.push(current)
      current = []
      bytes = 2
    }

    current.push(row)
    bytes += size
  }

  if (current.length) batches.push(current)

  return batches
}

const MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, oct: 10, nov: 11, dec: 12 }

/** best-effort ISO date of a printed statement date (dd/mm/yyyy, dd-mm-yy, 5-Jan-26, yyyy-mm-dd) or null. */
export function toISODate(value) {
  const v = String(value || '').trim()
  let m = v.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})/)

  if (m) return `${m[1]}-${m[2].padStart(2, '0')}-${m[3].padStart(2, '0')}`

  m = v.match(/^(\d{1,2})[-/. ]([A-Za-z]{3})[A-Za-z]*[-/. ](\d{2,4})/)
  if (m && MONTHS[m[2].toLowerCase()]) {
    const y = m[3].length === 2 ? `20${m[3]}` : m[3]

    return `${y}-${String(MONTHS[m[2].toLowerCase()]).padStart(2, '0')}-${m[1].padStart(2, '0')}`
  }

  m = v.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{2,4})/)
  if (m) {
    const y = m[3].length === 2 ? `20${m[3]}` : m[3]

    return `${y}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`
  }

  return null
}

/** closing balance printed on the statement: balance of the latest dated line (file order breaks ties). */
export function closingFromRows(rows) {
  const withBalance = rows.filter((r) => r.balance)

  if (!withBalance.length) return null

  const first = withBalance[0]
  const last = withBalance[withBalance.length - 1]
  const a = toISODate(first.date)
  const b = toISODate(last.date)
  const pick = a && b && a > b ? first : last

  return { balance: pick.balance, date: toISODate(pick.date) }
}
