import { Fragment, type ReactNode } from 'react'
import { Ban, RotateCcw } from 'lucide-react'
import { Link } from 'react-router'
import { toast } from 'sonner'
import { DetailFooter, DetailModal } from '@/components/detail-modal'
import { Fact, FactList } from '@/components/fact-list'
import { OperationsSection, useOperations, type OperationSpec } from '@/components/operations'
import { DiscountFact } from '@/components/orders/order-discounts'
import { GiftsFact } from '@/components/orders/order-gifts'
import { orderBrings, ReplacedMoney } from '@/components/orders/order-subject'
import { Reviewer } from '@/components/reviewer'
import { StatusBadge } from '@/components/status-badge'
import { searchLink, TextLink } from '@/components/text-link'
import { CustomerFacts } from '@/components/user-identity'
import { api } from '@/lib/api'
import type { OrderRow } from '@/lib/api-types'
import { formatForeign } from '@/lib/currencies'
import { idLabel } from '@/lib/direction'
import { formatDate, formatMoney, formatNumber } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { HELD, MANUAL_PAYMENT, ORDER_PRICING, ORDER_STATUS, ORDER_TYPE, PAYMENT_STATUS, RENEWAL_METHOD, SUBSCRIPTION_STATUS, toWallet } from '@/lib/statuses'

type Action = keyof OrderRow['actions']

/** What each operation is called, what it does, and whether it asks first. */
const ACTIONS: Record<Action, OperationSpec> = {
  retry: { label: 'تلاش دوباره برای تحویل', icon: RotateCcw, tone: 'primary', done: 'تحویل داده شد' },
  cancel: {
    label: 'لغو سفارش',
    icon: Ban,
    tone: 'danger',
    done: 'لغو شد',
    confirm: 'سفارش و پرداخت‌های انجام‌نشده‌اش لغو می‌شوند؛ اگر مشتری پرداختی را شروع کرده بود، خبردار می‌شود.',
    note: { label: 'توضیح برای مشتری', placeholder: 'اختیاری؛ مثلا: سفارش تکراری بود' },
  },
}

/** Cancelling drops every payment still open — a receipt in review too: the confirmation counts those, for support to see what goes. */
function cancelOf(order: OrderRow): OperationSpec {
  const inReview = order.payments.filter((payment) => payment.status === 'awaiting_review').length
  if (inReview === 0) return ACTIONS.cancel
  return { ...ACTIONS.cancel, confirm: `سفارش و پرداخت‌های انجام‌نشده‌اش لغو می‌شوند، از جمله ${formatNumber(inReview)} رسید در انتظار بررسی، و مشتری خبردار می‌شود.` }
}

interface OrderModalProps {
  order: OrderRow | null
  /** The order was deleted meanwhile (an unpaid one that expired): nothing more can be done to it. */
  gone?: boolean
  onClose: () => void
  /** The order came back in a new state: into its list (what else it moved is read again — the operations' `invalidates`). */
  onChanged: (order: OrderRow) => void
  /** The server says the row is out of date (paid or cancelled meanwhile): reload it and the list. */
  onStale: () => void
}

/** An order as the admin works on it: what it was for, how far it got, its payments, and what its state allows. */
export function OrderModal({ order, gone, onClose, onChanged, onStale }: OrderModalProps) {
  return (
    <DetailModal subject={order} gone={gone} title={(subject) => `سفارش ${idLabel(subject.id)}`} onClose={onClose}>
      {(subject) => <OrderBody order={subject} onClose={onClose} onChanged={onChanged} onStale={onStale} />}
    </DetailModal>
  )
}

/** Reads an order's operation changes besides the order: payments, services, the dashboard and the customer's page and wallet. */
const CHANGES = [queryKeys.payments, queryKeys.subscriptions, queryKeys.dashboards, queryKeys.everyUser, queryKeys.everyUserWallet]

