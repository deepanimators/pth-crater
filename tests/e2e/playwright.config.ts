import { defineConfig, devices } from '@playwright/test'
import * as path from 'path'

// Isolated local target only. global-setup.ts refuses anything else.
export const BASE_URL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8765'
const root = path.resolve(__dirname, '../..')
const home = process.env.E2E_HOME || path.join(process.env.HOME || '', '.cache/tucbook-e2e')

export default defineConfig({
  testDir: './specs',
  globalSetup: './global-setup.ts',
  timeout: 60_000,
  expect: { timeout: 10_000 },
  fullyParallel: false,
  workers: 1, // one shared throwaway DB; specs create unique data but share sequences
  retries: 1,
  reporter: [['list'], ['html', { open: 'never' }], ['json', { outputFile: 'test-results/results.json' }]],
  use: {
    baseURL: BASE_URL,
    headless: true,
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    video: 'off',
    actionTimeout: 15_000,
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
  ],
  webServer: {
    // php -S with the Laravel router; env comes from setup/env.sh (never the production .env values)
    command: `bash -c '. tests/e2e/setup/env.sh && exec php -d error_reporting=0 -d display_errors=0 -S 127.0.0.1:8765 -t public server.php'`,
    cwd: root,
    url: `${BASE_URL}/login`,
    reuseExistingServer: true,
    timeout: 60_000,
    env: { PHP_CLI_SERVER_WORKERS: '4' },
  },
})
void home
