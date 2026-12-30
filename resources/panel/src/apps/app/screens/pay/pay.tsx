import { useEffect, useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { SearchX, WalletMinimal } from 'lucide-react'
import { useNavigate, useParams } from 'react-router'
import { rememberedCheckout } from '@/apps/app/lib/checkout'
import { awaitedOn, showsDeadline } from '@/apps/app/lib/coin'
import { keys, queryClient } from '@/apps/app/lib/query'
import { store } from '@/apps/app/lib/store'
import { PayDeadline } from '@/apps/app/screens/pay/parts/deadline'
import { OnlinePayment } from '@/apps/app/screens/pay/parts/gateway'
import { orderNumber, orderSubject } from '@/apps/app/screens/pay/parts/order-words'
import { Closed, Delivered, Failed, OrderFacts, Outcome, PayAgain, Underway } from '@/apps/app/screens/pay/parts/outcome'
import { CardTransfer } from '@/apps/app/screens/pay/parts/transfer'
import { idOf } from '@/apps/app/screens/support/parts/words'
import { useAppActive } from '@/apps/app/telegram/active'
import { result } from '@/apps/app/telegram/haptics'
import { Button } from '@/apps/app/ui/button'
import { Screen } from '@/apps/app/ui/screen'
import { Empty, FirstRead, LoadingBlocks, Notice } from '@/apps/app/ui/states'
import { useReached } from '@/apps/app/ui/visuals'
import { ApiError } from '@/lib/api'
import type { OrderStatus, StoreCheckout, StoreOrder, StoreOrderResponse } from '@/lib/api-types'

/*
 * An order's payment (`/pay/:orderId`), opened in place of the screen that ordered it. What the checkout answered
 * (lib/checkout keeps it for the order: the card to transfer to is answered there alone) and the order as it stands
 * (`GET /orders/{id}`, read again every few seconds while something is awaited and the app is in front — a transfer the
 * shop confirms by itself, closely for its first minutes on screen) decide what it shows: the service delivered, a
 * delivery under way, a card to pay and the receipt to send, a gateway's page to pay on, or why the order ended as it
 * did — a cancelled one with money in on a payment, or a payment held for support, still that payment's screen. Back leads
 * home — or to the services, or the wallet, it was about —, never into the checkout.
 */

/** An order's states that wait for nothing more. */
const ENDED: readonly OrderStatus[] = ['fulfilled', 'failed', 'cancelled', 'refunded']

/** How long a card transfer the shop confirms by itself is watched closely: past it, one still unconfirmed is the receipt's. */
const CLOSELY_FOR = 15 * 60_000

/**
 * How often the order is read again: often while a gateway or a delivery is awaited — or, `closely`, a card transfer the
 * shop confirms by itself (the bank's SMS, usually within a minute) —, now and then while support has it (a receipt, a
 * payment held) or a gift of an order delivered is on its way, never once it ended — but for a cancelled one still waited
 * on for one of its payments (awaitedOn()), read as an open one is.
 */
function watchEvery(order: StoreOrder | undefined, closely: boolean): number | false {
  if (order === undefined) return false
  const awaited = awaitedOn(order)
  if (awaited !== undefined) return awaited.held ? 20_000 : 5_000
  if (ENDED.includes(order.status)) return order.status === 'fulfilled' && order.gifts.some((gift) => gift.status === 'due') ? 20_000 : false
  if (order.status === 'paid' || order.status === 'processing') return 3_000
  const payment = order.payments[0]
  if (payment?.method.kind === 'online' && payment.status === 'pending' && !payment.held) return 5_000

  return closely && payment?.method.kind === 'manual' && (payment.status === 'pending' || payment.status === 'awaiting_review') ? 5_000 : 20_000
}

export default function PayScreen() {
  // An order's number as the address writes it: «0x1F» or «1e2» names no order.
  const orderId = idOf(useParams().orderId) ?? 0
  const navigate = useNavigate()
  const known = orderId > 0
  const [remembered] = useState(() => (known ? rememberedCheckout(orderId) : null))
  const [opened] = useState(() => Date.now())
  const auto = remembered?.transfer?.auto_confirmed === true
  const active = useAppActive()
  const query = useQuery({
    queryKey: keys.order(orderId),
    queryFn: () => store.get<StoreOrderResponse>(`/orders/${orderId}`),
    enabled: known,
    // What the checkout answered stands until the order is read (at once: it may have moved on since).
    initialData: remembered === null ? undefined : { order: remembered.order },
    initialDataUpdatedAt: 0,
    refetchInterval: (current) => (active ? watchEvery(current.state.data?.order, auto && Date.now() - opened < CLOSELY_FOR) : false),
  })
  useEndNews(query.data?.order)

  if (!known || (query.error instanceof ApiError && query.error.status === 404)) {
    return (
      <Screen back="/">
        <Empty icon={SearchX} title="این سفارش پیدا نشد" action={<Button onClick={() => navigate('/', { replace: true })}>بازگشت به خانه</Button>} />
      </Screen>
    )
  }
  if (query.data === undefined) {
    return (
      <Screen back="/" title="پرداخت">
        <FirstRead of={query}>
          <LoadingBlocks count={3} />
        </FirstRead>
      </Screen>
    )
  }

  const { order } = query.data
  return (
    <Screen back={order.type === 'wallet_topup' ? '/wallet' : order.subscription !== null ? '/services' : '/'} title={`سفارش ${orderNumber(order.id)}`} subtitle={orderSubject(order)}>
      <Payment order={order} remembered={remembered} />
    </Screen>
  )
}

/**
 * As the order the screen watches ends — or a payment of one cancelled already goes to the wallet —, the phone says how,
 * and what it changed is read again.
 */
function useEndNews(order: StoreOrder | undefined): void {
  const status = order?.status
  const landed = order?.payments.some((payment) => payment.to_wallet) === true
  const last = useRef({ status, landed })
  useEffect(() => {
    const before = last.current
    last.current = { status, landed }
    if (before.status === undefined || status === undefined || !ENDED.includes(status)) return
    if (before.status === status && (before.landed || !landed)) return
    result(status === 'fulfilled' ? 'success' : 'warning')
    void queryClient.invalidateQueries({ queryKey: keys.subscriptions })
    void queryClient.invalidateQueries({ queryKey: keys.wallet })
    void queryClient.invalidateQueries({ queryKey: keys.me })
    void queryClient.invalidateQueries({ queryKey: keys.ownCodes })
    // Bought once, neither a first purchase's price nor its gifts are theirs any more.
    void queryClient.invalidateQueries({ queryKey: keys.plans })
  }, [status, landed])
}

/** The order's payment, as it stands — one still to be paid under its deadline, while that is within a day. */
function Payment({ order, remembered }: { order: StoreOrder; remembered: StoreCheckout | null }) {
  switch (order.status) {
    case 'fulfilled':
      return <Delivered order={order} delivered={remembered?.subscription ?? null} />
    case 'paid':
    case 'processing':
      return <Underway order={order} />
    case 'failed':
      return <Failed order={order} />
    case 'cancelled':
    case 'refunded': {
      const awaited = awaitedOn(order)
      return awaited === undefined ? <Closed order={order} /> : <OnlinePayment key={awaited.id} order={order} payment={awaited} />
    }
    case 'pending':
      break
  }

  return (
    <>
      <Deadline order={order} />
      <Pending order={order} remembered={remembered} />
    </>
  )
}

/** The open order's deadline, while the payment Pending draws under it still takes money (showsDeadline()). */
function Deadline({ order }: { order: StoreOrder }) {
  const payment = awaitedOn(order) ?? order.payments[0]
  const until = payment?.link?.expires_at ?? null
  const reached = useReached(until)

  return showsDeadline(payment, until !== null && reached) && <PayDeadline order={order} />
}

/**
 * An order still to be paid: the payment held for support or with money in, though a newer one was opened beside it
 * (awaitedOn()) — else its newest payment's card or gateway, or, with none yet or the wallet refused, the way to pay again.
 */
function Pending({ order, remembered }: { order: StoreOrder; remembered: StoreCheckout | null }) {
  const awaited = awaitedOn(order)
  const payment = awaited ?? order.payments[0]
  if (payment?.method.kind === 'manual') {
    const transfer = remembered?.transfer
    return <CardTransfer order={order} payment={payment} transfer={transfer !== undefined && transfer !== null && transfer.payment_id === payment.id ? transfer : null} />
  }
  // Its own screen for each payment: what was asked, said and typed is one's alone, should the order be paid anew from the bot.
  // One waited on is online whatever its method says: a gateway taken out of the shop since has no kind.
  if (payment !== undefined && (payment === awaited || payment.method.kind === 'online')) return <OnlinePayment key={payment.id} order={order} payment={payment} />

  // No payment yet, or the wallet's refused: the order is still to be paid.
  return (
    <>
      <Outcome tone="warning" icon={WalletMinimal} title="این سفارش هنوز پرداخت نشده است" />
      {payment !== undefined && payment.note !== null && <Notice tone="warning">{payment.note}</Notice>}
      <OrderFacts order={order} />
      <PayAgain order={order} />
    </>
  )
}
