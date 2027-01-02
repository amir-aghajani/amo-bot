import { useEffect, useRef, useState } from 'react'
import { useQuery, useQueryClient, type QueryKey } from '@tanstack/react-query'
import { api, isTransportError } from '@/lib/api'
import type { ChangesResponse } from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'

/** How often the panel asks what changed while it is on screen. */
const POLL_MS = 4_000

/** An area of the shop, as the change feed counts its writes (Core\Database\ChangeFeed::AREAS — the API names them). */
type Area = keyof ChangesResponse['versions']

/**
 * The reads a change in each area refetches: every read whose rows or figures come from the area's tables, and every
 * setting that names a row of the area (a cashback rule's payment method, a gift code's plan), which would otherwise go
 * on naming it renamed or deleted. Not the names a record borrows from another area (a customer's name on an order),
 * which catch up with the next read. A new table a screen shows needs its area here, and a screen that starts reading an
 * area adds its key.
 */
const AREA_QUERIES: Record<Area, readonly QueryKey[]> = {
  // Customers, their wallets and their groups: the users screen and its groups, a customer's page, a wallet, the referral
  // program's people, the agents (their level, credit and wallet) with the program's counts and each level's, the agent's
  // own account (their wallet), the dashboard's newcomers, whom a mass gift to a customer group would reach, the groups
  // a card-to-card card is shown to and a cashback rule's group (a group renamed or gone), each loyalty tier's customers
  // (who pays agent prices may go without the perks: an agent, a «همکار» group's member).
  users: [
    queryKeys.users,
    queryKeys.everyUser,
    queryKeys.customerGroups,
    queryKeys.everyUserWallet,
    queryKeys.referrals,
    queryKeys.referrers,
    queryKeys.invitees,
    queryKeys.agency,
    queryKeys.agencyLevels,
    queryKeys.agents,
    queryKeys.account,
    queryKeys.dashboards,
    queryKeys.massGrants,
    queryKeys.paymentMethods,
    queryKeys.cashbackRules,
    queryKeys.loyaltyTiers,
  ],
  // The servers and their inbounds — and whether a plan's entry, a move or the plan form can sell on one —, the mass
  // gift's servers, the dashboard's failing ones, each server's test terms and whether it gives a test now, its freeze,
  // the servers a discount code is limited to.
  servers: [
    queryKeys.servers,
    queryKeys.serverChoices,
    queryKeys.everyServer,
    queryKeys.plans,
    queryKeys.planOptions,
    queryKeys.massGrants,
    queryKeys.dashboards,
    queryKeys.everyServerTestAccount,
    queryKeys.everyServerFreeze,
    queryKeys.testServers,
    queryKeys.discountCodes,
  ],
  // A grant under way moves its cursor every second: its cards alone.
  grants: [queryKeys.everyServerGrants, queryKeys.massGrants],
  // A move of a server's services under way moves its cursor every second: its card, and one's failures.
  migrations: [queryKeys.everyServerMigrations, queryKeys.everyServerMigration],
  // The catalogue — and an agent's smallest plan on sale, which their traffic is held against (account, dashboard); the
  // discount codes, sales and gift offers limited to plans or categories, which a category renamed or removed changes; the
  // plan a wheel's slice, a gift code or a gift of an offer gives.
  plans: [
    queryKeys.plans,
    queryKeys.planCategories,
    queryKeys.planOptions,
    queryKeys.account,
    queryKeys.dashboards,
    queryKeys.discountCodes,
    queryKeys.sales,
    queryKeys.purchaseGifts,
    queryKeys.wheelPrizes,
    queryKeys.giftCodes,
  ],
  // The methods, their cards, and who is on their allow and block lists — in a method's dialog and on a customer's page;
  // the method a cashback rule is limited to; whether the usage plans are sold, which the wallet's switch holds — an agent
  // short of traffic for any other plan sells one of those (account, dashboard).
  payment_methods: [queryKeys.paymentMethods, queryKeys.everyPaymentMethodUsers, queryKeys.everyUserPaymentMethods, queryKeys.cashbackRules, queryKeys.plans, queryKeys.account, queryKeys.dashboards],
  // The orders, the payments made for them, a customer's and an agent's bot's counts, each plan's sales, the dashboard,
  // the sidebar's count of the stuck ones, each discount code's uses, each loyalty tier's customers, whether a test's
  // customer bought after it, the gifts that came with them and each offer's uses.
  orders: [
    queryKeys.orders,
    queryKeys.everyOrder,
    queryKeys.payments,
    queryKeys.everyPayment,
    queryKeys.users,
    queryKeys.everyUser,
    queryKeys.agents,
    queryKeys.plans,
    queryKeys.dashboards,
    queryKeys.queues,
    queryKeys.discountCodes,
    queryKeys.loyaltyTiers,
    queryKeys.tests,
    queryKeys.purchaseGifts,
    queryKeys.purchaseGiftReport,
    queryKeys.purchaseGiftsGiven,
  ],
  // The payments, the orders they pay, each method's count, the dashboard's revenue, the sidebar's receipts to review —
  // and the bank SMS that approve card payments, with when the last came.
  payments: [
    queryKeys.payments,
    queryKeys.everyPayment,
    queryKeys.orders,
    queryKeys.everyOrder,
    queryKeys.paymentMethods,
    queryKeys.dashboards,
    queryKeys.queues,
    queryKeys.deposits,
    queryKeys.depositSettings,
  ],
  // The services, the orders that sold them, the counts of a customer, an agent's bot, a plan and a server — a server's
  // room, so whether it can sell or give a test —, whom a grant would reach, how far a freeze is, the dashboard, where
  // each test stands.
  subscriptions: [
    queryKeys.subscriptions,
    queryKeys.everySubscription,
    queryKeys.orders,
    queryKeys.everyOrder,
    queryKeys.users,
    queryKeys.everyUser,
    queryKeys.agents,
    queryKeys.plans,
    queryKeys.planOptions,
    queryKeys.servers,
    queryKeys.serverChoices,
    queryKeys.everyServer,
    queryKeys.everyServerGrants,
    queryKeys.everyServerFreeze,
    queryKeys.massGrants,
    queryKeys.dashboards,
    queryKeys.tests,
    queryKeys.testServers,
  ],
  // The free test accounts given: a new one, one the clean-up found ended or removed.
  tests: [queryKeys.tests],
  // The commissions and the alerts on referrers — and what a customer's referrals earned them, on their page.
  referrals: [queryKeys.referrals, queryKeys.referrers, queryKeys.invitees, queryKeys.referralCommissions, queryKeys.referralAlerts, queryKeys.everyUser],
  // The agency's levels and requests, the agents' bots and their traffic — on an agent's page too; an agent's traffic too
  // short to sell anything (account, dashboard), or a plan of theirs (plans), or to give a test —, the owner's shops, each
  // loyalty tier's customers (an agent may go without the perks).
  agency: [
    queryKeys.agency,
    queryKeys.agencyLevels,
    queryKeys.agencyRequests,
    queryKeys.agents,
    queryKeys.everyUser,
    queryKeys.everyAgentTraffic,
    queryKeys.account,
    queryKeys.accountTraffic,
    queryKeys.plans,
    queryKeys.shops,
    queryKeys.dashboards,
    queryKeys.testServers,
    queryKeys.loyaltyTiers,
  ],
  channels: [queryKeys.botChannels],
  broadcasts: [queryKeys.broadcasts],
  reports: [queryKeys.reportGroup],
  emoji: [queryKeys.customEmojis],
  // The support tickets: their list (a customer's page's card too), the ticket open on screen with its conversation, the
  // sidebar's and the dashboard's count of those waiting on an answer.
  tickets: [queryKeys.tickets, queryKeys.everyTicket, queryKeys.queues, queryKeys.dashboards],
  // The customers' reviews: their list, the sidebar's and the dashboard's count of those waiting on support.
  reviews: [queryKeys.reviews, queryKeys.queues, queryKeys.dashboards],
  // The shop's prizes and gifts: the gift codes and their batches, the lucky wheel's slices and its spins; its loyalty
  // tiers — a customer's on their page and on the users screen, the screen's pill of them —, its cashback rules, its
  // nightly draws with their winners, and the gifts that come with a purchase: the offers and what they gave.
  rewards: [
    queryKeys.giftCodes,
    queryKeys.giftCodeBatches,
    queryKeys.wheelPrizes,
    queryKeys.wheelSpins,
    queryKeys.loyaltyTiers,
    queryKeys.loyaltyTierChoices,
    queryKeys.users,
    queryKeys.everyUser,
    queryKeys.cashbackRules,
    queryKeys.lotteryDraws,
    queryKeys.purchaseGifts,
    queryKeys.purchaseGiftReport,
    queryKeys.purchaseGiftsGiven,
  ],
  // The discount codes and the timed sales.
  discounts: [queryKeys.discountCodes, queryKeys.sales],
  // «آموزش‌ها»: the devices, their guides and their media, and the space their files take.
  tutorials: [queryKeys.tutorials],
  // Every settings page — a card nobody edited shows the new value, one being edited says it was changed
  // (lib/use-opened-settings) —, the texts and the backups' sending, kept as settings too, and the currencies a price form
  // offers, rounded by the rates' settings.
  settings: [
    queryKeys.botSettings,
    queryKeys.botTexts,
    queryKeys.premiumTexts,
    queryKeys.keyboards,
    queryKeys.website,
    queryKeys.miniApp,
    queryKeys.configSettings,
    queryKeys.agencySettings,
    queryKeys.schedule,
    queryKeys.rates,
    queryKeys.currencies,
    queryKeys.depositSettings,
    queryKeys.backups,
  ],
}

