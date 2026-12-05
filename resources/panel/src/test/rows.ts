import { emojiKey } from '@/components/bot-texts/emoji-map'
import type {
  AgencyLevelRow,
  AgencyRequestRow,
  AgencyStanding,
  BotSettingsData,
  BotSettingsResponse,
  CubePayMethodRow,
  CustomerAccount,
  CustomerGroupRow,
  DashboardResponse,
  DepositRow,
  DepositSettingsResponse,
  DiscountCodeRow,
  DriverDescription,
  DriverValues,
  FieldDescription,
  GatewayWebhookState,
  GiftCodeRow,
  ImportChoices,
  ImportState,
  ImportSurvey,
  LoyaltyStanding,
  ManualMethodRow,
  OrderRow,
  PaymentCardRow,
  PaymentMethodUserRow,
  PaymentRow,
  PlanCategoryRow,
  PlanRow,
  PremiumTextRow,
  PremiumTextsResponse,
  PremiumTextUse,
  QrBackgroundInfo,
  ReviewRow,
  RialitMethodRow,
  SaleRow,
  ServerMigrationRow,
  ServerRow,
  SubscriptionRow,
  TestAccountRow,
  TestServerRow,
  TicketDetail,
  TicketMessageRow,
  TicketRow,
  UserRow,
  Website,
  WheelPrizeRow,
  WheelSpinRow,
} from '@/lib/api-types'
import { MEGABYTE } from '@/lib/format'

/*
 * Rows as the API hands them to the screens, for the tests that need a whole one — each with `overrides` merged last.
 */

/**
 * A bot's settings as its page reads them — the main shop's: the bot on, top-ups from 10٬000 Toman offered at 50٬000 and
 * 100٬000, no extra traffic, time or devices sold (nothing priced, what may be typed at the server's defaults), every
 * report topic on, the rest at the server's defaults (services added by their link and the custom builder off).
 */
export function botSettingsRow(overrides: Partial<BotSettingsData> = {}): BotSettingsData {
  return {
    enabled: true,
    phone_required: false,
    phone_scope: 'everywhere',
    phone_on_purchase: true,
    phone_on_renewal: true,
    phone_on_test: true,
    phone_on_card: true,
    phone_iran_only: false,
    join_required: false,
    support_contact: '',
    support_header: true,
    topup_min: 10000,
    topup_presets: [50000, 100000],
    topup_random_count: 0,
    topup_random_min: 50000,
    topup_random_max: 500000,
    topup_random_round: 1000,
    topup_unique_max: 0,
    wallet_transfer_enabled: false,
    wallet_transfer_min: 10000,
    wallet_transfer_max: 5000000,
    wallet_transfer_daily: 10000000,
    card_protect: true,
    card_to_support: false,
    receipt_single: true,
    qr_enabled: true,
    carry_traffic: false,
    renew_window_days: 0,
    renew_window_percent: 0,
    renew_extend: true,
    renew_reset_traffic: false,
    renew_reset_time: false,
    renew_default_method: 'extend',
    auto_renew_days: 2,
    auto_renew_default: false,
    extras_enabled: false,
    extra_traffic_price: null,
    extra_traffic_options: [],
    extra_traffic_min: 1,
    extra_traffic_max: 100,
    extra_time_price: null,
    extra_time_options: [],
    extra_time_min: 1,
    extra_time_max: 30,
    extra_devices_price: null,
    extra_devices_options: [],
    extra_devices_min: 1,
    extra_devices_max: 5,
    expiry_reminder: false,
    expiry_reminder_days: 3,
    traffic_reminder: false,
    traffic_reminder_percent: 80,
    expired_cleanup: false,
    expired_cleanup_hours: 24,
    test_enabled: false,
    test_per_user: 1,
    test_period_days: 0,
    test_daily_limit: 0,
    test_newcomers_only: false,
    test_cleanup: true,
    test_cleanup_hours: 24,
    test_unused_days: 7,
    claim_enabled: false,
    transfer_enabled: false,
    name_pattern: '{username}_{seq}',
    test_name_pattern: 'test_{username}_{seq}',
    name_random: false,
    name_custom: false,
    custom_enabled: false,
    custom_traffic_tiers: [],
    custom_traffic_min: 1,
    custom_traffic_max: 500,
    custom_traffic_options: [10, 20, 50, 100],
    custom_days_tiers: [],
    custom_days_min: 1,
    custom_days_max: 90,
    custom_days_options: [30, 60, 90],
    custom_devices: 2,
    custom_servers: [],
    referral_enabled: false,
    referral_rate: 10,
    referral_renewal_rate: 10,
    referral_first_only: false,
    referral_start_referrer: '0.00',
    referral_start_invitee: '0.00',
    referral_start_when: 'purchase',
    referral_reward_every: 0,
    referral_reward_plan_id: null,
    referral_alert_burst: 10,
    referral_alert_minutes: 60,
    referral_alert_idle: 20,
    report_purchases: true,
    report_renewals: true,
    report_tests: true,
    report_deletions: true,
    report_wallet: true,
    report_receipts: true,
    report_users: true,
    report_errors: true,
    report_tickets: true,
    report_reviews: true,
    report_backups: true,
    report_daily: true,
    daily_report_hour: 0,
    gift_codes_enabled: false,
    wheel_enabled: false,
    wheel_cooldown_hours: 24,
    wheel_buyers_only: false,
    wheel_cost: 0,
    cashback_enabled: false,
    lottery_enabled: false,
    lottery_hour: 22,
    lottery_winners: 1,
    lottery_prize: 'wallet',
    lottery_wallet: '50000.00',
    lottery_traffic_gb: 10,
    lottery_days: 7,
    lottery_plan_id: null,
    lottery_entries: 'order',
    lottery_exclude_agents: true,
    hold_minutes: 60,
    agents_without_perks: false,
    refund_basis: 'both',
    refund_fee_percent: 0,
    ...overrides,
  }
}

