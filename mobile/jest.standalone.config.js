/**
 * Standalone jest config for the mobile app. mobile/package.json is intentionally NOT modified:
 * dependencies for tests live in tests/mobile-jest/package.json (npm install there).
 *
 * Run:  cd tests/mobile-jest && npm install && npm test
 *   (equivalent: npx jest --config mobile/jest.standalone.config.js --rootDir mobile  from tests/mobile-jest)
 */
const path = require('path');

const depsDir = path.resolve(__dirname, '../tests/mobile-jest/node_modules');
const src = path.resolve(__dirname, 'src');
const mocks = path.resolve(__dirname, '__tests__/mocks');

module.exports = {
  rootDir: __dirname,
  preset: path.join(depsDir, 'react-native'), // haste + native bridge mocks for react-native
  testEnvironment: 'node',
  testMatch: ['<rootDir>/__tests__/**/*.test.js'],
  // dependencies are installed next to the tests, not in mobile/
  modulePaths: [depsDir],
  moduleDirectories: ['node_modules', depsDir],
  transform: {
    '^.+\\.(js|ts|tsx)$': [
      path.join(depsDir, 'babel-jest'),
      {
        configFile: false,
        babelrc: false,
        presets: [require.resolve(path.join(depsDir, 'babel-preset-expo'))]
      }
    ]
  },
  transformIgnorePatterns: [
    '/node_modules/(?!(react-native|@react-native|react-native-responsive-screen|styled-components)/)'
  ],
  moduleNameMapper: {
    '^@/(.*)$': `${src}/$1`,
    '^(stores|screens|locales|utils|components)/(.*)$': `${src}/$1/$2`,
    // native/expo modules that cannot run under node
    '^expo-constants$': `${mocks}/expo-constants.js`,
    '^expo-localization$': `${mocks}/expo-localization.js`,
    '^@react-native-community/netinfo$': `${mocks}/netinfo.js`,
    '^@react-native-async-storage/async-storage$': `${mocks}/async-storage.js`,
    '^expo-updates$': `${mocks}/generic.js`,
    '^expo-.*$': `${mocks}/generic.js`,
    '^react-native-appearance$': `${mocks}/generic.js`,
    '\\.(png|jpg|jpeg|gif|ttf)$': `${mocks}/file.js`
  },
  setupFiles: ['<rootDir>/__tests__/setup.js'],
  clearMocks: true
};
