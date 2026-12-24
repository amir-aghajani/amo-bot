import { afterEach, describe, expect, it } from 'vitest'
import { backTo, hasBehind } from '@/apps/app/lib/back'

const before: unknown = window.history.state

afterEach(() => window.history.replaceState(before, ''))

describe('back', () => {
  it('leads where the customer came from once the router moved', () => {
    window.history.replaceState({ idx: 2 }, '')

    expect(hasBehind()).toBe(true)
    expect(backTo('/support')).toBe(true)
  })

  it('leads to the screen above for an app opened right on this one', () => {
    for (const state of [{ idx: 0 }, null, {}, { idx: '3' }]) {
      window.history.replaceState(state, '')

      expect(hasBehind()).toBe(false)
      expect(backTo('/support')).toBe('/support')
    }
  })
})
