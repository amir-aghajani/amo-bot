import type { PaymentCurrencyCode, StorePayment, StorePaymentMethod } from '@/lib/api-types'
import { formatForeign } from '@/lib/currencies'
import { toLatinDigits } from '@/lib/format'
import { timesAmount } from '@/lib/money'
import { CANONICAL_PRICE_STYLE, priceUnit, readPrice, showsFullToman, formatPrice as strictFormatPrice, priceNumber as strictPriceNumber, type PriceStyleData } from '@/lib/prices'

/*
 * «نمایش قیمت» in the mini app: what lib/prices leaves to the screens — a price shown without ever taking a screen down,
 * a balance as the bot words one, an amount about to move with its full Toman beside it, and an amount written as the
 * customer types it in the unit they are shown. The style is the shop's (lib/session); a sum paid to the digit (a card
 * transfer's, a gateway's and its fee) is never styled: CANONICAL_PRICE_STYLE. Prices stay Toman; a way to pay whose
 * gateway asks in another currency (NOWPayments' dollars) says what it asks there too (methodAsks(), currencyAmount()).
 */

/** What a price shows where its value is not an amount — no unit after it. */
export const NO_PRICE = '—'

/** An amount as the style shows it (lib/prices' formatPrice); «—» for a value that is not an amount, never a throw. */
export function formatPrice(toman: number | string, style: PriceStyleData): string {
  try {
    return strictFormatPrice(toman, style)
  } catch {
    return NO_PRICE
  }
}

/** The number alone, as the style shows it (lib/prices' priceNumber); «—» for a value that is not an amount, never a throw. */
export function priceNumber(toman: number | string, style: PriceStyleData): string {
  try {
    return strictPriceNumber(toman, style)
  } catch {
    return NO_PRICE
  }
}

/**
 * A debt's size as Messages::balance() words it: a balance below zero by the whole Toman full Toman shows
 * (Messages::isDebt()), its sign dropped from its digits — never negated as a float, so it rounds as PHP does —; null for
 * a balance that is no debt.
 */
export function debtOf(balance: string): string | null {
  const text = String(balance).trim()
  return priceNumber(text, CANONICAL_PRICE_STYLE).startsWith('-') ? text.slice(1) : null
}

/** A wallet's balance as the bot words it (Messages::balance), in the style: «۸۰ ت», below zero «۲۰ ت بدهی». */
export function priceBalance(balance: string, style: PriceStyleData): string {
  const debt = debtOf(balance)
  return debt === null ? formatPrice(balance, style) : `${formatPrice(debt, style)} بدهی`
}

/** A balance as a card sets it apart: the figure, then its unit and «بدهی» below zero — «۲۰٬۰۰۰» and «تومان بدهی». */
export function priceBalanceParts(balance: string, style: PriceStyleData): { figure: string; unit: string } {
  const debt = debtOf(balance)
  const figure = priceNumber(debt ?? balance, style)

  return { figure, unit: figure === NO_PRICE ? '' : [priceUnit(style), debt === null ? '' : 'بدهی'].filter((word) => word !== '').join(' ') }
}

/** An amount about to move, in the style and — unless the style shows full Toman — in full Toman beside it: «۸۸۰ ت (۸۸۰٬۰۰۰ تومان)». */
export function priceInFull(toman: number | string, style: PriceStyleData): string {
  const shown = formatPrice(toman, style)
  return showsFullToman(style) || shown === NO_PRICE ? shown : `${shown} (${formatPrice(toman, CANONICAL_PRICE_STYLE)})`
}

/** An amount as a customer types it in the style — the number shown, ungrouped, in Latin digits —: what readPrice reads back. */
export function priceDraft(toman: number | string, style: PriceStyleData): string {
  return toLatinDigits(strictPriceNumber(toman, style)).replace(/٬/g, '').replace('٫', '.')
}

/** An amount as a field's example writes it in the style: its figures ungrouped, «۷۵۰۰۰» (with three zeros dropped «۷۵»). */
export function priceExample(toman: number | string, style: PriceStyleData): string {
  return priceNumber(toman, style).replace(/٬/g, '')
}

/** What an amount field says of what reads as no amount, where the shop's style is its own: an example in that style. */
export function typedPriceHint(style: PriceStyleData): string {
  return `مبلغ را با عدد بنویسید؛ مثلا ${formatPrice(50_000, style)}.`
}

/** What a Rial style's field adds where what was typed is an amount but not a whole Toman (notWholeToman). */
export const NOT_WHOLE_TOMAN = 'رقم آخر مبلغ ریالی باید صفر باشد.'

/**
 * Whether a style that shows whole Rial (Rial, no zero dropped) refuses what was typed only for coming to a fraction of a
 * Toman («۱۲۳۴۵»): counted in Toman instead, it is an amount that is not a multiple of ten. A style whose figures are
 * Toman or more (Rial with zeros dropped) never says it: its customers never see a Rial figure.
 */
