// Display-only totals for purchase documents (the server recomputes everything).
// All amounts here are MINOR units (paise). total = sub_total - discount + taxes shown.
// Tax is charged on the item total less the item's share of the document discount (Tally taxes the discounted value;
// same apportioning as the server BillCalculator).
import { roundMoney, taxableBases } from './gst-math'

export function computeTotals(items, taxTypes, discountType, discount) {
  const typeById = {}
  ;(taxTypes || []).forEach((t) => (typeById[t.id] = t))

  const taxMap = {}
  let subTotal = 0
  let taxTotal = 0

  const rows = (items || []).map((item) => {
    const gross = roundMoney(
      (Number(item.quantity) || 0) * (Number(item.price) || 0) * 100
    )
    const d = Number(item.discount) || 0
    const discountVal =
      item.discount_type === 'percentage'
        ? Math.round((gross * d) / 100)
        : Math.min(gross, Math.round(d * 100))
    const total = gross - discountVal

    subTotal += total

    return { total, tax: 0 }
  })

  const dv = Number(discount) || 0
  const discountVal =
    discountType === 'percentage'
      ? Math.round((subTotal * dv) / 100)
      : Math.min(subTotal, Math.round(dv * 100))

  const bases = taxableBases(
    rows.map((r) => r.total),
    subTotal - discountVal
  )

  ;(items || []).forEach((item, i) => {
    let rowTax = 0
    ;(item.taxes || []).forEach((tax) => {
      const type = typeById[tax.id] || tax
      const percent = Number(type.percent) || 0
      const amount = roundMoney((bases[i] * percent) / 100)
      rowTax += amount
      const key = type.name + '|' + percent
      if (!taxMap[key]) taxMap[key] = { name: type.name, percent, amount: 0 }
      taxMap[key].amount += amount
    })
    rows[i].tax = rowTax
    taxTotal += rowTax
  })

  return {
    rows,
    subTotal,
    discountVal,
    taxes: Object.values(taxMap),
    tax: taxTotal,
    total: subTotal - discountVal + taxTotal,
  }
}

// Frontend row -> API row (prices/discounts in minor units, tax ids with ITC flag).
export function itemsToPayload(items, itc = true) {
  return items.map((item) => ({
    name: item.name,
    description: item.description || null,
    quantity: Number(item.quantity),
    price: Math.round(Number(item.price) * 100),
    discount_type: item.discount_type,
    discount:
      item.discount_type === 'percentage'
        ? Number(item.discount) || 0
        : Math.round((Number(item.discount) || 0) * 100),
    expense_category_id: item.expense_category_id || null,
    taxes: (item.taxes || []).map((t) => ({
      tax_type_id: t.tax_type_id || t.id,
      itc_eligible: itc,
    })),
  }))
}

// API row -> frontend row (minor units -> major units for the money inputs).
export function itemsFromApi(items) {
  return (items || []).map((item) => ({
    key: Math.random().toString(36).slice(2),
    name: item.name,
    description: item.description || '',
    quantity: Number(item.quantity),
    price: Number(item.price) / 100,
    discount_type: item.discount_type || 'fixed',
    discount:
      (item.discount_type || 'fixed') === 'percentage'
        ? Number(item.discount) || 0
        : (Number(item.discount) || 0) / 100,
    expense_category_id: item.expense_category_id || null,
    taxes: (item.taxes || []).map((t) => ({
      id: t.tax_type_id,
      tax_type_id: t.tax_type_id,
      name: t.name,
      percent: t.percent,
      tax_name: `${t.name} (${Number(t.percent)}%)`,
    })),
  }))
}

export function blankItem() {
  return {
    key: Math.random().toString(36).slice(2),
    name: '',
    description: '',
    quantity: 1,
    price: 0,
    discount_type: 'fixed',
    discount: 0,
    expense_category_id: null,
    taxes: [],
  }
}
