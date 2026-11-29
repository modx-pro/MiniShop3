/**
 * Shared tab position rules for product and order plugin tabs (#946).
 *
 * `??` keeps an explicit numeric zero, unlike `||` which turns it into the
 * default and sends a tab meant to be first to the end of the list.
 */
export const DEFAULT_TAB_POSITION = 100

export function normalizeTabPosition(position) {
  return position ?? DEFAULT_TAB_POSITION
}

export function compareTabPositions(a, b) {
  return normalizeTabPosition(a.position) - normalizeTabPosition(b.position)
}
