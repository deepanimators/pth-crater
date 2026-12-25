const store = {};
module.exports = {
  __esModule: true,
  default: {
    getItem: k => Promise.resolve(store[k] ?? null),
    setItem: (k, v) => Promise.resolve((store[k] = v)),
    removeItem: k => Promise.resolve(delete store[k]),
    clear: () => Promise.resolve()
  }
};
