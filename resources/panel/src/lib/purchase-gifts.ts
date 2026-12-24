/*
 * «هدیه همراه خرید»: an offer of gifts that come with a purchase or a renewal, as its form keeps it and sends it — each
 * gift with what was typed for every kind it has been —, the ready starts of an empty list, a lucky box's chances, what
 * a gift is in words before it is saved (once saved, the API's), and which offers reach a plan.
 */
import type { FieldErrors } from '@/lib/api'
import type { BotSettingsData, GiftKind, GiftMode, ManualOrderGiftOffer, PlanRow, PlanServerEntry, PurchaseGift, PurchaseGiftItem, PurchaseGiftItemRequest, PurchaseGiftRequest } from '@/lib/api-types'
import { windowEnd, windowRequest, type WindowEnd } from '@/lib/discount-window'
import { decimalInput, decimalOf, formatDays, formatGb, formatMoney, formatNumber, listed, tomanOf, wholeNumberOf } from '@/lib/format'
import { nextKey } from '@/lib/next-key'
import { asAmount, asSet, asWhole, trimmed } from '@/lib/use-form'

/** The kinds whose amount may be written as a percent: of the plan's traffic, of what is paid, off an order. */
export type PercentKind = Extract<GiftKind, 'traffic' | 'wallet' | 'code'>

/** The kinds whose percent may have a ceiling in Toman. */
type CeilingKind = Extract<GiftKind, 'wallet' | 'code'>

/** What an amount is typed for: a kind, or a kind's percent — each keeps its own text while the gift is another. */
type AmountSlot = Exclude<GiftKind, 'service'> | `${PercentKind}_percent`

/** One gift of the form. */
export interface GiftDraft {
  /** The form's own number of the row, never sent. */
  key: number
  /** The offer's gift it is; null for a new one. */
  id: number | null
  kind: GiftKind
  /** The kinds whose amount is a percent now. */
  percent: Record<PercentKind, boolean>
  /** The amounts typed, each by what it was typed for. */
  amounts: Partial<Record<AmountSlot, string>>
  ceilings: Record<CeilingKind, string>
  /** A free service's plan as text; '' for none picked. */
  plan_id: string
  code_days: string
  code_for_friend: boolean
  weight: string
}

/** An offer as its form keeps it. */
export interface OfferDraft {
  name: string
  mode: GiftMode
  items: GiftDraft[]
  /** With `category_ids`: both null for every plan, else both lists (either may be empty). */
  plan_ids: number[] | null
  category_ids: number[] | null
  on_purchase: boolean
  on_renewal: boolean
  /** Only a renewal made early, and by how many days: kept while «تمدید» is off. */
  early: boolean
  early_days: string
  first_purchase_only: boolean
  /** The window's ends, under the names the server refuses them by. */
  starts_at: WindowEnd
  ends_at: WindowEnd
  max_uses: string
  per_user: string
  enabled: boolean
}

/** Whether a kind's amount may be a percent. */
export function takesPercent(kind: GiftKind): kind is PercentKind {
  return kind === 'traffic' || kind === 'wallet' || kind === 'code'
}

/** Whether the gift's amount is a percent as it stands. */
export function isPercent(gift: GiftDraft): boolean {
  return takesPercent(gift.kind) && gift.percent[gift.kind]
}

/** Where the gift's amount is typed now; null for a free service, which has none. */
function slotOf(gift: GiftDraft): AmountSlot | null {
  if (gift.kind === 'service') return null
  return takesPercent(gift.kind) && gift.percent[gift.kind] ? `${gift.kind}_percent` : gift.kind
}

/** The amount typed for the gift as it stands: its kind, in its unit or as a percent. */
export function giftAmount(gift: GiftDraft): string {
  const slot = slotOf(gift)
  return slot === null ? '' : (gift.amounts[slot] ?? '')
}

/** The gift with its amount typed: what was typed for another kind, or the other way of writing this one, stays. */
export function withAmount(gift: GiftDraft, amount: string): GiftDraft {
  const slot = slotOf(gift)
  return slot === null ? gift : { ...gift, amounts: { ...gift.amounts, [slot]: amount } }
}

