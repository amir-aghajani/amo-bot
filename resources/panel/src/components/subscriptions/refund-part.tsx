import type { UseQueryResult } from '@tanstack/react-query'
import { TriangleAlert } from 'lucide-react'
import { Callout } from '@/components/callout'
import { Fact, FactList } from '@/components/fact-list'
import { MoneyField } from '@/components/money-field'
import { ReadFailure, useReadFailure } from '@/components/page'
import { SwitchRow } from '@/components/switch-row'
import { Skeleton } from '@/components/ui/skeleton'
import type { SubscriptionRefundQuote, SubscriptionRefundQuoteResponse, SubscriptionRow } from '@/lib/api-types'
import { idLabel } from '@/lib/direction'
import { amountDraft, formatDate, formatDuration, formatMoney, formatPercent, timeAgo, timeLeft, tomanOf } from '@/lib/format'
import { giftsOnDelete } from '@/lib/refunds'
import { ORDER_TYPE, REFUND_BASIS, REFUND_REASON } from '@/lib/statuses'

/** What support decided to give back with the delete: whether at all, and the amount as typed. */
export interface RefundDraft {
  on: boolean
  amount: string
}

/** The draft a quote suggests: on with its amount when there is something to give back, else off. */
export function refundDefaults(quote: SubscriptionRefundQuote): RefundDraft {
  return { on: Number(quote.amount) > 0, amount: amountDraft(quote.amount) }
}

/**
 * What the delete gives back, as the server takes it (`refund_amount`, whole Toman): nothing (null) while it is off,
 * while there is nothing paid to give back, for a service that ended (refused), or for 0; else the amount — or `false`
 * for one that is no whole Toman or above what was paid, which the delete may not send.
 */
export function refundAmount(quote: SubscriptionRefundQuote | undefined, draft: RefundDraft | null): number | null | false {
  if (quote === undefined || draft === null || !draft.on || Number(quote.paid) <= 0 || quote.reason === 'ended') return null
  const amount = tomanOf(draft.amount)
  if (amount === null || amount > Number(quote.paid)) return false
  return amount > 0 ? amount : null
}

/** A share of 0 to 1 as a percent: «۴۲٪». */
const share = (fraction: number) => formatPercent(fraction * 100)

/** When the usage the quote is worked out from was last read from the panel: «آخرین خواندن مصرف: ۳ ساعت پیش». */
function SyncedLine({ at }: { at: string | null }) {
  return (
    <p className="text-caption text-muted-foreground">
      آخرین خواندن مصرف:{' '}
      {at === null ? (
        'هنوز از پنل خوانده نشده'
      ) : (
        <time dateTime={at} title={formatDate(at)}>
          {timeAgo(at)}
        </time>
      )}
    </p>
  )
}

/**
 * The time to the service's end in days or hours, beside its share of the time paid for (which leaves out free days):
 * «۱۲ روز مانده»; all of its term while it waits for its first connection.
 */
function timeOf({ expires_at, duration_hours }: Pick<SubscriptionRow, 'expires_at' | 'duration_hours'>): string | null {
  if (expires_at !== null) return timeLeft(expires_at)
  return duration_hours > 0 ? `همه ${formatDuration(duration_hours)}؛ هنوز وصل نشده` : null
}

/** What becomes of the gifts the counted orders came with that do not go with the service (giftsOnDelete()); nothing for none. */
function GiftsLeft({ quote, refunding }: { quote: SubscriptionRefundQuote; refunding: boolean }) {
  return giftsOnDelete(quote.gifts, refunding).map((line) => (
    <p key={line} className="text-footnote text-muted-foreground">
      {line}
    </p>
  ))
}

