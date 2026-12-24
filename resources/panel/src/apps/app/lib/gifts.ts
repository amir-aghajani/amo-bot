import { formatPrice } from '@/apps/app/lib/prices'
import type { GiftKind, OrderGiftStatus, StoreGift, StoreGiftOffer, StoreOrder, StoreOrderGift, StoreSubscription } from '@/lib/api-types'
import { formatDays, formatDeadline, formatDevices, formatGb, formatNumber, listed } from '@/lib/format'
import type { PriceStyleData } from '@/lib/prices'
import { GIFT_KIND, ORDER_GIFT_STATUS } from '@/lib/statuses'

/*
 * «هدیه همراه خرید» in the mini app: the gifts an order made now would bring (a plan's `gifts`, a code's quote's, a
 * renewal's preview's), at the location picked and with what the customer picked of a choice — what is shown of them,
 * what the order is sent with (`gift_picks`), and the words of its bill —; and what became of those an order was
 * promised. An offer goes by the name its owner gave it, as a sale does; a gift's own words are the shop's (`words`).
 */

export const GIFTS = 'هدیه همراه خرید'
export const RENEWAL_GIFTS = 'هدیه همراه تمدید'
export const LUCKY_BOX = 'جعبه شانس'

/** What the customer picked of the offers that let them choose: the gift's id by its offer's. */
export type GiftPicks = Readonly<Record<number, number>>

/** The offers as the location gives them: each with the gifts it gives alone, without those it gives none of. */
export function giftsAt(offers: readonly StoreGiftOffer[], locationId: number): StoreGiftOffer[] {
  return offers.map((offer) => ({ ...offer, gifts: offer.gifts.filter((gift) => gift.location_ids === null || gift.location_ids.includes(locationId)) })).filter((offer) => offer.gifts.length > 0)
}

/** Whether the offer asks the customer to pick: a choice with more than one gift left to pick from. */
export function asksPick(offer: StoreGiftOffer): boolean {
  return offer.mode === 'choice' && offer.gifts.length > 1
}

/**
 * The gift of a choice the order gets: the one the customer picked while it is still offered, else the one the shop
 * marks, else the first it has here.
 */
export function pickedGift(offer: StoreGiftOffer, picks: GiftPicks): StoreGift | undefined {
  return offer.gifts.find((gift) => gift.id === picks[offer.offer_id]) ?? offer.gifts.find((gift) => gift.picked) ?? offer.gifts[0]
}

/** What an order bought again picks: the gift each of its choices was, picked while it is still offered. */
export function picksAgain(order: StoreOrder): GiftPicks {
  return Object.fromEntries(order.gifts.flatMap(({ pick }) => (pick === null ? [] : [[pick.offer_id, pick.gift_id]])))
}

/** What the order is sent with (`gift_picks`): the gift shown picked of every choice, the untouched ones too. */
export function giftPicks(offers: readonly StoreGiftOffer[], picks: GiftPicks): number[] {
  return offers.flatMap((offer) => (offer.mode === 'choice' ? (pickedGift(offer, picks)?.id ?? []) : []))
}

/** The gifts surely the order's: every one of an `all` offer, the picked one of a choice — none of a lucky box. */
function certain(offer: StoreGiftOffer, picks: GiftPicks): StoreGift[] {
  if (offer.mode === 'choice') return [pickedGift(offer, picks)].filter((gift) => gift !== undefined)
  return offer.mode === 'all' ? offer.gifts : []
}

/** How many gifts the offers come to: a choice and a lucky box one each. */
function giftCount(offers: readonly StoreGiftOffer[]): number {
  return offers.reduce((sum, offer) => sum + (offer.mode === 'all' ? offer.gifts.length : 1), 0)
}

/** Offers in a chip: «هدیه همراه خرید», «۳ هدیه همراه خرید»; null for none. */
export function giftsChip(offers: readonly StoreGiftOffer[], what = GIFTS): string | null {
  const count = giftCount(offers)
  if (count === 0) return null
  return count === 1 ? what : `${formatNumber(count)} ${what}`
}

/** What a lucky box may be: «یکی از این‌ها به قید قرعه: الف، ب یا ج» — or the one gift it holds. */
export function boxWords(words: readonly string[]): string {
  return words.length < 2 ? (words[0] ?? '') : `یکی از این‌ها به قید قرعه: ${listed(words, 'یا')}`
}

/** The gifts as the bill names them before it is paid: an offer's name, and what of it the order surely gets (or its box). */
export function giftLines(offers: readonly StoreGiftOffer[], picks: GiftPicks): { offer: string; words: string[] }[] {
  return offers.map((offer) => ({ offer: offer.name, words: offer.mode === 'random' ? [LUCKY_BOX] : certain(offer, picks).map((gift) => gift.words) }))
}

