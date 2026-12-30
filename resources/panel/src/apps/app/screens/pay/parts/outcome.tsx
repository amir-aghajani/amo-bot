import { useState, type ComponentType, type ReactNode } from 'react'
import { CircleCheckBig, CircleX, LoaderCircle, PackageX, TriangleAlert, Undo2, Wallet } from 'lucide-react'
import { Link, useNavigate } from 'react-router'
import { lateHashOf, mayPayAgain, stillSaid, type Answered } from '@/apps/app/lib/coin'
import { formatPrice, priceBalance } from '@/apps/app/lib/prices'
import { useAccount, useShownPriceStyle } from '@/apps/app/lib/session'
import { STARTS_OFF_DELIVERED } from '@/apps/app/lib/usage'
import { OrderGifts } from '@/apps/app/parts/gifts'
import { HashForm } from '@/apps/app/screens/pay/parts/coin'
import { orderAgain, orderNumber, orderSubject } from '@/apps/app/screens/pay/parts/order-words'
import { SaidWords } from '@/apps/app/screens/pay/parts/said'
import { useSupportDoor } from '@/apps/app/screens/pay/parts/support'
import { HandedOver } from '@/apps/app/screens/services/parts/configs'
import { Button, MainAction } from '@/apps/app/ui/button'
import { Fact, Section } from '@/apps/app/ui/section'
import { Notice } from '@/apps/app/ui/states'
import { ACCENT_FILL, IconTile } from '@/apps/app/ui/visuals'
import type { OrderType, StoreOrder, StorePayment, StoreSubscription } from '@/lib/api-types'
import { HANDED_WORDS, handsCredentials } from '@/lib/config-links'
import { cn } from '@/lib/utils'

/*
 * Where an order ended up, as its payment screen says it: delivered (the service to open, or the wallet's new balance),
 * paid and being delivered, paid but not delivered — support finishes it, or settles the money —, cancelled (its money
 * in the wallet, when it was paid: its payment's `to_wallet`) or refunded. Each with the order's facts, its gifts and
 * what became of them, and the one thing to do next.
 */

/** Each tone's colour, for its icon's circle (ui/visuals IconTile: the shop's colour as a wash takes its readable shade). */
const TONES = { accent: ACCENT_FILL, success: 'var(--app-success)', warning: 'var(--app-warning)', danger: 'var(--app-danger)' } as const

interface OutcomeProps {
  tone: keyof typeof TONES
  icon: ComponentType<{ className?: string }>
  title: ReactNode
  text?: ReactNode
}

/**
 * A payment's state, large: its icon in a 64px circle of its tone, a title and a line — centred as one block. The line is
 * no secondary text: it is where «دوباره پرداخت نکنید» is said.
 */
export function Outcome({ tone, icon, title, text }: OutcomeProps) {
  return (
    <section className="animate-rise flex flex-col items-center gap-2 px-6 pt-2 text-center" role="status">
      <IconTile icon={icon} size="2xl" color={TONES[tone]} look="soft" round className="mb-2" />
      <h2 className="text-title font-bold">{title}</h2>
      {text !== undefined && <p className="max-w-sm text-body">{text}</p>}
    </section>
  )
}

/** A spinner turning: something is under way (Outcome's icon while a delivery runs). */
function Turning({ className }: { className?: string }) {
  return <LoaderCircle className={cn(className, 'animate-spin')} />
}

/** The order as a receipt lists it: its number, what it is for — a free service, the order whose gift it is —, where, its discount and its amount. */
export function OrderFacts({ order }: { order: StoreOrder }) {
  const style = useShownPriceStyle()

  return (
    <Section>
      <Fact label="سفارش">{orderNumber(order.id)}</Fact>
      <Fact label="شرح">{orderSubject(order)}</Fact>
      {order.gift_of !== null && (
        <Fact label="هدیه سفارش">
          <Link to={`/orders/${order.gift_of}`} className="text-accent-text font-medium">
            {orderNumber(order.gift_of)}
          </Link>
        </Fact>
      )}
      {order.server !== null && <Fact label="لوکیشن">{order.server.name}</Fact>}
      {order.subscription !== null && (
        <Fact label="سرویس">
          <span className="ltr">{order.subscription.name}</span>
        </Fact>
      )}
      {Number(order.discount_amount) > 0 && <Fact label="تخفیف">{formatPrice(order.discount_amount, style)}</Fact>}
      <Fact label="مبلغ">{formatPrice(order.amount, style)}</Fact>
    </Section>
  )
}