function OrderBody({ order, onClose, onChanged, onStale }: { order: OrderRow; onClose: () => void; onChanged: (order: OrderRow) => void; onStale: () => void }) {
  const specs = { ...ACTIONS, cancel: cancelOf(order) }
  const ops = useOperations({
    specs,
    allowed: order.actions,
    perform: ({ action, note }) => api.post(`/orders/${order.id}/${action}`, note === undefined ? undefined : { note }),
    invalidates: CHANGES,
    onDone: ({ order: next }, { action }) => {
      onChanged(next)
      // A delivery that failed again keeps the modal open: the retry is right there. One that ended the order instead (a
      // renewal another one came ahead of: its money in the wallet) says so, its reason under it.
      if (action === 'retry' && next.status !== 'fulfilled') {
        toast.error(`سفارش ${idLabel(next.id)} ${next.status === 'cancelled' ? 'تحویل نشد و لغو شد' : 'باز هم تحویل نشد'}`, { description: next.notes ?? undefined })
        return
      }
      toast.success(`سفارش ${idLabel(next.id)} ${specs[action].done}`)
      onClose()
    },
    onStale,
  })

  return (
    <div className="grid gap-5">
      <div className="grid gap-5 lg:grid-cols-[1.2fr_1fr]">
        <Facts order={order} onClose={onClose} onChanged={onChanged} />
        <Payments order={order} />
      </div>
      <OperationsSection ops={ops} specs={specs} subject="این سفارش" />
      <DetailFooter user={order.user} busy={ops.running !== null} onClose={onClose} />
    </div>
  )
}

/**
 * Everything known about the order, including what it brings when that is an amount and a special price beside the
 * amount; a renewal, which renewal replaced it before its period began or which it replaced — each a link to that order,
 * which closes the dialog (`onClose`) as the list behind it moves to it —, the plan it moved its service from, and its
 * gifts, one still owed given from here (`onChanged`: the order with it).
 */
function Facts({ order, onClose, onChanged }: { order: OrderRow; onClose: () => void; onChanged: (order: OrderRow) => void }) {
  const brings = orderBrings(order)
  // One support made by hand says how it was paid in place of its price.
  const pricing = order.manual ? MANUAL_PAYMENT[order.manual.payment] : ORDER_PRICING[order.pricing]

  return (
    <FactList>
      <Fact label="وضعیت">
        <StatusBadge status={ORDER_STATUS[order.status]} />
      </Fact>
      <Fact label="نوع">{ORDER_TYPE[order.type]}</Fact>
      {/* A free service that came with another order as its gift: that order. */}
      {order.gift_of !== null && (
        <Fact label="هدیه همراه">
          <OrderLink id={order.gift_of} onFollow={onClose}>
            سفارش {idLabel(order.gift_of)}
          </OrderLink>
        </Fact>
      )}
      {/* A renewal: how it added its package — the term on top, or the traffic or the term afresh. */}
      {order.renewal_method && <Fact label="روش تمدید">{RENEWAL_METHOD[order.renewal_method]}</Fact>}
      {/* A renewal whose period had not begun when a newer one was delivered: its days and traffic went, its money stayed — unless refunded since. */}
      {order.replaced_by !== null && (
        <Fact label="جایگزین‌شده با">
          <OrderLink id={order.replaced_by} onFollow={onClose}>
            سفارش {idLabel(order.replaced_by)}
          </OrderLink>{' '}
          <ReplacedMoney status={order.status} />
        </Fact>
      )}
      {/* Each link says «سفارش» too: a bare number is too small a target. */}
      {order.replaced.length > 0 && (
        <Fact label="جایگزین">
          {order.replaced.map((id, at) => (
            <Fragment key={id}>
              {at > 0 && '، '}
              <OrderLink id={id} onFollow={onClose}>
                سفارش {idLabel(id)}
              </OrderLink>
            </Fragment>
          ))}
        </Fact>
      )}
      {brings && <Fact label={brings.label}>{brings.amount}</Fact>}
      {/* A space, not a margin alone, between the amount and the words beside it: two words for assistive tech, not one. */}
      <Fact label="مبلغ">
        <span className="font-medium tabular">{formatMoney(order.amount)}</span>
        {pricing && (
          <>
            {' '}
            <span className="ms-1 text-footnote text-muted-foreground">{pricing}</span>
          </>
        )}
      </Fact>
      <DiscountFact order={order} />
      <GiftsFact order={order} onChanged={onChanged} onFollow={onClose} />
      <PricedFact priced={order.priced} />
      {order.manual && (
        <Fact label="ثبت دستی">
          توسط <Reviewer name={order.manual.by ?? 'پشتیبانی'} person={order.manual.by_name} />
        </Fact>
      )}
      {order.manual?.note && <Fact label="یادداشت پشتیبانی">{order.manual.note}</Fact>}
      <CustomerFacts user={order.user} />
      {/* A service the customer built has no plan: what it was built of, in its place. */}
      {/* A renewal onto another plan: the one it left, then its own («پلن: A ← B»), each name isolated. */}
      {order.package_name && (
        <Fact label="پلن">
          {order.plan_was ? (
            <>
              <bdi>{order.plan_was.name}</bdi> ← <bdi>{order.package_name}</bdi>
            </>
          ) : (
            order.package_name
          )}
        </Fact>
      )}
      {order.server && <Fact label="سرور">{order.server.name}</Fact>}
      {order.subscription && (
        <Fact label="سرویس">
          <TextLink to={searchLink('/subscriptions', order.subscription.id)}>
            <bdi dir="ltr" className="text-footnote">
              {order.subscription.name}
            </bdi>
          </TextLink>{' '}
          <StatusBadge status={SUBSCRIPTION_STATUS[order.subscription.status]} className="ms-1" />
        </Fact>
      )}
      {order.notes && (order.status === 'failed' || order.status === 'cancelled') && (
        <Fact label={order.status === 'failed' ? 'خطای تحویل' : 'دلیل لغو'}>
          <span className={order.status === 'failed' ? 'text-danger' : undefined}>{order.notes}</span>
        </Fact>
      )}
      {/* Delivered without something (configs a panel did not give beside the link): told to the owner alone. */}
      {order.notes && order.status === 'fulfilled' && (
        <Fact label="تحویل شد، ولی">
          <span className="text-warning">{order.notes}</span>
        </Fact>
      )}
      <Fact label="ثبت">
        <span className="text-muted-foreground">{formatDate(order.created_at)}</span>
      </Fact>
      {order.paid_at && (
        <Fact label="پرداخت">
          <span className="text-muted-foreground">{formatDate(order.paid_at)}</span>
        </Fact>
      )}
      {order.fulfilled_at && (
        <Fact label="تحویل">
          <span className="text-muted-foreground">{formatDate(order.fulfilled_at)}</span>
        </Fact>
      )}
    </FactList>
  )
}

