import { describe, expect, it } from 'vitest'
import {
  addIn,
  amountDraftIn,
  amountIn,
  amountReadIn,
  foreignAmountOf,
  formatForeign,
  formatIn,
  formatRate,
  formatRateOf,
  manualRateOf,
  markupWords,
  PER_GB_PLACES,
  percentOf,
  perGbUnit,
  timesIn,
  TOMAN_UNIT,
  tomanAt,
  tomanNow,
  zeroIn,
  type CurrencyUnit,
} from '@/lib/currencies'
import { phpSource } from '@/test/php'

/*
 * The panels' prices in a currency against the server's own figures: Rates\Support\Converter (tests/Unit/Rates/
 * ConverterTest.php) and the extras' and builder's Toman (tests/Feature/Catalog/CurrencySellabilityTest.php).
 */

const USD: CurrencyUnit = { code: 'USD', scale: 2 }
const USDT: CurrencyUnit = { code: 'USDT', scale: 2 }
const BTC: CurrencyUnit = { code: 'BTC', scale: 8 }
const TON: CurrencyUnit = { code: 'TON', scale: 4 }

describe('a price in a currency in Toman', () => {
  it('is rounded up to the step as Converter::toToman() rounds it', () => {
    expect(tomanAt('5.00', '295699', 1000)).toBe('1479000')
    expect(tomanAt('5', '295699', 1)).toBe('1478495')
    expect(tomanAt('5', '295699', 100)).toBe('1478500')
    expect(tomanAt('5', '295699', 10000)).toBe('1480000')
    expect(tomanAt('5', '295800', 1000)).toBe('1479000')
    expect(tomanAt('0.01', '290700', 1000)).toBe('3000')
    expect(tomanAt('0.01', '290700.5', 1)).toBe('2908')
    expect(tomanAt('0', '290700', 1000)).toBe('0')
  })

  it('keeps every digit of a coin and its rate: no float in between', () => {
    expect(tomanAt('0.00012345', '13828245455.12345678', 1)).toBe('1707097')
    expect(tomanAt('0.00012345', '13828245455.12345678', 1000)).toBe('1708000')
    expect(tomanAt('1.00000000', '13828245455.12345678', 1)).toBe('13828245456')
  })

  it('is nothing for what the server would refuse: no amount, a rate not above zero, a step below one', () => {
    expect(tomanAt('abc', '290700')).toBeNull()
    expect(tomanAt('5', '0')).toBeNull()
    expect(tomanAt('5', '-290700')).toBeNull()
    expect(tomanAt('5', '290700', 0)).toBeNull()
    expect(tomanAt('5', '290700', 1.5)).toBeNull()
  })

  it("comes to the extras' and the builder's whole Toman (never the step) as the server sells them", () => {
    // An extra's unit to whole Toman, times the amount: 0.03 Tether at 100,100 is 3,003 a GB; 7 GB 21,021.
    const unit = tomanAt('0.03', '100100')
    expect(unit).toBe('3003')
    expect(Number(unit) * 7).toBe(21_021)
    expect(tomanAt('0.24', '100100')).toBe('24024')
    // The builder's two lines summed in Tether and turned to Toman once: 1.20 + 0.60 at 100,001 is 180,002, the GB 120,002.
    const traffic = timesIn('0.02', 60, USDT)
    const days = timesIn('0.02', 30, USDT)
    expect([traffic, days]).toEqual(['1.20', '0.60'])
    expect(tomanAt(addIn(traffic, days, USDT), '100001')).toBe('180002')
    expect(tomanAt(traffic, '100001')).toBe('120002')
  })
})

describe('a price now', () => {
  it("is Toman as it is, a plan's foreign price at its rate up to the step, a list's to whole Toman, none without a rate", () => {
    expect(tomanNow('120000', { code: 'IRT', pricing_rate: '1' }, 1000)).toBe('120000')
    expect(tomanNow('5.25', { code: 'USDT', pricing_rate: '100000' }, 1000)).toBe('525000')
    expect(tomanNow('4.99', { code: 'USDT', pricing_rate: '100000' }, 10000)).toBe('500000')
    expect(tomanNow('0.03', { code: 'USDT', pricing_rate: '100100' }, 1)).toBe('3003')
    expect(tomanNow('5.25', { code: 'USDT', pricing_rate: null }, 1000)).toBeNull()
  })
})