/** A gift with nothing typed yet, for the end of the list: extra days, a code good for a month, a weight of one. */
export function newGift(gifts: readonly GiftDraft[], changes: Partial<GiftDraft> = {}): GiftDraft {
  return {
    key: nextKey(gifts.map((gift) => gift.key)),
    id: null,
    kind: 'days',
    percent: { traffic: false, wallet: false, code: true },
    amounts: {},
    ceilings: { wallet: '', code: '' },
    plan_id: '',
    code_days: '30',
    code_for_friend: false,
    weight: '1',
    ...changes,
  }
}

/** An amount of the API's as the owner would type it: "10.00" → "10", "0.50" → "0.5". */
const typed = (amount: string) => String(Number(amount))

/** A saved gift as the form starts from it. */
function giftDraft(item: PurchaseGiftItem, key: number): GiftDraft {
  const blank = newGift([], {
    key,
    id: item.id,
    kind: item.kind,
    plan_id: item.plan === null ? '' : String(item.plan.id),
    code_for_friend: item.code_for_friend,
    weight: String(item.weight),
  })
  const read: GiftDraft = {
    ...blank,
    percent: takesPercent(item.kind) ? { ...blank.percent, [item.kind]: item.percent } : blank.percent,
    ceilings: (item.kind === 'wallet' || item.kind === 'code') && item.max_amount !== null ? { ...blank.ceilings, [item.kind]: typed(item.max_amount) } : blank.ceilings,
    code_days: item.code_days === null ? blank.code_days : String(item.code_days),
  }
  return item.amount === null ? read : withAmount(read, typed(item.amount))
}

/** A saved offer as the form starts from it — or a new one's: a purchase of every plan, one gift to fill in. */
export function offerDraft(offer: PurchaseGift | null): OfferDraft {
  const everyPlan = offer === null || (offer.plans === null && offer.categories === null)
  return {
    name: offer?.name ?? '',
    mode: offer?.mode ?? 'all',
    items: offer === null ? [newGift([])] : offer.items.map(giftDraft),
    plan_ids: everyPlan ? null : (offer.plans ?? []).map((plan) => plan.id),
    category_ids: everyPlan ? null : (offer.categories ?? []).map((category) => category.id),
    on_purchase: offer?.on_purchase ?? true,
    on_renewal: offer?.on_renewal ?? false,
    early: offer !== null && offer.early_days !== null,
    early_days: offer?.early_days == null ? '' : String(offer.early_days),
    first_purchase_only: offer?.first_purchase_only ?? false,
    starts_at: windowEnd(offer?.starts_at ?? null),
    ends_at: windowEnd(offer?.ends_at ?? null, '23:00'),
    max_uses: offer?.max_uses == null ? '' : String(offer.max_uses),
    per_user: offer?.per_user == null ? '' : String(offer.per_user),
    enabled: offer?.enabled ?? true,
  }
}

/** A gift as the request carries it: the fields of its kind alone, whatever the draft keeps of the others. */
function giftRequest(gift: GiftDraft, mode: GiftMode): PurchaseGiftItemRequest {
  const { kind } = gift
  const percent = isPercent(gift)
  return {
    id: gift.id,
    kind,
    amount: kind === 'service' ? null : kind === 'traffic' && !percent ? decimalInput(giftAmount(gift)) : giftAmount(gift),
    percent,
    max_amount: percent && (kind === 'wallet' || kind === 'code') ? gift.ceilings[kind] : null,
    plan_id: kind === 'service' && gift.plan_id !== '' ? Number(gift.plan_id) : null,
    code_days: kind === 'code' ? gift.code_days : null,
    code_for_friend: kind === 'code' && gift.code_for_friend,
    weight: mode === 'random' ? gift.weight : null,
  }
}

/** Whether «فقط خرید اول» holds as the draft stands: a renewal is no first purchase. */
export function firstOnly(draft: Pick<OfferDraft, 'on_purchase' | 'on_renewal' | 'first_purchase_only'>): boolean {
  return draft.first_purchase_only && draft.on_purchase && !draft.on_renewal
}

