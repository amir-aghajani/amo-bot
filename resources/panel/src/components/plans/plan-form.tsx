import { useEffect, useId, useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Coins, Package, PackagePlus, PowerOff, Server } from 'lucide-react'
import { toast } from 'sonner'
import { NameEmoji } from '@/components/bot-texts/name-emoji'
import { Callout } from '@/components/callout'
import { CurrencyPicker } from '@/components/currencies/currency-picker'
import { PriceField } from '@/components/currencies/price-field'
import { useCurrencies } from '@/components/currencies/use-currencies'
import { extraPricesAs, extraPricesDraft, extraPricesIn, extraPricesRead, extraPricesRequest, NO_EXTRA_PRICES, withoutPrices, type ListPricing } from '@/components/extras/draft'
import { Field, FieldGroup } from '@/components/field'
import { ChangedElsewhere, FormActions } from '@/components/form-footer'
import { StylePicker } from '@/components/keyboards/style-picker'
import { BUTTON_STYLES, styleOptions } from '@/components/keyboards/styles'
import { NoteInput } from '@/components/note-input'
import { PageTabs, tabPanel, type PageTab } from '@/components/page-tabs'
import { WalletOffNotice } from '@/components/payments/wallet-off-notice'
import { FixedPrices, fixedPricesDraft, fixedPricesProblem, fixedPricesRead, fixedPricesRequest, type FixedPriceDraft } from '@/components/plans/fixed-prices'
import { PLAN_EXTRAS, PlanExtras, type PlanExtrasValues } from '@/components/plans/plan-extras'
import { ServerEntries, type ServerEntryDraft } from '@/components/plans/server-entries'
import { PlanGifts } from '@/components/purchase-gifts/plan-gifts'
import { SwitchRow } from '@/components/switch-row'
import { TextLink } from '@/components/text-link'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { api } from '@/lib/api'
import type { ButtonStyle, CurrencyCode, CurrencyOption, InboundPackage, PlanBadge, PlanBilling, PlanRequest, PlanRow } from '@/lib/api-types'
import { useMainShop } from '@/lib/auth'
import { amountDraftIn, amountReadIn, perGbUnit, TOMAN, tomanNow } from '@/lib/currencies'
import { isolate } from '@/lib/direction'
import { decimalOf, formatNumber, MONEY_UNIT, wholeOf } from '@/lib/format'
import { PLAN_SERVICE } from '@/lib/limits'
import { planQuotaOf } from '@/lib/packages'
import { kindFixed, kindRequest, PLAN_KINDS } from '@/lib/plans'
import { botSettingsQuery, planOptionsQuery } from '@/lib/queries'
import { queryKeys } from '@/lib/query-keys'
import { PLAN_BADGE } from '@/lib/statuses'
import { trimmed } from '@/lib/use-form'
import { useRowForm } from '@/lib/use-row-form'

/** What a plan's term is typed in: days — a daily plan's, sent as days × 24 — or hours (an hourly plan's). */
type TermUnit = 'days' | 'hours'

/** How many buttons share the plan's button's row in the bot's plan list, as the choice holds it. */
type ButtonRow = '1' | '2' | '3'

/** A plan's term as the form types it: an amount of its unit, 0 for none. */
interface TermDraft {
  amount: string
  unit: TermUnit
}

type Values = {
  name: string
  /** The premium emoji the bot draws for the name's leading emoji; null — none. */
  emoji_id: string | null
  /** "" = no category. */
  category_id: string
  description: string
  price: string
  /** What a customer's first purchase costs, as typed; "" — none: everyone pays `price`. */
  first_purchase_price: string
  /** What an agent, or a customer of a «همکار» group, pays, as typed; "" — none. */
  agent_price: string
  /** What the bot's checkout of the plan says under it; "" — nothing. */
  checkout_note: string
  /** Its button's colour in the bot's plan list; null — the client's own. */
  button_style: ButtonStyle | null
  button_row: ButtonRow
  /** The label its card wears in the mini app and on the website; '' — none. */
  badge: PlanBadge | ''
  /** «زمانی» or «پرداخت به ازای مصرف»: picked on a new plan, fixed once an order or a service points at it. */
  billing: PlanBilling
  /** «قیمت هر گیگابایت» of a usage plan, as typed in `price_currency`; kept, unsent, for a plan by the term. */
  gb_price: string
  /** «ارز قیمت»: what `price` and the special prices — and the plan's own extras — are written in. Always sent. */
  price_currency: CurrencyCode
  /** «قیمت ثابت ارزی»: the regular price in other currencies, a row each. */
  fixed_prices: FixedPriceDraft[]
  /** The term as typed — the request's `duration_hours`, the name the server refuses it under. */
  duration_hours: TermDraft
  traffic_gb: string
  ip_limit: string
  servers: ServerEntryDraft[]
  is_active: boolean
  /** «در خرید»: in the purchase lists; off — a plan only renewed. */
  for_purchase: boolean
  /** «در تمدید»: renewed (its own services, and others switching to it); off — a plan only bought. */
  for_renewal: boolean
} & PlanExtrasValues

type Section = 'details' | 'quota' | 'servers' | 'extras'

/** Which section each field lives in, so a validation error can point at its tab — a price list's own (`extras.traffic_price`) by its head. */
const SECTION_OF: Record<string, Section> = {
  name: 'details',
  emoji_id: 'details',
  category_id: 'details',
  description: 'details',
  checkout_note: 'details',
  button_style: 'details',
  button_row: 'details',
  badge: 'details',
  is_active: 'details',
  for_purchase: 'details',
  for_renewal: 'details',
  billing: 'details',
  price_currency: 'quota',
  gb_price: 'quota',
  price: 'quota',
  first_purchase_price: 'quota',
  fixed_prices: 'quota',
  agent_price: 'quota',
  traffic_gb: 'quota',
  duration_hours: 'quota',
  ip_limit: 'quota',
  servers: 'servers',
  extras: 'extras',
}

