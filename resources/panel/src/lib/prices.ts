/*
 * «نمایش قیمت»: how a shop shows a price to its customers and reads one they type — the mirror of PriceStyle
 * (app/Support/Prices/PriceStyle.php), byte for byte, both held to tests/Fixtures/prices.json. Digit strings and BigInt
 * throughout, never a float division. Amounts are whole Toman as the API gives them; a style only shows them.
 */
import type { PriceDisplay } from '@/lib/api-types'
import { AMOUNT_MOST, latinText, MONEY_UNIT, numberText, toPersianDigits, trimmedAscii, WHOLE } from '@/lib/format'

/** A style as the API sends it (`PriceDisplay`): the currency counted, the trailing zeros dropped, the unit's words. */
export type PriceStyleData = PriceDisplay

/** Full Toman, «۱۲۰٬۰۰۰ تومان»: what formatMoney shows (PriceStyle::canonical()). */
export const CANONICAL_PRICE_STYLE: PriceStyleData = { currency: 'toman', zeros: 0, unit: MONEY_UNIT }

export type Currency = PriceStyleData['currency']

/** How many of each a Toman is, as a power of ten (PriceCurrency::factor()). */
export const CURRENCY_EXPONENT: Readonly<Record<Currency, number>> = { toman: 0, rial: 1 }

/** The words read() multiplies a number by (Unit::Toman's scales), as powers of ten. */
export const SCALE_EXPONENT: Readonly<Record<string, number>> = { هزار: 3, میلیون: 6 }

/** The words of Toman (Unit::Toman->words()) and of Rial a customer writes after an amount, as read() lowers them. */
const TOMAN_WORDS = 'تومانی|تومان|تومنی|تومن|ت|toman'
const RIAL_WORDS = 'ریال|rial|irr'

/**
 * Between a number, its scale and its word: what PCRE's `[\s\x{200C}]` matches once horizontal spaces are one space
 * (spaces, the vertical ones, a zero-width non-joiner).
 */
const GAP_CLASS = '[ \\t\\n\\v\\f\\r\\u0085\\u2028\\u2029\\u200c]'
const GAP = `${GAP_CLASS}*`

/** The style's unit as PriceStyle keeps it and formatPrice puts it after the number — trimmed as PHP's trim() does —; '' for none. */
export function priceUnit(style: PriceStyleData): string {
  return trimmedAscii(style.unit)
}

/** Whether the unit holds a Latin letter: formatPrice then isolates the number and its unit, read left to right. */
export function latinPriceUnit(style: PriceStyleData): boolean {
  return /[A-Za-z]/.test(priceUnit(style))
}

/** A figure of the style's (priceNumber's, or one signed by hand) with the unit after it, as formatPrice sets one. */
export function withPriceUnit(figure: string, style: PriceStyleData): string {
  const unit = priceUnit(style)
  if (unit === '') return figure
  // A Latin unit is isolated, so right-to-left text keeps the number before it.
  return latinPriceUnit(style) ? `\u2068${figure} ${unit}\u2069` : `${figure} ${unit}`
}

/**
 * Money::digits(): the whole Toman of an amount ("120000.00", "-12.5", Persian digits and thousands set apart in threes
 * too; a number with at most two decimals), rounded to two decimals and then to whole, each half away from zero; zero is
 * never below. Throws for text that is no amount, «۱٬۵» too.
 */
function wholeToman(toman: number | string): { negative: boolean; digits: string } {
  const typed = typeof toman === 'number' ? (Number.isInteger(toman) ? String(toman) : toman.toFixed(2)) : latinText(trimmedAscii(toman))
  const text = /^-?[0-9]{1,3}(?:,[0-9]{3})+(?:\.[0-9]+)?$/.test(typed) ? typed.replace(/,/g, '') : typed
  const match = /^([+-]?)([0-9]+)(?:\.([0-9]+))?$/.exec(text)
  if (match === null) throw new RangeError(`Not an amount of Toman: ${String(toman)}`)
  const [, sign = '', whole = '', fraction = ''] = match
  const places = Math.max(fraction.length, 3)
  const scaled = BigInt(whole + fraction.padEnd(places, '0'))
  const hundredths = (scaled + 5n * 10n ** BigInt(places - 3)) / 10n ** BigInt(places - 2)
  const digits = ((hundredths + 50n) / 100n).toString()
  return { negative: sign === '-' && digits !== '0', digits }
}

/**
 * The number alone, «۸۸۰», for where the unit stands apart (PriceStyle::number()): the whole Toman in the style's
 * currency, its last `zeros` digits split off as a fraction with its trailing zeros dropped — never rounded —, grouped by
 * three. Below zero a leading «-»; zero is «۰».
 */
export function priceNumber(toman: number | string, style: PriceStyleData): string {
  const { negative, digits: whole } = wholeToman(toman)
  const digits = (BigInt(whole) * 10n ** BigInt(CURRENCY_EXPONENT[style.currency])).toString()
  const zeros = style.zeros
  const integer = digits.length > zeros ? digits.slice(0, digits.length - zeros) : '0'
  const fraction = zeros === 0 ? '' : digits.slice(-zeros).padStart(zeros, '0').replace(/0+$/, '')
  const shown = integer.replace(/(?<=[0-9])(?=(?:[0-9]{3})+$)/g, '٬') + (fraction === '' ? '' : `٫${fraction}`)
  return (negative ? '-' : '') + toPersianDigits(shown)
}

/** An amount of Toman as the style shows it (PriceStyle::format()): «۸۸۰ ت»; the number alone when it has no unit. */
export function formatPrice(toman: number | string, style: PriceStyleData): string {
  return withPriceUnit(priceNumber(toman, style), style)
}

