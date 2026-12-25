import {connect} from 'react-redux';
import {reduxForm} from 'redux-form';
import Login from './login';
import {commonSelector} from 'stores/common/selectors';
import {LOGIN_FORM} from 'stores/auth/types';
import {loginValidator as validate} from 'stores/auth/validator';
import {
  biometryTypeSelector,
  currentUserEmailSelector,
  mfaRequiredSelector
} from 'stores/auth/selectors';

const mapStateToProps = state => ({
  biometryAuthType: biometryTypeSelector(state),
  mfaRequired: mfaRequiredSelector(state),
  ...commonSelector(state),
  initialValues: {
    username: currentUserEmailSelector(state),
    password: '',
    otp: ''
  }
});

const LoginForm = reduxForm({form: LOGIN_FORM, validate})(Login);

export const LoginContainer = connect(mapStateToProps)(LoginForm);
