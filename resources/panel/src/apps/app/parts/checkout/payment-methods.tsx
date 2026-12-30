import { useState } from 'react'
import { keepPreviousData, useQuery, type UseQueryResult } from '@tanstack/react-query'
import { CreditCard, Globe, Plus, Wallet, type LucideIcon } from 'lucide-react'
import { Link } from 'react-router'
import { coinWay, CURRENCY_NAMES, currencyAmount, formatPrice, methodAsks, priceBalance } from '@/apps/app/lib/prices'
import { keys } from '@/apps/app/lib/query'
import { useShop, useShownPriceStyle } from '@/apps/app/lib/session'
import { store } from '@/apps/app/lib/store'
import { Choices } from '@/apps/app/parts/checkout/choice'
import { tap } from '@/apps/app/telegram/haptics'
import { FieldError } from '@/apps/app/ui/fields'
import { Section } from '@/apps/app/ui/section'
import { FirstRead, Notice, Refusal, Skeleton } from '@/apps/app/ui/states'
import { ACCENT_FILL } from '@/apps/app/ui/visuals'
import type { GatewayKind, OwnOrderType, StorePaymentMethod, StorePaymentMethodsResponse, StoreWalletResponse } from '@/lib/api-types'
import { amountDraft } from '@/lib/format'
import { subtractAmounts } from '@/lib/money'

/*
 * How the customer pays an order: the ways the shop takes for that kind of order at its price (`GET /payment-methods`,
 * in the bot's order), each with what it means — the wallet with its balance and whether it covers the price (what it
 * can spend, `GET /wallet`: an agent's credit in it; a way to top it up when it falls short), a card transfer and its
 * receipt, an online gateway's page — and a way whose gateway asks in another currency than Toman (NOWPayments' dollars)
 * what it asks there for this order, «5.00 USD» (lib/prices' methodAsks(): the order's price as written exactly in that
 * currency, `priced`, else the Toman converted), or — no amount yet, or the order's `priced` not known (an extra's
 * amount typed under a discount: the pay screen says it) — the currency it asks in. The first way
 * that can pay is picked until the customer picks another. Every ordering screen uses the same choice:
 * `usePaymentChoice(kind, amount, priced)` reads it, <PaymentMethods> draws it, and `method` is what the order sends.
 */

/** The kinds of order a way to pay is asked for (`?for=`). */
type PaymentKind = OwnOrderType | 'wallet_topup'

interface PaymentChoice {
  /** The amount to pay, as `usePaymentChoice` was given it. */
  amount: string | null | undefined
  /**
   * What that amount comes to where its price is written exactly in other currencies (`priced`), by code — `{}` known
   * to be none —; undefined while it is not known (lib/prices' methodAsks()).
   */
  priced: Readonly<Record<string, string>> | undefined
  methods: UseQueryResult<StorePaymentMethodsResponse>
  /** The ways offered for this amount (the last answer's while the next is read). */
  list: StorePaymentMethod[]
  /** The customer's wallet, read while the wallet is among the ways; null until then. */
  wallet: StoreWalletResponse | null
  /** The way picked that can pay it — the customer's, else the first that can —; null while none can. */
  method: StorePaymentMethod | null
  /**
   * The way a free order names — the shop settles it with nothing taken, whatever way it names: the first that is no card
   * transfer, so the bot's phone rule never takes it for a card-to-card payment (its `card` moment); null while none is.
   */
  free: StorePaymentMethod | null
  /** The ways are read for this very amount (not the last one's while the next is read). */
  ready: boolean
  /** Whether a way can pay the amount: the wallet only while what it can spend covers it. */
  covers: (method: StorePaymentMethod) => boolean
  choose: (id: number) => void
}

/**
 * The ways to pay an order of `kind` at `amount` (after its discounts, Toman as the API writes it), and the customer's
 * pick. A free order (0) is asked at 0: every way switched on (or on the customer's allow list), whatever its bounds and
 * the customer's block list or account age — the shop settles it with nothing taken. `null`: every way of the kind the
 * customer may use, whatever its bounds (an amount not chosen yet); `undefined`: the order is not priced yet, and
 * nothing is read. `priced` is what the amount comes to in the currencies its price is written exactly in (a plan's, a
 * quote's `priced`; `{}` for none, as a top-up's): a way asked in one of them asks that. Left undefined — not known —, a
 * way in another currency says only which (methodAsks()).
 */
export function usePaymentChoice(kind: PaymentKind, amount: string | null | undefined, priced: Readonly<Record<string, string>> | undefined): PaymentChoice {
  const asked = amount === null || amount === undefined ? null : amountDraft(amount)
  const methods = useQuery({
    queryKey: [...keys.paymentMethods, kind, asked],
    queryFn: () => store.get<StorePaymentMethodsResponse>('/payment-methods', new URLSearchParams(asked === null ? { for: kind } : { for: kind, amount: asked })),
    enabled: amount !== undefined,
    placeholderData: keepPreviousData,
  })
  const list = methods.data?.methods ?? []
  const wallet = useQuery({ queryKey: keys.wallet, queryFn: () => store.get<StoreWalletResponse>('/wallet'), enabled: list.some((method) => method.kind === 'instant') })
  const [chosen, setChosen] = useState<number | null>(null)

  const covers = (method: StorePaymentMethod) => method.kind !== 'instant' || asked === null || wallet.data === undefined || Number(wallet.data.spendable) >= Number(amount)
  const method = list.find((candidate) => candidate.id === chosen && covers(candidate)) ?? list.find(covers) ?? null

  const free = list.find((candidate) => candidate.kind !== 'manual') ?? list[0] ?? null

  return { amount, priced, methods, list, wallet: wallet.data ?? null, method, free, ready: methods.data !== undefined && !methods.isPlaceholderData, covers, choose: setChosen }
}

