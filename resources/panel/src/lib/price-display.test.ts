import { describe, expect, it } from 'vitest'
import { customerDisplays, displayStyle, surfaceStyle, unitProblems, type PriceSettings } from '@/lib/price-display'
import { CANONICAL_PRICE_STYLE, showsFullToman, type PriceStyleData } from '@/lib/prices'

/** The settings as a shop starts with them (PriceSettings' defaults). */
const DEFAULTS: PriceSettings = {
  price_custom_currency: 'toman',
  price_custom_zeros: 3,
  price_custom_unit: 'هزار تومان',
  price_bot_messages: 'main',
  price_bot_buttons: 'main',
  price_web: 'main',
  price_main_currency: 'toman',
  price_main_zeros: 0,
  price_main_unit: 'تومان',
}

const style = (currency: PriceStyleData['currency'], zeros: number, unit: string): PriceStyleData => ({ currency, zeros, unit })

describe('the style a surface shows', () => {
  it('is the main display by default, which is full Toman', () => {
    for (const surface of ['bot_messages', 'bot_buttons', 'web'] as const) expect(showsFullToman(surfaceStyle(DEFAULTS, surface))).toBe(true)
  })

  it('is the custom display where it is chosen, a draft’s zeros read as a number', () => {
    const settings = { ...DEFAULTS, price_bot_buttons: 'custom', price_custom_zeros: '4', price_custom_unit: ' ت ' } as const
    expect(surfaceStyle(settings, 'bot_buttons')).toEqual(style('toman', 4, ' ت '))
    expect(surfaceStyle(settings, 'bot_messages')).toEqual(CANONICAL_PRICE_STYLE)
    expect(displayStyle({ ...DEFAULTS, price_main_zeros: '' }, 'main').zeros).toBe(0)
  })
})

describe('the displays customers see an amount in', () => {
  const custom = style('toman', 3, 'هزار تومان')
  const every = ['bot_messages', 'bot_buttons', 'web'] as const

  it('are none while every surface shows full Toman', () => {
    expect(customerDisplays(DEFAULTS, every)).toEqual([])
    expect(customerDisplays({ ...DEFAULTS, price_web: 'custom' }, ['bot_buttons'])).toEqual([])
    // Rial with a zero dropped under «تومان» shows every amount as full Toman does.
    expect(customerDisplays({ ...DEFAULTS, price_main_currency: 'rial', price_main_zeros: 1 }, every)).toEqual([])
  })

  it('name no surface where one display is on all of those asked', () => {
    expect(customerDisplays({ ...DEFAULTS, price_bot_buttons: 'custom', price_web: 'custom' }, ['bot_buttons', 'web'])).toEqual([{ style: custom, labels: [] }])
  })

  it('name the surfaces of each display otherwise, in their order', () => {
    expect(customerDisplays({ ...DEFAULTS, price_bot_buttons: 'custom' }, every)).toEqual([{ style: custom, labels: ['دکمه‌های ربات'] }])
    const both = { ...DEFAULTS, price_main_unit: 'ت', price_bot_buttons: 'custom', price_web: 'custom' } as const
    expect(customerDisplays(both, every)).toEqual([
      { style: style('toman', 0, 'ت'), labels: ['پیام‌های ربات'] },
      { style: custom, labels: ['دکمه‌های ربات', 'مینی‌اپ و وب‌سایت'] },
    ])
  })
})

describe('what a unit says that its numbers do not', () => {
  it('is nothing where they agree', () => {
    for (const each of [
      CANONICAL_PRICE_STYLE,
      style('toman', 3, 'هزار تومان'),
      style('toman', 3, 'ت'),
      style('toman', 3, 'تومان'),
      style('toman', 6, 'میلیون'),
      style('rial', 0, 'ریال'),
      style('rial', 3, 'هزار ريال'),
      style('rial', 3, 'هزار'),
      style('toman', 0, ''),
      style('toman', 3, 'T'),
      // The other currency named, the zeros dropped making the numbers its amount: Toman figures, Toman words.
      style('rial', 1, 'تومن'),
      style('rial', 4, 'هزار تومان'),
      style('rial', 4, 'هزار ت'),
      style('toman', 2, 'هزار ریال'),
      // No unit where the figures are full Toman's.
      style('rial', 1, ''),
    ]) {
      expect(unitProblems(each), JSON.stringify(each)).toEqual([])
    }
  })

  it('is a blank unit while the numbers are not full Toman’s', () => {
    expect(unitProblems(style('toman', 3, ' '))).toEqual([{ kind: 'blank' }])
    expect(unitProblems(style('rial', 0, ''))).toEqual([{ kind: 'blank' }])
    expect(unitProblems(style('rial', 2, ''))).toEqual([{ kind: 'blank' }])
  })

  it('is a scale word the zeros dropped do not match, with the zeros it needs and what the amounts are read as', () => {
    expect(unitProblems(style('toman', 2, 'هزار تومان'))).toEqual([{ kind: 'scale', word: 'هزار', zeros: 3, shift: 1 }])
    expect(unitProblems(style('toman', 6, 'هزار ت'))).toEqual([{ kind: 'scale', word: 'هزار', zeros: 3, shift: -3 }])
    expect(unitProblems(style('toman', 3, 'میلیون تومان'))).toEqual([{ kind: 'scale', word: 'میلیون', zeros: 6, shift: 3 }])
    expect(unitProblems(style('rial', 4, 'هزار ریال'))).toEqual([{ kind: 'scale', word: 'هزار', zeros: 3, shift: -1 }])
  })

  it('is the other currency named where the zeros dropped do not make the numbers its amount, the scale then counted in it', () => {
    expect(unitProblems(style('toman', 0, 'ریال'))).toEqual([{ kind: 'currency', says: 'rial' }])
    expect(unitProblems(style('toman', 3, 'ریال'))).toEqual([{ kind: 'currency', says: 'rial' }])
    expect(unitProblems(style('rial', 0, 'تومان'))).toEqual([{ kind: 'currency', says: 'toman' }])
    expect(unitProblems(style('rial', 2, 'تومان'))).toEqual([{ kind: 'currency', says: 'toman' }])
    expect(unitProblems(style('rial', 0, 'ت'))).toEqual([{ kind: 'currency', says: 'toman' }])
    expect(unitProblems(style('rial', 3, 'هزار تومان'))).toEqual([
      { kind: 'currency', says: 'toman' },
      { kind: 'scale', word: 'هزار', zeros: 4, shift: 1 },
    ])
    expect(unitProblems(style('rial', 0, 'میلیون تومان'))).toEqual([
      { kind: 'currency', says: 'toman' },
      { kind: 'scale', word: 'میلیون', zeros: null, shift: 7 },
    ])
  })
})
