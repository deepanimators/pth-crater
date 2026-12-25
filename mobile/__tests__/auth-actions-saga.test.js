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
  // The web API answers 403 {error:'mfa_required'} on protected routes for MFA accounts
  // (see resources/scripts/admin/views/settings/security/MfaChallenge.vue). The mobile login
  // saga has no MFA step: no screen/saga/service mentions mfa/otp/challenge (docs/enterprise-platform/04-mobile-audit.md M2).
  it.skip('BUG: mobile login has no MFA step - a 403 mfa_required after login must prompt for a TOTP code and POST /mfa/challenge', async () => {
    req.login.mockResolvedValue({token: 'abc'});
    fetchBootstrap.mockImplementation(function*() {
      throw {status: 403, data: {error: 'mfa_required'}};
    });
    const {store, flush, types: seen} = makeStore();
    store.dispatch(actions.login({username: 'a@b.co', password: 'password1'}, jest.fn()));
    await flush();
    // expected: an MFA challenge is requested and the user is NOT reported as logged in yet
    expect(seen()).toContain('auth/MFA_REQUIRED');
    expect(seen()).not.toContain(types.LOGIN_SUCCESS);
  });

  it('documents current behaviour: no mfa code anywhere in the auth store (will fail once MFA is added)', () => {
    const fs = require('fs');
    const path = require('path');
    const dir = path.join(__dirname, '../src/stores/auth');
    const text = fs.readdirSync(dir).map(f => fs.readFileSync(path.join(dir, f), 'utf8')).join('\n');
    expect(/mfa|totp|challenge/i.test(text)).toBe(false);
  });
});
