import { describe, expect, it } from 'vitest'
import { ref } from 'vue'

import { useSelectAll } from './useSelectAll.js'

describe('useSelectAll (#1096)', () => {
  const make = () => {
    const rows = ref([{ id: 1 }, { id: 2 }])
    const selectedItems = ref([])
    const isSelected = row => selectedItems.value.some(item => item.id === row.id)
    const selectAll = useSelectAll(rows, selectedItems, isSelected)

    return { rows, selectedItems, selectAll }
  }

  it('follows the actual selection instead of keeping its own state', () => {
    const { selectedItems, selectAll } = make()

    expect(selectAll.value).toBe(false)
    selectedItems.value = [{ id: 1 }]
    expect(selectAll.value).toBe(false)
    selectedItems.value = [{ id: 1 }, { id: 2 }]
    expect(selectAll.value).toBe(true)
  })

  it('becomes false again after selection is cleared (bulk delete)', () => {
    const { selectedItems, selectAll } = make()

    selectAll.value = true
    expect(selectAll.value).toBe(true)

    selectedItems.value = []
    expect(selectAll.value).toBe(false)
  })

  it('selects and clears every row through the setter', () => {
    const { rows, selectedItems, selectAll } = make()

    selectAll.value = true
    expect(selectedItems.value.map(row => row.id)).toEqual([1, 2])

    selectAll.value = false
    expect(selectedItems.value).toEqual([])

    rows.value = [{ id: 3 }]
    selectAll.value = true
    expect(selectedItems.value.map(row => row.id)).toEqual([3])
  })

  it('stays false for an empty page', () => {
    const { rows, selectAll } = make()

    rows.value = []
    expect(selectAll.value).toBe(false)
  })
})
