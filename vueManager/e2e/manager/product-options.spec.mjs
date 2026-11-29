import { expect, test } from '@playwright/test'

import { option, product } from '../fixtures/catalog.mjs'
import { resourceUrl } from '../support/env.mjs'
import { unique } from '../support/fixtures.mjs'

/**
 * #822: historical product-options regression through the real Manager UI,
 * real API and real database. A unique key keeps this test independent from
 * other specs and from production data.
 */
test('removed product option does not come back after save and reload', async ({
  page,
}) => {
  const key = unique(option.key)

  await page.goto(resourceUrl(product.id))
  await page.getByRole('tab', { name: /options/i }).first().click()

  await test.step('add option with several values', async () => {
    await page.getByRole('button', { name: /add option/i }).first().click()
    await page.getByLabel(/key|name/i).last().fill(key)
    await page.getByLabel(/value/i).last().fill(option.multi.join(','))
    await page.getByRole('button', { name: /^(save|apply)$/i }).first().click()
    await page.reload()
    await page.getByRole('tab', { name: /options/i }).first().click()
    await expect(page.getByText(key, { exact: true }).first()).toBeVisible()
  })

  await test.step('change option value', async () => {
    await page.getByText(key, { exact: true }).first().click()
    await page.getByLabel(/value/i).last().fill(option.changed)
    await page.getByRole('button', { name: /^(save|apply)$/i }).first().click()
    await page.reload()
    await page.getByRole('tab', { name: /options/i }).first().click()
    await expect(page.getByText(option.changed).first()).toBeVisible()
  })

  await test.step('remove option and verify it stays removed', async () => {
    await page.getByText(key, { exact: true }).first().click()
    await page.getByRole('button', { name: /remove|delete/i }).last().click()
    await page.getByRole('button', { name: /^(save|apply)$/i }).first().click()
    await page.reload()
    await page.getByRole('tab', { name: /options/i }).first().click()
    await expect(page.getByText(key, { exact: true })).toHaveCount(0)
  })
})
