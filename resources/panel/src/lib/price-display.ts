/*
 * «نمایش قیمت» as the panel reads the shop's settings: its two displays — «اصلی» and «سفارشی» (BotSettingsData's
 * `price_main_…`, `price_custom_…`) —, which one each surface shows (PriceSettings::styleOf()), and whether a display's
 * unit says what its numbers are. Formatting a price is lib/prices'.
 */
import type { BotSettingsData } from '@/lib/api-types'
import { PRICE_STYLE } from '@/lib/limits'
import { CANONICAL_PRICE_STYLE, CURRENCY_EXPONENT, priceNumber, priceUnit, SCALE_EXPONENT, showsFullToman, type Currency, type PriceStyleData } from '@/lib/prices'

/** Where a customer sees a price (PriceSurface): the bot's messages, its buttons, the mini app and websites. */
export type PriceSurface = 'bot_messages' | 'bot_buttons' | 'web'

/** The surfaces in the settings' order, as PriceSurface::label() names them. */
export const PRICE_SURFACES: readonly { surface: PriceSurface; label: string }[] = [
  { surface: 'bot_messages', label: 'پیام‌های ربات' },
  { surface: 'bot_buttons', label: 'دکمه‌های ربات' },
  { surface: 'web', label: 'مینی‌اپ و وب‌سایت' },
]

type Display = 'main' | 'custom'

/** The «نمایش قیمت» settings as saved, or as a form drafts them (its zeros typed or picked). */
export type PriceSettings = {
  [K in `price_${Display}_currency`]: Currency
} & {
  [K in `price_${Display}_zeros`]: number | string
} & {
  [K in `price_${Display}_unit`]: string
} & Pick<BotSettingsData, `price_${PriceSurface}`>

/** A display of the settings as a style: its zeros 0 to 6, as PriceStyle keeps them (a draft's out of range is the nearest). */
export function displayStyle(settings: PriceSettings, display: Display): PriceStyleData {
  const zeros = Math.trunc(Number(settings[`price_${display}_zeros`])) || 0
  return { currency: settings[`price_${display}_currency`], zeros: Math.min(PRICE_STYLE.ZEROS_MAX, Math.max(0, zeros)), unit: settings[`price_${display}_unit`] }
}

/** The style a surface shows prices in: the display chosen for it. */
export function surfaceStyle(settings: PriceSettings, surface: PriceSurface): PriceStyleData {
  return displayStyle(settings, settings[`price_${surface}`])
}

/** Whether two styles show every amount alike. */
function sameStyle(one: PriceStyleData, other: PriceStyleData): boolean {
  return one.currency === other.currency && one.zeros === other.zeros && priceUnit(one) === priceUnit(other)
}

/**
 * The displays customers see an amount in on `surfaces`, but those that show it as full Toman does (showsFullToman()):
 * each with the surfaces it is on — none where one display is on all of them.
 */
export function customerDisplays(settings: PriceSettings, surfaces: readonly PriceSurface[]): { style: PriceStyleData; labels: string[] }[] {
  const on = PRICE_SURFACES.filter(({ surface }) => surfaces.includes(surface))
  const shown: { style: PriceStyleData; labels: string[] }[] = []
  for (const { surface, label } of on) {
    const style = surfaceStyle(settings, surface)
    if (showsFullToman(style)) continue
    const same = shown.find((each) => sameStyle(each.style, style))
    if (same) same.labels.push(label)
    else shown.push({ style, labels: [label] })
  }

  const [only] = shown
  return only !== undefined && shown.length === 1 && only.labels.length === on.length ? [{ style: only.style, labels: [] }] : shown
}

/**
 * What a display's unit says that its numbers do not:
 * - `blank`: no unit while the numbers are not the Toman they stand for — a customer cannot tell their scale;
 * - `currency`: the unit names the other currency (`says`) than the one the numbers count, and the zeros dropped do not
 *   make the numbers that currency's amount;
 * - `scale`: the unit says «هزار» or «میلیون» (`word`) of the zeros dropped, but other zeros are dropped — the zeros it
 *   needs (`zeros`; null where none of 0 to 6 would do), and what the amounts are read as, a power of ten of what they
 *   are (`shift`: 3 for a thousand times, -1 for a tenth).
 */
export type UnitProblem = { kind: 'blank' } | { kind: 'currency'; says: Currency } | { kind: 'scale'; word: string; zeros: number | null; shift: number }

/** Words of each currency in a unit: Toman's (Unit::Toman->words(), «ت» a word alone) and Rial's. */
const CURRENCY_WORDS: Readonly<Record<Currency, RegExp>> = {
  toman: /تومان|تومن|toman|(?:^|[\s\u200c])ت(?:$|[\s\u200c])/i,
  rial: /ریال|rial|irr/i,
}

/** The amount the blank unit is judged by: its figures beside full Toman's (PricesCard's example). */
const SAMPLE = 880_000

/**
 * Whether a display's unit says what its numbers are (UnitProblem) — PricesCard::disagreements(), case for case. A number
 * shown stands for toman × factor ÷ 10^zeros; a unit with a scale word reads it as number × scale in the currency it names
 * (else the display's), as PriceStyle::read() does — the two agree only where zeros = scale + the display's exponent − the
 * named currency's. A unit naming the other currency is fine where that holds too (Rial with a zero dropped and
 * «تومن»: the numbers are Toman). A unit without a scale word is not judged by its zeros otherwise: «۸۸۰ تومان» for
 * 880٬000 Toman is a shop's own way of writing it. No unit is fine where the numbers are full Toman's.
 */
export function unitProblems(style: PriceStyleData): UnitProblem[] {
  const unit = priceUnit(style).replace(/ي/g, 'ی')
  if (unit === '') return priceNumber(SAMPLE, style) !== priceNumber(SAMPLE, CANONICAL_PRICE_STYLE) ? [{ kind: 'blank' }] : []

  const named = (Object.keys(CURRENCY_WORDS) as Currency[]).filter((currency) => CURRENCY_WORDS[currency].test(unit))
  const scales = Object.entries(SCALE_EXPONENT).filter(([word]) => unit.includes(word))
  const scale = scales.reduce((sum, [, exponent]) => sum + exponent, 0)
  /** The zeros that make the numbers, with the unit's scale words, an amount of `currency`. */
  const zerosFor = (currency: Currency): number => scale + CURRENCY_EXPONENT[style.currency] - CURRENCY_EXPONENT[currency]
  const problems: UnitProblem[] = named.filter((currency) => currency !== style.currency && zerosFor(currency) !== style.zeros).map((says) => ({ kind: 'currency', says }))

  if (scales.length > 0) {
    const word = scales.map(([each]) => each).join(' ')
    const counted = (named.length === 1 && named[0]) || style.currency
    const needs = zerosFor(counted)
    if (needs !== style.zeros) problems.push({ kind: 'scale', word, zeros: needs >= 0 && needs <= PRICE_STYLE.ZEROS_MAX ? needs : null, shift: needs - style.zeros })
  }

  return problems
}
