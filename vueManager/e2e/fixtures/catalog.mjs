/**
 * Deterministic E2E fixtures (#822).
 *
 * CI seeds an isolated MODX database with exactly these ids and values; local
 * runs can override them with env variables. Tests must not rely on state from
 * a previous test, so every spec (re)creates or reads its own fixture.
 */

export const product = {
  id: Number(process.env.MS3_E2E_PRODUCT_ID || 1),
  pagetitle: process.env.MS3_E2E_PRODUCT_TITLE || 'E2E Test Product',
  price: Number(process.env.MS3_E2E_PRODUCT_PRICE || 100),
}

export const category = {
  id: Number(process.env.MS3_E2E_CATEGORY_ID || 1),
  pagetitle: process.env.MS3_E2E_CATEGORY_TITLE || 'E2E Test Category',
}

export const order = {
  id: Number(process.env.MS3_E2E_ORDER_ID || 1),
  num: process.env.MS3_E2E_ORDER_NUM || 'e2e-0001',
}

export const customer = {
  id: Number(process.env.MS3_E2E_CUSTOMER_ID || 1),
  email: process.env.MS3_E2E_CUSTOMER_EMAIL || 'e2e@example.com',
}

export const option = {
  key: process.env.MS3_E2E_OPTION_KEY || 'color',
  initial: process.env.MS3_E2E_OPTION_INITIAL || 'Red',
  changed: process.env.MS3_E2E_OPTION_CHANGED || 'Blue',
  multi: (process.env.MS3_E2E_OPTION_MULTI || 'S,M').split(','),
}

export const settings = {
  deliveryId: Number(process.env.MS3_E2E_DELIVERY_ID || 1),
  paymentId: Number(process.env.MS3_E2E_PAYMENT_ID || 1),
}
