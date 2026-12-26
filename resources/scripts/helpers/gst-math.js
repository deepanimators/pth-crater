// Money arithmetic of the invoice / estimate forms, in MINOR units (paise), following Tally Prime:
//  - amount = round_half_up(qty * rate), discounts and every tax ledger amount are whole paise
//  - a discount on the whole document reduces the value tax is charged on (apportioned to the lines by value,
//    last line takes the remainder: identical to the server BillCalculator::taxableBases and GstSalesReader)
// Kept free of Vue so tests/frontend can run the exact same code. The mobile twin is
// mobile/src/components/final-amount/final-amount-calculation.js.

// round half up without binary float drift (1.005 * 100 = 100.49999999999999 must still give 101): same idea as
// PHP's round(), which pre-rounds to 15 significant digits
export const roundMoney = (value) => {
  const n = Number(value)
  if (!isFinite(n)) {
    return 0
  }
  return Math.round(Number(n.toPrecision(15)))
}

export const lineSubtotal = (price, quantity) =>
  roundMoney((Number(price) || 0) * (Number(quantity) || 0))

// percentage -> % of base; anything else -> a fixed amount already in minor units
export const discountValue = (base, type, value) =>
  type === 'percentage'
    ? roundMoney((base * (Number(value) || 0)) / 100)
    : Math.min(base, roundMoney(Number(value) || 0))

// tax ledger amount on a base. Compound taxes apply on base + the simple taxes.
export const taxAmount = (base, percent, compound = false, simpleTaxes = 0) => {
  const p = Number(percent) || 0
  const b = Number(base) || 0
  if (!b || !p) {
    return 0
  }
  return roundMoney(((compound ? b + (Number(simpleTaxes) || 0) : b) * p) / 100)
}

// value each line is taxed on once the document discount is taken off ($net = sum(totals) - discount)
export const taxableBases = (totals, net) => {
  const list = totals.map((t) => Number(t) || 0)
  const sum = list.reduce((a, b) => a + b, 0)
  if (sum <= 0 || net === sum) {
    return list
  }
  let allocated = 0
  return list.map((t, i) => {
    const v = i === list.length - 1 ? net - allocated : roundMoney((t * net) / sum)
    allocated += v
    return v
  })
}
