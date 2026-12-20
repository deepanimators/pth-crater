import * as types from './types';
import {DATE_FORMAT, SWITCH_THEME} from '@/constants';
import {lightTheme} from '@/theme/light';
import {SET_BIOMETRY_AUTH_TYPE} from '../setting/types';
import {REHYDRATE} from 'redux-persist';
import {API_BASE_URL, LOCK_API_BASE_URL} from '../../../config';

const apiUrlsFor = url => ({
  endpointURL: url,
  endpointApi: url ? `${url}/api/v1` : null
});

const initialState = {
  locale: 'en',
  timeZone: null,
  discount_per_item: false,
  tax_per_item: false,
  loading: false,
  dateFormat: DATE_FORMAT,
  // The server comes from app.json (`extra.apiBaseUrl`); no domain is hardcoded.
  ...apiUrlsFor(API_BASE_URL),
  fiscalYear: '2-1',
  biometryAuthType: null,
  lastOTACheckDate: null,
  theme: lightTheme,
  countries: []
};

export default function commonReducer(state = initialState, action) {
  const {payload, type} = action;

  switch (type) {
    case REHYDRATE: {
      // A previously persisted server URL must never override a locked one.
      const persisted = payload?.common;
      if (!LOCK_API_BASE_URL || !persisted) {
        return state;
      }
      return {...state, ...persisted, ...apiUrlsFor(API_BASE_URL)};
    }

    case types.SAVE_ENDPOINT_URL_SUCCESS:
      return {
        ...state,
        ...apiUrlsFor(LOCK_API_BASE_URL ? API_BASE_URL : payload)
      };

    case types.FETCH_TAX_AND_DISCOUNT_PER_ITEM_SUCCESS:
      const {tax_per_item, discount_per_item} = payload;
      return {...state, tax_per_item, discount_per_item};

    case types.FETCH_BOOTSTRAP_SUCCESS:
      const {current_company_settings, current_user_settings} = payload;

      return {
        ...state,
        ...payload,
        dateFormat: current_company_settings.moment_date_format,
        fiscalYear: current_company_settings.fiscal_year,
        locale: current_user_settings?.language ?? 'en'
      };

    case types.SET_COMPANY_PREFERENCES:
      return {
        ...state,
        ...(payload?.dateFormat && {dateFormat: payload.dateFormat}),
        ...(payload?.fiscalYear && {fiscalYear: payload.fiscalYear})
      };

    case SET_BIOMETRY_AUTH_TYPE:
      return {...state, biometryAuthType: payload};

    case types.SET_LAST_OTA_CHECK_DATE:
      return {...state, lastOTACheckDate: payload};

    case SWITCH_THEME:
      return {...state, theme: payload};

    case types.FETCH_COUNTRIES_SUCCESS:
      return {...state, countries: payload};

    default:
      return state;
  }
}
