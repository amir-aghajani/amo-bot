import { queryOptions } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type {
  BotChannelsResponse,
  BotSettingsResponse,
  BotTextsResponse,
  CurrenciesResponse,
  CustomerGroupsResponse,
  KeyboardsResponse,
  PaymentDriversResponse,
  PaymentMethodsResponse,
  PlanCategoriesResponse,
  PlanOptions,
  PlansResponse,
  PremiumTextsResponse,
  PurchaseGiftsResponse,
  SystemResponse,
  UpdateResponse,
  UserDetailResponse,
} from '@/lib/api-types'
import { queryKeys } from '@/lib/query-keys'

/*
 * The reads more than one screen makes, each defined once so the screens share one cache entry. A read only one screen
 * makes stays beside that screen.
 */

export const plansQuery = queryOptions({ queryKey: queryKeys.plans, queryFn: () => api.get<PlansResponse>('/plans') })

export const planCategoriesQuery = queryOptions({ queryKey: queryKeys.planCategories, queryFn: () => api.get<PlanCategoriesResponse>('/plans/categories') })

/** The servers and inbounds the plan form builds entries from, the categories it files a plan under. */
export const planOptionsQuery = queryOptions({ queryKey: queryKeys.planOptions, queryFn: () => api.get<PlanOptions>('/plans/options'), staleTime: 60_000 })

/**
 * The currencies a price may be written in, with whether each is usable now and its pricing rate: the plan form, the
 * extras list's and the builder's currency. They move with the rates (every few minutes at most).
 */
export const currenciesQuery = queryOptions({ queryKey: queryKeys.currencies, queryFn: () => api.get<CurrenciesResponse>('/currencies'), staleTime: 30_000 })

export const paymentMethodsQuery = queryOptions({ queryKey: queryKeys.paymentMethods, queryFn: () => api.get<PaymentMethodsResponse>('/payment-methods') })

/**
 * Whether the shop's wallet is switched off as a way to pay: it pays for the use of a «پرداخت به ازای مصرف» plan's
 * service, so none is sold then (ServerSelector::USAGE_WALLET_OFF).
 */
export const walletOffQuery = queryOptions({ ...paymentMethodsQuery, select: ({ methods }) => !methods.some((method) => method.driver === 'wallet' && method.enabled) })

/** The gateway drivers the API knows: the add-method picker, the edit form. They change only with an upgrade. */
export const paymentDriversQuery = queryOptions({
  queryKey: queryKeys.paymentDrivers,
  queryFn: () => api.get<PaymentDriversResponse>('/payment-methods/drivers').then((data) => data.drivers),
  staleTime: 5 * 60_000,
})

export const customerGroupsQuery = queryOptions({ queryKey: queryKeys.customerGroups, queryFn: () => api.get<CustomerGroupsResponse>('/customer-groups') })

/** One customer as their page shows them: the page itself, and the pill of a list narrowed to them (its name). */
export const customerQuery = (id: number) => queryOptions({ queryKey: queryKeys.user(id), queryFn: () => api.get<UserDetailResponse>(`/users/${id}`) })

/** The shop's offers of gifts that come with a purchase: their page, a plan's form (those that reach it). */
export const purchaseGiftsQuery = queryOptions({ queryKey: queryKeys.purchaseGifts, queryFn: () => api.get<PurchaseGiftsResponse>('/purchase-gifts') })

export const keyboardsQuery = queryOptions({ queryKey: queryKeys.keyboards, queryFn: () => api.get<KeyboardsResponse>('/keyboards') })

/** Every text the bot sends: the bot texts page, and the keyboards page's preview (the greeting its menu goes with). */
export const botTextsQuery = queryOptions({ queryKey: queryKeys.botTexts, queryFn: () => api.get<BotTextsResponse>('/bot/texts') })

/** «ایموجی پرمیوم متن‌ها»: its card on the bot texts page, and the text editor's preview (the emoji it draws premium). */
export const premiumTextsQuery = queryOptions({ queryKey: queryKeys.premiumTexts, queryFn: () => api.get<PremiumTextsResponse>('/bot/premium-texts') })

export const botSettingsQuery = queryOptions({ queryKey: queryKeys.botSettings, queryFn: () => api.get<BotSettingsResponse>('/bot/settings') })

export const botChannelsQuery = queryOptions({ queryKey: queryKeys.botChannels, queryFn: () => api.get<BotChannelsResponse>('/bot/channels') })

/** The machinery behind the shop (the owner's): the dashboard's system card, and the bots' webhook on the settings. */
export const systemQuery = queryOptions({ queryKey: queryKeys.system, queryFn: () => api.get<SystemResponse>('/system') })

/** AmoBot's own update (the owner's): its settings section, and the system card's word that a new version is out. */
export const updateQuery = queryOptions({ queryKey: queryKeys.update, queryFn: () => api.get<UpdateResponse>('/system/update').then((data) => data.update) })
