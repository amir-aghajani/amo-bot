import { describe, expect, it } from 'vitest'
import { nextKey } from '@/lib/next-key'

/* The key of a row added to a list edited in place (lib/next-key): never one a row on screen has. */

describe('nextKey', () => {
  it('starts an empty list at 0', () => {
    expect(nextKey([])).toBe(0)
  })

  it('goes one past the largest, whatever the order and the gaps removed rows left', () => {
    expect(nextKey([0])).toBe(1)
    expect(nextKey([4, 0, 2])).toBe(5)
  })
})
