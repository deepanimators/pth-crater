import {getError} from '@/validator';

export const loginValidator = (values, props) => {
  const errors = {};
  const {username, password, otp} = values;

  errors.username = getError(username, ['required', 'emailFormat']);
  errors.password = getError(password, ['required', 'minCharacterRequired'], {
    minCharacter: 8
  });

  if (props?.mfaRequired) {
    errors.otp = getError(otp, ['required']);
  }

  return errors;
};

export const forgotPasswordValidator = values => {
  const errors = {};
  const {email} = values;

  errors.email = getError(email, ['required', 'emailFormat']);

  return errors;
};