/**
 * Whether the style shows every amount exactly as full Toman does («۸۸۰٬۰۰۰ تومان»; PriceStyle::showsFullToman()):
 * Toman with no zero dropped, or Rial with one, under «تومان». Where it does not, what moves money shows the full Toman
 * beside it.
 */
export function showsFullToman(style: PriceStyleData): boolean {
  return style.zeros === CURRENCY_EXPONENT[style.currency] && priceUnit(style) === MONEY_UNIT
}

/**
 * Typed text as readPrice() matches it: Input::numberOf()'s (numberText) — the isolates formatPrice puts around a Latin
 * unit dropped with every direction mark, so a price copied from a message reads back —, «ي» and «ك» as «ی» and «ک», «'»
 * a comma, Latin lowered.
 */
function normalized(typed: string): string {
  return numberText(typed)
    .replace(/ي/g, 'ی')
    .replace(/ك/g, 'ک')
    .replace(/'/g, ',')
    .replace(/[A-Z]/g, (letter) => letter.toLowerCase())
}

/**
 * The style's unit as readPrice() matches it — its words apart as typed text may hold them —; null for none. A unit that
 * starts with a figure («۱۰۰۰») stands apart from the number, so it never takes a bare number's last digits.
 */
function unitPattern(style: PriceStyleData): string | null {
  const words = normalized(style.unit)
    .split(new RegExp(`${GAP_CLASS}+`, 'u'))
    .filter((word) => word !== '')
  if (words.length === 0) return null
  return (/^[0-9.,]/.test(words[0] ?? '') ? GAP_CLASS : '') + words.map((word) => word.replace(/[\\^$.*+?()[\]{}|/]/g, '\\$&')).join(GAP)
}

/**
 * readPrice()'s number in Toman: a scale, or a word of a currency (not the unit: readPrice tries that first), counts
 * absolutely in the currency named (else the style's); anything else is × 10^zeros of the style's currency. The decimal
 * point is moved on the digits; null for a fraction readPrice does not take (with a word alone, or where the style shows
 * Toman digits, any but «.0» and «.00»; else more digits than its zeros), a fraction of a Toman left, or more than
 * AMOUNT_MOST.
 */
function tomanOf(whole: string, fraction: string, scale: string, named: Currency | null, style: PriceStyleData): number | null {
  const wholeDigits = whole.replace(/[, ]/g, '')
  const absolute = scale === '' && named !== null
  const scales = style.currency !== 'toman' || style.zeros > 0
  const shown = fraction === '' || (!absolute && scales ? fraction.length <= style.zeros : /^0{1,2}$/.test(fraction))
  if (wholeDigits.length > 12 || !shown) return null
  const [currency, shift]: [Currency, number] = scale !== '' ? [named ?? style.currency, SCALE_EXPONENT[scale] ?? 0] : named !== null ? [named, 0] : [style.currency, style.zeros]
  let point = wholeDigits.length + shift - CURRENCY_EXPONENT[currency]
  let digits = wholeDigits + fraction
  if (point < 0) {
    digits = '0'.repeat(-point) + digits
    point = 0
  }
  digits = digits.padEnd(point, '0')
  if (/[^0]/.test(digits.slice(point))) return null
  const toman = digits.slice(0, point).replace(/^0+/, '')
  return toman.length <= String(AMOUNT_MOST).length && Number(toman) <= AMOUNT_MOST ? Number(toman) : null
}

/**
 * What a customer typed, as whole Toman (PriceStyle::read()): NUMBER [SCALE] [WORD] — the style's unit tried first, then
 * «هزار»/«میلیون» and a word of Toman or Rial; direction marks dropped. A number alone or with the unit counts in the unit
 * shown; a scale, or a word of Toman or Rial that is not the unit, counts absolutely in the currency it names («۲۰۰٬۰۰۰
 * تومان» is 200,000 Toman wherever the unit is not «تومان»). A fraction: with a word alone «.0»/«.00»; else at most `zeros`
 * digits where the style scales, «.0»/«.00» where it does not. Null for anything else.
 */
export function readPrice(typed: string, style: PriceStyleData): number | null {
  const text = normalized(typed)
  const number = `(${WHOLE})(?:\\.([0-9]+))?${GAP}`
  const scale = `(${Object.keys(SCALE_EXPONENT).join('|')})${GAP}`
  const unit = unitPattern(style)

  // The unit alone first — «۸۸۰ هزار تومان» is that unit's 880 —, then a scale with a word of a currency, which names
  // its currency even where it is the unit too, and last a scale before a unit that is none («۸۸۰ هزار T»).
  const unitAlone = unit === null ? null : new RegExp(`^${number}(?:${unit})$`, 'u').exec(text)
  if (unitAlone) return tomanOf(unitAlone[1] ?? '', unitAlone[2] ?? '', '', null, style)

  const worded = new RegExp(`^${number}(?:${scale})?(?:(${TOMAN_WORDS})|(${RIAL_WORDS}))?$`, 'u').exec(text)
  if (worded) {
    const named: Currency | null = worded[4] !== undefined ? 'toman' : worded[5] !== undefined ? 'rial' : null
    return tomanOf(worded[1] ?? '', worded[2] ?? '', worded[3] ?? '', named, style)
  }

  const unitScaled = unit === null ? null : new RegExp(`^${number}${scale}(?:${unit})$`, 'u').exec(text)
  return unitScaled ? tomanOf(unitScaled[1] ?? '', unitScaled[2] ?? '', unitScaled[3] ?? '', null, style) : null
}
