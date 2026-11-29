import { chromium } from '@playwright/test'

import { managerCredentials, managerUrl, storageStatePath } from '../support/env.mjs'

/**
 * Log in once and reuse the authenticated browser state across E2E specs (#822).
 * The real login flow is additionally covered by auth/manager-login.spec.mjs.
 */
export default async function globalSetup() {
  const { username, password } = managerCredentials()
  if (!username || !password) {
    throw new Error(
      'MS3_E2E_MANAGER_USER / MS3_E2E_MANAGER_PASSWORD are required for Browser E2E (#822)'
    )
  }

  const browser = await chromium.launch()
  try {
    const context = await browser.newContext()
    const page = await context.newPage()
    await page.goto(managerUrl())
    await page.getByLabel(/username|login/i).first().fill(username)
    await page.getByLabel(/password/i).first().fill(password)
    await page.getByRole('button', { name: /^(login|sign in)$/i }).first().click()
    await page.waitForLoadState('networkidle')

    if (page.url().includes('login')) {
      throw new Error('Manager login failed: check MS3_E2E_MANAGER_USER / PASSWORD')
    }

    await context.storageState({ path: storageStatePath() })
  } finally {
    await browser.close()
  }
}
