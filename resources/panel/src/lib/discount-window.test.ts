import { afterEach, describe, expect, it } from 'vitest'
import { dayOf, windowEnd, windowRequest, windowWords } from '@/lib/discount-window'
import { formatDate, setShopTimeZone } from '@/lib/format'

/*
 * A discount's, a sale's or an agency's window (lib/discount-window): a saved end read back on the shop's clock to the
 * minute, whatever the browser's zone; a typed Jalali day in any digits, an unreal one refused; an end sent as the API
 * takes it — and a saved end that goes back as it was saved.
 */

afterEach(() => {
  setShopTimeZone(undefined)
})

describe('a saved end', () => {
  it('is read on the shop’s clock to the minute — Tehran’s half hour too —, whatever the browser’s zone', () => {
    setShopTimeZone('Asia/Tehran')
    expect(windowEnd('2026-10-12T15:00:00Z')).toEqual({ day: '1405/07/20', time: '18:30' })
    expect(windowEnd('2026-10-12T15:07:00Z')).toEqual({ day: '1405/07/20', time: '18:37' })
  })

  it('is the shop’s next day once its clock passed midnight, while the browser’s is still the day before', () => {
    setShopTimeZone('Asia/Tehran')
    expect(windowEnd('2026-10-12T20:45:00Z')).toEqual({ day: '1405/07/21', time: '00:15' })
  })

  it('is read on the browser’s clock until the shop’s zone is known', () => {
    expect(windowEnd('2026-10-12T15:00:00Z')).toEqual({ day: '1405/07/20', time: '15:00' })
  })

  it('is open on its side when there is none: no day, and the time a day typed goes at', () => {
    expect(windowEnd(null)).toEqual({ day: '', time: '00:00' })
    expect(windowEnd(null, '23:59')).toEqual({ day: '', time: '23:59' })
  })

  it('goes back as it was saved', () => {
    setShopTimeZone('Asia/Tehran')
    expect(windowRequest(windowEnd('2026-10-12T15:00:00Z'))).toBe('2026-10-12T18:30')
    expect(windowRequest(windowEnd('2026-10-12T20:45:00Z'))).toBe('2026-10-13T00:15')
  })
})

describe('a typed day', () => {
  it('is the Gregorian day it names, in Latin or Persian digits, with any of its separators', () => {
    expect(dayOf('1405/07/20')).toBe('2026-10-12')
    expect(dayOf('1405/7/20')).toBe('2026-10-12')
    expect(dayOf('۱۴۰۵-۰۷-۲۰')).toBe('2026-10-12')
    expect(dayOf(' 1405.07.20 ')).toBe('2026-10-12')
    expect(dayOf('1403/12/30')).toBe('2025-03-20')
  })

  it('is none when it names no real day, or is no day at all', () => {
    expect(dayOf('1405/07/31')).toBeNull()
    expect(dayOf('1405/13/01')).toBeNull()
    expect(dayOf('1405/00/10')).toBeNull()
    expect(dayOf('1405/07/00')).toBeNull()
    expect(dayOf('1405/07')).toBeNull()
    expect(dayOf('20 مهر')).toBeNull()
    expect(dayOf('')).toBeNull()
  })
})

describe('an end sent', () => {
  it('is the day and time as the API takes them, or none for an open side', () => {
    expect(windowRequest({ day: '1405/07/20', time: '18:30' })).toBe('2026-10-12T18:30')
    expect(windowRequest({ day: '', time: '18:30' })).toBeNull()
    expect(windowRequest({ day: '   ', time: '18:30' })).toBeNull()
  })

  it('goes as typed when its day is no day, for the server to refuse under its field', () => {
    expect(windowRequest({ day: '1405/07/40', time: '18:30' })).toBe('1405/07/40')
  })
})

describe('a saved window in words', () => {
  it('says each side it has, or that it always holds', () => {
    const starts = '2026-10-01T08:30:00Z'
    const ends = '2026-10-12T15:00:00Z'
    expect(windowWords(null, null)).toBe('همیشه')
    expect(windowWords(null, ends)).toBe(`تا ${formatDate(ends)}`)
    expect(windowWords(starts, null)).toBe(`از ${formatDate(starts)}`)
    expect(windowWords(starts, ends)).toBe(`${formatDate(starts)} تا ${formatDate(ends)}`)
  })
})
