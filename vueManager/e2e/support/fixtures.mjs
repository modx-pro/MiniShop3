/** Unique, collision-free values for E2E fixtures (#822). */

export const unique = (prefix) => `${prefix}-e2e-${Date.now()}`

export const uniqueEmail = () => `${unique('customer')}@example.com`

/**
 * Run a mutating scenario and always restore the original value.
 * E2E tests must not leave shared MODX state behind for the next test.
 */
export const withRestore = async (read, restore, scenario) => {
  const original = await read()
  try {
    return await scenario()
  } finally {
    await restore(original)
  }
}
