import { useCallback, useEffect, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Hammer, RefreshCcw, WifiOff } from 'lucide-react'
import { useLocation, useNavigate, useParams } from 'react-router'
import { countedWords, giftLines, giftPicks, giftsChip, RENEWAL_GIFTS, type GiftPicks } from '@/apps/app/lib/gifts'
import { formatPrice } from '@/apps/app/lib/prices'
import { keys, queryClient } from '@/apps/app/lib/query'
import { replacedGives, replacesQuestion } from '@/apps/app/lib/renewal'
import { useShownPriceStyle } from '@/apps/app/lib/session'
import { fieldProblem, problemOf, store } from '@/apps/app/lib/store'
import { Choices } from '@/apps/app/parts/checkout/choice'
import { DiscountCodeField, useDiscountCheck, type AppliedCode, type CodeContext } from '@/apps/app/parts/checkout/discount-code'
import { OrderNotice, regifted, repriced, useOrdering } from '@/apps/app/parts/checkout/ordering'
import { PaymentMethods, usePaymentChoice } from '@/apps/app/parts/checkout/payment-methods'
import { discountLines, PriceSummary } from '@/apps/app/parts/checkout/price-summary'
import { useSettled } from '@/apps/app/parts/checkout/settled'
import { GiftOffers } from '@/apps/app/parts/gifts'
import { serviceTitle, useService } from '@/apps/app/parts/service'
import { devicesWords, leftoverWords, serviceId, windowWords } from '@/apps/app/screens/services/parts/service'
import { confirmBox } from '@/apps/app/telegram/webapp'
import { Button, MainAction } from '@/apps/app/ui/button'
import { Chip, Field, TextInput } from '@/apps/app/ui/fields'
import { Screen } from '@/apps/app/ui/screen'
import { Fact, Section } from '@/apps/app/ui/section'
import { Empty, FirstRead, LoadingBlocks, Notice, NotRefreshed } from '@/apps/app/ui/states'
import { Badge, Price } from '@/apps/app/ui/visuals'
import { ApiError } from '@/lib/api'
import type {
  RenewalMethod,
  StoreCustomQuantity,
  StoreCustomServicesResponse,
  StorePlansResponse,
  StoreRenewal,
  StoreRenewalPlan,
  StoreRenewalPlansResponse,
  StoreRenewalRequest,
  StoreRenewalResponse,
  StoreSubscription,
} from '@/lib/api-types'
import { formatBytes, formatDays, formatDeadline, formatDevices, formatDuration, formatGb, formatNumber, UNLIMITED, wholeNumberOf } from '@/lib/format'
import { addAmounts } from '@/lib/money'
import { RENEWAL_METHOD } from '@/lib/statuses'

/*
 * «تمدید سرویس», early too: the renewal's preview (`GET …/renewal`) — on the service's own plan, or on a plan the customer
 * picks (`GET …/renewal-plans`, by category as the bot asks): for a service without one, or another of its server while
 * the shop lets plans change on renewal (its own plan first, picked to start with) — or a package they build —, the
 * shop's renewal methods to pick from when it offers several (each previewed again: what the service is left with
 * differs), the gifts that come with it («هدیه همراه تمدید»: the one picked previewed in what the service is left with),
 * what it replaces (a renewal bought whose period has not begun, its money not given back: said right under
 * what the service is left with, and asked once more on the pay tap — the pay button is Telegram's own, on screen
 * whether or not the warning was scrolled to), the price with a discount code, the way to pay, and the renewal sent with
 * its Idempotency-Key, the price, the gifts and what it replaces as shown (`POST …/renewal`) — then the payment screen. While the
 * shop's renewal window is closed, its words say from when. A service not renewed now says why in the shop's words, as
 * its preview refuses it (its plan's price in a currency without a rate now among them).
 */

/** What a service is renewed on when there is a pick: a plan of the list, or a package built. */
type Pick = { plan: number } | { gb: number; days: number } | null

/** What each renewal method does, under its name (RenewalMethod's words). */
const METHOD_WORDS: Record<RenewalMethod, string> = {
  extend: 'روزهای پلن به روزهای مانده و حجمش به حجم سرویس اضافه می‌شود.',
  reset_traffic: 'روزهای پلن به روزهای مانده اضافه می‌شود؛ حجم از نو شمرده می‌شود و حجم مانده از بین می‌رود.',
  reset_time: 'زمان از همین حالا از نو شروع می‌شود و روزهای مانده از بین می‌رود؛ حجم مانده به دوره جدید می‌رود.',
}

