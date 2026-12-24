import { isDiscounted } from '@/components/orders/order-discounts'
import type { OrderRow } from '@/lib/api-types'
import { formatMoney, formatNumber } from '@/lib/format'
import { MANUAL_PAYMENT, ORDER_PRICING } from '@/lib/statuses'

/**
 * An order's amount in a list cell, with quiet lines under it for what a service's delete gave back of it — the list's
 * total counts the rest —, a special price (first purchase, agent) — or, for one support made by hand, that it was and
 * how it was paid —, a discount, and the gifts it came with.
 */
export function OrderAmount({ order }: { order: Pick<OrderRow, 'amount' | 'refunded_amount' | 'pricing' | 'discount_amount' | 'discount_code' | 'manual' | 'gifts'> }) {
  const pricing = order.manual ? `سفارش دستی · ${MANUAL_PAYMENT[order.manual.payment]}` : ORDER_PRICING[order.pricing]
  return (
    <div className="grid">
      {/* The amount keeps to its line where the words under it may wrap (a phone's narrow column). */}
      <span className="whitespace-nowrap">{formatMoney(order.amount)}</span>
      {Number(order.refunded_amount) > 0 && <span className="text-footnote text-muted-foreground">بازپرداخت {formatMoney(order.refunded_amount)}</span>}
      {pricing && <span className="text-footnote text-muted-foreground">{pricing}</span>}
      {isDiscounted(order) && (
        <span className="text-footnote text-muted-foreground">
          {formatMoney(order.discount_amount)} تخفیف
          {order.discount_code && (
            <>
              {' · '}
              <bdi dir="ltr">{order.discount_code.code}</bdi>
            </>
          )}
        </span>
      )}
      <GiftsMark gifts={order.gifts} />
    </div>
  )
}

/** «۲ هدیه» under the amount, of those the order was given or is to be; one support can give again says so instead. */
function GiftsMark({ gifts }: { gifts: OrderRow['gifts'] }) {
  if (gifts.some((gift) => gift.retry)) return <span className="text-footnote text-warning">هدیه داده‌نشده دارد</span>
  const standing = gifts.filter((gift) => gift.status !== 'void' && gift.status !== 'taken_back').length
  return standing > 0 && <span className="text-footnote text-muted-foreground">{formatNumber(standing)} هدیه</span>
}