/** The fields only a plan by the term's form has, and the one only a usage plan's: a refusal of one not on the form is not shown. */
const TERM_ONLY = new Set(['duration_hours', 'traffic_gb', 'for_purchase', 'for_renewal'])
const USAGE_ONLY = new Set(['gb_price'])

/** The section a field's error points at (SECTION_OF, by its head); the servers' for anything else. */
const sectionOf = (field: string): Section => SECTION_OF[field.split('.')[0] ?? ''] ?? 'servers'

const TERM_UNITS: PageTab<TermUnit>[] = [
  { value: 'days', label: 'روز' },
  { value: 'hours', label: 'ساعت' },
]

const HOURS_IN_DAY = 24

/** The badge choice's «بدون برچسب»: a select holds no blank value. */
const NO_BADGE = 'none'

/** A badge picked in the form, as the plan keeps it; '' — none — for anything else. */
function badgeOf(value: string): PlanBadge | '' {
  return Object.keys(PLAN_BADGE).find((badge): badge is PlanBadge => badge === value) ?? ''
}

const BUTTON_ROWS: PageTab<ButtonRow>[] = [
  { value: '1', label: 'یک ردیف کامل' },
  { value: '2', label: 'دو در ردیف' },
  { value: '3', label: 'سه در ردیف' },
]

/** A saved button row as the choice holds it — one it does not offer, a row of its own. */
function buttonRow(row: number | undefined): ButtonRow {
  return row === 2 ? '2' : row === 3 ? '3' : '1'
}

/** A currency the form names before the catalog is read: by its code — its scale the most any takes, the server says the rest. */
type CurrencyOf = (code: CurrencyCode) => CurrencyOption

/** A price typed as the request carries it: none (`null`) while blank, else as typed. */
function optionalPrice(typed: string): string | null {
  return typed.trim() === '' ? null : typed
}

/** A saved term as the form opens it, from its hours: whole days in days — none too, 0 days —, any other in hours. */
function termDraft(hours: number): TermDraft {
  return hours % HOURS_IN_DAY === 0 ? { amount: String(hours / HOURS_IN_DAY), unit: 'days' } : { amount: String(hours), unit: 'hours' }
}

/** The term in hours for the request: days × 24, or hours as they are; text that is no whole number goes as typed for the server to refuse. */
function termHours({ amount, unit }: TermDraft): string {
  const whole = wholeOf(amount)
  return whole === null ? amount.trim() : String(Number(whole) * (unit === 'days' ? HOURS_IN_DAY : 1))
}

/** The prices a plan's form types in its currency. */
type Prices = Pick<Values, 'price' | 'first_purchase_price' | 'agent_price' | 'gb_price'>

/** No price typed: a new plan's, or one whose written prices could not be read. */
const NO_PRICES: Prices = { price: '', first_purchase_price: '', agent_price: '', gb_price: '' }

/**
 * The plan's prices as their fields start from them: as written in its currency — a Toman plan's Toman whole, another
 * currency's `base_prices` as kept, never rounded. A plan in another currency whose written prices could not be read
 * (`base_prices` null) starts blank — never its Toman, which would be saved as that many units of the currency. A free
 * first purchase opens as 0; none, blank.
 */
function pricesDraft(plan: PlanRow | null): Prices {
  if (plan === null) return NO_PRICES
  const currency = plan.price_currency
  if (currency === TOMAN) {
    return {
      price: amountDraftIn(plan.price, currency),
      first_purchase_price: amountDraftIn(plan.first_purchase_price, currency),
      agent_price: amountDraftIn(plan.agent_price, currency),
      gb_price: amountDraftIn(plan.gb_price, currency),
    }
  }
  const written = plan.base_prices
  if (written === null) return NO_PRICES
  return { price: written.price, first_purchase_price: written.first_purchase_price ?? '', agent_price: written.agent_price ?? '', gb_price: written.gb_price ?? '' }
}

function initialValues(plan: PlanRow | null): Values {
  const extras = plan?.extras ?? null
  const currency = plan?.price_currency ?? TOMAN
  return {
    name: plan?.name ?? '',
    emoji_id: plan?.emoji_id ?? null,
    category_id: plan?.category ? String(plan.category.id) : '',
    description: plan?.description ?? '',
    billing: plan?.billing ?? 'term',
    price_currency: currency,
    ...pricesDraft(plan),
    fixed_prices: fixedPricesDraft(plan?.fixed_prices ?? {}),
    checkout_note: plan?.checkout_note ?? '',
    button_style: plan?.button_style ?? null,
    button_row: buttonRow(plan?.button_row),
    badge: plan?.badge ?? '',
    duration_hours: termDraft(plan?.duration_hours ?? 30 * HOURS_IN_DAY),
    traffic_gb: plan ? String(plan.traffic_gb) : '',
    ip_limit: String(plan?.ip_limit ?? 1),
    servers: plan?.servers.map((entry) => ({ server_id: entry.server.id, all_inbounds: entry.all_inbounds, inbound_ids: entry.all_inbounds ? [] : entry.inbounds.map((i) => i.id) })) ?? [],
    is_active: plan?.is_active ?? true,
    for_purchase: plan?.for_purchase ?? true,
    for_renewal: plan?.for_renewal ?? true,
    // Its own price list — in the plan's currency —, or one that sells nothing to start from: kept while the shop's
    // prices are chosen.
    extras: extras === null ? 'shop' : 'own',
    ...extraPricesAs(PLAN_EXTRAS, extras === null ? NO_EXTRA_PRICES : extraPricesDraft(extras, currency)),
  }
}

