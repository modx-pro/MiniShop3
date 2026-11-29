import { expect, test } from '@playwright/test'

import { settingsUrl } from '../support/env.mjs'

/**
 * #822: smoke coverage for the key Settings sections used by extras.
 * Each section only checks that real data loads from the backend.
 */
for (const section of ['deliveries', 'payments', 'statuses', 'vendors', 'links', 'options']) {
  test(`${section} settings load from the real backend`, async ({ page }) => {
    await page.goto(settingsUrl(section))
    await expect(page.getByText(new RegExp(section, 'i')).first()).toBeVisible()
    await expect(page.locator('table, [role="grid"]').first()).toBeVisible()
  })
}
