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

function total() {
  let selectedItems = calculationRefs?.props?.selectedItems;
  let subTotal = 0;

  if (isEmpty(selectedItems)) {
    return subTotal;
  }

  selectedItems.map(val => (subTotal += toNumber(val?.total)));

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
  return (toNumber(tax) * toNumber(totalAmount())) / 100;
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
    discountPrice = (toNumber(discount) * total()) / 100;
  } else {
    discountPrice = toNumber(discount) * 100;
  }

  return discountPrice;
}

function itemTotalTaxes() {
  let selectedItems = calculationRefs?.props?.selectedItems;
  let taxes = [];

  if (isBillOfSupplyForm() || isEmpty(selectedItems)) {
    return [];
  }

  selectedItems.map(val => {
    val.taxes &&
      val.taxes.filter(tax => {
        let hasSame = false;
        const {tax_type_id, id} = tax;
        const amount = toNumber(tax.amount);

        taxes = taxes.map(tax2 => {
          if (`${tax_type_id || id}` === `${tax2.tax_type_id}`) {
            hasSame = true;
            return {
              ...tax2,
              amount: amount + toNumber(tax2.amount),
              tax_type_id: tax2.tax_type_id
            };
          }
          return tax2;
        });

        if (!hasSame) {
          taxes.push({...tax, tax_type_id: tax_type_id || id});
        }
      });
  });

  return taxes;
}

function subTotal() {
  let tax = 0;
  itemTotalTaxes().filter(val => (tax += toNumber(val?.amount)));
  return total() + tax - totalDiscount();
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
  return (toNumber(tax) * toNumber(subTotal())) / 100;
};

const totalAmount = () => subTotal() + tax();

const finalAmount = () => totalAmount() + CompoundTax();

export {
  isBillOfSupplyCustomer,
  total,
  tax,
  CompoundTax,
  getCompoundTaxValue,
  subTotal,
  itemTotalTaxes,
  totalDiscount,
  getTaxValue,
  getTaxName,
  totalAmount,
  finalAmount,
  getItemList
};
