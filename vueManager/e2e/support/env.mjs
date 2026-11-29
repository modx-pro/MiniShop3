/**
 * Shared E2E environment helpers (#822).
 *
 * Nothing here depends on Vue internals: tests navigate to real MODX Manager
 * pages and assert user-visible results.
 */

export const baseURL = () => process.env.MS3_E2E_BASE_URL || 'http://127.0.0.1:8080'

export const managerPath = () => process.env.MS3_E2E_MANAGER_PATH || '/manager/index.php'

export const managerUrl = (action = '') => {
  const query = action ? `?a=${action}&namespace=minishop3` : '?namespace=minishop3'

  return `${baseURL()}${managerPath()}${query}`
}

/**
 * Products and categories are regular MODX resources, not MiniShop3 mgr actions.
 * MiniShop3 injects product-tabs / category Vue modules into resource/update.
 */
export const resourceUrl = (id) =>
  `${baseURL()}${managerPath()}?a=resource/update&id=${id}`

export const settingsUrl = (section) =>
  `${managerUrl('mgr/settings')}#tab-${section}`

export const storefrontPath = () => process.env.MS3_E2E_STOREFRONT_PATH || ''

export const storefrontUrl = (path = '') => `${baseURL()}${storefrontPath()}${path}`

export const storageStatePath = () =>
  process.env.MS3_E2E_STORAGE_STATE || './e2e/.auth/manager.json'

export const managerCredentials = () => ({
  username: process.env.MS3_E2E_MANAGER_USER || '',
  password: process.env.MS3_E2E_MANAGER_PASSWORD || '',
})