/**
 * Order the same again — a new attempt —: the screen's main action, or (`inline`) a button in place. Nothing for a kind
 * the app does not sell.
 */
export function PayAgain({ order, inline = false, label = 'پرداخت دوباره', className }: { order: StoreOrder; inline?: boolean; label?: string; className?: string }) {
  const navigate = useNavigate()
  const again = orderAgain(order)
  if (again === null) return null
  const go = () => navigate(again.to, { replace: true, state: again.state })

  return inline ? (
    <Button variant="secondary" size="sm" onClick={go} className={className}>
      {label}
    </Button>
  ) : (
    <MainAction text={label} onClick={go} />
  )
}

/** What each kind of order delivered says. */
const DELIVERED: Record<OrderType, { title: string; text?: string }> = {
  purchase: { title: 'سرویس شما آماده است', text: 'لینک یا کانفیگ‌های اتصال در صفحه سرویس است؛ آن را در برنامه‌تان وارد کنید.' },
  renewal: { title: 'سرویس تمدید شد' },
  wallet_topup: { title: 'کیف پول شارژ شد' },
  traffic: { title: 'حجم نمایندگی اضافه شد' },
  extra_traffic: { title: 'حجم اضافه شد' },
  extra_time: { title: 'زمان اضافه شد' },
  extra_devices: { title: 'کاربر اضافه شد' },
  usage: { title: 'هزینه مصرف ثبت شد' },
}

/**
 * A delivered order: its service to open (and what it hands over — its link, its configs, its username and password —,
 * when the checkout answered the service: `delivered`), or the wallet's balance now.
 */
export function Delivered({ order, delivered }: { order: StoreOrder; delivered: StoreSubscription | null }) {
  const navigate = useNavigate()
  const words = DELIVERED[order.type]
  const service = order.subscription
  // A purchase whose server hands a username and password names them, not a link or configs it has not.
  const handed =
    order.type === 'purchase' && delivered !== null && handsCredentials(delivered.delivery) ? `${HANDED_WORDS[delivered.delivery]} در صفحه سرویس است؛ آن را در برنامه‌تان وارد کنید.` : words.text
  // One the wallet pays as it is used, made while the wallet pays for nothing, waits for a top-up.
  const text = delivered?.meter?.state === 'off_for_balance' ? `${handed ?? ''} ${STARTS_OFF_DELIVERED}`.trim() : handed

  return (
    <>
      <Outcome tone="success" icon={CircleCheckBig} title={words.title} text={order.type === 'wallet_topup' ? <Balance /> : text} />
      <OrderFacts order={order} />
      {delivered !== null && <HandedOver service={delivered} />}
      <OrderGifts order={order} />
      {service !== null ? (
        <MainAction text="مشاهده سرویس" onClick={() => navigate(`/services/${service.id}`, { replace: true })} />
      ) : order.type === 'wallet_topup' ? (
        <MainAction text="کیف پول" onClick={() => navigate('/wallet', { replace: true })} />
      ) : (
        <MainAction text="بازگشت به خانه" onClick={() => navigate('/', { replace: true })} />
      )}
    </>
  )
}

/** Why a renewal paid was not made (`not_renewed`), as its customer reads it. */
const NOT_RENEWED = 'این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود'

/** After the words of a renewal not made: the way on. */
const RENEW_AGAIN = 'اگر هنوز می‌خواهید، دوباره تمدید کنید.'

