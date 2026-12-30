import { describe, expect, it } from 'vitest'
import {
  afterCheck,
  afterTurn,
  answered,
  awaitedOn,
  checkFailed,
  coinName,
  comeBack,
  foundNothing,
  givenUp,
  hashFailed,
  hashSaid,
  lateHashOf,
  mayPayAgain,
  moneyInWords,
  noNews,
  NOT_SENT,
  payPlace,
  SHORT_FIRST,
  showsDeadline,
  stillSaid,
  takesHash,
  TIME_UP,
  walletLink,
  type Answered,
} from '@/apps/app/lib/coin'
import { ApiError } from '@/lib/api'
import type { StoreOrder, StorePayment, StorePaymentCheck } from '@/lib/api-types'
import { phpSource, phpText } from '@/test/php'

/** A check's answer, as far as the words read it: its state, and whether payment 7 has money in. */
const checked = (state: StorePaymentCheck['state'], moneyIn = false) =>
  ({
    state,
    asked: true,
    order: {
      payments: [
        { id: 6, status: 'pending', money_in: !moneyIn },
        { id: 7, status: 'pending', money_in: moneyIn },
      ],
    },
  }) as unknown as StorePaymentCheck

const payment = (id: number, facts: Partial<StorePayment> = {}) => ({ id, status: 'pending', money_in: false, money_short: false, held: false, to_wallet: false, ...facts }) as StorePayment

/** A payment nothing came for yet. */
const waiting = { status: 'pending', money_in: false, money_short: false } as const

/** … whose time then ended, nothing found: the scheduler closes it, or an ask. */
const closed = { ...waiting, status: 'failed' } as const

/** Whether paying again is offered, the hash's form put aside, beside what was said of `waiting` — of a payment that stands so now. */
const offersAgain = (answer: Answered | null, now: Parameters<typeof stillSaid>[1] = waiting) => mayPayAgain(stillSaid(answer, now), false)

/** What the screen holds after a hash of `waiting` given over `before` failed so. */
const gave = (error: unknown, before: Answered | null = null) => answered(hashFailed(error, false), waiting, answered(null, waiting, before))

describe('what came of a hash', () => {
  it('says nothing of one that paid: the screen moves on', () => {
    expect(hashSaid(checked('paid'), 7)).toBeNull()
  })

  it('leaves one found and not final yet to the screen, which waits for it', () => {
    expect(hashSaid(checked('waiting', true), 7)).toBeNull()
  })

  it('tells one not found yet, which the shop goes on asking with, from one whose time is up, which is support’s', () => {
    const yet = hashSaid(checked('waiting'), 7)
    const over = hashSaid(checked('closed'), 7)
    // Either's words end with support, so its door stands beside both.
    expect([yet?.support, over?.support]).toEqual([true, true])
    expect(yet?.text).toContain('پشتیبانی')
    expect(yet?.text).toContain('خودش دوباره بررسی می‌کند')
    expect(over?.text).toContain('پشتیبانی')
  })

  it('never invites one who gave a hash to pay again, in its words or by a button beside them', () => {
    for (const state of ['waiting', 'closed'] as const) {
      const said = hashSaid(checked(state), 7)
      expect(said?.text).toContain('دوباره پرداخت نکنید')
      expect(offersAgain(answered(said, waiting))).toBe(false)
    }
    expect(offersAgain(null)).toBe(true)
    const silent = checkFailed(new ApiError(503, 'شبکه الان جواب نمی‌دهد'), payment(7))
    expect(offersAgain(answered(silent, waiting)), 'of a check: it may be of one who sent nothing').toBe(true)
  })

  it('tells one whose transfers came short that the whole sum was not found with it, never not to send it', () => {
    const short = (link: unknown) =>
      ({ state: 'waiting', asked: true, order: { payments: [payment(7, { money_in: true, money_short: true, link: link as StorePayment['link'] })] } }) as unknown as StorePaymentCheck
    const said = hashSaid(short({}), 7)
    expect(said?.text).toContain('کل مبلغ')
    expect(said?.text).not.toContain('دوباره پرداخت نکنید')
    expect(hashSaid(short(null), 7)?.text, 'its time over, the form is there still').toBe(said?.text)
  })
})

