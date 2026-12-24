import { describe, expect, it } from 'vitest'
import type { PaymentGift } from '@/lib/api-types'
import { commissionBack, giftOnRefund, giftsOnDelete, UNDELIVERED_REFUND } from '@/lib/refunds'
import { phpSource, phpText } from '@/test/php'

const gift = (changes: Partial<PaymentGift>): PaymentGift => ({ id: 1, kind: 'days', words: '۵ روز زمان اضافه', given: true, back: true, replaced: false, why: null, ...changes })

/** The bot's payment screen, whose refund question the panel's repeats. */
const SCREEN = 'Modules/Telegram/Admin/Sections/Sales/PaymentScreen'

describe('UNDELIVERED_REFUND', () => {
  it('is what the bot says of the refund of an order never delivered', () => {
    expect(UNDELIVERED_REFUND).toBe(phpText(SCREEN, 'UNDELIVERED_REFUND'))
  })
})

describe('commissionBack', () => {
  it('says what the bot says of the commission a refunded top-up takes back, with its amount', () => {
    const [, before, after] = /: '([^']+)' \. Fmt::plain\(Fmt::money\(\$commission\)\) \. '([^']+)'/.exec(phpSource(SCREEN)) ?? []
    expect(commissionBack('12500.00')).toBe(`${before}۱۲٬۵۰۰ تومان${after}`)
  })

  it('says nothing of a payment that takes none', () => {
    expect(commissionBack(null)).toBe('')
  })
})

describe('giftOnRefund', () => {
  it('says of each gift whether it is taken back, never comes, went with a replaced renewal, or stays and why', () => {
    expect(giftOnRefund(gift({}))).toBe('پس گرفته می‌شود')
    expect(giftOnRefund(gift({ given: false }))).toBe('دیگر داده نمی‌شود')
    expect(giftOnRefund(gift({ replaced: true }))).toBe('با جایگزین شدن تمدید برداشته شده')
    expect(giftOnRefund(gift({ kind: 'service', back: false, why: 'به مشتری دیگری منتقل شده و می‌ماند' }))).toBe('به مشتری دیگری منتقل شده و می‌ماند')
    // A free service deleted since: nothing of it is left to take back.
    expect(giftOnRefund(gift({ kind: 'service', why: 'دیگر نیست' }))).toBe('دیگر نیست')
  })
})

describe('giftsOnDelete', () => {
  const items = [
    gift({}),
    gift({ id: 2, kind: 'service', words: 'سرویس رایگان «تست»', back: false, why: 'می‌ماند' }),
    gift({ id: 3, kind: 'code', words: 'کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی', back: false, why: 'می‌ماند' }),
    gift({ id: 4, kind: 'wallet', words: '۲۰٬۰۰۰ تومان شارژ کیف پول', given: false, back: false, why: 'داده می‌شود' }),
    gift({ id: 5, kind: 'code', words: 'کد ۱۰٪ تخفیف برای خرید یا تمدید بعدی', given: false }),
  ]

  it('says what stays with the customer, and what a delete giving money back does with the ones still due', () => {
    const stays = 'سرویس رایگان «تست» و کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی که هدیه سفارش است با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند.'

    expect(giftsOnDelete({ wallet: '20000.00', items }, true)).toEqual([
      stays,
      '۲۰٬۰۰۰ تومان شارژ کیف پول که هدیه سفارش است هنوز داده نشده و داده می‌شود؛ از مبلغ برگشتی کم شده است.',
      'کد ۱۰٪ تخفیف برای خرید یا تمدید بعدی که هدیه سفارش است و هنوز داده نشده، دیگر داده نمی‌شود.',
    ])
    expect(giftsOnDelete({ wallet: '20000.00', items }, false)).toEqual([stays])
  })

  it('says nothing of gifts that go with the service, nor of none', () => {
    expect(giftsOnDelete({ wallet: '0.00', items: [gift({})] }, true)).toEqual([])
    expect(giftsOnDelete(null, true)).toEqual([])
  })
})
