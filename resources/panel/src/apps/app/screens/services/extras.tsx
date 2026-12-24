import { useState, type ChangeEvent, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { BatteryCharging, PenLine, WifiOff } from 'lucide-react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { formatPrice, typedPriced } from '@/apps/app/lib/prices'
import { keys } from '@/apps/app/lib/query'
import { useShownPriceStyle } from '@/apps/app/lib/session'
import { fieldProblem, store } from '@/apps/app/lib/store'
import { DiscountCodeField, useDiscountCheck, type CodeContext } from '@/apps/app/parts/checkout/discount-code'
import { OrderNotice, repriced, useOrdering } from '@/apps/app/parts/checkout/ordering'
import { PaymentMethods, usePaymentChoice } from '@/apps/app/parts/checkout/payment-methods'
import { discountLines, PriceSummary } from '@/apps/app/parts/checkout/price-summary'
import { useSettled } from '@/apps/app/parts/checkout/settled'
import { serviceTitle, useService } from '@/apps/app/parts/service'
import { serviceId } from '@/apps/app/screens/services/parts/service'
import { selection } from '@/apps/app/telegram/haptics'
import { Button, MainAction } from '@/apps/app/ui/button'
import { Field, Segmented, TextInput } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Section } from '@/apps/app/ui/section'
import { Empty, FirstRead, LoadingBlocks, Notice, NotRefreshed } from '@/apps/app/ui/states'
import { Badge, Price } from '@/apps/app/ui/visuals'
import { ApiError } from '@/lib/api'
import type { DiscountLine, StoreCheckoutResponse, StoreExtraOffer, StoreExtrasResponse, StoreSubscription } from '@/lib/api-types'
import { formatDays, formatDevices, formatGb, formatNumber, wholeNumberOf } from '@/lib/format'
import { percentOfAmount, subtractAmounts, timesAmount } from '@/lib/money'
import { showsFullToman } from '@/lib/prices'
import { cn } from '@/lib/utils'

/*
 * «حجم، زمان و کاربر اضافه» for a service, as the bot's «🔋 حجم اضافه», «⏳ زمان اضافه» and «👥 کاربر اضافه» sell them:
 * the kinds it can take now (`GET …/extras`), each one's amounts as cards with their prices — the customer's after their
 * automatic discount, the shop's struck through beside it — and any amount typed while the shop sells by the unit; a
 * discount code, the way to pay, and the order (`POST …/extra-traffic|extra-time|extra-devices`) with its
 * Idempotency-Key and the price shown, then the payment screen.
 */

type Kind = 'traffic' | 'time' | 'devices'

interface KindWords {
  /** Its segment. */
  tab: string
  /** Its amounts in words: «۱۰ گیگابایت», «۷ روز», «۲ کاربر». */
  words: (count: number) => string
  /** One unit, for the price of one: «هر گیگابایت». */
  each: string
  /** The field typed into, and its refusal's words. */
  label: string
  order: 'extra_traffic' | 'extra_time' | 'extra_devices'
  field: 'gb' | 'days' | 'devices'
}

const KINDS: Record<Kind, KindWords> = {
  traffic: { tab: 'حجم', words: formatGb, each: 'هر گیگابایت', label: 'حجم (گیگابایت)', order: 'extra_traffic', field: 'gb' },
  time: { tab: 'زمان', words: formatDays, each: 'هر روز', label: 'مدت (روز)', order: 'extra_time', field: 'days' },
  devices: { tab: 'کاربر', words: formatDevices, each: 'هر کاربر', label: 'تعداد کاربر', order: 'extra_devices', field: 'devices' },
}

const ORDER: Kind[] = ['traffic', 'time', 'devices']

/** The fields of an extra's order the screen shows a refusal under, beside their inputs. */
const SHOWN = ['method_id', 'discount_code'] as const

/** A free extra asks no way to pay: a refusal of the one it names is the notice's, or nothing would show it. */
const FREE_SHOWN = ['discount_code'] as const

/** How long a typed amount rests before it is priced. */
const SETTLE_MS = 400

/** An extra's order: its kind, its amount, and the rest of its body. */
interface ExtraRequest {
  kind: Kind
  quantity: number
  rest: { method_id: number; discount_code?: string; expected_amount?: string }
}

/** The amount picked: one of the offer's, or one typed. */
type Amount = { option: number } | { typed: true } | null