describe('the hash of a transfer', () => {
  const taking = (facts: Partial<StorePayment> = {}) => payment(7, { takes_transaction: true, ...facts })

  it('may be given while nothing was found, and once a transfer came short, its page open or over', () => {
    expect(takesHash(taking(), false)).toBe(true)
    expect(takesHash(taking({ money_in: true, money_short: true }), true)).toBe(true)
  })

  it('is not asked for once its transfer is found, but on a screen that saw one come short', () => {
    expect(takesHash(taking({ money_in: true }), false)).toBe(false)
    expect(takesHash(taking({ money_in: true }), true)).toBe(true)
  })

  it('is never asked for where the shop takes none, or support has the payment', () => {
    expect(takesHash(taking({ takes_transaction: false }), true)).toBe(false)
    expect(takesHash(taking({ held: true }), true)).toBe(false)
  })
})

describe('a hash whose network gave no answer', () => {
  const silent = (kept: boolean | null, errors = {}) => new ApiError(503, 'شبکه الان جواب نمی‌دهد', errors, { kept, requestId: 'abc' })
  /** Failures that leave it unknown whether the shop has the hash. */
  const unsure = [silent(null), new ApiError(0, 'No answer', {}, { foreign: true }), new ApiError(502, 'a page', {}, { foreign: true })]
  const tooOften = new ApiError(429, 'زیاد بررسی کرده‌اید')

  it('is no failure once kept: the shop’s words alone, support beside them, and nothing to send again', () => {
    const said = hashFailed(silent(true), false)
    expect(said).toMatchObject({ tone: 'warning', text: 'شبکه الان جواب نمی‌دهد', support: true, hash: 'kept' })
    expect(offersAgain(answered(said, waiting))).toBe(false)
  })

  it('is kept in words that do not forbid what the screen asks of one whose transfer came short', () => {
    const forbidding = new ApiError(503, 'دوباره پرداخت نکنید', {}, { kept: true })
    const words = hashFailed(forbidding, true)?.text ?? ''
    expect(words).toContain('اگر کل مبلغ را فرستاده‌اید دوباره نفرستید')
    expect(words).not.toContain('دوباره پرداخت نکنید')
    expect(hashFailed(forbidding, false)?.text).toBe('دوباره پرداخت نکنید')
    // The shop's own sentences, but for what to send and where, which the screen says while it is so.
    const shop = phpText('Modules/Store/Exceptions/CheckoutRefusedException', 'HASH_KEPT_SHORT')
    for (const sentence of words.replace(/\.$/, '').split('. ')) expect(shop).toContain(sentence)
    expect(words).not.toContain('همان آدرس')
  })

  it('is refused under its field when it was not kept', () => {
    expect(hashFailed(silent(false, { transaction: ['هش ثبت نشد'] }), false)).toBeNull()
  })

  it('is an error when nothing is known of it, and never told as kept', () => {
    for (const error of [silent(null), silent(false), new ApiError(0, 'No answer', {}, { foreign: true })]) {
      const said = hashFailed(error, false)
      expect(said?.tone).toBe('danger')
      expect(said?.hash).toBe('unsure')
    }
  })

  it('leaves something to press: support where it may have been kept, else «انصراف» forgets it and paying again is back', () => {
    for (const error of [...unsure, new ApiError(0, 'No answer', {}, { foreign: true, offline: true })]) {
      const answer = gave(error)
      expect(answer?.said?.support).toBe(true)
      expect(givenUp(answer)).toBe(answer)
    }
    for (const error of [tooOften, new ApiError(0, 'No answer', {}, { foreign: true, offline: true, unsent: true })]) {
      const answer = gave(error)
      expect(answer?.said).not.toBeNull()
      expect(givenUp(answer)).toBeNull()
    }
  })

  it('that may be on the payment is not forgotten by a later try that surely is not: «انصراف» is back to it, never to paying again', () => {
    for (const first of [...unsure, silent(true)]) {
      const before = gave(first)
      for (const later of [tooOften, new ApiError(422, 'هش نیست', { transaction: ['هش نیست'] })]) {
        const answer = gave(later, before)
        expect(offersAgain(answer)).toBe(false)
        expect(givenUp(answer)?.said).toBe(before?.said)
        expect(offersAgain(givenUp(answer))).toBe(false)
      }
      expect(offersAgain(gave(tooOften, gave(tooOften, before))), 'refused twice').toBe(false)
    }
    // One found by no transfer yet is on the payment for sure.
    const missed = answered(hashSaid(checked('waiting'), 7), waiting)
    expect(givenUp(gave(tooOften, missed))?.said).toBe(missed?.said)
  })

  it('is not forgotten by «انصراف» once kept, nor is what a check said', () => {
    const kept = gave(silent(true))
    const check = answered({ tone: 'info', text: NOT_SENT, support: false }, waiting)
    expect(givenUp(kept)).toBe(kept)
    expect(givenUp(check)).toBe(check)
  })

  it('stays said while a check finds the network silent still', () => {
    const said = hashFailed(silent(true), false)
    expect(checkFailed(silent(null), payment(7), said)).toBe(said)
    const often = checkFailed(tooOften, payment(7), said)
    expect(often.tone).toBe('danger')
    // Said over it, not in its place: the hash is kept still, and its words are back while the network is silent.
    const still = stillSaid(answered(often, waiting, answered(said, waiting)), waiting)
    expect(still).toEqual({ said: often, given: said })
    expect(mayPayAgain(still, false)).toBe(false)
  })

  it('surely is not on the payment only when the shop refused it: a page in its answer’s place, though a 200, tells nothing', () => {
    for (const status of [400, 403, 422, 429, 499]) expect(hashFailed(new ApiError(status, 'نشد'), false)?.hash).toBe('dropped')
    for (const status of [200, 302, 500, 503]) {
      expect(hashFailed(new ApiError(status, 'not JSON', {}, { foreign: true }), false)).toMatchObject({ support: true, hash: 'unsure' })
    }
  })
})