interface RefundPartProps {
  /** The service deleted: its time left is said in days beside its share. */
  service: Pick<SubscriptionRow, 'expires_at' | 'duration_hours'>
  /** `GET /subscriptions/{id}/refund-quote`, read as the delete opened: its failure, and asking it again. */
  quote: UseQueryResult<SubscriptionRefundQuoteResponse>
  /** The quote as read just now; undefined while it is read (again) or failed — what the delete sends goes by it alone. */
  quoted: SubscriptionRefundQuote | undefined
  /** The admin's draft, else the quote's (refundDefaults); null until the quote is read. */
  draft: RefundDraft | null
  onChange: (draft: RefundDraft) => void
  /**
   * The delete's refusal of the amount sent (a 422 on `refund_amount`: what was paid changed since the quote), said above
   * the amount once the quote is read again, while what it holds may still not be sent (null once it may).
   */
  refused: string | null
  /**
   * A service whose delete may keep its client on the panel (KEEP_CLIENT): whether «حذف فقط از فروشگاه» gives the amount
   * back too — off unless turned on, the client working on.
   */
  kept?: { on: boolean; onChange: (on: boolean) => void }
}

/** What a delete that leaves the client on its panel means for a refund: the customer would keep both. */
const CLIENT_STAYS = 'کلاینت روی پنل می‌ماند و تا حذفش کار می‌کند؛ با بازگشت وجه، مشتری هم این مبلغ را پس می‌گیرد و هم سرویسش تا آن موقع کار می‌کند.'

/** The refund on a delete without the panel (its client stays there): off until the admin turns it on. */
export function LeaveRefund({ amount, on, onChange }: { amount: number; on: boolean; onChange: (on: boolean) => void }) {
  return <SwitchRow label={`بازگرداندن ${formatMoney(amount)} به کیف پول`} hint={CLIENT_STAYS} checked={on} onCheckedChange={onChange} bordered={false} />
}

/**
 * What the share given back is, under the counted orders: each its own part left, their worths adding up to the amount
 * before the fee — the bot's words (SubscriptionRefund::EACH_ORDER).
 */
const EACH_ORDER = 'هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است.'

/**
 * «بازگشت وجه» on a service's delete: what was paid for its current period — each counted order with its own share left
 * and what that is worth —, how much of its traffic and time is left (as last read from the panel), the share given back
 * by the shop's rule, the fee, and the amount they come to — with why it is nothing (`reason`) when it is — then
 * «بازگرداندن به کیف پول», on by default when there is something to give back, with the amount support may lower or
 * raise within what was paid; what of its orders' gifts does not go with it; for a service that may leave the shop alone,
 * whether that way gives it back too (off by default). A service with nothing paid, one that ended, or one the wallet pays as it is
 * used (`metered`: no period to take a share of), says so with no switch; a quote that could not be read leaves the
 * delete without a refund.
 */
