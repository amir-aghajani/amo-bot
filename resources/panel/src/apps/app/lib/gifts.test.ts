import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { rememberedCheckout } from '@/apps/app/lib/checkout'
import {
  asksPick,
  boxWords,
  countedWords,
  earlyGifts,
  friendWords,
  giftDetail,
  giftFacts,
  giftLines,
  giftNote,
  giftPicks,
  giftsAt,
  giftsByOffer,
  giftsChip,
  offerNote,
  opensCode,
  opensGift,
  pickedGift,
  picksAgain,
} from '@/apps/app/lib/gifts'
import type { StoreGift, StoreGiftOffer, StoreOrder, StoreOrderGift } from '@/lib/api-types'
import { formatDeadline } from '@/lib/format'
import { CANONICAL_PRICE_STYLE as STYLE } from '@/lib/prices'

/*
 * «هدیه همراه خرید» in the mini app (lib/gifts): the gifts of the location picked, the pick kept while it is offered, what
 * the order is sent with, the words around them, and what became of an order's gifts.
 */

function gift(id: number, words: string, over: Partial<StoreGift> = {}): StoreGift {
  return { id, kind: 'days', amount: '5', traffic_gb: null, percent: false, max_amount: null, plan_name: null, code_days: null, for_friend: false, words, picked: false, location_ids: null, ...over }
}

function offer(id: number, mode: StoreGiftOffer['mode'], gifts: StoreGift[], over: Partial<StoreGiftOffer> = {}): StoreGiftOffer {
  return { offer_id: id, name: `پیشنهاد ${id}`, mode, first_purchase: false, ends_at: null, renew_by: null, gifts, ...over }
}

function given(over: Partial<StoreOrderGift> = {}): StoreOrderGift {
  return {
    id: 1,
    offer_name: 'هدیه آبان',
    mode: 'all',
    kind: 'days',
    words: '۵ روز زمان اضافه',
    amount: '5',
    traffic_gb: null,
    percent: false,
    max_amount: null,
    plan_name: null,
    code_days: null,
    for_friend: false,
    options: [],
    pick: null,
    status: 'given',
    reason: null,
    given_at: '2026-11-01T12:00:00+00:00',
    code: null,
    code_ends_at: null,
    code_used: false,
    order_id: null,
    subscription: null,
    ...over,
  }
}

const DAYS = gift(1, '۵ روز زمان اضافه')
const TRAFFIC = gift(2, '۱۰ گیگابایت حجم اضافه', { kind: 'traffic', amount: null, traffic_gb: 10 })
const WALLET = gift(3, '۲۰٬۰۰۰ تومان شارژ کیف پول', { kind: 'wallet', amount: '20000' })

describe('the gifts at a location', () => {
  it('are those it gives, an offer with none of them left out', () => {
    const offers = [offer(1, 'all', [DAYS, { ...TRAFFIC, location_ids: [7] }]), offer(2, 'all', [{ ...WALLET, location_ids: [8] }])]

    expect(giftsAt(offers, 7).map((each) => each.gifts.map(({ id }) => id))).toEqual([[1, 2]])
    expect(giftsAt(offers, 8).map((each) => each.gifts.map(({ id }) => id))).toEqual([[1], [3]])
  })

  it('make a chip: every gift of an offer counted, a choice and a box one each', () => {
    expect(giftsChip([])).toBeNull()
    expect(giftsChip([offer(1, 'choice', [DAYS, TRAFFIC])])).toBe('هدیه همراه خرید')
    expect(giftsChip([offer(1, 'all', [DAYS, TRAFFIC]), offer(2, 'random', [DAYS, WALLET])])).toBe('۳ هدیه همراه خرید')
  })
})

describe('a choice', () => {
  const choice = offer(4, 'choice', [DAYS, { ...TRAFFIC, picked: true }, WALLET])

  it("is the customer's pick while it is offered, else the shop's mark, else the first", () => {
    expect(pickedGift(choice, { 4: 3 })?.id).toBe(3)
    expect(pickedGift(choice, {})?.id).toBe(2)
    expect(pickedGift(choice, { 4: 99 })?.id).toBe(2)
    expect(pickedGift(offer(4, 'choice', [DAYS, WALLET]), {})?.id).toBe(1)
  })

  it('is sent as it is shown, untouched or alone too — and nothing else is', () => {
    expect(giftPicks([choice, offer(5, 'all', [DAYS]), offer(6, 'random', [DAYS, WALLET]), offer(7, 'choice', [WALLET])], { 4: 1, 99: 5 })).toEqual([1, 3])
  })

  it('is picked again with its order bought again', () => {
    const order = { gifts: [given({ pick: { offer_id: 4, gift_id: 3 } }), given()] } as unknown as StoreOrder
    expect(picksAgain(order)).toEqual({ 4: 3 })
    expect(pickedGift(choice, picksAgain(order))?.id).toBe(3)
  })

  it('is asked only while there is something to pick from', () => {
    expect([choice, offer(7, 'choice', [WALLET]), offer(5, 'all', [DAYS, WALLET])].map(asksPick)).toEqual([true, false, false])
  })
})

