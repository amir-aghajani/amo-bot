import { Hourglass } from 'lucide-react'
import type { StoreOrder } from '@/lib/api-types'
import { formatDate, shownTimeZone } from '@/lib/format'

/** How far ahead a deadline is shown: a day, as the bot's invoice shows it. */
const DAY_MS = 86_400_000

/** The calendar day of a moment on the shop's clock, as a count of days — two days a night apart differ by one. */
function shopDay(moment: number): number {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone: shownTimeZone().zone, year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(moment)
  const part = (type: Intl.DateTimeFormatPartTypes): number => Number(parts.find((each) => each.type === type)?.value)
  return Date.UTC(part('year'), part('month') - 1, part('day')) / DAY_MS
}

/**
 * «مهلت پرداخت: تا ساعت ۱۴:۳۰» — when an unpaid order is dropped by itself (`pay_until`), on the shop's clock: «فردا»
 * before the hour when it falls on the next calendar day there, its date when later (under a day away across a night
 * the clocks go forward), as the bot words it. Null for none, or one more than a day away or already past (the shop's
 * housekeeping drops it a few minutes later at most).
 */
export function deadlineWords(until: string | null | undefined, now: number = Date.now()): string | null {
  if (until === null || until === undefined) return null
  const at = new Date(until).getTime()
  if (Number.isNaN(at) || at <= now || at - now >= DAY_MS) return null
  const hour = `ساعت ${formatDate(at, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })}`
  const days = shopDay(at) - shopDay(now)
  if (days <= 0) return `مهلت پرداخت: تا ${hour}`
  return days === 1 ? `مهلت پرداخت: تا فردا ${hour}` : `مهلت پرداخت: تا ${formatDate(at, { dateStyle: 'long' })}، ${hour}`
}

/** An unpaid order's deadline above its payment, while it is within a day — the bot's «⏳ مهلت پرداخت» line. */
export function PayDeadline({ order }: { order: StoreOrder }) {
  const words = deadlineWords(order.pay_until)
  if (words === null) return null

  return (
    <p role="status" className="flex items-center justify-center gap-2 text-footnote font-medium" style={{ color: 'color-mix(in srgb, var(--app-warning) 80%, var(--app-text))' }}>
      <Hourglass aria-hidden className="size-4 shrink-0" />
      {words}
    </p>
  )
}
