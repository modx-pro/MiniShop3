import { defineConfig, devices } from '@playwright/test'

import { baseURL, storageStatePath } from './e2e/support/env.mjs'

const isCI = Boolean(process.env.CI)

/**
 * Browser E2E layer (#822). Vitest/happy-dom stays the component/unit layer;
 * this config drives a real Chromium against a real MODX Manager + backend.
 */
export default defineConfig({
  testDir: './e2e',
  outputDir: './e2e/artifacts',
  globalSetup: './e2e/auth/global-setup.mjs',
  fullyParallel: false,
  forbidOnly: isCI,
  retries: isCI ? 1 : 0,
  workers: 1,
  reporter: isCI
    ? [['list'], ['html', { outputFolder: 'e2e/report', open: 'never' }], ['github']]
    : [['list']],
  use: {
    baseURL: baseURL(),
    storageState: storageStatePath(),
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: process.env.MS3_E2E_VIDEO === '1' ? 'retain-on-failure' : 'off',
    ...devices['Desktop Chrome'],
  },
  projects: [
    { name: 'auth', testMatch: /auth\/.*\.spec\.mjs/ },
    { name: 'manager', testMatch: /manager\/.*\.spec\.mjs/ },
    { name: 'storefront', testMatch: /storefront\/.*\.spec\.mjs/ },
    { name: 'visual', testMatch: /visual\/.*\.spec\.mjs/ },
  ],
  webServer: process.env.MS3_E2E_WEB_SERVER
    ? {
        command: process.env.MS3_E2E_WEB_SERVER,
        url: baseURL(),
        reuseExistingServer: !isCI,
        timeout: 120_000,
      }
    : undefined,
})
