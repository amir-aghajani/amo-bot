import type { PricedRowDraft } from '@/components/priced-rows-editor'
import type { BotCustomServicesSettingsRequest, BotSettingsData, CurrencyCode, PriceTier } from '@/lib/api-types'
import { addIn, amountDraftIn, amountIn, amountReadIn, timesIn, TOMAN, type CurrencyUnit } from '@/lib/currencies'
import { wholeNumberOf, wholesOf } from '@/lib/format'
import { asSet, asWhole } from '@/lib/use-form'

/*
 * «سرویس دلخواه»'s settings as the panel edits them (the `custom_services` bot-settings group), and the price the bot
 * asks for what a customer builds — each quantity whole at the rate of the tier it falls into, the GB's price and the
 * days' added (Catalog\Services\CustomServices) —, worked out here from what is typed. The tiers are written in the
 * builder's currency (`custom_currency`): in another than Toman the two added there come to whole Toman once at its
 * pricing rate, the GB's line rounded up and the days' what is left of it.
 */

/** A tier as typed (a row of components/priced-rows-editor): where it starts, `from`, and its price a unit. */
export type TierDraft = PricedRowDraft<'from'>

/** A tier as the server reads one typed: its start, and its price as kept in the builder's currency. */
interface Tier {
  from: number
  price: string
}

export type QuantityKind = 'traffic' | 'days'

/** The group's form: every number as typed, the amounts offered as one line, the servers ticked, the tiers' currency. */
export interface CustomServicesDraft {
  custom_enabled: boolean
  custom_currency: CurrencyCode
  custom_traffic_tiers: TierDraft[]
  custom_traffic_min: string
  custom_traffic_max: string
  custom_traffic_options: string
  custom_days_tiers: TierDraft[]
  custom_days_min: string
  custom_days_max: string
  custom_days_options: string
  custom_devices: string
  custom_servers: number[]
}

/** The tiers as their rows start from them, each price as kept in `currency` (Toman whole, another never rounded). */
const tierDrafts = (tiers: PriceTier[] | undefined, currency: CurrencyCode): TierDraft[] =>
  (tiers ?? []).map((tier, id) => ({ id, from: String(tier.from), price: amountDraftIn(tier.price, currency) }))

/** A number as its field starts from it; blank where the settings hold none. */
const numberDraft = (number: number | undefined): string => (number === undefined ? '' : String(number))

/**
 * The group as the server keeps it, as its form starts from it. The main shop's settings — the only shop with the group
 * (its page shows no form elsewhere) — always hold every field.
 */
export function customServicesDraft(settings: BotSettingsData): CustomServicesDraft {
  const currency = settings.custom_currency ?? TOMAN
  return {
    custom_enabled: settings.custom_enabled ?? false,
    custom_currency: currency,
    custom_traffic_tiers: tierDrafts(settings.custom_traffic_tiers, currency),
    custom_traffic_min: numberDraft(settings.custom_traffic_min),
    custom_traffic_max: numberDraft(settings.custom_traffic_max),
    custom_traffic_options: (settings.custom_traffic_options ?? []).join(', '),
    custom_days_tiers: tierDrafts(settings.custom_days_tiers, currency),
    custom_days_min: numberDraft(settings.custom_days_min),
    custom_days_max: numberDraft(settings.custom_days_max),
    custom_days_options: (settings.custom_days_options ?? []).join(', '),
    custom_devices: numberDraft(settings.custom_devices),
    custom_servers: settings.custom_servers ?? [],
  }
}

/** A row that says something: one with both its start and its price blank is nothing — the server leaves it out too. */
const said = (rows: TierDraft[]) => rows.filter((row) => row.from.trim() !== '' || row.price.trim() !== '')

/** The group as its PUT sends it: every field as typed, the tier rows that say something, without their ids. */
export function customServicesRequest(draft: CustomServicesDraft): BotCustomServicesSettingsRequest {
  return {
    ...draft,
    custom_traffic_tiers: said(draft.custom_traffic_tiers).map(({ from, price }) => ({ from, price })),
    custom_days_tiers: said(draft.custom_days_tiers).map(({ from, price }) => ({ from, price })),
  }
}

