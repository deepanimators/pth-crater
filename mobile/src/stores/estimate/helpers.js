import t from 'locales/use-translation';
import {PermissionService} from '@/services';
import {routes} from '@/navigation';
import {
  ESTIMATE_ACTIONS,
  MARK_AS_ACCEPT,
  MARK_AS_REJECT,
  MARK_AS_SENT
} from './types';
import moment from 'moment';

export const EDIT_ESTIMATE_ACTIONS = (
  markAs = '',
  isAllowToEdit,
  isAllowToDelete
) => {
  const markAsSent = [
    {
      label: t('estimates.actions.mark_as_sent'),
      value: ESTIMATE_ACTIONS.MARK_AS_SENT
    }
  ];

  const markAsAccept = [
    {
      label: t('estimates.actions.mark_as_accepted'),
      value: ESTIMATE_ACTIONS.MARK_AS_ACCEPTED
    }
  ];

  const markAsReject = [
    {
      label: t('estimates.actions.mark_as_rejected'),
      value: ESTIMATE_ACTIONS.MARK_AS_REJECTED
    }
  ];

  const deleteAction = [
    {
      label: t('estimates.actions.delete'),
      value: ESTIMATE_ACTIONS.DELETE
    }
  ];

  const sendEstimate = {
    label: t(
      markAs === MARK_AS_SENT
        ? 'estimates.actions.resend_estimate'
        : 'estimates.actions.send_estimate'
    ),
    value: ESTIMATE_ACTIONS.SEND
  };

  let actions = [];

  if (PermissionService.isAllowToView(routes.MAIN_INVOICES)) {
    actions.push({
      label: t('estimates.actions.convert_to_invoice'),
      value: ESTIMATE_ACTIONS.CONVERT_TO_INVOICE
    });
  }

  if (PermissionService.isAllowToSend(routes.CREATE_ESTIMATE)) {
    actions = [...actions, sendEstimate];
  }

  let items = [];

  if (markAs === MARK_AS_SENT) {
    items = [...markAsAccept, ...markAsReject];
  } else if (markAs === MARK_AS_ACCEPT) {
    items = [...markAsSent, ...markAsReject];
  } else if (markAs === MARK_AS_REJECT) {
    items = [...markAsSent, ...markAsAccept];
  } else {
    items = [...markAsSent, ...markAsAccept, ...markAsReject];
  }

  if (!PermissionService.isAllowToSend(routes.CREATE_ESTIMATE)) {
    items = items.filter(o => o.value !== ESTIMATE_ACTIONS.MARK_AS_SENT);
  }

  if (!isAllowToEdit) {
    items = items.filter(
      o =>
        o.value !== ESTIMATE_ACTIONS.MARK_AS_ACCEPTED &&
        o.value !== ESTIMATE_ACTIONS.MARK_AS_REJECTED
    );
  }

  return isAllowToDelete
    ? [...actions, ...items, ...deleteAction]
    : [...actions, ...items];
};

// Default expiry date: today + the company's `estimate_expiry_date_days` setting (falls back to 7 days)
export const defaultDays = (settings, key) => {
  const days = parseInt(settings?.[key], 10);
  return isNaN(days) || days < 0 ? 7 : days;
};

export const initialValues = (templates, settings) => {
  return {
    expiry_date: moment().add(defaultDays(settings, 'estimate_expiry_date_days'), 'days'),
    estimate_date: moment(),
    discount_type: 'fixed',
    discount: 0,
    taxes: [],
    template_name: templates ? templates?.[0]?.name : null,
    notes: null,
    estimate_number: null,
    customer_id: null
  };
};