/** More of a gift than its words say: how long its code lasts; undefined for none. */
export function giftDetail(gift: StoreGift): string | undefined {
  return gift.kind !== 'code' || gift.code_days === null ? undefined : `${formatDays(gift.code_days)} مهلت دارد`
}

/** Said quietly of an offer: that it is a first purchase's alone, until when a renewal is early enough for it, and its end. */
export function offerNote(offer: StoreGiftOffer): string | null {
  // An early renewal's own last moment, when it comes first, is the end that matters.
  const early = offer.renew_by !== null && (offer.ends_at === null || moment(offer.renew_by) <= moment(offer.ends_at))
  const parts = [
    offer.first_purchase ? 'فقط برای خرید اول' : null,
    offer.renew_by !== null && early ? `اگر تا ${formatDeadline(offer.renew_by)} تمدید کنید` : null,
    offer.ends_at !== null && !early ? `تا ${formatDeadline(offer.ends_at)}` : null,
  ].filter((part) => part !== null)

  return parts.length === 0 ? null : parts.join(' · ')
}

/** The kinds a service's own terms take: what «بعد از تمدید» already counts. */
const ON_TERMS: ReadonlySet<GiftKind> = new Set<GiftKind>(['days', 'traffic', 'devices'])

/** What of the gifts «بعد از تمدید» already counts, in words; null for none. */
export function countedWords(offers: readonly StoreGiftOffer[], picks: GiftPicks): string | null {
  const words = offers
    .flatMap((offer) => certain(offer, picks))
    .filter((gift) => ON_TERMS.has(gift.kind))
    .map((gift) => gift.words)

  if (words.length === 0) return null
  return `${words.length === 1 ? 'این هدیه' : 'این هدیه‌ها'} در مشخصات بالا حساب شده است: ${listed(words)}.`
}

/**
 * What renewing the service early brings (its `early_renewal`), for its page: the offers by name, their gifts and the
 * last moment for them all; null for nothing.
 */
export function earlyGifts(early: StoreSubscription['early_renewal']): { title: string; text: string } | null {
  if (early === null) return null
  const words = early.gifts.map((offer) => {
    if (offer.mode === 'random') return LUCKY_BOX
    return listed(
      offer.gifts.map((gift) => gift.words),
      offer.mode === 'choice' ? 'یا' : 'و',
    )
  })

  const these = giftCount(early.gifts) === 1 ? 'این هدیه را هم می‌گیرید' : 'این هدیه‌ها را هم می‌گیرید'

  return { title: listed(early.gifts.map((offer) => offer.name)), text: `اگر تا ${formatDeadline(early.until)} تمدید کنید، ${these}: ${listed(words)}.` }
}

const moment = (iso: string): number => new Date(iso).getTime()

/** An order as this version reads it: a checkout this tab kept from before gifts has none, nor a gift its pick or its code's use. */
export function withGifts(order: StoreOrder): StoreOrder {
  const kept: Omit<StoreOrder, 'gifts' | 'gift_of'> & Partial<Pick<StoreOrder, 'gifts' | 'gift_of'>> = order
  const gifts = (kept.gifts ?? []).map((gift) => ({ ...gift, pick: gift.pick ?? null, code_used: gift.code_used ?? false }))

  return { ...order, gifts, gift_of: kept.gift_of ?? null }
}

/** An order's gifts by the offer each came of, in the order's own order. */
export function giftsByOffer(gifts: readonly StoreOrderGift[]): { offer: string; gifts: StoreOrderGift[] }[] {
  const offers = new Map<string, StoreOrderGift[]>()
  for (const gift of gifts) offers.set(gift.offer_name, [...(offers.get(gift.offer_name) ?? []), gift])

  return [...offers].map(([offer, its]) => ({ offer, gifts: its }))
}

/** What a code a gift gives takes off: «۲۰٪ تا سقف ۵۰٬۰۰۰ تومان», «۱۰٬۰۰۰ تومان». */
function codeOff(gift: StoreOrderGift, style: PriceStyleData): string {
  if (!gift.percent) return formatPrice(gift.amount ?? '', style)
  const off = `${formatNumber(gift.amount ?? 0)}٪`
  return gift.max_amount === null ? off : `${off} تا سقف ${formatPrice(gift.max_amount, style)}`
}

