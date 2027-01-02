import type {
  AgencyRequestStatus,
  AgentBot,
  BotMode,
  BroadcastStatus,
  Delivery,
  DepositStatus,
  DiscountState,
  DiscountType,
  GiftCodeKind,
  GiftCodeStatus,
  GiftKind,
  GiftMode,
  ImportPhase,
  ManualPayment,
  OrderGiftStatus,
  OrderPricing,
  OrderStatus,
  OrderType,
  OwnOrderType,
  PanelStatusInfo,
  PaymentStatus,
  PlanBadge,
  PrizeState,
  RefundBasis,
  RefundReason,
  RenewalMethod,
  ReviewStatus,
  SellingSuspension,
  ServerGrantStatus,
  ServerMigrationMode,
  ServerMigrationStatus,
  ServerRow,
  SubscriptionStatus,
  TestAccountState,
  TicketChannel,
  TicketStatus,
  TrafficLine,
  UserStatus,
  WheelPrizeKind,
} from '@/lib/api-types'

/*
 * The words and the colour family of every state the panels show — one vocabulary per domain, keyed by the API's own
 * values, so a state the API adds is a type error until it is worded here. A badge, a tab and a filter of one domain
 * use the same words. A state's name is the server's: its enum's label(), which tests/Fixtures/labels.json holds and
 * statuses.test.ts reads — changed on the server first, then here.
 */

/** The status families of the design (index.css): neutral ink, blue for information, green, amber, red. */
export type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

export interface Status {
  label: string
  tone: Tone
}

