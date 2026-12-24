import { useQuery } from '@tanstack/react-query'
import { useReadFailure } from '@/components/page'
import { api } from '@/lib/api'
import type { ManualOrderGiftOffer, ManualOrderGiftsResponse } from '@/lib/api-types'
import { tomanOf } from '@/lib/format'
import { queryKeys } from '@/lib/query-keys'
import { useSettled } from '@/lib/use-settled'
import { sameData } from '@/lib/utils'

/** A paid order of a plan as support makes it by hand, so far. */
interface GiftedOrder {
  customer: number
  plan: number
  server: number
  /** The amount as typed; blank or no amount yet reads the gifts at the plan's price. */
  amount: string
}

export interface OrderGifts {
  /** What the order gives the customer, offer by offer; null while nothing is read of it. */
  offers: readonly ManualOrderGiftOffer[] | null
  /** What names them, for the order to send back (`expected_gifts`). */
  key: string | null
  /** The order's gifts are not on screen yet: its first read, or another amount's. */
  waiting: boolean
  failure: ReturnType<typeof useReadFailure>
  /** Reads them afresh: the server says they changed. */
  refetch: () => Promise<unknown>
}

/**
 * The gifts an order support makes by hand would give its customer (`GET /users/{id}/orders/gifts`), as the server works
 * them out: a first purchase, a cap, the server's panel and the amount all told. Null for an order that gives none (free,
 * of support's own numbers) or is not picked yet. An amount being typed is asked once it settles, the last answer
 * standing meanwhile.
 */
export function useOrderGifts(order: GiftedOrder | null): OrderGifts {
  const typed = String((order && tomanOf(order.amount)) || '')
  const amount = useSettled(typed)
  const key = [...queryKeys.orderGifts(order?.customer ?? 0), order?.plan ?? 0, order?.server ?? 0, amount]
  const read = useQuery({
    queryKey: key,
    queryFn: () =>
      api.get<ManualOrderGiftsResponse>(
        `/users/${order?.customer}/orders/gifts`,
        new URLSearchParams({ plan_id: String(order?.plan), server_id: String(order?.server), ...(amount === '' ? {} : { amount }) }),
      ),
    enabled: order !== null,
    placeholderData: (last, of) => (of !== undefined && sameData(of.queryKey.slice(0, -1), key.slice(0, -1)) ? last : undefined),
  })
  const failure = useReadFailure(read, key.join(' '))
  const data = order === null ? undefined : read.data

  return {
    offers: data?.gifts ?? null,
    key: data?.gifts_key ?? null,
    waiting: order !== null && (data === undefined || read.isPlaceholderData || amount !== typed),
    failure,
    refetch: read.refetch,
  }
}
