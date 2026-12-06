import { openAddress } from '@/apps/app/telegram/webapp'
import type { OrderType, StoreOrder } from '@/lib/api-types'

/* An order in the customer's words: its number, what it was for, and where its kind is bought again. */

/**
 * An order's number as the bot, the shop's notices and its panels write it: «#52», in the digits support finds the
 * order by (a name, not an amount: no thousands separator).
 */
export function orderNumber(id: number): string {
  return `#${id}`
}

/** What each kind of order is, as a line under the payment's title. */
const ORDER_KINDS: Record<OrderType, string> = {
  purchase: 'خرید سرویس',
  renewal: 'تمدید سرویس',
  wallet_topup: 'شارژ کیف پول',
  traffic: 'حجم نمایندگی',
  extra_traffic: 'حجم اضافه',
  extra_time: 'زمان اضافه',
  extra_devices: 'کاربر اضافه',
}

/** What an order is about: its package's words, else its kind's. */
export function orderSubject(order: StoreOrder): string {
  return order.package_name ?? ORDER_KINDS[order.type]
}

/** Each extra's tab on the service's «خرید اضافه» (its `kind`). */
const EXTRA_KINDS = { extra_traffic: 'traffic', extra_time: 'time', extra_devices: 'devices' } as const

/**
 * Where the customer orders the same again — a new attempt, which finds this very order while its price stands (and,
 * for a card, the same card) —: the plan's checkout on its location, the builder, the service's renewal or the extra's
 * own tab, the top-up; with the order's discount code (parts/checkout/discount-code's useCarriedCode()), which the
 * checkout checks again, as the bot keeps it on «پرداخت دوباره». Null for a kind the app does not sell.
 */
export function orderAgain(order: StoreOrder): { to: string; state?: { serverId?: number; code?: string } } | null {
  // A code deleted since (no id) is none: it would only be refused, at the cost of a try.
  const code = order.discount_code === null || order.discount_code.id === null ? {} : { code: order.discount_code.code }
  switch (order.type) {
    case 'purchase':
      if (order.plan === null) return { to: '/buy/custom', state: code }
      return { to: `/buy/plans/${order.plan.id}`, state: { ...code, ...(order.server === null ? {} : { serverId: order.server.id }) } }
    case 'renewal':
      return order.subscription === null ? null : { to: `/services/${order.subscription.id}/renew`, state: code }
    case 'extra_traffic':
    case 'extra_time':
    case 'extra_devices':
      return order.subscription === null ? null : { to: `/services/${order.subscription.id}/extras?kind=${EXTRA_KINDS[order.type]}`, state: code }
    case 'wallet_topup':
      return { to: '/wallet/top-up' }
    case 'traffic':
      return null
  }
}

/**
 * Open support's contact as the shop gave it — a Telegram chat inside Telegram, a web page in its browser, a phone's
 * dialler —, as every address the shop gives is opened (telegram/webapp's openAddress).
 */
export const openContact = openAddress
