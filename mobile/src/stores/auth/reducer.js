import * as types from './types';

const initialState = {
  idToken: null,
  isLogin: false,
  mfaRequired: false
};

export default function authReducer(state = initialState, action) {
  const {payload, type} = action;

  switch (type) {
    case types.LOGIN_SUCCESS:
      return {...state, isLogin: true, mfaRequired: false};

    case types.MFA_REQUIRED:
      return {...state, mfaRequired: true};

    case types.MFA_CANCEL:
      return {...state, mfaRequired: false};

    case types.LOGOUT_SUCCESS:
      return {...state, isLogin: false, mfaRequired: false};

    case types.PING_SUCCESS:
      return {...state, isLogin: false};

    case types.SAVE_ID_TOKEN:
      return {...state, idToken: payload};

    default:
      return state;
  }
}