describe('a hash given, once its payment closes with no money in', () => {
  const kept = gave(new ApiError(503, 'شبکه الان جواب نمی‌دهد', {}, { kept: true }))
  const missed = answered(hashSaid(checked('waiting'), 7), waiting)
  const lost = gave(new ApiError(0, 'No answer', {}, { foreign: true }))
  const tooOften = new ApiError(429, 'زیاد بررسی کرده‌اید')
  const over = hashSaid(checked('closed'), 7)
  const closing = { state: 'closed', asked: true, order: { payments: [payment(7, { status: 'failed' })] } } as unknown as StorePaymentCheck

  it('is told as one not found in time, is not to be paid again, and may be given anew', () => {
    for (const before of [kept, missed]) {
      // `on`, no more `kept`: the form is back.
      expect(stillSaid(before, closed)).toEqual({ said: over, given: over })
      expect(offersAgain(before, closed)).toBe(false)
      expect(stillSaid(answered(checkFailed(tooOften, payment(7)), waiting, before), closed), 'something else said over it').toEqual({ said: over, given: over })
    }
  })

  it('is remembered so by whatever is said after', () => {
    for (const before of [kept, missed]) {
      expect(answered(null, closed, before), 'another is sent').toEqual({ said: null, given: over, of: { status: 'failed', money_in: false } })
      const refused = answered(hashFailed(tooOften, false), closed, answered(null, closed, before))
      expect(offersAgain(refused, closed)).toBe(false)
      expect(givenUp(refused)?.said).toEqual(over)
    }
  })

  it('may be on it still when its request was lost: «انصراف», and a check that finds it closed, offer no paying again', () => {
    expect(stillSaid(givenUp(lost), closed)).toEqual({ said: null, given: lost?.given })
    expect(offersAgain(givenUp(lost), closed)).toBe(false)
    const checkedNow = afterCheck(givenUp(lost), closing, payment(7), true)
    expect(offersAgain(checkedNow, closed)).toBe(false)
    expect(offersAgain(answered(checkFailed(tooOften, payment(7)), closed, lost), closed)).toBe(false)
  })

  it('is the screen’s to say of any other move: money in, before or with it, or support’s', () => {
    for (const before of [kept, missed, lost]) {
      for (const now of [{ ...waiting, money_in: true }, { ...closed, money_in: true }, { ...waiting, status: 'cancelled' } as const]) {
        expect(stillSaid(before, now)).toEqual({ said: null, given: null })
        expect(answered(null, now, before)).toBeNull()
      }
    }
    const short = { ...waiting, money_in: true, money_short: true }
    expect(stillSaid(answered(hashFailed(new ApiError(503, 'x', {}, { kept: true }), true), short), closed)).toEqual({ said: null, given: null })
  })
})

