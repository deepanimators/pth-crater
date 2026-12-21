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
export const APP_VERSION = Constants?.manifest?.version || Constants?.expoConfig?.version || '6.0.2';

/** TUC Now marketplace: app updates (releases) are published there. */
export const MARKETPLACE_URL = String(extra.marketplaceUrl || 'https://tucnow.in').trim().replace(/\/+$/, '');
export const MOBILE_PRODUCT_SLUG = 'tuc-book-mobile';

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
 * The marketplace publishes mobile releases (product `tuc-book-mobile`). The update
 * screen is only shown when enabled; a missing/unpublished release never blocks the app.
 */
export const ENFORCE_APP_VERSION = extra.enforceAppVersion === true;

/**
 * The hosting edge rejects request bodies above ~64 KB (HTTP 403). Keep image
 * uploads below these budgets (base64 inflates by ~1.34x).
 */
export const MAX_REQUEST_BODY_BYTES = 60 * 1024;
