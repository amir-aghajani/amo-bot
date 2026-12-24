/** What keyedTo() reads of a key press (a KeyboardEvent, React's or the browser's). */
interface KeyPress {
  key: string
  altKey: boolean
  ctrlKey: boolean
  metaKey: boolean
}

/**
 * Where a key takes the pick of a row of `count` choices standing at `at`: an arrow to the one beside it, round the ends —
 * in the reading direction, and up and down too where `vertical` —, Home and End to the first and the last; null for any
 * other key, and for one pressed with a modifier, which is the browser's (Alt and an arrow goes back a page).
 */
export function keyedTo(press: KeyPress, at: number, count: number, { rtl, vertical }: { rtl: boolean; vertical: boolean }): number | null {
  if (count === 0 || press.altKey || press.ctrlKey || press.metaKey) return null
  const [forward, backward] = rtl ? ['ArrowLeft', 'ArrowRight'] : ['ArrowRight', 'ArrowLeft']
  if (press.key === forward || (vertical && press.key === 'ArrowDown')) return (at + 1) % count
  if (press.key === backward || (vertical && press.key === 'ArrowUp')) return (at - 1 + count) % count
  if (press.key === 'Home') return 0
  if (press.key === 'End') return count - 1
  return null
}
