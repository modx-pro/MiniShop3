import { expect, test } from '@playwright/test'

import { order } from '../fixtures/catalog.mjs'
import { managerUrl } from '../support/env.mjs'
import { withRestore } from '../support/fixtures.mjs'

/** #822: Manager Orders filter -> open -> inspect -> status change -> reload. */
test('order can be found, inspected and updated', async ({ page }) => {
  await page.goto(managerUrl('mgr/orders'))
  await page.getByPlaceholder(/order|number|search/i).first().fill(order.num)
  await expect(page.getByText(`#${order.num}`, { exact: true }).first()).toBeVisible()

  // OrdersGrid navigates via its row action, not by clicking the row label.
  await page.goto(`${managerUrl('mgr/order')}&id=${order.id}`)
  await expect(page.getByText(/delivery|payment/i).first()).toBeVisible()

  const status = page
    .locator('label')
    .filter({ hasText: /status/i })
    .first()
    .locator('..')
    .getByRole('combobox')

  await withRestore(
    () => status.innerText(),
    async (original) => {
      await status.click()
      await page.getByRole('option', { name: original.trim() }).first().click()
      await page.getByRole('button', { name: /save|apply/i }).first().click()
    },
    async () => {
      const current = (await status.innerText()).trim()
      await status.click()
      const changed = page.getByRole('option').filter({ hasNotText: current }).first()
      const changedName = (await changed.innerText()).trim()
      await changed.click()
      await page.getByRole('button', { name: /save|apply/i }).first().click()
      await page.reload()
      const afterReload = page
        .locator('label')
        .filter({ hasText: /status/i })
        .first()
        .locator('..')
        .getByRole('combobox')
      await expect(afterReload).toContainText(changedName)
    }
  )
})