/**
 * The form as the request carries it. «تمدید زودهنگام» with no days written goes as 0, for the server to refuse under its
 * field: blank would say every renewal.
 */
export function offerRequest(draft: OfferDraft): PurchaseGiftRequest {
  return {
    name: draft.name,
    mode: draft.mode,
    on_purchase: draft.on_purchase,
    on_renewal: draft.on_renewal,
    early_days: draft.on_renewal && draft.early ? draft.early_days.trim() || '0' : null,
    plan_ids: draft.plan_ids,
    category_ids: draft.category_ids,
    first_purchase_only: firstOnly(draft),
    starts_at: windowRequest(draft.starts_at),
    ends_at: windowRequest(draft.ends_at),
    max_uses: draft.max_uses,
    per_user: draft.per_user,
    enabled: draft.enabled,
    items: draft.items.map((gift) => giftRequest(gift, draft.mode)),
  }
}

/** The draft as the server reads it, for `dirty`: numbers and amounts by what they come to, what it reaches as sets. */
export function offerRead(draft: OfferDraft): unknown {
  const request = offerRequest(draft)
  return trimmed({
    ...request,
    early_days: request.early_days === null ? null : asWhole(String(request.early_days)),
    plan_ids: draft.plan_ids && asSet(draft.plan_ids),
    category_ids: draft.category_ids && asSet(draft.category_ids),
    max_uses: asWhole(draft.max_uses),
    per_user: asWhole(draft.per_user),
    items: request.items.map((item) => ({
      ...item,
      amount: item.amount == null ? null : item.percent || item.kind === 'days' || item.kind === 'devices' ? asWhole(String(item.amount)) : asAmountOf(item.kind, String(item.amount)),
      max_amount: item.max_amount == null ? null : asAmount(String(item.max_amount)),
      code_days: item.code_days == null ? null : asWhole(String(item.code_days)),
      weight: item.weight == null ? null : asWhole(String(item.weight)),
    })),
  })
}

/** An amount in its kind's unit as the server reads it: GB with their decimals, or whole Toman. */
function asAmountOf(kind: GiftKind, text: string): number | string | null {
  if (kind !== 'traffic') return asAmount(text)
  const gb = decimalOf(text)
  return gb === null ? text.trim() : Number(gb)
}

/** A row's fields that can carry a refusal of their own; any other is said of the row (''). */
const REFUSED_FIELDS = new Set(['kind', 'amount', 'max_amount', 'plan_id', 'code_days', 'weight'])

/** What the server refused of the gifts, by the row's key and the field ('' for the row itself). */
export type GiftErrors = Readonly<Record<number, Readonly<Record<string, string>>>>

/**
 * A refusal's errors of the gifts (`items.2.amount`), told by their rows' own keys instead of their places: the row they
 * are about keeps them as it is moved, or another is removed.
 */
export function giftErrors(errors: FieldErrors, sent: readonly GiftDraft[]): GiftErrors {
  const placed: Record<number, Record<string, string>> = {}
  for (const [name, [message]] of Object.entries(errors)) {
    const [list, place, field = ''] = name.split('.')
    const gift = list === 'items' && place !== undefined ? sent[Number(place)] : undefined
    if (gift === undefined || message === undefined) continue
    const row = (placed[gift.key] ??= {})
    row[REFUSED_FIELDS.has(field) ? field : ''] ??= message
  }
  return placed
}

/** The refusals left once a row was changed: of the fields changed they go, and with another kind all of the row's. */
export function errorsAfter(errors: GiftErrors, before: GiftDraft, after: GiftDraft): GiftErrors {
  const row = errors[before.key]
  if (row === undefined) return errors
  if (before.kind !== after.kind) return { ...errors, [before.key]: {} }
  const changed = (field: string): boolean => {
    switch (field) {
      case 'amount':
        return giftAmount(before) !== giftAmount(after) || isPercent(before) !== isPercent(after)
      case 'max_amount':
        return before.ceilings !== after.ceilings || isPercent(before) !== isPercent(after)
      case 'plan_id':
        return before.plan_id !== after.plan_id
      case 'code_days':
        return before.code_days !== after.code_days
      case 'weight':
        return before.weight !== after.weight
      default:
        return true
    }
  }
  return { ...errors, [before.key]: Object.fromEntries(Object.entries(row).filter(([field]) => !changed(field))) }
}

