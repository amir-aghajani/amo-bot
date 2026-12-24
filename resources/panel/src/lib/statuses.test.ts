import { describe, expect, it } from 'vitest'
import { STAGES } from '@/components/imports/words'
import type { AgentBot, Delivery } from '@/lib/api-types'
import {
  AGENCY_REQUEST_STATUS,
  agentBotStatus,
  BROADCAST_STATUS,
  CORE_STATE,
  DEPOSIT_STATUS,
  DISCOUNT_STATE,
  DISCOUNT_TYPE,
  EMAILED,
  GIFT_CODE_KIND,
  GIFT_CODE_STATUS,
  GIFT_KIND,
  GIFT_MODE,
  GRANT_STATUS,
  IMPORT_PHASE,
  isDelivered,
  MANUAL_PAYMENT,
  MIGRATION_MODE,
  MIGRATION_STATUS,
  NOT_DELIVERED,
  NOT_RENEWED_FREE,
  ORDER_GIFT_STATUS,
  ORDER_PRICING,
  ORDER_STATUS,
  ORDER_TYPE,
  OWN_ORDER_TYPE,
  PAYMENT_STATUS,
  PLAN_BADGE,
  PRIZE_STATE,
  REFUND_BASIS,
  REFUND_REASON,
  RENEWAL_METHOD,
  REVIEW_STATUS,
  SELLING_SUSPENSION,
  sentUnsure,
  serverStatus,
  SUBSCRIPTION_STATUS,
  TEST_STATE,
  TICKET_CHANNEL,
  TICKET_STATUS,
  TO_WALLET,
  toWallet,
  TRAFFIC_TYPE,
  USER_STATUS,
  WHEEL_PRIZE_KIND,
  type Status,
} from '@/lib/statuses'
import { METER_STATE } from '@/lib/subscriptions'
import { fixture, phpSource } from '@/test/php'

/**
 * A server's and an agent's bot's state in a word (lib/statuses), in the order the reasons outrank each other; what came
 * of a message the bot wrote someone of its own accord; what an order was for — the customer's own orders, a discount's
 * and a cashback rule's, in the same words — and how a renewal adds its package. The words the server's enums have too
 * are held to them.
 */

/** Every enum's words as the server has them, which its own test holds the file to (tests/Unit/EnumLabelsTest.php). */
const contract = fixture('labels') as Record<string, Record<string, string | null>>

/** The panels' copy of each, by the name the server's file gives it. */
const panels: Record<string, Record<string, Status | string | null>> = {
  ORDER_STATUS,
  ORDER_TYPE,
  ORDER_PRICING,
  MANUAL_PAYMENT,
  PAYMENT_STATUS,
  DEPOSIT_STATUS,
  SUBSCRIPTION_STATUS,
  TEST_STATE,
  RENEWAL_METHOD,
  REFUND_BASIS,
  REFUND_REASON,
  GRANT_STATUS,
  MIGRATION_STATUS,
  MIGRATION_MODE,
  BROADCAST_STATUS,
  TICKET_STATUS,
  TICKET_CHANNEL,
  REVIEW_STATUS,
  GIFT_CODE_STATUS,
  GIFT_CODE_KIND,
  DISCOUNT_STATE,
  DISCOUNT_TYPE,
  GIFT_KIND,
  GIFT_MODE,
  ORDER_GIFT_STATUS,
  WHEEL_PRIZE_KIND,
  PRIZE_STATE,
  AGENCY_REQUEST_STATUS,
  TRAFFIC_TYPE,
  SELLING_SUSPENSION,
  USER_STATUS,
  IMPORT_PHASE,
  IMPORT_STAGE: Object.fromEntries(STAGES.map(({ stage, label }) => [stage, label])),
  CORE_STATE,
  METER_STATE,
  PLAN_BADGE,
}

describe('the words the server has too', () => {
  it('are of the same enums', () => {
    expect(new Set(Object.keys(panels))).toEqual(new Set(Object.keys(contract)))
  })

  it.each(Object.keys(contract))('are the same in %s', (name) => {
    const words = Object.entries(panels[name] ?? {}).map(([value, word]) => [value, word !== null && typeof word === 'object' ? word.label : word])
    expect(Object.fromEntries(words)).toEqual(contract[name])
  })
})