/** What a gift comes to, short: «۵ روز», «۱۰ گیگابایت», «۲۰٬۰۰۰ تومان», a free service's plan, what a code takes off. */
function giftFigure(gift: StoreOrderGift, style: PriceStyleData): string {
  switch (gift.kind) {
    case 'days':
      return formatDays(Number(gift.amount))
    case 'traffic':
      return formatGb(gift.traffic_gb ?? 0)
    case 'devices':
      return formatDevices(Number(gift.amount))
    case 'wallet':
      return formatPrice(gift.amount ?? '', style)
    case 'service':
      return gift.plan_name ?? ''
    case 'code':
      return codeOff(gift, style)
    case null:
      return `یکی از ${formatNumber(gift.options.length)} هدیه`
  }
}

/** Where a gift not given stands, in a word or two. */
const STANDS: Record<Exclude<OrderGiftStatus, 'given'>, string> = { promised: 'با تحویل سفارش', due: 'به‌زودی', void: ORDER_GIFT_STATUS.void.label, taken_back: ORDER_GIFT_STATUS.taken_back.label }

/**
 * A gift's facts on the order's invoice: what it is and what it came to — a code as itself, with its end or that it was
 * used —, or where one not given stands.
 */
export function giftFacts(gift: StoreOrderGift, style: PriceStyleData): { label: string; value: string; ltr?: boolean; tone?: 'hint' }[] {
  const label = gift.kind === null ? LUCKY_BOX : GIFT_KIND[gift.kind]
  if (gift.status !== 'given') return [{ label, value: `${giftFigure(gift, style)} (${STANDS[gift.status]})`, tone: 'hint' }]
  if (gift.code === null) return [{ label, value: giftFigure(gift, style) }]
  if (gift.code_used)
    return [
      { label, value: gift.code, ltr: true },
      { label: 'وضعیت کد', value: 'استفاده‌شده', tone: 'hint' },
    ]

  return [{ label, value: gift.code, ltr: true }, ...(gift.code_ends_at === null ? [] : [{ label: 'مهلت کد', value: `تا ${formatDeadline(gift.code_ends_at)}` }])]
}

/** A free service on its way. */
const MAKING = 'در حال آماده شدن؛ وقتی آماده شد خبر می‌دهیم'

/** What became of a gift, in a line under its words; null for one given whose words say it all. */
export function giftNote(gift: StoreOrderGift): string | null {
  switch (gift.status) {
    case 'promised':
      return gift.kind === null ? 'هنگام تحویل سفارش قرعه‌کشی می‌شود' : 'با تحویل سفارش به شما می‌رسد'
    case 'due':
      return gift.kind === 'service' ? MAKING : 'به‌زودی می‌رسد'
    case 'void':
      return gift.reason ?? ORDER_GIFT_STATUS.void.label
    case 'taken_back':
      return 'با برگشت مبلغ سفارش پس گرفته شد'
    case 'given':
      return givenNote(gift)
  }
}

/** What a gift given says of itself: where it went, or whom its code is for and until when — or that it was used. */
function givenNote(gift: StoreOrderGift): string | null {
  const lasts = gift.code_ends_at === null ? null : `تا ${formatDeadline(gift.code_ends_at)} مهلت دارد`
  switch (gift.kind) {
    case 'days':
    case 'traffic':
    case 'devices':
      return 'به همین سرویس اضافه شد'
    case 'wallet':
      return 'به کیف پول شما اضافه شد'
    case 'service':
      return gift.subscription === null ? MAKING : 'آماده است؛ برای دیدنش بزنید'
    case 'code':
      if (gift.code === null) return 'این کد دیگر کار نمی‌کند'
      if (gift.code_used) return 'این کد استفاده شده است'
      return gift.for_friend ? ['برای دوستتان بفرستید', lasts].filter((part) => part !== null).join('؛ ') : lasts
    case null:
      return null
  }
}

/** Whether the gift is a code still to be used: to copy, or to send to a friend. */
export function opensCode(gift: StoreOrderGift): gift is StoreOrderGift & { code: string } {
  return gift.status === 'given' && gift.code !== null && !gift.code_used
}

/** Whether there is something to do with the gift: its code (opensCode()), a free service to open. */
export function opensGift(gift: StoreOrderGift): boolean {
  return opensCode(gift) || (gift.status === 'given' && gift.subscription !== null)
}

/** What a friend's code is sent to them with, beside the bot's address. */
export function friendWords(gift: StoreOrderGift, shop: string, style: PriceStyleData): string {
  const lasts = gift.code_ends_at === null ? '' : ` (تا ${formatDeadline(gift.code_ends_at)})`
  return `یک کد تخفیف ${codeOff(gift, style)} برای اولین خریدت از ${shop}${lasts}:\n${gift.code ?? ''}`
}