export function notWholeToman(typed: string, style: PriceStyleData): boolean {
  if (style.currency !== 'rial' || style.zeros !== 0 || readPrice(typed, style) !== null) return false
  const rial = readPrice(typed, { ...style, currency: 'toman' })
  return rial !== null && rial % 10 !== 0
}

/** The Toman's own code (`PaymentCurrencyCode`): a way to pay asked in it asks the Toman shown, nothing else. */
const TOMAN: PaymentCurrencyCode = 'IRT'

/** Each currency's name as the server writes it (Currency::title()): what a way to pay asks in, before an amount is known. */
export const CURRENCY_NAMES: Readonly<Record<PaymentCurrencyCode, string>> = {
  IRT: 'تومان',
  USD: 'دلار آمریکا',
  EUR: 'یورو',
  GBP: 'پوند',
  AED: 'درهم امارات',
  TRY: 'لیر ترکیه',
  USDT: 'تتر',
  USDC: 'یو اس دی کوین',
  BTC: 'بیت‌کوین',
  ETH: 'اتریوم',
  TRX: 'ترون',
  TON: 'گرام',
  LTC: 'لایت‌کوین',
  DOGE: 'دوج‌کوین',
  XTR: 'ستاره تلگرام',
}

/** The currencies that are money of a country: a way to pay asked in one is a gateway's page. */
const COUNTRY_MONEY: readonly PaymentCurrencyCode[] = ['IRT', 'USD', 'EUR', 'GBP', 'AED', 'TRY']

/**
 * What a way to pay asked in a coin, or in Telegram's Stars, says under its label: «پرداخت با تتر». It may have no
 * gateway's page at all — a transfer from the customer's own wallet, an invoice in Telegram — so none is spoken of. Null
 * for one asked in a country's money.
 */
export function coinWay(currency: PaymentCurrencyCode): string | null {
  return COUNTRY_MONEY.includes(currency) ? null : `پرداخت با ${CURRENCY_NAMES[currency]}`
}

/**
 * An amount of a currency other than Toman as a customer reads it beside Persian words: as the API writes it — Latin
 * digits, every decimal of its currency — with its unit after it, «5.00 USD», «0.00012000 BTC», «250 Stars». Read left
 * to right: a screen sets it apart in a <bdi>.
 */
export function currencyAmount(amount: string, currency: PaymentCurrencyCode): string {
  return formatForeign(amount, currency)
}

/**
 * What a payment's gateway was asked in another currency than Toman, as the payment keeps it — «3.00 USD»
 * (currencyAmount()) —; null for one asked in Toman. Shown beside its Toman, set apart left to right.
 */
export function paymentAsked(payment: Pick<StorePayment, 'currency' | 'currency_amount'>): string | null {
  return payment.currency === null || payment.currency_amount === null ? null : currencyAmount(payment.currency_amount, payment.currency)
}

/**
 * What a way to pay asks of its gateway in its own currency for the order on screen: nothing for one asked in Toman;
 * the order's price as written exactly in that currency (`priced` of its plan, renewal, extra, quote or order: what an
 * order of it is asked) when it has one, else what the way says it would ask for the amount it was listed for
 * (`currency_amount`: the Toman converted). `priced` undefined is not known (an amount typed under a discount:
 * typedPriced()): nothing, since the order may be written exactly in that currency and ask otherwise (a fixed dollar
 * price is no conversion); `{}` is known to be none (a top-up).
 */
export function methodAsks(method: Pick<StorePaymentMethod, 'currency' | 'currency_amount'>, priced: Readonly<Record<string, string>> | undefined): string | null {
  if (method.currency === TOMAN || priced === undefined) return null

  return priced[method.currency] ?? method.currency_amount
}

/**
 * What an amount typed of an extra comes to in the currencies its list writes it in (`offer_priced`, a unit's): each
 * unit's times the amount, at its decimals, while no discount takes anything off — the unit's as written then, which an
 * order of it asks times the amount —; `{}` for a unit with none (a list in Toman); not known (undefined) under a
 * discount, whose share an order takes off the whole amount's written price, rounded once — a unit's rounded up, times
 * the amount, would say more than it asks (0.03 × 7 for 0.19 at 10% off): `POST /discount-codes/check` says it —, nor
 * for devices (`prorated`): the shop prorates a typed count as a whole, so the Toman the screen works out — and a way's
 * conversion of it — may be a few Toman, a cent, off what is asked.
 */
export function typedPriced(unit: Readonly<Record<string, string>>, count: number, { discounted, prorated }: { discounted: boolean; prorated: boolean }): Record<string, string> | undefined {
  if (prorated) return undefined
  const codes = Object.keys(unit)
  if (codes.length === 0) return {}
  if (discounted) return undefined

  return Object.fromEntries(codes.map((code) => [code, timesAmount(unit[code] ?? '0', count)]))
}