/**
 * What a cancelled order whose payment went to the wallet says — a renewal not made (why), or a payment that came once
 * its order had closed —, with the balance now; a free renewal not made says no word of money.
 */
function WalletWords({ payment, renewal }: { payment: StorePayment; renewal: boolean }) {
  const { data: account } = useAccount()
  const style = useShownPriceStyle()
  if (payment.not_renewed && !paidMoney(payment)) return `${NOT_RENEWED}. ${RENEW_AGAIN}`
  const words = payment.not_renewed
    ? `${NOT_RENEWED}؛ مبلغی که پرداخت کردید در کیف پول شماست. ${RENEW_AGAIN}`
    : renewal
      ? `این تمدید انجام نشد و مبلغی که پرداخت کردید در کیف پول شماست؛ ${RENEW_AGAIN}`
      : 'این سفارش انجام نشد و مبلغی که پرداخت کردید در کیف پول شماست.'

  return account === undefined ? words : `${words} موجودی فعلی: ${priceBalance(account.customer.balance, style)}`
}

/** Whether the payment took any money (a free renewal's takes none). */
function paidMoney(payment: StorePayment): boolean {
  return Number(payment.amount) > 0
}

/**
 * A payment gone to the wallet, in a title: a renewal not made — free, no word of money —; its money back in the wallet
 * it was paid from, or put in it when a card or a gateway paid it (never there before).
 */
function walletTitle(payment: StorePayment): string {
  const money = `مبلغ به کیف پول شما ${payment.method.kind === 'instant' ? 'برگشت' : 'واریز شد'}`
  if (!payment.not_renewed) return money

  return paidMoney(payment) ? `تمدید انجام نشد؛ ${money}` : 'تمدید انجام نشد'
}

/** The wallet's balance now, as a top-up delivered left it. */
function Balance() {
  const { data: account } = useAccount()
  const style = useShownPriceStyle()

  return account === undefined ? null : `موجودی فعلی: ${priceBalance(account.customer.balance, style)}`
}

/** Paid, and being delivered: the screen reads the order again until it is. */
export function Underway({ order }: { order: StoreOrder }) {
  return (
    <>
      <Outcome tone="accent" icon={Turning} title="پرداخت انجام شد" text="سفارش در حال آماده شدن است؛ چند لحظه صبر کنید، این صفحه خودش به‌روز می‌شود." />
      <OrderFacts order={order} />
      <OrderGifts order={order} />
    </>
  )
}

/** Why a paid order was not delivered, in the customer's words (`failure`; the bot tells them the same). */
const FAILURES: Record<NonNullable<StoreOrder['failure']>, { tone: 'warning' | 'danger'; title: string; text: string }> = {
  delivery: {
    tone: 'warning',
    title: 'پرداخت انجام شد؛ تحویل با پشتیبانی',
    text: 'تحویل سفارش با مشکل روبه‌رو شد. مبلغ از دست نرفته است و پشتیبانی سفارش را تکمیل می‌کند؛ لازم نیست دوباره پرداخت کنید.',
  },
  first_purchase_used: {
    tone: 'danger',
    title: 'این سفارش تحویل نمی‌شود',
    text: 'خرید دیگری از شما زودتر پرداخت شد و این سفارش دیگر خرید اول شما نیست. پشتیبانی درباره مبلغ پرداخت‌شده با شما هماهنگ می‌کند.',
  },
  service_changed_hands: {
    tone: 'danger',
    title: 'چیزی به سرویس اضافه نشد',
    text: 'این سرویس پیش از تحویل سفارش به حساب دیگری منتقل شد. پشتیبانی درباره مبلغ پرداخت‌شده با شما هماهنگ می‌کند.',
  },
}

