import type { InboundPackage } from '@/lib/api-types'
import { formatBytes, formatNumber } from '@/lib/format'

/*
 * A package a panel sells as it is («پکیج», InboundPackage: a reseller's plan, its terms the panel's) as the panels show
 * it, and the plan quota that pairs with it: a plan sold on it must have its traffic, its days × 24 hours and its devices
 * (ServerSelector::matches() on the PHP side), or the plan is refused as it is saved.
 */

/** A gigabyte in bytes (Traffic::GIGABYTE): what a plan's quota is typed in. */
const GIGABYTE = 1024 ** 3

/** Its traffic in words: «۳۰ گیگابایت», or «حجم نامحدود» for none. */
export function packageTraffic(terms: Pick<InboundPackage, 'total_bytes'>): string {
  return terms.total_bytes > 0 ? formatBytes(terms.total_bytes) : 'حجم نامحدود'
}

/** Its term in words: «۳۰ روز», or «زمان نامحدود» for one that never ends. */
export function packageDays(terms: Pick<InboundPackage, 'days'>): string {
  return terms.days > 0 ? `${formatNumber(terms.days)} روز` : 'زمان نامحدود'
}

/** Its devices in words: «۲ کاربر», or «کاربر نامحدود» for none kept. */
export function packageDevices(terms: Pick<InboundPackage, 'ip_limit'>): string {
  return terms.ip_limit > 0 ? `${formatNumber(terms.ip_limit)} کاربر` : 'کاربر نامحدود'
}

/** Its terms on one line: «۳۰ گیگابایت · ۳۰ روز · ۲ کاربر». */
export function packageTerms(terms: InboundPackage): string {
  return [packageTraffic(terms), packageDays(terms), packageDevices(terms)].join(' · ')
}

/**
 * The plan quota that pairs with the package, as the plan form types it: the traffic in gigabytes to two places (as
 * PlanService keeps a plan's), the term in whole days, the devices — 0 for each the package leaves unlimited.
 */
export function planQuotaOf(terms: InboundPackage): { traffic_gb: string; days: string; ip_limit: string } {
  return { traffic_gb: String(Math.round((terms.total_bytes / GIGABYTE) * 100) / 100), days: String(terms.days), ip_limit: String(terms.ip_limit) }
}
