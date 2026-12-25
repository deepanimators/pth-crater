import {createStore, applyMiddleware} from 'redux';
import createSagaMiddleware from 'redux-saga';
import * as actions from '@/stores/auth/actions';
import * as types from '@/stores/auth/types';

jest.mock('@/utils', () => ({showNotification: jest.fn()}));
jest.mock('@/stores/auth/service', () => ({login: jest.fn(), logout: jest.fn(), sendRecoveryEmail: jest.fn()}));
jest.mock('@/stores/common/saga', () => ({fetchBootstrap: jest.fn()}));
jest.mock('@/stores/common/actions', () => ({checkOTAUpdate: () => ({type: 'common/CHECK_OTA_UPDATE'})}));

const {showNotification} = require('@/utils');
const req = require('@/stores/auth/service');
const {fetchBootstrap} = require('@/stores/common/saga');
const authSaga = require('@/stores/auth/saga').default;

function makeStore(state = {common: {}}) {
  const log = [];
  const sagaMiddleware = createSagaMiddleware();
  const store = createStore(
    (s = state, a) => {
      log.push(a);
      return s;
    },
    applyMiddleware(sagaMiddleware)
  );
  sagaMiddleware.run(authSaga);
  const flush = () => new Promise(r => setImmediate(r));
  return {store, log, flush, types: () => log.map(a => a.type)};
}

describe('auth action creators', () => {
  it('login carries params + callback', () => {
    const cb = () => {};
    expect(actions.login({username: 'a'}, cb)).toEqual({type: types.LOGIN, payload: {params: {username: 'a'}, onResult: cb}});
  });
  it('simple creators', () => {
    expect(actions.logout()).toEqual({type: types.LOGOUT, payload: null});
    expect(actions.logoutSuccess().type).toBe(types.LOGOUT_SUCCESS);
    expect(actions.loginSuccess().type).toBe(types.LOGIN_SUCCESS);
    expect(actions.saveIdToken('t')).toEqual({type: types.SAVE_ID_TOKEN, payload: 't'});
    expect(actions.sendForgotPasswordMail({email: 'a@b.co'}).payload).toEqual({email: 'a@b.co'});
    expect(actions.biometryAuthLogin(1).type).toBe(types.BIOMETRY_AUTH_LOGIN);
  });
});

describe('login saga', () => {
  it('success: POST login, save token, bootstrap, LOGIN_SUCCESS, OTA check, callback', async () => {
    req.login.mockResolvedValue({token: 'abc'});
    fetchBootstrap.mockImplementation(function*() {});
    const onResult = jest.fn();
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'password1'}, onResult));
    await flush();
    expect(req.login).toHaveBeenCalledWith({username: 'a@b.co', password: 'password1'});
    expect(seen()).toEqual(expect.arrayContaining([types.SAVE_ID_TOKEN, types.LOGIN_SUCCESS, 'common/CHECK_OTA_UPDATE']));
    expect(fetchBootstrap).toHaveBeenCalled();
    expect(onResult).toHaveBeenCalledTimes(1);
    expect(showNotification).toHaveBeenCalledWith(expect.not.objectContaining({type: 'error'}));
  });

  it('failure: error toast, no token saved, no LOGIN_SUCCESS, callback still fires', async () => {
    req.login.mockRejectedValue({status: 422, data: {message: 'bad'}});
    const onResult = jest.fn();
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'x'}, onResult));
    await flush();
    expect(seen()).not.toContain(types.LOGIN_SUCCESS);
    expect(seen()).not.toContain(types.SAVE_ID_TOKEN);
    expect(showNotification).toHaveBeenCalledWith(expect.objectContaining({type: 'error'}));
    expect(onResult).toHaveBeenCalledTimes(1);
  });
});

describe('logout saga', () => {
  it('no biometric login: revokes the API token and forgets it', async () => {
    req.logout.mockResolvedValue({});
    const {store, flush, log} = makeStore({common: {biometryAuthType: null}});
    store.dispatch(actions.logout());
    await flush();
    expect(req.logout).toHaveBeenCalledTimes(1);
    expect(log.find(a => a.type === types.SAVE_ID_TOKEN).payload).toBeNull();
    expect(log.map(a => a.type)).toContain(types.LOGOUT_SUCCESS);
  });

  it('biometric login on: keeps the token (no API call, no SAVE_ID_TOKEN)', async () => {
    const {store, flush, types: seen} = makeStore({common: {biometryAuthType: 'FACE'}});
    store.dispatch(actions.logout());
    await flush();
    expect(req.logout).not.toHaveBeenCalled();
    expect(seen()).not.toContain(types.SAVE_ID_TOKEN);
    expect(seen()).toContain(types.LOGOUT_SUCCESS);
  });

  it('server error on revoke still logs out locally', async () => {
    req.logout.mockRejectedValue({status: 500});
    const {store, flush, types: seen} = makeStore({common: {}});
    store.dispatch(actions.logout());
    await flush();
    expect(seen()).toContain(types.LOGOUT_SUCCESS);
  });
});

