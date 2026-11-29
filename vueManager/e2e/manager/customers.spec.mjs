import { expect, test } from '@playwright/test'

import { customer } from '../fixtures/catalog.mjs'
import { managerUrl } from '../support/env.mjs'

/** #822: Manager Customers search -> open -> inspect stable user data. */
test('customer can be searched and inspected', async ({ page }) => {
  await page.goto(managerUrl('mgr/customers'))
  await page.getByPlaceholder(/search/i).first().fill(customer.email)
  await page.getByText(customer.email, { exact: true }).first().click()

  await expect(page.getByText(customer.email, { exact: true }).first()).toBeVisible()
  await expect(page.getByText(/orders|addresses/i).first()).toBeVisible()
})
