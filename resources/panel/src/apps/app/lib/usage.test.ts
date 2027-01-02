import { describe, expect, it } from 'vitest'
import { NO_PRICE } from '@/apps/app/lib/prices'
import {
  coveredWords,
  frozenWords,
  gbPriceWords,
  IN_DEBT,
  isUsagePlan,
  METER_STATE,
  meteredRemovalWords,
  meterFigures,
  meterNotice,
  offForWallet,
  PAUSED_WORDS,
  SERVICE_OFF,
  serviceOffWords,
  shownGbPrice,
  termKey,
  termKeys,
  topUpHelps,
  USAGE_LINES,
  usageBuying,
} from '@/apps/app/lib/usage'
import type { StoreServiceMeter } from '@/lib/api-types'
import { CANONICAL_PRICE_STYLE, type PriceStyleData } from '@/lib/prices'
import { phpText } from '@/test/php'

/*
 * «پرداخت به ازای مصرف» in the mini app (lib/usage): a usage plan told apart and priced per GB, the catalogue's term
 * chips with the usage plans on their own, and a metered service's meter — its state's badge, its two figures in the
 * shop's price style, what its page warns of, and how much more the wallet pays for.
 */

const GB = 1024 ** 3
const THOUSANDS: PriceStyleData = { currency: 'toman', zeros: 3, unit: 'ت' }

function meter(overrides: Partial<StoreServiceMeter> = {}): StoreServiceMeter {
  return {
    state: 'running',
    used_bytes: 2.5 * GB,
    unbilled_bytes: 1000,
    spent: '12500.00',
    gb_price: '5000.00',
    last_charge: null,
    off_at: null,
    covered_bytes: 10 * GB,
    low: false,
    resume_amount: null,
    ...overrides,
  }
}

describe('a usage plan', () => {
  it('is told apart by its billing', () => {
    expect(isUsagePlan({ billing: 'usage' })).toBe(true)
    expect(isUsagePlan({ billing: 'term' })).toBe(false)
  })

  it('names the price per GB shown in its order; a plan by the term names none', () => {
    expect(shownGbPrice({ billing: 'usage', gb_price: '5000.00' })).toEqual({ expected_gb_price: '5000.00' })
    expect(shownGbPrice({ billing: 'usage', gb_price: null })).toEqual({})
    expect(shownGbPrice({ billing: 'term', gb_price: null })).toEqual({})
  })

  it('says its price per GB in the shop style, «—» while it has none', () => {
    expect(gbPriceWords('5000.00', CANONICAL_PRICE_STYLE)).toBe('۵٬۰۰۰ تومان')
    expect(gbPriceWords('5000.00', THOUSANDS)).toBe('۵ ت')
    expect(gbPriceWords(null, CANONICAL_PRICE_STYLE)).toBe(NO_PRICE)
  })

  it('tells its buyer what the wallet does, plainly, without diacritics', () => {
    expect(USAGE_LINES.join(' ')).toContain('کیف پول')
    expect(USAGE_LINES.join(' ')).toContain('بدهی')
    expect(USAGE_LINES.join(' ')).not.toMatch(/[ً-ْ]/)
  })

  it('is refused only while what the wallet can pay is below zero — an agent within their credit still buys', () => {
    expect(usageBuying({ spendable: '-1.00', usage_starts_off: true })).toBe('debt')
    expect(usageBuying({ spendable: '0.00', usage_starts_off: true })).toBe('off')
    expect(usageBuying({ spendable: '50000.00', usage_starts_off: false })).toBeNull()
  })

  it('is made switched off when the shop says so, whatever is left in the wallet: a shop may stop services above zero', () => {
    expect(usageBuying({ spendable: '9000.00', usage_starts_off: true })).toBe('off')
  })

  it('is refused while another usage service is off for the wallet — not one off by itself or by support —, a debt first', () => {
    const [on, paused, disabled] = (['running', 'paused', 'disabled'] as const).map((state) => ({ meter: meter({ state }) }))
    const [newer, older] = [4, 3].map((id) => ({ id, meter: meter({ state: 'off_for_balance', resume_amount: `${id}000.00` }) }))

    expect(usageBuying({ spendable: '50000.00', usage_starts_off: false }, [{ meter: null }, on!, paused!, disabled!])).toBeNull()
    expect(usageBuying({ spendable: '900.00', usage_starts_off: false }, [{ meter: null }, on!, newer!])).toBe('service_off')
    expect(usageBuying({ spendable: '0.00', usage_starts_off: true }, [newer!])).toBe('service_off')
    expect(usageBuying({ spendable: '-1.00', usage_starts_off: true }, [newer!])).toBe('debt')
    expect(offForWallet([{ id: 5, meter: null }, newer!, older!])?.id).toBe(4)
    expect(offForWallet([{ meter: null }, on!, paused!, disabled!])).toBeNull()
  })

  it('names the service that is off and the least top-up that switches it on, in the shop style, its name set apart', () => {
    expect(serviceOffWords('amir_2', '1501.00', CANONICAL_PRICE_STYLE)).toBe(
      'سرویس \u2068amir_2\u2069 شما به‌خاطر موجودی کیف پول خاموش است؛ با شارژ دست‌کم ۱٬۵۰۱ تومان خودکار روشن می‌شود. بعد از شارژ، سرویس تازه بخرید.',
    )
    expect(serviceOffWords('گوشی من', null, CANONICAL_PRICE_STYLE)).toContain('با شارژ کیف پول خودکار روشن می‌شود')
  })

  it('is refused in the shop’s own words, for a debt and for a service off', () => {
    const says = (exception: string) => phpText(`Modules/Orders/Exceptions/${exception}`, 'MESSAGE')
    expect(IN_DEBT).toBe(says('WalletInDebtException'))
    expect(SERVICE_OFF).toBe(says('UsageServiceOffException'))
  })
})