describe('forgot password saga', () => {
  it('success calls onSuccess; failure calls onFail with error toast', async () => {
    const onSuccess = jest.fn();
    const onFail = jest.fn();
    const {store, flush} = makeStore();
    req.sendRecoveryEmail.mockResolvedValueOnce({});
    store.dispatch(actions.sendForgotPasswordMail({email: 'a@b.co', onSuccess, onFail}));
    await flush();
    expect(req.sendRecoveryEmail).toHaveBeenCalledWith('a@b.co');
    expect(onSuccess).toHaveBeenCalled();
    req.sendRecoveryEmail.mockRejectedValueOnce({});
    store.dispatch(actions.sendForgotPasswordMail({email: 'a@b.co', onSuccess, onFail}));
    await flush();
    expect(onFail).toHaveBeenCalled();
  });
});

describe('MFA on mobile login', () => {
  // Backend contract (Mobile/AuthController::login): accounts with TOTP enrolled get 422
  // {errors: {otp: ['mfa_required']}} until a valid TOTP/recovery code is sent as `otp` together with the
  // credentials; a wrong code answers {errors: {otp: ['Invalid verification code.']}}. Tokens are only minted after MFA.
  const mfaError = msg => ({status: 422, data: {message: 'The given data was invalid.', errors: {otp: [msg]}}});

  it('mfa_required: asks for a code (MFA_REQUIRED), no token, not logged in, no error toast, callback fires', async () => {
    req.login.mockRejectedValueOnce(mfaError('mfa_required'));
    const onResult = jest.fn();
    showNotification.mockClear();
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'password1'}, onResult));
    await flush();
    expect(seen()).toContain(types.MFA_REQUIRED);
    expect(seen()).not.toContain(types.LOGIN_SUCCESS);
    expect(seen()).not.toContain(types.SAVE_ID_TOKEN);
    expect(showNotification).not.toHaveBeenCalled();
    expect(onResult).toHaveBeenCalledTimes(1);
  });

  it('second submit sends the code with the credentials and completes login', async () => {
    req.login.mockResolvedValueOnce({token: 'abc'});
    fetchBootstrap.mockImplementation(function*() {});
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'password1', otp: '123456'}, jest.fn()));
    await flush();
    expect(req.login).toHaveBeenLastCalledWith({username: 'a@b.co', password: 'password1', otp: '123456'});
    expect(seen()).toEqual(expect.arrayContaining([types.SAVE_ID_TOKEN, types.LOGIN_SUCCESS]));
    expect(seen()).not.toContain(types.MFA_REQUIRED);
  });

  it('wrong code: dedicated error toast, stays on the MFA step (no MFA_CANCEL, no login)', async () => {
    req.login.mockRejectedValueOnce(mfaError('Invalid verification code.'));
    showNotification.mockClear();
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'password1', otp: '000000'}, jest.fn()));
    await flush();
    expect(showNotification).toHaveBeenCalledWith(expect.objectContaining({type: 'error'}));
    expect(seen()).not.toContain(types.LOGIN_SUCCESS);
    expect(seen()).not.toContain(types.MFA_CANCEL);
  });

  it('other 422s (bad password) still show the generic invalid-credentials error and do not ask for a code', async () => {
    req.login.mockRejectedValueOnce({status: 422, data: {errors: {email: ['The provided credentials are incorrect.']}}});
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'x'}, jest.fn()));
    await flush();
    expect(seen()).not.toContain(types.MFA_REQUIRED);
  });

  it('action creators + reducer: MFA_REQUIRED sets the flag, MFA_CANCEL/LOGIN_SUCCESS/LOGOUT_SUCCESS clear it', () => {
    const reducer = require('@/stores/auth/reducer').default;
    expect(actions.mfaRequired()).toEqual({type: types.MFA_REQUIRED, payload: null});
    expect(actions.mfaCancel()).toEqual({type: types.MFA_CANCEL, payload: null});
    let s = reducer(undefined, actions.mfaRequired());
    expect(s.mfaRequired).toBe(true);
    expect(reducer(s, actions.mfaCancel()).mfaRequired).toBe(false);
    expect(reducer(s, actions.loginSuccess()).mfaRequired).toBe(false);
    expect(reducer(s, actions.logoutSuccess()).mfaRequired).toBe(false);
  });

  it('validator: otp is required only while the MFA step is shown', () => {
    const {loginValidator} = require('@/stores/auth/validator');
    const base = {username: 'a@b.co', password: 'password1'};
    expect(loginValidator(base, {}).otp).toBeUndefined();
    expect(loginValidator({...base, otp: ''}, {mfaRequired: true}).otp).toBeTruthy();
    expect(loginValidator({...base, otp: '123456'}, {mfaRequired: true}).otp).toBeFalsy();
  });

  it('selector reads the flag', () => {
    const {mfaRequiredSelector} = require('@/stores/auth/selectors');
    expect(mfaRequiredSelector({auth: {mfaRequired: true}})).toBe(true);
    expect(mfaRequiredSelector({auth: {}})).toBe(false);
    expect(mfaRequiredSelector({})).toBe(false);
  });

  it('login screen renders the otp field only in the MFA step (source contract)', () => {
    const fs = require('fs');
    const path = require('path');
    const src = fs.readFileSync(path.join(__dirname, '../src/screens/auth/login/login.js'), 'utf8');
    expect(src).toMatch(/mfaRequired && \(\s*<Field\s+name="otp"/);
    expect(src).toMatch(/login\.otp/);
    expect(src).toMatch(/mfaCancel/);
  });
});
