import {Platform, Share} from 'react-native';
import * as FileSystem from 'expo-file-system';
import * as IntentLauncher from 'expo-intent-launcher';
import {store} from '@/stores';
import t from 'locales/use-translation';
import {showNotification} from '@/utils/notification';
import {API_BASE_URL} from '../../config';

/**
 * The PDF routes (`/invoices/pdf/{hash}` ...) sit behind the `pdf-auth` middleware, which accepts a
 * Sanctum bearer token. Opening the URL in the browser has no token and lands on the web login, so the file is
 * downloaded with the app's bearer token into the cache and handed to the OS viewer / share sheet.
 *
 * Only the path of the document URL is used; the host always comes from the configured API endpoint, so the
 * token is never sent to another host (the server may build the URL with a legacy domain).
 */
export const buildPdfRequest = (pdfUrl, state) => {
  if (!pdfUrl || typeof pdfUrl !== 'string') return null;
  const path = pdfUrl.replace(/^https?:\/\/[^/]+/i, '');
  if (!/^\/(invoices|estimates|payments)\/pdf\/[A-Za-z0-9_-]+/.test(path)) {
    return null;
  }
  const base = state?.common?.endpointURL ?? API_BASE_URL;
  const token = state?.auth?.idToken;
  const company = state?.company?.selectedCompany?.id;
  const name = path
    .split('?')[0]
    .split('/')
    .filter(Boolean)
    .slice(0, 1)[0]
    .replace(/s$/, '');
  return {
    url: `${base}${path}`,
    fileName: `${name}-${path.split('?')[0].split('/').pop()}.pdf`,
    headers: {
      Accept: 'application/pdf',
      ...(token ? {Authorization: `Bearer ${token}`} : {}),
      ...(company ? {company} : {})
    }
  };
};

export const openAuthenticatedPdf = async pdfUrl => {
  try {
    const req = buildPdfRequest(pdfUrl, store.getState());
    if (!req) throw new Error('invalid pdf url');

    const target = `${FileSystem.cacheDirectory}${req.fileName}`;
    const res = await FileSystem.downloadAsync(req.url, target, {
      headers: req.headers
    });
    if (res.status !== 200) throw new Error(`pdf http ${res.status}`);

    if (Platform.OS === 'android') {
      const data = await FileSystem.getContentUriAsync(res.uri);
      await IntentLauncher.startActivityAsync('android.intent.action.VIEW', {
        data,
        flags: 1,
        type: 'application/pdf'
      });
    } else {
      await Share.share({url: res.uri});
    }
    return true;
  } catch (e) {
    showNotification({message: t('validation.wrong'), type: 'error'});
    return false;
  }
};