it('paying again is put aside with the hash’s form open, and while the hash is being sent', () => {
  expect(mayPayAgain({ said: null, given: null }, true)).toBe(false)
  expect(mayPayAgain(stillSaid(answered({ tone: 'info', text: NOT_SENT, support: false }, waiting), waiting), true)).toBe(false)
  expect(mayPayAgain({ said: null, given: null }, false)).toBe(true)
})

describe('a check answered, after a hash was given', () => {
  const kept = answered(hashFailed(new ApiError(503, 'شبکه الان جواب نمی‌دهد', {}, { kept: true }), false), waiting)

  it('says the hash is not found yet, no more that the network is silent, and never offers to pay again', () => {
    for (const before of [kept, answered(hashSaid(checked('waiting'), 7), waiting)]) {
      const answer = afterCheck(before, checked('waiting'), payment(7), true)
      expect(answer?.said).toEqual(hashSaid(checked('waiting'), 7))
      expect(answer?.given?.hash).toBe('on')
      expect(offersAgain(answer)).toBe(false)
    }
  })

  it('says of one that may not be on the payment only that nothing was found, support beside it, and offers no paying again', () => {
    const answer = afterCheck(gave(new ApiError(0, 'No answer', {}, { foreign: true })), checked('waiting'), payment(7), true)
    expect(answer?.said).toEqual({ tone: 'info', text: NOT_SENT, support: true })
    expect(offersAgain(answer)).toBe(false)
    expect(offersAgain(afterCheck(answer, checked('waiting'), payment(7), true)), 'asked again').toBe(false)
  })

  it('says the time is over with it, once the check finds it so', () => {
    const closing = { state: 'closed', asked: true, order: { payments: [payment(7, { status: 'failed' })] } } as unknown as StorePaymentCheck
    const still = stillSaid(afterCheck(kept, closing, payment(7), true), closed)
    expect(still.said).toEqual(hashSaid(closing, 7))
    expect(mayPayAgain(still, false)).toBe(false)
  })

  it('leaves money found, and a payment made, to the screen', () => {
    for (const check of [checked('waiting', true), checked('paid')]) expect(afterCheck(kept, check, payment(7), true)).toBeNull()
  })

  it('with none given, says that nothing was found where the payment is made, and paying again stays', () => {
    const answer = afterCheck(null, checked('waiting'), payment(7), true)
    expect(answer?.said).toEqual({ tone: 'info', text: NOT_SENT, support: false })
    expect(offersAgain(answer)).toBe(true)
    expect(afterCheck(null, checked('waiting'), payment(7), false)?.said?.text).not.toBe(NOT_SENT)
    expect(afterCheck(answer, checked('closed'), payment(7), true)).toBeNull()
  })
})

