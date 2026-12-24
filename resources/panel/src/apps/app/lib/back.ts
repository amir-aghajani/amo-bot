/* Where a screen's back button leads. The app may have been opened right on any screen — a button of the bot, a reload. */

/** Whether the app has a screen to go back to: the router counts its entries in the history's state. */
export function hasBehind(): boolean {
  const state: unknown = window.history.state

  return typeof state === 'object' && state !== null && 'idx' in state && typeof state.idx === 'number' && state.idx > 0
}

/**
 * A screen's `back` (ui/screen): where the customer came from while the app has somewhere to go back to, else
 * `fallback` — the screen this one belongs under. A screen that belongs right under home gives `back` alone.
 */
export function backTo(fallback: string): true | string {
  return hasBehind() ? true : fallback
}