describe("the catalogue's term chips", () => {
  it('keys a usage plan apart from a term that never ends', () => {
    expect(termKey({ billing: 'usage', duration_hours: 0 })).toBe('usage')
    expect(termKey({ billing: 'term', duration_hours: 0 })).toBe('0')
    expect(termKey({ billing: 'term', duration_hours: 720 })).toBe('720')
  })

  it('orders the terms shortest first, a term that never ends after them, the usage plans last — each once', () => {
    const plans = [
      { billing: 'usage', duration_hours: 0 },
      { billing: 'term', duration_hours: 0 },
      { billing: 'term', duration_hours: 2160 },
      { billing: 'term', duration_hours: 720 },
      { billing: 'usage', duration_hours: 0 },
      { billing: 'term', duration_hours: 720 },
    ] as const

    expect(termKeys(plans)).toEqual(['720', '2160', '0', 'usage'])
    expect(termKeys(plans.filter((plan) => plan.billing === 'term'))).toEqual(['720', '2160', '0'])
    expect(termKeys([{ billing: 'usage', duration_hours: 0 }])).toEqual(['usage'])
  })
})

describe("a metered service's meter", () => {
  it('names each state in its tone', () => {
    expect(METER_STATE.running).toEqual({ label: 'روشن', tone: 'success' })
    expect(METER_STATE.off_for_balance).toEqual({ label: 'خاموش به‌خاطر موجودی', tone: 'danger' })
    expect(METER_STATE.paused).toEqual({ label: 'موقتا خاموش', tone: 'warning' })
    expect(METER_STATE.disabled).toEqual({ label: 'غیرفعال', tone: 'danger' })
    expect(METER_STATE.frozen).toEqual({ label: 'متوقف‌شده', tone: 'accent' })
  })

  it('shows what it used and cost as two figures, the cost in the shop style', () => {
    expect(meterFigures(meter(), CANONICAL_PRICE_STYLE)).toEqual({
      used: { figure: '۲٫۵', measure: 'گیگابایت', caption: 'مصرف تا الان' },
      spent: { figure: '۱۲٬۵۰۰', measure: 'تومان', caption: 'هزینه تا الان' },
    })
    expect(meterFigures(meter({ used_bytes: 0, spent: '0.00' }), THOUSANDS)).toEqual({
      used: { figure: '۰', measure: 'مگابایت', caption: 'مصرف تا الان' },
      spent: { figure: '۰', measure: 'ت', caption: 'هزینه تا الان' },
    })
    expect(meterFigures(meter({ spent: 'nonsense' }), CANONICAL_PRICE_STYLE).spent).toEqual({ figure: NO_PRICE, measure: '', caption: 'هزینه تا الان' })
  })

  it('warns while it is off for the wallet with the least top-up that switches it on, in the shop style', () => {
    const off = meter({ state: 'off_for_balance', covered_bytes: 0, resume_amount: '3500' })
    expect(meterNotice(off, CANONICAL_PRICE_STYLE)).toEqual({ tone: 'danger', text: 'این سرویس به‌خاطر تمام شدن موجودی کیف پول خاموش شده است؛ با شارژ دست‌کم ۳٬۵۰۰ تومان خودکار روشن می‌شود.' })
    expect(meterNotice({ ...off, resume_amount: '35000' }, THOUSANDS)?.text).toContain('دست‌کم ۳۵ ت')
    // Not known: a top-up all the same.
    expect(meterNotice({ ...off, resume_amount: null }, CANONICAL_PRICE_STYLE)?.text).toContain('کیف پول را شارژ کنید')
  })

  it('says nothing to do while it is off for a while, and leaves support its own words', () => {
    expect(meterNotice(meter({ state: 'paused' }), CANONICAL_PRICE_STYLE)).toEqual({ tone: 'info', text: PAUSED_WORDS })
    expect(PAUSED_WORDS).toContain('لازم نیست کیف پول را شارژ کنید')
    expect(PAUSED_WORDS).not.toContain('به‌زودی')
    expect(meterNotice(meter({ state: 'disabled', covered_bytes: 0 }), CANONICAL_PRICE_STYLE)).toBeNull()
    expect(meterNotice(meter({ state: 'frozen', covered_bytes: 0 }), CANONICAL_PRICE_STYLE)).toBeNull()
  })

  it('offers a top-up while that keeps it on or switches it on — frozen with its server, only when it is off for the wallet too', () => {
    const off = '2027-01-01T09:00:00+00:00'
    expect(topUpHelps(meter())).toBe(true)
    expect(topUpHelps(meter({ state: 'off_for_balance', off_at: off, covered_bytes: 0 }))).toBe(true)
    expect(topUpHelps(meter({ state: 'paused', off_at: off }))).toBe(false)
    expect(topUpHelps(meter({ state: 'disabled', off_at: off, covered_bytes: 0 }))).toBe(false)
    expect(topUpHelps(meter({ state: 'frozen' }))).toBe(false)
    // Off for an agent's traffic: the wallet pays for it, and no top-up of theirs helps.
    expect(topUpHelps(meter({ state: 'frozen', off_at: off }))).toBe(false)
    expect(topUpHelps(meter({ state: 'frozen', off_at: off, resume_amount: '3500' }))).toBe(true)
  })

  it('says there is nothing to do while it is frozen with its server, unless the wallet is empty for it too', () => {
    const unpaid = meter({ state: 'frozen', off_at: '2027-01-01T09:00:00+00:00', resume_amount: '3500' })
    for (const service of [null, meter({ state: 'frozen' }), { ...unpaid, resume_amount: null }]) {
      expect(frozenWords(service, THOUSANDS)).toContain('لازم نیست کاری بکنید')
      expect(frozenWords(service, THOUSANDS)).not.toContain('شارژ')
    }
    expect(frozenWords({ ...unpaid, resume_amount: '35000' }, THOUSANDS)).toContain('کیف پول را دست‌کم ۳۵ ت')
    expect(frozenWords(unpaid, THOUSANDS)).not.toContain('لازم نیست')
  })

  it("warns a running one only while it is low by the shop's own reminder, saying about how much is left", () => {
    expect(meterNotice(meter(), CANONICAL_PRICE_STYLE)).toBeNull()
    // However little it covers: the shop's reminder decides (none set, never).
    expect(meterNotice(meter({ covered_bytes: 512 * 1024 ** 2 }), CANONICAL_PRICE_STYLE)).toBeNull()
    const low = meterNotice(meter({ covered_bytes: 512 * 1024 ** 2, low: true }), CANONICAL_PRICE_STYLE)
    expect(low?.tone).toBe('warning')
    expect(low?.text).toContain('۵۱۲ مگابایت')
    const spent = meterNotice(meter({ covered_bytes: 0, low: true }), CANONICAL_PRICE_STYLE)
    expect(spent?.text).toContain('کیف پول را شارژ کنید')
    expect(spent?.text).not.toContain('به‌زودی')
  })

  it('says about how much more the wallet pays for, while it has a price', () => {
    expect(coveredWords(meter({ covered_bytes: 3 * GB + GB / 5 }))).toBe('حدود ۳٫۲ گیگابایت دیگر')
    expect(coveredWords(meter({ covered_bytes: 0 }))).toBe('هیچ؛ کیف پول را شارژ کنید')
    expect(coveredWords(meter({ gb_price: null, covered_bytes: 0 }))).toBeNull()
  })

  it('says its removal while off for the wallet with the way to keep it: a top-up, never a renewal', () => {
    const words = meteredRemovalWords('۲۵ آذر', 'off_for_balance')
    expect(words).toContain('۲۵ آذر')
    expect(words).toContain('کیف پول را شارژ کنید')
    expect(words).not.toContain('تمدید')
    // Off for a while by itself, no top-up of theirs is the way.
    expect(meteredRemovalWords('۲۵ آذر', 'paused')).not.toContain('شارژ')
  })
})