/** The tiers with every price blank, their starts kept: tiers whose currency changed are priced again in the new one. */
export function tiersWithoutPrices(rows: TierDraft[]): TierDraft[] {
  return rows.map((row) => ({ ...row, price: '' }))
}

/** The tier rows that say something as the server keeps them: each start and price read as it reads them (in `currency`), smallest start first. */
function tiersRead(rows: TierDraft[], currency: CurrencyUnit): { from: number | string; price: number | string | null }[] {
  const kept = said(rows).map(({ from, price }) => ({ from: asWhole(from), price: amountReadIn(price, currency) }))
  kept.sort((a, b) => (typeof a.from === 'number' ? a.from : 0) - (typeof b.from === 'number' ? b.from : 0))
  return kept
}

/** Amounts offered as the server keeps them (Core\Forms\Fields\Numbers): each once, in no order — or the text, trimmed, while one is no number. */
const optionsRead = (typed: string) => {
  const numbers = wholesOf(typed)
  return numbers === null ? typed.trim() : asSet(numbers.map(Number))
}

/**
 * The group as the server reads it, to tell a change from none: numbers by their digits («۳٬۰۰۰» is 3000), prices at
 * the tiers' currency's scale (`currency`), the tiers in the order they are kept, the amounts offered and the servers as
 * sets.
 */
export function customServicesRead(draft: CustomServicesDraft, currency: CurrencyUnit): unknown {
  return {
    custom_enabled: draft.custom_enabled,
    custom_currency: draft.custom_currency,
    custom_traffic_tiers: tiersRead(draft.custom_traffic_tiers, currency),
    custom_traffic_min: asWhole(draft.custom_traffic_min),
    custom_traffic_max: asWhole(draft.custom_traffic_max),
    custom_traffic_options: optionsRead(draft.custom_traffic_options),
    custom_days_tiers: tiersRead(draft.custom_days_tiers, currency),
    custom_days_min: asWhole(draft.custom_days_min),
    custom_days_max: asWhole(draft.custom_days_max),
    custom_days_options: optionsRead(draft.custom_days_options),
    custom_devices: asWhole(draft.custom_devices),
    custom_servers: asSet(draft.custom_servers),
  }
}

/** The tiers as typed, read as the server reads them (in `currency`) — smallest start first; null while a row says something unreadable. */
function tiersOf(rows: TierDraft[], currency: CurrencyUnit): Tier[] | null {
  const tiers: Tier[] = []
  for (const row of said(rows)) {
    const from = wholeNumberOf(row.from)
    const price = amountIn(row.price, currency)
    if (from === null || from < 1 || price === null) return null
    tiers.push({ from, price })
  }
  tiers.sort((a, b) => a.from - b.from)
  return tiers
}

/** The tier `quantity` falls into — the last whose start it reaches; null below the first (DTO\PriceTiers::unitPrice()). */
function tierOf(tiers: Tier[], quantity: number): Tier | null {
  return tiers.filter((tier) => quantity >= tier.from).at(-1) ?? null
}

/** The amounts offered as buttons, as typed; null while one is no whole number. */
function optionsOf(typed: string): number[] | null {
  return wholesOf(typed)?.map(Number) ?? null
}

/** What a customer may build of a quantity, as the server bounds it (CustomServices::bounds()): from the least set — never below the first tier — to the most. */
interface Bounds {
  least: number
  most: number
}

/** The bounds of a quantity priced by `tiers`, its least and most as typed; null while one is no whole number, or none lies between them. */
function boundsOf(tiers: Tier[], min: string, max: string): Bounds | null {
  const from = wholeNumberOf(min)
  const most = wholeNumberOf(max)
  if (from === null || most === null) return null
  const least = Math.max(from, tiers[0]?.from ?? 1)
  return least <= most ? { least, most } : null
}

/**
 * The amounts typed as buttons as the bot offers them (CustomServices::options()), each once and the smallest first: those
 * within what a customer may build (`shown`), and those it leaves out (`left`) by those `bounds` — none while the tiers,
 * the least and the most typed bound nothing yet.
 */
