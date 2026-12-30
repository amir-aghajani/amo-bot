/*
 * Prices written in a currency (a plan's «ارز قیمت», the extras list's, the builder's tiers) as the panels read, show and
 * preview them — the mirror of Rates\Support\Converter and Catalog\Support\Amounts, with decimal text and BigInt, never
 * a float: a typed amount read as the server reads it (amountIn), what it comes to in Toman at a pricing rate — a plan's
 * rounded up to the owner's step, an extra's and the builder's to whole Toman (tomanAt) —, and how a foreign amount
 * and a rate are shown. Toman (IRT) goes the way the panels have always taken it (lib/format's tomanOf).
 */
import type { CurrencyCode, CurrencyOption } from '@/lib/api-types'
import { amountDraft, formatMoney, numberText, tomanOf, toPersianDigits, WHOLE } from '@/lib/format'

/** The shop's own currency, its ledger: a price in it is its own Toman. */
export const TOMAN: CurrencyCode = 'IRT'

/** What reading an amount needs of its currency: its code and its decimals (`CurrencyOption`). */
export type CurrencyUnit = Pick<CurrencyOption, 'code' | 'scale'>

/** Toman, as a list priced in it reads its amounts — the currency of every list until one is chosen. */
export const TOMAN_UNIT: CurrencyUnit = { code: TOMAN, scale: 0 }

/** The places a plan's price per GB may have in another currency than Toman, at least (Amounts::PER_GB_PLACES). */
export const PER_GB_PLACES = 4

/**
 * What a plan's price per GB in `currency` is read in: its own decimals, PER_GB_PLACES at least — a GB is priced in small
 * sums (0.025 dollars) —; Toman whole, as every price (Amounts::perGbScale()).
 */
export function perGbUnit({ code, scale }: CurrencyUnit): CurrencyUnit {
  return { code, scale: code === TOMAN ? scale : Math.max(scale, PER_GB_PLACES) }
}

/** The most whole units an amount typed in a foreign currency has (Currency::WHOLE_DIGITS). */
const FOREIGN_WHOLE_DIGITS = 9

/** An amount in numberText()'s text, as Converter::amount() matches it: Input::WHOLE and any number of decimals. */
const TYPED = new RegExp(`^(${WHOLE})(?:\\.([0-9]+))?$`)

/** A decimal as the API writes one: digits, a point and more digits. */
const DECIMAL = /^(\d+)(?:\.(\d+))?$/

/**
 * An amount typed in a foreign currency as Converter::amount() reads it — Persian digits and «٫», thousands set apart by
 * commas, «،» too («5,250» and «۵،۲۵۰» are 5250; «5,25» is nothing) —, every place of its scale written ("5" dollars is "5.00"); null when it
 * is not above zero, has more decimals than `scale` or more than nine whole digits.
 */
export function foreignAmountOf(typed: string, scale: number): string | null {
  const match = TYPED.exec(numberText(typed))
  if (!match) return null
  const whole = (match[1] ?? '').replace(/[, ]/g, '').replace(/^0+/, '')
  const fraction = (match[2] ?? '').replace(/0+$/, '')
  if (whole.length > FOREIGN_WHOLE_DIGITS || fraction.length > scale) return null
  const amount = `${whole === '' ? '0' : whole}${scale > 0 ? `.${fraction.padEnd(scale, '0')}` : ''}`
  return /[1-9]/.test(amount) ? amount : null
}

/** Nothing, in `currency` as it is kept ("0" Toman, "0.00" dollars). */
export function zeroIn(currency: CurrencyUnit): string {
  return currency.scale > 0 ? `0.${'0'.repeat(currency.scale)}` : '0'
}

/**
 * A price typed in `currency` as the server reads it (Catalog\Support\Amounts::typed()): Toman whole, as tomanOf reads
 * it («۵۰ هزار تومان» too); another currency at most its decimals (foreignAmountOf). Zero only where it means something
 * (`zero`: a free plan); null for anything else.
 */
export function amountIn(typed: string, currency: CurrencyUnit, { zero = false }: { zero?: boolean } = {}): string | null {
  if (currency.code === TOMAN) {
    const toman = tomanOf(typed)
    return toman === null || (!zero && toman < 1) ? null : String(toman)
  }
  const amount = foreignAmountOf(typed, currency.scale)
  if (amount !== null) return amount
  return zero && /^0+(?:\.0+)?$/.test(numberText(typed)) ? zeroIn(currency) : null
}

