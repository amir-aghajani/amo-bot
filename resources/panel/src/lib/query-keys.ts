/*
 * Every react-query key of the panels, flat: no key is a prefix of another, so invalidating one never sweeps a
 * neighbour. A paged list appends its view object under its key. A one-row key (`server(id)`) has an `every…` family
 * key beside it, which the live updates invalidate to refetch whichever row of that kind is on screen; `dashboards` and
 * `purchaseGifts` are families too (query-keys.test holds these rules).
 */
export const queryKeys = {
  /** The shop's name and whether it is installed (lib/app-info) — the one key a new session keeps (lib/auth). */
  app: ['app'] as const,
  installStatus: ['install-status'] as const,
  /** Every shop the owner may open (the owner's shop picker). */
  shops: ['shops'] as const,
  /** The change feed's numbers (lib/use-live-updates). */
  changes: ['changes'] as const,
  /** How many wait on a human — the sidebar's numbers (components/shell/queue-badge). */
  queues: ['queues'] as const,
  dashboard: (range: number) => ['dashboard', range] as const,
  /** Every range of the dashboard at once — the one prefix, for a change that moves its counts (a review). */
  dashboards: ['dashboard'] as const,
  /** The machinery behind the shop (the owner's dashboard): the bot, the scheduler. */
  system: ['system'] as const,
  /** AmoBot's own update (the owner's): the newest release, and the update under way. */
  update: ['update'] as const,
  /** «زمان‌بندی کارها» (the owner's): every scheduled task, when it ran and is due, and the numbers it runs by. */
  schedule: ['schedule'] as const,
  /** «پشتیبان‌گیری» (both panels'): what the panel's backups hold, their sending to the report group, the states kept from before a restore. */
  backups: ['backups'] as const,
  /** «انتقال از ربات دیگر» (the owner's, the main shop's): the bots it brings data from, the import under way, the earlier ones. */
  imports: ['imports'] as const,
  /** What an import did not bring, a page of it (its report), by the import and the view. */
  importProblems: (id: number, view: { reason: string; page: number }) => ['import-problems', id, view] as const,
  plans: ['plans'] as const,
  /** The currencies a price form offers, each usable or not, with its pricing rate and the owner's rounding step (`GET /currencies`). */
  currencies: ['currencies'] as const,
  /** «نرخ ارز» (the owner's, the main shop's): every currency's rate and how it is made, the global numbers, the sources. */
  rates: ['rates'] as const,
  planCategories: ['plan-categories'] as const,
  planOptions: ['plan-options'] as const,
  servers: ['servers'] as const,
  /** The servers the subscriptions screen narrows by and moves to, as its panel reads them (components/subscriptions/server-choices). */
  serverChoices: ['server-choices'] as const,
  server: (id: number) => ['server', id] as const,
  everyServer: ['server'] as const,
  serverGrants: (id: number) => ['server-grants', id] as const,
  everyServerGrants: ['server-grants'] as const,
  /** Whether a server's services are frozen, and how far its panel is with it (its page's «فروش و توقف سرویس‌ها» card, the owner's). */
  serverFreeze: (id: number) => ['server-freeze', id] as const,
  everyServerFreeze: ['server-freeze'] as const,
  /** The moves of a server's services (its page's «انتقال سرویس‌ها» card, the owner's), and one with its failures. */
  serverMigrations: (id: number) => ['server-migrations', id] as const,
  everyServerMigrations: ['server-migrations'] as const,
  serverMigration: (id: number) => ['server-migration', id] as const,
  everyServerMigration: ['server-migration'] as const,
  /** What a new move from the server would cover, with the dialog's filters (as the server counts them). */
  migrationPreview: (id: number, filters: object) => ['migration-preview', id, filters] as const,
  /** A server's free test accounts (its page's «اکانت تست» card, the owner's). */
  serverTestAccount: (id: number) => ['server-test-account', id] as const,
  everyServerTestAccount: ['server-test-account'] as const,
  massGrants: ['mass-grants'] as const,
  serverDrivers: ['server-drivers'] as const,
  paymentMethods: ['payment-methods'] as const,
  paymentDrivers: ['payment-drivers'] as const,
  /** Where a method's gateway sends its webhook now, as the gateway answers (Rialit's, `GET /payment-methods/{id}/webhook`). */
  paymentMethodWebhook: (id: number) => ['payment-method-webhook', id] as const,
  /** A method's allow list and block list («دسترسی» in its dialog); each list's read appends its rule and view. */
  paymentMethodUsers: (id: number) => ['payment-method-users', id] as const,
  everyPaymentMethodUsers: ['payment-method-users'] as const,
  orders: ['orders'] as const,
  order: (id: number) => ['order', id] as const,
  everyOrder: ['order'] as const,
  payments: ['payments'] as const,
  payment: (id: number) => ['payment', id] as const,
  everyPayment: ['payment'] as const,
  /** The deposits Rikhtam holds that matched no payment, to attach one to card payment `id` (asked of Rikhtam each time). */
  paymentRikhtam: (id: number) => ['payment-rikhtam', id] as const,
  /** «تایید خودکار واریز»: its switch, where the phone app posts and with which key, whether SMS have been coming. */
  depositSettings: ['deposit-settings'] as const,
  /** The bank SMS the phone app forwarded, each with what came of it («واریزهای پیامکی»). */
  deposits: ['deposits'] as const,
  subscriptions: ['subscriptions'] as const,
  subscription: (id: number) => ['subscription', id] as const,
  everySubscription: ['subscription'] as const,
  /** A metered service's wallet charges, newest first (its dialog's «برداشت‌ها از کیف پول»). */
  usageCharges: (id: number) => ['usage-charges', id] as const,
  /** What deleting a service would give back to its customer's wallet now (its delete's «بازگرداندن به کیف پول»). */
  refundQuote: (id: number) => ['refund-quote', id] as const,
  /** Who a service would go to by a typed Telegram id, as the server judges it (components/subscriptions/transfer-form). */
  transferRecipient: (id: number, telegramId: string) => ['transfer-recipient', id, telegramId] as const,
  users: ['users'] as const,
  /** One customer as their page shows them (lib/queries' `customerQuery`). */
  user: (id: number) => ['user', id] as const,
  everyUser: ['user'] as const,
  customerGroups: ['customer-groups'] as const,
  userWallet: (id: number) => ['user-wallet', id] as const,
  everyUserWallet: ['user-wallet'] as const,
  /** The shop's payment methods as one customer is offered them, with their rule on each (their page's «روش‌های پرداخت»). */
  userPaymentMethods: (id: number) => ['user-payment-methods', id] as const,
  everyUserPaymentMethods: ['user-payment-methods'] as const,
  referrals: ['referrals'] as const,
  referrers: ['referrers'] as const,
  invitees: ['invitees'] as const,
  referralCommissions: ['referral-commissions'] as const,
  referralAlerts: ['referral-alerts'] as const,
  agency: ['agency'] as const,
  agencySettings: ['agency-settings'] as const,
  agencyLevels: ['agency-levels'] as const,
  agencyRequests: ['agency-requests'] as const,
  agents: ['agents'] as const,
  /** An agent's traffic, line by line (the agents page's agent modal). */
  agentTraffic: (id: number) => ['agent-traffic', id] as const,
  /** What the owner keeps from an agent's shop: servers and plans (`GET /agency/agents/{id}/hidden`). */
  agentHidden: (id: number) => ['agent-hidden', id] as const,
  everyAgentTraffic: ['agent-traffic'] as const,
  /** «حساب نمایندگی» (the agent's panel): their bot and its traffic, their level and wallet, and the traffic's lines. */
  account: ['account'] as const,
  accountTraffic: ['account-traffic'] as const,
  botSettings: ['bot-settings'] as const,
  botChannels: ['bot-channels'] as const,
  reportGroup: ['report-group'] as const,
  keyboards: ['keyboards'] as const,
  botTexts: ['bot-texts'] as const,
  customEmojis: ['custom-emojis'] as const,
  /** «ایموجی پرمیوم متن‌ها» (the bot texts page): the switch, the map, whether the bot may send premium emoji — and the editor's preview draws by the map. */
  premiumTexts: ['premium-texts'] as const,
  /** «آموزش‌ها» (pages/tutorials): the shop's devices with their guides and media, its limits and the files' space. */
  tutorials: ['tutorials'] as const,
  broadcasts: ['broadcasts'] as const,
  /** The support tickets (pages/tickets — and a customer's page, narrowed to them). */
  tickets: ['tickets'] as const,
  /** One ticket with its conversation (pages/ticket). */
  ticket: (id: number) => ['ticket', id] as const,
  everyTicket: ['ticket'] as const,
  /** The customers' reviews of the shop (pages/reviews). */
  reviews: ['reviews'] as const,
  /** The gift codes (pages/gift-codes), and their batches with their counts. */
  giftCodes: ['gift-codes'] as const,
  giftCodeBatches: ['gift-code-batches'] as const,
  /** The lucky wheel's slices, and the spins customers made (pages/wheel). */
  wheelPrizes: ['wheel-prizes'] as const,
  wheelSpins: ['wheel-spins'] as const,
  /** The free test accounts given, and every server with its test terms (pages/tests). */
  tests: ['tests'] as const,
  testServers: ['test-servers'] as const,
  /** The loyalty tiers (pages/loyalty), the cashback rules (pages/cashback) and the nightly draws (pages/lottery). */
  loyaltyTiers: ['loyalty-tiers'] as const,
  /** The same tiers as the users table's «سطح وفاداری» pill reads them (components/users/users-list): read again with the rewards alone, not with every order. */
  loyaltyTierChoices: ['loyalty-tier-choices'] as const,
  cashbackRules: ['cashback-rules'] as const,
  lotteryDraws: ['lottery-draws'] as const,
  /** The discount codes (pages/discount-codes) and the timed sales (pages/sales). */
  discountCodes: ['discount-codes'] as const,
  sales: ['sales'] as const,
  /**
   * «هدیه همراه خرید» (pages/purchase-gifts): the offers — a plan's form reads them too —, what the gifts given came to,
   * and the paged list of them. Under the offers, what they give an order support makes a customer by hand: read again
   * with them.
   */
  purchaseGifts: ['purchase-gifts'] as const,
  orderGifts: (user: number) => ['purchase-gifts', 'order', user] as const,
  purchaseGiftReport: ['purchase-gift-report'] as const,
  purchaseGiftsGiven: ['purchase-gifts-given'] as const,
  /**
   * Whether a picture of the API's the browser did not draw — a receipt, a ticket message's — is there to download, or
   * why it is not (components/api-picture): by its address.
   */
  pictureCheck: (path: string) => ['picture-check', path] as const,
  /** The shop's website (its settings' page): every save and a new key answer it whole, put back in place of the read. */
  website: ['website'] as const,
  /** The shop's Telegram mini app (its settings' page): every save, and a logo changed, answer it whole in place of the read. */
  miniApp: ['mini-app'] as const,
  /** The customers a picker offers (components/customer-picker): of one status or any (null), by what is searched. */
  customerPicker: (status: string | null, search: string) => ['customer-picker', status, search] as const,
  configSettings: ['config-settings'] as const,
  /** The SMS account's credit, asked of its provider with the key as saved («تنظیمات پنل › پیامک»): a save or a test send reads it again. */
  smsCredit: ['sms-credit'] as const,
  /** The Telegram accounts that are the owner in the main bot («تنظیمات پنل › ورود به پنل › مدیریت از ربات»): a link made and an account let go answer them in place. */
  ownerTelegram: ['owner-telegram'] as const,
  /** What the panel's user keeps for themselves on every device: their favorites in the settings search (components/settings-search). */
  preferences: ['preferences'] as const,
}
