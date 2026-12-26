import axios from 'axios';
import {store} from '@/stores';
import {routes} from '@/navigation';
import {checkConnection, hasValue} from '@/constants';
import {navigateTo} from '@/navigation/navigation-action';
import {logoutSuccess} from 'stores/auth/actions';
import {isIdempotentCreate, idempotencyKeyFor} from '@/utils/idempotency';
import {API_BASE_URL,MAX_REQUEST_BODY_BYTES} from '../../config';

const REQUEST_TIMEOUT = 60 * 1000;

/**
 * Errors are thrown in the same `{status, data}` shape an axios response has so
 * every saga's `handleError(e)` keeps working for network/size failures too.
 */
const createError = (status, message, extra = {}) => ({
  status,
  data: {message, ...extra},
  headers: {}
});

type IProps = {
  path: string,
  method?: 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE',
  headers?: Object,
  body?: Object,
  axiosProps?: any,
  withMultipartFormData?: boolean,
  image: any,
  imageName: string,
  isPing: boolean,
  type: string
};

export default class Request {
  static get(path, options = {}) {
    return this.request({method: 'GET', path, ...options});
  }

  static post(path, data, options = {}) {
    return this.request({method: 'POST', path, body: data, ...options});
  }

  static put(path, data, options = {}) {
    return this.request({method: 'PUT', path, body: data, ...options});
  }

  static delete(path, data, options = {}) {
    return this.request({method: 'DELETE', path, body: data, ...options});
  }

  static createFormData = (body, withMultipartFormData) => {
    if (!withMultipartFormData) {
      return JSON.stringify(body);
    }

    const formData = new FormData();
    if (!hasValue(body)) {
      return formData;
    }
    for (const key in body) {
      body.hasOwnProperty(key) && formData.append(key, body[key]);
    }
    return formData;
  };

  static createImageFormData = (body, image, imageName, type) => {
    const formData = new FormData();

    const uri = image.uri;
    const uriParts = uri.split('.');
    const fileType = uriParts[uriParts.length - 1];

    formData.append(
      imageName,
      JSON.stringify({
        name: uri.includes('.') ? `${imageName}.${fileType}` : `${imageName}`,
        data: image.base64.trimRight()
      })
    );

    type && formData.append('type', type);

    if (!hasValue(body)) {
      return formData;
    }
    for (const key in body) {
      body.hasOwnProperty(key) && formData.append(key, body[key]);
    }
    return formData;
  };

  static async request(props: IProps) {
    const {
      path,
      method,
      body,
      headers = {},
      image,
      imageName = '',
      isPing = null,
      type = 'create',
      axiosProps,
      withMultipartFormData = false,
      throw_error = true
    } = props;
    const reduxStore = store.getState();
    const {idToken} = reduxStore.auth;
    const {selectedCompany} = reduxStore.company;
    const endpointURL = reduxStore.common.endpointURL ?? API_BASE_URL;
    const endpointApi =
      reduxStore.common.endpointApi ?? `${API_BASE_URL}/api/v1`;
    let apiUrl = props['base-url'] ? endpointURL : endpointApi;

    if (isPing) {
      apiUrl = isPing;
    }

    const url = `${apiUrl}${path}`;

    const isConnected = await checkConnection();

    if (!isConnected) {
      navigateTo({route: routes.LOST_CONNECTION});
      return;
    }

    // The hosting edge answers 403 to bodies above ~64 KB before they reach the
    // API, so refuse oversized images here with a readable message instead.
    if (image && (image.base64?.length ?? 0) > MAX_REQUEST_BODY_BYTES) {
      throw createError(
        413,
        'Image is too large to upload. Please choose a smaller image.'
      );
    }

    // `company` is only sent when known; the API falls back to the user's first
    // company (it used to default to company 1, which is wrong for other tenants).
    const idem = isIdempotentCreate(method, path)
      ? idempotencyKeyFor(path, body, image)
      : null;

    const defaultHeaders = {
      ...(idem ? {'Idempotency-Key': idem.key} : {}),
      ...(idToken ? {Authorization: `Bearer ${idToken}`} : {}),
      Accept: 'application/json',
      'Content-Type': image ? 'multipart/form-data' : 'application/json',
      ...(selectedCompany?.id ? {company: selectedCompany.id} : {}),
      ...headers
    };

    const params = !image
      ? Request.createFormData(body, withMultipartFormData)
      : Request.createImageFormData(body, image, imageName, type);

    return axios({
      method,
      url,
      headers: defaultHeaders,
      data: params,
      timeout: REQUEST_TIMEOUT,
      ...axiosProps
    })
      .then(function(response) {
        const {data} = response;

        if (data && data.hasOwnProperty('error') && throw_error) {
          throw {response: {data: {...data, status: 422}}};
        }

        idem?.done();
        return data;
      })
      .catch(function(error) {
        const response = error?.response;

        // No response at all: offline, DNS, TLS or timeout.
        if (!response) {
          throw createError(
            0,
            error?.code === 'ECONNABORTED'
              ? 'The request timed out. Please try again.'
              : 'Unable to reach the server. Check your connection.'
          );
        }

        const {status, headers: responseHeaders} = response;

        if (status === 401 && idToken) {
          store?.dispatch?.(logoutSuccess());
        }

        // Blocked by the hosting firewall (not by the API): oversized body.
        if (status === 403 && responseHeaders?.['x-vercel-mitigated']) {
          throw createError(
            403,
            'The request was blocked by the server firewall (it may be too large).'
          );
        }

        throw response;
      });
  }
}
