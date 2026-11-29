import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { deadlineWords } from '@/apps/app/screens/pay/parts/deadline'
import { setShopTimeZone } from '@/lib/format'

/*
 * An unpaid order's deadline on its payment (screens/pay/parts/deadline): on the shop's clock in Persian digits, «فردا»
 * before an hour of the next day, and nothing for none, for one more than a day away, or for one already past.
 */

/** 14:00 in Tehran (10:30 UTC). */
const NOW = Date.parse('2026-10-07T10:30:00Z')

beforeEach(() => setShopTimeZone('Asia/Tehran'))
afterEach(() => setShopTimeZone(undefined))

describe('an unpaid order’s deadline', () => {
  it('is said on the shop’s clock, whatever the browser’s', () => {
    expect(deadlineWords('2026-10-07T11:00:00Z', NOW)).toBe('مهلت پرداخت: تا ساعت ۱۴:۳۰')
  })

  it('says «فردا» for an hour of the next day', () => {
    // 23:30 in Tehran, the deadline at 00:30 there.
    expect(deadlineWords('2026-10-07T21:00:00Z', Date.parse('2026-10-07T20:00:00Z'))).toBe('مهلت پرداخت: تا فردا ساعت ۰۰:۳۰')
  })

  it('says «فردا» only for the shop’s next calendar day, the date for a later one across a night the clocks go forward', () => {
    setShopTimeZone('Europe/Berlin')
    // 23:30 on 28 March 2026 in Berlin; the clocks go forward that night.
    const lateNight = Date.parse('2026-03-28T22:30:00Z')
    expect(deadlineWords('2026-03-29T08:00:00Z', lateNight)).toBe('مهلت پرداخت: تا فردا ساعت ۱۰:۰۰')
    // 00:10 on the 30th: under 24 hours away, yet the day after tomorrow.
    const later = deadlineWords('2026-03-29T22:10:00Z', lateNight)
    expect(later).not.toContain('فردا')
    expect(later).toMatch(/، ساعت ۰۰:۱۰$/)
  })

  it('is nothing for none, for one more than a day away, or one already past', () => {
    expect(deadlineWords(null, NOW)).toBeNull()
    expect(deadlineWords(undefined, NOW)).toBeNull()
    expect(deadlineWords('2026-10-08T10:30:00Z', NOW)).toBeNull()
    expect(deadlineWords('2026-10-07T10:29:00Z', NOW)).toBeNull()
  })
})
