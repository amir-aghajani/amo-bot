import type { PaymentGift, PaymentGifts } from '@/lib/api-types'
import { formatMoney, listed } from '@/lib/format'

/**
 * What the refund of an order paid and never delivered takes back, whatever it was for: nothing. The bot's same sentence
 * (PaymentScreen::UNDELIVERED_REFUND).
 */
export const UNDELIVERED_REFUND = 'این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود؛ بعد از بازپرداخت هم دیگر تحویل داده نمی‌شود.'

/**
 * What a top-up's refund takes back from the customer's referrer (`commission_back`), a sentence after the refund's own;
 * '' for a payment that takes none. The bot's same sentence (PaymentScreen::commissionBack()).
 */
export function commissionBack(commission: string | null): string {
  if (commission === null) return ''
  return ` پورسانتی که این شارژ برای معرف مشتری آورد (${formatMoney(commission)}) هم از کیف پول معرف کم می‌شود؛ اگر معرف آن را خرج کرده باشد، بازپرداخت انجام نمی‌شود.`
}

/**
 * What a payment's refund does with a gift its order came with, in words: why it stays with the customer — or that it is
 * gone already, a free service deleted since —, that it never comes, that it went off the service when a newer renewal
 * replaced its own, or that it is taken back.
 */
export function giftOnRefund({ given, replaced, why }: Pick<PaymentGift, 'given' | 'replaced' | 'why'>): string {
  if (why !== null) return why
  if (!given) return 'دیگر داده نمی‌شود'
  return replaced ? 'با جایگزین شدن تمدید برداشته شده' : 'پس گرفته می‌شود'
}

/**
 * What becomes of the counted orders' gifts that do not go with a deleted service, a line each — the bot's words
 * (SubscriptionRefund): a free service and a code stay with the customer; and once the delete gives money back
 * (`refunding`), wallet credit still to be given is given all the same, and anything else not given yet never is.
 */
export function giftsOnDelete(gifts: PaymentGifts | null, refunding: boolean): string[] {
  const words = (which: (gift: PaymentGift) => boolean) => listed((gifts?.items ?? []).filter(which).map((gift) => gift.words))
  const stays = words((gift) => gift.given && !gift.back)
  const coming = refunding ? words((gift) => !gift.given && !gift.back) : ''
  const never = refunding ? words((gift) => !gift.given && gift.back) : ''
  return [
    stays && `${stays} که هدیه سفارش است با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند.`,
    coming && `${coming} که هدیه سفارش است هنوز داده نشده و داده می‌شود؛ از مبلغ برگشتی کم شده است.`,
    never && `${never} که هدیه سفارش است و هنوز داده نشده، دیگر داده نمی‌شود.`,
  ].filter((line) => line !== '')
}
