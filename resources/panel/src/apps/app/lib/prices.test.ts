import { describe, expect, it } from 'vitest'
import {
  coinWay,
  CURRENCY_NAMES,
  currencyAmount,
  debtOf,
  formatPrice,
  methodAsks,
  NO_PRICE,
  notWholeToman,
  paymentAsked,
  priceBalance,
  priceBalanceParts,
  priceDraft,
  priceExample,
  priceInFull,
  priceNumber,
  typedPriced,
  typedPriceHint,
} from '@/apps/app/lib/prices'
import type { PaymentCurrencyCode } from '@/lib/api-types'
import { formatAmount, formatBalance, formatMoney, MONEY_UNIT } from '@/lib/format'
import { CANONICAL_PRICE_STYLE, latinPriceUnit, priceUnit, readPrice, withPriceUnit, type PriceStyleData } from '@/lib/prices'
import { fixture, phpSource } from '@/test/php'

/** Every style the contract (tests/Fixtures/prices.json) holds a price to. */
const contract = fixture('prices') as { format: { style: PriceStyleData }[] }
const STYLES: PriceStyleData[] = [...new Set(contract.format.map(({ style }) => JSON.stringify(style)))].map((style) => JSON.parse(style) as PriceStyleData)

const THOUSANDS: PriceStyleData = { currency: 'toman', zeros: 3, unit: 'ت' }

/** Balances as the API writes them: a debt, a debt that rounds to nothing, a half Toman, zero. */
const BALANCES = ['0.00', '80000.00', '-20000.00', '-0.40', '0.50', '-0.50', '1250500.00', '12.25']

describe('the mini app in the canonical style', () => {
  it('words a balance as formatBalance did, and splits it as the cards did', () => {
    for (const balance of BALANCES) {
      const [figure = '', ...unit] = formatBalance(balance).split(' ')
      expect(priceBalance(balance, CANONICAL_PRICE_STYLE), balance).toBe(formatBalance(balance))
      expect(priceBalanceParts(balance, CANONICAL_PRICE_STYLE), balance).toEqual({ figure, unit: unit.join(' ') })
    }
  })

  it('says an amount about to move once, in full Toman, and signs a discount as the invoice did', () => {
    for (const amount of [0, 50_000, '880000.00', 1_250_500]) {
      expect(priceInFull(amount, CANONICAL_PRICE_STYLE)).toBe(formatMoney(amount))
      expect(withPriceUnit(`⁦−${priceNumber(amount, CANONICAL_PRICE_STYLE)}⁩`, CANONICAL_PRICE_STYLE)).toBe(`⁦−${formatAmount(amount)}⁩ ${MONEY_UNIT}`)
    }
  })

  it('writes an amount as the fields did: the chips’ Latin digits, the examples’ Persian ones', () => {
    for (const amount of [0, 10_000, '50000.00', 999_999_999_999]) expect(priceDraft(amount, CANONICAL_PRICE_STYLE)).toBe(String(Number(amount)))
    expect([priceExample(75_000, CANONICAL_PRICE_STYLE), priceExample(50_000, CANONICAL_PRICE_STYLE)]).toEqual(['۷۵۰۰۰', '۵۰۰۰۰'])
  })
})

