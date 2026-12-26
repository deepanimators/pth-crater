jest.mock('axios', () => jest.fn());
jest.mock('@/stores', () => ({store: {getState: jest.fn(), dispatch: jest.fn()}}));
jest.mock('@/navigation', () => ({routes: {LOST_CONNECTION: 'LOST_CONNECTION'}}));
jest.mock('@/navigation/navigation-action', () => ({navigateTo: jest.fn()}));
jest.mock('@/utils/notification', () => ({showNotification: jest.fn()}));
// every `expo-*` is mapped to the same generic stub file (see jest.standalone.config.js), so one factory serves both
const mockExpo = {
  cacheDirectory: 'file:///cache/',
  downloadAsync: jest.fn(),
  getContentUriAsync: jest.fn(),
  startActivityAsync: jest.fn()
};
jest.mock('expo-file-system', () => mockExpo);
jest.mock('expo-intent-launcher', () => mockExpo);

const axios = require('axios');
const netinfo = require('@react-native-community/netinfo');
const {Platform, Share} = require('react-native');
const FileSystem = mockExpo;
const IntentLauncher = mockExpo;
const {store} = require('@/stores');
const {showNotification} = require('@/utils/notification');
const Request = require('utils/request').default;
const {_resetIdempotency, _pendingCount} = require('@/utils/idempotency');
const {buildPdfRequest, openAuthenticatedPdf} = require('@/utils/pdf');

const state = () => ({
  auth: {idToken: 'tok'},
  company: {selectedCompany: {id: 5}},
  common: {endpointURL: 'https://api.test.invalid', endpointApi: 'https://api.test.invalid/api/v1'}
});

beforeEach(() => {
  netinfo.__setConnected(true);
  store.getState.mockReturnValue(state());
  axios.mockReset();
  axios.mockResolvedValue({data: {ok: true}});
  _resetIdempotency();
});

const keyOf = n => axios.mock.calls[n][0].headers['Idempotency-Key'];

describe('Idempotency-Key on create requests', () => {
  it.each(['/invoices', '/estimates', '/payments', '/expenses'])('POST %s sends a valid key', async path => {
    await Request.post(path, {a: 1});
    expect(keyOf(0)).toMatch(/^[A-Za-z0-9_\-:.]{8,100}$/); // same rule as app/Http/Middleware/IdempotencyKey.php
  });

  it('reuses the key when the same form is retried after a failure, then drops it on success', async () => {
    axios.mockRejectedValueOnce({code: 'ECONNABORTED'});
    await expect(Request.post('/invoices', {total: 10})).rejects.toBeTruthy();
    await Request.post('/invoices', {total: 10}); // retry of same form
    expect(keyOf(1)).toBe(keyOf(0));
    expect(_pendingCount()).toBe(0);
    await Request.post('/invoices', {total: 10}); // a new, identical submission
    expect(keyOf(2)).not.toBe(keyOf(0));
  });

  it('uses a different key for a different payload', async () => {
    axios.mockRejectedValue({code: 'ECONNABORTED'});
    await expect(Request.post('/payments', {amount: 1})).rejects.toBeTruthy();
    await expect(Request.post('/payments', {amount: 2})).rejects.toBeTruthy();
    expect(keyOf(1)).not.toBe(keyOf(0));
  });

  it('does not send the header on GET, PUT or non-create paths', async () => {
    await Request.get('/invoices');
    await Request.put('/invoices/3', {a: 1});
    await Request.post('/invoices/mark-as-sent', {id: 3});
    for (let i = 0; i < 3; i++) expect(axios.mock.calls[i][0].headers['Idempotency-Key']).toBeUndefined();
  });

  it('lets an explicit header win', async () => {
    await Request.post('/expenses', {a: 1}, {headers: {'Idempotency-Key': 'explicit-key-1'}});
    expect(keyOf(0)).toBe('explicit-key-1');
  });
});

describe('Authenticated PDF open', () => {
  it('builds the download from the configured host, keeping only the path, with bearer + company', () => {
    const r = buildPdfRequest('https://old.legacy.example/invoices/pdf/abc123HASH?preview=1', state());
    expect(r.url).toBe('https://api.test.invalid/invoices/pdf/abc123HASH?preview=1');
    expect(r.headers).toMatchObject({Authorization: 'Bearer tok', company: 5, Accept: 'application/pdf'});
    expect(r.fileName).toBe('invoice-abc123HASH.pdf');
  });

  it('rejects urls that are not document pdf routes', () => {
    expect(buildPdfRequest('https://evil.example/login', state())).toBeNull();
    expect(buildPdfRequest(undefined, state())).toBeNull();
    expect(buildPdfRequest('/customers/pdf/x/../../y', state())).toBeNull();
  });

  it('android: downloads with the token and opens a content uri in the viewer', async () => {
    Platform.OS = 'android';
    FileSystem.downloadAsync.mockResolvedValue({status: 200, uri: 'file:///cache/estimate-h1.pdf'});
    FileSystem.getContentUriAsync.mockResolvedValue('content://x/h1');
    expect(await openAuthenticatedPdf('https://x.example/estimates/pdf/h1')).toBe(true);
    expect(FileSystem.downloadAsync).toHaveBeenCalledWith(
      'https://api.test.invalid/estimates/pdf/h1',
      'file:///cache/estimate-h1.pdf',
      {headers: expect.objectContaining({Authorization: 'Bearer tok'})}
    );
    expect(IntentLauncher.startActivityAsync).toHaveBeenCalledWith(
      'android.intent.action.VIEW',
      expect.objectContaining({data: 'content://x/h1', type: 'application/pdf'})
    );
  });

  it('ios: opens the share sheet with the downloaded file', async () => {
    Platform.OS = 'ios';
    Share.share = jest.fn().mockResolvedValue({});
    FileSystem.downloadAsync.mockResolvedValue({status: 200, uri: 'file:///cache/invoice-h2.pdf'});
    await openAuthenticatedPdf('https://x.example/invoices/pdf/h2');
    expect(Share.share).toHaveBeenCalledWith({url: 'file:///cache/invoice-h2.pdf'});
  });

  it('shows an error and never opens a viewer when the server answers non-200 (e.g. login page/404)', async () => {
    Platform.OS = 'android';
    IntentLauncher.startActivityAsync.mockClear();
    FileSystem.downloadAsync.mockResolvedValue({status: 404, uri: 'file:///cache/x.pdf'});
    expect(await openAuthenticatedPdf('https://x.example/invoices/pdf/h3')).toBe(false);
    expect(showNotification).toHaveBeenCalledWith(expect.objectContaining({type: 'error'}));
    expect(IntentLauncher.startActivityAsync).not.toHaveBeenCalled();
  });
});
