import type { ComponentType } from 'react'
import {
  ArrowLeftRight,
  Ban,
  Bell,
  Briefcase,
  CalendarClock,
  CircleCheck,
  CirclePause,
  CircleX,
  Clock,
  Coins,
  Crown,
  Gift,
  Headset,
  MessageCircle,
  PartyPopper,
  RefreshCw,
  ShieldAlert,
  ShieldCheck,
  Snowflake,
  Trash2,
  UserPlus,
  Wifi,
} from 'lucide-react'
import type { StoreNotification } from '@/lib/api-types'

/*
 * A notice of the feed as the app draws it: an icon and a colour by its type, and where a tap leads — what it is about
 * (an order, a service, a ticket), else the place of the app its type belongs to. A type the app does not know yet is
 * drawn plainly and leads by its subject alone.
 */

export interface NoticeLook {
  icon: ComponentType<{ className?: string }>
  /** A CSS colour. */
  tint: string
}

const GOOD = 'var(--app-success)'
const BAD = 'var(--app-danger)'
const WAIT = 'var(--app-warning)'
const CALM = 'var(--app-accent)'

const LOOKS: Record<string, NoticeLook> = {
  payment_settled: { icon: CircleCheck, tint: GOOD },
  payment_credited: { icon: Coins, tint: GOOD },
  payment_refunded: { icon: Coins, tint: GOOD },
  cashback_earned: { icon: Coins, tint: GOOD },
  wallet_received: { icon: Coins, tint: GOOD },
  payment_rejected: { icon: CircleX, tint: BAD },
  order_cancelled: { icon: CircleX, tint: BAD },
  renewal_failed: { icon: CircleX, tint: BAD },
  topup_refunded: { icon: ArrowLeftRight, tint: WAIT },
  wallet_sent: { icon: ArrowLeftRight, tint: CALM },
  payment_reminder: { icon: Clock, tint: WAIT },
  // A payment its gateway took money on after its order closed: it reached the shop, support is checking it.
  payment_held: { icon: Clock, tint: WAIT },
  auto_renew_short: { icon: Clock, tint: WAIT },
  expiry_reminder: { icon: CalendarClock, tint: WAIT },
  traffic_reminder: { icon: CalendarClock, tint: WAIT },
  // «پرداخت به ازای مصرف»: the wallet covering little more of a metered service, the service off, on again, deleted.
  usage_low: { icon: Coins, tint: WAIT },
  // Off for the wallet, or for a while by itself: the notice's words say which, its type does not.
  usage_off: { icon: CirclePause, tint: WAIT },
  usage_on: { icon: Wifi, tint: GOOD },
  usage_deleted: { icon: Trash2, tint: BAD },
  auto_renewed: { icon: RefreshCw, tint: GOOD },
  // Frozen with its server, nothing of it lost; then running again.
  service_frozen: { icon: Snowflake, tint: CALM },
  service_unfrozen: { icon: Wifi, tint: GOOD },
  service_disabled: { icon: Ban, tint: BAD },
  service_deleted: { icon: Trash2, tint: BAD },
  service_enabled: { icon: Wifi, tint: GOOD },
  service_moved: { icon: Wifi, tint: CALM },
  service_transferred: { icon: ArrowLeftRight, tint: CALM },
  service_received: { icon: Wifi, tint: GOOD },
  service_granted: { icon: Gift, tint: GOOD },
  referral_joined: { icon: UserPlus, tint: GOOD },
  referral_commission: { icon: Coins, tint: GOOD },
  referral_commission_back: { icon: ArrowLeftRight, tint: WAIT },
  referral_start_gift: { icon: Gift, tint: GOOD },
  referral_reward: { icon: Gift, tint: GOOD },
  way_in_added: { icon: ShieldCheck, tint: CALM },
  way_in_removed: { icon: ShieldCheck, tint: CALM },
  password_changed: { icon: ShieldCheck, tint: CALM },
  two_factor_enabled: { icon: ShieldCheck, tint: CALM },
  two_factor_disabled: { icon: ShieldCheck, tint: WAIT },
  account_merged: { icon: ShieldCheck, tint: CALM },
  second_step_locked: { icon: ShieldAlert, tint: BAD },
  email_codes_failed: { icon: ShieldAlert, tint: BAD },
  ticket_answered: { icon: MessageCircle, tint: CALM },
  ticket_closed: { icon: MessageCircle, tint: 'var(--app-hint)' },
  support_message: { icon: Headset, tint: CALM },
  loyalty_tier_up: { icon: Crown, tint: '#e6a100' },
  purchase_gifts: { icon: Gift, tint: GOOD },
  lottery_won: { icon: PartyPopper, tint: '#ff2d55' },
  // The wheel's wallet credit or free service, given after a spin the shop stopped half-way through.
  wheel_won: { icon: Gift, tint: GOOD },
  // A prize of the wheel or the draw that was being checked, found not to be on the service.
  prize_not_added: { icon: Gift, tint: WAIT },
}

/** The icon and colour of a notice's type. */
export function noticeLook(type: string): NoticeLook {
  return LOOKS[type] ?? (type.startsWith('agency_') ? { icon: Briefcase, tint: '#5856d6' } : { icon: Bell, tint: CALM })
}

/** Where the notices without a subject lead, by their type. */
const PLACES: Record<string, string> = {
  wallet_sent: '/wallet',
  wallet_received: '/wallet',
  service_deleted: '/services',
  usage_deleted: '/services',
  service_transferred: '/services',
  referral_joined: '/club/referral',
  referral_commission: '/club/referral',
  referral_commission_back: '/club/referral',
  referral_start_gift: '/wallet',
  referral_reward: '/club/referral',
  way_in_added: '/account',
  way_in_removed: '/account',
  password_changed: '/account/security',
  two_factor_enabled: '/account/security',
  two_factor_disabled: '/account/security',
  account_merged: '/account',
  second_step_locked: '/account/security',
  email_codes_failed: '/account/security',
  loyalty_tier_up: '/club',
  lottery_won: '/club/lottery',
  wheel_won: '/club/wheel',
  // The wheel's or the draw's: the type does not say which.
  prize_not_added: '/club',
}

/** Where a tap on the notice leads: what it is about, else its type's place; null for nowhere. */
export function noticeLink(notice: StoreNotification): string | null {
  const subject = notice.subject
  if (subject !== null) {
    if (subject.type === 'order') return `/orders/${subject.id}`
    if (subject.type === 'subscription') return `/services/${subject.id}`
    if (subject.type === 'ticket') return `/support/${subject.id}`
  }

  return PLACES[notice.type] ?? null
}

/** A notice's words split for its row: the first line as its heading, the rest under it. */
export function noticeLines(text: string): { head: string; rest: string } {
  const trimmed = text.trim()
  const end = trimmed.indexOf('\n')

  return end === -1 ? { head: trimmed, rest: '' } : { head: trimmed.slice(0, end).trim(), rest: trimmed.slice(end + 1).trim() }
}
