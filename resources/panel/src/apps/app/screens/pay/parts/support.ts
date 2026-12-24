import { useNavigate } from 'react-router'
import { useShop } from '@/apps/app/lib/session'
import { openAddress } from '@/apps/app/telegram/webapp'
import type { StoreOrder } from '@/lib/api-types'

/**
 * «پیام به پشتیبانی» of an order's payment: opens the shop's support link — or, for a shop that gives none, a new ticket
 * in the app, about the order's service when it has one —, so a payment support must settle never ends without a way to them.
 */
export function useSupportDoor(order: StoreOrder): () => void {
  const navigate = useNavigate()
  const link = useShop().data?.support?.url ?? null

  return () => {
    if (link !== null) openAddress(link)
    else navigate(order.subscription === null ? '/support/new' : `/support/new?subscription=${order.subscription.id}`)
  }
}
