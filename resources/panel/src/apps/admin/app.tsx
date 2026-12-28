import { Navigate, Outlet, type RouteObject } from 'react-router'
import { ADMIN_SHELL } from '@/apps/admin/shell'
import { AppReady, Installation } from '@/components/app-status'
import { NotFoundPage } from '@/components/not-found'
import { AppShell } from '@/components/shell/app-shell'
import type { ServerChoices } from '@/components/subscriptions/server-choices'
import { searchLink } from '@/components/text-link'
import { api } from '@/lib/api'
import type { AgentRow, ServersResponse } from '@/lib/api-types'
import { useAppInfo } from '@/lib/app-info'
import { RequireAuth } from '@/lib/auth'
import { lazyPage } from '@/lib/lazy-page'
import { noQuota } from '@/lib/quota'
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
 * The owner's panel (/admin/): the shared shop pages plus the owner's own — servers, agents, the mass gift, the main
 * shop's «سرویس دلخواه» and «نرخ ارز», the dashboard's system card, the panel's settings and, before the shop is
 * installed, the installer. Every page is its own chunk.
 */

const AgentsPage = lazyPage(
  () => import('@/apps/admin/pages/agents'),
  (module) => module.AgentsPage,
)
const BroadcastsPage = lazyPage(
  () => import('@/apps/admin/pages/broadcasts'),
  (module) => module.OwnerBroadcastsPage,
)
const CustomServicesPage = lazyPage(
  () => import('@/apps/admin/pages/custom-services'),
  (module) => module.CustomServicesPage,
)
const DashboardPage = lazyPage(
  () => import('@/apps/admin/pages/dashboard'),
  (module) => module.OwnerDashboardPage,
)
const InstallPage = lazyPage(
  () => import('@/apps/admin/pages/install'),
  (module) => module.InstallPage,
)
const LoginPage = lazyPage(
  () => import('@/apps/admin/pages/login'),
  (module) => module.LoginPage,
)
const RatesPage = lazyPage(
  () => import('@/apps/admin/pages/rates'),
  (module) => module.RatesPage,
)
const RecoverPage = lazyPage(
  () => import('@/apps/admin/pages/recover'),
  (module) => module.RecoverPage,
)
const ServerDetailPage = lazyPage(
  () => import('@/apps/admin/pages/server-detail'),
  (module) => module.ServerDetailPage,
)
const ServersPage = lazyPage(
  () => import('@/apps/admin/pages/servers'),
  (module) => module.ServersPage,
)
const SettingsPage = lazyPage(
  () => import('@/apps/admin/pages/settings'),
  (module) => module.SettingsPage,
)

const UpdatingPage = lazyPage(
  () => import('@/apps/admin/pages/updating'),
  (module) => module.UpdatingPage,
)

/** The panel itself — or, while the shop's database waits for its upgrades, the update screen alone: nothing else answers. */
function UpToDate() {
  return useAppInfo().data?.updating ? <UpdatingPage /> : <Outlet />
}

/** The owner reads the servers themselves for the subscriptions screen: with each one's running services, every shop's. */
const ownerServers: ServerChoices = () =>
  api.get<ServersResponse>('/servers').then((data) =>
    data.servers.map((server) => ({
      id: server.id,
      name: server.name,
      unsellable_reason: server.unsellable_reason,
      active: server.counts.active_subscriptions,
      packages: server.capabilities.packages === true,
      noQuota: noQuota(server.capabilities),
    })),
  )

const serverPage = (id: number) => `/servers/${id}`

/** A server page's «اکانت تست» card, where the owner sets what a test on it gets. */
const testCard = (id: number) => `/servers/${id}#test-account`

/** An agent on the agents list, found by their customer number: where their level, credit, traffic and agency are managed. */
const agentPage = (agent: AgentRow) => searchLink('/agents/list', agent.id)

/**
 * The owner's routes, under the panels' root (root.tsx). Before the shop is installed there is nothing but the installer
 * — every other address goes to it —; once it is, the installer's address goes to the sign-in, and everything else is
 * the panel's, behind the sign-in — but the sign-in itself and its recovery (a lost login set again with a key off the
 * host's files) — and, while the database waits for its upgrades, the update screen alone (UpToDate).
 */
export const ADMIN_ROUTES: RouteObject[] = [
  {
    element: <AppReady />,
    children: [
      {
        element: <Installation done={false} otherwise={<Navigate to="/login" replace />} />,
        children: [{ path: 'install', element: <InstallPage /> }],
      },
      {
        element: <Installation done otherwise={<Navigate to="/install" replace />} />,
        children: [
          { path: 'login', element: <LoginPage /> },
          { path: 'recover', element: <RecoverPage /> },
          {
            element: <RequireAuth />,
            children: [
              {
                element: <UpToDate />,
                children: [
                  {
                    element: <AppShell panel={ADMIN_SHELL} />,
                    children: [
                      { index: true, element: <DashboardPage /> },
                      { path: 'tickets', element: <TicketsPage /> },
                      { path: 'tickets/:id', element: <TicketPage /> },
                      { path: 'reviews', element: <ReviewsPage /> },
                      { path: 'servers', element: <ServersPage /> },
                      { path: 'servers/:id', element: <ServerDetailPage /> },
                      { path: 'plans', element: <PlansPage addServers="/servers" ratesPage="/rates" /> },
                      { path: 'tests/:section?', element: <TestsPage serverPage={testCard} /> },
                      { path: 'custom-services', element: <CustomServicesPage /> },
                      { path: 'categories', element: <PlanCategoriesPage /> },
                      { path: 'payment-methods', element: <PaymentMethodsPage /> },
                      { path: 'rates', element: <RatesPage /> },
                      { path: 'users', element: <UsersPage /> },
                      { path: 'users/groups', element: <UsersPage /> },
                      { path: 'users/:id', element: <CustomerPage servers={ownerServers} serverPage={serverPage} agentPage={agentPage} /> },
                      { path: 'orders', element: <OrdersPage /> },
                      { path: 'payments/:section?', element: <PaymentsPage /> },
                      { path: 'subscriptions', element: <SubscriptionsPage servers={ownerServers} serverPage={serverPage} /> },
                      { path: 'referrals/:section?', element: <ReferralsPage /> },
                      { path: 'agents/:section?', element: <AgentsPage /> },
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
                      { path: 'broadcasts/:section?', element: <BroadcastsPage /> },
                      { path: 'bot-settings/:section?', element: <BotSettingsPage /> },
                      { path: 'website-settings/:section?', element: <WebsiteSettingsPage mailSettings="/settings/mail" smsSettings="/settings/sms" /> },
                      { path: 'mini-app-settings/:section?', element: <MiniAppSettingsPage appSettings="/settings/app" /> },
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
    ],
  },
]