/**
 * What the order came to in other currencies where its price was written exactly in them (its plan's currency and fixed
 * prices, an extras list's or the builder's currency), after its discounts took the same share: a payment in one of
 * them asks exactly that. Each Latin, set apart; nothing for an order priced in Toman alone.
 */
function PricedFact({ priced }: { priced: OrderRow['priced'] }) {
  const amounts = Object.entries(priced)
  if (amounts.length === 0) return null

  return (
    <Fact label="قیمت ارزی">
      {amounts.map(([code, amount], at) => (
        <Fragment key={code}>
          {at > 0 && '، '}
          <bdi dir="ltr" className="font-medium tabular">
            {formatForeign(amount, code)}
          </bdi>
        </Fragment>
      ))}{' '}
      <span className="block text-footnote text-muted-foreground">پرداخت با روشی به همین ارز، دقیقا همین مبلغ را می‌خواهد.</span>
    </Fact>
  )
}

/** A link to another order: the orders screen searched for it — the dialog it is in closed as it goes (`onFollow`). */
function OrderLink({ id, onFollow, children }: { id: number; onFollow: () => void; children: ReactNode }) {
  return (
    <TextLink to={searchLink('/orders', id)} onClick={onFollow}>
      {children}
    </TextLink>
  )
}

/** The attempts to pay the order, each a link to the payments screen, where receipts, refunds and reminders are. */
function Payments({ order }: { order: OrderRow }) {
  return (
    <section className="grid content-start gap-2">
      <h3 className="text-body font-medium">پرداخت‌ها</h3>
      {order.payments.length === 0 ? (
        <p className="rounded-xl border border-dashed border-border px-3 py-4 text-center text-body text-muted-foreground">مشتری هنوز روش پرداختی انتخاب نکرده است.</p>
      ) : (
        <ul className="divide-y divide-border overflow-hidden rounded-xl border border-border">
          {order.payments.map((payment) => (
            <li key={payment.id}>
              <Link to={searchLink('/payments', payment.id)} className="flex items-center gap-3 px-3 py-2 text-body outline-none hover:bg-fill focus-visible:bg-fill focus-visible:focus-ring">
                <span className="grid min-w-0 flex-1 gap-0.5">
                  {/* Wrapped, never cut: two methods may differ in the label's last word alone. */}
                  <span className="min-w-0 wrap-anywhere">
                    <span dir="ltr">#{payment.id}</span> · {payment.method}
                  </span>
                  <span className="text-footnote text-muted-foreground">{formatDate(payment.paid_at ?? payment.created_at)}</span>{' '}
                  {payment.to_wallet && <span className="text-footnote text-warning">{toWallet(payment)}</span>} {payment.held && <span className="text-footnote text-warning">{HELD}</span>}
                </span>
                <StatusBadge status={PAYMENT_STATUS[payment.status]} />
              </Link>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
