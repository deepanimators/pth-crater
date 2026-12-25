// extra.apiBaseUrl matches nothing real: tests never touch production hosts.
module.exports = {
  __esModule: true,
  default: {manifest: {version: '6.0.2', extra: {apiBaseUrl: 'https://api.test.invalid', lockApiBaseUrl: true}}}
};
