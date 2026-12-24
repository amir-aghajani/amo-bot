import { act, renderHook } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useSettled } from '@/lib/use-settled'

/*
 * What typing or ticking settles on (lib/use-settled): the first value at once, a later one only after it stayed a
 * moment, and the same choices made afresh no change at all.
 */

beforeEach(() => {
  vi.useFakeTimers()
})

const wait = (ms: number) => act(() => vi.advanceTimersByTime(ms))

describe('a value that settles', () => {
  it('is there at once first, then follows once it stayed the same a moment', () => {
    const { result, rerender } = renderHook(({ value }) => useSettled(value, 300), { initialProps: { value: 'a' } })
    expect(result.current).toBe('a')

    rerender({ value: 'am' })
    wait(299)
    rerender({ value: 'ami' })
    wait(299)
    expect(result.current).toBe('a')

    wait(1)
    expect(result.current).toBe('ami')
  })

  it('keeps its identity while the same choices are made afresh on each render', () => {
    const { result, rerender } = renderHook(({ value }) => useSettled(value, 300), { initialProps: { value: { plan_ids: [3, 1] } } })
    const first = result.current

    rerender({ value: { plan_ids: [3, 1] } })
    wait(300)

    expect(result.current).toBe(first)
  })
})
