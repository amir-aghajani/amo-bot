import type { SubscriptionRow } from '@/lib/api-types'

/*
 * A row as the API hands it, for the tests that need a whole one — with `overrides` merged last.
 */

/** A term's whole days as the API says them beside its hours: rounded up — 0 only for none. */
const daysOf = (hours: number): number => Math.ceil(hours / 24)

/**
 * A service as the subscriptions screen lists it: active on server 1 «آلمان», its 30-day term running (`duration_hours`,
 * its days beside them as the API says them), what an active one may do allowed — by the term: no meter.
 */
export function subscriptionRow(overrides: Partial<SubscriptionRow> = {}): SubscriptionRow {
  const hours = overrides.duration_hours ?? 30 * 24
  return {
    id: 1,
    status: 'active',
    frozen: null,
    name: 'amir_1',
    link: 'https://sub.example.com/s/Zx81',
    configs: null,
    credentials: null,
    delivery: 'subscription',
    is_test: false,
    claimed_at: null,
    user: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    plan: { id: 3, name: 'طلایی' },
    server: { id: 1, name: 'آلمان' },
    traffic: { limit: 30 * 1024 ** 3, used: 5 * 1024 ** 3 },
    ip_limit: 2,
    duration_days: daysOf(hours),
    duration_hours: hours,
    auto_renew: false,
    next_period: null,
    next_devices: null,
    starts_at: '2026-09-20T10:00:00Z',
    expires_at: '2026-10-20T10:00:00Z',
    expiring_soon: false,
    last_synced_at: '2026-10-06T09:00:00Z',
    disabled_at: null,
    ended_at: null,
    removes_at: null,
    created_at: '2026-09-19T10:00:00Z',
    meter: null,
    move_cut_short: false,
    actions: { sync: true, disable: true, enable: false, move: true, transfer: true, delete: true, extend: true },
    ...overrides,
  }
}