export default function ExtrasScreen() {
  const navigate = useNavigate()
  const id = serviceId(useParams().id)
  const service = useService(id)
  const offer = useQuery({
    queryKey: [...keys.subscription(id), 'extras'],
    queryFn: () => store.get<StoreExtrasResponse>(`/subscriptions/${id}/extras`),
    enabled: !Number.isNaN(id),
  })
  const subscription = service.data?.subscription
  const gone = Number.isNaN(id) || [service.error, offer.error].some((error) => error instanceof ApiError && error.status === 404)

  return (
    <Screen back title="خرید اضافه" subtitle={subscription === undefined ? undefined : serviceTitle(subscription)}>
      {gone ? (
        <Empty icon={WifiOff} title="این سرویس در حساب شما نیست" text="شاید منتقل یا حذف شده باشد." action={<Button onClick={() => navigate('/services', { replace: true })}>سرویس‌های من</Button>} />
      ) : subscription !== undefined && offer.data !== undefined ? (
        // Shown while there is something to show: a read again that failed takes no checkout (nor its attempt) away. An
        // offer not read again holds pay until it is.
        <>
          {offer.isError && <NotRefreshed of={offer} />}
          <Extras service={subscription} offer={offer.data.extras} paused={offer.data.paused} fresh={!offer.isFetching && !offer.isError} refresh={() => void offer.refetch()} />
        </>
      ) : (
        <FirstRead of={[service, offer]}>
          <LoadingBlocks count={4} />
        </FirstRead>
      )}
    </Screen>
  )
}

interface ExtrasProps {
  service: StoreSubscription
  offer: StoreExtrasResponse['extras']
  /** Why the extras it could take are not offered now, when it is their currency — in the shop's words; null otherwise. */
  paused: string | null
  /** The offer as the shop sells it now (not while it is read again). */
  fresh: boolean
  /** Read the offer again: its prices changed. */
  refresh: () => void
}

