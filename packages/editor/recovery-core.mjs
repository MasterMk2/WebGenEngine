// The backup codes' rules the account page keeps, without the page (docs/design/standalone.md §10.4).

/**
 * Whether leaving the page (another page, the browser's back, closing it) asks first: backup codes are
 * shown and nothing has been done to keep them (copied, saved as a file, printed, or ticked as kept).
 * Leaving takes them off the page and they are never shown again, while the server already holds them
 * (the review of #230, low-1).
 *
 * @param {{ shown?: number, kept?: boolean }} state
 */
export function askBeforeLeaving({ shown = 0, kept = false } = {}) {
  return shown > 0 && !kept;
}
