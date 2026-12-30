import { useCallback, useRef } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useNavigate } from 'react-router'
import { askedAnew, judged } from '@/apps/app/lib/attempt'
import { goPay } from '@/apps/app/lib/checkout'
import { useHold } from '@/apps/app/lib/hold'
import { keys, queryClient } from '@/apps/app/lib/query'
import { fieldProblem, problemOf } from '@/apps/app/lib/store'
import { useAttempt } from '@/apps/app/parts/checkout/attempt'
import { result } from '@/apps/app/telegram/haptics'
import { Refusal } from '@/apps/app/ui/states'
import { told } from '@/apps/app/ui/toaster'
import { ApiError, stateChanged } from '@/lib/api'
import type { StoreCheckoutResponse } from '@/lib/api-types'

/*
 * Sending an ordering request — a purchase, a built service, a renewal, an extra, a top-up — as the Store API asks: with
 * its attempt's Idempotency-Key (parts/checkout/attempt), pressed again by the customer after no answer or a server
 * failure: the order made then, once paid, is the answer — said so, whatever was asked this time —, and one still unpaid
 * made otherwise (another way to pay, other gifts, the price before) is asked for at once under a new key. A price the shop no
 * longer asks (a 409 on `expected_amount`, or a 422 on a usage plan's `expected_gb_price`,
 * naming the price now), or gifts it would not bring any more (a 409 on `expected_gifts`), is said in the shop's words
 * for the customer to confirm, and the screen reads it again; a 429 holds pay for its Retry-After. Every refusal the
 * screen shows by the field it is under, or in <OrderNotice>. The answer opens the payment (lib/checkout).
 */

/** The shop costs it otherwise now than the price shown (a 409 on `expected_amount`), or a GB of a usage plan (a 422 on `expected_gb_price`). */
export function repriced(error: unknown): boolean {
  if (!(error instanceof ApiError)) return false
  return (error.status === 409 && error.field('expected_amount') !== undefined) || (error.status === 422 && error.field('expected_gb_price') !== undefined)
}

/** The gifts shown are not those the order would bring now (a 409 on `expected_gifts`), or the one picked is not offered any more (a 422 on `gift_picks`). */
export function regifted(error: unknown): boolean {
  if (!(error instanceof ApiError)) return false
  return (error.status === 409 && error.field('expected_gifts') !== undefined) || (error.status === 422 && error.field('gift_picks') !== undefined)
}

/** The shop answered and refused the request (a 4xx): it says why, for the screen to show. */
const refused = (error: unknown): boolean => error instanceof ApiError && error.status > 0 && error.status < 500

/** Told with the order a request sent again came to, once it is paid: one order, whichever of the two presses made it. */
const ONCE = 'این سفارش فقط یک بار ثبت و حساب شده است.'

interface Ordering<B> {
  /** Send the order, with its attempt's key. */
  send: (body: B) => void
  busy: boolean
  /** The shop asked to wait (a 429): pay is held until its Retry-After passed. */
  held: boolean
  /** The last refusal was the price, or the gifts: the customer confirms the new ones. */
  repriced: boolean
  /** The last refusal was a conflict (a 409): what the screen showed moved on meanwhile. */
  conflict: boolean
  /** The last refusal under one of the request's fields. */
  problem: (field: string) => string | undefined
  /** The last refusal, in the customer's words, unless it is under one of `fields` (shown by their own inputs); null for none. */
  notice: (fields: readonly string[]) => string | null
  /**
   * Forget the last refusal: the customer changed what they order, so it no longer says anything of it — not while an
   * order is on its way (pay stays held). The same function every time.
   */
  dismiss: () => void
  /** `change`, after forgetting the last refusal as `dismiss` does (a new function each time: not for an effect's dependencies). */
  changing: <A extends unknown[]>(change: (...args: A) => void) => (...args: A) => void
}

/**
 * The checkout's ordering request: `send(body)` posts it with `post(body, key)`. `onRefused` hears every refusal (a 4xx),
 * for the screen to read again what it was refused for (the price, the plan, the ways to pay).
 */