/**
 * A typed price as the server reads it, for a form's `reads` (what `dirty` compares): blank is none (null), a price
 * read is it at its scale («۵٫۵» and "5.50" are one), anything else the text trimmed.
 */
export function amountReadIn(typed: string, currency: CurrencyUnit): string | null {
  if (typed.trim() === '') return null
  return amountIn(typed, currency, { zero: true }) ?? typed.trim()
}

/**
 * A kept price as its field starts from it: Toman whole in Latin digits ("120000.00" → "120000"); another currency as
 * it is kept ("5.25"), never rounded; none blank.
 */
export function amountDraftIn(kept: string | null, code: CurrencyCode): string {
  if (kept === null) return ''
  return code === TOMAN ? amountDraft(kept) : kept
}

/** A decimal's digits as one whole number and how many of them follow the point; null for anything else. */
function digitsOf(decimal: string): { digits: bigint; places: number } | null {
  const match = DECIMAL.exec(decimal.trim())
  if (!match) return null
  const fraction = match[2] ?? ''
  return { digits: BigInt(`${match[1] ?? '0'}${fraction}`), places: fraction.length }
}

/**
 * `amount` of a currency in whole Toman at `rate` (Toman per unit), rounded up to a multiple of `step` — a plan's price
 * to the owner's step, an extra's unit and a built service's sum to whole Toman (step 1) — as Converter::toToman()
 * works it out; null for an amount or a rate it would refuse (a rate not above zero, a step below one).
 */
export function tomanAt(amount: string, rate: string, step = 1): string | null {
  const price = digitsOf(amount)
  const per = digitsOf(rate)
  if (price === null || per === null || per.digits <= 0n || !Number.isInteger(step) || step < 1) return null
  const exact = price.digits * per.digits
  const unit = BigInt(step) * 10n ** BigInt(price.places + per.places)
  let steps = exact / unit
  if (steps * unit < exact) steps += 1n
  return (steps * BigInt(step)).toString()
}

/**
 * What `amount` (as kept in `currency`) comes to in whole Toman now: Toman as it is; another currency at its pricing
 * rate, rounded up to `step` — a plan's price to the owner's step (PlanRepricer), an extra's unit and a built service's
 * sum to whole Toman (step 1, SellingCurrencies::wholeToman()); null while its rate is not usable.
 */
export function tomanNow(amount: string, currency: Pick<CurrencyOption, 'code' | 'pricing_rate'>, step: number): string | null {
  if (currency.code === TOMAN) return digitsOf(amount) === null ? null : (amount.split('.')[0] ?? null)
  return currency.pricing_rate === null ? null : tomanAt(amount, currency.pricing_rate, step)
}

/** `amount` (at `scale`) as a whole number of its smallest unit: "1.20" at 2 is 120n. */
function unitsOf(amount: string, scale: number): bigint {
  const [whole = '0', fraction = ''] = amount.split('.')
  return BigInt(`${whole}${fraction.padEnd(scale, '0').slice(0, scale)}`)
}

/** A whole number of a currency's smallest unit as its amount, every place written: 120n at 2 is "1.20". */
function amountOfUnits(units: bigint, scale: number): string {
  if (scale === 0) return units.toString()
  const text = units.toString().padStart(scale + 1, '0')
  return `${text.slice(0, -scale)}.${text.slice(-scale)}`
}

/** `amount` (as kept in `currency`) `times` over, at its scale — a unit price times a quantity (Amounts::times()). */
export function timesIn(amount: string, times: number, currency: CurrencyUnit): string {
  return amountOfUnits(unitsOf(amount, currency.scale) * BigInt(times), currency.scale)
}

/** Two amounts (as kept in `currency`) added, at its scale (Amounts::add()). */
export function addIn(a: string, b: string, currency: CurrencyUnit): string {
  return amountOfUnits(unitsOf(a, currency.scale) + unitsOf(b, currency.scale), currency.scale)
}

