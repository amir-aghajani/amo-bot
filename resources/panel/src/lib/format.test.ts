import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  amountDraft,
  decimalInput,
  decimalOf,
  digitsOnly,
  formatAmount,
  formatBalance,
  formatBytes,
  formatCardNumber,
  formatChange,
  formatCompact,
  formatDate,
  formatDay,
  formatDays,
  formatDeadline,
  formatDevices,
  formatDuration,
  formatGb,
  formatMinutes,
  formatMoney,
  formatNumber,
  formatPercent,
  formatPricePerGb,
  formatSpan,
  formatTrafficBalance,
  GIGABYTE,
  hostOf,
  initials,
  listed,
  MEGABYTE,
  percentChange,
  setShopTimeZone,
  shownTimeZone,
  timeAgo,
  timeLeft,
  tomanOf,
  UNLIMITED,
  wholeNumberOf,
  wholeOf,
  wholesOf,
} from '@/lib/format'
import { fixture } from '@/test/php'

/** Every number and date the panels show is Persian: Persian digits and separators, Jalali dates, the bot's own words. */

/** The space the locale puts before a unit is its own (a no-break one): any space will do. */
const spaced = (text: string) => text.replace(/\s/g, ' ')

describe('numbers and money', () => {
  it('writes numbers with Persian digits and separators', () => {
    expect(formatNumber(1234567.5)).toBe('۱٬۲۳۴٬۵۶۷٫۵')
    expect(formatNumber('42')).toBe('۴۲')
  })

  it('shortens a chart axis figure', () => {
    expect(spaced(formatCompact(12_000))).toBe('۱۲ هزار')
    expect(spaced(formatCompact(1_500_000))).toBe('۱٫۵ میلیون')
  })

  it('writes a share and a signed change to one decimal', () => {
    expect(formatPercent(12.54)).toBe('۱۲٫۵٪')
    expect(formatChange(12.5)).toBe('+۱۲٫۵٪')
    expect(formatChange(-3)).toBe('−۳٪')
    expect(formatChange(0)).toBe('۰٪')
  })

  it('measures a change against the baseline, and has none without one', () => {
    expect(percentChange(150, 100)).toBe(50)
    expect(percentChange('50', '100')).toBe(-50)
    expect(percentChange(10, -20)).toBe(150)
    expect(percentChange(10, 0)).toBeNull()
  })

  it('writes money as whole Toman', () => {
    expect(formatAmount('120000.00')).toBe('۱۲۰٬۰۰۰')
    expect(formatMoney('120000.00')).toBe('۱۲۰٬۰۰۰ تومان')
    expect(formatMoney(0)).toBe('۰ تومان')
    // The largest amount a money column holds (decimal(14,2)) keeps every digit; half a Toman rounds up, as the bot's does.
    expect(formatMoney('999999999999.00')).toBe('۹۹۹٬۹۹۹٬۹۹۹٬۹۹۹ تومان')
    expect(amountDraft('999999999999.00')).toBe('999999999999')
    expect(formatMoney('0.50')).toBe('۱ تومان')
  })

  it('formats a wallet below zero as a debt, as the bot does', () => {
    expect(formatBalance('80000.00')).toBe('۸۰٬۰۰۰ تومان')
    expect(formatBalance('-20000.00')).toBe('۲۰٬۰۰۰ تومان بدهی')
  })

  it('never writes «−۰»: below zero but rounding to nothing is zero, unsigned — a real negative keeps its sign', () => {
    expect(formatMoney('-0.40')).toBe('۰ تومان')
    expect(formatMoney('-0.00')).toBe('۰ تومان')
    expect(formatNumber(-0)).toBe('۰')
    expect(formatPercent(-0.04)).toBe('۰٪')
    expect([formatChange(-0.04), formatChange(0.04)]).toEqual(['۰٪', '۰٪'])
    expect(formatBalance('-0.40')).toBe('۰ تومان')
    expect(formatAmount('-20000.00')).toContain('−۲۰٬۰۰۰')
    expect(formatNumber(-1.5)).toContain('−۱٫۵')
  })

  it('formats an agency level price per gigabyte', () => {
    expect(formatPricePerGb('3000.00')).toBe('هر گیگابایت ۳٬۰۰۰ تومان')
  })

  it('hands an amount to a form as whole Toman in Latin digits', () => {
    expect(amountDraft('120000.00')).toBe('120000')
    expect(amountDraft('99.5')).toBe('100')
  })
})

