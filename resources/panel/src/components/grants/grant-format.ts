import { formatBytes, formatNumber } from '@/lib/format'

/** How far a grant got: the services it gave to, passed by and failed on — and how many of them were on another server by then. */
interface GrantProgress {
  total: number
  granted: number
  skipped: number
  failed: number
  moved: number
}

/** What a grant gives each service, worded as the bot words it: "۳ روز و ۱۰ گیگابایت". */
export function giftLabel(grant: { days: number; traffic_bytes: number }): string {
  return [grant.days > 0 ? `${formatNumber(grant.days)} روز` : null, grant.traffic_bytes > 0 ? formatBytes(grant.traffic_bytes) : null].filter(Boolean).join(' و ')
}

/** The services a grant has been through so far. */
export function reached(grant: GrantProgress): number {
  return Math.min(grant.granted + grant.skipped + grant.failed, grant.total)
}

/**
 * A running grant's progress in words: "۵ از ۱۲ سرویس فعال بررسی شد · به ۳ سرویس اضافه شد · ۲ سرویس شامل نشد". `total`
 * is every active service it goes through; whether one takes it is decided by its panel when its turn comes.
 */
export function progress(grant: GrantProgress): string {
  const parts = [`${formatNumber(reached(grant))} از ${formatNumber(grant.total)} سرویس فعال بررسی شد`, `به ${formatNumber(grant.granted)} سرویس اضافه شد`]
  return [...parts, ...missed(grant)].join(' · ')
}

/** How a finished grant went: "به ۱۲ سرویس اضافه شد · ۳ سرویس شامل نشد · ۱ ناموفق". */
export function outcome(grant: GrantProgress): string {
  return [grant.granted > 0 ? `به ${formatNumber(grant.granted)} سرویس اضافه شد` : 'به سرویسی اضافه نشد', ...missed(grant)].join(' · ')
}

/** The services passed by, those it failed on, and how many of all had moved, in words — nothing for a count of none. */
function missed(grant: GrantProgress): string[] {
  const parts: string[] = []
  if (grant.skipped > 0) parts.push(`${formatNumber(grant.skipped)} سرویس شامل نشد`)
  if (grant.failed > 0) parts.push(`${formatNumber(grant.failed)} ناموفق`)
  if (grant.moved > 0) parts.push(`از این‌ها ${formatNumber(grant.moved)} سرویس به سرور دیگری منتقل شده بود`)
  return parts
}