describe('what was said of a payment', () => {
  const said = { tone: 'info', text: NOT_SENT, support: false } as const
  /** The words alone. */
  const words = (...of: Parameters<typeof stillSaid>) => stillSaid(...of).said

  it('stands while the payment is as it was when it was said', () => {
    expect(words(answered(said, waiting), { ...waiting })).toBe(said)
  })

  it('is gone once money came in on the payment, or it closed', () => {
    const answer = answered(said, waiting)
    expect(words(answer, { ...waiting, money_in: true })).toBeNull()
    expect(words(answer, { ...waiting, status: 'failed' })).toBeNull()
  })

  it('outlives a short payment’s turn, a failure’s words, but not that the whole sum was not found', () => {
    const short = { ...waiting, money_in: true, money_short: true }
    const turned = { ...short, money_short: false }
    const silent = new ApiError(503, 'شبکه الان جواب نمی‌دهد', {}, { kept: true })
    for (const failure of [hashFailed(silent, true), checkFailed(silent, payment(7, { ...short, takes_transaction: true, link: null }))]) {
      expect(words(answered(failure, short), turned)).toBe(failure)
      expect(words(answered(failure, turned), short)).toBe(failure)
    }
    const check = { state: 'waiting', asked: true, order: { payments: [payment(7, short)] } } as unknown as StorePaymentCheck
    expect(words(answered(hashSaid(check, 7), short), turned)).toBeNull()
  })

  it('is forgotten, not hidden, once the network answered: a short payment’s silence does not come back when it is short again', () => {
    const short = { ...waiting, money_in: true, money_short: true }
    const silent = new ApiError(503, 'شبکه الان جواب نمی‌دهد')
    const silence = answered(checkFailed(silent, payment(7, { ...short, link: {} as StorePayment['link'] })), short)
    const turned = afterTurn(silence, false)
    expect(turned).toBeNull()
    expect(words(afterTurn(turned, true), short)).toBeNull()
    expect(afterTurn(silence, true), 'said as the payment turned short: true yet').toBe(silence)
  })

  it('is forgotten at that turn, a kept hash too, whose words say the network is silent — but not as the payment turns short', () => {
    const short = { ...waiting, money_in: true, money_short: true }
    const kept = answered(hashFailed(new ApiError(503, 'شبکه الان جواب نمی‌دهد', {}, { kept: true }), true), short)
    const often = answered(checkFailed(new ApiError(429, 'زیاد بررسی کرده‌اید'), payment(7, short)), short, kept)
    expect(afterTurn(kept, false)).toBeNull()
    expect(afterTurn(often, false), 'said over it').toBeNull()
    expect(afterTurn(kept, true)).toBe(kept)
  })

  it('is nothing when nothing was said', () => {
    expect(answered(null, waiting)).toBeNull()
    expect(stillSaid(null, waiting)).toEqual({ said: null, given: null })
  })
})

it('a check found nothing only when the network was asked, still waits, and has no money of this payment', () => {
  expect(foundNothing(checked('waiting'), 7)).toBe(true)
  expect(foundNothing(checked('waiting', true), 7)).toBe(false)
  expect(foundNothing(checked('closed'), 7)).toBe(false)
  expect(foundNothing(checked('paid'), 7)).toBe(false)
  expect(foundNothing({ ...checked('waiting'), asked: false }, 7)).toBe(false)
})

it('an ask the screen made by itself has news when money came in with it, and none when it was in already', () => {
  expect(noNews(checked('waiting'), { id: 7, money_in: false })).toBe(true)
  expect(noNews(checked('waiting', true), { id: 7, money_in: false })).toBe(false)
  expect(noNews(checked('waiting', true), { id: 7, money_in: true })).toBe(true)
  for (const state of ['paid', 'closed'] as const) expect(noNews(checked(state, true), { id: 7, money_in: true })).toBe(false)
})

const order = (status: StoreOrder['status'], ...payments: StorePayment[]) => ({ status, payments }) as StoreOrder

