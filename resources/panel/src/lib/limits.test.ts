import { describe, expect, it } from 'vitest'
import * as limits from '@/lib/limits'
import { phpSource } from '@/test/php'

/** The class each group of lib/limits mirrors, under app/Modules or app/. */
const CLASSES: Record<keyof typeof limits, string> = {
  PACKAGE: 'Modules/Catalog/DTO/Package',
  EXTRA_OPTIONS: 'Modules/Subscriptions/Forms/ExtraOptions',
  CUSTOM_SERVICE_SETTINGS: 'Modules/Catalog/Services/CustomServiceSettings',
  TIER_PRICES: 'Modules/Catalog/Forms/TierPrices',
  EXTRAS_SETTINGS: 'Modules/Subscriptions/Services/ExtrasSettings',
  EXTRA_OFFER: 'Modules/Subscriptions/DTO/ExtraOffer',
  RENEWAL_SETTINGS: 'Modules/Subscriptions/Services/RenewalSettings',
  EXPIRED_SERVICES_SETTINGS: 'Modules/Subscriptions/Services/ExpiredServicesSettings',
  TEST_ACCOUNT_SETTINGS: 'Modules/Subscriptions/Services/TestAccountSettings',
  TEST_SERVERS: 'Modules/Subscriptions/Services/TestServers',
  DISCOUNT_SETTINGS: 'Modules/Discounts/Services/DiscountSettings',
  WALLET_SETTINGS: 'Modules/Users/Services/WalletSettings',
  WALLET_TRANSFERS: 'Modules/Users/Services/WalletTransfers',
  PAYMENT_CARDS: 'Modules/Payments/Services/PaymentCards',
  RECEIPT_DISMISSALS: 'Modules/Payments/Services/ReceiptDismissals',
  GIFT_CODES: 'Modules/Rewards/Services/GiftCodes',
  GIFT_OFFERS: 'Modules/Rewards/Services/GiftOffers',
  LOTTERY_SETTINGS: 'Modules/Rewards/Services/LotterySettings',
  WHEEL_SETTINGS: 'Modules/Rewards/Services/WheelSettings',
  PLAN_SERVICE: 'Modules/Catalog/Services/PlanService',
  PRICE_STYLE: 'Support/Prices/PriceStyle',
  USER_ACTIONS: 'Modules/Users/Services/UserActions',
  TICKETS: 'Modules/Support/Services/Tickets',
  REVIEWS: 'Modules/Reviews/Services/Reviews',
  CUSTOMER_PICTURES: 'Modules/Users/Services/CustomerPictures',
  TUTORIALS: 'Modules/Tutorials/Services/Tutorials',
  TUTORIAL_WORDS: 'Modules/Tutorials/Support/Words',
  GUIDE_MEDIA: 'Modules/Tutorials/Services/GuideMedia',
  OWNER_LINKS: 'Modules/Telegram/Admin/OwnerLinks',
  RATE_SETTINGS: 'Modules/Rates/Services/RateSettings',
  PAGE: 'Core/Database/Page',
}

/** A constant of PHP's, its value captured. */
const constant = (name: string) => new RegExp(`const ${name} = ([^;]+);`)

/** The most a settings field takes, captured. */
const mostOf = (field: string) => new RegExp(`new Number\\('${field}',.* max: ([\\w:]+)`)

/** Where the server writes a bound otherwise than as the class's constant of the same name: the pattern, and the class when it is another. */
const ELSEWHERE: Record<string, [pattern: RegExp, file?: string]> = {
  'RENEWAL_SETTINGS.WINDOW_DAYS_MAX': [mostOf('renew_window_days')],
  'RENEWAL_SETTINGS.WINDOW_PERCENT_MAX': [constant('PERCENT_MAX'), 'Support/Validation'],
  'TEST_ACCOUNT_SETTINGS.PER_USER_MAX': [mostOf('test_per_user')],
  'TEST_ACCOUNT_SETTINGS.CLEANUP_HOURS_MAX': [mostOf('test_cleanup_hours')],
  'LOTTERY_SETTINGS.WINNERS_MAX': [mostOf('lottery_winners')],
  'WHEEL_SETTINGS.COOLDOWN_HOURS_MAX': [mostOf('wheel_cooldown_hours')],
  'GIFT_CODES.LAST_DAY': [constant('LAST_DAY'), 'Support/LocalTime'],
  'GIFT_OFFERS.ITEMS_LEAST_TO_PICK': [/\$mode !== GiftMode::All && count\(\$rows\) < (\d+)/],
}

/** A PHP value as its source writes it: a number or a product of them, a list of numbers, or text in quotes. */
function valueOf(source: string): number | number[] | string {
  if (source.startsWith("'")) return source.slice(1, -1)
  const written = source.replaceAll('_', '').replace('Traffic::MEGABYTE', String(1024 ** 2))
  if (written.startsWith('[')) return [...written.matchAll(/-?[0-9]+/g)].map(([number]) => Number(number))
  return written.split('*').reduce((product, factor) => product * Number(factor), 1)
}

describe('the bounds the panels word', () => {
  it('are the server’s own, every one', () => {
    for (const [group, bounds] of Object.entries(limits)) {
      for (const [name, value] of Object.entries(bounds)) {
        const [pattern, file = CLASSES[group as keyof typeof limits]] = ELSEWHERE[`${group}.${name}`] ?? [constant(name)]
        const source = pattern.exec(phpSource(file))?.[1]
        expect(source === undefined ? undefined : valueOf(source), `${group}.${name}, in ${file}`).toEqual(value)
      }
    }
  })
})
