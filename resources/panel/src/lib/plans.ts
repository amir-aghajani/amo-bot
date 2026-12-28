/*
 * A plan's kind («زمانی» or «پرداخت به ازای مصرف», PlanBilling) as the panels handle it: what a usage plan's form sends
 * of the fields only a plan by the term has, whether a plan's kind may still change, and which servers a usage plan may
 * be sold on — each the mirror of the server's own rule (PlanService).
 */
import type { PlanBilling, PlanOptionServer, PlanRequest, PlanRow } from '@/lib/api-types'

/** The kinds as the plan form's picker words them. */
export const PLAN_KINDS: Record<PlanBilling, string> = { term: 'زمانی', usage: 'پرداخت به ازای مصرف' }

/** A usage plan, or a service on one, where room is short (a list's badge). */
export const USAGE_SHORT = 'مصرفی'

/** Whether a plan's kind can no longer change: an order or a service points at it (PlanService::BILLING_FIXED). A new plan's always can. */
export function kindFixed(plan: Pick<PlanRow, 'counts'> | null): boolean {
  return plan !== null && (plan.counts.orders > 0 || plan.counts.subscriptions > 0)
}

/** Why a usage plan is no gift code's, prize's or reward's plan (MeteredGates::PRIZE_PLAN): said beside one still named. */
export const USAGE_PRIZE = 'پلن «پرداخت به ازای مصرف» هدیه یا جایزه داده نمی‌شود؛ یک پلن زمانی انتخاب کنید.'

/** Why a usage plan is not sold on a package server (PlanService::USAGE_NO_PACKAGES). */
const NO_PACKAGES = 'سرور پکیجی پلن «پرداخت به ازای مصرف» نمی‌فروشد.'

/** Why a usage plan is not sold on a server whose panel does not switch a client off and on (ServerSelector::USAGE_NO_SWITCH). */
const NO_SWITCH = 'پنل این سرور سرویس را آن‌طور که «پرداخت به ازای مصرف» نیاز دارد خاموش و روشن نمی‌کند؛ این پلن روی آن فروخته نمی‌شود.'

/**
 * Why a usage plan cannot be sold on the server — the save's own refusal, in its words: it sells packages, or its panel
 * does not switch a client off and on (a connector this install lacks says it does not); null where it can.
 */
export function usageRefusal(server: Pick<PlanOptionServer, 'sells_packages' | 'switches'>): string | null {
  if (server.sells_packages) return NO_PACKAGES
  return server.switches ? null : NO_SWITCH
}

/** The fields a plan by the term has and a usage plan has none of, as the request carries them. */
type KindFields = Pick<PlanRequest, 'duration_hours' | 'traffic_gb' | 'for_purchase' | 'for_renewal' | 'extras' | 'gb_price'>

/**
 * A plan's request as its kind sends it, with its kind (`billing`): by the term, as typed, without a price per GB; by
 * usage, none of what it does not have — no term, no traffic, never in renewals (always in purchases, then: a plan is
 * sold somewhere), no extras of its own —, whatever the draft holds of them, kept for a switch back.
 */
export function kindRequest<T extends KindFields>(billing: PlanBilling, request: T): T & { billing: PlanBilling } {
  if (billing === 'term') return { ...request, billing, gb_price: null }
  return { ...request, billing, duration_hours: '0', traffic_gb: '0', for_purchase: true, for_renewal: false, extras: null }
}
