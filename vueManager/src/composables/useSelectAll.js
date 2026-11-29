import { computed } from 'vue'

/**
 * Header checkbox state derived from the real selection (#1096).
 *
 * Keeping `selectAll` as an independent ref lets it drift away from
 * `selectedItems` after bulk operations or data reloads, which leaves a
 * checked header above an empty selection.
 *
 * @param {import('vue').Ref<Array>} rows - rows on the current page
 * @param {import('vue').Ref<Array>} selectedItems - actual selection
 * @param {(row: any) => boolean} isSelected - selection predicate
 * @returns {import('vue').WritableComputedRef<boolean>}
 */
export function useSelectAll(rows, selectedItems, isSelected) {
  return computed({
    get: () => rows.value.length > 0 && rows.value.every(row => isSelected(row)),
    set: checked => {
      selectedItems.value = checked ? [...rows.value] : []
    },
  })
}
