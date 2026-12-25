const state = {isConnected: true};
module.exports = {
  __esModule: true,
  __setConnected: v => (state.isConnected = v),
  default: {fetch: () => Promise.resolve({isConnected: state.isConnected}), addEventListener: () => () => {}}
};