export default function RenewScreen() {
  const navigate = useNavigate()
  const id = serviceId(useParams().id)
  const query = useService(id)
  const service = query.data?.subscription
  const gone = Number.isNaN(id) || (query.error instanceof ApiError && query.error.status === 404)

  return (
    <Screen back title="تمدید سرویس" subtitle={service === undefined ? undefined : serviceTitle(service)}>
      {gone ? (
        <Empty icon={WifiOff} title="این سرویس در حساب شما نیست" text="شاید منتقل یا حذف شده باشد." action={<Button onClick={() => navigate('/services', { replace: true })}>سرویس‌های من</Button>} />
      ) : query.data === undefined ? (
        <FirstRead of={query}>
          <LoadingBlocks count={4} />
        </FirstRead>
      ) : query.data.subscription.renewable || query.data.subscription.picks_plan || query.data.subscription.plan_change ? (
        <Renewal service={query.data.subscription} />
      ) : (
        <NotRenewed id={query.data.subscription.id} />
      )}
    </Screen>
  )
}

/**
 * Why the service is not renewed now, as its preview refuses it (`GET …/renewal` on what it renews on by itself): its
 * refusal of the service itself, under `status`, in the shop's words — a plan whose price is in a currency without a
 * rate now says to try again a while later —; null until read, while not `asked`, when it is renewed, or for a refusal
 * of what was picked (`plan_id`: «pick a plan», which this screen does not offer here).
 */
function useRenewalRefusal(id: number, asked = true): string | null {
  const preview = useQuery({
    queryKey: [...keys.subscription(id), 'renewal', 'refusal'],
    queryFn: () => store.get<StoreRenewalResponse>(`/subscriptions/${id}/renewal`),
    enabled: asked,
  })

  return fieldProblem(preview.error, 'status') ?? null
}

/** A service not renewed now: why, in the shop's words (useRenewalRefusal()), and support's door. */
function NotRenewed({ id }: { id: number }) {
  const navigate = useNavigate()
  const why = useRenewalRefusal(id)

  return (
    <Empty
      icon={RefreshCcw}
      title="این سرویس الان تمدید نمی‌شود"
      text={why ?? 'اگر فکر می‌کنید باید تمدید شود، به پشتیبانی پیام بدهید.'}
      action={<Button onClick={() => navigate(`/support/new?subscription=${id}`)}>پیام به پشتیبانی</Button>}
    />
  )
}

/** The fields of `POST …/renewal` the screen shows a refusal under, beside their inputs. */
const SHOWN = ['method_id', 'discount_code'] as const

/** A free renewal asks no way to pay: a refusal of the one it names is the notice's, or nothing would show it. */
const FREE_SHOWN = ['discount_code'] as const

/**
 * What a renewal opens on: when there is a plan to pick, the plan of the order bought again (pay/parts/order-words'
 * orderAgain() hands it over in the address's state, with the gifts picked with it), else the service's own while it
 * renews on it; null for none.
 */
function usePickedFirst(service: StoreSubscription): { plan: Pick; gifts: GiftPicks } {
  const carried = useLocation().state as { planId?: number; picks?: GiftPicks } | null
  const plan = carried?.planId ?? (service.renewable ? service.plan?.id : undefined)

  return { plan: plan === undefined ? null : { plan }, gifts: carried?.picks ?? {} }
}