/** The QR code's background as the shop ships it: a 1024×1024 JPEG, uploads up to 5 MB. */
export function qrBackgroundRow(overrides: Partial<QrBackgroundInfo> = {}): QrBackgroundInfo {
  return { custom: false, mime: 'image/jpeg', width: 1024, height: 1024, size: 182_000, updated_at: 1_759_000_000, max_bytes: 5 * 1024 * 1024, ...overrides }
}

/** The bot settings as their page reads them (GET /bot/settings): `settings`, the shipped QR background, and the name variables `more` gives (none). */
export function botSettingsResponse(settings: BotSettingsData = botSettingsRow(), more: Partial<Omit<BotSettingsResponse, 'settings'>> = {}): BotSettingsResponse {
  return { settings, qr_background: qrBackgroundRow(), name_variables: [], ...more }
}

/** The plain emoji the shop's texts carry, most carried first: ✅ in 29 texts, ❤️ in 3, 📅 in 2 and a start menu button, 🛒 on a menu button alone. */
const CARRIED: Omit<PremiumTextUse, 'emoji_id'>[] = [
  { emoji: '✅', texts: 29, menu: 0 },
  { emoji: '❤️', texts: 3, menu: 0 },
  { emoji: '📅', texts: 2, menu: 1 },
  { emoji: '🛒', texts: 0, menu: 1 },
]

/** The emoji list as the server makes it of `items`: those carried with what they are swapped for, then the map's own that nothing carries. */
function emojisOf(items: PremiumTextRow[]): PremiumTextUse[] {
  const swaps = new Map(items.map((item) => [emojiKey(item.emoji), item.emoji_id]))
  const carried = new Set(CARRIED.map((use) => emojiKey(use.emoji)))
  return [
    ...CARRIED.map((use) => ({ ...use, emoji_id: swaps.get(emojiKey(use.emoji)) ?? null })),
    ...items.filter((item) => !carried.has(emojiKey(item.emoji))).map((item) => ({ emoji: item.emoji, texts: 0, menu: 0, emoji_id: item.emoji_id })),
  ]
}

/**
 * «ایموجی پرمیوم متن‌ها» as the bot texts page reads it (GET /bot/premium-texts): on, ❤️ drawn as premium emoji 41 in
 * three texts and 🔥 as 42 in none; the emoji the texts carry (CARRIED) listed with them, 🔥 last, unless `emojis` is
 * given; the bot found able to send premium emoji on 2026-10-06, so the switch may go on.
 */
export function premiumTextsResponse(overrides: Partial<PremiumTextsResponse['premium_texts']> = {}): PremiumTextsResponse {
  const items = overrides.items ?? [
    { emoji: '❤️', emoji_id: '41', texts: 3 },
    { emoji: '🔥', emoji_id: '42', texts: 0 },
  ]
  return {
    premium_texts: {
      enabled: true,
      items,
      emojis: emojisOf(items),
      status: { ok: true, checked_at: '2026-10-06T08:55:00Z' },
      can_enable: true,
      max: 100,
      ...overrides,
    },
  }
}

/** A term's whole days as the API says them beside its hours: rounded up — 0 only for none. */
const daysOf = (hours: number): number => Math.ceil(hours / 24)

/**
 * A service as the subscriptions screen lists it: active on server 1 «آلمان», its 30-day term running (`duration_hours`,
 * its days beside them as the API says them), what an active one may do allowed.
 */
export function subscriptionRow(overrides: Partial<SubscriptionRow> = {}): SubscriptionRow {
  const hours = overrides.duration_hours ?? 30 * 24
  return {
    id: 1,
    status: 'active',
    name: 'amir_1',
    link: 'https://sub.example.com/s/Zx81',
    is_test: false,
    claimed_at: null,
    user: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    plan: { id: 3, name: 'طلایی' },
    server: { id: 1, name: 'آلمان' },
    traffic: { limit: 30 * 1024 ** 3, used: 5 * 1024 ** 3 },
    ip_limit: 2,
    duration_days: daysOf(hours),
    duration_hours: hours,
    auto_renew: false,
    next_period: null,
    next_devices: null,
    starts_at: '2026-09-20T10:00:00Z',
    expires_at: '2026-10-20T10:00:00Z',
    expiring_soon: false,
    last_synced_at: '2026-10-06T09:00:00Z',
    disabled_at: null,
    ended_at: null,
    removes_at: null,
    created_at: '2026-09-19T10:00:00Z',
    actions: { sync: true, disable: true, enable: false, move: true, transfer: true, delete: true, extend: true },
    ...overrides,
  }
}

/** When claimedServiceRow()'s customer added it. */
export const CLAIMED_AT = '2026-10-01T10:00:00Z'

/** A service a customer added by its link («افزودن سرویس با لینک»), a client made by hand on its panel: no plan until a renewal gives it one. */
export function claimedServiceRow(overrides: Partial<SubscriptionRow> = {}): SubscriptionRow {
  return subscriptionRow({ plan: null, claimed_at: CLAIMED_AT, ...overrides })
}

/** A card payment as the payments screen lists it: a wallet top-up's receipt waiting for review, what such a one allows. */
export function paymentRow(overrides: Partial<PaymentRow> = {}): PaymentRow {
  return {
    id: 7,
    status: 'awaiting_review',
    amount: '50000.00',
    gateway: 'manual',
    gateway_label: 'کارت به کارت',
    kind: 'manual',
    method: 'کارت به کارت (ملت)',
    summary: '6037 •••• •••• 1119 · امیر رضایی',
    reference: null,
    description: null,
    user: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    order: {
      id: 12,
      type: 'wallet_topup',
      status: 'pending',
      plan: null,
      server: null,
      subscription_id: null,
      traffic_bytes: null,
      days: null,
      devices: null,
      notes: null,
      discount_amount: '0.00',
      discounts: [],
      discount_code: null,
    },
    receipt: { name: null, note: null, sent_at: '2026-10-06T09:00:00Z' },
    auto_approved: false,
    reviewer: null,
    reviewer_name: null,
    refund_note: null,
    paid_at: null,
    link_expires_at: null,
    checked_at: null,
    to_wallet: false,
    held: false,
    created_at: '2026-10-06T08:55:00Z',
    actions: { approve: true, reject: true, cancel: true, remind: false, retry: false, refund: false, check: false, rikhtam: false },
    ...overrides,
  }
}