/** The refusals left once a row was removed: its own go with it, as the next new row may take its key. */
export function errorsWithout(errors: GiftErrors, key: number): GiftErrors {
  return Object.fromEntries(Object.entries(errors).filter(([row]) => Number(row) !== key))
}

/**
 * Each gift's chance in a lucky box, in percent: its weight's share of them all — null while its own weight is no whole
 * number from one.
 */
export function giftChances(gifts: readonly Pick<GiftDraft, 'weight'>[]): (number | null)[] {
  const weights = gifts.map((gift) => wholeNumberOf(gift.weight) ?? 0)
  const total = weights.reduce((sum, weight) => sum + weight, 0)
  return weights.map((weight) => (weight > 0 ? (weight / total) * 100 : null))
}

/**
 * What a gift of the form gives, in the words the API has for a saved one (its `words`): «۵ روز زمان اضافه», «۱۰٪ حجم
 * اضافه»; null while what it needs is not written. `planName` names a free service's plan by its id.
 */
export function giftWords(gift: GiftDraft, planName: (id: number) => string | undefined): string | null {
  const amount = giftAmount(gift)
  if (gift.kind === 'service') {
    const name = gift.plan_id === '' ? undefined : planName(Number(gift.plan_id))
    return name === undefined ? null : `سرویس رایگان «${name}»`
  }
  if (takesPercent(gift.kind) && gift.percent[gift.kind]) {
    const percent = wholeNumberOf(amount)
    if (percent === null || percent === 0) return null
    const share = `${formatNumber(percent)}٪`
    if (gift.kind === 'traffic') return `${share} حجم اضافه`
    const ceiling = tomanOf(gift.ceilings[gift.kind]) || null
    return gift.kind === 'wallet'
      ? `شارژ کیف پول به اندازه ${share} مبلغ پرداختی${ceiling === null ? '' : `، تا ${formatMoney(ceiling)}`}`
      : codeWords(`${share} تخفیف${ceiling === null ? '' : ` تا سقف ${formatMoney(ceiling)}`}`, gift)
  }
  const count = gift.kind === 'traffic' ? Number(decimalOf(amount) ?? 0) : gift.kind === 'wallet' || gift.kind === 'code' ? (tomanOf(amount) ?? 0) : (wholeNumberOf(amount) ?? 0)
  if (count === 0) return null
  switch (gift.kind) {
    case 'days':
      return `${formatDays(count)} زمان اضافه`
    case 'traffic':
      return `${formatGb(count)} حجم اضافه`
    case 'devices':
      return `${formatNumber(count)} کاربر اضافه`
    case 'wallet':
      return `${formatMoney(count)} شارژ کیف پول`
    case 'code':
      return codeWords(`${formatMoney(count)} تخفیف`, gift)
  }
}

/** A code in words, by what it takes off («۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان») and whom it is for. */
function codeWords(off: string, gift: Pick<GiftDraft, 'code_for_friend'>): string {
  return `کد ${off} ${gift.code_for_friend ? 'برای خرید اول یک دوست' : 'برای خرید یا تمدید بعدی'}`
}

/** An offer's gifts as its mode gives them: «الف و ب», «یکی به انتخاب مشتری: الف یا ب», «جعبه شانس، یکی از: الف یا ب». */
export function giftsWords(mode: GiftMode, words: readonly string[]): string {
  // One gift alone is simply what the order gets.
  switch (words.length === 1 ? 'all' : mode) {
    case 'all':
      return listed(words)
    case 'choice':
      return `یکی به انتخاب مشتری: ${listed(words, 'یا')}`
    case 'random':
      return `جعبه شانس، یکی از: ${listed(words, 'یا')}`
  }
}

/**
 * What the customer reads of the offer beside a plan, as the draft stands — under its name, in the bot's words
 * (Telegram\Notifications\GiftLines), a percent as the percent it is and a code with how long it will be good for; null
 * while no gift of it is written yet. One gift alone of a choice or a box is simply what the order gets.
 */
