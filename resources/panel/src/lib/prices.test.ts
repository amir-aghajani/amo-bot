import { describe, expect, it } from 'vitest'
import { formatMoney, tomanOf } from '@/lib/format'
import { CANONICAL_PRICE_STYLE, formatPrice, priceNumber, readPrice, showsFullToman, type PriceStyleData } from '@/lib/prices'
import { fixture } from '@/test/php'

/** The contract PriceStyle (app/Support/Prices) is held to as well: tests/Fixtures/prices.json. */
const contract = fixture('prices') as {
  format: { style: PriceStyleData; toman: string; format: string; number: string }[]
  read: { style: PriceStyleData; typed: string; read: number | null }[]
}

describe('a price shown in a style', () => {
  it('is what the contract says, byte for byte', () => {
    expect(contract.format.length).toBeGreaterThanOrEqual(60)
    for (const { style, toman, format, number } of contract.format) {
      expect([formatPrice(toman, style), priceNumber(toman, style)], `${toman} as ${JSON.stringify(style)}`).toEqual([format, number])
    }
  })

  it('in the canonical style is what formatMoney shows of an amount not below zero (its minus is Intl’s)', () => {
    for (const toman of [0, 7, 99, 880_000, 1_250_500, 999_999_999_999, '120000.00', '-0.4', '12.25', '12.5']) {
      expect(formatPrice(toman, CANONICAL_PRICE_STYLE), String(toman)).toBe(formatMoney(toman))
    }
  })

  it('takes a number with at most two decimals as Money does, and refuses what is no amount', () => {
    expect(formatPrice(880_000.5, CANONICAL_PRICE_STYLE)).toBe('۸۸۰٬۰۰۱ تومان')
    expect(formatPrice(12.49, { currency: 'toman', zeros: 3, unit: 'ت' })).toBe('۰٫۰۱۲ ت')
    expect(() => formatPrice('12 تومان', CANONICAL_PRICE_STYLE)).toThrow(RangeError)
  })

  it('takes thousands set apart, and refuses «۱٬۵» rather than show 15 (Money::normalize())', () => {
    expect(formatPrice('۱۲۰٬۰۰۰', CANONICAL_PRICE_STYLE)).toBe('۱۲۰٬۰۰۰ تومان')
    expect(formatPrice('-1,200.50', CANONICAL_PRICE_STYLE)).toBe('-۱٬۲۰۱ تومان')
    for (const text of ['۱٬۵', '1,2345', '1234,567']) expect(() => formatPrice(text, CANONICAL_PRICE_STYLE), text).toThrow(RangeError)
  })

  it('trims its unit as the server keeps it', () => {
    expect(formatPrice(880_000, { currency: 'toman', zeros: 3, unit: ' ت \n' })).toBe('۸۸۰ ت')
    expect(formatPrice(880_000, { currency: 'toman', zeros: 3, unit: '  ' })).toBe('۸۸۰')
  })
})

describe('a typed price read in a style', () => {
  it('is what the contract says', () => {
    expect(contract.read.length).toBeGreaterThanOrEqual(60)
    for (const { style, typed, read } of contract.read) {
      expect(readPrice(typed, style), `"${typed}" in ${JSON.stringify(style)}`).toBe(read)
    }
  })

  it('takes a separator between groups of three alone: «۱٬۵» is no 15', () => {
    for (const style of [CANONICAL_PRICE_STYLE, { currency: 'toman', zeros: 3, unit: 'هزار تومان' }, { currency: 'rial', zeros: 0, unit: 'ریال' }] satisfies PriceStyleData[]) {
      for (const typed of ['۱٬۵', '1,5', '۱٬۵ هزار تومان', '۱۲٬۰۰', '1,2345']) expect(readPrice(typed, style), typed).toBeNull()
    }
  })

  it('in the canonical style reads what tomanOf reads, and Rial besides', () => {
    for (const typed of ['880000', '۸۸۰٬۰۰۰ تومان', '50 هزار تومان', '۲ میلیون', '120000.00', '880 ت', '880.5', '880.000', '1.5 میلیون', 'abc', '-5', '20 گیگ', '']) {
      expect(readPrice(typed, CANONICAL_PRICE_STYLE), typed).toBe(tomanOf(typed))
    }
    expect([tomanOf('8800 ریال'), readPrice('8800 ریال', CANONICAL_PRICE_STYLE)]).toEqual([null, 880])
  })
})

describe('what a style shows', () => {
  it('reads back as the amount it stands for, between direction marks too', () => {
    let read = 0
    for (const { style, toman } of contract.format) {
      if (toman.startsWith('-') || toman.replace(/\..*$/, '').length > 12 || style.unit.trim() === '') continue
      const whole = Number(
        priceNumber(toman, CANONICAL_PRICE_STYLE)
          .replace(/[^۰-۹]/g, '')
          .replace(/[۰-۹]/g, (digit) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(digit))),
      )
      expect(readPrice(formatPrice(toman, style), style), formatPrice(toman, style)).toBe(whole)
      expect(readPrice(`\u200f${formatPrice(toman, style)}\u200e`, style)).toBe(whole)
      read++
    }
    expect(read).toBeGreaterThan(40)
  })
})

describe('whether a style shows full Toman', () => {
  it('is whether every amount reads as formatMoney shows it', () => {
    expect(showsFullToman(CANONICAL_PRICE_STYLE)).toBe(true)
    expect(showsFullToman({ currency: 'rial', zeros: 1, unit: 'تومان' })).toBe(true)
    expect(showsFullToman({ currency: 'toman', zeros: 0, unit: ' تومان ' })).toBe(true)
    for (const style of [
      { currency: 'toman', zeros: 0, unit: 'ت' },
      { currency: 'toman', zeros: 0, unit: 'هزار تومان' },
      { currency: 'toman', zeros: 3, unit: 'تومان' },
      { currency: 'rial', zeros: 0, unit: 'تومان' },
      { currency: 'rial', zeros: 2, unit: 'تومان' },
      { currency: 'toman', zeros: 0, unit: '' },
    ] satisfies PriceStyleData[]) {
      expect(showsFullToman(style), JSON.stringify(style)).toBe(false)
    }
    for (const { style, toman } of contract.format) {
      if (showsFullToman(style)) expect(formatPrice(toman, style)).toBe(formatPrice(toman, CANONICAL_PRICE_STYLE))
    }
  })
})