describe('an open order waited on', () => {
  it('is waited on for the payment with money in, not the newer one opened beside it', () => {
    expect(awaitedOn(order('pending', payment(8), payment(7, { money_in: true })))?.id).toBe(7)
    expect(awaitedOn(order('pending', payment(8), payment(7, { money_in: true, status: 'failed' })))?.id).toBe(7)
  })

  it('is waited on for the newest of two with money in', () => {
    expect(awaitedOn(order('pending', payment(8, { money_in: true }), payment(7, { money_in: true })))?.id).toBe(8)
  })

  it('is waited on for a payment held for support, not the newer one opened beside it', () => {
    expect(awaitedOn(order('pending', payment(8), payment(7, { held: true, status: 'failed' })))?.id).toBe(7)
  })

  it('is waited on for a payment held for support before one with money in, whichever is the newer', () => {
    expect(awaitedOn(order('pending', payment(8, { held: true }), payment(7, { money_in: true })))?.id).toBe(8)
    expect(awaitedOn(order('pending', payment(8, { money_in: true }), payment(7, { held: true })))?.id).toBe(7)
  })

  it('is its newest payment’s with money in on none, or only on one support cancelled before it', () => {
    expect(awaitedOn(order('pending', payment(8), payment(7)))).toBeUndefined()
    expect(awaitedOn(order('pending', payment(8), payment(7, { money_in: true, status: 'cancelled' })))).toBeUndefined()
  })

  it('is waited on for its newest payment’s money though support cancelled that payment', () => {
    expect(awaitedOn(order('pending', payment(7, { money_in: true, status: 'cancelled' })))?.id).toBe(7)
  })
})

describe('a cancelled order still waited on', () => {
  it('is waited on for the payment with money in, whichever of its payments it is', () => {
    expect(awaitedOn(order('cancelled', payment(8), payment(7, { money_in: true })))?.id).toBe(7)
  })

  it('is waited on for a payment held for support', () => {
    expect(awaitedOn(order('cancelled', payment(7, { money_in: true, held: true })))?.id).toBe(7)
  })

  it('is waited on no more with nothing in, or once the money went to the wallet', () => {
    expect(awaitedOn(order('cancelled', payment(7)))).toBeUndefined()
    expect(awaitedOn(order('cancelled', payment(8, { money_in: true }), payment(7, { to_wallet: true })))).toBeUndefined()
  })

  it('is no order paid or refunded', () => {
    for (const status of ['paid', 'fulfilled', 'refunded'] as const) expect(awaitedOn(order(status, payment(7, { money_in: true })))).toBeUndefined()
  })
})

describe('a cancelled order whose customer sent the coin', () => {
  const taking = (id: number, facts: Partial<StorePayment> = {}) => payment(id, { status: 'cancelled', takes_transaction: true, ...facts })

  it('still takes the hash, on whichever of its payments does', () => {
    expect(lateHashOf(order('cancelled', payment(8, { status: 'cancelled' }), taking(7)))?.id).toBe(7)
  })

  it('takes none where its payment’s own screen stands for it, once the money is in the wallet, or where none of its payments does', () => {
    expect(lateHashOf(order('cancelled', taking(8), taking(7, { held: true })))).toBeUndefined()
    expect(lateHashOf(order('cancelled', taking(8), taking(7, { money_in: true })))).toBeUndefined()
    expect(lateHashOf(order('cancelled', taking(8), taking(7, { to_wallet: true })))).toBeUndefined()
    expect(lateHashOf(order('cancelled', payment(7, { status: 'cancelled' })))).toBeUndefined()
  })

  it('is no order open, paid or refunded', () => {
    for (const status of ['pending', 'paid', 'fulfilled', 'refunded'] as const) expect(lateHashOf(order(status, taking(7)))).toBeUndefined()
  })
})

it('money in while the gateway’s page is open lets one who paid a part pay the rest there, and one who paid it all pay no more', () => {
  const words = moneyInWords({ pageOpen: true })
  expect(words).toContain('همان صفحه درگاه')
  expect(words).toContain('دوباره پرداخت نکنید')
  expect(moneyInWords({})).not.toContain('باقی را')
  expect(moneyInWords({ onChain: true, pageOpen: true })).toBe(moneyInWords({ onChain: true }))
})