/** Each kind of way: its icon, its square's colour and what it means. */
const KINDS: Record<GatewayKind, { icon: LucideIcon; tint: string; text: string }> = {
  instant: { icon: Wallet, tint: 'var(--app-success)', text: 'پرداخت فوری از موجودی' },
  manual: { icon: CreditCard, tint: ACCENT_FILL, text: 'واریز کارت به کارت و ارسال رسید' },
  online: { icon: Globe, tint: '#8b5cf6', text: 'پرداخت در درگاه آنلاین' },
}

/** A way of no kind the app knows (its driver gone): a card's look. */
const UNKNOWN = KINDS.manual

/** A card transfer while the shop confirms it from the bank's SMS (`shop.card_auto_confirmed`): no receipt to send. */
const AUTO_CONFIRMED = 'واریز کارت به کارت با تایید خودکار'

interface PaymentMethodsProps {
  choice: PaymentChoice
  /** The order's refusal of the way picked (its `method_id`). */
  error?: string
}

/** The ways to pay, as a list to pick one of. */
export function PaymentMethods({ choice, error }: PaymentMethodsProps) {
  const { methods, list, wallet, method, amount } = choice
  const autoConfirmed = useShop().data?.shop.card_auto_confirmed === true
  const style = useShownPriceStyle()

  // A read again that failed leaves the ways already read: the shop judges the one picked all the same.
  if (methods.data === undefined) {
    return (
      <Section title="روش پرداخت">
        <FirstRead of={methods}>
          <div className="flex flex-col gap-3 p-4" role="status" aria-label="در حال بارگذاری">
            <Skeleton className="rounded-control h-10" />
            <Skeleton className="rounded-control h-10" />
          </div>
        </FirstRead>
      </Section>
    )
  }
  // None offered — none takes this amount, or none is open to this customer (a method switched off, one their account is
  // too young for, or one support blocked them from): the refusal of the way they had picked stays said above it.
  if (list.length === 0) {
    return (
      <>
        {error !== undefined && <Refusal>{error}</Refusal>}
        <Notice tone="warning">الان روش پرداختی برای این سفارش نیست؛ مبلغ دیگری را امتحان کنید یا به پشتیبانی پیام بدهید.</Notice>
      </>
    )
  }

  return (
    <Section title="روش پرداخت">
      <Choices
        look="rows"
        label="روش پرداخت"
        value={method?.id ?? null}
        onChange={choice.choose}
        options={list.map((option) => {
          const { icon, tint, text } = option.kind === null ? UNKNOWN : KINDS[option.kind]
          const short = !choice.covers(option) && wallet !== null && typeof amount === 'string' ? subtractAmounts(amount, wallet.spendable) : null
          // Its gateway asked in another currency: what it asks there, on a line of its own — or, no amount known yet, in
          // what. The label has the row's whole width and is never cut: two ways may differ in its last word alone (the
          // network a coin is sent on).
          const asks = methodAsks(option, choice.priced)
          const coin = option.kind === 'online' ? coinWay(option.currency) : null
          const foreign = option.currency === 'IRT' || coin !== null ? null : CURRENCY_NAMES[option.currency]
          const said = option.kind === 'instant' && wallet !== null ? `موجودی: ${priceBalance(wallet.balance, style)}` : option.kind === 'manual' && autoConfirmed ? AUTO_CONFIRMED : (coin ?? text)

          return {
            value: option.id,
            title: option.label,
            detail:
              asks === null ? (
                `${said}${foreign === null ? '' : ` به ${foreign}`}`
              ) : (
                <>
                  {said}
                  <span className="text-text block text-body font-medium">
                    <bdi dir="ltr">{currencyAmount(asks, option.currency)}</bdi>
                  </span>
                </>
              ),
            icon,
            tint,
            disabled: short !== null,
            below: short !== null && <Shortfall short={short} />,
          }
        })}
      />
      {error !== undefined && <FieldError className="pb-3">{error}</FieldError>}
    </Section>
  )
}

/** Under a wallet that does not cover the amount — from where its row's words start (60px) —: by how much, and the way to top it up. */
function Shortfall({ short }: { short: string }) {
  const style = useShownPriceStyle()

  return (
    <div className="flex items-center justify-between gap-3 ps-15 pe-4 pb-3">
      <span className="text-footnote text-danger">موجودی کافی نیست؛ {formatPrice(short, style)} کم است.</span>
      <Link
        to="/wallet/top-up"
        onClick={() => tap()}
        className="press tap-target text-accent-text relative inline-flex h-8 shrink-0 items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--app-accent)_12%,transparent)] ps-2.5 pe-3 text-footnote leading-none font-semibold whitespace-nowrap"
      >
        <Plus aria-hidden className="size-4 shrink-0" />
        افزایش موجودی
      </Link>
    </div>
  )
}