/**
 * The request: fields as typed, except the term (in hours), the optional prices, checkout note and badge (`null` while
 * blank), the button row (a number), the fixed prices (by currency, `null` for none) and the price list (`null` for the
 * shop's prices) — and, by its kind (lib/plans' kindRequest), a usage plan with none of what only a plan by the term
 * has. The currency is always sent: without it the server reads a foreign plan's prices as a form older than
 * currencies, and refuses them.
 */
function requestOf(values: Values): PlanRequest {
  const { name, category_id, description, price, traffic_gb, ip_limit, servers, is_active, for_purchase, for_renewal, button_style } = values
  const extras = values.extras === 'own' ? extraPricesRequest(extraPricesIn(PLAN_EXTRAS, values)) : null
  return kindRequest(values.billing, {
    name,
    emoji_id: values.emoji_id,
    category_id,
    description,
    price_currency: values.price_currency,
    price,
    fixed_prices: fixedPricesRequest(values.fixed_prices),
    first_purchase_price: optionalPrice(values.first_purchase_price),
    agent_price: optionalPrice(values.agent_price),
    checkout_note: values.checkout_note.trim() === '' ? null : values.checkout_note,
    button_style,
    button_row: Number(values.button_row),
    badge: values.badge === '' ? null : values.badge,
    duration_hours: termHours(values.duration_hours),
    traffic_gb,
    ip_limit,
    servers,
    is_active,
    for_purchase,
    for_renewal,
    extras,
    gb_price: optionalPrice(values.gb_price),
  })
}

/**
 * The form as the server reads it, for `dirty`: the request with prices compared as read in the plan's currency
 * («۵۰٬۰۰۰» = "50000", «۵٫۵» = "5.50") and the term in hours («۱ روز» = «۲۴ ساعت»).
 */
function readOf(values: Values, of: CurrencyOf): unknown {
  const currency = of(values.price_currency)
  return trimmed({
    ...requestOf(values),
    price: amountReadIn(values.price, currency),
    first_purchase_price: amountReadIn(values.first_purchase_price, currency),
    agent_price: amountReadIn(values.agent_price, currency),
    gb_price: values.billing === 'usage' ? amountReadIn(values.gb_price, perGbUnit(currency)) : null,
    fixed_prices: fixedPricesRead(values.fixed_prices, (code) => of(code).scale),
    extras: values.billing === 'term' && values.extras === 'own' ? extraPricesRead(extraPricesIn(PLAN_EXTRAS, values), currency) : null,
  })
}

const SECTIONS: Section[] = ['details', 'quota', 'servers', 'extras']

/** What a price field says: its line while nothing is typed, what 0 means, and what a price typed is for (after «= …؛»). */
interface PriceWords {
  hint: string
  zero: string
  says: string
}

/** A plan by the term's price: each purchase and renewal. */
const PRICE_WORDS: PriceWords = {
  hint: 'قیمت عادی پلن، برای هر خرید و تمدید؛ 0 = رایگان.',
  zero: 'رایگان، برای هر خرید و تمدید.',
  says: 'قیمت عادی پلن، برای هر خرید و تمدید.',
}

const FIRST_PURCHASE_WORDS: PriceWords = {
  hint: 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار این پلن را با این قیمت می‌خرد. باید کمتر از قیمت پلن باشد؛ 0 = خرید اول رایگان. تمدید همیشه با قیمت عادی است.',
  zero: 'خرید اول رایگان: مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار این پلن را رایگان می‌گیرد. تمدید همیشه با قیمت عادی است.',
  says: 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار این پلن را با این قیمت می‌خرد. باید کمتر از قیمت پلن باشد؛ تمدید همیشه با قیمت عادی است.',
}

/** The agent price, for those who pay it (`payers`). */
const agentPriceWords = (payers: string): PriceWords => ({
  hint: `${payers} این قیمت را می‌پردازند، در خرید و تمدید؛ باید کمتر از قیمت باشد. خالی یعنی ندارد.`,
  zero: `رایگان برای ${payers}، در خرید و تمدید.`,
  says: `${payers} این قیمت را می‌پردازند، در خرید و تمدید؛ باید کمتر از قیمت باشد.`,
})

/** A usage plan's price: «هزینه ساخت», once, as its service is bought; its usage is paid by the GB. */
const FEE_WORDS: PriceWords = {
  hint: 'یک بار، هنگام خرید سرویس؛ مصرف جدا با «قیمت هر گیگابایت» حساب می‌شود. 0 = ساخت رایگان.',
  zero: 'ساخت رایگان: مشتری فقط هزینه مصرف را از کیف پولش می‌پردازد.',
  says: 'یک بار، هنگام خرید سرویس؛ مصرف جدا حساب می‌شود.',
}

const FIRST_FEE_WORDS: PriceWords = {
  hint: 'مشتری‌ای که هنوز سرویسی از فروشگاه نخریده، اولین بار هزینه ساخت را با این قیمت می‌پردازد. باید کمتر از هزینه ساخت باشد؛ 0 = ساخت رایگان در خرید اول.',
  zero: 'ساخت رایگان برای مشتری‌ای که هنوز سرویسی از فروشگاه نخریده.',
  says: 'هزینه ساخت برای مشتری‌ای که هنوز سرویسی از فروشگاه نخریده؛ باید کمتر از هزینه ساخت باشد.',
}

const agentFeeWords = (payers: string): PriceWords => ({
  hint: `${payers} این هزینه ساخت را می‌پردازند؛ باید کمتر از هزینه ساخت باشد. خالی یعنی ندارد. قیمت هر گیگابایت برای آن‌ها هم همان است.`,
  zero: `ساخت رایگان برای ${payers}.`,
  says: `هزینه ساخت برای ${payers}؛ باید کمتر از هزینه ساخت باشد.`,
})