function Renewal({ service }: { service: StoreSubscription }) {
  const style = useShownPriceStyle()
  const id = service.id
  // A plan to pick for a service without one — or, while plans may change on renewal, its own or another of its server.
  const picking = service.picks_plan || service.plan_change
  const first = usePickedFirst(service)
  const [pick, setPick] = useState<Pick>(picking ? first.plan : null)
  const [method, setMethod] = useState<RenewalMethod | null>(null)
  const [picks, setPicks] = useState<GiftPicks>(first.gifts)
  // A package still being typed: what is previewed is the one before it, not to be paid for.
  const [typing, setTyping] = useState(false)
  const ready = !picking || pick !== null
  const picked = pick === null ? {} : 'plan' in pick ? { plan_id: pick.plan } : { gb: pick.gb, days: pick.days }

  // The gifts picked by hand, of whichever plan: the preview counts those it offers and passes over the rest.
  const chosen = Object.values(picks).join(',')
  const params = new URLSearchParams(
    Object.entries({ ...(method === null ? {} : { method }), ...picked, ...(chosen === '' ? {} : { gift_picks: chosen }) }).map(([name, value]) => [name, String(value)]),
  )
  const preview = useQuery({
    queryKey: [...keys.subscription(id), 'renewal', params.toString()],
    queryFn: () => store.get<StoreRenewalResponse>(`/subscriptions/${id}/renewal`, params),
    enabled: ready,
    placeholderData: keepPreviousData,
  })
  // The method picked is offered no more: back to the shop's own first, or nothing here could be picked again.
  if (method !== null && fieldProblem(preview.error, 'method') !== undefined) setMethod(null)
  const renewal = ready ? preview.data?.renewal : undefined
  // The preview is of what is picked now — kept so when reading it again fails: pay alone waits for that read then.
  const settled = renewal !== undefined && !preview.isPlaceholderData

  const check: CodeContext | null = renewal === undefined || !settled ? null : { for: 'renewal', subscription_id: id, method: renewal.method, ...picked }
  const code = useDiscountCheck(check)
  const amount = renewal === undefined ? undefined : (code.applied?.quote.amount ?? renewal.price)
  const free = amount !== undefined && Number(amount) === 0
  // What comes with it at the price it is paid: the code's quote's once one is applied (a percent of what is paid follows it).
  const gifts = code.applied?.quote.gifts ?? renewal?.gifts ?? []
  const giftPicked = giftPicks(gifts, picks)
  // A free renewal names a way to pay, asked at 0 — whatever its bounds and the customer's rules on it (no card transfer
  // while another is) —: the shop settles it with nothing taken. A way in another currency says what it asks as the
  // price is written there (`priced`): the code's quote's, else the preview's.
  const payment = usePaymentChoice('renewal', amount, code.applied === null ? renewal?.priced : code.applied.quote.priced)
  const way = free ? payment.free : payment.method
  const ordering = useOrdering(
    (body: StoreRenewalRequest, key) => store.post(`/subscriptions/${id}/renewal`, body, { idempotencyKey: key }),
    (error) => {
      if (repriced(error) || regifted(error)) {
        void preview.refetch()
        code.recheck()
      } else if (fieldProblem(error, 'method_id') !== undefined) {
        void payment.methods.refetch()
      } else {
        // Refused for the service or the plan — its window closed meanwhile, the plan gone, other renewals ahead than
        // the preview showed, or paid and its money in the wallet (a renewal ahead it did not show came first) —: the
        // service and its preview read again say how it stands now, and the balance with them.
        void queryClient.invalidateQueries({ queryKey: keys.subscription(id) })
        if (error instanceof ApiError && error.status === 409) {
          void queryClient.invalidateQueries({ queryKey: keys.me })
          void queryClient.invalidateQueries({ queryKey: keys.wallet })
        }
      }
    },
  )
  const { changing, dismiss } = ordering
  // Stable: the package picker hands its pick over from an effect.
  const choosePlan = useCallback(
    (next: Pick) => {
      dismiss()
      setPick(next)
    },
    [dismiss],
  )
  const body: StoreRenewalRequest | null =
    renewal === undefined || amount === undefined || way === null || typing || !settled || preview.isError || preview.isFetching || code.busy || !payment.ready
      ? null
      : {
          method_id: way.id,
          method: renewal.method,
          ...picked,
          ...(code.applied === null ? {} : { discount_code: code.applied.code }),
          ...(giftPicked.length === 0 ? {} : { gift_picks: giftPicked }),
          expected_amount: amount,
          expected_gifts: code.applied?.quote.gifts_key ?? renewal.gifts_key,
          ...(renewal.replaces === null ? {} : { expected_replaces: renewal.replaces.fingerprint }),
        }
  const opens = windowWords(service.renewal_window)
  // The preview's refusal is the shop's own word on why (its window among them): said once, in its words.
  const refused = preview.isError && preview.error instanceof ApiError && preview.error.status === 422
  // The renewal as the tap found it; one that replaces renewals ahead asks first, in a confirm box, what goes and that
  // its money is not given back — cancelled, nothing is sent.
  const pay = async () => {
    if (body === null) return
    const replaces = renewal?.replaces ?? null
    if (replaces !== null && !(await confirmBox(replacesQuestion(replaces)))) return
    ordering.send(body)
  }

  return (
    <>
      {opens !== null && !refused && <Notice tone="warning">{opens}</Notice>}

      {picking && <PlanPicker id={id} pick={pick} onPick={choosePlan} onTyping={setTyping} closed={opens !== null} />}

      {ready &&
        (refused ? (
          <Notice tone="warning">{problemOf(preview.error)}</Notice>
        ) : renewal === undefined ? (
          <FirstRead of={[preview]}>
            <LoadingBlocks count={3} />
          </FirstRead>
        ) : (
          <>
            {preview.isError && <NotRefreshed of={preview} />}
            {renewal.methods.length > 1 && (
              <Section title="روش تمدید">
                <Choices
                  look="rows"
                  label="روش تمدید"
                  value={method ?? renewal.method}
                  onChange={changing(setMethod)}
                  options={renewal.methods.map((choice) => ({ value: choice, title: RENEWAL_METHOD[choice], detail: METHOD_WORDS[choice] }))}
                />
              </Section>
            )}
            <GiftOffers title={RENEWAL_GIFTS} offers={gifts} picks={picks} onPick={changing(setPicks)} />
            <Summary renewal={renewal} picks={picks} />
            {renewal.replaces !== null && <ReplacesWarning replaces={renewal.replaces} />}
            <DiscountCodeField state={{ ...code, error: code.error ?? ordering.problem('discount_code'), apply: changing(code.apply), remove: changing(code.remove) }} />
            {!free && <PaymentMethods choice={{ ...payment, choose: changing(payment.choose) }} error={ordering.problem('method_id')} />}
            <Bill renewal={renewal} quote={code.applied?.quote ?? null} gifts={giftLines(gifts, picks)} />
            <OrderNotice ordering={ordering} fields={free ? FREE_SHOWN : SHOWN} conflictWarns />
          </>
        ))}

      <MainAction
        text={amount === undefined ? null : free ? 'دریافت رایگان' : `پرداخت ${formatPrice(amount, style)}`}
        enabled={body !== null && !ordering.held}
        busy={ordering.busy}
        shine
        onClick={() => void pay()}
      />
    </>
  )
}

