// Generic stub for expo-* native modules: every named export is a no-op function.
const handler = {get: (t, k) => (k === '__esModule' ? true : k === 'default' ? t : () => {})};
module.exports = new Proxy({}, handler);