/** Where the shop's «پرداخت به ازای مصرف» rules are: whether its plans are sold at all. */
const PAYG_SETTINGS = '/bot-settings/payg'

interface PlanFormProps {
  /** The plan as the list has it now (useRowForm). */
  plan: PlanRow | null
  /** Where servers are added (the owner's servers page), for a shop without any; absent in a panel that adds none. */
  addServers?: string
  /** «نرخ ارز» (the owner's, the main shop's), where the rates are made; absent in a panel without it. */
  ratesPage?: string
  onSaved: (plan: PlanRow) => void
  onCancel: () => void
  /** The kind on the form, as it is picked (or reverted): the dialog's description follows a new plan's. */
  onKind?: (billing: PlanBilling) => void
}

/**
 * Create/edit form for one plan, in four tabs: details (its kind — «زمانی» or «پرداخت به ازای مصرف», fixed once an order
 * or a service points at it —, its checkout note, bot button and badge, its switch and where it is sold — in purchases,
 * in renewals or both), prices and quota (the currency its prices are written in, with the first-purchase and agent
 * prices and the fixed prices in other currencies, the term in days or hours), servers, and extras. A usage plan has its
 * price per GB and a creation fee (its price) instead, no term, no traffic, no renewals and no extras tab, and is sold
 * only on servers that switch a client off and on. A refused save jumps to the first tab with an error. The first
 * package picked on a package server sets the quota to the package's (still editable): a plan there must equal its
 * package, and another server's package that does not is the save's refusal.
 */
