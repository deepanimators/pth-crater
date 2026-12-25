import * as types from './types';

/**
 * Login
 * @param params
 * @param onResult
 * @returns {{type: string, payload: *}}
 */
export function login(params, onResult) {
  return {
    type: types.LOGIN,
    payload: {params, onResult}
  };
}

/**
 * Biometry login
 * @param payload
 * @returns {{type: string, payload: *}}
 */
export function biometryAuthLogin(payload) {
  return {
    type: types.BIOMETRY_AUTH_LOGIN,
    payload
  };
}

/**
 * Login success
 * @param payload
 * @returns {{type: string, payload: *}}
 */
export function loginSuccess() {
  return {
    type: types.LOGIN_SUCCESS,
    payload: null
  };
}

/**
 * The account has two-factor authentication: ask the user for a TOTP/recovery code
 * @returns {{type: string, payload: *}}
 */
export function mfaRequired() {
  return {
    type: types.MFA_REQUIRED,
    payload: null
  };
}

/**
 * Leave the two-factor step (back to the credentials form)
 * @returns {{type: string, payload: *}}
 */
export function mfaCancel() {
  return {
    type: types.MFA_CANCEL,
    payload: null
  };
}

/**
 * Logout requested by the user (revokes the API token when biometric login is off)
 * @returns {{type: string, payload: *}}
 */
export function logout() {
  return {
    type: types.LOGOUT,
    payload: null
  };
}

/**
 * Logout success
 * @param payload
 * @returns {{type: string, payload: *}}
 */
export function logoutSuccess() {
  return {
    type: types.LOGOUT_SUCCESS,
    payload: null
  };
}

/**
 * Save user id token
 * @param token
 * @returns {{type: string, payload: *}}
 */
export function saveIdToken(token) {
  return {
    type: types.SAVE_ID_TOKEN,
    payload: token
  };
}

/**
 * Send forgot password mail
 * @param payload
 * @returns {{type: string, payload: *}}
 */
export function sendForgotPasswordMail(payload = {}) {
  return {
    type: types.SEND_FORGOT_PASSWORD_MAIL,
    payload
  };
}
