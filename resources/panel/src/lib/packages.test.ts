import { describe, expect, it } from 'vitest'
import type { InboundPackage } from '@/lib/api-types'
import { packageDays, packageDevices, packageTerms, packageTraffic, planQuotaOf } from '@/lib/packages'

/*
 * A panel's package as the panels show it, and the plan quota that pairs with it (lib/packages): the plan form fills its
 * quota from the package picked, and PlanService refuses a plan whose quota is not the package's — its traffic rounded to
 * two places of a gigabyte, then compared in bytes.
 */

const GIGABYTE = 1024 ** 3

const pack = (terms: Partial<InboundPackage> = {}): InboundPackage => ({ title: 'یک ماهه ۳۰ گیگ', total_bytes: 30 * GIGABYTE, days: 30, ip_limit: 2, price: '150000', ...terms })

/** A plan's typed gigabytes in bytes as PlanService reads them: rounded to two places, then Traffic::bytesOfGb(). */
const bytesOfPlan = (typed: string): number => Math.round((Math.round(Number(typed) * 100) / 100) * GIGABYTE)

describe("a package's terms in words", () => {
  it('are its traffic, its days and its devices', () => {
    expect(packageTerms(pack())).toBe('۳۰ گیگابایت · ۳۰ روز · ۲ کاربر')
    expect(packageTraffic(pack({ total_bytes: 1.5 * GIGABYTE }))).toBe('۱٫۵ گیگابایت')
  })

  it('say unlimited for each the package leaves open, never a zero', () => {
    expect(packageTraffic(pack({ total_bytes: 0 }))).toBe('حجم نامحدود')
    expect(packageDays(pack({ days: 0 }))).toBe('زمان نامحدود')
    expect(packageDevices(pack({ ip_limit: 0 }))).toBe('کاربر نامحدود')
  })
})

describe('the plan quota a package pairs with', () => {
  it('is its traffic in gigabytes, its whole days and its devices', () => {
    expect(planQuotaOf(pack())).toEqual({ traffic_gb: '30', days: '30', ip_limit: '2' })
    expect(planQuotaOf(pack({ total_bytes: 0, days: 0, ip_limit: 0 }))).toEqual({ traffic_gb: '0', days: '0', ip_limit: '0' })
  })

  it('says a size in gigabytes and quarters of one as the plan keeps it, back to the same bytes', () => {
    for (const bytes of [30 * GIGABYTE, 1.5 * GIGABYTE, 0.25 * GIGABYTE, 1000 * GIGABYTE, 0]) {
      const quota = planQuotaOf(pack({ total_bytes: bytes }))
      expect(bytesOfPlan(quota.traffic_gb)).toBe(bytes)
    }
  })

  it('says a size no two places of a gigabyte make to two places, as the plan that pairs with it keeps it', () => {
    // 500 MB is 0.48828125 GB: a plan of 0.49 GB pairs with it (ServerSelector::matches() compares at a plan's precision).
    expect(planQuotaOf(pack({ total_bytes: 500 * 1024 ** 2 })).traffic_gb).toBe('0.49')
  })
})