/**
 * What the renewal replaces — the renewals of the service bought whose period has not begun —, said right under what the
 * service is left with («بعد از تمدید»), before anything further down: they go, the service keeping the period in use
 * and this renewal, and their money is not given back. The pay tap asks it again (lib/renewal's replacesQuestion()).
 */
function ReplacesWarning({ replaces }: { replaces: NonNullable<StoreRenewal['replaces']> }) {
  const several = replaces.count > 1
  const gives = replacedGives(replaces)

  return (
    <div role="note" className="animate-rise">
      <Notice tone="warning">
        <p className="font-semibold">{several ? 'این تمدید جایگزین تمدیدهای قبلی می‌شود' : 'این تمدید جایگزین تمدید قبلی می‌شود'}</p>
        <p className="mt-1">
          {several ? `${formatNumber(replaces.count)} تمدیدی` : 'تمدیدی'} که پیش‌تر برای این سرویس خریده‌اید و {several ? 'دوره‌شان' : 'دوره‌اش'} هنوز شروع نشده (
          {replaces.plans.map((plan, index) => (
            <span key={index}>
              {index > 0 && '، '}
              <bdi>{plan}</bdi>
            </span>
          ))}
          {gives !== '' && `؛ ${gives}`}) با این تمدید حذف {several ? 'می‌شوند' : 'می‌شود'} و سرویس دوره فعلی و همین تمدید را خواهد داشت. مبلغ {several ? 'آن‌ها' : 'آن'} برنمی‌گردد.
        </p>
      </Notice>
    </div>
  )
}

