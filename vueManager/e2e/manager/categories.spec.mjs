import { expect, test } from '@playwright/test'

import { category } from '../fixtures/catalog.mjs'
import { resourceUrl } from '../support/env.mjs'
import { unique, withRestore } from '../support/fixtures.mjs'

/** #822: basic Manager category edit -> save -> reload scenario. */
test('category edit survives reload', async ({ page }) => {
  await page.goto(resourceUrl(category.id))
  const title = page.getByLabel(/^name$/i).first()
  await expect(title).toBeVisible()

  const changed = unique(category.pagetitle)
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
