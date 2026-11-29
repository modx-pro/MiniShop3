import { expect, test } from '@playwright/test'

import { customer, order, product } from '../fixtures/catalog.mjs'
import { managerUrl, resourceUrl, settingsUrl } from '../support/env.mjs'

/**
 * #822: limited visual regression for stable Manager screens.
 * Separate `@visual` tag: not part of the per-PR E2E smoke set.
 *
 * Baselines must be generated once on the pinned test environment with
 * `npm run test:e2e:visual -- --update-snapshots` and committed.
 */
const screens = [
  ['products', managerUrl('resource/index')],
  ['product-edit', resourceUrl(product.id)],
  ['product-options', resourceUrl(product.id)],
  ['orders', managerUrl('mgr/orders')],
  ['order-view', `${managerUrl('mgr/order')}&id=${order.id}`],
  ['customers', `${managerUrl('mgr/customers')}&customer_id=${customer.id}`],
  ['settings', settingsUrl('statuses')],
  ['deliveries', settingsUrl('deliveries')],
  ['payments', settingsUrl('payments')],
]

for (const [name, url] of screens) {
  test(`${name} screen @visual`, async ({ page }) => {
    await page.goto(url)
    if (name === 'product-options') {
      await page.getByRole('tab', { name: /options/i }).first().click()
    }
    await expect(page.locator('body')).toBeVisible()
    await expect(page).toHaveScreenshot(`${name}.png`, {
      animations: 'disabled',
      mask: [page.locator('time'), page.locator('[title*="updated"]')],
    })
  })
}
