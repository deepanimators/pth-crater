jest.mock('axios', () => jest.fn());
jest.mock('@/stores', () => ({store: {getState: jest.fn(), dispatch: jest.fn()}}));
jest.mock('@/navigation', () => ({routes: {LOST_CONNECTION: 'LOST_CONNECTION'}}));
jest.mock('@/navigation/navigation-action', () => ({navigateTo: jest.fn()}));

const axios = require('axios');
const netinfo = require('@react-native-community/netinfo');
const {store} = require('@/stores');
const {navigateTo} = require('@/navigation/navigation-action');
const Request = require('utils/request').default;
const {LOGOUT_SUCCESS} = require('@/stores/auth/types');
const {MAX_REQUEST_BODY_BYTES} = require('../config');

const state = (over = {}) => ({
  auth: {idToken: 'tok'},
  company: {selectedCompany: {id: 5}},
  common: {endpointURL: 'https://api.test.invalid', endpointApi: 'https://api.test.invalid/api/v1'},
  ...over
});

beforeEach(() => {
  netinfo.__setConnected(true);
  store.getState.mockReturnValue(state());
  axios.mockResolvedValue({data: {ok: true}});
});

describe('Request client', () => {
  it('sends bearer token, company header, JSON body and builds URL from store endpoint', async () => {
    await Request.post('/invoices', {a: 1});
    const cfg = axios.mock.calls[0][0];
    expect(cfg.url).toBe('https://api.test.invalid/api/v1/invoices');
    expect(cfg.method).toBe('POST');
    expect(cfg.headers).toMatchObject({Authorization: 'Bearer tok', company: 5, Accept: 'application/json', 'Content-Type': 'application/json'});
    expect(cfg.data).toBe(JSON.stringify({a: 1}));
    expect(cfg.timeout).toBe(60000);
  });

  it('omits Authorization and company when unknown', async () => {
    store.getState.mockReturnValue(state({auth: {idToken: null}, company: {selectedCompany: null}}));
    await Request.get('/x');
    const {headers} = axios.mock.calls[0][0];
    expect(headers.Authorization).toBeUndefined();
    expect(headers.company).toBeUndefined();
  });

  it('base-url option uses the root URL; falls back to configured API_BASE_URL when store has none', async () => {
    await Request.get('/auth/login', {'base-url': true});
    expect(axios.mock.calls[0][0].url).toBe('https://api.test.invalid/auth/login');
    store.getState.mockReturnValue(state({common: {}}));
    await Request.get('/y');
    expect(axios.mock.calls[1][0].url).toBe('https://api.test.invalid/api/v1/y');
  });

  it('offline: navigates to the lost-connection screen and does not call the network', async () => {
    netinfo.__setConnected(false);
    const r = await Request.get('/x');
    expect(r).toBeUndefined();
    expect(navigateTo).toHaveBeenCalledWith({route: 'LOST_CONNECTION'});
    expect(axios).not.toHaveBeenCalled();
  });

  it('refuses oversized images client-side (413) before any request', async () => {
    const image = {uri: 'file://a.jpg', base64: 'x'.repeat(MAX_REQUEST_BODY_BYTES + 1)};
    await expect(Request.post('/me/upload-avatar', {}, {image, imageName: 'avatar'})).rejects.toMatchObject({status: 413});
    expect(axios).not.toHaveBeenCalled();
  });

  it('401 with a token dispatches logoutSuccess and rethrows the response', async () => {
    axios.mockRejectedValue({response: {status: 401, data: {message: 'Unauthenticated.'}, headers: {}}});
    await expect(Request.get('/me')).rejects.toMatchObject({status: 401});
    expect(store.dispatch).toHaveBeenCalledWith(expect.objectContaining({type: LOGOUT_SUCCESS}));
  });

  it('401 without a token (e.g. wrong login password) does not log out', async () => {
    store.getState.mockReturnValue(state({auth: {idToken: null}}));
    axios.mockRejectedValue({response: {status: 401, data: {}, headers: {}}});
    await expect(Request.post('/auth/login', {})).rejects.toMatchObject({status: 401});
    expect(store.dispatch).not.toHaveBeenCalled();
  });

  it('403 from the hosting firewall (x-vercel-mitigated) is reported as a readable error', async () => {
    axios.mockRejectedValue({response: {status: 403, data: 'blocked', headers: {'x-vercel-mitigated': 'deny'}}});
    await expect(Request.post('/x', {})).rejects.toMatchObject({status: 403, data: {message: expect.stringMatching(/firewall/)}});
  });

  it('403 from the API itself (e.g. mfa_required) passes through untouched', async () => {
    const response = {status: 403, data: {error: 'mfa_required'}, headers: {}};
    axios.mockRejectedValue({response});
    await expect(Request.get('/me')).rejects.toBe(response);
  });

  it('no response: timeout and offline map to status 0 with messages', async () => {
    axios.mockRejectedValueOnce({code: 'ECONNABORTED'});
    await expect(Request.get('/x')).rejects.toMatchObject({status: 0, data: {message: expect.stringMatching(/timed out/)}});
    axios.mockRejectedValueOnce({});
    await expect(Request.get('/x')).rejects.toMatchObject({status: 0, data: {message: expect.stringMatching(/Unable to reach/)}});
  });

  it('200 body containing "error" is thrown as a 422 (throw_error default) unless throw_error=false', async () => {
    axios.mockResolvedValue({data: {error: 'invoice_number'}});
    await expect(Request.get('/x')).rejects.toMatchObject({data: {error: 'invoice_number', status: 422}});
    await expect(Request.get('/x', {throw_error: false})).resolves.toEqual({error: 'invoice_number'});
  });

  it('multipart body is built field by field', () => {
    const fd = Request.createFormData({a: '1', b: '2'}, true);
    expect(fd.fields).toEqual([['a', '1'], ['b', '2']]);
    expect(Request.createFormData({a: 1}, false)).toBe('{"a":1}');
  });
});
