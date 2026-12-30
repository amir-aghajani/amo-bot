import type { PaymentRow } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'

/*
 * What the payments dialog says of an online payment by where its money is: at a gateway, on a blockchain (`coin`), or in
 * Telegram (Stars) — who is asked and answers, money that is in and not settled, and what support looks up of a payment
 * held for them. The bot's payment card says the same (PaymentScreen): change both.
 */

/** Who says of a payment what came of it, when that is a gateway (MoneyPlace::teller()). */
const GATEWAY = 'درگاه'

/** Who says what came of the payment, after «در», «از» or «به»: the server's word (`money_teller`). */
export function tellerOf({ money_teller: teller }: Pick<PaymentRow, 'money_teller'>): string {
  return teller ?? GATEWAY
}

/** Whether that is a gateway, with a page of its own: neither a blockchain nor Telegram. */
export function hasGateway(payment: Pick<PaymentRow, 'money_teller'>): boolean {
  return tellerOf(payment) === GATEWAY
}

/**
 * Beside the status of a payment with money in that is not settled yet (`money_in`): that it is not final, or —
 * `money_short` — less than the sum; null for none.
 */
export function moneyInNote({ money_in: moneyIn, money_short: short }: Pick<PaymentRow, 'money_in' | 'money_short'>): string | null {
  if (!moneyIn) return null

  return short ? 'واریزی کمتر از مبلغ پرداخت رسیده است' : 'پول رسیده و هنوز نهایی نشده است'
}

/** What an ask of a payment that is not paid came to, for a toast: its words go after the payment's number. */
interface AskSaid {
  tone: 'info' | 'warning'
  words: string
  description?: string
}

/**
 * What an ask of a payment that is not paid came to: still waiting — with nothing in, or with money in that is not settled
 * yet (`money_in`), never said to be unpaid; less than the sum (`money_short`) never said to be waited for, which completes
 * nothing —, or its page closed.
 */
export function unpaidSaid(payment: Pick<PaymentRow, 'coin' | 'money_teller' | 'money_in' | 'money_short'>, state: 'waiting' | 'closed'): AskSaid {
  const teller = tellerOf(payment)
  const onChain = payment.coin !== null
  if (state === 'closed') {
    return { tone: 'warning', words: `در ${teller} ${onChain ? 'پیدا' : 'پرداخت'} نشد و مهلت ${hasGateway(payment) ? 'صفحه پرداخت' : 'آن'} تمام شده است` }
  }
  if (payment.money_in && payment.money_short) {
    return {
      tone: 'warning',
      words: 'کل مبلغ را نگرفته است',
      description:
        'واریزی برای این پرداخت رسیده که از مبلغ آن کمتر است و واریزها جمع نمی‌شوند؛ اگر مشتری تا پایان مهلت کل مبلغ را یک‌جا بفرستد خودکار تایید می‌شود، وگرنه پرداخت برای بررسی شما نگه داشته می‌شود.',
    }
  }
  if (payment.money_in) {
    return {
      tone: 'info',
      words: `${onChain ? `در ${teller} پیدا شد` : `به ${teller} رسیده است`} ولی هنوز نهایی نیست`,
      description: 'تا نهایی شدن آن صبر کنید و چند دقیقه بعد دوباره استعلام بگیرید.',
    }
  }

  return { tone: 'info', words: `هنوز در ${teller} ${onChain ? 'پیدا' : 'پرداخت'} نشده است` }
}

/**
 * The transactions named on a payment (`named_transactions`) that the dialog does not show anyway, as the transfers it is
 * held for. None once it is paid: its reference is the one that counts then.
 */
export function namedApart({ status, named_transactions: named, held_transfers: held }: Pick<PaymentRow, 'status' | 'named_transactions' | 'held_transfers'>): string[] {
  if (status === 'paid' || status === 'refunded') return []

  return named.filter((transaction) => !held.some((transfer) => transfer.transaction === transaction))
}

/** Where staff look an online payment up, after «در»: the server's word (`money_place`). */
const placeOf = ({ money_place: place }: Pick<PaymentRow, 'money_place'>): string => place ?? 'پنل درگاه'

/**
 * Said before what «لغو پرداخت» does, of a payment held for support: its customer's due is given first. Null for one not
 * held.
 */
export function cancellingHeld(payment: Pick<PaymentRow, 'held' | 'money_place'>): string | null {
  if (!payment.held) return null

  return `این پرداخت برای بررسی شما نگه داشته شده است: آن را در ${placeOf(payment)} بررسی کنید و فقط اگر پول آن پیش شماست و مال همین مشتری است، پیش از لغو حقش را دستی بدهید (کیف پول یا سفارش دستی).`
}

/**
 * What support's word that they settled a payment held after its order closed does, asked first. A customer's due is
 * theirs to give only for money that came, stayed and is that customer's.
 */
export function settlingHeld(payment: Pick<PaymentRow, 'money_place'>): string {
  return `سفارش این پرداخت پیش‌تر بسته شده است؛ با این کار چیزی لغو یا جابه‌جا نمی‌شود و پیامی برای مشتری نمی‌رود: فقط نام شما و توضیحتان روی پرداخت ثبت می‌شود و از فهرست «نگه داشته شده» بیرون می‌رود. پیش از آن، پرداخت را در ${placeOf(payment)} بررسی کنید؛ فقط اگر پول آن پیش شماست و مال همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی).`
}

/**
 * Beside a transfer another payment (`id`, of any shop with the same wallet) was held for first (`held_first`): the
 * report's words (ShopReports::HELD_FIRST).
 */
export function heldFirst(id: number): string {
  return `همین واریز پیش‌تر پرداخت ${idLabel(id)} را هم نگه داشته است (اگر آن را در این فروشگاه نمی‌بینید، در فروشگاه دیگری با همین کیف پول است)؛ حق این واریز را فقط یک بار بدهید.`
}
