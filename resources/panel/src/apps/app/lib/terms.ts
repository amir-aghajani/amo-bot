import type { StorePayLink } from '@/lib/api-types'

/**
 * What a payer in Telegram Stars reads above the button that opens the invoice — the invoice's own words
 * (StarsGateway::TERMS), a left-to-right mark before the command —: Telegram asks that a buyer agree to the shop's terms
 * before they pay. `/terms` is the bot's to answer, not a tap here.
 */
export const STARS_TERMS = 'پرداخت یعنی پذیرش شرایط فروشگاه؛ شرایط را در ربات با \u200e/terms ببینید.'

/** What paying on this link accepts, to say beside its button; null for any payment but one in Telegram Stars. */
export function payingAccepts(link: Pick<StorePayLink, 'currency'>): string | null {
  return link.currency === 'XTR' ? STARS_TERMS : null
}