describe('an amount typed in a currency', () => {
  it('is read as Converter::amount() reads it, every place of its scale written', () => {
    expect(foreignAmountOf('5', 2)).toBe('5.00')
    expect(foreignAmountOf('۵٫۲۵', 2)).toBe('5.25')
    expect(foreignAmountOf('1,250.5', 2)).toBe('1250.50')
    expect(foreignAmountOf('0.00012345', 8)).toBe('0.00012345')
    expect(foreignAmountOf('3.5', 4)).toBe('3.5000')
    expect(foreignAmountOf('5.000', 2)).toBe('5.00')
    expect(foreignAmountOf('999999999', 2)).toBe('999999999.00')
    expect(foreignAmountOf('5,250', 2)).toBe('5250.00')
    expect(foreignAmountOf('۵٬۲۵۰', 2)).toBe('5250.00')
    expect(foreignAmountOf('۵،۲۵۰٫۵', 2)).toBe('5250.50')
    expect(foreignAmountOf('\u2068۵٫۲۵\u2069', 2)).toBe('5.25')
    for (const typed of ['۵،۲۵', '۵،۲۵۰۰', '۵، ۲۵۰', '5250،']) expect(foreignAmountOf(typed, 2), typed).toBeNull()
  })

  it('is nothing when the server would refuse it', () => {
    for (const typed of ['0', '0.00', '-5', '5.001', '1000000000', 'abc', '', '5 USD', '1e3', '5,5']) expect(foreignAmountOf(typed, 2)).toBeNull()
    expect(foreignAmountOf('0.000000001', 8)).toBeNull()
  })

  it('reads Toman as the panels always have, and zero only where it means something', () => {
    expect(amountIn('۱۲۰٬۰۰۰', TOMAN_UNIT)).toBe('120000')
    expect(amountIn('50 هزار تومان', TOMAN_UNIT)).toBe('50000')
    expect(amountIn('1.5', TOMAN_UNIT)).toBeNull()
    expect(amountIn('0', TOMAN_UNIT)).toBeNull()
    expect(amountIn('0', TOMAN_UNIT, { zero: true })).toBe('0')
    expect(amountIn('0', USD)).toBeNull()
    expect(amountIn('0', USD, { zero: true })).toBe('0.00')
    expect(amountIn('۰٫۰', BTC, { zero: true })).toBe('0.00000000')
    expect(amountIn('5.25', USD)).toBe('5.25')
    expect(zeroIn(TON)).toBe('0.0000')
  })

  it('is compared by what the server reads of it: «۵٫۵» and 5.50 are one, blank is none, the unreadable as typed', () => {
    expect(amountReadIn('۵٫۵', USD)).toBe(amountReadIn('5.50', USD))
    expect(amountReadIn('  ', USD)).toBeNull()
    expect(amountReadIn(' 5.555 ', USD)).toBe('5.555')
    expect(amountReadIn('۱۲۰٬۰۰۰', TOMAN_UNIT)).toBe('120000')
  })

  it('starts its field as kept: Toman whole, a currency never rounded', () => {
    expect(amountDraftIn('120000.00', 'IRT')).toBe('120000')
    expect(amountDraftIn('5.25', 'USD')).toBe('5.25')
    expect(amountDraftIn('0.00012345', 'BTC')).toBe('0.00012345')
    expect(amountDraftIn(null, 'USD')).toBe('')
  })

  it('works a unit times a quantity and a sum at its scale', () => {
    expect(timesIn('0.03', 7, USDT)).toBe('0.21')
    expect(timesIn('0.00012345', 3, BTC)).toBe('0.00037035')
    expect(addIn('1.20', '0.60', USDT)).toBe('1.80')
    expect(timesIn('120000', 2, TOMAN_UNIT)).toBe('240000')
  })
})