describe('quotas and terms', () => {
  it('formats 0 as unlimited for a term, days, devices and traffic', () => {
    expect(formatDuration(0)).toBe(UNLIMITED)
    expect(formatDays(0)).toBe(UNLIMITED)
    expect(formatDevices(0)).toBe(UNLIMITED)
    expect(formatGb(0)).toBe(UNLIMITED)
  })

  it('formats days, devices and a plan traffic', () => {
    expect(formatDays(30)).toBe('۳۰ روز')
    expect(formatDevices(2)).toBe('۲ کاربر')
    expect(formatGb(1.5)).toBe('۱٫۵ گیگابایت')
  })

  it('formats a term given in hours as the bot does: whole days in days, under a day in hours, else both', () => {
    expect(formatDuration(720)).toBe('۳۰ روز')
    expect(formatDuration(24)).toBe('۱ روز')
    expect(formatDuration(6)).toBe('۶ ساعت')
    expect(formatDuration(1)).toBe('۱ ساعت')
    expect(formatDuration(30)).toBe('۱ روز و ۶ ساعت')
    expect(formatDuration(8_784)).toBe('۳۶۶ روز')
  })

  it('writes traffic, and a file, as the bot does (MessagesTest::amounts()): gigabytes, or megabytes under one, two decimals at most', () => {
    const amounts: [bytes: number, shown: string][] = [
      [30 * GIGABYTE, '۳۰ گیگابایت'],
      [1.5 * GIGABYTE, '۱٫۵ گیگابایت'],
      [Math.trunc(1.2345 * GIGABYTE), '۱٫۲۳ گیگابایت'],
      [10.4 * GIGABYTE, '۱۰٫۴ گیگابایت'],
      [512 * MEGABYTE, '۵۱۲ مگابایت'],
      [300 * 1024, '۰٫۲۹ مگابایت'],
      [2048 * GIGABYTE, '۲٬۰۴۸ گیگابایت'],
      [GIGABYTE - 1, '۱٬۰۲۴ مگابایت'],
      [0, '۰ مگابایت'],
      [-1, '۰ مگابایت'],
    ]
    expect(amounts.map(([bytes]) => formatBytes(bytes))).toEqual(amounts.map(([, shown]) => shown))
  })

  it("writes an agent's traffic below zero as a debt, as a wallet's reads — never a bare minus, never a debt of nothing", () => {
    expect(formatTrafficBalance(12 * GIGABYTE)).toBe('۱۲ گیگابایت')
    expect(formatTrafficBalance(-2.5 * GIGABYTE)).toBe('۲٫۵ گیگابایت بدهی')
    expect(formatTrafficBalance(-512 * MEGABYTE)).toBe('۵۱۲ مگابایت بدهی')
    expect([formatTrafficBalance(0), formatTrafficBalance(-100)]).toEqual(['۰ مگابایت', '۰ مگابایت'])
  })

  it('formats a span of minutes as the bot does', () => {
    expect(formatMinutes(30)).toBe('۳۰ دقیقه')
    expect(formatMinutes(120)).toBe('۲ ساعت')
    expect(formatMinutes(90)).toBe('۱ ساعت و ۳۰ دقیقه')
    expect(formatMinutes(1440)).toBe('۱ روز')
    expect(formatMinutes(2880)).toBe('۲ روز')
    expect(formatMinutes(1500)).toBe('۲۵ ساعت')
    expect(formatMinutes(0)).toBe('۰ دقیقه')
    expect(formatMinutes(-5)).toBe('۰ دقیقه')
    expect(formatMinutes(29.6)).toBe('۳۰ دقیقه')
  })
})