describe('the mini app in a style of the shop’s', () => {
  it('sets the unit after a figure as formatPrice does', () => {
    for (const style of STYLES) {
      for (const amount of [0, 99_000, 880_000, 1_250_500]) expect(withPriceUnit(priceNumber(amount, style), style), `${amount} as ${JSON.stringify(style)}`).toBe(formatPrice(amount, style))
    }
    expect([priceUnit({ currency: 'toman', zeros: 3, unit: ' ت \n' }), latinPriceUnit({ currency: 'toman', zeros: 3, unit: 'T' }), latinPriceUnit(THOUSANDS)]).toEqual(['ت', true, false])
  })

  it('words a debt in the style, and splits its unit from its figure whatever words the unit has', () => {
    expect(priceBalance('-20000.00', THOUSANDS)).toBe('۲۰ ت بدهی')
    // A debt as Messages::balance() rounds it, half away from zero on the digits: -0.495 is a Toman owed, never «۰».
    expect([priceBalance('-0.495', CANONICAL_PRICE_STYLE), priceBalance('-0.494', CANONICAL_PRICE_STYLE)]).toEqual(['۱ تومان بدهی', '۰ تومان'])
    expect(priceBalanceParts('-0.495', CANONICAL_PRICE_STYLE)).toEqual({ figure: '۱', unit: 'تومان بدهی' })
    expect(['-0.495', '-0.494', '0.00', '80000.00', '-20000.00'].map(debtOf)).toEqual(['0.495', null, null, null, '20000.00'])
    expect(priceBalanceParts('-20000.00', { currency: 'toman', zeros: 3, unit: 'هزار تومان' })).toEqual({ figure: '۲۰', unit: 'هزار تومان بدهی' })
    expect(priceBalanceParts('-20000.00', { currency: 'toman', zeros: 3, unit: '' })).toEqual({ figure: '۲۰', unit: 'بدهی' })
    expect(priceBalanceParts('80000.00', { currency: 'toman', zeros: 3, unit: '' })).toEqual({ figure: '۸۰', unit: '' })
  })

  it('says an amount about to move in full Toman beside it unless the style shows full Toman', () => {
    expect(priceInFull(880_000, THOUSANDS)).toBe('۸۸۰ ت (۸۸۰٬۰۰۰ تومان)')
    expect(priceInFull(880_000, { currency: 'rial', zeros: 0, unit: 'ریال' })).toBe('۸٬۸۰۰٬۰۰۰ ریال (۸۸۰٬۰۰۰ تومان)')
    expect(priceInFull(880_000, { currency: 'toman', zeros: 0, unit: 'ت' })).toBe('۸۸۰٬۰۰۰ ت (۸۸۰٬۰۰۰ تومان)')
    expect(priceInFull(880_000, { currency: 'rial', zeros: 1, unit: 'تومن' })).toBe('۸۸۰٬۰۰۰ تومن (۸۸۰٬۰۰۰ تومان)')
    expect(priceInFull(880_000, { currency: 'rial', zeros: 1, unit: 'تومان' })).toBe('۸۸۰٬۰۰۰ تومان')
  })

  it('writes an amount in the unit shown, which reads back as the same whole Toman', () => {
    // Up to what twelve digits hold in Rial too.
    for (const style of STYLES) {
      for (const amount of [0, 500, 12_345, 99_000, 880_000, 1_250_500, 99_999_999_999]) expect(readPrice(priceDraft(amount, style), style), `${amount} as ${JSON.stringify(style)}`).toBe(amount)
    }
    expect([priceDraft(880_000, THOUSANDS), priceDraft(500, THOUSANDS), priceExample(75_000, THOUSANDS)]).toEqual(['880', '0.5', '۷۵'])
  })

  it('asks for an amount with an example in the style, which reads as what it shows', () => {
    expect(typedPriceHint(THOUSANDS)).toBe('مبلغ را با عدد بنویسید؛ مثلا ۵۰ ت.')
    for (const style of STYLES.filter((candidate) => !latinPriceUnit(candidate))) expect(readPrice(formatPrice(50_000, style), style), JSON.stringify(style)).toBe(50_000)
  })
})

describe('a value that is not an amount', () => {
  const values = ['abc', '', '1e21', '12.5.0', Number.NaN, 1e21, undefined, null] as unknown as string[]

  it('shows «—», no unit after it, wherever a screen shows a price — never a throw', () => {
    for (const value of values) {
      for (const style of [CANONICAL_PRICE_STYLE, THOUSANDS, { currency: 'toman', zeros: 3, unit: 'T' } as const]) {
        expect([formatPrice(value, style), priceNumber(value, style), priceBalance(value, style), priceInFull(value, style)], String(value)).toEqual([NO_PRICE, NO_PRICE, NO_PRICE, NO_PRICE])
        expect(priceBalanceParts(value, style), String(value)).toEqual({ figure: NO_PRICE, unit: '' })
      }
    }
  })

  it('is still refused where an amount is written to be typed', () => {
    expect(() => priceDraft('abc', THOUSANDS)).toThrow(RangeError)
  })
})

describe('a Rial amount typed that is not a whole Toman', () => {
  const RIAL: PriceStyleData = { currency: 'rial', zeros: 0, unit: 'ریال' }

  it('is told apart from what does not read as an amount at all', () => {
    expect(['12345', '۱۲٬۳۴۵ ریال', '12345.0'].map((typed) => notWholeToman(typed, RIAL))).toEqual([true, true, true])
  })

  it('is not said of an amount that reads, of one that is no amount, or in a Toman style', () => {
    expect(['123450', '12340.5', 'abc', '', '-12345'].map((typed) => notWholeToman(typed, RIAL))).toEqual([false, false, false, false, false])
    expect(notWholeToman('12345 ریال', CANONICAL_PRICE_STYLE)).toBe(false)
  })

  it('is not said where the figures shown are not whole Rial: their customers never see a Rial figure', () => {
    expect(notWholeToman('12.35', { currency: 'rial', zeros: 2, unit: 'هزار ریال' })).toBe(false)
    expect(notWholeToman('12345.5', { currency: 'rial', zeros: 1, unit: 'تومن' })).toBe(false)
  })
})

