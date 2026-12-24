import { useQuery } from '@tanstack/react-query'
import type { RouteObject } from 'react-router'
import { AGENT_NAV } from '@/apps/agent/nav'
import { accountQuery } from '@/apps/agent/queries'
import { SellingBanner } from '@/apps/agent/selling-banner'
import { AppReady, Installation } from '@/components/app-status'
import { ErrorState } from '@/components/error-state'
import { NotFoundPage } from '@/components/not-found'
import { AppShell } from '@/components/shell/app-shell'
import type { PanelShell } from '@/components/shell/shell-context'
import { RequireAuth } from '@/lib/auth'
import { lazyPage } from '@/lib/lazy-page'
import {
  BotSettingsPage,
  BotTextsPage,
  CashbackPage,
  CustomerPage,
  DiscountCodesPage,
  GiftCodesPage,
  KeyboardsPage,
  LotteryPage,
  LoyaltyPage,
  MiniAppSettingsPage,
  OrdersPage,
  PaymentMethodsPage,
  PaymentsPage,
  PlanCategoriesPage,
  PlansPage,
  PurchaseGiftsPage,
  ReferralsPage,
  ReviewsPage,
  SalesPage,
  SubscriptionsPage,
  TestsPage,
  TicketPage,
  TicketsPage,
  TutorialGuidePage,
  TutorialsPage,
  UsersPage,
  WebsiteSettingsPage,
  WheelPage,
} from '@/pages/lazy'

/*
 * An agent's panel (/agent/): their bot's shop — the shop's pages both panels have —, their account with the main bot
 * and the panel's look. They sign in only with the one-time link their account in the main bot gives them. Every page is
 * its own chunk.
 */

const AccountPage = lazyPage(
  () => import('@/apps/agent/pages/account'),
  (module) => module.AccountPage,
)
const BroadcastsPage = lazyPage(
  () => import('@/pages/broadcasts'),
  (module) => module.BroadcastsPage,
)
const DashboardPage = lazyPage(
  () => import('@/apps/agent/pages/dashboard'),
  (module) => module.AgentDashboardPage,
)
const LoginPage = lazyPage(
  () => import('@/apps/agent/pages/login'),
  (module) => module.LoginPage,
)
const SettingsPage = lazyPage(
  () => import('@/apps/agent/pages/settings'),
  (module) => module.SettingsPage,
)

const AGENT_SHELL: PanelShell = { nav: AGENT_NAV, role: 'نماینده', banner: SellingBanner }

/**
 * An agent's routes, under the panels' root (root.tsx): before the shop is installed there is no agent, and nothing to
 * sign in to — every address says so.
 */
export const AGENT_ROUTES: RouteObject[] = [
  {
    element: <AppReady />,
    children: [
      {
        element: (
          <Installation
            done
            otherwise={<ErrorState variant="screen" kind="unavailable" title="فروشگاه هنوز راه‌اندازی نشده است" description="پنل نمایندگی بعد از نصب فروشگاه باز می‌شود؛ کمی بعد دوباره سر بزنید." />}
          />
        ),
        children: [
          { path: 'login', element: <LoginPage /> },
          {
            element: <RequireAuth />,
            children: [
              {
                element: <AppShell panel={AGENT_SHELL} />,
                children: [
                  { index: true, element: <DashboardPage /> },
                  { path: 'tickets', element: <TicketsPage /> },
                  { path: 'tickets/:id', element: <TicketPage /> },
                  { path: 'reviews', element: <ReviewsPage /> },
                  { path: 'account', element: <AccountPage /> },
                  { path: 'plans', element: <PlansPage /> },
                  { path: 'tests/:section?', element: <TestsPage /> },
                  { path: 'categories', element: <PlanCategoriesPage /> },
                  { path: 'payment-methods', element: <PaymentMethodsPage /> },
                  { path: 'users', element: <UsersPage /> },
                  { path: 'users/groups', element: <UsersPage /> },
                  { path: 'users/:id', element: <AgentCustomerPage /> },
                  { path: 'orders', element: <OrdersPage /> },
                  { path: 'payments/:section?', element: <PaymentsPage /> },
                  { path: 'subscriptions', element: <AgentSubscriptionsPage /> },
                  { path: 'referrals/:section?', element: <ReferralsPage /> },
                  { path: 'discounts/:section?', element: <DiscountCodesPage /> },
                  { path: 'sales', element: <SalesPage /> },
                  { path: 'purchase-gifts/:section?', element: <PurchaseGiftsPage /> },
                  { path: 'loyalty', element: <LoyaltyPage /> },
                  { path: 'cashback', element: <CashbackPage /> },
                  { path: 'gift-codes', element: <GiftCodesPage /> },
                  { path: 'wheel/:section?', element: <WheelPage /> },
                  { path: 'lottery', element: <LotteryPage /> },
                  { path: 'keyboards', element: <KeyboardsPage /> },
                  { path: 'bot-texts', element: <BotTextsPage /> },
                  { path: 'tutorials/:platform?', element: <TutorialsPage /> },
                  { path: 'tutorials/:platform/guides/:guide', element: <TutorialGuidePage /> },
                  { path: 'broadcasts', element: <BroadcastsPage /> },
                  { path: 'bot-settings/:section?', element: <BotSettingsPage /> },
                  { path: 'website-settings/:section?', element: <WebsiteSettingsPage /> },
                  { path: 'mini-app-settings/:section?', element: <MiniAppSettingsPage /> },
                  { path: 'settings/:section?', element: <SettingsPage /> },
                  { path: '*', element: <NotFoundPage /> },
                ],
              },
            ],
          },
        ],
      },
    ],
  },
]

/** The traffic the agent's bot has left: what extending a service takes its GB from. */
function useBotTraffic(): number | undefined {
  return useQuery({ ...accountQuery, select: (data) => data.account.bot.traffic_balance }).data
}

/** The shop's subscriptions screen, given the traffic the agent's bot has left. */
function AgentSubscriptionsPage() {
  return <SubscriptionsPage traffic={useBotTraffic()} />
}
// Loaded ahead as the page it draws is (lib/prefetch).
AgentSubscriptionsPage.preload = SubscriptionsPage.preload

/** A customer's page, given the traffic the agent's bot has left (their services are extended from it). */
function AgentCustomerPage() {
  return <CustomerPage traffic={useBotTraffic()} />
}
AgentCustomerPage.preload = CustomerPage.preload
