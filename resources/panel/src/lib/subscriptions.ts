/*
 * A service the wallet pays as it is used («پرداخت به ازای مصرف», its row's `meter`) as the panels word it: whether it
 * runs now — on, switched off for the customer's wallet, off for the agent's traffic used up (the shop's, not the
 * customer's), off a moment more after a top-up the next run switches it on for, or switched off by support (which no
 * top-up switches on) — and what of that its panel has not taken yet. Its status stays «فعال» while it is off for the
 * wallet: the meter says so.
 */
import type { SubscriptionMeter, SubscriptionRow, UsageChargeRow } from '@/lib/api-types'
import { SUBSCRIPTION_STATUS, type Status } from '@/lib/statuses'

/**
 * A metered service's state as support reads it: the server's (SubscriptionDirectory::meter(), the mini app's),
 * with its `paused` told apart by why — the agent's traffic used up (`pool_out`), or a top-up the next run switches it
 * on for.
 */
export type MeterState = SubscriptionMeter['state'] | 'pool_out'

export const METER_STATE: Record<MeterState, Status> = {
  running: { label: 'روشن', tone: 'success' },
  off_for_balance: { label: 'خاموش به‌خاطر موجودی', tone: 'warning' },
  pool_out: { label: 'خاموش به‌خاطر حجم نمایندگی', tone: 'warning' },
  paused: { label: 'موقتا خاموش', tone: 'info' },
  disabled: { label: 'غیرفعال', tone: 'neutral' },
  frozen: { label: 'متوقف‌شده', tone: 'info' },
}

/** A service's meter state; null for a service by the term, and for one deleted — nothing runs. */
export function meterState({ status, meter }: Pick<SubscriptionRow, 'status' | 'meter'>): MeterState | null {
  if (meter === null || status === 'deleted') return null
  return meter.state === 'paused' && meter.pool_out ? 'pool_out' : meter.state
}

/** A service's state as its badge: its status, or its meter's state in its place — its status stays «فعال» while it is off for the wallet. */
export function serviceState(subscription: Pick<SubscriptionRow, 'status' | 'meter'>): Status {
  const metered = meterState(subscription)
  return metered === null ? SUBSCRIPTION_STATUS[subscription.status] : METER_STATE[metered]
}

/**
 * What its panel has not taken yet of the meter's switch, said under the state: switched off for the wallet or the
 * agent's traffic while its client still runs there (its panel did not answer; every run tries again), or on again while
 * it is still off there (tried again by itself, ever more slowly). Null when the panel is where the state says — for one paused
 * after a top-up, about to be switched on, and for support's switch, which is not the meter's.
 */
export function meterPending(state: MeterState, { panel_off }: Pick<SubscriptionMeter, 'panel_off'>): string | null {
  if ((state === 'off_for_balance' || state === 'pool_out') && !panel_off) return 'هنوز روی پنل خاموش نشده است؛ در اجرای بعدی دوباره امتحان می‌شود.'
  if (state === 'running' && panel_off) return 'هنوز روی پنل روشن نشده است؛ خودکار دوباره امتحان می‌شود.'
  return null
}

/**
 * What «فعال کردن دوباره» leaves of a metered service that is off all the same — support's switch gone, the wallet (or the
 * agent's traffic) what it waits for —, said after its name in place of «دوباره فعال شد»; null for any other.
 */
export function enabledStillOff(subscription: Pick<SubscriptionRow, 'status' | 'meter'>): string | null {
  switch (meterState(subscription)) {
    case 'off_for_balance':
      return 'دیگر غیرفعال نیست، ولی به‌خاطر موجودی خاموش است؛ با شارژ کیف پول مشتری خودکار روشن می‌شود'
    case 'pool_out':
      return 'دیگر غیرفعال نیست، ولی به‌خاطر حجم نمایندگی خاموش است؛ با خرید حجم نمایندگی خودکار روشن می‌شود'
    case 'paused':
      return 'دیگر غیرفعال نیست و در اجرای بعدی خودکار روشن می‌شود'
    default:
      return null
  }
}

/**
 * Whether a charge drew from the agent's traffic alone (an agent's shop: `bytes` and `amount` 0, `pool_bytes` above it):
 * no charge to the customer — said as «برداشت از حجم نمایندگی», never as Toman.
 */
export function poolCharge({ bytes, pool_bytes }: Pick<UsageChargeRow, 'bytes' | 'pool_bytes'>): boolean {
  return bytes === 0 && pool_bytes > 0
}

/**
 * Why a month's usage order (the charges of a customer's metered services, gathered) is not refunded, in the server's
 * words (MeteredGates::USAGE_REFUND): its payment's dialog says it where the refund would be.
 */
export const USAGE_REFUND = 'این سفارش هزینه مصرف سرویس‌های «پرداخت به ازای مصرف» است که از کیف پول برداشته شده؛ بازپرداخت نمی‌شود. برای برگرداندن مبلغی، آن را دستی به کیف پول مشتری اضافه کنید.'
