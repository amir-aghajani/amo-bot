/*
 * The shapes of the API's answers and of the bodies its requests carry, and each API's writes by method and path,
 * generated from resources/api/openapi.yaml by `pnpm api:types` — do not edit by hand: change the description, then run
 * it again. The PHP tests check every request and every response against the same file, and so do the panels' tests.
 */

/** The shape of every refusal and failure, whatever produced it. A 429 also sends the wait in seconds in `Retry-After`. A request that needs the shop's database is a 503 while it cannot be reached (down, out of reach, or refusing config.php's credentials), its `message` saying so. */
export interface ErrorResponse {
  /** A message for the reader: the admin on the panels, the customer on the Store API. */
  message: string
  /** Field errors, keyed by the field they are about */
  errors?: Record<string, string[]>
  /** Only when settings changed since their form was opened (OpenedSettings): what each changed one holds now, by the name its field is refused by. */
  now?: Record<string, unknown>
  /** The request's id, the same as the `X-Request-Id` header and the id on every log line of the request. The panel shows it on a server failure («کد پیگیری») so the request can be found in the log. */
  request_id: string
  /** Debug details. Only on a server failure (a 500, or the 503 of a database out of reach; never a refusal), with APP_DEBUG on, and only for a request made directly from the server's own machine (never one forwarded by a proxy or tunnel). Paths are relative to the app's folder; call arguments are never included. */
  debug?: {
    exception: string
    detail: string
    trace: string[]
  }
}

/** A paged list's position: its page, the rows a page holds (25), how many rows there are, and its last page (1 for an empty list). A sorted list's meta also has its order (`sort`, `dir`). */
export interface PageMeta {
  page: number
  per_page: number
  total: number
  last_page: number
}

/** The sort direction. `asc` puts the oldest, smallest or soonest first; `desc` the reverse. */
export type SortDirection = 'asc' | 'desc'

/** A reference to a customer, as every screen shows one: their id, the three Telegram identifiers kept separate (a customer who signed up on the website has only a name), and their email. */
export interface UserRef {
  id: number
  /** "first last" from Telegram, or as they signed up with; null when the account has none. */
  name: string | null
  /** Telegram handle without "@"; null when the account has none. */
  username: string | null
  /** Their Telegram user id; null for a customer who signed up on the website (the bot cannot message them). */
  telegram_id: number | null
  /** Their verified email, in lower case; null when they have none. */
  email: string | null
}

/** A whole number as a form sends it: a JSON number, or text (Persian or Arabic digits accepted). */
export type WholeNumberInput = number | string

/** When the row was last saved, another with every save that changed it: send it back with the form of an update (OpenedAt). Null for a row written outside AmoBot without it. */
export type SavedAt = string | null

/** For an update: the row's `updated_at` as the form was opened on it, null when it had none. Saved by anyone since — its switch turned, too —, it is a 422 on `updated_at` alone, nothing changed: read the row again. Left out, not asked; ignored for a new row. */
export type OpenedAt = string | null

/** For a settings form: what it was opened on. A setting it sends that changed since — in the bot, in another tab, by another admin — refuses the save, a 422 on `opened` alone, nothing kept, with the settings as they are now in `now`; one that already holds what the form sends does not. A secret is never compared. Left out, not asked: the last save wins. */
export interface OpenedSettings {
  /** The form as it would be sent untouched: this request's own fields, as they were when it was opened — or, to save over a change its reader was shown, as that newer copy has them: only what changed since then refuses the save. */
  values: Record<string, unknown>
  /** True once the person saving was told of the change and chose their own values: they replace it, whatever it is now. */
  save_over?: boolean
}

/** A currency of the catalog as a price form offers it. */
export interface CurrencyOption {
  code: CurrencyCode
  /** Its Persian name («تومان», «دلار آمریکا», «تتر»…). */
  name: string
  /** Its sign in Latin script ($, €, or its code). */
  symbol: string
  /** Decimals an amount in it may carry (0 for the Toman). */
  scale: number
  /** Whether its rate is usable now: a price may be saved in it, and things priced in it are sold. Always true for IRT. */
  usable: boolean
  /** Why it is not usable now (switched off in «نرخ ارز», stale, held, waiting for the owner), in the owner's words; null when usable. */
  reason: string | null
  /** Toman per unit a price in it comes to now, before the shop's rounding; "1" for IRT; null while not usable. */
  pricing_rate: string | null
}

export interface CurrenciesResponse {
  /** IRT first, then the catalog in its order: every currency, usable or not (a plan already priced in one not usable now still shows it). */
  currencies: CurrencyOption[]
  /** Toman a converted price is rounded up to (1, 100, 1000 or 10000). */
  rounding_step: number
}

/** A currency of the shop's catalog by its code: IRT is the Toman, the shop's own; the others are priced from the rates (`GET /rates`). USD is the cash market's dollar, USDT Tether — two currencies. */
export type CurrencyCode = 'IRT' | 'USD' | 'EUR' | 'GBP' | 'AED' | 'TRY' | 'USDT' | 'USDC' | 'BTC' | 'ETH' | 'TRX' | 'TON' | 'LTC' | 'DOGE'

/** An amount in a currency as a form sends it: a JSON number, or text (Persian or Arabic digits and thousands separators accepted). Toman (IRT) are whole numbers ("120000.00" accepted); another currency takes at most its decimals (`scale` of `GET /rates`: 2 for the dollar and Tether, 8 for BTC). */
export type CurrencyAmountInput = number | string

/** An amount as a form sends it: a JSON number, or text (Persian or Arabic digits and thousands separators accepted). Toman are whole numbers: the API's own output form "120000.00" is accepted, any other fraction is refused. Gigabytes may have up to two decimals. */
export type AmountInput = number | string

/** A short list of whole numbers, such as the amounts a screen offers as buttons. A list, or text as the admin types it ("50, 100, 200", or separated by spaces; a comma between groups of three digits is a thousands separator, so "50,000, 100,000" is two numbers). Stored without repeats, smallest first. */
export type NumbersInput = WholeNumberInput[] | string

/** Support's note to the customer with a decision (a cancellation, a rejection, a service switched off, an agency refused or ended). It is a separate line of the message they get. At most 300 characters; blank for none. */
export interface NoteRequest {
  note?: string
}

/** A refund: support's note on it, and what its question showed. */
export interface RefundRequest {
  /** A line of the message the customer gets and the description of the wallet line the refund writes, so at most 190 characters (a ledger line's limit). Blank for none. */
  note?: string
  /** The row's `refund_fingerprint` as the question showed it: a refund that would do otherwise by now — its order delivered since (its service would go), another amount, other gifts — is a 409 on `status`, nothing refunded: read the payment again and ask again. Left out, the refund is made as it stands. */
  refund_fingerprint?: string | null
}

/** What the screen an approval is made from showed. */
export interface PaymentApproveRequest {
  /** The payment's status as the screen showed it: another one now is a 409 on `status`, nothing changed. Left out, none is held to. */
  expected_status?: PaymentStatus | null
}

/** Support's note to the customer with a payment's cancellation, at most 300 characters (blank for none), and what the question showed. */
export interface PaymentCancelRequest {
  note?: string
  /** As `PaymentApproveRequest.expected_status`. */
  expected_status?: PaymentStatus | null
}

/** The rows of an admin-ordered list in their new order, by id: 1 to 1000. A 422 on `ids` for an empty list, more than 1000, or anything in it that is not an id (a fraction, «2abc», a list, a boolean, 0 or less: «یکی از شناسه‌ها درست نیست؛ صفحه را دوباره باز کنید.»). An id of no row is passed over, and rows left out keep their place after the listed ones. */
export interface ReorderRequest {
  ids: number[]
}

/** A row's on/off switch (a plan, a category). A JSON boolean only. */
export interface ActivationRequest {
  is_active: boolean
}

export interface Health {
  /** `degraded`: the database does not answer, or none is set. `updating`: the shop answers that it is updating until its database's upgrades are done. */
  status: 'ok' | 'degraded' | 'updating'
  version: string
  installed: boolean
  /** `not_set`: `config.php` names no database yet, and none is connected to. `unavailable`: never the reason; that is in the log. */
  database: 'ok' | 'unavailable' | 'not_set'
}

/** The answer of `GET /api/app`, which the panels call first. */
export interface AppInfo {
  /** The shop's name (APP_NAME). */
  name: string
  /** False until the web installer has finished; the panel then shows the installer. */
  installed: boolean
  /** The database is older than the app's files: its upgrades are running, were cut short, or wait for files put in place by hand. Until they are done every other request gets a 503 with `Retry-After`, but the owner's sign-in and `/api/admin/system/update`; the owner's panel then shows the update screen alone. */
  updating: boolean
  /** The shop's time zone (APP_TIMEZONE, an IANA name such as Asia/Tehran). The panels show every date and time in it, as the bot does. */
  timezone: string
}

/** A field's kind, which decides how a generic form draws it: a line of text, a whole number, an amount of Toman, a short list of numbers typed as text, an on/off switch, one of a few values, a secret, an email address, a web address, a host (`host`: a host name or an IP address alone, kept in lower case, an IPv6 address without its brackets), a file path, a few lines of text, a bank card number (drawn in groups of four and sent as digits), or a premium emoji picked from the bot's list for the name field in its `bound_to` (sent as its id; picking one puts its plain emoji at that name's start), or «پنل سفارشی»'s recipe (`panel_recipe`: a CustomPanelRecipe object, drawn by its own editor; the bot does not draw it). */
export type FieldType = 'text' | 'number' | 'amount' | 'list' | 'toggle' | 'choice' | 'secret' | 'email' | 'url' | 'host' | 'path' | 'textarea' | 'card' | 'premium_emoji' | 'panel_recipe'

/** One field of a driver's form, described for a generic form (`Field::describe()`), so the screens need no driver-specific code. */
export interface FieldDescription {
  /** The key the value is sent under, and the field a 422 names. */
  name: string
  type: FieldType
  label: string
  /** The help line under the field. */
  hint: string | null
  placeholder: string | null
  /** The form is refused when it is empty. For a secret: a value must end up stored, and a blank one keeps the stored value. */
  required: boolean
  /** Never sent back (its value is a SecretState). Left blank or out, the stored value stays; `clear_<name>: true` empties it. */
  secret: boolean
  /** For a secret: the fields it belongs with. When one of them changes, a blank secret is refused (with the `moved` message) and must be typed again or cleared. For a premium emoji: the name field it is for. */
  bound_to: string[]
  /** The server's message for a blank secret after a field it belongs with changed; show it as a hint before saving. */
  moved: string | null
  /** Drawn under «تنظیمات پیشرفته». */
  advanced: boolean
  /** A choice's values and their labels, in order. */
  options: {
    value: string
    label: string
  }[]
  /** The field is shown (and read, and required if it is) only while each named earlier field holds one of these values: a switch as "true" or "false", a number as its digits. While hidden, its stored value is kept. */
  when: Record<string, string[]>
  /** Shown after a number, such as «ثانیه». */
  unit: string | null
  /** The smallest value of a number, an amount, or each item of a list. */
  min: number | null
  /** The largest value. */
  max: number | null
  /** Latin content (a host, a username), drawn left to right like numbers, secrets, emails, web addresses and paths. */
  ltr: boolean
  /** The value while nothing is stored; null for a secret. */
  default: string | number | boolean | number[] | null
}

/** A driver (a database, a mail transport, a panel connector, a payment gateway, a captcha) as the panels show it (`Descriptor::toArray()`): its key, label and description, and its form with every field described. */
export interface DriverDescription {
  /** The name config.php, a database row or a request uses for it. */
  key: string
  label: string
  description: string
  /** Short notes under the description, such as required versions and caveats. */
  notes: string[]
  fields: FieldDescription[]
  /** Extra facts specific to the driver's family. A database driver: `installable` (the installer offers it). A mail driver: `sender` (which address it can send from, as text). A payment gateway: `kind` (`instant`, settling at once like the wallet; `manual`, a card transfer whose receipt a person approves; or `online`, paid on the gateway's own page and confirmed by the gateway) and `builtin` (part of every shop; never added or deleted). A panel connector: `mark` (the two letters on its card), `vendor`, `docs_url` (its project's address), `inbounds` (services are sold on inbounds the owner picks; without it a server is sold whole), `link_rotation` («تغییر لینک»), `configs` (it gives a client's config links, so a server may deliver configs), only on a connector whose panels can serve no subscription links `no_links` (why, and what the owner does then, as one sentence), and only on one that can, true: `packages` (its panels sell fixed packages: plans pair with them, renewals buy them again), `add_days` (it adds days to a client on such a panel) and `credentials` (it gives a client's username and password, so a server may deliver them) (a server's own, as its settings shape them, are its `capabilities`). A migrator (another bot an import reads): `mark` and `vendor` (its project's address). A captcha driver has none. */
  traits: Record<string, string | number | boolean | (string | number | boolean)[] | null>
}

/** A driver's field values by name, as a screen shows them (`Form::present()`): the stored values, else the defaults. A secret is a SecretState, never the secret itself; «پنل سفارشی»'s recipe (`panel_recipe`) the CustomPanelRecipe kept. */
export type DriverValues = Record<string, string | number | boolean | number[] | SecretState | CustomPanelRecipe>

/** The database settings in config.php: the driver DB_CONNECTION names, the drivers the admin may pick (each described with its form), and the chosen driver's stored values. */
export interface DatabaseSettings {
  /** The chosen driver (`DriverDescription.key`) named in config.php. */
  driver: string
  /** The installable drivers, plus the one the shop runs on */
  drivers: DriverDescription[]
  values: DriverValues
}

/** The database settings as a form sends them (the installer's step, and the settings screen's save and test): the driver (one of `drivers`) and its form's fields by name, as typed. A secret left blank or out keeps the stored one while the address it was given for stays the same (the installer has nothing stored, so it is empty); `clear_<name>: true` empties it. One closed shape per driver. */
export type DatabaseRequest = DatabaseMysqlRequest | DatabaseSqliteRequest

/** MySQL or MariaDB: the server, the account, the database and an optional table prefix. */
export interface DatabaseMysqlRequest {
  opened?: OpenedSettings
  driver: 'mysql'
  host: string
  port: WholeNumberInput
  database: string
  username: string
  /** Left out or blank: the stored password stays, as long as the host, port and socket stay the same. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** Blank for none. */
  socket?: string
  /** Blank for none. */
  prefix?: string
}

/** SQLite: a database file. */
export interface DatabaseSqliteRequest {
  opened?: OpenedSettings
  driver: 'sqlite'
  /** The file's path, relative to the application folder or absolute; never under public/. */
  path: string
}

/** The installation's progress. The answer of `GET /api/install` and of every installer step. */
export interface InstallStatus {
  requirements: {
    name: string
    /** The installer's label for it */
    label: string
    ok: boolean
    /** Not needed to run the shop (only the panel's self-update needs it). Shown, but blocks nothing. */
    optional: boolean
  }[]
  /** Every non-optional requirement is met. */
  ready: boolean
  /** The database step's settings, and whether the database config.php names answers (not checked before the step has written one). */
  database: {
    /** The chosen driver (`DriverDescription.key`) named in config.php. */
    driver: string
    /** The installable drivers, plus the one the shop runs on */
    drivers: DriverDescription[]
    values: DriverValues
    connected: boolean
    /** Every table of database/schema.php exists with its indexes and keys, or the database is an older version's (`older`). */
    tables: boolean
    /** The version the database is at when it already holds a shop of an older version: no table is made, and its upgrades run from the update screen after the first sign-in. Null for a new database, or one at the running version. */
    older: string | null
    /** Why the database does not answer, for the admin */
    error: string | null
  }
  admin: {
    configured: boolean
    username: string
  }
  site: {
    name: string
    url: string
  }
  telegram: {
    configured: boolean
    username: string
  }
}

export interface InstallFinished {
  installed: boolean
}

/** The panel's login: a username of 2 to 64 letters, digits, `.`, `_`, `@` or `-`, and a password of at least 8 characters and at most 72 bytes, typed twice. */
export interface InstallAdminRequest {
  username: string
  /** As typed; spaces at either end are part of it. */
  password: string
  password_confirmation: string
}

/** The shop's name and public address (APP_NAME, APP_URL), and optionally the main bot's token, which is saved once Telegram confirms which bot it belongs to. */
export interface InstallSiteRequest {
  name: string
  /** An http(s) address, including any sub-folder. */
  url: string
  /** From @BotFather. Blank or left out to set it later on the settings screen. */
  token?: string
}

/** Who is signed in to a panel, and the shop the request worked in. On the owner's panel: the login from config.php and the shop the request named (`X-Shop`). On an agent's panel: their bot and its shop. */
export interface Session {
  /** The owner's login, or the agent's bot (@username). Their decisions are recorded under this name. */
  name: string
  shop: ShopRef
}

export interface SessionResponse {
  session: Session
}

export interface ShopsResponse {
  /** Every shop the owner may open, the main bot's first. */
  shops: ShopRef[]
}

/** A bot's shop: the main bot's, or an agent's. */
export interface ShopRef {
  /** The bot's id; 1 is the main bot. */
  id: number
  /** «فروشگاه اصلی» for the main bot; an agent's bot's title, or «نماینده: » and the agent's name while the agent has not connected a bot yet. */
  name: string
  /** The bot's username, without the @. */
  username: string | null
  /** `disabled`: an agent whose agency ended. The shop is kept, but its bot does not run. */
  status: 'active' | 'disabled'
  /** Why an agent's shop sells nothing new now (its bot, panel and services working on); null while it sells — always for the main shop. */
  selling_suspended: SellingSuspension | null
}

/** The owner's panel login (kept in config.php). */
export interface LoginRequest {
  username: string
  /** As typed; spaces at either end are part of it. */
  password: string
}

/** A new panel login: the current password, then the new login with the installer's rules (InstallAdminRequest). Leaving the password and its confirmation blank keeps the current password. A request that changes nothing is refused. */
export interface CredentialsRequest {
  current_password: string
  username: string
  /** As typed; spaces at either end are part of it. */
  password?: string
  password_confirmation?: string
}

/** A new panel login set without the old one: the recovery key from the host's files (`RecoveryKeyResponse.file`), then the login with the installer's rules (InstallAdminRequest). */
export interface RecoveryRequest {
  /** As written in the file; case and surrounding spaces do not matter. */
  key: string
  username: string
  /** As typed; spaces at either end are part of it. */
  password: string
  password_confirmation: string
}

export interface RecoveryKeyResponse {
  /** The key file, relative to the app folder: storage/recovery-key.txt. */
  file: string
  /** When the key expires: an hour after it was made. */
  expires_at: string
}

/** The code from the agent's one-time sign-in link (the main bot's «ورود به پنل»), read from the address's fragment (`#code=`). */
export interface AgentLinkRequest {
  code: string
  /** Sign in even if another agent is signed in in this browser; that session ends. Without it, such a request gets a 409 on `replace` and the link stays unused. */
  replace?: boolean
}

/** Each area's version number from the change feed. The owner's panel counts every shop's writes. An agent's panel and the website's admins count their own shop's writes and those made for every shop; the installation's areas (`servers`, `grants`, `migrations`) have one number for all, and `agency` counts the main shop's writes too, since the owner decides about an agent's shop there. An area nothing was written to yet is absent. */
export interface ChangesResponse {
  versions: {
    /** Customers, their wallets, their groups and the accounts merged into them. */
    users?: number
    /** The servers and their inbounds. The installation's: one number, whichever shop asks. */
    servers?: number
    /** Grants and their per-server parts. A running grant's cursor moves every second. The installation's: one number, whichever shop asks. */
    grants?: number
    /** Moves of a server's services to another server, their failures, and the old clients rescues left behind. One under way moves its cursor every second. The installation's: one number, whichever shop asks. */
    migrations?: number
    /** The plans, their categories and their server entries, and the servers the owner keeps from an agent's shop. */
    plans?: number
    /** The payment methods and their cards. */
    payment_methods?: number
    /** The orders, and the gifts that came with them. */
    orders?: number
    payments?: number
    subscriptions?: number
    /** The free test accounts given. */
    tests?: number
    /** Referral commissions, bonuses, rewards and alerts. */
    referrals?: number
    /** The agency's levels and requests, the agents' bots and their traffic. An agent's shop counts the main shop's writes here too: the owner's decisions about it are made there. */
    agency?: number
    /** The channels a customer must join. */
    channels?: number
    /** The broadcasts and their pins. */
    broadcasts?: number
    /** The report group, its topics and its queue. */
    reports?: number
    /** The premium emoji the bot has seen. */
    emoji?: number
    /** The support tickets and their messages. */
    tickets?: number
    /** The customers' reviews of the shop. */
    reviews?: number
    /** Gift codes, the lucky wheel's slices and spins, loyalty tiers, cashback rules, the nightly draws with their winners, and the offers of gifts that come with a purchase. */
    rewards?: number
    /** Discount codes and timed sales. A code's use count changes with orders. */
    discounts?: number
    /** Every setting: the bot's, the website's, the mini app's, the keyboards, the premium texts, the installation's (config.php too). A server's test terms move `servers`. */
    settings?: number
    /** «آموزش»: the devices, their guides and the guides' media. The bot moves it too when it keeps the Telegram file id of a file it sent the first time. */
    tutorials?: number
  }
}

/** An error in the panel's own code, reported by the page. It becomes one error line in the server log (with the app's version) and is stored nowhere else. Each part is truncated and stripped of secrets. A body over 16 KB is a 413; each user or address may send 20 reports in ten minutes and 100 a day (then a 429 with `Retry-After`). */
export interface ClientErrorRequest {
  /** `render`: a page failed to render (an error boundary or the router's error screen). `unhandled`: an error from a click handler or a promise that nothing handled. */
  kind: 'render' | 'unhandled'
  /** The error's name and message. */
  message: string
  /** The top of the error's stack. */
  stack?: string | null
  /** For a render failure: the React component stack. */
  component_stack?: string | null
  /** The panel address where it happened: its path and query, never the fragment (which may hold a sign-in code). */
  address: string
  /** The panel build: when `vite build` made it. */
  build: string
}

/** What waits for support: the sidebar's counts, and the first rows of the dashboard's attention card. */
export interface QueueCounts {
  /** Receipts waiting for review. */
  payments_to_review: number
  /** Paid orders not delivered because the delivery failed or stalled (the orders list's `stuck` tab). */
  stuck_orders: number
  /** Support tickets waiting for an answer (the tickets list's `open` tab). */
  open_tickets: number
  /** Reviews waiting for approval (the reviews list's `pending` tab). */
  pending_reviews: number
}

export interface QueuesResponse {
  queues: QueueCounts
}

export type UserStatus = 'active' | 'banned'

/** `admin`: a bot admin. They manage the shop from its bot's private chat («⚙️ مدیریت», /admin) — the owner's access in the main bot, the agent's in an agent's bot while the agency stands; their decisions under their own name, none about their own account —, can use /broadcast, are exempt from the bot's gates, and can use the website's admin API while the website lets admins in. Unrelated to the panel login. */
export type UserRole = 'customer' | 'admin'

/** A customer, as a row of the users table. (The panel login is not a customer.) */
export interface UserRow {
  id: number
  /** "first last" from Telegram, or as they signed up with; null when the account has none. */
  name: string | null
  /** Telegram handle without "@"; null when the account has none. */
  username: string | null
  /** Their Telegram user id; null for a customer who signed up on the website (the bot cannot message them). */
  telegram_id: number | null
  /** Their verified email, in lower case; null when they have none. */
  email: string | null
  /** In E.164 form, once shared with the bot. */
  phone: string | null
  /** `phone` is one the shop's phone rule does not take now — another country's, while only Iranian numbers count (`phone_iran_only`) —, so they are asked for another. False with no number, and for one the rule never asks: excused (`phone_exempt`), or managing the shop. */
  phone_refused: boolean
  /** Excused from the shop's phone rule: never asked for their phone number. */
  phone_exempt: boolean
  status: UserStatus
  role: UserRole
  /** Their wallet balance in Toman. Below zero is a debt: an agent's credit in use, or a debit by hand past the balance. */
  balance: string
  /** Their personal discount («تخفیف اختصاصی»): a percent off what they buy for themselves. It is one of the automatic discounts, of which the largest applies. 0 for none. */
  discount_percent: number
  counts: {
    orders: number
    subscriptions: number
    active_subscriptions: number
  }
  /** The customer groups they are in, in the groups' order. */
  groups: NamedRef[]
  /** Their loyalty tier («سطح وفاداری») now: the highest whose threshold what they spent reached. Null for none — no tier reached, a shop without tiers, or one who goes without the customers' perks (an agent, or in a «همکار» group, while «همکارها فقط با قیمت همکاری بخرند» is on). */
  loyalty: NamedRef | null
  created_at: string | null
  last_seen_at: string | null
}

/** The users table's sort keys: sign-up time (the default), last seen, balance (no ledger counts as 0), orders, active services. */
export type UserSort = 'joined' | 'last_seen' | 'balance' | 'orders' | 'services'

export interface UsersResponse {
  users: UserRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: UserSort
    dir: SortDirection
  }
}

export interface UserResponse {
  user: UserRow
}

/** One customer, as their page shows them. Their services, orders and payments come from those lists, filtered with `user=`. */
export interface UserDetailResponse {
  user: UserRow
  referral: CustomerReferral
  /** The customer as an agent of the main bot, as the agents list shows them (level and credit, their bot and its sales); null for anyone who is not an agent, and always in an agent's shop. */
  agency: AgentRow | null
  account: CustomerAccount
  loyalty: LoyaltyStanding
  /** Whether the one asking may credit or debit this customer's wallet (`POST /users/{id}/wallet`), whose it is counted: false for an admin's own wallet and, on the website's admin API, for an agent's, a Telegram account linked as the owner, or the agent's own account in their bot (the panels' to change); another admin's is true. On the website the `wallet` grant is asked too (`staff.grants`): offer the control only with both. */
  wallet_adjustable: boolean
}

/** The customer's website account, as support sees it: how they sign in, whether password sign-in has a second step, the signed-in devices, and the accounts merged into it. */
export interface CustomerAccount {
  /** Their verified email; null without one. */
  email: string | null
  /** They can sign in with a Google account. */
  google: boolean
  /** They can sign in with their email and a password. */
  has_password: boolean
  /** Password sign-in also asks for their authenticator app's code. */
  two_factor: boolean
  /** The number of devices signed in on the website (sessions not ended). */
  sessions: number
  /** The accounts merged into this one, newest first. */
  merges: CustomerMerge[]
}

/** An account merged into this customer's account (its row no longer exists): how it signed in, its mobile, its name, and when the customer merged them. Accounts are only merged by the customer, from the website. */
export interface CustomerMerge {
  /** Its former customer id. */
  merged_user_id: number
  merged: {
    /** Its Telegram user id; null for none. */
    telegram_id: number | null
    /** Its Telegram handle, without the @. */
    username: string | null
    email: string | null
    /** It could sign in with a Google account. */
    google: boolean
    /** Its verified mobile in E.164; null for none, and for a merge recorded before the shop kept it. */
    phone: string | null
    /** Its "first last" name; null without one. */
    name: string | null
  }
  created_at: string | null
}

export interface CustomerAccountResponse {
  account: CustomerAccount
}

/** Ban or unban a customer. */
export interface UserStatusRequest {
  status: UserStatus
}

/** Make a customer a bot admin, or take the role back. */
export interface UserRoleRequest {
  role: UserRole
}

/** A customer's personal discount («تخفیف اختصاصی»), until changed: a percent off everything they buy for themselves. */
export interface UserDiscountRequest {
  /** 0 to 100; 0 removes it. */
  percent: WholeNumberInput
}

export interface UserMessageRequest {
  /** Plain text, line breaks kept; 1 to 3,500 characters once trimmed, counted as Telegram counts them — an emoji is two (blank: 422). */
  text: string
}

export interface UserMessageResponse {
  delivery: Delivery
}

export interface UserPhoneExemptRequest {
  phone_exempt: boolean
}

/** The customer's groups: exactly the ones listed. An empty list removes them from all groups. */
export interface UserGroupsRequest {
  /** Group ids (`CustomerGroupRow.id`). */
  group_ids: number[]
}

/** A customer's referral details: who referred them, how many customers they referred, and what that earned them. */
export interface CustomerReferral {
  /** The customer whose link brought them; null if none. */
  referrer: UserRef | null
  /** How many customers their link brought. */
  referrals: number
  /** The total of the commissions credited to them, in Toman. A commission stays with whoever earned it, even if accounts were merged since. */
  earned: string
}

/** A customer group («گروه»), in the admin's order. A broadcast can target one. */
export interface CustomerGroupRow {
  id: number
  updated_at: SavedAt
  name: string
  /** Its members pay the plans' agent prices («قیمت نماینده»), as agents do (a «همکار» group). */
  agent_pricing: boolean
  /** A member's referrals join it too («زیرمجموعه‌ها هم عضو شوند»): whoever signs up through a member's referral link joins it then; a customer put in it — and every member, as the switch goes on — brings in the referrals they already have, and theirs, down the chain. Never one of the shop's admins or agents, and the chain stops at them; taking a customer out takes none of their referrals out. */
  with_referrals: boolean
  sort: number
  counts: {
    users: number
  }
  created_at: string | null
}

export interface CustomerGroupsResponse {
  groups: CustomerGroupRow[]
}

export interface CustomerGroupResponse {
  group: CustomerGroupRow
}

export interface CustomerGroupSavedResponse {
  group: CustomerGroupRow
  /** How many customers this save brought into the group: switching `with_referrals` on takes in its members' referrals, down the chain; 0 for any other save. */
  brought: number
}

/** A customer group to add or update. */
export interface CustomerGroupRequest {
  updated_at?: OpenedAt
  /** Unique within the shop. */
  name: string
  /** Its members pay the plans' agent prices. Left out: off for a new group, unchanged for an existing one. */
  agent_pricing?: boolean
  /** A member's referrals join it too (`CustomerGroupRow.with_referrals`). Left out: off for a new group, unchanged for an existing one. */
  with_referrals?: boolean
}

export type WalletTransactionType = 'credit' | 'debit'

/** One line of a customer's wallet ledger. */
export interface WalletTransactionRow {
  id: number
  type: WalletTransactionType
  amount: string
  balance_after: string
  description: string | null
  /** A wallet transfer's line («انتقال موجودی»): the other customer — whom the money went to (a debit) or came from (a credit). Null for every other line. */
  counterpart: UserRef | null
  /** Who added the line by hand: a panel user or a website admin (@username, tg:<id> or user#<id>). Anyone but the owner sees the owner's login as «پشتیبانی». Null for lines the shop wrote automatically. */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
}

export interface UserWalletResponse {
  user: UserRow
  transactions: WalletTransactionRow[]
}

export interface WalletAdjustmentResponse {
  user: UserRow
  transaction: WalletTransactionRow
  transactions: WalletTransactionRow[]
}

/** A manual credit or debit, with the line the customer sees in their ledger. A debit may take anyone's balance below zero: a debt, which their next top-ups pay off first, and nothing they may spend. A debt past 1,000,000,000 Toman is a 422 on `amount`. */
export interface WalletAdjustmentRequest {
  type: WalletTransactionType
  /** Whole Toman, above zero. */
  amount: AmountInput
  /** The ledger line, at most 190 characters. Blank for the default wording. */
  description?: string
  /** The balance the page showed the admin, as the API gave it (`balance`, "-20000.00" for a debt). Sent, the change is made at that balance alone: another one now is a 409 on `expected_balance` naming it («موجودی این کاربر از وقتی صفحه را دیدید عوض شده و الان …»), nothing written — read the wallet again and show it: a debit may leave a debt the page did not say. The same change sent again under its `Idempotency-Key` is still answered by the line it wrote. Left out or blank: at whatever the balance is. */
  expected_balance?: string
}

export type RangeDays = 7 | 30 | 90

export interface DashboardResponse {
  range: {
    days: RangeDays
    from: string
    to: string
  }
  generated_at: string
  kpis: {
    /** Money received, in Toman: paid payments not made from the wallet, plus refunded ones except wallet top-ups. */
    revenue: {
      value: string
      previous: string
      /** A day of the range on average, to a whole Toman. */
      average: string
    }
    orders: CountKpi
    new_users: CountKpi
    /** Active services, free test accounts aside. */
    active_subscriptions: number
    users_total: number
  }
  series: SeriesPoint[]
  /** What waits on support — the queues, `held_payments` and `servers_with_errors` —, then what waits on customers: `pending_orders` and `expiring_soon`. */
  attention: {
    /** Receipts waiting for review. */
    payments_to_review: number
    /** Paid orders not delivered because the delivery failed or stalled (the orders list's `stuck` tab). */
    stuck_orders: number
    /** Support tickets waiting for an answer (the tickets list's `open` tab). */
    open_tickets: number
    /** Reviews waiting for approval (the reviews list's `pending` tab). */
    pending_reviews: number
    /** Online payments held for support that support has not settled yet — still waiting, or held after their order closed (the payments list's `held` tab). */
    held_payments: number
    /** Servers whose panel failed its last check. Always 0 in an agent's shop. */
    servers_with_errors: number
    /** Orders waiting for the customer to pay. */
    pending_orders: number
    /** Active services ending within `expiring_days`, free test accounts aside. */
    expiring_soon: number
  }
  /** Set when an agent's shop has too little traffic to sell anything; null otherwise, and always null in the main shop. */
  traffic_shortage: TrafficShortage | null
  /** An agent's shop's terms of selling with the main shop (its end, its monthly minimum, a suspension), for the owner's panel and the agent's; always null in the main shop, and for the shop's admins on its website (`/admin/dashboard`). */
  agency_standing: AgencyStanding | null
  /** The "ending soon" window in days, the same as on the subscriptions screen. */
  expiring_days: number
  recent_orders: RecentOrder[]
  recent_users: RecentUser[]
}

export interface CountKpi {
  value: number
  previous: number
  /** A day of the range on average, to a tenth. */
  average: number
}

export interface SeriesPoint {
  date: string
  revenue: string
  orders: number
  users: number
}

export type OrderStatus = 'pending' | 'paid' | 'processing' | 'fulfilled' | 'cancelled' | 'failed' | 'refunded'

/** Which price a purchase or renewal was made at: `regular`, the plan's price (also used for every other order type); `first_purchase`, its first-purchase price («قیمت خرید اول», for a customer who had bought no service); `agent`, its agent price («قیمت نماینده», for an agent or a member of a group with agent prices); or `gift`, free (a prize, a service from a gift code, a referral reward or another order's gifts, or a free order support made by hand). */
export type OrderPricing = 'regular' | 'first_purchase' | 'agent' | 'gift'

/** What an order buys: a plan (`purchase`), a service's `renewal`, a `wallet_topup`, `traffic` for an agent's bot (main bot only), or `extra_traffic`, `extra_time` or `extra_devices` for an existing service — or a customer's month of `usage` («پرداخت به ازای مصرف»): the wallet charges of their usage services that month, gathered into one fulfilled order once it is over (its money was taken from the wallet as the traffic was used); never paid at a checkout, nor discounted. */
export type OrderType = 'purchase' | 'renewal' | 'wallet_topup' | 'traffic' | 'extra_traffic' | 'extra_time' | 'extra_devices' | 'usage'

export interface RecentOrder {
  id: number
  type: OrderType
  status: OrderStatus
  amount: string
  /** What it buys in words, as `OrderPackageName`: its plan's name (an extra's: its service's plan's), or a service the customer built as «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز»; null for any other order. */
  plan: string | null
  user: UserRef
  created_at: string | null
}

export interface RecentUser {
  id: number
  /** "first last" from Telegram, or as they signed up with; null when the account has none. */
  name: string | null
  /** Telegram handle without "@"; null when the account has none. */
  username: string | null
  /** Their Telegram user id; null for a customer who signed up on the website (the bot cannot message them). */
  telegram_id: number | null
  /** Their verified email, in lower case; null when they have none. */
  email: string | null
  balance: string
  created_at: string | null
}

/** How a bot runs. The main bot's mode applies to the whole installation: every bot gets updates the same way (all on webhooks, or all polling), and the main bot's token is in config.php. */
export interface BotRuntime {
  /** It has a token. */
  configured: boolean
  /** The shop's master switch (bot settings), whether or not the process is running. */
  enabled: boolean
  /** Its username, without the @; null while unknown. */
  username: string | null
  mode: BotMode
  last_update_at: string | null
}

/** How a bot gets its updates: `webhook` (Telegram calls it), `polling` (a `bot:poll` process with a fresh heartbeat), or `offline` (neither). */
export type BotMode = 'webhook' | 'polling' | 'offline'

/** The system's health: the version, PHP, the bots and the scheduler. Owner only. */
export interface SystemStatus {
  version: string
  php: string
  /** Whether this PHP release is free of the security holes PHP has closed in its branch (false for a release older than its branch's first without them, or a branch past PHP's support). While false the panel says so over every page, and an update is not installed. */
  php_safe: boolean
  /** The release of this PHP branch the shop asks for at least ("8.3.36"); for a branch past PHP's support, the oldest supported branch's. */
  php_required: string
  /** The bot of the shop the request names (the dashboard's shop): the main bot or an agent's. */
  bot: {
    /** The bot's id; 1 is the main bot. */
    id: number
    /** It has a token. */
    configured: boolean
    /** The shop's master switch (bot settings), whether or not the process is running. */
    enabled: boolean
    /** Its username, without the @; null while unknown. */
    username: string | null
    mode: BotMode
    last_update_at: string | null
  }
  main_bot: BotRuntime
  cron: {
    /** When the scheduler last ran; null when it never did. */
    last_run_at: string | null
    /** Whether the scheduler runs: false once its last run is 90 minutes old — the host's cron stopped —, or when it never ran. */
    running: boolean
    /** How many tasks it runs. */
    tasks: number
  }
}

export interface SystemResponse {
  system: SystemStatus
}

/** The result of setting or deleting the webhook for one bot. The message never contains a token or the webhook address's secret. */
export interface WebhookOutcome {
  bot: {
    /** The bot's id; 1 is the main bot. */
    id: number
    /** Its username, without the @; null while unknown. */
    username: string | null
  }
  done: boolean
  /** What happened, or why it failed. */
  message: string
}

export interface WebhooksResponse {
  /** Every running bot, the main one first. Empty while no bot has a token. */
  bots: WebhookOutcome[]
}

/** AmoBot's update status: the running version, the newest release on GitHub, and the current or last update. Only releases signed with the release key built into the app are installed. */
export interface UpdateStatus {
  /** The running version. */
  current: string
  /** The newest release, as last read; null when GitHub has none, or before the first check. */
  latest: ReleaseInfo | null
  /** When GitHub was last checked; null before the first check. */
  checked_at: string | null
  /** The newest release is newer than the running version, and no update is running or has just installed it. */
  available: boolean
  /** Why the shop cannot update itself (no release key, PHP without the sodium or zip extension, PHP not allowed to change the app's files, or a release without its signed files), with the alternative: a manual update (docs/Upgrading.md). Null when nothing blocks it. */
  blocker: string | null
  /** What is wrong, and the way out: the app's files are older than the database (an older version put in place by hand; the shop goes on meanwhile), or `storage/installed.lock` does not say the database's version (the shop is held until it does, and `run` is null). Null when they agree, and while an update is running. */
  mismatch: string | null
  /** The unique and foreign keys an update could not add to a table, since its rows already break them: which table lacks which and how many rows stand in the way, a line each. The shop goes on without them. Null when none is missing, and while an update is running. */
  missing_keys: string | null
  /** The current or last update; null when there is none. */
  run: UpdateRun | null
}

/** A release as GitHub lists it. */
export interface ReleaseInfo {
  /** Its version (the tag without the v). */
  version: string
  published_at: string | null
  /** Its release notes as plain text, line breaks kept, 125,000 characters at most. Never render them as HTML. */
  notes: string
  /** Whether `notes` are only the start of them, cut at the end of a paragraph or a list item: the whole is on its page (`url`). */
  notes_cut: boolean
  /** Its page on GitHub. */
  url: string
}

/** An update's step: `download` (fetch and verify the files), `extract` (unpack), `preflight` (check the host), `install`, then `done`, or `rolled_back` after a rollback. A failed install is rolled back automatically and stays at `install` with its error. */
export type UpdateStep = 'download' | 'extract' | 'preflight' | 'install' | 'done' | 'rolled_back'

export interface UpdateRun {
  /** The version being installed. */
  version: string
  /** The version running when it started; a rollback restores it. */
  from: string
  step: UpdateStep
  /** Progress of the current step, in percent; of an install, how far its longest database upgrade is (0 until one says). */
  progress: number
  /** Why the step last failed; null when nothing is wrong. */
  error: string | null
  /** It can still be cancelled: none of the app's files were replaced yet. */
  cancel: boolean
  /** It can be rolled back: it is installed, the replaced version is kept, and it did not change the database. */
  rollback: boolean
  /** When it was installed or rolled back; null while running. */
  finished_at: string | null
}

export interface UpdateResponse {
  update: UpdateStatus
}

export interface UpdateStartRequest {
  /** The newest release (`latest.version`). Updating to any other version is refused. */
  version: string
}

export type PaymentStatus = 'pending' | 'awaiting_review' | 'paid' | 'failed' | 'cancelled' | 'refunded'

/** How a gateway settles: `instant` (at once, like the wallet), `manual` (once a person, or the method's automatic approval window, accepts the receipt of a card transfer), or `online` (the customer pays on the gateway's own page, and the shop asks the gateway what came of it). */
export type GatewayKind = 'instant' | 'manual' | 'online'

/** A payment, as a row of the payments screen. */
export interface PaymentRow {
  id: number
  status: PaymentStatus
  amount: string
  /** Driver key ("manual", "wallet", "cubepay", "zarinpal", "atlaspay", "abangateway", "aqayepardakht", "variza", "bluepal", "rialit", "rikhtam", "nowpayments", "zibal", "nextpay", "bitpayir", "vandar", "payping", or "outside": money support took outside the shop for an order it made). */
  gateway: string
  /** The driver's name («کارت به کارت», «کیف پول», «CubePay»); null when the driver is no longer installed. */
  gateway_label: string | null
  /** How the driver settles; null when the driver is no longer installed. */
  kind: GatewayKind | null
  /** The payment method's label ("کارت به کارت (ملت)"). A method with payments is never deleted. */
  method: string
  /** What the customer was told to pay to: a card transfer's card, the one of its method's cards it was shown («6037 •••• •••• 1119 · holder · bank») — or «کارت در پیوی پشتیبانی داده شد» for one shown none, taken in support's private chat (`BotSettingsData.card_to_support`); for any other, its method's one line as it reads now (`PaymentMethodRow.summary`: a fee passed on to customers, a test mode, Variza's card, Rikhtam's coin, NOWPayments' dollar rate and coin); null when its method has none (the wallet, an online method with none of these). */
  summary: string | null
  /** The gateway's own id for the payment: the wallet's ledger line, or an online gateway's — CubePay: a card payment's authority, from when it was opened (a crypto one's, if any, once paid); Zarinpal: its authority, then its reference once paid; AtlasPay: its tracking code; AbanGateway: its invoice's id; AqayePardakht: its transaction's id; Variza: its payment link's slug; Bluepal: its track id; Rialit: its payment's token; Rikhtam: its crypto invoice's id; NOWPayments: its invoice's id, then the id of its payment that was paid; Zibal: its track id, then the bank's reference (`refNumber`) once paid; NextPay: its transaction's id (`trans_id`), then Shaparak's reference (`Shaparak_Ref_Id`) once paid; BitPay.ir: its payment's id (`id_get`), then its transaction's (`trans_id`) once paid; Vandar: its token, then its `transId` once paid; PayPing: its payment code, then the paid try's reference once paid. Null when it has none (a card transfer, an online payment its gateway would not open). */
  reference: string | null
  /** The note on its latest decision: why it failed or was cancelled (the admin's reason or note, the gateway's refusal, an online gateway's page closed unpaid — «مهلت پرداخت در درگاه تمام شد» —, or closed without its gateway ever asked, or with its gateway not answering whether it was paid — «مهلت پرداخت در درگاه تمام شد و درگاه جواب نداد؛ معلوم نیست پرداخت انجام شده است یا نه. …» —, one opened in its gateway's test mode closed once its method is live — «در حالت آزمایشی باز شده بود» —, a page that opens once replaced by a new one for the order — «صفحه تازه‌ای برای این سفارش باز شد؛ …»: asked of its gateway a while yet, settled should it confirm money paid on it, and given back by its gateway if not —, the order paid another way or left unpaid, or its service handed to another customer: «سرویس این سفارش به حساب دیگری منتقل شد»), a refund's note (also in `refund_note`), or on a payment `to_wallet` that its money went to the wallet. */
  description: string | null
  user: UserRef
  order: {
    /** The order it came with as a gift («هدیه همراه خرید»): a free service's own order. Null for any other. */
    gift_of: number | null
    /** A renewal whose period had not begun when a newer renewal was delivered: that renewal's order id — its days and traffic were taken off already and its money kept, unless support refunded it since (its `status` refunded: the money only, nothing changes on the service). Null for any other. */
    replaced_by: number | null
    /** The orders this renewal replaced (`replaced_by` this order), oldest first; empty for none. Refunding it leaves them replaced. */
    replaced: number[]
    /** The name of the plan the service had before this renewal changed it («پلن: A ← B»); null when unchanged, none, or the plan is gone. */
    plan_was: string | null
    id: number
    type: OrderType
    status: OrderStatus
    /** What it buys in words, as `OrderPackageName`: its plan's name (an extra's: its service's plan's), or a service the customer built as «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز»; null for any other order. */
    plan: string | null
    /** The server the order is on, by its name: the one a purchase was bought on; for a renewal or an extra, its service's server, as the orders screen shows it (`OrderRow.server`). Null for a top-up or an agent's traffic, and for a renewal or an extra once its service is deleted. */
    server: string | null
    /** The service it bought, renewed or extended; null for none, or once the service is deleted. */
    subscription_id: number | null
    /** The traffic it adds, in bytes: an agent's traffic, a service's extra traffic, or a built service's traffic; the traffic a `usage` order charges for; null otherwise. */
    traffic_bytes: number | null
    /** The days it adds to a service (extra time), or a built service's term; null otherwise. */
    days: number | null
    /** The devices it adds to a service's IP limit (extra devices), or a built service's limit; null otherwise. */
    devices: number | null
    /** Why its delivery failed; null unless it did. The owner sees the panel's full diagnosis, anyone else a short summary. */
    notes: string | null
    /** The total its discounts took off (the automatic one and the code's), in Toman; 0 for none. */
    discount_amount: string
    /** The discounts applied, the automatic one first. */
    discounts: DiscountLine[]
    /** The discount code used; it counts as one of the code's uses unless the order is cancelled. Null for none. */
    discount_code: OrderDiscountCode | null
  }
  /** The customer's receipt, always a picture: sent in the bot (which accepts only pictures) or uploaded on the website. Null until sent. `GET …/receipt` serves either. */
  receipt: {
    name: string | null
    note: string | null
    sent_at: string | null
  } | null
  /** Another payment of the shop the very same receipt picture was sent for (a paid one first, else the first): one transfer may be claimed twice, so neither is ever approved by its review window. The same Telegram photo, or the same uploaded file; a copy saved again or cropped is not found. Null for none. */
  same_receipt: number | null
  auto_approved: boolean
  /** Who decided it by hand — or who of support gave the transaction id an online payment was settled by (`POST …/transaction`): the agent's @bot, a bot admin's @username, tg:<id> or user#<id> (in the report group or on the website), or the owner's login, which anyone but the owner sees as «پشتیبانی». */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  refund_note: string | null
  paid_at: string | null
  /** An online payment's page on its gateway: until when it takes money — the gateway's own end, or the time the shop keeps its page when the gateway gives none. Null for any other payment, and for one its gateway would not open. */
  link_expires_at: string | null
  /** An online payment: when the shop last looked at it — asked its gateway what came of it, or found it had nothing to ask with — on its callback, the customer's question, «استعلام از درگاه» (`POST …/check`), or the scheduler every few minutes by default while it is open. Null until then. */
  checked_at: string | null
  /** Paid after its order had closed (paid another way, cancelled or expired): the online gateway took the money when the order no longer waited for it, so it went to the customer's wallet («پرداخت آنلاین #12 پس از بسته شدن سفارش #7») and `description` says so. Or its order was refused at its delivery by the shop's own rule — a renewal overtaken (`not_renewed`), no longer a first purchase, its service handed to another customer —, whatever paid it, `description` saying which. It paid nothing of the order: it is neither retried nor refunded here. */
  to_wallet: boolean
  /** A renewal's payment whose money went to the customer's wallet (`to_wallet` too) because another renewal of the service was delivered after its checkout was drawn and the checkout had not shown it: its order is cancelled and nothing was delivered for it — no delivery to retry, no refund to give. */
  not_renewed: boolean
  /** An online payment held for support: its gateway took money on it that does not fit — for another order or amount, or less than asked that the customer accepted (AtlasPay) —, would not verify it for another amount or would not say whether it had (the shop never verified it: its money may go back to the payer), kept money on it unsettled for two days (by default) after its page closed, closed it or gave its money back after saying money had come in on it (held at once), named payments in its webhooks or in the customer's returns it could not say what came of by then, or its driver is no longer installed. `description` says why, and whether the gateway confirmed it. It is never asked about again, and only «لغو پرداخت» is offered here, once support has settled it with the customer at the gateway; while it is still waiting (pending, or failed with its page), its order never expires and nothing of it is paid any other way — cancelled, it holds nothing. One held after its order had closed (dropped unpaid, or paid another way: `status` already `cancelled`, no `reviewer`) is listed in the `held` tab and counted on the dashboard until support presses «لغو پرداخت» (`actions.cancel`): that writes support's name on it, and nothing else moves. */
  held: boolean
  created_at: string | null
  /** Which operations its current state allows (the server decides). */
  actions: {
    approve: boolean
    reject: boolean
    cancel: boolean
    remind: boolean
    retry: boolean
    /** Refund it (`POST …/refund`): a paid payment whose order's delivery is not under way and not counted by a prorated refund — one delivered while what it gave can be taken back. False for a delivered renewal or extra of a service on a server that sells fixed packages (a package panel's), whose take-back is refused: a refund there is a 422 «این سرور پکیجی است؛ تمدید یا افزودنی روی آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد. …» — delete the service and refund its purchase, or credit the wallet by hand. */
    refund: boolean
    /** Ask its online gateway what came of it (`POST …/check`): an online payment opened on its gateway and not paid — pending, its page closed, or cancelled. */
    check: boolean
    /** Give its gateway the transaction id its panel shows (`POST …/transaction`): one `check` is offered for, of a gateway that takes such an id (BitPay.ir). */
    transaction: boolean
    /** Attach a deposit Rikhtam holds to it (`GET`/`POST …/rikhtam`): a payment that may be approved, in a shop whose Rikhtam is connected. Refused as an approval is (on the website, a receipt in review first). */
    rikhtam: boolean
  }
  /** The currency its gateway was asked in when it is not Toman (NOWPayments' USD); null for Toman. `amount` is always the order's Toman. */
  currency: CurrencyCode | null
  /** What the gateway was asked in `currency` (decimal text at its scale): the order's exact price in it, or its Toman at `currency_rate`; null for Toman. */
  currency_amount: string | null
  /** The Toman per unit of `currency` (without the owner's markup) the payment was converted at — or, for the order's exact price in it, what that price was worth: money it brings back (a late payment or a renewal not delivered credited to the wallet, a refund) is never more than `currency_amount` at this rate, nor more than `amount`. Null for Toman. */
  currency_rate: string | null
  /** What the payment was worth in Toman: its `amount` for Toman, or `currency_amount` at `currency_rate` (never above `amount`) — what a refund, a credit to the wallet, cashback and commission are counted from, and what the shop's takings count. */
  worth: string
  /** The cashback its order earned (Rewards), which a refund of this payment takes back first (`refund_amount`). Null for none. */
  cashback: string | null
  /** What a refund of this payment would do with the gifts its order came with («هدیه همراه خرید»). Null for an order with none, and for a payment that is not paid. */
  gifts: PaymentGifts | null
  /** What a refund of this payment would put in its customer's wallet, in Toman, as the refund itself works it out: `worth` less `cashback` and `gifts.wallet`, never below 0; 0 for a wallet top-up, whose money support gives back outside the shop. Null for a payment with none to give: not paid (refunded since, too), or gone to the wallet already (`to_wallet`). Whether it may be refunded now is `actions.refund`. */
  refund_amount: string | null
  /** Names what a refund would do now — whether its order is delivered, `refund_amount`, `gifts`, `commission_back`: send it back with the refund (`RefundRequest.refund_fingerprint`), which is refused once it would do otherwise. Null where `refund_amount` is. */
  refund_fingerprint: string | null
  /** The commission the top-up earned its customer's referrer, in Toman, which its refund takes back out of the referrer's wallet — and is refused once the referrer spent it. Null for none: nobody's commission, a payment that is not paid, or any other order's, whose refund leaves its commission. */
  commission_back: string | null
}

/** What a refund would do with an order's gifts, for its confirmation: the wallet credit they gave comes off what goes back; a free service is deleted and a discount code switched off; days, traffic and devices go with the service; one not given yet never is. What a code used took off, and a free service paid for since or handed to another customer, stand. A prorated refund (`SubscriptionRefundQuote.gifts`) leaves every free service and code standing. */
export interface PaymentGifts {
  /** The wallet credit they gave, in Toman: the refund gives this much less. */
  wallet: string
  items: PaymentGift[]
}

export interface PaymentGift {
  /** The order's gift. */
  id: number
  /** Null for a lucky box not drawn yet. */
  kind: GiftKind | null
  /** What it gave, in Persian (Toman in full), or its offer's name for a lucky box not drawn yet. */
  words: string
  /** Whether the customer has it. False for one still to be given: with `back`, it never is — nothing of it is taken back. */
  given: boolean
  /** Whether the refund leaves the customer without it: taken back (`given`), or never given. */
  back: boolean
  /** Days, traffic or devices of a renewal a newer one replaced: they went off the service then, so this refund takes nothing of them from it. */
  replaced: boolean
  /** Why it stands, in Persian — or, with `back`, that a free service was deleted since («دیگر نیست»): nothing of it is left to take. Null for any other taken back or never given. */
  why: string | null
}

/** The payments list's sort keys: creation time (the default) or amount. */
export type PaymentSort = 'created' | 'amount'

export interface PaymentsResponse {
  payments: PaymentRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: PaymentSort
    dir: SortDirection
    /** The moment the list was read, by the server's clock: `until` of the first `POST /payments/dismiss` of `all`, so it takes no receipt sent since. */
    as_of: string
    /** Receipts waiting for review, regardless of the filters. */
    awaiting_review: number
    /** Online payments held for support that support has not settled yet — still waiting, or held after their order closed (the `held` tab) —, regardless of the filters. */
    held: number
    /** How many of the listed payments (tab, search and dates) are paid. */
    paid: number
    /** Their total, in Toman. */
    paid_amount: string
  }
}

export interface PaymentResponse {
  payment: PaymentRow
}

/** What happened to a notice the bot sent a customer: `told` (delivered in Telegram); `emailed` (Telegram could not reach them, because they have no Telegram account or blocked the bot, so it was emailed); `turned_away` (they blocked the bot or their account is gone, and no email went); `unreachable` (Telegram, or the mail server for an email, could not be reached); `unsure` (Telegram took the call and never answered: it may have arrived, so ask before you send it again); `refused` (Telegram refused it); `no_telegram` (no Telegram account and no email went, so nothing was sent). Either way the notice is kept for their website. */
export type Delivery = 'told' | 'emailed' | 'turned_away' | 'unreachable' | 'unsure' | 'refused' | 'no_telegram'

export interface ReminderResponse {
  payment: PaymentRow
  delivery: Delivery
}

/** What an online gateway said of a payment: `paid` (the money came in — the payment is paid, into its order or, the order closed, the wallet), `waiting` (nothing yet, and its page still takes money), `closed` (its page closed with nothing paid: the payment failed). */
export type OnlineState = 'paid' | 'waiting' | 'closed'

export interface PaymentCheckResponse {
  payment: PaymentRow
  state: OnlineState
  /** Whether the gateway was asked at all: false when the shop had nothing to ask it with (no customer's return named anything on the payment, for a gateway that answers only with that) — `state` then is no word of the gateway's. */
  asked: boolean
}

export interface PaymentTransactionRequest {
  /** The transaction id as the gateway's panel shows it for this payment (Persian digits are read as digits). */
  transaction: string
}

/** Which receipts waiting for review to reject: the payments `ids` names, or `all` of them. One of the two; with `note`, support's note to each customer (at most 300 characters; blank for none). */
export interface DismissReceiptsRequest {
  /** Payment ids, at most 100. Those no longer waiting for review are skipped. */
  ids?: number[]
  /** True for every receipt waiting for review that had come by `until`, the oldest first — at most 100 a request (`left` says how many of them still wait). */
  all?: boolean
  /** With `all`: the `meta.as_of` of the list the admin saw (`GET /payments`), then each answer's `until`, so no round takes a receipt sent since. Left out, now; never later than now. */
  until?: string
  note?: string
}

export interface DismissReceiptsResponse {
  /** How many receipts were rejected. */
  dismissed: number
  /** How many named were not: no longer waiting for review (decided meanwhile), or not found. */
  skipped: number
  /** How many receipts still wait for review in the shop — with `all`, of those that had come by `until`. */
  left: number
  /** With `all`: the moment the run is held to — send it back with the next round. Null for `ids`. */
  until: string | null
}

/** An order, as a row of the orders screen: what the customer asked for, and how far it got. */
export interface OrderRow {
  /** A renewal whose period had not begun when a newer renewal of the service was delivered: that renewal's order id. Its days and traffic were taken off and its money kept (it is no refund) — unless support refunded it since (`status` refunded: the money only, nothing changes on the service). Null for any other. */
  replaced_by: number | null
  /** The orders this renewal replaced (`replaced_by` this order), oldest first; empty for none. */
  replaced: number[]
  /** The plan the service had before this renewal put it on its plan («پلن: A ← B»); null when it kept its plan, had none, or the plan is gone. */
  plan_was: {
    id: number
    name: string
  } | null
  id: number
  type: OrderType
  status: OrderStatus
  /** Its whole price, in Toman. */
  amount: string
  /** The share of `amount` a service's delete gave back (`refund_amount` of `POST /subscriptions/{id}/delete`), in Toman; 0 for none. `amount` less this is what the order kept, as the list's `sold_amount` counts it. */
  refunded_amount: string
  pricing: OrderPricing
  /** The total its discounts took off (the automatic one and the code's), in Toman; 0 for none. */
  discount_amount: string
  /** The discounts applied, the automatic one first. */
  discounts: DiscountLine[]
  /** The discount code used; it counts as one of the code's uses unless the order is cancelled. Null for none. */
  discount_code: OrderDiscountCode | null
  /** The gifts it was promised as it was made («هدیه همراه خرید»), each with what became of it; empty for none. */
  gifts: OrderGift[]
  /** The order it came with as a gift: a free service's own order (`OrderGift.order_id` of a gift of that one). Null for any other. */
  gift_of: number | null
  user: UserRef
  /** The plan of a purchase or renewal; for extras, the service's plan. Null for a top-up, an agent's traffic, a service the customer built and an extra of a service without a plan. A plan an order names is never deleted (`DELETE /plans/{id}` refuses it). */
  plan: NamedRef | null
  package_name: OrderPackageName
  /** How a renewal adds its package (a renewal from before renewal methods, `extend`); null for any other order. */
  renewal_method: RenewalMethod | null
  /** The server the customer chose; for a renewal or extras, the service's server. Null for a top-up or an agent's traffic, and for a renewal or an extra once its service is deleted. */
  server: NamedRef | null
  /** The service it bought, renewed or extended; null for a top-up, or once the service was deleted. */
  subscription: {
    id: number
    name: string
    status: SubscriptionStatus
  } | null
  /** The traffic it adds, in bytes: an agent's traffic, a service's extra traffic, or a built service's traffic; the traffic a `usage` order charges for; null otherwise. */
  traffic_bytes: number | null
  /** The days it adds to a service (extra time), or a built service's term; null otherwise. */
  days: number | null
  /** The devices it adds to a service's IP limit (extra devices), or a built service's limit; null otherwise. */
  devices: number | null
  /** Why it failed or was cancelled. For a failed delivery, the owner sees the panel's full diagnosis; anyone else (an agent, a website admin) a short summary. On a delivered order, null for anyone but the owner, who reads what it was delivered without, if anything (a server delivering «لینک اشتراک و کانفیگ» whose panel gave no configs). */
  notes: string | null
  /** An order support made by hand for the customer (`POST /users/{id}/orders`): who, how it was paid and their note. Null for an order the customer made. */
  manual: OrderManual | null
  /** The payment attempts, newest first. */
  payments: OrderPayment[]
  paid_at: string | null
  fulfilled_at: string | null
  created_at: string | null
  actions: {
    retry: boolean
    cancel: boolean
  }
  /** What the order came to in currencies other than Toman where its price was written exactly in them (its plan's `price_currency` and `fixed_prices`, an extras list's or the builder's currency), by code, after its discounts took the same share; a payment in one of them is asked exactly that. Empty for none: a payment in another currency is the Toman `amount` at that currency's pricing rate. */
  priced: Record<string, string>
}

/** A reference by id and name: a plan, a server, a customer group, or a service by its client's name on its panel. */
export interface NamedRef {
  id: number
  name: string
}

export interface OrderPayment {
  id: number
  status: PaymentStatus
  amount: string
  /** Driver key ("manual", "wallet", "cubepay", "zarinpal", "atlaspay", "abangateway", "aqayepardakht", "variza", "bluepal", "rialit", "rikhtam", "nowpayments", "zibal", "nextpay", "bitpayir", "vandar", "payping", or "outside": money support took outside the shop for an order it made). */
  gateway: string
  /** The payment method's label. A method with payments is never deleted. */
  method: string
  paid_at: string | null
  /** Paid on its online gateway after the order had closed: its money went to the customer's wallet, and it paid nothing of the order (`PaymentRow.to_wallet`). */
  to_wallet: boolean
  /** An online payment held for support: its gateway took money on it that does not fit or would not verify it, kept it unsettled, or closed it or gave it back after saying money had come in (`PaymentRow.held`). */
  held: boolean
  created_at: string | null
}

/** The orders list's sort keys: creation time (the default) or amount. */
export type OrderSort = 'created' | 'amount'

export interface OrdersResponse {
  orders: OrderRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: OrderSort
    dir: SortDirection
    /** Stuck orders (paid but not delivered), regardless of the filters. */
    stuck: number
    /** How many of the listed orders (tab, type, search and dates) are sales: paid and not given back — paid, being delivered, delivered, or failed and waiting for a retry —, as the daily report and loyalty count them. */
    sold: number
    /** What they kept, in Toman: each order's amount less the share a service's delete gave back of it (`refund_amount` of `POST /subscriptions/{id}/delete`). An order's own `amount` is its whole price, and that share its `refunded_amount`. */
    sold_amount: string
  }
}

export interface OrderResponse {
  order: OrderRow
}

/** How an order support makes by hand is paid: `free` (a gift: no price, no purchase of the customer's), `wallet` (support's amount charged to the customer's wallet) or `outside` (support's amount taken outside the shop, cash or another card: the shop's takings). */
export type ManualPayment = 'free' | 'wallet' | 'outside'

/** An order support made by hand for its customer. */
export interface OrderManual {
  /** Who made it: the panel login, or an admin's @username / tg:<id> (the owner's login reads «پشتیبانی» to anyone but the owner). */
  by: string | null
  /** The name of the bot admin `by` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, and a handle no admin of the shop has now. */
  by_name: string | null
  payment: ManualPayment
  /** Support's note on it; null for none. */
  note: string | null
}

/** An order support makes for a customer by hand: a plan (`plan_id`), or — without one — a service of support's own numbers (`traffic_gb`, `days`, `devices`, each required then), on `server_id`, paid as `payment` says. */
export interface ManualOrderRequest {
  /** A plan of the shop, switched on or off; left out or null for support's own numbers. */
  plan_id?: number | null
  /** Required for a `usage` plan («پرداخت به ازای مصرف»), ignored for any other order: the price per GB the screen showed whoever makes the order, in Toman — the plan's `gb_price` —, since the customer's wallet will pay it for every GB. Left out (a client that does not know those plans reads one as free and unlimited), or another than it is now: a 422 on `expected_gb_price` saying the price now, with nothing made. A request repeated with its `Idempotency-Key` is answered by its order. */
  expected_gb_price?: AmountInput | null
  /** Whole gigabytes, 0 (unlimited) to 10000. Not in an agent's shop: 0, or more than the agent has left. */
  traffic_gb?: WholeNumberInput
  /** Whole days from the first connection, 0 (never ends) to 365. */
  days?: WholeNumberInput
  /** Devices at once, 0 (unlimited) to 100. */
  devices?: WholeNumberInput
  /** The server: one of the plan's that can deliver it now, or for support's own numbers any that can take a client now. */
  server_id: number
  /** The service's name on its panel («نام کاربری سرویس»): 3 to 32 Latin letters, digits, `_` and `-`, one the server's panel takes and no service there has. Blank for the shop's pattern. */
  client_name?: string
  payment: ManualPayment
  /** Whole Toman above zero, at most 100,000,000, for `wallet` and `outside`; ignored for `free`. */
  amount?: AmountInput
  /** Support's note, kept on the order and said in the report group; at most 300 characters. */
  note?: string
  /** Whether the order gets the shop's gifts that hold for it («هدیه همراه خرید»); left out, true. A `free` order and one of support's own numbers get none. */
  with_gifts?: boolean
  /** The gifts picked where an offer lets the customer choose one (`PurchaseGift.mode` `choice`), by their ids (`PurchaseGiftItem.id`), one of each offer; an offer with none picked gives its first. Ignored without gifts (`with_gifts` false). */
  gift_picks?: number[]
  /** The `gifts_key` of the gifts the screen showed (`GET /users/{id}/orders/gifts` at this plan, server and amount): others now are a 409 on `expected_gifts`, nothing made. Left out, the order gets what holds as it is made. Ignored for an order that gets none. */
  expected_gifts?: string | null
}

/** What one offer («هدیه همراه خرید») gives an order made by hand. */
export interface ManualOrderGiftOffer {
  offer_id: number
  name: string
  mode: GiftMode
  /** The gifts the order can be given, in the offer's order; what its plan, server or amount cannot take is left out. */
  gifts: ManualOrderGift[]
}

export interface ManualOrderGift {
  /** What `gift_picks` names it by (`PurchaseGiftItem.id`). */
  id: number
  /** In an agent's shop `traffic` and `service` come out of the agent's traffic too, with the order's own. */
  kind: GiftKind
  /** It in words, a percent as what it comes to: «۳ گیگابایت حجم اضافه». */
  words: string
  /** Of a `choice`, the one given as things are: the one picked, else the first. False in any other mode. */
  picked: boolean
}

export interface ManualOrderGiftsResponse {
  /** The offers that give the order something, all together; empty for none. */
  gifts: ManualOrderGiftOffer[]
  /** What names those gifts, none too: `expected_gifts` of the order. */
  gifts_key: string
}

export interface ManualOrderResponse {
  order: OrderRow
  /** The service it made; null while its delivery failed. */
  subscription: SubscriptionRow | null
}

export type SubscriptionStatus = 'active' | 'expired' | 'disabled' | 'deleted'

/** A service, as a row of the subscriptions screen: a client on a panel, as last read from it. */
export interface SubscriptionRow {
  id: number
  status: SubscriptionStatus
  /** The client's name on the panel ("amir_2", "USER_7"). */
  name: string
  /** The client's subscription link, as the shop keeps it — a deleted service's too, which works no more. Null when its panel gave none (a server that delivers configs alone may serve no links). */
  link: string | null
  /** The client's config links (vless://, vmess:// …, as its panel gives them), as last read: on creation, support's «به‌روزرسانی از پنل» (`POST …/sync`; never the scheduled sync), a move, a new link, or the customer's own read. Null until read — a server delivering the link alone never reads them, and one delivering the link and configs may hand a service over with none read yet —; empty when its panel gave none. */
  configs: string[] | null
  /** The username and password its customer signs in with (a server delivering `credentials` or `subscription_credentials`), as last read from its panel — on creation and whenever a change or support's «به‌روزرسانی از پنل» reads it — and kept encrypted: a gone service's too, and those kept on a server whose delivery no longer hands them over. Null while none were read (a connector that gives none, `credentials` not among its traits). */
  credentials: ServiceCredentials | null
  /** What its server hands its customer now («تحویل سرویس», the server's `delivery`): the link, the configs, both, the username and password, or the link and the username and password. */
  delivery: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** A free test account («اکانت تست»): no plan, never renewed, never counted as ending soon (`expiring_soon`); removed by the tests' own rule (`removes_at`). */
  is_test: boolean
  /** When the customer added it by sending its link («افزودن سرویس با لینک», `claim_enabled`): a client made by hand on its panel. Null for any other service. Such a service has no plan until a renewal on one the customer picks, sold on its server (a renewal with a package built leaves it without). */
  claimed_at: string | null
  user: UserRef
  /** Null for a service without a plan — a test account, a service added by its link (`claimed_at`) or built by the customer («سرویس دلخواه»), until a renewal on a plan; one renewed with a package built stays so. A plan a service names is never deleted (`DELETE /plans/{id}` refuses it). */
  plan: NamedRef | null
  server: NamedRef
  /** In bytes; a limit of 0 means unlimited. */
  traffic: {
    limit: number
    used: number
  }
  /** Devices allowed at once; 0 means unlimited. */
  ip_limit: number
  /** The term in whole days, rounded up; 0 only when it never expires. `duration_hours` is exact. */
  duration_days: number
  /** The term in hours, counted from the first connection; 0 never expires. */
  duration_hours: number
  /** The customer's auto-renewal («تمدید خودکار»): renewed from their wallet before the deadline. */
  auto_renew: boolean
  /** A renewal queued after the current period (unused traffic of the current period is not carried over): when it starts, and the most traffic left then, in bytes. Null while no traffic cap waits for it — a renewal may still have queued its device limit alone (`next_devices`). */
  next_period: {
    starts_at: string
    traffic: number
  } | null
  /** A renewal's device limit queued after the current period: a running service renewed by `extend` or `reset_traffic` keeps the devices it has (extra devices bought included) until the period in use ends, and has the renewal's from then. Null while the limit stays as `ip_limit` says. */
  next_devices: NextDevices | null
  /** When the first connection started the term; null until then. */
  starts_at: string | null
  /** Null while waiting for the first connection, or without a term. */
  expires_at: string | null
  /** Active, no free test account, and ending within the list's `meta.expiring_days`. */
  expiring_soon: boolean
  /** When the panel was last read for it; the numbers are from then. */
  last_synced_at: string | null
  disabled_at: string | null
  /** When it ended: the deadline it passed, or when the shop found its traffic used up or its client gone from the panel. Null while it runs, and past a deadline until the shop next reads its panel. */
  ended_at: string | null
  /** When the shop removes it from its panel and the shop by itself, by its rules now: `expired_cleanup_hours` after it ended while `expired_cleanup` is on; a test, while `test_cleanup` is on, `test_cleanup_hours` after it ended — or, never connected, `test_unused_days` after it was made. Null when no rule removes it: it runs (a test never connected aside), it is switched off, or the rule is off. A service the wallet pays as it is used (`meter`) has it while its customer's wallet keeps it switched off (`meter.state` `off_for_balance`) and `payg_delete_after_days` is above 0: that many days after the wallet switched it off — time it was paused never counts. A moment already past: it goes at the next check (every 15 minutes by default, one the wallet switched off every 5: «زمان‌بندی کارها»), unless an order of it is still open. */
  removes_at: string | null
  created_at: string | null
  /** A service the wallet pays as it is used («پرداخت به ازای مصرف»): its meter. Null for any other service. Such a service has no quota (`traffic.limit` 0) and no end; it stays `active` while switched off for the wallet (`meter.off_at`), and `extend` and `transfer` are never allowed. */
  meter: SubscriptionMeter | null
  /** A move of it to another server was cut short and nobody could finish it yet: its client may be on that server alone. While that server does not answer, or has no such client, a move with `leave_previous` may be to its own server (`server`) too: its client is made anew there. */
  move_cut_short: boolean
  /** Which operations its current state allows (the server decides). */
  actions: {
    sync: boolean
    disable: boolean
    enable: boolean
    move: boolean
    /** Handing it to another customer («انتقال سرویس»): anything but a free test account or a service gone from its panel. */
    transfer: boolean
    delete: boolean
    /** Adding days and traffic: for an active service with an end date or a quota. */
    extend: boolean
  }
}

/** The meter of a service the wallet pays as it is used («پرداخت به ازای مصرف»), in the words its customer reads it (`StoreServiceMeter`): what it used is read from its panel every minute by default («خواندن مصرف و برداشت از کیف پول» in «زمان‌بندی کارها») and charged to its customer's wallet at `gb_price` — the wallet may go below zero by what was used between two readings. While the wallet cannot pay (at or below the shop's `payg_stop_balance`; in an agent's shop, also while the agent's traffic is used up) it is switched off on its panel, never deleted, and on again once topped up. Its charges are listed by `GET /subscriptions/{id}/usage-charges`. */
export interface SubscriptionMeter {
  /** `running` — on, the wallet paying for it; `off_for_balance` («خاموش به‌خاطر موجودی») — switched off as the wallet pays for it no more: a top-up switches it on again within a minute or so (one that leaves the wallet a little above where it stops may not: it is switched on only above that by the least charge); `paused` — switched off while the wallet would pay for it: in an agent's shop out of the agent's traffic, or just topped up — switched on again by itself; `disabled` — switched off by support (`status` `disabled`), whatever the wallet: «فعال کردن دوباره» (`enable`) switches it on, never a top-up. `status` stays `active` while it is off for the wallet. */
  state: 'running' | 'off_for_balance' | 'paused' | 'disabled'
  /** While `paused`: the agent's traffic of its shop is used up (at or below zero) — what keeps it off, whatever its customer's wallet; it is switched on once the agent buys traffic. False otherwise, and always in the main shop. */
  pool_out: boolean
  /** «مصرف تا الان»: what it used since it was made, in bytes — charged, and not yet (`unbilled_bytes`). Its panel's own count (`traffic.used`) may differ: it may start afresh, and what it read before the service was made is not this service's. */
  used_bytes: number
  /** Of `used_bytes`, what is not charged yet: it waits for the next charge (at least the shop's least charge, or a day after the last), and less than a Toman of it stays for the one after. */
  unbilled_bytes: number
  /** «هزینه تا الان»: the Toman charged to the wallet for it in all. */
  spent: string
  /** «قیمت هر گیگابایت»: what each GB it uses is charged now, in Toman — its plan's `gb_price` as last worked out (while its currency's rate is not usable, the last one stands), else the price it was last charged at; null when neither is known (nothing is charged then). */
  gb_price: string | null
  /** Since when it is switched off for the wallet (`off_for_balance` or `paused`); null while it is not. */
  off_at: string | null
  /** Whether its client is switched off on its panel, as the panel last took it: true with `off_at` null for a moment after a top-up (switched on at the meter's next run), false with `off_at` set while its panel has not taken the switch yet (tried again every run). */
  panel_off: boolean
  /** When the wallet was last charged for it; null before its first charge. */
  charged_at: string | null
}

/** One wallet charge of a service the wallet pays as it is used: the traffic it charged for, the Toman, and the price per GB it was charged at; in an agent's shop, the agent's traffic it drew too — or that alone, `bytes` and `amount` 0: no charge to the customer (what the service used that came to no Toman yet, as the agent's traffic ran out). A customer's charges of a month are gathered into one `usage` order once the month is over (`order_id`). */
export interface UsageChargeRow {
  id: number
  /** The traffic charged for; 0 where only the agent's traffic was drawn (`pool_bytes`). */
  bytes: number
  /** Toman taken from the wallet; 0 where only the agent's traffic was drawn. */
  amount: string
  /** Toman per GB it was charged at. */
  gb_price: string
  /** The agent's traffic it drew, in an agent's shop; 0 in the main shop. */
  pool_bytes: number
  /** The month's `usage` order that gathered it; null until the month is over, or the customer's last such service is deleted. */
  order_id: number | null
  created_at: string
}

export interface UsageChargesResponse {
  charges: UsageChargeRow[]
  meta: PageMeta
}

/** The username and password a customer signs in with on a panel that hands them over (an SSH or OpenVPN account, an app login): as the panel gave them, or as the shop made them (a «پنل سفارشی» recipe's `secret`, the one sent kept). A part the panel never gave is null; a read that leaves one out keeps the one kept. */
export interface ServiceCredentials {
  username: string | null
  password: string | null
}

/** Days and traffic to add to one service («افزایش زمان و حجم»), as a grant adds them. At least one amount must be above zero; days only for a service with an end date, traffic only for one with a quota. In an agent's shop the traffic is taken from the agent's bot (refused on `traffic_gb` when it is short); days cost nothing. */
export interface SubscriptionExtensionRequest {
  /** Whole days, 0 to 365; blank for none. */
  days?: WholeNumberInput
  /** Gigabytes, 0 to 10000; blank for none. */
  traffic_gb?: AmountInput
  /** Support's note to the customer, a separate line of the message; at most 300 characters. */
  note?: string
  /** Whether to notify the customer; default true. */
  notify?: boolean
}

/** Move an active service to another server, keeping its remaining days and traffic. `leave_previous` moves it without contacting the previous panel (when it is unreachable); the old client stays there until that panel answers again, then it is removed by itself (the owner's server page lists it meanwhile). In an agent's shop this is allowed only while that panel is unreachable — or the one a move of it cut short was to (`SubscriptionRow.move_cut_short`), which alone lets a service be moved to its own server. */
export interface SubscriptionMoveRequest {
  server_id: number
  leave_previous?: boolean
}

/** Delete a service from its panel and from the shop, permanently. The customer is notified if the service was still active, or if something was given back (`refund_amount`); the note goes with that message. `leave_panel` deletes it without contacting the panel (when it is unreachable); the client stays there. In an agent's shop this is allowed only while that panel is unreachable; the owner in the main shop may always (not the website's admins, who need the panel out of reach as any other shop's), which is how a service added by its link to the wrong customer (`SubscriptionRow.claimed_at`) is taken back for the right one to send its link again. */
export interface SubscriptionDeleteRequest {
  note?: string
  leave_panel?: boolean
  /** What to give back to the customer's wallet with the delete, whole Toman from 0 to what was paid for its current period (`SubscriptionRefundQuote.paid`, worked out again now); the panels offer `SubscriptionRefundQuote.amount`. Left out, blank or 0: nothing. Refused for a service that ended. A refund above 0 also closes the service's other standing orders to a later full refund (`POST /payments/{id}/refund` refuses them). */
  refund_amount?: string
  /** With a `refund_amount` above 0: `SubscriptionRefundQuote.fingerprint` of the quote the amount was chosen from — a delete whose quote counts other orders, counts them otherwise, or follows another rule or fee (`refund_basis`, `refund_fee_percent` changed since), is refused under `refund_amount`. Sent with nothing to give back too, the delete is held to it alike: a renewal paid since, or a service over that runs again, refuses it, nothing deleted. Usage read from the panel since does not change it. Ten characters, so a bot button carries it within Telegram's 64 bytes of button data. */
  refund_fingerprint?: string
}

/** What deleting a service would give back now (`GET /subscriptions/{id}/refund-quote`). */
export interface SubscriptionRefundQuote {
  /** What was paid for its current period, in Toman: its counted orders' amounts, each less the cashback it earned and the wallet credit its gifts gave — the orders since the period of the share `basis` counts began (of either share, for `both`). 0 for a service with none: nothing to give back, a `refund_amount` above 0 refused. */
  paid: string
  /** The share of the traffic paid for that is left, 0 to 1: of the traffic the counted orders delivered to its current traffic count, what is left once what the count used is taken from it first and from what came free last — or, with no counted order that delivered traffic, of the count's whole (its quota and what it used before a move or a renewed period begun started the panel's counters afresh). Null for unlimited traffic, which is not counted. */
  traffic_left: number | null
  /** The share of the time paid for that is left, 0 to 1: of the days the counted orders delivered to its current term, what is left once the time the term has run is taken from them first and from what came free (support's days, a grant, a prize, an order's gift) last — or, with no counted order that delivered days, of the term. Null for a service that never ends, which is not counted. One waiting for its first connection has all of it left. */
  time_left: number | null
  /** The share of `paid` that is left by `basis`, 0 to 1, before the fee: each counted order is worth what is left of what it delivered itself — the time (its days left ÷ its days; extra devices, what is left of the period they last), the traffic (its traffic left ÷ its traffic), or for `both` the less of those it has (a purchase or renewal both, extra traffic the traffic alone, extra time and devices the time alone); an order without the measure the rule names, or delivered before that measure's period began, is worth nothing. 0 when `reason` says why nothing goes back. */
  fraction: number
  /** The shop's fee (`BotSettingsData.refund_fee_percent`), 0 to 100, taken off the share. */
  fee_percent: number
  /** What would go back, in Toman: what the counted orders are worth (`paid` × `fraction`, worked out exactly; `fraction` is shown to four places), less `fee_percent` of it, rounded down to whole Toman once. What the delete confirmation offers; support may give back less (0 to `paid`). 0 for a service that ended. */
  amount: string
  basis: RefundBasis
  /** Why `amount` is 0; null when it is not — or when the fee or rounding down alone brings it there. */
  reason: RefundReason | null
  /** When the service's usage was last read from its panel — the numbers the quote is worked out from; null when never. */
  synced_at: string | null
  /** Names the orders counted, what each counts towards `paid`, `basis`, `fee_percent` and whether the service has ended (10 characters of 0-9 and a-z; usage read since changes nothing): sent back with the delete (`SubscriptionDeleteRequest.refund_fingerprint`), which is refused once the quote counts other orders, counts them otherwise, the shop's rule or fee changed, or a service that was over runs again. */
  fingerprint: string
  /** The orders counted, in the order they were delivered, each with its own share left and what that is worth — each order counts the unused part of what it delivered itself, so `fraction` is their worths over `paid`, not a product of `traffic_left` and `time_left`; empty for a service with none. */
  orders: {
    id: number
    type: OrderType
    /** What it counts towards `paid`, in Toman: its amount less the cashback it earned and the wallet credit its gifts gave. */
    amount: string
    /** Its own share left by `basis`, 0 to 1 as a decimal to four places, rounded down (for example `0.8333`): of the time it delivered, of its traffic, or for `both` the less of those it has — the same rules as `fraction`. `0.0000` on every line of a quote whose `reason` gives nothing back. */
    left: string
    /** What that share is worth before the fee, in Toman to the cent, rounded down: `amount` × its exact share left. The worths add up to `paid` × `fraction` (before rounding) — `0.00` on every line when `reason` gives nothing back; a delete giving money back splits `refund_amount` over the orders by them. */
    worth: string
  }[]
  /** What a delete giving money back does with the gifts the counted orders came with («هدیه همراه خرید»): a free service and a discount code stay with the customer (`back` false, `why`); days, traffic and devices go with the service; `wallet`, the wallet credit they gave or are still to give, is off `paid` already — one still to be given is given all the same —, and anything else not given yet never is. Null for none. */
  gifts: PaymentGifts | null
}

export interface SubscriptionRefundQuoteResponse {
  quote: SubscriptionRefundQuote
}

/** Why a prorated refund comes to nothing (`SubscriptionRefundQuote.reason`): `nothing_paid` no order counts (added by its link or brought from another bot, given free, or bought by whoever had it before); `ended` its time passed or its traffic is used up — a `refund_amount` above 0 is refused; `not_counted` the shop's rule counts a share none of the orders counted has (the time of a service that never ends, unlimited traffic, or orders without it: extra traffic by the time alone, extra time by the traffic alone); `used_up` all that was paid for is used, and what is left came free; `unknown_usage` its traffic count holds less than its orders delivered — something took traffic away that nothing kept (its quota lowered on the panel by hand, an order read off its plan) —, or more while an order is read off its plan (delivered before what it delivered was kept), so how much came free is not known and none of the traffic paid for is taken as left; `metered` the wallet pays it as it is used («پرداخت به ازای مصرف»): it has no period to take a share of, whatever its creation fee was — `paid` 0, and a `refund_amount` above 0 is refused. */
export type RefundReason = 'nothing_paid' | 'ended' | 'not_counted' | 'used_up' | 'unknown_usage' | 'metered'

/** What of a deleted service is left to give back («بازگشت وجه»): `both` the less of the traffic and the time left — the customer used more of one, and that one counts —, `time` the time left alone, `traffic` the traffic left alone. */
export type RefundBasis = 'both' | 'time' | 'traffic'

/** «انتقال سرویس»: whom to hand the service to — a customer of the shop, by their numeric Telegram id; they must have started the bot once. */
export interface SubscriptionTransferRequest {
  /** Their numeric Telegram id: a number, or its digits as typed. */
  telegram_id: WholeNumberInput
}

export interface SubscriptionTransferRecipientResponse {
  recipient: UserRef
}

/** The services list's `kind` filter: the free test accounts (`test`), the services customers added by their link (`claimed`, «افزودن سرویس با لینک»: `SubscriptionRow.claimed_at` set), or every other service — sold, renewed or given (`regular`: neither a test nor a claimed one). */
export type SubscriptionKind = 'test' | 'regular' | 'claimed'

/** The services list's sort keys: creation time (the default), end date (services that never end or have not started come after every deadline), or traffic used. */
export type SubscriptionSort = 'created' | 'expires' | 'used'

export interface SubscriptionsResponse {
  subscriptions: SubscriptionRow[]
  /** `expiring` counts active services ending within `expiring_days`, free test accounts aside (the tab's count; the dashboard uses the same window). */
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: SubscriptionSort
    dir: SortDirection
    expiring: number
    expiring_days: number
  }
}

export interface SubscriptionResponse {
  subscription: SubscriptionRow
}

/** A ticket's status: `open` (waiting for support), `answered` (support wrote last; waiting for the customer) or `closed`. A customer's message makes it open (reopening a closed one); support's answer makes it answered. Either side can close it; support can reopen it. */
export type TicketStatus = 'open' | 'answered' | 'closed'

/** Who wrote a ticket message: the customer or support. */
export type TicketAuthor = 'customer' | 'support'

/** Where a ticket message was written. The customer writes on the website (`web`) or in the bot (`bot`); support in a panel (`panel`), the website's admin API (`staff`), the report group (`group`) or the bot's own management, from its private chat (`manage`). */
export type TicketChannel = 'web' | 'bot' | 'panel' | 'staff' | 'group' | 'manage'

/** A message's picture. Its bytes are at the message's attachment address (`…/messages/{message}/attachment`). */
export interface TicketAttachment {
  /** Its file name, from the sender's device or generated. */
  name: string
  /** Whether the file is still stored. Uploaded pictures are deleted 30 days (by default, «زمان‌بندی کارها») after the ticket closes (reopening keeps the pictures still there; deleted ones do not come back). When false, the message still shows it had a picture, and its address is a 404. */
  kept: boolean
}

/** A support ticket, as the list shows it. */
export interface TicketRow {
  id: number
  subject: string
  status: TicketStatus
  customer: UserRef
  /** The customer's service it is about, by its panel name; null for none, or when the service was deleted. */
  subscription: NamedRef | null
  /** When its latest message was written; the list is sorted by it. */
  last_message_at: string | null
  messages_count: number
  /** The customer's rating after it closed, 1 to 5; null for none. */
  rating: number | null
  created_at: string | null
  /** When it was closed; null while open (reopening clears it). */
  closed_at: string | null
}

/** A ticket message. */
export interface TicketMessageRow {
  id: number
  author: TicketAuthor
  /** Which support person wrote it: a panel user, or a bot admin's @username, tg:<id> or user#<id> (in the report group or on the website). Anyone but the owner sees the owner's login as «پشتیبانی». Null for the customer's messages. */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and the customer's messages. */
  reviewer_name: string | null
  body: string
  /** Its picture; null for none. */
  attachment: TicketAttachment | null
  channel: TicketChannel
  created_at: string | null
}

/** A support ticket with its whole conversation, oldest message first. */
export interface TicketDetail {
  id: number
  subject: string
  status: TicketStatus
  customer: UserRef
  /** The customer's service it is about, by its panel name; null for none, or when the service was deleted. */
  subscription: NamedRef | null
  /** When its latest message was written; the list is sorted by it. */
  last_message_at: string | null
  messages_count: number
  /** The customer's rating after it closed, 1 to 5; null for none. */
  rating: number | null
  created_at: string | null
  /** When it was closed; null while open (reopening clears it). */
  closed_at: string | null
  /** The note the customer left with their rating. */
  rating_note: string | null
  messages: TicketMessageRow[]
}

export interface TicketsResponse {
  tickets: TicketRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    /** Tickets waiting for an answer, regardless of the filters. */
    open: number
  }
}

export interface TicketResponse {
  ticket: TicketDetail
}

/** A ticket message's text: support's answer on a panel, or the customer's message on the website. To attach a picture, send a form instead (TicketMessageUploadRequest). */
export interface TicketMessageRequest {
  /** 1 to 4000 characters; line breaks are kept. */
  body: string
}

/** A ticket message with a picture, as a browser form uploads it. A form without a file is a message without a picture. */
export interface TicketMessageUploadRequest {
  /** 1 to 4000 characters; line breaks are kept. */
  body: string
  /** The picture: a JPEG, PNG or WebP (checked by its content), at most 10 MB. Optional. */
  file?: Blob
}

/** A review's status: `pending` (waiting for support), `approved` (shown on the website) or `rejected` (kept but not shown). Support can change it either way at any time. */
export type ReviewStatus = 'pending' | 'approved' | 'rejected'

/** A review written on the website, as the moderation screen lists it. */
export interface ReviewRow {
  id: number
  /** The name it is signed with. */
  name: string
  /** 1 to 5. */
  rating: number
  /** Its text, with line breaks as written. */
  body: string
  /** A line on where the service is used («ایرانسل · اندروید · Happ»); null for none. */
  context: string | null
  status: ReviewStatus
  /** The signed-in customer who wrote it; null for a guest, or when the account is gone. */
  customer: UserRef | null
  /** Who last approved or rejected it: a panel user, or a website admin (@username, tg:<id> or user#<id>). Anyone but the owner sees the owner's login as «پشتیبانی». Null while pending. */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  /** When it was last approved or rejected; null while pending. */
  decided_at: string | null
  created_at: string | null
  /** Which decisions its status allows (deleting is always allowed). */
  actions: {
    approve: boolean
    reject: boolean
  }
}

export interface ReviewsResponse {
  reviews: ReviewRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    /** Reviews waiting for support, regardless of the filters. */
    pending: number
  }
}

export interface ReviewResponse {
  review: ReviewRow
}

/** The panel connectors a server can use, in order. Each has its description and required versions (`notes`), what the add-server picker shows (`traits`: `mark`, two letters; `vendor`; `docs_url`), what its panels support (`inbounds`, `link_rotation`, `configs`: it gives a client's config links, so a server may deliver configs; and, only where it can, `packages`, `add_days` and `credentials`), what to do when one serves no subscription links (`no_links`, on 3X-UI and Hiddify Manager alone), and the whole server form for it: the name, the connector's connection fields, then the server's own fields (`delivery` among them). */
export interface ServerDriversResponse {
  drivers: DriverDescription[]
}

export interface ServerRow {
  id: number
  name: string
  driver: string
  driver_label: string
  base_url: string
  /** The server's stored form values, with the fields its connector lists (ServerDriversResponse): how the shop signs in to the panel (`auth_mode`, and each secret as a SecretState that says whether one is stored, never the secret), the connection options, and the server's own fields. Null when this installation does not have its connector. */
  form: DriverValues | null
  is_active: boolean
  capacity: number | null
  sort: number
  notes: string | null
  last_checked_at: string | null
  /** Why the last contact with the panel failed, a Persian sentence (as a probe's `error`); null when it answered. */
  last_error: string | null
  /** The technical detail behind `last_error` (the panel's message, cURL's text, as a probe's `error_detail`), in English; null when it has none. */
  last_error_detail: string | null
  /** Whether the panel served subscription links at the last check; null if never checked («پنل سفارشی»: whether its recipe reads a link, kept as it is saved). A server delivering the link cannot be sold without them. */
  serves_subscriptions: boolean | null
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with, or the link and the username and password. */
  delivery: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** What this server's panel can do — its connector's, as this server's settings shape it: «پنل سفارشی» by what its recipe's requests allow, Hiddify Manager's configs once the start of its links is known, Guard's `link_rotation` false on a server whose delivery hands configs: clients on inbounds the owner picks (`inbounds`), a new link («تغییر لینک», `link_rotation`), config links (`configs`), and what to do when it serves no subscription links (`no_links`). Only where the panel can (sent `true`, left out otherwise): it sells fixed packages (`packages`: its inbounds are the panel's packages, each plan paired with one whose terms it equals; a renewal buys the package again, and nothing sets a service's traffic or end there), it adds days to a client (`add_days`: extra days and grants of days on a package panel), it gives a client's username and password (`credentials`: the server may deliver them). */
  capabilities: {
    inbounds: boolean
    link_rotation: boolean
    configs: boolean
    no_links?: string
    packages?: true
    add_days?: true
    credentials?: true
  }
  /** Why nothing can be sold on or moved to the server now (switched off, no subscription links for a server delivering them, configs or a username and password on a connector that gives none, its account on a package panel blocked for an unpaid invoice, full, connector missing…); null when it can. */
  unsellable_reason: string | null
  /** What `unsellable_reason` says, to tell the reasons apart by: its connector is not in this installation; its connector's own word (a «پنل سفارشی» without a full test run); switched off; never checked; no subscription links, configs or username and password though it hands them over; the shop's account on its panel blocked; full. Null when it can take a client. Unknown values may be added. */
  unsellable_code: 'no_connector' | 'connector' | 'switched_off' | 'unchecked' | 'no_links' | 'no_configs' | 'no_credentials' | 'blocked' | 'full' | null
  /** A «پنل سفارشی» server a pass of a full test run sells: one kept with it (`recipe_pass`) for the recipe, address and delivery it holds now. False otherwise — on every other server too. */
  recipe_passed: boolean
  /** A «پنل سفارشی» server its owner chose to sell without a full test run («بدون آزمایش کامل بفروش», `sell_untried` on a save), while that is what lets it sell: kept for the recipe, address and delivery it was chosen with (a change of any drops it), and a pass of a full test run saved since takes its place. Null otherwise — on every other server too. */
  sold_untried: {
    /** When it was chosen (by the owner: who chose it is kept, not shown). */
    at: string
  } | null
  /** The shop's credit on a package panel («اعتبار پنل»: every sale and renewal there buys a package with it), as the scheduled sync (every 15 minutes by default) last read it — on a «پنل سفارشی» whose recipe has the `balance` request; null on every other server, and until first read. */
  panel_balance: {
    /** The credit left, as the panel writes it, in the panel's own currency (shown, never compared); null when the recipe does not map it. */
    available: string | null
    /** The panel blocks the shop's account (an unpaid invoice): nothing is sold on the server meanwhile (`unsellable_reason`). False when the recipe does not map it. */
    blocked: boolean
    /** When it was read. */
    read_at: string
  } | null
  counts: {
    inbounds: number
    selectable_inbounds: number
    /** Its active services across all shops (the main bot's and the agents'); this is what its capacity counts. */
    active_subscriptions: number
    /** Of those, the ones in the shop the panel has open: what its subscriptions screen lists with `?server=`. */
    shop_active_subscriptions: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** An inbound as the panel reports it, from a probe or from the stored copy. */
export interface ProbeInbound {
  /** The panel's own identifier (opaque); a package's key on a package panel. */
  remote_key: string
  tag: string
  /** Null when it is not a single protocol (a PasarGuard group). */
  protocol: string | null
  /** Null when it has no port of its own (a PasarGuard group). */
  port: number | null
  /** Its name on the panel; a package's title on a package panel. */
  remark: string
  enabled: boolean
  network: string | null
  security: string | null
  client_count: number
  /** On a panel that sells fixed packages (`packages` among the server's capabilities) each inbound is one of its packages, with its terms; null on every other panel. */
  package: InboundPackage | null
}

/** A package a panel sells as it is (a reseller's plan, «پکیج»): its terms are the panel's, and a plan paired with it must have the same traffic, duration (`days` × 24 hours; an hourly plan never matches) and device limit, or the plan is refused as it is saved. */
export interface InboundPackage {
  /** What the panel calls it. */
  title: string
  /** Its traffic in bytes; 0 for unlimited. */
  total_bytes: number
  /** Its term in whole days; 0 for one that never ends. */
  days: number
  /** Its devices; 0 for none kept. */
  ip_limit: number
  /** Its price as the panel writes it, in the panel's own currency: shown to the owner, never compared with the shop's prices. Null when the recipe does not map it. */
  price: string | null
}

export interface ServerInboundRow {
  /** The panel's own identifier (opaque); a package's key on a package panel. */
  remote_key: string
  tag: string
  /** Null when it is not a single protocol (a PasarGuard group). */
  protocol: string | null
  /** Null when it has no port of its own (a PasarGuard group). */
  port: number | null
  /** Its name on the panel; a package's title on a package panel. */
  remark: string
  enabled: boolean
  network: string | null
  security: string | null
  client_count: number
  /** On a panel that sells fixed packages (`packages` among the server's capabilities) each inbound is one of its packages, with its terms; null on every other panel. */
  package: InboundPackage | null
  id: number
  is_selectable: boolean
  synced_at: string | null
}

export interface PanelStatusInfo {
  /** The name of the panel's core ("Xray"); null when it has none. */
  core_name: string | null
  core_state: 'running' | 'stopped' | 'error' | 'unknown'
  core_version: string
  core_error: string
  /** Null when the panel reports no CPU load (Remnawave, NX-Panel). */
  cpu_percent: number | null
  memory_used: number
  memory_total: number
  /** With disk_total, 0 when the panel reports no disk (Remnawave). */
  disk_used: number
  disk_total: number
  uptime_seconds: number
  connections: number
}

/** The result of contacting a panel. */
export interface Probe {
  ok: boolean
  /** A Persian sentence: what went wrong and what to change. */
  error: string | null
  /** The technical detail behind it (the panel's message, cURL text), in English. */
  error_detail: string | null
  status: PanelStatusInfo | null
  /** Null when the panel could not list them; a check then leaves the stored ones unchanged. */
  inbounds: ProbeInbound[] | null
  /** Whether the panel serves subscription links; null when that could not be checked. */
  serves_subscriptions: boolean | null
  /** False when the connection worked but the subscription check failed. */
  subscription_probed: boolean
  /** What the probed server's panel can do, as ServerRow's `capabilities` says it — the server as the form holds it (not saved yet, for a test of the form), with what this probe learned of its links: «پنل سفارشی» by its recipe, Hiddify Manager's configs once the start of its links is known (its «آدرس اشتراک», or a user path its panel told now), Guard's `link_rotation` false on a server whose delivery hands configs. Sent whether or not the connection worked. */
  capabilities?: {
    inbounds: boolean
    link_rotation: boolean
    configs: boolean
    no_links?: string
    packages?: true
    add_days?: true
    credentials?: true
  }
}

export interface ServersResponse {
  servers: ServerRow[]
}

export interface ServerResponse {
  server: ServerRow
}

export interface ServerDetailResponse {
  server: ServerRow
  inbounds: ServerInboundRow[]
}

export interface ServerCreatedResponse {
  server: ServerRow
  probe: Probe
}

export interface ServerCheckResponse {
  server: ServerRow
  probe: Probe
  inbounds: ServerInboundRow[]
}

export interface ProbeResponse {
  probe: Probe
}

/** A server's whole form, to add or update it: its connector (`driver`; a saved server keeps its connector) and the fields the connector lists (ServerDriversResponse), by name, as typed. That is: the name; the panel's address and one way in, an API token or an admin's username and password (the other way's credentials are cleared); the connection options, a SOCKS5 proxy among them; and the server's own fields. A secret left blank or out keeps the stored one while the panel's address stays on the same host (after a host change it must be typed again); `clear_<name>: true` empties it. One closed shape per connector, checked against the connector's form by tests/Unit/Drivers/DriverFormsTest. */
export type ServerRequest =
  | ServerThreeXuiRequest
  | ServerPasarGuardRequest
  | ServerHmPanelRequest
  | ServerMarzbanRequest
  | ServerRebeccaRequest
  | ServerRemnawaveRequest
  | ServerNxPanelRequest
  | ServerHiddifyRequest
  | ServerSuiRequest
  | ServerGuardRequest
  | ServerCustomRequest

/** A server on a 3X-UI panel: its API token, or an admin's username and password plus the two-factor secret when the panel asks for a code. */
export interface ServerThreeXuiRequest {
  driver: '3x-ui'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** For `password`: the two-factor secret (Base32) the shop makes sign-in codes from, as an authenticator app shows it (spaces, dashes and lower case accepted). Left out or blank: the stored secret stays. */
  totp_secret?: string
  /** True empties the stored two-factor secret; the sign-in then asks for no code. */
  clear_totp_secret?: boolean
}

/** A server on a PasarGuard panel: its API key, or an admin's username and password. */
export interface ServerPasarGuardRequest {
  driver: 'pasarguard'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** A server on an HMPanel panel (2.5 and later): its `hmp_…` API key, the one way in. */
export interface ServerHmPanelRequest {
  driver: 'hmpanel'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: HMPanel's API key, the one way its API takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A server on a Rebecca panel (1.0 and later): an admin's `rk_…` API key, the one way Rebecca asks bots in. */
export interface ServerRebeccaRequest {
  driver: 'rebecca'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an admin's Rebecca API key, the one way the shop takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A server on a Remnawave panel (2.1 and later): an API token made in the panel, the one way in — Remnawave refuses an admin's own sign-in for API calls —, and for a panel behind an auth portal (Caddy's, TinyAuth) the portal's key. */
export interface ServerRemnawaveRequest {
  driver: 'remnawave'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token made in Remnawave, the one way its API takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** The gate key: for a panel behind an auth portal, the portal's key (Caddy's API key, or TinyAuth's whole `Basic …` value), sent as it is in `X-Api-Key` with every call; printable ASCII, at most 512 characters. Kept encrypted. Left out or blank: the stored key stays while the panel's address stays on the same host (after a host change it must be typed again). */
  gate_key?: string
  /** True empties the stored gate key: a panel without a portal. */
  clear_gate_key?: boolean
}

/** A server on an NX-Panel panel (0.1 and later): an API token made in the panel, the one way in. */
export interface ServerNxPanelRequest {
  driver: 'nxpanel'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token made in NX-Panel, the one way the shop takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A server on a Hiddify Manager panel (10.50 and later): its address is the admin link up to the admin's UUID (the host and the admin path), and that UUID is its API key, the one way in. */
export interface ServerHiddifyRequest {
  driver: 'hiddify'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an admin's UUID (either case; sent in lower case), the API key Hiddify takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** The zone of the panel server's clock, which Hiddify's dates (a service's last day) and times (a user's last traffic) are in: Asia/Tehran on a usual install, Europe/Moscow or Asia/Shanghai on one for Russia or China, UTC in Docker. Blank or left out: Asia/Tehran. */
  panel_timezone?: '' | 'Asia/Tehran' | 'UTC' | 'Europe/Moscow' | 'Asia/Shanghai'
}

/** A server on an S-UI panel (1.6.8 and later): an API token made in the panel, or an admin's username and password. */
export interface ServerSuiRequest {
  driver: 's-ui'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** A server on a Guard panel (ErfJab's Go panel, not the older GuardCore): an admin's API key from its profile, or the admin's username and password. */
export interface ServerGuardRequest {
  driver: 'guard'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** A server on «پنل سفارشی»: a panel none of the connectors speaks, whose HTTP API the owner describes in `recipe` (CustomPanelRecipe). Its credentials are those the recipe's sign-in uses — the API token for `auth.mode` token, an admin's username and password for login and basic, none for none —, each optional here and kept encrypted: the recipe is refused when its mode needs one the form does not keep. It sells once a full test run (`POST /servers/custom/trial`) passed for the recipe, address and delivery it is saved with — send the run's `pass` as `recipe_pass` with the save —, or once it is saved with `sell_untried` and the read-only checks passed. */
export interface ServerCustomRequest {
  driver: 'custom'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address its recipe's paths are joined to (`https://panel.example.com`, a path prefix kept): http(s), without credentials, query or fragment. Every request goes to it alone. */
  base_url: string
  /** For a recipe signing in with a token (`auth.mode` token): the panel's API token or key, what `{{token}}` stands for; printable, without a line break. Left out or blank: the stored token stays while the panel's address stays on the same host (after a host change it must be typed again). */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** For a recipe signing in with a username and password (`auth.mode` login or basic): a panel admin's username, what the sign-in request's `{{username}}` stands for (or what HTTP Basic sends); at most 128 characters. */
  username?: string
  /** For `auth.mode` login or basic: the admin's password, what `{{password}}` stands for (or what HTTP Basic sends). Left out or blank: the stored password stays while the panel's address stays on the same host. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** How to work the panel (CustomPanelRecipe), checked whole as it is saved — every problem at once under `recipe`, in the owner's words naming the request and field —, and kept as the check writes it. Left out: the stored recipe stays (a new server must have one). */
  recipe?: CustomPanelRecipe
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the last part of a client's subscription link (as the recipe reads it) instead of the panel's own: a full address without credentials, query or fragment. Blank: the link as read. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with (`credentials`: the recipe reads them, `user.credentials` mapped — a password from the panel, or the `secret` the shop sent), or the link and the username and password (`subscription_credentials`). Left out: the subscription link. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** The `pass` of a full test run that passed (`POST /servers/custom/trial`): kept with the server when it was given for the very recipe, address and delivery saved — the server then sells. A pass for anything else is refused (422 on `recipe_pass`: run the test again). Left out: the server keeps the pass it had, which no longer counts once the recipe, address or delivery changed. */
  recipe_pass?: string
  /** «بدون آزمایش کامل بفروش»: sell on the server without a full test run (on a package panel that run buys a package and renews it once). True, on a server no pass sells: unless it was chosen already for the very recipe, address and delivery saved and the panel is reached the same way (the same token, username and password, TLS, timeout and proxy), the save first asks the panel, on the form's credentials, read-only — the connection test, the packages when the recipe sells them (one at least read), the credit when it reads one, and, when none of them proves the address (no `test` request, «کاربر پیدا نشد» a status alone, neither packages nor credit), the list's first page as the recipe reads it (no list either: refused, asking for the panel's «کاربر پیدا نشد» words or a list or test request); within 60 seconds together —, and a failure refuses the save (422 on `sell_untried`, the panel's failure as a check of the server says it; the 60 seconds run out, said so); all passed, the server sells (`sold_untried` says since when; who chose it is kept), the credit read kept as the sync keeps it (`panel_balance`: a blocked account sells nothing). False: the choice is dropped. Left out (the bot's save): the choice kept stays while the recipe, address and delivery stay. A change of any of them drops it; a pass saved takes its place. A save that checks the panel lets go of the session first; a new server's first check then has what is left of 85 seconds (45 at most, 10 at least). */
  sell_untried?: boolean
}

/** A server on a Marzban panel (0.8 and later): an admin's username and password, the one way in — Marzban's API has no keys. The server form's fields without the token's. */
export interface ServerMarzbanRequest {
  driver: 'marzban'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (Marzban's /dashboard, /api or /docs). */
  base_url: string
  /** How to sign in: an admin's username and password, the one way Marzban's API takes. */
  auth_mode: 'password'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own: a full address without credentials, query or fragment. Blank: the panel's. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A connection to test before saving: a new server's form (ServerRequest), or a saved server's form with its `id`, whose stored secrets fill in blank ones while the address stays on the same host. One closed shape per connector. */
export type ServerTestRequest =
  | ServerThreeXuiTestRequest
  | ServerPasarGuardTestRequest
  | ServerHmPanelTestRequest
  | ServerMarzbanTestRequest
  | ServerRebeccaTestRequest
  | ServerRemnawaveTestRequest
  | ServerNxPanelTestRequest
  | ServerHiddifyTestRequest
  | ServerSuiTestRequest
  | ServerGuardTestRequest
  | ServerCustomTestRequest

/** A 3X-UI server to test. */
export interface ServerThreeXuiTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: '3x-ui'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** For `password`: the two-factor secret (Base32) the shop makes sign-in codes from, as an authenticator app shows it (spaces, dashes and lower case accepted). Left out or blank: the stored secret stays. */
  totp_secret?: string
  /** True empties the stored two-factor secret; the sign-in then asks for no code. */
  clear_totp_secret?: boolean
}

/** A PasarGuard server to test. */
export interface ServerPasarGuardTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'pasarguard'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** An HMPanel server to test. */
export interface ServerHmPanelTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'hmpanel'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: HMPanel's API key, the one way its API takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** An NX-Panel server to test. */
export interface ServerNxPanelTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'nxpanel'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token made in NX-Panel, the one way the shop takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A Hiddify Manager server to test. */
export interface ServerHiddifyTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'hiddify'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an admin's UUID (either case; sent in lower case), the API key Hiddify takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** The zone of the panel server's clock, which Hiddify's dates (a service's last day) and times (a user's last traffic) are in: Asia/Tehran on a usual install, Europe/Moscow or Asia/Shanghai on one for Russia or China, UTC in Docker. Blank or left out: Asia/Tehran. */
  panel_timezone?: '' | 'Asia/Tehran' | 'UTC' | 'Europe/Moscow' | 'Asia/Shanghai'
}

/** An S-UI server to test. */
export interface ServerSuiTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 's-ui'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** A Guard server to test. */
export interface ServerGuardTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'guard'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token, or an admin's username and password. */
  auth_mode: 'token' | 'password'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
}

/** A Marzban server to test. */
export interface ServerMarzbanTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'marzban'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (Marzban's /dashboard, /api or /docs). */
  base_url: string
  /** How to sign in: an admin's username and password, the one way Marzban's API takes. */
  auth_mode: 'password'
  /** For `password`: a panel admin's username. */
  username?: string
  /** For `password`. Left out or blank: the stored password stays. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own: a full address without credentials, query or fragment. Blank: the panel's. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A Rebecca server to test. */
export interface ServerRebeccaTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'rebecca'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an admin's Rebecca API key, the one way the shop takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
}

/** A Remnawave server to test. */
export interface ServerRemnawaveTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'remnawave'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address, including its path: http(s), without credentials, query or fragment, and not one of the panel's own pages (3X-UI's /panel, PasarGuard's /dashboard, HMPanel's /api or /dashboard, Rebecca's /dashboard, /api or /docs, Remnawave's /api, /auth or /dashboard). NX-Panel's is the address it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without /api, /sub or a page; Hiddify Manager's is the admin link up to the admin's UUID — the host and the admin path (`https://panel.example.com/AdminPath`) —, never the bare host, the UUID, /admin or /api; S-UI's carries its web base path (`/app` unless the panel was set otherwise: `https://panel.example.com:2095/app`), without /apiv2, /api or a page after it; Guard's is where its dashboard opens, without /api, /docs, /login or /dashboard. */
  base_url: string
  /** How to sign in: an API token made in Remnawave, the one way its API takes. */
  auth_mode: 'token'
  /** For `token`: the panel's API token (PasarGuard's whole `pg_key_…` key, HMPanel's whole `hmp_…` key, Rebecca's whole `rk_…` key, Remnawave's whole API token — a JWT, `eyJ…`, three parts joined by dots; NX-Panel's whole API token, at least 16 characters without a space; Hiddify Manager's admin UUID, the last part of the admin link, in either case; S-UI's token of exactly 32 letters and digits; Guard's admin API key, as the admin's profile shows it, at least 16 characters without a space). Left out or blank: the stored token stays. */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the token in subscription links instead of the panel's own (NX-Panel's before the user's subscription id, S-UI's before the client's name, Guard's before the subscription's access key, its link tag included): a full address without credentials, query or fragment. Blank: the panel's. Hiddify Manager's is the users' link up to the user's UUID — the domain and the client path (`https://sub.example.com/UserPath`) —, required where the panel does not tell the shop its client path (to an admin who is not a super admin, before 14): until it is set, such a server serves no links and cannot sell. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): `subscription` the client's subscription link (one link that carries every config and follows the panel's changes); `configs` the client's config links each on its own (vless://, vmess:// …, as its panel gives them — only on a connector that gives them, `configs` among its traits; a panel that serves no subscription links can sell so); `both` the link and the configs under it; `credentials` the username and password the customer signs in with (an SSH or OpenVPN account, an app login — only on a connector that gives them, `credentials` among its traits; none of these connectors does); `subscription_credentials` the link and the username and password. Left out: `subscription`. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** The gate key: for a panel behind an auth portal, the portal's key (Caddy's API key, or TinyAuth's whole `Basic …` value), sent as it is in `X-Api-Key` with every call; printable ASCII, at most 512 characters. Kept encrypted. Left out or blank: the stored key stays while the panel's address stays on the same host (after a host change it must be typed again). */
  gate_key?: string
  /** True empties the stored gate key: a panel without a portal. */
  clear_gate_key?: boolean
}

/** A «پنل سفارشی» server to test. */
export interface ServerCustomTestRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'custom'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address its recipe's paths are joined to (`https://panel.example.com`, a path prefix kept): http(s), without credentials, query or fragment. Every request goes to it alone. */
  base_url: string
  /** For a recipe signing in with a token (`auth.mode` token): the panel's API token or key, what `{{token}}` stands for; printable, without a line break. Left out or blank: the stored token stays while the panel's address stays on the same host (after a host change it must be typed again). */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** For a recipe signing in with a username and password (`auth.mode` login or basic): a panel admin's username, what the sign-in request's `{{username}}` stands for (or what HTTP Basic sends); at most 128 characters. */
  username?: string
  /** For `auth.mode` login or basic: the admin's password, what `{{password}}` stands for (or what HTTP Basic sends). Left out or blank: the stored password stays while the panel's address stays on the same host. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** How to work the panel (CustomPanelRecipe), checked whole as it is saved — every problem at once under `recipe`, in the owner's words naming the request and field —, and kept as the check writes it. Left out: the stored recipe stays (a new server must have one). */
  recipe?: CustomPanelRecipe
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the last part of a client's subscription link (as the recipe reads it) instead of the panel's own: a full address without credentials, query or fragment. Blank: the link as read. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with (`credentials`: the recipe reads them, `user.credentials` mapped — a password from the panel, or the `secret` the shop sent), or the link and the username and password (`subscription_credentials`). Left out: the subscription link. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** Not read here: a pass is kept by a save of the server alone. */
  recipe_pass?: string
  /** Not read here: a save of the server alone takes it. */
  sell_untried?: boolean
}

/**
 * «پنل سفارشی»'s recipe, `version: 1`: how the shop works an HTTP API none of the connectors speaks — the owner's
 * description, never code. Kept under the server's `meta.recipe` as the check writes it (the optional parts only
 * when given, a body's other kinds and the other sign-in modes' parts left out), and never holds a secret: the
 * token, username and password are the form's own fields.
 *
 * Requests are templates: `{{name}}` placeholders, only these. A client's create and update (and their `_on_hold`
 * forms) may use `username`, `traffic_bytes`, `traffic_kb`, `traffic_mb`, `traffic_gb` (binary units; 1 GB is
 * 1024³ bytes), `expire_unix`, `expire_unix_ms`, `expire_iso` (UTC, `2026-12-31T20:30:00Z`), `expire_date`
 * (`Y-m-d`, UTC), `expire_days` (whole days left, rounded up, at least 1), `on_hold_seconds`, `on_hold_days`
 * (rounded up), `ip_limit` (0 = unlimited), `telegram_id` (null without one), `comment`, `enabled` (true/false),
 * `status` (`values.on`/`values.off`), `uuid` (a random v4, new for every request), `random` (16 hex digits),
 * `now_unix` — and the update `id` too. get may use `username`, `uuid`, `random`, `now_unix`; delete, enable,
 * disable, reset, rotate and configs those and `id` (the user's id on the panel, read by get first: `user.id`
 * must be mapped, and a request using it is never sent when get read none); list and test `random` and
 * `now_unix`; the sign-in request `username`, `password`, `uuid`, `random`, `now_unix`; `auth.token.value` and
 * `auth.login.send.value` `token` alone. An unknown or misplaced one is refused as the recipe is saved. The
 * server limits devices (and sells «کاربر اضافه») only when `user.ip_limit` is mapped and create and update — and
 * their `_on_hold` forms, when the recipe has them — all send `{{ip_limit}}`.
 *
 * Beside those: renew and add_days may use what delete does, packages and balance what list does; `second_id`
 * (what `user.second_id` read — a package panel's current plan, say; read by get first, as `id` is) in update,
 * delete, enable, disable, reset, rotate, configs, renew and add_days; `secret` (a new
 * random secret by the recipe's `secret` rule for every request that sends it — the one sent is kept as the
 * user's password) in create, create_on_hold and rotate, and only with `secret`; `page`, `offset` (from 1 and
 * from 0) and `page_size` in list and packages (`page_size` only beside one of the other two): a request holding
 * `page` or `offset` is asked page after page — `list.page_size` or `packages.page_size` items each, which it then
 * needs — until a page gives fewer items than
 * that, none, the total (`list.total`) is reached, or 100 pages were asked — past them a list is read client by
 * client by the sync, and a catalogue fails whole, never taken in part; without them it is asked once.
 *
 * In a JSON body (`body.json`, text: placeholders inside its strings, never in a key) a string that is one
 * placeholder alone becomes the typed value — a number, true/false, null, text; `status` true/false when its word
 * is "true"/"false", a number when it is digits — and inside a longer string it is written as text. A quota of
 * none and a term without end are sent as `values` says: `zero` 0, `null` null, `omit` the key holding such a
 * placeholder left out (a list's item too; a query or form parameter that is such a placeholder alone too) — safe
 * for create; on an update the panel then keeps its old quota or end. A
 * path's values are URL-encoded; a header's may hold no line break; query and form values are text.
 *
 * A term waiting for the first connection is sent by `create_on_hold`/`update_on_hold` when the recipe has them
 * (its deadline then "never", `on_hold_*` its length; `user.on_hold` must then be mapped, or the recipe is
 * refused), else as a deadline that far from now (`on_hold_*` 0). Without `enable`/`disable` a switch is the
 * update sent with the client's values as get read them and the switch changed: its comment and Telegram id are
 * left out as `omit` leaves a value out (the panel keeps them), and so is its device limit when get reads none. A
 * create or update that leaves the user switched otherwise than asked is followed by the switch. Without `reset` a
 * traffic reset is not possible (a renewal that resets counters fails); without `rotate` no «تغییر لینک»; without
 * `list` the sync reads client by client; without `test` the connection test reads a name that cannot exist and
 * expects `errors.not_found`.
 *
 * Paths into answers (`user.*`, `list.*`, `packages.*`, `balance.*`, `errors.message`, `ok.path`, a match's
 * `path`): dot segments, a segment of digits an item of a list (`data.users.0.name`), "" the whole answer. No
 * wildcards, no expressions.
 *
 * A package panel's recipe (`packages` given: a reseller selling its own fixed packages) sells each plan as the
 * package it is paired with and never sets a user's traffic or term: its create says `package` (the package's
 * key, `packages.key`) and none of the terms (`traffic_*`, `expire_*`, `on_hold_*`, `ip_limit`), its update
 * («ویرایش مشخصات», optional) the details alone (the comment, Telegram id, switch); it needs `enable`, `disable`,
 * `packages` and `renew` (which says `package` too), may have `add_days` (with `add_days`, the whole days to add,
 * 1 or more) and `balance`, and never has `reset`, `create_on_hold` or `update_on_hold`. A terms panel's recipe
 * has none of `packages`, `renew` and `add_days`. A create, renewal or days added whose answer may have been lost
 * is never sent again.
 *
 * The optional parts (`secret`, `packages`, `balance`, `user.total`, `user.second_id`, `user.ended`,
 * `user.credentials`, `list.page_size`, `errors.no_credit`) are left out of the kept recipe while unused: a recipe
 * without them is kept the same by every save, and the pass of its test run (`recipe_pass`) goes on counting.
 */
export interface CustomPanelRecipe {
  version: 1
  auth: CustomPanelAuth
  names: CustomPanelNames
  values: CustomPanelValues
  secret?: CustomPanelSecret
  requests: CustomPanelRequests
  user: CustomPanelUser
  list?: CustomPanelList
  configs_answer?: CustomPanelConfigsAnswer
  packages?: CustomPanelPackages
  balance?: CustomPanelBalance
  errors: CustomPanelErrors
}

/** How the shop signs in: `none`; `token` — the form's `api_token`, sent as `token` says; `basic` — the form's username and password sent with every request as HTTP Basic (`Authorization: Basic …`), no sign-in request (a 401 is a refused username or password; never a blank one, refused before anything is sent); `login` — the form's username and password traded by `login.request` for a token at `login.token_path` in its answer, sent with every request as `login.send` says, or (`token_path` "") for the session cookies its answer sets, sent back with every request. Only the part of the mode chosen is read and kept. A sign-in is kept `login.minutes` long; an answer of 401 or 403 — or, to a kept session of cookies, a redirect — forgets it and signs in once more. The sign-in's own `ok` test is applied to its 2xx answer; a 404, a 5xx or a web page answering the sign-in is reported as a wrong address or path, not a wrong password. */
export interface CustomPanelAuth {
  mode: 'none' | 'token' | 'login' | 'basic'
  token?: CustomPanelTokenAttach
  login?: CustomPanelLogin
}

/** How every request carries the API token: `header` — a header `name` with `value`, which must hold `{{token}}` (`Authorization`: `Bearer {{token}}`); `query` — a query parameter `name` that is the token itself (`value` not read, and kept as `{{token}}`). */
export interface CustomPanelTokenAttach {
  in: 'header' | 'query'
  /** English letters, digits and `_ . -`; at most 100 characters. */
  name: string
  /** A template holding `{{token}}`; at most 500 characters. */
  value: string
}

/** The sign-in by the form's username and password. */
export interface CustomPanelLogin {
  request: CustomPanelRequest
  /** Where the token is in its answer (`access_token`); "" for a session the answer sets as cookies (Set-Cookie), sent back as they are. */
  token_path: string
  send?: CustomPanelSend
  /** How long a sign-in is kept and reused, 1 to 1440 minutes (a token whose JWT ends sooner is kept until shortly before its end). */
  minutes: number
}

/** How every request carries the token the sign-in gave (required while `token_path` is not ""): a header, a query parameter or a cookie `name` with `value`, which must hold `{{token}}` (a query parameter is the token itself, `value` not read, and kept as `{{token}}`). */
export interface CustomPanelSend {
  in: 'header' | 'query' | 'cookie'
  /** English letters, digits and `_ . -`; at most 100 characters. */
  name: string
  /** A template holding `{{token}}`; at most 500 characters. */
  value: string
}

/** What the panel takes as a user's name: its length, characters and case. The shop makes its names fit; a name a buyer types is held to it. */
export interface CustomPanelNames {
  /** At most 32: what a buyer can type. */
  min: number
  /** Not less than `min`. */
  max: number
  /** The characters it takes, as a character class. */
  chars: 'a-z0-9_' | 'a-zA-Z0-9_' | 'a-zA-Z0-9_-' | 'a-zA-Z0-9_.-'
  /** Lower-case letters alone: the shop's names are lowered, and so is a typed one. */
  lowercase: boolean
}

/** How the panel is told what has no word of its own. */
export interface CustomPanelValues {
  /** How a quota of none is sent: 0, null, or left out (see CustomPanelRecipe). */
  unlimited_traffic: 'zero' | 'null' | 'omit'
  /** How a term without end is sent. */
  never_expires: 'zero' | 'null' | 'omit'
  /** What `{{status}}` becomes for a client switched on (`active`; may be "true"); at most 100 characters. */
  on: string
  /** What it becomes for one switched off (`disabled`); not the same as `on`. */
  off: string
}

/** The request for each action: `create`, `get`, `delete` always, and `update` in a terms panel's recipe; the others when the panel has them (CustomPanelRecipe says what the shop does without each) — a package panel's recipe (`packages`) needs `enable`, `disable`, `packages` and `renew` too, its `update` («ویرایش مشخصات») optional. The answer of create, update, rotate, renew and add_days is not read: the client is read again with get. */
export interface CustomPanelRequests {
  create: CustomPanelRequest
  get: CustomPanelRequest
  update?: CustomPanelRequest
  delete: CustomPanelRequest
  enable?: CustomPanelRequest
  disable?: CustomPanelRequest
  reset?: CustomPanelRequest
  list?: CustomPanelRequest
  rotate?: CustomPanelRequest
  configs?: CustomPanelRequest
  test?: CustomPanelRequest
  create_on_hold?: CustomPanelRequest
  update_on_hold?: CustomPanelRequest
  /** «خواندن پکیج‌ها»: the packages the panel sells the shop now (read with `packages`), its catalogue: the server's inbounds. A package panel's recipe only, and required there. */
  packages?: CustomPanelRequest
  /** «تمدید با پکیج»: the package `{{package}}` bought again for the user — the panel adds it at once or queues it behind the one in use. A package panel's recipe only, and required there. */
  renew?: CustomPanelRequest
  /** «افزودن روز»: `{{add_days}}` whole days added to the user's term — extra days and grants of days on a package panel. A package panel's recipe only; without it neither is offered there. */
  add_days?: CustomPanelRequest
  /** «اعتبار پنل»: the shop's credit on the panel (read with `balance`), read by the scheduled sync and shown on the server (`panel_balance`); an account blocked stops its sales. */
  balance?: CustomPanelRequest
}

/** One HTTP request to the panel. Kept with every part present (a body's other kinds empty). */
export interface CustomPanelRequest {
  /** get, list, configs, test, packages and balance only read: GET or POST, never PUT, PATCH or DELETE. */
  method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  /** A template from `/`, joined to the server's address (`/api/user/{{username}}`): never a scheme, a host, a `.` or `..` segment (written `%2e` or not, between slashes, encoded slashes or backslashes), `//`, a space, `?` or `#`; at most 1000 characters. A value put into it is URL-encoded, and one that comes out empty or only dots (an `{{id}}` not read) fails the request before it is sent. */
  path: string
  /** Query parameters: [name, template]. */
  query: CustomPanelPair[]
  /** Headers: [name, template]; never Host, Content-Length, Transfer-Encoding or Connection. */
  headers: CustomPanelPair[]
  body: CustomPanelBody
  ok?: CustomPanelOk
}

/** A row of a query, the headers or a form: its name (at most 200 characters, no placeholder) and its value's template. */
export type CustomPanelPair = string[]

/** `none`; `json` — `json`, a JSON object's or list's text (at most 20000 characters) with placeholders inside its strings; `form` — `form` rows, sent form-encoded; `multipart` — `form` rows, sent as multipart/form-data (text fields, no files). The other kinds' parts are kept empty. */
export interface CustomPanelBody {
  type: 'none' | 'json' | 'form' | 'multipart'
  json: string
  form: CustomPanelPair[]
}

/** An extra test of a 2xx answer: the value at `path` equals `equals` (1 and "1", true and "true" the same) — else it is a refusal. */
export interface CustomPanelOk {
  path: string
  equals: CustomPanelScalar
}

/** A JSON scalar. */
export type CustomPanelScalar = string | number | boolean | null

/** Where an amount of traffic is, in bytes, kb, mb or gb (binary units). A quota of 0, null, missing or below 0 is none. */
export interface CustomPanelTraffic {
  path: string
  unit: 'bytes' | 'kb' | 'mb' | 'gb'
}

/** Where the deadline is: unix seconds, unix milliseconds, ISO 8601, or days left. 0, null, "" or missing is never — so on a panel that counts its days left down to 0 when a user ends, an ended user reads as never ending, and a switch made through the update sends at least one whole day: map the panel's own deadline (unix, ISO) where it gives one. */
export interface CustomPanelMoment {
  path: string
  unit: 'unix' | 'unix_ms' | 'iso' | 'days_left'
}

/** Where a term waiting for the first connection is, in seconds or days; read only while the deadline is never. Required when the recipe has `create_on_hold` or `update_on_hold`. */
export interface CustomPanelTerm {
  path: string
  unit: 'seconds' | 'days'
}

/** Where presence is: true/false, or the moment last seen (unix seconds or milliseconds, ISO 8601) — online when within 120 seconds. */
export interface CustomPanelPresence {
  path: string
  unit: 'bool' | 'unix' | 'unix_ms' | 'iso'
}

/** Where a count is (the IP limit; 0 unlimited). */
export interface CustomPanelCount {
  path: string
}

/** Where a user is in get's answer (`root`; with `many`, a list in which the user is the item whose name equals the username — none is no user, two are a failure) and where each of its values is in it; the same paths read each item of the list request's answer. Traffic used is `used`, or `upload` and `download`. */
export interface CustomPanelUser {
  root: string
  many: boolean
  /** With `many` only: where the answer says how many users match in all (a search's total): a list cut short that does not hold the user then reads as a failure, never as no such user. */
  total?: string
  /** Where the user's name is (required). */
  name: string
  /** Where its id on the panel is: what `{{id}}` stands for. */
  id?: string
  /** Where a second id of its is (a package panel's current plan, `active_plan.id`): what `{{second_id}}` stands for; a request using it is never sent when get read none. */
  second_id?: string
  used?: CustomPanelTraffic
  upload?: CustomPanelTraffic
  download?: CustomPanelTraffic
  limit: CustomPanelTraffic
  expire: CustomPanelMoment
  on_hold?: CustomPanelTerm
  /** Where its switch is, and the values (JSON scalars, 1 to 20) that mean switched on. */
  enabled: {
    path: string
    on: CustomPanelScalar[]
  }
  /** Where its subscription link is (without it, the server delivers no link); a relative one is put after `prefix` (an http(s) address), else after the panel's address's origin. */
  link?: {
    path: string
    prefix?: string
  }
  /** Where its config links are: a list of links, or one text of lines (or base64 of them). */
  configs?: {
    path: string
  }
  online?: CustomPanelPresence
  ip_limit?: CustomPanelCount
  /** Where the panel says the user has ended (`is_expired`, `[true]`): matched, it reads as ended now — a deadline already past kept as it is. */
  ended?: CustomPanelFlag
  /** Where its username and password are, for a server that hands them over (delivery `credentials` or `subscription_credentials`: the connector then gives them). Each a path, or blank ("", or left out): the username then the shop's own name for the user, the password the `secret` the shop last sent it (none without `secret`). Kept with both, blank as "". */
  credentials?: {
    username?: string
    password?: string
  }
}

/** Where the users are in the list request's answer (required with `requests.list`), and how many there are in all when the panel says it: a total above the users given is a list not read at once (the sync then reads client by client). */
export interface CustomPanelList {
  items: string
  total?: string
  /** How many users a page holds, 1 to 500: required when the list request holds `{{page}}` or `{{offset}}`, and not kept without them. */
  page_size?: number
}

/** Where a client's config links are in the configs request's answer (required with `requests.configs`): `json` — the value at `path`, a list of links or a text of lines; `text` — the whole body, its lines or base64 of them (`path` ""). */
export interface CustomPanelConfigsAnswer {
  path: string
  format: 'json' | 'text'
}

/** How the panel says what went wrong: how get says there is no such user (required), how create says the name is taken (the shop then tries its next name), how a create or a renewal — what buys — says the shop's account has not credit enough (`no_credit`, «اعتبار کافی نیست»: the change fails as «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.», the panel's words after it, and nothing was bought; days added buy nothing, so their refusals are the panel's own, whatever this says), and where its own words of a refusal are. */
export interface CustomPanelErrors {
  not_found: CustomPanelMatch
  taken?: CustomPanelMatch
  no_credit?: CustomPanelMatch
  /** Where the panel's words of a refusal are (shown, cut to 200 characters). */
  message?: string
}

/** An answer says it when its status is one in `status`, and/or the value at `path` holds `contains` (any case; path "" the whole answer, its text when it is no JSON; `contains` given without `path` is looked for in the whole answer). At least one of the two; given both, both must hold. A `path` without `contains` beside a `status` is not kept. A web page (a body whose first non-blank character is `<`: a web server's or a proxy's error page) is never the panel's word: it matches nothing and reads as an unexpected answer — the panel unreachable —, never as no such user. */
export interface CustomPanelMatch {
  status?: number[]
  path?: string
  contains?: string
}

/** A yes or no an answer says by a value: yes while the value at `path` is one of `values` (JSON scalars, 1 to 20; 1 and "1", true and "true" the same). */
export interface CustomPanelFlag {
  path: string
  values: CustomPanelScalar[]
}

/** How the shop makes a user's secret, what `{{secret}}` stands for (required by a recipe that uses it): `length` random characters of `chars` — digits; lower-case English letters and digits; or letters of both cases and digits. A new one for every request that sends it (a create, a rotate); the one sent is kept as the user's password unless get reads the panel's own (`user.credentials.password`). */
export interface CustomPanelSecret {
  /** 4 to 64 characters. */
  length: number
  chars: '0-9' | 'a-z0-9' | 'a-zA-Z0-9'
}

/** Where the packages are in the answer of the «خواندن پکیج‌ها» request (`requests.packages`), and each one's values — given, the recipe is a package panel's (CustomPanelRecipe). Each package becomes one of the server's inbounds: its key the inbound's key and `{{package}}`, its title the inbound's name, its terms its `package` (traffic, whole days, devices, price), which a plan paired with it must equal. */
export interface CustomPanelPackages {
  /** Where the list of packages is ("" or left out: the answer itself). */
  items?: string
  /** Where a package's key is: what `{{package}}` stands for. */
  key: string
  /** Where its title is. */
  title: string
  /** Where its traffic is; 0, null, missing, or one of `unlimited` is unlimited. */
  traffic: CustomPanelTraffic
  /** Words the panel writes at the traffic's path for unlimited traffic (`Unlimited`); each at most 100 characters. */
  unlimited?: string[]
  /** Where its whole days are (`full_period_days`); 0 or missing is a term without end. */
  days: string
  /** Where its device limit is; 0 or missing is none kept. */
  devices?: string
  /** Where its price is, in the panel's own currency: shown to the owner, never compared with the shop's prices. */
  price?: string
  /** How many packages a page holds, 1 to 500: required when the packages request holds `{{page}}` or `{{offset}}`, and not kept without them. */
  page_size?: number
}

/** Where the shop's credit is in the answer of the «اعتبار پنل» request (required with `requests.balance`): what is left to spend (`available`, the panel's own number, shown as it is) and whether the panel blocks the shop's account (`blocked`, an unpaid invoice: the server then sells nothing) — one of the two at least. Read by the scheduled sync into the server's `panel_balance`. */
export interface CustomPanelBalance {
  available?: string
  blocked?: CustomPanelFlag
}

/** A «پنل سفارشی» draft to run in full (`POST /servers/custom/trial`): the server form as for a test of it (ServerCustomTestRequest), and for a package panel's recipe the package to buy and the cost confirmed. */
export interface CustomPanelTrialRequest {
  /** The saved server this form belongs to. */
  id?: number
  driver: 'custom'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address its recipe's paths are joined to (`https://panel.example.com`, a path prefix kept): http(s), without credentials, query or fragment. Every request goes to it alone. */
  base_url: string
  /** For a recipe signing in with a token (`auth.mode` token): the panel's API token or key, what `{{token}}` stands for; printable, without a line break. Left out or blank: the stored token stays while the panel's address stays on the same host (after a host change it must be typed again). */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** For a recipe signing in with a username and password (`auth.mode` login or basic): a panel admin's username, what the sign-in request's `{{username}}` stands for (or what HTTP Basic sends); at most 128 characters. */
  username?: string
  /** For `auth.mode` login or basic: the admin's password, what `{{password}}` stands for (or what HTTP Basic sends). Left out or blank: the stored password stays while the panel's address stays on the same host. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** How to work the panel (CustomPanelRecipe), checked whole as it is saved — every problem at once under `recipe`, in the owner's words naming the request and field —, and kept as the check writes it. Left out: the stored recipe stays (a new server must have one). */
  recipe?: CustomPanelRecipe
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the last part of a client's subscription link (as the recipe reads it) instead of the panel's own: a full address without credentials, query or fragment. Blank: the link as read. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with (`credentials`: the recipe reads them, `user.credentials` mapped — a password from the panel, or the `secret` the shop sent), or the link and the username and password (`subscription_credentials`). Left out: the subscription link. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** Not read here: a pass is kept by a save of the server alone. */
  recipe_pass?: string
  /** Not read here: a save of the server alone takes it. */
  sell_untried?: boolean
  /** For a package panel's recipe (required there): the key of the package the test user is made on and renewed with, one the packages request lists. Not read for any other recipe. */
  package?: string
  /** For a package panel's recipe (true required there): the owner agrees the run buys that package and renews it once, on the shop's credit on the panel. Not read for any other recipe. */
  confirm_cost?: boolean
}

/** One read-only request to try on a «پنل سفارشی» draft, to see a real answer to map fields from: the server form as for `POST /servers/custom/trial` (`recipe` as far as it is written: only the sign-in and the request tried are read), and which request — `login` (the sign-in itself), `get` and `configs` (of the user `user` names; one using `{{id}}` or `{{second_id}}` reads it by get first, unseen), `list`, `test`, `packages` (the catalogue), `balance` (the shop's credit) — a list or a catalogue that pages asked its first page, of its answer part's `page_size` (required then). None of the recipe's writes is sent, and get, list, configs, test, packages and balance are a GET or a POST. */
export interface CustomPanelTryRequest {
  driver: 'custom'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name?: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address its recipe's paths are joined to (`https://panel.example.com`, a path prefix kept): http(s), without credentials, query or fragment. Every request goes to it alone. */
  base_url: string
  /** For a recipe signing in with a token (`auth.mode` token): the panel's API token or key, what `{{token}}` stands for; printable, without a line break. Left out or blank: the stored token stays while the panel's address stays on the same host (after a host change it must be typed again). */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** For a recipe signing in with a username and password (`auth.mode` login or basic): a panel admin's username, what the sign-in request's `{{username}}` stands for (or what HTTP Basic sends); at most 128 characters. */
  username?: string
  /** For `auth.mode` login or basic: the admin's password, what `{{password}}` stands for (or what HTTP Basic sends). Left out or blank: the stored password stays while the panel's address stays on the same host. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** The recipe as far as it is written (CustomPanelRecipe, parts of it left out or unfinished): its sign-in and the request tried are checked as a save checks them; the user, list, configs, packages, balance and errors parts are read when they are whole (the step's `read`), else left. */
  recipe: Record<string, unknown>
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the last part of a client's subscription link (as the recipe reads it) instead of the panel's own: a full address without credentials, query or fragment. Blank: the link as read. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with (`credentials`: the recipe reads them, `user.credentials` mapped — a password from the panel, or the `secret` the shop sent), or the link and the username and password (`subscription_credentials`). Left out: the subscription link. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active?: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** Not read here: a pass is kept by a save of the server alone. */
  recipe_pass?: string
  /** Not read here: a save of the server alone takes it. */
  sell_untried?: boolean
  /** The saved server this form belongs to: its kept secrets fill in blank ones while the address stays on the same host. */
  id?: number
  request: 'login' | 'get' | 'list' | 'configs' | 'test' | 'packages' | 'balance'
  /** For `get` and `configs`: the name of the user to read, as it is on the panel. */
  user?: string
}

/** A full test run of a «پنل سفارشی» draft on its panel. `ok` when every step that ran passed; then `pass` is what `recipe_pass` takes with the save (for this recipe, address and delivery alone). `test_user` is the name of the user the run made (null when none was made): it is deleted whatever happened, and a delete that failed says so in its step — remove it on the panel by hand. */
export interface CustomPanelTrialResponse {
  ok: boolean
  test_user: string | null
  steps: CustomPanelStep[]
  pass: string | null
}

export interface CustomPanelTryResponse {
  step: CustomPanelStep
}

/**
 * One step of a test run, or a request tried. `step`: `login` (the sign-in), `create` (the test user: a name that
 * fits the recipe's rule, `amotest` and random characters, the random part kept under a short longest name; 1 GB,
 * a deadline a day ahead, an IP limit of 1 when the recipe keeps a device limit — `user.ip_limit` mapped, and every create and update sending `{{ip_limit}}`), `get` (every mapped value read —
 * the id too when `user.id` is mapped, the second id when `user.second_id` is; not read as ended; the quota and
 * deadline as sent, the deadline within a day's rounding; switched on; that IP limit; a link when the delivery has
 * one, configs when it has them, a username and password when it hands them over), `configs` (the configs
 * request, for a delivery of configs whose configs get does not read), `update` (2 GB, two days ahead, an IP limit
 * of 2 when sent) and `get_updated` (those read back, the deadline moved on, still switched on), `disable` and `get_disabled` (switched
 * off), `enable` and `get_enabled`, `reset`, `rotate` and `get_rotated` (what the customer is handed changed: the
 * link where `user.link` is mapped, else the configs' credentials — those of the configs request read again when
 * they come from it —; for a delivery of the username and password, that or the username and password: either
 * changed passes, and where neither a link nor configs are read the username and password must have changed),
 * `list` (holds the test user, read page by page when its request pages,
 * unless its total says more users than it gave: then the sync reads the rest one by one, `one_by_one`), `delete`
 * and `get_deleted` (not found); `test` for a tried connection test, `balance` for a tried «اعتبار پنل». A package panel's run (CustomPanelRecipe:
 * `packages`) has `packages` first after the sign-in (the catalogue read, every item, the chosen package among
 * them), its `create` on that package with a new `secret` when the recipe has one, its `get` reading the package's
 * traffic, an end within a day of its days from now, switched on, what the delivery hands over and `second_id`
 * when mapped, its `update` and `get_updated` only with «ویرایش مشخصات» (the details read back), then `add_days`
 * (one day) and `get_extended` (the end a day later, give or take a day) when the recipe has `add_days`, `renew`
 * and `get_renewed` (found and switched on — the panel may queue the package), and no `reset`. `ok` it ran and passed; `skipped` it did not
 * run (the recipe has no such request, or a step before it failed — a failure stops the run but for the test
 * user's delete: a create answered by a 2xx its `ok` test fails, by a 2xx that is no JSON or by a redirect may
 * have made the user, which is then looked for and deleted, and an error no step expects deletes it too before it
 * shows). `request` is what was sent (null when nothing was: a token sign-in, a step skipped, a request whose time
 * was gone or that a value would break): the address, every header and the body as text, secrets masked (••••).
 * `status` and `answer` are the panel's (null when no answer came): the body as text, secrets masked — a JSON one
 * past 16 KB shortened and still JSON (lists keep their first items, long strings their start: `cut`). `read` is
 * what the shop read from it (a user's `name`, `id`, `used`, `upload`, `download`, `limit` in bytes, `expire` an
 * ISO moment or null for never, `on_hold` seconds, `enabled`, `link`, `configs`, `online`, `last_online`,
 * `ip_limit`, `second_id`, `ended`, `credentials` (the password masked) — a number too large for its column read
 * as no limit or never; the catalogue's `count` and `packages`, each as read — its `key`, `title`, `total_bytes`
 * (0 unlimited), `days` (0 never ends), `ip_limit` (0 none) and `price` (null when not mapped), as an inbound's
 * `package` names them —; the credit's `available` and `blocked`; a sign-in's `session`, what it
 * kept: `token` or `cookie`; a list's `count`, `total`, `holds_test_user` and `one_by_one`; for a tried get or
 * configs that found no such user, `found` false; for a tried list, `first`, its first item read as a user; null
 * when nothing) — a step that failed may carry it too, what it read all the same (a catalogue without the package
 * chosen, one with an untitled package). `problem` says why it failed, in the owner's words, with the panel's own after it — anything
 * secret in them shown as •••• —; null when it did not.
 */
export interface CustomPanelStep {
  step:
    | 'login'
    | 'packages'
    | 'create'
    | 'get'
    | 'configs'
    | 'update'
    | 'get_updated'
    | 'add_days'
    | 'get_extended'
    | 'renew'
    | 'get_renewed'
    | 'disable'
    | 'get_disabled'
    | 'enable'
    | 'get_enabled'
    | 'reset'
    | 'rotate'
    | 'get_rotated'
    | 'list'
    | 'delete'
    | 'get_deleted'
    | 'test'
    | 'balance'
  ok: boolean
  skipped: boolean
  request: {
    method: string
    url: string
    headers: CustomPanelPair[]
    body: string | null
  } | null
  status: number | null
  answer: string | null
  cut: boolean
  read: Record<string, unknown> | null
  problem: string | null
}

/** A «پنل سفارشی» recipe to build from the panel's API description (`POST /servers/custom/detect`): the server form's connection as for `POST /servers/custom/try` (its recipe not read), the source of the description, and whether to try the built recipe's reads on the panel. */
export interface CustomPanelDetectRequest {
  driver: 'custom'
  updated_at?: OpenedAt
  /** The location's name, as customers see it in the bot; at most 100 characters. Never a premium emoji's tag: one is chosen in `emoji_id`. */
  name?: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): on its location button as the icon, in its texts in the emoji's place. The name must start with an emoji while one is set. Blank or left out: none. */
  emoji_id?: string
  /** The panel's address its recipe's paths are joined to (`https://panel.example.com`, a path prefix kept): http(s), without credentials, query or fragment. Every request goes to it alone. */
  base_url?: string
  /** For a recipe signing in with a token (`auth.mode` token): the panel's API token or key, what `{{token}}` stands for; printable, without a line break. Left out or blank: the stored token stays while the panel's address stays on the same host (after a host change it must be typed again). */
  api_token?: string
  /** True empties the stored token. */
  clear_api_token?: boolean
  /** For a recipe signing in with a username and password (`auth.mode` login or basic): a panel admin's username, what the sign-in request's `{{username}}` stands for (or what HTTP Basic sends); at most 128 characters. */
  username?: string
  /** For `auth.mode` login or basic: the admin's password, what `{{password}}` stands for (or what HTTP Basic sends). Left out or blank: the stored password stays while the panel's address stays on the same host. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** Not read: the recipe is built from the description. */
  recipe?: Record<string, unknown>
  /** Whether to verify the panel's TLS certificate; off for a self-signed one. */
  verify_tls: boolean
  /** Request timeout in seconds, 5 to 120. */
  timeout: WholeNumberInput
  /** A base address to use before the last part of a client's subscription link (as the recipe reads it) instead of the panel's own: a full address without credentials, query or fragment. Blank: the link as read. */
  subscription_url?: string
  /** Every request to the panel goes through a SOCKS5 proxy (the panel's name looked up by the proxy), for a panel the shop's host cannot reach directly. Off: straight to the panel, and the proxy's fields are emptied. */
  proxy_enabled: boolean
  /** With `proxy_enabled`: the proxy's host name or IP address, without a scheme or a port (an IPv6 address may be in brackets); at most 255 characters. */
  proxy_host?: string
  /** With `proxy_enabled`: the proxy's port, 1 to 65535. */
  proxy_port?: WholeNumberInput
  /** With `proxy_enabled`: the proxy's username, at most 255 characters; blank for a proxy without a login. */
  proxy_username?: string
  /** With `proxy_enabled`: the proxy's password, only with a username. Left out or blank: the stored password stays while the proxy's host and port stay (after a change it must be typed again). */
  proxy_password?: string
  /** True empties the stored proxy password. */
  clear_proxy_password?: boolean
  /** What its customers get for a service («تحویل سرویس»): the subscription link, the client's config links each on its own, both, the username and password they sign in with (`credentials`: the recipe reads them, `user.credentials` mapped — a password from the panel, or the `secret` the shop sent), or the link and the username and password (`subscription_credentials`). Left out: the subscription link. */
  delivery?: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  /** «کانفیگ‌های داخل لینک»: whether customers may open the configs inside the link this server hands, each with its own link and QR code (only on a connector that gives configs, `configs` among its traits; read from the panel only when a customer opens them). Left out: on. */
  link_configs?: boolean
  /** How many active services it takes. Blank for no limit; 0 for full. */
  capacity?: WholeNumberInput
  /** The owner's notes, at most 1000 characters. */
  notes?: string
  /** Off: no new service is placed on it. */
  is_active?: boolean
  /** The colour of its button among a plan's locations in the bot: blue, green or red. Blank or left out: the client's default. */
  button_style?: '' | 'primary' | 'success' | 'danger'
  /** How many location buttons share its row in the bot. Left out: a row of its own. */
  button_row?: '1' | '2' | '3'
  /** Not read here: a pass is kept by a save of the server alone. */
  recipe_pass?: string
  /** Not read here: a save of the server alone takes it. */
  sell_untried?: boolean
  /** The saved server this form belongs to: its kept secrets fill in blank ones while the address stays on the same host. */
  id?: number
  /** `file`: the description is `document`. `address`: it is looked for at `base_url` (required then). */
  source: 'file' | 'address'
  /** For `file` (required there): the API description's text as the file holds it — OpenAPI 3.0 / 3.1 or Swagger 2.0, JSON or YAML —, at most 2 MiB (the route takes a body of up to 3 MiB, for the JSON escaping of it). Not read for `address`. */
  document?: string
  /** Whether to try the built recipe's reads on the panel (the sign-in, the connection test, the list's first page, the packages, the credit) when the form has the credentials its sign-in needs and an address. Left out: true. */
  check?: boolean
}

/** A «پنل سفارشی» recipe built from the panel's API description. `source` is where the description came from (`url`: where it was found at the panel's address; null for a file). `panel` is what the description says of itself (`standard` as written: `OpenAPI 3.0.3`, `OpenAPI 3.1.0`, `Swagger 2.0`). `connector` names the shop's own connector the description seems to be of — by that panel's own routes, its title breaking a tie — (its key, as `driver` takes it, and its label): recognition alone, the recipe is built and checked the same. `address.suggested` is the address the recipe's paths are joined to, from the description's first server not on a developer's machine (absolute, or relative to where it was found or to the given address's origin): never another origin than the one given — its scheme, host and port keep, the server's path taken —; with no address given, an absolute server as it is. Null when the given address already fits or none can be told — `note` says why either way. `recipe` is the recipe as built (CustomPanelRecipe, parts of it unfinished where a finding is `missing`; null when the description has no users at all), corrected by the checks' real answers. `findings` say how each part was found: `found` (the description says it plainly), `guessed` (by names and shapes, or from the panel's real answer), `confirm` (the owner must confirm it: a unit or a format the description does not state, a guessed convention), `missing` (to fill in the editor) — `part` the recipe's place, `label` the editor's words, `source` the operation or component it came from. `checks` are the reads tried on the panel, in order (null when none ran: `check` false, no address, a credential the sign-in needs missing, a sign-in not whole or not sure, the suggested address on another origin — a note says which; an empty list when the recipe makes no sign-in request and every read was passed over — POSTs, reads named as writes —, the notes saying why). `notes` are what was left out of the description and anything passed over. */
export interface CustomPanelDetectResponse {
  source: {
    kind: 'file' | 'address'
    url: string | null
  }
  panel: {
    title: string
    version: string
    standard: string
  }
  connector: {
    key: string
    label: string
  } | null
  address: {
    suggested: string | null
    note: string
  }
  recipe: Record<string, unknown> | null
  findings: CustomPanelDetectFinding[]
  checks: CustomPanelDetectCheck[] | null
  notes: string[]
}

/** How one part of a built recipe was found (CustomPanelDetectResponse). */
export interface CustomPanelDetectFinding {
  /** The recipe's place: `auth`, `requests.create`, `user.used`, `user.used.unit`, `errors.not_found`, `names` … */
  part: string
  /** The editor's words for it. */
  label: string
  state: 'found' | 'guessed' | 'confirm' | 'missing'
  /** Why, or what to do, in the owner's words. */
  note: string
  /** The description's operation or component it came from (`POST /clients/store`, `components.securitySchemes.BearerAuth`); null for none. */
  source: string | null
}

/** One read of a built recipe tried on the panel (CustomPanelDetectResponse): `sign_in`, `test` (the connection test), `list` (its first page), `packages`, `balance`. `request` is what was sent, its method and its path and query under the panel's address (null when nothing was: a token sign-in, a request whose time was gone); `status` and `excerpt` the panel's answer (null when none came) — the start of its body, every secret masked (••••). `note` says what was read when it passed, why it failed when not. */
export interface CustomPanelDetectCheck {
  step: 'sign_in' | 'test' | 'list' | 'packages' | 'balance'
  label: string
  ok: boolean
  note: string
  request: string | null
  status: number | null
  excerpt: string | null
}

/** Whether an inbound is sold on plans that sell the whole server. */
export interface InboundSellableRequest {
  is_selectable: boolean
}

export interface InboundsResponse {
  inbounds: ServerInboundRow[]
}

/** A server's free test accounts («اکانت تست»): whether it gives them, and what each gets. A test is made on every inbound the server sells. */
export interface ServerTestAccount {
  /** The server gives free tests (the bot settings switch them on for the shop as a whole). */
  test_enabled: boolean
  /** A test's traffic, in MB. */
  test_traffic_mb: number
  /** A test's term, in hours. */
  test_duration_hours: number
  /** The hours count from the customer's first connection; otherwise from the moment the test is made. */
  test_on_hold: boolean
}

export interface ServerTestAccountResponse {
  test_account: ServerTestAccount
}

/** A server's test terms, saved whole. Every refusal is returned at once, under its field. */
export interface ServerTestAccountRequest {
  opened?: OpenedSettings
  test_enabled: boolean
  /** 1 to 102,400 MB. */
  test_traffic_mb: WholeNumberInput
  /** 1 to 720 hours. */
  test_duration_hours: WholeNumberInput
  test_on_hold: boolean
}

export type ServerGrantStatus = 'running' | 'done' | 'cancelled'

/** A grant's part on one server («افزودن زمان و حجم»): the grant's terms and its progress there. It is applied a batch at a time. */
export interface ServerGrantRow {
  /** The part's id, as used in `/servers/{id}/grants/{grant}`. */
  id: number
  /** The mass gift («هدیه همگانی») this is a part of, when the grant covers more than this server; null for a grant for this server only. */
  mass_grant_id: number | null
  /** Only the agents' services (a mass gift for agents). */
  agents_only: boolean
  days: number
  traffic_bytes: number
  /** The reason the customers read with it. */
  reason: string | null
  /** Whether customers are notified in the bot. */
  notify: boolean
  /** Services still waiting for their first connection get it too, not only running ones. */
  include_unstarted: boolean
  status: ServerGrantStatus
  /** The active services it goes through: those on the server when it was issued, wherever they move meanwhile. The panel decides for each one, at its turn, whether it takes the grant. granted + skipped + failed is the progress. */
  total: number
  granted: number
  /** Services it did not apply to when their turn came (switched off, gone, ended, or still waiting for their first connection without `include_unstarted`). */
  skipped: number
  failed: number
  /** Of granted, skipped and failed, how many had been moved to another server by their turn; each was dealt with there and is counted here alone. */
  moved: number
  /** Why some of its services wait: what keeps the shop from using their panel (unreachable, a credential refused or missing…). It retries by itself; the other services go on. Null when none waits. */
  waiting_reason: string | null
  /** The last service the panel refused, and why. */
  last_failure: string | null
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
  finished_at: string | null
}

/** A server's grants card: its latest grants, and how many services a new grant would reach (from the stored data). */
export interface ServerGrantsResponse {
  grants: ServerGrantRow[]
  audience: GrantReach
}

export interface ServerGrantResponse {
  grant: ServerGrantRow
}

/** Days and traffic for the services on a server, to make up for an outage or as a gift. At least one amount must be above zero. It reaches the services running when it is issued, and those still waiting for their first connection only with `include_unstarted`. Customers are notified with the reason unless `notify` is false. */
export interface ServerGrantRequest {
  /** Whole days, 0 to 365; blank for none. */
  days?: WholeNumberInput
  /** Gigabytes, 0 to 10000; blank for none. */
  traffic_gb?: AmountInput
  /** A separate line of the message; at most 300 characters. */
  reason?: string
  notify?: boolean
  include_unstarted?: boolean
}

/** How the services move. `migrate` («مهاجرت»), while the source's panel answers: each client is read there, made on the target with what it has left, and deleted there. `rescue` («نجات»), when it does not: each is made on the target from the shop's own last copy (its last sync), the source is never asked, and the old client is kept on a list to remove once that panel answers again. */
export type ServerMigrationMode = 'migrate' | 'rescue'

/** `queued` until its first turn, `running`, and `paused` by the owner are the open ones: a server is the source of one at a time. Then `done`, `cancelled` by the owner, or `failed`: the target could take no more (full, switched off, no subscription links or configs to hand over; see `reason`). */
export type ServerMigrationStatus = 'queued' | 'running' | 'paused' | 'done' | 'cancelled' | 'failed'

/** A move of a server's services, every shop's, to another server («انتقال سرویس‌ها»). It covers the services on the server when it started and goes one service at a time: the page works it while open, the scheduler every minute by default («زمان‌بندی کارها»). Each customer gets the new link in their shop's bot, as for a single move. */
export interface ServerMigrationRow {
  /** As used in `/servers/{id}/migrations/{migration}`. */
  id: number
  source: NamedRef
  target: NamedRef
  mode: ServerMigrationMode
  /** Services support switched off move too, and stay switched off. */
  include_disabled: boolean
  /** Each customer is sent the new link. */
  notify: boolean
  /** Only these plans' services; null for every service. */
  plans: NamedRef[] | null
  status: ServerMigrationStatus
  /** The services it covers, counted when it started. moved + failed + skipped is the progress. */
  total: number
  moved: number
  /** Services it could not move; its details list each with why. */
  failed: number
  /** Services it had nothing to carry for when their turn came: ended by time or traffic, gone from their panel, moved or deleted meanwhile. */
  skipped: number
  /** The clients it left on a panel still there to be removed — the old ones a rescue left on the source's, any a panel did not say it deleted or made. Those removed since no longer count. */
  left_behind: number
  /** Why it is held at its current service: a panel out of reach (the target's, or the source's in a migration), and that service's client by name. It tries again by itself. Null while it moves. */
  waiting_reason: string | null
  /** Whose panel it waits for: `target`, or — in a migration only — `source`. When both are down, a panel in backoff is named before one whose last request failed, and the target before the source. Only a wait on the source is helped by «ادامه با حالت نجات» (`POST …/rescue`), since a rescue never asks the source. Null while it moves, or once the panel it waited for answers again (it goes on at its next turn). */
  waiting_on: 'source' | 'target' | null
  /** Why it failed: what keeps the target from taking more. */
  reason: string | null
  /** The latest service it could not move, and why. */
  last_failure: string | null
  /** Who started it. */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
  /** When its first turn began. */
  started_at: string | null
  finished_at: string | null
}

/** The old clients that moves of services left on the server's panel (a rescue's, mostly), and those of the «پرداخت به ازای مصرف» services that a restore of a shop's backup left out, still to remove: they would work again once it answers. The scheduler removes them once the panel answers again. */
export interface ServerMigrationLeftovers {
  pending: number
  /** Why the last try to remove one failed. */
  last_error: string | null
}

/** A server's «انتقال سرویس‌ها» card: its latest moves (from it), newest first, and the old clients that moves left on its panel. */
export interface ServerMigrationsResponse {
  migrations: ServerMigrationRow[]
  leftovers: ServerMigrationLeftovers
}

export interface ServerMigrationResponse {
  migration: ServerMigrationRow
}

/** A service a move could not carry, and why. */
export interface ServerMigrationFailure {
  id: number
  /** The service; null once it is deleted. */
  subscription_id: number | null
  /** Its client's name when it failed. */
  client: string
  /** Its shop; null once it is deleted. */
  shop: ShopRef | null
  reason: string
  created_at: string | null
}

export interface ServerMigrationDetailResponse {
  migration: ServerMigrationRow
  /** The latest 200, the latest first. */
  failures: ServerMigrationFailure[]
}

export interface ServerMigrationLeftoversResponse {
  leftovers: ServerMigrationLeftovers
}

/** What a move would cover, and the target to check. */
export interface ServerMigrationPreviewRequest {
  target_server_id?: number | null
  /** Default false. */
  include_disabled?: boolean
  /** Only these plans' services; null or empty for every service. */
  plan_ids?: number[] | null
}

/** What a move of the server's services would cover, from the stored data. */
export interface ServerMigrationPreview {
  /** The services it would move with these filters. */
  services: number
  /** Of which shops, the main bot's first. */
  shops: {
    shop: ShopRef
    services: number
  }[]
  /** The plans the services on the server are of, counted without the plan filter: its choices. */
  plans: {
    id: number
    name: string
    /** The plan's shop's name. */
    shop: string
    services: number
  }[]
  /** Services with no plan (a free test, one added by its link): moved only when no plan is chosen. */
  unplanned: number
  /** The target named, as it stands now; null when none was. */
  target: {
    /** Why it cannot take services now; null when it can. */
    problem: string | null
    /** How many more active services its capacity allows; null when no capacity is set. */
    room: number | null
  } | null
}

/** A move of the server's services, every shop's: the active ones (and those support switched off, with `include_disabled`), only some plans' with `plan_ids`. Ended services stay. Each customer is sent the new link unless `notify` is false. */
export interface ServerMigrationRequest {
  /** Another server that can take services now, not being emptied itself. */
  target_server_id: number
  mode: ServerMigrationMode
  /** Default true. */
  notify?: boolean
  /** Default false. */
  include_disabled?: boolean
  /** Only these plans' services; null or empty for every service. */
  plan_ids?: number[] | null
}

/** How many services a grant would reach, from the stored data: running ones, and ones still waiting for their first connection. */
export interface GrantReach {
  running: number
  unstarted: number
}

/** Who a mass gift reaches: `all` services, only the `agents`' services, one `server`'s, or one customer `group`'s (a group of the main shop). */
export type MassGrantAudience = 'all' | 'agents' | 'server' | 'group'

/** A mass gift's part on one server: a server grant, applied separately. */
export interface MassGrantPart {
  id: number
  server: NamedRef
  status: ServerGrantStatus
  total: number
  granted: number
  skipped: number
  failed: number
  /** Same as `ServerGrantRow.moved`. */
  moved: number
  /** Same as `ServerGrantRow.waiting_reason`. */
  waiting_reason: string | null
  last_failure: string | null
}

/** A grant: days and traffic for the running services on every server, or only the agents', one customer group's, or one server's (including grants made on a server's page). It has one part per server; its numbers are the parts' totals, and its status and end come from its parts. */
export interface MassGrantRow {
  id: number
  days: number
  traffic_bytes: number
  reason: string | null
  notify: boolean
  include_unstarted: boolean
  audience: MassGrantAudience
  /** The server, for the `server` audience. */
  server: NamedRef | null
  /** The customer group, for the `group` audience; also null once the group is deleted, after which the gift reaches no one else. */
  group: NamedRef | null
  status: ServerGrantStatus
  total: number
  granted: number
  skipped: number
  failed: number
  /** Same as `ServerGrantRow.moved`. */
  moved: number
  parts: MassGrantPart[]
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
  finished_at: string | null
}

/** The mass gift card: the latest grants (including those made on servers' pages), and how many services a new one would reach for each audience: everyone, the agents, each server, and each customer group of the main shop. */
export interface MassGrantsResponse {
  grants: MassGrantRow[]
  audience: {
    all: GrantReach
    agents: GrantReach
    servers: {
      id: number
      name: string
      running: number
      unstarted: number
    }[]
    /** The main shop's customer groups, in the admin's order, including groups with no running services. */
    groups: {
      id: number
      name: string
      running: number
      unstarted: number
    }[]
  }
}

export interface MassGrantResponse {
  grant: MassGrantRow
}

/** A server grant's terms (ServerGrantRequest) for every server at once, or only for the agents' services (sold by the bots of agents with an active agency), one customer group's, or one server's. */
export interface MassGrantRequest {
  /** Whole days, 0 to 365; blank for none. */
  days?: WholeNumberInput
  /** Gigabytes, 0 to 10000; blank for none. */
  traffic_gb?: AmountInput
  /** A separate line of the message; at most 300 characters. */
  reason?: string
  notify?: boolean
  include_unstarted?: boolean
  audience: MassGrantAudience
  /** For the `server` audience: the server's id (`ServerRow.id`). Blank otherwise. */
  server_id?: WholeNumberInput
  /** For the `group` audience: a customer group of the main shop (`CustomerGroupRow.id`). Blank otherwise. */
  group_id?: WholeNumberInput
}

export type BroadcastStatus = 'sending' | 'paused' | 'done' | 'cancelled'

/** Who a broadcast goes to: everyone, buyers, non-buyers, the inactive (no running service), a customer group, agents, or one server's customers. */
export type BroadcastAudience = 'all' | 'buyers' | 'non_buyers' | 'inactive' | 'group' | 'agents' | 'server'

export interface BroadcastButton {
  text: string
  url: string
}

/** A broadcast run («ارسال همگانی»): a message a bot admin sent with /broadcast, copied or forwarded to an audience; or (kind `unpin`) a run that removes an earlier broadcast's pins. */
export interface BroadcastRow {
  id: number
  kind: 'message' | 'unpin'
  /** For an unpin run: the broadcast whose pins it removes — null only for a row edited outside AmoBot to have none. Null for a message run. */
  source_id: number | null
  /** Copied by the bot (with the link buttons), or forwarded from its original sender — an unpin run's, its source's. Null when that is unknown: a row edited outside AmoBot to have no mode, or no source. */
  mode: 'copy' | 'forward' | null
  /** Who it went to — an unpin run's, its source's. Null when that is unknown: a row edited outside AmoBot to have no audience, or no source. */
  audience: {
    key: BroadcastAudience
    /** The group or server the audience names. */
    id: number | null
    label: string
  } | null
  /** Each message is pinned in its chat. */
  pin: boolean
  /** Chats where its message is still pinned (what unpin, «لغو پین», would remove). */
  pinned: number
  /** The link buttons under a copied message, as rows in reading order. */
  buttons: BroadcastButton[][]
  /** The message type, as Telegram names it: text, photo, video, animation, document, audio, voice, video_note, sticker, live_photo, paid_media, poll, location or contact; null for any other, and for an unpin run. */
  content: string | null
  /** Its text or caption, shortened. */
  excerpt: string | null
  status: BroadcastStatus
  /** Why a run being sent stands still, in words for the shop's admins: Telegram is out of reach, or refuses the bot's token. It goes on by itself from the same recipient. Null while messages go, and for a run that is not `sending`. */
  waits: string | null
  /** Of its `failed`, the recipients a worker that died was at, in words for the shop's admins: whether the message reached them is not known, and it is not sent again. Null for none. */
  note: string | null
  /** Recipients when it started; sent + blocked + failed is the progress. */
  total: number
  sent: number
  /** Recipients who blocked the bot. */
  blocked: number
  failed: number
  /** The bot admin who sent it; null for a run started from the panel. */
  admin: UserRef | null
  /** Who started it from a panel or the website: the agent's @bot, a bot admin's @username, tg:<id> or user#<id>, or the owner's login (which anyone but the owner sees as «پشتیبانی»). */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
  finished_at: string | null
  actions: {
    pause: boolean
    resume: boolean
    cancel: boolean
    unpin: boolean
  }
}

export interface BroadcastsResponse {
  broadcasts: BroadcastRow[]
  meta: PageMeta
}

export interface BroadcastResponse {
  broadcast: BroadcastRow
}

/** A secret as a settings screen sees it: never the value, only whether one is stored and a short hint to recognise it — dots, and the last four characters of a token or key at least 12 characters long (a password, or a shorter secret, shows dots alone). Empty while none is stored. */
export interface SecretState {
  set: boolean
  hint: string
}

export type ConfigGroup = 'app' | 'database' | 'telegram' | 'mail' | 'sms' | 'advanced'

export interface ConfigAppSettings {
  name: string
  /** APP_URL: the shop's public address, including any sub-folder. Every address the shop gives out is built on it. */
  url: string
  debug: boolean
  timezone: string
}

export interface ConfigTelegramSettings {
  token: SecretState
  username: string
  api_url: string
  /** Seconds. */
  poll_timeout: number
  webhook_secret: SecretState
}

/** How the shop sends email: `none`, or a mail driver's key (`DriverDescription.key`): `smtp`, an account on a mail server; `native`, the host's own mail through PHP's mail() (php.ini's sendmail_path); `resend`, Resend's API (resend.com), with an API key and the sender's domain verified there. */
export type MailTransport = 'none' | 'smtp' | 'native' | 'resend'

/** An SMTP connection's encryption: `tls` (STARTTLS, required), `ssl` (TLS from the first byte) or `none`. */
export type MailEncryption = 'tls' | 'ssl' | 'none'

/** The shop's email settings (MAIL_* in config.php), used for the website's sign-up and password reset codes and for notices to customers Telegram cannot reach: the transport, every mail driver described with its settings, and the sender. */
export interface ConfigMailSettings {
  transport: MailTransport
  /** The sender address of the shop's emails; empty means no email is sent. */
  from_address: string
  /** The sender name; empty means the shop's name. */
  from_name: string
  /** Every mail driver with its form. Its `sender` trait says which sender address it can use. */
  drivers: DriverDescription[]
  /** Each driver's settings, keyed by driver: the stored values, else the defaults. A secret is a SecretState. */
  values: Record<string, DriverValues>
}

/** How the shop sends one-time codes by SMS (a website's sign-in by phone number): `none`, or an SMS driver's key (`DriverDescription.key`): `ippanel`, IPPanel's pattern sending (an access key, one of the account's lines, and a pattern approved there whose one variable is the code). */
export type SmsDriver = 'none' | 'ippanel'

/** The shop's SMS settings (SMS_* in config.php), used for the websites' sign-in codes by phone number: the driver, whether agents' websites may send codes too, and every SMS driver described with its settings. */
export interface ConfigSmsSettings {
  driver: SmsDriver
  /** Whether agents' websites may send sign-in codes too. Every SMS is paid from the owner's one account. */
  agents: boolean
  /** Every SMS driver with its form. */
  drivers: DriverDescription[]
  /** Each driver's settings, keyed by driver: the stored values, else the defaults. A secret is a SecretState. */
  values: Record<string, DriverValues>
}

export interface ConfigAdvancedSettings {
  log_level: string
  /** Minutes. */
  session_lifetime: number
  session_secure_cookie: boolean
  /** Seconds. */
  http_timeout: number
  cron_token: SecretState
}

/** The installation's configuration, read from config.php. */
export interface ConfigSettingsResponse {
  file: {
    path: string
    exists: boolean
    writable: boolean
  }
  groups: {
    app: ConfigAppSettings
    database: DatabaseSettings
    telegram: ConfigTelegramSettings
    mail: ConfigMailSettings
    sms: ConfigSmsSettings
    advanced: ConfigAdvancedSettings
  }
  meta: {
    /** Windows-style groups: one IANA id per zone, labelled "(UTC+03:30) وقت ایران". */
    timezones: {
      id: string
      label: string
    }[]
    log_levels: string[]
    /** The cron trigger address with its token masked; null without a token. The full address is at `GET /api/admin/settings/config/cron-url`. */
    cron_url: string | null
    /** The main bot's webhook address, with its secret masked. */
    webhook_url: string
  }
}

export interface CronUrlResponse {
  /** The full cron trigger address, token included, for the copy button; null without a token. */
  url: string | null
}

/** A Telegram account that is the owner in the main bot, as the main bot knows it. */
export interface OwnerTelegramAccount {
  telegram_id: number
  /** Its name in the main bot; null while it has not written to it. */
  name: string | null
  /** Its @username, without the @; null for none. */
  username: string | null
}

export interface OwnerTelegramResponse {
  /** Oldest first; five at most. */
  accounts: OwnerTelegramAccount[]
  /** Until when the link made last may be opened; null with none open. */
  link_open_until: string | null
}

/** A new owner link asked from the panel: the panel's password typed again, so a session alone makes no account the owner. */
export interface OwnerTelegramLinkRequest {
  /** The owner's current panel password, as typed. Blank or wrong is a 422 on it, and nothing is made; a wrong one counts as a failed sign-in. */
  current_password: string
}

export interface OwnerTelegramLinkResponse {
  link: {
    /** The one-time link to open from the account that is to be the owner. Shown once: it is kept as a hash alone. */
    url: string
    expires_at: string
  }
  accounts: OwnerTelegramAccount[]
  link_open_until: string | null
}

export interface BotIdentity {
  id: number
  username: string
  name: string
}

export interface BotIdentityResponse {
  bot: BotIdentity
}

/** The database server a probe reached. */
export interface DatabaseCheck {
  /** The server and its version: "MariaDB 10.4.32", "SQLite 3.45.1" */
  version: string
  /** The number of tables in the database */
  tables: number
}

export interface DatabaseCheckResponse {
  database: DatabaseCheck
}

/** One group of the config.php settings, saved whole (`PUT /settings/config/{group}`), with the fields `ConfigSettingsResponse.groups` lists for it. A secret left blank or out keeps the stored one; `clear_<name>: true` empties it. */
export type ConfigSettingsRequest = ConfigAppRequest | ConfigTelegramRequest | ConfigMailRequest | ConfigSmsRequest | ConfigAdvancedRequest | DatabaseRequest

export interface ConfigAppRequest {
  opened?: OpenedSettings
  name: string
  url: string
  debug: boolean
  /** An IANA time zone id (one of `meta.timezones`). */
  timezone: string
}

export interface ConfigTelegramRequest {
  opened?: OpenedSettings
  /** Left out or blank: the stored token stays, as long as the Bot API address (`api_url`) stays on the same host. */
  token?: string
  clear_token?: boolean
  /** The bot's username, with or without the @; blank for none. */
  username?: string
  /** The Bot API's address: http(s) with a host, without credentials, ? or #. Moving it to another origin (scheme, host or port) sends every bot's token there, agents' included, so the save then needs `current_password`. Any change of it, its path on the same server too, is the owner's themselves alone: an admin of the main bot is refused it (403), the password never judged. */
  api_url: string
  /** The owner's current panel password. Read only when `api_url` moves to another origin: blank or wrong (a wrong one counts as a failed sign-in) is a 422 on it, and nothing is saved. */
  current_password?: string
  /** Seconds, 1 to 60. */
  poll_timeout: WholeNumberInput
  /** The secret part of the main bot's webhook address. A new one is the owner's themselves alone: an admin of the main bot is refused it (403). */
  webhook_secret?: string
  clear_webhook_secret?: boolean
}

/** The shop's email settings, saved whole: the transport and, for a mail driver, its settings and the sender. One closed shape per transport; the other drivers' stored settings are not changed. */
export type ConfigMailRequest = MailNoneRequest | MailSmtpRequest | MailNativeRequest | MailResendRequest

/** No email. The drivers' stored settings are kept, so they can be switched back on. */
export interface MailNoneRequest {
  opened?: OpenedSettings
  transport: 'none'
}

/** An account on a mail server, over SMTP. */
export interface MailSmtpRequest {
  opened?: OpenedSettings
  transport: 'smtp'
  /** Such as mail.example.com, without scheme or port. */
  host: string
  /** 1 to 65535: usually 587 with tls, 465 with ssl, 25 without. */
  port: WholeNumberInput
  encryption: MailEncryption
  /** Blank for none. */
  username?: string
  /** Left out or blank: the stored password stays, as long as the host, port, encryption and username stay the same. */
  password?: string
  /** True empties the stored password. */
  clear_password?: boolean
  /** An email address (stored in lower case). */
  from_address: string
  /** At most 64 characters; blank for the shop's name. */
  from_name?: string
}

/** The host's own mail, sent with PHP's mail(). */
export interface MailNativeRequest {
  opened?: OpenedSettings
  transport: 'native'
  /** An email address (stored in lower case). */
  from_address: string
  /** At most 64 characters; blank for the shop's name. */
  from_name?: string
}

/** Resend's API. */
export interface MailResendRequest {
  opened?: OpenedSettings
  transport: 'resend'
  /** Resend's API key (re_…, from resend.com › API Keys). Left out or blank: the stored key stays. A key is required. */
  resend_key?: string
  /** True empties the stored key. */
  clear_resend_key?: boolean
  /** An email address (stored in lower case). */
  from_address: string
  /** At most 64 characters; blank for the shop's name. */
  from_name?: string
}

/** Where to send the test email. */
export interface MailTestRequest {
  /** An email address. */
  to: string
}

export interface MailTestResponse {
  /** True: the transport accepted it. Whether it reaches the inbox is up to the mail server. */
  sent: boolean
}

/** The shop's SMS settings, saved whole: the driver and, for an SMS driver, its settings and whether agents' websites may send codes too. One closed shape per driver; the other drivers' stored settings are not changed. */
export type ConfigSmsRequest = SmsNoneRequest | SmsIppanelRequest

/** No SMS. The drivers' stored settings, and whether agents may send codes, are kept, so they can be switched back on. */
export interface SmsNoneRequest {
  opened?: OpenedSettings
  driver: 'none'
}

/** IPPanel's pattern sending (its Edge API). */
export interface SmsIppanelRequest {
  opened?: OpenedSettings
  driver: 'ippanel'
  /** IPPanel's access key (its panel's «توسعه‌دهندگان ← کلیدهای دسترسی»), sent as it is. Left out or blank: the stored key stays, as long as `api_url` stays on the same origin. A key is required. */
  api_key?: string
  /** True empties the stored key. */
  clear_api_key?: boolean
  /** One of the account's lines: 3000505, +983000505, 0098… — stored in E.164 (+983000505). */
  from: string
  /** The approved pattern's code, as IPPanel's panel shows it. */
  pattern: string
  /** The pattern's variable the code fills (`code` for %code%), with or without its %. */
  variable: string
  /** IPPanel's API address; https://edge.ippanel.com/v1 unless IPPanel gave another. */
  api_url: string
  /** Whether agents' websites may send sign-in codes too, on the owner's account. */
  agents: boolean
}

/** Where to send the test code. */
export interface SmsTestRequest {
  /** A mobile number: 09121234567, +989121234567, 0098… (Persian digits too). */
  to: string
}

export interface SmsTestResponse {
  /** True: the provider accepted it. Whether it reaches the phone is up to the provider and the operator. */
  sent: boolean
  /** The test code sent, for the owner to match against the SMS. */
  code: string
}

/** What the SMS account has left to send with, in its provider's unit. */
export interface SmsCredit {
  /** Whole units. */
  amount: number
  /** The unit in Persian: «ریال» for IPPanel, which keeps credit in Rial. */
  unit: string
}

export interface SmsCreditResponse {
  /** The account's credit by the saved settings; null when the driver tells none. */
  credit: SmsCredit | null
}

export interface ConfigAdvancedRequest {
  opened?: OpenedSettings
  /** One of `meta.log_levels`; anything else is refused. */
  log_level: string
  /** Minutes, 5 to 43200. A change is the owner's themselves alone: an admin of the main bot is refused it (403). */
  session_lifetime: WholeNumberInput
  /** A change is the owner's themselves alone: an admin of the main bot is refused it (403). */
  session_secure_cookie: boolean
  /** Seconds, 5 to 120. */
  http_timeout: WholeNumberInput
  cron_token?: string
  clear_cron_token?: boolean
}

/** A token to check with Telegram. Blank or left out: the stored token. */
export interface TelegramTestRequest {
  token?: string
}

/** A server, as the plan form and the plans table show it. */
export interface PlanServerRef {
  id: number
  name: string
  is_active: boolean
  /** As on the servers screen: null if never checked, false if it serves no subscription links. Either way customers are not offered the entry while the server hands them the link (a server delivering configs alone needs none: `unsellable_reason` says what holds it back). */
  serves_subscriptions: boolean | null
}

export interface PlanInboundRef {
  id: number
  remark: string | null
  /** Null when it is not a single protocol (a PasarGuard group). */
  protocol: string | null
  /** Null when it has no port of its own (a PasarGuard group). */
  port: number | null
  enabled: boolean
  is_selectable: boolean
  /** On a server that sells fixed packages (`sells_packages`) the inbound is one of its packages, with its terms; null on every other server. */
  package: InboundPackage | null
}

/** A server a plan is sold on. `inbounds` is what a purchase gets today (resolved for whole-server entries). */
export interface PlanServerEntry {
  server: PlanServerRef
  all_inbounds: boolean
  /** This install lacks the server's connector: nothing is known of its panel, and no gift of days, traffic or devices is given on it. */
  connector_missing: boolean
  /** The server's panel has no inbounds (its connector's `inbounds` trait false): a purchase gets everything it serves, `inbounds` is empty and the entry is the whole server. False for a connector this install lacks. */
  sold_whole: boolean
  /** The server's panel sells fixed packages (`packages` among its capabilities): the entry is the one package a purchase is made on and a renewal buys again (`inbounds`, its `package`), whose traffic, duration and devices are the plan's. False for a connector this install lacks. */
  sells_packages: boolean
  /** The server's panel holds a service to its number of devices (`ip_limit` among its capabilities): without it no gift of devices is given on it. False for a connector this install lacks. */
  limits_devices: boolean
  inbounds: PlanInboundRef[]
  /** Why customers are not offered this entry now (the server is switched off, serves no subscription links while it hands customers the link, delivers configs on a connector that gives none, is full, has no sellable inbound…); null when they are. */
  unsellable_reason: string | null
}

export interface PlanCategoryRef {
  id: number
  name: string
  is_active: boolean
}

/** A plan category. */
export interface PlanCategoryRow {
  id: number
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (Telegram's custom emoji id): on its buttons as their icon, in its texts in the emoji's place. The name itself stays plain everywhere else. Null for none. */
  emoji_id: string | null
  is_active: boolean
  sort: number
  counts: {
    plans: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A plan, as the list shows it. */
export interface PlanRow {
  id: number
  /** Null when uncategorised (listed under "سایر پلن‌ها" when the shop has categories). */
  category: PlanCategoryRef | null
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (Telegram's custom emoji id): on its buttons as their icon, in its texts in the emoji's place. The name itself stays plain everywhere else. Null for none. */
  emoji_id: string | null
  description: string | null
  /** Toman. For a plan priced in another currency (`price_currency`), what `base_prices` come to at that currency's pricing rate, rounded up to the shop's step («نرخ ارز»), kept up to date as the rate moves. */
  price: string
  /** The price of a customer's first purchase in the shop («قیمت خرید اول»), below `price`; "0.00" makes the first purchase free. Null for none: everyone pays `price`. Renewals are always at `price`. */
  first_purchase_price: string | null
  /** The price for agents and members of groups with agent prices («همکار») («قیمت نماینده»), below `price`, for purchases and renewals. Null for none. */
  agent_price: string | null
  /** A note shown under the bot's checkout for this plan («یادداشت پیش‌فاکتور»), for purchases and renewals; null for none. */
  checkout_note: string | null
  /** The colour of its button in the bot's plan list; null for the client's default. */
  button_style: ButtonStyle | null
  /** How many buttons share its row there: 1 for a row of its own, or 2 or 3 (consecutive buttons with the same number share rows). */
  button_row: number
  /** The label its card wears in the mini app and on the website; null for none. */
  badge: PlanBadge | null
  /** The term in whole days, rounded up; 0 only for no time limit. `duration_hours` is exact. */
  duration_days: number
  /** The term in hours from the first connection (a daily plan's is days × 24); 0 for no time limit. */
  duration_hours: number
  /** Gigabytes, decimals allowed; 0 for unlimited */
  traffic_gb: number
  /** Devices at once; 0 for unlimited */
  ip_limit: number
  /** The plan's own prices for extra traffic, time and devices, in `price_currency`; null to use the shop's (the bot settings' `extra_…`). */
  extras: ExtraPrices | null
  servers: PlanServerEntry[]
  /** Why the bot does not offer the plan now, apart from its switch: its currency's rate is not usable now (stale, held, or waiting for the owner — `GET /rates` says why), it has no server, the owner keeps it from an agent's shop, an agent's selling is suspended, none of its servers can sell (each entry says why — a server the owner keeps from the shop among them), or an agent's traffic does not cover it. Null when it is offered. */
  unsellable_reason: string | null
  is_active: boolean
  /** «در خرید»: offered to new purchases (the bot's, the mini app's and the website's plan lists). Off: a renewal-only plan. */
  for_purchase: boolean
  /** «در تمدید»: offered in renewals — its own customers renew on it, and others may switch to it. Off: its customers do not renew on it — they pick another plan of the same server with the same inbounds while «تغییر پلن در تمدید» is on (`renewal_plan_change`) and one is offered, else their renewal is refused —, and auto-renewal stops. */
  for_renewal: boolean
  /** An agent's plan the owner keeps from sale (the agent's panel: «پنهان‌شده توسط پشتیبانی»), whatever its switch: only the owner's agents page (`PUT /agency/agents/{id}/hidden`) changes it; a copy keeps it. Always false in the main shop. */
  hidden_by_owner: boolean
  sort: number
  counts: {
    /** Its active services. */
    active_subscriptions: number
    /** Its sold orders: paid, being delivered or delivered. */
    sales: number
    /** All orders placed for it, whatever their status. A plan with any orders or services cannot be deleted (switch it off instead). */
    orders: number
    /** All services sold on it, ended ones included. */
    subscriptions: number
  }
  created_at: string | null
  updated_at: SavedAt
  /** «ارز قیمت»: the currency the plan's prices are written in; IRT for Toman. */
  price_currency: CurrencyCode
  /** The plan's prices as written in `price_currency` (decimal text at its scale); null for a Toman plan. `price`, `first_purchase_price`, `agent_price` and `gb_price` are what they come to in Toman. */
  base_prices: {
    price: string
    first_purchase_price: string | null
    agent_price: string | null
    /** A `usage` plan's price per GB; null for a plan by the term. */
    gb_price: string | null
  } | null
  /** «قیمت ثابت ارزی»: the plan's regular price in other currencies, by code (decimal text), charged as it is by a payment method in that currency (NOWPayments' dollars) instead of converting its Toman; a first-purchase or agent price and any discount take the same share off it. Empty for none. */
  fixed_prices: Record<string, string>
  /** The pricing rate (Toman per unit of `price_currency`) its Toman prices were last worked out at; null for a Toman plan. */
  priced_rate: string | null
  billing: PlanBilling
  /** «قیمت هر گیگابایت»: a `usage` plan's price per GB, in Toman — for a plan priced in another currency what `base_prices.gb_price` comes to at its pricing rate, rounded up to whole Toman (never the shop's rounding step), kept up to date as the rate moves; while the rate is not usable the last one stands, and its services are charged at it (the plan is not sold meanwhile). `price` is then a one-time creation fee. Null for a plan by the term. */
  gb_price: string | null
}

export interface PlanOptionServer {
  id: number
  name: string
  is_active: boolean
  /** As on the servers screen: null if never checked, false if it serves no subscription links. Either way customers are not offered the entry while the server hands them the link (a server delivering configs alone needs none: `unsellable_reason` says what holds it back). */
  serves_subscriptions: boolean | null
  driver_label: string
  /** This install lacks the server's connector: nothing is known of its panel, and no gift of days, traffic or devices is given on it. */
  connector_missing: boolean
  /** The server's panel has no inbounds (its connector's `inbounds` trait false): a sale gets everything it serves, and an entry on it takes `all_inbounds: true`. False for a connector this install lacks. */
  sold_whole: boolean
  /** The server's panel sells fixed packages (`packages` among its capabilities): its inbounds are those packages (each with its `package`), and an entry on it picks exactly one — on sale, its traffic, duration (days × 24 hours) and devices the plan's —, never `all_inbounds`. False for a connector this install lacks. */
  sells_packages: boolean
  /** The server's panel holds a service to its number of devices (`ip_limit` among its capabilities): without it no gift of devices is given on it. False for a connector this install lacks. */
  limits_devices: boolean
  /** The server's panel switches a client off and on (`switches` among its capabilities; a «پنل سفارشی» recipe that cannot switch, false): a `usage` plan («پرداخت به ازای مصرف») is sold only on such a server that sells no packages — any other is refused under `servers`. False for a connector this install lacks. */
  switches: boolean
  inbounds: PlanInboundRef[]
  /** Why nothing can be sold on the server now (switched off, no subscription links for a server delivering them, configs on a connector that gives none, full…); null when it can. */
  unsellable_reason: string | null
}

/** The servers, inbounds and categories the plan form can use. */
export interface PlanOptions {
  categories: PlanCategoryRef[]
  servers: PlanOptionServer[]
}

export interface PlansResponse {
  plans: PlanRow[]
}

export interface PlanResponse {
  plan: PlanRow
}

export interface PlanCategoriesResponse {
  categories: PlanCategoryRow[]
}

export interface PlanCategoryResponse {
  category: PlanCategoryRow
}

/** A plan's whole form, to add or update it: its texts, its price, what it gives (0 means no limit for the term, the traffic and the devices), its category, and the servers it is sold on (the list replaces the current one). */
export interface PlanRequest {
  updated_at?: OpenedAt
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): the name must start with an emoji while one is set. Blank or null for none. Left out: none for a new one; an existing one keeps its own while its name still starts with an emoji. */
  emoji_id?: string | null
  /** Shown with the plan in the bot; blank for none. */
  description?: string
  /** In `price_currency`: whole Toman, or at most that currency's decimals; 0 for a free plan. A `usage` plan's is its one-time creation fee: blank is 0. */
  price: CurrencyAmountInput
  /** The term in hours from the first connection (a daily plan's is days × 24); 0 never ends. This or `duration_days` is required; when both are sent, this one is used. */
  duration_hours?: WholeNumberInput
  /** The term in whole days (the older alternative to `duration_hours`); 0 never ends. */
  duration_days?: WholeNumberInput
  /** Gigabytes; 0 for unlimited, which an agent's shop refuses (its traffic is prepaid). */
  traffic_gb: AmountInput
  /** Devices at once; 0 for unlimited. */
  ip_limit: WholeNumberInput
  /** The price of a customer's first purchase in the shop («قیمت خرید اول»), in `price_currency` below `price` (in Toman too, after rounding); 0 makes it free. Blank or null for none. Left out: none for a new plan, unchanged for an existing one. */
  first_purchase_price?: CurrencyAmountInput | null
  /** The price for agents and members of groups with agent prices («قیمت نماینده»), in `price_currency` below `price` (in Toman too, after rounding). Blank or null for none. Left out: none for a new plan, unchanged for an existing one. */
  agent_price?: CurrencyAmountInput | null
  /** A note shown under the bot's checkout for this plan, at most 500 characters. Blank or null for none. Left out: none for a new plan, unchanged for an existing one. */
  checkout_note?: string | null
  /** The colour of its button in the bot's plan list: blue, green or red. Blank or null for the client's default. Left out: the default for a new plan, unchanged for an existing one. */
  button_style?: '' | 'primary' | 'success' | 'danger' | null
  /** How many buttons share its row there, 1 to 3. Left out: a row of its own for a new plan, unchanged for an existing one. */
  button_row?: WholeNumberInput
  /** The label its card wears in the mini app and on the website (a PlanBadge). Blank or null for none. Left out: none for a new plan, unchanged for an existing one. */
  badge?: '' | 'bestseller' | 'recommended' | 'vip' | null
  /** The plan's own prices for extra traffic, time and devices, in `price_currency`; null to use the shop's. Left out: the shop's for a new plan, unchanged for an existing one. */
  extras?: ExtraPricesRequest | null
  /** A category id (`PlanCategoryRow.id`); blank or 0 for none. */
  category_id?: WholeNumberInput
  /** At least one, each server once. */
  servers: PlanServerEntryInput[]
  /** Left out: on for a new plan, unchanged for an existing one. */
  is_active?: boolean
  /** «در خرید» (Left out or null: on for a new plan, unchanged for an existing one; anything but a boolean is a 422). Both off is refused — switch the plan off with `is_active` instead. */
  for_purchase?: boolean | null
  /** «در تمدید» (Left out or null: on for a new plan, unchanged for an existing one; anything but a boolean is a 422). */
  for_renewal?: boolean | null
  /** «ارز قیمت». Left out: IRT for a new plan, unchanged for an existing Toman one; an existing plan priced in another currency is refused without it (a 422 on `price_currency`: a form that knows of no currencies would send Toman as that currency's numbers). A currency whose rate is not usable now is refused (a 422 on `price_currency` saying why): its prices would come to no Toman. */
  price_currency?: CurrencyCode
  /** «قیمت ثابت ارزی»: the regular price in other currencies, by code, each above zero at most at its decimals; not IRT nor `price_currency`. Null or {} for none. Left out: none for a new plan, unchanged for an existing one. Refusals under `fixed_prices.<CODE>`. */
  fixed_prices?: Record<string, CurrencyAmountInput> | null
  /** How the plan is paid for (PlanBilling). Blank, null or left out: `term` for a new plan, unchanged for an existing one. Changed only while no order or service points at the plan, and to `usage` only while no prize or gift gives it (else a 422 on `billing`, which says where it is given). A `usage` plan has no term (`duration_hours`/`duration_days` 0, blank or left out), no traffic (`traffic_gb` 0, blank or left out — in an agent's shop too), no renewals (`for_renewal` left out is off; on is a 422), no `extras` of its own (anything but null is a 422), and is sold only on servers whose panel switches a client off and on and sells no packages (a 422 on `servers`); `price` is its one-time creation fee (0: free). */
  billing?: '' | 'term' | 'usage' | null
  /** «قیمت هر گیگابایت» of a `usage` plan, in `price_currency`, above zero: whole Toman, or up to that currency's decimals and 4 at least (0.025 dollars) — in Toman it comes to whole Toman, rounded up, at most 100,000,000 (more is a 422 on `gb_price`; past it at a later rate the plan is not sold). Required for a new usage plan; blank, null or left out, an existing usage plan keeps its own — but not one written in the currency the save changes from (a 422 on `gb_price`). Ignored for a plan by the term. */
  gb_price?: CurrencyAmountInput | null
}

/** A bulk change of several plans' prices: raise or lower the named prices by a percent or a number of Toman, rounding each new price to the nearest step. A plan without one of the named prices still has none afterwards. */
export interface PlanPricesRequest {
  /** The plans to change; at least one. */
  plan_ids: number[]
  direction: 'increase' | 'decrease'
  /** A percent of each price (at most 1000, or 100 for a decrease), or a number of Toman. */
  mode: 'percent' | 'amount'
  /** The percent (decimals allowed) or whole Toman; above zero. */
  value: AmountInput
  /** Each new price is rounded to the nearest multiple of this; 1 means whole Toman. */
  round_to: 1 | 100 | 1000 | 10000
  /** Which prices change: the price, the first-purchase price, the agent price, a `usage` plan's price per GB (a plan by the term has none to change; one brought to nothing is refused). A plan priced in another currency takes a percent on its price per GB as written to the nearest of its places (the currency's, 4 at least). */
  prices: ('price' | 'first_purchase_price' | 'agent_price' | 'gb_price')[]
}

/** A bulk change of several plans' prices as it is made: the change previewed (PlanPricesRequest) and, to make exactly the change the preview showed, each plan's prices as the preview showed them. */
export interface PlanPricesChangeRequest {
  /** The plans to change; at least one. */
  plan_ids: number[]
  direction: 'increase' | 'decrease'
  /** A percent of each price (at most 1000, or 100 for a decrease), or a number of Toman. */
  mode: 'percent' | 'amount'
  /** The percent (decimals allowed) or whole Toman; above zero. */
  value: AmountInput
  /** Each new price is rounded to the nearest multiple of this; 1 means whole Toman. */
  round_to: 1 | 100 | 1000 | 10000
  /** Which prices change: the price, the first-purchase price, the agent price, a `usage` plan's price per GB (a plan by the term has none to change; one brought to nothing is refused). A plan priced in another currency takes a percent on its price per GB as written to the nearest of its places (the currency's, 4 at least). */
  prices: ('price' | 'first_purchase_price' | 'agent_price' | 'gb_price')[]
  /** Each plan's prices as the preview showed them: its `changes`' `id` and `before`. Sent, the change is the one previewed or none: a plan whose prices moved since (another change meanwhile, or this one sent again) is refused with a 422 on `plan_ids` naming it. Left out, the change is applied to the prices as they are. */
  previewed?: {
    id: number
    /** The plan's prices as `before` of the preview gave them (PlanPrices). `gb_price` left out reads as null, as a plan by the term has none. */
    before: {
      price: string
      first_purchase_price: string | null
      agent_price: string | null
      gb_price?: string | null
    }
  }[]
}

export interface PlanPrices {
  price: string
  first_purchase_price: string | null
  agent_price: string | null
  /** A `usage` plan's price per GB; null for a plan by the term. */
  gb_price: string | null
}

export interface PlanPricesPreviewResponse {
  /** Every plan named, in the plans list's order. */
  changes: {
    id: number
    name: string
    before: PlanPrices
    after: PlanPrices
    /** Why the plan cannot take the change: a price below zero or above the maximum, one that comes to 0 only by its rounding (all of it taken off is taken as meant), or a first-purchase or agent price no longer below the price. Null when it can. */
    problem: string | null
  }[]
}

/** A server the plan is sold on: the whole server (every inbound marked sellable at purchase time) or the picked inbounds. On a server whose `sold_whole` is true (its connector has no inbounds) an entry takes `all_inbounds: true`; on one whose `sells_packages` is true, exactly one package in `inbound_ids` (never `all_inbounds`), whose traffic, duration and devices must be the plan's — else a 422 «پکیج «…» روی سرور «…» با حجم، زمان یا تعداد کاربر این پلن یکی نیست.» */
export interface PlanServerEntryInput {
  server_id: number
  /** Left out: only the picked inbounds. */
  all_inbounds?: boolean
  /** Enabled inbounds of this server (`PlanInboundRef.id`); empty for the whole server. */
  inbound_ids?: number[]
}

/** A plan category to add or update. */
export interface PlanCategoryRequest {
  updated_at?: OpenedAt
  /** Unique in the shop. */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): the name must start with an emoji while one is set. Blank or null for none. Left out: none for a new one; an existing one keeps its own while its name still starts with an emoji. */
  emoji_id?: string | null
  /** Left out: on for a new category, unchanged for an existing one. */
  is_active?: boolean
}

/** The gateway drivers a payment method can use, in registration order. Each has its form (the method's settings) and its traits: `kind`, how it settles (a GatewayKind), and `builtin`, part of every shop (the wallet: one row per shop, never added or deleted, with no settings). */
export interface PaymentDriversResponse {
  drivers: DriverDescription[]
}

/** A payment method, in checkout order, as its driver describes it. `config` holds the driver's form values as stored (one closed shape per driver). Never «خارج از فروشگاه», support's alone. */
export type PaymentMethodRow =
  | ManualMethodRow
  | WalletMethodRow
  | CubePayMethodRow
  | ZarinpalMethodRow
  | ZibalMethodRow
  | AtlasPayMethodRow
  | AbanMethodRow
  | AqayePardakhtMethodRow
  | BitPayIrMethodRow
  | PayPingMethodRow
  | NextPayMethodRow
  | VandarMethodRow
  | VarizaMethodRow
  | BluepalMethodRow
  | RialitMethodRow
  | RikhtamMethodRow
  | NowPaymentsMethodRow
  | UnregisteredMethodRow

/** The wallet, the built-in method. */
export interface WalletMethodRow {
  id: number
  driver: 'wallet'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  /** Nothing to configure. */
  config: Record<string, never>
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A card-to-card method, with its cards: each payment is shown one of them at random, among those switched on whose daily cap leaves room for its amount, and always that one after — none while `to_support`. */
export interface ManualMethodRow {
  id: number
  driver: 'manual'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: ManualGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
  /** In their order. None switched on with room left: the method is not offered — unless `to_support`. */
  cards: PaymentCardRow[]
  /** The shop takes card payments in support's private chat now (`BotSettingsData.card_to_support`, with a support contact): no card is shown nor picked, so the cards' switches and daily caps do not hold the method back. */
  to_support: boolean
}

/** A CubePay method (cubevps.ir), an online gateway: the customer pays on CubePay's page — a card transfer or crypto, as the merchant set it up at CubePay — and CubePay confirms it, with no receipt and no review. */
export interface CubePayMethodRow {
  id: number
  driver: 'cubepay'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: CubePayGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Zarinpal method (zarinpal.com), an online gateway: the customer pays with any bank card on Zarinpal's page and is sent back to the shop; Zarinpal confirms it, with no receipt and no review. */
export interface ZarinpalMethodRow {
  id: number
  driver: 'zarinpal'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: ZarinpalGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Zibal method (zibal.ir), an online gateway: the customer pays with any bank card on Zibal's page — reached from a page on the shop's own address — and is sent back to the shop; Zibal confirms it, with no receipt and no review. */
export interface ZibalMethodRow {
  id: number
  driver: 'zibal'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: ZibalGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** An AtlasPay method (atlaspay.space), an online gateway: the customer pays by card transfer in AtlasPay's mini app in Telegram, and AtlasPay confirms it from the bank's text message, with no receipt and no review — one paid short, the customer having accepted paying less, is held for support. */
export interface AtlasPayMethodRow {
  id: number
  driver: 'atlaspay'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: AtlasPayGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** An AbanGateway method (abangateway.ir), an online gateway: the customer transfers the exact sum its page asks to the merchant's own card, and AbanGateway confirms it from the bank's text message, with no receipt and no review. */
export interface AbanMethodRow {
  id: number
  driver: 'abangateway'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: AbanGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** An AqayePardakht method (aqayepardakht.ir), an online gateway: the customer pays with any bank card on the bank's page through Shaparak — reached from a page on the shop's own address — and is sent back to the shop; AqayePardakht confirms it, with no receipt and no review. */
export interface AqayePardakhtMethodRow {
  id: number
  driver: 'aqayepardakht'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: AqayePardakhtGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A BitPay.ir method (bitpay.ir, «بیت‌پی» — not bitpay.com), an online gateway: the customer pays with any bank card on BitPay's and the bank's pages and is sent back to the shop with the transaction's id, which the shop verifies with BitPay — no receipt and no review. */
export interface BitPayIrMethodRow {
  id: number
  driver: 'bitpayir'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: BitPayIrGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A PayPing method (payping.ir), an online gateway: the customer pays with any bank card on PayPing's page and is sent back to the shop; PayPing confirms it, with no receipt and no review. */
export interface PayPingMethodRow {
  id: number
  driver: 'payping'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: PayPingGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A NextPay method (nextpay.org), an online gateway: the customer pays with any Shetab bank card on the bank's page through Shaparak and is sent back to the shop; NextPay confirms it, with no receipt and no review. */
export interface NextPayMethodRow {
  id: number
  driver: 'nextpay'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: NextPayGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Vandar method (vandar.io), an online gateway: the customer pays with any bank card on the bank's page through Shaparak — reached from a page on the shop's own address — and is sent back to the shop; Vandar confirms it, with no receipt and no review. */
export interface VandarMethodRow {
  id: number
  driver: 'vandar'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: VandarGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Variza method (variza.ir), an online gateway: the customer transfers the exact sum its page asks to the merchant's card (or Variza's), and Variza confirms it from the bank's text message — its word a webhook it signs, to the shop's address for it —, with no receipt and no review. */
export interface VarizaMethodRow {
  id: number
  driver: 'variza'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: VarizaGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Bluepal method (bluepal.ir), an online gateway: the customer pays with any bank card on the bank's page, reached from Bluepal's, and is sent back to the shop; Bluepal confirms it, with no receipt and no review. */
export interface BluepalMethodRow {
  id: number
  driver: 'bluepal'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: BluepalGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Rialit method (rialit.io), an online gateway: the customer pays on Rialit's page — the order's sum and any fee its merchant passes on to the payer in Rialit's dashboard —, and Rialit confirms it, with no receipt and no review. Its webhook, to the shop's address for it, only names a payment: the shop asks Rialit about it. */
export interface RialitMethodRow {
  id: number
  driver: 'rialit'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: RialitGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A Rikhtam crypto method (rikhtam.com), an online gateway for crypto: the customer pays on Rikhtam's page in the owner's coin, or one they pick there — TON's Gram, Tether on TON or on TRON, or TRX —, straight to the merchant's own wallet, and Rikhtam confirms it on its chain, with no receipt and no review. An order is asked of Rikhtam in Toman. */
export interface RikhtamMethodRow {
  id: number
  driver: 'rikhtam'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: RikhtamGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A NOWPayments method (nowpayments.io), an online gateway for crypto: the customer pays a coin of their choice — or the owner's — on NOWPayments' page and NOWPayments confirms it on its chain, with no receipt and no review. An order is asked of NOWPayments in US dollars: its exact dollar price when it has one (`OrderRow.priced`), else its Toman at the method's own rate (`usd_rate`) or the shop's dollar rate («نرخ ارز»); its notices, signed with the merchant's IPN secret, come to the shop's address for it (`/payments/webhooks/nowpayments`, given with each invoice), and the shop asks NOWPayments about the payment they name. */
export interface NowPaymentsMethodRow {
  id: number
  driver: 'nowpayments'
  driver_label: string
  kind: GatewayKind
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  config: NowPaymentsGatewayConfig
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A method whose driver is no longer installed. No checkout offers it, even when switched on; it can only be switched off or deleted. */
export interface UnregisteredMethodRow {
  id: number
  driver: string
  driver_label: string
  /** Unknown without the driver. */
  kind: null
  builtin: boolean
  /** Whether the shop registers its webhook address with the method's gateway itself (Rialit): its state and the offer to register or replace it are `GET`/`POST /payment-methods/{id}/webhook`'s. From the driver alone, nothing asked of the gateway; false for a driver no longer installed. */
  registers_webhook: boolean
  /** The button text customers see, such as "کارت به کارت (ملت)". */
  label: string
  /** The driver's one-line summary of the method from its settings, never a secret: CubePay's fee passed on to customers («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»); the test mode of Zarinpal (its sandbox), AbanGateway (a test key), AqayePardakht (its sandbox pin), Zibal (its test account: the switch, or the merchant `zibal`) or BitPay.ir (its published test key) («حالت آزمایشی: پولی جابه‌جا نمی‌شود»); Variza's card («کارت مقصد: تصادفی»), always; Rikhtam's coin («ارز: تتر روی شبکه TON»), always; NOWPayments' dollar rate and its coin, if set («هر دلار ۹۵٬۰۰۰ تومان · usdttrc20»), always. Null when it has none: the wallet; a card method, whose cards are listed under `cards`; an online method with no fee passed on and no test mode; AtlasPay, Rialit (whose fee is set in its own dashboard), NextPay, Vandar and PayPing (none with a test mode the shop can tell) always. */
  summary: string | null
  /** Not shown, since without the driver it is unknown which settings are secrets. */
  config: Record<string, never>
  /** The least amount to pay it is offered for, in Toman; null for no least. Checkouts of less do not offer it. */
  min_amount: string | null
  /** The most amount to pay it is offered for, in Toman; null for no most. */
  max_amount: string | null
  /** «حداقل عمر حساب (روز)»: a customer whose account (`UserRow.created_at`: for a customer brought by an import, the day they joined the other bot) is younger than this many days is not offered it — unless they are on its allow list. Null or 0: no age rule. A website's guest, not signed in, is offered a method only while it asks no age; the checkout, the customer known, decides. */
  min_account_days: number | null
  /** Its switch. Off, it is offered to no customer but those on its allow list (`counts.allowed`); the screens say so: «خاموش · برای ۳ مشتری لیست سفید روشن». */
  enabled: boolean
  sort: number
  counts: {
    /** The number of payments made with it. A method with payments cannot be deleted. */
    payments: number
    /** Customers on its allow list («لیست سفید»): offered it even while it is switched off, whatever their account's age (`GET /payment-methods/{id}/users?rule=allow`). */
    allowed: number
    /** Customers on its block list («لیست سیاه»): never offered it (`GET /payment-methods/{id}/users?rule=block`). */
    blocked: number
  }
  created_at: string | null
  updated_at: SavedAt
}

/** A card-to-card method's settings (`ManualMethodRow.config`): the manual driver's form values as stored. A field added after the method was saved shows its default. Its cards are rows of their own (`ManualMethodRow.cards`). */
export interface ManualGatewayConfig {
  instructions: string
  /** Minutes a receipt sent in the bot (or uploaded by a Telegram account: any mini app customer, or a website customer signed in with Telegram) may wait for review before it is approved automatically; 0 for manual approval only. */
  auto_approve_after: number
}

/** A CubePay method's settings (`CubePayMethodRow.config`): the merchant's API token, kept encrypted and never shown — only whether one is kept and a hint to recognise it —, and the fee passed on to customers: a percent of the amount and a fixed sum on every payment. */
export interface CubePayGatewayConfig {
  token: SecretState
  /** The percent of the amount added to every payment as the fee the customer pays ("3.1"); "" for none. */
  fee_percent: string
  /** Toman added to every payment as the fee the customer pays; 0 for none. */
  fee_fixed: number
}

/** A Zarinpal method's settings (`ZarinpalMethodRow.config`): the merchant's code, kept encrypted and never shown — only whether one is kept and a hint to recognise it —, and whether it runs on Zarinpal's sandbox (no real money). */
export interface ZarinpalGatewayConfig {
  merchant_id: SecretState
  /** Zarinpal's test service: any code is taken and no money moves, while a payment there still delivers its order. */
  sandbox: boolean
}

/** A Zibal method's settings (`ZibalMethodRow.config`): whether it runs on Zibal's public test account (no real money), and the gateway's merchant code, kept encrypted and never shown — only whether one is kept and a hint to recognise it (`zibal` is the test account's). */
export interface ZibalGatewayConfig {
  /** Zibal's public test account (the merchant `zibal`): no money moves, while a payment there still delivers its order. The merchant code stays kept while it is on. */
  test_mode: boolean
  merchant: SecretState
}

/** An AtlasPay method's settings (`AtlasPayMethodRow.config`): the merchant's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it. */
export interface AtlasPayGatewayConfig {
  api_key: SecretState
}

/** A Variza method's settings (`VarizaMethodRow.config`): the merchant's API key and the webhook's signing secret, kept encrypted and never shown — only whether each is kept and a hint to recognise it —, and the card its payments go to. */
export interface VarizaGatewayConfig {
  api_key: SecretState
  webhook_secret: SecretState
  /** `random` (the active card of the merchant's with fewest payments today), `variza` (Variza's cards, settled to a wallet and on in Tether), or the last four digits of one of the merchant's cards at Variza. */
  card: string
}

/** A Rikhtam crypto method's settings (`RikhtamMethodRow.config`): the gateway's «کلید امنیتی», kept encrypted and never shown — only whether one is kept and a hint to recognise it —, and the coin its payments are made in. */
export interface RikhtamGatewayConfig {
  secret: SecretState
  /** `any` for the customer to pick on Rikhtam's page; else TON's Gram (`gram`), Tether on TON (`usdt_ton`) or on TRON (`usdt_trc20`), or TRX (`trx`). */
  coin: 'any' | 'gram' | 'usdt_ton' | 'usdt_trc20' | 'trx'
}

/** A Bluepal method's settings (`BluepalMethodRow.config`): the gateway's merchant id, and the merchant's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it. */
export interface BluepalGatewayConfig {
  /** The gateway's merchant id as Bluepal's dashboard shows it. */
  merchant_id: string
  api_key: SecretState
}

/** A Rialit method's settings (`RialitMethodRow.config`): the merchant's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it. The fee the payer pays is set in Rialit's dashboard, not here. */
export interface RialitGatewayConfig {
  api_key: SecretState
}

/** An AqayePardakht method's settings (`AqayePardakhtMethodRow.config`): the gateway's pin, kept encrypted and never shown — only whether one is kept and a hint to recognise it (`sandbox` is its test service). */
export interface AqayePardakhtGatewayConfig {
  pin: SecretState
}

/** A BitPay.ir method's settings (`BitPayIrMethodRow.config`): the gateway's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it (BitPay's published test key is its test service). */
export interface BitPayIrGatewayConfig {
  api: SecretState
}

/** A PayPing method's settings (`PayPingMethodRow.config`): the merchant's token, kept encrypted and never shown — only whether one is kept and a hint to recognise it —, and whether the shop calls PayPing's server abroad. */
export interface PayPingGatewayConfig {
  token: SecretState
  /** Whether the shop calls PayPing's server abroad (api.payping.io) rather than its home one (api.payping.ir): for a shop hosted outside Iran. One service: a payment is asked of whichever the method calls now. */
  foreign_server: boolean
}

/** A NextPay method's settings (`NextPayMethodRow.config`): the gateway's api_key, kept encrypted and never shown — only whether one is kept and a hint to recognise it. */
export interface NextPayGatewayConfig {
  api_key: SecretState
}

/** A Vandar method's settings (`VandarMethodRow.config`): the gateway's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it. A test key (Vandar's support gives one, of its «سند باکس» business) is not told from a live one. */
export interface VandarGatewayConfig {
  api_key: SecretState
}

/** A NOWPayments method's settings (`NowPaymentsMethodRow.config`): the merchant's API key and IPN secret, kept encrypted and never shown — only whether each is kept and a hint to recognise it —, how many Toman a US dollar is, and the one coin its page asks for. */
export interface NowPaymentsGatewayConfig {
  api_key: SecretState
  ipn_secret: SecretState
  /** This method's own Toman per US dollar, or 0 to use the shop's dollar rate («نرخ ارز», USD). An order with an exact dollar price (`OrderRow.priced`, a plan's `fixed_prices` or a dollar-priced plan) is asked exactly that; any other is its Toman in dollars at this rate (or the shop's), a cent rounded up. While it is 0 and the shop's dollar rate is not usable, the method is not offered. */
  usd_rate: number
  /** The one coin its page asks for, by NOWPayments' ticker ("usdttrc20", "btc"); "" for the customer to pick among the coins switched on in NOWPayments' dashboard. */
  coin: string
}

/** An AbanGateway method's settings (`AbanMethodRow.config`): the merchant's API key, kept encrypted and never shown — only whether one is kept and a hint to recognise it —, and whether the bot and the site show the card under the page. */
export interface AbanGatewayConfig {
  api_key: SecretState
  /** The card, its holder and the exact sum shown with copy buttons under the page, for a sum up to 10,000,000 Toman — the shop's own limit for showing it; a larger one is paid on AbanGateway's page alone, which splits a sum above a card's daily ceiling (about 15 million Toman) into parts. */
  show_card: boolean
}

/** A card of a card-to-card method. */
export interface PaymentCardRow {
  id: number
  /** 16 digits, no separators. */
  number: string
  holder: string
  /** The owner's word for it, such as its bank; null for none. */
  bank: string | null
  /** Which card, in one line as lists and reports name it: its first and last four digits, its holder and its bank, apart with « · », such as "6037 •••• •••• 1119 · امیر رضایی · ملت". */
  summary: string
  /** Off: no new payment is shown it; a payment shown it before still is. */
  enabled: boolean
  /** The most it takes in a day on the shop's clock, in Toman; null for no cap. */
  daily_cap: string | null
  /** The customer groups it is shown to, in the groups' order; empty for everyone. A member of one of them is shown one of their groups' cards that is switched on and has room for the sum today — one of the cards for everyone only when none has; nobody outside them is shown it. */
  groups: NamedRef[]
  /** What came to it today on the shop's clock: its payments made today that are paid, refunded or still open. */
  today: string
  /** The payments shown it. A card with payments keeps its number and is never deleted (switch it off). */
  payments: number
}

/** A card in a card-to-card method's form: a card of the method kept by its `id`, a new one without. */
export interface PaymentCardInput {
  /** A card of this method, kept; left out or null for a new one. */
  id?: number | null
  /** 16 digits passing the check digit; Persian digits, and spaces or dashes between them, are accepted. A card with payments keeps its number. */
  number: string
  /** Whose card it is, as the bank shows it; at most 100 characters. */
  holder: string
  /** Its bank, or any word for it; at most 60 characters, blank or null for none. */
  bank?: string | null
  /** Left out: on. */
  enabled?: boolean
  /** Whole Toman a day on the shop's clock; blank or null for no cap. */
  daily_cap?: AmountInput | null
  /** The customer groups it is shown to (`CustomerGroupRow.id`); empty for everyone. Left out: a kept card keeps its groups, a new one is for everyone. A 422 on `cards` when one is not a group of the shop, or when it is anything but a list (null too). */
  group_ids?: number[]
}

export interface PaymentMethodsResponse {
  methods: PaymentMethodRow[]
}

export interface PaymentMethodResponse {
  method: PaymentMethodRow
}

/** A payment method as saved, and where its gateway sends its webhooks after the shop registered its own address where the gateway had none. */
export interface PaymentMethodSavedResponse {
  method: PaymentMethodRow
  /** For a method whose gateway takes its webhook address from the shop (`registers_webhook`: Rialit), the state after the save: the shop's address registered where the gateway had none (`ours`, with a message), another address left as it was (`elsewhere`), or why nothing could be done (`none` or `unknown`, with a message). Null for any other method. */
  webhook: GatewayWebhookState | null
}

export interface PaymentMethodWebhookResponse {
  webhook: GatewayWebhookState
}

export interface PaymentMethodWebhookRequest {
  /** Put the shop's address in place of another the gateway sends its webhooks to — only when the gateway's account is this shop's alone. Left out: false, another address left as it is. */
  replace?: boolean
  /** The other address the owner was asked about (`GatewayWebhookState.url` as the screen showed it): with `replace`, only that one is replaced. Another has taken its place since: nothing changes, and the answer is `elsewhere` with the new address and why (`message`). Left out or empty: whatever address is there is replaced. */
  expected?: string
}

/** Where a method's gateway sends its webhooks — one address for the merchant's whole account at the gateway (Rialit) — beside the shop's own address for them (the same for every shop and method of the installation). */
export interface GatewayWebhookState {
  /** `ours`: to the shop's address. `none`: nowhere (the gateway's webhooks off). `elsewhere`: to another address — another site of the merchant's, maybe —, which the shop replaces only when asked (`replace`). `unknown`: the gateway could not be asked (`message` says why: its key refused, the shop server's IP not among its allowed IPs, its account not active, too many requests, out of reach). */
  state: 'ours' | 'none' | 'elsewhere' | 'unknown'
  /** Where the gateway sends its webhooks now; null for `none` and `unknown`. */
  url: string | null
  /** The shop's address for the gateway's webhooks, to paste in the gateway's dashboard by hand as well. */
  ours: string
  /** For the owner, in Persian, no emoji: what was done just now («آدرس وب‌هوک فروشگاه در ریالیت ثبت شد؛ …»); why it was not — another address there, the shop's address not https or refused, 20 security changes an hour at Rialit, its key or the server's IP refused —; or why the state is unknown. Null when there is nothing to say: the address already the shop's, or none read and nothing asked. */
  message: string | null
}

/** A card-to-card method's form: the label customers pick it by, its switch, the amounts it is offered for, the manual driver's form (the note under the card, and how long a receipt may wait for review) and its cards. */
export interface ManualMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** Shown to the customer with the card; blank for none. */
  instructions?: string
  /** Minutes a receipt sent in the bot (or uploaded by a Telegram account: any mini app customer, or a website customer signed in with Telegram) may wait for review before it is approved automatically; blank or 0 for manual approval only. */
  auto_approve_after?: WholeNumberInput
  /** Every card of the method, 1 to 20, in their order, each once: a card left out is deleted — one with payments cannot be (switch it off) —, and no number comes twice. Every refusal is under `cards`, each naming its card by its place («کارت ۲: …»). */
  cards: PaymentCardInput[]
}

/** The wallet, the built-in method: its label, its switch and the amounts it is offered for. */
export interface WalletMethodRequest {
  updated_at?: OpenedAt
  label?: string
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
}

/** A CubePay method's form: the label customers pick it by, its switch, the amounts it is offered for, the merchant's API token from CubePay's bot (@cubepy_bot, «🔗 پنل من») — `token` (blank keeps the kept one) or `clear_token` —, and the fee passed on to customers (`fee_percent`, `fee_fixed`). It always names `fee_fixed`, as the panels' form does with every save: that tells it from the wallet's form. */
export interface CubePayMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API token as CubePay's bot shows it: 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `token`). */
  token?: string
  /** True empties the kept token, which is refused: a CubePay method cannot go without one (type another instead). */
  clear_token?: boolean
  /** The percent of the amount added to every payment as CubePay's fee the customer pays: 0 to 99.99, up to two decimals (Persian digits are taken); blank or 0 for none. The order is still paid, delivered and credited at its own price. */
  fee_percent?: string
  /** Toman added to every payment as CubePay's fee the customer pays, on top of the percent: 0 to 1,000,000; 0 for none. */
  fee_fixed: WholeNumberInput
}

/** A Zarinpal method's form: the label customers pick it by, its switch, the amounts it is offered for (Zarinpal takes 100 to 100,000,000 Toman), the merchant's code from Zarinpal's panel, and the sandbox switch. It names `merchant_id` (blank keeps the kept one) or `clear_merchant_id`, as the panels' form does with every save. */
export interface ZarinpalMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The merchant's 36-character code as Zarinpal's panel shows it (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx). Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `merchant_id`). */
  merchant_id?: string
  /** True empties the kept code, which is refused: a Zarinpal method cannot go without one (type another instead). */
  clear_merchant_id?: boolean
  /** Zarinpal's test service (sandbox.zarinpal.com): any code in its shape is taken and no money moves — a payment there still delivers its order. Only for trying it out. */
  sandbox: boolean
}

/** A Zibal method's form: the label customers pick it by, its switch, the amounts it is offered for (Zibal takes 100 to 400,000,000 Toman, or less if it set the gateway a lower limit), the test switch, and — while it is off — the gateway's merchant code from Zibal's panel. It names `merchant` (blank keeps the kept one) or `clear_merchant` while the test switch is off, as the panels' form does with every save. */
export interface ZibalMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** Zibal's public test account (the merchant `zibal`): no money moves — a payment there still delivers its order. Only for trying it out; while it is on, `merchant` is neither read nor required, and the kept code stays. */
  test_mode: boolean
  /** The gateway's merchant code as Zibal's panel shows it once the gateway is made: 4 to 64 Latin letters, digits, `_` and `-`; `zibal` is its public test account, where no money moves. Read only while `test_mode` is off. Kept encrypted, never shown back. Left blank or out: the kept one stays; a method with none kept is refused without one while `test_mode` is off (a 422 on `merchant`). */
  merchant?: string
  /** True empties the kept code, which is refused while `test_mode` is off: a live Zibal method cannot go without one (type another instead). Not read while `test_mode` is on. */
  clear_merchant?: boolean
}

/** An AtlasPay, Rialit, NextPay or Vandar method's form — the drivers' forms are alike —: the label customers pick it by, its switch, the amounts it is offered for (Rialit takes 50,000 to 10,000,000 Toman; Vandar at least 100 Toman, at most what the business's level there allows), and the merchant's API key from AtlasPay, or from Rialit's dashboard, or the gateway's api_key from NextPay's panel, or the gateway's API key from Vandar's dashboard. It names `api_key` (blank keeps the kept one) or `clear_api_key`, as the panels' form does with every save: a body of the label, the switch and the bounds alone is the wallet's form. */
export interface AtlasPayMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as AtlasPay (or Rialit's dashboard) gives it: 8 to 255 Latin letters, digits and signs, no spaces — NextPay's, its panel's 36-character key (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx). Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: an AtlasPay, Rialit, NextPay or Vandar method cannot go without one (type another instead). */
  clear_api_key?: boolean
}

/** A Variza method's form: the label customers pick it by, its switch, the amounts it is offered for, the merchant's API key and webhook signing secret from Variza's profile, and the card its payments go to. It names each secret (blank keeps the kept one) or its `clear_*`, as the panels' form does with every save. */
export interface VarizaMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as Variza's profile shows it: 16 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a Variza method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** The secret Variza signs its webhooks with, as its profile shows it: 8 to 255 Latin letters, digits and signs. Only a webhook it signs is believed. Kept encrypted, never shown back; left blank or out, the kept one stays; required as `api_key` is. */
  webhook_secret?: string
  /** True empties the kept secret, which is refused: a Variza method cannot go without one (type another instead). */
  clear_webhook_secret?: boolean
  /** `random` (or «تصادفی»), `variza` (or «واریزا»), or the last four digits of one of the merchant's cards at Variza — any case, Persian digits taken; kept as `random`, `variza` or the digits. */
  card: string
}

/** A Rikhtam crypto method's form: the label customers pick it by, its switch, the amounts it is offered for, the gateway's «کلید امنیتی» from Rikhtam's panel («درگاه‌ها»), and the coin. It names `secret` (blank keeps the kept one) or `clear_secret`, as the panels' form does with every save. */
export interface RikhtamMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's «کلید امنیتی» as Rikhtam's panel shows it: 8 to 255 Latin letters, digits and signs, no spaces — the same key the shop's Rikhtam deposits are heard with. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `secret`). */
  secret?: string
  /** True empties the kept key, which is refused: a Rikhtam method cannot go without one (type another instead). */
  clear_secret?: boolean
  /** `any` for the customer to pick on Rikhtam's page; else TON's Gram (`gram`), Tether on TON (`usdt_ton`) or on TRON (`usdt_trc20`), or TRX (`trx`). Another word is a 422 on `coin`. */
  coin: 'any' | 'gram' | 'usdt_ton' | 'usdt_trc20' | 'trx'
}

/** A Bluepal method's form: the label customers pick it by, its switch, the amounts it is offered for, and the gateway's merchant id and API key from Bluepal's dashboard. It names `api_key` (blank keeps the kept one) or `clear_api_key`, as the panels' form does with every save. */
export interface BluepalMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's merchant id as Bluepal's dashboard shows it: 2 to 64 Latin letters, digits, `-` and `_` (Persian digits are taken). A 422 on `merchant_id` without one, or of another shape. */
  merchant_id: string
  /** The API key as Bluepal's dashboard shows it (`sk_live_…`, or the key of the gateway's sandbox, where no money moves — a payment there still delivers its order): 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a Bluepal method cannot go without one (type another instead). */
  clear_api_key?: boolean
}

/** An AqayePardakht method's form: the label customers pick it by, its switch, the amounts it is offered for (AqayePardakht takes 1,000 to 400,000,000 Toman), and the gateway's pin from AqayePardakht's panel. It names `pin` (blank keeps the kept one) or `clear_pin`, as the panels' form does with every save: a body of the label, the switch and the bounds alone is the wallet's form. */
export interface AqayePardakhtMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's pin as AqayePardakht's panel shows it: 4 to 128 Latin letters, digits, `_` and `-`; `sandbox` for its test service, where no money moves — a payment there still delivers its order. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `pin`). */
  pin?: string
  /** True empties the kept pin, which is refused: an AqayePardakht method cannot go without one (type another instead). */
  clear_pin?: boolean
}

/** A BitPay.ir method's form: the label customers pick it by, its switch, the amounts it is offered for (BitPay takes 500 Toman and more), and the gateway's API key from BitPay's panel. It names `api` (blank keeps the kept one) or `clear_api`, as the panels' form does with every save: a body of the label, the switch and the bounds alone is the wallet's form. */
export interface BitPayIrMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's 52-character API key as BitPay's panel shows it (at the bottom of «مدیریت درگاه»); BitPay's published test key (adxcv-zzadq-polkjsad-opp13opoz-1sdf455aadzmck1244567) for its test service, where no money moves — a payment there still delivers its order. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api`). */
  api?: string
  /** True empties the kept key, which is refused: a BitPay.ir method cannot go without one (type another instead). */
  clear_api?: boolean
}

/** A PayPing method's form: the label customers pick it by, its switch, the amounts it is offered for (PayPing takes 1,000 to 400,000,000 Toman), the merchant's token from PayPing's panel, and whether the shop calls PayPing's server abroad. It names `token` (blank keeps the kept one) or `clear_token`, as the panels' form does with every save. */
export interface PayPingMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The token PayPing's panel shows once as it makes it (its «اتصالات», «توسعه‌دهندگان», «ایجاد توکن»), with access to make, verify and read payments: 16 to 4,096 Latin letters, digits and signs, no spaces — no `Bearer` before it. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `token`). */
  token?: string
  /** True empties the kept token, which is refused: a PayPing method cannot go without one (type another instead). */
  clear_token?: boolean
  /** PayPing's server abroad (api.payping.io), for a shop hosted outside Iran; off, its home one (api.payping.ir). */
  foreign_server: boolean
}

/** A NOWPayments method's form: the label customers pick it by, its switch, the amounts it is offered for, the merchant's API key and IPN secret from NOWPayments' dashboard (Settings › Payments), how many Toman a dollar is, and the one coin its page asks for. It names each secret (blank keeps the kept one) or its `clear_*`, as the panels' form does with every save. */
export interface NowPaymentsMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as NOWPayments' dashboard shows it (Settings › Payments): 16 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a NOWPayments method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** The secret NOWPayments signs its notices (IPN) with, from its dashboard (Settings › Payments › Instant payment notifications), which shows it whole only when it is made: 8 to 255 Latin letters, digits and signs. Only a notice it signs is believed. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `ipn_secret`). */
  ipn_secret?: string
  /** True empties the kept secret, which is refused: a NOWPayments method cannot go without one (type another instead). */
  clear_ipn_secret?: boolean
  /** This method's own Toman per US dollar, 1,000 to 100,000,000, or 0 to use the shop's dollar rate («نرخ ارز»). An order with an exact dollar price is asked exactly that. */
  usd_rate: WholeNumberInput
  /** NOWPayments' ticker of the one coin its page asks for, 2 to 20 Latin letters and digits — any case, kept in lower case ("USDTTRC20" is "usdttrc20"); blank for the customer to pick among the coins switched on in NOWPayments' dashboard. */
  coin?: string
}

/** An AbanGateway method's form: the label customers pick it by, its switch, the amounts it is offered for, the merchant's API key from AbanGateway's panel, and whether the card is shown in the bot and on the site. It names `api_key` (blank keeps the kept one) or `clear_api_key`, as the panels' form does with every save. */
export interface AbanMethodRequest {
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label?: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as AbanGateway's panel shows it once, when it is made: `ag_live_` — or `ag_test_` for its test mode, where no money moves — and 48 lowercase letters and digits. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: an AbanGateway method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** Show the card, its holder and the exact sum with copy buttons under the page — for a sum up to 10,000,000 Toman, the shop's own limit for showing it; a larger one is paid on AbanGateway's page alone, which splits a sum above a card's daily ceiling (about 15 million Toman) into parts. */
  show_card: boolean
}

/** A new card-to-card method: its driver and its form (ManualMethodRequest), with the label required. */
export interface ManualMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'manual'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** Shown to the customer with the card; blank for none. */
  instructions?: string
  /** Minutes a receipt sent in the bot (or uploaded by a Telegram account: any mini app customer, or a website customer signed in with Telegram) may wait for review before it is approved automatically; blank or 0 for manual approval only. */
  auto_approve_after?: WholeNumberInput
  /** Every card of the method, 1 to 20, in their order, each once: a card left out is deleted — one with payments cannot be (switch it off) —, and no number comes twice. Every refusal is under `cards`, each naming its card by its place («کارت ۲: …»). */
  cards: PaymentCardInput[]
}

/** A new CubePay method: its driver and its form (CubePayMethodRequest), with the label, the token and `fee_fixed` required. */
export interface CubePayMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'cubepay'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API token as CubePay's bot shows it: 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `token`). */
  token?: string
  /** True empties the kept token, which is refused: a CubePay method cannot go without one (type another instead). */
  clear_token?: boolean
  /** The percent of the amount added to every payment as CubePay's fee the customer pays: 0 to 99.99, up to two decimals (Persian digits are taken); blank or 0 for none. The order is still paid, delivered and credited at its own price. */
  fee_percent?: string
  /** Toman added to every payment as CubePay's fee the customer pays, on top of the percent: 0 to 1,000,000; 0 for none. */
  fee_fixed: WholeNumberInput
}

/** A new Zarinpal method: its driver and its form (ZarinpalMethodRequest), with the label and the merchant's code required. */
export interface ZarinpalMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'zarinpal'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The merchant's 36-character code as Zarinpal's panel shows it (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx). Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `merchant_id`). */
  merchant_id?: string
  /** True empties the kept code, which is refused: a Zarinpal method cannot go without one (type another instead). */
  clear_merchant_id?: boolean
  /** Zarinpal's test service (sandbox.zarinpal.com): any code in its shape is taken and no money moves — a payment there still delivers its order. Only for trying it out. */
  sandbox: boolean
}

/** A new Zibal method: its driver and its form (ZibalMethodRequest), with the label and the test switch required — and the merchant code while the switch is off. */
export interface ZibalMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'zibal'
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** Zibal's public test account (the merchant `zibal`): no money moves — a payment there still delivers its order. Only for trying it out; while it is on, `merchant` is neither read nor required, and the kept code stays. */
  test_mode: boolean
  /** The gateway's merchant code as Zibal's panel shows it once the gateway is made: 4 to 64 Latin letters, digits, `_` and `-`; `zibal` is its public test account, where no money moves. Read only while `test_mode` is off. Kept encrypted, never shown back. Left blank or out: the kept one stays; a method with none kept is refused without one while `test_mode` is off (a 422 on `merchant`). */
  merchant?: string
  /** True empties the kept code, which is refused while `test_mode` is off: a live Zibal method cannot go without one (type another instead). Not read while `test_mode` is on. */
  clear_merchant?: boolean
}

/** A new AtlasPay method: its driver and its form (AtlasPayMethodRequest), with the label and the API key required. */
export interface AtlasPayMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'atlaspay'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as AtlasPay (or Rialit's dashboard) gives it: 8 to 255 Latin letters, digits and signs, no spaces — NextPay's, its panel's 36-character key (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx). Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: an AtlasPay, Rialit, NextPay or Vandar method cannot go without one (type another instead). */
  clear_api_key?: boolean
}

/** A new Rialit method: its driver and its form (the one AtlasPayMethodRequest describes), with the label and the API key required. */
export interface RialitMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'rialit'
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as Rialit's dashboard shows it: 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Required: a new method is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the key, which is refused: a Rialit method cannot go without one. */
  clear_api_key?: boolean
}

/** A new Variza method: its driver and its form (VarizaMethodRequest), with the label, both secrets and the card required. */
export interface VarizaMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'variza'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as Variza's profile shows it: 16 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a Variza method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** The secret Variza signs its webhooks with, as its profile shows it: 8 to 255 Latin letters, digits and signs. Only a webhook it signs is believed. Kept encrypted, never shown back; left blank or out, the kept one stays; required as `api_key` is. */
  webhook_secret?: string
  /** True empties the kept secret, which is refused: a Variza method cannot go without one (type another instead). */
  clear_webhook_secret?: boolean
  /** `random` (or «تصادفی»), `variza` (or «واریزا»), or the last four digits of one of the merchant's cards at Variza — any case, Persian digits taken; kept as `random`, `variza` or the digits. */
  card: string
}

/** A new Bluepal method: its driver and its form (BluepalMethodRequest), with the label, the merchant id and the API key required. */
export interface BluepalMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'bluepal'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's merchant id as Bluepal's dashboard shows it: 2 to 64 Latin letters, digits, `-` and `_` (Persian digits are taken). A 422 on `merchant_id` without one, or of another shape. */
  merchant_id: string
  /** The API key as Bluepal's dashboard shows it (`sk_live_…`, or the key of the gateway's sandbox, where no money moves — a payment there still delivers its order): 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a Bluepal method cannot go without one (type another instead). */
  clear_api_key?: boolean
}

/** A new AqayePardakht method: its driver and its form (AqayePardakhtMethodRequest), with the label and the pin required. */
export interface AqayePardakhtMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'aqayepardakht'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's pin as AqayePardakht's panel shows it: 4 to 128 Latin letters, digits, `_` and `-`; `sandbox` for its test service, where no money moves — a payment there still delivers its order. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `pin`). */
  pin?: string
  /** True empties the kept pin, which is refused: an AqayePardakht method cannot go without one (type another instead). */
  clear_pin?: boolean
}

/** A new BitPay.ir method: its driver and its form (BitPayIrMethodRequest), with the label and the API key required. */
export interface BitPayIrMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'bitpayir'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's 52-character API key as BitPay's panel shows it (at the bottom of «مدیریت درگاه»); BitPay's published test key (adxcv-zzadq-polkjsad-opp13opoz-1sdf455aadzmck1244567) for its test service, where no money moves — a payment there still delivers its order. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api`). */
  api?: string
  /** True empties the kept key, which is refused: a BitPay.ir method cannot go without one (type another instead). */
  clear_api?: boolean
}

/** A new PayPing method: its driver and its form (PayPingMethodRequest), with the label, the token and the server switch required. */
export interface PayPingMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'payping'
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The token PayPing's panel shows once as it makes it, with access to make, verify and read payments: 16 to 4,096 Latin letters, digits and signs, no spaces — no `Bearer` before it. Kept encrypted, never shown back. Required: a new method is refused without one (a 422 on `token`). */
  token?: string
  /** True empties the token, which is refused: a PayPing method cannot go without one. */
  clear_token?: boolean
  /** PayPing's server abroad (api.payping.io), for a shop hosted outside Iran; off, its home one (api.payping.ir). */
  foreign_server: boolean
}

/** A new NextPay method: its driver and its form (the one AtlasPayMethodRequest describes), with the label and the api_key required. */
export interface NextPayMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'nextpay'
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's api_key as NextPay's panel shows it: 36 characters, xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx. Kept encrypted, never shown back. Required: a new method is refused without one, or with one of another shape (a 422 on `api_key`). */
  api_key?: string
  /** True empties the key, which is refused: a NextPay method cannot go without one. */
  clear_api_key?: boolean
}

/** A new Vandar method: its driver and its form (the one AtlasPayMethodRequest describes), with the label and the API key required. */
export interface VandarMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'vandar'
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's API key as Vandar's dashboard shows it (its payment gateway's details): 8 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Required: a new method is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the key, which is refused: a Vandar method cannot go without one. */
  clear_api_key?: boolean
}

/** A new NOWPayments method: its driver and its form (NowPaymentsMethodRequest), with the label, both secrets and the dollar's rate required. */
export interface NowPaymentsMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'nowpayments'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as NOWPayments' dashboard shows it (Settings › Payments): 16 to 255 Latin letters, digits and signs, no spaces. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: a NOWPayments method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** The secret NOWPayments signs its notices (IPN) with, from its dashboard (Settings › Payments › Instant payment notifications), which shows it whole only when it is made: 8 to 255 Latin letters, digits and signs. Only a notice it signs is believed. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `ipn_secret`). */
  ipn_secret?: string
  /** True empties the kept secret, which is refused: a NOWPayments method cannot go without one (type another instead). */
  clear_ipn_secret?: boolean
  /** This method's own Toman per US dollar, 1,000 to 100,000,000, or 0 to use the shop's dollar rate («نرخ ارز»). An order with an exact dollar price is asked exactly that. */
  usd_rate: WholeNumberInput
  /** NOWPayments' ticker of the one coin its page asks for, 2 to 20 Latin letters and digits — any case, kept in lower case ("USDTTRC20" is "usdttrc20"); blank for the customer to pick among the coins switched on in NOWPayments' dashboard. */
  coin?: string
}

/** A new Rikhtam crypto method: its driver and its form (RikhtamMethodRequest), with the label, the gateway's key and the coin required. */
export interface RikhtamMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'rikhtam'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The gateway's «کلید امنیتی» as Rikhtam's panel shows it: 8 to 255 Latin letters, digits and signs, no spaces — the same key the shop's Rikhtam deposits are heard with. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `secret`). */
  secret?: string
  /** True empties the kept key, which is refused: a Rikhtam method cannot go without one (type another instead). */
  clear_secret?: boolean
  /** `any` for the customer to pick on Rikhtam's page; else TON's Gram (`gram`), Tether on TON (`usdt_ton`) or on TRON (`usdt_trc20`), or TRX (`trx`). Another word is a 422 on `coin`. */
  coin: 'any' | 'gram' | 'usdt_ton' | 'usdt_trc20' | 'trx'
}

/** A new AbanGateway method: its driver and its form (AbanMethodRequest), with the label and the API key required. */
export interface AbanMethodCreateRequest {
  /** A driver key (`DriverDescription.key`) from `GET /payment-methods/drivers`. */
  driver: 'abangateway'
  updated_at?: OpenedAt
  /** The checkout button's text, such as «کارت به کارت (ملت)», at most 60 characters. Left out on an update: unchanged. */
  label: string
  /** Left out: on for a new method, unchanged for an existing one. */
  enabled?: boolean
  /** The least amount to pay it is offered for: whole Toman, blank or null for no least. Left out on an update: unchanged. */
  min_amount?: AmountInput | null
  /** The most amount to pay it is offered for (not less than `min_amount`): whole Toman, blank or null for no most. Left out on an update: unchanged. */
  max_amount?: AmountInput | null
  /** «حداقل عمر حساب (روز)»: offered only to customers whose account is at least this many days old (those on its allow list whatever their age): 0 to 3650, blank, 0 or null for no age rule. Left out on an update: unchanged. */
  min_account_days?: WholeNumberInput | null
  /** The API key as AbanGateway's panel shows it once, when it is made: `ag_live_` — or `ag_test_` for its test mode, where no money moves — and 48 lowercase letters and digits. Kept encrypted, never shown back. Left blank or out: the kept one stays; a new method, or one with none kept, is refused without one (a 422 on `api_key`). */
  api_key?: string
  /** True empties the kept key, which is refused: an AbanGateway method cannot go without one (type another instead). */
  clear_api_key?: boolean
  /** Show the card, its holder and the exact sum with copy buttons under the page — for a sum up to 10,000,000 Toman, the shop's own limit for showing it; a larger one is paid on AbanGateway's page alone, which splits a sum above a card's daily ceiling (about 15 million Toman) into parts. */
  show_card: boolean
}

/** A new payment method for a driver that is not built in: the driver's key, the label customers pick it by, the switch and the driver's form (`DriverDescription.fields`). One closed shape per driver, checked against its form by tests/Unit/Drivers/DriverFormsTest. */
export type PaymentMethodCreateRequest =
  | ManualMethodCreateRequest
  | CubePayMethodCreateRequest
  | ZarinpalMethodCreateRequest
  | ZibalMethodCreateRequest
  | AtlasPayMethodCreateRequest
  | AbanMethodCreateRequest
  | AqayePardakhtMethodCreateRequest
  | BitPayIrMethodCreateRequest
  | PayPingMethodCreateRequest
  | NextPayMethodCreateRequest
  | VandarMethodCreateRequest
  | VarizaMethodCreateRequest
  | RikhtamMethodCreateRequest
  | BluepalMethodCreateRequest
  | RialitMethodCreateRequest
  | NowPaymentsMethodCreateRequest

/** A payment method's form, as its driver takes it. One closed shape per driver, checked against its form by tests/Unit/Drivers/DriverFormsTest. A method whose driver is no longer installed cannot be updated (switch it off or delete it). */
export type PaymentMethodUpdateRequest =
  | ManualMethodRequest
  | WalletMethodRequest
  | CubePayMethodRequest
  | ZarinpalMethodRequest
  | ZibalMethodRequest
  | AtlasPayMethodRequest
  | AbanMethodRequest
  | AqayePardakhtMethodRequest
  | BitPayIrMethodRequest
  | PayPingMethodRequest
  | VarizaMethodRequest
  | RikhtamMethodRequest
  | BluepalMethodRequest
  | NowPaymentsMethodRequest

/** A row's on/off switch, as its list's toggle sends it: a payment method, a wheel slice, a cashback rule, a discount code, a sale or a gift offer. A JSON boolean only (a 422 on `enabled` otherwise). */
export interface PaymentMethodSwitchRequest {
  enabled: boolean
}

/** A customer's rule on one payment method, above its switch and its account age. `allow` («لیست سفید»): offered it even while it is switched off, whatever their account's age — still within its amounts, a card method's room for the day, and a Telegram account where its gateway asks one. `block` («لیست سیاه»): never offered it — a checkout with it refused, a receipt for an open payment of it refused (the customer is sent to support), and none of their receipts or bank SMS approving itself (support decides). The wallet and «خارج از فروشگاه» take no rules. */
export type MethodRule = 'allow' | 'block'

/** A customer on a payment method's allow list or block list. */
export interface PaymentMethodUserRow {
  user: UserRef
  rule: MethodRule
  /** Why («رسید جعلی»); null for none. */
  note: string | null
  /** Who put them on it or last changed it, as a decision names its admin; null when unknown. */
  created_by: string | null
  /** When they were put on a list. */
  created_at: string | null
  /** When their rule or note last changed. */
  updated_at: string | null
}

export interface PaymentMethodUsersResponse {
  /** The latest change first (`updated_at`: put on a list, moved to the other or the note changed). */
  users: PaymentMethodUserRow[]
  meta: PageMeta
}

export interface PaymentMethodUserResponse {
  user: PaymentMethodUserRow
}

/** A customer to put on a payment method's allow list or block list. */
export interface PaymentMethodUserCreateRequest {
  /** A customer of the shop (`UserRef.id`). */
  user_id: number
  rule: MethodRule
  /** Why («رسید جعلی»), at most 255 characters; blank for none. Left out, a customer already on this same list keeps the note they have (and who set it, untouched); one put on it or moved from the other list has none. */
  note?: string
  /** The customer's rule on this method as the screen showed it: `allow`, `block`, or null for neither list. Sent, nothing changes when they are on another list — or none — now (another admin moved them meanwhile: a block is never lifted or turned into an allow unseen): a 422 on `expected_rule` saying where they are now («این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ …»). Show the row again as it is. Left out (or blank): not asked. */
  expected_rule?: MethodRule | null
}

/** A customer's rule on the method again: the list, and why. */
export interface PaymentMethodUserRequest {
  rule: MethodRule
  /** Why («رسید جعلی»), at most 255 characters; blank for none. Left out, a customer already on this same list keeps the note they have (and who set it, untouched); one put on it or moved from the other list has none. */
  note?: string
  /** The customer's rule on this method as the screen showed it: `allow`, `block`, or null for neither list. Sent, nothing changes when they are on another list — or none — now (another admin moved them meanwhile: a block is never lifted or turned into an allow unseen): a 422 on `expected_rule` saying where they are now («این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ …»). Show the row again as it is. Left out (or blank): not asked. */
  expected_rule?: MethodRule | null
}

/** A payment method as one customer is offered it (`GET /users/{id}/payment-methods`). */
export interface UserPaymentMethod {
  /** The method (`PaymentMethodRow.id`). */
  id: number
  label: string
  driver: string
  /** Null for a driver no longer installed. */
  kind: GatewayKind | null
  /** Its switch. */
  enabled: boolean
  /** The account age it asks (`PaymentMethodRow.min_account_days`); null or 0 for none. */
  min_account_days: number | null
  /** This customer's rule on it; null for none: its own rules hold. */
  rule: MethodRule | null
  /** Why the rule; null without one, or none written. */
  note: string | null
  /** Who set the rule or last changed it; null without one. */
  created_by: string | null
  /** When the rule was set or last changed; null without one. */
  ruled_at: string | null
  /** Why it is or is not offered to them now — its amounts and a card method's cards aside (their room for the day, and the customer groups a card is shown to): `on` offered (switched on, their account old enough); `off` not offered: switched off — or, whatever its switch and allow list, not usable by them at all: its driver is no longer installed (`kind` null), or its gateway takes only a payer with a Telegram account and they have none; `young` not offered, their account younger than `min_account_days`; `blocked` never offered, on its block list; `allowed` offered, on its allow list, whatever its switch and their account's age. A free order (nothing to pay) is taken whatever their block list or age: the wallet settles it. */
  state: 'on' | 'off' | 'young' | 'blocked' | 'allowed'
}

export interface UserPaymentMethodsResponse {
  /** How old the customer's account is, in whole days since `UserRow.created_at` (for a customer brought by an import, the day they joined the other bot). Null when that is unknown: old enough for any age a method asks (`state` is never `young` for them), so no age is shown. */
  account_days: number | null
  /** In checkout order; never the wallet nor «خارج از فروشگاه». */
  methods: UserPaymentMethod[]
}

/** A customer's rule on one payment method. */
export interface UserPaymentMethodRequest {
  /** `allow` or `block`; null takes them off both lists. */
  rule: MethodRule | null
  /** Why («رسید جعلی»), at most 255 characters; blank for none. Left out, a rule that stays the same keeps its note (and who set it, untouched); a rule set anew has none. Not read with a null rule. */
  note?: string
  /** The customer's rule on this method as the screen showed it: `allow`, `block`, or null for neither list. Sent, nothing changes when they are on another list — or none — now (another admin moved them meanwhile: a block is never lifted or turned into an allow unseen): a 422 on `expected_rule` saying where they are now («این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ …»). Show the row again as it is. Left out (or blank): not asked. */
  expected_rule?: MethodRule | null
}

/** Telegram's button colours (`style` on KeyboardButton and InlineKeyboardButton). Null means the client's default look. */
export type ButtonStyle = 'primary' | 'success' | 'danger'

export interface KeyboardButtonSpec {
  /** A bot action (`KeyboardAction.key`). */
  action: string
  /** The button text, one line: a line break with the spaces around it, or any other control character, is saved as one space, and the label trimmed. On a reply keyboard, also what a tap sends. */
  label: string
  style: ButtonStyle | null
  /** A premium emoji's id (see CustomEmojiRow), at most 9223372036854775807, shown before the label (Telegram's `icon_custom_emoji_id`). It shows only while the bot's owner has Telegram Premium. Null for none. */
  icon: string | null
}

export type KeyboardType = 'reply' | 'inline'

/** One of the bot's keyboards as laid out. Rows are in reading order (the first button is the rightmost). */
export interface KeyboardLayoutData {
  name: string
  title: string
  is_default: boolean
  type: KeyboardType
  rows: KeyboardButtonSpec[][]
}

/** An action a menu button can trigger. */
export interface KeyboardAction {
  key: string
  title: string
  /** The default label (emoji and title). */
  label: string
  /** The `menu:*` callback data an inline button carries. `app` (the shop's mini app) is shown only while the mini app is on and can be opened: inline, its button opens the app itself; on a reply keyboard, its tap opens this screen, with the button that opens the app. */
  screen: string
}

export interface KeyboardsResponse {
  keyboards: KeyboardLayoutData[]
  /** The actions this shop's menu buttons can have. An agent's bot has no «نمایندگی»: its layouts never show it, and saving it is refused. */
  actions: KeyboardAction[]
  styles: ButtonStyle[]
  limits: {
    rows: number
    per_row: number
    label: number
  }
}

export interface KeyboardResponse {
  keyboard: KeyboardLayoutData
}

/** A new keyboard layout: its type and its rows in reading order (the first button is the rightmost). Empty rows are dropped. */
export interface KeyboardRequest {
  opened?: OpenedSettings
  type: KeyboardType
  rows: KeyboardButtonInput[][]
}

/** A button as the editor sends it (a KeyboardButtonSpec). Each action and each label may appear only once per keyboard. */
export interface KeyboardButtonInput {
  /** An action key (`KeyboardAction.key`). */
  action: string
  /** Plain text; a premium emoji goes in `icon`. */
  label: string
  style?: ButtonStyle | null
  /** A premium emoji's id; null for none. */
  icon?: string | null
}

/** Where a text is used: a `message` or the QR card's `caption` (Telegram HTML), a callback `popup` or a `button` (plain text, whose one tag is a premium emoji, `<tg-emoji emoji-id="…">👍</tg-emoji>`: a button's, at the start of its label, is its icon; a popup shows each as its plain emoji), or a `part` included in other texts. */
export type BotTextKind = 'message' | 'caption' | 'popup' | 'button' | 'part'

/** A `%name%` placeholder the bot fills in when it sends the text. */
export interface BotTextVariable {
  name: string
  description: string
  /** The sample value the screen's preview uses. */
  sample: string
  /** True: the bot fills it with Telegram HTML (another text's wording, or lines of them) and never escapes it, so its `sample` is HTML too and a preview inserts it as it is. False: plain text, which the bot escapes in an HTML text (`BotTextRow.html`); a preview escapes its sample the same way. */
  html: boolean
  /** The wording must contain it (a delivery message needs its link). */
  required: boolean
}

/** A text the bot sends customers, with its default wording and the current one. */
export interface BotTextRow {
  key: string
  group: string
  kind: BotTextKind
  /** Telegram reads it as HTML (a message, a caption or a part). */
  html: boolean
  /** The maximum length of the wording, in characters. */
  limit: number
  title: string
  /** Where the customer sees it. */
  description: string
  variables: BotTextVariable[]
  default: string
  /** The wording in use: the custom one, or the default. */
  value: string
  customized: boolean
}

export interface BotTextGroup {
  key: string
  title: string
  texts: BotTextRow[]
}

export interface BotTextsResponse {
  /** The text groups of the shop's bot, in the screen's order. An agent's bot has no «نمایندگی» group. */
  groups: BotTextGroup[]
}

export interface BotTextResponse {
  text: BotTextRow
}

/** A new wording: Telegram HTML for a message, a caption or a part, plain text for a popup or a button, with all its required variables. Sending the default wording restores the default. */
export interface BotTextRequest {
  value: string
}

/** A premium emoji an admin sent the bot with /emoji, offered by the bot texts and keyboards editors. */
export interface CustomEmojiRow {
  /** Telegram's custom emoji id: digits, as a string. */
  id: string
  /** The plain emoji it stands for, which goes inside its <tg-emoji> tag. */
  emoji: string
  /** How Telegram draws it: a still picture, a Lottie animation or a WebM video (see `…/animation`); null while unknown. */
  format: 'static' | 'animated' | 'video' | null
  /** Telegram paints it in the colour of the surrounding text (`needs_repainting`). */
  repaint: boolean
  updated_at: string | null
}

export interface CustomEmojisResponse {
  /** Most recently seen first. */
  emojis: CustomEmojiRow[]
  /** Whether the bot can send premium emoji, as the last /emoji check found; null before the first check. */
  status: {
    ok: boolean
    checked_at: string
  } | null
}

/** A plain emoji the bot's texts draw as a premium one. */
export interface PremiumTextItem {
  /** One plain emoji (❤ and ❤️ are the same one). */
  emoji: string
  /** The premium emoji's Telegram id: digits, as a string. Each premium emoji once. */
  emoji_id: string
}

/** A plain emoji the bot's texts draw as a premium one, and how many texts it is in. */
export interface PremiumTextRow {
  /** One plain emoji. */
  emoji: string
  /** The premium emoji's Telegram id: digits, as a string. */
  emoji_id: string
  /** How many of the shop's texts it is drawn premium in, as they are worded now. */
  texts: number
}

/** A plain emoji the shop's texts carry where the map would draw it premium, and the premium emoji it is swapped for. */
export interface PremiumTextUse {
  /** One plain emoji, as first met (the form with its variation selector preferred); ❤ and ❤️ are one. */
  emoji: string
  /** How many of the shop's texts carry it where the map would draw it: their own words outside a premium emoji, code, a link or a date; a button's leading emoji, with words after it and no premium emoji of its own right after (a name filled in may still bring one); never a popup. Signs that are no emoji (━, ★, ✓) are left out. */
  texts: number
  /** How many buttons of the start menu as a customer is shown it (programs switched off left out), while it is inline buttons, start with it, have words after it and no icon of their own; 0 for a keyboard under the text field. */
  menu: number
  /** The premium emoji the map swaps it for (digits, as a string); null while it has none. */
  emoji_id: string | null
}

export interface PremiumTextsRequest {
  opened?: OpenedSettings
  /** Left out: as it is. */
  enabled?: boolean
  /** The whole map, in order; left out: as it is. */
  items?: PremiumTextItem[]
}

export interface PremiumTextsResponse {
  premium_texts: {
    /** The texts draw the mapped emoji premium — every text's own words, the default and the reworded alike; a premium emoji a text carries itself wins. */
    enabled: boolean
    /** In the admin's order. */
    items: PremiumTextRow[]
    /** Every plain emoji the shop's texts and its inline start menu carry, the most carried first, with the premium emoji swapped in; then the map's emoji nothing carries any more, in its order. */
    emojis: PremiumTextUse[]
    /** Whether the bot can send premium emoji, as last found — by the check, /emoji or a message Telegram answered —; null before it was ever found. */
    status: {
      ok: boolean
      checked_at: string
    } | null
    /** The switch may be turned on: the bot was found able to send premium emoji. */
    can_enable: boolean
    /** The most emoji the map holds. */
    max: number
  }
}

/** Which device a platform is for: `android`, `ios` (iPhone and iPad), `windows`, `macos`, `linux`, `tv` or `other`. The mini app shows the platform of the customer's own device first and draws its icon by it; customers never read it as text. */
export type TutorialPlatformKind = 'android' | 'ios' | 'windows' | 'macos' | 'linux' | 'tv' | 'other'

/** What a guide's media item is: a picture (`photo`: JPEG, PNG or WebP), an MP4 `video`, a GIF (`animation`: a GIF, or a silent MP4 Telegram keeps as one), any other file (`document`), or a `link` — an address with a button label, and no file. */
export type TutorialMediaKind = 'photo' | 'video' | 'animation' | 'document' | 'link'

/** A place to install or download a guide's app: its button's label and its address. */
export interface TutorialLink {
  /** 1 to 32 characters: «Google Play». */
  label: string
  /** An http or https address written whole (`https://…`), at most 512 characters, to a domain (not localhost, not an IP address), with no user name or password and no space or invisible character (a zero-width non-joiner in its path is fine). */
  url: string
}

/** A guide's picture, video, GIF, file or link, as the editors show it. A file item is held by a file on the host (`has_file`), by a Telegram file id of the shop's bot (`in_telegram`), or both: with neither — its file gone from the host (backups hold no tutorial files), a file id of a bot whose token changed — it is «فایل در دسترس نیست», skipped wherever it is shown until it is sent again. */
export interface TutorialMedia {
  id: number
  updated_at: SavedAt
  kind: TutorialMediaKind
  /** The name the file was uploaded, or sent to the bot, with (cleaned); null for a link or a file sent with none. */
  file_name: string | null
  /** The file's type as it is served (`image/jpeg`, `video/mp4`, `application/octet-stream` for a document…); null for a link. */
  mime: string | null
  /** The file's size in bytes — a picture's as the shop keeps it, written again without its metadata (camera, location); null for a link, or while unknown. */
  size: number | null
  /** The file is on the host: its preview is `GET /tutorials/media/{id}/file`, and the mini app and the website show it. False for a link. */
  has_file: boolean
  /** The shop's bot, with its token now, holds the file by a Telegram file id and sends it by that. Without the file on the host it is «فقط در ربات»: the bot sends it, and the mini app and the website say to see it in the bot. False for a link. */
  in_telegram: boolean
  /** A picture on the host Telegram takes as no photo for its size — width and height together over 10000 pixels, or one side over 20 times the other (a long scrolling screenshot) —: the bot sends it as a file, on its own, never in the album; the mini app and the website show it as a picture. False for anything else. */
  as_file: boolean
  /** Where its file is could not be read this time (the host refused a check; the shop's log says why): `has_file`, `in_telegram` and `as_file` are false for it, which says nothing of the file itself — «وضعیت فایل خوانده نشد», not «فایل در دسترس نیست». False for a link. */
  check_failed: boolean
  /** A link's address; null for a file. */
  url: string | null
  /** A link's button text («🎬 دیدن ویدیو» when left blank); null for a file. */
  label: string | null
  /** Telegram HTML shown with it; null for none. */
  caption: string | null
  sort: number
}

/** A guide of a platform, usually one VPN app: its steps, where it is installed from, the address that hands it a subscription link, and its media. */
export interface TutorialGuide {
  id: number
  updated_at: SavedAt
  /** The platform it is under. */
  platform_id: number
  /** The app's name (v2rayNG), unique on its platform. */
  title: string
  /** The premium emoji the bot draws for the title's leading emoji (Telegram's custom emoji id): on its button as its icon, in its text in the emoji's place. Null for none. */
  emoji_id: string | null
  /** Its steps, in Telegram HTML; null for none. */
  body: string | null
  /** Where it is installed from, in order (the bot's URL buttons); empty for none. */
  links: TutorialLink[]
  /** The address that hands the app a subscription link (the mini app's «اتصال سریع»), a template: `{link}` the link as it is, `{link_encoded}` the link URL-encoded, `{name}` the service's name URL-encoded (TutorialGuideRequest says the rest). The bot does not use it. Null: the app takes no such address. */
  import_url: string | null
  /** ⭐ «پیشنهادی». */
  featured: boolean
  is_active: boolean
  sort: number
  /** Its pictures, videos, GIFs, files and links, in order. */
  media: TutorialMedia[]
}

/** A device customers pick under «📚 آموزش» («دستگاه»), with its guides. */
export interface TutorialPlatform {
  id: number
  updated_at: SavedAt
  /** Unique in the shop; a plain emoji may lead it («🤖 اندروید»). */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (Telegram's custom emoji id): on its button as its icon, in its text in the emoji's place. Null for none. */
  emoji_id: string | null
  kind: TutorialPlatformKind
  /** Telegram HTML shown above its guides; null for none. */
  note: string | null
  /** Customers see it while it is on and has a guide switched on. */
  is_active: boolean
  sort: number
  /** In order, switched off ones too. */
  guides: TutorialGuide[]
}

export interface TutorialsResponse {
  /** Every platform, switched off ones too, in the shop's order. */
  platforms: TutorialPlatform[]
  /** An agent's shop — the agent's own panel, or the owner's opened on it —: «کپی از فروشگاه اصلی» (`POST /tutorials/copy-main`) is offered. False in the main shop. */
  from_main: boolean
  /** What the shop's «آموزش» holds at most; past it, a change is refused (a 422). */
  limits: {
    /** Platforms a shop: 20. */
    platforms: number
    /** Guides a platform: 30. */
    guides: number
    /** Media items a guide: 10, a Telegram album's most. */
    media: number
    /** Install links a guide: 6. */
    links: number
    /** A picture: 10 MB. */
    photo_bytes: number
    /** A video or a GIF: 50 MB. */
    video_bytes: number
    /** Any other file: 50 MB. */
    document_bytes: number
    /** The most PHP takes in one upload on this host (the smaller of its upload_max_filesize and post_max_size): a larger file is refused before the limits above. 0 when PHP sets none. */
    upload_bytes: number
  }
  /** What the shop's files on the host take. */
  usage: {
    /** Their bytes, all together; null when they could not be measured this time (the shop's log says why). */
    bytes: number | null
    /** The most an agent's shop's files may take in all (300 MB); null for the main shop, which has no quota. */
    quota: number | null
  }
  /** The platform kinds the editors offer, in order, each with its name. */
  kinds: {
    kind: TutorialPlatformKind
    /** «اندروید». */
    label: string
  }[]
}

export interface TutorialPlatformResponse {
  platform: TutorialPlatform
}

export interface TutorialGuideResponse {
  guide: TutorialGuide
}

export interface TutorialMediaResponse {
  media: TutorialMedia
}

/** Where a guide is copied to, and the copy's title. */
export interface TutorialGuideCopyRequest {
  /** A platform of the shop: the guide's own, or another. */
  platform_id: number
  /** 1 to 64 characters, unique on that platform. Left out or blank: the guide's own when free there, else «… (کپی)», «… (کپی ۲)» and on. */
  title?: string
}

export interface TutorialGuideCopyResponse {
  guide: TutorialGuide
  /** Media items not copied: their file is neither on the host nor held by the bot (or could not be checked). */
  left_out: number
}

export interface TutorialCopyMainResponse {
  /** What «کپی از فروشگاه اصلی» added to the agent's shop. */
  added: {
    platforms: number
    /** To the platforms it added and to the shop's own. */
    guides: number
    media: number
  }
  /** The added guides' media items not copied. */
  left_out: {
    /** Files only the main bot holds (its Telegram file id is no other bot's). */
    bot_only: number
    /** Files past the agent's 300 MB. */
    no_room: number
  }
}

export interface TutorialDefaultsResponse {
  /** What «بازگرداندن پیش‌فرض‌ها» added. */
  added: {
    platforms: number
    /** To the platforms it added and to the shop's own. */
    guides: number
  }
}

/** A platform to add or update. */
export interface TutorialPlatformRequest {
  updated_at?: OpenedAt
  /** 1 to 64 characters, unique in the shop; a plain emoji may lead it («🤖 اندروید»). */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (a custom emoji id, digits): the name must start with an emoji while one is set. Blank or null for none. Left out: none for a new one; an existing one keeps its own while its name still starts with an emoji. */
  emoji_id?: string | null
  /** A TutorialPlatformKind. Left out: `other` for a new platform, unchanged for an existing one. */
  kind?: string
  /** Telegram HTML shown above its guides, as the bot texts take it, at most 1024 characters as shown. Blank or null for none. Left out: none for a new platform, unchanged for an existing one. */
  note?: string | null
  /** Left out: on for a new platform, unchanged for an existing one. */
  is_active?: boolean
}

/** A guide to add or update. */
export interface TutorialGuideRequest {
  updated_at?: OpenedAt
  /** A platform of the shop. Another than the guide's own moves it there, after its guides. */
  platform_id: number
  /** 1 to 64 characters, unique on its platform. */
  title: string
  /** The premium emoji the bot draws for the title's leading emoji (a custom emoji id, digits): the title must start with an emoji while one is set. Blank or null for none. Left out: none for a new one; an existing one keeps its own while its title still starts with an emoji. */
  emoji_id?: string | null
  /** Its steps, in Telegram HTML as the bot texts take it, at most 4096 characters as shown. Blank or null for none. Left out: none for a new guide, unchanged for an existing one. */
  body?: string | null
  /** Where it is installed from, in order; the list replaces the guide's. At most 6, each a `label` of 1 to 32 characters and an http or https `url` as TutorialLink says. Left out: none for a new guide, unchanged for an existing one. */
  links?: TutorialLink[]
  /** The address that hands the app a subscription link (the mini app's «اتصال سریع»): a template holding `{link}` (the link as it is) or `{link_encoded}` (the link URL-encoded), and maybe `{name}` (the service's name URL-encoded); one that ends in `#{name}` drops that end when the link has a `#` of its own. It starts with the app's scheme in lower case (`^[a-z][a-z0-9+.-]{1,31}:`), never one no VPN app has — javascript, data, vbscript, file, blob, about, view-source, chrome, chrome-extension, edge, microsoft-edge, moz-extension, resource, res, jar, mhtml, mk, its, content, intent, android-app, itms, itms-apps, itms-services, shortcuts, workflow, jnlp, shell, search, search-ms, help, x-man-page, app-settings, prefs, smb, afp, nfs, ftp, ftps, sftp, ssh, telnet, vnc, rdp, mailto, sms, tel, callto, facetime, facetime-audio, sip, webcal, tg, market, a proxy's config (vless, vmess, ss, ssr, trojan, tuic, hysteria, hysteria2, hy2, wireguard, wg, socks, socks4, socks5, juicity, naive, naive+https, naive+quic, anytls, shadowtls, brook, mieru), or any that starts with ms- or x-apple —, holds no other placeholder, no space or invisible character and no other address in its own words (`://`, as written or URL-decoded), and is at most 512 characters: `v2rayng://install-sub?url={link_encoded}#{name}`, `happ://add/{link}`. Blank or null for none. Left out: none for a new guide, unchanged for an existing one. */
  import_url?: string | null
  /** ⭐ «پیشنهادی». Left out: not for a new guide, unchanged for an existing one. */
  featured?: boolean
  /** Left out: on for a new guide, unchanged for an existing one. */
  is_active?: boolean
}

/** A guide's switches: either, or both. JSON booleans only. */
export interface TutorialGuidePatchRequest {
  is_active?: boolean
  /** ⭐ «پیشنهادی». */
  featured?: boolean
}

/** A link to add to a guide, as JSON (a file comes as a form: TutorialMediaUploadRequest). */
export interface TutorialMediaLinkRequest {
  kind: 'link'
  /** An http or https address (a video on YouTube or Aparat, a channel post, a file elsewhere) written whole (`https://…`), at most 512 characters, to a domain (not localhost, not an IP address), with no user name or password and no space or invisible character (a zero-width non-joiner in its path is fine). */
  url: string
  /** Its button's text, at most 64 characters. Blank, null or left out: «🎬 دیدن ویدیو». */
  label?: string | null
  /** Telegram HTML shown with it, at most 1024 characters as shown. Blank, null or left out: none. */
  caption?: string | null
}

/** A file to add to a guide, as a browser form uploads it; its kind is told by its content (`POST /tutorials/guides/{id}/media` says how). */
export interface TutorialMediaUploadRequest {
  file: Blob
  /** Telegram HTML shown with it, at most 1024 characters as shown. Blank or left out: none. */
  caption?: string
}

/** A media item's words: a field sent changes, one left out stays. */
export interface TutorialMediaRequest {
  updated_at?: OpenedAt
  /** Telegram HTML shown with it, at most 1024 characters as shown. Blank or null for none. */
  caption?: string | null
  /** A link's address: http or https, written whole (`https://…`), at most 512 characters, to a domain (not localhost, not an IP address), with no user name or password and no space or invisible character (a zero-width non-joiner in its path is fine). A file has none. */
  url?: string
  /** A link's button text, at most 64 characters; blank or null for «🎬 دیدن ویدیو». A file has none. */
  label?: string | null
}

/** What a gift code gives: Toman in the wallet, or a free service of a plan. */
export type GiftCodeKind = 'wallet' | 'plan'

/** A gift code's status: `unused`, `redeemed` by a customer, or `expired` without being redeemed. */
export type GiftCodeStatus = 'unused' | 'redeemed' | 'expired'

/** A gift code («کد هدیه»), redeemable once by one customer of the shop. */
export interface GiftCodeRow {
  id: number
  /** Upper-case Latin letters and digits, as stored and matched. Customers may type it in any case, with dashes and spaces. */
  code: string
  /** Its batch label. */
  batch: string | null
  kind: GiftCodeKind
  /** Toman, for the wallet; null for a plan. */
  amount: string | null
  /** The plan it gives; null for a Toman code, or when the plan was deleted (then nobody can redeem it). */
  plan: NamedRef | null
  /** When it expires (the first moment it can no longer be redeemed); null for never. */
  expires_at: string | null
  status: GiftCodeStatus
  /** Who redeemed it; null while unredeemed, or once their account is gone. */
  redeemed_by: UserRef | null
  redeemed_at: string | null
  /** For a redeemed plan code: the order that delivered its service. */
  order: RewardOrderRef | null
  created_at: string | null
}

export interface RewardOrderRef {
  id: number
  status: OrderStatus
}

export interface GiftCodesResponse {
  codes: GiftCodeRow[]
  meta: PageMeta
}

/** A batch of gift codes to create. Every refusal is returned at once, under its field. */
export interface GiftCodeBatchRequest {
  /** How many codes, 1 to 500. */
  count: WholeNumberInput
  kind: GiftCodeKind
  /** For `wallet` codes (required): whole Toman each code adds to the wallet, 1,000 to 500,000,000. */
  amount?: AmountInput
  /** For `plan` codes (required): the plan whose service each code gives. Any plan of the shop, even one that is switched off. */
  plan_id?: number
  /** The batch label (at most 64 characters). A batch is listed, copied and deleted by its label. */
  batch: string
  /** A prefix for every code: Latin letters and digits, at most 12 (dashes and spaces are dropped, letters upper-cased). Blank for none. */
  prefix?: string
  /** The last day the codes can be redeemed, in the shop's time zone (YYYY-MM-DD): today or later, and no later than 2038-01-17 — the last day the database's timestamps hold on any shop's clock (MySQL's end at 2038-01-19 03:14:07 UTC); a later one is a 422 on `expires_on` that names it. Blank or left out: never expires. */
  expires_on?: string
}

export interface GiftCodeBatchResponse {
  batch: string
  /** The new codes, for copying. */
  codes: string[]
}

export interface GiftCodeBatch {
  batch: string | null
  total: number
  redeemed: number
  /** Expired without being redeemed. */
  expired: number
  /** Not yet redeemed. */
  unused: number
  /** When its newest codes were created. */
  created_at: string | null
}

export interface GiftCodeBatchesResponse {
  batches: GiftCodeBatch[]
}

export interface GiftCodesUnusedResponse {
  codes: string[]
}

export interface GiftCodeDiscardRequest {
  /** The batch's label. */
  batch: string
}

export interface GiftCodesDeletedResponse {
  deleted: number
}

/** What a lucky wheel slice gives: `nothing` («پوچ»), Toman in the wallet (`wallet`), GB of `traffic` or `days` on one of the customer's running services, or a free service of a `plan`. */
export type WheelPrizeKind = 'nothing' | 'wallet' | 'traffic' | 'days' | 'plan'

/** A lucky wheel («گردونه شانس») slice. Its chance is its weight divided by the total weight of the enabled slices the customer can receive at the moment of the spin. */
export interface WheelPrizeRow {
  updated_at: SavedAt
  id: number
  /** The text the wheel shows. */
  label: string
  kind: WheelPrizeKind
  /** Toman (wallet), GB (traffic) or days (days); null for nothing and plan. */
  amount: string | null
  /** For a plan slice: the plan; null once the plan is deleted (then nobody can win it). */
  plan: NamedRef | null
  /** Whether the plan was hidden from the agent's sale after it was picked: nobody can win the slice until another plan is picked, and its share goes to the rest. */
  plan_hidden: boolean
  weight: number
  enabled: boolean
  sort: number
}

export interface WheelPrizesResponse {
  prizes: WheelPrizeRow[]
}

export interface WheelPrizeResponse {
  prize: WheelPrizeRow
}

/** A wheel slice to add or update. Every refusal is returned at once, under its field. */
export interface WheelPrizeRequest {
  updated_at?: OpenedAt
  /** The text the wheel shows, at most 32 characters. */
  label: string
  kind: WheelPrizeKind
  /** For wallet: whole Toman, at least 1,000. For traffic: GB above zero, up to two decimals, at most 10000. For days: whole days, 1 to 3650. Ignored for nothing and plan. */
  amount?: AmountInput
  /** For a plan slice: the plan whose service it gives — one of this shop, on sale or not, that the wallet does not pay as it is used and, unless the slice had it already, the owner has not hidden from the shop. */
  plan_id?: number
  /** 1 to 10000. */
  weight: WholeNumberInput
  /** Left out: on for a new slice, unchanged for an existing one. */
  enabled?: boolean
}

/** A row's on/off switch, as its list's toggle sends it: a payment method, a wheel slice, a cashback rule, a discount code, a sale or a gift offer. A JSON boolean only (a 422 on `enabled` otherwise). */
export interface WheelPrizeSwitchRequest {
  enabled: boolean
}

/** What became of a prize of the wheel or the draw: `given`; `not_given` — a spin's cost was refunded and the spin counts for no cooldown; a winner's is for support to add by hand —; or `unsure`: the service's panel did not say whether it took the traffic or days, or the shop stopped in the middle. It is held then, neither given again nor given back: the panel is asked a few minutes later and it becomes one of the two (on a panel that sells packages it stays, for support). */
export type PrizeState = 'given' | 'unsure' | 'not_given'

/** A lucky wheel spin: the slice it landed on (as the slice was then) and the result. */
export interface WheelSpinRow {
  id: number
  customer: UserRef
  label: string
  kind: WheelPrizeKind
  amount: string | null
  /** The prize was given (for a plan: ordered): `state` is `given`. */
  given: boolean
  state: PrizeState
  /** Why it was not given, or that it is not known; null when it was given. */
  outcome: string | null
  /** For a plan slice: the order that delivered its service. */
  order: RewardOrderRef | null
  /** The service that got the traffic or days, or the plan's new service, by its client's name on the panel. */
  subscription: NamedRef | null
  created_at: string | null
}

/** What came of a bank deposit (a forwarded SMS, or Rikhtam's word): `received` (being looked at), `matched` (it approved a card payment — by its sum, or attached to it by hand at Rikhtam), `unmatched` (no open card payment asks its sum, its source could not vouch it was a bank's deposit — ForApp did not recognise the SMS —, or an attach by hand was refused: `note` says why), `ambiguous` (more than one does; none approved), `ignored` (a withdrawal, no sum read in Rial, or older than three days), `test` (the app's test). */
export type DepositStatus = 'received' | 'matched' | 'unmatched' | 'ambiguous' | 'ignored' | 'test'

export interface DepositRow {
  id: number
  /** Where it came from: `forapp` (the phone app), `rikhtam`. */
  source: string
  status: DepositStatus
  /** The sum the SMS said, in Rial; null when none was read. */
  amount_rial: number | null
  /** The same in Toman, as the shop prices. */
  amount: string | null
  bank: string | null
  sender: string | null
  /** The SMS as it came; for Rikhtam, which sends no SMS, a line made of what it sent (the sum, the account's last digits, the time). */
  body: string | null
  /** Why it approved nothing — or how it approved its payment when not by its sum alone. */
  note: string | null
  /** The card payment it approved. */
  payment: {
    id: number
    order_id: number
    customer: UserRef
  } | null
  /** When the phone got it. */
  received_at: string | null
  created_at: string | null
}

export interface DepositsResponse {
  deposits: DepositRow[]
  meta: PageMeta
}

export interface DepositSettingsRequest {
  enabled: boolean
}

export interface DepositSettingsResponse {
  enabled: boolean
  /** The key the app sends as `X-API-Key`; null while the shop does not listen. */
  key: string | null
  /** The phone apps the shop takes, each with the address its owner pastes in it beside the shop's key (Rikhtam is apart: `rikhtam`). */
  sources: {
    key: string
    label: string
    webhook_url: string
  }[]
  /** When a phone app's last SMS came (not a test; Rikhtam's deposits not counted). */
  last_received_at: string | null
  /** When a phone app's last test came. */
  last_test_at: string | null
  /** SMS of the last seven days that approved nothing (unmatched or ambiguous): support to look at. */
  waiting: number
  rikhtam: DepositRikhtam
}

/** Rikhtam (rikhtam.com, «ریختم»): connected by its gateway's «کلید امنیتی» (`PUT …/deposits/settings/rikhtam`), which Rikhtam makes and the owner pastes; the shop registers its own address with the gateway. Its deposits are taken while «تایید خودکار واریز» is on; one its owner attaches to a payment by hand, either way. */
export interface DepositRikhtam {
  /** The shop keeps a Rikhtam key. */
  connected: boolean
  /** The domain the Rikhtam gateway is for, as Rikhtam said when the address was last registered; null when not connected. */
  domain: string | null
  /** The gateway's id at Rikhtam; null when not connected. */
  project_id: number | null
  /** The shop's address for Rikhtam (its deposits and crypto payments): what the shop registers, or the owner puts in the gateway's «آدرس کال‌بک». */
  callback_url: string
  /** When the address was last registered; null when not connected. */
  connected_at: string | null
}

export interface RikhtamConnectRequest {
  /** The Rikhtam gateway's «کلید امنیتی», from Rikhtam's panel. */
  secret: string
}

export interface PaymentRikhtamResponse {
  /** The shop's Rikhtam is connected; false: the list is empty, nothing asked. */
  connected: boolean
  deposits: RikhtamDeposit[]
}

/** A deposit Rikhtam holds that no invoice took. */
export interface RikhtamDeposit {
  /** Rikhtam's id for it: what `POST …/rikhtam` attaches. */
  uid: string
  /** Its sum, in Toman. */
  amount: string
  received_at: string | null
  /** The last four digits of the account it came into; null when Rikhtam gave none. */
  account: string | null
  /** Whether it covers the payment's order's own price — the only kind that pays it when attached (one short of it is refused). */
  covers: boolean
}

export interface PaymentRikhtamRequest {
  /** The deposit to attach, from `GET …/rikhtam`. */
  uid: string
}

export interface PaymentRikhtamAttachResponse {
  payment: PaymentRow
  /** Rikhtam's word on it, to show — or the shop's, when Rikhtam's answer was lost or a refusal though the deposit did approve the payment. */
  message: string
  /** Rikhtam's fee for it, in Toman; null when it gave none. */
  fee: string | null
}

export interface WheelSpinsResponse {
  spins: WheelSpinRow[]
  meta: PageMeta
}

/** Where a free test account stands: `making` (its panel is still being asked), `waiting` (its hours start at the first connection), `running`, `disabled` (switched off by support), `ended` (its time or traffic ran out, or its panel no longer has it), `removed` (deleted from its panel and the shop; it still counts in the customer's quota). */
export type TestAccountState = 'making' | 'waiting' | 'running' | 'disabled' | 'ended' | 'removed'

/** A free test account («اکانت تست») the shop gave, with the terms it got (as its server's were then). */
export interface TestAccountRow {
  id: number
  customer: UserRef
  /** Null once the server is deleted. */
  server: NamedRef | null
  traffic_bytes: number
  duration_hours: number
  /** Its hours counted from the first connection; otherwise from the moment it was made. */
  on_hold: boolean
  state: TestAccountState
  /** Its service, as last read from its panel; null while it is being made and once it is removed. */
  subscription: {
    id: number
    /** The client's name on the panel ("test_ali_1"). */
    name: string
    status: SubscriptionStatus
    /** In bytes; a limit of 0 means unlimited. */
    traffic: {
      limit: number
      used: number
    }
    /** When the first connection started its hours; null until then. */
    starts_at: string | null
    /** Null while it waits for the first connection. */
    expires_at: string | null
  } | null
  /** The customer bought a service with a price after taking it, or paid for a GB or more of usage since. */
  bought_after: boolean
  created_at: string | null
  /** When its service was made; null while it is being made. */
  issued_at: string | null
  /** When it ended — its deadline, or when the shop found its traffic used up or its client gone (its removal is counted from then); null while it runs (and past its deadline until the shop next reads its panel), and once it is removed. */
  ended_at: string | null
}

export interface TestAccountsResponse {
  tests: TestAccountRow[]
  meta: PageMeta
}

/** A server with its test terms (`ServerTestAccount`), and whether it would give a test in this shop now. */
export interface TestServerRow {
  id: number
  name: string
  /** The server gives free tests (the bot settings switch them on for the shop as a whole). */
  test_enabled: boolean
  /** A test's traffic, in MB. */
  test_traffic_mb: number
  /** A test's term, in hours. */
  test_duration_hours: number
  /** The hours count from the customer's first connection; otherwise from the moment the test is made. */
  test_on_hold: boolean
  /** The server would give a test in this shop now: it is switched on for tests (`test_enabled`), it can take a client (switched on, able to deliver what it hands customers — subscription links, or configs from a connector that gives them —, with room, and an inbound it sells where its panel has inbounds), and in an agent's shop the agent's bot has a test's traffic left. The shop's own rules are not counted: its switch (the bot settings' `test_enabled`), the daily cap and each customer's quota. While the shop's switch is off, no customer gets a test, whatever this says. */
  available: boolean
}

export interface TestServersResponse {
  servers: TestServerRow[]
}

/** A loyalty tier («سطح وفاداری»). A customer is on the highest tier whose `min_spent` they reached; it gives them a discount on purchases and extra cashback on payments. */
export interface LoyaltyTierRow {
  updated_at: SavedAt
  id: number
  name: string
  /** Toman a customer must have spent: paid and unrefunded purchases, renewals and extras. */
  min_spent: string
  /** 0 to 100; 0 for none. At checkout the largest automatic discount applies (a sale, the personal discount, or this). */
  discount_percent: number
  /** 0 to 100; 0 for none. Added to the cashback rules' percent while cashback is on. */
  cashback_percent: number
  /** How many customers are on it now. */
  customers: number
}

export interface LoyaltyTiersResponse {
  /** Lowest threshold first. */
  tiers: LoyaltyTierRow[]
}

export interface LoyaltyTierResponse {
  tier: LoyaltyTierRow
}

/** A loyalty tier to add or update. Every refusal is returned at once, under its field. */
export interface LoyaltyTierRequest {
  updated_at?: OpenedAt
  /** At most 32 characters, unique within the shop. */
  name: string
  /** Whole Toman, 0 or more; no two tiers may share a threshold. 0 puts every customer on it from the start. */
  min_spent: AmountInput
  /** 0 to 100. */
  discount_percent: WholeNumberInput
  /** 0 to 100. */
  cashback_percent: WholeNumberInput
}

/** A customer's loyalty standing: their tier, what they spent, and the next tier. */
export interface LoyaltyStanding {
  /** Their tier; null when below the first tier, or when the shop has no tiers. */
  tier: {
    id: number
    name: string
    discount_percent: number
    cashback_percent: number
  } | null
  /** Toman spent: paid and unrefunded purchases, renewals and extras. */
  spent: string
  /** The next tier above their spending; null at the top, or when the shop has no tiers. */
  next: {
    name: string
    /** Toman. */
    min_spent: string
    /** Toman still to spend to reach it. */
    missing: string
  } | null
}

/** An order type a customer buys for themselves — what a discount and a cashback rule can apply to, and what loyalty and the nightly draw count: never a wallet top-up or an agent's traffic. */
export type OwnOrderType = 'purchase' | 'renewal' | 'extra_traffic' | 'extra_time' | 'extra_devices'

/** A cashback rule («کش‌بک»): this percent of what a delivered order paid goes back to the customer's wallet, for the listed order types, for members of its customer group (null: anyone) who paid with its payment method (null: any). Of the enabled rules matching an order, the highest percent applies; the customer's loyalty tier adds its own. */
export interface CashbackRuleRow {
  updated_at: SavedAt
  id: number
  percent: number
  order_types: OwnOrderType[]
  /** Only its members; null for anyone. */
  customer_group: NamedRef | null
  /** Only orders paid with it, by its label; null for any. */
  payment_method: {
    id: number
    label: string
  } | null
  enabled: boolean
}

export interface CashbackRulesResponse {
  rules: CashbackRuleRow[]
}

export interface CashbackRuleResponse {
  rule: CashbackRuleRow
}

/** A cashback rule to add or update. Every refusal is returned at once, under its field. */
export interface CashbackRuleRequest {
  updated_at?: OpenedAt
  /** 1 to 100. */
  percent: WholeNumberInput
  /** At least one. */
  order_types: OwnOrderType[]
  /** A customer group of the shop; null or left out for anyone. */
  customer_group_id?: number | null
  /** The payment method the order must be paid with; null or left out for any. */
  payment_method_id?: number | null
  /** Left out: on for a new rule, unchanged for an existing one. */
  enabled?: boolean
}

/** A row's on/off switch, as its list's toggle sends it: a payment method, a wheel slice, a cashback rule, a discount code, a sale or a gift offer. A JSON boolean only (a 422 on `enabled` otherwise). */
export interface CashbackRuleSwitchRequest {
  enabled: boolean
}

/** What the nightly draw gives each winner: Toman in the wallet (`wallet`), GB of `traffic` or `days` on one of their running services, or a free service of a `plan`. */
export type LotteryPrizeKind = 'wallet' | 'traffic' | 'days' | 'plan'

/** One nightly draw among buyers («قرعه‌کشی شبانه»): its day, its entries, its prize (as it was then), and its winners in the order drawn. */
export interface LotteryDrawRow {
  id: number
  /** The day it was drawn for, in the shop's time zone. */
  day: string
  /** Its entries: the paid orders of the previous 24 hours, or the buyers (one entry each). */
  entries: number
  prize: {
    kind: LotteryPrizeKind
    /** Toman (wallet), GB (traffic) or days (days); null for a plan. */
    amount: string | null
    /** For a plan prize: the plan; null once it is deleted. */
    plan: NamedRef | null
    /** What it gives, as the customer reads it. */
    words: string
  }
  winners: LotteryWinnerRow[]
  created_at: string | null
}

export interface LotteryWinnerRow {
  id: number
  customer: UserRef
  state: PrizeState
  /** What they were given, as they read it; for another `state`, what is known of it, for the admin. */
  outcome: string | null
  /** For a plan prize: the order that delivered its service. */
  order_id: number | null
  /** The service that got the traffic or days, or the plan's new service. */
  subscription_id: number | null
}

export interface LotteryDrawsResponse {
  draws: LotteryDrawRow[]
  meta: PageMeta
}

/** What a discount code takes off: a `percent` of the amount (capped at `max_discount` Toman when set), a `fixed` number of Toman (never more than the amount), or the whole amount (`free`). */
export type DiscountType = 'percent' | 'fixed' | 'free'

/** A code's, sale's or gift offer's current state: `active`, switched `off`, `scheduled` (not started), `ended`, or (never a sale) `used_up`. */
export type DiscountState = 'active' | 'off' | 'scheduled' | 'ended' | 'used_up'

/** Where a discount came from: a timed `sale` («فروش ویژه»), the customer's `personal` percent («تخفیف اختصاصی») or their loyalty `tier` (only the largest of these three applies, never two together), or the `code` they typed, applied to the remaining amount. */
export type DiscountSource = 'sale' | 'personal' | 'tier' | 'code'

/** One discount applied to a price, labelled for the customer («فروش ویژه نوروز ۲۰٪», «تخفیف اختصاصی شما ۱۰٪», «سطح طلایی ۵٪», «کد NOWRUZ»). */
export interface DiscountLine {
  source: DiscountSource
  label: string
  /** Toman taken off. */
  amount: string
  /** The percent; null for a fixed or free code. */
  percent: number | null
}

/** The discount code used for an order. */
export interface OrderDiscountCode {
  /** Null once the code is deleted. */
  id: number | null
  code: string
}

/** What a purchase or a renewal buys, in words — the one wording the bot and the report group use too: its plan's name, or a service the customer built («سرویس دلخواه») as «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». Extra traffic, time or devices: its service's plan's name (null for a service without a plan). Null for any other order (a wallet top-up, an agent's traffic, a month of `usage`). */
export type OrderPackageName = string | null

/** A discount code («کد تخفیف») a customer types at checkout, in the bot or on the website. Stored and matched in upper case. */
export interface DiscountCodeRow {
  updated_at: SavedAt
  id: number
  code: string
  /** The admin's private note about it; a gifted code's names the order it came with. */
  note: string | null
  type: DiscountType
  /** For `percent`: the whole percent; for `fixed`: Toman; null for `free`. */
  value: string | null
  /** For `percent`: the most Toman it takes off; null for no cap. */
  max_discount: string | null
  /** The minimum order amount (after the automatic discount) for the code to apply; null for none. */
  min_amount: string | null
  /** The order types it applies to; null for every type a discount can apply to. */
  order_types: OwnOrderType[] | null
  /** The plans it names one by one (for a renewal or extra, the service's plan counts); null for none. With `categories`, it applies to these plans and to every plan in those categories; both null: any plan. */
  plans: NamedRef[] | null
  /** The plan categories it names: it applies to every plan filed under one as the plan is at checkout — a plan moved there later too, and one in a category switched off; null for none. Plans and categories deleted since are left out of both lists, and a code whose plans and categories are all gone applies to no plan (an empty list here, or in `plans`, is not null). */
  categories: NamedRef[] | null
  /** The servers it applies to (for a purchase, the chosen server; for a renewal or extra, the service's); null for any. */
  servers: NamedRef[] | null
  /** Only for customers who have not bought a service yet. */
  first_purchase_only: boolean
  starts_at: string | null
  /** When it stops applying; it may end at any hour of the day. */
  ends_at: string | null
  /** Total uses allowed; null for no limit. */
  max_uses: number | null
  /** Uses allowed per customer; null for no limit. */
  per_user: number | null
  enabled: boolean
  /** Orders made with it that are neither cancelled nor refunded. An unpaid order frees its use when it is cancelled or expires (see the `hold_minutes` bot setting); a refunded one gives it back. */
  uses: number
  /** Whether `DELETE /discount-codes/{id}` would delete it: false while any order but a cancelled one names it — refunded ones too, which count no use — and it is kept for their history (switch it off instead). The delete is a 409 then. */
  deletable: boolean
  state: DiscountState
  /** Whether an order's gift made it («هدیه همراه خرید») rather than an admin. */
  gifted: boolean
  /** The one customer who may use it: a gift for their own next order. To anyone else it is no code at all. Null for any other code. */
  user: UserRef | null
  /** The customer who was given it for a friend, and may not use it themselves: anyone else may, on a first purchase. Null for any other code. */
  giver: UserRef | null
  created_at: string | null
}

export interface DiscountCodesResponse {
  codes: DiscountCodeRow[]
  meta: PageMeta
}

export interface DiscountCodeResponse {
  code: DiscountCodeRow
}

/** A discount code's whole form. Every refusal is returned at once, under its field. A field left out, null or blank means what its description says. */
export interface DiscountCodeRequest {
  updated_at?: OpenedAt
  /** 3 to 32 letters, digits, `-` and `_`, unique within the shop. Stored in upper case, with Persian digits converted. */
  code: string
  /** At most 191 characters. */
  note?: string | null
  type: DiscountType
  /** For `percent`: 1 to 100. For `fixed`: whole Toman above zero. Ignored for `free`. */
  value?: AmountInput | null
  /** For `percent`: the cap, whole Toman above zero; blank or null for none. Ignored for other types. */
  max_discount?: AmountInput | null
  /** Whole Toman; blank or null for none. */
  min_amount?: AmountInput | null
  /** At least one; null (or all of them) for every type. */
  order_types?: OwnOrderType[] | null
  /** Plan ids named one by one; null or empty for none. With `category_ids` null or left out too, the code applies to any plan; both sent as lists and both empty is refused under `plan_ids` (a choice of nothing — say any plan with null). A row read with `plans: []` (its plans deleted since) and `categories: null`, sent back as read, is a lone empty `plan_ids`: every plan. */
  plan_ids?: number[] | null
  /** Plan category ids: the code applies to every plan in them, as the plan is filed at checkout, besides the plans of `plan_ids`. Null or empty for none; a category deleted since is a 422 on it. A service built by the customer, with no plan, is reached only by a code of every plan (both null or left out). */
  category_ids?: number[] | null
  /** Server ids; null or empty for any. */
  server_ids?: number[] | null
  first_purchase_only: boolean
  /** A local date and time in the shop's time zone (not the browser's), such as 2026-03-20T18:00. Blank or null: from now. */
  starts_at?: string | null
  /** The same format, after `starts_at`. Blank or null: no end. */
  ends_at?: string | null
  /** 1 or more; blank or null for no limit. */
  max_uses?: WholeNumberInput | null
  /** 1 or more; blank or null for no limit. */
  per_user?: WholeNumberInput | null
  enabled: boolean
}

/** A row's on/off switch, as its list's toggle sends it: a payment method, a wheel slice, a cashback rule, a discount code, a sale or a gift offer. A JSON boolean only (a 422 on `enabled` otherwise). */
export interface DiscountSwitchRequest {
  enabled: boolean
}

/** A timed sale («فروش ویژه»): a percent off the listed plans and the plans of the listed categories, for the listed order types, between its start and end. It is one of the automatic discounts; at checkout the largest applies. */
export interface SaleRow {
  updated_at: SavedAt
  id: number
  /** The name customers see, such as «فروش ویژه نوروز». */
  name: string
  percent: number
  /** Null for every type a discount can apply to. */
  order_types: OwnOrderType[] | null
  /** The plans it names one by one (for an extra, the service's plan counts); null for none. With `categories` null too, every plan. */
  plans: NamedRef[] | null
  /** The plan categories it names: it takes its percent off every plan filed under one as the plan is at checkout — a plan moved there later too, and one in a category switched off; null for none. Plans and categories deleted since are left out, and a sale whose plans and categories are all gone holds for no plan (an empty list is not null). */
  categories: NamedRef[] | null
  starts_at: string | null
  ends_at: string | null
  enabled: boolean
  state: DiscountState
  created_at: string | null
}

export interface SalesResponse {
  sales: SaleRow[]
}

export interface SaleResponse {
  sale: SaleRow
}

/** A sale's whole form. Every refusal is returned at once, under its field. */
export interface SaleRequest {
  updated_at?: OpenedAt
  /** At most 64 characters. */
  name: string
  /** 1 to 100. */
  percent: WholeNumberInput
  /** At least one; null (or all of them) for every type. */
  order_types?: OwnOrderType[] | null
  /** Plan ids named one by one; null or empty for none. With `category_ids` null or left out too, the sale is on every plan; both sent as lists and both empty is refused under `plan_ids` (a choice of nothing — say every plan with null). A row read with `plans: []` (its plans deleted since) and `categories: null`, sent back as read, is a lone empty `plan_ids`: every plan. */
  plan_ids?: number[] | null
  /** Plan category ids: the sale is on every plan in them, as the plan is filed at checkout, besides the plans of `plan_ids`. Null or empty for none; a category deleted since is a 422 on it. A service built by the customer, with no plan, is reached only by a sale of every plan (both null or left out). */
  category_ids?: number[] | null
  /** A local date and time in the shop's time zone, such as 2026-03-20T00:00. Blank or null: from now. */
  starts_at?: string | null
  /** The same format, after `starts_at`. Blank or null: no end. */
  ends_at?: string | null
  enabled: boolean
}

/** What a gift that comes with a purchase or a renewal gives: `days`, `traffic` or `devices` more on the service itself, credit to the `wallet`, a free `service` of a plan (an order of its own), or a discount `code`. */
export type GiftKind = 'days' | 'traffic' | 'devices' | 'wallet' | 'service' | 'code'

/** How an offer's gifts go to an order: `all` of them; one the customer picks (`choice`; the first when nobody picks); or one drawn by weight as the order is delivered (`random`, «جعبه شانس»). */
export type GiftMode = 'all' | 'choice' | 'random'

/** One gift of an offer, as the owner wrote it. */
export interface PurchaseGiftItem {
  id: number
  kind: GiftKind
  /** Whole days or devices, GB (`traffic`), Toman (`wallet`, `code`) — or, with `percent`, a whole percent. Null for a `service`. */
  amount: string | null
  /** `amount` is a percent: of the plan's traffic (`traffic`), of what is paid (`wallet`), or off an order (`code`). */
  percent: boolean
  /** The most Toman a percent of what is paid, or a percent code, comes to; null for no limit. */
  max_amount: string | null
  /** A `service`'s plan, on sale or not; null for another kind, and once that plan is deleted (the gift is given no more). */
  plan: NamedRef | null
  /** How many days a `code` is good for, from when it is given; null for another kind. */
  code_days: number | null
  /** A `code` for the first purchase of a friend of the buyer's, not for the buyer's next order. */
  code_for_friend: boolean
  /** Its weight in a lucky box's draw (`mode` `random`); 1 otherwise. */
  weight: number
  /** It in words: «۵ روز زمان اضافه», «۲۰٪ حجم اضافه», «سرویس رایگان «یک‌ماهه»». */
  words: string
}

/** An offer of gifts that come with a purchase or a renewal («هدیه همراه خرید»). Every offer that holds for an order gives its gifts, together. An order keeps what it was promised as it was made, whatever its offer says since. */
export interface PurchaseGift {
  id: number
  /** What the customer reads it as, such as «هدیه نوروز». */
  name: string
  mode: GiftMode
  /** It holds for a purchase of the plans. */
  on_purchase: boolean
  /** It holds for a renewal on the plans. */
  on_renewal: boolean
  /** «تمدید زودهنگام»: a renewal takes it only while the period in use has at least this many days left, and when it replaces no renewal ahead; null for any renewal. */
  early_days: number | null
  /** The plans it names one by one; null for none. With `categories` null too, every plan (a service the customer builds is no plan, and gets none). */
  plans: NamedRef[] | null
  /** The plan categories it names: it holds for every plan filed under one at checkout; null for none. Plans and categories deleted since are left out; an offer whose own are all gone reaches no plan (an empty list is not null). */
  categories: NamedRef[] | null
  /** Only for customers who have not bought a service yet. */
  first_purchase_only: boolean
  starts_at: string | null
  ends_at: string | null
  /** How many orders may take it in all; null for no limit. */
  max_uses: number | null
  /** How many orders of one customer may take it; null for no limit. */
  per_user: number | null
  enabled: boolean
  state: DiscountState
  /** Orders that take it: those it gave its gifts, or promised them while they are neither cancelled nor refunded. */
  uses: number
  /** Its gifts, in the owner's order. */
  items: PurchaseGiftItem[]
  /** What makes it, or one of its gifts, reach nobody or cost more than it looks, in words for the owner; no refusals. Empty for none, and for an offer switched off or ended. */
  warnings: string[]
  created_at: string | null
  updated_at: SavedAt
}

export interface PurchaseGiftsResponse {
  offers: PurchaseGift[]
}

export interface PurchaseGiftResponse {
  offer: PurchaseGift
}

export interface PurchaseGiftDeletedResponse {
  /** How many orders took it (`PurchaseGift.uses` as it was deleted); they keep their gifts. */
  orders: number
}

/** One gift of the form. A field that does not belong to its kind, or to the offer's mode, is ignored. */
export interface PurchaseGiftItemRequest {
  /** The gift it is, when it was the offer's already; left out or null for a new one. An id that is not one of the offer's gifts is refused. */
  id?: number | null
  kind: GiftKind
  /** For `days`: 1 to 365. `traffic`: 0.01 to 10000 GB, up to two decimals, or 1 to 500 percent. `devices`: 1 to 100. `wallet`: whole Toman, at least 1,000, or 1 to 100 percent. `code`: whole Toman, at least 1,000, or 1 to 100 percent. Ignored for `service`. */
  amount?: AmountInput | null
  /** Left out, false. Read for `traffic`, `wallet` and `code`. */
  percent?: boolean
  /** The ceiling of a percent `wallet` or `code`: whole Toman, at least 1,000; blank or null for none. */
  max_amount?: AmountInput | null
  /** A `service`'s plan: one of this shop, on sale or not, that the owner has not hidden from it and that the wallet does not pay as it is used. The one the gift had already is never refused, gone (null) or not. */
  plan_id?: number | null
  /** For a `code`: 1 to 365 days. */
  code_days?: WholeNumberInput | null
  /** For a `code`; left out, false. */
  code_for_friend?: boolean
  /** In a lucky box (`mode` `random`): 1 to 1000. Ignored otherwise. */
  weight?: WholeNumberInput | null
}

/** An offer's whole form. Every refusal is returned at once, under its field; a gift's under `items.<its place, from 0>.<field>`. */
export interface PurchaseGiftRequest {
  updated_at?: OpenedAt
  /** At most 64 characters. */
  name: string
  mode: GiftMode
  /** At least one of `on_purchase` and `on_renewal` is needed. */
  on_purchase: boolean
  on_renewal: boolean
  /** 1 to 365; blank or null for any renewal. Ignored without `on_renewal`. */
  early_days?: WholeNumberInput | null
  /** Plan ids named one by one; null for none. With `category_ids` null too, every plan. A choice of nothing is refused under `plan_ids`: either list sent empty while the other is empty, null or left out (say every plan with null for both) — but for an offer whose own plans and categories were all deleted since, which stays so until others are named. */
  plan_ids?: number[] | null
  /** Plan category ids: every plan filed under one at checkout, besides the plans of `plan_ids`. Null for none; a category deleted since is a 422 on it. */
  category_ids?: number[] | null
  /** Refused with `on_renewal`: a renewal is no first purchase. */
  first_purchase_only: boolean
  /** A local date and time in the shop's time zone, such as 2026-03-20T00:00. Blank or null: from now. */
  starts_at?: string | null
  /** The same format, after `starts_at`. Blank or null: no end. */
  ends_at?: string | null
  /** 1 or more; blank or null for no limit. */
  max_uses?: WholeNumberInput | null
  /** 1 or more; blank or null for no limit. */
  per_user?: WholeNumberInput | null
  enabled: boolean
  /** Its gifts in order, 1 to 10; at least 2 for `choice` and `random`. */
  items: PurchaseGiftItemRequest[]
}

/** A row's on/off switch, as its list's toggle sends it: a payment method, a wheel slice, a cashback rule, a discount code, a sale or a gift offer. A JSON boolean only (a 422 on `enabled` otherwise). */
export interface PurchaseGiftSwitchRequest {
  enabled: boolean
}

/** The span of the gifts' report: so many days up to today, or all there is. */
export type PurchaseGiftRange = '7' | '30' | '90' | 'all'

/** How often one gift of an offer was given in the span. */
export interface PurchaseGiftReportItem {
  /** Null for gifts that were removed from the offer since, or whose offer was deleted, counted together by kind. */
  item_id: number | null
  kind: GiftKind
  /** The gift as it is now; for a removed one, its kind. */
  words: string
  /** How many times it was given: with every order of an `all` offer, as often as it was picked of a `choice`, or drawn of a `random`. */
  given: number
  /** The percent of the offer's orders that got it, each counted once however many of a kind it got, to one decimal. */
  share: number
}

export interface PurchaseGiftReportOffer {
  /** Null for an offer deleted since, by the name it had. */
  offer_id: number | null
  name: string
  mode: GiftMode
  /** How many orders it gave gifts. */
  orders: number
  /** What those orders kept, in Toman. An order several offers gave to is counted under each. */
  sales: string
  /** What its gifts cost in Toman, where that is known (`PurchaseGiftReport.cost`). */
  cost: string
  /** How many gifts it gave. */
  given: number
  /** Its gifts in the owner's order — those nobody got too —, then the removed ones. */
  items: PurchaseGiftReportItem[]
}

export interface PurchaseGiftReport {
  range: PurchaseGiftRange
  /** The first day counted, on the shop's calendar; null for `all`. */
  from: string | null
  /** How many orders got gifts in the span, each once. */
  orders: number
  /** What those orders kept, in Toman (`meta.sold_amount` of `GET /orders` counts them the same way). */
  sales: string
  /** What the gifts cost in Toman, where that is known: `wallet_cost`, `service_cost` and `code_cost` together. Traffic, days and devices have no Toman of their own. */
  cost: string
  /** Wallet credit given and not taken back. */
  wallet_cost: string
  /** Free services, each at its plan's price as it was promised. */
  service_cost: string
  /** What the discount codes given really took off paid orders, so far. */
  code_cost: string
  /** Traffic given on services, in GB. */
  traffic_gb: number
  /** Days given on services. */
  days: number
  /** Devices given on services. */
  devices: number
  /** Gifts given up on that support can still give, whatever the span (`GET /purchase-gifts/given?status=failed`). */
  failed: number
  /** The offers that gave gifts in the span, the most orders first. */
  offers: PurchaseGiftReportOffer[]
}

export interface PurchaseGiftReportResponse {
  report: PurchaseGiftReport
}

/** Where a gift an order was promised stands: `promised` (given with the order's delivery), `due` (the delivery began; still to be given), `given`, `void` (not given — `reason` says why; every gift a cancelled order was promised reads so) or `taken_back` (by the order's refund). */
export type OrderGiftStatus = 'promised' | 'due' | 'given' | 'void' | 'taken_back'

/** A gift an order was promised as it was made, and what became of it. Fixed then: an offer edited or deleted since changes none. */
export interface OrderGift {
  id: number
  /** Null once the offer is deleted. */
  offer_id: number | null
  offer_name: string
  mode: GiftMode
  /** Null for a lucky box not drawn yet: `options` says what it may be. */
  kind: GiftKind | null
  /** It in words: «۵ روز زمان اضافه»; a lucky box not drawn yet: «یکی از این‌ها: …». */
  words: string
  /** Days, devices, Toman (`wallet`), or a `code`'s Toman — its percent with `percent`. Null for traffic (`traffic_gb`), a service and a box not drawn. */
  amount: string | null
  /** The traffic of a `traffic` gift, in GB; null for another kind. */
  traffic_gb: number | null
  /** A `code`'s `amount` is a percent. */
  percent: boolean
  /** The most Toman a percent `code` takes off; null for no limit, and for another kind. */
  max_amount: string | null
  /** A `service`'s plan, by its name as it was promised. */
  plan_name: string | null
  /** How many days a `code` is good for, from when it is given. */
  code_days: number | null
  /** A `code` for the first purchase of a friend of the buyer's. */
  for_friend: boolean
  /** What a lucky box not drawn yet may be, in words; empty for any other gift. */
  options: string[]
  /** What it costs the shop in Toman where that is known: wallet credit, or a free service's price as it was promised. */
  worth: string | null
  status: OrderGiftStatus
  /** Why it was not given, in the admin's words; null unless `void`. */
  reason: string | null
  given_at: string | null
  /** The discount code it gave; null for none yet, and once that code is deleted. */
  code: string | null
  /** When that code stops working. */
  code_ends_at: string | null
  /** A free service's own order; null for none yet, and for another kind. */
  order_id: number | null
  /** Whether support can give it again (`POST /orders/{id}/gifts/{gift}/give`, the panels only): wallet credit, a code or a free service that is still waiting or could not be given, its order delivered — and, once a prorated refund closed that order, only one still waiting. Days, traffic, devices and a lucky box not drawn are part of the delivery and never given again. */
  retry: boolean
}

export interface GivenGiftRow {
  gift: OrderGift
  /** The order it came with. */
  order: {
    id: number
    type: OrderType
    status: OrderStatus
    /** Its whole price, in Toman. */
    amount: string
  }
  customer: UserRef
  /** When it was promised: as the order was made. */
  created_at: string | null
}

export interface GivenGiftsResponse {
  gifts: GivenGiftRow[]
  meta: PageMeta
}

export interface BotSettingsData {
  /** «نمایش سفارشی»: what a number counts before zeros are dropped — Toman, or Rial (ten to the Toman). Toman by default. */
  price_custom_currency: 'toman' | 'rial'
  /** «نمایش سفارشی»: trailing zeros dropped, 0 to 6 (3: 880000 Toman shows «۸۸۰»). 3 by default. */
  price_custom_zeros: number
  /** «نمایش سفارشی»: the words after the number, at most 16 characters; blank for the number alone. «هزار تومان» by default. */
  price_custom_unit: string
  /** Which display customers see in the bot's messages: «اصلی» (main) or «سفارشی» (custom). main by default. */
  price_bot_messages: 'main' | 'custom'
  /** Which display the bot's buttons show prices in. main by default. */
  price_bot_buttons: 'main' | 'custom'
  /** Which display the mini app and websites show prices in — the Store API's `price_display` and its messages to customers, under either key. main by default. */
  price_web: 'main' | 'custom'
  /** «نمایش اصلی»: Toman or Rial. Toman by default. */
  price_main_currency: 'toman' | 'rial'
  /** «نمایش اصلی»: trailing zeros dropped, 0 to 6. 0 by default. */
  price_main_zeros: number
  /** «نمایش اصلی»: the words after the number, at most 16 characters; blank for the number alone. «تومان» by default. */
  price_main_unit: string
  /** «بازگشت وجه»: what of a service support deletes is left to give back to its customer's wallet, of what was paid for its current period — the less of the traffic and the time left (`both`, the default), or one of them alone (`GET /subscriptions/{id}/refund-quote`). */
  refund_basis: RefundBasis
  /** «کسر کارمزد (٪)»: the percent taken off what a delete would give back, 0 to 100; 0 by default. */
  refund_fee_percent: number
  /** «کدهای تخفیف»: how many minutes an order made with a discount code, or promised a gift that only so many orders in all may have («هدیه همراه خرید»; a cap for each customer alone holds nothing), may stay unpaid. After that, if untouched, no receipt is with support and no money is in at its online gateway unsettled (a part paid, a receipt in the gateway's review, confirmations awaited), it is cancelled and the code's (or the gift's) use is freed. 0: as long as any unpaid order (two days by default). */
  hold_minutes: number
  /** «همکارها فقط با قیمت همکاری»: whoever pays agent prices (an agent, or in a «همکار» group) goes without the customers' perks, whatever they buy — no sale, loyalty tier, discount code, first-purchase price, cashback, lucky wheel or nightly draw; a plan's agent price where it has one, the regular price elsewhere (a plan without one, extras, a built service); their own discount stays. */
  agents_without_perks: boolean
  enabled: boolean
  phone_required: boolean
  /** While `phone_required`: `everywhere` asks a customer's number before the bot serves them anything at all; `moments` only at the moments switched on (`phone_on_*`). */
  phone_scope: 'everywhere' | 'moments'
  /** With `phone_scope` `moments`: asked before a service is bought. */
  phone_on_purchase: boolean
  /** With `phone_scope` `moments`: asked before a service is renewed or given extra traffic, time or devices. */
  phone_on_renewal: boolean
  /** With `phone_scope` `moments`: asked before a free test is taken. */
  phone_on_test: boolean
  /** With `phone_scope` `moments`: asked before a card-to-card payment, whatever it pays for. */
  phone_on_card: boolean
  /** While `phone_required`: only Iranian numbers (+98) count. Another country's is refused when shared (the bot text «فقط شماره ایران»), and a customer whose number on file is one is asked again; excuse one from the number to let them through. */
  phone_iran_only: boolean
  join_required: boolean
  /** The Telegram id or link the bot's «پشتیبانی» screen shows; may be empty. */
  support_contact: string
  /** Whether a message support writes to a customer («ارسال پیام») comes under the bot text «پیام پشتیبانی به مشتری» (📩 پیام از طرف پشتیبانی); off, the words alone. */
  support_header: boolean
  /** The smallest top-up, in Toman. */
  topup_min: number
  /** The amounts offered as buttons, ascending. */
  topup_presets: number[]
  /** How many buttons of amounts drawn at random the top-up screen offers beside the presets, 0 to 8; 0: none. */
  topup_random_count: number
  /** The least a random-amount button offers, in Toman; never below `topup_min`. */
  topup_random_min: number
  /** The most a random-amount button offers, in Toman; never below `topup_random_min`. */
  topup_random_max: number
  /** What a random amount is rounded to, in Toman (1000: whole thousands). */
  topup_random_round: number
  /** The most added at random to a card-to-card top-up (1 to this many Toman), so every transfer is a different sum and its receipt is told apart; 0 to 9999, 0: nothing added. */
  topup_unique_max: number
  /** «انتقال موجودی»: customers may send money from their wallet to another customer of the shop by their Telegram id. Off by default. */
  wallet_transfer_enabled: boolean
  /** The least one wallet transfer moves, in Toman. */
  wallet_transfer_min: number
  /** The most one wallet transfer moves, in Toman; never below `wallet_transfer_min`. */
  wallet_transfer_max: number
  /** The most a customer sends in a day, in Toman; 0: no daily cap. */
  wallet_transfer_daily: number
  /** The bot's message with the card number is sent protected: it cannot be forwarded or saved. On by default. */
  card_protect: boolean
  /** A card-to-card payment sends the customer to support's private chat (`support_contact`) instead of showing a card: no card is picked for it (its `summary` on the payments screen says so), none of the cards' switches or daily caps holds a method back, and no receipt is awaited in the bot. Only while `support_contact` is set: emptied since, the cards are shown again. Off by default. */
  card_to_support: boolean
  /** A customer waits for their receipt's review before sending another. On by default. */
  receipt_single: boolean
  /** Whether a delivered service comes with a QR code of its link. */
  qr_enabled: boolean
  /** «تمدید سرویس»: whether a period's unused traffic is added to the renewed period (otherwise it expires when the period ends) — by the renewal method `extend` («افزایش روز و حجم»). */
  carry_traffic: boolean
  /** «تمدید سرویس»: a customer may renew a running service only within this many days of the end of its period in use (or with at most `renew_window_percent` of its traffic left, or once it ended); 0 — no such rule, and with `renew_window_percent` 0 too, any time. A service with no deadline yet (waiting for its first connection) or none at all is let in by its traffic alone. Automatic renewal goes by its own days. */
  renew_window_days: number
  /** A customer may renew a running service once at most this percent of its period in use's traffic is left (beside `renew_window_days`); 0 — however much is left. A service with unlimited traffic has no share of it to fall to: while `renew_window_days` is 0, it counts the share of its term left instead — let in once at most this percent of its term is left before its end date. */
  renew_window_percent: number
  /** Renewal method «افزایش روز و حجم» offered: the term on top of what is left, the traffic as `carry_traffic` says. */
  renew_extend: boolean
  /** Renewal method «ریست حجم + افزایش روز» offered: the term on top of what is left, the traffic counted afresh (what was left is lost). */
  renew_reset_traffic: boolean
  /** Renewal method «ریست زمان + انتقال حجم» offered: the term starts afresh (what was left of it is lost), the traffic left carries over. With more than one method on, the customer picks; with none on, `extend` is what renews. */
  renew_reset_time: boolean
  /** The method automatic renewal uses (the first one offered while this one is not). By `reset_time` it waits for the last half hour before the end, so the days left are not lost; a wallet short of it is still told `auto_renew_days` ahead. */
  renew_default_method: RenewalMethod
  /** «تغییر پلن در تمدید»: whether a customer may renew a service with a plan onto another plan on sale on its server that is sold on the same inbounds (its client stays where it is), at that plan's price; the service is on that plan from then on. On by default. */
  renewal_plan_change: boolean
  /** «تمدید خودکار»: how many days before its end a service is renewed from the wallet. */
  auto_renew_days: number
  /** Whether a new service starts with auto-renewal on. */
  auto_renew_default: boolean
  /** «حجم، زمان و کاربر اضافه»: whether customers can buy extra traffic, time and devices («کاربر اضافه») for their services, at these prices or a plan's own (`PlanRow.extras`). When off, none is sold. */
  extras_enabled: boolean
  /** The shop's price per GB of extra traffic, in `extras_currency`; null when only the preset amounts with their own prices are sold (no custom amount). */
  extra_traffic_price: string | null
  /** The GB amounts offered as buttons, smallest first. */
  extra_traffic_options: ExtraOption[]
  /** The smallest custom GB amount (needs a price per GB). */
  extra_traffic_min: number
  /** The largest custom GB amount. */
  extra_traffic_max: number
  /** The shop's price per day of extra time, in `extras_currency`; null when only the preset periods with their own prices are sold (no custom amount). */
  extra_time_price: string | null
  /** The day counts offered as buttons, fewest first. */
  extra_time_options: ExtraOption[]
  /** The fewest custom days (needs a price per day). */
  extra_time_min: number
  /** The most custom days. */
  extra_time_max: number
  /** The shop's price per extra device (the service's IP limit) for 30 days, in `extras_currency`, charged for the days left of a service's period in use, which they last; null when only the preset counts with their own prices are sold (no custom count). */
  extra_devices_price: string | null
  /** The device counts offered as buttons, fewest first. */
  extra_devices_options: ExtraOption[]
  /** The fewest custom devices (needs a price per device). */
  extra_devices_min: number
  /** The most custom devices. */
  extra_devices_max: number
  /** «یادآوری»: remind the customer `expiry_reminder_days` days before a service ends. */
  expiry_reminder: boolean
  expiry_reminder_days: number
  /** Remind the customer once `traffic_reminder_percent` of a service's quota is used. */
  traffic_reminder: boolean
  traffic_reminder_percent: number
  /** «سرویس‌های منقضی‌شده»: an ended service — its time or traffic ran out, or its panel no longer has it — is removed from its panel and the shop by itself, `expired_cleanup_hours` after it ended (checked every 15 minutes by default, «زمان‌بندی کارها»), without a word to the customer; its orders stay. A service renewed meanwhile, switched off by support, or with an order still open (a renewal waiting for its receipt) is kept. Free test accounts go by their own rule (`test_cleanup`). Off by default. */
  expired_cleanup: boolean
  /** How many hours an ended service is kept before it is removed; 0 at once. */
  expired_cleanup_hours: number
  /** «اکانت تست رایگان»: customers can take a free test account with the bot's «اکانت تست» button, on a server that gives tests. What a test gets is each server's (`PUT /api/admin/servers/{id}/test-account`); in an agent's shop its traffic comes from the agent's bot. */
  test_enabled: boolean
  /** How many tests a customer may take: for good, or within `test_period_days`. Bot admins have no quota. */
  test_per_user: number
  /** The window `test_per_user` counts over, in days; 0 for good. */
  test_period_days: number
  /** The most tests the shop gives in one day of its time zone; 0 for no cap. */
  test_daily_limit: number
  /** Only customers who never bought a service with a price, nor paid for a GB or more of usage, can take one. */
  test_newcomers_only: boolean
  /** Tests that ended are removed from their panels by themselves (checked every 15 minutes by default, «زمان‌بندی کارها»). A removed test still counts in the quota. */
  test_cleanup: boolean
  /** How many hours an ended test is kept before it is removed; 0 at once. */
  test_cleanup_hours: number
  /** While `test_cleanup` is on, after how many days a test that never connected is removed (its hours wait for the first connection); 0 never. */
  test_unused_days: number
  /** «افزودن سرویس با لینک», main shop only, always present there (an agent's shop has no such switch, nor the `service_claims` group): customers can add a client made by hand on a panel to their «سرویس‌های من» by sending the bot (or the website) its subscription link or one of its configs. The first to send it gets it, and each claim is reported in the report group's «خریدها» topic; a wrong one is fixed by deleting the service from the shop only (`leave_panel`), so the right customer can send it again. A claimed service (`SubscriptionRow.claimed_at`) has no plan until its first renewal, when the customer picks one sold on its server. Off by default. */
  claim_enabled?: boolean
  /** «انتقال سرویس»: customers may hand one of their services to another customer of the shop by their Telegram id (support transfers from the panels whatever this says). Off by default. */
  transfer_enabled: boolean
  /** «نام کاربری سرویس»: the pattern a sold service's client is named by on its panel, of the variables `BotSettingsResponse.name_variables` lists and the characters a panel takes (letters, digits, `_ - . @`); `{username}_{seq}` by default. */
  name_pattern: string
  /** The pattern a free test's client is named by; `test_{username}_{seq}` by default. */
  test_name_pattern: string
  /** A buyer may take a random name for their new service instead of the pattern. */
  name_random: boolean
  /** A buyer may type the name of their new service (letters, digits, `_` and `-`, 3 to 32) instead of the pattern. */
  name_custom: boolean
  /** «سرویس دلخواه», main shop only, always present there: customers build a service of the traffic and days they choose, each priced by its tiers, on `custom_servers`. Off by default. */
  custom_enabled?: boolean
  /** The price of a GB by tiers, the smallest `from` first: a built service's GB are priced whole at the tier they fall into. */
  custom_traffic_tiers?: PriceTier[]
  /** The least GB a customer may build. */
  custom_traffic_min?: number
  /** The most GB a customer may build. */
  custom_traffic_max?: number
  /** GB amounts offered as buttons, smallest first. */
  custom_traffic_options?: number[]
  /** The price of a day by tiers, the smallest `from` first. */
  custom_days_tiers?: PriceTier[]
  /** The least days a customer may build. */
  custom_days_min?: number
  /** The most days a customer may build. */
  custom_days_max?: number
  /** Day counts offered as buttons, smallest first. */
  custom_days_options?: number[]
  /** Devices at once on a built service; 0 — unlimited. */
  custom_devices?: number
  /** The servers a customer may build on, by id. */
  custom_servers?: number[]
  /** «زیرمجموعه‌گیری»: the referral program. Referral links bring new customers, and their payments earn the referrer `referral_rate` percent. */
  referral_enabled: boolean
  referral_rate: number
  /** The percent a referred customer's renewal earns instead (0: renewals earn nothing). */
  referral_renewal_rate: number
  /** Only the first payment of each referred customer earns a commission. */
  referral_first_only: boolean
  /** «هدیه شروع»: Toman added to the referrer's wallet for each new customer their link brings (0: none). */
  referral_start_referrer: string
  /** Toman added to the new customer's own wallet (0: none). */
  referral_start_invitee: string
  referral_start_when: ReferralStartTrigger
  /** «جایزه دعوت»: each time this many more of a referrer's referrals have bought, the referrer gets a free service of `referral_reward_plan_id` (0: never). */
  referral_reward_every: number
  /** The reward's plan (`PlanRow.id`); null for none. Required while the reward is on. */
  referral_reward_plan_id: number | null
  /** «هشدار زیرمجموعه‌گیری فیک»: raise an alert when this many customers join through one link within `referral_alert_minutes` (0: never). */
  referral_alert_burst: number
  /** The window for `referral_alert_burst`, in minutes. Each kind of alert is raised at most once per window. */
  referral_alert_minutes: number
  /** Raise an alert when a referrer has this many referrals and none of them bought, and again at each further multiple (0: never). While an alert stands, the referrer earns no start gift and no plan reward. */
  referral_alert_idle: number
  /** «گروه گزارش‌ها»: the `report_…` switches choose which report group topics get reports. All are on until switched off. */
  report_purchases: boolean
  report_renewals: boolean
  /** Every free test taken — on the bot, the website or the mini app. */
  report_tests: boolean
  /** Every service support deletes or a refund takes back, and the ended services the clean-up removes (one report a run); a free test the clean-up removes is not reported. */
  report_deletions: boolean
  report_wallet: boolean
  report_receipts: boolean
  report_users: boolean
  report_errors: boolean
  /** Main shop only: agency requests and traffic purchases are reported to the main shop's group, so an agent's bot has no such switch. */
  report_agency?: boolean
  /** Support tickets and their messages (in every shop). */
  report_tickets: boolean
  /** Reviews written on the website (in every shop). */
  report_reviews: boolean
  /** The shop's backup file, sent once a day by default (the owner's «زمان‌بندی کارها»): the main shop's group gets the whole installation's, an agent's group its own shop's. */
  report_backups: boolean
  /** «گزارش روزانه»: once a day, the shop's day before in figures — its income (money that came in, as the dashboard counts it) by payment method and against the day before, its sales by kind of order (wallet-paid ones too; a service given free — a prize, a referral's gift, support's free order — is no sale), the plans and servers sold most, new customers, buyers and free tests, the services running and what waits on support; in the main shop's group, what each agent's bot sold, in an agent's its traffic left. A day with no sale says so, its income still shown. */
  report_daily: boolean
  /** "HH:MM" on the shop's clock from which the daily report of the day before is sent; 00:00, just after midnight, by default. The `daily_report` task looks every 10 minutes by default: the report goes at its first look from this time that day, or later that day after a stop; a time whose next look falls after midnight is still sent then, within an hour of it (or the task's interval, when longer) plus 5 minutes — an hour the clock repeats that night not counted —, and not later. */
  daily_report_time: string
  /** «کد هدیه»: customers can redeem gift codes, with the bot's «🎁 کد هدیه» button or on the website. Codes can be created either way. */
  gift_codes_enabled: boolean
  /** «گردونه شانس»: customers can spin the lucky wheel with the bot's «🎡 گردونه شانس» button. */
  wheel_enabled: boolean
  /** Hours a customer waits between two spins that gave a prize. */
  wheel_cooldown_hours: number
  /** Only customers who have bought a service can spin (bot admins always can). */
  wheel_buyers_only: boolean
  /** The cost of a spin from the wallet, in whole Toman; 0 for free. */
  wheel_cost: number
  /** «کش‌بک»: whether delivered orders earn cashback, from the cashback rules (`GET /cashback/rules`) and the customer's loyalty tier. When off, none is earned. */
  cashback_enabled: boolean
  /** «قرعه‌کشی شبانه»: whether a draw among buyers runs every night. */
  lottery_enabled: boolean
  /** "HH:MM" on the shop's clock from which the night's draw runs; 22:00 by default. The `nightly_draw` task looks every 10 minutes by default: the draw is made at its first look from this time that day, or later that day after a stop; a time whose next look falls after midnight is still drawn then, for its own day, within an hour of it (or the task's interval, when longer) plus 5 minutes — an hour the clock repeats that night not counted —, and not later; never for a day before one already drawn. */
  lottery_time: string
  /** Winners per draw, 1 to 20. */
  lottery_winners: number
  lottery_prize: LotteryPrizeKind
  /** The prize in Toman, for a wallet prize. */
  lottery_wallet: string
  /** The prize in GB, for a traffic prize. */
  lottery_traffic_gb: number
  /** The prize in days, for a days prize. */
  lottery_days: number
  /** For a plan prize: the plan whose service it gives; null while none is chosen. */
  lottery_plan_id: number | null
  /** One entry per paid order, or one per buyer. */
  lottery_entries: 'order' | 'buyer'
  /** Leave agents out of the draw (bot admins and banned customers are always left out). */
  lottery_exclude_agents: boolean
  /** «پرداخت به ازای مصرف»: whether the shop sells its `usage` plans. Off (the default): none is offered, and the services sold go on being charged. On, none is offered either while the shop's wallet is switched off as a payment method (`enabled` of its `wallet` row, `GET /payment-methods`): it is what pays for them. */
  payg_enabled: boolean
  /** Toman: a usage service is switched off on its panel while what the customer's wallet can pay (an agent's credit counted) is at or below this, on again once it is above it again (by a least charge). 0 by default. */
  payg_stop_balance: string
  /** Toman: the least a wallet line of usage charges — what a service owes waits until it comes to this much, its last line is a day old, or the balance would reach `payg_stop_balance`. 1,000 by default. */
  payg_least_charge: string
  /** The low-balance reminder: told once the balance pays for fewer GB than this at the service's price per GB (again after a top-up); 0 for none. 1 by default. */
  payg_warn_gb: number
  /** A usage service switched off for the balance this many days is deleted from its panel; 0 (the default) keeps it. */
  payg_delete_after_days: number
  /** «ارز قیمت» of the shop's extras list (`extra_…` prices and their options): IRT for Toman. Sold in Toman at its pricing rate, each unit (or a built service's total) to the whole Toman, rounded up — not the shop's rounding step, which is for plans; paused while its rate is not usable. */
  extras_currency: CurrencyCode
  /** «ارز قیمت» of «سرویس دلخواه»'s tiers — main shop only, always present there, absent in an agent's shop (as the other `custom_…` fields): IRT for Toman. Sold in Toman at its pricing rate, each unit (or a built service's total) to the whole Toman, rounded up — not the shop's rounding step, which is for plans; paused while its rate is not usable. */
  custom_currency?: CurrencyCode
}

/** The background picture QR cards are drawn on. */
export interface QrBackgroundInfo {
  /** False for the default picture. */
  custom: boolean
  mime: string
  width: number
  height: number
  size: number
  /** The file's modification time (unix seconds), used to bust the preview's cache. */
  updated_at: number
  /** The largest upload accepted. */
  max_bytes: number
}

export type BotSettingsGroup =
  | 'general'
  | 'channels'
  | 'wallet'
  | 'refunds'
  | 'wallet_transfers'
  | 'payments'
  | 'renewal'
  | 'auto_renew'
  | 'extras'
  | 'reminders'
  | 'expired_services'
  | 'test_accounts'
  | 'service_claims'
  | 'service_transfers'
  | 'client_names'
  | 'custom_services'
  | 'payg'
  | 'referral'
  | 'reports'
  | 'qr'
  | 'gift_codes'
  | 'wheel'
  | 'cashback'
  | 'lottery'
  | 'discounts'
  | 'agent_perks'
  | 'prices'

export interface BotSettingsResponse {
  settings: BotSettingsData
  qr_background: QrBackgroundInfo
  /** «نام کاربری سرویس»: what each pattern is kept as when it is left blank. */
  name_defaults: {
    name_pattern: string
    test_name_pattern: string
  }
  /** «نام کاربری سرویس»: the variables `name_pattern` and `test_name_pattern` may hold, in the order a hint lists them. A pattern must hold `n` or `random`, or `seq` beside `username`, `tg_id` or `user_id`, so no two services are named alike. */
  name_variables: {
    /** Written in braces in a pattern: `{username}`. */
    name: string
    /** What it stands for, in Persian. */
    description: string
    /** Its value for a sample customer (@amir's third service, the shop's 128th; `date` today on the shop's clock), for the name a pattern would give as it is typed. */
    example: string
  }[]
}

export interface BotSettingsSaved {
  settings: BotSettingsData
}

export interface QrBackgroundResponse {
  qr_background: QrBackgroundInfo
}

/** A settings search entry's id: `page:/plans`, `section:/bot-settings/wallet`, `setting:/bot-settings/wallet#wallet_topup_min`. */
export type PanelFavoriteId = string

export interface PanelPreferences {
  /** In the user's order; no id twice. */
  favorites: PanelFavoriteId[]
}

export interface PanelPreferencesResponse {
  preferences: PanelPreferences
}

export interface PanelFavoritesRequest {
  /** The whole list, in the user's order; an id twice is kept once. */
  favorites: PanelFavoriteId[]
}

/** The shop a backup is of. */
export interface BackupShop {
  id: number
  username: string | null
  title: string | null
}

/** A state kept from before a restore (the last 3 of this scope), to save. */
export interface BackupKept {
  name: string
  made_at: string
  /** Bytes. */
  size: number
}

/** «پشتیبان‌گیری» as this panel works it. */
export interface BackupsStatus {
  /** `installation`: every shop, the servers, the agents' terms — the owner's, in the main shop. `shop`: this shop's own rows alone, nothing of the owner's or of another shop. */
  scope: 'installation' | 'shop'
  /** Null for the whole installation. */
  shop: BackupShop | null
  /** The backup sent to the shop's report group's «پشتیبان‌گیری» topic. */
  auto: {
    /** The topic's switch (`report_backups`). */
    enabled: boolean
    /** Whether a report group is connected. */
    group: boolean
    /** How often it goes: the owner's «زمان‌بندی کارها» (`send_backups_minutes`), a day by default. */
    every_minutes: number
    /** When it last tried; null when it never did. */
    last_sent_at: string | null
    /** What kept that one from going: Telegram's words, or that the file could not be made (a full disk); null when it went. */
    last_problem: string | null
  }
  /** Newest first — without those kept before 0.11.0 to an admin working a bot's management with its owner's or agent's seat. */
  kept: BackupKept[]
  /** The largest file this host takes in one upload (PHP's smaller limit); 0 when it does not say. */
  upload_max_bytes: number
}

export interface BackupsResponse {
  backups: BackupsStatus
}

export interface BackupsAutoRequest {
  enabled: boolean
}

/** A backup file to restore, as a browser form uploads it. */
export interface BackupInspectRequest {
  file: Blob
}

/** A backup file checked and described, waiting under `token` to be restored. */
export interface BackupInspection {
  /** What BackupRestoreRequest names. */
  token: string
  scope: 'installation' | 'shop'
  shop: BackupShop | null
  /** When it was made (ISO 8601). */
  made_at: string
  /** The AmoBot version that made it: this one or an older one (a restore of an older one then goes through the upgrades since). */
  app_version: string
  tables: {
    table: string
    rows: number
  }[]
  /** Every table's rows together. */
  rows: number
  /** What a restore leaves out or changes for what is gone since — a plan's entry on a server that is gone —, and what it removes: a shop's «پرداخت به ازای مصرف» services sold since the backup, how many and a few of their names, their clients removed from the panel for good. A sentence each. */
  warnings: string[]
  expires_at: string
}

export interface BackupInspectionResponse {
  inspection: BackupInspection
}

export interface BackupRestoreRequest {
  token: string
  /** The admin's yes: what changed since the backup is lost. */
  confirm: true
}

export interface BackupRestoreResponse {
  restore: {
    /** The rows put back, by table. */
    rows: Record<string, number>
    /** The state just before, kept: its BackupKept `name`. */
    kept: string
    /** The file's rows not put back, by table: each depended on a row that is not there. Only when there are some. */
    left_out?: Record<string, number>
    /** The rows put back with a reference emptied, by table: it named a row that is not there. Only when there are some. */
    unlinked?: Record<string, number>
  }
}

/** A custom QR card background, as a browser form uploads it: a PNG, JPEG or WebP (checked by its content), up to `QrBackgroundInfo.max_bytes`. */
export interface QrBackgroundRequest {
  file: Blob
}

/** One group of the bot's settings, saved whole (`PUT /bot/settings/{group}`), with the fields named as in BotSettingsData. Every switch and number must be sent (a missing one is refused); a text or list left out counts as blank. */
export type BotSettingsRequest =
  | BotGeneralSettingsRequest
  | BotChannelsSettingsRequest
  | BotWalletSettingsRequest
  | BotRefundsSettingsRequest
  | BotWalletTransfersSettingsRequest
  | BotPaymentsSettingsRequest
  | BotRenewalSettingsRequest
  | BotAutoRenewSettingsRequest
  | BotExtrasSettingsRequest
  | BotRemindersSettingsRequest
  | BotExpiredServicesSettingsRequest
  | BotTestAccountsSettingsRequest
  | BotServiceClaimsSettingsRequest
  | BotServiceTransfersSettingsRequest
  | BotClientNamesSettingsRequest
  | BotCustomServicesSettingsRequest
  | BotReferralSettingsRequest
  | BotReportsSettingsRequest
  | BotQrSettingsRequest
  | BotGiftCodesSettingsRequest
  | BotWheelSettingsRequest
  | BotCashbackSettingsRequest
  | BotPaygSettingsRequest
  | BotLotterySettingsRequest
  | BotDiscountsSettingsRequest
  | BotAgentPerksSettingsRequest
  | BotPricesSettingsRequest

export interface BotDiscountsSettingsRequest {
  opened?: OpenedSettings
  /** 0 to 1440 minutes. */
  hold_minutes: WholeNumberInput
}

/** «نمایش قیمت» (`BotSettingsData.price_*`): the two displays and where each shows. */
export interface BotPricesSettingsRequest {
  opened?: OpenedSettings
  price_custom_currency: 'toman' | 'rial'
  /** 0 to 6. */
  price_custom_zeros: WholeNumberInput
  /** At most 16 characters; blank for the number alone. */
  price_custom_unit: string
  price_bot_messages: 'main' | 'custom'
  price_bot_buttons: 'main' | 'custom'
  price_web: 'main' | 'custom'
  price_main_currency: 'toman' | 'rial'
  /** 0 to 6. */
  price_main_zeros: WholeNumberInput
  /** At most 16 characters; blank for the number alone. */
  price_main_unit: string
}

export interface BotAgentPerksSettingsRequest {
  opened?: OpenedSettings
  agents_without_perks: boolean
}

export interface BotCashbackSettingsRequest {
  opened?: OpenedSettings
  cashback_enabled: boolean
}

/** «پرداخت به ازای مصرف». */
export interface BotPaygSettingsRequest {
  opened?: OpenedSettings
  payg_enabled: boolean
  /** Whole Toman, 0 to 100,000,000. */
  payg_stop_balance: AmountInput
  /** Whole Toman, 1 to 100,000,000. */
  payg_least_charge: AmountInput
  /** 0 to 1000 GB; 0 for no reminder. */
  payg_warn_gb: WholeNumberInput
  /** 0 to 365 days; 0 keeps them. */
  payg_delete_after_days: WholeNumberInput
}

/** «قرعه‌کشی شبانه»: only the amount field of the chosen prize kind is read; the other prize fields keep their values. */
export interface BotLotterySettingsRequest {
  opened?: OpenedSettings
  lottery_enabled: boolean
  /** "HH:MM" from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "9:5" is 09:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused). */
  lottery_time: string
  /** 1 to 20. */
  lottery_winners: WholeNumberInput
  lottery_prize: LotteryPrizeKind
  /** Whole Toman, 1,000 to 100,000,000. Read for a wallet prize. */
  lottery_wallet?: AmountInput
  /** 1 to 10000 GB. Read for a traffic prize. */
  lottery_traffic_gb?: WholeNumberInput
  /** 1 to 365 days. Read for a days prize. */
  lottery_days?: WholeNumberInput
  /** A plan id. Read for a plan prize. */
  lottery_plan_id?: WholeNumberInput | null
  lottery_entries: 'order' | 'buyer'
  lottery_exclude_agents: boolean
}

export interface BotGiftCodesSettingsRequest {
  opened?: OpenedSettings
  gift_codes_enabled: boolean
}

export interface BotWheelSettingsRequest {
  opened?: OpenedSettings
  wheel_enabled: boolean
  /** 1 to 720. */
  wheel_cooldown_hours: WholeNumberInput
  wheel_buyers_only: boolean
  /** Whole Toman, 0 to 10,000,000. Thousands separators are accepted only between groups of three digits ("10,000"). */
  wheel_cost: WholeNumberInput
}

/** «اکانت تست رایگان»: the switch, the quota and the clean-up. Every refusal is returned at once, under its field. */
export interface BotTestAccountsSettingsRequest {
  opened?: OpenedSettings
  test_enabled: boolean
  /** 1 to 100. */
  test_per_user: WholeNumberInput
  /** 0 to 365; 0 for good. */
  test_period_days: WholeNumberInput
  /** 0 to 100,000; 0 for no cap. */
  test_daily_limit: WholeNumberInput
  test_newcomers_only: boolean
  test_cleanup: boolean
  /** 0 to 720. */
  test_cleanup_hours: WholeNumberInput
  /** 0 to 365; 0 never. */
  test_unused_days: WholeNumberInput
}

/** «افزودن سرویس با لینک»: the switch (`BotSettingsData.claim_enabled`); a 404 in an agent's shop, which has no such group. */
export interface BotServiceClaimsSettingsRequest {
  opened?: OpenedSettings
  claim_enabled: boolean
}

/** «انتقال سرویس»: the customers' switch (`BotSettingsData.transfer_enabled`). */
export interface BotServiceTransfersSettingsRequest {
  opened?: OpenedSettings
  transfer_enabled: boolean
}

/** «نام کاربری سرویس»: the patterns and the buyers' choices. A pattern left blank is its default; one with an unknown variable, another character, or neither `{n}` nor `{random}` nor `{seq}` beside `{username}`, `{tg_id}` or `{user_id}` (`{seq}` alone names every customer's first service alike) is refused under its field. */
export interface BotClientNamesSettingsRequest {
  opened?: OpenedSettings
  /** At most 48 characters. */
  name_pattern?: string
  /** At most 48 characters. */
  test_name_pattern?: string
  name_random: boolean
  name_custom: boolean
}

/** «سرویس دلخواه»: the switch, the tiers, the bounds, the buttons, the devices and the servers; a 404 in an agent's shop, which has no such group. Every refusal is returned at once, under its field. */
export interface BotCustomServicesSettingsRequest {
  opened?: OpenedSettings
  custom_enabled: boolean
  /** `from` 1 to 10000 GB, each once, at most 10; left out for none. */
  custom_traffic_tiers?: PriceTierInput[]
  /** 1 to 10000 GB. */
  custom_traffic_min: WholeNumberInput
  /** `custom_traffic_min` to 10000 GB. */
  custom_traffic_max: WholeNumberInput
  /** 1 to 10000 GB, at most 8. */
  custom_traffic_options?: NumbersInput
  /** `from` 1 to 365 days, each once, at most 10; left out for none. */
  custom_days_tiers?: PriceTierInput[]
  /** 1 to 365 days. */
  custom_days_min: WholeNumberInput
  /** `custom_days_min` to 365 days. */
  custom_days_max: WholeNumberInput
  /** 1 to 365 days, at most 8. */
  custom_days_options?: NumbersInput
  /** 0 to 100; 0 — unlimited. */
  custom_devices: WholeNumberInput
  /** Server ids, at most 50. */
  custom_servers?: NumbersInput
  /** The currency the tiers' prices are written in. Left out: unchanged (IRT at first). One whose rate is not usable now is refused, a 422 on `custom_currency`. */
  custom_currency?: CurrencyCode
}

/** A tier of a price: from `from` units on, `price` a unit, in the builder's `custom_currency`. */
export interface PriceTier {
  from: number
  price: string
}

export interface PriceTierInput {
  from?: WholeNumberInput
  price?: CurrencyAmountInput
}

/** How a renewal adds its package: `extend` «افزایش روز و حجم» (the term on top of what is left; the traffic as the shop carries unused traffic or not), `reset_traffic` «ریست حجم + افزایش روز» (the term on top; the traffic counted afresh), `reset_time` «ریست زمان + انتقال حجم» (the term afresh; the traffic left carried over). */
export type RenewalMethod = 'extend' | 'reset_traffic' | 'reset_time'

/** How a buyer has their new service named: `sequential` by the shop's pattern, `random`, or `custom` (the name they type) — the latter two while the shop offers them. */
export type ClientNameMode = 'sequential' | 'random' | 'custom'

/** A moment the shop may ask a customer's number at instead of before everything: `purchase` (a service bought or built), `renewal` (a service renewed, or given extra traffic, time or devices), `test` (a free test taken), `card` (a card-to-card payment, whatever it pays for). */
export type PhoneMoment = 'purchase' | 'renewal' | 'test' | 'card'

export interface BotGeneralSettingsRequest {
  opened?: OpenedSettings
  enabled: boolean
  phone_required: boolean
  phone_scope: 'everywhere' | 'moments'
  phone_on_purchase: boolean
  phone_on_renewal: boolean
  phone_on_test: boolean
  phone_on_card: boolean
  phone_iran_only: boolean
  /** At most 190 characters. */
  support_contact?: string
  support_header: boolean
}

export interface BotChannelsSettingsRequest {
  opened?: OpenedSettings
  join_required: boolean
}

export interface BotWalletSettingsRequest {
  opened?: OpenedSettings
  /** Toman. Thousands separators are accepted only between groups of three digits ("10,000"). */
  topup_min: WholeNumberInput
  /** Toman, none below `topup_min`, at most 8. */
  topup_presets?: NumbersInput
  /** 0 to 8. */
  topup_random_count: WholeNumberInput
  /** Toman, not below `topup_min`. */
  topup_random_min: WholeNumberInput
  /** Toman, not below `topup_random_min`. */
  topup_random_max: WholeNumberInput
  /** Toman, 1 to 1,000,000. */
  topup_random_round: WholeNumberInput
  /** Toman, 0 to 9999. */
  topup_unique_max: WholeNumberInput
}

/** «بازگشت وجه» (`BotSettingsData.refund_*`). */
export interface BotRefundsSettingsRequest {
  opened?: OpenedSettings
  refund_basis: RefundBasis
  /** Percent, 0 to 100. */
  refund_fee_percent: WholeNumberInput
}

/** «انتقال موجودی» (`BotSettingsData.wallet_transfer_*`). */
export interface BotWalletTransfersSettingsRequest {
  opened?: OpenedSettings
  wallet_transfer_enabled: boolean
  /** Toman, 1,000 to 500,000,000. */
  wallet_transfer_min: WholeNumberInput
  /** Toman, not below `wallet_transfer_min`. */
  wallet_transfer_max: WholeNumberInput
  /** Toman; 0: no daily cap. */
  wallet_transfer_daily: WholeNumberInput
}

/** How card-to-card payments are taken (`BotSettingsData.card_protect`, `card_to_support`, `receipt_single`). */
export interface BotPaymentsSettingsRequest {
  opened?: OpenedSettings
  card_protect: boolean
  card_to_support: boolean
  receipt_single: boolean
}

export interface BotRenewalSettingsRequest {
  opened?: OpenedSettings
  carry_traffic: boolean
  /** 0 to 365; 0 — any time. */
  renew_window_days: WholeNumberInput
  /** 0 to 100; 0 — off. */
  renew_window_percent: WholeNumberInput
  /** At least one method must be on: a save with none is a 422 on `renew_extend`. */
  renew_extend: boolean
  renew_reset_traffic: boolean
  renew_reset_time: boolean
  /** One of the methods on (a 422 otherwise). */
  renew_default_method: RenewalMethod
  /** Left out, the shop keeps what it has (on by default). */
  renewal_plan_change?: boolean
}

export interface BotAutoRenewSettingsRequest {
  opened?: OpenedSettings
  /** 1 to 30. */
  auto_renew_days: WholeNumberInput
  auto_renew_default: boolean
}

/** «حجم، زمان و کاربر اضافه»: the switch and the shop's price list (ExtraPricesRequest's fields, each prefixed `extra_`). */
export interface BotExtrasSettingsRequest {
  opened?: OpenedSettings
  extras_enabled: boolean
  /** Whole Toman per GB, above zero. Blank, null or left out for none: only the preset amounts with their own prices are sold. */
  extra_traffic_price?: CurrencyAmountInput | null
  /** GB amounts, 1 to 10000, each once, at most 8. Left out for none. */
  extra_traffic_options?: ExtraOptionInput[]
  /** 1 to 10000 GB. */
  extra_traffic_min: WholeNumberInput
  /** `extra_traffic_min` to 10000 GB. */
  extra_traffic_max: WholeNumberInput
  /** Whole Toman per day, above zero. Blank, null or left out for none: only the preset periods with their own prices are sold. */
  extra_time_price?: CurrencyAmountInput | null
  /** Day counts, 1 to 365, each once, at most 8. Left out for none. */
  extra_time_options?: ExtraOptionInput[]
  /** 1 to 365 days. */
  extra_time_min: WholeNumberInput
  /** `extra_time_min` to 365 days. */
  extra_time_max: WholeNumberInput
  /** Whole Toman per device for 30 days, above zero. Blank, null or left out for none: only the preset counts with their own prices are sold. */
  extra_devices_price?: CurrencyAmountInput | null
  /** Device counts, 1 to 20, each once, at most 8. Left out for none. */
  extra_devices_options?: ExtraOptionInput[]
  /** 1 to 20 devices. */
  extra_devices_min: WholeNumberInput
  /** `extra_devices_min` to 20 devices. */
  extra_devices_max: WholeNumberInput
  /** The currency the `extra_…` prices are written in. Left out: unchanged (IRT at first). One whose rate is not usable now is refused, a 422 on `extras_currency`. The prices are read in it (whole Toman, or at most its decimals). */
  extras_currency?: CurrencyCode
}

/** An amount of extra traffic (GB), time (days) or devices offered as a button, at its own price or at the price per GB, day or device (a device's prices are for 30 days, prorated when sold). */
export interface ExtraOption {
  quantity: number
  /** In the list's currency (a plan's `price_currency`, the shop's `extras_currency`); null to charge the price per GB, day or device times the quantity. */
  price: string | null
}

/** An amount offered as a button, as a form sends it. A row with both quantity and price blank is ignored. */
export interface ExtraOptionInput {
  /** GB, days or devices. */
  quantity: WholeNumberInput | null
  /** In the list's currency, above zero (whole Toman, or at most that currency's decimals). Blank or null to use the price per GB, day or device (which must then be set). */
  price: CurrencyAmountInput | null
}

/** A plan's own price list for extra traffic, time and devices (the shop's list is BotSettingsData's `extra_…` fields). For each kind: the unit price, the preset amounts, and the smallest and largest custom amount. A device's prices are for 30 days, charged for the days a service has left. */
export interface ExtraPrices {
  /** Per GB, in the plan's `price_currency`; null when only the preset amounts with their own prices are sold (no custom amount). */
  traffic_price: string | null
  /** Smallest first. */
  traffic_options: ExtraOption[]
  traffic_min: number
  traffic_max: number
  /** Per day, in the plan's `price_currency`; null when only the preset periods with their own prices are sold (no custom amount). */
  time_price: string | null
  /** Fewest days first. */
  time_options: ExtraOption[]
  time_min: number
  time_max: number
  /** Per device for 30 days, in the plan's `price_currency`; null when only the preset counts with their own prices are sold (no custom count). */
  devices_price: string | null
  /** Fewest devices first. */
  devices_options: ExtraOption[]
  devices_min: number
  devices_max: number
}

/** A plan's own price list for extras, as a form sends it. Refusals are reported under `extras.<field>`. */
export interface ExtraPricesRequest {
  /** Per GB in the plan's `price_currency`, above zero (whole Toman, or at most that currency's decimals). Blank, null or left out for none. */
  traffic_price?: CurrencyAmountInput | null
  /** GB amounts, 1 to 10000, each once, at most 8. Left out for none. */
  traffic_options?: ExtraOptionInput[]
  /** 1 to 10000 GB. */
  traffic_min: WholeNumberInput
  /** `traffic_min` to 10000 GB. */
  traffic_max: WholeNumberInput
  /** Per day in the plan's `price_currency`, above zero. Blank, null or left out for none. */
  time_price?: CurrencyAmountInput | null
  /** Day counts, 1 to 365, each once, at most 8. Left out for none. */
  time_options?: ExtraOptionInput[]
  /** 1 to 365 days. */
  time_min: WholeNumberInput
  /** `time_min` to 365 days. */
  time_max: WholeNumberInput
  /** Per device for 30 days in the plan's `price_currency`, above zero. Blank, null or left out for none. */
  devices_price?: CurrencyAmountInput | null
  /** Device counts, 1 to 20, each once, at most 8. Left out for none. */
  devices_options?: ExtraOptionInput[]
  /** 1 to 20 devices; left out, 1. */
  devices_min?: WholeNumberInput
  /** `devices_min` to 20 devices; left out, 5. */
  devices_max?: WholeNumberInput
}

export interface BotRemindersSettingsRequest {
  opened?: OpenedSettings
  expiry_reminder: boolean
  /** 1 to 30. */
  expiry_reminder_days: WholeNumberInput
  traffic_reminder: boolean
  /** 50 to 99. */
  traffic_reminder_percent: WholeNumberInput
}

/** «سرویس‌های منقضی‌شده»: the automatic removal of ended services, and how long after its end a service goes. */
export interface BotExpiredServicesSettingsRequest {
  opened?: OpenedSettings
  expired_cleanup: boolean
  /** 0 to 8760 (a year); 0 removes at once. */
  expired_cleanup_hours: WholeNumberInput
}

export interface BotReferralSettingsRequest {
  opened?: OpenedSettings
  referral_enabled: boolean
  /** Percent, 1 to 100. */
  referral_rate: WholeNumberInput
  /** Percent, 0 to 100: what a renewal earns instead of `referral_rate`. */
  referral_renewal_rate: WholeNumberInput
  referral_first_only: boolean
  /** Whole Toman, 0 to 10,000,000. */
  referral_start_referrer: AmountInput
  /** Whole Toman, 0 to 10,000,000. */
  referral_start_invitee: AmountInput
  referral_start_when: ReferralStartTrigger
  /** 0 to 1000; 0 for no reward. */
  referral_reward_every: WholeNumberInput
  /** A plan id; null, blank or 0 for none, which is refused while `referral_reward_every` is above 0. */
  referral_reward_plan_id: WholeNumberInput | null
  /** 0 to 10000; 0 turns this alert off. */
  referral_alert_burst: WholeNumberInput
  /** 1 to 10080 minutes (a week). */
  referral_alert_minutes: WholeNumberInput
  /** 0 to 100000; 0 turns this alert off. */
  referral_alert_idle: WholeNumberInput
}

/** When the referral start gift («هدیه شروع») is paid: when the new customer `join`s through the link, or when their first `purchase` is paid (by any method, but never a free service). */
export type ReferralStartTrigger = 'join' | 'purchase'

export interface BotReportsSettingsRequest {
  opened?: OpenedSettings
  report_purchases: boolean
  report_renewals: boolean
  report_tests: boolean
  report_deletions: boolean
  report_wallet: boolean
  report_receipts: boolean
  report_users: boolean
  report_errors: boolean
  /** Main shop only, where it is required; an agent's bot has no such switch. */
  report_agency?: boolean
  report_tickets: boolean
  report_reviews: boolean
  report_backups: boolean
  report_daily: boolean
  /** "HH:MM" from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "9:5" is 09:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused). */
  daily_report_time: string
}

export interface BotQrSettingsRequest {
  opened?: OpenedSettings
  qr_enabled: boolean
}

/** A channel or group customers must join before using the bot. */
export interface BotChannelRow {
  id: number
  chat_id: number
  type: 'channel' | 'supergroup'
  title: string
  /** Public handle without "@"; null for a private chat. */
  username: string | null
  /** The link customers follow to join. Null when it has neither a public handle nor an invite link — only ever a row edited outside AmoBot: the bot then asks no one to join it, and «بررسی دوباره» gets its handle, or a private one's invite link, again once the bot is an admin there. */
  link: string | null
  /** Whether the bot was an admin at the last check; it needs admin rights to see the members. */
  bot_is_admin: boolean
  checked_at: string | null
  sort: number
}

export interface BotChannelsResponse {
  channels: BotChannelRow[]
}

export interface BotChannelResponse {
  channel: BotChannelRow
}

/** A channel or group customers must join, as the admin pasted it: t.me/name, @name, or a private chat's numeric id (-100…). The bot must already be an admin there. */
export interface BotChannelRequest {
  link: string
}

export type ReportTopicKey = 'purchases' | 'renewals' | 'tests' | 'deletions' | 'wallet' | 'receipts' | 'users' | 'errors' | 'agency' | 'tickets' | 'reviews' | 'backups' | 'daily'

/** A topic of the report group, in the group's order. */
export interface ReportTopicInfo {
  key: ReportTopicKey
  /** Its name in the group, and the label of its switch. */
  title: string
  /** What it reports. */
  about: string
  /** Whether the bot has created it in the connected group. */
  ready: boolean
  /** Whether its reports are on (the bot setting `report_<key>`). */
  enabled: boolean
}

/** The report group, where the bot reports to the shop's admins. */
export interface ReportGroupData {
  connected: boolean
  /** A Telegram chat id (-100…), shown as is. */
  chat_id: number | null
  title: string | null
  connected_at: string | null
  /** What keeps reports from reaching the group; null when nothing does. */
  problem: string | null
  /** Sending is paused until then (a flood limit, Telegram unreachable, or a problem with the group). */
  paused_until: string | null
  /** Reports queued but not sent yet. */
  waiting: number
  topics: ReportTopicInfo[]
  /** The pending connect link: Telegram's add-to-group link, the equivalent command to type in the group, and when both expire. */
  link: {
    url: string
    command: string
    expires_at: string
  } | null
  /** The last group that tried that link and was refused, and why. */
  attempt: {
    title: string
    message: string
    at: string
  } | null
  /** The bot's username without "@"; null until the bot has run once. */
  bot_username: string | null
}

export interface ReportGroupResponse {
  group: ReportGroupData
}

/** How many test messages were queued, and how many were sent right away. */
export interface ReportGroupTestResponse {
  group: ReportGroupData
  queued: number
  sent: number
}

/** The referral program's settings and numbers. */
export interface ReferralSummary {
  enabled: boolean
  rate: number
  /** The rate for renewals, used instead of `rate`; 0: renewals earn nothing. */
  renewal_rate: number
  first_only: boolean
  /** Customers whose link brought someone. */
  referrers: number
  /** Customers who joined through a link. */
  referred: number
  commissions: number
  /** The total paid out, in Toman. */
  paid: string
  /** Open alerts on referrers (`GET /referrals/alerts`). Their start gifts and plan rewards are withheld until support clears each alert. */
  alerts: number
}

export interface ReferralSummaryResponse {
  summary: ReferralSummary
}

/** A customer whose link brought someone. */
export interface ReferrerRow {
  /** The customer's id. */
  id: number
  user: UserRef
  status: UserStatus
  referrals: number
  /** The total of the commissions credited to them. */
  earned: string
  last_referral_at: string | null
  /** Open alerts on them (0: none). Their start gifts and plan rewards are withheld meanwhile. */
  alerts: number
}

/** A customer who joined through someone's link. */
export interface InviteeRow {
  /** The customer's id. */
  id: number
  user: UserRef
  status: UserStatus
  referrer: UserRef | null
  /** What this customer's payments earned their current referrer (the commissions credited to that referrer). */
  earned: string
  joined_at: string | null
}

/** A referral commission paid out. */
export interface ReferralCommissionRow {
  id: number
  /** Who it was credited to, as recorded when it was earned. */
  referrer: UserRef
  customer: UserRef
  payment: {
    id: number
    amount: string
  }
  order: {
    id: number
    type: OrderType
  }
  /** The percent in force at the time. */
  rate: number
  commission: string
  created_at: string | null
}

/** The referrers list's sort keys: number of referrals (the default), amount earned, or time of the latest referral. */
export type ReferrerSort = 'referrals' | 'earned' | 'last_referral'

export interface ReferrersResponse {
  referrers: ReferrerRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: ReferrerSort
    dir: SortDirection
  }
}

/** The invitees list's sort keys: sign-up time (the default), or what their payments earned their referrer. */
export type InviteeSort = 'joined' | 'earned'

export interface InviteesResponse {
  invitees: InviteeRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: InviteeSort
    dir: SortDirection
  }
}

/** The commissions list's sort keys: creation time (the default) or amount. */
export type ReferralCommissionSort = 'created' | 'commission'

export interface ReferralCommissionsResponse {
  commissions: ReferralCommissionRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: ReferralCommissionSort
    dir: SortDirection
  }
}

/** Why a referrer's referrals look fake. `burst`: the set number of them joined through the link within `referral_alert_minutes`. `idle`: the set number of them (or a further multiple) joined and none ever bought. */
export type ReferralAlertReason = 'burst' | 'idle'

/** An alert on a referrer whose referrals look fake («هشدار زیرمجموعه‌گیری فیک»). While it is open, they earn no start gifts or plan rewards (commissions continue). Support clears it; what was withheld meanwhile is not paid later. An `idle` one stands no more, and is not listed, once an import found that one of the referrals had bought in the bot the shop came from. */
export interface ReferralAlertRow {
  id: number
  referrer: UserRef
  /** The referrer's status. */
  status: UserStatus
  reason: ReferralAlertReason
  /** The number of referrals when it was raised: those in the window, or those who never bought. */
  count: number
  created_at: string | null
}

export interface ReferralAlertsResponse {
  alerts: ReferralAlertRow[]
  meta: PageMeta
}

/** The agency program's settings (stored with the main bot's settings), set on the owner's agents page. */
export interface AgencySettings {
  /** Requests are accepted and customers see the menu button. Existing agents keep their accounts and bots either way. */
  enabled: boolean
  /** The credit a newly approved agent gets, in Toman. */
  default_credit: string
  /** The GB amounts an agent can buy with one tap, smallest first. */
  traffic_presets: number[]
  /** The smallest GB amount an agent can type. */
  traffic_min: number
  /** The days a newly approved agent's agency lasts (their selling stops then); 0 for no end. */
  term_days: number
  /** The Toman of traffic a newly approved agent buys each Jalali month at least (else their selling stops); 0 for none. */
  monthly_minimum: string
  /** How many days before their agency's end, or before a month ends with their minimum unmet, an agent is warned. */
  warn_days: number
}

/** One number a scheduled task is set by: its interval (its first field, `<task>_minutes`) or a time it decides by. */
export interface ScheduleField {
  /** What ScheduleRequest calls it. */
  name: string
  label: string
  /** What it changes, in a sentence; null for an interval. */
  hint: string | null
  /** «دقیقه», «ساعت» or «روز». */
  unit: string
  /** What the shop runs with: the owner's, or the default. */
  value: number
  /** What the shop runs with while the owner set nothing; saving it keeps nothing, so a later version's default reaches the shop. */
  default: number
  min: number
  max: number
}

/** One scheduled task, in the order a run takes them. */
export interface ScheduleTask {
  /** Its name, which its fields' names begin with. */
  key: string
  title: string
  /** What it does, in a sentence. */
  description: string
  /** It runs in every shop in turn — the main one's and each agent's —; otherwise once across all of them. */
  each_shop: boolean
  /** When it last ran; null when it never did. */
  last_ran_at: string | null
  /** When it is due again: the next moment of its grid — its start on the shop's clock and every interval after it — or, while it has not run since the grid's latest moment, that one. A moment past means at the scheduler's next tick (every minute); null when it never ran, which is due at once. */
  next_run_at: string | null
  start: ScheduleStart
  /** Its interval first, then the times it decides by. */
  fields: ScheduleField[]
}

/** The time of day a task's runs are counted from (`<task>_start`), on the shop's clock: a run at it every day, and then every interval after it — every 10 minutes from 00:03 is 00:03, 00:13, 00:23… A grid of a day or less starts again at it every day; a longer one counts from it on a Saturday. A run held up a little does not move the next; a task that has not run since the grid's latest moment (the start moved to a time already past, Cron stopped) runs once at the next tick. A server clock put back stalls no task: each waits for its next moment. At a daylight-saving change the schedule follows the shop's clock: a moment the clock jumps over in spring runs once, at the first minute after the jump (a daily 02:30 runs at 03:00 that day); in the hour a fall-back repeats, a minute of the clock runs again only once a whole interval of real time has passed since the run it repeats — a task every hour or more often keeps running through that hour (an hourly one keeps its hour), and a daily 02:30 runs once, at the first 02:30. Of no effect on a task that runs every minute. */
export interface ScheduleStart {
  /** What ScheduleRequest calls it: `<task>_start`. */
  name: string
  label: string
  hint: string | null
  /** "HH:MM": what the shop runs with — the owner's, or the default. */
  value: string
  /** "HH:MM" while the owner set nothing; saving it keeps nothing. */
  default: string
}

/** «زمان‌بندی کارها»: the owner's, for the whole installation — one scheduler runs every shop's work. */
export interface Schedule {
  tasks: ScheduleTask[]
  /** When the scheduler last ran, whatever ran in it; null when it never did. */
  last_run_at: string | null
}

export interface ScheduleResponse {
  schedule: Schedule
}

/** Every task's fields, saved whole (a missing one is refused), each by its ScheduleField `name`, and its start by its ScheduleStart `name`. A value equal to its default is kept as none. */
export interface ScheduleRequest {
  opened?: OpenedSettings
  /** Minutes between two runs of `auto_approve_receipts`, 1 to 10080; 1 by default. */
  auto_approve_receipts_minutes: WholeNumberInput
  /** Minutes between two runs of `online_payments`, 1 to 10080; 1 by default. */
  online_payments_minutes: WholeNumberInput
  /** Minutes between two runs of `resume_deliveries`, 1 to 10080; 1 by default. */
  resume_deliveries_minutes: WholeNumberInput
  /** Minutes between two runs of `give_gifts`, 1 to 10080; 1 by default. */
  give_gifts_minutes: WholeNumberInput
  /** Minutes between two runs of `expire_orders`, 1 to 10080; 10 by default. */
  expire_orders_minutes: WholeNumberInput
  /** Minutes between two runs of `send_broadcasts`, 1 to 10080; 1 by default. */
  send_broadcasts_minutes: WholeNumberInput
  /** Minutes between two runs of `auto_renew`, 1 to 10080; 30 by default. */
  auto_renew_minutes: WholeNumberInput
  /** Minutes between two runs of `next_period`, 1 to 10080; 10 by default. */
  next_period_minutes: WholeNumberInput
  /** Minutes between two runs of `grants`, 1 to 10080; 1 by default. */
  grants_minutes: WholeNumberInput
  /** Minutes between two runs of `migrations`, 1 to 10080; 1 by default. */
  migrations_minutes: WholeNumberInput
  /** Minutes between two runs of `meter_usage`, 1 to 10080; 1 by default. */
  meter_usage_minutes: WholeNumberInput
  /** Minutes between two runs of `sync_subscriptions`, 1 to 10080; 15 by default. */
  sync_subscriptions_minutes: WholeNumberInput
  /** Minutes between two runs of `send_reminders`, 1 to 10080; 15 by default. */
  send_reminders_minutes: WholeNumberInput
  /** Minutes between two runs of `cleanup_services`, 1 to 10080; 15 by default. */
  cleanup_services_minutes: WholeNumberInput
  /** Minutes between two runs of `agency_standing`, 1 to 10080; 60 by default. */
  agency_standing_minutes: WholeNumberInput
  /** Minutes between two runs of `rollup_usage`, 1 to 10080; 5 by default. */
  rollup_usage_minutes: WholeNumberInput
  /** Minutes between two runs of `prune_updates`, 1 to 10080; 60 by default. */
  prune_updates_minutes: WholeNumberInput
  /** Minutes between two runs of `prune_accounts`, 1 to 10080; 60 by default. */
  prune_accounts_minutes: WholeNumberInput
  /** Minutes between two runs of `prune_tickets`, 1 to 10080; 60 by default. */
  prune_tickets_minutes: WholeNumberInput
  /** Minutes between two runs of `nightly_draw`, 1 to 10080; 10 by default. */
  nightly_draw_minutes: WholeNumberInput
  /** Minutes between two runs of `send_backups`, 1 to 10080; 1440 by default. */
  send_backups_minutes: WholeNumberInput
  /** Minutes between two runs of `prune_imports`, 1 to 10080; 1440 by default. */
  prune_imports_minutes: WholeNumberInput
  /** Minutes between two runs of `daily_report`, 1 to 10080; 10 by default. */
  daily_report_minutes: WholeNumberInput
  /** Minutes between two runs of `check_releases`, 1 to 10080; 1440 by default. */
  check_releases_minutes: WholeNumberInput
  /** Minutes between two runs of `update_rates`, 1 to half the rates' `max_age_hours` (refused past it, with the form's other refusals: a rate would grow too old between two runs); 5 by default. */
  update_rates_minutes: WholeNumberInput
  /** Minutes between two runs of `send_reports`, 1 to 10080; 1 by default. */
  send_reports_minutes: WholeNumberInput
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `auto_approve_receipts`'s runs are counted from (ScheduleStart); 00:00 by default. */
  auto_approve_receipts_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `online_payments`'s runs are counted from (ScheduleStart); 00:00 by default. */
  online_payments_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `resume_deliveries`'s runs are counted from (ScheduleStart); 00:00 by default. */
  resume_deliveries_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `give_gifts`'s runs are counted from (ScheduleStart); 00:00 by default. */
  give_gifts_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `expire_orders`'s runs are counted from (ScheduleStart); 00:00 by default. */
  expire_orders_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `send_broadcasts`'s runs are counted from (ScheduleStart); 00:00 by default. */
  send_broadcasts_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `auto_renew`'s runs are counted from (ScheduleStart); 00:00 by default. */
  auto_renew_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `next_period`'s runs are counted from (ScheduleStart); 00:00 by default. */
  next_period_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `grants`'s runs are counted from (ScheduleStart); 00:00 by default. */
  grants_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `migrations`'s runs are counted from (ScheduleStart); 00:00 by default. */
  migrations_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `meter_usage`'s runs are counted from (ScheduleStart); 00:00 by default. */
  meter_usage_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `sync_subscriptions`'s runs are counted from (ScheduleStart); 00:05 by default. */
  sync_subscriptions_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `send_reminders`'s runs are counted from (ScheduleStart); 00:05 by default. */
  send_reminders_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `cleanup_services`'s runs are counted from (ScheduleStart); 00:05 by default. */
  cleanup_services_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `agency_standing`'s runs are counted from (ScheduleStart); 00:10 by default. */
  agency_standing_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `rollup_usage`'s runs are counted from (ScheduleStart); 00:00 by default. */
  rollup_usage_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `prune_updates`'s runs are counted from (ScheduleStart); 00:25 by default. */
  prune_updates_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `prune_accounts`'s runs are counted from (ScheduleStart); 00:40 by default. */
  prune_accounts_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `prune_tickets`'s runs are counted from (ScheduleStart); 00:55 by default. */
  prune_tickets_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `nightly_draw`'s runs are counted from (ScheduleStart); 00:00 by default. */
  nightly_draw_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `send_backups`'s runs are counted from (ScheduleStart); 00:00 by default. */
  send_backups_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `prune_imports`'s runs are counted from (ScheduleStart); 03:00 by default. */
  prune_imports_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `daily_report`'s runs are counted from (ScheduleStart); 00:00 by default. */
  daily_report_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `check_releases`'s runs are counted from (ScheduleStart); 03:30 by default. */
  check_releases_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `update_rates`'s runs are counted from (ScheduleStart); 00:00 by default. */
  update_rates_start: string
  /** "HH:MM" on the shop's clock from 00:00 to 23:59 (Persian digits, one digit for the hour or the minute — "3:5" is 03:05 —, a bare hour — "9" is 09:00 —, and «٫», ".", "：", "," or «،» for the colon taken too, any space — a tab, a non-breaking one — left out; blank is refused): the time `send_reports`'s runs are counted from (ScheduleStart); 00:00 by default. */
  send_reports_start: string
  /** «مهلت سفارش پرداخت‌نشده»: minutes an unpaid order nobody touched waits before it is dropped — never while one of its payments may still settle: its money with support (a receipt in review, a card transfer taken in support's private chat, an online payment held for support, a bank deposit held for a customer on the method's block list), money its online gateway holds unsettled, or an online page that is open or that the shop still asks its gateway about once it closed (within `online_payments_late_hours`, or still pending with its last ask due, no longer than `online_payments_review_hours`); a renewal or an extra of a service handed to another customer since only while its page is open —, checked each time `expire_orders` runs — so up to its interval (`expire_orders_minutes`) later. 10 to 43200 (30 days); 2880 (two days) by default. */
  expire_orders_after_minutes: WholeNumberInput
  /** Minutes between two asks to its gateway about an online payment whose page still takes money. 1 to 60; 3 by default. */
  online_payments_check_minutes: WholeNumberInput
  /** Hours after its page closed that an online payment is still asked about (a gateway may take money late). 0 to 72; 2 by default. */
  online_payments_late_hours: WholeNumberInput
  /** Minutes between two asks about an online payment whose page closed. 1 to 1440; 15 by default. */
  online_payments_late_check_minutes: WholeNumberInput
  /** Hours after its page closed that a payment its gateway holds money on, unsettled, is asked about before it is held for support; not less than `online_payments_late_hours`. 1 to 720; 48 by default. */
  online_payments_review_hours: WholeNumberInput
  /** Days a customer's notice is kept in the website's feed. 1 to 3650; 180 by default. */
  notices_keep_days: WholeNumberInput
  /** Days the pictures uploaded to a ticket are kept after it closed. 1 to 3650; 30 by default. */
  ticket_pictures_keep_days: WholeNumberInput
  /** Days a report group's message, sent or given up on, is kept so a reply to it is known (a ticket still open keeps its own). 1 to 365; 7 by default. */
  reports_keep_days: WholeNumberInput
  /** Hours a report may wait in the queue before it is given up on. 1 to 168; 24 by default. */
  reports_wait_hours: WholeNumberInput
}

/** Which of a source's prices a rate is read from: `last` the last trade, `buy` an exchange's best bid, `sell` its best ask, `mid` their middle; `higher` and `lower` the higher and the lower of two prices a source gives without naming them (Sarfe's money). A source without the side asked gives its last price, else its middle. */
export type RateSide = 'last' | 'buy' | 'sell' | 'mid' | 'higher' | 'lower'

/** Where a currency's rate stands: `off` switched off; `missing` no rate read yet; `waiting` a first rate its sources did not agree on, waiting for the owner (`held_rate`); `fresh`; `held` a new rate past the spike bound held (`held_rate`), the accepted one still used; `stale` the accepted rate older than `max_age_hours`. Only `fresh` and `held` are usable: anything priced or paid in another currency waits. */
export type RateStatus = 'off' | 'missing' | 'waiting' | 'fresh' | 'held' | 'stale'

/** How the owner has one currency's rate made. */
export interface RateCurrencySettings {
  enabled: boolean
  /** Source keys (`RateSource.driver.key`) in the order they are asked — each next one only when those before it gave nothing —, or `manual` alone. Its default: the exchanges, then Sarfe, those that price it. */
  sources: string[]
  /** The symbol a source reads it by where the owner names another than the source's own (`RateSource.symbols`), by source key. */
  symbols: Record<string, string>
  side: RateSide
  /** Percent the rate is moved by before prices are computed: "1.5", "-2" (below zero takes off), "0". Not on a manual rate; never in what the spike guard compares. */
  markup: string
  /** The manual rate, Toman per unit ("290000"), used as it is when `sources` is `manual`; null for none. */
  manual_rate: string | null
}

/** One foreign currency of the catalog: what it is, where its rate stands now, and how it is made. Rates are Toman per unit as decimal text ("296112", "13868410175", "13865.1"). */
export interface RateCurrency {
  /** USD, EUR, GBP, AED, TRY, USDT, USDC, BTC, ETH, TRX, TON, LTC or DOGE, as stored. */
  code: string
  /** Its Persian name. The dollar (the cash market's) and Tether are two currencies. */
  name: string
  /** Its sign in Latin script: $, €, £, ₺, or its code. */
  symbol: string
  /** Decimals an amount of it carries (2 for money and most coins, 4 TON, 8 BTC, ETH and LTC): what a customer pays in it is rounded up to them. */
  scale: number
  kind: 'fiat' | 'crypto'
  status: RateStatus
  status_label: string
  /** Prices in it may be turned into Toman, and payments asked in it. */
  usable: boolean
  /** Why it is not plainly fresh, in the owner's words; null while it is. */
  reason: string | null
  /** The last good read of its sources, before the markup; null while none. */
  live_rate: string | null
  /** What its prices come to Toman at: it follows the live rate once that moved `threshold` percent or more from it; the markup in it (a manual rate as it is). */
  pricing_rate: string | null
  /** The source the live rate came from (`manual` for the manual rate). */
  source: string | null
  /** When the live rate was read (a manual rate: set). */
  fetched_at: string | null
  /** When the source priced it, where it says (tgju); its age counts from the earlier of the two. */
  source_time: string | null
  /** When the accepted rate grows too old (`max_age_hours` after it); null for a manual rate, or no rate. */
  stale_at: string | null
  /** A new rate held past the spike bound (`held`), or a first rate waiting (`waiting`): what `/rates/accept` takes as `rate`. */
  held_rate: string | null
  held_source: string | null
  /** When the held or waiting rate dates from: when it was read, or priced by its source if earlier. */
  held_at: string | null
  /** Why the last reading took nothing new from the sources before the one it used, or from all of them, in the owner's words. */
  last_error: string | null
  settings: RateCurrencySettings
}

/** The numbers every currency's rate is judged by. */
export interface RatesGlobalSettings {
  /** Toman prices in a currency are rounded up to a multiple of it: 1, 100, 1000 (the default) or 10000. */
  rounding_step: number
  /** Percent the live rate moves from the pricing rate before prices follow: 0 to 50, below `spike`; "1" by default, "0" every move. */
  threshold: string
  /** Hours an accepted rate is used after it was read (or priced by its source, if earlier): 1 to 72, and at least twice the `update_rates` task's interval; 6 by default. A manual rate never grows old. Past it, a currency needs a first rate again: two sources agreeing, or the owner's acceptance; and the spike guard compares a new rate with the rate in force this long ago too, so steps each within `spike` cannot ramp past it. */
  max_age_hours: number
  /** Percent a new rate may be from the accepted one before it is held for the owner: 1 to 100; "20" by default. */
  spike: string
  /** Percent two sources of a currency may be apart for its first rate to stand on its own: 0.1 to 20; "3" by default. */
  agreement: string
}

/** How a source fared in the readings: failures in a row (the report group is told at 3), its last failure, and until when it is left alone because it asked to wait. Only a source a reading needed is asked. */
export interface RateSourceHealth {
  failures: number
  error: string | null
  failed_at: string | null
  ok_at: string | null
  wait_until: string | null
}

/** A place rates are read from: its description and form (`driver`; its traits: `sides` it gives, `manual` for the owner's own number), the symbol it reads each catalog currency by unless the owner names another (`symbols`, by currency code), its form's values, and how it fared (null: never asked). */
export interface RateSource {
  driver: DriverDescription
  symbols: Record<string, string>
  values: DriverValues
  health: RateSourceHealth | null
}

export interface RateSideOption {
  value: RateSide
  label: string
}

/** «نرخ ارز»: one set of rates for the whole installation, kept with the main shop. */
export interface Rates {
  /** Every foreign currency, in the catalog's order; Toman is the base, at one. */
  currencies: RateCurrency[]
  settings: RatesGlobalSettings
  sources: RateSource[]
  sides: RateSideOption[]
  /** The steps `rounding_step` takes. */
  roundings: number[]
}

export interface RatesResponse {
  rates: Rates
}

/** A percent as a form sends it: a JSON number, or text (Persian digits and «٫» accepted), at most two decimals, a minus sign for one below zero. */
export type PercentInput = number | string

/** A currency's fields to change; one left out keeps what it holds. Switched on, it needs a source, a symbol for each source (its own or the owner's), the manual rate when its source is `manual`, and tgju's address when tgju is among them. */
export interface RateCurrencySettingsInput {
  enabled?: boolean
  /** Registered source keys, each once; `manual` alone. */
  sources?: string[]
  /** By source key: the symbol to read it by (Latin letters and digits, . _ / -, at most 64), or null for the source's own. */
  symbols?: Record<string, string | null>
  side?: RateSide
  /** -50 to 100. */
  markup?: PercentInput
  /** Toman per unit, above zero, at most eight decimals; null or blank for none. */
  manual_rate?: number | string | null
}

/** Any part of the settings. */
export interface RatesSettingsRequest {
  opened?: OpenedSettings
  /** By currency code. */
  currencies?: Record<string, RateCurrencySettingsInput>
  /** 1, 100, 1000 or 10000. */
  rounding_step?: WholeNumberInput
  /** 0 to 50, below `spike`. */
  threshold?: PercentInput
  /** 1 to 72. */
  max_age_hours?: WholeNumberInput
  /** 1 to 100. */
  spike?: PercentInput
  /** 0.1 to 20. */
  agreement?: PercentInput
  /** By source key: its form's values by field name (tgju's `base_url`: an http(s) address with a host, no user or password, no query; once set it can be changed but not cleared — blank keeps the saved address; take tgju out of a currency's `sources` to stop asking it). */
  sources?: Record<string, Record<string, string>>
}

export interface RatesTestRequest {
  /** A source's key, not `manual`. */
  source: string
  /** Its form's values by field name, to try before saving them; left out: the saved ones. */
  values?: Record<string, string>
}

/** One currency's prices in a source's answer, Toman per unit by side (those the source gave, each above zero): a price in Tether — on tgju, a coin's price in dollars — crossed with the same answer's Tether in Toman (`via`), Rial divided by ten. */
export interface RateQuote {
  currency: string
  /** What the source named it by. */
  symbol: string
  /** USDT when it was priced in Tether (or tgju's dollars) and crossed. */
  via: string | null
  /** By RateSide. */
  prices: Record<string, string>
  source_time: string | null
}

export interface RateSourceTest {
  source: string
  /** Why it gave no prices, in the owner's words; null when it answered. */
  error: string | null
  quotes: RateQuote[]
}

export interface RatesTestResponse {
  test: RateSourceTest
}

export interface RatesAcceptRequest {
  currency: string
  /** The `held_rate` the screen showed, as text: a rate with decimals sent as a JSON number may not come back as it was. */
  rate: string
}

export interface AgencySettingsResponse {
  settings: AgencySettings
}

/** The agency settings, saved whole, with the fields named as in AgencySettings. The switch and the numbers must be sent (a missing one is refused); presets left out means none. */
export interface AgencySettingsRequest {
  opened?: OpenedSettings
  enabled: boolean
  /** Whole Toman. */
  default_credit: AmountInput
  /** Gigabytes, none below `traffic_min`, at most 8. */
  traffic_presets?: NumbersInput
  /** Gigabytes. */
  traffic_min: WholeNumberInput
  /** Days, 0 to 3650; 0 for no end. */
  term_days: WholeNumberInput
  /** Whole Toman; 0 for none. */
  monthly_minimum: AmountInput
  /** Days, 1 to 30. */
  warn_days: WholeNumberInput
}

/** The agency program's numbers, shown above the lists (its settings are AgencySettings). */
export interface AgencySummary {
  levels: number
  agents: number
  /** Agents' bots that are running (connected and switched on). */
  bots: number
  /** Requests waiting for a decision: to become an agent, and agents' renewals. */
  pending: number
}

export interface AgencySummaryResponse {
  summary: AgencySummary
}

/** An agency level, as other lists reference it. */
export interface AgencyLevelRef {
  id: number
  name: string
  /** What agents on this level pay per GB of traffic for their bots, in Toman. */
  price_per_gb: string
}

/** An agency level. */
export interface AgencyLevelRow {
  id: number
  name: string
  /** What agents on this level pay per GB of traffic for their bots, in Toman. */
  price_per_gb: string
  sort: number
  counts: {
    agents: number
  }
  created_at: string | null
  updated_at: SavedAt
}

export interface AgencyLevelsResponse {
  levels: AgencyLevelRow[]
}

export interface AgencyLevelResponse {
  level: AgencyLevelRow
}

/** An agency level to add or update. */
export interface AgencyLevelRequest {
  updated_at?: OpenedAt
  /** Must be unique. */
  name: string
  /** Whole Toman that agents on this level pay per GB of their bot's traffic. */
  price_per_gb: AmountInput
}

export type AgencyRequestStatus = 'pending' | 'approved' | 'rejected'

/** What an agency request asks for: `join` — a customer asks to become an agent; `renewal` — an agent asks for their agency's end to be moved on («درخواست تمدید نمایندگی»). */
export type AgencyRequestKind = 'join' | 'renewal'

/** A customer's request to become an agent, or an agent's request for their agency's end to be moved on (`kind`). */
export interface AgencyRequestRow {
  id: number
  kind: AgencyRequestKind
  user: UserRef
  user_status: UserStatus
  /** Whether the customer is an agent now. */
  agent: boolean
  status: AgencyRequestStatus
  /** What the customer wrote. */
  note: string | null
  /** The level given on approval. */
  level: AgencyLevelRef | null
  /** A renewal: the agent's agency's end now; null for none, and for a request to become an agent. */
  expires_at: string | null
  /** An approved renewal: the end it gave; null for none at all, and for anything else. */
  extended_to: string | null
  /** A renewal still waiting: the end the program's term (`term_days`) gives it now — on from the agent's end while it lies ahead, from now once it passed —, what the report group's «تایید» gives and an approval naming none. Null without a term or an end to move on (an approval then names one), and for anything else. */
  term_end: string | null
  /** Support's note on a rejection. */
  reason: string | null
  /** Who decided it: the panel login, or a bot admin (@username or tg:<id>). */
  reviewer: string | null
  /** The name of the bot admin `reviewer` is, as their account has it (their first and last name), to show beside it. Null for the owner, an agent, an admin whose account is gone or shows no name, a handle no admin of the shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  decided_at: string | null
  created_at: string | null
  actions: {
    approve: boolean
    reject: boolean
  }
}

/** The agency requests list's sort key: creation time. */
export type AgencyRequestSort = 'created'

export interface AgencyRequestsResponse {
  requests: AgencyRequestRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: AgencyRequestSort
    dir: SortDirection
  }
}

export interface AgencyRequestResponse {
  request: AgencyRequestRow
}

/** An agency request's approval: a request to become an agent takes the agent's terms, a renewal the agent's new end. */
export type AgencyApproveRequest = AgencyTermsRequest | AgencyRenewalRequest

/** A renewal's approval: the agent's new end. */
export interface AgencyRenewalRequest {
  /** The new end, as a day and an hour on the shop's clock ("2026-10-12T18:00"), ahead of now and no later than the last day the shop keeps; blank or null for none at all; left out for `term_end` (a 422 on `expires_at` while that is null). */
  expires_at?: string | null
}

/** An agent's terms, when approving a request or changing an agent: their level, how far below zero their wallet may go, and their terms of selling — each of these two left out is the program's on an approval, kept on a change. */
export interface AgencyTermsRequest {
  /** A level id (`AgencyLevelRow.id`). */
  level_id: WholeNumberInput
  /** Whole Toman; 0 for none. */
  credit_limit: AmountInput
  /** When their agency ends — their selling stops then —, as a day and an hour on the shop's clock ("2026-10-12T18:00", whatever the browser's zone); blank or null for never. */
  expires_at?: string | null
  /** The Toman of traffic they buy each Jalali month at least: whole Toman, 0 for none — the program's own field (AgencySettings `monthly_minimum`), refused in its words. */
  monthly_minimum?: AmountInput
  updated_at?: OpenedAt
}

/** An agent's terms of selling. Their agency ends at `expires_at`; a Jalali month on the shop's clock in which they buy less traffic than `monthly_minimum` (delivered traffic orders, refunds aside) — the month it was set or changed in aside — suspends their selling once it is over. Both are warned of `warn_days` ahead. While suspended their shop takes no purchase, renewal, extra traffic, time or devices, wallet top-up or free test, its bot, panel and existing services working on; they still buy traffic, and buying this month's minimum lifts a suspension for it. */
export interface AgencyStanding {
  /** When their agency ends; null for never. */
  expires_at: string | null
  /** Toman; null for none. */
  monthly_minimum: string | null
  /** The Jalali month now. */
  month: {
    /** «مهر ۱۴۰۵» */
    name: string
    /** The Toman of traffic they bought in it so far. */
    purchased: string
    /** When it ends (the next month begins). */
    ends_at: string
    /** Whether its purchases are held to the minimum when it ends: false without a minimum, and in the month it was set or changed. */
    judged: boolean
  }
  /** Set while their selling is suspended; null while it sells. */
  suspension: {
    reason: SellingSuspension
    since: string | null
  } | null
  /** How many days ahead the end and a short month are warned of. */
  warn_days: number
}

/** Why an agent's selling is suspended: `expired` — their agency's end passed (extending it lifts it); `minimum` — a month ended below their monthly minimum (this month's purchases reaching it lift it); `manual` — the owner suspended it (only the owner resumes it). */
export type SellingSuspension = 'expired' | 'minimum' | 'manual'

/** What the owner keeps from an agent's shop: every server of the installation and every plan of the shop, each with `hidden`. `updated_at` is when what is kept was last changed; null while no such change is on record. */
export interface AgentHidden {
  servers: AgentHiddenItem[]
  plans: AgentHiddenItem[]
  updated_at: SavedAt
}

/** A server of the installation or a plan of the agent's shop, and whether the owner keeps it from that shop. */
export interface AgentHiddenItem {
  id: number
  name: string
  /** The server's switch; a plan's, the agent's own. */
  is_active: boolean
  hidden: boolean
}

export interface AgentHiddenResponse {
  hidden: AgentHidden
}

export interface AgentHiddenSavedResponse {
  hidden: AgentHidden
  agent: AgentRow
}

/** Exactly the servers and plans to keep from the agent's shop; an empty list for none. */
export interface AgentHiddenRequest {
  /** Server ids. */
  server_ids: number[]
  /** The agent's own plan ids. */
  plan_ids: number[]
  updated_at?: OpenedAt
}

/** An agent (a main-bot customer on an agency level), with their bot. `updated_at` is when their terms — level, credit, end, monthly minimum — were last changed, by an approval or a renewal too, never by what they buy or a suspension; null while no such change is on record. */
export interface AgentRow {
  /** The customer's id. */
  id: number
  user: UserRef
  status: UserStatus
  level: AgencyLevelRef
  /** How far below zero their wallet may go, in Toman. */
  credit_limit: string
  /** Their wallet balance in Toman. Below zero is a debt: their credit in use, or past it by support's debit by hand. */
  balance: string
  /** Their bot (its shop is created when they are approved). */
  bot: AgentBot | null
  counts: {
    /** Their bot's customers. */
    customers: number
    /** Services their bot sold (delivered purchases). */
    sold: number
    /** Their bot's active services. */
    active: number
  }
  /** Their terms of selling; null without a shop. */
  standing: AgencyStanding | null
  /** How many servers and plans the owner keeps from their shop (`GET /agency/agents/{id}/hidden`). */
  hidden: {
    servers: number
    plans: number
  }
  updated_at: SavedAt
}

/** An agent's bot: its identity, whether it runs and why not, and the traffic it can still sell. */
export interface AgentBot {
  id: number
  /** Its username without the @; null until the agent connects its token. */
  username: string | null
  /** The name Telegram shows for it. */
  title: string | null
  /** `disabled`: the agency ended. */
  status: 'active' | 'disabled'
  /** Whether it has a usable token: connected, and still decryptable. */
  connected: boolean
  /** What keeps it from running (Telegram refused its token…). */
  problem: string | null
  /** The traffic it can still sell, in bytes. Below zero by what its «پرداخت به ازای مصرف» services used past it — a debt the next traffic bought pays, shown as one («… گیگابایت بدهی»), never as nothing. */
  traffic_balance: number
  /** When its token was first connected (a later new token keeps this time); null before. */
  connected_at: string | null
}

/** An agent's bot whose traffic is used up or cannot cover even its smallest plan on sale. The bot offers no plan and renews no service until the agent buys traffic in the main bot. */
export interface TrafficShortage {
  /** The traffic it can still sell, in bytes. */
  balance: number
  /** The traffic its smallest plan on sale needs, in bytes; null while no plan is on sale. */
  smallest_plan: number | null
}

export interface AccountResponse {
  /** Set when their traffic is too low to sell anything; null otherwise. */
  traffic_shortage: TrafficShortage | null
  account: {
    bot: AgentBot
    agent: UserRef
    /** Their level; null once the agency ended. */
    level: AgencyLevelRef | null
    /** How far below zero their main-bot wallet may go, in Toman. */
    credit_limit: string
    /** Their wallet balance in the main bot, in Toman. */
    balance: string
    standing: AgencyStanding
    /** Their latest request for their agency's end to be moved on («درخواست تمدید نمایندگی»), whatever became of it; null before the first. */
    renewal: {
      id: number
      status: AgencyRequestStatus
      /** Approved: the end it gave; null for none at all, and while not approved. */
      extended_to: string | null
      /** Rejected: the owner's note, if they left one. */
      reason: string | null
      created_at: string | null
      decided_at: string | null
    } | null
    actions: {
      /** Whether they may ask for their agency to be renewed now (POST /account/renewal): their agency has an end, passed or not, and no request of theirs waits. */
      request_renewal: boolean
    }
  }
}

/** One line of an agent's traffic ledger. */
export interface TrafficLine {
  id: number
  /** `purchase`: bought. `sale`, `renewal`, `extension`: used by a sale or renewal of their bot, or by traffic the shop added to one of its services. `refund`: returned after a failed delivery or extension. `adjust`: corrected by the shop. `usage`: used by their bot's «پرداخت به ازای مصرف» services, as it was charged — never refused, so the balance may go below zero by it. */
  type: 'purchase' | 'sale' | 'renewal' | 'extension' | 'refund' | 'adjust' | 'usage'
  /** Signed: added (+) or used (-). */
  bytes: number
  /** The traffic left after this line, in bytes: below zero a debt, as `traffic_balance`. */
  balance_after: number
  description: string | null
  order_id: number | null
  /** Who made the change, for an adjustment or extension: the agent's bot, the owner's login (which anyone but the owner sees as «پشتیبانی»), or a website admin. */
  reviewer: string | null
  /** The name of the admin of the bot's shop (its website's) `reviewer` is, as their account has it (their first and last name), to show beside it — read in that shop whichever panel lists the line. Null for the owner, the agent's bot, an admin whose account is gone or shows no name, a handle no admin of that shop has now, and while `reviewer` is null. */
  reviewer_name: string | null
  created_at: string | null
}

export interface TrafficLinesResponse {
  lines: TrafficLine[]
  meta: PageMeta
}

/** The agents list's sort keys: sign-up time (the default), wallet balance, the bot's traffic, or its sales (none counts as 0). */
export type AgentSort = 'joined' | 'balance' | 'traffic' | 'sold'

export interface AgentsResponse {
  agents: AgentRow[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    sort: AgentSort
    dir: SortDirection
  }
}

export interface AgentResponse {
  agent: AgentRow
}

/** A manual adjustment of an agent's traffic (never below zero), with the note for their ledger. */
export interface TrafficAdjustmentRequest {
  /** Gigabytes to add; a negative number (or text after a minus sign) takes them away. */
  gb: AmountInput
  /** The ledger line's note, at most 190 characters; blank for none. */
  note?: string
}

export interface AgentChangedResponse {
  agent: AgentRow
  /** Whether the agent was notified of their new terms; null when the terms did not change (no notice was sent). */
  delivery: Delivery | null
}

/** Where an import stands: `reading` the other bot's data into a staged copy, a step a request; `review`, waiting for the owner's choices; `importing`, writing it into the shop, a step a request; then `done`, `failed` (`error` says why) or `cancelled`. One import at a time is in any of the first three. The staged copy and the uploaded file are deleted once it ends. */
export type ImportPhase = 'reading' | 'review' | 'importing' | 'done' | 'failed' | 'cancelled'

/** The stages an import writes in, in this order: the servers its panels are added as, the customer groups, the customers (with their balances), who brought whom, the plans, the services, the free tests the customers took (`test_usage`, toward their quota here), the discount codes, the gift codes, the required channels, the bank cards, the payment methods, who may or may not use them (`method_rules`), their cashback, the bot's settings, the tutorials, the tickets and the premium emoji. */
export type ImportStage =
  | 'servers'
  | 'groups'
  | 'customers'
  | 'referrals'
  | 'plans'
  | 'services'
  | 'test_usage'
  | 'discount_codes'
  | 'gift_codes'
  | 'channels'
  | 'cards'
  | 'payment_methods'
  | 'method_rules'
  | 'cashback'
  | 'settings'
  | 'tutorials'
  | 'tickets'
  | 'emojis'

/** Why an import did not bring something. Only counted, with no row of its own (the owner's own choice, or nothing to act on): `reseller` (a customer or service of the other bot's reseller bots, not chosen), `panel_skipped` (its panel was left behind, or could not be added), `not_chosen`, `used_up`, `expired`, `ended`, `removed` (an earlier import brought it and the owner deleted it from the shop since: never brought back), `set_already` (a setting the owner had set in the shop already: never overwritten), `method_gone` (a customer's rule or cashback rule whose payment method is not in the shop: it did not come — its own row says why — or was deleted since), `allow_withheld` (an allow-list rule on a card method the import did not make, or while card payments go to support's private chat: an import never opens a method), `no_join_date` (a note, never a problem: only in `ImportProblemsSummary.notes` — a customer brought new whose join day the other bot's data does not hold counts as joined on the day of the import, what a payment method's `min_account_days` reads). Each of the others is a row naming the thing: `unreadable`, `not_telegram` (no valid Telegram id), `no_customer` (a service whose customer did not come), `not_on_panel` (its client is not on the panel), `panel_unreachable` (the panel did not answer: running an import again later picks it up), `no_link` (the panel gives it no subscription link), `kept_already` (the same client is another customer's service in the shop), `server_not_added`, `plan_no_server`, `agents_only_plan`, `code_taken`, `scope_lost`, `multi_use_gift`, `channel_refused`, `card_invalid`, `no_method` (the card-to-card settings, while the shop has no card method for them), `one_customer` (a gift code the other bot kept for one customer), `refused` (the shop's own check of it refused it: its words in `detail`), `failed` (writing it failed unexpectedly: the app's log has it). */
export type ImportProblemReason =
  | 'reseller'
  | 'panel_skipped'
  | 'not_chosen'
  | 'used_up'
  | 'expired'
  | 'ended'
  | 'removed'
  | 'set_already'
  | 'method_gone'
  | 'allow_withheld'
  | 'no_join_date'
  | 'unreadable'
  | 'not_telegram'
  | 'no_customer'
  | 'not_on_panel'
  | 'panel_unreachable'
  | 'no_link'
  | 'kept_already'
  | 'server_not_added'
  | 'plan_no_server'
  | 'agents_only_plan'
  | 'code_taken'
  | 'scope_lost'
  | 'multi_use_gift'
  | 'channel_refused'
  | 'card_invalid'
  | 'no_method'
  | 'one_customer'
  | 'refused'
  | 'failed'

/** How far the current phase is. Reading: no stage, `done` the bytes of the backup file read or the rows of the database staged, `total` the file's size or the rows counted at the start. Importing: the stage it writes, with its records written and their number. `total` is null while it is not known. */
export interface ImportProgress {
  stage: ImportStage | null
  /** The stage in the owner's words («مشتری‌ها»). */
  stage_label: string | null
  done: number
  total: number | null
}

/** How much of each kind the other bot's data holds: its customers, those with a balance (`balances`), its live services and test accounts, plans, discount and gift codes, required channels, bank cards, the customers of its reseller bots (`resellers`), the free tests its customers took (`test_usage`), its payment methods, the customers it kept from a method or let alone use it (`method_rules`), its cashback rules, its settings the shop has a home for, its tutorials, its tickets and its premium emoji. */
export interface ImportSurveyCounts {
  customers: number
  balances: number
  services: number
  tests: number
  plans: number
  discount_codes: number
  gift_codes: number
  channels: number
  cards: number
  resellers: number
  test_usage: number
  payment_methods: number
  method_rules: number
  cashback: number
  settings: number
  tutorials: number
  tickets: number
  emojis: number
}

/** A VPN panel the other bot sold on. Its services are found on the server it maps to by their client names, and adopted as they stand: nothing on the panel changes. Its connection (with its secrets) never leaves the server. */
export interface ImportSurveyPanel {
  /** What the other bot's services name it by: its key in `ImportChoices.panels`. */
  key: string
  name: string
  /** The other bot's word for its kind (`marzban`, `x-ui_single` …), as it is. */
  type: string
  /** The panel's address. */
  url: string | null
  /** The panel connector of this shop that speaks to it (`DriverDescription.key` of `GET /servers/drivers`); null when none does. */
  driver: string | null
  /** Why no connector does, in the owner's words, when `driver` is null. */
  unsupported: string | null
  /** It can be added as a new server of the shop (the choice `add`): a connector speaks to it and the other bot kept its connection. */
  addable: boolean
  /** Its services the import would bring. */
  services: number
  /** A server of the shop with the same connector on the same address (scheme, host and port), which the proposed choices map it to; null for none. */
  suggested_server_id: number | null
}

/** A customer group the other bot's customers would join (its agents', say): the shop's group of that name, or a new one. */
export interface ImportSurveyGroup {
  name: string
  /** A new group pays plans' agent prices («همکار»). */
  agent_pricing: boolean
  customers: number
}

/** An admin of the other bot, whom the import may make an admin of this shop too (`ImportChoices.admins`). */
export interface ImportSurveyAdmin {
  /** The other bot's key for them as a customer. */
  key: string
  telegram_id: number
  /** Telegram handle without "@". */
  username: string | null
  /** Their role there, in its words (`administrator`, `support`). */
  role: string | null
}

/** Something the other bot has that the import does not bring, and how much. */
export interface ImportLeftBehind {
  /** In the owner's words («تاریخچه پرداخت‌ها»). */
  what: string
  count: number
}

/** What the other bot's data holds, for the owner to review before anything is written. */
export interface ImportSurvey {
  /** The other bot's version, when its data tells. */
  version: string | null
  counts: ImportSurveyCounts
  /** The customers' balances together, Toman (debts taken off). */
  balance_total: string
  panels: ImportSurveyPanel[]
  groups: ImportSurveyGroup[]
  admins: ImportSurveyAdmin[]
  /** What the import leaves behind: payment history, the agents' own bots, services on panels no connector speaks to, settings with no home here … */
  left: ImportLeftBehind[]
  /** Worth reading before starting, in the owner's words. */
  warnings: string[]
}

/** Where a panel's services go: `server`, one of the shop's servers with the panel's connector (`server_id`); `add`, the panel added as a new server (an `addable` one alone; refused or out of reach, its services stay behind); `skip`, its services stay behind — the one choice for a panel no connector speaks to. */
export interface ImportPanelChoice {
  action: 'server' | 'add' | 'skip'
  /** The server, for `server`; null otherwise. */
  server_id: number | null
}

/** What an import brings and where each panel's services go, as the owner chose in the review. A customer, a balance or anything else an earlier import brought is recognised and not brought twice. */
export interface ImportChoices {
  /** Each panel with services, by its `ImportSurveyPanel.key`. */
  panels: Record<string, ImportPanelChoice>
  /** Customers' wallet balances, debts too, are credited (once, however often it runs). */
  balances: boolean
  /** Customers banned there are banned here. */
  banned: boolean
  /** Customers' mobile numbers come. */
  phones: boolean
  /** Who brought whom. */
  referrals: boolean
  /** Customers' personal discount percent. */
  discounts: boolean
  /** Customers join the survey's groups (its agents', paying agent prices). */
  groups: boolean
  /** The other bot's admins become admins of this shop. */
  admins: boolean
  /** The customers and services of the other bot's reseller bots come too, as the main shop's. */
  resellers: boolean
  /** Live services come, as they stand on their panels: link, usage and end. */
  services: boolean
  /** Free test accounts come too (with `services`). */
  tests: boolean
  /** The plans and their categories come. */
  plans: boolean
  /** The plans come switched on, sold at once; otherwise off, for the owner to check first. */
  plans_on: boolean
  /** Discount codes still usable come. */
  discount_codes: boolean
  /** Gift codes still usable come, as wallet gift codes (one use each). */
  gift_codes: boolean
  /** The required channels come; the bot must be an admin of each. */
  channels: boolean
  /** The bank cards come, to the shop's card-to-card method. */
  cards: boolean
  /** The payment methods come — online gateways' keys, switched off —, with the customers the other bot kept from a method or let alone use it, and its cashback rules, switched off. */
  payment_methods: boolean
  /** The bot's settings the shop has a home for come, each only while the shop never set it; anything that moves money or gives access comes switched off. */
  settings: boolean
  /** The tutorials come, as «آموزش» guides. */
  tutorials: boolean
  /** The support conversations come, as tickets. */
  tickets: boolean
  /** The premium emoji map comes. */
  emojis: boolean
}

/** What an import did with one kind: rows it created, rows it matched to what the shop already had (`linked`), and things it did not bring (`skipped`: by the owner's choice, or a problem). */
export interface ImportCount {
  created: number
  linked: number
  skipped: number
}

export interface ImportReasonCount {
  reason: ImportProblemReason
  /** The reason in the owner's words. */
  label: string
  count: number
  /** Only counted: `GET /imports/{id}/problems` has no rows of it to list (the owner's own choice, nothing to act on, or a note). */
  counted: boolean
}

/** What an import could not bring, by reason — the counted ones with the rest —, and apart from it the notes on what did come. */
export interface ImportProblemsSummary {
  /** The problems of `by_reason`; never the notes. */
  total: number
  by_reason: ImportReasonCount[]
  /** Notes on what came, never problems nor in `total` — `no_join_date`: customers brought new whose join day the source does not hold (`label` reads after the count: «۱۲ مشتری بدون تاریخ عضویت در منبع؛ …»). */
  notes: ImportReasonCount[]
}

/** An import from another bot, as the owner's page shows it in every phase. */
export interface ImportState {
  /** As used in `/imports/{id}`. */
  id: number
  /** The bot it reads (`DriverDescription.key` of `ImportsResponse.migrators`). */
  migrator: string
  migrator_label: string
  /** How the data arrived: an uploaded backup file, or a connection to the bot's database. */
  source: 'backup' | 'database'
  /** The backup file's name as uploaded; null for a database. */
  file_name: string | null
  phase: ImportPhase
  progress: ImportProgress
  /** The other bot's version, when its data tells. */
  version: string | null
  /** What the data holds, once read; null before. */
  survey: ImportSurvey | null
  /** The owner's choices, once saved; null before. */
  choices: ImportChoices | null
  /** What the review starts from while no choices are saved: each panel to a server of the same connector on the same address, else added when it can be, else left behind; every switch on but `admins`, `resellers`, `plans_on` and `channels`. Null otherwise. */
  proposed: ImportChoices | null
  /** What it did, by kind (customers, balances, groups, servers, plans, categories, services, test_usage, discount_codes, gift_codes, channels, cards, payment_methods, method_rules, cashback, settings, tutorials, tickets, emojis), once it writes; null before. */
  counts: Record<string, ImportCount> | null
  problems: ImportProblemsSummary
  /** Why it failed, in the owner's words; null otherwise. */
  error: string | null
  /** Who started it. */
  reviewer: string | null
  /** When it started writing. */
  started_at: string | null
  finished_at: string | null
  created_at: string | null
  updated_at: string | null
}

export interface ImportResponse {
  import: ImportState
}

/** The import after a step, and whether the step ran. */
export interface ImportStepResponse {
  import: ImportState
  /** False when another step was already on the import (another tab, `import:run`): nothing was done, and asking again at once would only find it busy. True for a step that ran, and for an import not reading or writing, which a step leaves as it is. */
  stepped: boolean
}

/** The owner's «انتقال از ربات دیگر» page. */
export interface ImportsResponse {
  /** The bots an import reads, each with its `mark` and `vendor` (traits). */
  migrators: DriverDescription[]
  /** The import under way; null for none. */
  current: ImportState | null
  /** The latest ten that ended, newest first. */
  history: ImportState[]
  /** The largest backup file this host takes in one upload (PHP's smaller limit); 0 when it does not say. */
  upload_max_bytes: number
}

/** Something an import could not bring, and why. */
export interface ImportProblem {
  /** The kind of thing, as `ImportState.counts` names it (`customers`, `services`, `plans`, `servers`, `discount_codes` …). */
  kind: string
  /** The other bot's key for it. */
  source_key: string
  reason: ImportProblemReason
  /** The reason in the owner's words. */
  label: string
  /** What finds it (a customer's Telegram id, a client's name and panel …) or the panel's own words; null for nothing more. */
  detail: string | null
  created_at: string | null
}

export interface ImportProblemsResponse {
  problems: ImportProblem[]
  /** The rows, on every page. */
  total: number
  page: number
  per_page: number
}

/** The other bot's backup file, as a browser form uploads it, and the bot it is of. */
export interface ImportBackupRequest {
  /** A migrator's key (`ImportsResponse.migrators`). */
  migrator: string
  file: Blob
}

/** A connection to the other bot's MySQL database, and the bot it is of. */
export interface ImportDatabaseRequest {
  /** A migrator's key (`ImportsResponse.migrators`). */
  migrator: string
  /** The database server's name or IP alone (`localhost`). */
  host: string
  /** 1 to 65535; MySQL's own 3306 when left out or blank. */
  port?: WholeNumberInput
  database: string
  username: string
  /** As typed (not trimmed); blank for none. Kept encrypted until the database is read, and never sent back. */
  password?: string
}

/** The owner's choices as the review saves them: a switch left out takes its default (`ImportState.proposed`'s), and every panel with services needs its choice. */
export interface ImportChoicesInput {
  /** Each panel with services, by its `ImportSurveyPanel.key`. */
  panels?: Record<string, ImportPanelChoice>
  /** Customers' wallet balances, debts too, are credited (once, however often it runs). */
  balances?: boolean
  /** Customers banned there are banned here. */
  banned?: boolean
  /** Customers' mobile numbers come. */
  phones?: boolean
  /** Who brought whom. */
  referrals?: boolean
  /** Customers' personal discount percent. */
  discounts?: boolean
  /** Customers join the survey's groups (its agents', paying agent prices). */
  groups?: boolean
  /** The other bot's admins become admins of this shop. */
  admins?: boolean
  /** The customers and services of the other bot's reseller bots come too, as the main shop's. */
  resellers?: boolean
  /** Live services come, as they stand on their panels: link, usage and end. */
  services?: boolean
  /** Free test accounts come too (with `services`). */
  tests?: boolean
  /** The plans and their categories come. */
  plans?: boolean
  /** The plans come switched on, sold at once; otherwise off, for the owner to check first. */
  plans_on?: boolean
  /** Discount codes still usable come. */
  discount_codes?: boolean
  /** Gift codes still usable come, as wallet gift codes (one use each). */
  gift_codes?: boolean
  /** The required channels come; the bot must be an admin of each. */
  channels?: boolean
  /** The bank cards come, to the shop's card-to-card method. */
  cards?: boolean
  /** The payment methods come — online gateways' keys, switched off —, with the customers the other bot kept from a method or let alone use it, and its cashback rules, switched off. */
  payment_methods?: boolean
  /** The bot's settings the shop has a home for come, each only while the shop never set it; anything that moves money or gives access comes switched off. */
  settings?: boolean
  /** The tutorials come, as «آموزش» guides. */
  tutorials?: boolean
  /** The support conversations come, as tickets. */
  tickets?: boolean
  /** The premium emoji map comes. */
  emojis?: boolean
}

export interface ImportChoicesRequest {
  choices: ImportChoicesInput
}

/** The website's settings, as the panel shows them. Secrets are never included, only whether one is stored. */
export interface Website {
  /** When off, the Store API answers 404 for its key. */
  enabled: boolean
  /** The store key, which names the shop in the API's address. Not a secret; a new key ends the old address. */
  key: string
  /** The base address for the site's developer: APP_URL, then /api/store/v1/ and the key. Every endpoint is under it. */
  base_url: string
  /** The site's address, without a trailing slash. Its origin may call the API from a browser. */
  url: string | null
  /** Other origins allowed to call it (scheme://host[:port]), such as a site in development on http://localhost:3000. */
  origins: string[]
  telegram: {
    /** Customers can sign in with Telegram. */
    enabled: boolean
    /** The Client ID @BotFather shows for the site (Bot Settings › Login Widget), as digits; null while none is set. */
    client_id: string | null
    /** The shop's bot's own Telegram id, shown as a hint beside the Client ID; null while unknown. */
    bot_id: number | null
    /** A client secret is stored, so the redirect flow can exchange a code. The popup does not need one. */
    has_secret: boolean
  }
  email: {
    /** Customers can sign up with an email and a password. */
    enabled: boolean
    /** Whether the installation can send email (the owner's «تنظیمات پنل › ایمیل»). Without it, email sign-up cannot be switched on and does not work. */
    mail_ready: boolean
  }
  phone: {
    /** Customers can sign in with a code texted to their mobile. Off by default. */
    enabled: boolean
    /** Whether SMS goes out for this website: `ready`; `not_set_up` — the main shop's, and the owner has not set SMS up («تنظیمات پنل › پیامک»); `not_for_agents` — an agent's, and the owner does not text codes for agents' sites (they pay for every one). Until it is `ready`, sign-in by SMS cannot be switched on and does not work. */
    sms: 'ready' | 'not_set_up' | 'not_for_agents'
  }
  google: {
    /** The site's OAuth client id in Google Cloud (….apps.googleusercontent.com); null when Google sign-in is off. */
    client_id: string | null
  }
  /** The captcha the website's forms use (sign-up, password sign-in, password reset, a code by SMS, reviews, and the site's own forms through the Store API's `POST /captcha/verify`): the chosen driver, every captcha driver with its form, and each driver's stored values or defaults (a secret as a SecretState). */
  captcha: {
    /** The chosen captcha (a CaptchaDriver), or `none`. */
    driver: 'none' | 'turnstile' | 'altcha'
    drivers: DriverDescription[]
    /** Each captcha driver's values, keyed by driver. */
    values: Record<string, DriverValues>
  }
  reviews: {
    /** The website shows approved reviews and accepts new ones (the Store API's `GET` and `POST /reviews`, which answer 404 while off). Guests can write only while a captcha is set. Off by default. */
    enabled: boolean
  }
  /** Access for the shop's admins (customers whose role is admin) to the website's admin API, `/api/store/v1/{store}/admin/*`: the panels' daily-work operations. */
  staff: {
    /** Admins can use the admin API. Off by default. */
    enabled: boolean
    /** Admins must sign in strongly: Telegram, Google, or a password or a code to their mobile with its second step. On by default. */
    strong_sign_in: boolean
    /** What admins may do beyond the daily work, in the grants' order. None by default. */
    grants: StaffGrant[]
  }
}

/** What each grant lets the website's admins do beyond the daily work: `catalog` (plans and categories, and the customer groups: a customer put in a «همکار» group too), `wallet` (credit or debit a customer's wallet), `refunds` (refund a payment, or give money back to the customer's wallet with a service's delete: `refund_amount`), `payments` (reject receipts waiting for review in bulk, and set a customer's rules on the payment methods: `/users/{id}/payment-methods`), `extend` (add days and traffic to a service), `manual_orders` (make an order for a customer by hand, free, from their wallet or paid outside the shop, delivered at once), `delete` (delete a service permanently, or hand it to another customer), `account_security` (turn off a customer's two-factor sign-in, sign them out of every device). */
export type StaffGrant = 'catalog' | 'wallet' | 'refunds' | 'payments' | 'extend' | 'manual_orders' | 'delete' | 'account_security'

export interface WebsiteResponse {
  website: Website
}

/** The shop's Telegram mini app, as the panel shows it. */
export interface MiniAppSettings {
  /** When off, the Store API answers 404 for the mini app's key and the bot shows no button for it. */
  enabled: boolean
  /** Where it opens: APP_URL, then /app/ and its own store key — what @BotFather takes for the bot's Main Mini App. */
  url: string
  /** APP_URL is an https address: Telegram opens nothing else. Off, it cannot be switched on. */
  secure: boolean
  /** The shop's bot; null while its username is unknown. */
  bot: {
    username: string
    url: string
  } | null
  /** The name it shows; null for the shop's (`shop_name`). */
  title: string | null
  /** The shop's own name, which a blank title falls back to. */
  shop_name: string
  /** Its colour, #rrggbb; null for the Telegram client's button colour. */
  accent_color: string | null
  /** It has a logo (`GET /mini-app/logo`). */
  logo: boolean
  /** Which logo it is: another picture has another mark. Null without one, or while its file is gone from the host. */
  logo_mark: string | null
  /** A word to every customer on its home screen; null for none. */
  announcement: string | null
  /** Where the announcement leads; null for nowhere. */
  announcement_url: string | null
  /** It opens full screen on a phone. */
  fullscreen: boolean
  /** It shows the reviews support approved and takes new ones from its customers. */
  reviews_enabled: boolean
  /** The bot's menu button (beside the message box) opens it while it is on. */
  menu_button: boolean
  /** That button's words; null for `menu_button_default`. */
  menu_button_text: string | null
  /** The menu button's words while none are set. */
  menu_button_default: string
}

export interface MiniAppSettingsResponse {
  mini_app: MiniAppSettings
  /** After a save: why the bot's menu button could not be set (Telegram out of reach or refusing; the save stands). Null otherwise. */
  menu_button_error: string | null
}

export interface MiniAppPreviewRequest {
  /** The customer to see the mini app as: one of this shop's, not banned. */
  user_id: number
}

export interface MiniAppPreviewResponse {
  preview: {
    /** The preview session's bearer token (64 hex characters), shown this once: the mini app takes it in its address's fragment as `tgWebAppPreview`. */
    token: string
    /** When the preview ends: 30 minutes after it opened. */
    expires_at: string
    /** The mini app's address on this host, from its root (`/app/{key}/`, under APP_BASE_PATH when the shop is in a folder): the panel opens it beside itself. */
    path: string
  }
}

/** A partial update of the mini app's settings: a field sent changes, one left out keeps its value. Blank text clears its field. */
export interface MiniAppSettingsRequest {
  opened?: OpenedSettings
  /** Switching on needs APP_URL on https. */
  enabled?: boolean
  /** At most 64 characters; blank for the shop's name. */
  title?: string
  /** #rrggbb; blank for the Telegram client's colour. */
  accent_color?: string
  /** At most 500 characters, line breaks kept; blank for none. */
  announcement?: string
  /** An https address, at most 255 characters; blank for none. */
  announcement_url?: string
  fullscreen?: boolean
  reviews_enabled?: boolean
  menu_button?: boolean
  /** At most 32 characters; blank for the default words. */
  menu_button_text?: string
}

/** The mini app's logo, as a browser form uploads it: a PNG, JPEG or WebP (checked by its content), up to 2 MB. */
export interface MiniAppLogoRequest {
  file: Blob
}

/** A partial update of the website's settings; each panel card sends its own fields. Every field is optional: a field sent changes, one left out keeps its value, and an empty object changes nothing. Requirements are checked against the settings as they would be after the change (for example, switched on needs an address, sent now or already stored), with every refusal returned at once under its field. A secret sent blank keeps the stored one; `clear_<secret>` empties it. */
export interface WebsiteRequest {
  opened?: OpenedSettings
  /** Switching on needs an address, sent now or already stored. */
  enabled?: boolean
  /** The site's address: http(s) with a host, no ? or #, at most 255 characters. Blank for none, which is refused while the website is on. */
  url?: string
  /** Other allowed origins: a list, or text as the admin types it (one per line, or comma-separated). At most 10, each http(s) with a host and optionally a port, nothing after it. Empty for none. */
  origins?: string[] | string
  /** Switching on needs a Client ID, sent now or already stored. */
  telegram_login?: boolean
  /** Digits, as @BotFather shows them (Persian digits accepted). Blank for none, which is refused while Telegram sign-in is on. */
  telegram_client_id?: string
  /** Blank: the stored secret stays. */
  telegram_client_secret?: string
  /** True empties the stored secret. */
  clear_telegram_client_secret?: boolean
  /** Customers can sign up with an email. Cannot be switched on while the installation cannot send email. */
  email_signup?: boolean
  /** Customers sign in with a code texted to their mobile. Cannot be switched on while no SMS goes out for the website (`phone.sms`). */
  phone_login?: boolean
  /** The OAuth client id Google Cloud shows (<digits>-<letters and digits>.apps.googleusercontent.com). Blank turns Google sign-in off. */
  google_client_id?: string
  captcha?: WebsiteCaptchaRequest
  /** Whether the website shows approved reviews and accepts new ones. */
  reviews_enabled?: boolean
  /** Whether the shop's admins can use the admin API. */
  staff_enabled?: boolean
  /** Whether admins must sign in strongly: Telegram, Google, or a password or a code to their mobile with its second step (a code by SMS alone is not strong). */
  staff_strong_sign_in?: boolean
  /** The full list of grants beyond the daily work; any grant left out is not given. */
  staff_grants?: StaffGrant[]
}

/** The website's captcha, as its settings card sends it: the driver (`none` for none) and the driver's whole form, validated by the driver. A secret left blank or out keeps the stored one while the driver and the fields it belongs with stay the same; `clear_<name>: true` empties it. Refusals are reported under `captcha.<field>`. One closed shape per driver. */
export type WebsiteCaptchaRequest = WebsiteCaptchaOffRequest | WebsiteTurnstileRequest | WebsiteAltchaRequest

/** No captcha. */
export interface WebsiteCaptchaOffRequest {
  driver: 'none'
}

/** Cloudflare Turnstile: the widget's keys from the Cloudflare dashboard. */
export interface WebsiteTurnstileRequest {
  driver: 'turnstile'
  /** Public; the widget is drawn with it. At most 64 printable Latin characters. */
  site_key: string
  /** Blank: the stored secret stays, as long as the site key stays the same. */
  secret_key?: string
  /** True empties the stored secret. */
  clear_secret_key?: boolean
}

/** ALTCHA: no keys; the shop issues and checks the challenges itself. */
export interface WebsiteAltchaRequest {
  driver: 'altcha'
}

/** How the shop shows a price in the mini app and on websites (its «نمایش قیمت» › «مینی‌اپ و وب‌سایت»): the amounts the API gives are whole Toman; show one as the shop does — (1) the Toman rounded to whole, half away from zero; (2) × 10 when `currency` is `rial`; (3) the last `zeros` digits split off as a fraction after «٫», its trailing zeros dropped (no rounding: 880500 with 3 zeros is «۸۸۰٫۵»); (4) Persian digits, the whole part grouped by three with «٬»; (5) a leading «-» below zero (never «-۰»); (6) then a space and `unit` when it is not blank — a unit with a Latin letter isolated (U+2068 … U+2069) so it keeps its place in right-to-left text. An amount the customer must pay exactly (a card-to-card sum, a gateway's) is better shown whole. What a customer types is read in the same unit: a bare number, or one followed by `unit`, × 10^zeros (÷ 10 for Rial); «هزار»/«میلیون» count as themselves; «تومان» or «ریال» after a number, when it is not `unit`, means exactly that currency — send the API whole Toman, and show the full Toman before money moves when the display is not plain full Toman. */
export interface PriceDisplay {
  /** What a number shown counts before zeros are dropped: Toman, or Rial (ten to the Toman). */
  currency: 'toman' | 'rial'
  /** How many trailing zeros are dropped: 3 shows 880000 Toman as «۸۸۰». */
  zeros: number
  /** The words after the number («تومان», «ت», «هزار تومان», «T»), at most 16 characters; blank for the number alone. */
  unit: string
}

/** The Store API's `GET /`: the shop's public profile, which a website or the mini app asks for first. */
export interface StoreResponse {
  shop: {
    /** The main shop's name (APP_NAME); for an agent's shop, their bot's title (else its username). */
    name: string
    price_display: PriceDisplay
    /** Whether the shop takes orders now: its bot is switched on, and — an agent's shop — the main shop has not suspended its selling. When false, purchases, renewals, extras and top-ups are refused (503) — receipts too while the bot is off, but not while the selling is suspended (an order made before is still paid) —, and while the selling is suspended a renewal's preview and a discount code's check for a renewal or an extra are a 422 on `status`; the catalogue can still be read (an agent's suspended shop offers no plan) and customers can still sign in. */
    taking_orders: boolean
    /** Whether the shop's bot asks every customer to share their own phone number first («تایید شماره»), before it serves them anything at all. A Telegram customer without one (`GET /me`'s `phone` null) shares it from the mini app with Telegram's `requestContact`, which sends their contact to the bot; until then the mini app takes no order, gift code or service added by its link from them (422 on `status`). Never asked of a customer support excused from it (`GET /me`'s `phone_exempt`). */
    phone_required: boolean
    /** Where the shop's bot asks a customer's number only at the moments it chose, instead of before everything: those moments, in this order — a purchase (a service built too), a renewal (extra traffic, time or devices too), a free test, a card-to-card payment (whatever it pays for, a wallet top-up too). Through the mini app such an order — and through either key a free test, at `test` — is refused from a customer without their number (422 on `status`); nothing else waits for it, and the number is shared as with `phone_required`. Empty while the number is asked before everything (`phone_required`) or not at all. */
    phone_moments: PhoneMoment[]
    /** While the shop asks numbers (`phone_required` or `phone_moments`): only Iranian numbers (+98) count. Another country's is refused when shared, and a customer whose number on file is one (`GET /me`'s `phone`) is asked again, as one with none. */
    phone_iran_only: boolean
    /** Whether a card-to-card payment is confirmed by itself from the bank's SMS («تایید خودکار واریز»): the customer transfers the exact sum it asks (its last digits are its own) and needs send no receipt. The checkout's `transfer.auto_confirmed` says the same of one payment. */
    card_auto_confirmed: boolean
    /** Whether a customer can add a service to their account by its link now (`POST /subscriptions/claim`, «افزودن سرویس با لینک»): the main shop's alone, while its admin switches it on (off by default). Always false in an agent's shop. */
    service_claims: boolean
    /** Whether a customer can hand one of their services to another customer of the shop now (`POST /subscriptions/{id}/transfer`, «انتقال سرویس»): while the shop's admin switches it on (off by default), in any shop. */
    service_transfers: boolean
    /** Whether a customer can build a service of the traffic and days they choose now («سرویس دلخواه», `GET /custom-services`): the main shop's alone, while its admin switches it on (off by default), both price lists sell and one of its servers can take a new client. Always false in an agent's shop. */
    custom_services: boolean
    /** The ways a buyer may name their new service (`name_mode` of `POST /orders`), `sequential` (the shop's pattern) first and always; `random` and `custom` while the shop's admin offers them. Just `sequential`: ask nothing. */
    name_modes: ClientNameMode[]
    /** Which of the shop's programs run now, as its bot shows their buttons: free test accounts (`GET /test-account`), the lucky wheel (`GET /wheel`), the nightly draw (`GET /lottery`), gift codes (`POST /gift-codes/redeem`), loyalty tiers (the shop has at least one: `GET /me`'s `loyalty`), cashback, money sent to another customer (`POST /wallet/transfer`) — and, this door's own, the reviews. The wheel, the draw, loyalty tiers and cashback never reach a customer whose `GET /me` `perks` is false. */
    programs: {
      test_accounts: boolean
      wheel: boolean
      lottery: boolean
      gift_codes: boolean
      loyalty: boolean
      cashback: boolean
      wallet_transfers: boolean
      /** Whether this door shows the reviews support approved and takes new ones (`GET` and `POST /reviews`): the website's switch through its key, the mini app's through its own. */
      reviews: boolean
    }
    /** The shop's Telegram bot; null while its username is unknown. */
    bot: {
      /** Without the @. */
      username: string
      /** https://t.me/ and the username. */
      url: string
    } | null
  }
  /** How to reach support: the bot's «پشتیبانی» contact as a link (an @handle's t.me address, a web address, or a tel: number). Null when none is set or it is not a link. */
  support: {
    url: string
  } | null
  sign_in: {
    /** Telegram sign-in while it is on; null when it is off. */
    telegram: {
      /** The Client ID for the site's sign-in (telegram-login.js's client_id). */
      client_id: string
      /** The redirect flow is also available (a client secret is stored), so `POST /auth/telegram/authorize` works. */
      redirect: boolean
    } | null
    /** Google sign-in while it is on; null when it is off. */
    google: {
      /** The OAuth client id for the site's sign-in (Google Identity Services' client_id). */
      client_id: string
    } | null
    /** Email sign-up is on and the shop can send email (so the codes reach the customer). Customers who already signed up can sign in with their password either way. */
    email: boolean
    /** Sign-in by SMS is on (`POST /auth/phone`): the website's switch, and SMS goes out for it — the installation sends it, and an agent's site only while the owner lets it. Draw the mobile number form only while true. */
    phone: boolean
    /** True through the mini app's key: its customers sign in by the launch data Telegram hands the app (`POST /auth/mini-app`), and the website's ways in above are all off there. False through a website's key. */
    mini_app: boolean
  }
  /** The website's captcha, for drawing the widget; null when none is set. Sign-up, password sign-in, password reset and reviews send its token in `captcha`, solved for the operation's action (`x-captcha`: Turnstile's data-action, or ALTCHA's challenge requested with ?action=). For the site's own forms, its backend checks the token with `POST /captcha/verify`. */
  captcha: {
    driver: CaptchaDriver
    /** The widget's public key (Turnstile's site key); null for ALTCHA, which has none. */
    site_key: string | null
    /** Where the widget fetches its challenge: ALTCHA's challengeurl (`GET /captcha/challenge`, with ?action= naming the form's action). Null for Turnstile, which makes its own. */
    challenge_url: string | null
  } | null
  /** The referral program's terms: a new customer who signs in with an invite code (`referral_code`) earns the code's owner a share of their payments. */
  referral: {
    enabled: boolean
    /** The share of a referred customer's payment, in percent. */
    rate: number
    /** Only each referred customer's first payment earns a share. */
    first_only: boolean
  }
  /** Through the mini app's key: how it looks and its announcement, as the shop set them. Null through a website's key. */
  app: {
    /** The name it shows: the one the shop set, else the shop's name. */
    title: string
    /** Its colour, #rrggbb; null for the Telegram client's own button colour. */
    accent_color: string | null
    /** Its logo's address (`GET /app/logo`); null while it has none. */
    logo_url: string | null
    /** A word to every customer on its home screen; null for none. */
    announcement: {
      /** Plain text with line breaks kept, at most 500 characters. */
      text: string
      /** Where it leads (an https address); null for nowhere. */
      url: string | null
    } | null
    /** Whether it opens full screen on a phone. */
    fullscreen: boolean
    /** The shop's time zone (APP_TIMEZONE, such as Asia/Tehran), which it shows every date in. */
    time_zone: string
  } | null
}

/** A captcha a website can use: `turnstile`, Cloudflare Turnstile (its widget is drawn with the site key and its token is checked with Cloudflare); or `altcha`, ALTCHA (open source, with no third party and no keys: the visitor's browser solves a challenge the shop issues and checks itself). */
export type CaptchaDriver = 'turnstile' | 'altcha'

/** The action a captcha widget names for a form: the shop's `sign_up`, `sign_in`, `password_reset`, `phone_sign_in` and `review` (each operation's `x-captcha`), or the site's own (such as `contact`). A token solved for one action does not pass a form of another. 1 to 32 of A-Z, a-z, 0-9, - and _ (Turnstile's data-action). */
export type CaptchaAction = string

/** An ALTCHA challenge, in the widget's own format: a salt that carries its expiry (and the requested action), the SHA-256 of the salt plus a number up to `maxnumber`, and the shop's signature. The widget finds the number and gives the form the payload (base64 JSON), which the form sends as `captcha`. */
export interface StoreCaptchaChallengeResponse {
  algorithm: 'SHA-256'
  challenge: string
  maxnumber: number
  salt: string
  signature: string
}

/** A captcha token from one of the site's own forms, which the site's backend asks the shop to check, as the visitor's browser sent it. */
export interface StoreCaptchaVerifyRequest {
  /** The token the widget gave the form: Turnstile's cf-turnstile-response, or ALTCHA's payload. At most 4096 characters. */
  token: string
  action?: CaptchaAction
  /** The visitor's IPv4 or IPv6 address, as the site's backend saw it. Refused tokens then count against the visitor's network instead of the backend's (which all visitors share); it is also passed to the captcha provider (Turnstile's remoteip). Optional: when blank or left out, the backend's own network is counted. */
  remoteip?: string
}

/** The result of a token check: whether it passed, the action and host it was solved for (as far as the captcha reports), when it was checked, and why it failed. */
export interface StoreCaptchaVerdict {
  passed: boolean
  /** The action it was solved for, as the widget named it; null for none. */
  action: string | null
  /** The host it was solved on (Turnstile reports it); null when the captcha does not report it (ALTCHA). */
  hostname: string | null
  verified_at: string
  /** Why it failed; empty when it passed. `hostname-mismatch` (not solved on one of the website's hosts: its address and origins), `action-mismatch` (solved for another action than `action`), `timeout-or-duplicate` (expired, or already used), `invalid-input-response` (not a valid token, or tampered with), `missing-input-response`, and Cloudflare's own error codes. */
  reasons: string[]
}

export interface StoreNonceResponse {
  /** Pass it to the provider's sign-in (telegram-login.js's nonce), then send it back once, with the id_token. */
  nonce: string
  /** Seconds until it expires. */
  expires_in: number
}

/** Start a redirect sign-in in this browser: where Telegram sends the browser back (with the code and state), and the PKCE challenge of the verifier the site made and keeps (in sessionStorage). The shop keeps no verifier, so a code and state brought back to another browser sign nobody in. */
export interface StoreTelegramAuthorizeRequest {
  /** An http(s) address on the website's origin or one of its listed origins, without #. */
  redirect_uri: string
  /** S256: the SHA-256 of the verifier (43 to 128 random characters of A-Z, a-z, 0-9 and -._~), in base64url without padding. */
  code_challenge: string
}

export interface StoreAuthorizeResponse {
  /** Telegram's authorization address to send the browser to, with client_id, redirect_uri, scope, state, the PKCE challenge (S256) and a nonce. */
  url: string
}

/** A Telegram sign-in: the popup's id_token with its nonce, or the redirect's code with its state and verifier. */
export type StoreTelegramSignInRequest = StoreTelegramPopupRequest | StoreTelegramCodeRequest

export interface StoreTelegramPopupRequest {
  /** The id_token telegram-login.js gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce` that the popup was opened with. */
  nonce: string
  /** The invite code the visitor came with: a new customer becomes its owner's referral. Ignored for an existing customer. */
  referral_code?: string
}

export interface StoreTelegramCodeRequest {
  /** The code Telegram sent the browser back with. */
  code: string
  /** The state it came back with, from `POST /auth/telegram/authorize` (a signed-in customer's state signs nobody in). */
  state: string
  /** The PKCE verifier this browser made and kept when it started the sign-in, whose challenge it sent. Any other verifier signs nobody in. */
  code_verifier: string
  /** The invite code the visitor came with: a new customer becomes its owner's referral. Ignored for an existing customer. */
  referral_code?: string
}

/** A Google sign-in: the id_token Google Identity Services gave the page (its `credential`), with the nonce it was requested with. */
export interface StoreGoogleSignInRequest {
  /** The id_token Google gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce` that the sign-in was requested with. */
  nonce: string
  /** The invite code the visitor came with: a new customer becomes its owner's referral. Ignored for an existing customer. */
  referral_code?: string
}

/** The first step of signing up. Every refusal is returned at once, under its field. */
export interface StoreRegisterRequest {
  /** 1 to 64 characters. */
  first_name: string
  /** At most 64 characters; blank for none. */
  last_name?: string
  /** An email address, at most 191 characters; stored in lower case. */
  email: string
  /** At least 8 characters and at most 72 bytes (a Persian letter is two bytes), taken exactly as typed, spaces included. */
  password: string
  /** The invite code the visitor came with: a new customer becomes its owner's referral. Ignored for an existing customer. */
  referral_code?: string
  /** The captcha widget's token, while the website uses a captcha (`GET /` says which and how to draw it), solved for the operation's action (its `x-captcha`). */
  captcha?: string
}

/** The last step of signing up: the emailed code. */
export interface StoreVerifyRequest {
  email: string
  /** Six digits (Persian digits accepted). */
  code: string
}

export interface StoreLoginRequest {
  email: string
  password: string
  /** The captcha widget's token, while the website uses a captcha (`GET /` says which and how to draw it), solved for the operation's action (its `x-captcha`). */
  captcha?: string
}

export interface StoreForgotRequest {
  email: string
  /** The captcha widget's token, while the website uses a captcha (`GET /` says which and how to draw it), solved for the operation's action (its `x-captcha`). */
  captcha?: string
}

export interface StoreResetRequest {
  email: string
  /** The six-digit emailed code (Persian digits accepted). */
  code: string
  /** The new password: at least 8 characters and at most 72 bytes. */
  password: string
}

export interface StoreCodeSentResponse {
  /** Seconds until the code expires (it allows five tries). */
  expires_in: number
}

export interface StoreSmsSentResponse {
  /** The code went to the provider (always true: a code that did not go is a 502). */
  sent: true
  /** Seconds until the code expires (5 minutes; it allows five tries). */
  expires_in: number
  /** Seconds before the same number may be texted another code (60): the site's resend timer. Asked sooner, a 429 with `Retry-After`. */
  resend_in: number
}

/** The first step of a sign-in by SMS. */
export interface StorePhoneRequest {
  /** An Iranian mobile number as the customer types it: 09121234567, 9121234567, +989121234567 or 00989121234567, Persian or Arabic digits, spaces and dashes accepted. Kept in E.164 (+989121234567). */
  phone: string
  /** The captcha widget's token, while the website uses a captcha (`GET /` says which and how to draw it), solved for the operation's action (its `x-captcha`). */
  captcha?: string
}

/** The last step of a sign-in by SMS: the texted code. */
export interface StorePhoneVerifyRequest {
  /** An Iranian mobile number as the customer types it: 09121234567, 9121234567, +989121234567 or 00989121234567, Persian or Arabic digits, spaces and dashes accepted. Kept in E.164 (+989121234567). */
  phone: string
  /** The six-digit texted code (Persian digits accepted). */
  code: string
  /** The invite code the visitor came with: a new customer becomes its owner's referral. Ignored for an existing customer. */
  referral_code?: string
}

export interface StoreSignInResponse {
  /** The customer's bearer token for this device, shown only this once. The site keeps it and sends it as `Authorization: Bearer …`. */
  token: string
  customer: StoreCustomer
  /** Only after a sign-in by SMS (`POST /auth/phone/verify`, or its second step): another account of the shop holds the number too, and the code proved it for both. Show that account and ask whether it is the customer's too; `POST /me/merge` with the new bearer token takes the offer. Absent otherwise. */
  merge?: StoreMergeOffer
}

/** The signed-in customer's account. */
export interface StoreCustomer {
  id: number
  first_name: string | null
  last_name: string | null
  /** Their Telegram account: its numeric id and handle (without the @; null if none). Null for a customer who signed up on the website. */
  telegram: {
    id: number
    username: string | null
  } | null
  /** Their verified email (confirmed with an emailed code, or vouched for by Google); null if none. */
  email: string | null
  /** They can sign in with a Google account. */
  google: boolean
  /** They can sign in with their email and a password. */
  has_password: boolean
  /** Password sign-in also asks for their authenticator app's code (or a recovery code). */
  two_factor: boolean
  /** Their verified mobile number in E.164 form (+98912…): the one they shared with the bot, or proved by a texted code on the website. While the website signs in by SMS it is a way in; null if none. */
  phone: string | null
  /** The shop's phone rule never asks them for their number (`shop.phone_required`, `shop.phone_moments`), through either key: support excused them, or they are a bot admin. */
  phone_exempt: boolean
  /** Their wallet balance in Toman, as a decimal string ('120000.00'). Below zero is a debt: an agent's credit in use, or support's debit by hand. */
  balance: string
  /** When they became a customer of the shop. */
  created_at: string | null
}

export interface StoreMeResponse {
  customer: StoreCustomer
}

/** The answer of `GET /me` and `PATCH /me`: the account, whether the shop takes the number on file, the unread notification count (for a bell icon), what the admin API allows them (for an admin of the shop), whether the customers' perks reach them, their loyalty standing, and this session. */
export interface StoreAccountResponse {
  customer: StoreCustomer
  /** The number on file (`customer.phone`) is one the shop's phone rule does not take now — another country's, while `shop.phone_iran_only`: ask for another, as of a customer with none. False with no number, and for a customer the rule never asks. */
  phone_refused: boolean
  /** How many of their notifications are unread (`GET /notifications`). */
  unread_notifications: number
  /** Whether the customers' perks reach them. False while «همکارها فقط با قیمت همکاری» is on and they pay agent prices (an agent, or in a group with agent prices): whatever they buy, no sale (`GET /sales` lists none), loyalty tier, discount code (`POST /discount-codes/check` and the checkouts refuse one with a 422), first-purchase price, gifts with a purchase or a renewal (`gifts` lists none), cashback, lucky wheel (`GET /wheel` is a 422) or nightly draw; a plan's agent price where it has one, the regular price elsewhere; their own discount stays. Hide the code field, the wheel, the draw and cashback while it is false. */
  perks: boolean
  /** Null for a customer who is not an admin of the shop, while the website lets no admins in, through the mini app's key (it has no admin API), and for a session the mini app signed in (`session.method` mini_app), which the admin API refuses through the website's key too. */
  staff: StoreStaff | null
  /** Their loyalty tier («سطح وفاداری»), what they spent and the next tier. The tier's discount applies at checkout and its cashback adds to the shop's. In a shop with no tiers, and for a customer the perks do not reach (`perks` false), `tier` and `next` are null. */
  loyalty: LoyaltyStanding
  /** This session: how it was signed in, whether the mini app keeps a fingerprint secret for it (`PUT /me/biometric`), and until when it counts as recently signed in. */
  session: {
    /** How it was signed in, or the stronger way proven on it since (never on an account that holds a role in running the shop): `phone` a code by SMS alone, `phone_2fa` and `password_2fa` with the authenticator app's code. `preview`: a panel's look at the mini app as this customer (`POST /api/{panel}/mini-app/preview`) — read only, through the mini app's key alone, for 30 minutes. */
    method: 'telegram' | 'mini_app' | 'google' | 'phone' | 'phone_2fa' | 'password' | 'password_2fa' | 'preview'
    /** A fingerprint secret is kept for it: `POST /me/reauthenticate` with `biometric` can prove a way in again. */
    biometric: boolean
    /** Until when it counts as recently signed in — what changing how the account signs in, handing a service or money to another customer, and setting a fingerprint secret need. Null: prove a way in again first (`POST /me/reauthenticate`). */
    recent_until: string | null
  }
}

/** What the website's admin API (`/admin/*`, the panel operations marked `x-staff`) allows this customer as an admin of the shop. */
export interface StoreStaff {
  /** What the website lets admins do beyond the daily work. An operation that needs a grant works only while the grant is listed here. */
  grants: StaffGrant[]
  /** The website requires admins to sign in strongly: Telegram, Google, or a password or a code to their mobile with its second step. */
  strong_sign_in: boolean
  /** This session was signed in strongly. False: the admin signs in anew by a strong way; `POST /me/reauthenticate` does not change it. */
  signed_in_strongly: boolean
  /** Until when this session may use the admin API at all: 12 hours after a way in was last proven on it. Null: prove a way in again first (`POST /me/reauthenticate`). */
  signed_in_until: string | null
  /** Until when this session's sign-in counts as recent, which granted operations and payment approval (`x-staff-recent`) also need. Null: prove a way in again first (`POST /me/reauthenticate`). */
  recent_until: string | null
}

/** A device the customer is signed in on. */
export interface StoreSession {
  id: number
  /** The device as its browser describes it, in words: «Chrome در Windows». */
  device: string | null
  /** The IP address it signed in from. */
  ip: string | null
  /** When it signed in. */
  created_at: string | null
  /** Its last request (updated every few minutes, not on every request). */
  last_used_at: string | null
  /** The session this request was made with. */
  current: boolean
}

export interface StoreSessionsResponse {
  sessions: StoreSession[]
}

/** The first step is right — the password, or the code texted by SMS —, but the account needs a second step: the challenge to send with the code (`POST /auth/login/2fa`). No session is opened yet. */
export interface StoreTwoFactorResponse {
  two_factor: {
    /** Send it back with the code; it allows five wrong codes. */
    challenge: string
    /** Seconds until it expires. */
    expires_in: number
  }
}

/** The second step of a password sign-in, or of a sign-in by SMS. */
export interface StoreTwoFactorRequest {
  /** The challenge from `POST /auth/login` (or `/auth/password/reset`, `/auth/phone/verify`). */
  challenge: string
  /** The current six-digit code from the account's authenticator app (Persian digits and spaces accepted), or one of its recovery codes (any case, dashes and spaces accepted). */
  code: string
}

/** The customer's names. Only the fields sent change. An account with Telegram takes its names from Telegram and cannot change them. */
export interface StoreProfileRequest {
  /** 1 to 64 characters. */
  first_name?: string
  /** At most 64 characters; blank for none. */
  last_name?: string
}

export interface StorePasswordRequest {
  /** The current password; required when the account has one. */
  current_password?: string
  /** The new password: at least 8 characters and at most 72 bytes (a Persian letter is two bytes), taken exactly as typed. */
  password: string
}

/** A new secret for the customer's authenticator app, waiting for the app's first code. */
export interface StoreTwoFactorSetupResponse {
  /** Base32 (160 bits), for typing into the app by hand. */
  secret: string
  /** The otpauth:// address for the app, as a QR code or a link on the phone. Its issuer is the shop's name and its account name is the email. */
  uri: string
}

export interface StoreTwoFactorEnableRequest {
  /** The app's current six-digit code for the secret from `POST /me/2fa/setup` (Persian digits accepted). */
  code: string
}

/** Two-factor sign-in is on. Its recovery codes, each usable once instead of the app's code, are shown only this once (the shop stores only their hashes). */
export interface StoreRecoveryCodesResponse {
  /** Ten codes, each 10 upper-case letters and digits without look-alikes (no 0/O, 1/I/L). */
  recovery_codes: string[]
}

export interface StoreTwoFactorDisableRequest {
  /** The account's password. */
  password: string
}

/** Proof of a Telegram account, as for a sign-in: the popup's id_token with its nonce, or the redirect's code with its state and verifier. */
export type StoreTelegramLinkRequest = StoreTelegramLinkPopupRequest | StoreTelegramLinkCodeRequest

export interface StoreTelegramLinkPopupRequest {
  /** The id_token telegram-login.js gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce` that the popup was opened with. */
  nonce: string
}

export interface StoreTelegramLinkCodeRequest {
  /** The code Telegram sent the browser back with. */
  code: string
  /** The state it came back with, from `POST /me/telegram/authorize` for this customer (a sign-in's or another customer's state proves nothing). */
  state: string
  /** The PKCE verifier this browser made and kept when it started the sign-in, whose challenge it sent. Any other verifier signs nobody in. */
  code_verifier: string
}

/** Proof of a Google account, as for a sign-in: the id_token Google Identity Services gave the page, with the nonce it was requested with. */
export interface StoreGoogleLinkRequest {
  /** The id_token Google gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce`. */
  nonce: string
}

/** An email to add to the account, with the password to sign in with. Every refusal is returned at once, under its field. */
export interface StoreEmailLinkRequest {
  /** An email address, at most 191 characters; stored in lower case. */
  email: string
  /** At least 8 characters and at most 72 bytes, taken exactly as typed. */
  password: string
}

export interface StoreEmailLinkVerifyRequest {
  email: string
  /** The six-digit emailed code (Persian digits accepted). */
  code: string
}

/** A mobile number to add to the account. */
export interface StorePhoneLinkRequest {
  /** An Iranian mobile number as the customer types it: 09121234567, 9121234567, +989121234567 or 00989121234567, Persian or Arabic digits, spaces and dashes accepted. Kept in E.164 (+989121234567). */
  phone: string
}

export interface StorePhoneLinkVerifyRequest {
  /** An Iranian mobile number as the customer types it: 09121234567, 9121234567, +989121234567 or 00989121234567, Persian or Arabic digits, spaces and dashes accepted. Kept in E.164 (+989121234567). */
  phone: string
  /** The six-digit texted code (Persian digits accepted). */
  code: string
}

/** A way to sign in: a Telegram account, a Google account, an email (with its password), or a mobile number (a code by SMS). */
export type StoreIdentityKind = 'telegram' | 'google' | 'email' | 'phone'

/** The way in being added belongs to another account of the shop. Shows that account (so the customer can confirm it is theirs too), which of the two would remain, and the ticket that merges them (`POST /me/merge`). */
export interface StoreMergeOfferResponse {
  merge: StoreMergeOffer
}

/** A merge offered: the other account, which of the two would remain, and the ticket that merges them (`POST /me/merge`). */
export interface StoreMergeOffer {
  /** The merge ticket, usable once and only by this account. */
  token: string
  /** Seconds until it expires. */
  expires_in: number
  /** The other account. */
  account: {
    /** "first last"; null if none. */
    name: string | null
    /** When it became a customer of the shop. */
    created_at: string | null
    /** Its active services. */
    services: number
    orders: number
    /** Its wallet balance, in Toman. */
    balance: string
    /** It can sign in with Telegram. */
    telegram: boolean
    /** It can sign in with an email. */
    email: boolean
    /** It can sign in with Google. */
    google: boolean
    /** It has a verified mobile number (which signs in by SMS while the website takes it). */
    phone: boolean
  }
  /** The account that remains, the older one: `this` or the `other`. It takes over everything the other owns, and the other's ways in fill its empty slots. */
  keeps: 'this' | 'other'
}

export interface StoreMergeRequest {
  /** The ticket from the merge offer. */
  token: string
}

/** Proof of a way into this account: its password (with the second step's code while two-factor sign-in is on), its Telegram account (popup or redirect), its Google account, or a code texted to its mobile (on a website that signs in by SMS) — or, in the mini app (through its key alone), its launch data (made in the last 15 minutes) or this session's fingerprint secret. */
export type StoreReauthenticateRequest =
  | StoreReauthenticatePasswordRequest
  | StoreReauthenticateTelegramPopupRequest
  | StoreReauthenticateTelegramCodeRequest
  | StoreReauthenticateGoogleRequest
  | StoreReauthenticatePhoneRequest
  | StoreReauthenticateMiniAppRequest
  | StoreReauthenticateBiometricRequest

export interface StoreReauthenticatePhoneRequest {
  method: 'phone'
  /** The six-digit code `POST /me/reauthenticate/phone` texted to the account's mobile for this session (Persian digits accepted). */
  code: string
}

export interface StoreReauthenticateMiniAppRequest {
  method: 'mini_app'
  /** `Telegram.WebApp.initData` of the mini app's launch, made at most 15 minutes ago; the session counts as signed in from when it was made. Older: open the mini app again, or prove the fingerprint secret. */
  init_data: string
}

export interface StoreReauthenticateBiometricRequest {
  method: 'biometric'
  /** The secret `PUT /me/biometric` gave this session, as Telegram's `BiometricManager.authenticate` hands it back once the fingerprint or face matched. */
  token: string
}

export interface StoreMiniAppSignInRequest {
  /** `Telegram.WebApp.initData`, exactly as Telegram handed it to the app. */
  init_data: string
  /** A new customer's invite code: what follows `ref_` in the start parameter a referral link opened the app with (`initDataUnsafe.start_param`). Ignored for a customer who already has an account. */
  referral_code?: string
}

export interface StoreBiometricResponse {
  /** The secret for `BiometricManager.updateBiometricToken`, shown only this once. */
  token: string
}

export interface StoreReauthenticatePasswordRequest {
  method: 'password'
  /** The account's password. */
  password: string
  /** While two-factor sign-in is on: the current six-digit code from the account's authenticator app, or one of its recovery codes (which is used up), as `POST /auth/login/2fa` accepts them. */
  code?: string
}

export interface StoreReauthenticateTelegramPopupRequest {
  method: 'telegram'
  /** The id_token telegram-login.js gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce` that the popup was opened with. */
  nonce: string
}

export interface StoreReauthenticateTelegramCodeRequest {
  method: 'telegram'
  /** The code Telegram sent the browser back with. */
  code: string
  /** The state it came back with, from `POST /me/telegram/authorize` for this customer. */
  state: string
  /** The PKCE verifier this browser made and kept when it started the sign-in, whose challenge it sent. Any other verifier signs nobody in. */
  code_verifier: string
}

export interface StoreReauthenticateGoogleRequest {
  method: 'google'
  /** The id_token Google gave the page. */
  id_token: string
  /** The nonce from `POST /auth/nonce`. */
  nonce: string
}

export interface StoreReauthenticatedResponse {
  /** Seconds this session may change how the account signs in before it must prove a way in again (15 minutes). */
  expires_in: number
}

/** A plan on sale now: what it gives and costs, its category, and the servers a customer can pick today. */
export interface StorePlan {
  id: number
  name: string
  description: string | null
  /** The label its card wears, as the shop set it on the plan; null for none. */
  badge: PlanBadge | null
  /** Toman, as a decimal string ('120000.00'). A `usage` plan's is its one-time creation fee («هزینه ساخت»; '0.00' for none), what `POST /orders` charges — the GB its service uses are paid from the wallet as they are used, at `gb_price`. */
  price: string
  /** The price of a customer's first purchase in the shop («قیمت خرید اول»), in Toman, below `price` ('0.00' makes it free). `POST /orders` charges it while the customer has bought no service. Null when there is none, or (with a customer's token) when that customer has already bought — here, or in the bot the shop was brought from — or goes without the customers' perks (`GET /me` `perks` false). Renewals are at `price`. */
  first_purchase_price: string | null
  /** The price for the shop's agents and members of groups with agent prices («قیمت نماینده»), in Toman, below `price`, for purchases and renewals. Null when there is none, or when the reader is a guest or a customer who gets no agent price. The checkout charges the customer's lowest price. */
  agent_price: string | null
  /** What the reader pays today, in Toman: the lowest price that applies to them (`price`, `first_purchase_price`, `agent_price`) minus their largest automatic discount (`discount`). Equal to `price` when nothing applies. A discount code is applied on top of this at checkout. */
  offer_price: string
  /** The automatic discount in `offer_price`: a sale on the plan, the reader's personal percent or their loyalty tier's, whichever is largest (never two together). Null for none. */
  discount: StorePlanDiscount | null
  /** A note to show at checkout («یادداشت پیش‌فاکتور»: apps it was tested with, a caveat), as plain text the site must escape. Null for none. */
  checkout_note: string | null
  /** Gigabytes, decimals allowed; 0 for unlimited. */
  traffic_gb: number
  /** The term in whole days, rounded up (a 6-hour plan says 1), counted from the first connection; 0 never ends. `duration_hours` is exact. */
  duration_days: number
  /** The term in hours from the first connection (a daily plan's is days × 24); 0 never ends. */
  duration_hours: number
  /** Devices at once; 0 for no limit. */
  devices: number
  billing: PlanBilling
  /** A `usage` plan's price per GB, in Toman: what the customer's wallet pays for each GB its service uses (its price is then a one-time creation fee). Null for a plan by the term. */
  gb_price: string | null
  /** The category it is listed under; null for the group without a category (no category, or a switched-off one). */
  category_id: number | null
  /** The servers a customer can pick today («لوکیشن» in the bot), in the plan's order; at least one. */
  locations: StorePlanLocation[]
  /** The gifts a purchase of it brings the reader now, at `offer_price` («هدیه همراه خرید»), offer by offer: they add up. A guest is read as a newcomer: an offer for a first purchase is among them with `first_purchase`. A gift some locations cannot give names those that do (`location_ids`). A discount code may change them (a gift of a percent of what is paid, one only a paid order gets): its quote (`POST /discount-codes/check`) says them again. Empty for none. */
  gifts: StoreGiftOffer[]
  /** What the customer's price (`offer_price`) comes to in currencies other than Toman where its price is written exactly in them (a plan's own currency and fixed prices, an extras list's or the builder's currency), by code (`USD`, `USDT`…), after the same discounts: a payment method in one of them asks exactly that (`StorePaymentMethod.currency`). Empty for none. */
  priced: Record<string, string>
}

export interface StorePlanLocation {
  id: number
  name: string
  /** What names the gifts a purchase here brings now, at the plan's `offer_price`: send it as `expected_gifts` of `POST /orders` (with a discount code, its quote's `gifts_key` instead), with no gifts too: it is how the order is refused once there are some. Opaque: never read into it, nor make it up. */
  gifts_key: string
}

/** An offer of gifts that comes with an order made now («هدیه همراه خرید»). Only what can really be given is listed. How they go to the order is its `mode`: `all` of `gifts`; the one the customer picks (`choice`: show those the order's location gives, and send the id picked in `gift_picks`; with none sent the `picked` one is given, or the first of those that location gives when it does not give the `picked` one); or one drawn as the order is delivered (`random`, «جعبه شانس»: say what it may be, never which). */
export interface StoreGiftOffer {
  offer_id: number
  /** The offer as the owner named it, for the customer to read. */
  name: string
  mode: GiftMode
  /** It is for a customer's first purchase: an order delivered after another purchase of theirs comes without it (the order itself is delivered all the same). */
  first_purchase: boolean
  /** When the offer ends; null for no end set. */
  ends_at: string | null
  /** Of an offer for early renewals («تمدید زودهنگام»): the last moment the service's renewal gets it, some days before its period in use ends. Null for any other. */
  renew_by: string | null
  /** Its gifts, in the owner's order. */
  gifts: StoreGift[]
}

/** One gift of an offer, worked out for this order: a percent is already the traffic or Toman it comes to. */
export interface StoreGift {
  /** What `gift_picks` picks it by. */
  id: number
  kind: GiftKind
  /** Days, devices, Toman (`wallet`), or a `code`'s Toman — its percent with `percent`. Null for traffic (`traffic_gb`) and a service. */
  amount: string | null
  /** The traffic of a `traffic` gift, in GB; null for another kind. */
  traffic_gb: number | null
  /** A `code`'s `amount` is a percent. */
  percent: boolean
  /** The most Toman a percent `code` takes off; null for no limit, and for another kind. */
  max_amount: string | null
  /** A free `service`'s plan, by its name. */
  plan_name: string | null
  /** How many days a `code` is good for, from when it is given. */
  code_days: number | null
  /** A `code` for the first purchase of a friend of the customer's; false: for their own next order. */
  for_friend: boolean
  /** It in the customer's words, an amount in the shop's `price_display` (`GET /`): «۵ روز زمان اضافه», «۲۰٬۰۰۰ تومان شارژ کیف پول». */
  words: string
  /** Of a `choice` offer: the one the order gets as things are — the one picked where the request says picks, else the first. False for every gift of the other modes. In the catalogue, where the location picked does not give it (`location_ids`), the first of those it gives is. */
  picked: boolean
  /** In the catalogue, the plan's `locations` that give it when not all of them do; null when all do, and wherever one server is meant. */
  location_ids: number[] | null
}

/** How a plan is paid for: `term` («زمانی») — its price buys a period and a quota —, or `usage` («پرداخت به ازای مصرف») — its price is a one-time creation fee, and the customer's wallet pays each GB its service uses at `gb_price`: the service has no traffic limit and no end, is switched off on its panel while the wallet cannot pay and on again after a top-up, and is never renewed nor given extras. */
export type PlanBilling = 'term' | 'usage'

/** The label a plan's card wears in the mini app and on the website: `bestseller` («پرفروش‌ترین»), `recommended` («پیشنهاد ما») or `vip` («VIP»). */
export type PlanBadge = 'bestseller' | 'recommended' | 'vip'

/** A timed sale running now («فروش ویژه»): its name, its percent off, when it ends (null: until support stops it), and what it holds for — its plans (null: every plan) and the kinds of order (null: every kind). */
export interface StoreSale {
  id: number
  /** What the customer reads: «فروش ویژه نوروز». */
  name: string
  percent: number
  ends_at: string | null
  /** The plans on sale now (switched on, not hidden by the owner) that it holds for: those it names and those filed under the categories it names; null for every plan; empty when none of them is on sale now (it may still reach a renewal or an extra of a service on one of its plans). */
  plan_ids: number[] | null
  /** The plan categories it names, as stored — a category deleted since may stay —, whose plans on sale `plan_ids` already lists; null for none. */
  category_ids: number[] | null
  order_types: OwnOrderType[] | null
}

export interface StoreSalesResponse {
  sales: StoreSale[]
}

export interface StoreTutorialResponse {
  /** The tutorial in Telegram's HTML (`<b>`, `<i>`, `<u>`, `<s>`, `<a href>`, `<code>`, `<pre>`, `<blockquote>`, `<tg-spoiler>`, `<tg-emoji>`), as the bot sends it: render only those tags and escape the rest. Above the devices, the intro to them. */
  text: string
  /** The devices under it, in the shop's order: each switched on, with a guide switched on. Show the customer's own device first (by `kind`). Empty: the text alone, as the bot shows it then. */
  platforms: StoreTutorialPlatform[]
}

/** A device under «آموزش» («دستگاه»), with its guides. */
export interface StoreTutorialPlatform {
  id: number
  /** As the bot's button shows it; a plain emoji may lead it («🤖 اندروید»). */
  name: string
  /** The premium emoji the bot draws for the name's leading emoji (Telegram's custom emoji id); a page shows the plain one. Null for none. */
  emoji_id: string | null
  kind: TutorialPlatformKind
  /** Shown above its guides, in Telegram's HTML (render it as `text`); null for none. */
  note: string | null
  /** Its guides switched on, in order: at least one. */
  guides: StoreTutorialGuide[]
}

/** A guide of a device, usually one VPN app. */
export interface StoreTutorialGuide {
  id: number
  /** The app's name (v2rayNG). */
  title: string
  /** Its steps, in Telegram's HTML (render it as `text`); null for none. */
  body: string | null
  /** Where it is installed from, in order, each to open as a link; empty for none. */
  links: TutorialLink[]
  /** The address that hands the app a subscription link («اتصال سریع»), a template to fill in: `{link}` with the service's subscription link as it is, `{link_encoded}` with the link URL-encoded (encodeURIComponent), `{name}` with the service's name URL-encoded; a template that ends in `#{name}` drops that end when the link has a `#` of its own. It starts with the app's own scheme in lower case (`v2rayng:`, `happ:`), never one no VPN app has (javascript, data, vbscript, file, blob, about, view-source, chrome, chrome-extension, edge, microsoft-edge, moz-extension, resource, res, jar, mhtml, mk, its, content, intent, android-app, itms, itms-apps, itms-services, shortcuts, workflow, jnlp, shell, search, search-ms, help, x-man-page, app-settings, prefs, smb, afp, nfs, ftp, ftps, sftp, ssh, telnet, vnc, rdp, mailto, sms, tel, callto, facetime, facetime-audio, sip, webcal, tg, market, a proxy's config (vless, vmess, ss, ssr, trojan, tuic, hysteria, hysteria2, hy2, wireguard, wg, socks, socks4, socks5, juicity, naive, naive+https, naive+quic, anytls, shadowtls, brook, mieru), or any that starts with ms- or x-apple), and its own words hold no other address than the link: open it only at the customer's tap. Null: the app takes no such address, and the link is added in it by hand. */
  import_url: string | null
  /** ⭐ «پیشنهادی»: the one the shop suggests. */
  featured: boolean
  /** Its pictures, videos, GIFs, files and links, in order. */
  media: StoreTutorialMedia[]
}

/** A guide's picture, video, GIF, file or link. */
export interface StoreTutorialMedia {
  id: number
  kind: TutorialMediaKind
  /** A file's absolute address (`GET /tutorial/media/{id}`: a picture for `<img>`, a video for `<video controls playsinline preload="metadata">` — byte ranges are served —, a GIF, a document to download); a link's own address. Null for a file only the bot can send (`in_bot_only`). */
  url: string | null
  /** A link's button text; null for a file. */
  label: string | null
  /** Shown with it, in Telegram's HTML (render it as `text`); null for none. */
  caption: string | null
  /** A file's name, for a download; null for a link, or a file sent to the bot with none. */
  file_name: string | null
  /** A file's type as it is served; null for a link. */
  mime: string | null
  /** A file's size in bytes; null for a link, or while unknown. */
  size: number | null
  /** The file is the bot's alone — sent to the bot and not kept on the host (larger than the 20 MB Telegram hands over, say), or gone from the host while the bot still holds it: say to see it in the bot (`url` is null). False for a link. */
  in_bot_only: boolean
}

export interface StoreTestAccountResponse {
  /** The servers giving a test now, in the shop's order: each one's traffic and term. */
  offers: {
    server: NamedRef
    /** Megabytes; 0 for no limit. */
    traffic_mb: number
    /** Hours; 0 for no limit. */
    duration_hours: number
    /** The hours count from the first connection; false: from when it is taken. */
    on_hold: boolean
  }[]
  /** Why the customer can take none now, as the bot says it (their quota is spent, the day's tests are given out, tests are for newcomers…); null when they can. */
  refusal: string | null
}

export interface StoreTestAccountRequest {
  /** One of `GET /test-account`'s offers. */
  server_id: number
}

/** A slice of the lucky wheel: its words and what kind of prize it is. */
export interface StoreWheelSlice {
  label: string
  kind: WheelPrizeKind
}

export interface StoreWheelResponse {
  /** The enabled slices, in the order the wheel draws them. */
  slices: StoreWheelSlice[]
  /** A spin's cost in Toman, from the wallet; '0.00' for a free one. */
  cost: string
  /** Hours between two spins. */
  cooldown_hours: number
  /** When they may spin next; null: now. */
  next_spin_at: string | null
}

/** What the page a spin is made from showed. */
export interface StoreWheelSpinRequest {
  /** The cost the page showed the customer, in Toman: the `cost` of `GET /wheel` as the API gave it, "10000.00" (read as `expected_amount` of `POST /orders` is). Sent, the wheel turns at that cost alone: another one now is a 409 on `expected_cost` naming it («هزینه هر چرخش تغییر کرده و الان …»), nothing spent — read `GET /wheel` again and show it. Left out, null or blank: at whatever it costs. A 422 for no whole Toman. */
  expected_cost?: AmountInput | null
}

export interface StoreWheelSpinResponse {
  slices: StoreWheelSlice[]
  /** The index in `slices` the wheel stopped at. */
  landed: number
  /** Its prize was given (a «پوچ» slice gives nothing, and says so). */
  given: boolean
  /** The server did not say whether it added the traffic or days, so the prize is being checked: not lost (`given` is false all the same). The spin counts, nothing is refunded, and what is found comes as a notice (`service_granted` or `prize_not_added`). */
  unsure: boolean
  /** What came of it, as the customer reads it: the prize given, nothing won, why it was not given, or that it is being checked. */
  words: string
  /** Why the prize could not be given, or that it is not known (`unsure`); null when it was (or the slice gives nothing). */
  failure: string | null
  /** The spin's cost went back to the wallet: its prize could not be given. */
  refunded: boolean
  /** When they may spin next; null: now (a spin whose prize was not given starts no cooldown). */
  next_spin_at: string | null
  /** Their wallet balance in Toman after the spin. */
  balance: string
}

export interface StoreLotteryResponse {
  /** When the next draw is: the time a draw came due while it is not drawn yet — today's, or just after midnight the day before's —, else the draw time of the next day to come (today's while it is ahead, tomorrow's once today's is drawn). */
  next_draw_at: string
  /** How many customers each draw picks. */
  winners: number
  /** Each winner's prize, as the customer reads it — an amount in the shop's `price_display` (`GET /`): «۵۰٬۰۰۰ تومان شارژ کیف پول», «۵۰ هزار تومان شارژ کیف پول», «۱۰ گیگابایت حجم»; null while none is set. */
  prize: string | null
  /** One entry per customer who bought since the last draw; false: one per paid order. */
  per_buyer: boolean
  /** The customer's entries in the next draw so far: their paid orders since the last draw (at most 1 while `per_buyer`). */
  entries: number
  /** The last draw's winners; null before the first. */
  last_draw: {
    /** When it was drawn (a draw written outside AmoBot without a time: the shop's draw time on its day). */
    drawn_at: string
    winners: {
      /** The winner's first name with the rest hidden: «علی ر***», «کاربر ***». */
      name: string
      /** The winner is this customer. */
      me: boolean
    }[]
  } | null
}

/** The automatic discount on a plan (or on a service's extras: `StoreExtraOffer.discount`) for this reader: its source, its label («فروش ویژه نوروز ۲۰٪», «تخفیف اختصاصی شما ۱۰٪», «سطح طلایی ۵٪»), its percent and, for a sale, when it ends. */
export interface StorePlanDiscount {
  source: 'sale' | 'personal' | 'tier'
  label: string
  percent: number | null
  /** When the sale ends; null for no end, or another source. */
  ends_at: string | null
}

export interface StorePlansResponse {
  /** Every active category in order (empty ones too), then last the plans without a category (or in a switched-off one). A shop without categories has only this last group, or no group when it sells nothing now. */
  groups: {
    /** Null for the group without a category («سایر پلن‌ها» in the bot). */
    category: NamedRef | null
    plans: StorePlan[]
  }[]
}

export interface StorePlanResponse {
  plan: StorePlan
}

export interface StoreStatusResponse {
  servers: {
    id: number
    name: string
    /** It takes new customers now: switched on, able to deliver what it hands customers (its subscription links, its configs, or a username and password), not blocked by its panel, and not full. */
    available: boolean
    /** When the shop last reached it; null if never. */
    checked_at: string | null
  }[]
}

/** `GET /subscriptions/{id}/configs`: the configs the customer opened. */
export interface StoreServiceConfigsResponse {
  /** The config links (vless://, vmess:// …, as its panel gives them, at most 30), in order; a config's name is its `#…` part decoded, or a vmess config's `ps`. */
  configs: string[]
  /** Whether they are the ones inside the service's link (`configs_inside_link`), not ones its server hands over. */
  inside_link: boolean
}

/** One of the customer's services, as last read from its panel (`synced_at`), with what the customer can do with it now. */
export interface StoreSubscription {
  id: number
  /** Its name on the panel ("amir_2", "USER_7"). */
  name: string
  /** The customer's own name for it («نام دلخواه», `PATCH`), shown beside `name` in the bot too; null for none. */
  label: string | null
  status: SubscriptionStatus
  /** A free test account («اکانت تست»), taken here (`POST /test-account`) or in the bot: it has no plan and can be neither renewed nor bought extras (`extras`); the shop may remove it some time after it ends, or some days after it was made while never connected (`removes_at`). */
  is_test: boolean
  /** When the customer added it to their account by its link (`POST /subscriptions/claim`, or in the bot): a service support made on the panel by hand, not sold by the shop. It has no plan until a renewal on a plan the customer picks (`GET …/renewal-plans`; a renewal with a package built leaves it without). Null for every other service. */
  claimed_at: string | null
  /** The plan it was sold or last renewed on; null for a service without one — a test account, a service added by its link (`claimed_at`) or built by the customer (`POST /custom-services/orders`), until a renewal on a plan (a renewal with a package built leaves it null). The shop never deletes a plan a service names. */
  plan: NamedRef | null
  /** The server it is on («لوکیشن» in the bot). */
  server: NamedRef
  /** The subscription link, while its server hands customers one (`delivery` `subscription`, `both` or `subscription_credentials`): one link that carries every config and follows the panel's changes, for the customer to add to their VPN app (`GET …/qr` draws its card). Null when its server hands no link (`delivery` `configs` or `credentials`), when its panel gave none, and once the panel no longer has the service (deleted). */
  link: string | null
  /** The client's config links (vless://, vmess://, trojan://, ss://, hysteria2:// …, as its panel gives them, at most 30), each to add on its own (`GET …/qr?config=N` draws the N-th one's card, from 0); a config's name is its `#…` part decoded, or a vmess config's `ps`. Null when its server hands no configs over (`delivery` other than `configs` or `both`), once the panel no longer has the service, and when they could not be read yet (`POST …/refresh` reads them again: say they are not available now); empty when its panel gave none. */
  configs: string[] | null
  /** Whether the customer can open the service's configs, each with its own link and QR code (`GET …/configs`, `GET …/qr?config=N`): its server hands them over (`configs` above), or the configs inside its link (`configs_inside_link`). */
  configs_offered: boolean
  /** Whether the configs it offers are the ones inside its subscription link — its server hands the link alone, with «کانفیگ‌های داخل لینک» on, on a panel that gives configs, while the service runs. They are not in `configs`: `GET …/configs` reads them from the panel when the customer asks (show a button for it rather than loading them with the page). */
  configs_inside_link: boolean
  /** The username and password to sign in with, while its server hands them over (`delivery` `credentials` or `subscription_credentials`: an SSH or OpenVPN account, an app login), as its panel was last read — show each to copy. Null when its server does not hand them over, once the panel no longer has the service, and while none were read (`POST …/refresh` reads its panel again). */
  credentials: ServiceCredentials | null
  /** What its server hands the customer for it («تحویل سرویس»): the subscription link (`link`), the client's configs each on its own (`configs`), both, the username and password they sign in with (`credentials`), or the link and the username and password. */
  delivery: 'subscription' | 'configs' | 'both' | 'credentials' | 'subscription_credentials'
  traffic: StoreServiceTraffic
  term: StoreServiceTerm
  /** When it ended: its end date passed, its traffic ran out, or its panel no longer has it. Null while it runs, and after its end date until the shop next reads its panel (`term.expires_at` says when). */
  ended_at: string | null
  /** When the shop will remove it by itself — from its panel and from the customer's services —, by the shop's rules now; null when it will not. Set only for a service that ended (or a test account never connected) in a shop that removes such services: renewing it or adding to it before then keeps it, and the moment can move when the shop changes its rules. A moment already past: it goes at the shop's next check (every 15 minutes by default). A service switched off by support, or with an order still open (a renewal waiting for its receipt), is not removed. A service the wallet pays as it is used (`metered`) never ends: it is set while its wallet keeps it switched off (`meter.state` `off_for_balance`) in a shop that deletes such services after some days («حذف سرویس خاموش‌شده»), that many days after the wallet switched it off (`meter.off_at`: a switch-off for the agent's traffic counts from when the wallet became the reason) — none while it is `paused` or switched off by support. A top-up that switches it on again keeps it; past, it goes at the shop's next check of those (every 5 minutes by default). */
  removes_at: string | null
  /** Auto-renewal («تمدید خودکار»): the service is renewed from the wallet before it ends, on its plan at the plan's price. */
  auto_renew: {
    /** The customer's switch. */
    on: boolean
    /** The switch can be turned on (`PATCH`): the service is active, has an end date and still has its plan, and the wallet payment method is on and takes the customer's renewal price (within its least and most amount; a service whose renewal it does not take is renewed by hand). It gates turning it on only: a switch that is on can always be turned off, offered or not. */
    offered: boolean
    /** How many days before its end it is renewed when the switch is on — or, where the shop renews automatically by «ریست زمان» (which throws away the term left), how many days before its end a wallet short of the price is told, the renewal itself made shortly before the end. A shop-wide setting, 1 to 30. */
    days_before: number
  }
  /** The customer can renew it now on its own plan: it is active or ended, its plan still exists and the renewal adds something (in an agent's shop, covered by the agent's traffic) — on a server that sells fixed packages, only while the plan's package there is still sold as the plan's (the renewal buys it again; a package changed or gone on the panel renews nothing). False for a service without a plan, which `picks_plan` covers (on a package server, a plan whose package renews it; never a package built). Whether the shop lets it be renewed yet is `renewal_window`. With `renewable` and `picks_plan` both false but `plan_change` true, its own plan renews it no more and the customer must pick another (`GET …/renewal-plans`). */
  renewable: boolean
  /** The customer can renew it now on what they pick: it has no plan and is no test account (added by its link, `claimed_at`, or built), it is active or ended, and a plan on sale is sold on its server or the shop's builder is offered. List the choices with `GET …/renewal-plans` and send the plan picked as `plan_id` to `…/renewal` — that renewal makes it the service's plan, after which `renewable` is what holds —, or a package built as `gb` and `days`, after which it still picks. */
  picks_plan: boolean
  /** Whether a renewal may put it on another plan: the shop lets customers change plan when they renew («تغییر پلن در تمدید», on by default) and another plan is on sale on its server with the same inbounds as its own plan there (or a server without inbounds). List them with `GET …/renewal-plans` (its own plan first, `current`) and send the one picked as `plan_id` to `…/renewal`; it becomes the service's plan once the renewal is delivered. */
  plan_change: boolean
  /** A renewal already bought whose period has not begun (it runs from `starts_at`, after the period in use): null when none, and for a deleted service. Show it, so the customer does not renew again by mistake — a new renewal replaces it (`replaces` in the renewal preview), and its money is not given back. */
  renewal_ahead: {
    /** When the renewed period begins — the end of the period in use; null while the service waits for its first connection (it begins after the first period, counted from then). */
    starts_at: string | null
    /** How many renewals are ahead (more than one only for ones bought before 0.13.0). */
    count: number
    /** The plan of the latest one; null for a package built. */
    plan_name: string | null
  } | null
  /** Whether the shop lets the customer renew it yet («آستانه مجاز تمدید»), beside `renewable` or `picks_plan`. A shop may hold a running service back until the end of its period in use is a few days away, or until little of that period's traffic is left (a renewal already bought whose period has not begun counts for neither: a new renewal replaces it); an ended service may always be renewed. While closed, the renewal's preview and the renewal are a 422 on `status` saying from when, and the fields say what opens it — any that is set, whichever comes first. Auto-renewal goes by its own days. */
  renewal_window: {
    /** It may be renewed now (as far as the window goes). */
    open: boolean
    /** While closed: the moment its end date comes within the window — that end date less the window's days; with unlimited traffic and no days set, less the shop's percent of its term (the share of the term left at which it opens) —; null otherwise. */
    opens_at: string | null
    /** While closed and its clock waits for its first connection (no end date yet): it opens this many days before the end date it will have — with unlimited traffic and no days set, the shop's percent of its term in whole days, rounded down; null otherwise (a share under a day too). */
    days_before: number | null
    /** While closed: it opens once at most this percent of its traffic is left; null otherwise (unlimited traffic, or the shop holds nothing back by traffic). With no field set, only its end opens it. */
    traffic_percent: number | null
  }
  /** What renewing it early brings now («تمدید زودهنگام», an offer of «هدیه همراه خرید»): the gifts, and the moment by which a renewal still gets them all. Say it on the service's page («اگر تا … تمدید کنید، این هدیه را هم می‌گیرید: …»); the renewal's preview says all that comes with it (`GET …/renewal` `gifts`), and is what its checkout shows. A service without a plan is told only what every plan it may be renewed on brings. Null for none: no such offer, not early enough any more, `renewal_window` closed, or a renewal of it bought already. */
  early_renewal: {
    /** By when it is renewed to get all of them: the soonest of their ends (`renew_by` of each says it too). */
    until: string
    gifts: StoreGiftOffer[]
  } | null
  /** How many devices may use it at once (its IP limit, raised by extra devices); 0 for no limit. */
  devices: number
  /** Whether extra traffic, extra time and extra devices («کاربر اضافه») can be bought for it now (`GET …/extras` gives the amounts and prices). All need the shop to sell them (at its prices or the plan's) and the service to be active or ended (not switched off by support, nor gone from its panel) and not a free test account. Traffic needs a quota and time not run out (a service whose traffic ran out runs again with it). Time needs a term and traffic not run out (a service whose time ran out starts again from its next connection). Devices need a device limit (an unlimited one takes none), neither time nor traffic run out (a renewal then would replace the period they are for at once), and a server whose panel enforces the limit. On a server that sells fixed packages traffic and devices are never sold, and time only where its panel adds days. In an agent's shop, traffic also needs the agent's bot to have traffic left to sell. */
  extras: {
    traffic: boolean
    time: boolean
    devices: boolean
  }
  /** Its link can be changed now (`POST …/rotate-link`): it is active and its server can rotate links (and, `metered`, it is not switched off for the wallet). */
  link_rotation: boolean
  /** A renewal's traffic queued after the current period. Null while none waits for the period's end: nothing renewed ahead, or a renewal whose traffic counted at once (the shop carries unused traffic over, `reset_traffic`, or unlimited traffic) — its device limit may still wait (`next_devices`). */
  next_period: StoreNextPeriod | null
  /** A renewal's device limit queued after the current period: a running service renewed by `extend` or `reset_traffic` keeps the devices it has (extra devices bought included) until the period in use ends, and has the renewal's from then. Null while the limit stays as `devices` says. */
  next_devices: NextDevices | null
  /** «پرداخت به ازای مصرف»: the wallet pays the traffic it uses, per GB (`meter`) — sold on a `usage` plan (PlanBilling). It has no traffic limit and no end (`traffic.limit_bytes` and `term.duration_hours` 0: show `meter` in their place), is switched off on its panel while the wallet cannot pay for it and on again after a top-up, and is never renewed, given extras or handed to another customer: `renewable`, `picks_plan`, `plan_change`, `auto_renew.offered` and `extras` are false for it. Its customer may delete it themselves (`deletable`, `POST …/delete`). */
  metered: boolean
  /** A `metered` service's meter: its state, what it used and cost, its price per GB; null for any other service. */
  meter: StoreServiceMeter | null
  /** Whether the customer may delete it now (`POST …/delete`, «🗑 حذف سرویس»): it is `metered` and no order of it is open (unpaid, being delivered, or failed and waiting for a retry). Always false for any other service — support deletes those. */
  deletable: boolean
  /** Whether it is connected. Only set right after the panel was read (`POST …/refresh`) and still has it; null otherwise. */
  presence: {
    /** Connected right now; null when the panel cannot tell. */
    online: boolean | null
    /** Its last connection; null if never, or when the panel cannot tell. */
    last_online_at: string | null
  } | null
  /** When the panel was last read for it; the numbers are from then. */
  synced_at: string | null
  created_at: string | null
}

/** A service's quota, and how much is used and left, in bytes. */
export interface StoreServiceTraffic {
  /** 0 for unlimited. */
  limit_bytes: number
  used_bytes: number
  /** Null when unlimited. */
  remaining_bytes: number | null
}

/** «پرداخت به ازای مصرف»: the meter of a service the wallet pays as it is used, as the shop last read its panel (`synced_at`; it reads them every minute by default). Each GB it uses is charged to the wallet at `gb_price` — a line of its own in the wallet's history («مصرف سرویس …») every so often, never refused: what is used between two reads may take the wallet below zero, a debt the next top-up pays. Amounts are Toman, shown as every price is (`price_display`). */
export interface StoreServiceMeter {
  /** `running` («روشن») — on, the wallet paying for it; `off_for_balance` («خاموش به‌خاطر موجودی») — switched off on its panel as the wallet pays for it no more: a top-up of at least `resume_amount` switches it on again within a minute or so; `paused` («موقتا خاموش») — switched off while the wallet would pay for it: in an agent's shop out of the agent's traffic, or just topped up — it is switched on again by itself, nothing for the customer to do (no top-up helps); `disabled` («غیرفعال») — switched off by support (`status` `disabled`), whatever the wallet. `status` says first whether the service is still on its panel at all. */
  state: 'running' | 'off_for_balance' | 'paused' | 'disabled'
  /** «مصرف تا الان»: what it used since it was made, in bytes — charged, and not yet (`unbilled_bytes`). Its panel's own count (`traffic.used_bytes`) may differ: it may start afresh, and what it read before the service was made is not this service's. */
  used_bytes: number
  /** Of `used_bytes`, what is not charged yet: it waits for the next charge (at least the shop's least charge, or a day after the last), and less than a Toman of it stays for the one after. */
  unbilled_bytes: number
  /** «هزینه تا الان»: the Toman charged to the wallet for it in all. */
  spent: string
  /** «قیمت هر گیگابایت»: what each GB it uses is charged now, in Toman — its plan's price per GB as last worked out (for a plan priced in another currency, kept as it was while the rate is not usable), else what it was last charged at; null when neither is known (nothing is charged then). */
  gb_price: string | null
  /** Its last charge to the wallet; null for none yet. */
  last_charge: {
    /** Toman. */
    amount: string
    /** The traffic it charged for. */
    bytes: number
    at: string | null
  } | null
  /** Since when it is switched off for the wallet (`off_for_balance` or `paused`); null while it is not. */
  off_at: string | null
  /** About how much more traffic the wallet pays for at `gb_price` before the service is switched off (what the customer's wallet can pay above where the shop stops it, less what all their metered services used and it has not paid yet, at `gb_price`), in bytes; 0 when it pays for none (or `gb_price` is null). The customer's other metered services draw on the same wallet. */
  covered_bytes: number
  /** The wallet pays for less of it than the shop warns at («یادآوری کم شدن موجودی»: so many GB at `gb_price`) — what the bot's low-balance reminder says: show a warning to top up before it goes off. False for one not `running`, and while the shop warns of none. */
  low: boolean
  /** While it is `off_for_balance`: the least top-up, in whole Toman, that switches it on again by itself («با شارژ دست‌کم … خودکار روشن می‌شود») — what takes the wallet past where the shop stops it by its least charge; null in every other state. */
  resume_amount: string | null
}

/** A service's term: its length, when it started and when it ends, or that it waits for the first connection. */
export interface StoreServiceTerm {
  /** The term in whole days, rounded up, counted from the first connection; 0 never ends. `duration_hours` is exact. */
  duration_days: number
  /** The term in hours, counted from the first connection; 0 never ends. */
  duration_hours: number
  /** When the first connection started the term; null until then. */
  starts_at: string | null
  /** Null while it waits for the first connection, or without a term. */
  expires_at: string | null
  /** The term has not started yet; it starts at the first connection. */
  awaits_first_use: boolean
}

/** A renewal queued after the current period (whose unused traffic is not carried over): when the current period ends, and the most traffic left then, in bytes. */
export interface StoreNextPeriod {
  ends_at: string
  bytes: number
}

/** A device limit a renewal queued after the current period: from when (the current period's end) and how many devices at once then. */
export interface NextDevices {
  from: string
  /** 0 for no limit. */
  devices: number
}

export interface StoreSubscriptionsResponse {
  subscriptions: StoreSubscription[]
  meta: PageMeta
}

export interface StoreSubscriptionResponse {
  subscription: StoreSubscription
}

/** Another customer of the shop as this customer can tell them — whom a service («انتقال سرویس») or money («انتقال موجودی») goes, or went, to: their Telegram name and handle, nothing else of their account. */
export interface StoreRecipient {
  /** Their name in Telegram; null when they show none. */
  name: string | null
  /** Their Telegram handle, without the @; null when they have none. */
  username: string | null
}

/** «انتقال سرویس» or «انتقال موجودی»: who the service or the money goes (or went) to. */
export interface StoreTransferRecipientResponse {
  recipient: StoreRecipient
}

/** What to change of the service: its auto-renewal, its own name, or both. */
export interface StoreSubscriptionRequest {
  /** Auto-renewal («تمدید خودکار») on or off. */
  auto_renew?: boolean
  /** The customer's own name for it, at most 32 characters; blank or null for none. */
  label?: string | null
}

/** A service's link, as the customer sent it, to add the service to their account. */
export interface StoreClaimRequest {
  /** A subscription link or one of the service's configs, alone or among other words (its links are read together, five at most). */
  link: string
}

/** A payment attempt for an order. */
export interface StorePayment {
  id: number
  /** The payment method. */
  method: StorePaymentMethod
  status: PaymentStatus
  /** Toman. */
  amount: string
  created_at: string | null
  paid_at: string | null
  /** The receipt the customer sent for it, in the bot or on the website; null if none was sent. */
  receipt: {
    sent_at: string
  } | null
  /** The note on its latest decision, as the bot shows it to the customer: support's (a rejection's reason, or a cancellation or refund note) or the shop's own (the order paid another way, left unpaid, or its service handed to another customer; an online payment whose page closed unpaid, or that came in once its order had closed and went to the wallet; one whose page opens once (Vandar) replaced by a new one for the order — «صفحه تازه‌ای برای این سفارش باز شد؛ …»: paid on it after all, it is settled once its gateway confirms it, else the gateway gives the money back —; for one held for support, whatever its status, that it is with support and not to be paid again — or, its gateway handing the money back, that the money is on its way back — in place of the shop's words to support on why); null if none. */
  note: string | null
  /** An online payment's tracking code at its gateway, as the gateway gave it — its invoice once opened, or what settled it (Zarinpal's ref_id, AtlasPay's tracking code; Zibal's track id, then refNumber; NextPay's trans_id, then Shaparak_Ref_Id; BitPay.ir's id_get, then trans_id; Vandar's token, then transId; PayPing's payment code, then the paid try's reference): what the customer quotes to the gateway or to support. Null for every other payment, and before its page is opened. */
  reference: string | null
  /** An online payment held for support that support has not settled yet (its `note` says so) — its order still waiting, or closed since with money the gateway reported or a payment opened under a merchant code or key changed since, which may have been paid: its order is paid no more meanwhile — send the customer to support. False otherwise. */
  held: boolean
  /** An online payment whose page closed without its gateway ever being asked what came of it (its `note` says so): a gateway that answers only with what the customer's return from its page names (BitPay.ir), and none came. It is no word that nothing was paid: tell the customer the gateway was not asked (not that no payment was made), and send one who paid to support rather than pay again. False otherwise — and once a return from its page, or support, named something on it since, asked about or not yet. */
  unasked: boolean
  /** Its money went to the customer's wallet instead of its order (its `note` says why): paid after the order had closed — paid another way, cancelled or left unpaid —, a renewal not delivered (`not_renewed`), or an order refused at its delivery: no longer a first purchase, or its service handed to another customer. Nothing was delivered for it; the wallet holds the money. */
  to_wallet: boolean
  /** A renewal not delivered because another renewal of the service was delivered after its checkout was drawn and the checkout had not shown it (`replaces` of the preview): its order is cancelled and its money is in the wallet (`to_wallet`). Offer to renew again: the new checkout shows what it would replace. */
  not_renewed: boolean
  /** An online payment still waiting on its gateway (`pending`), while its page takes money: where to pay it, as the checkout gave it. Null for any other payment, once `expires_at` has passed, for one held for support (`POST /payments/{id}/check` says so): its order is paid no more meanwhile, and for one its checkout would not offer again — opened in the other mode, test or live, than its method is in now, or under another credential. */
  link: StorePayLink | null
  /** The currency its gateway was asked in when not Toman; null for Toman. `amount` is the order's Toman. */
  currency: CurrencyCode | null
  /** What its gateway was asked in `currency`; null for Toman. */
  currency_amount: string | null
}

/** An online gateway's page to pay a payment on: the customer pays there, and the gateway tells the shop by itself. */
export interface StorePayLink {
  /** The payment it pays: the one to ask about (`POST /payments/{id}/check`). */
  payment_id: number
  /** The gateway's page: open it (a link or a redirect) for the customer to pay there. For AqayePardakht, Zibal and Vandar, a page on the shop's own address that leads on to the gateway's (the gateway opens its page only for a visitor coming from the gateway's verified address). */
  url: string
  /** Until when the page takes money: the gateway's own end, or the time the shop keeps its page when the gateway gives none. A request made again with its `Idempotency-Key` answers the same page while it has more than 3 minutes left, else a new one — a new one too for a page that opens once (Vandar) the customer was led on to, and for one opened in another mode or under another credential than its method has now. */
  expires_at: string | null
  /** The sum to pay, in Toman: the payment's own, or more when the gateway adds a few Toman to tell transfers apart (CubePay, AbanGateway) or the customer pays the gateway's fee (`fee`). Show this one as what to pay. A page may still ask it otherwise: Variza's asks a few Toman more of its own; NextPay's, BitPay.ir's and Vandar's add their fee when the merchant has the payer pay it; NOWPayments' asks the sum in a coin the customer picks there (at the shop's dollar rate), Rikhtam's in the coin set or picked there (at Rikhtam's rate). */
  amount: string
  /** `amount` in Rial — ten to the Toman, as Iran's banks count —: whole, in Latin digits, no separators. What a banking app takes: the digits to copy for a transfer to `card`. */
  amount_rial: string
  /** Of `amount`, the gateway's fee the customer pays: the one the shop passes on (CubePay), Zarinpal's, Rialit's or PayPing's when its merchant set the payer to pay it, or what AtlasPay puts on the order's amount; null for none. The order is still paid, delivered and credited at its own amount. */
  fee: string | null
  /** The card that sum goes to, when the gateway gave one to show (CubePay's «🤖 نمایش کارت در ربات», AtlasPay's «نمایش مستقیم اطلاعات پرداخت», AbanGateway's «نمایش کارت در ربات و سایت» in the shop): the customer may transfer the exact `amount` to it rather than open the page. Null otherwise. */
  card: {
    /** The card number: 16 digits, no separators. */
    number: string
    /** The card holder's name, as the gateway gave it; null when it gave none. */
    holder: string | null
    /** The card's bank, as the gateway gave it; null when it gave none. */
    bank: string | null
  } | null
  /** The currency the gateway asks on its page when it is not Toman (NOWPayments: USD); null for Toman. `amount` stays the order's Toman. */
  currency: CurrencyCode | null
  /** What the gateway asks in `currency`: the order's exact price in it, or its Toman converted; null for Toman. */
  currency_amount: string | null
}

/** One of the customer's orders: what it was for, its status, and its payments (newest first). */
export interface StoreOrder {
  id: number
  type: OrderType
  status: OrderStatus
  /** Why a `failed` order failed, for the website to tell its customer (support's own notes on it are never sent). `first_purchase_used`: made at the first-purchase price or with a code for a first purchase only, and another purchase of theirs was paid before it — no longer their first purchase, it is never delivered; support settles its payment with them. `service_changed_hands`: a renewal or an extra whose service was handed to another customer since it was ordered — nothing is added to it; support settles its payment with them. `delivery`: its delivery failed (a server out of reach…) — support finishes it, nothing to pay again. Null for an order that did not fail. */
  failure: 'first_purchase_used' | 'service_changed_hands' | 'delivery' | null
  /** Toman. */
  amount: string
  pricing: OrderPricing
  /** The total its discounts took off (the automatic one and the code's), in Toman; 0 for none. `amount` is after discounts. */
  discount_amount: string
  /** The discounts applied, the automatic one first. */
  discounts: DiscountLine[]
  /** The discount code used; null for none. */
  discount_code: OrderDiscountCode | null
  created_at: string | null
  fulfilled_at: string | null
  /** The plan of a purchase or renewal (for extras, the service's plan); null for a wallet top-up or a service the customer built. The shop never deletes a plan an order names. */
  plan: NamedRef | null
  package_name: OrderPackageName
  /** Where a purchase was bought; for a renewal or extras, the service's server. Null for none. */
  server: NamedRef | null
  /** The service it is about, by its panel name (for a renewal or extras from the start, for a purchase once delivered); null for none, or once the service is deleted. */
  subscription: NamedRef | null
  /** The traffic it adds, in bytes: a service's extra traffic, a built service's traffic, or an agent's traffic for their bot (`traffic` orders); the traffic a `usage` order charges for; null otherwise. */
  traffic_bytes: number | null
  /** The extra days it adds to its service, or a built service's term; null otherwise. */
  days: number | null
  /** The devices it adds to its service's IP limit (extra devices), or a built service's limit; null otherwise. */
  devices: number | null
  /** An unpaid (`pending`) order's deadline: if nothing changes it by then, it is dropped (the shop's «مهلت سفارش پرداخت‌نشده», counted from its last change, or a discount code's hold), at most the shop's housekeeping interval later. Show it with the payment while it is within a day («⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰», «… تا فردا ساعت ۱۴:۳۰»). Null for any other order, once it is past (the housekeeping drops the order at its next run), and for one nothing drops meanwhile: one of its payments may still settle (a receipt in review, a transfer taken in support's private chat, a bank deposit or an online payment held for support, money in at its gateway, or an online page the shop still asks its gateway about — open, closed within the shop's «پرسیدن پس از بسته شدن صفحه», or still pending with its last ask due). */
  pay_until: string | null
  payments: StorePayment[]
  /** What it comes to in currencies other than Toman where its price is written exactly in them (a plan's own currency and fixed prices, an extras list's or the builder's currency), by code (`USD`, `USDT`…), after the same discounts: a payment method in one of them asks exactly that (`StorePaymentMethod.currency`). Empty for none. */
  priced: Record<string, string>
  /** The gifts it was promised as it was made («هدیه همراه خرید») and what became of each; they are not in `traffic_bytes`, `days` or `devices`. Empty for none. */
  gifts: StoreOrderGift[]
  /** The order whose gift it is: a free service that came with another purchase or renewal is an order of its own (`pricing` `gift`), named by that order's gift (`StoreOrderGift.order_id`). Null for any other order, a prize or a gift code's among them. */
  gift_of: number | null
}

/** A gift an order was promised, and what became of it. Fixed as the order was made: an offer changed or ended since changes none. A lucky box is one gift without a `kind` until it is drawn, as the order is delivered. */
export interface StoreOrderGift {
  id: number
  offer_name: string
  mode: GiftMode
  /** Null for a lucky box not drawn yet: `options` says what it may be. */
  kind: GiftKind | null
  /** It in words: «۵ روز زمان اضافه»; a lucky box not drawn yet: «یکی از این‌ها: …». */
  words: string
  /** Days, devices, Toman (`wallet`), or a `code`'s Toman — its percent with `percent`. Null for traffic (`traffic_gb`), a service and a box not drawn. */
  amount: string | null
  /** The traffic of a `traffic` gift, in GB; null for another kind. */
  traffic_gb: number | null
  /** A `code`'s `amount` is a percent. */
  percent: boolean
  /** The most Toman a percent `code` takes off; null for no limit, and for another kind. */
  max_amount: string | null
  /** A free `service`'s plan, by its name as it was promised. */
  plan_name: string | null
  /** How many days a `code` is good for, from when it is given. */
  code_days: number | null
  /** A `code` for the first purchase of a friend of the customer's; false: for their own next order. */
  for_friend: boolean
  /** What a lucky box not drawn yet may be, in words; empty for any other gift. */
  options: string[]
  /** `promised` until the order's delivery begins; `due` from then until it is given (an order whose delivery failed and waits for support, a free service whose server does not answer yet: it is tried again by itself); then `given`, or `void` with its `reason`; `taken_back` once the order was refunded. */
  status: OrderGiftStatus
  /** Why it was not given, in words for the customer; null unless `void`. */
  reason: string | null
  given_at: string | null
  /** The discount code it gave, to show and copy (`GET /discount-codes` lists those still good); null for none yet, and once that code is deleted. */
  code: string | null
  /** When that code stops working. */
  code_ends_at: string | null
  /** Whether an order was paid with that code (one refunded since gives its use back): it is good once, so there is nothing left to copy. False for no code. */
  code_used: boolean
  /** A free service's own order (`GET /orders/{id}`); null for none yet, and for another kind. */
  order_id: number | null
  /** Of a `choice` offer: the offer and the gift it was (`StoreGiftOffer.offer_id`, `StoreGift.id`), to pick the same again as the order is bought again. Null for any other offer's, and once the owner deleted either. */
  pick: {
    offer_id: number
    gift_id: number
  } | null
  /** The free service, by its panel name, once delivered (`GET /subscriptions/{id}`). */
  subscription: NamedRef | null
}

export interface StoreOrdersResponse {
  orders: StoreOrder[]
  meta: PageMeta
}

export interface StoreOrderResponse {
  order: StoreOrder
}

/** A payment method, as the checkout shows it. */
export interface StorePaymentMethod {
  id: number
  /** Its button text ("کارت به کارت (ملت)"). */
  label: string
  /** `instant`: the wallet, paid at once. `manual`: a card transfer with a receipt. `online`: an online gateway, paid on its own page (the checkout's `link`). Null for a method whose driver is no longer installed. */
  kind: GatewayKind | null
  /** The least amount to pay it takes, in Toman; null for no least. */
  min_amount: string | null
  /** The most amount to pay it takes, in Toman; null for no most. An order outside the bounds is a 422 on `method_id`. */
  max_amount: string | null
  /** The currency it asks in: IRT (Toman) for every method but a foreign gateway's (NOWPayments: USD). Shown beside its button so the customer knows what they will pay in. */
  currency: CurrencyCode
  /** With `amount` asked and a currency other than Toman: what it would ask for that Toman, at the currency's rate without the owner's markup (or the method's own), rounded up to the currency's decimals. An order priced exactly in its currency (`priced` of the quote) asks that instead. Null for Toman or without `amount`. */
  currency_amount: string | null
}

export interface StorePaymentMethodsResponse {
  /** In checkout order; empty when no method can pay this kind of order. */
  methods: StorePaymentMethod[]
}

/** A purchase: the plan, the location to buy it on, and the payment method. */
export interface StoreOrderRequest {
  /** A plan on sale now (`GET /plans`). */
  plan_id: number
  /** One of the plan's `locations`. */
  server_id: number
  /** A payment method for purchases (`GET /payment-methods?for=purchase`). */
  method_id: number
  name_mode?: StoreNameModeInput
  client_name?: StoreClientNameInput
  /** The gifts the customer picked where an offer lets them choose one (`mode` `choice`), by their ids (`StoreGift.id`), one of each offer, each given at the order's location (`StoreGift.location_ids`). An offer with none picked gives the first it has there: a website that knows of no gifts sends nothing. A 422 on `gift_picks` for an id that is no gift to pick for this order, or two of one offer. Repeat a request with the picks it was first sent with, even once their offer is gone: with others, its order is the answer all the same when it is paid or closed; while it may still be paid, a 422 on `idempotency_key` — a new key then finds that same unpaid order and gives it the new picks. */
  gift_picks?: number[]
  /** The `gifts_key` of the gifts the website showed for this order: the location's (`GET /plans`), the preview's of a renewal, or — with a discount code — its quote's. Sent, the order is made with those gifts alone: when it would get others now — an offer ended, changed, began or was used up since the page was drawn — it is a 409 on `expected_gifts` in words to show («هدیه‌های این سفارش عوض شده است؛ دوباره ببینید و ادامه دهید.»), with nothing ordered or charged: read them again, show them, and send the order under a new `Idempotency-Key`. Send it when there are no gifts too (`gifts` empty). Blank, null or left out, the order gets what holds at that moment. A request repeated with its key returns its order, whatever holds now — but while that order may still be paid and keeps other gifts than these (a later checkout found it and changed them), it is the same 409. */
  expected_gifts?: string | null
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
  /** Required for a `usage` plan («پرداخت به ازای مصرف»), ignored for a plan by the term: the price per GB the website showed the customer, in Toman — the plan's `gb_price` as the API gave it, "5000.00" (read as `expected_amount` is). Such a plan has no price to pay beyond its creation fee, no quota and no end; a website that does not know the kind would sell it as free and unlimited while the customer's wallet pays for every GB, so without this field it is a 422 on `expected_gb_price`, with nothing ordered. Another price per GB now is a 422 on it too, saying the price now («قیمت هر گیگابایت این پلن تغییر کرده و الان ۶٬۰۰۰ تومان است؛ پلن را دوباره ببینید و اگر هنوز می‌خواهید، دوباره سفارش دهید.»): read the plan again, show its new price and let the customer order again. A request repeated with its `Idempotency-Key` once its order was paid or closed is answered as it stands, whatever the price per GB is now. */
  expected_gb_price?: AmountInput | null
}

/** How the new service is named on its panel: `sequential` (left out: the default) by the shop's pattern; `random`, a name drawn now; `custom`, `client_name`. Only a way `shop.name_modes` of `GET /` offers; another is a 422 on `name_mode`. A random name is worked out from the `Idempotency-Key`, so two requests sent with one key at once ask the same; a request repeated with its key asks the name its order was made with, and is not refused for what took that name since. */
export type StoreNameModeInput = ClientNameMode

/** For `custom`: the name the customer typed, 3 to 32 English letters, digits, `_` and `-`. A 422 on `client_name` for another character or length, for one that server's panel does not take (a PasarGuard server: two of `_` and `-` side by side), or for a name a service on that server already has. Should a service (or a client made by hand on the panel) take it before the order is delivered, the service is named by the shop's pattern instead. Ignored for the other ways. */
export type StoreClientNameInput = string

/** A discount code and what the customer wants to buy with it, named as in the checkout's own request. */
export interface StoreDiscountCheckRequest {
  /** As the customer typed it (any case, Persian digits accepted). */
  code: string
  for: OwnOrderType
  /** For a purchase: a plan on sale now (`GET /plans`). For a renewal of a service without a plan: the plan picked (`GET …/renewal-plans`). */
  plan_id?: number
  /** For a purchase: one of the plan's `locations`. A code limited to certain servers is refused until one is picked. */
  server_id?: number
  /** For a renewal or extra: the customer's service. */
  subscription_id?: number
  /** For a renewal: the renewal method, as the renewal would send it (a 422 on `method` for one the shop does not offer). */
  method?: RenewalMethod
  /** For extra traffic: how many GB. For a renewal with a package built (instead of `plan_id`): its GB. */
  gb?: WholeNumberInput
  /** For extra time: how many days. For a renewal with a package built: its days. */
  days?: WholeNumberInput
  /** For extra devices: how many. */
  devices?: WholeNumberInput
}

/** A price before anything is ordered, as the order would be made at it: the base, each discount taken off it, and what is left to pay. */
export interface StoreQuote {
  /** Toman before discounts: the customer's price for what they mean to buy — a plan's price, first-purchase price or agent price; an extra amount's cost; a built service's two prices added. */
  base: string
  /** The automatic discount, if any, then the code. */
  discounts: DiscountLine[]
  /** Toman left to pay, never below zero; 0 means free. */
  amount: string
  /** What it comes to in currencies other than Toman where its price is written exactly in them (a plan's own currency and fixed prices, an extras list's or the builder's currency), by code (`USD`, `USDT`…), after the same discounts: a payment method in one of them asks exactly that (`StorePaymentMethod.currency`). Empty for none. */
  priced: Record<string, string>
  /** The gifts that come with it at `amount` («هدیه همراه خرید»): show these in place of the catalogue's or the preview's, a gift of a percent of what is paid following the code. For a purchase with no `server_id`, those of all the plan's locations (`location_ids`). Always empty for an extra and a package built. */
  gifts: StoreGiftOffer[]
  /** What names those gifts: `expected_gifts` of the order paid at this quote. Null for an extra, and for a purchase with no `server_id` whose locations do not all give the same (name one). */
  gifts_key: string | null
}

/** A discount code an order's gift gave the customer. */
export interface StoreOwnCode {
  code: string
  /** What it takes off, in the customer's words: «۲۰٪ تا سقف ۵۰٬۰۰۰ تومان», «۱۰٬۰۰۰ تومان». */
  words: string
  type: DiscountType
  /** Its percent, or its Toman (`fixed`); null for a `free` one. */
  value: string | null
  /** The most Toman a percent code takes off; null for no limit. */
  max_discount: string | null
  /** It is for the first purchase of a friend of the customer's, not for them. */
  for_friend: boolean
  ends_at: string | null
}

export interface StoreOwnCodesResponse {
  codes: StoreOwnCode[]
}

export interface StoreDiscountQuoteResponse {
  quote: StoreQuote
}

export interface StoreCustomServicesResponse {
  custom_services: StoreCustomServices
}

/** «سرویس دلخواه» as a customer meets it: each quantity's tiers, bounds and buttons, the devices and the servers. While nothing is `offered`, each quantity's `tiers` and `options` are empty. */
export interface StoreCustomServices {
  /** Whether a service may be built now (`shop.custom_services` of `GET /`). */
  offered: boolean
  /** The GB: `from` and the bounds in GB, a tier's `price` per GB. */
  traffic: StoreCustomQuantity
  /** The days: `from` and the bounds in days, a tier's `price` per day. */
  days: StoreCustomQuantity
  /** Devices at once on a built service; 0 — unlimited. */
  devices: number
  /** The servers a service may be built on now, in order; empty while nothing is offered. */
  servers: NamedRef[]
  /** Why nothing is `offered` now when that is the builder's currency (its rate not usable), in the customer's words; null otherwise. A build past the most at the rate now is refused by its quote (`422`), the builder still offered. */
  paused: string | null
}

/** One quantity of a built service. Any whole amount from `min` to `max` may be chosen; it is priced whole at the `price` of the last tier whose `from` it reaches (50 with tiers from 1 at 3000 and from 50 at 2500 costs 50 × 2500). The tiers start at `min`: none prices an amount outside the bounds. */
export interface StoreCustomQuantity {
  /** The smallest `from` first; empty while it is not priced, or nothing is offered. */
  tiers: PriceTier[]
  min: number
  max: number
  /** The amounts offered as buttons, smallest first, each within the bounds; empty while nothing is offered. */
  options: number[]
}

/** A service the customer would build. */
export interface StoreCustomQuoteRequest {
  /** How many GB, within the bounds of `GET /custom-services`. */
  gb: WholeNumberInput
  /** How many days, within the bounds of `GET /custom-services`. */
  days: WholeNumberInput
  /** One of `servers` of `GET /custom-services`, once picked: a code limited to certain servers holds only then. */
  server_id?: number
  /** A discount code to check with it (any case, Persian digits accepted). Blank, null or left out for none. */
  discount_code?: string | null
}

export interface StoreCustomQuoteResponse {
  /** What the service would give and cost: its GB, days and devices, each quantity's price, and the price as a `StoreQuote` (`base` is the two prices added). */
  quote: {
    gb: number
    days: number
    /** Devices at once on the service; 0 — unlimited. */
    devices: number
    /** The server named; null for none. */
    server_id: number | null
    /** Toman: the GB at their tier's rate. */
    traffic_price: string
    /** Toman: the days at their tier's rate. */
    days_price: string
    /** Toman before discounts: the customer's price for what they mean to buy — a plan's price, first-purchase price or agent price; an extra amount's cost; a built service's two prices added. */
    base: string
    /** The automatic discount, if any, then the code. */
    discounts: DiscountLine[]
    /** Toman left to pay, never below zero; 0 means free. */
    amount: string
    /** What it comes to in currencies other than Toman where its price is written exactly in them (a plan's own currency and fixed prices, an extras list's or the builder's currency), by code (`USD`, `USDT`…), after the same discounts: a payment method in one of them asks exactly that (`StorePaymentMethod.currency`). Empty for none. */
    priced: Record<string, string>
  }
}

/** A service the customer builds, the server to build it on, how to name it, and the payment method. */
export interface StoreCustomOrderRequest {
  /** How many GB, within the bounds of `GET /custom-services`. */
  gb: WholeNumberInput
  /** How many days, within the bounds of `GET /custom-services`. */
  days: WholeNumberInput
  /** One of `servers` of `GET /custom-services`; it may be left out while there is only one. */
  server_id?: number
  /** A payment method for purchases (`GET /payment-methods?for=purchase`). */
  method_id: number
  name_mode?: StoreNameModeInput
  client_name?: StoreClientNameInput
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
}

/** A service's renewal: the payment method, the plan (its own, another while `plan_change`, or — for a service without one — a plan picked or a package built), the renewal method, and what the preview showed it replaces (`expected_replaces`). */
export interface StoreRenewalRequest {
  /** A payment method for renewals (`GET /payment-methods?for=renewal`). */
  method_id: number
  /** How the renewal adds its plan, one of the preview's `methods`; left out, the first of them. One the shop does not offer is a 422 on `method`. A request repeated with its `Idempotency-Key` by another method than the key's order is a 422 on `idempotency_key` while that order may still be paid; once paid, that order is the answer. */
  method?: RenewalMethod
  /** For a service without a plan (`picks_plan`): the plan to renew it on, one of `GET …/renewal-plans` (a 422 on `plan_id` when missing or not among them); it becomes the service's plan. For a service with its own plan it may be left out (its own plan); sent, it must be one of `GET …/renewal-plans` — its own, or, while `plan_change`, another plan on its server with the same inbounds, which becomes its plan once delivered — (a 422 on `plan_id` otherwise), so a page never pays for a plan it did not show. A request repeated with its `Idempotency-Key` naming another plan than the key's order is a 422 on `idempotency_key`; naming none, it returns that order. */
  plan_id?: number
  /** For a service without a plan, instead of `plan_id` while the builder is offered for it (`custom_services` of `GET …/renewal-plans`): the GB of a package the customer builds, within the bounds of `GET /custom-services`, with `days`. The renewal is priced by the builder's tiers, gives the builder's devices, and leaves the service without a plan. A 422 on `status` while the builder is not offered; on `gb` or `days` as the builder refuses them, or for a service renewed on its own plan; on `plan_id` sent with them. */
  gb?: WholeNumberInput
  /** With `gb`: the days of that package, within the bounds of `GET /custom-services`. */
  days?: WholeNumberInput
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
  /** The preview's `replaces.fingerprint`: required when the preview replaces renewals ahead (the customer was shown it), compared when sent — a 409 under `expected_replaces` when what would be replaced changed since (read the preview again and show it). Left out or blank while the preview replaces nothing: left out while it does, the renewal is that same 409, so a website that does not send it renews no service that has a renewal ahead. */
  expected_replaces?: string
  /** The gifts the customer picked where an offer lets them choose one (`mode` `choice`), by their ids (`StoreGift.id`), one of each offer, each given at the order's location (`StoreGift.location_ids`). An offer with none picked gives the first it has there: a website that knows of no gifts sends nothing. A 422 on `gift_picks` for an id that is no gift to pick for this order, or two of one offer. Repeat a request with the picks it was first sent with, even once their offer is gone: with others, its order is the answer all the same when it is paid or closed; while it may still be paid, a 422 on `idempotency_key` — a new key then finds that same unpaid order and gives it the new picks. */
  gift_picks?: number[]
  /** The `gifts_key` of the gifts the website showed for this order: the location's (`GET /plans`), the preview's of a renewal, or — with a discount code — its quote's. Sent, the order is made with those gifts alone: when it would get others now — an offer ended, changed, began or was used up since the page was drawn — it is a 409 on `expected_gifts` in words to show («هدیه‌های این سفارش عوض شده است؛ دوباره ببینید و ادامه دهید.»), with nothing ordered or charged: read them again, show them, and send the order under a new `Idempotency-Key`. Send it when there are no gifts too (`gifts` empty). Blank, null or left out, the order gets what holds at that moment. A request repeated with its key returns its order, whatever holds now — but while that order may still be paid and keeps other gifts than these (a later checkout found it and changed them), it is the same 409. */
  expected_gifts?: string | null
}

/** Extra traffic for a service: how much, and the payment method. */
export interface StoreExtraTrafficRequest {
  /** Whole GB, as `GET …/extras` offers: one of its amounts, or within its `custom` range. */
  gb: WholeNumberInput
  /** A payment method for extra traffic (`GET /payment-methods?for=extra_traffic`). */
  method_id: number
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
}

/** Extra time for a service: how many days, and the payment method. */
export interface StoreExtraTimeRequest {
  /** Whole days, as `GET …/extras` offers: one of its amounts, or within its `custom` range. */
  days: WholeNumberInput
  /** A payment method for extra time (`GET /payment-methods?for=extra_time`). */
  method_id: number
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
}

/** Extra devices for a service: how many, and the payment method. */
export interface StoreExtraDevicesRequest {
  /** Whole devices, as `GET …/extras` offers: one of its amounts, or within its `custom` range. */
  devices: WholeNumberInput
  /** A payment method for extra devices (`GET /payment-methods?for=extra_devices`). */
  method_id: number
  /** A discount code the customer typed (any case, Persian digits accepted), applied after the automatic discount. A 422 on `discount_code` when it does not apply to this order. Blank, null or left out for none. Each code that does not apply uses one of the customer's 20 tries an hour (then a 429). A repeated request with the same key returns its order, whatever the code says now. */
  discount_code?: string | null
  /** The amount the website showed the customer for this order, in Toman: its quote's `amount` (or the price it showed: a plan's or an extra's `offer_price`, a renewal's `price`) as the API gave it, "120000.00" (whole Toman as a JSON number, or with Persian digits and separators, is read too). Sent, the order is paid at that amount alone: when it costs another now — a sale ended, a first purchase paid elsewhere, a discount gone or a day of extra devices passed since the page was drawn — it is a 409 on `expected_amount` saying the price now («قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), with nothing ordered or charged: show the new price and let the customer pay again. A request repeated with its `Idempotency-Key` is held to the amount of the order that key made while it is still to be paid (once paid or closed, it is answered as it stands). A 422 on `expected_amount` for an amount that is no whole Toman. Blank, null or left out: paid at the price of the moment. */
  expected_amount?: AmountInput | null
}

export interface StoreExtrasResponse {
  extras: {
    /** Extra traffic in GB; null when none can be bought now. */
    traffic: StoreExtraOffer | null
    /** Extra time in days; null when none can be bought now. */
    time: StoreExtraOffer | null
    /** Extra devices (the IP limit); null when none can be bought now. Their prices are for the days left of the period in use (`days`), which they last. */
    devices: StoreExtraOffer | null
  }
  /** Why the extras the shop sells are not offered now when that is their price list's currency (its rate not usable, or a price past the most at the rate now), in the customer's words; null otherwise — an extra that is simply not sold is `null` in `extras` with no word here. */
  paused: string | null
}

/** What a service can buy of one extra: the preset amounts with their prices and, when there is a unit price, any amount within `custom`. Every price comes twice, as a plan's does: as the shop sets it (`price`) and as the customer's order is charged (`offer_price`: less their largest automatic discount, `discount`, as the bot's buttons show it; a discount code comes off that at checkout). Devices are priced for 30 days and charged for the days left of the period in use (`days`), which they last: every price here is already that share, rounded up to whole Toman. */
export interface StoreExtraOffer {
  /** Toman per GB, per day or per device (for the days left of the period in use), before the customer's automatic discount; null when only the preset amounts are sold. A custom count of devices is prorated as a whole, so it may cost a few Toman less than this times the count. */
  price: string | null
  /** What the customer pays per GB, day or device: `price` less their automatic discount (`discount`); equal to `price` when none applies, null with it. An amount typed is priced as a whole — `price` times it (a custom count of devices prorated as a whole), less `discount.percent` of that rounded down to whole Toman —, so it may cost a few Toman less than this times the amount. */
  offer_price: string | null
  /** The automatic discount in the `offer_price`s: a sale on extras of the service's plan (for a service without a plan, a sale of every plan), the customer's personal percent or their loyalty tier's, whichever takes most (never two together). Null for none. */
  discount: StorePlanDiscount | null
  /** The preset amounts, smallest first. */
  options: {
    /** GB, days or devices. */
    quantity: number
    /** Its price in Toman, before the customer's automatic discount. */
    price: string
    /** What the customer's order is charged for it, in Toman: `price` less their automatic discount (`discount`). The amount to show, and to send as `expected_amount` (with a discount code, the `amount` of `POST /discount-codes/check` instead). */
    offer_price: string
    /** What it costs the customer (`offer_price`) in currencies other than Toman where its price is written exactly in them (the plan's own currency and fixed prices, an extras list's currency), by code, after the same discounts: a payment method in one of them asks exactly that. Empty for none. */
    priced: Record<string, string>
  }[]
  /** Any amount in this range can be bought at `price` per unit (`offer_price` after the automatic discount); null when only the preset amounts are sold. */
  custom: {
    min: number
    max: number
  } | null
  /** For devices: the days their prices are charged for, which they last — what is left of the period in use (whole days, at least 1) until its end date, or until a renewal bought before then begins; its whole term while it waits for its first connection; or 30 for one that never ends. Null for traffic and time. */
  days: number | null
  /** What a unit costs the customer (`offer_price`) — with no automatic discount, an amount typed comes to it times the amount, each currency rounded up to its decimals; under a discount the order takes the share off the whole and rounds once, so ask `POST /discount-codes/check` for a typed amount's exact sum —, in currencies other than Toman where its price is written exactly in them (the plan's own currency and fixed prices, an extras list's currency), by code, after the same discounts: a payment method in one of them asks exactly that. Empty for none. */
  offer_priced: Record<string, string>
}

/** A wallet top-up: how much, and the payment method. */
export interface StoreTopUpRequest {
  /** Whole Toman, within the `top_up` limits of `GET /wallet`. As a customer types it (a JSON number or text; Persian digits, thousands separators and «تومان» accepted), or in the API's own amount format ("50000.00", with a zero fraction). */
  amount: WholeNumberInput
  /** A payment method for top-ups, any but the wallet itself (`GET /payment-methods?for=wallet_topup`). */
  method_id: number
}

/** A card transfer's receipt, as a browser form uploads it. */
export interface StoreReceiptRequest {
  /** The picture: a JPEG, PNG or WebP (checked by its content), at most 10 MB. */
  file: Blob
  /** An optional note for support, at most 1024 characters; blank for none. */
  note?: string
}

/** The outcome of a checkout (a purchase, renewal, extra traffic, time or devices, or top-up). A checkout that paid nothing is a refusal instead: a method support blocked for this customer (a 422 on `method_id`, naming it, e.g. `«کارت به کارت (ملت)» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.`), a wallet short of the price (a 422 on `method_id`, saying how much is missing), a price another than the website showed (a 409 on `expected_amount`, saying the price now), an online gateway that would not open the payment (a 422 on `method_id`, in the customer's words; the order stays open), an order whose online payment is held for support (a 422 on `status`, naming the order), or an order paid or closed at the same moment elsewhere (a 409). */
export interface StoreCheckout {
  /** `settled`: paid at once (by the wallet). The order is `fulfilled` (the service is in `subscription`) or `failed` (the money is taken and support will finish it; the order's internal notes are never shown). Also returned when a repeated request's order was paid since (by card or online too) and is finished: delivered, failed or `refunded`. `transfer`: transfer to the card in `transfer`, then upload the receipt (`POST /payments/{id}/receipt`); the payment waits for the receipt, or support has it — while `transfer.auto_confirmed`, the exact sum is approved by itself, the receipt only if it is not. `link`: pay on the online gateway's page in `link`; the gateway tells the shop by itself, and `POST /payments/{id}/check` asks it now. `processing`: paid, and the delivery is in progress. */
  outcome: 'settled' | 'transfer' | 'link' | 'processing'
  order: StoreOrder
  /** For `transfer`: where to send the money, and the payment the receipt is for. Null otherwise. A payment taken in support's private chat (made while the bot setting «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» is on) is shown no card: `card`, `holder` and `bank` are null and `contact` says where to go — tell the customer to send the order's number there, get the card from support, and send the receipt to support too; support approves the payment in its panel — while `auto_confirmed`, the exact sum approves it by itself, the receipt to support only if it does not. */
  transfer: {
    /** The payment to upload the receipt for. */
    payment_id: number
    /** The amount to transfer, in Toman: the payment's own. A wallet top-up's may be a few Toman more than the order's (the bot setting of a random sum added to card-to-card top-ups), so its receipt is told apart; the whole of it is credited. While the shop confirms transfers by itself (`auto_confirmed`), a card payment's is 1 to 999 Toman more than its order's (held within the method's most, so none when the order's is that most already), a sum no other card payment of the shop may still be paid at asks: part of what the customer pays (a top-up credits it, a refund gives it back). Once every such sum is taken (or none fits under the method's most), it asks the order's own amount and may share it with another payment: the bank SMS of a shared sum approves nothing by itself, so the customer sends the receipt. */
    amount: string
    /** `amount` in Rial — ten to the Toman, as Iran's banks count —: whole, in Latin digits, no separators (`1200000` for 120000 Toman). What a banking app takes: copy these digits. */
    amount_rial: string
    /** The card number: 16 digits, no separators. Each payment is shown one of its method's cards, picked at random, and always that one after — the same card on a request made again. Null while the card is given in support's private chat (`contact`). */
    card: string | null
    /** The card holder's name. Null while the card is given in support's private chat (`contact`). */
    holder: string | null
    /** The shop's word for the card, such as its bank; null for none, and while the card is given in support's private chat. */
    bank: string | null
    /** The shop's payment instructions (the method's note), shown with the card or with the way to support, as the bot shows them; null if none. */
    instructions: string | null
    /** While the shop takes card payments in support's private chat: how to reach support. Null while the card is shown. */
    contact: {
      /** Support's contact as the shop wrote it (a Telegram handle, a link, a phone number). */
      text: string
      /** It as a link to open: a handle as its t.me address, a web or t.me address, a phone number as `tel:`; null when it is none of these. */
      url: string | null
    } | null
    /** Whether the shop confirms this transfer by itself («تایید خودکار واریز»: a phone app forwards the bank's text messages): a transfer of exactly `amount`, to the last digit, approves the payment, usually within a minute — its order then paid and delivered as with an approved receipt, and the order's payment `paid`. Tell the customer to transfer exactly that sum and that no receipt is needed; the receipt (`POST /payments/{id}/receipt`) stays open for a transfer not confirmed within a few minutes. Read the order again every few seconds meanwhile (`GET /orders/{id}`). True for a payment taken in support's private chat too: the card support gives, the same exact sum. False otherwise — and for a payment whose `amount` is its order's own (no room was left above it for a sum of its own) —: support approves the receipt. */
    auto_confirmed: boolean
  } | null
  /** For `link`: the online gateway's page to pay on, and the payment it is for. Null otherwise. */
  link: StorePayLink | null
  /** Once delivered: the service a purchase created, a renewal renewed or extras were added to. Null otherwise, and on a repeated request once the service is no longer the customer's (handed to another customer). */
  subscription: StoreSubscription | null
}

export interface StoreCheckoutResponse {
  checkout: StoreCheckout
}

/** What an online gateway says of a payment now, and its order as it stands after the shop acted on it. */
export interface StorePaymentCheck {
  /** `paid`: the money came in. The order is paid and delivered as a checkout's would be (`fulfilled`, with the service in `subscription`; `failed`, for support to finish; `paid` or `processing` while it is under way) — or, its order closed before the money came (paid another way, cancelled or expired), the payment is `paid` with a note saying it went to the wallet. `waiting`: nothing yet, and its page still takes money. `closed`: its page closed with nothing paid — a payment still waiting is `failed` then (its note says so), and its order, while open, may be paid again: a new attempt. Should the gateway take the money later after all, the shop still settles it. With `asked` false, `waiting` and `closed` are no word of the gateway's: it was not asked at all. */
  state: 'paid' | 'waiting' | 'closed'
  /** Whether the gateway was asked at all: false when the shop had nothing to ask it with — a gateway that answers only with what the customer's return from its page names (BitPay.ir), and no return reached the shop. The customer who paid is then to write to support, who look the payment up in the gateway's panel, rather than pay again: `closed` fails the payment all the same (its note says why), and a payment support finds paid there still settles — into its order, or the wallet once the order closed. */
  asked: boolean
  order: StoreOrder
  /** Once delivered: the service the order created, renewed or added extras to, while it is still the customer's; null otherwise. */
  subscription: StoreSubscription | null
}

export interface StorePaymentCheckResponse {
  check: StorePaymentCheck
}

/** A preview of a service's renewal: on its own plan (or, for a service without one, the plan picked — or the package built, `custom`), at its price today, by a renewal method among those the shop offers, and the service as the renewal would leave it by that method. It uses the last numbers read from the panel; the renewal itself reads the panel when it is paid. */
export interface StoreRenewal {
  /** What this renewal replaces: the renewals already bought whose period has not begun (`renewal_ahead`), dropped when this one is delivered — their days and traffic taken off, their money NOT given back. Null when none. Show it plainly before the customer pays, and send `fingerprint` as `expected_replaces` with the POST. `after` is the service with them dropped. */
  replaces: {
    count: number
    /** The hours taken off the deadline. */
    hours: number
    /** `hours` in whole days, rounded up. */
    days: number
    /** The traffic taken off, in bytes (0 when they gave none, or replaced more than they gave). */
    bytes: number
    /** Their plans' names, oldest first (a package built: «سرویس دلخواه»). */
    plans: string[]
    /** What the POST's `expected_replaces` must say: what this preview replaces. */
    fingerprint: string
  } | null
  /** The method this preview — and `after` — is by: the one asked for (`method`), else the first the shop offers. */
  method: RenewalMethod
  /** The methods the shop offers, in this order; the price is the same by each. With more than one, let the customer pick and send it as `method` to the preview and the renewal; with one, there is nothing to pick. On a server that sells fixed packages it is `method` alone: the package is bought again whatever the method. */
  methods: RenewalMethod[]
  /** The plan the renewal uses — the service's own, or the one picked (`plan_id`): for a service without one, or another of its server while `plan_change`: what a renewal gives, as the catalogue says it (`StoreRenewalPlan` without the prices and the category). Null for a package built (`custom`). */
  plan: {
    id: number
    name: string
    description: string | null
    /** A note to show at checkout, as plain text; null for none. */
    checkout_note: string | null
    /** Toman. */
    price: string
    /** Gigabytes, decimals allowed; 0 for unlimited. */
    traffic_gb: number
    /** Whole days, rounded up; 0 never ends. */
    duration_days: number
    /** Hours; 0 never ends. */
    duration_hours: number
    /** Devices at once the renewal gives; 0 for no limit — whatever the service has now, extra devices bought included. A running service renewed by `extend` or `reset_traffic` keeps its devices until the period in use ends, and has these from then; any other has them at once (one still waiting for its first connection with the extra devices bought for it on top). */
    devices: number
    billing: PlanBilling
    /** A `usage` plan's price per GB, in Toman: what the customer's wallet pays for each GB its service uses (its price is then a one-time creation fee). Null for a plan by the term. */
    gb_price: string | null
  } | null
  /** The package a service without a plan is renewed with instead (`gb` and `days`): what it gives — its GB, its days and the builder's devices — and each quantity's price by the builder's tiers (`GET /custom-services`). Null for a renewal on a plan. */
  custom: {
    gb: number
    days: number
    /** Devices at once it gives; 0 — unlimited. From when, as a plan's `devices`. */
    devices: number
    /** Toman: the GB at their tier's rate. */
    traffic_price: string
    /** Toman: the days at their tier's rate. */
    days_price: string
  } | null
  /** The gifts that come with it at `price` («هدیه همراه خرید»), the one picked by `gift_picks` marked. The days, traffic and devices of those surely the order's (`all`, and the picked one of a `choice` — never a lucky box's) are already in `after`; `plan` is what is paid for alone. An offer for early renewals («تمدید زودهنگام») is among them only while the period in use has days enough left and this renewal replaces none. Empty for none, and for a package built (`custom`). */
  gifts: StoreGiftOffer[]
  /** What names those gifts: send it as `expected_gifts` with the POST (with a discount code, its quote's instead). */
  gifts_key: string
  /** What the renewal costs the customer, in Toman: the plan's agent price for an agent or a «همکار» group member, else its price — or the package's two prices added (only a sale of every plan reaches it, and a code limited to certain plans or categories never does) —, minus their largest automatic discount (`discounts`). A discount code is applied on top of this when paying (`discount_code`). */
  price: string
  /** The automatic discount in `price`: none, or one. */
  discounts: DiscountLine[]
  /** The service as the renewal would leave it by `method`, in StoreSubscription's shapes. By `extend` remaining days carry over, and a period's unused traffic expires when the period ends unless the shop carries it over (see `next_period`); by `reset_traffic` remaining days carry over and the traffic starts afresh; by `reset_time` the term starts afresh and the traffic left carries over. On a server that sells fixed packages the shop works none of it out, whatever the method: a service that ended starts the package at once (its traffic from nothing, its days from now); a running one keeps the package in use and ends the package's days later — the panel adds the new one at once or queues it. */
  after: {
    term: StoreServiceTerm
    traffic: StoreServiceTraffic
    /** The current period, whose unused traffic expires when it ends; null when nothing expires. */
    next_period: StoreNextPeriod | null
    /** Devices at once right after the renewal; 0 — unlimited. A limit that waits for the current period's end is `next_devices`. */
    devices: number
    /** The renewal's device limit, when it waits for the current period's end; null when the service has it at once, or it is the one it has. */
    next_devices: NextDevices | null
  }
  /** What the renewal comes to (`price` after `discounts`) in currencies other than Toman where its price is written exactly in them (the plan's own currency and fixed prices, an extras list's currency), by code, after the same discounts: a payment method in one of them asks exactly that. Empty for none. */
  priced: Record<string, string>
}

export interface StoreRenewalResponse {
  renewal: StoreRenewal
}

/** A plan a service can be renewed on: what a renewal on it gives, its price, and what the renewal costs the customer today. */
export interface StoreRenewalPlan {
  /** The `plan_id` to renew on (`…/renewal`). */
  id: number
  /** Whether it is the service's own plan (listed first). */
  current: boolean
  /** The gifts a renewal on it brings now, at `renewal_price`, as its preview says them. Empty for none. */
  gifts: StoreGiftOffer[]
  /** What names those gifts (the preview's own `gifts_key`). */
  gifts_key: string
  name: string
  description: string | null
  /** A note to show at checkout, as plain text the site must escape; null for none. */
  checkout_note: string | null
  /** The plan's price, in Toman. */
  price: string
  /** What renewing on it costs the customer today, in Toman: the plan's agent price for an agent or a «همکار» group member, else its price, minus their largest automatic discount (`discounts`). A discount code is applied on top of this when paying. The preview (`GET …/renewal?plan_id=`) says the same. */
  renewal_price: string
  /** The automatic discount in `renewal_price`: none, or one. */
  discounts: DiscountLine[]
  /** Gigabytes a renewal adds, decimals allowed; 0 for unlimited. */
  traffic_gb: number
  /** Whole days, rounded up; 0 never ends. `duration_hours` is exact. */
  duration_days: number
  /** Hours; 0 never ends. */
  duration_hours: number
  /** Devices at once once renewed on it; 0 for no limit. */
  devices: number
  billing: PlanBilling
  /** A `usage` plan's price per GB, in Toman: what the customer's wallet pays for each GB its service uses (its price is then a one-time creation fee). Null for a plan by the term. */
  gb_price: string | null
  /** The category it is listed under, as `GET /plans` groups the catalogue; null for the group without a category (no category, or a switched-off one). The bot asks for the category first when the plans to pick are in more than one. */
  category_id: number | null
  /** What a renewal on it costs today (`renewal_price`) in currencies other than Toman where its price is written exactly in them (the plan's own currency and fixed prices, an extras list's currency), by code, after the same discounts: a payment method in one of them asks exactly that. Empty for none. */
  priced: Record<string, string>
}

export interface StoreRenewalPlansResponse {
  /** The service's own plan first (`current`), then the rest in the catalogue's order: by category (`category_id`), as `GET /plans` groups them; empty while the service cannot be renewed now: not at all, not yet (its renewal window), or a renewal of it under way. */
  plans: StoreRenewalPlan[]
  /** Whether the service may be renewed instead with a package the customer builds («🛠 تمدید با سرویس دلخواه»): it has no plan, is no test account, may be renewed now (as `plans`), and the shop's builder is offered (`shop.custom_services` of `GET /`). Then send `gb` and `days` — within the bounds and tiers of `GET /custom-services` — to `…/renewal` in place of `plan_id`. */
  custom_services: boolean
}

/** The customer's wallet. Amounts in Toman, as decimal strings. */
export interface StoreWalletResponse {
  /** Below zero is a debt: an agent's credit in use, or support's debit by hand. A top-up pays it off first. */
  balance: string
  /** How far below zero an agent's buying may take their wallet; '0.00' for everyone else. */
  credit: string
  /** What the wallet can pay now: the balance plus the credit. Below zero while a debt is past the credit: nothing is paid from the wallet until top-ups cover the price. */
  spendable: string
  /** Whether a «پرداخت به ازای مصرف» service (a plan whose `billing` is `usage`) bought now would be made switched off: `spendable` is at or below the balance the shop stops such services at (0 unless the shop set another). A creation fee paid from the wallet is not counted here. */
  usage_starts_off: boolean
  /** «انتقال موجودی»: what the customer may send another customer of the shop now (`POST /wallet/transfer`), as the bot's «💸 انتقال موجودی» offers it; null while the shop offers none (off by default). Only the wallet's own balance is sent, never an agent's credit. */
  transfer: {
    /** The least one transfer moves. */
    min: string
    /** The most one transfer moves. */
    max: string
    /** The most a customer sends in a day, on the shop's clock; null when the shop sets no cap. */
    daily_cap: string | null
    /** What the daily cap leaves this customer today; null without a cap. */
    left_today: string | null
    /** The most they may send now: `max`, their balance (never below '0.00') and `left_today`, whichever is least. The balance counts less what their metered services («پرداخت به ازای مصرف») used and are not charged for yet — charged as the transfer is made —, so it may be under `balance`. Below `min`, they can send nothing now. */
    most: string
  } | null
  /** The top-up limits, presets and random amounts, as the bot's «افزایش موجودی» offers them. `POST /wallet/top-up` accepts these amounts exactly as written here. */
  top_up: {
    /** The smallest top-up allowed. */
    min: string
    /** The largest top-up allowed. */
    max: string
    /** The amounts offered as buttons, ascending. */
    presets: string[]
    /** Amounts drawn at random for this answer, offered as buttons after the presets, ascending: as many as the shop's settings ask (none by default), each within the shop's range for them and never below `min`, rounded as the shop asks, none twice and none a preset. Each answer draws anew. */
    random: string[]
  }
}

/** «انتقال موجودی»: whom to send money to — a customer of the shop, by their numeric Telegram id; they must have started the bot once — and how much. */
export interface StoreWalletTransferRequest {
  /** Their numeric Telegram id: a number, or its digits as typed. */
  telegram_id: WholeNumberInput
  /** Whole Toman, from `transfer.min` to `transfer.most` of `GET /wallet`. As a customer types it (a JSON number or text; Persian digits, thousands separators and «تومان» accepted), or in the API's own amount format ("50000.00", with a zero fraction). */
  amount: WholeNumberInput
}

export interface StoreWalletTransferResponse {
  /** The money sent. */
  transfer: {
    id: number
    /** Toman. */
    amount: string
    recipient: StoreRecipient
    created_at: string | null
  }
  wallet: StoreWalletResponse
}

/** A line of the customer's wallet ledger. */
export interface StoreWalletTransaction {
  id: number
  type: WalletTransactionType
  /** Toman. */
  amount: string
  /** The balance after this line. */
  balance_after: string
  /** What it was for («شارژ کیف پول (سفارش #12)»). */
  description: string | null
  created_at: string | null
}

export interface StoreWalletTransactionsResponse {
  transactions: StoreWalletTransaction[]
  meta: PageMeta
}

export interface StoreGiftCodeRequest {
  /** The gift code as the customer typed it. */
  code: string
}

export interface StoreGiftCodeResponse {
  /** What the code gave the customer. */
  gift: {
    kind: GiftCodeKind
    /** What it gave, as the customer reads it — an amount in the shop's `price_display` (`GET /`): «۵۰٬۰۰۰ تومان شارژ کیف پول», «۵۰ هزار تومان شارژ کیف پول», «سرویس «یک‌ماهه»». */
    words: string
    /** The new wallet balance in Toman; null for a plan code. */
    balance: string | null
    /** For a plan code: the order that delivers its service (delivered, or failed and waiting for support's retry, like any order). Null for a Toman code. */
    order: StoreOrder | null
    /** For a plan code: the service, once delivered. */
    subscription: StoreSubscription | null
  }
}

/** The customer's referral details. */
export interface StoreReferralResponse {
  /** The program is on: each new customer their code brings earns them a share of that customer's payments. */
  enabled: boolean
  /** The share, in percent. */
  rate: number
  /** The share for renewals, in percent, used instead of `rate`; 0: renewals earn nothing. */
  renewal_rate: number
  /** Only each referred customer's first payment earns a share. */
  first_only: boolean
  /** «هدیه شروع»: Toman added to their wallet for each new customer their code brings, and to the new customer's wallet, once per new customer. Null when there is none. Nothing is given while support has an open alert on their referrals. */
  start_gift: {
    /** Toman for their wallet ("0.00": nothing). */
    referrer: string
    /** Toman for the new customer's wallet ("0.00": nothing). */
    invitee: string
    trigger: ReferralStartTrigger
  } | null
  /** «جایزه دعوت»: each time `every` more of the customers their code brought have bought, they get a free service of `plan`. Null when there is none. */
  reward: {
    every: number
    plan: NamedRef
  } | null
  /** Their invite code, which sign-ins accept as `referral_code` (the site can build its own invite link with it). */
  code: string
  /** The bot's invite link with their code (https://t.me/<bot>?start=ref_<code>); null while the bot's username is unknown. */
  bot_link: string | null
  /** How many customers their code brought. */
  invited: number
  /** The total of the commissions credited to them, in Toman. */
  earned: string
  /** How many free services they got for their invitations («جایزه دعوت»). */
  rewards: number
}

/** The kind of notice; one for each message the bot sends a customer on its own. Payments: approved (the service delivered or the wallet charged, or the delivery failed and support will finish it), an online payment that came in once its order had closed (its money put in the wallet), one held for support once its order had closed — an answer support must check (not to pay again; never one opened under a merchant code or key changed since, nor one its gateway gives the money back on), receipt rejected, order cancelled by support, payment refunded to the wallet, wallet top-up refunded, payment reminder. «انتقال موجودی»: money they sent another customer from their wallet (kept here whichever door they used; in Telegram only when they sent it from the website), money another customer sent them. Services: switched off, back on, deleted, moved (with its new link), given away by support («انتقال سرویس», to its previous owner) or received from another customer (to its new one), given days or traffic; reminders («یادآوری») of a service ending soon or running low on traffic; «پرداخت به ازای مصرف»: the wallet covering little more of a metered service's usage, the service switched off for the wallet, on again once topped up, and deleted after the shop's days switched off; auto-renewal («تمدید خودکار») done, short of money, or paid but not delivered. Referrals: a new customer joined through their link, a commission, a commission taken back (the wallet top-up that earned it refunded), a start gift («هدیه شروع», for the referrer or the new customer), a free service for invitations («جایزه دعوت»). Agency: request approved or rejected, agency changed or ended, the bot's traffic too low for an order, the agency ending in a few days, a month nearing its end below the monthly minimum, the bot's selling suspended or resumed, a renewal request approved (with the new end) or rejected. Account security: two-factor sign-in turned off (by support or by them) or on, a way in added or removed, a password set, another account merged into it, the second step locked after failed codes, emailed codes locked after failures (these go to every channel they have: Telegram and email). Tickets: support's answer, and closing. Rewards: moved up a loyalty tier («سطح وفاداری»), cashback earned («کش‌بک»), wallet credit or a discount code an order came with, given after the order's own message («هدیه همراه خرید»), won the nightly draw («قرعه‌کشی شبانه»), wallet credit or a free service won on the wheel and given later (the shop stopped half-way through the spin), a prize of the wheel or the draw that was being checked is not on their service after all, or one of the wheel's cut short could not be given. Support: a message support wrote by hand («ارسال پیام»). */
export type StoreNoticeType =
  | 'payment_settled'
  | 'payment_credited'
  | 'payment_held'
  | 'payment_rejected'
  | 'order_cancelled'
  | 'payment_refunded'
  | 'topup_refunded'
  | 'wallet_sent'
  | 'wallet_received'
  | 'payment_reminder'
  | 'service_disabled'
  | 'service_enabled'
  | 'service_deleted'
  | 'service_moved'
  | 'service_transferred'
  | 'service_received'
  | 'service_granted'
  | 'expiry_reminder'
  | 'traffic_reminder'
  | 'usage_low'
  | 'usage_off'
  | 'usage_on'
  | 'usage_deleted'
  | 'auto_renewed'
  | 'auto_renew_short'
  | 'renewal_failed'
  | 'referral_joined'
  | 'referral_commission'
  | 'referral_commission_back'
  | 'referral_start_gift'
  | 'referral_reward'
  | 'agency_approved'
  | 'agency_rejected'
  | 'agency_changed'
  | 'agency_revoked'
  | 'agency_traffic_short'
  | 'agency_expiring'
  | 'agency_minimum_short'
  | 'agency_suspended'
  | 'agency_resumed'
  | 'agency_renewed'
  | 'agency_renewal_rejected'
  | 'two_factor_disabled'
  | 'way_in_added'
  | 'way_in_removed'
  | 'password_changed'
  | 'two_factor_enabled'
  | 'account_merged'
  | 'second_step_locked'
  | 'email_codes_failed'
  | 'ticket_answered'
  | 'ticket_closed'
  | 'loyalty_tier_up'
  | 'cashback_earned'
  | 'purchase_gifts'
  | 'lottery_won'
  | 'wheel_won'
  | 'prize_not_added'
  | 'support_message'

/** A notification the bot sent the customer, with the same text as the Telegram message (sent, or that would have been sent). */
export interface StoreNotification {
  id: number
  type: StoreNoticeType
  /** The text without markup: line breaks kept, a premium emoji as its plain emoji. */
  text: string
  /** The text as safe HTML: only b/strong, i/em, u/ins, s/strike/del, code, pre, blockquote, a spoiler as <span class="tg-spoiler">, links to http(s) addresses (<a href> with no other attribute) and <br> for line breaks; all text is escaped. Safe to insert into a page as is. */
  html: string
  /** What it is about, for linking: one of their orders (`GET /orders/{id}`; a payment notice points to its order), services (`GET /subscriptions/{id}`) or tickets (`GET /tickets/{id}`). Null for notices about their account, a deleted service, or someone else's row. Only a service may be gone since (a 404, when support deleted it); orders and tickets stay (an unpaid order expires as `cancelled`). */
  subject: {
    type: 'order' | 'subscription' | 'ticket'
    id: number
  } | null
  /** Marked as read (`POST /notifications/read`). */
  read: boolean
  created_at: string | null
}

export interface StoreNotificationsResponse {
  notifications: StoreNotification[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    /** How many of their notifications are unread, regardless of the page. */
    unread: number
  }
}

/** The notifications to mark as read, by id (at most 100). Without `ids` (`{}`), all of them. */
export interface StoreNotificationsReadRequest {
  ids?: number[]
}

export interface StoreUnreadResponse {
  /** How many of their notifications are still unread. */
  unread: number
}

/** One of the customer's support tickets. */
export interface StoreTicket {
  id: number
  subject: string
  status: TicketStatus
  /** Their service it is about, by its name; null for none, or when the service was deleted. */
  subscription: NamedRef | null
  /** When its latest message was written; the list is sorted by it. */
  last_message_at: string | null
  /** Support wrote since they last read it (`POST /tickets/{id}/read` marks it read, as does viewing it in the bot). */
  unread: boolean
  /** Their rating after it closed, 1 to 5; null for none, and after it is reopened. */
  rating: number | null
  created_at: string | null
  /** When it was closed; null unless it is closed (reopening clears it). */
  closed_at: string | null
}

/** A message in their ticket, from them or from support (the support person is never named; it shows as «پشتیبانی»). */
export interface StoreTicketMessage {
  id: number
  author: TicketAuthor
  /** Its text as plain text, with line breaks kept. */
  body: string
  /** Its picture (`GET /tickets/{id}/messages/{message}/attachment`); null for none. */
  attachment: TicketAttachment | null
  created_at: string | null
  /** The customer's own message: whether support has read it (opened the ticket since, or answered after it) — the second tick. Null for support's messages. */
  seen: boolean | null
}

/** One of the customer's support tickets, with its whole conversation, oldest message first. */
export interface StoreTicketDetail {
  id: number
  subject: string
  status: TicketStatus
  /** Their service it is about, by its name; null for none, or when the service was deleted. */
  subscription: NamedRef | null
  /** When its latest message was written; the list is sorted by it. */
  last_message_at: string | null
  /** Support wrote since they last read it (`POST /tickets/{id}/read` marks it read, as does viewing it in the bot). */
  unread: boolean
  /** Their rating after it closed, 1 to 5; null for none, and after it is reopened. */
  rating: number | null
  created_at: string | null
  /** When it was closed; null unless it is closed (reopening clears it). */
  closed_at: string | null
  /** The note they left with their rating. */
  rating_note: string | null
  messages: StoreTicketMessage[]
}

export interface StoreTicketsResponse {
  tickets: StoreTicket[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    /** How many of all their tickets have unread messages from support, regardless of the filters (for a badge). */
    unread: number
  }
}

export interface StoreTicketResponse {
  ticket: StoreTicketDetail
}

/** A new ticket: its subject, its first message, and optionally the customer's service it is about. To attach a picture, send a form instead (StoreTicketUploadRequest). */
export interface StoreTicketRequest {
  /** 3 to 120 characters. */
  subject: string
  /** 1 to 4000 characters; line breaks are kept. */
  body: string
  /** One of the customer's services (`GET /subscriptions`). Left out, null or blank: about no service. */
  subscription_id?: WholeNumberInput | null
}

/** A new ticket with a picture in its first message, as a browser form uploads it. A form without a file opens it without a picture. */
export interface StoreTicketUploadRequest {
  /** 3 to 120 characters. */
  subject: string
  /** 1 to 4000 characters; line breaks are kept. */
  body: string
  /** One of the customer's services (`GET /subscriptions`). Left out, null or blank: about no service. */
  subscription_id?: WholeNumberInput | null
  /** The picture: a JPEG, PNG or WebP (checked by its content), at most 10 MB. Optional. */
  file?: Blob
}

/** The customer's rating of a closed ticket. It replaces any earlier rating. */
export interface StoreTicketRatingRequest {
  /** 1 to 5. */
  rating: WholeNumberInput
  /** An optional note, at most 500 characters; blank for none. */
  note?: string
}

/** An approved review, as the website shows it: the writer's text and choices as plain text (the website must escape it), with nothing about who wrote it or who approved it. */
export interface StoreReview {
  id: number
  /** The name it is signed with. */
  name: string
  /** 1 to 5. */
  rating: number
  /** Its text, with line breaks as written. */
  body: string
  /** A line on where the service is used («ایرانسل · اندروید · Happ»); null for none. */
  context: string | null
  /** The key of the avatar they picked from the website's own set; null for none (the website shows its default). */
  avatar: string | null
  /** When it was written. */
  created_at: string | null
}

export interface StoreReviewsResponse {
  reviews: StoreReview[]
  meta: {
    page: number
    per_page: number
    total: number
    last_page: number
    /** Totals over all approved reviews, regardless of the page. */
    summary: {
      count: number
      /** The average rating, to two decimals; null while there are no reviews. */
      average: number | null
    }
  }
}

/** A review written on the website. Every refusal is returned at once, under its field. */
export interface StoreReviewRequest {
  /** The name to sign it with, shown with the review: 2 to 64 characters, one line. */
  name: string
  /** 1 to 5. */
  rating: WholeNumberInput
  /** 10 to 600 characters; line breaks are kept. */
  body: string
  /** A line on where the service is used, such as «ایرانسل · اندروید · Happ»; at most 100 characters, blank for none. */
  context?: string
  /** The key of one of the website's own avatars (1 to 32 of a-z, 0-9, - and _, never an address); blank for none. */
  avatar?: string
  /** The captcha widget's token, while the website uses a captcha (`GET /` says which and how to draw it), solved for the operation's action (its `x-captcha`). */
  captcha?: string
}

export interface StoreReviewWrittenResponse {
  review: {
    id: number
    /** `pending`: waiting for support's approval. */
    status: ReviewStatus
  }
}

/** Every write of a panel's API (the owner's `/api/admin`, an agent's `/api/agent`, and `/api/{panel}` for what both have): its method, its path under the panel's API (a path parameter typed as its value: `/plans/${number}`), the body it takes (`undefined`: none) and its answer (`void`: none). lib/api types every POST, PUT, PATCH and DELETE with it. */
export type PanelWrite =
  /** Sign the owner in. The session works in the shop named by `X-Shop`; if that shop does not exist, even the right credentials get a 404. A 401 for a wrong username or password (one answer for both); a 422 for a field left blank; a 429 while this address or this username must wait after failures; a 503 while no login is set up in config.php. */
  | { method: 'POST'; path: '/auth/login'; body: LoginRequest; answer: SessionResponse }
  /** Start recovering a lost login. Writes a one-time key into the host's files, where only someone with access to them can read it. Asking again while the key is still valid returns the same key. */
  | { method: 'POST'; path: '/auth/recovery/key'; body: undefined; answer: RecoveryKeyResponse }
  /** Set a new panel login with the recovery key. This browser is signed in with it, in the shop the request names, and every other session ends — and every Telegram account linked as the owner, as with `PUT /auth/credentials`. A 422 under the field refused — a wrong or expired key on `key`, which counts as a failed sign-in —, or on `file` while the server may not write config.php; a 429 while this address must wait after failures. */
  | { method: 'POST'; path: '/auth/recovery'; body: RecoveryRequest; answer: SessionResponse }
  /** Sign an agent in with the code from their one-time link. The main bot gives the link; the session works in the agent's own shop. If another agent is signed in in this browser, the request needs `replace: true`; without it the answer is a 409 on `replace` and the link stays unused, so the panel can ask first. A 401 for a code no link carries now (used, expired or never made, or the agency ended); a 429 while this address must wait after failures. */
  | { method: 'POST'; path: '/auth/link'; body: AgentLinkRequest; answer: SessionResponse }
  /** Sign out of this panel. A session of the other panel in the same browser stays signed in. */
  | { method: 'POST'; path: '/auth/logout'; body: undefined; answer: void }
  /** Sign the agent out of every other browser. This browser stays signed in. If this session was itself ended meanwhile from another browser, the answer is a 401. */
  | { method: 'POST'; path: '/auth/sessions/end'; body: undefined; answer: void }
  /** Change the panel's login. Every other session ends; this one stays signed in. Every Telegram account linked as the owner (`/settings/owner-telegram`) is let go too, with its bot admin role — one set by hand too, since an admin of the main bot has the owner's seat in its management —, and an open link ends: they are linked again afterwards. A 422 under the field refused (a wrong current password counts as a failed sign-in), or on `file` while the server may not write config.php; a 429 while this address or the account must wait after failures. */
  | { method: 'PUT'; path: '/auth/credentials'; body: CredentialsRequest; answer: SessionResponse }
  /** «درخواست تمدید نمایندگی»: the agent asks for their agency's end to be moved on. The owner decides — on the agents page or in the main bot's report group — and the agent is told in the main bot. Only while `account.actions.request_renewal`: a 422 on `status` when one waits already, or their agency has no end. */
  | { method: 'POST'; path: '/account/renewal'; body: undefined; answer: AccountResponse }
  /** Report a panel error to the server log. For errors in the panel's own code, such as a page that failed to render or an unhandled error. */
  | { method: 'POST'; path: '/client-errors'; body: ClientErrorRequest; answer: void }
  /** Set the webhook of every bot. Each webhook is under APP_URL, which must be HTTPS (else a 422 and no bot is changed). Same as `bot:webhook:set`: a bot that fails does not stop the others. */
  | { method: 'POST'; path: '/system/webhook'; body: undefined; answer: WebhooksResponse }
  /** Delete the webhook of every bot. The bots go back to polling, so `bot:poll` must run. Same as `bot:webhook:delete`. Every agent's bot forgets its webhook secret — one Telegram took off, and every one switched off or without a token —, so its next registration (`POST`) gives it a new one; a running bot whose take-down Telegram refused keeps its own. The main bot's secret is config.php's and stays. */
  | { method: 'DELETE'; path: '/system/webhook'; body: undefined; answer: WebhooksResponse }
  /** Check GitHub for the newest release now. A 502 when GitHub does not answer; the release read before is kept. */
  | { method: 'POST'; path: '/system/update/check'; body: undefined; answer: UpdateResponse }
  /** Start updating to the newest release. A 422 on `version` when it is not the newest release or not newer than the running one; a 409 while an update is already running; a 422 naming what blocks a self-update. */
  | { method: 'POST'; path: '/system/update/start'; body: UpdateStartRequest; answer: UpdateResponse }
  /** Run the update's next step. Does as much of the step as one request has time for: download the release and check its signature, unpack it, check the host, then install it while every other request gets a 503 with `Retry-After`. A long database upgrade takes several requests: the step stays `install` and the shop held until it is done, so call again while the run is under way. A refusal is kept on the run (`run.error`). A 409 while another request is working on the update or a scheduled run does not finish in time; a 502 when GitHub does not answer. */
  | { method: 'POST'; path: '/system/update/step'; body: undefined; answer: UpdateResponse }
  /** Cancel the update before installing starts (`run.cancel`). The downloaded and unpacked files are deleted. */
  | { method: 'POST'; path: '/system/update/cancel'; body: undefined; answer: UpdateResponse }
  /** Roll back the last update (`run.rollback`). Puts the replaced version back. Refused (422) once the update changed the database — only a backup can undo that — and when the app's files in place are no longer the version it installed (put in place by hand since): `run.rollback` is then false. The owner's themselves alone: one of the main bot's admins, working its management with the owner's seat, is refused it (403 `برگشت به نسخه قبلی برنامه فقط با خود مالک است.`), since the version before lacks the guards that came since. */
  | { method: 'POST'; path: '/system/update/rollback'; body: undefined; answer: UpdateResponse }
  /** Add a server. Its panel is checked right away. */
  | { method: 'POST'; path: '/servers'; body: ServerRequest; answer: ServerCreatedResponse }
  /** Test a connection before saving it. With `id`, blank secrets are taken from that saved server. */
  | { method: 'POST'; path: '/servers/test'; body: ServerTestRequest; answer: ProbeResponse }
  /** Run «آزمایش کامل» of a «پنل سفارشی» draft on its panel: sign in, make a test user, read it, change it, switch it off and on, reset, rotate and list it when the recipe can, delete it and read it gone — every step's request and answer shown, secrets masked. All passed: `pass`, which the save takes as `recipe_pass` to let the server sell. */
  | { method: 'POST'; path: '/servers/custom/trial'; body: CustomPanelTrialRequest; answer: CustomPanelTrialResponse }
  /** Send one read-only request of a «پنل سفارشی» draft to its panel — the sign-in, get or configs of a user, the list, the connection test, a package panel's packages, the shop's credit — and answer what came back as a test run's step: the editor maps fields from a real answer. None of the recipe's writes is sent; get, list, configs, test, packages and balance are a GET or a POST. */
  | { method: 'POST'; path: '/servers/custom/try'; body: CustomPanelTryRequest; answer: CustomPanelTryResponse }
  /** «ساخت خودکار» of a «پنل سفارشی» recipe from the panel's API description (OpenAPI 3.0 / 3.1 or Swagger 2.0, JSON or YAML) — uploaded, or found at the panel's address —: the recipe built, each part as found, guessed, to confirm or missing, the address its paths are joined to, the shop's own connector when the panel is one, and the reads of the recipe tried on the panel. Nothing is saved, and no write is ever sent. */
  | { method: 'POST'; path: '/servers/custom/detect'; body: CustomPanelDetectRequest; answer: CustomPanelDetectResponse }
  /** Update a server. */
  | { method: 'PUT'; path: `/servers/${number}`; body: ServerRequest; answer: ServerResponse }
  /** Delete a server. Only a server with no service on it, nor a move of services from or to it under way (409). */
  | { method: 'DELETE'; path: `/servers/${number}`; body: undefined; answer: void }
  /** Check a saved server's panel. Also records whether it serves subscription links. */
  | { method: 'POST'; path: `/servers/${number}/test`; body: undefined; answer: ServerCheckResponse }
  /** Read the panel's inbounds again. A 502 when the panel cannot list them; the stored ones stay. */
  | { method: 'POST'; path: `/servers/${number}/inbounds/sync`; body: undefined; answer: ServerDetailResponse }
  /** Switch whether an inbound is sold. */
  | { method: 'PATCH'; path: `/servers/${number}/inbounds/${number}`; body: InboundSellableRequest; answer: InboundsResponse }
  /** Save a server's test terms. A test already given keeps the terms it got. */
  | { method: 'PUT'; path: `/servers/${number}/test-account`; body: ServerTestAccountRequest; answer: ServerTestAccountResponse }
  /** Give days and traffic to the services on a server. Repeated with the same `Idempotency-Key`, it answers the grant that key made, as it is now. */
  | { method: 'POST'; path: `/servers/${number}/grants`; body: ServerGrantRequest; answer: ServerGrantResponse }
  /** Apply a grant to the next few services. */
  | { method: 'POST'; path: `/servers/${number}/grants/${number}/run`; body: undefined; answer: ServerGrantResponse }
  /** Stop a grant. Services already given it keep it. A 422 on `status` when it is no longer running. */
  | { method: 'POST'; path: `/servers/${number}/grants/${number}/cancel`; body: undefined; answer: ServerGrantResponse }
  /** Start moving the server's services, every shop's, to another server. It is queued; the page works it while open, the scheduler every minute by default («زمان‌بندی کارها»). The report group hears when it starts and ends. */
  | { method: 'POST'; path: `/servers/${number}/migrations`; body: ServerMigrationRequest; answer: ServerMigrationResponse }
  /** What a move of the server's services would cover with these filters: how many, of which shops, the plans to choose from, and whether the target can take them now. */
  | { method: 'POST'; path: `/servers/${number}/migrations/preview`; body: ServerMigrationPreviewRequest; answer: ServerMigrationPreview }
  /** Move the next few services. The page keeps calling this while it is open. */
  | { method: 'POST'; path: `/servers/${number}/migrations/${number}/run`; body: undefined; answer: ServerMigrationResponse }
  /** Pause a queued or running move where it is. A 422 on `status` when it is not. */
  | { method: 'POST'; path: `/servers/${number}/migrations/${number}/pause`; body: undefined; answer: ServerMigrationResponse }
  /** Go on with a paused move from where it stopped. A 422 on `status` when it is not paused. */
  | { method: 'POST'; path: `/servers/${number}/migrations/${number}/resume`; body: undefined; answer: ServerMigrationResponse }
  /** End a move. The services moved stay moved; the rest stay where they are. A 422 on `status` when it is over. */
  | { method: 'POST'; path: `/servers/${number}/migrations/${number}/cancel`; body: undefined; answer: ServerMigrationResponse }
  /** Go on with a migration as a rescue («نجات»): the source is no longer asked, and each old client is left on its panel for removal once it answers. A 422 on `status` when it is a rescue already, or over. */
  | { method: 'POST'; path: `/servers/${number}/migrations/${number}/rescue`; body: undefined; answer: ServerMigrationResponse }
  /** Remove the old clients that moves of services left on the server's panel now, for a few seconds. The panel is asked even while it is in backoff; once it cannot be reached, it stops. */
  | { method: 'POST'; path: `/servers/${number}/leftovers/clean`; body: undefined; answer: ServerMigrationLeftoversResponse }
  /** Forget the old clients that moves of services left on the server's panel, for a panel that is gone for good. None is removed from it. */
  | { method: 'DELETE'; path: `/servers/${number}/leftovers`; body: undefined; answer: ServerMigrationLeftoversResponse }
  /** Give days and traffic to running services. On every server, or only the agents' services, one customer group's, or one server's. Repeated with the same `Idempotency-Key`, it answers the gift that key made, as it is now. */
  | { method: 'POST'; path: '/mass-grants'; body: MassGrantRequest; answer: MassGrantResponse }
  /** Apply a mass gift for a few seconds. The screen keeps calling this while it is open. */
  | { method: 'POST'; path: `/mass-grants/${number}/run`; body: undefined; answer: MassGrantResponse }
  /** Stop a mass gift. What was already given stays. A 422 on `status` when no part of it is running. */
  | { method: 'POST'; path: `/mass-grants/${number}/cancel`; body: undefined; answer: MassGrantResponse }
  /** Pause a broadcast that is sending. A 422 on `status` when it is not. */
  | { method: 'POST'; path: `/broadcasts/${number}/pause`; body: undefined; answer: BroadcastResponse }
  /** Resume a paused broadcast. The scheduler continues sending it. A 422 on `status` when it is not paused. */
  | { method: 'POST'; path: `/broadcasts/${number}/resume`; body: undefined; answer: BroadcastResponse }
  /** Cancel a broadcast. Messages already sent stay. A 422 on `status` once it is over. */
  | { method: 'POST'; path: `/broadcasts/${number}/cancel`; body: undefined; answer: BroadcastResponse }
  /** Unpin a finished pinned broadcast. Starts and returns a new unpin («لغو پین») run. A 422 on `status` when no message of it is pinned, or while it is being unpinned already. */
  | { method: 'POST'; path: `/broadcasts/${number}/unpin`; body: undefined; answer: BroadcastResponse }
  /** Add a plan. */
  | { method: 'POST'; path: '/plans'; body: PlanRequest; answer: PlanResponse }
  /** Reorder the plans. */
  | { method: 'POST'; path: '/plans/reorder'; body: ReorderRequest; answer: PlansResponse }
  /** Preview a bulk price change. Nothing is saved: returns each plan's prices before and after, and why a plan cannot take the change. A 422 lists every invalid field of the change at once. */
  | { method: 'POST'; path: '/plans/prices/preview'; body: PlanPricesRequest; answer: PlanPricesPreviewResponse }
  /** Raise or lower several plans' prices at once. All or nothing: if any plan cannot take the change (a price below zero, one only its rounding makes free, or a first-purchase or agent price no longer below the price) or, with `previewed`, its prices moved since the preview, nothing changes and a 422 on `plan_ids` names each such plan. */
  | { method: 'POST'; path: '/plans/prices'; body: PlanPricesChangeRequest; answer: PlansResponse }
  /** Update a plan. */
  | { method: 'PUT'; path: `/plans/${number}`; body: PlanRequest; answer: PlanResponse }
  /** Switch a plan on or off. */
  | { method: 'PATCH'; path: `/plans/${number}`; body: ActivationRequest; answer: PlanResponse }
  /** Delete a plan. Only a plan no order or service was ever made with, and that no gift offer («هدیه همراه خرید») gives nor any order is still promised as a free service; otherwise a 409 whose message says why, naming the offer (switch the plan off instead). */
  | { method: 'DELETE'; path: `/plans/${number}`; body: undefined; answer: void }
  /** Duplicate a plan. The copy starts switched off. */
  | { method: 'POST'; path: `/plans/${number}/duplicate`; body: undefined; answer: PlanResponse }
  /** Add a plan category. */
  | { method: 'POST'; path: '/plans/categories'; body: PlanCategoryRequest; answer: PlanCategoryResponse }
  /** Reorder the categories. */
  | { method: 'POST'; path: '/plans/categories/reorder'; body: ReorderRequest; answer: PlanCategoriesResponse }
  /** Update a category. */
  | { method: 'PUT'; path: `/plans/categories/${number}`; body: PlanCategoryRequest; answer: PlanCategoryResponse }
  /** Switch a category on or off. */
  | { method: 'PATCH'; path: `/plans/categories/${number}`; body: ActivationRequest; answer: PlanCategoryResponse }
  /** Delete a category. Its plans become uncategorised. */
  | { method: 'DELETE'; path: `/plans/categories/${number}`; body: undefined; answer: void }
  /** Ban or unban a customer. On the website's admin API, an admin's account (their own included), an agent's, a Telegram account linked as the owner or the agent's own account in their bot can only be changed from a panel (403). A Telegram account linked as the owner in the main bot (`/settings/owner-telegram`) is banned by the owner alone: anyone else — one of the main bot's admins working its management with the owner's seat among them — is refused (403 `این حساب تلگرام مالک فروشگاه است و مسدود نمی‌شود.`). An agent's own account in their bot is banned by the agent or the owner alone: that bot's admins are refused (403 `این حساب نماینده صاحب این ربات است و مسدود نمی‌شود.`). */
  | { method: 'PATCH'; path: `/users/${number}`; body: UserStatusRequest; answer: UserResponse }
  /** Make a customer a bot admin, or take the role back. An admin manages the shop from the bot's private chat («⚙️ مدیریت», /admin) with the owner's access in the main bot and the agent's in an agent's bot while the agency stands, can use /broadcast and the report group's buttons and, while the website lets admins in, its admin API. Taking the role (or a ban) ends their management at their next message. The role of a Telegram account linked as the owner in the main bot (`/settings/owner-telegram`) is changed by the owner alone: anyone else — one of the main bot's admins among them — is refused (403 `نقش حساب تلگرام مالک فروشگاه را فقط خود مالک عوض می‌کند.`). A role asked for in the very moment the account's Telegram account changes is a 409, nothing written: read the customer again. */
  | { method: 'PUT'; path: `/users/${number}/role`; body: UserRoleRequest; answer: UserResponse }
  /** Set a customer's personal discount («تخفیف اختصاصی»). It lasts until changed; 0 removes it. Logged with who set it. Panels only. An admin setting their own from the bot's management is a 403 (`قیمت‌های خودتان را نمی‌توانید عوض کنید؛ تخفیف اختصاصی و گروه «همکار» خودتان با مدیر دیگری است.`): another admin, or the owner, does it. */
  | { method: 'PUT'; path: `/users/${number}/discount`; body: UserDiscountRequest; answer: UserResponse }
  /** Credit or debit a customer's wallet. An admin's own wallet is a 403 (`موجودی کیف پول خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`); on the website's admin API so is an agent's, and the agent's own account in their bot (`حساب نماینده‌ها فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.`), and a Telegram account linked as the owner (`حساب مدیران فروشگاه فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.`) — another admin's is not. `UserDetailResponse.wallet_adjustable` says it in advance. */
  | { method: 'POST'; path: `/users/${number}/wallet`; body: WalletAdjustmentRequest; answer: WalletAdjustmentResponse }
  /** Make an order for a customer by hand («افزودن سفارش»), paid and delivered at once. */
  | { method: 'POST'; path: `/users/${number}/orders`; body: ManualOrderRequest; answer: ManualOrderResponse }
  /** Set a customer's groups. Replaces their groups with the ones listed. A group they join that brings referrals in (`with_referrals`) takes in the referrals they already have too, and theirs, down the chain — never one of the shop's admins or agents, nor the account of the admin asking, the chain stopping at them; a group they leave keeps their referrals. On the website's admin API, an admin's account (their own included), an agent's, a Telegram account linked as the owner or the agent's own account in their bot can only be changed from a panel (403): a «همکار» group (`agent_pricing`) would set their prices. There, a «همکار» group the customer is not in yet asks the `catalog` grant and a recent sign-in, as a granted operation does (403 `فروشگاه گذاشتن مشتری در گروه «همکار» را به مدیران وب‌سایت نسپرده است.`, or the recent sign-in's refusal); the plain groups, and a «همکار» group they are in already, ask neither. An admin putting their own account in a «همکار» group it is not in — from the bot's management, where no rule above stops it — is a 403 (`قیمت‌های خودتان را نمی‌توانید عوض کنید؛ تخفیف اختصاصی و گروه «همکار» خودتان با مدیر دیگری است.`). A 422 on `group_ids` when one is not a group of the shop. */
  | { method: 'PUT'; path: `/users/${number}/groups`; body: UserGroupsRequest; answer: UserResponse }
  /** Excuse a customer from the shop's phone rule, or hold them to it again. Excused, they are never asked for their phone number, wherever the shop asks it (`phone_required`). On the website's admin API, an admin's account (their own included), an agent's, a Telegram account linked as the owner or the agent's own account in their bot can only be changed from a panel (403). Logged with who did it. */
  | { method: 'PUT'; path: `/users/${number}/phone-exempt`; body: UserPhoneExemptRequest; answer: UserResponse }
  /** Set this customer's rule on one payment method — `allow` (its allow list: offered it even while it is switched off, whatever their account's age), `block` (its block list: never offered it, a receipt for an open payment of it refused, none of theirs approved by itself) or null (neither: the method's own rules) —, with why (`note`; left out, a rule that stays the same keeps its note and who set it). A block makes their receipts for the method already in review support's to approve by hand, the block lifted later or not. With `expected_rule` (the rule the page showed), nothing changes when they are on another list, or none, now. Logged with who did it. Answers every method as `GET` does. A 403 for the admin's own account (nobody allows or blocks themselves); on the website's admin API, for an admin's or an agent's account, or the agent's own account in their bot (a panel's to change); for a Telegram account linked as the owner, by anyone but the owner. A 404 for a method of another shop, the wallet and «خارج از فروشگاه». A 422 on `rule`, on `note` over 255 characters, or on `expected_rule` (no rule, or no longer theirs: the message says where they are now). */
  | { method: 'PUT'; path: `/users/${number}/payment-methods/${number}`; body: UserPaymentMethodRequest; answer: UserPaymentMethodsResponse }
  /** Send a customer a message from support («ارسال پیام»). The shop's bot sends it to their Telegram chat (an agent's customer hears from the agent's bot), under its text «پیام پشتیبانی به مشتری» (📩 پیام از طرف پشتیبانی) unless the bot settings' `support_header` is off; a customer with no Telegram, or who blocked the bot, gets it by email when they have one and the shop's email works. It is kept on their website either way. Plain text, at most 3,500 characters as Telegram counts them, an emoji two (422 on `text`, as for an empty one). On the website's admin API, an admin's account (their own included), an agent's, a Telegram account linked as the owner or the agent's own account in their bot is written to only from a panel (403). Answers what came of it; logged with who wrote it. Repeated with the same `Idempotency-Key`, it answers what came of the first: the customer gets the message once. */
  | { method: 'POST'; path: `/users/${number}/message`; body: UserMessageRequest; answer: UserMessageResponse }
  /** Turn off a customer's two-factor sign-in on the website. For a customer who lost the phone it was on: afterwards the password alone signs them in. The customer is notified and the log records who did it. A 422 when it is not on. */
  | { method: 'POST'; path: `/users/${number}/two-factor/disable`; body: undefined; answer: CustomerAccountResponse }
  /** Sign a customer out of the website on every device. All their sessions end; the log records who did it. */
  | { method: 'POST'; path: `/users/${number}/sessions/end`; body: undefined; answer: void }
  /** Add a customer group. */
  | { method: 'POST'; path: '/customer-groups'; body: CustomerGroupRequest; answer: CustomerGroupResponse }
  /** Reorder the customer groups. */
  | { method: 'POST'; path: '/customer-groups/reorder'; body: ReorderRequest; answer: CustomerGroupsResponse }
  /** Update a customer group. A switch left out keeps its value. Switching `with_referrals` on takes in its members' referrals at once, down the chain (never one of the shop's admins or agents, nor the account of the admin asking, the chain stopping at them). On the website's admin API, «همکار» (`agent_pricing`) is not switched on for a group one of the shop's admins is in (403): it would set an admin's prices. A panel can — but never for a group the admin asking is in themselves, from the bot's management with the owner's or the agent's seat (403 `قیمت‌های خودتان را نمی‌توانید عوض کنید؛ تخفیف اختصاصی و گروه «همکار» خودتان با مدیر دیگری است.`). */
  | { method: 'PUT'; path: `/customer-groups/${number}`; body: CustomerGroupRequest; answer: CustomerGroupSavedResponse }
  /** Delete a customer group. Its members just leave it. Its cashback rules are deleted with it. A 422 while a card-to-card card is shown to it alone (it would be shown to everyone): the message names the cards (the first three, the rest counted); give them another group, or none, first. */
  | { method: 'DELETE'; path: `/customer-groups/${number}`; body: undefined; answer: void }
  /** Retry delivering a paid order whose delivery failed or stalled. A delivery that fails again is a 200 with the order still `failed` (`notes` says why). A 422 on `status` for an order that is not stuck, or that is being delivered at that moment. */
  | { method: 'POST'; path: `/orders/${number}/retry`; body: undefined; answer: OrderResponse }
  /** Cancel an unpaid order. Its open payments are cancelled with it, including one whose receipt waits for review. A 422 on `status` when it is no longer unpaid, or on `note` over 300 characters. */
  | { method: 'POST'; path: `/orders/${number}/cancel`; body: NoteRequest; answer: OrderResponse }
  /** Give an order's gift again («دوباره بده»): one still waiting, or one that could not be given (`OrderGift.retry`). A gift of any other status, or of an order not delivered, is refused, as is one nothing can give now: the message says why, and the gift stands as it did. */
  | { method: 'POST'; path: `/orders/${number}/gifts/${number}/give`; body: undefined; answer: OrderResponse }
  /** Reject receipts waiting for review in bulk: the payments `ids` names, or `all` of them (the oldest 100 a request). */
  | { method: 'POST'; path: '/payments/dismiss'; body: DismissReceiptsRequest; answer: DismissReceiptsResponse }
  /** Approve a payment and deliver what it paid for. With a receipt in review, or by hand without one. */
  | { method: 'POST'; path: `/payments/${number}/approve`; body: PaymentApproveRequest | undefined; answer: PaymentResponse }
  /** Attach one of those deposits to this payment: Rikhtam sends it to the shop again, named for the payment, and it approves the payment when it covers its order's price — delivered, and the customer told, as by a bank SMS. The answer is the payment as it stands after, with Rikhtam's word (`message`) and its fee. */
  | { method: 'POST'; path: `/payments/${number}/rikhtam`; body: PaymentRikhtamRequest; answer: PaymentRikhtamAttachResponse }
  /** Reject a receipt. The payment fails with the note, its order stays open to be paid again, and the customer is told. A 422 on `status` for a payment with no receipt in review (another decision came first), or on `note` over 300 characters. */
  | { method: 'POST'; path: `/payments/${number}/reject`; body: NoteRequest; answer: PaymentResponse }
  /** Cancel an unpaid payment and its open order. If another payment of the order has a receipt waiting for review, only this payment is cancelled and the order stays open for that review. On an online payment held after its order closed (`held`, `cancelled` already) it is support's word that they settled it: nothing moves. A 422 on `status` when its state does not allow it (`actions.cancel`), or on `note` over 300 characters; a 409 on `status` when it is no longer in the `expected_status` sent, nothing changed. */
  | { method: 'POST'; path: `/payments/${number}/cancel`; body: PaymentCancelRequest; answer: PaymentResponse }
  /** Remind the customer to pay. The answer says whether the reminder reached them (`delivery`). Repeated with the same `Idempotency-Key`, it answers what came of the first, and nothing more is sent. A 422 on `status` when the payment no longer waits for the customer (`actions.remind`). */
  | { method: 'POST'; path: `/payments/${number}/remind`; body: undefined; answer: ReminderResponse }
  /** Ask an online payment's gateway what came of it, and act on its word: paid, the payment settles — its order delivered, or, the order closed, the money into the customer's wallet — and the customer is told; its page closed unpaid, the payment fails; still waiting, nothing changes. `state` says which. Nobody decides it by hand: only the gateway's word moves it. */
  | { method: 'POST'; path: `/payments/${number}/check`; body: undefined; answer: PaymentCheckResponse }
  /** Give an online payment's gateway the transaction id its own panel shows for this payment, for a customer who paid and never came back to the shop: it is kept on the payment and asked of the gateway as the customer's return would have been, and the gateway's answer acts as in `POST …/check` — paid (for this payment's amount and number only), it settles, into its order or, the order closed, the customer's wallet, and the customer is told. Nobody decides it by hand: only the gateway's word moves it — settled by it, the payment names who of support gave the id (`reviewer`), and the log says so. `asked` is true. */
  | { method: 'POST'; path: `/payments/${number}/transaction`; body: PaymentTransactionRequest; answer: PaymentCheckResponse }
  /** Retry the delivery of what a paid payment bought. As `POST /orders/{id}/retry`: a delivery that fails again is a 200 with the order still `failed`, and a payment whose order is not stuck a 422 on `status`. */
  | { method: 'POST'; path: `/payments/${number}/retry`; body: undefined; answer: PaymentResponse }
  /** Refund a paid payment. For a purchase, a renewal or an agent's traffic, the amount goes to the customer's wallet; a wallet top-up is taken back out of the wallet, and the commission it earned the customer's referrer out of theirs (any other refund's commission stands: its money stays in the shop). What the order gave a service is taken back first: a purchase's service removed (its client off its panel, the service off the shop), a renewal's or an extra's term and traffic taken off the service and its device limit put back (an extra's devices while their period lasts), once; the gifts the order came with too — free services deleted, discount codes switched off, wallet credit taken out of the amount —, but what a code used took off, and a free service paid for since or handed to another customer (`PaymentRow.gifts` says which); in an agent's shop the traffic it drew goes back to the agent. A 422 on `note` over 190 characters (it becomes the wallet line's description) or on `status`, and also when what the order added is gone or cannot be taken back (a top-up already spent, or its commission by the referrer, an agent's traffic already sold, a service whose panel fails, a purchase's service another paid or open order holds, a service handed to another customer since): then nothing is refunded. Refused (422 on `status`) for an order of a service support deleted giving money back (`SubscriptionDeleteRequest.refund_amount`): part of it went back then («بخشی از این سفارش با حذف سرویسش برگردانده شده است.»), or — an order that delete did not count — it was closed with the service («این سفارش با حذف سرویسش بسته شده است؛ بازپرداخت کامل آن ممکن نیست.»). Refused too, nothing refunded, for a delivered renewal or extra of a service on a server that sells fixed packages, whose package is never taken back («این سرور پکیجی است؛ تمدید یا افزودنی روی آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد. …»: delete the service and refund its purchase, or credit the wallet by hand; `actions.refund` false). A service switched off stays off. A 403 for an admin's own payment. With `refund_fingerprint`, a 409 on `status`, nothing refunded, once what the refund takes back or gives is no longer what the row showed (the order delivered since): read the payment again. The service's own refusals come as they are, nothing refunded: a 409 while another change to it is running, a 429 past the shop's panel operations (as `POST /subscriptions/{id}/sync`). */
  | { method: 'POST'; path: `/payments/${number}/refund`; body: RefundRequest; answer: PaymentResponse }
  /** Refresh a service from its panel: its usage, term and link, and — on a server that hands configs — its configs read again (one that could not be read keeps the configs read last). A service its panel no longer has comes back `deleted`. A 422 on `status` for a service gone from its panel already; a 502 under `panel` when the panel does not answer; a 429 with `Retry-After` past the shop's 60 panel operations a minute (the owner in the main shop is not counted). */
  | { method: 'POST'; path: `/subscriptions/${number}/sync`; body: undefined; answer: SubscriptionResponse }
  /** Add days and traffic to a service, on top of what it has. Each request adds what it asks, so send an `Idempotency-Key`: repeated with it, the request answers the service as it is and adds nothing. A 422 on `status` for a service that can take none (`actions.extend`), one switched off on its panel, or — asked by anyone but the owner — in an agent's shop whose selling is suspended; on `days` or `traffic_gb` for an amount out of bounds or one the service does not take, on `traffic_gb` too when it is more than the agent has left; on `grant` for neither days nor traffic; on `note` over 300 characters. A 403 for a shop admin's own service. A 502 under `panel` when the panel fails it — or gave no answer and may have added it: look at the service before adding again (the same request repeated with its key is then a 409). A 409 while another change to the service is running. A 429 as `POST …/sync`. */
  | { method: 'POST'; path: `/subscriptions/${number}/extend`; body: SubscriptionExtensionRequest; answer: SubscriptionResponse }
  /** Switch a service off on its panel. The customer is notified, with the note. A 422 on `status` when it is not active, or on `note` over 300 characters; a 403 for a shop admin's own service; a 409 while another change to it is running; a 502 under `panel` when the panel fails it (its message says so when the switch may have been made all the same: asking again is safe); a 429 as `POST …/sync`. */
  | { method: 'POST'; path: `/subscriptions/${number}/disable`; body: NoteRequest; answer: SubscriptionResponse }
  /** Switch a service back on. The customer is notified. For one support switched off (a 422 on `status` otherwise: an ended one needs a renewal); refused besides as `POST …/disable` is (403, 409, 429, 502). */
  | { method: 'POST'; path: `/subscriptions/${number}/enable`; body: undefined; answer: SubscriptionResponse }
  /** Move a service to another server. It keeps its remaining days and traffic. A target delivering configs alone that gives the new client none, or fails to, has that client taken back and the service stays: a 502 under `target` («سرور مقصد «…»: … کانفیگی نداد؛ …», then the panel's reason in the reader's words). A target delivering the link and configs takes the service without them; they are read when it is next opened. A 422 on `server_id` for a target that can take no service (none chosen, full, switched off, selling fixed packages, kept from the shop by the owner), or on `status` for a service that cannot be moved, or left on a panel that answers (`leave_previous`); a 502 under `previous` or `target`, whichever panel failed — under `previous`, `leave_previous` moves it without that panel; a 403 for a shop admin's own service; a 409 while another change to it is running; a 429 as `POST …/sync`. */
  | { method: 'POST'; path: `/subscriptions/${number}/move`; body: SubscriptionMoveRequest; answer: SubscriptionResponse }
  /** Delete a service from its panel and from the shop. With `refund_amount` above 0, that much of what was paid for its current period goes to the customer's wallet in the same commit as the delete takes the service off the shop — a wallet line naming the service and what was paid, «بازگشت وجه سرویس amir_1 (از ۳۰۰٬۰۰۰ تومان پرداختی دوره فعلی)» — and the delete notice says so; each counted order keeps its share (`orders.refunded_amount`), in an agent's shop the traffic left of what the counted orders delivered goes back to the agent's pool — unless the client stays on its panel (`leave_panel`): it goes on using that traffic —, and a full refund of their payments, and of the service's other standing orders, is refused after. What was paid is worked out again at the delete, as `GET /subscriptions/{id}/refund-quote` does: a 422 on `refund_amount` for one that is no whole Toman, above what was paid («… بیشتر است»), above 0 for a service with nothing paid or one that ended, or when the quote is no longer the one `refund_fingerprint` names — the quote's `fingerprint` the amount was chosen from: a renewal delivered or a payment refunded since, another order counted in place of one of the same price, the same orders counting otherwise, or the shop's rule or fee changed (`PUT /bot/settings/refunds`); the message names what was paid now and the amount worked out now, and the amount is to be chosen again (found as the service is removed, after its panel took the delete, the service stays in the shop, marked deleted when its client is gone). A `refund_fingerprint` sent with nothing given back holds the delete to its quote too: the same 422 on `refund_amount` once it changed (a renewal paid since). A 422 on `refund_fingerprint` for a `refund_amount` above 0 sent without one. On the website's admin API a `refund_amount` above 0 asks the `refunds` grant too (403 without). A 422 on `status` while an order of the service is not finished with — unpaid, being delivered, or failed and waiting for a retry (`pending`, `paid`, `processing`, `failed`) —, which it names: «سفارش #142 این سرویس هنوز تمام نشده است …»; deliver, cancel or refund that order first. A 403 for a shop admin's own service. A service the wallet pays as it is used («پرداخت به ازای مصرف», `metered`) has what it used last read from its panel and charged before it goes: a 422 on `status` while its panel does not answer then (it stays, metered still: «پنل الان در دسترس نیست؛ …»), on `leave_panel` for one whose client is still on its panel, and on `refund_amount` above 0 (no period to take a share of). A 422 on `status` too for `leave_panel` while the panel answers (the owner in the main shop may always). A 502 under `panel` when the panel fails the delete — the service stays; its message says so when the client may be gone all the same: asking again is safe —, a 409 while another change to the service is running, and a 429 as `POST …/sync`. */
  | { method: 'POST'; path: `/subscriptions/${number}/delete`; body: SubscriptionDeleteRequest; answer: void }
  /** Hand a service to another customer of the shop («انتقال سرویس»), found by their numeric Telegram id — support may whatever `transfer_enabled` says. The service keeps its link, term and traffic; its «تمدید خودکار» goes off; both customers are told in the bot — the new one, where its panel can change the link, that the previous one keeps it until they do; a renewal or an extra of it the previous customer left unpaid is cancelled, noted «سرویس این سفارش به حساب دیگری منتقل شد» (one whose receipt waits for review stays, and fails at its delivery), and the previous customer's message names them; the report group's «خریدها» topic hears of it; and its client on the panel takes the new customer's Telegram id and comment, its name unchanged (a panel that fails that is logged, and the transfer stands). A 422 on `status` for a free test account, a service gone from its panel, or one being changed on its panel right then (a delivery under way: try again in a moment); on `telegram_id` for an id that is no number, that names no customer of this shop (they must have started the bot once), the service's own customer, a banned account, or the admin themselves. A 403 for a shop admin's own service. */
  | { method: 'POST'; path: `/subscriptions/${number}/transfer`; body: SubscriptionTransferRequest; answer: SubscriptionResponse }
  /** Answer a ticket as support. Send JSON, or a form to attach a picture. The ticket becomes answered (a closed ticket reopens), the customer is notified (in Telegram with the picture, else by email) and the report group gets the answer. A 422 on `body` (1 to 4000 characters), on `file` (a JPEG, PNG or WebP, at most 10 MB) or on `status` once the ticket has 200 messages. A 503 while the host has less than 200 MB of free disk, or once the shop's uploads for the day reach 1024 MB. A form larger than PHP accepts is a 413; a form field that is not UTF-8 is a 422 on that field. */
  | { method: 'POST'; path: `/tickets/${number}/messages`; body: TicketMessageRequest | TicketMessageUploadRequest; answer: TicketResponse }
  /** Close a ticket. The customer and the report group are notified. A 422 on `status` when it is already closed. */
  | { method: 'POST'; path: `/tickets/${number}/close`; body: undefined; answer: TicketResponse }
  /** Reopen a closed ticket. It waits for support again, and its rating is cleared. A 422 on `status` when it is not closed. */
  | { method: 'POST'; path: `/tickets/${number}/reopen`; body: undefined; answer: TicketResponse }
  /** Approve a pending or rejected review. The website shows it from now on (the Store API's `GET /reviews`). A 403 for an admin's own review; a 422 on `status` when it is already approved. */
  | { method: 'POST'; path: `/reviews/${number}/approve`; body: undefined; answer: ReviewResponse }
  /** Reject a pending or approved review. It is kept but no longer shown on the website. A 403 for an admin's own review; a 422 on `status` when it is already rejected. */
  | { method: 'POST'; path: `/reviews/${number}/reject`; body: undefined; answer: ReviewResponse }
  /** Delete a review, whatever its status. A 403 for an admin's own review. */
  | { method: 'DELETE'; path: `/reviews/${number}`; body: undefined; answer: void }
  /** Listen to the bank SMS, or stop. Listening, a new card-to-card payment asks a sum no other payment a late SMS may still name asks (a few Toman above its order, within the method's most), and a deposit of that sum approves it; once no such sum is left it asks the order's own amount, shared with another, and its SMS approves nothing by itself (the receipt does). The key is made the first time. */
  | { method: 'PUT'; path: '/deposits/settings'; body: DepositSettingsRequest; answer: DepositSettingsResponse }
  /** A new key for the webhook: the old one stops working at once, and the phone app must be given the new one. */
  | { method: 'POST'; path: '/deposits/settings/key'; body: undefined; answer: DepositSettingsResponse }
  /** Connect Rikhtam (rikhtam.com, «ریختم») by its gateway's «کلید امنیتی»: the shop registers its own address (`rikhtam.callback_url`) with that gateway, then keeps the key (encrypted) and switches «تایید خودکار واریز» on. Rikhtam then sends each deposit of the gateway's bank account to the shop, and one whose sum a single open card-to-card payment asks approves it. */
  | { method: 'PUT'; path: '/deposits/settings/rikhtam'; body: RikhtamConnectRequest; answer: DepositSettingsResponse }
  /** Forget the Rikhtam key and what its registration said: a deposit or crypto word signed with it alone is refused from then on (a Rikhtam crypto method keeps its own key). */
  | { method: 'DELETE'; path: '/deposits/settings/rikhtam'; body: undefined; answer: DepositSettingsResponse }
  /** Register the shop's address with its Rikhtam gateway again (after the site moved): the refusals of `PUT …/rikhtam`, a 422 on `secret` — and one while Rikhtam is not connected. */
  | { method: 'POST'; path: '/deposits/settings/rikhtam/hook'; body: undefined; answer: DepositSettingsResponse }
  /** Add a payment method. Names a driver and fills in that driver's form. A method whose gateway takes its webhook address from the shop (Rialit) has the shop's registered there when the gateway has none (`webhook`); the save never fails for the gateway's sake. */
  | { method: 'POST'; path: '/payment-methods'; body: PaymentMethodCreateRequest; answer: PaymentMethodSavedResponse }
  /** Reorder the payment methods. */
  | { method: 'POST'; path: '/payment-methods/reorder'; body: ReorderRequest; answer: PaymentMethodsResponse }
  /** Update a payment method. Sends its driver's form again: a card method's with its cards, the wallet's its label, bounds and switch. A Rialit method has the shop's webhook address registered as at `POST /payment-methods` (`webhook`). A 404 for «خارج از فروشگاه», as for no row. */
  | { method: 'PUT'; path: `/payment-methods/${number}`; body: PaymentMethodUpdateRequest; answer: PaymentMethodSavedResponse }
  /** Switch a payment method on or off. A method whose driver is no longer installed is only switched off or deleted: switching it on is a 422 on `enabled` (`درایور این روش نصب نیست؛ فقط می‌شود آن را خاموش یا حذف کرد.`). A 404 for «خارج از فروشگاه». */
  | { method: 'PATCH'; path: `/payment-methods/${number}`; body: PaymentMethodSwitchRequest; answer: PaymentMethodResponse }
  /** Delete a payment method. A 409 for the wallet, which cannot be deleted, and for a method payments were made with (switch it off instead); «خارج از فروشگاه» is not found (404). */
  | { method: 'DELETE'; path: `/payment-methods/${number}`; body: undefined; answer: void }
  /** Register the shop's webhook address with the method's gateway: where it has none; where it has another (one account for another site too, maybe), only with `replace`; where it has the shop's, nothing. Rialit tells the account's owner of each change on Telegram and by email, and takes 20 security changes an hour. A 422 on `driver` as `GET`; what Rialit would not do is no error, but the state and why (`message`). */
  | { method: 'POST'; path: `/payment-methods/${number}/webhook`; body: PaymentMethodWebhookRequest; answer: PaymentMethodWebhookResponse }
  /** Put a customer of the shop on the method's allow list or block list (MethodRule), with why (`note`); one on the other list already moves to this one, the note replaced; one on this list already keeps their note and who set it unless a `note` is sent (nothing changes then, `updated_at` neither). A block makes their receipts for the method already in review support's to approve by hand, the block lifted later or not. With `expected_rule` (what the screen showed for them), nothing changes when they are on another list, or none, now. Logged with who did it (`created_by`). A 403 for the admin's own account (nobody allows or blocks themselves), and for an account linked as the owner by anyone but the owner. A 422 on `user_id` for no customer of the shop, on `rule`, on `note` over 255 characters, on `expected_rule` (no rule, or no longer theirs: the message says where they are now). A 404 for the wallet and «خارج از فروشگاه». */
  | { method: 'POST'; path: `/payment-methods/${number}/users`; body: PaymentMethodUserCreateRequest; answer: PaymentMethodUserResponse }
  /** Move a customer on one of the method's lists to the other, or change why (`note`; left out, the same list keeps the note and who set it). With `expected_rule` (the list the screen showed them on), nothing changes when they are on the other list now. Logged with who did it. A 403 for the admin's own account, and for an account linked as the owner by anyone but the owner. A 404 for a customer on neither list (`POST /payment-methods/{id}/users` puts one there), the wallet and «خارج از فروشگاه». A 422 on `rule`, on `note` over 255 characters, or on `expected_rule` (no rule, or no longer theirs: the message says where they are now). */
  | { method: 'PUT'; path: `/payment-methods/${number}/users/${number}`; body: PaymentMethodUserRequest; answer: PaymentMethodUserResponse }
  /** Take a customer off the method's lists: its own rules hold for them again (its switch, its account age). With `rule` (the list the screen showed them on), only off that list: on the other one now — another admin moved them meanwhile — nothing is taken off (a block is never lifted unseen) and it is a 422 on `rule` saying where they are now («این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ …»): show the row again as it is. Logged with who did it. A 403 for the admin's own account, and for an account linked as the owner by anyone but the owner. A 404 for a customer on neither list (taken off meanwhile too). A 422 on `rule` that is no list. */
  | { method: 'DELETE'; path: `/payment-methods/${number}/users/${number}`; body: undefined; answer: void }
  /** Save one group of the bot's settings, whole. Answers every setting as saved. */
  | { method: 'PUT'; path: `/bot/settings/${BotSettingsGroup}`; body: BotSettingsRequest; answer: BotSettingsSaved }
  /** Upload a custom QR background. */
  | { method: 'POST'; path: '/bot/qr-background'; body: QrBackgroundRequest; answer: QrBackgroundResponse }
  /** Reset the QR background to the default picture. */
  | { method: 'DELETE'; path: '/bot/qr-background'; body: undefined; answer: QrBackgroundResponse }
  /** Add a required channel by its link, @handle or id. It is looked up with Telegram: a 422 on `link` when it is not found, already listed, or the bot is not an admin there; a 502 while Telegram cannot be reached. */
  | { method: 'POST'; path: '/bot/channels'; body: BotChannelRequest; answer: BotChannelResponse }
  /** Reorder the required channels. */
  | { method: 'POST'; path: '/bot/channels/reorder'; body: ReorderRequest; answer: BotChannelsResponse }
  /** Check a channel with Telegram again. */
  | { method: 'POST'; path: `/bot/channels/${number}/check`; body: undefined; answer: BotChannelResponse }
  /** Remove a required channel. */
  | { method: 'DELETE'; path: `/bot/channels/${number}`; body: undefined; answer: void }
  /** The settings search's favorites, in the user's order — the whole list each time. An id the panel no longer knows (a setting since removed) is kept as it is: the panel leaves it out. */
  | { method: 'PUT'; path: '/preferences/favorites'; body: PanelFavoritesRequest; answer: PanelPreferencesResponse }
  /** Whether the shop's backup goes to its report group's «پشتیبان‌گیری» topic (the `report_backups` switch of the bot settings). */
  | { method: 'PUT'; path: '/backups/auto'; body: BackupsAutoRequest; answer: BackupsResponse }
  /** Check a backup file to restore and describe it, before anything moves: made by this installation and unchanged, by this version or an older one, of this panel's scope (and shop). A 422 under `file` says why one is refused. The file waits under the token for 30 minutes. A file made before 0.11.0 (it holds each bot's webhook address with its secret) is the owner's and the agent's themselves alone: an admin working a bot's management with their seat is refused it (403 `این فایل پشتیبان پیش از نسخه 0.11.0 ساخته شده و رمز Webhook ربات‌ها در آن است؛ دریافت و بازگردانی‌اش فقط با خود مالک یا خود نماینده است.`). */
  | { method: 'POST'; path: '/backups/inspect'; body: BackupInspectRequest; answer: BackupInspectionResponse }
  /** Restore the file an inspection kept, all of it or nothing — the state now kept first, to download (`kept`). A shop's restore touches its own rows alone and signs its customers out of its website and mini app; the clients of its «پرداخت به ازای مصرف» services sold since the backup are removed from their panels, and with more of them now than the inspection's `warnings` said, it is refused (422 under `file`): inspect the file again; the whole installation's signs every shop's customers out. The panels' own sign-ins stay. The whole installation's keeps each bot's webhook secret as it is now (a bot deleted since comes back with none), and every restore keeps the webhook addresses it brings back without their secret. A file made before 0.11.0 is refused to an admin working a bot's management with its owner's or agent's seat, as at the inspection (403). */
  | { method: 'POST'; path: '/backups/restore'; body: BackupRestoreRequest; answer: BackupRestoreResponse }
  /** Disconnect the report group. The bot stays in the group. */
  | { method: 'DELETE'; path: '/bot/report-group'; body: undefined; answer: ReportGroupResponse }
  /** Make a one-time link that adds the bot to a group with topics. Any older link stops working. A 422 on `link` while the bot's username is not known yet. */
  | { method: 'POST'; path: '/bot/report-group/link'; body: undefined; answer: ReportGroupResponse }
  /** Check the report group with Telegram again: its title, its topics and the bot's rights; when all is well, the topics it lacks are made. A 422 on `group` while none is connected; a 502 while Telegram cannot be reached (nothing changes). */
  | { method: 'POST'; path: '/bot/report-group/check'; body: undefined; answer: ReportGroupResponse }
  /** Send a test message to every topic whose reports are on. They are queued, and sent at once as far as Telegram allows. A 422 on `group` while none is connected. */
  | { method: 'POST'; path: '/bot/report-group/test'; body: undefined; answer: ReportGroupTestResponse }
  /** Save a keyboard. */
  | { method: 'PUT'; path: `/keyboards/${string}`; body: KeyboardRequest; answer: KeyboardResponse }
  /** Reset a keyboard to the default layout. */
  | { method: 'POST'; path: `/keyboards/${string}/reset`; body: undefined; answer: KeyboardResponse }
  /** Clear a referral alert. The referrer earns start gifts and plan rewards again from now on; rewards withheld meanwhile are not paid later. An admin cannot clear an alert on themselves (403). An alert already cleared is a 404; a 422 on `status` when another request cleared it meanwhile. */
  | { method: 'POST'; path: `/referrals/alerts/${number}/clear`; body: undefined; answer: void }
  /** Save the schedule. */
  | { method: 'PUT'; path: '/schedule'; body: ScheduleRequest; answer: ScheduleResponse }
  /** Save any part of the settings: a currency's fields (only those sent), a global number, a source's form. Checked against the settings as they stand, every refusal at once under its field (`currencies.USDT.sources`, `currencies.USD.symbols.wallex`, `sources.tgju.base_url`, `threshold`…; `currencies` or `sources` that is no object under its own name; `max_age_hours` below twice the `update_rates` task's interval), nothing kept until all of it passes. Saved between two readings of the rates: a reading at it is waited for up to a minute, then a 409 (`نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.`) with nothing kept. A manual rate is used at once. */
  | { method: 'PATCH'; path: '/rates/settings'; body: RatesSettingsRequest; answer: RatesResponse }
  /** «دریافت دوباره»: the rates read from their sources now, as the task reads them. A 409 while another reading is at it (`نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.`). */
  | { method: 'POST'; path: '/rates/refresh'; body: undefined; answer: RatesResponse }
  /** «تست»: one source asked now, with its saved settings or the form values sent, for every currency of the catalog it reads (its symbols, the owner's where named) — its quotes in Toman, or its failure in the owner's words (`error`). Nothing is kept. A 422 on `source` for no such source, or the manual rate (`نرخ دستی را خودتان وارد می‌کنید و چیزی برای تست کردن ندارد.`); on `values.<field>` for a form value refused. */
  | { method: 'POST'; path: '/rates/test'; body: RatesTestRequest; answer: RatesTestResponse }
  /** «پذیرفتن»: the rate held (past the spike bound) or the first rate waiting accepted — the one the owner saw, `rate` as `held_rate` shows it, or the one a reading put there since when it is within `agreement` percent of it: that one, as it is now, becomes the live and the pricing rate, dated when it was read (or priced by its source, if earlier). A 409 on `rate` when a reading put one further than that there meanwhile (`نرخ پیشنهادی همین حالا عوض شد؛ صفحه را تازه کنید و نرخ تازه را ببینید.`), or no field while a reading is at it (`نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.`); a 422 on `currency` for a currency switched off (`این ارز خاموش است؛ اول آن را در «نرخ ارز» روشن کنید.`) or with nothing to accept, on `rate` for one older than the owner's limit (`نرخ پیشنهادی قدیمی است؛ اول «دریافت دوباره» را بزنید.`). */
  | { method: 'POST'; path: '/rates/accept'; body: RatesAcceptRequest; answer: RatesResponse }
  /** Save the agency program's settings. */
  | { method: 'PUT'; path: '/agency/settings'; body: AgencySettingsRequest; answer: AgencySettingsResponse }
  /** Approve an agency request; the customer is notified. A request to become an agent (`kind` join) takes `AgencyTermsRequest`: the level and the starting credit, and the terms of selling — `expires_at` and `monthly_minimum`, the program's (`term_days`, `monthly_minimum`) while left out. A renewal (`kind` renewal) takes `AgencyRenewalRequest`: the agent's new end. A request to become an agent approved in the very moment its customer's Telegram account changes is a 409, the request still waiting. */
  | { method: 'POST'; path: `/agency/requests/${number}/approve`; body: AgencyApproveRequest; answer: AgencyRequestResponse }
  /** Reject an agency request — to become an agent, or a renewal. The customer is notified, with the note. */
  | { method: 'POST'; path: `/agency/requests/${number}/reject`; body: NoteRequest; answer: AgencyRequestResponse }
  /** Change an agent's level and credit, and their terms of selling — `expires_at` and `monthly_minimum`, each kept while left out. The id is the agent's customer id. An end that lies ahead (or none) lifts a suspension for an end passed; no minimum lifts one for the minimum; an end passed suspends at once. The agent is notified of a change, and the answer says whether the notice reached them. One of the main bot's admins who is this agent is refused it, as every change of their own agency here (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`): another admin, or the owner, makes it. */
  | { method: 'PUT'; path: `/agency/agents/${number}`; body: AgencyTermsRequest; answer: AgentChangedResponse }
  /** End an agency. The agent's bot stops; the agent is notified, with the note. An admin who is this agent is refused it (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`). */
  | { method: 'POST'; path: `/agency/agents/${number}/revoke`; body: NoteRequest; answer: void }
  /** Adjust an agent's traffic. A negative `gb` takes traffic away. An admin who is this agent is refused it (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`). */
  | { method: 'POST'; path: `/agency/agents/${number}/traffic`; body: TrafficAdjustmentRequest; answer: AgentResponse }
  /** Suspend an agent's selling by hand: their shop takes no purchase, renewal, extra traffic, time or devices, wallet top-up or free test until it is resumed (`/resume`), while their bot, panel and existing services keep working. Over a suspension for another reason. The agent is notified, with the note. A 422 on `status` while it is suspended by hand already, or for a customer who is no agent. An admin who is this agent is refused it (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`). */
  | { method: 'POST'; path: `/agency/agents/${number}/suspend`; body: NoteRequest; answer: AgentResponse }
  /** Resume an agent's selling, whatever suspended it. The agent is notified. A 422 on `status` while their agency's end has passed (extend it with `PUT /agency/agents/{id}` instead), while it is not suspended, or for a customer who is no agent. An admin who is this agent is refused it (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`). */
  | { method: 'POST'; path: `/agency/agents/${number}/resume`; body: undefined; answer: AgentResponse }
  /** Keep exactly these servers and plans from an agent's shop. A hidden server sells none of their plans, gives no free test and takes no service they move to it — the services they have there keep working, renewed and given extras, and the owner's own moves (a server's services, or one service from their shop) still carry theirs; a hidden plan is not sold («پنهان‌شده توسط پشتیبانی» in their panel, which calls the owner «پشتیبانی فروشگاه اصلی»), and they cannot show it again. Both lists are sent every time, an empty one for none. A 422 on `server_ids` or `plan_ids` for a list left out or longer than 1000, or for one that is not there (or not the agent's plan). An admin who is this agent is refused it (403 `نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.`). */
  | { method: 'PUT'; path: `/agency/agents/${number}/hidden`; body: AgentHiddenRequest; answer: AgentHiddenSavedResponse }
  /** Add an agency level. */
  | { method: 'POST'; path: '/agency/levels'; body: AgencyLevelRequest; answer: AgencyLevelResponse }
  /** Reorder the agency levels. */
  | { method: 'POST'; path: '/agency/levels/reorder'; body: ReorderRequest; answer: AgencyLevelsResponse }
  /** Update an agency level. */
  | { method: 'PUT'; path: `/agency/levels/${number}`; body: AgencyLevelRequest; answer: AgencyLevelResponse }
  /** Delete an agency level. Refused (409) while agents are on it. */
  | { method: 'DELETE'; path: `/agency/levels/${number}`; body: undefined; answer: void }
  /** Remove a premium emoji from the picker. Texts that use it keep it. A 404 for one the picker does not have. */
  | { method: 'DELETE'; path: `/bot/custom-emojis/${string}`; body: undefined; answer: void }
  /** Save the switch and the map. Turning it on is refused (422 on `enabled`) until the bot was found able to send premium emoji (`can_enable`); a premium emoji new to the map must be one the bot knows (`…/custom-emojis`). */
  | { method: 'PUT'; path: '/bot/premium-texts'; body: PremiumTextsRequest; answer: PremiumTextsResponse }
  /** The bot of the shop on screen sends a short message with a premium emoji and reads whether Telegram kept it — to the owner's Telegram accounts linked to the panel (the main shop) or to the agent (their bot's shop) —, records the answer in `status` and deletes the message. A 422 on `check` when the bot knows no premium emoji yet, has nowhere to send, or could not send. */
  | { method: 'POST'; path: '/bot/premium-texts/check'; body: undefined; answer: PremiumTextsResponse }
  /** Save a text's wording. */
  | { method: 'PUT'; path: `/bot/texts/${string}`; body: BotTextRequest; answer: BotTextResponse }
  /** Reset a text to its default wording. */
  | { method: 'POST'; path: `/bot/texts/${string}/reset`; body: undefined; answer: BotTextResponse }
  /** «بازگرداندن پیش‌فرض‌ها»: add the default platforms the shop lacks (by name) and the default guides its platforms lack (by title), switched on, after the shop's own. Nothing the shop has is changed, moved or deleted, and what would pass the limits is left out. Returns how many of each it added (none: the shop has them all). */
  | { method: 'POST'; path: '/tutorials/defaults'; body: undefined; answer: TutorialDefaultsResponse }
  /** Add a platform, after the others. A 422 on `name` (1 to 64 characters, unique in the shop), on `emoji_id` (digits; the name must then start with an emoji), on `kind` (not a TutorialPlatformKind) or on `note` (Telegram HTML as the bot texts take it, at most 1024 characters as shown), or on `status` once the shop has 20 platforms. */
  | { method: 'POST'; path: '/tutorials/platforms'; body: TutorialPlatformRequest; answer: TutorialPlatformResponse }
  /** Reorder the platforms. */
  | { method: 'POST'; path: '/tutorials/platforms/reorder'; body: ReorderRequest; answer: TutorialsResponse }
  /** Update a platform: the same form, and the same refusals, as adding one. */
  | { method: 'PUT'; path: `/tutorials/platforms/${number}`; body: TutorialPlatformRequest; answer: TutorialPlatformResponse }
  /** Switch a platform on or off. Customers see one switched on that has a guide switched on. */
  | { method: 'PATCH'; path: `/tutorials/platforms/${number}`; body: ActivationRequest; answer: TutorialPlatformResponse }
  /** Delete a platform with its guides and their media; the media's files go once the deletion is saved. */
  | { method: 'DELETE'; path: `/tutorials/platforms/${number}`; body: undefined; answer: void }
  /** Reorder a platform's guides, by the ids of its own guides (any other id is passed over). */
  | { method: 'POST'; path: `/tutorials/platforms/${number}/guides/reorder`; body: ReorderRequest; answer: TutorialPlatformResponse }
  /** Add a guide to a platform, after its others. A 422 on `platform_id` (no platform of the shop), on `title` (1 to 64 characters, unique on its platform), on `emoji_id`, on `body` (Telegram HTML as the bot texts take it, at most 4096 characters as shown), on `links` (at most 6, each a `label` of 1 to 32 characters and an http or https `url` as TutorialLink says) or on `import_url` (TutorialGuideRequest says what it takes), or on `status` once the platform has 30 guides. */
  | { method: 'POST'; path: '/tutorials/guides'; body: TutorialGuideRequest; answer: TutorialGuideResponse }
  /** Update a guide: the same form, and the same refusals, as adding one. Another `platform_id` moves it to that platform, after its guides. */
  | { method: 'PUT'; path: `/tutorials/guides/${number}`; body: TutorialGuideRequest; answer: TutorialGuideResponse }
  /** Switch a guide on or off, or mark it ⭐ «پیشنهادی» or not: either, or both. */
  | { method: 'PATCH'; path: `/tutorials/guides/${number}`; body: TutorialGuidePatchRequest; answer: TutorialGuideResponse }
  /** Delete a guide with its media; their files go once the deletion is saved. */
  | { method: 'DELETE'; path: `/tutorials/guides/${number}`; body: undefined; answer: void }
  /** Copy a guide to a platform of the shop — its own too —, after that platform's guides: its steps, install links, import address, premium emoji and media in order. The copy is switched off (a draft customers do not see until it is switched on) and not featured. Without a `title` it keeps the guide's when that is free on the platform, else «… (کپی)», «… (کپی ۲)» and on up to «… (کپی ۹)» — picked as the copy is saved, by the database's comparison of titles, so two copies at once get different ones. A file on the host is copied (an agent's shop: all of them within its quota, else nothing is copied: a 422 on `file`); one only the shop's bot holds keeps its Telegram file id; one neither holds, or whose state could not be read, is left out (`left_out`). A 422 on `platform_id` (no platform of the shop), on `title` (1 to 64 characters, unique on the platform; no free name found), or on `status` once the platform has 30 guides. A 503 while the host's disk is nearly full. */
  | { method: 'POST'; path: `/tutorials/guides/${number}/copy`; body: TutorialGuideCopyRequest; answer: TutorialGuideCopyResponse }
  /** Add a media item to a guide, after its others: a file as a form (`file`, with an optional `caption`), kept in the shop's own folder, or a link as JSON (`kind` link, its `url`, its button's `label`, a `caption`). A file's kind is told by its content: a JPEG, PNG or WebP picture is a `photo` (at most 10 MB), an MP4 a `video` and a GIF an `animation` (at most 50 MB each), any other file a `document` (at most 50 MB; an installer — apk, ipa, exe, msi, dmg, deb, AppImage —, an archive, a PDF; never a script or a page: php, phtml, phar, html, htm, xhtml, shtml, svg, js, mjs, cgi, pl, py, sh, bat or cmd). A picture is kept written again without its metadata (camera, location; its `size` what is kept); a video, a GIF and a document keep their bytes. A 422 on `file` for a form with no file, a file it refuses, one past its kind's most, one past what PHP takes on this host (`limits.upload_bytes`: «فایل بزرگ‌تر از حد مجاز سرور است.») or one that would take an agent's shop past its quota (`usage.quota`); on `kind` for a JSON body whose `kind` is not `link` (a file goes as a form); on `url` (an http or https address as TutorialMediaLinkRequest says), on `label` (at most 64 characters) or on `caption` (Telegram HTML as the bot texts take it, at most 1024 characters as shown); on `status` once the guide has 10 items. A 503 with no field while the file would leave the host's disk less than 200 MB free («فضای ذخیره سرور پر شده و فعلا فایلی پذیرفته نمی‌شود؛ کمی بعد دوباره امتحان کنید.»), as an uploaded receipt's picture is refused then. A form larger than PHP accepts is a 413; a form field that is not UTF-8 is a 422 on that field. */
  | { method: 'POST'; path: `/tutorials/guides/${number}/media`; body: TutorialMediaLinkRequest | TutorialMediaUploadRequest; answer: TutorialMediaResponse }
  /** Reorder a guide's media, by the ids of its own items (any other id is passed over). */
  | { method: 'POST'; path: `/tutorials/guides/${number}/media/reorder`; body: ReorderRequest; answer: TutorialGuideResponse }
  /** Change a media item's caption, and a link's address and label. A 422 on `caption`, `url` or `label` as when adding it, and on `url` or `label` for a file, which has neither; on `status` when the item was deleted or replaced meanwhile. */
  | { method: 'PUT'; path: `/tutorials/media/${number}`; body: TutorialMediaRequest; answer: TutorialMediaResponse }
  /** Delete a media item; its file goes once the deletion is saved. */
  | { method: 'DELETE'; path: `/tutorials/media/${number}`; body: undefined; answer: void }
  /** Replace a file item's file with another, as a form (`file`; a `caption` is ignored: the item keeps its own): a new item takes the old one's place — its caption, its place among the guide's media — and the old one is deleted, its file going once that is saved. A new id, so no cache keeps showing the old file. The file is judged as an upload is (`POST /tutorials/guides/{id}/media` says how), its kind following the new file; an agent's quota counts the old file as freed. A 422 on `file` for a link (it has no file: change its address), a form with no file or a file refused as an upload is; on `status` when the item was deleted meanwhile. A 503 while the host's disk is nearly full. */
  | { method: 'POST'; path: `/tutorials/media/${number}/replace`; body: TutorialMediaUploadRequest; answer: TutorialMediaResponse }
  /** In an agent's shop — the agent's own panel, or the owner's opened on it —: add the main shop's devices and guides it lacks — a device by name, a guide by title on its device, as «بازگرداندن پیش‌فرض‌ها» adds the defaults —, of the main shop's devices customers see (switched on, with a guide switched on) and their switched-on guides, switched on, after the shop's own. Nothing it has is changed, moved or deleted; what would pass the limits (20 devices, 30 guides a device) is left out. Each added guide's links are copied and its files on the host copied within the agent's quota (the rest left out: `no_room`); a file only the main bot holds is left out (`bot_only`: a Telegram file id is one bot's alone). A 422 on `status` in the main shop. */
  | { method: 'POST'; path: '/tutorials/copy-main'; body: undefined; answer: TutorialCopyMainResponse }
  /** Update the website's settings. Only the fields sent change. The result is validated as a whole, and every refusal is returned at once under its field. */
  | { method: 'PATCH'; path: '/website'; body: WebsiteRequest; answer: WebsiteResponse }
  /** Make a new store key. The old base address stops working at once. */
  | { method: 'POST'; path: '/website/key'; body: undefined; answer: WebsiteResponse }
  /** Update the mini app's settings. Only the fields sent change, every refusal returned at once under its field. Every save sets the bot's menu button again as the app now stands: the app's while it is on with its button; otherwise the app's button is given back to Telegram's own, and a button the shop set at @BotFather is left as it is. `menu_button_error` says why Telegram did not take it — the save stands either way. An empty body changes nothing and only sets the menu button again: the panel's «تنظیم دوباره دکمه منو», for after `APP_URL` or the bot's token changed. */
  | { method: 'PATCH'; path: '/mini-app'; body: MiniAppSettingsRequest; answer: MiniAppSettingsResponse }
  /** Upload the mini app's logo: a PNG, JPEG or WebP (checked by its content), square or not, up to 2 MB; kept at most 512 pixels a side. Replaces the one before. */
  | { method: 'POST'; path: '/mini-app/logo'; body: MiniAppLogoRequest; answer: MiniAppSettingsResponse }
  /** Remove the mini app's logo: it shows the shop's initial instead. */
  | { method: 'DELETE'; path: '/mini-app/logo'; body: undefined; answer: MiniAppSettingsResponse }
  /** Open the mini app as one of the shop's customers sees it, to look and not to act: a preview session for that customer — 30 minutes from now, never longer —, its token given here once. It reads everything the customer's own session reads, through the mini app's key alone (even while the mini app is switched off), and is refused every write (a 403 on any request but GET or HEAD, «این پیش‌نمایش است؛ در آن چیزی ذخیره یا فرستاده نمی‌شود.», before anything runs — all but a built service's price, `POST /custom-services/quote` without a `discount_code`, which only works it out): no order, payment, ticket, spin, change, nor any "read" mark. It counts as no visit of theirs, is not in their list of devices, tells them nothing, and is never a recent sign-in. A 422 on `user_id` for anyone who is not a customer of this shop, or is banned. */
  | { method: 'POST'; path: '/mini-app/preview'; body: MiniAppPreviewRequest; answer: MiniAppPreviewResponse }
  /** Create a discount code. Every refusal is returned at once, under its field. */
  | { method: 'POST'; path: '/discount-codes'; body: DiscountCodeRequest; answer: DiscountCodeResponse }
  /** Update a discount code. Send the whole form; its past uses stay. */
  | { method: 'PUT'; path: `/discount-codes/${number}`; body: DiscountCodeRequest; answer: DiscountCodeResponse }
  /** Switch a discount code on or off. */
  | { method: 'PATCH'; path: `/discount-codes/${number}`; body: DiscountSwitchRequest; answer: DiscountCodeResponse }
  /** Delete an unused discount code. A code with uses (orders made with it and not cancelled) is a 409: switch it off instead. */
  | { method: 'DELETE'; path: `/discount-codes/${number}`; body: undefined; answer: void }
  /** Create a sale. Every refusal is returned at once, under its field. Repeated with the same `Idempotency-Key`, it answers the sale that key made, as it is now: never a second one. */
  | { method: 'POST'; path: '/sales'; body: SaleRequest; answer: SaleResponse }
  /** Update a sale. Send the whole form. */
  | { method: 'PUT'; path: `/sales/${number}`; body: SaleRequest; answer: SaleResponse }
  /** Switch a sale on or off. */
  | { method: 'PATCH'; path: `/sales/${number}`; body: DiscountSwitchRequest; answer: SaleResponse }
  /** Delete a sale. Orders it discounted keep their discount lines. */
  | { method: 'DELETE'; path: `/sales/${number}`; body: undefined; answer: void }
  /** Make an offer. Every refusal is returned at once, under its field (`items.2.amount` for the third gift's amount). Repeated with the same `Idempotency-Key`, it answers the offer that key made, as it is now: never a second one. */
  | { method: 'POST'; path: '/purchase-gifts'; body: PurchaseGiftRequest; answer: PurchaseGiftResponse }
  /** Update an offer. Send the whole form, each gift it keeps with its `id`; one left out is removed. Orders already made keep what they were promised. */
  | { method: 'PUT'; path: `/purchase-gifts/${number}`; body: PurchaseGiftRequest; answer: PurchaseGiftResponse }
  /** Switch an offer on or off. */
  | { method: 'PATCH'; path: `/purchase-gifts/${number}`; body: PurchaseGiftSwitchRequest; answer: PurchaseGiftResponse }
  /** Delete an offer. Orders it promised or gave gifts keep them as they are; the answer says how many. */
  | { method: 'DELETE'; path: `/purchase-gifts/${number}`; body: undefined; answer: PurchaseGiftDeletedResponse }
  /** Create a batch of gift codes. Every refusal is returned at once, under its field. Repeated with the same `Idempotency-Key`, it answers the codes that key made (but for one deleted since): never a second batch. */
  | { method: 'POST'; path: '/gift-codes'; body: GiftCodeBatchRequest; answer: GiftCodeBatchResponse }
  /** Delete a batch's unredeemed codes, including expired ones. Redeemed codes stay, for the record. A 422 on `batch` when none is named. */
  | { method: 'POST'; path: '/gift-codes/discard'; body: GiftCodeDiscardRequest; answer: GiftCodesDeletedResponse }
  /** Delete an unredeemed gift code. A redeemed code stays (a 422 on `status`). */
  | { method: 'DELETE'; path: `/gift-codes/${number}`; body: undefined; answer: void }
  /** Add a wheel slice. Repeated with the same `Idempotency-Key`, it answers the slice that key made, as it is now: never a second one. */
  | { method: 'POST'; path: '/wheel/prizes'; body: WheelPrizeRequest; answer: WheelPrizeResponse }
  /** Reorder the wheel slices. */
  | { method: 'POST'; path: '/wheel/prizes/reorder'; body: ReorderRequest; answer: WheelPrizesResponse }
  /** Update a wheel slice. */
  | { method: 'PUT'; path: `/wheel/prizes/${number}`; body: WheelPrizeRequest; answer: WheelPrizeResponse }
  /** Switch a wheel slice on or off. */
  | { method: 'PATCH'; path: `/wheel/prizes/${number}`; body: WheelPrizeSwitchRequest; answer: WheelPrizeResponse }
  /** Delete a wheel slice. Spins that landed on it keep a copy of it. */
  | { method: 'DELETE'; path: `/wheel/prizes/${number}`; body: undefined; answer: void }
  /** Add a loyalty tier. Every refusal is returned at once, under its field. */
  | { method: 'POST'; path: '/loyalty/tiers'; body: LoyaltyTierRequest; answer: LoyaltyTierResponse }
  /** Update a loyalty tier. */
  | { method: 'PUT'; path: `/loyalty/tiers/${number}`; body: LoyaltyTierRequest; answer: LoyaltyTierResponse }
  /** Delete a loyalty tier. Its customers drop to the tier below; their past orders do not change. */
  | { method: 'DELETE'; path: `/loyalty/tiers/${number}`; body: undefined; answer: void }
  /** Add a cashback rule. Every refusal is returned at once, under its field. Repeated with the same `Idempotency-Key`, it answers the rule that key made, as it is now: never a second one. */
  | { method: 'POST'; path: '/cashback/rules'; body: CashbackRuleRequest; answer: CashbackRuleResponse }
  /** Update a cashback rule. */
  | { method: 'PUT'; path: `/cashback/rules/${number}`; body: CashbackRuleRequest; answer: CashbackRuleResponse }
  /** Switch a cashback rule on or off. */
  | { method: 'PATCH'; path: `/cashback/rules/${number}`; body: CashbackRuleSwitchRequest; answer: CashbackRuleResponse }
  /** Delete a cashback rule. Cashback it already credited stays with the customers. */
  | { method: 'DELETE'; path: `/cashback/rules/${number}`; body: undefined; answer: void }
  /** Ask Telegram which bot a token belongs to. Uses the stored token when none is given. */
  | { method: 'POST'; path: '/settings/config/telegram/test'; body: TelegramTestRequest; answer: BotIdentityResponse }
  /** Test database settings without saving them. The owner's themselves alone, as the save is: one of the main bot's admins, working its management with the owner's seat, is refused it before anything is tried (403 `دیتابیس فروشگاه را فقط خود مالک عوض یا تست می‌کند.`). */
  | { method: 'POST'; path: '/settings/config/database/test'; body: DatabaseRequest; answer: DatabaseCheckResponse }
  /** Send a test email with the saved mail settings. The owner's themselves alone, as the save is: one of the main bot's admins, working its management with the owner's seat, is refused it before anything is sent (403 `ارسال ایمیل را فقط خود مالک تنظیم یا تست می‌کند؛ کدهای ورود و بازیابی رمز عبور از همین راه فرستاده می‌شوند.`). A 422 while no email can go out (no transport or no sender address saved); a 502 with the transport's reason when it refused the email. */
  | { method: 'POST'; path: '/settings/config/mail/test'; body: MailTestRequest; answer: MailTestResponse }
  /** Send a test code by SMS with the saved SMS settings, through the approved pattern a sign-in code goes by. The owner's themselves alone, as the save is: one of the main bot's admins, working its management with the owner's seat, is refused it before anything is sent (403 `ارسال پیامک را فقط خود مالک تنظیم یا تست می‌کند؛ کدهای ورود از همین راه فرستاده می‌شوند.`). A 422 while no SMS can go out (no driver, or not its settings, saved) or on `to`; a 502 with the provider's reason when it refused the SMS. */
  | { method: 'POST'; path: '/settings/config/sms/test'; body: SmsTestRequest; answer: SmsTestResponse }
  /** Save one group of the config.php settings. What would hand over the main bot or the owner's seat is the owner's themselves alone — one of the main bot's admins, working its management with the owner's seat, is refused it with a 403, the group's other fields saved by them as before: `database` saved at all (403 `دیتابیس فروشگاه را فقط خود مالک عوض یا تست می‌کند.`); `mail` saved at all — sign-in and password-reset codes go out by it (403 `ارسال ایمیل را فقط خود مالک تنظیم یا تست می‌کند؛ کدهای ورود و بازیابی رمز عبور از همین راه فرستاده می‌شوند.`); `sms` saved at all — sign-in codes go out by it (403 `ارسال پیامک را فقط خود مالک تنظیم یا تست می‌کند؛ کدهای ورود از همین راه فرستاده می‌شوند.`); in `app`, the site's address changed — any change, its path too: every bot's webhook is under it (403 `آدرس سایت را فقط خود مالک عوض می‌کند؛ پیام‌های تلگرام همه ربات‌ها به همین آدرس فرستاده می‌شود.`); in `telegram`, a new webhook secret (403 `رمز Webhook ربات اصلی را فقط خود مالک عوض می‌کند.`), the main bot's token changed or cleared, or its @username changed — the owner's one-time link opens in that bot (403 `توکن و نام کاربری ربات اصلی را فقط خود مالک عوض می‌کند.`) —, and the Bot API's address changed, its path on the same server too: every bot's token goes there (403 `آدرس API تلگرام را فقط خود مالک عوض می‌کند؛ توکن همه ربات‌ها به همین آدرس فرستاده می‌شود.`, the password never judged for them); in `advanced`, the panels' session length or secure cookie changed (403 `طول Session و کوکی Session پنل‌ها را فقط خود مالک عوض می‌کند.`), the log level, the timeout and the cron token saved by them as before. A value sent back as the screen showed it changes nothing, and the rest of the group saves. The installer's own saves, before an owner signs in, are not these. */
  | { method: 'PUT'; path: `/settings/config/${ConfigGroup}`; body: ConfigSettingsRequest; answer: ConfigSettingsResponse }
  /** A new one-time link (`t.me/<main bot>?start=owner-<code>`): the Telegram account that opens it within ten minutes becomes the owner in the main bot — and its bot admin, unless it was one already. It works once; a new link ends the last. At most five accounts are linked, a sixth letting the oldest go with the admin role its link gave it. The panel's current password comes first (`current_password`): blank or wrong is a 422 on it, and a wrong one counts as a failed sign-in (a 429 while this address or the account must wait). Then a 422 on `link` while the main bot's username is not known yet (check its token in «تنظیمات پنل › ربات تلگرام»). The bot's own screen («👑 حساب تلگرام مالک»), asked by an account linked already, sends no password; one of the main bot's admins is refused (403 `حساب‌های تلگرام مالک را فقط خود مالک تغییر می‌دهد.`). A new panel login (`PUT /auth/credentials`, or a recovery) lets every linked account go and ends an open link. */
  | { method: 'POST'; path: '/settings/owner-telegram/link'; body: OwnerTelegramLinkRequest; answer: OwnerTelegramLinkResponse }
  /** The account is the owner no more, and the bot admin role its link gave it goes too: from its next message the bot's management is closed to it — unless it was a bot admin before its link: it stays one, and manages as every admin of the main bot does, with the owner's access and its decisions under its own name. One not linked changes nothing; one of the main bot's admins is refused (403 `حساب‌های تلگرام مالک را فقط خود مالک تغییر می‌دهد.`). Answers the accounts left. */
  | { method: 'DELETE'; path: `/settings/owner-telegram/${number}`; body: undefined; answer: OwnerTelegramResponse }
  /** Start an import from the other bot's backup file: its own backup (Faoxima's `backup.zip`, MirzaBot's `backup_<date>.sql`, as their report channels get them), a phpMyAdmin or mysqldump export (`.sql`), or either gzipped (`.gz`) or zipped (`.zip`) — told apart by its bytes, not its name. The file is kept and the import starts reading it (phase `reading`); the page then calls `POST /imports/{id}/continue` until it is read. A 422 says why one is refused: under `migrator` a bot not in the list; under `file` none, one past the host's upload limit, no database backup, or one in a zip behind a password; under `import` another import under way. */
  | { method: 'POST'; path: '/imports'; body: ImportBackupRequest; answer: ImportResponse }
  /** Start an import from the other bot's MySQL database, read once over this connection and only read. The connection is tried at once and kept encrypted until the database is read; a 422 under the field at fault says why it is refused (a field missing or malformed — every one at once —, `host` out of reach or the host without pdo_mysql, `username` and `password` refused, `database` unknown or not this user's), never repeating the password. Nothing is kept of a refused one. `migrator` and `import` are refused as for a backup file. */
  | { method: 'POST'; path: '/imports/database'; body: ImportDatabaseRequest; answer: ImportResponse }
  /** Delete an ended import's record with its report (`done`, `failed`, `cancelled`); what it brought stays, and a later import still knows it. A 422 under `import` while it is under way: `POST /imports/{id}/cancel` ends that one. */
  | { method: 'DELETE'; path: `/imports/${number}`; body: undefined; answer: void }
  /** Cancel an import under way (`reading`, `review`, `importing`): what it already wrote stays, and its uploaded file and the staged copy of the other bot's data are deleted. Its record stays, with its report. A 422 under `import` when it has ended, by itself or by another cancel. */
  | { method: 'POST'; path: `/imports/${number}/cancel`; body: undefined; answer: ImportResponse }
  /** One step of reading (`reading`) or writing (`importing`), about 15 seconds; the page calls it until the phase changes. Another step already on the import (another tab, `import:run`) leaves it as it stands and says so (`stepped` false): the page waits a moment before asking again. Data that is not the chosen bot's, or a backup file that cannot be read to its end, fails the import (`error` says why). */
  | { method: 'POST'; path: `/imports/${number}/continue`; body: undefined; answer: ImportStepResponse }
  /** Save the owner's choices in the review: where each panel's services go and what to bring. A 422 under `choices.…` says what is refused (a panel with services left without a choice, a server of another connector, adding a panel that cannot be added, a switch that is not a boolean); under `import`, an import not in review. */
  | { method: 'PUT'; path: `/imports/${number}/choices`; body: ImportChoicesRequest; answer: ImportResponse }
  /** From the review to writing (`importing`) with the choices saved; the page then calls continue. A 422 under `import` when it is not in review. */
  | { method: 'POST'; path: `/imports/${number}/start`; body: undefined; answer: ImportResponse }

/** Every write of the web installer's API (`/api/install`), in the same form as PanelWrite. */
export type InstallWrite =
  /** Save the database settings. They are written to config.php only after the driver's probe connects. A blank secret means empty here, since nothing is stored yet. */
  | { method: 'POST'; path: '/database'; body: DatabaseRequest; answer: InstallStatus }
  /** Create the shop's tables. Creates the tables missing from the database the previous step saved, and finishes one an earlier request was cut short in. On a slow server one request makes some of them (`database.tables` is still false), so send it again. */
  | { method: 'POST'; path: '/tables'; body: undefined; answer: InstallStatus }
  /** Set the panel's login. */
  | { method: 'POST'; path: '/admin'; body: InstallAdminRequest; answer: InstallStatus }
  /** Set the shop's name and address, and the bot's token when one is given. */
  | { method: 'POST'; path: '/site'; body: InstallSiteRequest; answer: InstallStatus }
  /** Finish the installation. */
  | { method: 'POST'; path: '/finish'; body: undefined; answer: InstallFinished }

/** Every write of the Store API, a shop website's API under its store key (`/api/store/v1/{store}`), in the same form as PanelWrite. */
export type StoreWrite =
  /** Get a nonce for an id_token sign-in. For Telegram's popup or Google, when signing in, adding a way in or proving one again: the site opens the provider's sign-in with the nonce and sends it back once, with the token. A 422 while neither Telegram nor Google sign-in is on for the website («ورود با تلگرام و Google برای این وب‌سایت فعال نیست.»): no sign-in would take it. A 429 once this address network asked for 120 nonces, states and codes in 10 minutes (one address can be many customers on a mobile network). A 503 while the shop already holds its maximum of open sign-ins (5000 nonces, each valid for half an hour). */
  | { method: 'POST'; path: '/auth/nonce'; body: undefined; answer: StoreNonceResponse }
  /** Start a Telegram sign-in by redirect. Returns the address to send the browser to. The site makes the PKCE verifier, keeps it in this browser and sends only its challenge; the shop makes the state (which keeps the challenge) and the nonce. Only `POST /auth/telegram` accepts this state back, together with the verifier (a signed-in customer uses `POST /me/telegram/authorize` instead). A 422 while the website has no client secret, or on `redirect_uri` or `code_challenge`; a 429 once this address network asked for 120 nonces, states and codes in 10 minutes; a 503 while the shop holds its maximum of open sign-ins. */
  | { method: 'POST'; path: '/auth/telegram/authorize'; body: StoreTelegramAuthorizeRequest; answer: StoreAuthorizeResponse }
  /** Sign in with Telegram. Send the popup's id_token, or the redirect's code with the state from `POST /auth/telegram/authorize` and the verifier of its challenge. A signed-in customer's state, or a code and state brought back to another browser, signs nobody in. Signs in the shop's customer with that Telegram account, or registers a new customer as the bot does. A 401 when the proof does not hold; a 403 when banned; a 422 when Telegram sign-in is off or a field is missing; a 429 after too many failures from this address network (30 in 15 minutes); a 502 when Telegram cannot be reached. */
  | { method: 'POST'; path: '/auth/telegram'; body: StoreTelegramSignInRequest; answer: StoreSignInResponse }
  /** Sign in with Google. Send the id_token Google Identity Services gave the page, with the nonce it was requested with. Signs in the customer with that Google account; else the customer with the email address Google vouches for (that account can sign in with Google from then on, and the customer is notified); else registers a new customer. Google vouches for an address only when `email_verified` is true and it is an @gmail.com or Google Workspace (`hd`) address; any other address is ignored. A 401 when the proof does not hold; a 403 when banned; a 409 when the address belongs to an account that cannot be linked this way (two-factor sign-in is on, another Google account is linked, or it holds a role in running the shop): the customer signs in their usual way and adds Google from their account. A 422 when Google sign-in is off; a 429 after too many failures from this address network; a 502 when Google cannot be reached. */
  | { method: 'POST'; path: '/auth/google'; body: StoreGoogleSignInRequest; answer: StoreSignInResponse }
  /** Sign up with an email. Emails a six-digit code to the address (finish with `POST /auth/register/verify`); if the address already has an account, the email says so instead. The answer is the same either way. Asking again sends a new code that replaces the last one. A 422 when email sign-up is off or a field (the captcha included) is invalid. A 429 when a code went to the address in the last minute, the address got its 10 emails today (counted across all shops), this address network sent its 20 an hour or asked too often, or the address is locked after failed codes (10 wrong an hour, 20 a day). A 502 when the email could not be sent. A 503 when the shop sends no email, the shop's or the installation's email budget is spent (60 an hour and 300 a day per shop), or the captcha could not be checked. */
  | { method: 'POST'; path: '/auth/register'; body: StoreRegisterRequest; answer: StoreCodeSentResponse }
  /** Finish signing up with the emailed code. Creates the account and signs it in; the referrer, if any, is notified. When the address's sign-ups were sent with different passwords, nobody knows whose is the owner's: the account then has no password (`customer.has_password` is false), nor a name or invite code they did not agree on, and the customer sets one (`PUT /me/password`). A 409 when the address got an account meanwhile; a 422 when the code is wrong, expired, used or tried five times (or email sign-up is off); a 429 after too many failures, or when the address's budget of wrong codes is spent (10 an hour, 20 a day, each counted before it is checked, only while a code waits for the address). */
  | { method: 'POST'; path: '/auth/register/verify'; body: StoreVerifyRequest; answer: StoreSignInResponse }
  /** Sign in with an email and password. If the account has two-factor sign-in on, the answer is a 202 with a challenge instead (finish with `POST /auth/login/2fa`). A 401 for a wrong email or password (one answer for both, so it never reveals which addresses have an account); a 403 when banned; a 422 on an invalid field (the captcha included); a 429 after too many failures from this address network (30 in 15 minutes) or on this account (50, from all addresses); a 503 when the captcha could not be checked. */
  | { method: 'POST'; path: '/auth/login'; body: StoreLoginRequest; answer: StoreSignInResponse | StoreTwoFactorResponse }
  /** Finish a password sign-in, or a sign-in by SMS, with its second step. Send the challenge with the six-digit code from the account's authenticator app (Persian digits accepted; each code works once) or one of its recovery codes (used up). If the challenge came from a password reset, the new password is set now and every other session of the account ends; if it came from a sign-in by SMS, the session is `phone_2fa` and carries the merge offer `POST /auth/phone/verify` would have. A 401 when the challenge is no longer valid (expired, five wrong codes, or two-factor turned off since): sign in again. A 403 when banned; a 422 when a field is missing or the code is wrong. A 429 after too many failures from this address network or on this account, or when the account's second-step budget is spent: 10 codes an hour and 20 a day, counted before each is checked, whoever tries them (the customer is notified once a day). */
  | { method: 'POST'; path: '/auth/login/2fa'; body: StoreTwoFactorRequest; answer: StoreSignInResponse }
  /** Start a password reset. Emails a six-digit code when the address has an account; an address without one gets an email saying so, at most once a day (a second request that day sends nothing). The answer is the same either way. A 422 on the address or the captcha. A 429 when a code went to the address in the last minute, the address got its 10 emails today (counted across all shops), this address network sent its 20 an hour or asked too often, or the address is locked after failed codes (10 wrong an hour, 20 a day). A 502 when the email could not be sent — only where it goes before the answer: on PHP-FPM and LiteSpeed it goes after it, and one that fails there is not counted against any email budget. A 503 when the shop sends no email, the shop's or the installation's email budget is spent, or the captcha could not be checked. */
  | { method: 'POST'; path: '/auth/password/forgot'; body: StoreForgotRequest; answer: StoreCodeSentResponse }
  /** Set a new password with the code from `POST /auth/password/forgot`. The password is saved, every session of the account ends, this device is signed in and the customer is notified. If two-factor sign-in is on (a reset does not turn it off), the answer is a 202 with a challenge and nothing changes yet: `POST /auth/login/2fa` sets the new password. A 403 when banned, or when the account holds a role in running the shop (an admin's, an agent's, the owner's) and has no two-factor sign-in: a mailbox alone sets no password there («رمز این حساب با کد ایمیلی عوض نمی‌شود، …»), and nothing changes. A 422 on an invalid field, or a code that is wrong, expired, used or tried five times; a 429 after too many failures, or when the address's budget of wrong codes is spent (10 an hour, 20 a day, each counted before it is checked, only while a code waits for the address — whether or not it has an account; the account is notified once a day). */
  | { method: 'POST'; path: '/auth/password/reset'; body: StoreResetRequest; answer: StoreSignInResponse | StoreTwoFactorResponse }
  /** Start a sign-in by SMS. Texts a six-digit code to an Iranian mobile number (finish with `POST /auth/phone/verify`), whether or not the number has an account: the answer is the same either way. The code works for 5 minutes and allows five tries; asking again (not before `resend_in` seconds) texts a new code that replaces the last. A 422 while the website does not sign in by SMS («ورود با شماره موبایل برای این وب‌سایت فعال نیست.»: switched off, or no SMS goes out for it — `sign_in.phone` of `GET /` says so), on `phone` when it is no Iranian mobile, or on `captcha`. A 429 when a code went to the number in the last minute, the number got its 5 codes this hour or 10 today (counted across all shops), this address network asked for its 20 an hour or asked too often. Wrong codes never stop a code going: they stop the number's codes being tried (`POST /auth/phone/verify`). A 502 when the SMS provider did not take it (the message says only that it did not go: try again in a moment; the code texted before, if any, still works). A 503 when the shop's or the installation's SMS budget is spent (60 an hour and 300 a day per shop), or the captcha could not be checked. */
  | { method: 'POST'; path: '/auth/phone'; body: StorePhoneRequest; answer: StoreSmsSentResponse }
  /** Finish a sign-in by SMS with the texted code. Signs in the shop's customer whose verified mobile it is — the number they shared with the bot, or proved on the website (of two holding it, the one with a Telegram account, then the one seen last) —, or registers a new customer with the number alone (with `referral_code`; the referrer, if any, is notified). When another account of the shop holds the number too, the answer carries a merge offer (`merge`, as adding a way in offers one: `POST /me/merge` with the new token takes it), unless the merge is not allowed or that account has two-factor sign-in on. A code by SMS is weaker than Telegram or Google (a SIM swapped, or a number the carrier gave someone else, reads it): if the account has two-factor sign-in on, the answer is a 202 with a challenge instead (finish with `POST /auth/login/2fa`, as after a password), and a session signed in by SMS alone (`session.method` `phone`) is no strong sign-in for the admin API. A 403 when banned; a 422 while the website does not sign in by SMS, on `phone`, or on `code` when it is wrong, expired, used or tried five times; a 429 after too many failures from this address network (30 in 15 minutes), or when the number's budget of wrong codes is spent (10 an hour, 20 a day, each counted before it is checked — only while a code waits for the number: a guess with none waiting costs the number nothing). */
  | { method: 'POST'; path: '/auth/phone/verify'; body: StorePhoneVerifyRequest; answer: StoreSignInResponse | StoreTwoFactorResponse }
  /** Check a captcha token for the site's own backend. For the site's own forms (a contact form): the shop holds the captcha's secret and says whether the token passed for the action the backend names, where it was solved (Turnstile reports the host, which must be the website's address or one of its origins) and why it failed. Call it server to server: a browser's claim that it passed proves nothing. Each token is accepted once (an ALTCHA solution, for the 15 minutes its challenge lives). A 200 whether or not it passed; a 409 while the website asks for no captcha; a 422 on `token`, `action` or `remoteip`. A 429 past the website's 3000 checks in 10 minutes (the backend is one address for all its visitors), or past 120 refused tokens in that time from the visitor's network: the one `remoteip` names, else the backend's own. So pass the visitor's address, and a bot behind the site's forms uses up only its own network's allowance. This budget is separate from sign-ins. A 503 when the token could not be checked (Cloudflare cannot be reached). */
  | { method: 'POST'; path: '/captcha/verify'; body: StoreCaptchaVerifyRequest; answer: StoreCaptchaVerdict }
  /** Sign in on the shop's Telegram mini app: send the launch data Telegram handed the app (`Telegram.WebApp.initData`), which Telegram signs with the shop's bot's token. Signs in the shop's customer with that Telegram account, or registers a new customer as the bot does (with `referral_code`, the code a referral link opened the app with). The data signs in for a day after the app opened; the session counts as signed in when the app opened, so a sign-in with data older than 15 minutes changes nothing that asks a recent sign-in until a way in is proven again (`POST /me/reauthenticate`). Only through the mini app's key (a website's: 404). A 401 when the data does not hold (another bot's, tampered with, or older than a day); a 403 when banned; a 422 on `init_data` when none is sent; a 429 after too many failures from this address network (30 in 15 minutes). */
  | { method: 'POST'; path: '/auth/mini-app'; body: StoreMiniAppSignInRequest; answer: StoreSignInResponse }
  /** Sign this device out. Its token stops working. */
  | { method: 'POST'; path: '/auth/logout'; body: undefined; answer: void }
  /** Change the customer's names. Only the names sent change; the answer is the same as `GET /me`. A 422 on the field: a blank first name, a name over 64 characters, or any name on an account with Telegram (its names come from Telegram). */
  | { method: 'PATCH'; path: '/me'; body: StoreProfileRequest; answer: StoreAccountResponse }
  /** Prove a way into this account again. Changing how the account signs in needs a sign-in from the last 15 minutes; an older session gets a 403 and calls this first. Prove the account's password (with the authenticator app's code or a recovery code while two-factor sign-in is on), its Telegram account (the popup's id_token with a nonce from `POST /auth/nonce`, or the redirect's code with the state from `POST /me/telegram/authorize` for this session and the verifier of its challenge), its Google account, or its mobile (`phone` with the code `POST /me/reauthenticate/phone` texted for this very session, on a website that signs in by SMS, for an account without two-factor sign-in) — or, in the mini app, the launch data Telegram handed it (`mini_app` with `init_data` made in the last 15 minutes: the session is recent from when it was made, never less recent than it was) or this session's fingerprint secret (`biometric` with the `token` from `PUT /me/biometric`). The session may then change the account's ways in for 15 minutes; a session signed in with a password or a code by SMS alone becomes a strong one when Telegram, Google, the mini app or the password with its second step is proven (a code by SMS makes none strong) — but not when the account holds a role in running the shop (an admin's, an agent's, the owner's): its session stays as strong as its sign-in was. A 422 on `method` for anything but password, telegram, google, phone, mini_app or biometric, for phone on an account without an Iranian mobile or with two-factor sign-in on («این حساب ورود دو مرحله‌ای دارد؛ با رمز عبور و کد برنامه احراز هویت تایید کنید.»), and for mini_app or biometric through a website's key («این روش تایید فقط در مینی‌اپ فروشگاه کار می‌کند؛ با روش ورود دیگری تایید کنید.»); a 422 (no field) while the website has that sign-in method off; a 422 on `password` for an account without a password (prove another way); a 422 on the field when it is missing, the proof does not hold (`password`, `code`, `id_token`, `init_data` or `token`; a texted code that is wrong, expired, used, tried five times or another session's) or it proves another account. A 429 after too many failures (counted like sign-ins; a code also counts against the account's second-step budget); a 502 when the provider cannot be reached. */
  | { method: 'POST'; path: '/me/reauthenticate'; body: StoreReauthenticateRequest; answer: StoreReauthenticatedResponse }
  /** Text a code to the account's own mobile, to prove it again: `POST /me/reauthenticate` with `phone` and the code then makes this session recent. The code is this session's alone (another device of the customer's proves nothing by it), works for 5 minutes and allows five tries; asking again (not before `resend_in` seconds) texts a new one that replaces it. Only through a website's key (the mini app's: 404). A 422 while the website does not sign in by SMS, or on `method` when the account has no Iranian mobile, or has two-factor sign-in on (prove another way: the password with its code). A 429 when a code went to the number in the last minute, the number got its 5 codes this hour or 10 today (counted across all shops), or this address network asked for its 20 an hour or asked too often. Also a 429 once this account asked for 10 codes today (numbers added and proven again together). A 502 when the SMS provider did not take it; a 503 when the shop's or the installation's SMS budget is spent. */
  | { method: 'POST'; path: '/me/reauthenticate/phone'; body: undefined; answer: StoreSmsSentResponse }
  /** A new secret for the mini app to keep behind the device's fingerprint or face (Telegram's `BiometricManager.updateBiometricToken`). Proving it again (`POST /me/reauthenticate` with `biometric`) makes this session recent; it is this session's alone, and a secret set before is replaced. Shown only this once. Only through the mini app's key (a website's: 404 — it has no fingerprint to keep the secret behind), and only on a session the mini app signed in (`GET /me`'s `session.method` `mini_app`; another session's token is a 422). Needs a recent sign-in (a 403 with `WWW-Authenticate` otherwise). */
  | { method: 'PUT'; path: '/me/biometric'; body: undefined; answer: StoreBiometricResponse }
  /** Forget this session's fingerprint secret: proving it again proves nothing (`GET /me`'s `session.biometric` turns false). Only through the mini app's key (a website's: 404). */
  | { method: 'DELETE'; path: '/me/biometric'; body: undefined; answer: void }
  /** Start a Telegram redirect for the signed-in customer. Used to add their Telegram account (`POST /me/identities/telegram`) or prove it again (`POST /me/reauthenticate`). Returns the address to send the browser to. The site makes the PKCE verifier, keeps it and sends only its challenge. The state belongs to this session alone: a sign-in, another customer or another device of theirs cannot use it, and nothing can without the verifier. A 422 while the website has no client secret, or on `redirect_uri` or `code_challenge`; a 429 once this address network asked for 120 nonces, states and codes in 10 minutes; a 503 while the shop holds its maximum of open sign-ins. */
  | { method: 'POST'; path: '/me/telegram/authorize'; body: StoreTelegramAuthorizeRequest; answer: StoreAuthorizeResponse }
  /** Set or change the customer's password. The password signs in with their email. Every other session ends, this one stays, and the customer is notified. A 403 when the session's sign-in is not recent (call `POST /me/reauthenticate` first); a 422 when the account has no email, the current password (if the account has one) is missing or wrong (a wrong one counts as a failed sign-in), or the new one breaks the password rule; a 429 after too many failures. */
  | { method: 'PUT'; path: '/me/password'; body: StorePasswordRequest; answer: StoreMeResponse }
  /** End one of the customer's sessions, this one included. Another customer's session is a 404. */
  | { method: 'DELETE'; path: `/me/sessions/${number}`; body: undefined; answer: void }
  /** Start setting up two-factor sign-in. Returns a new secret for the customer's authenticator app (RFC 6238). It waits 15 minutes for the app's first code (`POST /me/2fa/enable`) and replaces any earlier one. A 403 when the session's sign-in is not recent; a 422 when the account has no email and password, or two-factor sign-in is already on. */
  | { method: 'POST'; path: '/me/2fa/setup'; body: undefined; answer: StoreTwoFactorSetupResponse }
  /** Turn two-factor sign-in on. Send the app's first code for the secret from `POST /me/2fa/setup` (five tries). Returns ten recovery codes, shown only this once; the customer is notified. A 403 when the session's sign-in is not recent; a 422 when the account has no email and password, two-factor sign-in is already on, or on `code` when it is wrong or no secret is waiting (start the setup again). */
  | { method: 'POST'; path: '/me/2fa/enable'; body: StoreTwoFactorEnableRequest; answer: StoreRecoveryCodesResponse }
  /** Turn two-factor sign-in off. Needs the account's password; the customer is notified. A 403 when the session's sign-in is not recent; a 422 when it is not on, or on `password` when it is missing or wrong (a wrong one counts as a failed sign-in); a 429 after too many failures. */
  | { method: 'POST'; path: '/me/2fa/disable'; body: StoreTwoFactorDisableRequest; answer: StoreMeResponse }
  /** Add a Telegram account to the customer's account. Prove it as a Telegram sign-in does: the popup's id_token with its nonce, or the redirect's code with the state from `POST /me/telegram/authorize` for this customer and the verifier of its challenge (a sign-in's state or another customer's proves nothing here). If the Telegram account is already this account's or nobody's, the answer is the account (a new link takes its handle and names from Telegram, and the customer is notified). If another account of the shop has it, a merge is offered (202). A 403 when the session's sign-in is not recent; a 422 when the proof does not hold (on `id_token` or the redirect's `code`), the account already has another Telegram account, the merge is not allowed, or Telegram sign-in is off; a 429 after too many failures; a 502 when Telegram cannot be reached. */
  | { method: 'POST'; path: '/me/identities/telegram'; body: StoreTelegramLinkRequest; answer: StoreMeResponse | StoreMergeOfferResponse }
  /** Add a Google account to the customer's account. Send the id_token Google Identity Services gave the page, with its nonce. If the Google account is already this account's or nobody's, the answer is the account; a new link also takes the email address Google vouches for (an @gmail.com or Workspace address) when the account has no email and no other account has it, and the customer is notified. If another account of the shop has the Google account or that address, a merge is offered (202). A 403 when the session's sign-in is not recent; a 422 when the proof does not hold (on `id_token`), the account already has another Google account, the merge is not allowed, or Google sign-in is off; a 429 after too many failures; a 502 when Google cannot be reached. */
  | { method: 'POST'; path: '/me/identities/google'; body: StoreGoogleLinkRequest; answer: StoreMeResponse | StoreMergeOfferResponse }
  /** Add a mobile number to the customer's account. Texts a six-digit code to it (finish with `POST /me/identities/phone/verify`), whether or not another account has the number: it is proven first. Only while the website signs in by SMS. A 403 when the session's sign-in is not recent; a 422 while the website does not sign in by SMS, when the account already has a number (remove it first), or on `phone` when it is no Iranian mobile. A 429 when a code went to the number in the last minute, the number got its 5 codes this hour or 10 today (counted across all shops), or this address network asked for its 20 an hour or asked too often. Also a 429 once this account asked for 10 codes today. A 502 when the SMS provider did not take it; a 503 when the shop's or the installation's SMS budget is spent. */
  | { method: 'POST'; path: '/me/identities/phone'; body: StorePhoneLinkRequest; answer: StoreSmsSentResponse }
  /** Finish adding a mobile number with the texted code. Only the account the code was sent for can use it. The number becomes this account's — it signs in by SMS from then on — and the customer is notified. If another account of the shop has the number, a merge is offered (202); the remaining account keeps a number of its own, else takes this one. A 403 when the session's sign-in is not recent; a 422 while the website does not sign in by SMS, when the account already has a number, the merge is not allowed (the other account has two-factor sign-in on among others: the number alone does not get past its second step), or on `code` when it is wrong, expired, used, tried five times or another account's; a 429 after too many failures, or when the budget of wrong codes for the number or this account is spent (10 an hour, 20 a day). */
  | { method: 'POST'; path: '/me/identities/phone/verify'; body: StorePhoneLinkVerifyRequest; answer: StoreMeResponse | StoreMergeOfferResponse }
  /** Add an email and password to the customer's account. Emails a six-digit code to the address (finish with `POST /me/identities/email/verify`), whether or not another account has the address: it is proven first. Another customer's pending code for the same address is not affected. A 403 when the session's sign-in is not recent; a 422 when the account already has an email or a field is invalid. A 429 when a code went to the address in the last minute, the address got its 10 emails today (counted across all shops), this address network sent its 20 an hour or asked too often, the address is locked after failed codes (10 wrong an hour, 20 a day), or this account asked for 5 codes today. A 502 when the email could not be sent; a 503 when the shop sends no email or its email budget is spent. */
  | { method: 'POST'; path: '/me/identities/email'; body: StoreEmailLinkRequest; answer: StoreCodeSentResponse }
  /** Finish adding an email with the emailed code. Only the account the code was sent for can use it. The address and its password become this account's and the customer is notified. If another account of the shop has the address, a merge is offered (202); after the merge, the remaining account has the address and the chosen password. A 403 when the session's sign-in is not recent; a 422 when the account already has an email, the merge is not allowed, or on `code` when it is wrong, expired, used, tried five times or another account's; a 429 after too many failures, or when the budget of wrong codes for the address or this account is spent (10 an hour, 20 a day). */
  | { method: 'POST'; path: '/me/identities/email/verify'; body: StoreEmailLinkVerifyRequest; answer: StoreMeResponse | StoreMergeOfferResponse }
  /** Remove a way in from the customer's account. Never the last one — and a mobile number counts as a way in that stays only where a sign-in by SMS opens this very account by it: through a website's key while it signs in by SMS, an Iranian mobile, and of the accounts holding the number the one such a sign-in opens. Removing the email also removes the password and two-factor sign-in, and the address gets an email saying so; removing Telegram also removes the handle; removing the mobile number in a shop whose bot asks customers' numbers (`shop.phone_required`, `shop.phone_moments`) has the bot ask it again. The customer is notified. A 403 when the session's sign-in is not recent; a 422 when the account has no way in of that kind, or it is the last one, or for the Telegram account of one that holds a role in running the shop (the role was given to that Telegram account: only the owner's side gives it to another) — and on `kind` for the Telegram account through the mini app's key (the app and the bot know the customer by it). */
  | { method: 'DELETE'; path: `/me/identities/${StoreIdentityKind}`; body: undefined; answer: StoreMeResponse }
  /** Accept a merge offer (the 202 of a `POST /me/identities/…`). The two accounts become one: the older account stays and takes over everything the other owned, then also gets the way in being added. A password set this way ends every other session of the account. This session is signed in to the remaining account, and the customer is notified. A 403 when the session's sign-in is not recent; a 422 when the ticket is not this account's, is used or expired, the other account no longer has that way in, or the merge is no longer allowed. An account that holds a role in running the shop is merged from its own session alone, a strong one; the other account's sessions then end. */
  | { method: 'POST'; path: '/me/merge'; body: StoreMergeRequest; answer: StoreMeResponse }
  /** What a service the customer builds would cost them, nothing ordered: the GB's price and the days' price by their tiers, their sum (`base`), the customer's automatic discount and — with `discount_code` — the code's, as lines, and what is left. Only a sale of every plan reaches a built service, and a code limited to certain plans or categories never does; a code limited to certain servers holds once `server_id` is picked. A 422 on `status` while nothing may be built (`offered` of `GET /custom-services`); on `gb` or `days` for an amount that is no whole number or outside its bounds (the message says them); on `server_id` for a server not on offer now; on `discount_code` when it does not apply. Each code that does not apply uses one of the customer's 20 tries an hour (shared with the checkout's), then a 429 with `Retry-After`. A panel's preview of the mini app may ask it, as the builder does by itself — but not with a `discount_code` (a 403: those tries are the customer's). */
  | { method: 'POST'; path: '/custom-services/quote'; body: StoreCustomQuoteRequest; answer: StoreCustomQuoteResponse }
  /** Buy a service the customer builds, paid with `method_id`: the same checkout as `POST /orders`, as the bot's «🛠 ساخت سرویس دلخواه» buys it, at `POST /custom-services/quote`'s price. The order is a purchase without a plan (`plan` null) carrying its own `traffic_bytes`, `days` and `devices`; once delivered, its service has no plan either. `server_id` may be left out while the builder sells on one server. The service is named as `POST /orders` names one (`name_mode`, `client_name`). A 422 on `status` while nothing may be built; on `gb` or `days` for an amount that is no whole number or outside its bounds; on `server_id` for none picked among several servers, or a server not on offer now; on `name_mode` or `client_name` as `POST /orders` refuses them; on `method_id` for a method that cannot pay it, or a wallet short of the price; on `discount_code` when it does not apply; on `idempotency_key` for a key used for a different order, or whose order may still be paid and was made with another `method_id`, location or name. The 5 unpaid orders, a receipt still in review, the 409s (`expected_amount` among them), the 429 past 30 ordering requests in 10 minutes and the 503 while the bot is switched off are `POST /orders`' own. Repeated with the same `Idempotency-Key`, it returns the order that key made, as it is now: never a second order or a second charge. */
  | { method: 'POST'; path: '/custom-services/orders'; body: StoreCustomOrderRequest; answer: StoreCheckoutResponse }
  /** Write a review. Send the signed name, 1 to 5 stars, the text, an optional line on where the service is used, and an optional avatar from the website's own set. It waits for support to approve it (then `GET /reviews` shows it) or reject it; the report group is notified. Guests may write while the website asks for a captcha; without one, a guest gets a 403 (sign in first). With a bearer token the review is that customer's; a token that is not valid is a 401 (never a guest review instead), and a banned customer gets a 403. A 404 while the website takes no reviews (`reviews_enabled`, off by default). A 422 lists every invalid field at once: `name` (2 to 64 characters), `rating` (1 to 5), `body` (10 to 600), `context` (at most 100) or `avatar` (1 to 32 of a-z, 0-9, - and _: a key, never an address); then `captcha` while the website asks for one. A 429 with `Retry-After` past 20 reviews an hour from one address network (IPv6 counted by /48; refused captchas included), 3 a day from one customer, or 20 an hour from all guests together (refused captchas not included). A 503 while 200 reviews wait for support (no new review is accepted until support decides some), or when the captcha could not be checked. Repeated with the same `Idempotency-Key`, it answers the review that key wrote, whose captcha token — good once — is not asked again. */
  | { method: 'POST'; path: '/reviews'; body: StoreReviewRequest; answer: StoreReviewWrittenResponse }
  /** Add a service to the customer's account by its link («افزودن سرویس با لینک»), as the bot does. `link` is the text the customer sent: a subscription link (http:// or https://) or one of the service's configs (vless://, vmess://, trojan://, ss://, hysteria2:// or hy2://, tuic://), alone or among other words; its links are read together, five at most. The shop asks its panels whose client it is and adds it as its panel has it, with no plan (`plan` null, `claimed_at` set) until its first renewal (`GET …/renewal-plans`); the report group is told. The first customer to send it gets it. Only while the shop offers it (`shop.service_claims` of `GET /`): the main shop's alone, off by default. Refusals are on `link`: a 422 while it is off, for text with no link in it (or longer than 2000 characters), for a link no panel has, for a service already the customer's own, or one whose panel serves it no subscription link; a 409 for a service already in another customer's account; a 502 when a panel that might have it did not answer. Each link sent asks every panel: at most 10 links in 10 minutes per customer, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: '/subscriptions/claim'; body: StoreClaimRequest; answer: StoreSubscriptionResponse }
  /** Switch the service's auto-renewal («تمدید خودکار») on or off, give it the customer's own name («نام دلخواه», `label`), or both — both judged before either changes. When on, the service is renewed from the wallet before it ends; it may always be switched off, offered or not. The name is trimmed and cleared when blank or null; the bot shows it beside the service's name. A 422 when neither is sent; on `auto_renew` for switching it on while auto-renewal is not offered (`auto_renew.offered`) — switching it off is always taken —, or for anything but a boolean; on `label` for a name over 32 characters, anything but text, or one holding a line break or another control character. */
  | { method: 'PATCH'; path: `/subscriptions/${number}`; body: StoreSubscriptionRequest; answer: StoreSubscriptionResponse }
  /** Read the service from its panel now, with whether it is connected (`presence`) — and, on a server that delivers configs, its configs read again (`configs`; a panel that fails that leaves the ones last read). A client the panel no longer has comes back as deleted. A 502 when the panel cannot be read now (unreachable, or skipped for a while after a failure); the shop's stored copy is not returned instead. At most 10 reads a minute per customer, together with `GET …/configs`, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: `/subscriptions/${number}/refresh`; body: undefined; answer: StoreSubscriptionResponse }
  /** Change the service's subscription link (`link_rotation`) — and with it its configs, on a server that delivers them (`configs` read anew; null when its panel did not give them now: `POST …/refresh` reads them again) —, and on a server handing over a username and password, its `credentials` as they are after it: a new password where its panel makes one at the change (a «پنل سفارشی» whose rotate request sends the shop's secret), else the kept ones. Every device on the old link, configs or password is disconnected; the bot sends no message about it. A 422 on `status` when the service is not active or its server cannot rotate links; a 409 while another change to it is running; a 502 when the server failed it («لینک این سرویس عوض نشد: …»), or gave no answer and may have changed it all the same («سرور جواب نداد و شاید لینک، … عوض شده باشد. …»: not to be sent again by itself; `POST …/refresh` a few minutes later brings the link as it is). At most 5 an hour per customer, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: `/subscriptions/${number}/rotate-link`; body: undefined; answer: StoreSubscriptionResponse }
  /** «انتقال سرویس»: hand the service to another customer of the shop, found by their numeric Telegram id, for free — as the bot does it. Only while the shop lets customers (`shop.service_transfers` of `GET /`, off by default). The service keeps its link, term and traffic and is the recipient's from now on (this customer's `GET /subscriptions/{id}` is a 404 after it); its «تمدید خودکار» goes off; the link goes with it, so this customer's devices stay connected until the recipient changes it (`POST /subscriptions/{id}/rotate-link`); the recipient is told in the bot and among their notices (`service_received`, which says so where the link can change) — this customer is not: the answer is theirs; the report group hears of it. A 403 when the session's sign-in is not recent (call `POST /me/reauthenticate` first): a bearer token alone gives no service away. A 422 on `status` while the shop does not offer it, for a free test account, a service the wallet pays as it is used («پرداخت به ازای مصرف»), a service gone from its panel or being changed on it right then (try again in a moment), or one with an order this customer made not finished with (a renewal or an extra awaiting its payment or receipt, or being delivered; an unpaid one is dropped by itself after two days by default, unless its card transfer went to support's private chat, which support approves or cancels; one whose delivery failed waits for support, and its message says to ask them); on `telegram_id` for an id that is no number, that names no customer of this shop (they must have started the bot once), the customer themselves, or a banned account. It looks the recipient up as `GET` does (one of its 10 in 10 minutes); at most 5 services handed on an hour per customer, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: `/subscriptions/${number}/transfer`; body: SubscriptionTransferRequest; answer: StoreTransferRecipientResponse }
  /** «🗑 حذف سرویس»: the customer deletes the service themselves — only one the wallet pays as it is used («پرداخت به ازای مصرف»); any other is support's to delete —, as the bot does it: what it used since its last reading is read from its panel and charged to the wallet first, then its client goes off the panel and the service off the shop, for good (this customer's `GET /subscriptions/{id}` is a 404 after it). Nothing comes back to the wallet; the bot sends no message about it (the answer is theirs); the report group hears of it. A 403 when the session's sign-in is not recent (call `POST /me/reauthenticate` first): a bearer token alone deletes no service. A 422 on `status` for a service the wallet does not pay as used, while an order of it is not finished with, or while its panel does not answer the read of its last usage («سرور الان جواب نمی‌دهد؛ …» — it stays, metered still); a 502, in the same words, when its panel fails the delete itself, or in words saying so when it gave no answer and may have made it («سرور جواب نداد و معلوم نیست سرویس حذف شده باشد؛ …»); a 409 while another change to it is running. At most 10 an hour per customer, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: `/subscriptions/${number}/delete`; body: undefined; answer: void }
  /** Renew a service, paid with `method_id`, as the GET previews it: by the renewal method `method`, and a service without a plan on the plan `plan_id` picks, which becomes its plan once the renewal is delivered — or with the package `gb` and `days` build, an order without a plan carrying its own `traffic_bytes`, `days` and `devices`, after which the service still has none (so «تمدید خودکار» never renews it). The wallet renews it at once; a card waits for its receipt (`POST /payments/{id}/receipt`); an online gateway answers its page (`link`). Refused for the same reasons as the GET, and as `POST /orders` (a 422 on `method_id` when the wallet is short; a 422 with too many unpaid orders, or on `status` with a receipt still in review; a 409 on `expected_amount` when it costs another than the website showed; a 409 when the order was paid or closed at the same moment elsewhere; a 429 past the checkout's rate limit; a 503 while the shop takes no orders — its bot switched off, or its selling suspended, which the GET answers with a 422 on `status`). Repeated with the same `Idempotency-Key` (and the same `plan_id`, or `gb` and `days`), it returns the renewal that key made, as it is now. A 409 under `expected_replaces` when what it would replace (`replaces` of the preview) changed since the page was drawn — read the preview again, show it, and send the renewal again under a new `Idempotency-Key` (the key's attempt ended with that answer). The gifts of the preview come with it, `gift_picks` picking where the customer chooses one (as `POST /orders`, repeats and an unpaid renewal found again included; a 422 on `gift_picks` with a package built, which has none): a 409 under `expected_gifts` when they are no longer those shown, to be met as `expected_replaces`'s is, under a new key. A paid renewal that another renewal of the service overtook before delivery is not delivered: its money goes to the customer's wallet and the checkout answers a 409 without a field (its message says so) — on a keyed replay too. */
  | { method: 'POST'; path: `/subscriptions/${number}/renewal`; body: StoreRenewalRequest; answer: StoreCheckoutResponse }
  /** Buy extra traffic for a service. `gb` paid with `method_id`, through the same checkout as every purchase. The wallet adds it at once (a service whose traffic ran out runs again); a card waits for its receipt (`POST /payments/{id}/receipt`); an online gateway answers its page (`link`). A 422 on `status` while the service cannot take it (switched off by support, gone from its panel, a free test account, unlimited, or its time ran out); on `gb` for an amount not on offer, or when none is sold (see `GET …/extras`); on `method_id` and `idempotency_key` as for `POST /orders`. The 422s for five unpaid orders and a receipt still in review, and the 409s (`expected_amount` among them), 429 and 503, as for `POST /orders`. Repeated with the same `Idempotency-Key`, it returns the order that key made, as it is now. */
  | { method: 'POST'; path: `/subscriptions/${number}/extra-traffic`; body: StoreExtraTrafficRequest; answer: StoreCheckoutResponse }
  /** Buy extra time for a service. `days` paid with `method_id`, through the same checkout as every purchase. The wallet adds it at once: onto the service's end, or, if its time ran out, as a new term starting at its next connection. A card waits for its receipt; an online gateway answers its page. A 422 on `status` while the service cannot take it (switched off by support, gone from its panel, a free test account, never expiring, or its traffic ran out); on `days` for an amount not on offer, or when none is sold (see `GET …/extras`); on `method_id` and `idempotency_key` as for `POST /orders`. The 422s for five unpaid orders and a receipt still in review, and the 409s (`expected_amount` among them), 429 and 503, as for `POST /orders`. Repeated with the same `Idempotency-Key`, it returns the order that key made, as it is now. */
  | { method: 'POST'; path: `/subscriptions/${number}/extra-time`; body: StoreExtraTimeRequest; answer: StoreCheckoutResponse }
  /** Buy extra devices for a service («کاربر اضافه»): `devices` more on its IP limit, paid with `method_id`, through the same checkout as every purchase. Priced for 30 days and charged for the days left of the period in use (whole days, at least 1: to its end date, or to the start of a renewal bought before then; its whole term while it waits for its first connection; 30 for one that never ends), rounded up to whole Toman — as `GET …/extras` shows. The devices last until that period ends: a renewal brings its own device limit (`StoreRenewal`), and they are bought again for the new period. The wallet adds them at once; a card waits for its receipt; an online gateway answers its page. A 422 on `status` while the service cannot take them (switched off by support, gone from its panel, a free test account, an unlimited device limit, its time or traffic ran out, or a server whose panel does not enforce the limit); on `devices` for an amount not on offer, or when none is sold (see `GET …/extras`); on `method_id` and `idempotency_key` as for `POST /orders`. The 422s for five unpaid orders and a receipt still in review, and the 409s (`expected_amount` among them), 429 and 503, as for `POST /orders`. Repeated with the same `Idempotency-Key`, it returns the order that key made, as it is now. */
  | { method: 'POST'; path: `/subscriptions/${number}/extra-devices`; body: StoreExtraDevicesRequest; answer: StoreCheckoutResponse }
  /** Buy a plan on one of its locations, paid with `method_id`. The same checkout as the bot's purchases, at the customer's price: the lowest of the price, the first-purchase price (`first_purchase_price`, until they have bought a service) and the agent price (`agent_price`, for an agent or a member of a group with agent prices). For a customer the perks do not reach (`GET /me` `perks` false), their agent price where the plan has one and the price elsewhere, with no sale, tier or code — a `discount_code` is a 422. The order is created only with the payment method. The service is named on its panel by the shop's pattern, or — while the shop offers it (`shop.name_modes` of `GET /`) — by a random name or the one the customer typed (`name_mode`, `client_name`). The gifts that come with the plan now (`gifts` of `GET /plans`) come with the order, `gift_picks` picking where the customer chooses one; the answer's `order.gifts` says each and what became of it. The wallet pays at once (the service is delivered, or the order fails and waits for support); a card waits for its receipt (`POST /payments/{id}/receipt`); an online gateway answers its page to pay on (`link`) and tells the shop once paid (`POST /payments/{id}/check` asks it sooner). A 422 on `plan_id` for a plan not on sale now (switched off, on no location that can deliver it now, or in an agent's shop more traffic than the agent has left to sell); on `server_id` for a server it is not sold on now while another location is; on `name_mode` for a way of naming the shop does not offer; on `client_name` for a typed name that is refused; on `method_id` for a method that cannot pay it, one not open to this customer — in its own words naming it: support blocked them, e.g. `«کارت به کارت (ملت)» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.`, it is switched off, or it asks an older account (a free order is taken whatever their rules) —, a wallet short of the price (the message says how much is missing), or an online gateway that would not open the payment (the order stays open); on `idempotency_key` for a key used for a different order, or whose order may still be paid and was made with another `method_id`, location, name or `gift_picks`. A 422 (no field) while the customer has 5 unpaid orders; paid or expired orders free the room. A 422 (no field) for a `usage` plan while what the wallet can pay is below zero (`spendable` of `GET /wallet`), or while another such service of the customer's is off for it (`meter.state` `off_for_balance`; its `resume_amount` is the least top-up that switches it on): top up first. A 422 on `status` for a card method while the shop takes one receipt at a time and the customer's last receipt is still in review (the message names its order; nothing is ordered, and the wallet still pays). A 422 on `status`, with any method, for an order whose online payment is held for support (the message names the order: nothing is paid — tell the customer not to pay again but to write to support). A 422 on `expected_gb_price` for a `usage` plan when the request does not name the price per GB the website showed, or names another than it is now (nothing ordered; the message says the price now). A 409 on `expected_amount` when the request names the amount the website showed and the order costs another now (nothing ordered; the message says the price now). A 422 on `gift_picks` for a gift that is not to pick for this order, and a 409 on `expected_gifts` when the gifts are no longer those the website showed (nothing ordered: read the plan again, show them, and send the order under a new `Idempotency-Key`). A 409 when the order was paid or closed at the same moment elsewhere, or, for a repeated request, when the order was cancelled since (with its own message). A 429 with `Retry-After` past 30 ordering requests in 10 minutes (purchases, renewals and top-ups together, repeats included). A 503 while the shop takes no orders because its bot is switched off or — an agent's shop — the main shop suspended its selling (`shop.taking_orders` of `GET /`), repeats included. Repeated with the same `Idempotency-Key`, it returns the order that key made, as it is now: never a second order or a second charge. So keep the key until an answer says what became of it: no answer, a 5xx or a 429 does not (one of these is the 429 of a request whose first is still under way). An order of the same plan, location, price and code that the customer has not paid yet is found again rather than made twice, under a new key too: it takes the gifts and the `gift_picks` of the latest request (none sent: each offer's first). */
  | { method: 'POST'; path: '/orders'; body: StoreOrderRequest; answer: StoreCheckoutResponse }
  /** Upload the receipt of a card transfer. For the payment the checkout returned (`transfer.payment_id`): a picture, with an optional note from the customer. Support reviews it (in the panel or the report group); a card method's automatic approval window («تایید خودکار») takes an upload by itself only when the customer's account is a Telegram account (signed in with Telegram, as every mini app customer is) — never one only an email or a mobile number vouches for, nor a customer on the method's block list. Returns the order, with the payment awaiting review. A 404 for another customer's payment; a 422 on `status` while the payment awaits no receipt (one was already sent, or it was rejected, paid, cancelled, or is not a card transfer) — its order dropped unpaid once its time ran out: «مهلت پرداخت این فاکتور تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.» —, for a payment whose method support blocked for the customer (send them to support), or while the shop takes one receipt at a time and another receipt of the customer's is still in review (the message names its order), on `file` when it is not a JPEG, PNG or WebP of at most 10 MB, or on `note` when it is too long. A 429 with `Retry-After` past 10 pictures in an hour (receipts and ticket pictures share this budget). A 503 while the host has less than 200 MB of free disk, once the shop's uploads for the day reach 1024 MB, or while the shop takes no orders (its bot is switched off). A form larger than PHP accepts is a 413; a form field that is not UTF-8 is a 422 on that field. */
  | { method: 'POST'; path: `/payments/${number}/receipt`; body: StoreReceiptRequest; answer: StoreOrderResponse }
  /** Ask an online payment's gateway what came of it now — when the customer comes back from the gateway's page, or presses a «I paid» button. The gateway tells the shop by itself as well, and the shop asks it every few minutes until its page has been closed a while (by default; «زمان‌بندی کارها»): this only makes it sooner. A payment the gateway says was paid is settled at once — its order paid and delivered (or, its order closed meanwhile, the money put in the wallet) — and the customer gets the notice of it; one whose page closed unpaid fails, its order left open to pay again. Answers what the gateway said — or, for a gateway that answers only with what the customer's return from its page names and none reached the shop, that it was not asked at all (`asked` false: tell a customer who paid to write to support rather than pay again) —, the order as it stands now and, once delivered, its service. A 404 for another customer's payment; a 422 on `status` for a payment that is not an online one (a card transfer, the wallet), and for one held for support and still waiting, before or by this very ask — the gateway's answer did not fit it (another order or amount), it kept money on it unsettled for two days by default, or it closed it or gave its money back after saying money had come in on it; or it was opened under a merchant code or key changed since, and the shop's asks of it ended —, the message naming its order: tell the customer not to pay again but to write to support. A 503 while the gateway cannot be asked, saying so (nothing changed: if they paid, ask again a little later) — or, for a payment opened under a merchant code or key its method has changed since, which the shop will not ask its gateway about, «فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.»: asking again brings nothing, support checks it. At most 10 a minute per customer, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: `/payments/${number}/check`; body: undefined; answer: StorePaymentCheckResponse }
  /** Top up the wallet by `amount`, paid with `method_id`. The amount must be within the `top_up` limits of `GET /wallet` (else a 422 on `amount` stating them). Any method but the wallet itself (else a 422 on `method_id`). A card waits for its receipt (`POST /payments/{id}/receipt`); an online gateway answers its page (`link`). Once paid, the amount is added to the balance. Refused like `POST /orders` for too many unpaid orders or a receipt still in review (422), past the checkout's rate limit (429) and while the shop takes no orders (503). Repeated with the same `Idempotency-Key`, it returns the top-up that key made, as it is now. */
  | { method: 'POST'; path: '/wallet/top-up'; body: StoreTopUpRequest; answer: StoreCheckoutResponse }
  /** «انتقال موجودی»: send `amount` from the wallet to another customer of the shop, found by their numeric Telegram id — as the bot does it, with no fee. Only while the shop offers it (`transfer` of `GET /wallet`, off by default), and only from the wallet's own balance, never an agent's credit. The recipient's wallet gets the whole amount at once; each wallet's ledger has a line naming the other customer («انتقال موجودی به …», «دریافت موجودی از …»); the recipient is told in the bot and among their notices (`wallet_received`), this customer among their notices and in Telegram (`wallet_sent`); the report group hears of it. A 403 when the session's sign-in is not recent (call `POST /me/reauthenticate` first): a bearer token alone gives no money away. A 422 on `status` while the shop offers none; on `telegram_id` as `GET` refuses it; on `amount` for no whole number of Toman, below `min` or above `max`, more than the balance, or past the daily cap (the message says what today leaves); on `idempotency_key` for a missing or malformed key, or one sent before with another recipient or amount. It looks the recipient up as `GET` does (one of its 10 in 10 minutes); at most 10 transfers an hour per customer, then a 429 with `Retry-After`. Repeated with the same `Idempotency-Key`, it answers the transfer that key made, with the wallet as it is now: never a second transfer. */
  | { method: 'POST'; path: '/wallet/transfer'; body: StoreWalletTransferRequest; answer: StoreWalletTransferResponse }
  /** Check a discount code before paying. Returns the quote the order would be made at: the base price (the customer's price for the plan, or the cost of that much extra), the automatic discount and the code's discount as lines, and the total — and the gifts that come with it at that total (`gifts`). Nothing is ordered. A 422 on `code` when it does not apply: unknown in this shop, switched off, outside its dates, for another type of order, plan or server, only for a first purchase, for a larger order, or used up — and any code for a customer the perks do not reach (`GET /me` `perks` false), as their checkouts refuse `discount_code`. A `usage` plan's quote is its creation fee's alone: its price per GB is on the plan (`gb_price`), and `POST /orders` asks it back (`expected_gb_price`). The rest of the request is refused as its checkout would refuse it: a 422 on `for`, `plan_id`, `server_id`, `method`, `status`, `gb`, `days` or `devices`, a 404 for a service not theirs — in an agent's shop whose selling the main shop suspended, a purchase on `plan_id` and a renewal or an extra on `status`, where the checkout answers a 503. Each code that does not apply uses one of the customer's 20 tries an hour (shared with the checkout's `discount_code`), then a 429 with `Retry-After`. */
  | { method: 'POST'; path: '/discount-codes/check'; body: StoreDiscountCheckRequest; answer: StoreDiscountQuoteResponse }
  /** Redeem a gift code, as the bot's «🎁 کد هدیه» does. The code may be typed in any case, with dashes and spaces anywhere and Persian digits. Toman are added to the wallet; a plan code delivers a free service (the answer has its order and, once delivered, the service; nothing is sent in Telegram). A 422 on `code` when the shop takes no codes now, the code does not exist, is already redeemed (by them or someone else) or expired, or its service cannot be delivered now (the code stays theirs to try again). Every try that names no code of the shop counts against the customer and their address network: 10 wrong tries an hour per customer and 30 per network, then a 429 with `Retry-After`. */
  | { method: 'POST'; path: '/gift-codes/redeem'; body: StoreGiftCodeRequest; answer: StoreGiftCodeResponse }
  /** Take a free test account on one of the servers `GET /test-account` offers: the service, made at once, counts against the customer's quota as the bot's does. A 404 while the shop gives none; a 422 on `server_id` for a server not giving one now, or on `status` when what the bot asks first — a Telegram account linked, their own number while the shop asks it (`shop.phone_required`, or `shop.phone_moments` has `test`), the shop's channels joined — is not met or the quota refuses (its words say why); a 502 when the server's panel failed (nothing counted). A 429 once the customer's requests asked Telegram about the shop's channels 20 times in a minute (a membership confirmed in the last 5 minutes asks nothing, nor does an account that manages the shop), with `Retry-After`. */
  | { method: 'POST'; path: '/test-account'; body: StoreTestAccountRequest; answer: StoreSubscriptionResponse }
  /** Spin the lucky wheel: the cost comes off the wallet, a slice is drawn among those that can reach the customer now, and its prize is given at once — as the bot's «بچرخان» does. Where it landed (`landed`, an index into `slices`) is for the wheel's animation. A prize that could not be given gives the cost back and starts no cooldown (`failure`). A 422 on `status` when what the bot asks first — a Telegram account linked, their own number while the shop asks it (`shop.phone_required`), the shop's channels joined — is not met, while off, for buyers only, too soon (the words say until when) or with no slice that can reach them, nothing spent; a 422 on `status` when the wallet is short. A 429 once the customer's requests asked Telegram about the shop's channels 20 times in a minute (a membership confirmed in the last 5 minutes asks nothing, nor does an account that manages the shop) — nothing spent —, with `Retry-After`. With `expected_cost` (the cost the page showed), a spin that costs another now is a 409 on `expected_cost`, nothing spent. */
  | { method: 'POST'; path: '/wheel/spin'; body: StoreWheelSpinRequest | undefined; answer: StoreWheelSpinResponse }
  /** Mark notifications as read. Those listed in `ids` (an id that is not the customer's is ignored, not an error), or all of them when `ids` is left out (`{}`). A notice read before keeps its first read time. Returns how many are still unread. A 422 on `ids` for anything but a list of at most 100 numbers. */
  | { method: 'POST'; path: '/notifications/read'; body: StoreNotificationsReadRequest; answer: StoreUnreadResponse }
  /** Open a support ticket. Send the subject, the first message, optionally the customer's service it is about, and optionally a picture (as a form). It waits for support, and the report group is notified at once. A 422 on `subject` (3 to 120 characters), `body` (1 to 4000), `subscription_id` (not the customer's) or `file` (a JPEG, PNG or WebP of at most 10 MB). A 429 with `Retry-After` past 10 tickets in an hour, 30 messages in 10 minutes, or 10 pictures in an hour (receipts and ticket pictures together). A 503 while the host has less than 200 MB of free disk, or once the shop's uploads for the day reach 1024 MB. A form larger than PHP accepts is a 413; a form field that is not UTF-8 is a 422 on that field. Repeated with the same `Idempotency-Key`, it answers the ticket that key opened: never a second one. */
  | { method: 'POST'; path: '/tickets'; body: StoreTicketRequest | StoreTicketUploadRequest; answer: StoreTicketResponse }
  /** Mark a ticket as read. Call it once the website has shown the ticket: support's latest messages become read (`unread` false), and so do the notifications about it. Returns the ticket. Another customer's ticket is a 404. */
  | { method: 'POST'; path: `/tickets/${number}/read`; body: undefined; answer: StoreTicketResponse }
  /** Write a message in a ticket. Send the text, and optionally a picture (as a form). The ticket waits for support again (a closed ticket reopens and its rating is cleared), and the report group gets the message. A 422 on `body` or `file`; on `file` also once the ticket has 20 pictures the customer uploaded; on `status` once it has 200 messages (open a new ticket instead). A 429 with `Retry-After` past 30 messages in 10 minutes, or 10 pictures in an hour (receipts and ticket pictures together). A 503 while the host has less than 200 MB of free disk, or once the shop's uploads for the day reach 1024 MB. A form larger than PHP accepts is a 413; a form field that is not UTF-8 is a 422 on that field. Repeated with the same `Idempotency-Key`, it answers the ticket with the message that key wrote: never a second message. */
  | { method: 'POST'; path: `/tickets/${number}/messages`; body: TicketMessageRequest | TicketMessageUploadRequest; answer: StoreTicketResponse }
  /** Close a ticket. The report group is notified. A 422 on `status` when it is already closed. */
  | { method: 'POST'; path: `/tickets/${number}/close`; body: undefined; answer: StoreTicketResponse }
  /** Rate a closed ticket, 1 to 5 with an optional note. A new rating replaces the previous one; the report group hears of a first or changed rating. A 422 on `rating` or `note` (at most 500 characters), then on `status` while the ticket is not closed. A 429 with `Retry-After`: each rating counts as one of the customer's 30 messages per 10 minutes. */
  | { method: 'POST'; path: `/tickets/${number}/rating`; body: StoreTicketRatingRequest; answer: StoreTicketResponse }
