import { ApiError } from '@/lib/api'
import { isShownField } from '@/lib/shown-field'

/*
 * What tells one attempt at a request that moves money from another (parts/checkout/attempt keeps an Idempotency-Key per
 * attempt): what the customer is after — the plan or the service its screen is of, a package, an amount —, by value, and
 * nothing the screen may come to otherwise once an answer was lost: what it showed, and every choice of how. The first
 * may have emptied the wallet (another way to pay is offered then), used up the code or the gift; a screen opened again
 * forgot the name and the location. The shop answers the key with the order it made. And what an answer says of the
 * attempt: judged, it is over; anything else leaves unknown what the shop made of it.
 */

/** How they would have it: no other wish, whichever of these it comes with. `plan_id` is the screen's own, or a service's once renewed. */
const HOW: ReadonlySet<string> = new Set(['method_id', 'discount_code', 'gift_picks', 'plan_id', 'server_id', 'name_mode', 'client_name', 'method'])

/** The request's own mark: its fields but those above and what was only shown (isShownField()), at any depth (an extra's are inside). */
export function attemptMark(request: unknown): string {
  return JSON.stringify(request, (field, value: unknown) => (HOW.has(field) || isShownField(field) ? undefined : value)) ?? ''
}

/**
 * The shop judged the request and refused it (a 409 or a 422 of its own) — one at a time for a key, so nothing of it is
 * still under way —: it is known what became of it, and the next press is a new attempt. Any other failure does not say:
 * no answer, a server failure, too many requests or one of it still under way (a 429), a sign-in asked again, a proxy's page.
 */
export function judged(error: unknown): boolean {
  return error instanceof ApiError && error.facts.foreign !== true && (error.status === 409 || error.status === 422)
}

/**
 * The attempt's key came to an order still unpaid, and made otherwise than asked now — another way to pay, location, name
 * or gift (a 422 on `idempotency_key`), or, of a request sent `again`, at another price or with other gifts than shown
 * now (a 409 on `expected_…`: the order's own, not today's) —: known unpaid, it may be asked at once under a new key,
 * which finds that order or makes the one asked for.
 */
export function askedAnew(error: unknown, again: boolean): boolean {
  if (!judged(error) || !(error instanceof ApiError)) return false

  return error.status === 422 ? error.field('idempotency_key') !== undefined : again && Object.keys(error.errors).some(isShownField)
}

/** How long an open attempt is kept: past it, the same request is a new attempt (its order would be long cancelled). */
const KEPT_MS = 86_400_000

/** An attempt still open: its key, and when it was first sent. */
export interface OpenAttempt {
  key: string
  at: number
}

/** The attempts a device's storage kept (JSON), by their marks, but those too old or not ours to read. */
export function openAttempts(kept: string | null, now: number): Record<string, OpenAttempt> {
  if (kept === null) return {}
  try {
    const attempts = Object.entries(JSON.parse(kept) as Record<string, Partial<OpenAttempt> | null>)

    return Object.fromEntries(attempts.filter((attempt): attempt is [string, OpenAttempt] => typeof attempt[1]?.key === 'string' && typeof attempt[1].at === 'number' && now - attempt[1].at < KEPT_MS))
  } catch {
    return {}
  }
}
