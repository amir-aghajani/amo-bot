import { describe, expect, it } from 'vitest'
import type { SubscriptionMeter, SubscriptionRow } from '@/lib/api-types'
import { SUBSCRIPTION_STATUS } from '@/lib/statuses'
import { enabledStillOff, METER_STATE, meterPending, meterState, poolCharge, serviceState, USAGE_REFUND } from '@/lib/subscriptions'
import { phpText } from '@/test/php'

/*
 * A metered service's state as the panels word it (lib/subscriptions): the server's judgement, nothing for a service by
 * the term or one deleted, and what its panel has not taken yet of the wallet's switch.
 */

const meter = (changes: Partial<SubscriptionMeter> = {}): SubscriptionMeter => ({
  state: 'running',
  pool_out: false,
  used_bytes: 0,
  unbilled_bytes: 0,
  spent: '0.00',
  gb_price: '5000.00',
  off_at: null,
  panel_off: false,
  charged_at: null,
  ...changes,
})

const row = (status: SubscriptionRow['status'], metered: SubscriptionMeter | null): Pick<SubscriptionRow, 'status' | 'meter'> => ({ status, meter: metered })

describe("a metered service's state", () => {
  it('is the server’s, its status still active while it is off for the wallet', () => {
    expect(meterState(row('active', meter()))).toBe('running')
    expect(meterState(row('active', meter({ state: 'off_for_balance', off_at: '2026-12-12T12:00:00+00:00' })))).toBe('off_for_balance')
    expect(meterState(row('disabled', meter({ state: 'disabled' })))).toBe('disabled')
    expect(meterState(row('frozen', meter({ state: 'frozen' })))).toBe('frozen')
  })

  it("tells a pause for the agent's traffic apart from one a top-up's next run ends", () => {
    expect(meterState(row('active', meter({ state: 'paused', pool_out: true, off_at: '2026-12-12T12:00:00+00:00' })))).toBe('pool_out')
    expect(meterState(row('active', meter({ state: 'paused', off_at: '2026-12-12T12:00:00+00:00' })))).toBe('paused')
  })

  it('is none for a service by the term, nor for one deleted', () => {
    expect(meterState(row('active', null))).toBeNull()
    expect(meterState(row('deleted', meter()))).toBeNull()
  })
})

describe("a service's badge", () => {
  it('is its status, or its meter’s state in its place', () => {
    expect(serviceState(row('active', null)).label).toBe('فعال')
    expect(serviceState(row('active', meter()))).toBe(METER_STATE.running)
    expect(serviceState(row('active', meter({ state: 'off_for_balance' })))).toBe(METER_STATE.off_for_balance)
    expect(serviceState(row('deleted', meter())).label).toBe('حذف‌شده')
  })
})

describe("a metered service's state in words", () => {
  it('says support’s off «غیرفعال», as every service’s', () => {
    expect(METER_STATE.disabled.label).toBe(SUBSCRIPTION_STATUS.disabled.label)
  })

  it("names the agent's traffic, which support alone sees, as why it is off", () => {
    expect(METER_STATE.pool_out.label).toBe('خاموش به‌خاطر حجم نمایندگی')
  })
})

describe('what its panel has not taken yet', () => {
  it('is said while the panel lags the wallet’s switch, either way', () => {
    expect(meterPending('off_for_balance', { panel_off: false })).toContain('خاموش نشده')
    expect(meterPending('pool_out', { panel_off: false })).toContain('خاموش نشده')
    expect(meterPending('running', { panel_off: true })).toContain('روشن نشده')
  })

  it('is nothing once the panel is where the state says, nor for support’s switch', () => {
    expect(meterPending('off_for_balance', { panel_off: true })).toBeNull()
    expect(meterPending('running', { panel_off: false })).toBeNull()
    expect(meterPending('paused', { panel_off: false })).toBeNull()
    expect(meterPending('disabled', { panel_off: false })).toBeNull()
  })
})

describe('a metered service enabled again', () => {
  const off = { off_at: '2026-12-12T12:00:00+00:00', panel_off: true }

  it('is said to stay off for what it still waits for', () => {
    expect(enabledStillOff(row('active', meter({ state: 'off_for_balance', ...off })))).toContain('با شارژ کیف پول مشتری')
    expect(enabledStillOff(row('active', meter({ state: 'paused', pool_out: true, ...off })))).toContain('با خرید حجم نمایندگی')
    expect(enabledStillOff(row('active', meter({ state: 'paused', ...off })))).toContain('خودکار روشن می‌شود')
  })

  it('is only enabled once it runs, as any service', () => {
    expect(enabledStillOff(row('active', meter()))).toBeNull()
    expect(enabledStillOff(row('active', null))).toBeNull()
  })
})

describe("a charge of the agent's traffic alone", () => {
  it('is told apart from a charge to the wallet, with or without the traffic it drew', () => {
    expect(poolCharge({ bytes: 0, pool_bytes: 1024 })).toBe(true)
    expect(poolCharge({ bytes: 1024, pool_bytes: 2048 })).toBe(false)
    expect(poolCharge({ bytes: 1024, pool_bytes: 0 })).toBe(false)
  })
})

describe("a month's usage order", () => {
  it('is not refunded, said in the server’s own words', () => {
    expect(USAGE_REFUND).toBe(phpText('Modules/Metering/MeteredGates', 'USAGE_REFUND'))
  })
})
