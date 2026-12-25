import rootReducer from '@/stores/root-reducer';
import authReducer from '@/stores/auth/reducer';
import invoiceReducer from '@/stores/invoice/reducer';
import customerReducer from '@/stores/customer/reducer';
import paymentReducer from '@/stores/payment/reducer';
import commonReducer from '@/stores/common/reducer';
import * as authTypes from '@/stores/auth/types';
import * as invoiceTypes from '@/stores/invoice/types';
import * as customerTypes from '@/stores/customer/types';
import * as paymentTypes from '@/stores/payment/types';
import * as commonTypes from '@/stores/common/types';
import {REHYDRATE} from 'redux-persist';

describe('root reducer', () => {
  it('has every slice with an initial state and ignores unknown actions', () => {
    const s0 = rootReducer(undefined, {type: '@@INIT'});
    ['auth', 'invoice', 'estimate', 'customer', 'expense', 'payment', 'common', 'company', 'user', 'setting'].forEach(k =>
      expect(s0).toHaveProperty(k)
    );
    expect(rootReducer(s0, {type: 'UNKNOWN'})).toEqual(s0);
  });
});

describe('auth reducer', () => {
  it('starts logged out', () => {
    expect(authReducer(undefined, {type: 'x'})).toEqual({idToken: null, isLogin: false, mfaRequired: false});
  });
  it('LOGIN_SUCCESS / LOGOUT_SUCCESS / PING_SUCCESS toggle isLogin', () => {
    let s = authReducer(undefined, {type: authTypes.LOGIN_SUCCESS});
    expect(s.isLogin).toBe(true);
    s = authReducer(s, {type: authTypes.PING_SUCCESS});
    expect(s.isLogin).toBe(false);
    s = authReducer({...s, isLogin: true}, {type: authTypes.LOGOUT_SUCCESS});
    expect(s.isLogin).toBe(false);
  });
  it('SAVE_ID_TOKEN stores and clears the token', () => {
    let s = authReducer(undefined, {type: authTypes.SAVE_ID_TOKEN, payload: 'tok'});
    expect(s.idToken).toBe('tok');
    s = authReducer(s, {type: authTypes.SAVE_ID_TOKEN, payload: null});
    expect(s.idToken).toBeNull();
  });
  it('logout does NOT clear idToken by itself (saga does it, unless biometric login is on)', () => {
    const s = authReducer({idToken: 'tok', isLogin: true}, {type: authTypes.LOGOUT_SUCCESS});
    expect(s.idToken).toBe('tok');
  });
});

describe('invoice reducer', () => {
  const inv = (id, extra = {}) => ({id, ...extra});
  it('fresh fetch replaces, non-fresh appends', () => {
    let s = invoiceReducer(undefined, {type: invoiceTypes.FETCH_INVOICES_SUCCESS, payload: {invoices: [inv(1)], fresh: true}});
    s = invoiceReducer(s, {type: invoiceTypes.FETCH_INVOICES_SUCCESS, payload: {invoices: [inv(2)], fresh: false}});
    expect(s.invoices.map(i => i.id)).toEqual([1, 2]);
    s = invoiceReducer(s, {type: invoiceTypes.FETCH_INVOICES_SUCCESS, payload: {invoices: [inv(9)], fresh: true}});
    expect(s.invoices.map(i => i.id)).toEqual([9]);
  });
  it('add prepends, update replaces by id, remove filters', () => {
    let s = {...invoiceReducer(undefined, {type: 'x'}), invoices: [inv(1, {total: 1}), inv(2)]};
    s = invoiceReducer(s, {type: invoiceTypes.ADD_INVOICE_SUCCESS, payload: inv(3)});
    expect(s.invoices.map(i => i.id)).toEqual([3, 1, 2]);
    s = invoiceReducer(s, {type: invoiceTypes.UPDATE_INVOICE_SUCCESS, payload: inv(1, {total: 99})});
    expect(s.invoices.find(i => i.id === 1).total).toBe(99);
    s = invoiceReducer(s, {type: invoiceTypes.REMOVE_INVOICE_SUCCESS, payload: 2});
    expect(s.invoices.map(i => i.id)).toEqual([3, 1]);
  });
  it('item selection add/remove and SPINNER', () => {
    let s = invoiceReducer(undefined, {type: invoiceTypes.ADD_INVOICE_ITEM_SUCCESS, payload: [{id: 'a'}, {id: 'b'}]});
    s = invoiceReducer(s, {type: invoiceTypes.REMOVE_INVOICE_ITEM_SUCCESS, payload: 'a'});
    expect(s.selectedItems).toEqual([{id: 'b'}]);
    s = invoiceReducer(s, {type: invoiceTypes.SPINNER, payload: {name: 'isSaving', value: true}});
    expect(s.isSaving).toBe(true);
    s = invoiceReducer(s, {type: invoiceTypes.CLEAR_INVOICE});
    expect(s.selectedItems).toEqual([]);
  });
  it('never mutates the previous state', () => {
    const prev = Object.freeze({...invoiceReducer(undefined, {type: 'x'}), invoices: Object.freeze([{id: 1}])});
    expect(() => invoiceReducer(prev, {type: invoiceTypes.ADD_INVOICE_SUCCESS, payload: {id: 2}})).not.toThrow();
  });
});