describe('typed digits and card numbers', () => {
  it('keeps only the digits typed, Persian and Arabic ones as Latin', () => {
    expect(digitsOnly('۱۲۰٬۰۰۰ تومان')).toBe('120000')
    expect(digitsOnly('٣٤')).toBe('34')
    expect(digitsOnly('6037-۹۹۷۷')).toBe('60379977')
    expect(digitsOnly('abc')).toBe('')
  })

  it('groups a card number by four, as far as it goes', () => {
    expect(formatCardNumber('6037997700001119')).toBe('6037 9977 0000 1119')
    expect(formatCardNumber('603799')).toBe('6037 99')
    expect(formatCardNumber('6037')).toBe('6037')
  })
})

describe('a typed host', () => {
  it('is the one the server keeps: Latin digits, lower case, no brackets around an IPv6 address', () => {
    expect(hostOf(' Proxy.Example.com ')).toBe('proxy.example.com')
    expect(hostOf('۲۰۳٫۰٫۱۱۳٫۱۰')).toBe('203.0.113.10')
    expect(hostOf('[2001:DB8::1]')).toBe('2001:db8::1')
    expect(hostOf('2001:db8::1')).toBe('2001:db8::1')
    expect(hostOf('')).toBe('')
  })
})

describe('dates and times', () => {
  const NOW = new Date('2026-09-17T15:00:00Z')

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(NOW)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('writes a moment as a Jalali date with Persian digits', () => {
    const shown = formatDate('2026-09-17T15:00:00Z')
    expect(shown).toContain('۲۶ شهریور ۱۴۰۵')
    expect(shown).toContain('۱۵:۰۰')
    expect(formatDate(NOW.getTime(), { dateStyle: 'medium' })).toBe('۲۶ شهریور ۱۴۰۵')
    expect(formatDate(NOW, { dateStyle: 'medium' })).toBe('۲۶ شهریور ۱۴۰۵')
  })

  it('writes a dash for a moment there is none of', () => {
    expect(formatDate(null)).toBe('—')
    expect(formatDate(undefined)).toBe('—')
    expect(formatDate('')).toBe('—')
    expect(timeAgo(null)).toBe('—')
    expect(timeAgo('')).toBe('—')
  })

  it('writes a chart day as a short Jalali day', () => {
    expect(formatDay('2026-09-17')).toBe('۲۶ شهریور')
  })

  it('says how long ago, and «همین حالا» within the minute either way', () => {
    expect(timeAgo('2026-09-14T15:00:00Z')).toBe('۳ روز قبل')
    expect(timeAgo(NOW.getTime() - 30_000)).toBe('همین حالا')
    expect(timeAgo(new Date(NOW.getTime() + 30_000))).toBe('همین حالا')
  })

  it('says it in the largest unit, rounded — and ahead for a moment to come', () => {
    expect(timeAgo('2026-09-17T14:58:30Z')).toBe('۲ دقیقه قبل')
    expect(timeAgo('2026-09-17T09:20:00Z')).toBe('۶ ساعت قبل')
    expect(timeAgo('2026-08-08T15:00:00Z')).toBe('۱ ماه قبل')
    expect(timeAgo('2025-09-30T15:00:00Z')).toBe('۱ سال قبل')
    expect(timeAgo('2023-09-17T15:00:00Z')).toBe('۳ سال قبل')
    expect(timeAgo('2026-09-17T17:00:00+00:00')).toBe('۲ ساعت دیگر')
    expect(timeAgo('2026-09-20T15:00:00Z')).toBe('۳ روز دیگر')
  })

  it('counts a span that rounds to a whole next unit as one of it — «۱ ساعت», never «۶۰ دقیقه»', () => {
    const ago = (seconds: number) => timeAgo(NOW.getTime() - seconds * 1000)
    expect([ago(60), ago(59.4 * 60), ago(59.6 * 60)]).toEqual(['۱ دقیقه قبل', '۵۹ دقیقه قبل', '۱ ساعت قبل'])
    expect([ago(23.4 * 3600), ago(23.6 * 3600)]).toEqual(['۲۳ ساعت قبل', '۱ روز قبل'])
    expect([ago(29.4 * 86_400), ago(29.6 * 86_400)]).toEqual(['۲۹ روز قبل', '۱ ماه قبل'])
    expect([ago(344 * 86_400), ago(346 * 86_400), ago(365 * 86_400)]).toEqual(['۱۱ ماه قبل', '۱ سال قبل', '۱ سال قبل'])
  })

  it('says how long until a deadline as the bot does, rounded up', () => {
    expect(timeLeft('2026-09-27T15:00:00Z')).toBe('۱۰ روز مانده')
    expect(timeLeft('2026-09-18T19:00:00Z')).toBe('۲ روز مانده')
    expect(timeLeft('2026-09-18T15:00:00Z')).toBe('۱ روز مانده')
    expect(timeLeft('2026-09-17T15:00:00Z')).toBe('تمام شده')
    expect(timeLeft('2026-09-01T00:00:00Z')).toBe('تمام شده')
  })

  it('says the hours left under a day — an hourly plan’s service —, rounded up as the days are', () => {
    expect(timeLeft('2026-09-18T14:30:00Z')).toBe('۲۴ ساعت مانده')
    expect(timeLeft('2026-09-17T20:00:00Z')).toBe('۵ ساعت مانده')
    expect(timeLeft('2026-09-17T16:20:00Z')).toBe('۲ ساعت مانده')
    expect(timeLeft('2026-09-17T15:40:00Z')).toBe('۱ ساعت مانده')
  })

  it('writes a deadline as its day — less than a day away, its hour too', () => {
    expect(formatDeadline('2026-09-27T15:00:00Z')).toBe('۵ مهر ۱۴۰۵')
    expect(formatDeadline('2026-09-18T15:00:00Z')).toBe('۲۷ شهریور ۱۴۰۵')
    expect(formatDeadline('2026-09-17T20:00:00Z')).toBe('۲۶ شهریور ۱۴۰۵، ۲۰:۰۰')
    expect(formatDeadline('2026-09-17T09:00:00Z')).toBe('۲۶ شهریور ۱۴۰۵')
  })

  it('writes a span of seconds in its largest unit', () => {
    expect(formatSpan(3 * 86_400)).toBe('۳ روز')
    expect(formatSpan(5 * 3600 + 120)).toBe('۵ ساعت')
    expect(formatSpan(-10)).toBe('۰ ثانیه')
    expect(formatSpan(59.6)).toBe('۱ دقیقه')
  })
})

