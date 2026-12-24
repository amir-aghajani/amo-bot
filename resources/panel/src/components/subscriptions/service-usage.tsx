import { Dash } from '@/components/list-view'
import { ProgressBar } from '@/components/progress-bar'
import type { SubscriptionMeter, SubscriptionRow } from '@/lib/api-types'
import { formatBytes, formatDate, formatDeadline, formatDuration, formatMoney, timeLeft, UNLIMITED } from '@/lib/format'
import type { Tone } from '@/lib/statuses'
import { meterState } from '@/lib/subscriptions'
import { cn } from '@/lib/utils'

/** A service that ended with its traffic used up, as the bot's service card says it. */
const TRAFFIC_USED_UP = 'حجم تمام شده'

/** Whether a deadline has passed — timeLeft() says «تمام شده» then. */
function passed(iso: string): boolean {
  return Date.parse(iso) <= Date.now()
}

/**
 * Traffic used against the quota: the amounts, and a bar when there is a quota — amber from 80٪, red once spent. A
 * service the wallet pays as it is used (`meter`) has none: what it used since it was made, and what that cost.
 */
export function UsageMeter({ traffic, meter = null, className }: { traffic: SubscriptionRow['traffic']; meter?: SubscriptionMeter | null; className?: string }) {
  if (meter !== null) {
    return (
      <div className={cn('grid gap-0.5', className)}>
        <span className="whitespace-nowrap tabular">{formatBytes(meter.used_bytes)}</span>
        <span className="text-footnote text-muted-foreground">هزینه {formatMoney(meter.spent)}</span>
      </div>
    )
  }
  if (traffic.limit <= 0) {
    return (
      <div className={cn('grid gap-0.5', className)}>
        <span className="whitespace-nowrap tabular">{formatBytes(traffic.used)}</span>
        <span className="text-footnote text-muted-foreground">حجم {UNLIMITED}</span>
      </div>
    )
  }

  const share = traffic.used / traffic.limit
  const tone: Tone = share >= 1 ? 'danger' : share >= 0.8 ? 'warning' : 'info'

  return (
    <div className={cn('grid gap-1', className)}>
      <span className="whitespace-nowrap tabular">
        {formatBytes(traffic.used)} <span className="text-footnote text-muted-foreground">از {formatBytes(traffic.limit)}</span>
      </span>
      <ProgressBar label="مصرف حجم" value={traffic.used} max={traffic.limit} tone={tone} />
    </div>
  )
}

/**
 * When a service ends, worded as the bot words it (Messages::expiry()): the date and the days (or, within a day, hours)
 * left — amber inside the "ending soon" window —, its term while it waits for the first connection, or never. One whose
 * traffic is used up before its date — ended, or not marked so yet — says so («حجم تمام شده», the bot's word for it) in
 * place of the days left; once its date passed, that its time is over («تمام شده») comes first, as in the bot. One with
 * no date says what the bot says (its term, or never): the meter beside it shows the traffic gone. One the wallet pays as
 * it is used never ends: it runs while the wallet pays (its state is the badge's: serviceState()).
 */
export function ServiceExpiry({ subscription }: { subscription: Pick<SubscriptionRow, 'status' | 'expires_at' | 'duration_hours' | 'expiring_soon' | 'traffic' | 'meter'> }) {
  if (meterState(subscription) !== null) return <span className="whitespace-nowrap">تا موجودی هست</span>

  // A deleted service has no client left to wait for or to run out: its end is a date on record, nothing more.
  if (subscription.status === 'deleted') {
    return subscription.expires_at === null ? <Dash /> : <span className="whitespace-nowrap">{formatDate(subscription.expires_at, { dateStyle: 'medium' })}</span>
  }

  const { limit, used } = subscription.traffic
  if (subscription.expires_at !== null && limit > 0 && used >= limit && !passed(subscription.expires_at)) {
    return (
      <div className="grid gap-0.5">
        <span className="whitespace-nowrap">{formatDeadline(subscription.expires_at)}</span>
        <span className="text-footnote text-muted-foreground">{TRAFFIC_USED_UP}</span>
      </div>
    )
  }

  if (subscription.expires_at === null) {
    return subscription.duration_hours > 0 ? (
      <div className="grid gap-0.5">
        <span className="whitespace-nowrap">در انتظار اولین اتصال</span>
        <span className="text-footnote text-muted-foreground">{formatDuration(subscription.duration_hours)} از اولین اتصال</span>
      </div>
    ) : (
      <span>{UNLIMITED}</span>
    )
  }

  return (
    <div className="grid gap-0.5">
      <span className="whitespace-nowrap">{formatDeadline(subscription.expires_at)}</span>
      <span className={cn('text-footnote', subscription.expiring_soon ? 'text-warning' : 'text-muted-foreground')}>{timeLeft(subscription.expires_at)}</span>
    </div>
  )
}

/**
 * When the shop removes an ended service by itself (`removes_at`): the moment, and the time left — or, the moment past,
 * that it waits for the next run that removes it.
 */
export function ServiceRemoval({ at }: { at: string }) {
  return (
    <div className="grid gap-0.5">
      <span className="whitespace-nowrap">{formatDate(at)}</span>
      <span className="text-footnote text-muted-foreground">{removalLeft(at)}</span>
    </div>
  )
}

/** How long until a removal, as timeLeft() words it; once its moment passed, that it waits its turn. */
function removalLeft(at: string): string {
  return passed(at) ? 'در نوبت حذف' : timeLeft(at)
}
