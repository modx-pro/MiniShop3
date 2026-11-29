import { expect, test } from '@playwright/test'

import { option, product, settings } from '../fixtures/catalog.mjs'
import { storefrontUrl } from '../support/env.mjs'
import { uniqueEmail } from '../support/fixtures.mjs'

/**
 * #822: Storefront -> Cart -> Checkout -> Order smoke journey.
 * Real backend, no API mocks; external gateways are never contacted.
 */
test('guest checkout creates an order', async ({ page }) => {
  const email = uniqueEmail()
  let orderId = ''

  await test.step('add product with options', async () => {
    await page.goto(storefrontUrl())
    await page.getByText(product.pagetitle).first().click()
    await page
      .getByRole('button', { name: new RegExp(option.initial, 'i') })
      .first()
      .click()
    await page.getByRole('button', { name: /add to cart/i }).first().click()
    await expect(page.getByText(/added|cart/i).first()).toBeVisible()
  })

  await test.step('change quantity in cart', async () => {
    await page.goto(storefrontUrl('/cart'))
    const count = page.getByLabel(/quantity|count/i).first()
    await count.fill('2')
    await page.getByRole('button', { name: /update|save/i }).first().click()
    await expect(page.getByText(product.pagetitle).first()).toBeVisible()
  })

  await test.step('checkout with delivery and payment', async () => {
    await page.goto(storefrontUrl('/checkout'))
    await page.getByLabel(/name/i).first().fill('E2E Customer')
    await page.getByLabel(/email/i).first().fill(email)
    await page.getByLabel(/delivery/i).first().selectOption(String(settings.deliveryId))
    await page.getByLabel(/payment/i).first().selectOption(String(settings.paymentId))
    await page.getByRole('button', { name: /place order|checkout/i }).first().click()
  })

  await test.step('verify created order', async () => {
    await expect(page).toHaveURL(/msorder=|order=|\/thanks|\/success/i)
    const target = new URL(page.url())
    orderId =
      target.searchParams.get('msorder') ||
      target.searchParams.get('order') ||
      target.pathname.match(/\/(?:order|thanks|success)\/([^/]+)/)?.[1] ||
      ''
    await expect(page.getByText(/order|заказ/i).first()).toBeVisible()
    expect(orderId, 'thank-you URL must carry the created order id').not.toBe('')
  })
})
