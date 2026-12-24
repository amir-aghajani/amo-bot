import { formatMoney } from '@/lib/format'

/** A plan's price in words: its amount, or «رایگان» for one of nothing. */
export function priceWords(price: string): string {
  return Number(price) === 0 ? 'رایگان' : formatMoney(price)
}
