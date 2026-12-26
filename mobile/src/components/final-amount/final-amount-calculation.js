import {hasValue, isEmpty} from '@/constants';
import {calculationRefs} from 'stores/common/helpers';
import {toNumber} from 'stores/item/helper';

// Postgres returns decimals (percent) as strings and booleans as true/false
const isTruthy = value =>
  value === true || value === 1 || value === '1' || value === 'true';

// Bill of Supply customers never carry tax (the server enforces it too)
const isBillOfSupplyCustomer = customer =>
  customer?.document_type === 'BILL_OF_SUPPLY';

const isBillOfSupplyForm = () =>
  isBillOfSupplyCustomer(calculationRefs?.props?.formValues?.customer);

// Money is whole minor units (paise), rounded half up like Tally and like the web form (helpers/gst-math.js) and the
// server (BillCalculator): no binary float drift (1.005 * 100 must give 101).
const roundMoney = value => {
  const n = Number(value);
  return isFinite(n) ? Math.round(Number(n.toPrecision(15))) : 0;
};

// value each line is taxed on once the document discount is taken off: line i gets round(total_i * net / sum), the
// last line takes the remainder (same rule as the server and the web form)
const taxableBases = (totals, net) => {
  const sum = totals.reduce((a, b) => a + b, 0);
  if (sum <= 0 || net === sum) {
    return totals;
  }
  let allocated = 0;
  return totals.map((t, i) => {
    const v = i === totals.length - 1 ? net - allocated : roundMoney((t * net) / sum);
    allocated += v;
    return v;
  });
};

function total() {
  let selectedItems = calculationRefs?.props?.selectedItems;
  let subTotal = 0;

  if (isEmpty(selectedItems)) {
    return subTotal;
  }

  selectedItems.map(val => (subTotal += roundMoney(toNumber(val?.total))));

  return toNumber(subTotal);
}

function tax() {
  const {
    formValues: {taxes}
  } = calculationRefs?.props;

  let totalTax = 0;

  if (isBillOfSupplyForm() || isEmpty(taxes)) {
    return totalTax;
  }

  taxes.map(val => {
    if (!isTruthy(val.compound_tax)) {
      totalTax += getTaxValue(val?.percent ?? 0);
    }
  });

  return totalTax;
}

function getCompoundTaxValue(tax = 0) {
  return roundMoney((toNumber(tax) * toNumber(totalAmount())) / 100);
}

function CompoundTax() {
  const {
    formValues: {taxes}
  } = calculationRefs?.props;

  let totalTax = 0;

  if (isBillOfSupplyForm() || isEmpty(taxes)) {
    return totalTax;
  }

  taxes.map(val => {
    if (isTruthy(val?.compound_tax)) {
      totalTax += getCompoundTaxValue(val?.percent ?? 0);
    }
  });

  return totalTax;
}

function totalDiscount() {
  const {
    formValues: {discount = 0, discount_type = null}
  } = calculationRefs?.props;

  let discountPrice = 0;

  if (discount_type === 'percentage') {
    discountPrice = roundMoney((toNumber(discount) * total()) / 100);
  } else {
    discountPrice = Math.min(total(), roundMoney(toNumber(discount) * 100));
  }

  return discountPrice;
}

// Taxes of the items (tax per item), recomputed from the item totals so that the amount shown, saved and added to the
// total are whole paise per tax ledger and are charged on the item's share of the document discount (Tally taxes the
// discounted value). Returns one entry per item: [{...tax, amount}].
function itemsTaxLines(items, discount) {
  const list = items || [];
  const totals = list.map(val => roundMoney(toNumber(val?.total)));
  const sum = totals.reduce((a, b) => a + b, 0);
  const bases = taxableBases(totals, Math.max(0, sum - discount));

  return list.map((item, i) => {
    const taxes = (item?.taxes || []).filter(
      tax => tax && (tax.tax_type_id || tax.id)
    );
    let simple = 0;
    const amounts = taxes.map(tax => {
      if (isTruthy(tax.compound_tax)) {
        return null;
      }
      const amount = roundMoney((toNumber(tax.percent) * bases[i]) / 100);
      simple += amount;
      return amount;
    });

    return taxes.map((tax, n) => ({
      ...tax,
      amount:
        amounts[n] === null
          ? roundMoney((toNumber(tax.percent) * (bases[i] + simple)) / 100)
          : amounts[n]
    }));
  });
}

function itemTotalTaxes() {
  let selectedItems = calculationRefs?.props?.selectedItems;
  let taxes = [];

  if (isBillOfSupplyForm() || isEmpty(selectedItems)) {
    return [];
  }

  itemsTaxLines(selectedItems, totalDiscount()).forEach(lines =>
    lines.forEach(tax => {
      const {tax_type_id, id} = tax;
      const key = `${tax_type_id || id}`;
      const found = taxes.find(tax2 => `${tax2.tax_type_id}` === key);

      if (found) {
        found.amount += tax.amount;
      } else {
        taxes.push({...tax, tax_type_id: tax_type_id || id});
      }
    })
  );

  return taxes;
}

// sum of the item taxes (what the document `tax` field must include when tax is per item)
function itemTaxTotal() {
  return itemTotalTaxes().reduce((a, t) => a + toNumber(t.amount), 0);
}

// items ready to save: item `tax` and `taxes[].amount` agree with the document discount and the total
function itemsWithTaxes(items) {
  if (isEmpty(items)) {
    return items;
  }
  const bos = isBillOfSupplyForm();
  const lines = itemsTaxLines(items, totalDiscount());
  return items.map((item, i) => {
    if (bos || isEmpty(item?.taxes)) {
      return item;
    }
    const byKey = {};
    lines[i].forEach(t => (byKey[`${t.tax_type_id || t.id}`] = t.amount));
    return {
      ...item,
      tax: lines[i].reduce((a, t) => a + t.amount, 0),
      taxes: item.taxes.map(t =>
        byKey[`${t.tax_type_id || t.id}`] === undefined
          ? t
          : {...t, amount: byKey[`${t.tax_type_id || t.id}`]}
      )
    };
  });
}

// taxable value of the document: item totals less the document discount (item taxes are NOT part of it)
function subTotal() {
  return total() - totalDiscount();
}

function getTaxName(tax) {
  if (hasValue(tax?.name)) {
    return tax.name;
  }

  const {taxTypes} = calculationRefs?.props;
  let taxName = '';
  const type = taxTypes.filter(val => val.fullItem.id === tax.tax_type_id);

  if (type.length > 0) {
    taxName = type[0]['fullItem'].name;
  }
  return taxName;
}

function getItemList(items) {
  if (isEmpty(items)) {
    return [];
  }

  return items.map(item => {
    let {name, description, price, currency} = item;
    return {
      title: name,
      subtitle: {title: description},
      amount: price,
      currency,
      fullItem: item
    };
  });
}

const getTaxValue = (tax = 0) => {
  return roundMoney((toNumber(tax) * toNumber(subTotal())) / 100);
};

const totalAmount = () => subTotal() + itemTaxTotal() + tax();

const finalAmount = () => totalAmount() + CompoundTax();

export {
  roundMoney,
  isBillOfSupplyCustomer,
  total,
  tax,
  CompoundTax,
  getCompoundTaxValue,
  subTotal,
  itemTotalTaxes,
  itemTaxTotal,
  itemsWithTaxes,
  totalDiscount,
  getTaxValue,
  getTaxName,
  totalAmount,
  finalAmount,
  getItemList
};