/**
 * Keeps the panel live (mounted once by AppShell): every POLL_MS while the tab is visible, and at once when it comes
 * back, it asks `/changes` which areas moved — whoever moved them (the bot, a scheduled task, another tab) — and
 * invalidates their reads. Reads on screen refetch in place; the rest refetch when next shown. A form follows the new
 * copy while nothing is typed in it, and holds it under what is (useForm's `follow`). Offline, the poll pauses. It is the panel's heartbeat too: `unreachable` while
 * its last ask got no answer at all.
 */
export function useLiveUpdates(): { unreachable: boolean } {
  const queryClient = useQueryClient()
  const seen = useRef<ChangesResponse['versions'] | null>(null)
  // The query's error count when the server last answered: what it has gained since is the polls failed in a row.
  const failedBefore = useRef(0)
  const { data, error, status } = useQuery({
    queryKey: queryKeys.changes,
    queryFn: () => api.get<ChangesResponse>('/changes'),
    // While the server does not answer, back off (up to a minute); the first answer restores the pace.
    // (fetchFailureCount would not do: it counts one poll's retries and restarts with every poll.)
    refetchInterval: ({ state }) => {
      // Not merely "no error now": before its first answer the query is pending again while each ask is on its way.
      if (state.status === 'success') failedBefore.current = state.errorUpdateCount
      return Math.min(60_000, POLL_MS * 2 ** Math.min(4, state.errorUpdateCount - failedBefore.current))
    },
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: 'always',
    refetchOnReconnect: 'always',
    staleTime: 0,
  })

  useEffect(() => {
    if (!data) return
    const before = seen.current
    seen.current = data.versions
    // The first answer is where the screens already are.
    if (before === null) return

    const moved = (Object.keys(AREA_QUERIES) as Area[]).filter((area) => data.versions[area] !== before[area])
    // A read several of them show (an order paid moves four of the dashboard's) once: each more would ask again.
    for (const queryKey of new Set(moved.flatMap((area) => AREA_QUERIES[area]))) {
      void queryClient.invalidateQueries({ queryKey })
    }
  }, [data, queryClient])

  // An ask on its way before the first answer has no error yet: what the last one came to stands (adjusted during render).
  const [unreachable, setUnreachable] = useState(false)
  const now = status === 'pending' ? unreachable : isTransportError(error)
  if (now !== unreachable) setUnreachable(now)

  return { unreachable: now }
}
