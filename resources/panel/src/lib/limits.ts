/*
 * The server's bounds on what the panels' forms take, where a form words them (a hint, «حداکثر …», a row editor that
 * stops adding) — each under the name of the PHP class and constant it mirrors, or of the field whose bound it is where
 * the server names none. The server refuses past them whatever these say; they only keep the panels' words true.
 */

/** A sale by the unit — an extra, a service the customer builds (Catalog\DTO\Package): the most GB and days it gives at once. */
export const PACKAGE = { MAX_GB: 10_000, MAX_DAYS: 365 } as const

/** The amounts a price list offers as buttons — an extra's, the builder's (Subscriptions\Forms\ExtraOptions): how many. */
export const EXTRA_OPTIONS = { MOST: 8 } as const

/** «سرویس دلخواه» (Catalog\Services\CustomServiceSettings): the most devices a built service may be set to (`custom_devices`). */
export const CUSTOM_SERVICE_SETTINGS = { MAX_DEVICES: 100 } as const

/** A price list by tiers — the builder's GB and days (Catalog\Forms\TierPrices): how many tiers it holds. */
export const TIER_PRICES = { MOST: 10 } as const

/** «حجم، زمان و کاربر اضافه» (Subscriptions\Services\ExtrasSettings): the most devices one extra may bring. */
export const EXTRAS_SETTINGS = { MAX_DEVICES: 20 } as const

/** «کاربر اضافه» is priced for a period (Subscriptions\DTO\ExtraOffer::PERIOD_DAYS); a service pays its share for the days it has left. */
export const EXTRA_OFFER = { PERIOD_DAYS: 30 } as const

/** «آستانه مجاز تمدید» (Subscriptions\Services\RenewalSettings): days before the end (`renew_window_days`), percent of the traffic left (`renew_window_percent`). */
export const RENEWAL_SETTINGS = { WINDOW_DAYS_MAX: 365, WINDOW_PERCENT_MAX: 100 } as const

/** «سرویس‌های منقضی‌شده» (Subscriptions\Services\ExpiredServicesSettings): the longest an ended service is kept, in hours (a year). */
export const EXPIRED_SERVICES_SETTINGS = { HOURS_MAX: 8760 } as const

/** The test accounts' rules (Subscriptions\Services\TestAccountSettings): tests a customer (`test_per_user`), the longest an ended test is kept in hours (`test_cleanup_hours`, 30 days). */
export const TEST_ACCOUNT_SETTINGS = { PER_USER_MAX: 100, CLEANUP_HOURS_MAX: 720 } as const

/** A server's test account (Subscriptions\Services\TestServers): its traffic in MB and its hours. */
export const TEST_SERVERS = { TRAFFIC_MAX_MB: 102_400, HOURS_MAX: 720 } as const

/** Discount codes' rules (Discounts\Services\DiscountSettings::HOLD_MAX): the longest an unpaid order with a code is held, in minutes. */
export const DISCOUNT_SETTINGS = { HOLD_MAX: 1440 } as const

/** The wallet's top-ups (Users\Services\WalletSettings): the random amounts' buttons, and the most of the random sum added to a card top-up. */
export const WALLET_SETTINGS = { RANDOM_BUTTONS_MOST: 8, UNIQUE_MAX: 9_999 } as const

/** «انتقال موجودی» (Users\Services\WalletTransfers): the transfers a customer may send in an hour (TRANSFER_WINDOW). */
export const WALLET_TRANSFERS = { TRANSFERS: 10 } as const

/** A card method's cards (Payments\Services\PaymentCards): how many it keeps. */
export const PAYMENT_CARDS = { MOST: 20 } as const

/** Receipts rejected at once (Payments\Services\ReceiptDismissals): how many a request names, and how many a round of «همه» takes. */
export const RECEIPT_DISMISSALS = { MOST: 100 } as const

/**
 * Gift codes made at once (Rewards\Services\GiftCodes): how many, their prefix's length — and the last day they may be
 * good until, the last the shop keeps (Support\LocalTime::LAST_DAY).
 */
export const GIFT_CODES = { COUNT_MAX: 500, PREFIX_MAX: 12, LAST_DAY: '2038-01-17' } as const

/**
 * An offer of gifts that come with a purchase (Rewards\Services\GiftOffers): how many gifts it holds — and the fewest one
 * to pick or draw from does —, the most percent of a plan's traffic one gives, and its weight.
 */
export const GIFT_OFFERS = { ITEMS_MAX: 10, ITEMS_LEAST_TO_PICK: 2, TRAFFIC_PERCENT_MAX: 500, WEIGHT_MAX: 1_000 } as const

/** The nightly draw (Rewards\Services\LotterySettings): its winners (`lottery_winners`). */
export const LOTTERY_SETTINGS = { WINNERS_MAX: 20 } as const

/** The lucky wheel (Rewards\Services\WheelSettings): hours between two spins (`wheel_cooldown_hours`). */
export const WHEEL_SETTINGS = { COOLDOWN_HOURS_MAX: 720 } as const

/** Plans (Catalog\Services\PlanService): the largest raise of a bulk price change by percent, the longest note before paying (`checkout_note`). */
export const PLAN_SERVICE = { PERCENT_MAX: 1000, CHECKOUT_NOTE_MAX: 500 } as const

/** «نمایش قیمت» (Support\Prices\PriceStyle): the most trailing zeros a style drops. */
export const PRICE_STYLE = { ZEROS_MAX: 6 } as const

/** «ارسال پیام» (Users\Services\UserActions): the longest message to a customer, in UTF-16 units as `.length` counts them. */
export const USER_ACTIONS = { MESSAGE_MAX: 3500 } as const

/** Tickets (Support\Services\Tickets): a subject, a message, the note of a rating, and how many messages one holds. */
export const TICKETS = { SUBJECT_MIN: 3, SUBJECT_MAX: 120, BODY_MAX: 4000, RATING_NOTE_MAX: 500, MESSAGES_MAX: 200 } as const

/** Reviews (Reviews\Services\Reviews): the name one is signed with, its words, and where its writer connects from. */
export const REVIEWS = { NAME_MAX: 64, BODY_MIN: 10, BODY_MAX: 600, CONTEXT_MAX: 100 } as const

/** A picture a customer or support sends — a ticket's, a receipt — (Users\Services\CustomerPictures): the largest, in bytes. */
export const CUSTOMER_PICTURES = { MAX_BYTES: 10 * 1024 * 1024 } as const

/** «آموزش» (Tutorials\Services\Tutorials): a guide's steps and a device's note as Telegram counts them, a link's button. */
export const TUTORIALS = { BODY_MAX: 4096, NOTE_MAX: 1024, LINK_LABEL_MAX: 32 } as const

/** A guide's link (Tutorials\Support\Words): the longest address. */
export const TUTORIAL_WORDS = { URL_MAX: 512 } as const

/** A guide's media (Tutorials\Services\GuideMedia): a caption as Telegram counts it, a link's button. */
export const GUIDE_MEDIA = { CAPTION_MAX: 1024, LABEL_MAX: 64 } as const

/** «مدیریت از ربات» (Telegram\Admin\OwnerLinks): the most accounts linked at once; a further one lets the oldest go. */
export const OWNER_LINKS = { MOST: 5 } as const

/** «نرخ ارز» (Rates\Services\RateSettings): the least and the most of a rate's markup, in percent. */
export const RATE_SETTINGS = { MARKUP_BOUNDS: [-50, 100] } as const

/** A list's search (Core\Database\Page): the most of a typed one the server reads. */
export const PAGE = { TYPED_MAX: 1024 } as const