export function useOrdering<B>(post: (body: B, key: string) => Promise<StoreCheckoutResponse>, onRefused?: (error: unknown) => void): Ordering<B> {
  const navigate = useNavigate()
  const attempt = useAttempt()
  const { held, hold } = useHold()

  // Whether an order is on its way. Its refusal is forgotten only once it answered: forgetting it meanwhile would forget
  // that it is on its way too — pay would turn on again, and a changed order go out as a second one beside it.
  const flying = useRef(false)
  // The order left without an answer: pressed again with nothing changed by the customer, it goes again exactly as it
  // was — what the screen read since (a gift it may have used up itself) makes no second order of it.
  const unanswered = useRef<B | null>(null)
  const mutation = useMutation({
    mutationFn: async (body: B) => {
      const again = attempt.open(body)
      try {
        return { ...(await post(body, attempt.key(body))), again }
      } catch (error) {
        if (!askedAnew(error, again)) throw error
        // Its order waits unpaid, made otherwise: a new attempt finds it, or makes the one asked for now.
        attempt.failed(error, body)
        return { ...(await post(body, attempt.key(body))), again: false }
      }
    },
    meta: { quiet: true },
    onSuccess: ({ checkout, again }, body) => {
      unanswered.current = null
      attempt.done(body)
      if (again && (checkout.outcome === 'settled' || checkout.outcome === 'processing')) told(ONCE)
      goPay(navigate, checkout)
    },
    onError: (error, body) => {
      result(repriced(error) || regifted(error) || stateChanged(error) ? 'warning' : 'error')
      attempt.failed(error, body)
      // One the shop would not even judge (a 429) leaves an earlier one's outcome as unknown as it was.
      if (judged(error)) unanswered.current = null
      if (!refused(error)) {
        unanswered.current = body
        return
      }
      hold(error)
      // A wallet too short was charged what its usage owed as it was asked: less is in it than the screen says.
      if (fieldProblem(error, 'method_id') !== undefined) void queryClient.invalidateQueries({ queryKey: keys.wallet })
      onRefused?.(error)
    },
    onSettled: () => {
      flying.current = false
    },
  })
  const { error, reset, mutate } = mutation
  const dismiss = useCallback(() => {
    if (flying.current) return
    unanswered.current = null
    reset()
  }, [reset])

  return {
    // A second tap before the button is drawn busy sends nothing more.
    send: (body) => {
      if (flying.current) return
      flying.current = true
      mutate(unanswered.current ?? body)
    },
    busy: mutation.isPending,
    held,
    repriced: repriced(error) || regifted(error),
    conflict: error instanceof ApiError && error.status === 409,
    problem: (field) => fieldProblem(error, field),
    notice: (fields) => (error === null || fields.some((field) => fieldProblem(error, field) !== undefined) ? null : problemOf(error)),
    dismiss,
    changing:
      (change) =>
      (...args) => {
        dismiss()
        change(...args)
      },
  }
}

/**
 * The fields a purchase's checkout (a plan's, a built service's) shows a refusal under, beside their inputs: the name's
 * while it is asked (`name`: asksName()), the code, the location's while there is a choice of one (`locations`), the
 * way to pay's while it is asked (not for a free order). Any other refusal is <OrderNotice>'s — a name refused while no
 * name is asked among them.
 */
export function purchaseFields({ locations, name, free }: { locations: number; name: boolean; free: boolean }): string[] {
  return [...(name ? ['name_mode', 'client_name'] : []), 'discount_code', ...(locations > 1 ? ['server_id'] : []), ...(free ? [] : ['method_id'])]
}

/**
 * The order's refusal no field shows: the price or the gifts changed, or what a renewal replaces (a warning: look again
 * and confirm it), or why it was not made. One on `status` is a warning too: nothing failed, the order or the shop is just
 * not where it may be paid now — an earlier payment of the order is being confirmed, or with support, and it must not be
 * paid twice. With `conflictWarns`, every conflict (a 409) is a warning as well: on the renewal screen a 409 without a
 * field may be a renewal paid and not made — another renewal of the service came first —, its money in the wallet, which
 * the shop's message says; nothing failed for the customer to fix (the answer carries no mark of its own to tell it from
 * an order closed elsewhere a moment ago).
 */
export function OrderNotice<B>({ ordering, fields, conflictWarns = false }: { ordering: Ordering<B>; fields: readonly string[]; conflictWarns?: boolean }) {
  const text = ordering.notice(fields)
  if (text === null) return null
  const warns = ordering.repriced || ordering.problem('expected_replaces') !== undefined || ordering.problem('status') !== undefined || (conflictWarns && ordering.conflict)

  return (
    <Refusal tone={warns ? 'warning' : 'danger'} rise>
      {text}
    </Refusal>
  )
}
