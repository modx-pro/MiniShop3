import { describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'

import { useSelectionReset } from './useSelectionReset.js'

describe('useSelectionReset (#1096)', () => {
  it('clears selection when page, sort or category changes', async () => {
    const first = ref(0)
    const rows = ref(20)
    const sortField = ref('id')
    const categoryId = ref(1)
    const clearSelection = vi.fn()

    useSelectionReset([first, rows, sortField, () => categoryId.value], clearSelection)
    await nextTick()
    expect(clearSelection).not.toHaveBeenCalled()

    first.value = 20
    await nextTick()
    expect(clearSelection).toHaveBeenCalledTimes(1)

    rows.value = 10
    sortField.value = 'name'
    categoryId.value = 2
    await nextTick()
    // Vue batches multiple source mutations into one watcher run per tick.
    expect(clearSelection).toHaveBeenCalledTimes(2)
  })

  it('reacts only to the sources it was given', async () => {
    const first = ref(0)
    const filterValues = ref({ name: '' })
    const clearSelection = vi.fn()

    useSelectionReset([first], clearSelection)
    filterValues.value.name = 'a'
    await nextTick()
    expect(clearSelection).not.toHaveBeenCalled()

    first.value = 20
    await nextTick()
    expect(clearSelection).toHaveBeenCalledTimes(1)
  })
})
