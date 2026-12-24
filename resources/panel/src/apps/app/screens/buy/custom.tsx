import { useMemo, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { LoaderCircle, MapPin, SlidersHorizontal } from 'lucide-react'
import { useNavigate } from 'react-router'
import { formatPrice, NO_PRICE } from '@/apps/app/lib/prices'
import { keys, onlyUnanswered, queryClient } from '@/apps/app/lib/query'
import { useShop, useShownPriceStyle } from '@/apps/app/lib/session'
import { fieldProblem, problemOf, store } from '@/apps/app/lib/store'
import { Choices } from '@/apps/app/parts/checkout/choice'
import { DiscountCodeField, useCarriedCode, type CodeState } from '@/apps/app/parts/checkout/discount-code'
import { OrderNotice, purchaseFields, repriced, useOrdering } from '@/apps/app/parts/checkout/ordering'
import { PaymentMethods, usePaymentChoice } from '@/apps/app/parts/checkout/payment-methods'
import { discountLines, PriceSummary } from '@/apps/app/parts/checkout/price-summary'
import { useSettled } from '@/apps/app/parts/checkout/settled'
import { Quantity } from '@/apps/app/screens/buy/parts/quantity'
import { asksName, BY_PATTERN, nameReady, nameRequest, ServiceNameField, type ServiceName } from '@/apps/app/screens/buy/parts/service-name'
import { Button, MainAction } from '@/apps/app/ui/button'
import { FieldError } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Row, Section } from '@/apps/app/ui/section'
import { Empty, FirstRead, LoadingBlocks, Notice, NotRefreshed } from '@/apps/app/ui/states'
import { Price } from '@/apps/app/ui/visuals'
import { ApiError } from '@/lib/api'
import type { PriceTier, StoreCustomOrderRequest, StoreCustomQuoteResponse, StoreCustomServices, StoreCustomServicesResponse } from '@/lib/api-types'
import { formatDays, formatDevices, formatGb } from '@/lib/format'
import { cn } from '@/lib/utils'

/*
 * «سرویس دلخواه» (`/buy/custom`): a service of the traffic and days the customer chooses, on one of the builder's
 * servers, with its devices (`GET /custom-services`). Each quantity moves on a slider or by the shop's amounts; the
 * customer's own price — their discount, and a code once they apply one — is quoted as they settle
 * (`POST /custom-services/quote`), with the rate each quantity is priced at and the cheaper one ahead. Pay sends
 * `POST /custom-services/orders` at the quote shown, as a plan's checkout does.
 */

/** How long a quantity rests before it is quoted. */
const SETTLE_MS = 350

export default function CustomScreen() {
  const navigate = useNavigate()
  const builder = useQuery({ queryKey: keys.customServices, queryFn: () => store.get<StoreCustomServicesResponse>('/custom-services') })

  // A read again that failed takes no checkout (nor what the customer chose in it) away.
  if (builder.data === undefined) {
    return (
      <Screen back title="سرویس دلخواه">
        <FirstRead of={builder}>
          <LoadingBlocks count={4} />
        </FirstRead>
      </Screen>
    )
  }
  if (!builder.data.custom_services.offered) {
    return (
      <Screen back title="سرویس دلخواه">
        <Empty
          icon={SlidersHorizontal}
          title="ساخت سرویس دلخواه الان در دسترس نیست"
          text={builder.data.custom_services.paused ?? 'از پلن‌های فروشگاه یکی را انتخاب کنید، یا کمی بعد دوباره سر بزنید.'}
          action={<Button onClick={() => navigate('/buy', { replace: true })}>دیدن پلن‌ها</Button>}
        />
      </Screen>
    )
  }

  return <Builder offer={builder.data.custom_services} />
}

/** What a quote is asked for. */
interface Wanted {
  gb: number
  days: number
  serverId: number | null
  code: string | null
}

/** A quote, and why the code sent with it did not hold (the price is then without it); the request it answers. */
interface Quoted {
  wanted: Wanted
  quote: StoreCustomQuoteResponse['quote']
  codeProblem: string | null
}

/** The rate a quantity is priced at (the last tier it reaches), and the next tier when it is cheaper. */
function ratesOf(tiers: readonly PriceTier[], value: number): { now: PriceTier | null; ahead: PriceTier | null } {
  const now = tiers.filter((tier) => tier.from <= value).at(-1) ?? null
  const ahead = tiers.find((tier) => tier.from > value) ?? null

  return { now, ahead: ahead !== null && now !== null && Number(ahead.price) < Number(now.price) ? ahead : null }
}

/** Whether two quotes are asked for the same. */
const same = (a: Wanted, b: Wanted): boolean => a.gb === b.gb && a.days === b.days && a.serverId === b.serverId && a.code === b.code