export function RefundPart({ service, quote, quoted: data, draft, onChange, refused, kept }: RefundPartProps) {
  const failure = useReadFailure(quote)

  if (failure.error) {
    return (
      <div className="grid gap-2">
        <ReadFailure what="مبلغ قابل بازگشت" failure={failure} />
        <p className="text-footnote text-muted-foreground">تا خوانده نشود، سرویس بدون بازگشت وجه حذف می‌شود.</p>
      </div>
    )
  }
  if (data === undefined || draft === null) {
    return (
      <div className="grid gap-2" aria-busy="true" aria-label="در حال محاسبه مبلغ قابل بازگشت">
        <Skeleton className="h-4 w-48" />
        <Skeleton className="h-16 w-full rounded-lg" />
      </div>
    )
  }

  // A service the wallet pays as it is used: no period to take a share of — and what it used last is charged at its delete.
  if (data.reason === 'metered') {
    return (
      <p className="rounded-lg border border-border bg-card px-3 py-2.5 text-footnote text-muted-foreground">
        {REFUND_REASON.metered}؛ با حذفش چیزی به کیف پول مشتری برنمی‌گردد. هزینه مصرف تا لحظه حذف از کیف پول برداشته می‌شود و هزینه ساخت، اگر داشت، برنمی‌گردد.
      </p>
    )
  }
  const paid = Number(data.paid)
  if (paid <= 0) {
    return (
      <p className="rounded-lg border border-border bg-card px-3 py-2.5 text-footnote text-muted-foreground">
        {REFUND_REASON.nothing_paid} (سرویس‌هایی که با لینک اضافه شده یا از ربات دیگر منتقل شده‌اند، هدیه یا خرید صاحب قبلی)؛ چیزی به کیف پول مشتری برنمی‌گردد.
      </p>
    )
  }
  if (data.reason === 'ended') {
    return (
      <div className="grid gap-1 rounded-lg border border-border bg-card px-3 py-2.5">
        <p className="text-footnote text-muted-foreground">{REFUND_REASON.ended}؛ برای سرویس تمام‌شده چیزی به کیف پول مشتری برنمی‌گردد.</p>
        <GiftsLeft quote={data} refunding={false} />
        <SyncedLine at={data.synced_at} />
      </div>
    )
  }

  const days = data.time_left === null ? null : timeOf(service)
  const typed = tomanOf(draft.amount)
  // The most that may go back in whole Toman: what was paid, rounded down — a cashback may have left it a part of a Toman
  // over, which formatMoney() would round up to an amount the delete refuses.
  const most = formatMoney(Math.floor(paid))
  const outside = draft.on && (typed === null || typed > paid) ? `مبلغی تا ${most} بنویسید؛ بیشتر از پرداخت دوره فعلی برنمی‌گردد.` : undefined

  return (
    <section aria-label="بازگشت وجه" className="grid gap-3 rounded-lg border border-border bg-card p-3">
      <FactList className="text-footnote">
        <Fact label="پرداخت دوره فعلی">
          {formatMoney(data.paid)}
          {data.orders.length > 0 && (
            <ul aria-label="سفارش‌های حساب‌شده" className="grid gap-0.5 text-muted-foreground">
              {data.orders.map((order) => (
                <li key={order.id}>{`${idLabel(order.id)} ${ORDER_TYPE[order.type]}: ${share(Number(order.left))} از ${formatMoney(order.amount)} = ${formatMoney(order.worth)}`}</li>
              ))}
            </ul>
          )}
        </Fact>
        <Fact label="حجم پرداختی باقی‌مانده">{data.traffic_left === null ? 'نامحدود؛ حساب نمی‌شود' : share(data.traffic_left)}</Fact>
        <Fact label="زمان پرداختی باقی‌مانده">
          {data.time_left === null ? 'بدون پایان؛ حساب نمی‌شود' : share(data.time_left)}
          {days !== null && <span className="text-muted-foreground"> · تا پایان سرویس: {days}</span>}
        </Fact>
        <Fact label="سهم برگشتی">
          {share(data.fraction)} ({REFUND_BASIS[data.basis]}){data.orders.length > 0 && <span className="block text-muted-foreground">{EACH_ORDER}</span>}
        </Fact>
        <Fact label="کارمزد">{data.fee_percent > 0 ? formatPercent(data.fee_percent) : 'ندارد'}</Fact>
        <Fact label="مبلغ محاسبه‌شده">
          <span className="font-medium text-foreground">{formatMoney(data.amount)}</span>
          {data.reason !== null && <span className="block text-muted-foreground">{REFUND_REASON[data.reason]}</span>}
        </Fact>
      </FactList>
      <GiftsLeft quote={data} refunding={refundAmount(data, draft) !== null} />
      <SyncedLine at={data.synced_at} />
      {refused !== null && (
        <Callout tone="warning" icon={TriangleAlert} role="status" className="text-footnote">
          {refused}
        </Callout>
      )}
      <SwitchRow
        label="بازگرداندن به کیف پول"
        hint="همان لحظه حذف، این مبلغ به کیف پول مشتری می‌رود و در خبر حذف به او گفته می‌شود."
        checked={draft.on}
        onCheckedChange={(on) => onChange({ ...draft, on })}
        bordered={false}
      />
      {draft.on && (
        <MoneyField
          id="refund_amount"
          label="مبلغ بازگشت (تومان)"
          value={draft.amount}
          onChange={(amount) => onChange({ ...draft, amount })}
          error={outside}
          hint={`حداکثر ${most}، پرداخت دوره فعلی؛ پیش‌فرض همان مبلغ محاسبه‌شده.`}
          says={(money) => `= ${money} به کیف پول مشتری`}
          zero="0 یعنی بدون بازگشت وجه."
          inputClassName="sm:max-w-48"
        />
      )}
      {draft.on && kept && <SwitchRow label="با «حذف فقط از فروشگاه» هم برگردد" hint={`پیش‌فرض خاموش. ${CLIENT_STAYS}`} checked={kept.on} onCheckedChange={kept.onChange} bordered={false} />}
    </section>
  )
}