export function offerPreview(draft: OfferDraft, planName: (id: number) => string | undefined): string | null {
  const words = draft.items.flatMap((gift) => {
    const what = giftWords(gift, planName)
    const days = gift.kind === 'code' ? wholeNumberOf(gift.code_days) : null
    return what === null ? [] : [days ? `${what} با ${formatDays(days)} مهلت` : what]
  })
  if (words.length === 0) return null
  const mode = words.length === 1 ? 'all' : draft.mode
  const name = draft.name.trim()
  if (mode === 'all') return name === '' ? listed(words) : `${name}: ${listed(words)}`
  const one = `${mode === 'choice' ? 'یکی به انتخاب شما' : 'یکی از این‌ها به قید قرعه'}: ${listed(words, 'یا')}`
  if (name !== '') return `${name}، ${one}`
  return mode === 'choice' ? one : `جعبه شانس، ${one}`
}

/** When an offer holds, in words: «خرید», «خرید اول», «خرید و تمدید», «تمدید زودهنگام، با دست‌کم ۵ روز مانده». */
export function whenWords(offer: Pick<PurchaseGift, 'on_purchase' | 'on_renewal' | 'early_days' | 'first_purchase_only'>): string {
  const { early_days: early } = offer
  // No days written yet (a form's): early, without how early.
  const renewal = early === null ? 'تمدید' : early > 0 ? `تمدید زودهنگام، با دست‌کم ${formatDays(early)} مانده` : 'تمدید زودهنگام'
  const parts = [offer.on_purchase ? (offer.first_purchase_only ? 'فقط خرید اول' : 'خرید') : null, offer.on_renewal ? renewal : null]
  return parts.filter((part) => part !== null).join(' و ')
}

/**
 * «آستانه مجاز تمدید» in days: how many days before the end a renewal opens; 0 while at any time — also where little traffic
 * left opens it earlier, or before the settings are read. An early renewal of as many days or more never comes.
 */
export function renewalOpens(settings: Pick<BotSettingsData, 'renew_window_days' | 'renew_window_percent'> | undefined): number {
  return settings !== undefined && settings.renew_window_percent === 0 ? settings.renew_window_days : 0
}

/** The plan's own terms that decide which gifts it can take. */
type PlanTerms = Pick<PlanRow, 'billing' | 'duration_hours' | 'traffic_gb' | 'ip_limit' | 'price'>

/**
 * What the panel of a plan's server does of a gift: it sells fixed packages, whose terms stay as they are; it limits
 * devices; nothing, where this install lacks its connector.
 */
export type PanelTerms = Pick<PlanServerEntry, 'connector_missing' | 'sells_packages' | 'limits_devices'>

/**
 * Whether an order of the plan can be given a gift of the kind on some server it is sold on (GiftWarnings::takes()): none
 * for a plan the wallet pays as it is used; days, traffic and devices only where the plan has a limit to add to and one of
 * `servers` has a panel that takes it, the rest only where something is paid.
 */
export function planTakes(plan: PlanTerms, kind: GiftKind, servers: readonly PanelTerms[]): boolean {
  if (plan.billing === 'usage') return false
  const open = servers.filter((server) => !server.connector_missing && !server.sells_packages)
  const added = open.length > 0
  switch (kind) {
    case 'days':
      return added && plan.duration_hours > 0
    case 'traffic':
      return added && plan.traffic_gb > 0
    case 'devices':
      return plan.ip_limit > 0 && open.some((server) => server.limits_devices)
    case 'wallet':
    case 'service':
    case 'code':
      return Number(plan.price) > 0
  }
}

/** Whether an offer names the plan: every plan's, one by one, or by the category it is filed under. */
export function reachesPlan(offer: Pick<PurchaseGift, 'plans' | 'categories'>, planId: number, categoryId: number | null): boolean {
  if (offer.plans === null && offer.categories === null) return true
  return (offer.plans ?? []).some((plan) => plan.id === planId) || (categoryId !== null && (offer.categories ?? []).some((category) => category.id === categoryId))
}

/** A ready start of an offer: what its button says, and the draft it opens the form with — nothing saved until the owner saves. */
export interface GiftStart {
  id: string
  title: string
  about: string
  draft: () => OfferDraft
}