it('a payment in Stars is made in Telegram, and no gateway is spoken of', () => {
  expect(payPlace({ currency: 'XTR' })).toBe('تلگرام')
  expect(payPlace({ currency: 'USD' })).toBe('درگاه')
  expect(payPlace({ currency: null })).toBe('درگاه')
  const words = moneyInWords({ place: payPlace({ currency: 'XTR' }) })
  expect(words).toContain('تلگرام')
  expect(words).not.toContain('درگاه')
})

describe('coming back from the gateway’s page', () => {
  const REVIEWED = 'اگر هنوز در صفحه درگاه هستید و دکمه بازگشت به فروشگاه دارد، با همان برگردید.'
  const link = (coin: unknown) => ({ coin }) as StorePayment['link']

  it('is spoken of beside a gateway’s page, whatever currency it asks in, and only if that page brings its customer back', () => {
    for (const currency of [null, 'USD'] as const) {
      expect(comeBack(payment(7, { currency, link: link(null), takes_transaction: false }))).toBe('اگر صفحه درگاه بعد از پرداخت شما را به فروشگاه برمی‌گرداند، آن را نبندید تا پرداخت زودتر تایید شود.')
    }
  })

  it('is never spoken of in Telegram Stars, nor of a coin sent straight to the wallet: neither has such a page', () => {
    expect(comeBack(payment(7, { currency: 'XTR', link: link(null), takes_transaction: false }))).toBeNull()
    expect(comeBack(payment(7, { currency: 'TON', link: link({}), takes_transaction: true }))).toBeNull()
    expect(comeBack(payment(7, { currency: 'TON', link: null, takes_transaction: true }))).toBeNull()
  })

  it('is said to one whose money is under review at a gateway, and to no other', () => {
    expect(moneyInWords({ place: payPlace({ currency: null }) })).toContain(REVIEWED)
    for (const words of [moneyInWords({ place: payPlace({ currency: 'XTR' }) }), moneyInWords({ onChain: true }), moneyInWords({ onChain: true, short: true })]) {
      expect(words).not.toContain('صفحه درگاه')
    }
  })
})

describe('an open order’s deadline', () => {
  const link = (expires: string | null) => ({ expires_at: expires }) as StorePayment['link']

  it('is shown while its payment’s page takes money, and for one paid by card or not begun', () => {
    expect(showsDeadline(payment(7, { method: { kind: 'online' } as StorePayment['method'], link: link(null) }), false)).toBe(true)
    expect(showsDeadline(payment(7, { method: { kind: 'manual' } as StorePayment['method'], link: null }), false)).toBe(true)
    expect(showsDeadline(undefined, false)).toBe(true)
  })

  it('is not shown over a page whose time is up, or a payment waited on', () => {
    const online = { kind: 'online' } as StorePayment['method']
    expect(showsDeadline(payment(7, { method: online, link: null }), false)).toBe(false)
    expect(showsDeadline(payment(7, { method: online, link: link('2026-01-01T00:00:00Z') }), true)).toBe(false)
    expect(showsDeadline(payment(7, { method: { kind: null } as StorePayment['method'], link: null, held: true }), false)).toBe(false)
  })
})

