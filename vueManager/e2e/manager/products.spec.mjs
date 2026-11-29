import { expect, test } from '@playwright/test'

import { product } from '../fixtures/catalog.mjs'
import { resourceUrl } from '../support/env.mjs'
import { unique, withRestore } from '../support/fixtures.mjs'

/** #822: basic Manager product edit -> save -> reload scenario. */
test('product edit survives reload', async ({ page }) => {
  await page.goto(resourceUrl(product.id))
  const title = page.getByLabel(/^name$/i).first()
  await expect(title).toBeVisible()

  const changed = unique(product.pagetitle)
  await withRestore(
    () => title.inputValue(),
    async (original) => {
      await title.fill(original)
      await page.getByRole('button', { name: /^(save|apply)$/i }).first().click()
    },
    async () => {
      await title.fill(changed)
      await page.getByRole('button', { name: /^(save|apply)$/i }).first().click()
      await page.reload()
      await expect(page.getByLabel(/^name$/i).first()).toHaveValue(changed)
    }
  )
})