describe('the words before paying', () => {
  const offers = [offer(1, 'all', [DAYS, WALLET]), offer(2, 'choice', [DAYS, TRAFFIC]), offer(3, 'random', [DAYS, WALLET])]

  it("name each offer's gifts in the bill, a lucky box as itself", () => {
    expect(giftLines(offers, { 2: 2 })).toEqual([
      { offer: 'پیشنهاد 1', words: [DAYS.words, WALLET.words] },
      { offer: 'پیشنهاد 2', words: [TRAFFIC.words] },
      { offer: 'پیشنهاد 3', words: ['جعبه شانس'] },
    ])
  })

  it('say what a box may be', () => {
    expect(boxWords(['الف', 'ب', 'ج'])).toBe('یکی از این‌ها به قید قرعه: الف، ب یا ج')
    expect(boxWords(['الف'])).toBe('الف')
  })

  it("say what a renewal's outcome counts: days, traffic and devices surely its own", () => {
    expect(countedWords(offers, { 2: 2 })).toBe('این هدیه‌ها در مشخصات بالا حساب شده است: ۵ روز زمان اضافه و ۱۰ گیگابایت حجم اضافه.')
    expect(countedWords([offer(1, 'all', [DAYS, WALLET])], {})).toBe('این هدیه در مشخصات بالا حساب شده است: ۵ روز زمان اضافه.')
    expect(countedWords([offer(1, 'all', [WALLET]), offer(3, 'random', [DAYS, TRAFFIC])], {})).toBeNull()
  })

  it('add how long a code lasts: its own words say its ceiling', () => {
    const code = gift(5, 'کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی', { kind: 'code', amount: '20', percent: true, max_amount: '50000' })
    expect(giftDetail({ ...code, code_days: 30 })).toBe('۳۰ روز مهلت دارد')
    expect([code, DAYS].map(giftDetail)).toEqual([undefined, undefined])
  })
})

describe('an offer, quietly', () => {
  beforeEach(() => vi.useFakeTimers({ now: new Date('2026-11-01T12:00:00Z') }))
  afterEach(() => vi.useRealTimers())
  const END = '2026-11-20T12:00:00+00:00'
  const SOON = '2026-11-06T12:00:00+00:00'

  it('says whom it is for and until when', () => {
    expect(offerNote(offer(1, 'all', [DAYS]))).toBeNull()
    expect(offerNote(offer(1, 'all', [DAYS], { first_purchase: true, ends_at: END }))).toBe(`فقط برای خرید اول · تا ${formatDeadline(END)}`)
  })

  it("says an early renewal's last moment, or the offer's end when that is sooner", () => {
    expect(offerNote(offer(1, 'all', [DAYS], { renew_by: SOON, ends_at: END }))).toBe(`اگر تا ${formatDeadline(SOON)} تمدید کنید`)
    expect(offerNote(offer(1, 'all', [DAYS], { renew_by: END, ends_at: SOON }))).toBe(`تا ${formatDeadline(SOON)}`)
  })

  it('tells on the service page what renewing early brings, and until when', () => {
    expect(earlyGifts(null)).toBeNull()
    const choice = offer(2, 'choice', [TRAFFIC, WALLET], { name: 'تمدید زودهنگام', renew_by: SOON })
    expect(earlyGifts({ until: SOON, gifts: [choice] })).toEqual({
      title: 'تمدید زودهنگام',
      text: `اگر تا ${formatDeadline(SOON)} تمدید کنید، این هدیه را هم می‌گیرید: ۱۰ گیگابایت حجم اضافه یا ۲۰٬۰۰۰ تومان شارژ کیف پول.`,
    })
    expect(earlyGifts({ until: SOON, gifts: [choice, offer(3, 'all', [DAYS])] })?.text).toContain('این هدیه‌ها را هم می‌گیرید: ')
  })
})