describe('a currency shown', () => {
  it('is Latin with its code beside Persian words; Toman as money', () => {
    expect(formatForeign('5.00', 'USD')).toBe('5.00 USD')
    expect(formatForeign('1.2345', 'TON')).toBe('1.2345 GRAM')
    expect(formatIn('0.00012000', { code: 'BTC' })).toBe('0.00012000 BTC')
    expect(formatIn('120000.00', { code: 'IRT' })).toBe('۱۲۰٬۰۰۰ تومان')
  })

  it('says the Star by what Telegram calls it, never by its code', () => {
    expect(formatForeign('250', 'XTR')).toBe('250 Stars')
  })

  it('shows a rate in Persian digits as kept, its decimals too', () => {
    expect(formatRate('296112')).toBe('۲۹۶٬۱۱۲')
    expect(formatRate('13865.10000000')).toBe('۱۳٬۸۶۵٫۱')
    expect(formatRate('13868410175.12345678')).toBe('۱۳٬۸۶۸٬۴۱۰٬۱۷۵٫۱۲۳۴۵۶۷۸')
    expect(formatRateOf('دلار آمریکا', '290600')).toBe('هر دلار آمریکا ۲۹۰٬۶۰۰ تومان')
  })
})

describe("the owner's numbers in «نرخ ارز», as the server reads them", () => {
  it('reads a manual rate with a comma only between groups of three, «٫» for the point', () => {
    expect(manualRateOf('13,865.1')).toBe('13865.1')
    expect(manualRateOf('۱۳٬۸۶۵٫۱')).toBe('13865.1')
    expect(manualRateOf('۱۳،۸۶۵٫۱')).toBe('13865.1')
    expect(manualRateOf('۱۳،۸۶')).toBeNull()
    expect(manualRateOf('290000')).toBe('290000')
    expect(manualRateOf('290000.50')).toBe('290000.5')
    expect(manualRateOf('13868410175.12345678')).toBe('13868410175.12345678')
    expect(manualRateOf('00290000')).toBe('290000')
    expect(manualRateOf('001234567890123')).toBe('1234567890123')
    for (const typed of ['13865,1', '95000,5', '0', '0.00', '-5', '1.123456789', 'abc', '', '12345678901234']) expect(manualRateOf(typed), typed).toBeNull()
  })

  it('reads a percent with a minus below zero and no comma, within its bounds', () => {
    const markup = [-50, 100] as const
    expect(percentOf('1.5', markup)).toBe('1.5')
    expect(percentOf('۱٫۵', markup)).toBe('1.5')
    expect(percentOf('-2', markup)).toBe('-2')
    expect(percentOf('-0', markup)).toBe('0')
    expect(percentOf('2.50', markup)).toBe('2.5')
    expect(percentOf('0005', markup)).toBe('5')
    for (const typed of ['1,5', '-51', '101', '1.555', '', '+2', '٪۲']) expect(percentOf(typed, markup), typed).toBeNull()
  })

  it('words a markup without a sign the line would move', () => {
    expect(markupWords('1.5')).toBe('۱٫۵ درصد بالاتر')
    expect(markupWords('-2')).toBe('۲ درصد پایین‌تر')
    expect(markupWords('0')).toBe('بدون افزایش یا کاهش')
  })
})

describe("a plan's price per GB in a currency", () => {
  it('takes more decimals than the currency’s own, as the server does — Toman none', () => {
    expect(perGbUnit(USD)).toEqual({ code: 'USD', scale: PER_GB_PLACES })
    expect(perGbUnit(BTC)).toEqual(BTC)
    expect(perGbUnit(TOMAN_UNIT)).toEqual(TOMAN_UNIT)
    expect(amountIn('0.025', perGbUnit(USD))).toBe('0.0250')
    expect(amountIn('0.025', USD)).toBeNull()
    expect(amountIn('0.00025', perGbUnit(USD))).toBeNull()
  })

  it('reads «0.05» and the kept "0.05" alike, and a price kept with more places as it is', () => {
    expect(amountReadIn('۰٫۰۵', perGbUnit(USD))).toBe(amountReadIn(amountDraftIn('0.05', 'USD'), perGbUnit(USD)))
    expect(amountReadIn('0.0250', perGbUnit(USD))).toBe(amountReadIn(amountDraftIn('0.025', 'USD'), perGbUnit(USD)))
  })

  it('has the server’s number of decimals', () => {
    expect(String(PER_GB_PLACES)).toBe(/const PER_GB_PLACES = (\d+);/.exec(phpSource('Modules/Catalog/Support/Amounts'))?.[1])
  })
})
