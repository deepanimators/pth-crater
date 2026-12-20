import {getError} from '@/validator';
import {isValidEmailList, isValidOptionalEmailList} from 'stores/customer/helpers';

const rules = values => {
  const errors = {};
  const {from, to, cc, subject, body} = values;

  errors.from = getError(from, ['required', 'emailFormat']);

  // "to" / "cc" accept several addresses separated by comma, semicolon or
  // space (same as the web recipients input and the backend Recipients class)
  errors.to = getError(to, ['required']);
  if (!errors.to && !isValidEmailList(to)) {
    errors.to = 'validation.email';
  }

  if (cc && !isValidOptionalEmailList(cc)) {
    errors.cc = 'validation.email';
  }

  errors.subject = getError(subject, ['required']);

  errors.body = getError(body, ['required']);

  return errors;
};

export const validate = values => rules(values);

export const validateOnSubmit = values => {
  const errors = rules(values);
  let singleError = null;

  for (const key in errors) {
    if (errors[key]) {
      singleError = errors[key];
      break;
    }
  }

  return singleError;
};