/** The currencies nobody knows by their code, by what they are called: Telegram's Star, and TON's coin, renamed since. */
const UNITS: Readonly<Record<string, string>> = { XTR: 'Stars', TON: 'GRAM' }

/** What follows an amount of a currency in Latin (Currency::unit()): its code, but for UNITS. */
export function currencyUnit(code: string): string {
  return UNITS[code] ?? code
}

/** A foreign amount as it is shown beside Persian words — Latin, its unit after it: «5.00 USD», «250 Stars» (set apart in a <bdi>). */
export function formatForeign(amount: string, code: string): string {
  return `${amount} ${currencyUnit(code)}`
}

/**
 * An amount of `currency` shown: Toman as the panels show money («۱۲۰٬۰۰۰ تومان»), another currency Latin with its code
 * (formatForeign).
 */
export function formatIn(amount: string, currency: Pick<CurrencyUnit, 'code'>): string {
  return currency.code === TOMAN ? formatMoney(amount) : formatForeign(amount, currency.code)
}

const groups = new Intl.NumberFormat('fa-IR')

/**
 * A rate — Toman per unit, decimal text up to eight places ("296112", "13865.1") — in Persian digits, its whole part in
 * groups of three and every decimal it has kept («۱۳٬۸۶۵٫۱»): never through a float, so a coin's rate is shown as kept.
 */
export function formatRate(rate: string): string {
  const match = DECIMAL.exec(rate.trim())
  if (!match) return rate
  const fraction = (match[2] ?? '').replace(/0+$/, '')
  return `${groups.format(BigInt(match[1] ?? '0'))}${fraction === '' ? '' : `٫${toPersianDigits(fraction)}`}`
}

/** The most whole digits a manual rate has (RateSettings::MANUAL_DIGITS). */
const MANUAL_DIGITS = 13

/**
 * A manual rate typed as RateSettings reads it — Toman per unit, Persian digits and «٫» for the point, a comma (or a
 * space) only between groups of three digits («13,865.1»; «13865,1» is no number), at most eight decimals —, as kept
 * ("13865.1"); null for anything it refuses, zero among them.
 */
export function manualRateOf(typed: string): string | null {
  const match = /^(\d{1,3}(?:[, ]\d{3})+|\d+)(?:\.(\d{1,8}))?$/.exec(numberText(typed))
  if (!match) return null
  const whole = (match[1] ?? '').replace(/[, ]/g, '').replace(/^0+(?=\d)/, '')
  if (whole.length > MANUAL_DIGITS) return null
  const fraction = (match[2] ?? '').replace(/0+$/, '')
  const rate = `${whole}${fraction === '' ? '' : `.${fraction}`}`
  return /[1-9]/.test(rate) ? rate : null
}

/**
 * A percent typed as RateSettings::percent() reads it — at most two decimals, «٫» for the point, a minus sign before one below zero, no comma — within `bounds`, as kept ("1.5", "-2"); null for anything it refuses.
 */
export function percentOf(typed: string, [low, high]: readonly [number, number]): string | null {
  const match = /^(-?)(\d+(?:\.\d{1,2})?)$/.exec(numberText(typed))
  if (!match) return null
  const [whole = '0', fraction = ''] = (match[2] ?? '').split('.')
  const decimals = fraction.replace(/0+$/, '')
  const magnitude = `${whole.replace(/^0+(?=\d)/, '')}${decimals === '' ? '' : `.${decimals}`}`
  const percent = match[1] === '-' && magnitude !== '0' ? `-${magnitude}` : magnitude
  return Number(percent) >= low && Number(percent) <= high ? percent : null
}

/**
 * A rate's markup in words, never a sign that the right-to-left line would move: «۱٫۵ درصد بالاتر», «۲ درصد پایین‌تر»,
 * «بدون افزایش یا کاهش».
 */
export function markupWords(percent: string): string {
  if (Number(percent) === 0) return 'بدون افزایش یا کاهش'
  return percent.startsWith('-') ? `${formatRate(percent.slice(1))} درصد پایین‌تر` : `${formatRate(percent)} درصد بالاتر`
}

/** «هر دلار آمریکا ۲۹۶٬۱۱۲ تومان»: a currency's rate in words. */
export function formatRateOf(name: string, rate: string): string {
  return `هر ${name} ${formatRate(rate)} تومان`
}