describe("an order's gifts", () => {
  const box = given({ mode: 'random', kind: null, words: '', options: ['الف', 'ب'], status: 'promised' })
  const code = given({ kind: 'code', amount: '20', percent: true, max_amount: '50000', code: 'GIFT-AB12CD', code_ends_at: '2026-12-01T12:00:00+00:00' })
  const service = given({ kind: 'service', amount: null, plan_name: 'هدیه کوچک', order_id: 9, subscription: { id: 5, name: 'ali_2' } })

  it('say what became of each', () => {
    expect(giftNote(box)).toBe('هنگام تحویل سفارش قرعه‌کشی می‌شود')
    expect(giftNote(given({ status: 'due' }))).toBe('به‌زودی می‌رسد')
    expect(giftNote(given({ status: 'void', reason: 'این هدیه برای خرید اول بود.' }))).toBe('این هدیه برای خرید اول بود.')
    expect(giftNote({ ...service, subscription: null })).toBe('در حال آماده شدن؛ وقتی آماده شد خبر می‌دهیم')
    expect(giftNote({ ...code, for_friend: true })).toBe(`برای دوستتان بفرستید؛ تا ${formatDeadline('2026-12-01T12:00:00+00:00')} مهلت دارد`)
    expect(giftNote({ ...code, code: null })).toBe('این کد دیگر کار نمی‌کند')
    expect(giftNote({ ...code, for_friend: true, code_used: true })).toBe('این کد استفاده شده است')
  })

  it('open a code until it is used, or a free service, once given', () => {
    expect([opensCode({ ...code, code_used: true }), opensGift({ ...code, code_used: true })]).toEqual([false, false])
    expect([code, service, given(), { ...code, status: 'taken_back' as const }, { ...service, subscription: null }].map(opensGift)).toEqual([true, true, false, false, false])
  })

  it('are facts of the invoice: what each came to, a code as itself with its end, one not given where it stands', () => {
    expect(giftFacts(given(), STYLE)).toEqual([{ label: 'زمان اضافه', value: '۵ روز' }])
    expect(giftFacts(code, STYLE)).toEqual([
      { label: 'کد تخفیف', value: 'GIFT-AB12CD', ltr: true },
      { label: 'مهلت کد', value: `تا ${formatDeadline('2026-12-01T12:00:00+00:00')}` },
    ])
    expect(giftFacts({ ...code, code_used: true }, STYLE)[1]).toEqual({ label: 'وضعیت کد', value: 'استفاده‌شده', tone: 'hint' })
    expect(giftFacts(box, STYLE)).toEqual([{ label: 'جعبه شانس', value: 'یکی از ۲ هدیه (با تحویل سفارش)', tone: 'hint' }])
    expect(giftFacts({ ...code, status: 'taken_back' }, STYLE)).toEqual([{ label: 'کد تخفیف', value: '۲۰٪ تا سقف ۵۰٬۰۰۰ تومان (پس گرفته شد)', tone: 'hint' }])
  })

  it('go by the offer each came of', () => {
    expect(giftsByOffer([given(), { ...box, offer_name: 'جعبه' }, code]).map(({ offer: name, gifts }) => [name, gifts.length])).toEqual([
      ['هدیه آبان', 2],
      ['جعبه', 1],
    ])
  })

  it("send a friend's code with what it takes off, whose shop it is and until when", () => {
    expect(friendWords({ ...code, for_friend: true, code_ends_at: null }, 'فروشگاه من', STYLE)).toBe('یک کد تخفیف ۲۰٪ تا سقف ۵۰٬۰۰۰ تومان برای اولین خریدت از فروشگاه من:\nGIFT-AB12CD')
  })
})

describe('a checkout this tab kept', () => {
  afterEach(() => sessionStorage.clear())

  it('from before gifts reads as one without any', () => {
    sessionStorage.setItem('amobot-app:checkout:52', JSON.stringify({ order: { id: 52, status: 'pending' }, transfer: null }))

    expect(rememberedCheckout(52)?.order).toMatchObject({ id: 52, gifts: [], gift_of: null })
    sessionStorage.setItem('amobot-app:checkout:52', JSON.stringify({ order: { id: 52, status: 'pending', gifts: [{ id: 1 }] }, transfer: null }))
    expect(rememberedCheckout(52)?.order.gifts).toEqual([{ id: 1, pick: null, code_used: false }])
  })
})
