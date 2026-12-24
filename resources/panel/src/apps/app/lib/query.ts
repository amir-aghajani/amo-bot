import { MutationCache, QueryCache, QueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { offline, problemOf, signedOut } from '@/apps/app/lib/store'
import { isTransportError } from '@/lib/api'

// A mutation's `meta.quiet` (lib/query-client registers the type): the screen shows the failure itself, no toast.

type Listener = () => void
const sessionEnded = new Set<Listener>()

/** Hear of a request answered "your session ended" (lib/session signs in again with the launch data). */
export function onSessionEnded(listener: Listener): () => void {
  sessionEnded.add(listener)
  return () => sessionEnded.delete(listener)
}

/**
 * `refetchOnReconnect` of a read each answer of which costs the customer something (a code checked: a try of their
 * twenty an hour): asked again as the connection is back only if its last asking got no answer.
 */
export const onlyUnanswered = (query: { state: { error: unknown } }): boolean => isTransportError(query.state.error)

/**
 * The mini app's query client: a read that got no answer is asked twice more, any answer stands; a read is fresh for
 * twenty seconds and asked again when the app comes back to the screen (Telegram minimises it often). A read never waits
 * for a connection in silence: it goes at once whatever the browser says of the network, fails at once while offline —
 * its screen says so (ui/states' FirstRead, NotRefreshed) — and is made again as the connection is back. A write is
 * sent once, never again by itself; its failure is a toast in the customer's words unless the screen shows it
 * (`meta.quiet`). A request answered "your session ended" tells lib/session, which signs the customer in again.
 */
export const queryClient: QueryClient = new QueryClient({
  defaultOptions: {
    queries: {
      networkMode: 'always',
      retry: (failures, error) => failures < 2 && isTransportError(error) && !offline(error),
      staleTime: 20_000,
      refetchOnWindowFocus: true,
      // One that failed at once, however fresh what it read before; any other once it is stale.
      refetchOnReconnect: (query) => (query.state.status === 'error' ? 'always' : true),
    },
    mutations: { networkMode: 'always' },
  },
  queryCache: new QueryCache({
    onError: (error) => {
      if (signedOut(error)) sessionEnded.forEach((listener) => listener())
    },
  }),
  mutationCache: new MutationCache({
    onError: (error, _variables, _context, mutation) => {
      if (signedOut(error)) sessionEnded.forEach((listener) => listener())
      if (!mutation.meta?.quiet) toast.error(problemOf(error))
    },
  }),
})

/**
 * Every read's key, in one place so a write names exactly what it changes. Reads of the same thing share a key prefix:
 * invalidating `keys.subscriptions` refetches the list and every service's own page.
 */
export const keys = {
  shop: ['shop'] as const,
  me: ['me'] as const,
  plans: ['plans'] as const,
  sales: ['sales'] as const,
  status: ['status'] as const,
  tutorial: ['tutorial'] as const,
  customServices: ['custom-services'] as const,
  paymentMethods: ['payment-methods'] as const,
  subscriptions: ['subscriptions'] as const,
  subscription: (id: number) => ['subscriptions', id] as const,
  /** A service's configs opened one by one (`GET …/configs`): apart from `subscriptions`, as each read asks its panel. */
  serviceConfigs: (id: number) => ['service-configs', id] as const,
  orders: ['orders'] as const,
  order: (id: number) => ['orders', id] as const,
  wallet: ['wallet'] as const,
  /** The customer's own gift codes (`GET /discount-codes`). */
  ownCodes: ['own-codes'] as const,
  /** Codes checked at a checkout (`POST /discount-codes/check`), each by what it was checked for. */
  discountChecks: ['discount-checks'] as const,
  transactions: ['wallet', 'transactions'] as const,
  referral: ['referral'] as const,
  notifications: ['notifications'] as const,
  tickets: ['tickets'] as const,
  ticket: (id: number) => ['tickets', id] as const,
  reviews: ['reviews'] as const,
  testAccount: ['test-account'] as const,
  wheel: ['wheel'] as const,
  lottery: ['lottery'] as const,
  sessions: ['me', 'sessions'] as const,
}