export interface Offered {
  shown: number[]
  left: number[]
  bounds: Bounds | null
}

/** What the bot offers of the amounts typed as buttons (Offered), the tiers read in `currency`; null while none is typed, or one is no whole number. */
export function offeredOf(rows: TierDraft[], min: string, max: string, typed: string, currency: CurrencyUnit): Offered | null {
  const options = optionsOf(typed)
  if (options === null || options.length === 0) return null
  const amounts = [...new Set(options)]
  amounts.sort((a, b) => a - b)
  const tiers = tiersOf(rows, currency)
  const bounds = tiers === null || tiers.length === 0 ? null : boundsOf(tiers, min, max)
  if (bounds === null) return { shown: amounts, left: [], bounds }
  const within = (amount: number) => amount >= bounds.least && amount <= bounds.most
  return { shown: amounts.filter(within), left: amounts.filter((amount) => !within(amount)), bounds }
}

/** One quantity's price for the calculator, in the tiers' currency: its tier's rate a unit, and the whole of it. */
interface QuantityPrice {
  quantity: number
  unit: string
  total: string
}

/**
 * What the calculator says: both prices and their sum in the tiers' currency (`exact`), and what the customer is
 * charged in whole Toman — each line and their sum (`toman`; null while the currency's rate is not usable) —; or why
 * there is none (a word for the GB, one for the days).
 */
export type CustomPriceAnswer =
  { traffic: QuantityPrice; days: QuantityPrice; exact: string; toman: { traffic: string; days: string; total: string } | null } | { refusals: Partial<Record<QuantityKind, string>> }

const UNITS: Record<QuantityKind, string> = { traffic: 'گیگابایت', days: 'روز' }

/** A quantity's price within its bounds — the least never below the first tier —, in `currency`, or why there is none. */
function quantityPrice(kind: QuantityKind, typed: string, rows: TierDraft[], min: string, max: string, currency: CurrencyUnit): QuantityPrice | string {
  const tiers = tiersOf(rows, currency)
  if (tiers === null) return 'پله‌های قیمت را درست بنویسید.'
  if (tiers.length === 0) return 'هنوز پله قیمتی ندارد؛ بدون آن فروخته نمی‌شود.'
  const quantity = wholeNumberOf(typed)
  if (quantity === null) return `تعداد ${UNITS[kind]} را بنویسید.`
  const bounds = boundsOf(tiers, min, max)
  if (bounds === null) return 'کمترین و بیشترین را درست بنویسید.'
  const { least, most } = bounds
  const tier = tierOf(tiers, quantity)
  if (tier === null || quantity < least || quantity > most) return `مشتری بین ${least} تا ${most} ${UNITS[kind]} می‌سازد.`
  return { quantity, unit: tier.price, total: timesIn(tier.price, quantity, currency) }
}

/**
 * What `gb` GB for `days` days cost a customer before any discount, by the draft's tiers and bounds, in the tiers'
 * `currency` — and in whole Toman as the server charges it (CustomServices::quote()): Toman as it is; another currency's
 * two prices added there and turned to whole Toman once (`toman`: a price in it in whole Toman now, null without a usable
 * rate), the GB's line up and the days' what is left.
 */
export function customPrice(draft: CustomServicesDraft, gb: string, days: string, currency: CurrencyUnit, toman: (amount: string) => string | null): CustomPriceAnswer {
  const traffic = quantityPrice('traffic', gb, draft.custom_traffic_tiers, draft.custom_traffic_min, draft.custom_traffic_max, currency)
  const time = quantityPrice('days', days, draft.custom_days_tiers, draft.custom_days_min, draft.custom_days_max, currency)
  if (typeof traffic === 'string' || typeof time === 'string') {
    return { refusals: { ...(typeof traffic === 'string' && { traffic }), ...(typeof time === 'string' && { days: time }) } }
  }
  const exact = addIn(traffic.total, time.total, currency)
  const total = toman(exact)
  const trafficToman = toman(traffic.total)
  return {
    traffic,
    days: time,
    exact,
    toman: total === null || trafficToman === null ? null : { traffic: trafficToman, days: (BigInt(total) - BigInt(trafficToman)).toString(), total },
  }
}
