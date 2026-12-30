import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MapPin, PackageX } from 'lucide-react'
import { Link, useLocation, useNavigate, useParams } from 'react-router'
import { giftLines, giftPicks, giftsAt, type GiftPicks } from '@/apps/app/lib/gifts'
import { formatPrice } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { useShop, useShownPriceStyle } from '@/apps/app/lib/session'
import { fieldProblem, store } from '@/apps/app/lib/store'
import { gbPriceWords, IN_DEBT, isUsagePlan, offForWallet, SERVICE_OFF, serviceOffWords, shownGbPrice, STARTS_OFF, USAGE, USAGE_LINES, usageBuying } from '@/apps/app/lib/usage'
import { Choices } from '@/apps/app/parts/checkout/choice'
import { DiscountCodeField, useDiscountCheck, type AppliedCode } from '@/apps/app/parts/checkout/discount-code'
import { OrderNotice, purchaseFields, regifted, repriced, useOrdering } from '@/apps/app/parts/checkout/ordering'
import { PaymentMethods, usePaymentChoice } from '@/apps/app/parts/checkout/payment-methods'
import { discountLines, PriceSummary, type BillLine } from '@/apps/app/parts/checkout/price-summary'
import { GiftOffers } from '@/apps/app/parts/gifts'
import { serviceTitle, useActiveServices } from '@/apps/app/parts/service'
import { ownPrice, PlanDiscount, PlanFacts, PlanHeading } from '@/apps/app/screens/buy/parts/plan-card'
import { asksName, BY_PATTERN, nameReady, nameRequest, ServiceNameField, type ServiceName } from '@/apps/app/screens/buy/parts/service-name'
import { idOf } from '@/apps/app/screens/support/parts/words'
import { Button, MainAction } from '@/apps/app/ui/button'
import { FieldError } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Fact, Row, Section } from '@/apps/app/ui/section'
import { Empty, FirstRead, LoadingBlocks, Notice, Refusal } from '@/apps/app/ui/states'
import { ApiError } from '@/lib/api'
import type { StoreOrderRequest, StorePlan, StorePlanResponse, StorePlansResponse, StoreWalletResponse } from '@/lib/api-types'
import { subtractAmounts } from '@/lib/money'

/*
 * A plan's checkout (`/buy/plans/:id`): the plan read again for this customer (`GET /plans/{id}` — the catalogue's card
 * stands in meanwhile), its note, the location to buy it on (the catalogue's, when it was filtered by one), the
 * service's name while the shop lets the buyer choose, the gifts that come with it at that location and at the code's
 * price («هدیه همراه خرید»: one to pick where the shop lets them choose), a discount code, the way to pay (one in another currency saying
 * what it asks there: the plan's `priced`, or the code's quote's), and the bill. Pay sends `POST /orders` at the price
 * shown (`expected_amount`, a usage plan's `expected_gb_price` too) with the gifts shown (`expected_gifts`) — another
 * price or other gifts now are read again and said, to be confirmed, a pick still offered kept —,
 * with the attempt's Idempotency-Key, then opens the payment; a free plan — or a code that
 * takes it all — is taken with one button, by the first way to pay that is no card transfer. A plan refused for its
 * location — a location gone, its price's currency without a rate now — and gone from sale once read again says why, in
 * the shop's words. A usage plan («پرداخت به ازای مصرف») says its price per GB and what the wallet does for it, bills
 * its price as a creation fee, and is not bought while the wallet is in debt (`GET /wallet`) or another usage service of
 * the customer's is off for it (`GET /subscriptions`), as the shop refuses it: why, and the way to top up, said first.
 */

export default function PlanScreen() {
  // A plan's number as the address writes it: «0x1F» or «1e2» names no plan.
  const id = idOf(useParams().id) ?? 0
  const navigate = useNavigate()
  const known = id > 0
  // Why the order was refused at the plan's location, in the shop's words, and when the plan had last been read: what
  // the plan gone from sale says before the way on — unless it was read on sale since.
  const [refusal, setRefusal] = useState<{ why: string; read: number } | null>(null)
  const plan = useQuery({
    queryKey: [...keys.plans, id],
    queryFn: () => store.get<StorePlanResponse>(`/plans/${id}`),
    enabled: known,
    // The catalogue's card while the plan is read again: its prices and locations may have changed since.
    placeholderData: () => {
      const listed = queryClient
        .getQueryData<StorePlansResponse>(keys.plans)
        ?.groups.flatMap((group) => group.plans)
        .find((candidate) => candidate.id === id)
      return listed === undefined ? undefined : { plan: listed }
    },
  })

  if (!known || (plan.error instanceof ApiError && plan.error.status === 404)) {
    return (
      <Screen back>
        <Empty
          icon={PackageX}
          title="این پلن الان فروخته نمی‌شود"
          text={`${refusal !== null && refusal.read === plan.dataUpdatedAt ? `${refusal.why} ` : ''}پلن دیگری از فهرست انتخاب کنید.`}
          action={<Button onClick={() => navigate('/buy', { replace: true })}>دیدن پلن‌ها</Button>}
        />
      </Screen>
    )
  }
  if (plan.data === undefined) {
    return (
      <Screen back title="تکمیل خرید">
        <FirstRead of={plan}>
          <LoadingBlocks count={4} />
        </FirstRead>
      </Screen>
    )
  }

  return (
    <Checkout
      plan={plan.data.plan}
      fresh={!plan.isPlaceholderData && !plan.isFetching}
      reread={(why) => {
        setRefusal(why === undefined ? null : { why, read: plan.dataUpdatedAt })
        void plan.refetch()
      }}
    />
  )
}

