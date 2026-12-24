import { useQuery } from '@tanstack/react-query'
import type { CurrencyCode, CurrencyOption } from '@/lib/api-types'
import { TOMAN } from '@/lib/currencies'
import { currenciesQuery } from '@/lib/queries'

/**
 * A currency while the list is not read (or could not be): Toman as it is; another by its code alone, no rate — and
 * eight decimals, the most any currency takes, so what is typed is read as typed and the server says the rest.
 */
function unread(code: CurrencyCode): CurrencyOption {
  return code === TOMAN
    ? { code, name: 'تومان', symbol: TOMAN, scale: 0, usable: true, reason: null, pricing_rate: '1' }
    : { code, name: code, symbol: code, scale: 8, usable: false, reason: null, pricing_rate: null }
}

/**
 * The currencies a price form offers (`GET /currencies`): the list, the owner's rounding step, and one currency by its
 * code — as the list has it, or by its code alone while the list is not read (`read` false: nothing is said of its rate
 * then, neither that it is usable nor that it is not).
 */
export function useCurrencies() {
  const query = useQuery(currenciesQuery)
  const list = query.data?.currencies
  const of = (code: CurrencyCode): CurrencyOption => list?.find((currency) => currency.code === code) ?? unread(code)

  return { query, list, read: list !== undefined, step: query.data?.rounding_step ?? null, of }
}
