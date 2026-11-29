import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

import { afterEach, describe, expect, it } from 'vitest'

const read = relative => readFileSync(resolve(import.meta.dirname, '../..', relative), 'utf8')

const injected = []

function injectCss(css) {
  const style = document.createElement('style')
  style.textContent = css
  document.head.append(style)
  injected.push(style)
}

afterEach(() => {
  injected.splice(0).forEach(style => style.remove())
  document.querySelectorAll('.test-chips, .test-input').forEach(el => el.remove())
})

describe('product field height (#1098)', () => {
  const chips = read('vueManager/src/components/OptionsChips.vue')
  const primevue = read('vueManager/src/scss/primevue.scss')
  const formStyles = read('vueManager/src/utils/formStyles.js')

  it('does not impose a global height on every Vue field', () => {
    // The Modx preset owns field height (32px); runtime formStyles handles Aura.
    expect(primevue).not.toContain('--ms3-field-control-height')
    expect(formStyles).toContain('height: 2.25rem !important')
  })

  it('makes option chips follow the active theme token', () => {
    expect(chips).toContain('min-height: var(--p-modx-field-height, 2.25rem)')
    expect(chips).not.toContain('min-height: 2.5rem')
    expect(chips).toContain('padding: 0.125rem 0.375rem')
  })

  it('matches Modx input height when the theme token is set', () => {
    injectCss(`
      :root { --p-modx-field-height: 2rem; }
      .test-input { height: var(--p-modx-field-height); box-sizing: border-box; }
      .test-chips { min-height: var(--p-modx-field-height, 2.25rem); box-sizing: border-box; }
    `)
    const input = document.createElement('input')
    input.className = 'test-input p-inputtext'
    const container = document.createElement('div')
    container.className = 'test-chips chips-container'
    document.body.append(input, container)

    expect(getComputedStyle(input).height).toBe('32px')
    expect(getComputedStyle(container).minHeight).toBe('32px')
  })

  it('fits the Modx 32px field height including chip padding', () => {
    const containerMatch = chips.match(/\.chips-container\s*\{[^}]*padding:\s*([\d.]+)rem/)
    const chipMatch = chips.match(/\.chip-item\s*\{[^}]*padding:\s*([\d.]+)rem/)
    expect(containerMatch).not.toBeNull()
    expect(chipMatch).not.toBeNull()

    const rem = value => Number(value) * 16
    // container padding + borders + chip line box + chip padding
    const intrinsic = 2 * rem(containerMatch[1]) + 2 + 14 * 1.25 + 2 * rem(chipMatch[1])
    expect(intrinsic).toBeLessThanOrEqual(32)
  })

  it('keeps the 2.25rem fallback when no theme token exists', () => {
    injectCss(`
      .test-chips { min-height: var(--p-modx-field-height, 2.25rem); box-sizing: border-box; }
    `)
    const container = document.createElement('div')
    container.className = 'test-chips chips-container'
    document.body.append(container)

    expect(getComputedStyle(container).minHeight).toBe('36px')
  })
})
