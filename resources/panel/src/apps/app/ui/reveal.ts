/** Whether the device asks for less motion. */
export function reducedMotion(): boolean {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

/**
 * The `ref` of a refusal: scrolled to as it appears, when it is out of sight. The button that asked is Telegram's own,
 * always in reach, so its answer may land above or below what is on screen, and pressing it would seem to do nothing.
 */
export function reveal(refusal: HTMLElement | null): void {
  if (refusal === null) return
  const { top, bottom } = refusal.getBoundingClientRect()
  if (top >= 0 && bottom <= window.innerHeight) return
  refusal.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' })
}
