import { describe, expect, it } from 'vitest'
import type { HeldTransfer, PaymentRow } from '@/lib/api-types'
import { cancellingHeld, hasGateway, heldFirst, moneyInNote, namedApart, settlingHeld, tellerOf, unpaidSaid } from '@/lib/online-payments'
import { phpSource, phpText } from '@/test/php'

const row = (facts: Partial<PaymentRow> = {}) =>
  ({ status: 'pending', coin: null, money_teller: 'درگاه', money_in: false, money_short: false, held_transfers: [], named_transactions: [], ...facts }) as PaymentRow
const coin = {} as PaymentRow['coin']
const GATEWAY = row()
const CHAIN = row({ money_teller: 'شبکه', coin })
const STARS = row({ money_teller: 'تلگرام' })

/** The bot's payment screen, whose words the panel's dialog repeats. */
const SCREEN = 'Modules/Telegram/Admin/Sections/Sales/PaymentScreen'

describe('who says what came of an online payment', () => {
  it('is the server’s word: its gateway, its network, or Telegram, of which only the first has a page of its own', () => {
    const place = phpSource('Modules/Payments/Enums/MoneyPlace')
    for (const payment of [GATEWAY, CHAIN, STARS]) {
      expect(tellerOf(payment)).toBe(payment.money_teller)
      expect(place).toContain(`=> '${tellerOf(payment)}'`)
    }
    expect([GATEWAY, CHAIN, STARS].map(hasGateway)).toEqual([true, false, false])
    // One that is not online is asked nothing: a gateway stands for the word.
    expect(tellerOf(row({ money_teller: null }))).toBe('درگاه')
  })
})

describe('money in on a payment', () => {
  it('is said not to be final, or less than the sum, or nothing at all', () => {
    expect(moneyInNote(GATEWAY)).toBeNull()
    expect(moneyInNote(row({ money_in: true }))).toBe('پول رسیده و هنوز نهایی نشده است')
    expect(moneyInNote({ ...CHAIN, money_in: true, money_short: true })).toBe('واریزی کمتر از مبلغ پرداخت رسیده است')
  })

  it('is said in the bot’s words', () => {
    for (const money_short of [false, true]) expect(phpSource(SCREEN)).toContain(moneyInNote({ money_in: true, money_short }))
  })
})

describe('an ask of a payment not paid', () => {
  it('of a transfer of less than the sum never says to wait for it: what completes it, and what comes else', () => {
    const { tone, words, description } = unpaidSaid({ ...CHAIN, money_in: true, money_short: true }, 'waiting')
    expect(tone).toBe('warning')
    expect(words).toBe('کل مبلغ را نگرفته است')
    expect(description).toContain('کمتر است و واریزها جمع نمی‌شوند')
    expect(description).toContain('برای بررسی شما نگه داشته می‌شود')
    expect(`${words} ${description}`).not.toContain('نهایی')
    expect(phpSource(SCREEN), 'the bot’s words').toContain(description?.replace(/\.$/, ''))
  })

  it('of money not final yet says to ask again, and never that the payment is unpaid', () => {
    for (const payment of [GATEWAY, CHAIN, STARS]) {
      const { words, description } = unpaidSaid({ ...payment, money_in: true }, 'waiting')
      expect(words).toContain('هنوز نهایی نیست')
      expect(words).toContain(tellerOf(payment))
      expect(description).toContain('دوباره استعلام بگیرید')
    }
  })

  it('with nothing in says so by who was asked: a payment in Stars has no gateway', () => {
    expect(unpaidSaid(GATEWAY, 'waiting').words).toBe('هنوز در درگاه پرداخت نشده است')
    expect(unpaidSaid(CHAIN, 'waiting').words).toBe('هنوز در شبکه پیدا نشده است')
    expect(unpaidSaid(STARS, 'waiting').words).toBe('هنوز در تلگرام پرداخت نشده است')
    expect(unpaidSaid(GATEWAY, 'closed').words).toBe('در درگاه پرداخت نشد و مهلت صفحه پرداخت تمام شده است')
    expect(unpaidSaid(CHAIN, 'closed').words).toBe('در شبکه پیدا نشد و مهلت آن تمام شده است')
    expect(unpaidSaid(STARS, 'closed').words).toBe('در تلگرام پرداخت نشد و مهلت آن تمام شده است')
  })
})

describe('the transactions named on a payment', () => {
  const transfer = (transaction: string): HeldTransfer => ({ transaction, amount: '4.5', currency: 'TON', at: '2026-12-30T10:00:00+00:00', held_first: null })

  it('are listed but for the transfers it is held for, which the dialog shows, and not once it is paid: its reference counts then', () => {
    const named = { named_transactions: ['aa', 'bb'] }
    expect(namedApart(row(named))).toEqual(['aa', 'bb'])
    expect(namedApart(row({ ...named, status: 'cancelled', held_transfers: [transfer('bb')] }))).toEqual(['aa'])
    for (const status of ['paid', 'refunded'] as const) expect(namedApart(row({ ...named, status }))).toEqual([])
  })
})

describe('a payment held for support', () => {
  it('settled after its order closed is said in the bot’s words: a customer’s due only for money that is here, and theirs', () => {
    const words = settlingHeld({ money_place: 'پنل درگاه' })
    expect(words).toBe(phpText(SCREEN, 'SETTLING_HELD').replace('%s', 'پنل درگاه'))
    expect(words).toContain('فقط اگر پول آن پیش شماست و مال همین مشتری است')
  })

  it('has its customer’s due given before it is cancelled, in the bot’s words, looked at where its money is', () => {
    for (const place of ['پنل درگاه', 'شبکه']) {
      const words = cancellingHeld({ held: true, money_place: place })
      expect(words).toBe(phpText(SCREEN, 'CANCELLING_HELD').replace('%s', place))
      expect(words).toContain('فقط اگر پول آن پیش شماست و مال همین مشتری است، پیش از لغو حقش را دستی بدهید')
    }
  })

  it('is alone in that: any other is cancelled with nothing said of a due', () => {
    expect(cancellingHeld({ held: false, money_place: 'پنل درگاه' })).toBeNull()
    expect(cancellingHeld({ held: false, money_place: null })).toBeNull()
  })

  it('for a transfer another payment was held for first says to give it once, in the report’s words', () => {
    const words = heldFirst(12)
    const report = phpSource('Modules/Telegram/Reports/ShopReports')
    for (const part of words.split(/\S*#12\S*/)) expect(report).toContain(part.trim())
    expect(words).toContain('فقط یک بار بدهید')
  })
})