/** Paid but not delivered: why, and support's door. */
export function Failed({ order }: { order: StoreOrder }) {
  const toSupport = useSupportDoor(order)
  const { tone, title, text } = FAILURES[order.failure ?? 'delivery']

  return (
    <>
      <Outcome tone={tone} icon={tone === 'warning' ? TriangleAlert : PackageX} title={title} text={text} />
      <OrderFacts order={order} />
      <MainAction text="پیام به پشتیبانی" onClick={toSupport} />
    </>
  )
}

/** What ordering a cancelled order again is called, by its kind: «خرید دوباره» for the rest. */
const AGAIN: Partial<Record<OrderType, string>> = { wallet_topup: 'شارژ دوباره', renewal: 'تمدید دوباره' }

/**
 * Cancelled — unpaid, or by support; or paid and its money put in the wallet (`to_wallet`: a payment that came once it
 * had closed, or a renewal not made — `not_renewed`: a renewal ahead it did not show came first) — or refunded: the
 * payment's note, and the way to order it again. One whose payment was made straight on a blockchain still takes the hash
 * of its transfer (`takes_transaction`): money that came late, or for another amount, is found so — and once it is found,
 * or held for support, the order is its payment's screen again (lib/coin's awaitedOn()), not this one.
 */
export function Closed({ order }: { order: StoreOrder }) {
  const navigate = useNavigate()
  const toSupport = useSupportDoor(order)
  const [answer, setAnswer] = useState<Answered | null>(null)
  const [hashOpen, setHashOpen] = useState(false)
  const onChain = lateHashOf(order)
  const told = stillSaid(answer, onChain)
  const note = order.payments[0]?.note ?? null
  // A cancelled order's payment whose money went to the wallet paid nothing of it.
  const landed = order.status === 'cancelled' ? order.payments.find((payment) => payment.to_wallet) : undefined

  if (landed !== undefined) {
    const renewal = order.type === 'renewal'
    return (
      <>
        <Outcome tone="warning" icon={paidMoney(landed) ? Wallet : TriangleAlert} title={walletTitle(landed)} text={<WalletWords payment={landed} renewal={renewal} />} />
        {/* A renewal not made: its note says what the words above say. */}
        {landed.note !== null && !landed.not_renewed && <Notice>{landed.note}</Notice>}
        <OrderFacts order={order} />
        {renewal ? <PayAgain order={order} label="تمدید دوباره" /> : <MainAction text="کیف پول" onClick={() => navigate('/wallet', { replace: true })} />}
      </>
    )
  }

  if (order.status === 'refunded') {
    return (
      <>
        <Outcome tone="accent" icon={Undo2} title="مبلغ این سفارش برگشت داده شد" />
        {note !== null && <Notice>{note}</Notice>}
        <OrderFacts order={order} />
        <OrderGifts order={order} />
        <MainAction text="بازگشت به خانه" onClick={() => navigate('/', { replace: true })} />
      </>
    )
  }

  // Dropped unpaid after a gateway page the shop never asked about (`unasked`): no word that nothing was paid.
  const unasked = order.payments[0]?.unasked ?? false
  return (
    <>
      <Outcome
        tone="danger"
        icon={CircleX}
        title="این سفارش لغو شد"
        text={unasked ? 'مهلت صفحه درگاه تمام شد، ولی نتیجه پرداخت از درگاه پرسیده نشد.' : 'پرداختی برای آن کامل نشد، یا پشتیبانی آن را لغو کرد.'}
      />
      {note !== null && <Notice tone="warning">{note}</Notice>}
      {onChain !== undefined && (
        <>
          <SaidWords said={told.said} toSupport={toSupport} />
          <HashForm orderId={order.id} payment={onChain} open={hashOpen} onOpen={setHashOpen} kept={told.given?.hash === 'kept'} onSaid={setAnswer} />
        </>
      )}
      <OrderFacts order={order} />
      {/* The hash's form, open, brings the screen's main action with it; one who gave a hash is not to pay again. */}
      {mayPayAgain(told, onChain !== undefined && hashOpen) && <PayAgain order={order} label={AGAIN[order.type] ?? 'خرید دوباره'} />}
    </>
  )
}