/** A new offer's draft with a start's own changes over it. */
const started = (changes: Partial<OfferDraft>): OfferDraft => ({ ...offerDraft(null), ...changes })

/** Several gifts of a start, each with its row's key. */
const gifts = (...each: Partial<GiftDraft>[]): GiftDraft[] => each.map((changes, key) => newGift([], { ...changes, key }))

/** The ready start of an early renewal, by days a renewal is open for (renewalOpens()): none where it opens on the last day alone. */
function earlyStart(opens: number): GiftStart[] {
  const days = opens === 0 ? 3 : Math.min(3, opens - 1)
  if (days < 1) return []
  return [
    {
      id: 'early-renewal',
      title: 'تمدید زودهنگام',
      about: `هر که دست‌کم ${formatDays(days)} پیش از پایان سرویسش تمدید کند، ۳ روز زمان اضافه می‌گیرد.`,
      draft: () => started({ name: 'هدیه تمدید زودهنگام', on_purchase: false, on_renewal: true, early: true, early_days: String(days), items: gifts({ kind: 'days', amounts: { days: '3' } }) }),
    },
  ]
}

/** The ready starts an empty list offers, in a shop whose renewals open so many days before the end (renewalOpens()). */
export const giftStarts = (opens: number): GiftStart[] => [
  {
    id: 'traffic',
    title: '۱۰٪ حجم بیشتر روی همه پلن‌ها',
    about: 'هر خرید و تمدیدی ۱۰٪ حجم پلنش را اضافه می‌گیرد.',
    draft: () =>
      started({
        name: '۱۰٪ حجم هدیه',
        on_renewal: true,
        items: gifts({ kind: 'traffic', percent: { traffic: true, wallet: false, code: true }, amounts: { traffic_percent: '10' } }),
      }),
  },
  {
    id: 'first-purchase',
    title: 'هدیه خرید اول',
    about: 'مشتری تازه با اولین خریدش ۳ روز زمان و ۵ گیگابایت حجم اضافه می‌گیرد.',
    draft: () => started({ name: 'هدیه خرید اول', first_purchase_only: true, items: gifts({ kind: 'days', amounts: { days: '3' } }, { kind: 'traffic', amounts: { traffic: '5' } }) }),
  },
  ...earlyStart(opens),
  {
    id: 'lucky-box',
    title: 'جعبه شانس',
    about: 'هر خرید یکی از سه هدیه را به قرعه می‌گیرد؛ شانس هر کدام با وزنش است.',
    draft: () =>
      started({
        name: 'جعبه شانس',
        mode: 'random',
        items: gifts({ kind: 'days', amounts: { days: '3' }, weight: '5' }, { kind: 'traffic', amounts: { traffic: '5' }, weight: '4' }, { kind: 'wallet', amounts: { wallet: '20000' }, weight: '1' }),
      }),
  },
]

/** A new offer's draft for one plan, as its form's «هدیه تازه برای این پلن» starts it. */
export function startForPlan(planId: number): OfferDraft {
  return started({ plan_ids: [planId], category_ids: [] })
}

/**
 * The gift of a `choice` an order made by hand gives: the one support picked, else the one the server gives; undefined
 * for an offer that is no choice.
 */
export function givenOfChoice(offer: ManualOrderGiftOffer, picks: Readonly<Record<number, number>>): ManualOrderGiftOffer['gifts'][number] | undefined {
  return offer.gifts.find((gift) => gift.id === picks[offer.offer_id]) ?? offer.gifts.find((gift) => gift.picked)
}

/** Whether what these offers give an order may be traffic — extra on its service, or a free service's own —: in an agent's shop it comes out of the agent's too. */
export function giftsTakeTraffic(offers: readonly ManualOrderGiftOffer[], picks: Readonly<Record<number, number>>): boolean {
  return offers.some((offer) => {
    const given = offer.mode === 'choice' ? givenOfChoice(offer, picks) : undefined
    return (given ? [given] : offer.gifts).some((gift) => gift.kind === 'traffic' || gift.kind === 'service')
  })
}