export const ORDER_STATUS: Record<OrderStatus, Status> = {
  pending: { label: 'در انتظار پرداخت', tone: 'warning' },
  paid: { label: 'پرداخت‌شده', tone: 'info' },
  processing: { label: 'در حال ساخت', tone: 'info' },
  fulfilled: { label: 'تکمیل‌شده', tone: 'success' },
  failed: { label: 'ناموفق', tone: 'danger' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
  refunded: { label: 'بازپرداخت‌شده', tone: 'neutral' },
}

/**
 * The orders' queue that waits on support — not a status of its own: paid and not delivered, the delivery failed or
 * nobody is delivering it (the orders list's `stuck`; the dashboard's and the sidebar's count).
 */
export const ORDER_STUCK: Status = { label: 'نیازمند رسیدگی', tone: 'danger' }

/**
 * What an order was for — a plan, then what is bought for a service (its renewal, extra traffic, time or devices), a
 * wallet's top-up, an agent's traffic, a customer's month of «پرداخت به ازای مصرف» —, in the order a list's «نوع»
 * filter offers them.
 */
export const ORDER_TYPE: Record<OrderType, string> = {
  purchase: 'خرید',
  renewal: 'تمدید',
  extra_traffic: 'حجم اضافه',
  extra_time: 'زمان اضافه',
  extra_devices: 'کاربر اضافه',
  wallet_topup: 'شارژ کیف پول',
  traffic: 'خرید حجم نمایندگی',
  usage: 'پرداخت به ازای مصرف',
}

/**
 * The price an order was made at, when it is not its plan's own (`regular`, which says nothing): a customer's first
 * purchase at its plan's first-purchase price, or its agent price — an agent's, or a customer of a «همکار» group —, said
 * beside or under its amount.
 */
export const ORDER_PRICING: Record<OrderPricing, string | null> = {
  regular: null,
  first_purchase: 'قیمت خرید اول',
  agent: 'قیمت نماینده',
  gift: 'هدیه',
}

/** How an order support made by hand was paid (ManualPayment::label()): said beside its amount and in its dialog. */
export const MANUAL_PAYMENT: Record<ManualPayment, string> = {
  free: 'رایگان',
  wallet: 'از کیف پول مشتری',
  outside: 'پرداخت خارج از فروشگاه',
}

/** How a renewal adds its package to a service, as the bot and the website name each method (RenewalMethod::label()), in the bot's order. */
export const RENEWAL_METHOD: Record<RenewalMethod, string> = {
  extend: 'افزایش روز و حجم',
  reset_traffic: 'ریست حجم + افزایش روز',
  reset_time: 'ریست زمان + انتقال حجم',
}

/** What of a deleted service is left to give back («بازگشت وجه» in the bot settings), as its delete and its setting name it. */
export const REFUND_BASIS: Record<RefundBasis, string> = {
  both: 'کمتر حجم و زمان باقی‌مانده',
  time: 'فقط زمان باقی‌مانده',
  traffic: 'فقط حجم باقی‌مانده',
}

/** The label a plan's card may wear in the mini app and on the website, as the card says it (PlanBadge::label()). */
export const PLAN_BADGE: Record<PlanBadge, string> = {
  bestseller: 'پرفروش‌ترین',
  recommended: 'پیشنهاد ما',
  vip: 'VIP',
}

/** Why a delete gives nothing back (`SubscriptionRefundQuote.reason`), as the bot says it (RefundReason::label()). */
export const REFUND_REASON: Record<RefundReason, string> = {
  nothing_paid: 'برای این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است',
  ended: 'سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)',
  not_counted: 'با قاعده بازگشت وجه فروشگاه، چیزی از پرداختی این سرویس حساب نمی‌شود',
  used_up: 'هر چه پرداخت شده مصرف شده و آنچه مانده هدیه بوده است',
  unknown_usage: 'مصرف حجم این سرویس کامل ثبت نشده است و همه حجم خریداری‌شده مصرف‌شده به حساب می‌آید',
  metered: 'سرویس «پرداخت به ازای مصرف» دوره‌ای ندارد که سهم باقی‌مانده‌اش حساب شود',
}

/**
 * Whether a message the bot wrote someone of its own accord reached them (the API's `delivery`): Telegram took it
 * (`told`), or — they have no Telegram account — the shop's email did (`emailed`).
 */
export const isDelivered = (delivery: Delivery): delivery is 'told' | 'emailed' => delivery === 'told' || delivery === 'emailed'

/** How a message reached someone who has no Telegram account, said after what it was: «یادآوری با ایمیل فرستاده شد». */
export const EMAILED = 'با ایمیل فرستاده شد'

/**
 * Why a message the bot wrote someone of its own accord did not reach them (the API's `delivery`, but the two that did and
 * `unsure`, which may have: sentUnsure()), told of whom it was for — and whether they have a Telegram account
 * (`telegram`: without one, it was to go by email): «مشتری ربات را مسدود کرده یا حسابش دیگر نیست».
 */
export const NOT_DELIVERED: Record<Exclude<Delivery, 'told' | 'emailed' | 'unsure'>, (who: string, telegram: boolean) => string> = {
  turned_away: (who) => `${who} ربات را مسدود کرده یا حسابش دیگر نیست`,
  unreachable: (_who, telegram) => (telegram ? 'تلگرام در دسترس نبود' : 'سرور ایمیل در دسترس نبود'),
  refused: () => 'تلگرام پیام را نپذیرفت',
  no_telegram: (who) => `این ${who} تلگرام ندارد، و ایمیلی هم برایش نرفت: ایمیلی ندارد، یا ارسال ایمیل راه نیفتاده است`,
}

/**
 * A message Telegram took and never answered (`unsure`): `what` («پیام», «یادآوری») may have reached `who`, so they are
 * asked before it is sent again — in the bot's words (Admin\Ui\Words::unsure()).
 */
export const sentUnsure = (what: string, who: string): string => `تلگرام جواب نداد و معلوم نیست ${what} رسیده باشد؛ پیش از فرستادن دوباره، از ${who} بپرسید.`

/** Under a paid payment that went to the wallet (`to_wallet`): it came after its order had closed, and paid nothing of it. */
export const TO_WALLET = 'به کیف پول مشتری رفت'

/** Under a free renewal's payment that went to the wallet (`to_wallet` at 0): it was not delivered, and no money moved. */
export const NOT_RENEWED_FREE = 'تمدید انجام نشد؛ مبلغی در کار نبود'

/**
 * What goes under a payment that went to the wallet (`to_wallet`): TO_WALLET — or, at 0, NOT_RENEWED_FREE: a free renewal
 * another renewal of its service overtook before delivery is the only payment that lands without money.
 */
export function toWallet(payment: { amount: string }): string {
  return Number(payment.amount) === 0 ? NOT_RENEWED_FREE : TO_WALLET
}

/**
 * Under an online payment held for support (`held`): its gateway took money on it that does not fit it, or kept money
 * on it unsettled for 48 hours by default, so it is never asked about again and, while it waits, its order is paid no other way —
 * support settles it with the customer at the gateway.
 */
export const HELD = 'نگه داشته شده برای پشتیبانی'

export const PAYMENT_STATUS: Record<PaymentStatus, Status> = {
  pending: { label: 'در انتظار پرداخت', tone: 'warning' },
  awaiting_review: { label: 'در انتظار بررسی', tone: 'warning' },
  paid: { label: 'پرداخت‌شده', tone: 'success' },
  failed: { label: 'ناموفق', tone: 'danger' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
  refunded: { label: 'بازپرداخت‌شده', tone: 'neutral' },
}

/**
 * The payments' queue that waits on support — not a status of its own: online payments held for support (HELD) and still
 * waiting, pending or failed with their page (the payments list's `held`; the dashboard's count).
 */
export const PAYMENT_HELD: Status = { label: 'نگه داشته شده', tone: 'warning' }

/**
 * Who approved a card payment a bank SMS named (the payment's `reviewer`: Payments\Deposits\Services\Deposits::REVIEWER),
 * and how a payment so approved says it under its status.
 */
export const BANK_SMS_REVIEWER = 'پیامک بانک'
export const BANK_SMS_APPROVED = 'تایید با پیامک بانک'

/**
 * What came of a bank SMS the phone app forwarded («تایید خودکار واریز»): it approved its payment, no open payment asks
 * its sum, more than one does, it was no deposit to look at, the app's test, or it is still being looked at.
 */
export const DEPOSIT_STATUS: Record<DepositStatus, Status> = {
  received: { label: 'در حال بررسی', tone: 'neutral' },
  matched: { label: 'تاییدشده', tone: 'success' },
  unmatched: { label: 'بدون پرداخت', tone: 'warning' },
  ambiguous: { label: 'چند پرداخت', tone: 'warning' },
  ignored: { label: 'نادیده', tone: 'neutral' },
  test: { label: 'آزمایشی', tone: 'info' },
}

export const SUBSCRIPTION_STATUS: Record<SubscriptionStatus, Status> = {
  active: { label: 'فعال', tone: 'success' },
  frozen: { label: 'متوقف‌شده', tone: 'info' },
  expired: { label: 'منقضی‌شده', tone: 'neutral' },
  disabled: { label: 'غیرفعال', tone: 'neutral' },
  deleted: { label: 'حذف‌شده', tone: 'neutral' },
}

/** A free test account: its service's state, or that it is still being made or was removed (still counted in the quota). */
export const TEST_STATE: Record<TestAccountState, Status> = {
  making: { label: 'در حال ساخت', tone: 'info' },
  waiting: { label: 'در انتظار اولین اتصال', tone: 'warning' },
  running: { label: 'فعال', tone: 'success' },
  frozen: { label: 'متوقف‌شده', tone: 'info' },
  disabled: { label: 'غیرفعال', tone: 'neutral' },
  ended: { label: 'تمام‌شده', tone: 'neutral' },
  removed: { label: 'حذف‌شده', tone: 'neutral' },
}

export const USER_STATUS: Record<UserStatus, Status> = {
  active: { label: 'فعال', tone: 'success' },
  banned: { label: 'مسدود', tone: 'danger' },
}

/**
 * A grant (a server's «افزودن زمان و حجم», a mass gift): cancelled is the admin's «لغو». As for a move and a broadcast,
 * «متوقف‌شده» is only ever a pause, «لغوشده» the owner's end.
 */
export const GRANT_STATUS: Record<ServerGrantStatus, Status> = {
  running: { label: 'در حال انجام', tone: 'info' },
  done: { label: 'انجام‌شده', tone: 'success' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
}

/**
 * A move of a server's services («انتقال سرویس‌ها»): paused by the owner, cancelled by the owner, or failed — left
 * unfinished because the target could take no more.
 */
export const MIGRATION_STATUS: Record<ServerMigrationStatus, Status> = {
  queued: { label: 'در صف', tone: 'info' },
  running: { label: 'در حال انجام', tone: 'info' },
  paused: { label: 'متوقف‌شده', tone: 'warning' },
  done: { label: 'انجام‌شده', tone: 'success' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
  failed: { label: 'ناتمام', tone: 'danger' },
}

/** The two ways a server's services move, as the card and its dialog name them (MigrationMode::label() in the report). */
export const MIGRATION_MODE: Record<ServerMigrationMode, string> = { migrate: 'مهاجرت', rescue: 'نجات' }

export const BROADCAST_STATUS: Record<BroadcastStatus, Status> = {
  sending: { label: 'در حال ارسال', tone: 'info' },
  paused: { label: 'متوقف‌شده', tone: 'warning' },
  done: { label: 'انجام‌شده', tone: 'success' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
}

/** A support ticket: one waiting on support is the queue (the sidebar's count, the dashboard's); one answered waits on the customer. */
export const TICKET_STATUS: Record<TicketStatus, Status> = {
  open: { label: 'در انتظار پاسخ', tone: 'warning' },
  answered: { label: 'پاسخ‌داده‌شده', tone: 'info' },
  closed: { label: 'بسته‌شده', tone: 'neutral' },
}

/**
 * A customer's review: one waiting on support is the queue (the sidebar's count, the dashboard's); an approved one the
 * website shows, a rejected one it does not.
 */
export const REVIEW_STATUS: Record<ReviewStatus, Status> = {
  pending: { label: 'در انتظار بررسی', tone: 'warning' },
  approved: { label: 'تاییدشده', tone: 'success' },
  rejected: { label: 'ردشده', tone: 'neutral' },
}

/** A gift code: still to be taken, taken by a customer, or past its end with nobody taking it. */
export const GIFT_CODE_STATUS: Record<GiftCodeStatus, Status> = {
  unused: { label: 'استفاده‌نشده', tone: 'info' },
  redeemed: { label: 'استفاده‌شده', tone: 'success' },
  expired: { label: 'منقضی‌شده', tone: 'neutral' },
}

/** How a discount code — or a sale — stands now. */
export const DISCOUNT_STATE: Record<DiscountState, Status> = {
  active: { label: 'فعال', tone: 'success' },
  scheduled: { label: 'شروع‌نشده', tone: 'info' },
  ended: { label: 'تمام‌شده', tone: 'neutral' },
  used_up: { label: 'ظرفیت پر', tone: 'warning' },
  off: { label: 'غیرفعال', tone: 'neutral' },
}

/** What a gift that comes with a purchase gives (Rewards\Enums\GiftKind). */
export const GIFT_KIND: Record<GiftKind, string> = {
  days: 'زمان اضافه',
  traffic: 'حجم اضافه',
  devices: 'کاربر اضافه',
  wallet: 'شارژ کیف پول',
  service: 'سرویس رایگان',
  code: 'کد تخفیف',
}

/** How an offer's gifts go to an order (Rewards\Enums\GiftMode). */
export const GIFT_MODE: Record<GiftMode, string> = {
  all: 'همه هدیه‌ها',
  choice: 'یکی به انتخاب مشتری',
  random: 'جعبه شانس',
}

/** What became of a gift an order was promised (Rewards\Enums\OrderGiftStatus). */
export const ORDER_GIFT_STATUS: Record<OrderGiftStatus, Status> = {
  promised: { label: 'با تحویل داده می‌شود', tone: 'info' },
  due: { label: 'در انتظار تحویل', tone: 'warning' },
  given: { label: 'داده شد', tone: 'success' },
  void: { label: 'داده نشد', tone: 'neutral' },
  taken_back: { label: 'پس گرفته شد', tone: 'neutral' },
}

/** What a discount code takes off. */
export const DISCOUNT_TYPE: Record<DiscountType, string> = {
  percent: 'درصدی',
  fixed: 'مبلغ ثابت',
  free: 'رایگان',
}

/**
 * The orders a customer places for themselves (`OwnOrderType`, OrderType::FOR_THEMSELVES) as ORDER_TYPE words them —
 * the choices of a discount's and a cashback rule's kinds of order —, in the order a form offers them.
 */
export const OWN_ORDER_TYPE: Record<OwnOrderType, string> = {
  purchase: ORDER_TYPE.purchase,
  renewal: ORDER_TYPE.renewal,
  extra_traffic: ORDER_TYPE.extra_traffic,
  extra_time: ORDER_TYPE.extra_time,
  extra_devices: ORDER_TYPE.extra_devices,
}

/** What a gift code is worth. */
export const GIFT_CODE_KIND: Record<GiftCodeKind, string> = {
  wallet: 'شارژ کیف پول',
  plan: 'سرویس رایگان',
}

/** What a slice of the lucky wheel gives, in the order its form offers them. */
export const WHEEL_PRIZE_KIND: Record<WheelPrizeKind, string> = {
  wallet: 'شارژ کیف پول',
  traffic: 'حجم',
  days: 'زمان',
  plan: 'سرویس رایگان',
  nothing: 'پوچ',
}

/** What became of a prize of the wheel or the nightly draw (Rewards\Enums\PrizeState); unsure: nobody can say yet. */
export const PRIZE_STATE: Record<PrizeState, Status> = {
  given: { label: 'داده شد', tone: 'success' },
  unsure: { label: 'نامشخص', tone: 'warning' },
  not_given: { label: 'داده نشد', tone: 'danger' },
}

/**
 * Where a ticket's message was written: the customer's on the shop's website or in its bot, support's on a panel, on the
 * website's admin side (one of the shop's admins), in the report group or in the bot's own management.
 */
export const TICKET_CHANNEL: Record<TicketChannel, string> = {
  web: 'وب‌سایت',
  bot: 'ربات',
  panel: 'پنل',
  staff: 'مدیریت وب‌سایت',
  group: 'گروه گزارش‌ها',
  manage: 'مدیریت ربات',
}

/** A request to become an agent: one waiting is «در انتظار بررسی», as a receipt waiting is. */
export const AGENCY_REQUEST_STATUS: Record<AgencyRequestStatus, Status> = {
  pending: { label: 'در انتظار بررسی', tone: 'warning' },
  approved: { label: 'تاییدشده', tone: 'success' },
  rejected: { label: 'ردشده', tone: 'danger' },
}

/** What a line of an agent's traffic ledger was. */
export const TRAFFIC_TYPE: Record<TrafficLine['type'], string> = {
  purchase: 'خرید حجم',
  sale: 'فروش',
  renewal: 'تمدید',
  extension: 'افزایش حجم',
  refund: 'بازگشت حجم',
  adjust: 'اصلاح پشتیبانی',
  usage: 'پرداخت به ازای مصرف',
}

/** Where an import from another bot stands («انتقال از ربات دیگر»). */
export const IMPORT_PHASE: Record<ImportPhase, Status> = {
  reading: { label: 'در حال خواندن', tone: 'info' },
  review: { label: 'آماده بررسی', tone: 'warning' },
  importing: { label: 'در حال انتقال', tone: 'info' },
  done: { label: 'انجام‌شده', tone: 'success' },
  failed: { label: 'ناموفق', tone: 'danger' },
  cancelled: { label: 'لغوشده', tone: 'neutral' },
}

/** How a panel's core («هسته») is doing. */
export const CORE_STATE: Record<PanelStatusInfo['core_state'], string> = {
  running: 'در حال اجرا',
  stopped: 'متوقف',
  error: 'خطا',
  unknown: 'نامشخص',
}

/**
 * How a bot gets its updates (GET /system): Telegram calls its webhook, a poller asks for them (a developer's bot:poll,
 * said as what it does — the command is no owner's), or nothing does — a bot that does not work, in the word an agent's
 * bot has for that on the agents list (agentBotStatus): one state, one word wherever the bot is shown.
 */
export const BOT_MODE: Record<BotMode, Status> = {
  webhook: { label: 'Webhook', tone: 'success' },
  polling: { label: 'پولینگ', tone: 'success' },
  offline: { label: 'مشکل دارد', tone: 'warning' },
}

/** A bot no token is set for yet — the main bot's, or an agent's they have not sent —, as the system card and the agents list say it. */
export const BOT_NOT_CONNECTED: Status = { label: 'وصل نشده', tone: 'warning' }

/** A server's connection in a word: switched off, its panel failing, answering, or never asked. */
export function serverStatus(server: Pick<ServerRow, 'is_active' | 'last_error' | 'last_checked_at'>): Status {
  if (!server.is_active) return { label: 'غیرفعال', tone: 'neutral' }
  if (server.last_error !== null) return { label: 'خطا در اتصال', tone: 'danger' }
  return server.last_checked_at !== null ? { label: 'متصل', tone: 'success' } : { label: 'بررسی نشده', tone: 'warning' }
}

/** Whether a bot — a shop — is switched on: an agent's goes off when their agency ends (its shop is kept). */
export const BOT_STATUS: Record<AgentBot['status'], Status> = {
  active: { label: 'فعال', tone: 'success' },
  disabled: { label: 'غیرفعال', tone: 'neutral' },
}

/**
 * Why an agent's shop sells nothing new (its bot and services run on): its agency's end passed, a month below its
 * minimum purchase, or the main shop's owner stopped it. As the agent's bot and the owner's report group say it.
 */
export const SELLING_SUSPENSION: Record<SellingSuspension, Status> = {
  expired: { label: 'تاریخ نمایندگی گذشته است', tone: 'danger' },
  minimum: { label: 'خرید حجم ماه قبل به کف خرید ماهانه نرسید', tone: 'danger' },
  manual: { label: 'فروشگاه اصلی فروش را متوقف کرده است', tone: 'danger' },
}

/** An agent's bot in a word: switched off (the agency ended), waiting for its token, kept from running, or running. */
export function agentBotStatus(bot: AgentBot): Status {
  if (bot.status === 'disabled') return BOT_STATUS.disabled
  if (!bot.connected) return BOT_NOT_CONNECTED
  return bot.problem !== null ? BOT_MODE.offline : BOT_STATUS.active
}
