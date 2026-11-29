import { watch } from 'vue'

/**
 * Clear bulk selection when the visible dataset changes (#1096).
 *
 * @param {Array<import('vue').Ref|Function>} sources - page/filter/sort/category sources
 * @param {() => void} clearSelection - selection reset callback
 */
export function useSelectionReset(sources, clearSelection) {
  watch(sources, () => clearSelection(), { deep: true })
}