function Extras({ service, offer, paused, fresh, refresh }: ExtrasProps) {
  const style = useShownPriceStyle()
  const kinds = ORDER.filter((kind) => offer[kind] !== null)
  const [asked] = useSearchParams()
  const [chosen, setChosen] = useState<Kind | null>(() => kinds.find((kind) => kind === asked.get('kind')) ?? null)
  const kind = chosen !== null && kinds.includes(chosen) ? chosen : (kinds[0] ?? null)
  // The amount picked holds for its own kind alone: one no longer sold (the offer read again) takes none of it to another.
  const [picked, setPicked] = useState<{ kind: Kind; amount: NonNullable<Amount> } | null>(null)
  const amount: Amount = picked !== null && picked.kind === kind ? picked.amount : null
  const [typed, setTyped] = useState('')
  const settledTyped = useSettled(typed, SETTLE_MS)

  const sale = kind === null ? null : offer[kind]
  const words = kind === null ? null : KINDS[kind]
  const price = sale === null || amount === null ? null : priceOf(sale, amount, settledTyped)
  const check: CodeContext | null = words === null || price === null ? null : { for: words.order, subscription_id: service.id, ...quantityOf(words.field, price.quantity) }
  const code = useDiscountCheck(check)
  const quote = code.applied?.quote ?? null
  const total = price === null ? undefined : (quote?.amount ?? price.amount)
  const free = total !== undefined && Number(total) === 0
  // A free extra names a way to pay, asked at 0 — whatever its bounds and the customer's rules on it (no card transfer
  // while another is) —: the shop settles it with nothing taken. A way in another currency says what it asks as the
  // price is written there (`priced`): the code's quote's, else the amount's (priceOf()).
  const payment = usePaymentChoice(words?.order ?? 'extra_traffic', total, quote === null ? price?.priced : quote.priced)
  const method = free ? payment.free : payment.method
  const ordering = useOrdering(
    (request: ExtraRequest, key) => send(service.id, request, key),
    (error) => {
      if (repriced(error)) {
        refresh()
        code.recheck()
      } else if (fieldProblem(error, 'method_id') !== undefined) {
        void payment.methods.refetch()
      } else {
        // Refused for the service or the amount (no longer sold, the service changed meanwhile): the offer is read again.
        refresh()
      }
    },
  )
  const { changing } = ordering
  const request: ExtraRequest | null =
    kind === null || price === null || total === undefined || method === null || !payment.ready || !fresh || code.busy || settledTyped !== typed
      ? null
      : {
          kind,
          quantity: price.quantity,
          rest: {
            method_id: method.id,
            ...(code.applied === null ? {} : { discount_code: code.applied.code }),
            // A typed count of devices is charged prorated as a whole, which only the shop works out: no amount is held to.
            ...(price.exact || quote !== null ? { expected_amount: total } : {}),
          },
        }

  if (kind === null || sale === null || words === null) {
    return <Empty icon={BatteryCharging} title="الان چیزی برای این سرویس فروخته نمی‌شود" text={paused ?? 'حجم، زمان یا کاربر اضافه برای این سرویس در دسترس نیست.'} />
  }
  const pick = changing((next: NonNullable<Amount>) => {
    setPicked({ kind, amount: next })
    if ('option' in next) setTyped('')
  })
  const count = wholeNumberOf(typed)
  // One of the options' amounts is sold whatever the bounds (priceOf()).
  const offered = count !== null && sale.options.some((option) => option.quantity === count)
  const wrongTyped = sale.custom !== null && typed.trim() !== '' && (count === null || (!offered && (count < sale.custom.min || count > sale.custom.max)))

  return (
    <>
      {kinds.length > 1 && (
        <Segmented
          label="چه چیزی اضافه شود"
          value={kind}
          options={kinds.map((value) => ({ value, label: KINDS[value].tab }))}
          onChange={changing((value: Kind) => {
            setChosen(value)
            setPicked(null)
            setTyped('')
          })}
        />
      )}

      {(sale.discount !== null || sale.offer_price !== null) && (
        <div className="flex flex-wrap items-center gap-2 px-4">
          {sale.discount !== null && <Badge tone="success">{sale.discount.label}</Badge>}
          {sale.offer_price !== null && (
            <span className="text-hint text-footnote">
              {words.each}: {formatPrice(sale.offer_price, style)}
            </span>
          )}
        </div>
      )}
      {kind === 'devices' && sale.days !== null && <Notice>{`قیمت‌ها برای ${formatNumber(sale.days)} روز مانده از دوره فعلی است؛ کاربرهای اضافه تا پایان همین دوره می‌مانند.`}</Notice>}

      <Section title="مقدار" bare>
        <div className="grid grid-cols-2 gap-3" role="radiogroup" aria-label="مقدار">
          {sale.options.map((option) => (
            <AmountTile key={option.quantity} picked={amount !== null && 'option' in amount && amount.option === option.quantity} onPick={() => pick({ option: option.quantity })}>
              <span className="text-heading font-bold">{words.words(option.quantity)}</span>
              <Price amount={option.offer_price} before={option.price} className="text-footnote" />
            </AmountTile>
          ))}
          {sale.custom !== null && (
            <AmountTile picked={amount !== null && 'typed' in amount} onPick={() => pick({ typed: true })}>
              <span className="inline-flex items-center gap-1.5 text-heading font-bold">
                <PenLine aria-hidden className="text-accent-text size-4 shrink-0" />
                مقدار دلخواه
              </span>
              <span className="text-hint text-footnote">{`${formatNumber(sale.custom.min)} تا ${formatNumber(sale.custom.max)}`}</span>
            </AmountTile>
          )}
        </div>
      </Section>

      {amount !== null && 'typed' in amount && sale.custom !== null && (
        <Field
          label={words.label}
          hint={price === null ? `عددی از ${formatNumber(sale.custom.min)} تا ${formatNumber(sale.custom.max)}` : undefined}
          error={wrongTyped ? `عددی از ${formatNumber(sale.custom.min)} تا ${formatNumber(sale.custom.max)} بنویسید.` : undefined}
        >
          {(fieldId) => (
            <TextInput id={fieldId} ltr inputMode="numeric" autoFocus value={typed} invalid={wrongTyped} onChange={changing((event: ChangeEvent<HTMLInputElement>) => setTyped(event.target.value))} />
          )}
        </Field>
      )}

      {price !== null && total !== undefined && (
        <>
          <DiscountCodeField state={{ ...code, error: code.error ?? ordering.problem('discount_code'), apply: changing(code.apply), remove: changing(code.remove) }} />
          {!free && <PaymentMethods choice={{ ...payment, choose: changing(payment.choose) }} error={ordering.problem('method_id')} />}
          <PriceSummary
            lines={[{ label: `${words.tab} اضافه (${words.words(price.quantity)})`, amount: quote?.base ?? price.before }, ...discountLines(quote?.discounts ?? price.discounts)]}
            total={total}
            before={quote?.base ?? price.before}
          />
          {/* Under the bill as a section's note sits under its card: 8px below it. «یکی دو تومان» only where prices show in full Toman. */}
          {!price.exact && quote === null && (
            <p className="text-hint -mt-3 px-4 text-caption">
              {showsFullToman(style) ? 'مبلغ دقیق تعداد دلخواه را فروشگاه حساب می‌کند و ممکن است یکی دو تومان کمتر باشد.' : 'مبلغ دقیق تعداد دلخواه را فروشگاه حساب می‌کند و ممکن است کمی کمتر باشد.'}
            </p>
          )}
        </>
      )}
      {/* Said with no amount picked too: the offer read again after a refusal may no longer sell the one that was. */}
      <OrderNotice ordering={ordering} fields={price === null ? [] : free ? FREE_SHOWN : SHOWN} />

      <MainAction
        text={total === undefined ? null : free ? 'دریافت رایگان' : `پرداخت ${formatPrice(total, style)}`}
        enabled={request !== null && !ordering.held}
        busy={ordering.busy}
        shine
        onClick={() => request !== null && ordering.send(request)}
      />
    </>
  )
}

