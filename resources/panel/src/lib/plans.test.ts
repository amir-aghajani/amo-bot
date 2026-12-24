import { describe, expect, it } from 'vitest'
import type { PlanRequest } from '@/lib/api-types'
import { kindFixed, kindRequest, USAGE_PRIZE, usageRefusal } from '@/lib/plans'
import { phpText } from '@/test/php'

/*
 * A plan's kind as the panels handle it (lib/plans): what a usage plan's form sends of the fields only a plan by the
 * term has, when its kind is fixed, and which servers it may be sold on — each the server's own rule, its refusals in
 * its own words.
 */

type Fields = Pick<PlanRequest, 'duration_hours' | 'traffic_gb' | 'for_purchase' | 'for_renewal' | 'extras' | 'gb_price'>

/** A draft as a plan by the term types it: thirty days, 50 GB, in renewals only, its own extras, a price per GB left over. */
const typed: Fields = {
  duration_hours: '720',
  traffic_gb: '50',
  for_purchase: false,
  for_renewal: true,
  extras: { traffic_price: '1000', traffic_min: '1', traffic_max: '100', time_min: '1', time_max: '30' },
  gb_price: '3000',
}

describe("a plan's request by its kind", () => {
  it('sends a plan by the term as typed, without a price per GB', () => {
    expect(kindRequest('term', typed)).toEqual({ ...typed, billing: 'term', gb_price: null })
  })

  it('sends a usage plan none of what it has not: no term, no traffic, no renewals, no extras of its own', () => {
    expect(kindRequest('usage', typed)).toEqual({ billing: 'usage', duration_hours: '0', traffic_gb: '0', for_purchase: true, for_renewal: false, extras: null, gb_price: '3000' })
  })

  it('leaves the rest of the request as it is', () => {
    expect(kindRequest('usage', { ...typed, name: 'مصرفی', price: '0' })).toMatchObject({ name: 'مصرفی', price: '0' })
  })
})

describe("a plan's kind", () => {
  const counts = (orders: number, subscriptions: number) => ({ counts: { active_subscriptions: 0, sales: 0, orders, subscriptions } })

  it('is fixed once an order or a service points at the plan', () => {
    expect(kindFixed(counts(1, 0))).toBe(true)
    expect(kindFixed(counts(0, 1))).toBe(true)
  })

  it('still changes on a plan nothing points at, and on a new one', () => {
    expect(kindFixed(counts(0, 0))).toBe(false)
    expect(kindFixed(null)).toBe(false)
  })
})

describe('the servers a usage plan is sold on', () => {
  it('are those whose panel switches a client off and on and sells no packages', () => {
    expect(usageRefusal({ switches: true, sells_packages: false })).toBeNull()
  })

  it('refuse the rest in the save’s own words', () => {
    expect(usageRefusal({ switches: true, sells_packages: true })).toBe(phpText('Modules/Catalog/Services/PlanService', 'USAGE_NO_PACKAGES'))
    expect(usageRefusal({ switches: false, sells_packages: true })).toBe(phpText('Modules/Catalog/Services/PlanService', 'USAGE_NO_PACKAGES'))
    expect(usageRefusal({ switches: false, sells_packages: false })).toBe(phpText('Modules/Catalog/Services/ServerSelector', 'USAGE_NO_SWITCH'))
  })
})

describe("a reward's plan", () => {
  it('is never a usage plan, said in the server’s own words', () => {
    expect(USAGE_PRIZE).toBe(phpText('Modules/Metering/MeteredGates', 'PRIZE_PLAN'))
  })
})