interface CheckoutProps {
  plan: StorePlan
  /** The plan as the shop sells it now (not the catalogue's card, nor while it is read again). */
  fresh: boolean
  /** Read the plan again: its price, or its locations, changed — `why` the order was refused for it, if it was. */
  reread: (why?: string) => void
}

function Checkout({ plan, fresh, reread }: CheckoutProps) {
  // What the catalogue, or an order bought again, handed over: its location, the gifts picked with it.
  const carried = useLocation().state as { serverId?: number; picks?: GiftPicks } | null
  const { data: shop } = useShop()
  const style = useShownPriceStyle()
  const selling = shop?.shop.taking_orders ?? true
  const nameModes = shop?.shop.name_modes ?? []
  const [serverId, setServerId] = useState<number | null>(carried?.serverId ?? null)
  const [name, setName] = useState<ServiceName>(BY_PATTERN)
  const [picks, setPicks] = useState<GiftPicks>(carried?.picks ?? {})

  const server = plan.locations.find((location) => location.id === serverId) ?? plan.locations[0] ?? null
  const code = useDiscountCheck(server === null ? null : { for: 'purchase', plan_id: plan.id, server_id: server.id })
  const amount = code.applied?.quote.amount ?? plan.offer_price
  const free = Number(amount) === 0
  // What comes with it here, at the price it is paid: the code's quote's once one is applied (a percent of what is paid
  // follows it).
  const gifts = server === null ? [] : giftsAt(code.applied?.quote.gifts ?? plan.gifts, server.id)
  const giftsKey = code.applied?.quote.gifts_key ?? server?.gifts_key
  const picked = giftPicks(gifts, picks)
  // A free order names a way to pay, asked at 0 — whatever its bounds and the customer's rules on it (no card transfer
  // while another is) —: the shop settles it with nothing taken. A way in another currency asks the price as written in
  // it, when it is: the code's quote's, else the plan's.
  const payment = usePaymentChoice('purchase', amount, code.applied === null ? plan.priced : code.applied.quote.priced)
  const method = free ? payment.free : payment.method

  // A usage plan: the wallet pays its service as it is used — not bought while what it can pay is below zero or another
  // of the customer's is off for it (the shop refuses it), and made switched off while it pays for nothing (lib/usage's
  // usageBuying). One off past the first page of their services is the shop's refusal alone to say.
  const usage = isUsagePlan(plan)
  const wallet = useQuery({ queryKey: keys.wallet, queryFn: () => store.get<StoreWalletResponse>('/wallet'), enabled: usage })
  const services = useActiveServices(usage)
  const running = services.data?.subscriptions ?? []
  const buying = usage && wallet.data !== undefined ? usageBuying(wallet.data, running) : null
  const off = buying === 'service_off' ? offForWallet(running) : null
  // Why it is not bought now: the shop's own refusal of it, and the words that say it first.
  const kept =
    buying === 'debt' ? { refusal: IN_DEBT, words: IN_DEBT } : off !== null ? { refusal: SERVICE_OFF, words: serviceOffWords(serviceTitle(off), off.meter?.resume_amount ?? null, style) } : null

  const ordering = useOrdering(
    (body: StoreOrderRequest, key) => store.post('/orders', body, { idempotencyKey: key }),
    (error) => {
      if (repriced(error) || regifted(error)) {
        reread()
        code.recheck()
      } else if (fieldProblem(error, 'plan_id') !== undefined || fieldProblem(error, 'server_id') !== undefined) {
        // Refused at its location — gone, or the plan's currency without a rate now —: why, should it be gone from sale.
        reread(fieldProblem(error, 'server_id'))
      } else if (fieldProblem(error, 'method_id') !== undefined) {
        void payment.methods.refetch()
      } else if (usage) {
        // Refused for a debt the meter made, or a service it switched off, since they were read: read again, the notice
        // takes the refusal's place.
        void queryClient.invalidateQueries({ queryKey: keys.wallet })
        void queryClient.invalidateQueries({ queryKey: keys.subscriptions })
      }
    },
  )
  const { changing } = ordering

  const fields = purchaseFields({ locations: plan.locations.length, name: asksName(nameModes), free })
  const ready = selling && fresh && server !== null && method !== null && nameReady(name) && !code.busy && payment.ready && !ordering.held && kept === null

  const pay = () => {
    if (server === null || method === null) return
    ordering.send({
      plan_id: plan.id,
      server_id: server.id,
      method_id: method.id,
      ...nameRequest(name),
      ...(code.applied === null ? {} : { discount_code: code.applied.code }),
      ...(picked.length === 0 ? {} : { gift_picks: picked }),
      expected_amount: amount,
      ...shownGbPrice(plan),
      ...(giftsKey === undefined ? {} : { expected_gifts: giftsKey }),
    })
  }

  // Said once: under the plan — or, the order just refused for it, where its refusal stands, by the way to pay.
  const refusedForIt = kept !== null && ordering.notice(fields) === kept.refusal
  const topUpFirst = kept !== null && (
    <>
      {kept.words}{' '}
      <Link to="/wallet/top-up" className="font-semibold underline underline-offset-4">
        شارژ کیف پول
      </Link>
    </>
  )

  return (
    <Screen back title="تکمیل خرید">
      <section className="card animate-rise flex flex-col gap-4 p-4">
        <PlanHeading plan={plan} as="h2" full />
        <div className="flex flex-col gap-2">
          <PlanFacts plan={plan} />
          {plan.discount !== null && <PlanDiscount discount={plan.discount} />}
        </div>
      </section>

      {plan.checkout_note !== null && (
        <Notice>
          <p className="whitespace-pre-line">{plan.checkout_note}</p>
        </Notice>
      )}

      {usage && (
        <Section title={USAGE}>
          <Fact label="قیمت هر گیگابایت">{gbPriceWords(plan.gb_price, style)}</Fact>
          <ul className="list-row text-hint flex list-disc flex-col gap-1.5 py-3 ps-9 pe-4 text-footnote">
            {USAGE_LINES.map((line) => (
              <li key={line}>{line}</li>
            ))}
          </ul>
        </Section>
      )}
      {kept !== null && !refusedForIt && <Notice tone="danger">{topUpFirst}</Notice>}
      {buying === 'off' && <Notice>{STARTS_OFF}</Notice>}

      {!selling && <Notice tone="warning">فعلا خرید ممکن نیست؛ کمی بعد دوباره سر بزنید.</Notice>}

      {plan.locations.length > 1 ? (
        <Section title="لوکیشن" bare>
          <Choices
            label="لوکیشن"
            columns={2}
            value={server?.id ?? null}
            onChange={changing(setServerId)}
            options={plan.locations.map((location) => ({ value: location.id, title: location.name, icon: MapPin }))}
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

      <GiftOffers offers={gifts} picks={picks} onPick={changing(setPicks)} />

      {/* Nothing to take a code off: a plan free as it is, a usage plan made for free among them. */}
      {(Number(plan.offer_price) > 0 || code.applied !== null) && (
        <DiscountCodeField state={{ ...code, error: code.error ?? ordering.problem('discount_code'), apply: changing(code.apply), remove: changing(code.remove) }} />
      )}

      {!free && <PaymentMethods choice={{ ...payment, choose: changing(payment.choose) }} error={ordering.problem('method_id')} />}

      <PriceSummary lines={bill(plan, code.applied?.quote ?? null)} gifts={giftLines(gifts, picks)} total={amount} before={plan.price} />

      {refusedForIt ? <Refusal>{topUpFirst}</Refusal> : <OrderNotice ordering={ordering} fields={fields} />}

      <MainAction text={free ? (usage ? 'ساخت سرویس' : 'دریافت رایگان') : `پرداخت ${formatPrice(amount, style)}`} shine enabled={ready} busy={ordering.busy} onClick={pay} />
    </Screen>
  )
}

/**
 * The plan's bill: its price (struck through under the customer's own lower one) — a usage plan's creation fee —, each
 * discount, before the amount to pay.
 */
function bill(plan: StorePlan, quote: AppliedCode['quote'] | null): BillLine[] {
  const own = ownPrice(plan)
  const lines: BillLine[] = [{ label: isUsagePlan(plan) ? 'هزینه ساخت' : 'قیمت پلن', amount: plan.price, kind: own === null ? undefined : 'struck' }]
  if (own !== null) lines.push({ label: own.label, amount: own.amount })
  if (quote !== null) return [...lines, ...discountLines(quote.discounts)]

  const off = subtractAmounts(own?.amount ?? plan.price, plan.offer_price)
  if (plan.discount !== null && Number(off) > 0) lines.push({ label: plan.discount.label, amount: off, kind: 'off' })

  return lines
}