/** An amount and what it costs: before the automatic discount, the discount as a line, and the price to pay. */
interface Priced {
  quantity: number
  before: string
  amount: string
  discounts: DiscountLine[]
  /** Whether `amount` is the shop's own figure (an option's, or a typed amount of traffic or time). */
  exact: boolean
  /** What `amount` comes to where the list writes its price in other currencies (`{}` for none); undefined: not known. */
  priced: Record<string, string> | undefined
}

/**
 * The price of the amount picked — an option's as the shop gave it; a typed one's as the shop works it out: one of the
 * options' amounts at that option's price, whatever the typed bounds (the shop prices it so), any other within them at
 * the unit price times it, less the discount's percent of that rounded down —, with what it comes to in its list's
 * currency (an option's `priced`; a typed amount's from the unit's, typedPriced()); null while the typed amount is none
 * of the offer.
 */
function priceOf(sale: StoreExtraOffer, amount: NonNullable<Amount>, typed: string): Priced | null {
  const line = (before: string, after: string): DiscountLine[] =>
    sale.discount === null || Number(before) <= Number(after)
      ? []
      : [{ source: sale.discount.source, label: sale.discount.label, amount: subtractAmounts(before, after), percent: sale.discount.percent }]
  const optionOf = (quantity: number): Priced | null => {
    const option = sale.options.find((candidate) => candidate.quantity === quantity)
    if (option === undefined) return null
    return { quantity: option.quantity, before: option.price, amount: option.offer_price, discounts: line(option.price, option.offer_price), exact: true, priced: option.priced }
  }
  if ('option' in amount) return optionOf(amount.option)
  const count = wholeNumberOf(typed)
  if (count === null) return null
  const offered = optionOf(count)
  if (offered !== null) return offered
  if (sale.custom === null || sale.price === null || count < sale.custom.min || count > sale.custom.max) return null
  const before = timesAmount(sale.price, count)
  const after = subtractAmounts(before, percentOfAmount(before, sale.discount?.percent ?? 0))

  return {
    quantity: count,
    before,
    amount: after,
    discounts: line(before, after),
    exact: sale.days === null,
    priced: typedPriced(sale.offer_priced, count, { discounted: sale.discount !== null, prorated: sale.days !== null }),
  }
}

/** An amount under its kind's own field: `gb`, `days` or `devices`. */
function quantityOf(field: KindWords['field'], quantity: number): { gb: number } | { days: number } | { devices: number } {
  return field === 'gb' ? { gb: quantity } : field === 'days' ? { days: quantity } : { devices: quantity }
}

/** The order of an extra, at its own address and in its own field. */
function send(id: number, request: ExtraRequest, key: string): Promise<StoreCheckoutResponse> {
  const { kind, quantity, rest } = request
  if (kind === 'traffic') return store.post(`/subscriptions/${id}/extra-traffic`, { gb: quantity, ...rest }, { idempotencyKey: key })
  if (kind === 'time') return store.post(`/subscriptions/${id}/extra-time`, { days: quantity, ...rest }, { idempotencyKey: key })

  return store.post(`/subscriptions/${id}/extra-devices`, { devices: quantity, ...rest }, { idempotencyKey: key })
}

function AmountTile({ picked, onPick, children }: { picked: boolean; onPick: () => void; children: ReactNode }) {
  return (
    <button
      type="button"
      role="radio"
      aria-checked={picked}
      onClick={() => {
        if (!picked) selection()
        onPick()
      }}
      className={cn(
        'card press flex min-h-20 flex-col items-start justify-center gap-1 p-4 text-start transition-shadow',
        // Picked, the card's lift and the accent's ring are drawn as one shadow (as parts/checkout/choice draws a card).
        picked && 'inset-ring-accent-text shadow-card inset-ring-2',
      )}
    >
      {children}
    </button>
  )
}
