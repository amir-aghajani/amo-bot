import { Hourglass } from 'lucide-react'
import type { StoreOrder } from '@/lib/api-types'
import { formatDate } from '@/lib/format'
import { addDays, shopClock } from '@/lib/jalali'

/** How far ahead a deadline is shown: a day, as the bot's invoice shows it. */
const DAY_MS = 86_400_000

/**
 * «مهلت پرداخت: تا ساعت ۱۴:۳۰» — when an unpaid order is dropped by itself (`pay_until`), on the shop's clock: «فردا»
 * before the hour when it falls on the next calendar day there, its date when later (under a day away across a night
 * the clocks go forward), as the bot words it. Null for none, or one more than a day away or already past (the shop's
 * housekeeping drops it a few minutes later at most).
 */
function deadlineWords(until: string | null | undefined, now: number = Date.now()): string | null {
  if (until === null || until === undefined) return null
  const at = new Date(until).getTime()
  if (Number.isNaN(at) || at <= now || at - now >= DAY_MS) return null
  const hour = `ساعت ${formatDate(at, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })}`
  const day = shopClock(new Date(at)).day
  const today = shopClock(new Date(now)).day
  if (day === today) return `مهلت پرداخت: تا ${hour}`
  return day === addDays(today, 1) ? `مهلت پرداخت: تا فردا ${hour}` : `مهلت پرداخت: تا ${formatDate(at, { dateStyle: 'long' })}، ${hour}`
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
