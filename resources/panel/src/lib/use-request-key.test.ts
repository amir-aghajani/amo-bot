import { renderHook } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { requestParts, useRequestKey } from '@/lib/use-request-key'

/*
 * The Idempotency-Key of a change a form sends (lib/use-request-key): the same while the same change goes again, a new
 * one for another change and after one went through — each part compared as it is, a picked file by itself.
 */

describe('a change’s key', () => {
  it('stays while the same change is sent again, and is another for another change', () => {
    const { result } = renderHook(() => useRequestKey())
    const first = result.current.keyFor(['add', '50000', 'هدیه'])

    expect(first).toMatch(/^[0-9a-f]{32}$/)
    expect(result.current.keyFor(['add', '50000', 'هدیه'])).toBe(first)
    const edited = result.current.keyFor(['add', '60000', 'هدیه'])
    expect(edited).not.toBe(first)
  })

  it('is the one it went under before, though another change was sent since', () => {
    const { result } = renderHook(() => useRequestKey())
    // Its answer was lost: the server may have made it.
    const lost = result.current.keyFor(['add', '50000', 'هدیه'])
    const other = result.current.keyFor(['add', '60000', 'هدیه'])
    expect(result.current.keyFor(['add', '50000', 'هدیه'])).toBe(lost)
    expect(result.current.keyFor(['add', '60000', 'هدیه'])).toBe(other)

    result.current.done()

    expect(result.current.keyFor(['add', '50000', 'هدیه']), 'the other went through, this one is not known to have').toBe(lost)
    expect(result.current.keyFor(['add', '60000', 'هدیه']), 'gone through: the same again is a change of its own').not.toBe(other)
  })

  it('is a new one once the change went through, the same change again included', () => {
    const { result, rerender } = renderHook(() => useRequestKey())
    const first = result.current.keyFor(['remove', '1.5', ''])

    result.current.done()
    rerender()

    expect(result.current.keyFor(['remove', '1.5', ''])).not.toBe(first)
  })

  it('stays while a request with a list in it goes again, and is another for another list', () => {
    const { result } = renderHook(() => useRequestKey())
    const request = (picks: number[]) => ({ plan_id: 7, amount: '120000 ', with_gifts: true, gift_picks: picks })
    const first = result.current.keyFor(['plan', ...requestParts(request([12, 45]))])

    expect(result.current.keyFor(['plan', ...requestParts({ ...request([12, 45]), amount: '120000' })])).toBe(first)
    expect(result.current.keyFor(['plan', ...requestParts(request([12, 46]))])).not.toBe(first)
    const none = result.current.keyFor(requestParts(request([])))
    expect(result.current.keyFor(requestParts(request([])))).toBe(none)
    expect(result.current.keyFor(requestParts({ ...request([]), with_gifts: false }))).not.toBe(none)
  })

  it('stays though what the form only showed moved meanwhile — a price with its currency, the gifts', () => {
    const { result } = renderHook(() => useRequestKey())
    const request = { plan_id: 3, expected_gb_price: '2900.00', server_id: 1, payment: 'wallet', amount: '50000', expected_gifts: 'a1' }
    const first = result.current.keyFor(requestParts(request))

    expect(result.current.keyFor(requestParts({ ...request, expected_gb_price: '2910.00', expected_gifts: 'b2' }))).toBe(first)
    expect(result.current.keyFor(requestParts({ ...request, amount: '60000' }))).not.toBe(first)
  })

  it('tells two pictures of one name apart', () => {
    const { result } = renderHook(() => useRequestKey())
    const picture = new File(['a'], 'speed.png', { type: 'image/png' })
    const first = result.current.keyFor(['بررسی می‌کنیم.', picture])

    expect(result.current.keyFor(['بررسی می‌کنیم.', picture])).toBe(first)
    const other = new File(['b'], 'speed.png', { type: 'image/png' })
    const second = result.current.keyFor(['بررسی می‌کنیم.', other])
    expect(second).not.toBe(first)

    const field = result.current.keyFor(requestParts({ body: 'بررسی می‌کنیم.', file: picture }))
    expect(result.current.keyFor(requestParts({ body: 'بررسی می‌کنیم.', file: picture }))).toBe(field)
    expect(result.current.keyFor(requestParts({ body: 'بررسی می‌کنیم.', file: other }))).not.toBe(field)
  })
})