describe('customer + payment reducers', () => {
  it('customer CRUD', () => {
    let s = customerReducer(undefined, {type: customerTypes.FETCH_CUSTOMERS_SUCCESS, payload: {customers: [{id: 1}], fresh: true}});
    s = customerReducer(s, {type: customerTypes.ADD_CUSTOMER_SUCCESS, payload: {id: 2}});
    s = customerReducer(s, {type: customerTypes.UPDATE_CUSTOMER_SUCCESS, payload: {id: 1, name: 'n'}});
    s = customerReducer(s, {type: customerTypes.REMOVE_CUSTOMER_SUCCESS, payload: 2});
    expect(s.customers).toEqual([{id: 1, name: 'n'}]);
  });
  it('payment fetch fresh resets flags', () => {
    const s = paymentReducer({payments: [], paymentInvoices: [{id: 1}], isSaving: true, isDeleting: true, isLoading: true}, {
      type: paymentTypes.FETCH_PAYMENTS_SUCCESS,
      payload: {payments: [{id: 5}], fresh: true}
    });
    expect(s).toMatchObject({payments: [{id: 5}], paymentInvoices: [], isSaving: false, isLoading: false});
  });
});

describe('common reducer (locked server URL)', () => {
  it('defaults to the configured API base URL, never a hard-coded domain', () => {
    const s = commonReducer(undefined, {type: 'x'});
    expect(s.endpointURL).toBe('https://api.test.invalid');
    expect(s.endpointApi).toBe('https://api.test.invalid/api/v1');
  });
  it('a persisted (stale) endpoint cannot override the locked server on REHYDRATE', () => {
    const s = commonReducer(undefined, {
      type: REHYDRATE,
      payload: {common: {endpointURL: 'https://evil.invalid', endpointApi: 'https://evil.invalid/api/v1', locale: 'fr'}}
    });
    expect(s.endpointURL).toBe('https://api.test.invalid');
    expect(s.locale).toBe('fr');
  });
  it('SAVE_ENDPOINT_URL_SUCCESS is ignored while locked', () => {
    const s = commonReducer(undefined, {type: commonTypes.SAVE_ENDPOINT_URL_SUCCESS, payload: 'https://other.invalid'});
    expect(s.endpointURL).toBe('https://api.test.invalid');
  });
  it('FETCH_BOOTSTRAP_SUCCESS sets date format, fiscal year and locale from settings', () => {
    const s = commonReducer(undefined, {
      type: commonTypes.FETCH_BOOTSTRAP_SUCCESS,
      payload: {current_company_settings: {moment_date_format: 'DD/MM/YYYY', fiscal_year: '4-3'}, current_user_settings: {language: 'ar'}}
    });
    expect(s).toMatchObject({dateFormat: 'DD/MM/YYYY', fiscalYear: '4-3', locale: 'ar'});
  });
  it('tax/discount per item', () => {
    const s = commonReducer(undefined, {type: commonTypes.FETCH_TAX_AND_DISCOUNT_PER_ITEM_SUCCESS, payload: {tax_per_item: true, discount_per_item: false}});
    expect(s).toMatchObject({tax_per_item: true, discount_per_item: false});
  });
});
