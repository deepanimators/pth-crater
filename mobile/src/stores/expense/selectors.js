import {isEmpty} from '@/constants';
import {createSelector} from 'reselect';

const formatExpenseItems = (expenses, currency) => {
  if (isEmpty(expenses)) {
    return [];
  }
  return expenses.map(expense => {
    const {
      customer,
      formatted_expense_date,
      amount,
      expense_category,
      currency: expenseCurrency
    } = expense;
    const categoryName = expense_category?.name ?? '';

    return {
      title: categoryName
        ? categoryName[0].toUpperCase() + categoryName.slice(1)
        : '',
      subtitle: {title: customer?.name ?? ''},
      amount,
      // an expense can be booked in its own currency
      currency: expenseCurrency ?? currency,
      rightSubtitle: formatted_expense_date,
      fullItem: expense
    };
  });
};

export const expenseSelector = createSelector(
  [
    state => state?.expense?.expenses,
    state => state?.company?.selectedCompanyCurrency
  ],
  (expenses, currency) => formatExpenseItems(expenses, currency)
);

export const loadingSelector = createSelector(
  state => state?.expense,
  store => ({
    isSaving: store?.isSaving,
    isDeleting: store?.isDeleting,
    isLoading: store?.isLoading
  })
);
