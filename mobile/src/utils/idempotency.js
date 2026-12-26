/**
 * Idempotency-Key support for create requests.
 *
 * The API (app/Http/Middleware/IdempotencyKey.php) replays the stored answer for the same key + same
 * request for 24 h, so a retry after a flaky network does not create a duplicate. One key is generated per
 * submit attempt and reused while that same request (path + body) is retried; it is dropped after a
 * successful answer so submitting an identical new form later gets a fresh key.
 */
const CREATE_PATHS = /^\/(invoices|estimates|payments|expenses|customers)$/;

const pending = new Map();

export const generateIdempotencyKey = () =>
  'tucbook-' +
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
  });

const fingerprint = (path, body, image) => {
  let s;
  try {
    s = JSON.stringify(body ?? null);
  } catch (e) {
    s = String(Math.random());
  }
  return `${path}|${s}|${image?.uri ?? ''}`;
};

export const isIdempotentCreate = (method, path) =>
  method === 'POST' && CREATE_PATHS.test(path || '');

/** Returns the key to send for this request (stable across retries of the same payload). */
export const idempotencyKeyFor = (path, body, image) => {
  const fp = fingerprint(path, body, image);
  if (!pending.has(fp)) {
    pending.set(fp, generateIdempotencyKey());
  }
  return {key: pending.get(fp), done: () => pending.delete(fp)};
};

export const _pendingCount = () => pending.size;
export const _resetIdempotency = () => pending.clear();
