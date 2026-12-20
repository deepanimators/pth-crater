import * as InvoicesAction from 'stores/invoice/actions';
import * as EstimatesAction from 'stores/estimate/actions';
import * as RecurringInvoicesAction from 'stores/recurring-invoice/actions';
import * as itemAction from './actions';

export const itemActions = {
  item: {
    addItem: itemAction.addItem,
    setItems: itemAction.updateItem,
    removeItem: itemAction.removeItem
  },
  invoice: {
    addItem: InvoicesAction.addInvoiceItem,
    setItems: InvoicesAction.setInvoiceItems,
    removeItem: InvoicesAction.removeInvoiceItem
  },
  estimate: {
    addItem: EstimatesAction.addEstimateItem,
    setItems: EstimatesAction.setEstimateItems,
    removeItem: EstimatesAction.removeEstimateItem
  },
  recurring_invoice: {
    addItem: RecurringInvoicesAction.addRecurringInvoiceItem,
    setItems: RecurringInvoicesAction.setRecurringInvoiceItems,
    removeItem: RecurringInvoicesAction.removeRecurringInvoiceItem
  }
};

/**
 * Saved item taxes can reference a tax type of another company (the same bug
 * the web item row had) or arrive with numeric strings (Postgres decimals).
 * Re-resolve every saved tax against the CURRENT company's tax types: first
 * by id, then by name + percent; otherwise keep it exactly as stored.
 */
export const reconcileTaxes = (taxes, taxTypes) => {
  const types = (taxTypes ?? []).map(type => type?.fullItem ?? type);

  return (taxes ?? []).map(tax => {
    const typeId = tax?.tax_type_id ?? tax?.id;
    const percent = Number(tax?.percent);

    if (types.some(type => `${type?.id}` === `${typeId}`)) {
      return {...tax, percent, tax_type_id: typeId};
    }

    const match = types.find(
      type =>
        `${type?.name}`.trim().toLowerCase() ===
          `${tax?.name}`.trim().toLowerCase() && Number(type?.percent) === percent
    );

    return match
      ? {...tax, percent, tax_type_id: match.id, name: match.name}
      : {...tax, percent};
  });
};

export const toNumber = value => {
  const number = Number(value);
  return isNaN(number) ? 0 : number;
};