/** The renewal's bill: its price before its discounts, each discount (a code's once it holds), its gifts, and the amount to pay. */
function Bill({ renewal, quote, gifts }: { renewal: StoreRenewal; quote: AppliedCode['quote'] | null; gifts: ReturnType<typeof giftLines> }) {
  const discounts = quote?.discounts ?? renewal.discounts
  const base = quote?.base ?? renewal.discounts.reduce((sum, line) => addAmounts(sum, line.amount), renewal.price)
  const total = quote?.amount ?? renewal.price

  return <PriceSummary lines={[{ label: 'قیمت تمدید', amount: base }, ...discountLines(discounts)]} gifts={gifts} total={total} before={base} />
}

/**
 * What the renewal gives, and the service as it leaves it: its end, its traffic and its users, the gifts surely the
 * renewal's counted (said under it), and what of its traffic goes with this period.
 */
function Summary({ renewal, picks }: { renewal: StoreRenewal; picks: GiftPicks }) {
  const { plan, custom, after } = renewal
  const devices = plan?.devices ?? custom?.devices ?? 0
  const notes = [countedWords(renewal.gifts, picks), leftoverWords(after.traffic.remaining_bytes, after.next_period)].filter((note) => note !== null)

  return (
    <>
      <Section title="خلاصه تمدید">
        <Fact label="پلن">{plan?.name ?? 'سرویس دلخواه'}</Fact>
        <Fact label="مدت">{plan !== null ? formatDuration(plan.duration_hours) : formatDays(custom?.days ?? 0)}</Fact>
        <Fact label="حجم">{formatGb(plan?.traffic_gb ?? custom?.gb ?? 0)}</Fact>
        <Fact label="تعداد کاربر">{formatDevices(devices)}</Fact>
      </Section>
      {plan?.checkout_note && <Notice>{plan.checkout_note}</Notice>}
      <Section title="بعد از تمدید" footer={notes.length === 0 ? undefined : notes.join(' ')}>
        <Fact label="تاریخ اتمام">
          {after.term.duration_hours === 0
            ? UNLIMITED
            : after.term.awaits_first_use || after.term.expires_at === null
              ? `${formatDuration(after.term.duration_hours)} از اولین اتصال`
              : formatDeadline(after.term.expires_at)}
        </Fact>
        <Fact label="حجم باقی‌مانده">{after.traffic.limit_bytes === 0 ? UNLIMITED : formatBytes(after.traffic.remaining_bytes ?? 0)}</Fact>
        <Fact label="تعداد کاربر">{devicesWords(after.devices, after.next_devices)}</Fact>
      </Section>
    </>
  )
}

/** How long a typed GB or days rests before the package is previewed. */
const SETTLE_MS = 400

/** The plans' group key: a category's id, or none. */
const NONE = 'none'

/** The plan picker's row for a package built instead of a plan. */
const BUILD = 'build' as const

/**
 * The plans the service may be renewed on — for one without a plan, those of its server; for one with a plan, its own
 * («پلن فعلی», listed first) and the others it may change to —, by category — the categories to choose from first when
 * there are several, as the bot asks —, and the package to build instead while the shop's builder is offered. A plan
 * picked that is not among them (the plan of an order bought again, no longer offered) gives way to its own plan, or to
 * none, once they are read.
 */
