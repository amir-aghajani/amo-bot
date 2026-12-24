import { Copy, RotateCcw } from 'lucide-react'
import { Fact } from '@/components/fact-list'
import { IconButton } from '@/components/icon-button'
import { useGiveGift } from '@/components/purchase-gifts/use-give-gift'
import { StatusBadge } from '@/components/status-badge'
import { searchLink, TextLink } from '@/components/text-link'
import { Button } from '@/components/ui/button'
import type { OrderGift, OrderRow } from '@/lib/api-types'
import { copyText } from '@/lib/clipboard'
import { idLabel } from '@/lib/direction'
import { formatDate, formatMoney } from '@/lib/format'
import { ORDER_GIFT_STATUS } from '@/lib/statuses'

interface GiftOutcomeProps {
  gift: OrderGift
  /** A link of it was followed: the dialog it is in closes. */
  onFollow?: () => void
}

/** What became of a gift: its status, and what there is to say of it (GiftNotes). */
export function GiftOutcome({ gift, onFollow }: GiftOutcomeProps) {
  return (
    <div className="grid justify-items-start gap-1">
      <StatusBadge status={ORDER_GIFT_STATUS[gift.status]} />
      <GiftNotes gift={gift} onFollow={onFollow} />
    </div>
  )
}

/** Why a gift was not given, the code it made — to be copied, with its last moment —, and the free service's own order. */
function GiftNotes({ gift, onFollow }: GiftOutcomeProps) {
  return (
    <>
      {gift.reason && <span className="text-footnote text-muted-foreground">{gift.reason}</span>}
      {gift.code && (
        <span className="flex flex-wrap items-center gap-x-1.5 text-footnote text-muted-foreground">
          <code dir="ltr" className="text-foreground select-all">
            {gift.code}
          </code>
          <IconButton icon={Copy} className="size-6 rounded-md" aria-label={`کپی کد ${gift.code}`} onClick={() => void copyText(gift.code ?? '', 'کد کپی شد')} />
          {gift.code_ends_at && <span>تا {formatDate(gift.code_ends_at)}</span>}
        </span>
      )}
      {gift.order_id !== null && (
        <TextLink to={searchLink('/orders', gift.order_id)} onClick={onFollow} className="text-footnote">
          سفارش {idLabel(gift.order_id)}
        </TextLink>
      )}
    </>
  )
}

interface GiftsFactProps {
  order: Pick<OrderRow, 'id' | 'gifts'>
  /** The order came back with the gift given (or tried): into its list. */
  onChanged: (order: OrderRow) => void
  onFollow: () => void
}

/**
 * The «هدیه» fact of an order's dialog: each gift it was promised as it was made — its offer, and a free service's price
 * — with what became of it, and «دوباره بده» on one still waiting or that could not be given; nothing
 * for an order with none.
 */
export function GiftsFact({ order, onChanged, onFollow }: GiftsFactProps) {
  const { running, give } = useGiveGift(onChanged)
  if (order.gifts.length === 0) return null

  return (
    <Fact label="هدیه">
      <ul className="grid gap-3">
        {order.gifts.map((gift) => (
          <li key={gift.id} className="grid justify-items-start gap-0.5">
            <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
              {gift.words}
              <StatusBadge status={ORDER_GIFT_STATUS[gift.status]} />
            </span>
            <span className="text-footnote text-muted-foreground">
              {gift.offer_name}
              {gift.kind === 'service' && gift.worth !== null && Number(gift.worth) > 0 && <> · به ارزش {formatMoney(gift.worth)}</>}
            </span>
            <GiftNotes gift={gift} onFollow={onFollow} />
            {gift.retry && (
              <Button
                variant="secondary"
                size="sm"
                icon={RotateCcw}
                busy={running === gift.id}
                aria-disabled={running !== null}
                onClick={() => give({ order: order.id, gift: gift.id })}
                className="mt-0.5 w-fit"
              >
                دوباره بده
              </Button>
            )}
          </li>
        ))}
      </ul>
    </Fact>
  )
}
