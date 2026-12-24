/*
 * Arithmetic on amounts of money as the API writes them — decimal strings, "120000.00" —, in BigInt: never a float, as
 * the server's never is (app/Support/Money.php). How an amount is shown is lib/format's and lib/prices'.
 */

/** An amount without its point: "-12.50" is -1250 at 2 places. Throws for text that is not an amount. */
function parsed(amount: string): { value: bigint; places: number } {
  const match = /^(-?[0-9]+)(?:\.([0-9]+))?$/.exec(amount)
  if (match === null) throw new RangeError(`Not an amount: ${amount}`)
  const [, whole = '', fraction = ''] = match

  return { value: BigInt(whole + fraction), places: fraction.length }
}

/** parsed()'s inverse: -1250 at 2 places is "-12.50"; nothing is never below zero. */
function written(value: bigint, places: number): string {
  const digits = String(value < 0n ? -value : value).padStart(places + 1, '0')
  const sign = value < 0n ? '-' : ''

  return places === 0 ? sign + digits : `${sign}${digits.slice(0, -places)}.${digits.slice(-places)}`
}

/** `a` plus `sign` times `b`, with the decimals of whichever has more. */
function combined(a: string, b: string, sign: 1n | -1n): string {
  const [one, other] = [parsed(a), parsed(b)]
  const places = Math.max(one.places, other.places)

  return written(one.value * 10n ** BigInt(places - one.places) + sign * other.value * 10n ** BigInt(places - other.places), places)
}

/** `a` plus `b`, exactly, with the decimals of whichever has more. Throws for text that is not an amount. */
export function addAmounts(a: string, b: string): string {
  return combined(a, b, 1n)
}

/**
 * `amount` less `less`, exactly, with the decimals of whichever has more: "100000.10" less "99999.90" is "0.20", "30"
 * less "50.00" is "-20.00". Throws for text that is not an amount.
 */
export function subtractAmounts(amount: string, less: string): string {
  return combined(amount, less, -1n)
}

/** `amount` `times` over, a whole number, at its own decimals: "0.03" seven times is "0.21" (Money::times()). */
export function timesAmount(amount: string, times: number): string {
  const { value, places } = parsed(amount)

  return written(value * BigInt(times), places)
}

/** `percent` percent, a whole number, of `amount`, in whole Toman rounded down (Money::percentOf()). */
export function percentOfAmount(amount: string, percent: number): string {
  const { value, places } = parsed(amount)

  return written((value * BigInt(percent)) / (100n * 10n ** BigInt(places)), 0)
}