describe('a check that failed', () => {
  const silent = new ApiError(503, 'درگاه الان جواب نمی‌دهد')
  const paid = (facts: Partial<StorePayment>) => payment(7, { money_in: true, link: null, takes_transaction: false, ...facts })

  it('is no error once money is in: only that no answer came, nothing the screen says already', () => {
    for (const facts of [{ link: {} as StorePayment['link'] }, { takes_transaction: true }]) {
      expect(checkFailed(silent, paid(facts))).toEqual({ tone: 'info', text: 'الان جوابی نرسید؛ کمی بعد دوباره بررسی کنید.', support: false })
    }
  })

  it('says of a short payment whose page is open, in the shop’s own words, that one who sent the whole sum is not to send it again', () => {
    const short = paid({ money_short: true, link: {} as StorePayment['link'], takes_transaction: true })
    const words = checkFailed(silent, short)
    expect(words).toMatchObject({ tone: 'info', text: phpText('Modules/Store/Exceptions/CheckoutRefusedException', 'SHORT_UNREAD'), support: false })
    expect(words.text).toContain('اگر کل مبلغ را فرستاده‌اید دوباره نفرستید')
    expect(stillSaid(answered(words, short), short).said).toBe(words)
    expect(stillSaid(answered(words, short), { ...short, money_short: false }).said, 'only an answer of the network ends that').toBeNull()
    expect(checkFailed(silent, { ...short, link: null }).text, 'its time over: the screen says to send nothing').toBe('الان جوابی نرسید؛ کمی بعد دوباره بررسی کنید.')
  })

  it('keeps the shop’s words where they may send the customer to support: money in, its page shown no more', () => {
    expect(checkFailed(silent, paid({}))).toEqual({ tone: 'info', text: silent.message, support: false })
  })

  it('is an error with no money in, and support’s for a payment that moved on', () => {
    expect(checkFailed(silent, payment(7))).toEqual({ tone: 'danger', text: silent.message, support: false })
    expect(checkFailed(new ApiError(422, 'با پشتیبانی', { status: ['با پشتیبانی'] }), paid({}))).toEqual({ tone: 'warning', text: 'با پشتیبانی', support: true })
  })
})

it('a payment whose time is up tells one who sent it not to pay again, and names no gateway', () => {
  expect(TIME_UP).toContain('دوباره پرداخت نکنید')
  expect(TIME_UP).toContain('هش تراکنش')
  expect(TIME_UP).not.toContain('درگاه')
})

it('money seen and not settled is never to be paid again, on a network or a gateway', () => {
  for (const words of [moneyInWords({ onChain: true }), moneyInWords({})]) expect(words).toContain('دوباره پرداخت نکنید')
  expect(moneyInWords({ onChain: true })).toContain('شبکه')
  expect(moneyInWords({})).toContain('درگاه')
})

describe('a transfer of less than the sum', () => {
  it('followed by one not final yet is told of the new one, never as if the first were the whole sum', () => {
    const next = moneyInWords({ onChain: true, seenShort: true })
    expect(next).toContain('واریز تازه‌ای')
    expect(next).toContain('فعلا چیز دیگری نفرستید')
    expect(next).toContain('آدرس دوباره همین‌جا نشان داده می‌شود')
    expect(next).not.toContain('دوباره پرداخت نکنید')
    expect(moneyInWords({ onChain: true, short: true, seenShort: true }), 'short still').toBe(moneyInWords({ onChain: true, short: true }))
  })

  it('is told what completes it while its page is open, in the shop’s own words', () => {
    const open = moneyInWords({ onChain: true, pageOpen: true, short: true })
    expect(open).toContain('کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید')
    expect(phpSource('Modules/Payments/Services/CoinTransfers')).toContain(open)
  })

  it('is told first, in one line, not to send the rest, and nothing that has one who sent the whole sum send it again', () => {
    expect(SHORT_FIRST).toContain('باقی مبلغ را جدا نفرستید')
    expect(SHORT_FIRST).toContain('یک‌جا')
    expect(SHORT_FIRST).not.toContain('دوباره')
    expect(SHORT_FIRST.length).toBeLessThan(90)
  })

  it('is sent to support once its time is over, asked for nothing more, in the shop’s own words', () => {
    const over = moneyInWords({ onChain: true, short: true })
    expect(over).toContain('پشتیبانی')
    expect(over).not.toContain('همان آدرس')
    expect(phpSource('Modules/Payments/Exceptions/PaymentConfirmingException')).toContain(over.slice(over.indexOf('به اندازه کل مبلغ نیست')))
  })
})

it('names a coin with its ticker', () => {
  expect(coinName('USDT')).toBe('تتر (USDT)')
  expect(coinName('TON')).toBe('گرام (GRAM)')
})

it('opens a web address and a TON wallet’s own link, and nothing else', () => {
  expect(['https://link.trustwallet.com/send', 'ton://transfer/UQ', 'javascript://x', 'http://x', null].map(walletLink)).toEqual(['web', 'device', null, null, null])
})