describe('an order', () => {
  it('is for a plan, then what is bought for a service — its extra traffic, time and devices too —, a top-up, an agent’s traffic, a month’s usage', () => {
    expect(Object.values(ORDER_TYPE)).toEqual(['خرید', 'تمدید', 'حجم اضافه', 'زمان اضافه', 'کاربر اضافه', 'شارژ کیف پول', 'خرید حجم نمایندگی', 'پرداخت به ازای مصرف'])
  })

  it('a customer places for themselves is what a discount or a cashback rule is for, worded as any order', () => {
    expect(OWN_ORDER_TYPE).toEqual({ purchase: 'خرید', renewal: 'تمدید', extra_traffic: 'حجم اضافه', extra_time: 'زمان اضافه', extra_devices: 'کاربر اضافه' })
  })
})

describe('a server', () => {
  const server = { is_active: true, last_error: null, last_checked_at: '2026-10-06T09:00:00Z' }

  it('switched off is that, whatever its panel did', () => {
    expect(serverStatus({ ...server, is_active: false, last_error: 'refused' })).toEqual({ label: 'غیرفعال', tone: 'neutral' })
  })

  it('whose panel failed its last contact is in error', () => {
    expect(serverStatus({ ...server, last_error: 'پنل پاسخ نداد.' })).toEqual({ label: 'خطا در اتصال', tone: 'danger' })
  })

  it('is connected once checked, and unchecked before', () => {
    expect(serverStatus(server)).toEqual({ label: 'متصل', tone: 'success' })
    expect(serverStatus({ ...server, last_checked_at: null })).toEqual({ label: 'بررسی نشده', tone: 'warning' })
  })
})

describe('an agent’s bot', () => {
  const bot: AgentBot = { id: 2, username: 'agent_shop_bot', title: 'Agent', status: 'active', connected: true, problem: null, traffic_balance: 0, connected_at: '2026-10-01T09:00:00Z' }

  it('is off once the agency ended, whatever else holds', () => {
    expect(agentBotStatus({ ...bot, status: 'disabled', connected: false, problem: 'x' })).toEqual({ label: 'غیرفعال', tone: 'neutral' })
  })

  it('waits for its token, then for its problem to be fixed, then runs', () => {
    expect(agentBotStatus({ ...bot, connected: false })).toEqual({ label: 'وصل نشده', tone: 'warning' })
    expect(agentBotStatus({ ...bot, problem: 'تلگرام توکن را نپذیرفت.' })).toEqual({ label: 'مشکل دارد', tone: 'warning' })
    expect(agentBotStatus(bot)).toEqual({ label: 'فعال', tone: 'success' })
  })
})

describe('a notice the bot sent a customer', () => {
  const deliveries: Delivery[] = ['told', 'emailed', 'turned_away', 'unreachable', 'unsure', 'refused', 'no_telegram']

  it('counts Telegram and email as delivered, and says which', () => {
    expect(deliveries.filter(isDelivered)).toEqual(['told', 'emailed'])
    expect(`یادآوری ${EMAILED}`).toBe('یادآوری با ایمیل فرستاده شد')
  })

  it('that failed explains why, naming whom, for each channel', () => {
    expect(NOT_DELIVERED.unreachable('مشتری', true)).toBe('تلگرام در دسترس نبود')
    expect(NOT_DELIVERED.unreachable('مشتری', false)).toBe('سرور ایمیل در دسترس نبود')
    expect(NOT_DELIVERED.turned_away('نماینده', true)).toBe('نماینده ربات را مسدود کرده یا حسابش دیگر نیست')
    expect(NOT_DELIVERED.no_telegram('مشتری', false)).toMatch(/^این مشتری تلگرام ندارد، و ایمیلی هم برایش نرفت/)
  })

  it('that Telegram never answered is worded as the bot’s management words it', () => {
    const words = phpSource('Modules/Telegram/Admin/Ui/Words')
    const sentence = /function unsure\(string \$what, string \$whom\): string\s*\{\s*return "([^"]+)";/.exec(words)?.[1]
    expect(sentUnsure('یادآوری', 'مشتری')).toBe(sentence?.replace('{$what}', 'یادآوری').replace('{$whom}', 'مشتری'))
  })
})

describe('a payment that went to the wallet', () => {
  it('says so — or, at 0, that a free renewal was not delivered and no money moved', () => {
    expect(toWallet({ amount: '50000.00' })).toBe(TO_WALLET)
    expect(toWallet({ amount: '0.00' })).toBe(NOT_RENEWED_FREE)
    expect(toWallet({ amount: '0' })).toBe(NOT_RENEWED_FREE)
  })
})
