import Constants from 'expo-constants';

/**
 * App-wide configuration.
 *
 * The API server is configured in app.json under `expo.extra`:
 *   "extra": {"apiBaseUrl": "https://crmapp.pthapp.co.in", "lockApiBaseUrl": true}
 * so no server domain is hardcoded in the source. When `lockApiBaseUrl` is true
 * (default) users are not asked for a server URL and cannot change it.
 */
const extra =
  Constants?.manifest?.extra ??
  Constants?.manifest2?.extra ??
  Constants?.expoConfig?.extra ??
  {};

export const APP_NAME = 'TUC Book';
export const APP_VERSION = '6.0.2';

const DEFAULT_API_BASE_URL = 'https://crmapp.pthapp.co.in';

export const normalizeBaseUrl = url =>
  String(url || '')
    .trim()
    .replace(/\/+$/, '');

export const API_BASE_URL = normalizeBaseUrl(
  extra.apiBaseUrl || DEFAULT_API_BASE_URL
);

export const LOCK_API_BASE_URL = extra.lockApiBaseUrl !== false;

/**
 * The backend `version` setting is the web app version, not this app's. It is
 * only compared (and the store "update" screen only shown) when enabled.
 */
export const ENFORCE_APP_VERSION = extra.enforceAppVersion === true;

/**
 * The hosting edge rejects request bodies above ~64 KB (HTTP 403). Keep image
 * uploads below these budgets (base64 inflates by ~1.34x).
 */
export const MAX_REQUEST_BODY_BYTES = 60 * 1024;