/** The code applied as the last quote took it — or why it did not —, while that quote was asked with it. */
function codeOf(answer: Quoted | undefined, code: string | null): Pick<CodeState, 'applied' | 'error'> {
  if (answer === undefined || code === null || answer.wanted.code !== code) return { applied: null }

  return answer.codeProblem === null ? { applied: { code, quote: answer.quote } } : { applied: null, error: answer.codeProblem }
}

function Builder({ offer }: { offer: StoreCustomServices }) {
  const { data: shop } = useShop()
  const style = useShownPriceStyle()
  const selling = shop?.shop.taking_orders ?? true
  const nameModes = shop?.shop.name_modes ?? []
  const [gb, setGb] = useState(() => offer.traffic.options[0] ?? offer.traffic.min)
  const [days, setDays] = useState(() => offer.days.options[0] ?? offer.days.min)
  const [pickedServer, setPickedServer] = useState<number | null>(null)
  // The one picked while the builder still sells on it, else its first — as a plan's checkout.
  const server = offer.servers.find((candidate) => candidate.id === pickedServer) ?? offer.servers[0] ?? null
  const serverId = server?.id ?? null
  const [name, setName] = useState<ServiceName>(BY_PATTERN)
  // The order's own code when it is built again («پرداخت دوباره»), quoted again with it.
  const carried = useCarriedCode()
  const [code, setCode] = useState<string | null>(carried)

  const now = useMemo<Wanted>(() => ({ gb, days, serverId, code }), [gb, days, serverId, code])
  const wanted = useSettled(now, SETTLE_MS)
  const quoted = useQuery({
    queryKey: [...keys.customServices, 'quote', wanted],
    queryFn: async (): Promise<Quoted> => {
      const base = { gb: wanted.gb, days: wanted.days, ...(wanted.serverId === null ? {} : { server_id: wanted.serverId }) }
      try {
        const { quote } = await store.post('/custom-services/quote', { ...base, ...(wanted.code === null ? {} : { discount_code: wanted.code }) })
        return { wanted, quote, codeProblem: null }
      } catch (error) {
        // A code that does not hold — or one too many tried this hour — is the code's refusal: the price stands without it.
        const refused = fieldProblem(error, 'discount_code') ?? (error instanceof ApiError && error.status === 429 ? problemOf(error) : undefined)
        if (wanted.code === null || refused === undefined) throw error
        const { quote } = await store.post('/custom-services/quote', base)
        return { wanted, quote, codeProblem: refused }
      }
    },
    placeholderData: keepPreviousData,
    // Each code that does not hold costs a try: asked again as the customer changes something, or when no answer came.
    refetchOnWindowFocus: false,
    refetchOnReconnect: onlyUnanswered,
    staleTime: 60_000,
  })
  const answer = quoted.data
  /** No price to show: its quote failed (why, and «تلاش دوباره», are said under the choices). */
  const unpriced = answer === undefined && quoted.isError
  // The quote of what the screen shows now — not the last one's while the next is asked.
  const current = answer !== undefined && !quoted.isPlaceholderData && !quoted.isFetching && same(answer.wanted, now) ? answer : null
  const free = answer !== undefined && Number(answer.quote.amount) === 0
  // The ways to pay the last price quoted: read again as a new price comes, never emptied while a slider moves.
  // A free one asked at 0: every way switched on, whatever the customer's rules on it — the shop settles it with nothing taken.
  // A way in the tiers' currency asks the price as written in it (the quote's `priced`).
  const payment = usePaymentChoice('purchase', answer === undefined ? undefined : answer.quote.amount, answer?.quote.priced)
  const method = free ? payment.free : payment.method

  const ordering = useOrdering(
    (body: StoreCustomOrderRequest, key) => store.post('/custom-services/orders', body, { idempotencyKey: key }),
    (error) => {
      if (repriced(error)) void quoted.refetch()
      // Its location gone, or its bounds moved, since they were read.
      else if (['server_id', 'gb', 'days'].some((field) => fieldProblem(error, field) !== undefined)) void queryClient.invalidateQueries({ queryKey: keys.customServices, exact: true })
      else if (fieldProblem(error, 'method_id') !== undefined) void payment.methods.refetch()
    },
  )
  const { changing } = ordering

  const quotedCode = codeOf(answer, code)
  const codeState: CodeState = {
    applied: quotedCode.applied,
    error: quotedCode.error ?? ordering.problem('discount_code'),
    // Checked while it waits for what it goes with to settle and while its quote is asked — not after a quote that failed.
    busy: code !== null && (quoted.isFetching || !same(wanted, now)),
    apply: changing((typed: string) => {
      if (typed === code) void quoted.refetch()
      else setCode(typed)
    }),
    remove: changing(() => setCode(null)),
  }

  const traffic = ratesOf(offer.traffic.tiers, gb)
  const term = ratesOf(offer.days.tiers, days)
  const ready = selling && current !== null && method !== null && nameReady(name) && (free || payment.ready) && !ordering.held

  const pay = () => {
    if (current === null || method === null) return
    ordering.send({
      gb: current.wanted.gb,
      days: current.wanted.days,
      ...(server === null ? {} : { server_id: server.id }),
      method_id: method.id,
      ...nameRequest(name),
      ...(codeState.applied === null ? {} : { discount_code: codeState.applied.code }),
      expected_amount: current.quote.amount,
    })
  }

  return (
    <Screen back title="سرویس دلخواه" subtitle="حجم و مدت را خودتان انتخاب کنید">
      <section className="card animate-rise flex flex-col items-center gap-1 p-5 text-center" aria-busy={current === null}>
        <span className="text-hint text-footnote">قیمت سرویس شما</span>
        {unpriced ? (
          <span className="text-hint text-display">{NO_PRICE}</span>
        ) : answer === undefined ? (
          <LoaderCircle aria-hidden className="text-hint my-2 size-6 animate-spin" />
        ) : (
          <Price amount={answer.quote.amount} before={answer.quote.base} className={cn('text-display transition-opacity', current === null && 'opacity-50')} />
        )}
        <span className="text-hint text-footnote">
          {formatGb(gb)} · {formatDays(days)} · {offer.devices > 0 ? formatDevices(offer.devices) : 'کاربر نامحدود'}
        </span>
      </section>

      {!selling && <Notice tone="warning">فعلا خرید ممکن نیست؛ کمی بعد دوباره سر بزنید.</Notice>}

      <Quantity
        label="حجم"
        value={gb}
        min={offer.traffic.min}
        max={offer.traffic.max}
        options={offer.traffic.options}
        format={formatGb}
        onChange={changing(setGb)}
        footer={
          traffic.now === null
            ? undefined
            : `هر گیگابایت ${formatPrice(traffic.now.price, style)}${traffic.ahead === null ? '' : ` · از ${formatGb(traffic.ahead.from)}، هر گیگابایت ${formatPrice(traffic.ahead.price, style)}`}`
        }
      />
      <Quantity
        label="مدت"
        value={days}
        min={offer.days.min}
        max={offer.days.max}
        options={offer.days.options}
        format={formatDays}
        onChange={changing(setDays)}
        footer={
          term.now === null
            ? undefined
            : `هر روز ${formatPrice(term.now.price, style)}${term.ahead === null ? '' : ` · از ${formatDays(term.ahead.from)}، هر روز ${formatPrice(term.ahead.price, style)}`}`
        }
      />

      {offer.servers.length > 1 ? (
        <Section title="لوکیشن" bare>
          <Choices
            label="لوکیشن"
            columns={2}
            value={serverId}
            onChange={changing(setPickedServer)}
            options={offer.servers.map((candidate) => ({ value: candidate.id, title: candidate.name, icon: MapPin }))}
          />
          {ordering.problem('server_id') !== undefined && <FieldError>{ordering.problem('server_id')}</FieldError>}
        </Section>
      ) : (
        server !== null && (
          <Section>
            <Row icon={MapPin} title="لوکیشن" value={server.name} />
          </Section>
        )
      )}

      <ServiceNameField modes={nameModes} value={name} onChange={changing(setName)} error={ordering.problem('client_name') ?? ordering.problem('name_mode')} />

      <DiscountCodeField state={codeState} />

      {!free && answer !== undefined && <PaymentMethods choice={{ ...payment, choose: changing(payment.choose) }} error={ordering.problem('method_id')} />}

      {answer !== undefined && (
        <PriceSummary
          lines={[
            { label: `حجم (${formatGb(answer.quote.gb)})`, amount: answer.quote.traffic_price },
            { label: `مدت (${formatDays(answer.quote.days)})`, amount: answer.quote.days_price },
            ...discountLines(answer.quote.discounts),
          ]}
          total={answer.quote.amount}
          before={answer.quote.base}
        />
      )}

      {quoted.data === undefined ? <FirstRead of={quoted}>{null}</FirstRead> : quoted.isError && <NotRefreshed of={quoted} />}

      <OrderNotice ordering={ordering} fields={purchaseFields({ locations: offer.servers.length, name: asksName(nameModes), free })} />

      {/* The last price quoted, held back until the quote of what is shown comes; none while there is no price to pay. */}
      <MainAction
        text={unpriced ? null : answer === undefined ? 'در حال محاسبه قیمت' : free ? 'دریافت رایگان' : `پرداخت ${formatPrice(answer.quote.amount, style)}`}
        shine
        enabled={ready}
        busy={ordering.busy}
        onClick={pay}
      />
    </Screen>
  )
}