describe("the shop's time zone", () => {
  afterEach(() => {
    setShopTimeZone(undefined)
  })

  it('writes a moment as the shop reads it, whatever zone the browser is in', () => {
    // The browser here is in UTC (vite.config.ts): 21:00 on 5 October there is 00:30 on the 6th in a shop in Tehran.
    expect(formatDate('2026-10-05T21:00:00Z')).toBe('۱۳ مهر ۱۴۰۵، ۲۱:۰۰')

    setShopTimeZone('Asia/Tehran')

    expect(formatDate('2026-10-05T21:00:00Z')).toBe('۱۴ مهر ۱۴۰۵، ۰:۳۰')
    expect(formatDate('2026-10-05T21:00:00Z', { dateStyle: 'medium' })).toBe('۱۴ مهر ۱۴۰۵')
  })

  it('keeps the browser’s own zone for one it does not know', () => {
    setShopTimeZone('Nowhere/Land')

    expect(formatDate('2026-10-05T21:00:00Z')).toBe('۱۳ مهر ۱۴۰۵، ۲۱:۰۰')
  })

  it('names the zone it reads in: the shop’s once known, the browser’s until then', () => {
    expect(shownTimeZone()).toEqual({ zone: 'UTC', shop: false })

    setShopTimeZone('Asia/Tehran')
    expect(shownTimeZone()).toEqual({ zone: 'Asia/Tehran', shop: true })
  })

  it('writes the dashboard’s days as the very days the shop counted, in any zone', () => {
    setShopTimeZone('Pacific/Kiritimati')

    expect(formatDay('2026-09-17')).toBe('۲۶ شهریور')
    expect(formatDay('2026-10-06', { weekday: 'long', day: 'numeric', month: 'long' })).toBe('سه‌شنبه ۱۴ مهر')
  })
})

