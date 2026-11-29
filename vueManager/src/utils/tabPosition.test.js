import { describe, expect, it } from 'vitest'

import { compareTabPositions, DEFAULT_TAB_POSITION, normalizeTabPosition } from './tabPosition.js'

describe('tabPosition', () => {
  it('keeps an explicit zero instead of replacing it with the default (#946)', () => {
    expect(normalizeTabPosition(0)).toBe(0)
    expect(normalizeTabPosition(5)).toBe(5)
    expect(normalizeTabPosition(-1)).toBe(-1)
    expect(normalizeTabPosition('0')).toBe('0')
  })

  it('defaults only missing positions', () => {
    expect(normalizeTabPosition(undefined)).toBe(DEFAULT_TAB_POSITION)
    expect(normalizeTabPosition(null)).toBe(DEFAULT_TAB_POSITION)
  })

  it('passes through non-null falsy values exactly like ?? does', () => {
    // Same semantics as the order registry: only null/undefined get the default.
    expect(normalizeTabPosition(false)).toBe(false)
    expect(normalizeTabPosition('')).toBe('')
    expect(Number.isNaN(normalizeTabPosition(Number.NaN))).toBe(true)
  })

  it('sorts plugin tabs by position with zero before the default', () => {
    const tabs = [
      { key: 'late', position: undefined },
      { key: 'first', position: 0 },
      { key: 'before-first', position: -1 },
      { key: 'middle', position: 5 },
    ]

    expect([...tabs].sort(compareTabPositions).map(t => t.key)).toEqual([
      'before-first',
      'first',
      'middle',
      'late',
    ])
  })

  it('leaves equal positions in registration order (stable sort)', () => {
    const tabs = [
      { key: 'builtin', position: 0 },
      { key: 'plugin', position: 0 },
    ]

    expect([...tabs].sort(compareTabPositions).map(t => t.key)).toEqual(['builtin', 'plugin'])
  })
})