function PlanPicker({ id, pick, onPick, onTyping, closed }: { id: number; pick: Pick; closed: boolean } & PackagePickerProps) {
  const plans = useQuery({ queryKey: [...keys.subscription(id), 'renewal-plans'], queryFn: () => store.get<StoreRenewalPlansResponse>(`/subscriptions/${id}/renewal-plans`) })
  const [category, setCategory] = useState<string | null>(null)
  const [building, setBuilding] = useState(false)
  const groups = new Map<string, StoreRenewalPlan[]>()
  for (const plan of plans.data?.plans ?? []) {
    const key = plan.category_id === null ? NONE : String(plan.category_id)
    groups.set(key, [...(groups.get(key) ?? []), plan])
  }
  const several = groups.size > 1
  // The categories' names: the catalogue's (`GET /plans`), read only when there are several to tell apart.
  const catalog = useQuery({ queryKey: keys.plans, queryFn: () => store.get<StorePlansResponse>('/plans'), enabled: several })
  const names = new Map((catalog.data?.groups ?? []).flatMap((group) => (group.category === null ? [] : [[String(group.category.id), group.category.name] as const])))
  const listed = plans.data?.plans
  // Nothing to pick while the window is open and nothing is picked: why, in the shop's words.
  const none = plans.data !== undefined && groups.size === 0 && !plans.data.custom_services && !closed && pick === null
  const why = useRenewalRefusal(id, none)
  const shown =
    category !== null && groups.has(category) ? category : pick !== null && 'plan' in pick ? (groupOf(listed ?? [], pick.plan) ?? [...groups.keys()][0] ?? null) : ([...groups.keys()][0] ?? null)

  useEffect(() => {
    // Its own plan in its place, when listed. An empty list keeps it: the preview then says why nothing may be renewed
    // now, in the shop's words.
    if (listed === undefined || listed.length === 0 || pick === null || !('plan' in pick) || listed.some((plan) => plan.id === pick.plan)) return
    const own = listed.find((plan) => plan.current)
    onPick(own === undefined ? null : { plan: own.id })
  }, [listed, pick, onPick])

  if (plans.data === undefined) {
    return (
      <FirstRead of={plans}>
        <LoadingBlocks count={2} />
      </FirstRead>
    )
  }
  // None while the renewal window is closed (its words above say from when), or while the plan picked first is previewed
  // (the preview's refusal says why).
  if (groups.size === 0 && !plans.data.custom_services) return none ? <Notice tone="warning">{why ?? 'فعلا پلنی برای تمدید این سرویس نداریم؛ به پشتیبانی پیام بدهید.'}</Notice> : null

  return (
    <>
      {several && (
        <div className="-mx-4 -my-1 flex [scrollbar-width:none] gap-2 overflow-x-auto px-4 py-1 [&::-webkit-scrollbar]:hidden" role="group" aria-label="دسته پلن‌ها">
          {[...groups.keys()].map((key, index) => (
            <Chip
              key={key}
              active={!building && key === shown}
              onClick={() => {
                setCategory(key)
                setBuilding(false)
                if (pick !== null && !('plan' in pick && groups.get(key)?.some((plan) => plan.id === pick.plan))) onPick(null)
              }}
            >
              {key === NONE ? 'سایر پلن‌ها' : (names.get(key) ?? `دسته ${formatNumber(index + 1)}`)}
            </Chip>
          ))}
        </div>
      )}
      <Section title="پلن تمدید" footer="سرویس روی پلنی که انتخاب می‌کنید تمدید می‌شود و از این به بعد همان پلن را دارد.">
        <Choices
          look="rows"
          label="پلن تمدید"
          value={building ? BUILD : pick !== null && 'plan' in pick ? pick.plan : null}
          onChange={(value) => {
            setBuilding(value === BUILD)
            onPick(value === BUILD ? null : { plan: value })
          }}
          options={[
            ...(shown === null ? [] : (groups.get(shown) ?? [])).map((plan) => ({
              value: plan.id,
              title: plan.current ? (
                <span className="inline-flex flex-wrap items-center gap-1.5">
                  <bdi>{plan.name}</bdi>
                  <Badge>پلن فعلی</Badge>
                </span>
              ) : (
                <bdi>{plan.name}</bdi>
              ),
              detail: [formatGb(plan.traffic_gb), formatDuration(plan.duration_hours), formatDevices(plan.devices), giftsChip(plan.gifts, RENEWAL_GIFTS)].filter((part) => part !== null).join(' · '),
              end: <Price amount={plan.renewal_price} before={plan.price} />,
            })),
            ...(plans.data.custom_services
              ? [
                  {
                    value: BUILD,
                    title: (
                      <span className="inline-flex items-center gap-1.5">
                        <Hammer aria-hidden className="text-accent-text size-4 shrink-0" />
                        تمدید با سرویس دلخواه
                      </span>
                    ),
                    detail: 'حجم و مدت را خودتان انتخاب کنید',
                  },
                ]
              : []),
          ]}
        />
      </Section>
      {building && <PackagePicker onPick={onPick} onTyping={onTyping} />}
    </>
  )
}

/** The group key of the category the plan of the list is filed under; undefined for one not listed. */
function groupOf(plans: StoreRenewalPlan[], id: number): string | undefined {
  const plan = plans.find((listed) => listed.id === id)

  return plan === undefined ? undefined : plan.category_id === null ? NONE : String(plan.category_id)
}