/**
 * Payment 7 on CubePay, an online gateway, as the payments screen lists it: Ali's wallet top-up opened there and not
 * paid yet — its authority its id at CubePay, its page open until `link_expires_at` —, what such a one allows.
 */
export function onlinePaymentRow(overrides: Partial<PaymentRow> = {}): PaymentRow {
  return paymentRow({
    status: 'pending',
    gateway: 'cubepay',
    gateway_label: 'CubePay',
    kind: 'online',
    method: 'پرداخت آنلاین',
    summary: null,
    reference: 'A1b2C3d4E5f6',
    receipt: null,
    link_expires_at: '2026-10-06T09:25:00Z',
    actions: { approve: false, reject: false, cancel: true, remind: false, retry: false, refund: false, check: true, rikhtam: false },
    ...overrides,
  })
}

/**
 * «تایید خودکار واریز» on, as its page reads it: the key ForApp sends, its one address, a test 5 minutes before
 * 2026-10-06 09:00 and no bank SMS yet, none of the week waiting on support; Rikhtam not connected.
 */
export function depositSettingsRow(overrides: Partial<DepositSettingsResponse> = {}): DepositSettingsResponse {
  return {
    enabled: true,
    key: 'dpk_7f3a9c2e1b4d',
    sources: [{ key: 'forapp', label: 'فوراپ', webhook_url: 'https://shop.example/webhooks/deposits/forapp/1' }],
    last_received_at: null,
    last_test_at: '2026-10-06T08:55:00Z',
    waiting: 0,
    rikhtam: { connected: false, domain: null, project_id: null, callback_url: 'https://shop.example/webhooks/rikhtam/1', connected_at: null },
    ...overrides,
  }
}

/**
 * Deposit 31: 150٬370 Toman to the shop's card in a Mellat SMS, which approved card payment 7 of customer 10's order 12.
 */
export function depositRow(overrides: Partial<DepositRow> = {}): DepositRow {
  return {
    id: 31,
    source: 'forapp',
    status: 'matched',
    amount_rial: 1503700,
    amount: '150370.00',
    bank: 'ملت',
    sender: '+98700717',
    body: 'بانک ملت\nواریز: 1,503,700 ریال\nمانده: 9,000,000',
    note: null,
    payment: { id: 7, order_id: 12, customer: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null } },
    received_at: '2026-10-06T09:00:00Z',
    created_at: '2026-10-06T09:00:02Z',
    ...overrides,
  }
}

/** An order as the orders screen lists it: the wallet top-up payment 7 pays, still to be paid. */
export function orderRow(overrides: Partial<OrderRow> = {}): OrderRow {
  return {
    id: 12,
    type: 'wallet_topup',
    status: 'pending',
    amount: '50000.00',
    pricing: 'regular',
    discount_amount: '0.00',
    discounts: [],
    discount_code: null,
    user: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    plan: null,
    package_name: null,
    renewal_method: null,
    server: null,
    subscription: null,
    traffic_bytes: null,
    days: null,
    devices: null,
    notes: null,
    manual: null,
    payments: [
      { id: 7, status: 'awaiting_review', amount: '50000.00', gateway: 'manual', method: 'کارت به کارت (ملت)', paid_at: null, to_wallet: false, held: false, created_at: '2026-10-06T08:55:00Z' },
    ],
    paid_at: null,
    fulfilled_at: null,
    created_at: '2026-10-06T08:50:00Z',
    actions: { retry: false, cancel: true },
    ...overrides,
  }
}