describe('initials', () => {
  it('takes the first letters of the first two words', () => {
    expect(initials('sara ahmadi')).toBe('SA')
    expect(initials('  Shop   Owner  Name ')).toBe('SO')
    expect(initials('سارا احمدی')).toBe('سا')
    expect(initials('')).toBe('')
  })

  it('takes a handle’s first letter, not its «@» — an agent signs in as their bot', () => {
    expect(initials('@agent_shop_bot')).toBe('A')
    expect(initials(' @reza_shop_bot')).toBe('R')
  })

  it('passes a word of emoji by — a Telegram name’s — never taking half of one', () => {
    expect(initials('🎮 Gamer')).toBe('G')
    expect(initials('🌹 سارا 🌹 احمدی')).toBe('سا')
    expect(initials('🎮🔥')).toBe('')
  })
})

describe('a typed amount', () => {
  it('is read as the API takes a decimal, however a Persian keyboard typed it — the point kept a point', () => {
    expect(decimalOf('۱٫۵')).toBe('1.5')
    expect(decimalOf('1.5')).toBe('1.5')
    expect(decimalOf('۱/۵')).toBe('1.5')
    expect(decimalOf('٢٫٢٥')).toBe('2.25')
    expect(decimalOf(' ۵۰٬۰۰۰ ')).toBe('50000')
    expect(decimalOf('50,000.75')).toBe('50000.75')
    expect(decimalOf('120 000')).toBe('120000')
  })

  it('is no number at all rather than another one: three decimals, two points, words, a sign, nothing', () => {
    for (const typed of ['1.234', '۱٫۲٫۳', 'پنجاه', '50 گیگ', '-5', '٫۵', '۱٫', '']) expect(decimalOf(typed)).toBeNull()
  })

  it('takes thousands set apart only between groups of three, as the API does — a comma is never a point', () => {
    for (const typed of ['2,5', '۱٬۵', '12,34', '1,2345', '1 50', '120  000']) expect(decimalOf(typed)).toBeNull()
    expect(decimalOf('1,234,567')).toBe('1234567')
  })

  it('takes «،» between groups of three as many people type thousands, as Input::numberOf() does — and nowhere else', () => {
    expect(['۵۰،۰۰۰', '۱،۵۰۰،۰۰۰', '۱٬۵۰۰،۰۰۰', '۱،۵۰۰٫۵'].map(decimalOf)).toEqual(['50000', '1500000', '1500000', '1500.5'])
    expect([tomanOf('۵۰،۰۰۰ تومان'), tomanOf('۵۰،۰۰۰ هزار'), wholeOf('۵۰،۰۰۰'), wholeNumberOf('۱،۵۰۰،۰۰۰')]).toEqual([50_000, 50_000_000, '50000', 1_500_000])
    for (const typed of ['۱،۵', '۵۰،۰۰', '۵۰،۰۰۰۰', '۵۰۰۰،۰۰۰', '۵۰، ۰۰۰', '۵۰،۰۰۰،۲۰', '،۰۰۰', '۵۰،']) {
      expect([decimalOf(typed), tomanOf(typed), wholeOf(typed)], typed).toEqual([null, null, null])
    }
  })

  it('drops the direction marks a number copied from a message carries, wherever they stand', () => {
    for (const mark of ['\u061C', '\u200E', '\u200F', '\u202A', '\u202E', '\u2066', '\u2069']) {
      expect([decimalOf(`${mark}1.5${mark}`), tomanOf(`${mark}۵۰${mark} هزار ${mark}تومان`), wholeOf(`۵۰${mark}٬۰۰۰`)]).toEqual(['1.5', 50_000, '50000'])
    }
    expect(wholesOf('\u2068۵۰٬۰۰۰\u2069، \u2068۱۰۰٬۰۰۰\u2069')).toEqual(['50000', '100000'])
  })

  it('takes a no-break space between groups of three, but no line break, as the server does', () => {
    expect([decimalOf('120\u00A0000'), decimalOf('120\u202F000'), decimalOf('120\n000')]).toEqual(['120000', '120000', null])
  })

  it('goes in a request in the API’s form, or as typed for the API to refuse', () => {
    expect(decimalInput('۱٫۵')).toBe('1.5')
    expect(decimalInput(' پنجاه ')).toBe('پنجاه')
  })

  it('reads as a price in whole Toman — its thousands set apart, a unit after it, or the API’s own form —, and nothing else', () => {
    expect([tomanOf('۳۰٬۰۰۰ تومان'), tomanOf('30,000'), tomanOf('30000.00'), tomanOf('۳۰۰۰۰')]).toEqual([30000, 30000, 30000, 30000])
    expect([tomanOf('1.5'), tomanOf('سی هزار'), tomanOf('')]).toEqual([null, null, null])
  })

  it('reads «هزار» and «میلیون» as the server does — never «۵۰ هزار» as 50 Toman —, and no word it does not take', () => {
    expect([tomanOf('۵۰ هزار'), tomanOf('۵۰ هزار تومان'), tomanOf('۵۰\u{200C}هزار'), tomanOf('2 میلیون'), tomanOf('۱٫۵ میلیون')]).toEqual([50_000, 50_000, 50_000, 2_000_000, null])
    expect([tomanOf('۵۰۰ ریال'), tomanOf('۵۰ هزاری'), tomanOf('هزار'), tomanOf('۵۰۰ تومن'), tomanOf('500 Toman')]).toEqual([null, null, null, 500, 500])
    // Money's own words alone: another unit's after the number is no price (Unit::Toman).
    expect([tomanOf('۲۰ گیگ'), tomanOf('۳۰ روز'), tomanOf('۲ کاربر'), tomanOf('5 gb'), tomanOf('۵۰ هزار گیگ')]).toEqual([null, null, null, null, null])
    // Twelve digits at most, whatever it is multiplied by.
    expect([tomanOf('999999999999'), tomanOf('1000000 میلیون')]).toEqual([999_999_999_999, null])
  })
})

