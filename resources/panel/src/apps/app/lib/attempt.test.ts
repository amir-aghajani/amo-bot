import { describe, expect, it } from 'vitest'
import { askedAnew, attemptMark, judged, openAttempts } from '@/apps/app/lib/attempt'
import { ApiError } from '@/lib/api'

/*
 * What an Idempotency-Key is kept for (lib/attempt): the same wish pressed again after a lost answer must find its own
 * key — or it is paid twice —, and another wish must not.
 */

const order = { plan_id: 3, server_id: 7, method_id: 1, gift_picks: [12, 40], expected_amount: '90000', expected_gifts: 'a1' }

describe("an attempt's mark", () => {
  it('is the same whichever gift is picked: a page read again after a lost answer may offer others, or none', () => {
    const { gift_picks: _picks, ...none } = order
    expect(attemptMark({ ...order, gift_picks: [12, 41] })).toBe(attemptMark(order))
    expect(attemptMark(none)).toBe(attemptMark(order))
  })

  it('leaves out what the screen showed: read again after a lost answer, the order is still the same one', () => {
    expect(attemptMark({ ...order, expected_amount: '100000', expected_gifts: 'b2', expected_replaces: 'c3' })).toBe(attemptMark(order))
  })

  it('leaves out how it is paid and made: the first may have emptied the wallet and used the code, the screen forgot the rest', () => {
    const coded = { ...order, discount_code: 'NOWRUZ', name_mode: 'custom', client_name: 'my-vpn' }
    expect(attemptMark(coded)).toBe(attemptMark(order))
    expect(attemptMark({ ...order, method_id: 2 })).toBe(attemptMark(order))
    expect(attemptMark({ ...order, server_id: 8 })).toBe(attemptMark(order))
  })

  it("is a renewal's whether it names its plan and method or not: a service without a plan has one once renewed", () => {
    expect(attemptMark({ method_id: 1, method: 'extend' })).toBe(attemptMark({ method_id: 1, plan_id: 3, method: 'reset_time' }))
  })

  it('leaves them out of what is inside too: an extra at another price is the same extra', () => {
    const extra = { kind: 'traffic', quantity: 10, rest: { method_id: 1, expected_amount: '18000.00' } }
    expect(attemptMark({ ...extra, rest: { method_id: 2, discount_code: 'NOWRUZ', expected_amount: '20000.00' } })).toBe(attemptMark(extra))
    expect(attemptMark({ ...extra, quantity: 20 })).not.toBe(attemptMark(extra))
    expect(attemptMark({ ...extra, kind: 'time' })).not.toBe(attemptMark(extra))
  })

  it('is another for another package, amount or recipient', () => {
    expect(attemptMark({ gb: 10, days: 30, method_id: 1 })).not.toBe(attemptMark({ gb: 20, days: 30, method_id: 1 }))
    expect(attemptMark({ amount: '50000', method_id: 1 })).not.toBe(attemptMark({ amount: '60000', method_id: 1 }))
    expect(attemptMark({ telegram_id: '7001', amount: '50000' })).not.toBe(attemptMark({ telegram_id: '7002', amount: '50000' }))
  })
})

describe('what an answer says of the attempt', () => {
  it('ends it once the shop judged it', () => {
    expect([409, 422].map((status) => judged(new ApiError(status, '')))).toEqual([true, true])
  })

  it('leaves it open while nobody knows what became of it', () => {
    expect([0, 401, 403, 404, 408, 429, 500, 502, 503].filter((status) => judged(new ApiError(status, '')))).toEqual([])
    expect(judged(new ApiError(409, '', {}, { foreign: true }))).toBe(false)
    expect(judged(new TypeError('Failed to fetch'))).toBe(false)
  })

  it('says when its unpaid order was made otherwise than asked now', () => {
    expect(askedAnew(new ApiError(422, '', { idempotency_key: ['…'] }), false)).toBe(true)
    expect(askedAnew(new ApiError(422, '', { gift_picks: ['…'] }), true)).toBe(false)
  })

  it("takes a price or gifts refused for the unpaid order's own only of a request sent again: of a new one they are today's", () => {
    const repriced = new ApiError(409, '', { expected_amount: ['…'] })
    expect([askedAnew(repriced, true), askedAnew(repriced, false)]).toEqual([true, false])
    expect(askedAnew(new ApiError(409, '', { expected_gifts: ['…'] }), true)).toBe(true)
    // Cancelled since, or a renewal paid and not made: the customer reads why before they pay again.
    expect(askedAnew(new ApiError(409, 'cancelled'), true)).toBe(false)
    expect(askedAnew(new ApiError(503, '', { expected_amount: ['…'] }), true)).toBe(false)
  })
})

describe('the attempts a device kept', () => {
  const now = Date.parse('2026-10-07T12:00:00Z')

  it('are those of the last day', () => {
    const kept = { recent: { key: 'k1', at: now - 3_600_000 }, old: { key: 'k2', at: now - 90_000_000 } }
    expect(openAttempts(JSON.stringify(kept), now)).toEqual({ recent: kept.recent })
  })

  it('are none where nothing, or nothing of ours, is kept', () => {
    expect([null, 'not json', 'null', '{"a":1,"b":null,"c":{"key":2,"at":3}}'].map((kept) => openAttempts(kept, now))).toEqual([{}, {}, {}, {}])
  })
})
