import { toLatinDigits } from '@/lib/format'

/**
 * A clock's list (the hours or the minutes, two digits each: `values`) picked by typing: the digit just typed, Persian or
 * Latin (`key`), after the digits typed a moment before (`pending`) — the value to pick and the digits to go on from. A
 * second digit joins the first when the two are one of the values («۳» then «۷» is 37); else it starts again on its own
 * (hours: 2 then 7 is 07). Null for a key that is no digit.
 */
export function typedClockValue(values: readonly string[], pending: string, key: string): { value: string; digits: string } | null {
  const digit = toLatinDigits(key)
  if (!/^\d$/.test(digit)) return null
  const joined = pending.length === 1 ? pending + digit : ''
  const digits = values.includes(joined) ? joined : digit
  const value = digits.padStart(2, '0')
  return values.includes(value) ? { value, digits } : null
}