interface PackagePickerProps {
  /** Hears the pick; null while there is none. Stable: called from an effect. */
  onPick: (pick: Pick) => void
  /** Hears whether what is typed is not the pick yet (it has not rested). Stable, as `onPick` is. */
  onTyping: (typing: boolean) => void
}

/** A package to renew with: its GB and its days, each a button of the shop's or a number typed within the builder's bounds. */
function PackagePicker({ onPick, onTyping }: PackagePickerProps) {
  const builder = useQuery({ queryKey: keys.customServices, queryFn: () => store.get<StoreCustomServicesResponse>('/custom-services') })
  const [gb, setGb] = useState('')
  const [days, setDays] = useState('')
  const now = `${gb}|${days}`
  const typed = useSettled(now, SETTLE_MS)
  const typing = typed !== now
  const offer = builder.data?.custom_services

  useEffect(() => {
    onTyping(typing)

    return () => onTyping(false)
  }, [typing, onTyping])

  useEffect(() => {
    if (offer === undefined) return
    const [typedGb = '', typedDays = ''] = typed.split('|')
    const chosenGb = within(typedGb, offer.traffic)
    const chosenDays = within(typedDays, offer.days)
    onPick(chosenGb === null || chosenDays === null ? null : { gb: chosenGb, days: chosenDays })
  }, [typed, offer, onPick])

  if (builder.data === undefined) {
    return (
      <FirstRead of={builder}>
        <LoadingBlocks count={1} />
      </FirstRead>
    )
  }
  // Not `offered`: that is a new service's, which its servers may not take now; a renewal needs its prices alone.
  if (builder.data.custom_services.traffic.tiers.length === 0) return <Notice tone="warning">ساخت سرویس دلخواه الان در دسترس نیست.</Notice>

  return (
    <Section title="سرویس دلخواه">
      <div className="flex flex-col gap-4 p-4">
        <Quantity
          label="حجم (گیگابایت)"
          value={gb}
          onChange={setGb}
          quantity={builder.data.custom_services.traffic}
          words={(count) => `${formatNumber(count)} گیگ`}
          refusal={(min, max) => `حجم را عددی بین ${formatNumber(min)} تا ${formatNumber(max)} گیگابایت بنویسید.`}
        />
        <Quantity
          label="مدت (روز)"
          value={days}
          onChange={setDays}
          quantity={builder.data.custom_services.days}
          words={(count) => `${formatNumber(count)} روز`}
          refusal={(min, max) => `مدت را عددی بین ${formatNumber(min)} تا ${formatNumber(max)} روز بنویسید.`}
        />
      </div>
    </Section>
  )
}

/** A typed whole number within the quantity's bounds; null otherwise. */
function within(typed: string, quantity: StoreCustomQuantity): number | null {
  const count = wholeNumberOf(typed)

  return count !== null && count >= quantity.min && count <= quantity.max ? count : null
}

interface QuantityProps {
  label: string
  value: string
  onChange: (value: string) => void
  quantity: StoreCustomQuantity
  words: (count: number) => string
  refusal: (min: number, max: number) => string
}

function Quantity({ label, value, onChange, quantity, words, refusal }: QuantityProps) {
  const wrong = value.trim() !== '' && within(value, quantity) === null

  return (
    <Field label={label} hint={`از ${formatNumber(quantity.min)} تا ${formatNumber(quantity.max)}`} error={wrong ? refusal(quantity.min, quantity.max) : undefined}>
      {(fieldId) => (
        <div className="flex flex-col gap-2">
          {quantity.options.length > 0 && (
            <div className="flex flex-wrap gap-2">
              {quantity.options.map((option) => (
                <Chip key={option} active={wholeNumberOf(value) === option} onClick={() => onChange(String(option))}>
                  {words(option)}
                </Chip>
              ))}
            </div>
          )}
          <TextInput
            id={fieldId}
            ltr
            inputMode="numeric"
            className="bg-fill"
            value={value}
            invalid={wrong}
            placeholder={`${formatNumber(quantity.min)}–${formatNumber(quantity.max)}`}
            onChange={(event) => onChange(event.target.value)}
          />
        </div>
      )}
    </Field>
  )
}
