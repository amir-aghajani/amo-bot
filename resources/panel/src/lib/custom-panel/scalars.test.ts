import { describe, expect, it } from 'vitest'
import { hasControl, isNumericText, readScalar, readScalars, readStatuses, sameScalar, scalarsText, scalarText } from '@/lib/custom-panel/scalars'

describe('scalars as typed', () => {
  it('reads true, false, null and numbers as what they say, a quoted word as that word', () => {
    expect(readScalar(' true ')).toBe(true)
    expect(readScalar('false')).toBe(false)
    expect(readScalar('null')).toBeNull()
    expect(readScalar('1')).toBe(1)
    expect(readScalar('"1"')).toBe('1')
    expect(readScalar('active')).toBe('active')
  })

  it('writes each so it reads back the same', () => {
    for (const value of ['active', '1', 'true', '', ' x', 'a,b', 1, true, null]) expect(readScalar(scalarText(value))).toEqual(value)
    expect(scalarText('active')).toBe('active')
    expect(scalarText('1')).toBe('"1"')
  })

  it('reads and writes several between commas', () => {
    expect(readScalars('active, "on_hold", 1, true')).toEqual(['active', 'on_hold', 1, true])
    expect(readScalars('  ')).toEqual([])
    expect(readScalars(scalarsText(['a,b', 'c']))).toEqual(['a,b', 'c'])
    expect(scalarsText(['active', 'true', 1])).toBe('active, "true", 1')
  })
})

describe('comparing an answer’s value with the recipe’s', () => {
  it('takes the same value spelled otherwise, as the server does', () => {
    expect(sameScalar('active', 'active')).toBe(true)
    expect(sameScalar(1, '1')).toBe(true)
    expect(sameScalar('1.0', 1)).toBe(true)
    expect(sameScalar('TRUE', true)).toBe(true)
    expect(sameScalar(null, null)).toBe(true)
  })

  it('takes numbers written as PHP reads them: an exponent, a sign, a bare fraction', () => {
    expect(sameScalar('1e3', 1000)).toBe(true)
    expect(sameScalar('+5', 5)).toBe(true)
    expect(sameScalar(' .5', 0.5)).toBe(true)
    expect(isNumericText('5.')).toBe(true)
    expect(isNumericText('0x1A')).toBe(false)
    expect(isNumericText('')).toBe(false)
  })

  it('tells different values apart, and nothing from a list or an object', () => {
    expect(sameScalar('active', 'on_hold')).toBe(false)
    expect(sameScalar(0, false)).toBe(false)
    expect(sameScalar(null, '')).toBe(false)
    expect(sameScalar(['active'], 'active')).toBe(false)
  })
})

describe('statuses as typed', () => {
  it('reads whole numbers between commas or spaces, Persian commas too', () => {
    expect(readStatuses('404, 410')).toEqual([404, 410])
    expect(readStatuses('404 ،410')).toEqual([404, 410])
    expect(readStatuses('')).toEqual([])
  })

  it('reads nothing while one is no number', () => {
    expect(readStatuses('404, x')).toBeUndefined()
  })
})

describe('control characters', () => {
  it('finds one, a line break among them unless breaks are allowed', () => {
    expect(hasControl('a\u0001b')).toBe(true)
    expect(hasControl('a\nb')).toBe(true)
    expect(hasControl('a\n\tb', true)).toBe(false)
    expect(hasControl('a\u007fb', true)).toBe(true)
    expect(hasControl('سلام abc')).toBe(false)
  })
})
