import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { api } from '@/lib/api'
import type { OrderResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'
import { usePressHold } from '@/lib/use-press-hold'

/** One gift of one order. */
interface Asked {
  order: number
  gift: number
}

/** The reads a gift given moves besides its order: the gifts' page, the customer's wallet, codes and services. */
const CHANGES = [
  queryKeys.orders,
  queryKeys.everyOrder,
  queryKeys.purchaseGifts,
  queryKeys.purchaseGiftReport,
  queryKeys.purchaseGiftsGiven,
  queryKeys.everyUser,
  queryKeys.everyUserWallet,
  queryKeys.subscriptions,
  queryKeys.discountCodes,
  queryKeys.dashboards,
]

/**
 * «دوباره بده»: one more try at a gift still waiting, or one that could not be given. Said by what it came to — given,
 * or still not, with why where the API says it —; `onAnswer` puts the order it answers in place. A refusal (given
 * meanwhile) is the error toast's, and the gift is read again: it is not what the screen shows. `running` is the gift
 * being given: from the press on, so a double click gives once.
 */
export function useGiveGift(onAnswer?: (order: OrderResponse['order']) => void): { running: number | null; give: (asked: Asked) => void } {
  const client = useQueryClient()
  const { press } = usePressHold()

  const { isPending, variables, mutate } = useMutation({
    mutationFn: ({ order, gift }: Asked) => api.post(`/orders/${order}/gifts/${gift}/give`),
    meta: { invalidates: CHANGES },
    onError: () => CHANGES.forEach((queryKey) => void client.invalidateQueries({ queryKey })),
    onSuccess: ({ order }, { gift: id }) => {
      onAnswer?.(order)
      const gift = order.gifts.find((each) => each.id === id)
      if (gift?.status === 'given') toast.success(`${gift.words} داده شد`)
      else toast.warning('هدیه هنوز داده نشد', { description: gift?.reason ?? 'خودکار دوباره تلاش می‌شود؛ کمی بعد دوباره نگاه کنید.' })
    },
  })

  return { running: isPending ? variables.gift : null, give: (asked) => press(() => mutate(asked)) }
}
