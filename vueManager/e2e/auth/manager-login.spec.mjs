import { expect, test } from '@playwright/test'

import { managerCredentials, managerUrl } from '../support/env.mjs'

/**
 * Real login flow smoke (#822). All other specs reuse the state from global
 * setup; this one verifies that the setup itself still reflects reality.
 */
test.describe('manager login', () => {
  // Playwright >=1.24 keeps the config-level state for undefined; an empty
  // state is required to exercise the real login flow.
  test.use({ storageState: { cookies: [], origins: [] } })

  test('manager can sign in and reach the component page', async ({ page }) => {
    const { username, password } = managerCredentials()
    await page.goto(managerUrl())

    await page.getByLabel(/username|login/i).first().fill(username)
    await page.getByLabel(/password/i).first().fill(password)
    await page.getByRole('button', { name: /^(login|sign in)$/i }).first().click()

    await expect(page).not.toHaveURL(/login/i)
    await expect(page.getByText(/mini.?shop\s*3/i).first()).toBeVisible({
      timeout: 15_000,
    })
  })
})