it('a way to pay in a coin or in Stars names what is paid with, and speaks of no gateway', () => {
  expect(coinWay('USDT')).toBe('پرداخت با تتر')
  expect(coinWay('XTR')).toBe('پرداخت با ستاره تلگرام')
  for (const money of ['IRT', 'USD', 'TRY'] as const) expect(coinWay(money)).toBeNull()
})

describe('a way to pay whose gateway asks in another currency', () => {
  const DOLLARS = { currency: 'USD', currency_amount: '5.02' } as const

  it('asks the price as written in its currency when the order has one, else the Toman converted', () => {
    expect(methodAsks(DOLLARS, { USD: '5.00', USDT: '5.10' }), 'the exact price beats the conversion').toBe('5.00')
    expect(methodAsks(DOLLARS, { USDT: '5.10' }), 'Tether is no dollars: converted').toBe('5.02')
    expect(methodAsks(DOLLARS, {}), 'known to be written in Toman alone (a top-up): converted').toBe('5.02')
    expect(methodAsks({ currency: 'USD', currency_amount: null }, {}), 'no amount asked yet: nothing to say').toBeNull()
  })

  it('says no figure while the order’s prices in other currencies are not known: a fixed dollar price is no conversion', () => {
    expect(methodAsks({ currency: 'USD', currency_amount: '5.00' }, undefined), 'an extra typed under a discount').toBeNull()
    expect(methodAsks({ currency: 'USD', currency_amount: '5.00' }, { USD: '7.00' }), 'a renewal at 500,000 Toman fixed at 7.00 dollars: the preview’s priced, not the list’s 5.00').toBe('7.00')
  })

  it('works out an amount typed of an extra from its unit’s price in its currency while no discount takes from it', () => {
    const plain = { discounted: false, prorated: false }
    expect(typedPriced({ USDT: '0.03' }, 7, plain)).toEqual({ USDT: '0.21' })
    expect(typedPriced({ BTC: '0.00001250', TON: '0.0500' }, 40, plain)).toEqual({ BTC: '0.00050000', TON: '2.0000' })
    expect(typedPriced({ USD: '12.50' }, 1, plain)).toEqual({ USD: '12.50' })
    expect(typedPriced({}, 7, { discounted: true, prorated: false }), 'a list in Toman: known to be none').toEqual({})
    expect(typedPriced({ USDT: '0.03' }, 7, { discounted: true, prorated: false }), 'under a discount the order rounds the whole once: not known here').toBeUndefined()
  })

  it('says nothing of a typed count of devices: the shop prorates it as a whole, a way’s conversion may be a cent off', () => {
    expect(typedPriced({}, 3, { discounted: false, prorated: true })).toBeUndefined()
    expect(methodAsks({ currency: 'USD', currency_amount: '7.01' }, typedPriced({}, 3, { discounted: false, prorated: true })), 'no figure, the currency alone').toBeNull()
  })

  it('says what a payment was asked in another currency, and nothing for one in Toman', () => {
    expect(paymentAsked({ currency: 'USD', currency_amount: '3.00' })).toBe('3.00 USD')
    expect(paymentAsked({ currency: null, currency_amount: null })).toBeNull()
  })

  it('asks nothing beside the Toman for a way asked in Toman, whatever the order was written in', () => {
    expect(methodAsks({ currency: 'IRT', currency_amount: null }, { USD: '5.00' })).toBeNull()
    expect(methodAsks({ currency: 'IRT', currency_amount: '120000' }, {})).toBeNull()
  })

  it('writes what it asks as the API does, its unit after it, to be read left to right', () => {
    expect(currencyAmount('5.00', 'USD')).toBe('5.00 USD')
    expect(currencyAmount('0.00012000', 'BTC')).toBe('0.00012000 BTC')
    expect(currencyAmount('250', 'XTR')).toBe('250 Stars')
  })

  it('names each currency as the shop’s catalog does (Currency::title())', () => {
    const titles = /function title\(\)[^{]*\{([\s\S]*?)\n {4}\}/.exec(phpSource('Modules/Rates/Enums/Currency'))?.[1]
    if (titles === undefined) throw new Error('Currency.php no longer has title()')
    const catalog = Object.fromEntries([...titles.matchAll(/self::([A-Z]+) => '([^']+)'/g)].map(([, code = '', title = '']) => [code, title]))

    expect(catalog).toEqual(CURRENCY_NAMES satisfies Record<PaymentCurrencyCode, string>)
  })
})
