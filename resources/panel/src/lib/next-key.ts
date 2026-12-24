/** A new row's key in a list edited in place: one past the list's largest (0 for the first). The draft's own, never sent. */
export function nextKey(keys: readonly number[]): number {
  return Math.max(-1, ...keys) + 1
}