describe('a typed whole number, and a list of them', () => {
  it('is read as the API reads a setting’s: its thousands set apart between groups of three, nothing else', () => {
    expect([wholeOf('10,000'), wholeOf('۱۰٬۰۰۰'), wholeOf('10000')]).toEqual(['10000', '10000', '10000'])
    for (const typed of ['1,5000', '10.5', '10000 تومان', '']) expect(wholeOf(typed)).toBeNull()
  })

  it('is a number for a hint to word, null while it is none', () => {
    expect([wholeNumberOf('۱٬۰۰۰'), wholeNumberOf('0'), wholeNumberOf('1.5'), wholeNumberOf('')]).toEqual([1000, 0, null, null])
  })

  it('is a list apart by spaces, «،» or a comma — but a comma between groups of three, which splits no amount', () => {
    // Input::numbersOf() is held to the same cases.
    const contract = fixture('number-lists') as {
      lists: { typed: string; numbers: number[] | null }[]
    }
    expect(contract.lists.length).toBeGreaterThan(0)
    for (const { typed, numbers } of contract.lists) expect(wholesOf(typed), `«${typed}»`).toEqual(numbers?.map(String) ?? null)
  })
})

describe('a few things in a sentence', () => {
  it('are told apart by «،» and the last by its word', () => {
    expect([[], ['الف'], ['الف', 'ب'], ['الف', 'ب', 'ج']].map((words) => listed(words))).toEqual(['', 'الف', 'الف و ب', 'الف، ب و ج'])
    expect(listed(['الف', 'ب', 'ج'], 'یا')).toBe('الف، ب یا ج')
  })
})