export function PlanForm({ plan, addServers, ratesPage, onSaved, onCancel, onKind }: PlanFormProps) {
  // An agent's shop sells the traffic it bought: a plan there must have some (the server refuses one without).
  const main = useMainShop()
  const agentShop = !main
  // Who pays the agent price: in an agent's shop, which has no agents, only the customers of its «همکار» groups.
  const agentPayers = agentShop ? 'مشتری‌های گروه‌های همکار' : 'نماینده‌ها و مشتری‌های گروه‌های همکار'
  const currencies = useCurrencies()
  const initial = initialValues(plan)
  // The fixed price a change of currency dropped — the one in the currency it changed to —, by its currency: back on the
  // form once the plan's currency is another again.
  const [dropped, setDropped] = useState<Partial<Record<CurrencyCode, FixedPriceDraft>>>({})
  const { values, set, patch, revert, errors, setErrors, error, formError, failure, busy, dirty, elsewhere, opened, submit, handleSubmit } = useRowForm<Values>(plan, initial, {
    list: queryKeys.plans,
    reads: (read) => readOf(read, currencies.of),
  })
  const [chosenSection, setSection] = useState<Section>('details')
  const tabs = useId()
  const term = values.duration_hours
  const usage = values.billing === 'usage'
  useEffect(() => onKind?.(values.billing), [values.billing, onKind])
  // A usage plan has no extras of its own: no tab for them — nor the extras shown, the kind turned back to usage (a
  // revert) while they were.
  const sections = usage ? SECTIONS.filter((s) => s !== 'extras') : SECTIONS
  const section = sections.includes(chosenSection) ? chosenSection : 'details'

  const options = useQuery(planOptionsQuery)
  // A usage plan is offered only while the shop sells them («پرداخت به ازای مصرف» in the bot settings), and the wallet
  // that pays for them is on: said on its form.
  const settings = useQuery({ ...botSettingsQuery, enabled: usage })

  // The plan's prices in Toman now: at its currency's pricing rate, up to the owner's step (PlanRepricer); its own
  // extras to whole Toman (SellingCurrencies::wholeToman()).
  const currency = currencies.of(values.price_currency)
  const foreign = currency.code !== TOMAN
  const step = foreign ? currencies.step : 1
  const priceToman = (amount: string) => (step === null ? null : tomanNow(amount, currency, step))
  const listPricing: ListPricing = { currency, toman: (amount) => tomanNow(amount, currency, 1), unread: !currencies.read }
  // «قیمت (تومان)», «قیمت (تتر)».
  const unitName = foreign ? currency.name : MONEY_UNIT
  // What each price is for: a plan by the term's, each purchase and renewal; a usage plan's, its one-time creation fee.
  const regular = usage ? FEE_WORDS : PRICE_WORDS
  const firstPurchase = usage ? FIRST_FEE_WORDS : FIRST_PURCHASE_WORDS
  const agentPrice = (usage ? agentFeeWords : agentPriceWords)(agentPayers)

  // Another currency: the prices typed were the old one's — emptied to be written in the new one (the server refuses
  // one sent as it was), a fixed price in it dropped; back to the plan's own, its prices as they were.
  const chooseCurrency = (code: CurrencyCode) => {
    if (code === values.price_currency) return
    const own = code === initial.price_currency
    const left = values.price_currency
    const parked = dropped[left]
    const leaving = values.fixed_prices.find((row) => row.currency === code)
    const kept = values.fixed_prices.filter((row) => row.currency !== code)
    // The one dropped for the currency left comes back, under a key of its own among the rows.
    const back = parked && !kept.some((row) => row.currency === left) ? [{ ...parked, id: Math.max(-1, ...kept.map((row) => row.id)) + 1 }] : []
    setDropped({ ...dropped, [left]: undefined, ...(leaving && { [code]: leaving }) })
    patch({
      price_currency: code,
      price: own ? initial.price : '',
      first_purchase_price: own ? initial.first_purchase_price : '',
      agent_price: own ? initial.agent_price : '',
      gb_price: own ? initial.gb_price : '',
      fixed_prices: [...kept, ...back],
      ...extraPricesAs(PLAN_EXTRAS, own ? extraPricesIn(PLAN_EXTRAS, initial) : withoutPrices(extraPricesIn(PLAN_EXTRAS, values))),
    })
  }

  // A refusal of the plan's own prices is not shown while the shop's are chosen, nor for a usage plan: the list is not on
  // the form then — nor is a field of the other kind, the kind changed since, nor the plan's last save (`updated_at`).
  const onForm = (field: string) => field !== 'updated_at' && ((!usage && values.extras === 'own') || !field.startsWith(PLAN_EXTRAS)) && !(usage ? TERM_ONLY : USAGE_ONLY).has(field)
  const sectionHasErrors = (s: Section) => Object.keys(errors).some((field) => sectionOf(field) === s && onForm(field))

  const save = handleSubmit(async () => {
    const problem = fixedPricesProblem(values.fixed_prices)
    if (problem !== undefined) {
      setErrors({ fixed_prices: [problem] })
      setSection('quota')
      return
    }
    const data = await submit(() => (plan ? api.put(`/plans/${plan.id}`, { ...requestOf(values), ...opened }) : api.post('/plans', requestOf(values))), {
      // A refused save lands on the first section that has something to fix.
      onInvalid: (refused) => {
        const first = sections.find((s) => Object.keys(refused).some((field) => field !== 'updated_at' && sectionOf(field) === s))
        if (first) setSection(first)
      },
    })
    if (data) {
      toast.success(plan ? 'پلن ذخیره شد' : 'پلن اضافه شد')
      onSaved(data.plan)
    }
  })

  // The quota a package pairs with, said when it changed what was typed.
  const followPackage = (terms: InboundPackage) => {
    const quota = planQuotaOf(terms)
    const days: TermDraft = { amount: quota.days, unit: 'days' }
    if (termHours(days) === termHours(values.duration_hours) && quota.traffic_gb === values.traffic_gb.trim() && quota.ip_limit === values.ip_limit.trim()) return
    patch({ traffic_gb: quota.traffic_gb, duration_hours: days, ip_limit: quota.ip_limit })
    toast.info(`حجم، مدت و تعداد کاربر پلن مثل پکیج «${isolate(terms.title)}» شد.`)
  }

  const tab = (value: Section, label: string, icon: PageTab<Section>['icon']): PageTab<Section> => ({
    value,
    icon,
    label: (
      <span className="inline-flex items-center gap-1.5">
        {label}
        {sectionHasErrors(value) && (
          <>
            <span aria-hidden className="size-1.5 rounded-full bg-danger" />
            <span className="sr-only">(دارای خطا)</span>
          </>
        )}
      </span>
    ),
  })

  // Every section stays mounted, its drafts kept, and only the one shown is laid out: each tab is as long as its own. The
  // dialog (`tall`) keeps its height whichever is shown, so a tab never moves under the pointer that pressed it.
  const panel = (value: Section, children: ReactNode) => (
    <div {...tabPanel(tabs, value)} hidden={section !== value} className="grid content-start gap-5">
      {children}
    </div>
  )

  return (
    // In its tall dialog the form fills it: the actions at its foot whichever tab is shown.
    <form onSubmit={save} noValidate className="flex grow flex-col gap-5">
      <PageTabs
        id={tabs}
        value={section}
        onChange={setSection}
        tabs={[tab('details', 'مشخصات', Package), tab('quota', usage ? 'قیمت' : 'قیمت و سهمیه', Coins), tab('servers', 'سرورها', Server), ...(usage ? [] : [tab('extras', 'خرید اضافه', PackagePlus)])]}
        aria-label="بخش‌های پلن"
      />

      <div className="grow">
        {panel(
          'details',
          <>
            <Field id="plan_name" label="نام پلن" error={error('name')} hint="همان‌طور که مشتری در ربات می‌بیند.">
              <Input value={values.name} onChange={(e) => set('name', e.target.value)} placeholder="یک‌ماهه ۳۰ گیگ" autoFocus={!plan} />
            </Field>
            <NameEmoji id="plan_emoji_picker" name={values.name} emojiId={values.emoji_id} error={error('emoji_id')} onChange={patch} />

            <PlanKind plan={plan} value={values.billing} onChange={(billing) => set('billing', billing)} error={error('billing')} agentShop={agentShop} />
            {usage && settings.data?.settings.payg_enabled === true && <WalletOffNotice />}
            {usage && settings.data?.settings.payg_enabled === false && (
              <Callout tone="warning" icon={PowerOff}>
                فروش پلن‌های «پرداخت به ازای مصرف» در{' '}
                <TextLink to={PAYG_SETTINGS} inline>
                  تنظیمات ربات
                </TextLink>{' '}
                خاموش است؛ تا روشن نشود، این پلن به مشتری پیشنهاد نمی‌شود. سرویس‌هایی که قبلا ساخته شده‌اند مثل قبل حساب می‌شوند.
              </Callout>
            )}

            <Field
              id="plan_category"
              label="دسته"
              optional
              error={error('category_id')}
              hint={
                options.data && options.data.categories.length === 0
                  ? 'هنوز دسته‌ای ندارید؛ از بخش «دسته‌بندی‌ها» بسازید.'
                  : 'تا وقتی دسته فعالی هست، مشتری در ربات اول دسته را انتخاب می‌کند؛ پلن بی‌دسته زیر «سایر پلن‌ها» می‌آید.'
              }
            >
              {(control) => (
                <Select value={values.category_id || 'none'} onValueChange={(value) => set('category_id', value === 'none' ? '' : value)}>
                  <SelectTrigger {...control} className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="none">بدون دسته</SelectItem>
                    {options.data?.categories.map((category) => (
                      <SelectItem key={category.id} value={String(category.id)}>
                        <bdi>{category.name}</bdi>
                        {!category.is_active && <span className="text-muted-foreground"> (غیرفعال)</span>}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </Field>

            <Field id="plan_description" label="توضیحات" optional error={error('description')} hint="زیر نام پلن نمایش داده می‌شود؛ مثلا برای چه کسی مناسب است.">
              <Textarea rows={3} value={values.description} onChange={(e) => set('description', e.target.value)} />
            </Field>

            <Field id="plan_checkout_note" label="یادداشت پیش‌فاکتور" optional error={error('checkout_note')} hint="زیر پیش‌فاکتور خرید و تمدید این پلن در ربات نشان داده می‌شود.">
              <NoteInput rows={2} max={PLAN_SERVICE.CHECKOUT_NOTE_MAX} value={values.checkout_note} onChange={(e) => set('checkout_note', e.target.value)} />
            </Field>

            <PlanButton values={values} set={set} error={error} />

            <Field id="plan_badge" label="برچسب" optional error={error('badge')} hint="روی کارت پلن در مینی‌اپ و وب‌سایت؛ مثلا پلنی که بیشتر از همه فروخته می‌شود.">
              {(control) => (
                <Select value={values.badge || NO_BADGE} onValueChange={(value) => set('badge', badgeOf(value))}>
                  <SelectTrigger {...control} className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value={NO_BADGE}>بدون برچسب</SelectItem>
                    {Object.entries(PLAN_BADGE).map(([badge, label]) => (
                      <SelectItem key={badge} value={badge}>
                        {label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              )}
            </Field>

            <SwitchRow
              label="فعال"
              hint={
                usage
                  ? 'پلن غیرفعال به مشتری تازه پیشنهاد نمی‌شود؛ سرویس‌های قبلی مثل قبل کار می‌کنند و هزینه مصرفشان برداشته می‌شود.'
                  : 'پلن غیرفعال به مشتری تازه پیشنهاد نمی‌شود؛ اشتراک‌های قبلی سر جایشان می‌مانند و تا وقتی «در تمدید» روشن است با همین پلن تمدید می‌شوند.'
              }
              checked={values.is_active}
              onCheckedChange={(checked) => set('is_active', checked)}
              error={error('is_active')}
            />

            {/* A usage plan is only bought: never renewed, always in purchases. */}
            {!usage && <SoldIn values={values} patch={patch} error={error} />}

            {/* No gift comes with a usage plan, one being made of it too. */}
            {plan && !usage && (
              <PlanGifts
                plan={plan}
                categoryId={values.category_id === '' ? null : Number(values.category_id)}
                servers={values.servers.flatMap(({ server_id: id }) => options.data?.servers.find((server) => server.id === id) ?? plan.servers.find((entry) => entry.server.id === id) ?? [])}
              />
            )}
          </>,
        )}

        {panel(
          'quota',
          <>
            <CurrencyPicker
              id="plan_price_currency"
              label="ارز قیمت"
              value={values.price_currency}
              onChange={chooseCurrency}
              saved={initial.price_currency}
              currencies={currencies.list}
              chosen={currency}
              error={error('price_currency')}
              hint={
                <>
                  {foreign
                    ? `قیمت‌ها به ${currency.name} نوشته می‌شوند و مشتری به تومان می‌پردازد: تومان آن‌ها با نرخ فعلی${currencies.step === null ? '' : `، گرد به بالا تا ${formatNumber(currencies.step)} تومان،`} حساب می‌شود و با تغییر نرخ خودکار به‌روز می‌شود؛ تا نرخ آماده نباشد پلن فروخته نمی‌شود.`
                    : 'قیمت‌ها به تومان است؛ برای قیمت به دلار، تتر یا ارز دیگری، آن ارز را اینجا انتخاب کنید.'}{' '}
                  {values.price_currency !== initial.price_currency && 'با عوض کردن ارز، قیمت‌ها پاک شدند: آن‌ها را به ارز تازه بنویسید؛ همان عددهای قبلی پذیرفته نمی‌شوند.'}{' '}
                  {ratesPage !== undefined && main && (
                    <TextLink to={ratesPage} inline>
                      نرخ‌ها در «نرخ ارز»
                    </TextLink>
                  )}
                </>
              }
            />

            {/* Each in the plan's currency — Toman whole, another at most its decimals —; under each, what it comes to in
                Toman now, with what the price is for — and what customers see of it. A usage plan's price per GB first:
                with more decimals (perGbUnit), its Toman whole, never the owner's step. */}
            <div className="grid gap-5 sm:grid-cols-2">
              {usage && (
                <PriceField
                  id="plan_gb_price"
                  customerSees
                  label={`قیمت هر گیگابایت (${unitName})`}
                  value={values.gb_price}
                  onChange={(price) => set('gb_price', price)}
                  currency={perGbUnit(currency)}
                  toman={listPricing.toman}
                  unread={!currencies.read}
                  error={error('gb_price')}
                  placeholder={foreign ? '0.05' : '3000'}
                  hint={`آنچه کیف پول مشتری برای هر گیگابایت مصرف سرویس می‌پردازد؛ برای همه مشتری‌ها یکی است.${foreign ? ` حداکثر با ${formatNumber(perGbUnit(currency).scale)} رقم اعشار؛ تومان آن با نرخ فعلی، گرد به بالا تا تومان کامل، حساب می‌شود.` : ''}`}
                  says={(comes) => `${comes}؛ برای هر گیگابایت مصرف، از کیف پول مشتری. برای همه مشتری‌ها یکی است.`}
                />
              )}
              <PriceField
                id="plan_price"
                customerSees
                label={`${usage ? 'هزینه ساخت' : 'قیمت'} (${unitName})`}
                optional={usage}
                value={values.price}
                onChange={(price) => set('price', price)}
                currency={currency}
                toman={priceToman}
                unread={!currencies.read}
                error={error('price')}
                placeholder={foreign ? '5.00' : usage ? '0' : '120000'}
                hint={regular.hint}
                zero={regular.zero}
                says={(comes) => `${comes}؛ ${regular.says}`}
              />
              <PriceField
                id="plan_first_purchase_price"
                customerSees
                label={`${usage ? 'هزینه ساخت خرید اول' : 'قیمت خرید اول'} (${unitName})`}
                optional
                value={values.first_purchase_price}
                onChange={(price) => set('first_purchase_price', price)}
                currency={currency}
                toman={priceToman}
                unread={!currencies.read}
                error={error('first_purchase_price')}
                hint={firstPurchase.hint}
                zero={firstPurchase.zero}
                says={(comes) => `${comes}؛ ${firstPurchase.says}`}
              />
              <PriceField
                id="plan_agent_price"
                customerSees
                label={`${usage ? 'هزینه ساخت نماینده' : 'قیمت نماینده'} (${unitName})`}
                optional
                value={values.agent_price}
                onChange={(price) => set('agent_price', price)}
                currency={currency}
                toman={priceToman}
                unread={!currencies.read}
                error={error('agent_price')}
                hint={agentPrice.hint}
                zero={agentPrice.zero}
                says={(comes) => `${comes}؛ ${agentPrice.says}`}
              />
            </div>

            <FixedPrices
              rows={values.fixed_prices}
              onChange={(rows) => set('fixed_prices', rows)}
              own={values.price_currency}
              currencies={currencies.list}
              of={currencies.of}
              error={error('fixed_prices')}
              rowError={(code) => error(`fixed_prices.${code}`)}
            />

            {usage ? (
              <>
                <Field id="plan_devices" label="تعداد کاربر" error={error('ip_limit')} hint="0 = نامحدود">
                  <Input dir="ltr" inputMode="numeric" value={values.ip_limit} onChange={(e) => set('ip_limit', e.target.value)} placeholder="1" className="sm:max-w-40" />
                </Field>
                <p className="text-footnote leading-relaxed text-muted-foreground">
                  سرویس این پلن روی پنل سقف حجم و تاریخ پایان ندارد: مصرفش به‌طور پیش‌فرض هر دقیقه از پنل خوانده و با «قیمت هر گیگابایت» از کیف پول مشتری برداشته می‌شود. وقتی موجودی تمام شود سرویس روی
                  پنل خاموش می‌شود (حذف نمی‌شود) و بعد از شارژ کیف پول دوباره روشن؛ مصرف بین دو بار خواندن بعدا حساب می‌شود و ممکن است کیف پول کمی بدهکار شود.
                  {agentShop && ' هر گیگابایتی که سرویس مصرف کند از حجم نمایندگی هم کم می‌شود؛ وقتی حجم نمایندگی تمام شود، سرویس‌های این پلن خاموش می‌شوند.'} تعداد کاربر یعنی چند اتصال هم‌زمان مجاز
                  است.
                </p>
              </>
            ) : (
              <>
                <div className="grid gap-5 sm:grid-cols-3">
                  <Field
                    id="plan_traffic"
                    label="حجم (گیگابایت)"
                    error={error('traffic_gb')}
                    hint={agentShop ? 'الزامی؛ هر فروش و تمدید این پلن همین حجم را از حجم نمایندگی کم می‌کند.' : '0 = نامحدود'}
                  >
                    <Input dir="ltr" inputMode="decimal" value={values.traffic_gb} onChange={(e) => set('traffic_gb', e.target.value)} placeholder="30" />
                  </Field>
                  <Field id="plan_duration" label="مدت اعتبار" error={error('duration_hours')} hint={`0 = نامحدود؛ ${term.unit === 'days' ? 'روزها' : 'ساعت‌ها'} از اولین اتصال مشتری شمرده می‌شوند.`}>
                    {(control) => (
                      // The amount and its unit are one field: either changed, its refusal goes — the term is being fixed.
                      <div className="grid grid-cols-[1fr_auto] items-center gap-3">
                        <Input
                          {...control}
                          dir="ltr"
                          inputMode="numeric"
                          value={term.amount}
                          onChange={(e) => set('duration_hours', { ...term, amount: e.target.value })}
                          placeholder={term.unit === 'days' ? '30' : '1'}
                        />
                        <PageTabs
                          as="choice"
                          size="sm"
                          className="w-fit"
                          aria-label="واحد مدت اعتبار"
                          value={term.unit}
                          tabs={TERM_UNITS}
                          onChange={(unit) => set('duration_hours', { ...term, unit })}
                        />
                      </div>
                    )}
                  </Field>
                  <Field id="plan_devices" label="تعداد کاربر" error={error('ip_limit')} hint="0 = نامحدود">
                    <Input dir="ltr" inputMode="numeric" value={values.ip_limit} onChange={(e) => set('ip_limit', e.target.value)} placeholder="1" />
                  </Field>
                </div>

                <p className="text-footnote leading-relaxed text-muted-foreground">
                  حجم و مدت روی پنل اعمال می‌شوند و با پایان هر کدام اشتراک منقضی می‌شود؛ تعداد کاربر یعنی چند اتصال هم‌زمان مجاز است.
                </p>
              </>
            )}
          </>,
        )}

        {panel(
          'servers',
          <ServerEntries
            entries={values.servers}
            onChange={(servers) => set('servers', servers)}
            options={options}
            errors={errors.servers}
            addServers={addServers}
            onFirstPackage={followPackage}
            usage={usage}
            limited={!usage && Number(decimalOf(values.traffic_gb) ?? 0) > 0}
          />,
        )}

        {/* Kept mounted for a usage plan too — its draft waits for a switch back —, never shown: no tab leads to it. */}
        {panel('extras', <PlanExtras form={{ values, patch, error }} shown={!usage && section === 'extras'} listPricing={listPricing} currencyName={unitName} />)}
      </div>

      <ChangedElsewhere shown={elsewhere} onTake={revert} />
      <FormActions error={formError} failure={failure} onCancel={onCancel} submitLabel={plan ? 'ذخیره تغییرات' : 'افزودن پلن'} busy={busy} dirty={dirty} onRevert={revert} />
    </form>
  )
}

/**
 * Where the plan is sold: in the purchase lists, in renewals, or both — never neither (the server refuses it under
 * `for_purchase`). Either switch sets both, so switching one back on clears that refusal whichever it was said under.
 */
function SoldIn({ values, patch, error }: { values: Values; patch: (changes: Partial<Values>) => void; error: (field: string) => string | undefined }) {
  return (
    <FieldGroup label="فروش در" description="پلن کجا به مشتری پیشنهاد شود؛ دست‌کم یکی روشن بماند." error={error('for_purchase') ?? error('for_renewal')} className="gap-3">
      <SwitchRow
        label="در خرید"
        hint="در لیست پلن‌های ربات، مینی‌اپ و وب‌سایت برای خرید می‌آید. خاموش: پلن فقط برای تمدید است و خرید تازه ندارد."
        checked={values.for_purchase}
        onCheckedChange={(checked) => patch({ for_purchase: checked, for_renewal: values.for_renewal })}
      />
      <SwitchRow
        label="در تمدید"
        hint="مشتری‌های این پلن با همین پلن تمدید می‌کنند، و تا وقتی «تغییر پلن در تمدید» روشن است مشتری‌های پلن‌های دیگر همان سرور روی همان اینباندها هم می‌توانند به آن تغییر پلن دهند. خاموش: با این پلن تمدید نمی‌شود و تمدید خودکارش متوقف می‌شود؛ مشتری‌هایش فقط وقتی «تغییر پلن در تمدید» روشن است و پلن دیگری از سرورشان روی همان اینباندها هست پلن دیگری انتخاب می‌کنند، وگرنه تمدیدشان رد می‌شود و به آن‌ها گفته می‌شود با پشتیبانی تماس بگیرند."
        checked={values.for_renewal}
        onCheckedChange={(checked) => patch({ for_renewal: checked, for_purchase: values.for_purchase })}
      />
    </FieldGroup>
  )
}

/** The plan's button in the bot's plan list: its colour and how many buttons share its row. */
function PlanButton({ values, set, error }: { values: Values; set: <K extends keyof Values>(key: K, value: Values[K]) => void; error: (field: string) => string | undefined }) {
  return (
    <FieldGroup
      label="دکمه در ربات"
      error={error('button_style') ?? error('button_row')}
      hint="دکمه پلن‌های پشت سر هم با پهنای یکسان، در یک ردیف کنار هم می‌آیند."
      className="gap-4 rounded-xl border border-border p-4"
    >
      <StylePicker label="رنگ" options={styleOptions(BUTTON_STYLES)} value={values.button_style} onChange={(style) => set('button_style', style)} className="sm:grid-cols-2" />
      <div className="grid gap-2">
        <span className="text-body font-medium">پهنا</span>
        <PageTabs as="choice" size="sm" className="w-fit" aria-label="پهنای دکمه" value={values.button_row} tabs={BUTTON_ROWS} onChange={(row) => set('button_row', row)} />
      </div>
    </FieldGroup>
  )
}

const KINDS: PageTab<PlanBilling>[] = [
  { value: 'term', label: PLAN_KINDS.term },
  { value: 'usage', label: PLAN_KINDS.usage },
]

/** What each kind means, under the picker. */
const KIND_HINTS: Record<PlanBilling, string> = {
  term: 'قیمت پلن یک دوره با حجم و مدت مشخص می‌خرد و با تمدید ادامه پیدا می‌کند.',
  usage:
    'سرویس سقف حجم و تاریخ پایان ندارد: هر گیگابایتی که مصرف کند با «قیمت هر گیگابایت» از کیف پول مشتری برداشته می‌شود، وقتی موجودی تمام شود روی پنل خاموش و بعد از شارژ دوباره روشن می‌شود. تمدید و خرید اضافه ندارد و مشتری هر وقت بخواهد حذفش می‌کند.',
}

/** Why a plan's kind no longer changes (PlanService::BILLING_FIXED). */
const KIND_FIXED = 'نوع این پلن دیگر عوض نمی‌شود: سفارش یا سرویسی با آن ثبت شده است. برای نوع دیگر، پلن تازه‌ای بسازید.'

interface PlanKindProps {
  plan: PlanRow | null
  value: PlanBilling
  onChange: (billing: PlanBilling) => void
  error?: string
  /** An agent's shop: a usage plan's traffic comes out of the agent's too. */
  agentShop: boolean
}

/**
 * «نوع پلن»: «زمانی» or «پرداخت به ازای مصرف» — a choice while nothing points at the plan, its kind said once an order
 * or a service does (lib/plans' kindFixed: the server refuses a change then), with what the kind means.
 */
function PlanKind({ plan, value, onChange, error, agentShop }: PlanKindProps) {
  const fixed = kindFixed(plan)
  const means = `${KIND_HINTS[value]}${value === 'usage' && agentShop ? ' مصرف سرویس از حجم نمایندگی هم کم می‌شود.' : ''}`

  return (
    <FieldGroup label="نوع پلن" error={error} hint={fixed ? `${means} ${KIND_FIXED}` : means}>
      {fixed ? <p className="text-body">{PLAN_KINDS[value]}</p> : <PageTabs as="choice" size="sm" className="w-fit" aria-label="نوع پلن" value={value} tabs={KINDS} onChange={onChange} />}
    </FieldGroup>
  )
}
