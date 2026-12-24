import type { NavigateFunction } from 'react-router'
import { withGifts } from '@/apps/app/lib/gifts'
import { keys, queryClient } from '@/apps/app/lib/query'
import type { StoreCheckout } from '@/lib/api-types'

/*
 * What a checkout answered, handed from the screen that ordered (a plan, a built service, a renewal, extras, a top-up)
 * to the payment screen (`/pay/:orderId`). The answer holds what is shown once — the card to transfer to, the gateway's
 * page —, so it is kept for the order in this tab's storage: going back to the payment, or a reload, shows it again. A
 * checkout made again with its Idempotency-Key answers the same card and page.
 */

const PREFIX = 'amobot-app:checkout:'

/** Keep the checkout for its order. */
function rememberCheckout(checkout: StoreCheckout): void {
  try {
    sessionStorage.setItem(PREFIX + checkout.order.id, JSON.stringify(checkout))
  } catch {
    // Storage refused: the payment screen reads the order alone.
  }
}

/** The checkout kept for an order; null when none is (another tab, or the storage refused). */
export function rememberedCheckout(orderId: number): StoreCheckout | null {
  try {
    const kept = sessionStorage.getItem(PREFIX + orderId)
    if (kept === null) return null
    const checkout = JSON.parse(kept) as StoreCheckout
    return { ...checkout, order: withGifts(checkout.order) }
  } catch {
    return null
  }
}

/**
 * After an ordering request: keep its checkout, refresh what it changes (the wallet, the orders, the services, the
 * customer's own codes, the plans' prices and gifts for them), and open its payment screen in place of the ordering
 * screen.
 */
export function goPay(navigate: NavigateFunction, checkout: StoreCheckout): void {
  rememberCheckout(checkout)
  void queryClient.invalidateQueries({ queryKey: keys.me })
  void queryClient.invalidateQueries({ queryKey: keys.wallet })
  void queryClient.invalidateQueries({ queryKey: keys.orders })
  void queryClient.invalidateQueries({ queryKey: keys.subscriptions })
  void queryClient.invalidateQueries({ queryKey: keys.ownCodes })
  void queryClient.invalidateQueries({ queryKey: keys.plans })
  // A code checked or a package quoted before this order may not hold after it: asked again by the next checkout alone —
  // now, a code this order used up would cost the customer a try.
  void queryClient.invalidateQueries({ queryKey: keys.discountChecks, refetchType: 'none' })
  void queryClient.invalidateQueries({ queryKey: keys.customServices, refetchType: 'none' })
  navigate(`/pay/${checkout.order.id}`, { replace: true })
}