/** A customer as the users table lists them: the one the other rows belong to, an active customer with a service running, on no loyalty tier. */
export function userRow(overrides: Partial<UserRow> = {}): UserRow {
  return {
    id: 10,
    name: 'امیر',
    username: 'amir',
    telegram_id: 123456789,
    email: null,
    phone: '+989120000001',
    phone_exempt: false,
    status: 'active',
    role: 'customer',
    balance: '25000.00',
    discount_percent: 0,
    counts: { orders: 1, subscriptions: 1, active_subscriptions: 1 },
    groups: [{ id: 3, name: 'VIP' }],
    loyalty: null,
    created_at: '2026-09-01T10:00:00Z',
    last_seen_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** A customer's account on the shop's website as their page reads it: a bot customer's, never signed in there. */
export function customerAccount(overrides: Partial<CustomerAccount> = {}): CustomerAccount {
  return {
    email: null,
    google: false,
    has_password: false,
    two_factor: false,
    sessions: 0,
    merges: [],
    ...overrides,
  }
}

/** Where a customer stands among the shop's loyalty tiers as their page reads it: a shop with no tier, nothing spent. */
export function loyaltyStanding(overrides: Partial<LoyaltyStanding> = {}): LoyaltyStanding {
  return { tier: null, spent: '0.00', next: null, ...overrides }
}

/** Server 1 «آلمان», a 3x-ui panel signed into with a token, checked and selling. */
export function serverRow(overrides: Partial<ServerRow> = {}): ServerRow {
  return {
    id: 1,
    name: 'آلمان',
    driver: '3x-ui',
    driver_label: '3X-UI',
    base_url: 'https://de.example.com:2053/panel-path',
    form: {
      name: 'آلمان',
      base_url: 'https://de.example.com:2053/panel-path',
      auth_mode: 'token',
      api_token: { set: true, hint: '••••••••' },
      username: '',
      password: { set: false, hint: '' },
      totp_secret: { set: false, hint: '' },
      verify_tls: true,
      timeout: 30,
      subscription_url: '',
      proxy_enabled: false,
      proxy_host: '',
      proxy_port: 1080,
      proxy_username: '',
      proxy_password: { set: false, hint: '' },
      capacity: '',
      notes: '',
      is_active: true,
    },
    is_active: true,
    capacity: null,
    sort: 1,
    notes: null,
    last_checked_at: '2026-10-06T09:00:00Z',
    last_error: null,
    last_error_detail: null,
    serves_subscriptions: true,
    unsellable_reason: null,
    counts: { inbounds: 2, selectable_inbounds: 1, active_subscriptions: 4, shop_active_subscriptions: 4 },
    created_at: '2026-09-01T10:00:00Z',
    updated_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** Move 5 of server 1's services to «هلند» (server 3), running: four services to go through, none yet. */
export function serverMigrationRow(overrides: Partial<ServerMigrationRow> = {}): ServerMigrationRow {
  return {
    id: 5,
    source: { id: 1, name: 'آلمان' },
    target: { id: 3, name: 'هلند' },
    mode: 'migrate',
    include_disabled: false,
    notify: true,
    plans: null,
    status: 'running',
    total: 4,
    moved: 0,
    failed: 0,
    skipped: 0,
    left_behind: 0,
    waiting_reason: null,
    waiting_on: null,
    reason: null,
    last_failure: null,
    reviewer: 'root',
    reviewer_name: null,
    created_at: '2026-10-14T09:00:00Z',
    started_at: '2026-10-14T09:00:01Z',
    finished_at: null,
    ...overrides,
  }
}

/**
 * The 3x-ui connector as GET /servers/drivers describes it: its card's words and traits, and a server's form on it — the
 * name, the panel's address, the way in (a token, or a username and password with the two-factor secret), each secret
 * bound to the address, then under «تنظیمات پیشرفته» the connection's options and the server's own columns.
 */
export function serverDriverRow(): DriverDescription {
  return {
    key: '3x-ui',
    label: '3X-UI',
    description: 'پنل مدیریت Xray.',
    notes: ['فقط نسخه 3 و بالاتر پشتیبانی می‌شود.'],
    traits: {
      mark: '3X',
      vendor: 'MHSanaei',
      docs_url: 'https://github.com/MHSanaei/3x-ui',
      inbounds: true,
      link_rotation: true,
      no_links: 'سرور اشتراک (⁨Subscription⁩) پنل خاموش است: آن را در تنظیمات پنل روشن کنید و سرور را دوباره بررسی کنید.',
    },
    fields: [
      serverField('name', { label: 'نام سرور', required: true }),
      serverField('base_url', { type: 'url', label: 'آدرس پنل', required: true }),
      serverField('auth_mode', {
        type: 'choice',
        label: 'احراز هویت',
        required: true,
        default: 'token',
        options: [
          { value: 'token', label: 'توکن API' },
          { value: 'password', label: 'نام کاربری و رمز' },
        ],
      }),
      serverSecret('api_token', 'توکن API', { when: { auth_mode: ['token'] } }),
      serverField('username', { label: 'نام کاربری', required: true, when: { auth_mode: ['password'] }, ltr: true }),
      serverSecret('password', 'رمز عبور', { when: { auth_mode: ['password'] } }),
      serverSecret('totp_secret', 'کلید TOTP', {
        required: false,
        when: { auth_mode: ['password'] },
        moved: 'آدرس پنل، پراکسی یا بررسی گواهی TLS عوض شده است؛ کلید TOTP را دوباره وارد کنید یا پاکش کنید.',
      }),
      serverField('verify_tls', { type: 'toggle', label: 'بررسی گواهی TLS', required: true, advanced: true, default: true }),
      serverField('timeout', { type: 'number', label: 'تایم‌اوت اتصال', required: true, advanced: true, unit: 'ثانیه', min: 5, max: 120, default: 30 }),
      serverField('subscription_url', { type: 'url', label: 'آدرس اشتراک', advanced: true }),
      serverField('proxy_enabled', { type: 'toggle', label: 'اتصال از طریق پراکسی SOCKS5', required: true, advanced: true, default: false }),
      serverField('proxy_host', { label: 'آدرس پراکسی', required: true, advanced: true, when: { proxy_enabled: ['true'] }, ltr: true }),
      serverField('proxy_port', { type: 'number', label: 'پورت پراکسی', required: true, advanced: true, when: { proxy_enabled: ['true'] }, min: 1, max: 65535, default: 1080 }),
      serverField('proxy_username', { label: 'نام کاربری پراکسی', advanced: true, when: { proxy_enabled: ['true'] }, ltr: true }),
      serverSecret('proxy_password', 'رمز پراکسی', {
        required: false,
        advanced: true,
        when: { proxy_enabled: ['true'] },
        bound_to: ['proxy_host', 'proxy_port'],
        moved: 'آدرس یا پورت پراکسی عوض شده است؛ رمز پراکسی را دوباره وارد کنید.',
      }),
      serverField('capacity', { type: 'number', label: 'ظرفیت', advanced: true, min: 0 }),
      serverField('notes', { type: 'textarea', label: 'یادداشت', advanced: true }),
      serverField('is_active', { type: 'toggle', label: 'فعال', required: true, advanced: true, default: true }),
    ],
  }
}

/** A secret of a server's way in as its connector describes it: required, bound to the panel's address and the way there (its proxy, the TLS check). */
function serverSecret(name: string, label: string, overrides: Partial<FieldDescription>): FieldDescription {
  return serverField(name, {
    type: 'secret',
    label,
    required: true,
    secret: true,
    bound_to: ['base_url', 'proxy_host', 'proxy_port', 'verify_tls'],
    moved: `آدرس پنل، پراکسی یا بررسی گواهی TLS عوض شده است؛ ${label} را دوباره وارد کنید.`,
    default: null,
    ...overrides,
  })
}

/** A field of a server's form as its connector's description has it: a line of text, optional, unless `overrides` say. */
function serverField(name: string, overrides: Partial<FieldDescription>): FieldDescription {
  return {
    name,
    type: 'text',
    label: name,
    hint: null,
    placeholder: null,
    required: false,
    secret: false,
    bound_to: [],
    moved: null,
    advanced: false,
    options: [],
    when: {},
    unit: null,
    min: null,
    max: null,
    ltr: false,
    default: '',
    ...overrides,
  }
}

/**
 * Plan 3 «طلایی», 120٬000 Toman for everyone — no first-purchase price, no agent price —, 30 days (`duration_hours`, its
 * days beside them as the API says them), sold whole on server 1 and shown in the bot — with history, so it is not
 * deleted —, its extras at the shop's prices; no checkout note, its button in the bot the client's own look, a row of
 * its own, no label on its card.
 */
export function planRow(overrides: Partial<PlanRow> = {}): PlanRow {
  const hours = overrides.duration_hours ?? 30 * 24
  return {
    id: 3,
    category: null,
    name: 'طلایی',
    emoji_id: null,
    description: null,
    price: '120000.00',
    first_purchase_price: null,
    agent_price: null,
    checkout_note: null,
    button_style: null,
    button_row: 1,
    badge: null,
    duration_days: daysOf(hours),
    duration_hours: hours,
    traffic_gb: 30,
    ip_limit: 1,
    extras: null,
    servers: [{ server: { id: 1, name: 'آلمان', is_active: true, serves_subscriptions: true }, all_inbounds: true, sold_whole: false, inbounds: [], unsellable_reason: null }],
    unsellable_reason: null,
    is_active: true,
    hidden_by_owner: false,
    sort: 1,
    counts: { active_subscriptions: 4, sales: 6, orders: 7, subscriptions: 5 },
    created_at: '2026-09-01T10:00:00Z',
    updated_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** One of the admin's groups of customers: group 1 «VIP», its customers paying plans' own prices, its members' referrals not brought in, three of them in it. */
export function groupRow(overrides: Partial<CustomerGroupRow> = {}): CustomerGroupRow {
  return { id: 1, name: 'VIP', agent_pricing: false, with_referrals: false, sort: 1, counts: { users: 3 }, created_at: '2026-10-01T10:00:00Z', ...overrides }
}

/** Category 1 «ماهانه», on, two plans under it. */
export function categoryRow(overrides: Partial<PlanCategoryRow> = {}): PlanCategoryRow {
  return { id: 1, name: 'ماهانه', emoji_id: null, is_active: true, sort: 1, counts: { plans: 2 }, created_at: '2026-09-01T10:00:00Z', updated_at: '2026-10-06T09:00:00Z', ...overrides }
}

/** Agency level 1 «طلایی», 3٬000 Toman a GB, no agent on it. */
export function levelRow(overrides: Partial<AgencyLevelRow> = {}): AgencyLevelRow {
  return { id: 1, name: 'طلایی', price_per_gb: '3000.00', sort: 1, counts: { agents: 0 }, created_at: '2026-09-01T10:00:00Z', updated_at: '2026-10-06T09:00:00Z', ...overrides }
}

/** Agency request 4, رضا's to become an agent, waiting: nothing written with it, to approve or reject. */
export function agencyRequestRow(overrides: Partial<AgencyRequestRow> = {}): AgencyRequestRow {
  return {
    id: 4,
    kind: 'join',
    user: { id: 21, name: 'رضا', username: 'reza', telegram_id: 555_000, email: null },
    user_status: 'active',
    agent: false,
    status: 'pending',
    note: null,
    level: null,
    expires_at: null,
    extended_to: null,
    term_end: null,
    reason: null,
    reviewer: null,
    reviewer_name: null,
    decided_at: null,
    created_at: '2026-10-06T09:00:00Z',
    actions: { approve: true, reject: true },
    ...overrides,
  }
}

/** An agent's terms of selling: no end, no monthly minimum, selling — in Mehr 1405, nothing bought yet, warned three days ahead. */
export function agencyStanding(overrides: Partial<AgencyStanding> = {}): AgencyStanding {
  return {
    expires_at: null,
    monthly_minimum: null,
    month: { name: 'مهر ۱۴۰۵', purchased: '0.00', ends_at: '2026-10-22T20:30:00Z', judged: false },
    suspension: null,
    warn_days: 3,
    ...overrides,
  }
}

/** A dashboard of the last 30 days with nothing in them: no sale, no customer, nothing waiting, no agent's concern. */
export function dashboardResponse(overrides: Partial<DashboardResponse> = {}): DashboardResponse {
  const none = { value: 0, previous: 0 }
  return {
    range: { days: 30, from: '2026-09-07', to: '2026-10-06' },
    generated_at: '2026-10-06T09:00:00Z',
    kpis: { revenue: { value: '0.00', previous: '0.00' }, orders: none, new_users: none, active_subscriptions: 0, users_total: 0 },
    series: [],
    attention: { payments_to_review: 0, stuck_orders: 0, open_tickets: 0, pending_reviews: 0, held_payments: 0, servers_with_errors: 0, pending_orders: 0, expiring_soon: 0 },
    traffic_shortage: null,
    agency_standing: null,
    expiring_days: 3,
    recent_orders: [],
    recent_users: [],
    ...overrides,
  }
}

/**
 * Card-to-card method 5 for any amount, its one card 11 (امیر رضایی's, no cap), no payment made with it yet; the shop
 * shows its cards (not support's private chat).
 */
export function cardMethodRow(overrides: Partial<ManualMethodRow> = {}): ManualMethodRow {
  return {
    id: 5,
    driver: 'manual',
    driver_label: 'کارت به کارت',
    kind: 'manual',
    builtin: false,
    label: 'کارت به کارت (ملت)',
    summary: null,
    config: { instructions: '', auto_approve_after: 0 },
    min_amount: null,
    max_amount: null,
    min_account_days: null,
    enabled: true,
    sort: 2,
    counts: { payments: 0, allowed: 0, blocked: 0 },
    created_at: '2026-09-01T10:00:00Z',
    updated_at: '2026-10-06T09:00:00Z',
    cards: [paymentCardRow()],
    to_support: false,
    registers_webhook: false,
    ...overrides,
  }
}

/** Customer 10 (امیر) on a method's block list for a fake receipt, put there by the owner. */
export function paymentMethodUserRow(overrides: Partial<PaymentMethodUserRow> = {}): PaymentMethodUserRow {
  return {
    user: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    rule: 'block',
    note: 'رسید جعلی',
    created_by: 'admin',
    created_at: '2026-10-06T09:00:00Z',
    updated_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** CubePay method 6, an online gateway, for any amount: its token kept (never shown), no payment made with it yet. */
export function cubePayMethodRow(overrides: Partial<CubePayMethodRow> = {}): CubePayMethodRow {
  return {
    id: 6,
    driver: 'cubepay',
    driver_label: 'CubePay',
    kind: 'online',
    builtin: false,
    label: 'پرداخت آنلاین',
    summary: null,
    config: { token: { set: true, hint: '••••••1234' }, fee_percent: '', fee_fixed: 0 },
    min_amount: null,
    max_amount: null,
    min_account_days: null,
    enabled: true,
    sort: 3,
    counts: { payments: 0, allowed: 0, blocked: 0 },
    created_at: '2026-10-15T10:00:00Z',
    updated_at: '2026-10-15T10:00:00Z',
    registers_webhook: false,
    ...overrides,
  }
}

/**
 * Rialit method 7, an online gateway for any amount: its API key kept (never shown), no payment made with it yet; the
 * shop registers its webhook address with Rialit itself (`registers_webhook`).
 */
export function rialitMethodRow(overrides: Partial<RialitMethodRow> = {}): RialitMethodRow {
  return {
    id: 7,
    driver: 'rialit',
    driver_label: 'ریالیت',
    kind: 'online',
    builtin: false,
    label: 'پرداخت با ریالیت',
    summary: null,
    config: { api_key: { set: true, hint: '••••••5678' } },
    min_amount: null,
    max_amount: null,
    min_account_days: null,
    enabled: true,
    sort: 4,
    counts: { payments: 0, allowed: 0, blocked: 0 },
    created_at: '2026-11-15T10:00:00Z',
    updated_at: '2026-11-15T10:00:00Z',
    registers_webhook: true,
    ...overrides,
  }
}

/** The Rialit driver as GET /payment-methods/drivers describes it (Payments\Drivers\Rialit\RialitDriver): its API key, a secret. */
export function rialitDriverRow(): DriverDescription {
  return {
    key: 'rialit',
    label: 'ریالیت',
    description: 'پرداخت آنلاین با تایید خودکار ریالیت.',
    notes: ['در داشبورد ریالیت، بخش Webhook، آدرس https://shop.example/payments/webhooks/rialit را بگذارید'],
    traits: { kind: 'online', builtin: false },
    fields: [serverField('api_key', { type: 'secret', label: 'کلید API', required: true, secret: true, ltr: true, default: null })],
  }
}

/**
 * Where Rialit sends its webhook, as `GET /payment-methods/{id}/webhook` answers: to the shop's own address
 * (https://shop.example/payments/webhooks/rialit), nothing to say.
 */
export function webhookState(overrides: Partial<GatewayWebhookState> = {}): GatewayWebhookState {
  const ours = 'https://shop.example/payments/webhooks/rialit'
  return { state: 'ours', url: ours, ours, message: null, ...overrides }
}

/**
 * The CubePay driver as GET /payment-methods/drivers describes it (Payments\Drivers\CubePay\CubePayDriver): the token, a
 * secret it cannot go without, and the fee passed on to customers — a percent and a fixed sum.
 */
export function cubePayDriverRow(): DriverDescription {
  return {
    key: 'cubepay',
    label: 'CubePay',
    description: 'مشتری در صفحه CubePay پرداخت می‌کند و پرداخت بدون رسید تایید می‌شود.',
    notes: ['آدرس سایت فروشگاه باید با https شروع شود: CubePay نتیجه هر پرداخت را به آن خبر می‌دهد'],
    traits: { kind: 'online', builtin: false },
    fields: [
      serverField('token', { type: 'secret', label: 'توکن API', hint: 'از ربات \u{200E}@cubepy_bot، بخش «🔗 پنل من».', required: true, secret: true, ltr: true, default: null }),
      serverField('fee_percent', { label: 'کارمزد درصدی بر عهده مشتری', placeholder: '0', ltr: true }),
      serverField('fee_fixed', { type: 'number', label: 'کارمزد ثابت بر عهده مشتری', required: true, unit: 'تومان', min: 0, max: 1000000, default: 0 }),
    ],
  }
}

/**
 * The card-to-card driver as GET /payment-methods/drivers describes it (Payments\Drivers\Manual\ManualDriver): the note
 * under the card and the review window; its cards are the method's form's own.
 */
export function cardDriverRow(): DriverDescription {
  return {
    key: 'manual',
    label: 'کارت به کارت',
    description: 'مشتری مبلغ را به یکی از کارت‌های شما واریز می‌کند و رسید را می‌فرستد.',
    notes: ['بدون کارمزد و بدون نیاز به درگاه'],
    traits: { kind: 'manual', builtin: false },
    fields: [
      serverField('instructions', { type: 'textarea', label: 'توضیحات برای مشتری' }),
      serverField('auto_approve_after', { type: 'number', label: 'تایید خودکار', unit: 'دقیقه', min: 0, max: 10080, default: 0 }),
    ],
  }
}

/**
 * Card 11 of a card method: امیر رضایی's, switched on, for everyone, no bank, no cap, nothing taken today, no payment shown it — named
 * in one line as the server names it (PaymentCard::summary()), of its number, holder and bank as overridden.
 */
export function paymentCardRow(overrides: Partial<PaymentCardRow> = {}): PaymentCardRow {
  const card = { id: 11, number: '6037997700001119', holder: 'امیر رضایی', bank: null, enabled: true, daily_cap: null, groups: [], today: '0.00', payments: 0, ...overrides }
  return { summary: [`${card.number.slice(0, 4)} •••• •••• ${card.number.slice(-4)}`, card.holder, card.bank ?? ''].filter((part) => part !== '').join(' · '), ...card }
}

/**
 * The shop's website as its settings page reads it: on at https://shop.example, a site being built on localhost besides,
 * Telegram sign-in on under a Client ID that is the bot's own id, a Client Secret kept, no captcha asked — the captchas
 * described as the server describes them (websiteCaptcha()) —, the shop's admins not let in yet.
 */
export function websiteRow(overrides: Partial<Website> = {}): Website {
  return {
    enabled: true,
    key: '0123456789abcdef01234567',
    base_url: 'https://shop.example/api/store/v1/0123456789abcdef01234567',
    url: 'https://shop.example',
    origins: ['http://localhost:3000'],
    telegram: { enabled: true, client_id: '7123456789', bot_id: 7123456789, has_secret: true },
    email: { enabled: false, mail_ready: true },
    phone: { enabled: false, sms: 'ready' },
    google: { client_id: null },
    captcha: websiteCaptcha(),
    reviews: { enabled: false },
    staff: { enabled: false, strong_sign_in: true, grants: [] },
    ...overrides,
  }
}

/**
 * The website's captcha as its settings page reads it — `driver` asked (none by default), Cloudflare Turnstile and ALTCHA
 * described, Turnstile's keys `turnstile` as kept (at their defaults: none).
 */
export function websiteCaptcha(driver: Website['captcha']['driver'] = 'none', turnstile: DriverValues = { site_key: '', secret_key: { set: false, hint: '' } }): Website['captcha'] {
  return {
    driver,
    drivers: [
      {
        key: 'turnstile',
        label: 'Cloudflare Turnstile',
        description: 'ویجت تایید امنیتی Cloudflare.',
        notes: [],
        traits: {},
        fields: [
          turnstileKey('site_key', 'Site Key'),
          turnstileKey('secret_key', 'Secret Key', { type: 'secret', secret: true, bound_to: ['site_key'], moved: 'با Site Key تازه، Secret Key همان ویجت را هم وارد کنید.', default: null }),
        ],
      },
      { key: 'altcha', label: 'ALTCHA', description: 'تایید امنیتی متن‌باز و بدون سرویس بیرونی.', notes: [], traits: {}, fields: [] },
    ],
    values: { turnstile, altcha: {} },
  }
}

/** One of Cloudflare Turnstile's keys as its form describes it: required, Latin, left to right. */
function turnstileKey(name: string, label: string, overrides: Partial<FieldDescription> = {}): FieldDescription {
  return {
    name,
    type: 'text',
    label,
    hint: null,
    placeholder: null,
    required: true,
    secret: false,
    bound_to: [],
    moved: null,
    advanced: false,
    options: [],
    when: {},
    unit: null,
    min: null,
    max: null,
    ltr: true,
    default: '',
    ...overrides,
  }
}

/** Ticket 12 as the tickets screen lists it: customer 10's, about their service 1, waiting on support, two messages in. */
export function ticketRow(overrides: Partial<TicketRow> = {}): TicketRow {
  return {
    id: 12,
    subject: 'سرعت سرویس پایین است',
    status: 'open',
    customer: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    subscription: { id: 1, name: 'amir_1' },
    last_message_at: '2026-10-06T09:30:00Z',
    messages_count: 2,
    rating: null,
    created_at: '2026-10-06T09:00:00Z',
    closed_at: null,
    ...overrides,
  }
}

/** A message of ticket 12: the customer's first one, from the website, without a picture. */
export function ticketMessage(overrides: Partial<TicketMessageRow> = {}): TicketMessageRow {
  return { id: 30, author: 'customer', reviewer: null, reviewer_name: null, body: 'از دیشب سرعت خیلی پایین است.', attachment: null, channel: 'web', created_at: '2026-10-06T09:00:00Z', ...overrides }
}

/** Ticket 12 with its conversation: the customer wrote twice, the second time with a picture — waiting on support. */
export function ticketDetail(overrides: Partial<TicketDetail> = {}): TicketDetail {
  return {
    ...ticketRow(),
    rating_note: null,
    messages: [ticketMessage(), ticketMessage({ id: 31, body: 'این هم تصویر تست سرعت.', attachment: { name: 'speedtest.png', kept: true }, created_at: '2026-10-06T09:30:00Z' })],
    ...overrides,
  }
}

/** Review 21 as the reviews screen lists it: customer 10's, signed «امیر ر.», four stars from Irancell on Android, waiting on support. */
export function reviewRow(overrides: Partial<ReviewRow> = {}): ReviewRow {
  return {
    id: 21,
    name: 'امیر ر.',
    rating: 4,
    body: 'سرعت خوب است و قطعی ندارد.',
    context: 'ایرانسل · اندروید · Happ',
    status: 'pending',
    customer: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    reviewer: null,
    reviewer_name: null,
    decided_at: null,
    created_at: '2026-10-06T09:00:00Z',
    actions: { approve: true, reject: true },
    ...overrides,
  }
}

/** Gift code 31 as its screen lists it: «NOWRUZ7K3M9QXAPT» of the batch «نوروز», 50٬000 Toman for the wallet, nobody's yet, for ever. */
export function giftCodeRow(overrides: Partial<GiftCodeRow> = {}): GiftCodeRow {
  return {
    id: 31,
    code: 'NOWRUZ7K3M9QXAPT',
    batch: 'نوروز',
    kind: 'wallet',
    amount: '50000.00',
    plan: null,
    expires_at: null,
    status: 'unused',
    redeemed_by: null,
    redeemed_at: null,
    order: null,
    created_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** Slice 5 of the lucky wheel: «۱۰ هزار تومان», 10٬000 Toman for the wallet, weight 1, on. */
export function wheelPrizeRow(overrides: Partial<WheelPrizeRow> = {}): WheelPrizeRow {
  return { id: 5, label: '۱۰ هزار تومان', kind: 'wallet', amount: '10000.00', plan: null, weight: 1, enabled: true, sort: 1, ...overrides }
}

/** Spin 41 of customer 10's, landed on «۱۰ هزار تومان» and given. */
export function wheelSpinRow(overrides: Partial<WheelSpinRow> = {}): WheelSpinRow {
  return {
    id: 41,
    customer: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    label: '۱۰ هزار تومان',
    kind: 'wallet',
    amount: '10000.00',
    given: true,
    outcome: null,
    order: null,
    subscription: null,
    created_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/**
 * Test 51 of customer 10's on server 1 «آلمان»: 500 MB for a day from the first connection, made and waiting for it, no
 * purchase since.
 */
export function testAccountRow(overrides: Partial<TestAccountRow> = {}): TestAccountRow {
  return {
    id: 51,
    customer: { id: 10, name: 'امیر', username: 'amir', telegram_id: 123456789, email: null },
    server: { id: 1, name: 'آلمان' },
    traffic_bytes: 500 * MEGABYTE,
    duration_hours: 24,
    on_hold: true,
    state: 'waiting',
    subscription: { id: 7, name: 'test_amir_1', status: 'active', traffic: { limit: 500 * MEGABYTE, used: 0 }, starts_at: null, expires_at: null },
    bought_after: false,
    created_at: '2026-10-06T09:00:00Z',
    issued_at: '2026-10-06T09:00:00Z',
    ended_at: null,
    ...overrides,
  }
}

/** Server 1 «آلمان» giving tests now: 500 MB for a day from the first connection. */
export function testServerRow(overrides: Partial<TestServerRow> = {}): TestServerRow {
  return { id: 1, name: 'آلمان', test_enabled: true, test_traffic_mb: 500, test_duration_hours: 24, test_on_hold: true, available: true, ...overrides }
}

/** Code 21 of the shop: NOWRUZ, 20% off anything a code takes, for anyone, no window, used once of a hundred — so kept. */
export function discountCodeRow(overrides: Partial<DiscountCodeRow> = {}): DiscountCodeRow {
  return {
    id: 21,
    code: 'NOWRUZ',
    note: null,
    type: 'percent',
    value: '20.00',
    max_discount: null,
    min_amount: null,
    order_types: null,
    plans: null,
    categories: null,
    servers: null,
    first_purchase_only: false,
    starts_at: null,
    ends_at: null,
    max_uses: 100,
    per_user: null,
    enabled: true,
    uses: 1,
    deletable: false,
    state: 'active',
    created_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** Sale 4 of the shop: «فروش ویژه نوروز», 20% off every plan, running with no window. */
export function saleRow(overrides: Partial<SaleRow> = {}): SaleRow {
  return {
    id: 4,
    name: 'فروش ویژه نوروز',
    percent: 20,
    order_types: null,
    plans: null,
    categories: null,
    starts_at: null,
    ends_at: null,
    enabled: true,
    state: 'active',
    created_at: '2026-10-06T09:00:00Z',
    ...overrides,
  }
}

/** Faoxima's migrator as GET /imports describes it: its card's words and traits; it takes no form. */
export function migratorRow(): DriverDescription {
  return {
    key: 'faoxima',
    label: 'Faoxima',
    description: 'مشتری‌ها، موجودی‌ها، سرویس‌ها، پلن‌ها، کدها، کانال‌ها و کارت‌های ربات Faoxima.',
    notes: ['نسخه‌های 1.x'],
    traits: { mark: 'FX', vendor: 'https://github.com/Mmd-Amir/Faoxima' },
    fields: [],
  }
}

/**
 * What a Faoxima bot's data holds: 120 customers (8 of reseller bots, 30 with a balance), 84 services and 5 tests, two
 * panels — «آلمان» a 3x-ui one on server 1's address, «گارد» one no connector speaks to —, its agents' group and one admin.
 */
export function importSurvey(overrides: Partial<ImportSurvey> = {}): ImportSurvey {
  return {
    version: null,
    counts: {
      customers: 120,
      balances: 30,
      services: 84,
      tests: 5,
      plans: 6,
      discount_codes: 3,
      gift_codes: 2,
      channels: 1,
      cards: 2,
      resellers: 8,
      test_usage: 0,
      payment_methods: 0,
      method_rules: 0,
      cashback: 0,
      settings: 0,
      tutorials: 0,
      tickets: 0,
      emojis: 0,
    },
    balance_total: '4250000',
    panels: [
      { key: 'Germany', name: 'آلمان', type: 'x-ui_single', url: 'https://de.example.com:2053/panel-path', driver: '3x-ui', unsupported: null, addable: true, services: 80, suggested_server_id: 1 },
      {
        key: 'guard-1',
        name: 'گارد',
        type: 'guard',
        url: 'https://guard.example.com',
        driver: null,
        unsupported: 'AmoBot هنوز به پنل Guard وصل نمی‌شود.',
        addable: false,
        services: 4,
        suggested_server_id: null,
      },
    ],
    groups: [{ name: 'نماینده عادی', agent_pricing: true, customers: 12 }],
    admins: [{ key: '5550001', telegram_id: 5550001, username: 'old_admin', role: 'administrator' }],
    left: [
      { what: 'تاریخچه پرداخت‌ها', count: 940 },
      { what: 'تیکت‌ها', count: 37 },
    ],
    warnings: ['۳ مشتری بدهکارند؛ بدهی‌شان به کیف پولشان منتقل می‌شود.'],
    ...overrides,
  }
}

/** The review's choices as the server proposes them for importSurvey(): «آلمان» to server 1, «گارد» left behind. */
export function importChoices(overrides: Partial<ImportChoices> = {}): ImportChoices {
  return {
    panels: { Germany: { action: 'server', server_id: 1 }, 'guard-1': { action: 'skip', server_id: null } },
    balances: true,
    banned: true,
    phones: true,
    referrals: true,
    discounts: true,
    groups: true,
    admins: false,
    resellers: false,
    services: true,
    tests: true,
    plans: true,
    plans_on: false,
    discount_codes: true,
    gift_codes: true,
    channels: false,
    cards: true,
    payment_methods: true,
    settings: true,
    tutorials: true,
    tickets: true,
    emojis: true,
    ...overrides,
  }
}

/** Import 7, from a Faoxima bot's `backup.zip` by root: reading, none of its 1000 bytes read yet. */
export function importState(overrides: Partial<ImportState> = {}): ImportState {
  return {
    id: 7,
    migrator: 'faoxima',
    migrator_label: 'Faoxima',
    source: 'backup',
    file_name: 'backup.zip',
    phase: 'reading',
    progress: { stage: null, stage_label: null, done: 0, total: 1000 },
    version: null,
    survey: null,
    choices: null,
    proposed: null,
    counts: null,
    problems: { total: 0, by_reason: [], notes: [] },
    error: null,
    reviewer: 'root',
    started_at: null,
    finished_at: null,
    created_at: '2026-11-13T09:00:00Z',
    updated_at: '2026-11-13T09:00:00Z',
    ...overrides,
  }
}
